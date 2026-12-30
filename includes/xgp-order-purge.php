<?php
declare(strict_types=1);
require_once __DIR__.'/xgp-order-actions.php';
require_once __DIR__.'/xgp-card-meta.php';
require_once __DIR__.'/xgp-payment-dedupe.php';

// An older site may never have enabled mail, numeric payment IDs or OPCPay.
// Missing optional tables are different from failed reads (which must abort).
function xgpPayPurgeTables($db): array
{
    $tables=[];
    foreach (['xgp_mail_jobs','xgp_mail_orders','xgp_pay_order_ids','xgp_opc_orders','xgp_opc_recovery'] as $name) {
        if (xgpCardMetaTableExists($db,$name)) $tables[$name]=$db->getTable($name);
    }
    return $tables;
}

// xgpPayFaceAmounts looks back from the first ready sample of each active
// monitor, not from wall time. Recompute once per preview and under receipts
// on confirmation. Expired, settled and cancelled samplers no longer count.
function xgpPayPurgeWindows($db): array
{
    $orders=$db->getTable('xgp_pay_orders');
    $terms=$db->getTable('xgp_pay_terms');
    $cancel=$db->getTable('xgp_pay_cancel');
    $now=time();
    $windows=[];
    foreach (xgpPaySql($db,"SELECT o.sandbox,o.channel,o.cents,t.route,t.recipient,t.ready_at
        FROM $orders o JOIN $terms t ON t.order_no=o.order_no
        WHERE o.paid_at IS NULL AND t.review_ref IS NULL AND t.route IN ('balance','bill','hybrid')
        AND t.ready_at>0 AND o.created_at>? AND o.created_at+t.ttl>(?+0)
        AND NOT EXISTS (SELECT 1 FROM $cancel x WHERE x.order_no=o.order_no)",[$now-1800,$now]) as $r) {
        $key=$r['sandbox'].':'.xgpPayWatchKey($r['route'],$r['recipient'],$r['channel']);
        $windows[$key]??=['since'=>$now,'sandbox'=>(int)$r['sandbox'],'recipient'=>$r['recipient'],'balance'=>$r['route']==='balance'];
        $windows[$key]['since']=min($windows[$key]['since'],(int)$r['ready_at']);
        $windows[$key]['amounts'][$r['cents']]=true;
    }
    return $windows;
}

// Use the same frozen terms as checkout, not the merchant's current settings.
// A review reference on a *settled* transfer or OPC order is normal.
function xgpPayPurgeHold(array $r, int $now, array $windows): string
{
    $paid=$r['paid_at']!==null;
    $route=$r['route'];
    $end=(int)$r['created_at']+(int)$r['ttl'];
    if (!preg_match('/\A[T0-9A-F][0-9A-F]{31}\z/',$r['order_no']) || (int)$r['ttl']<0 ||
        ($paid && (int)$r['paid_at']<1)) return 'review';
    if ($paid && $r['card_id']!==null && ((int)$r['card_id']<1 ||
        !preg_match('/\A[a-f0-9]{64}\z/',(string)$r['card_hash']))) return 'review';
    if (!empty($r['mail_busy'])) return 'mail';
    if (!$paid && ($r['review_ref']!==null || $r['trade_no']!==null || $r['card_id']!==null ||
        $r['card_hash']!==null || $r['reissued_at']!==null || $r['log_hash']!==null || $r['trade_hash']!==null ||
        $r['probe_at'] || $r['delta_at'] || $r['auto_issued'] || !empty($r['history_paid']) || !empty($r['card_job']))) {
        return 'review';
    }
    if ($route==='opcpay') {
        if (($r['opc_channel']??null)!==$r['channel']) return 'review';
        if ((int)$r['lease_until']>$now) return 'busy';
        if ($paid) return in_array($r['phase'],['ISSUED','CONFIRMED'],true)?'':'review';
        // PAID is not terminal: access may still be pending. Even a cancelled
        // WAITING order is polled for 180 seconds after its provider deadline.
        if (!in_array($r['phase'],['WAITING','FAILED','EXPIRED'],true) || $r['trade_ref']!==null) return 'review';
        return max(max($end,(int)$r['deadline'])+180,(int)($r['recovery_until']??0))>$now?'window':'';
    }
    if (isset($r['phase'])) return 'review';
    if ($route==='alipay') {
        // A recent face-to-face credit can otherwise be assigned to a transfer
        // being sampled now (up to 30 min for checkout plus the credit buffer).
        if ($paid && (int)$r['paid_at']+1920>$now) return 'window';
        if (!$paid && $end+1920>$now) {
            foreach ($windows as $w) {
                if ((int)$r['sandbox']!==$w['sandbox'] || $end+120<=$w['since'] ||
                    (int)$r['created_at']+1920<=$w['since'] || (!$w['balance'] && !isset($w['amounts'][$r['cents']]))) continue;
                if ($w['recipient']!==$r['recipient'] && preg_match('/\A[a-f0-9]{32}\z/',$w['recipient'])
                    && preg_match('/\A[a-f0-9]{32}\z/',$r['recipient']??'')) continue;
                return 'window';
            }
        }
    } elseif (in_array($route,['balance','bill','hybrid'],true)) {
        if (!empty($r['watch_busy'])) return 'busy';
        // Do not race a delayed final sweep that would mark this order for review.
        if (!$paid && !$r['cancelled_at'] && $end<=$now && $r['ready_at'] && $r['last_poll'] &&
            $end-(int)$r['last_poll']>(int)$r['interval_s']+4) return 'review';
    } else {
        return 'review';
    }
    // Cancellation does not release an amount or invalidate an external QR.
    return $end+120>$now?'window':'';
}

// Scan by immutable key for preview. Execution supplies only the exact keys
// reviewed, and locks the current records before repeating the same checks.
function xgpPayPurgeBatch($db, array $tables, ?array $numbers, string $after, bool $locking): array
{
    $lock=$locking && !xgpCardMetaSqlite($db)?' FOR UPDATE':'';
    $orders=$db->getTable('xgp_pay_orders');
    $archive=$db->getTable('xgp_pay_archive');
    $terms=$db->getTable('xgp_pay_terms');
    $matches=$db->getTable('xgp_pay_matches');
    $cancel=$db->getTable('xgp_pay_cancel');
    $actions=$db->getTable('xgp_pay_actions');
    $extra=$join='';
    if (isset($tables['xgp_opc_recovery'])) {
        $join.=' LEFT JOIN '.$tables['xgp_opc_recovery'].' recovery ON recovery.order_no=o.order_no';
        $extra.=',recovery.until_at AS recovery_until';
    }
    if (isset($tables['xgp_opc_orders'])) {
        $join.=' LEFT JOIN '.$tables['xgp_opc_orders'].' p ON p.order_no=o.order_no';
        $extra.=',p.channel AS opc_channel,p.phase,p.deadline,p.lease_until,p.trade_ref,p.request_hash';
    }
    if (isset($tables['xgp_mail_orders'])) {
        $join.=' LEFT JOIN '.$tables['xgp_mail_orders'].' b ON b.order_no=o.order_no';
        $extra.=',b.buyer';
    }
    $where=$numbers===null?'a.order_no>?':'a.order_no IN ('.implode(',',array_fill(0,count($numbers),'?')).')';
    $rows=xgpPaySql($db,"SELECT o.order_no,o.channel,o.token_hash,o.sandbox,o.plan_id,o.cents,o.created_at,
            o.paid_at,o.trade_no,o.card_id,o.card_hash,o.last_poll,a.revision,a.archived_at,a.reissued_at,
            COALESCE(t.route,'alipay') AS route,COALESCE(t.ttl,600) AS ttl,t.recipient,t.interval_s,
            t.ready_at,t.review_ref,m.probe_at,m.delta_at,m.log_hash,m.trade_hash,m.auto_issued,x.cancelled_at $extra
        FROM $archive a JOIN $orders o ON o.order_no=a.order_no
        LEFT JOIN $terms t ON t.order_no=o.order_no LEFT JOIN $matches m ON m.order_no=o.order_no
        LEFT JOIN $cancel x ON x.order_no=o.order_no $join
        WHERE a.archived_at IS NOT NULL AND $where ORDER BY a.order_no LIMIT 100$lock",$numbers??[$after])
        ->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) return [];
    $rows=array_column($rows,null,'order_no');
    $ids=array_keys($rows);
    $in=implode(',',array_fill(0,count($ids),'?'));
    foreach (xgpPaySql($db,"SELECT order_no FROM $actions WHERE order_no IN ($in)
        AND (action_name='reissue' OR paid_cents IS NOT NULL OR log_hash IS NOT NULL OR trade_hash IS NOT NULL)$lock",$ids) as $r) {
        $rows[$r['order_no']]['history_paid']=true;
    }
    if (isset($tables['xgp_mail_jobs'])) {
        $jobs=$tables['xgp_mail_jobs'];
        foreach (xgpPaySql($db,"SELECT ref,job,status,touched,tries FROM $jobs WHERE kind='card' AND ref IN ($in)
            ORDER BY ref,job$lock",$ids) as $r) {
            $rows[$r['ref']]['card_job'][]=[$r['job'],$r['status'],$r['touched'],$r['tries']];
            if (in_array($r['status'],['sending','uncertain'],true)) $rows[$r['ref']]['mail_busy']=true;
        }
    }
    $keys=[];
    foreach ($rows as $id=>$r) {
        if (in_array($r['route'],['balance','bill','hybrid'],true)) {
            $keys[xgpPayWatchKey($r['route'],$r['recipient'],$r['channel'])][]=$id;
        }
    }
    if ($keys) {
        $watch=$db->getTable('xgp_pay_watch');
        $in=implode(',',array_fill(0,count($keys),'?'));
        foreach (xgpPaySql($db,"SELECT watch_key,lease_until FROM $watch WHERE watch_key IN ($in)
            ORDER BY watch_key$lock",array_keys($keys)) as $r) {
            if ((int)$r['lease_until']>time()) {
                foreach ($keys[$r['watch_key']] as $id) $rows[$id]['watch_busy']=true;
            }
        }
    }
    return $rows;
}

// Server-side only. A preview contains order numbers and version fingerprints,
// never lookup tokens, bank IDs, buyer addresses, card values or raw query rows.
function xgpPayPurgePreview($db, ?array $numbers): array
{
    if ($numbers!==null) {
        if (!$numbers || count($numbers)>20) throw new InvalidArgumentException('请勾选本页要清理的订单。');
        foreach ($numbers as $id) {
            if (!is_string($id) || !preg_match('/\A[T0-9A-F][0-9A-F]{31}\z/',$id)) {
                throw new InvalidArgumentException('订单编号无效，请刷新后重试。');
            }
        }
        $numbers=array_values(array_unique($numbers));
    }
    xgpPayEnsure($db);
    xgpPayActionsEnsure($db);
    $tables=xgpPayPurgeTables($db);
    $windows=xgpPayPurgeWindows($db);
    $targets=$holds=[];
    $after='';
    $paid=0;
    $now=time();
    do {
        $rows=xgpPayPurgeBatch($db,$tables,$numbers,$after,false);
        foreach ($rows as $id=>$row) {
            $after=$id;
            $hold=xgpPayPurgeHold($row,$now,$windows);
            if ($hold!=='') {
                $holds[$hold]=($holds[$hold]??0)+1;
                continue;
            }
            $targets[$id]=hash('sha256',serialize($row));
            if ($row['paid_at']!==null) ++$paid;
        }
    } while ($numbers===null && count($rows)===100);
    if ($numbers!==null && count($numbers)>count($rows)) $holds['changed']=count($numbers)-count($rows);
    return ['targets'=>$targets,'paid'=>$paid,'holds'=>$holds,'skipped'=>array_sum($holds)];
}

function xgpPayPurgeExecute($db, array $preview): array
{
    if (empty($preview['targets'])) throw new InvalidArgumentException('没有可清理的订单。');
    xgpPayEnsure($db);
    xgpPayActionsEnsure($db);
    xgpCardMetaEnsure($db);
    xgpPaymentDedupeEnsure($db);
    $pdo=$db->getPdo();
    $deleted=$paid=0;
    $pdo->beginTransaction();
    try {
        xgpPayEnsureWatch($db,'receipts');
        $tables=xgpPayPurgeTables($db);
        $windows=xgpPayPurgeWindows($db);
        $children=['xgp_pay_actions','xgp_pay_matches','xgp_pay_cancel','xgp_pay_terms'];
        foreach (['xgp_mail_orders','xgp_pay_order_ids','xgp_opc_orders','xgp_opc_recovery'] as $name) {
            if (isset($tables[$name])) $children[]=$name;
        }
        foreach (array_chunk($preview['targets'],100,true) as $expected) {
            $rows=xgpPayPurgeBatch($db,$tables,array_keys($expected),'',true);
            $ids=[];
            foreach ($rows as $id=>$row) {
                if (xgpPayPurgeHold($row,time(),$windows)==='' && hash_equals($expected[$id],hash('sha256',serialize($row)))) {
                    $ids[]=$id;
                }
            }
            if (!$ids) continue;
            xgpPaymentDedupePreserve($db,$ids);
            if(isset($tables['xgp_mail_orders']))xgpAffPreserveLegacy($db,$ids);
            foreach ($ids as $id) {
                if ($rows[$id]['paid_at']!==null) {
                    xgpCardDetachPayment($db,$rows[$id]);
                    ++$paid;
                }
            }
            $in=implode(',',array_fill(0,count($ids),'?'));
            if (isset($tables['xgp_mail_jobs'])) {
                xgpPaySql($db,'DELETE FROM '.$tables['xgp_mail_jobs']." WHERE kind='card' AND ref IN ($in)",$ids);
            }
            foreach ($children as $name) {
                xgpPaySql($db,'DELETE FROM '.$db->getTable($name)." WHERE order_no IN ($in)",$ids);
            }
            foreach (['xgp_pay_archive','xgp_pay_orders'] as $name) {
                $guard=$name==='xgp_pay_archive'?' AND archived_at IS NOT NULL':'';
                $n=xgpPaySql($db,'DELETE FROM '.$db->getTable($name)." WHERE order_no IN ($in)$guard",$ids)->rowCount();
                if ($n!==count($ids)) throw new RuntimeException('待清理的订单发生变化。');
            }
            $deleted+=count($ids);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    return ['deleted'=>$deleted,'paid'=>$paid,'skipped'=>$preview['skipped']+count($preview['targets'])-$deleted];
}
