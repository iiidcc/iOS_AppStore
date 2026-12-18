<?php
declare(strict_types=1);
require_once __DIR__.'/xgp-payment-dedupe.php';

// Server-owned identity and purchase numbers. No mailbox address is sent to the provider.
final class XgpOpcActiveDuration extends InvalidArgumentException {}

function xgpOpcRow($db,string $number):array {
    $r=xgpPaySql($db,'SELECT * FROM '.$db->getTable('xgp_opc_orders').' WHERE order_no=?',[$number])->fetch(PDO::FETCH_ASSOC);
    if (!$r) throw new RuntimeException('一人付订单缺少核对资料。');
    return $r;
}

function xgpOpcCreate($db,int $planId,string $token,string $quote,array $buyer,string $attempt,string $policy):array {
    return xgpOpcStart($db,$planId,$token,$quote,$buyer,$attempt,$policy,false);
}

// Only the CSRF-protected administrator checkout uses this entry point.
// A separate, per-attempt provider identity never consumes a buyer's access.
function xgpOpcLiveCreate($db,int $id,string $token,string $quote,string $attempt,string $policy):array {
    return xgpOpcStart($db,$id,$token,$quote,[],$attempt,$policy,true);
}

function xgpOpcStart($db,int $planId,string $token,string $quote,array $buyer,string $attempt,string $policy,bool $liveTest):array {
    if ($liveTest && (empty($_SESSION['admin_logged_in']) || $buyer || $planId<1 ||
        !preg_match('/\A[0-9a-f]{64}\z/',$token) || !preg_match('/\A[0-9a-f]{32}\z/',$attempt)))
        throw new InvalidArgumentException('请从管理员实付测试页重新选择。');
    $cfg=xgpOpcConfig($db);
    if ($liveTest) {
        $method=xgpOpcLiveMethod($db);
        $plan=array_column($method['plans']??[],null,'id')[$planId]??null;
        $sku=array_values($cfg['offers'])[$planId-1]??null;
        if (!$plan || !$sku || !hash_equals($method['policy'],$policy) || !hash_equals($plan['quote'],$quote)
            || !xgpOpcMatches($plan,$sku)) throw new InvalidArgumentException('实测套餐已变化，请刷新后重新确认价格。');
        $uid='tst_'.substr(hash_hmac('sha256','opc-live:'.$cfg['channel'].':'.$attempt,xgpPayStorageKey()),0,44);
    } else {
        $sku=$cfg['offers'][$cfg['mapping'][$planId]??'']??null;
        if (!$cfg['enabled']||!$sku||!$buyer||($cfg['bindings'][$planId]??'')!==$quote)
            throw new InvalidArgumentException('该套餐暂不支持一人付。');
        $who=xgpMailBuyer();
        $uid='ios_'.substr(hash_hmac('sha256',$who,xgpMailKey('opc-user')),0,44);
    }
    $t=$db->getTable('xgp_opc_orders');
    $req=hash('sha256',$uid.':'.$attempt);
    $usedRequest=xgpPaymentDedupeDigest('request',0,$req);
    if (xgpPaymentDedupeExists($db) && xgpPaymentDedupeHas($db,[$usedRequest])) {
        throw new InvalidArgumentException('此次购买请求已处理，请勿重复提交。');
    }
    $existing=xgpPaySql($db,"SELECT order_no FROM $t WHERE request_hash=?",[$req])->fetchColumn();
    if ($existing) {
        $prior=xgpPayOrder($db,$existing,$liveTest?$token:null);
        if (!$prior || $prior['live_test']!==$liveTest || ($liveTest &&
            json_decode(xgpOpcRow($db,$existing)['sku'],true,8,JSON_THROW_ON_ERROR)!==$sku))
            throw new InvalidArgumentException('此次请求已处理，请查看原订单。');
        return $prior;
    }
    $channel=$cfg['channel'];
    $key=xgpOpcSecret($db,$channel);
    $product=xgpOpcRequest($key,'product');
    $matched=0;
    foreach (($product['charging_options']??[]) as $raw) {
        if (is_array($raw)&&($raw['sku_id']??null)===$sku['sku']) {
            if (xgpOpcPlan($raw)!==$sku) throw new InvalidArgumentException('一人付套餐价格或版本已变化，请联系站长。');
            $matched++;
        }
    }
    if ($matched!==1||($product['capability_status']??null)!=='ENABLED') throw new InvalidArgumentException('一人付套餐已变更，暂不可下单。');
    $base=xgpOpcRequest($key,'access',['user_id'=>$uid,'amount'=>1]);
    $baseline=xgpOpcTime($base['valid_until']??null)??0;
    if (!is_bool($base['access_granted']??null)||($base['access_granted']&&!$baseline)
        || (!empty($base['valid_until']) && !$baseline)
        || (isset($base['user_id'])&&$base['user_id']!==$uid)) throw new InvalidArgumentException('尚未取得有效的原权益信息，未下单。');
    // A duration buyer is shared by all SKUs of the same product. Check
    // access before any new local order, but after original-attempt recovery.
    $decision=$base['decision']??'';
    if ($decision==='DENY') throw new InvalidArgumentException('一人付当前不允许此用户购买，未创建订单。');
    if ($decision==='ALLOW' && $base['access_granted'] && $baseline>time()) {
        $end=gmdate('Y-m-d H:i:s',$baseline+28800);
        throw new XgpOpcActiveDuration("一人付时长包有效至 {$end}（北京时间）。到期前不能续购或更换套餐，本次未下单。");
    }
    if ($decision!=='PURCHASE_REQUIRED' || $base['access_granted'] || $baseline>time()) {
        throw new InvalidArgumentException('暂未确认一人付可购买状态，请稍后再试。未创建订单。');
    }
    $pdo=$db->getPdo();
    $terms=$db->getTable('xgp_pay_terms');
    $lease=bin2hex(random_bytes(16));
    $pdo->beginTransaction();
    try {
        if (!$liveTest && xgpPayPrivate($db,true)) throw new XgpSalesPaused();
        xgpPayEnsureWatch($db,'opc:config');
        $method=$liveTest?xgpOpcLiveMethod($db):xgpOpcMethod($db);
        if (!$method||!hash_equals($method['policy'],$policy)||!in_array($planId,$method['plan_ids'],true)
            ||xgpOpcConfig($db)!==$cfg) throw new InvalidArgumentException('一人付配置已变化，请刷新后重新选择。');
        $now=time();
        $blocking=xgpPaySql($db,"SELECT order_no,deadline FROM $t WHERE uid=? AND (request_hash=? OR
            (phase IN ('UNKNOWN','WAITING','PAID') AND deadline>?)) ORDER BY deadline DESC LIMIT 1",[$uid,$req,$now-180])->fetch(PDO::FETCH_ASSOC);
        if ($blocking) {
            if (!$liveTest && xgpPayOrder($db,$blocking['order_no'])['status']==='cancelled') {
                $retry=gmdate('H:i:s',(int)$blocking['deadline']+180+28800);
                throw new InvalidArgumentException("上一笔一人付订单已取消，仍在核对可能延迟的付款。未付款请于 {$retry}（北京时间）后重试。");
            }
            throw new InvalidArgumentException($liveTest?'该实测请求已提交，请查看原订单。':'此邮箱还有一人付订单待确认，请先在「我的订单」查看原订单。');
        }
        // A previous attempt can have been purged during the provider lookup.
        if (xgpPaymentDedupeExists($db) && xgpPaymentDedupeHas($db,[$usedRequest])) {
            throw new InvalidArgumentException('此次购买请求已处理，请勿重复提交。');
        }
        if ($liveTest) {
            // This is never an enabled local plan, even if its slot number
            // coincides with a local plan id. T + plan_id=0 are both mandatory.
            $number='T'.substr(date('YmdHis'),1).strtoupper(bin2hex(random_bytes(9)));
            $orders=$db->getTable('xgp_pay_orders');
            xgpPaySql($db,"INSERT INTO $orders (order_no,channel,token_hash,sandbox,plan_id,name,days,cents,created_at)
                VALUES (?,?,?,0,0,?,?,?,?)",[$number,$channel,hash('sha256',$token),$plan['name'],$plan['days'],$plan['cents'],$now]);
        } else {
            $number=xgpPayInsert($db,$planId,$channel,$token,false,$quote);
            xgpMailBind($db,$number,$token,$buyer);
        }
        xgpPaySql($db,"INSERT INTO $terms(order_no,route,recipient,ttl,base_cents,interval_s,marker,evidence)
            VALUES (?,'opcpay',?,900,?,15,'','正在确认一人付入口。')",[$number,$channel,$sku['cents']]);
        $order=xgpPayOrder($db,$number);
        if (!$order||$order['live_test']!==$liveTest||!xgpOpcMatches($order,$sku))
            throw new InvalidArgumentException('一人付套餐不匹配。');
        xgpPaySql($db,"INSERT INTO $t (order_no,uid,channel,request_hash,sku,baseline,phase,deadline,next_at,lease,lease_until,links)
            VALUES (?,?,?,?,?,?,'UNKNOWN',?,?,?,?,'')",[$number,$uid,$channel,$req,json_encode($sku,JSON_THROW_ON_ERROR),$baseline,$now+900,$now+15,$lease,$now+55]);
        $pdo->commit();
    } catch (Throwable $e) {if ($pdo->inTransaction()) $pdo->rollBack(); throw $e;}
    // Only this branch may create a purchase. Ambiguous replies are recovered by query, never by re-creating.
    $r=xgpOpcRow($db,$number);
    try {
        $entry=xgpOpcRequest($key,'purchase',xgpOpcPurchaseBody($uid,$number,$sku));
        xgpOpcEntry($db,$r,$entry);
    } catch (Throwable $e) {
        xgpOpcUpdate($db,$r,'UNKNOWN','入口尚未确认，系统将按原订单自动查询。');
    }
    return xgpPayOrder($db,$number);
}

// Cancel the local checkout, not the provider transaction. Keep the original
// identity, deadline and worker schedule so a delayed receipt cannot be lost.
function xgpOpcCancel($db,string $number,string $token):array {
    $t=$db->getTable('xgp_opc_orders');
    $cancel=$db->getTable('xgp_pay_cancel');
    $pdo=$db->getPdo();
    $pdo->beginTransaction();
    try {
        // Same row as the worker's lease claim. An active query wins; fence
        // any stale query before clearing the only stored payment links.
        $now=time();
        $w=xgpPaySql($db,"UPDATE $t SET links='',lease='',lease_until=0
            WHERE order_no=? AND phase='WAITING' AND trade_ref IS NULL AND entry_locked=1
            AND links<>'' AND deadline>? AND lease_until<=?",[$number,$now,$now]);
        $order=xgpPayOrder($db,$number,$token);
        if (!$order || $order['route']!=='opcpay') throw new InvalidArgumentException('订单不可用。');
        if ($order['status']!=='cancelled') {
            if ($order['status']!=='pending' || !$order['ready'] || $w->rowCount()!==1)
                throw new InvalidArgumentException('订单正在核对或状态已变化，请先查询付款结果。');
            xgpPaySql($db,"INSERT INTO $cancel (order_no,cancelled_at) VALUES (?,?)",[$number,time()]);
            xgpPaySql($db,'UPDATE '.$db->getTable('xgp_pay_terms')." SET ready_at=0,evidence=? WHERE order_no=? AND route='opcpay'",
                ['本站付款入口已取消，保留原单核对延迟到账。',$number]);
            $order=xgpPayOrder($db,$number,$token);
        }
        $pdo->commit();
        return $order;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

// Fenced writes: a stale worker cannot overwrite a later check or an already issued card.
function xgpOpcUpdate($db,array $r,string $phase,string $note,array $changes=[],int $delay=15,?string $trade=null):void {
    $number=$r['order_no'];$now=time();
    $pdo=$db->getPdo();
    $t=$db->getTable('xgp_opc_orders');
    $terms=$db->getTable('xgp_pay_terms');
    $confirmed=in_array($phase,['ISSUED','CONFIRMED'],true);
    $done=$confirmed||in_array($phase,['REVIEW','REFUNDED','FAILED','EXPIRED'],true);
    $until=(int)($changes['deadline']??$r['deadline']);
    $set=['phase'=>$phase,'next_at'=>$done?0:$now+$delay,'lease'=>'','lease_until'=>0];
    $set+=array_intersect_key($changes,array_flip(['deadline','entry_locked','links','trade_ref','valid_until']));
    if ($phase!=='WAITING') $set['links']='';
    $pdo->beginTransaction();
    try {
        if ($trade!==null || isset($changes['trade_ref'])) xgpPayEnsureWatch($db,'receipts');
        $sql=implode('=?,',array_keys($set)).'=?';
        $won=xgpPaySql($db,"UPDATE $t SET $sql WHERE order_no=? AND lease=? AND lease<>'' AND phase IN ('UNKNOWN','WAITING','PAID')",
            [...array_values($set),$number,$r['lease']]);
        if (!$won->rowCount()) { $pdo->rollBack(); return; }
        if (isset($changes['trade_ref']) && xgpPaymentDedupeExists($db)
            && xgpPaymentDedupeHas($db,[xgpPaymentDedupeDigest('trade',0,$changes['trade_ref'])])) {
            throw new DomainException('付款凭据需人工核对。');
        }
        $order=xgpPayOrder($db,$number);
        if (!$order||$order['route']!=='opcpay'||$order['channel']!==$r['channel']||
            $order['paid_at']||$order['review_ref']!=='') throw new RuntimeException('订单状态已更新。');
        if ($order['status']==='cancelled') {
            // Never restore checkout links. Verified payment, refund or review
            // supersedes a local cancellation in this same transaction.
            if (!$r['entry_locked'] || $r['links']!=='') throw new RuntimeException('订单状态已更新。');
            if ($confirmed || in_array($phase,['PAID','REFUNDED','REVIEW'],true)) {
                xgpPaySql($db,'DELETE FROM '.$db->getTable('xgp_pay_cancel').' WHERE order_no=?',[$number]);
                $note='本站取消后收到核验结果。'.$note;
            } else {
                $note='本站付款入口已取消，保留原单核对延迟到账。';
            }
        }
        $review=($confirmed||in_array($phase,['REVIEW','REFUNDED'],true))?hash('sha256','opc:'.$number.':'.$phase):null;
        $ttl=in_array($phase,['FAILED','EXPIRED'],true)?0:max(0,$until-$order['created_at']);
        xgpPaySql($db,"UPDATE $terms SET ready_at=?,ttl=?,evidence=?,review_ref=? WHERE order_no=? AND route='opcpay'",
            [$phase==='WAITING' && $order['status']!=='cancelled'?$now:0,$ttl,$note,$review,$number]);
        if ($confirmed) {
            $sku=json_decode($r['sku'],true,8,JSON_THROW_ON_ERROR);
            $test=$phase==='CONFIRMED';
            if (!$trade||!$r['entry_locked']||!xgpOpcMatches($order,$sku)||
                $order['sandbox']||$order['live_test']!==$test||!str_starts_with($r['uid'],$test?'tst_':'ios_')||
                xgpPayProofUsed($db,$number,'',$trade))
                throw new DomainException('付款凭据需人工核对。');
            // Use the same atomic receipt claim. T orders are payment-only:
            // xgpPayIssueInTransaction excludes them from both card and mail writes.
            $paid=xgpPayIssueInTransaction($db,$number,$trade,$sku['cents'],$r['channel'],$review);
            if ($test) {
                if (!$paid['live_test'] || $paid['card_key']!=='') throw new LogicException('实测订单保护异常。');
            } else {
                $matches=$db->getTable('xgp_pay_matches');
                xgpPayMatchRow($db,$number);
                xgpPaySql($db,"UPDATE $matches SET auto_issued=1 WHERE order_no=?",[$number]);
            }
        }
        $pdo->commit();
        if ($phase==='ISSUED') xgpMailAfterCommit($db);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($e instanceof DomainException||($e instanceof PDOException&&(string)$e->getCode()==='23000')) {
            xgpOpcUpdate($db,$r,'REVIEW','交易凭据冲突，未自动发卡，请核对流水。');
            return;
        }
        throw $e;
    }
}

function xgpOpcEntry($db,array $r,array $entry):void {
    $sku=json_decode($r['sku'],true,8,JSON_THROW_ON_ERROR);
    $v=$entry['response']??$entry;
    foreach ([$entry,$v] as $data) {
        if (!is_array($data)||($data['user_id']??$r['uid'])!==$r['uid']||
            ($data['sku_id']??$sku['sku'])!==$sku['sku']||($data['idempotency_key']??$r['order_no'])!==$r['order_no']) {
            xgpOpcUpdate($db,$r,'REVIEW','一人付购买编号或套餐不符，未开放支付。');return;
        }
    }
    if (($v['idempotency_key']??$entry['idempotency_key']??null)!==$r['order_no']) {
        xgpOpcUpdate($db,$r,'UNKNOWN','暂未确认原购买入口，请勿重复下单。');return;
    }
    if (($v['status']??'')==='FAILED'||($entry['status']??'')==='FAILED') {
        // Only a recognized provider code may be shown. No raw messages, links or request bodies.
        $note=match ($v['reason_code']??$entry['reason_code']??'') {
            'NOW_PAY_PRODUCT_NOT_PURCHASABLE'=>'一人付已有不可重购的权益，请到期后再购买或选择其他支付方式。〔NOW_PAY_PRODUCT_NOT_PURCHASABLE〕',
            default=>'一人付未创建付款入口。请核对套餐与当前权益，或选择其他支付方式。'
        };
        xgpOpcUpdate($db,$r,'FAILED',$note);return;
    }
    if (($v['status']??'')==='EXPIRED'||($entry['status']??'')==='EXPIRED') {
        xgpOpcUpdate($db,$r,'EXPIRED','一人付付款入口已过期。');return;
    }
    if (($v['status']??'')!=='READY'||empty($v['charging_option'])) {
        xgpOpcUpdate($db,$r,'UNKNOWN','正在确认已锁定的套餐与金额，暂不展示付款码。',[],30);return;
    }
    if (!is_array($v['charging_option'])||xgpOpcPlan($v['charging_option'])!==$sku) {
        xgpOpcUpdate($db,$r,'REVIEW','平台锁定的套餐或金额与下单时不符，未开放支付。');return;
    }
    $url=xgpOpcLink($v['purchase_url']??null);
    $qr=xgpOpcLink($v['purchase_qr_code']??null);
    if (!$qr&&!$url) {
        xgpOpcUpdate($db,$r,'UNKNOWN','未获得可用的官方付款入口，稍后自动查询。',[],30);return;
    }
    $expires=xgpOpcTime($v['expire_time']??null);
    $deadline=$expires?min((int)$r['deadline'],$expires):(int)$r['deadline'];
    $links=xgpMailSeal('opc:'.$r['order_no'],json_encode([$url,$qr],JSON_THROW_ON_ERROR));
    xgpOpcUpdate($db,$r,'WAITING','等待一人付确认付款，支付后请勿重复付款。',['entry_locked'=>1,'deadline'=>$deadline,'links'=>$links]);
}

function xgpOpcResult($db,array $order):array {
    $r=xgpOpcRow($db,$order['number']);
    $order['opc_status']=$r['phase'];
    if ($r['phase']==='FAILED' && $order['status']==='expired') {
        $order['status']='failed';
        $order['evidence']=str_replace('〔NOW_PAY_PRODUCT_NOT_PURCHASABLE〕','',$order['evidence']);
        if ((int)$r['baseline']>$order['created_at']) {
            $end=gmdate('Y-m-d H:i:s',(int)$r['baseline']+28800);
            $order['evidence']="下单时一人付已有时长权益，有效至 {$end}（北京时间）。有效期内不能续购或换套餐。";
        }
    }
    if ($order['live_test']) $order['opc_valid_until']=(int)($r['valid_until']??0);
    $order['purchase_url']=$order['qr']=''; $order['ready']=false;
    if ($order['status']==='cancelled') $order['evidence']='';
    if ($order['status']==='pending'&&$r['phase']==='WAITING'&&$r['entry_locked']&&$r['links']!==''&&$r['deadline']>time()) {
        [$url,$qr]=json_decode(xgpMailOpen('opc:'.$order['number'],$r['links']),true,4,JSON_THROW_ON_ERROR);
        // Some old orders stored the QR image address in both slots.
        $url=xgpOpcLink($url);
        $order['purchase_url']=xgpOpcImage($url)?'':$url;
        $order['qr']=xgpOpcLink($qr) ?: (xgpOpcImage($url)?$url:'');
        $order['ready']=$order['purchase_url']!==''||$order['qr']!=='';
    }
    return $order;
}

function xgpOpcRefresh($db,string $number):array {
    $t=$db->getTable('xgp_opc_orders');
    $now=time();$lease=bin2hex(random_bytes(16));
    $w=xgpPaySql($db,"UPDATE $t SET lease=?,lease_until=? WHERE order_no=? AND next_at<=? AND lease_until<=?
        AND phase IN ('UNKNOWN','WAITING','PAID') AND deadline>?",[$lease,$now+65,$number,$now,$now,$now-180]);
    if (!$w->rowCount()) return xgpPayOrder($db,$number);
    $r=xgpOpcRow($db,$number);
    try {
        $key=xgpOpcSecret($db,$r['channel']);
        $identity=['user_id'=>$r['uid'],'idempotency_key'=>$number];
        if (!$r['entry_locked']) {
            xgpOpcEntry($db,$r,xgpOpcRequest($key,'purchase/query',$identity));
        } else {
            xgpOpcCheckTrade($db,$r,xgpOpcRequest($key,'transactions/query',$identity),$key);
        }
    } catch (Throwable $e) {
        xgpOpcUpdate($db,$r,$r['phase'],'平台暂时未返回核验结果，稍后自动重试，请勿重复支付。',[],(int)$e->getCode()===429?90:30);
    }
    return xgpPayOrder($db,$number);
}

function xgpOpcCheckTrade($db,array $r,array $tx,#[\SensitiveParameter] string $key):void {
    if (($tx['user_id']??'')!==$r['uid']||($tx['idempotency_key']??'')!==$r['order_no']) {
        xgpOpcUpdate($db,$r,'REVIEW','核验返回的用户或购买编号与原单不符。');return;
    }
    if (($tx['status']??'')==='REFUNDED') {
        xgpOpcUpdate($db,$r,'REFUNDED','一人付已确认退款，未发卡。');return;
    }
    if (($tx['status']??'')!=='PAID') {
        xgpOpcUpdate($db,$r,$r['phase'],'等待平台确认支付状态，请勿重复付款。');return;
    }
    $trade=$tx['trade_no']??'';
    $checked=xgpOpcTime($tx['checked_at']??null);
    $now=time();
    $created=xgpPayOrder($db,$r['order_no'])['created_at'];
    if (!$checked||$checked<$created-120||$checked>$now+120||!is_string($trade)||!preg_match('/\A[0-9A-Za-z_-]{1,64}\z/',$trade)) {
        xgpOpcUpdate($db,$r,'UNKNOWN','支付结果待核对，仍缺少有效的交易凭据。');return;
    }
    $ref=hash('sha256',$trade);
    if ($r['trade_ref']!==null&&!hash_equals($r['trade_ref'],$ref)) {
        xgpOpcUpdate($db,$r,'REVIEW','一人付交易编号已变化，请联系站长核对。');return;
    }
    $changes=['trade_ref'=>$ref];
    if ($r['phase']!=='PAID') $changes['deadline']=max((int)$r['deadline'],$now+900);
    try {
        $access=xgpOpcRequest($key,'access',['user_id'=>$r['uid'],'amount'=>1]);
    } catch(Throwable $e) { $access=[]; }
    $start=xgpOpcTime($access['valid_from']??null);
    $until=xgpOpcTime($access['valid_until']??null);
    if (($access['access_granted']??null)!==true||($access['decision']??'')!=='ALLOW'||
        ($access['user_id']??$r['uid'])!==$r['uid']||(!$start&&!empty($access['valid_from']))||
        $start>$now||!$until||$until<=max((int)$r['baseline'],$now)) {
        xgpOpcUpdate($db,$r,'PAID','已确认付款，等待本次时长权益生效。',$changes,20);return;
    }
    $changes['valid_until']=$until;
    if (str_starts_with($r['order_no'],'T')) {
        xgpOpcUpdate($db,$r,'CONFIRMED','已核对一人付交易与时长权益。管理员实测不发卡、不发送邮件。',$changes,15,$trade);
    } else {
        xgpOpcUpdate($db,$r,'ISSUED','已核对一人付交易与时长权益，已发卡。',$changes,15,$trade);
    }
}

// Share the existing on-demand worker. No scheduler, webhook or resident
// service is added. A late-signal grace period never reopens the payment link.
function xgpOpcWork($db,bool $tick):bool {
    try {
        if (!xgpPaySql($db,'SELECT 1 FROM '.$db->getTable('xgp_pay_watch')." WHERE watch_key='opc:config'")->fetchColumn()) return false;
        $t=$db->getTable('xgp_opc_orders');
        $now=time();
        $rows=xgpPaySql($db,"SELECT order_no,next_at FROM $t WHERE phase IN ('UNKNOWN','WAITING','PAID')
            AND deadline>? ORDER BY lease_until,next_at LIMIT 3",[$now-180])->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) return false;
        if ($tick) foreach ($rows as $r) {
            if ($r['next_at']>$now) break;
            xgpOpcRefresh($db,$r['order_no']);
            break;
        }
        return true;
    } catch (Throwable $e) {
        return false; // Optional, never block reconciliation of an existing method.
    }
}
