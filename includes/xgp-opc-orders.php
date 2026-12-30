<?php
declare(strict_types=1);
require_once __DIR__.'/xgp-payment-dedupe.php';
require_once __DIR__.'/xgp-card-meta.php';

// Server-owned identity and purchase numbers. No mailbox address is sent to the provider.
final class XgpOpcActiveDuration extends InvalidArgumentException {}

function xgpOpcRow($db,string $number):array {
    $r=xgpPaySql($db,'SELECT * FROM '.$db->getTable('xgp_opc_orders').' WHERE order_no=?',[$number])->fetch(PDO::FETCH_ASSOC);
    if (!$r) throw new RuntimeException('一人付订单缺少核对资料。');
    return $r;
}

// Only new production orders receive an extended polling window. An older
// order can acquire diagnostics on manual review, never an automatic extension.
function xgpOpcRecoveryEnsure($db):void {
    if (xgpCardMetaTableExists($db,'xgp_opc_recovery')) return;
    if ($db->getPdo()->inTransaction()) throw new LogicException('请在事务外初始化一人付核验记录。');
    $t=$db->getTable('xgp_opc_recovery');
    $end=xgpMailSqlite($db)?'':' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
    $db->getPdo()->exec("CREATE TABLE IF NOT EXISTS $t (
        order_no CHAR(32) PRIMARY KEY, until_at BIGINT NOT NULL DEFAULT 0,
        admin_after BIGINT NOT NULL DEFAULT 0, history TEXT NOT NULL
    )$end");
}

function xgpOpcRecoveryRow($db,string $number):array {
    if (!xgpCardMetaTableExists($db,'xgp_opc_recovery')) return [];
    return xgpPaySql($db,'SELECT * FROM '.$db->getTable('xgp_opc_recovery').' WHERE order_no=?',[$number])
        ->fetch(PDO::FETCH_ASSOC)?:[];
}

function xgpOpcWindow(array $r,array $rec):int {
    $deadline=(int)$r['deadline'];
    return max($deadline+180,min($deadline+3600,(int)($rec['until_at']??0)));
}

function xgpOpcPolling($db):array {
    $join='';$window='p.deadline+180>(?+0)';$now=time();$params=[$now];
    if (xgpCardMetaTableExists($db,'xgp_opc_recovery')) {
        $join=' LEFT JOIN '.$db->getTable('xgp_opc_recovery').' r ON r.order_no=p.order_no';
        $window.=' OR (r.until_at>? AND p.deadline+3600>(?+0))';
        $params[]=$now;$params[]=$now;
    }
    return [$db->getTable('xgp_opc_orders')." p$join WHERE p.phase IN ('UNKNOWN','WAITING','PAID') AND ($window)",$params];
}

function xgpOpcOutstanding($db):bool {
    [$scope,$params]=xgpOpcPolling($db);
    return (bool)xgpPaySql($db,"SELECT 1 FROM $scope LIMIT 1",$params)->fetchColumn();
}

// The replacement request stays associated even after a mailbox transfer.
// Card deletion retains only an opaque spent-request digest.
function xgpOpcReplaced($db,string $number):bool {
    $id=substr(hash('sha256','manual-replace-v1:'.$number),0,32);
    if (xgpCardMetaTableExists($db,'xgp_card_grants') && xgpPaySql($db,
        'SELECT 1 FROM '.$db->getTable('xgp_card_grants').' WHERE request_id=?',[$id])->fetchColumn()) return true;
    return xgpPaymentDedupeExists($db) && xgpPaymentDedupeHas($db,[xgpPaymentDedupeDigest('grant',0,hash('sha256',$id))]);
}

// Check the original recipient, plan, grant and outbox again inside settlement.
// A matching independent manual grant is ambiguous, never issue a second card.
function xgpOpcIssueBlock($db,array $r,array $order):string {
    $number=$r['order_no'];
    if (xgpOpcReplaced($db,$number)) return '已手动补发，原单不再发卡。';
    $o=$db->getTable('xgp_pay_orders');$m=$db->getTable('xgp_mail_orders');
    $b=$db->getTable('xgp_mail_buyers');$jobs=$db->getTable('xgp_mail_jobs');
    $buyer=xgpPaySql($db,"SELECT m.buyer FROM $o o JOIN $m m ON m.order_no=o.order_no
        JOIN $b b ON b.buyer=m.buyer WHERE o.order_no=? AND o.channel=? AND o.plan_id>0 AND o.sandbox=0
        AND o.card_id IS NULL AND o.card_hash IS NULL AND o.paid_at IS NULL AND o.trade_no IS NULL
        AND b.verified_at>0 AND NOT EXISTS (SELECT 1 FROM $jobs WHERE job=?)",
        [$number,$r['channel'],hash('sha256','card:'.$number)])->fetchColumn();
    if (!$buyer || !hash_equals('ios_'.substr(hash_hmac('sha256',$buyer,xgpMailKey('opc-user')),0,44),$r['uid']))
        return '原订单邮箱、发卡或发信记录异常，已拦截补发。';
    if (xgpCardMetaTableExists($db,'xgp_card_grants')) {
        $g=$db->getTable('xgp_card_grants');
        if (xgpPaySql($db,"SELECT 1 FROM $g g JOIN $o o ON o.plan_id=g.plan_id
            WHERE o.order_no=? AND g.buyer=? AND g.issued_at>=? LIMIT 1",
            [$number,$buyer,date('Y-m-d H:i:s',$order['created_at'])])->fetchColumn())
            return '下单后相同邮箱已手动发放相同套餐，请先核对手动发卡记录。';
    }
    return '';
}

function xgpOpcFaultDetail(Throwable $e):string {
    if ($e instanceof XgpOpcFault) return $e->diagnostic;
    if ($e instanceof PDOException) return '本地数据库写入未完成';
    if ($e instanceof JsonException) return '订单数据格式异常';
    $code=(int)$e->getCode();
    if ($code>=400 && $code<=599) return 'HTTP '.$code.' · 核验接口未成功返回';
    return $e instanceof InvalidArgumentException?'项目配置、接口参数或响应校验失败':'本地处理失败，请检查站点错误日志';
}

// Only allow fixed labels and local messages. Repeated polling failures are
// coalesced and bounded; credentials, payment URLs and bodies are never logged.
function xgpOpcRecord($db,array $r,string $detail,int $next,int $delay=0):void {
    $rec=xgpOpcRecoveryRow($db,$r['order_no']);
    if (!$rec) return;
    $now=time();
    $events=json_decode($rec['history'],true);
    if (!is_array($events)) $events=[];
    $source=$r['_via']??'自动查单';
    $stage=$r['_stage']??'交易核验';
    $event=['at'=>$now,'source'=>$source,'stage'=>$stage,'detail'=>$detail,'retry_at'=>$next,'count'=>1];
    if ($events && ($events[0]['source']??'')===$source && ($events[0]['stage']??'')===$stage &&
        ($events[0]['detail']??'')===$detail && $source!=='管理员核验') {
        $previous=array_shift($events);
        $event['count']=1+(int)($previous['count']??1);
        $event['first_at']=$previous['first_at']??$previous['at'];
    }
    array_unshift($events,$event);
    $adminAfter=max((int)$rec['admin_after'],$source==='管理员核验'?$now+15:0,$delay>=90?$now+$delay:0);
    xgpPaySql($db,'UPDATE '.$db->getTable('xgp_opc_recovery').' SET history=?,admin_after=? WHERE order_no=?',
        [json_encode(array_slice($events,0,24),JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),$adminAfter,$r['order_no']]);
}

function xgpOpcArchived($db,string $number):bool {
    return xgpCardMetaTableExists($db,'xgp_pay_archive') && (bool)xgpPaySql($db,
        'SELECT 1 FROM '.$db->getTable('xgp_pay_archive').' WHERE order_no=? AND (archived_at IS NOT NULL OR reissued_at IS NOT NULL)',
        [$number])->fetchColumn();
}

function xgpOpcRecoveryInfo($db,array $order):array {
    $number=$order['number'];$now=time();
    $r=xgpOpcRow($db,$number);
    $rec=xgpOpcRecoveryRow($db,$number);
    $until=xgpOpcWindow($r,$rec);
    $phase=$r['phase'];
    $open=in_array($phase,['WAITING','UNKNOWN','PAID'],true) && !$order['paid_at'] && $order['review_ref']==='';
    $protected=$open && xgpOpcReplaced($db,$number);
    $busy=(int)$r['lease_until']>$now;
    $allowed=$open && !$protected && !$busy && !$order['live_test'] && !$order['sandbox'] &&
        $order['status']!=='cancelled' && $order['channel']===$r['channel'] && !xgpOpcArchived($db,$number);
    $next=$open && !$protected && $until>$now && (int)$r['next_at']<$until ? max(1,(int)$r['next_at']) : 0;
    $checkAfter=(int)($rec['admin_after']??0);
    $status=match(true) {
        $protected=>'已手动补发，原单不再发卡。',
        !$open=>'',
        $busy=>'正在核验，请勿重复操作。',
        $phase==='PAID' && !$next=>'平台已确认付款，权益仍待核实。自动查询已结束。',
        $phase==='PAID'=>'平台已确认付款，等待权益生效。',
        $next && $now>=(int)$r['deadline']=>'付款入口已关闭，仍在核对延迟到账。',
        !$next && $now>=(int)$r['deadline']=>'自动查询已结束，尚未确认到账。',
        default=>''
    };
    return ['protected'=>$protected,'phase'=>$phase,'status'=>$status,'can_check'=>$allowed && $checkAfter<=$now,
        'can_reissue'=>$allowed && $order['status']==='expired' && $r['entry_locked'] && ($order['can_reissue']??true),
        'until_at'=>$open && !$protected?$until:0,'next_at'=>$next,'history'=>json_decode($rec['history']??'[]',true)?:[]];
}

// A separate authenticated admin operation. Reuse the shared receipt lock,
// action journal, frozen order and transactional mail/commission pipeline.
function xgpOpcReissue($db,string $number,string $stamp,string $actor,string $tradeNo,string $reason,int $paidCents):void {
    require_once __DIR__.'/xgp-order-actions.php';
    xgpPayAdminAction($db,$number,'opc_reissue',$stamp,$actor,$tradeNo,'',$reason,$paidCents);
}

function xgpOpcManualReceipt($db,array $order,string $trade,string $reason,int $amount):array {
    if (!$db->getPdo()->inTransaction()) throw new LogicException('必须在订单事务中补发。');
    $n=$order['number'];$now=time();
    $opc=$db->getTable('xgp_opc_orders');$terms=$db->getTable('xgp_pay_terms');
    $lock=xgpMailSqlite($db)?'':' FOR UPDATE';
    $r=xgpPaySql($db,"SELECT * FROM $opc WHERE order_no=?$lock",[$n])->fetch(PDO::FETCH_ASSOC);
    if (!$r || $order['route']!=='opcpay' || $order['sandbox'] || $order['live_test'] || !$order['can_reissue'] ||
        $order['status']!=='expired' || $order['review_ref']!=='' || $order['channel']!==$r['channel'] ||
        !$r['entry_locked'] || $r['lease_until']>$now || $r['deadline']>$now ||
        !in_array($r['phase'],['UNKNOWN','WAITING','PAID'],true))
        throw new InvalidArgumentException('仅可补发已超时、未发卡且无核验冲突的一人付正式订单。');
    $sku=json_decode($r['sku'],true,8,JSON_THROW_ON_ERROR);
    if ($amount!==$order['cents'] || !xgpOpcMatches($order,$sku))
        throw new InvalidArgumentException('套餐或实收金额与原单不符，未补发。');
    if (!preg_match('/\A[0-9A-Za-z_-]{12,64}\z/',$trade) || !preg_match('/[1-9A-Za-z]/',$trade) ||
        xgpPaySql($db,'SELECT 1 FROM '.$db->getTable('xgp_pay_orders').' WHERE order_no=?',[strtoupper($trade)])->fetchColumn())
        throw new InvalidArgumentException('请填写平台真实交易号，不能填写本站订单号。');
    if (!preg_match('/\A[^\p{Cc}<>]{1,160}\z/u',$reason) || preg_match('/(?:@|https?:\/\/|'.preg_quote($trade,'/').')/i',$reason))
        throw new InvalidArgumentException('请填写 1 至 160 字的核实原因，勿填写邮箱、链接或交易号。');
    $block=xgpOpcIssueBlock($db,$r,$order);
    if ($block!=='') throw new InvalidArgumentException($block);
    $ref=hash('sha256',$trade);
    if (($r['trade_ref']!==null && !hash_equals($r['trade_ref'],$ref)) || xgpPayProofUsed($db,$n,'',$trade))
        throw new InvalidArgumentException('交易号已被使用或与原核验结果不符，未补发。');
    $claim=xgpPaySql($db,"UPDATE $opc SET phase='ISSUED',links='',trade_ref=?,lease='',lease_until=0,next_at=0
        WHERE order_no=? AND phase=? AND lease_until<=?",[$ref,$n,$r['phase'],$now]);
    if (!$claim->rowCount()) throw new InvalidArgumentException('订单已变化，请刷新。');
    $review=hash('sha256','opc:manual:'.$n.':'.$ref);
    $note='管理员已核实到账，已按原订单补发。';
    $mark=xgpPaySql($db,"UPDATE $terms SET review_ref=?,ready_at=0,evidence=? WHERE order_no=? AND route='opcpay' AND review_ref IS NULL",
        [$review,$note,$n]);
    if (!$mark->rowCount()) throw new InvalidArgumentException('订单核对状态已变化。');
    $log=$db->getTable('xgp_opc_recovery');
    if (!xgpOpcRecoveryRow($db,$n)) xgpPaySql($db,"INSERT INTO $log(order_no,history) VALUES (?,'[]')",[$n]);
    $r['_via']='管理员补发';$r['_stage']='人工核实到账';
    xgpOpcRecord($db,$r,$note,0);
    $paid=xgpPayIssueInTransaction($db,$n,$trade,$amount,$order['channel'],$review);
    if ($paid['card_key']==='') throw new RuntimeException('原单补发未完成。');
    return [null,hash('sha256','trade:'.$order['channel'].':'.$trade)];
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
        if (!$prior || $prior['live_test']!==$liveTest || (!$liveTest &&
            !xgpPaySql($db,'SELECT 1 FROM '.$db->getTable('xgp_mail_orders').' WHERE order_no=? AND buyer=?',[$existing,$who])->fetchColumn()) ||
            ($liveTest &&
            json_decode(xgpOpcRow($db,$existing)['sku'],true,8,JSON_THROW_ON_ERROR)!==$sku))
            throw new InvalidArgumentException('此次请求已处理，请查看原订单。');
        return $prior;
    }
    xgpOpcRecoveryEnsure($db);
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
        $recTable=$db->getTable('xgp_opc_recovery');
        $blocking=xgpPaySql($db,"SELECT p.order_no,p.deadline FROM $t p LEFT JOIN $recTable a ON a.order_no=p.order_no
            WHERE p.uid=? AND (p.request_hash=? OR (p.phase IN ('UNKNOWN','WAITING','PAID') AND p.deadline>?)
            OR (p.phase='PAID' AND a.until_at>? AND p.deadline+3600>(?+0))) ORDER BY p.deadline DESC LIMIT 1",
            [$uid,$req,$now-180,$now,$now])->fetch(PDO::FETCH_ASSOC);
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
        $recovery=$db->getTable('xgp_opc_recovery');
        xgpPaySql($db,"INSERT INTO $recovery(order_no,until_at,history) VALUES (?,?,'[]')",[$number,$liveTest?0:$now+4500]);
        $pdo->commit();
    } catch (Throwable $e) {if ($pdo->inTransaction()) $pdo->rollBack(); throw $e;}
    // Only this branch may create a purchase. Ambiguous replies are recovered by query, never by re-creating.
    $r=xgpOpcRow($db,$number);
    $r['_stage']='创建购买入口';$r['_via']='首次请求';
    try {
        $entry=xgpOpcRequest($key,'purchase',xgpOpcPurchaseBody($uid,$number,$sku));
        xgpOpcEntry($db,$r,$entry);
    } catch (Throwable $e) {
        $r['_detail']=xgpOpcFaultDetail($e);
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
            if (xgpCardMetaTableExists($db,'xgp_opc_recovery')) {
                xgpPaySql($db,'UPDATE '.$db->getTable('xgp_opc_recovery').' SET until_at=0 WHERE order_no=?',[$number]);
            }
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
    $rec=xgpOpcRecoveryRow($db,$number);
    $end=xgpOpcWindow(['deadline'=>$until],$rec);
    // Leave the original payment TTL untouched during recovery. Use progressively
    // longer intervals and stop polling after the deadline without reopening QR.
    $late=$now-$until;
    $pause=$late<180?$delay:max($delay,match(true) {
        $late<600=>120, $late<1800=>300, default=>600
    });
    $next=$now+$pause;
    $set=['phase'=>$phase,'next_at'=>$done?0:$next,'lease'=>'','lease_until'=>0];
    $set+=array_intersect_key($changes,array_flip(['deadline','entry_locked','links','trade_ref','valid_until']));
    if ($phase!=='WAITING' || $late>=0) $set['links']='';
    $pdo->beginTransaction();
    try {
        if ($trade!==null || isset($changes['trade_ref'])) xgpPayEnsureWatch($db,'receipts');
        $sql=implode('=?,',array_keys($set)).'=?';
        $won=xgpPaySql($db,"UPDATE $t SET $sql WHERE order_no=? AND lease=? AND lease<>'' AND phase IN ('UNKNOWN','WAITING','PAID')",
            [...array_values($set),$number,$r['lease']]);
        if (!$won->rowCount()) { $pdo->rollBack(); return; }
        if (!$done && $rec && (int)$rec['until_at']>$until+3600) {
            xgpPaySql($db,'UPDATE '.$db->getTable('xgp_opc_recovery').' SET until_at=? WHERE order_no=?',[$until+3600,$number]);
        }
        if (isset($changes['trade_ref']) && xgpPaymentDedupeExists($db)
            && xgpPaymentDedupeHas($db,[xgpPaymentDedupeDigest('trade',0,$changes['trade_ref'])])) {
            throw new DomainException('付款凭据需人工核对。');
        }
        $order=xgpPayOrder($db,$number);
        if (!$order||$order['route']!=='opcpay'||$order['channel']!==$r['channel']||
            $order['paid_at']||$order['review_ref']!=='') throw new RuntimeException('订单状态已更新。');
        if ($confirmed && !$order['live_test']) {
            $block=xgpOpcIssueBlock($db,$r,$order);
            if ($block!=='' || xgpOpcArchived($db,$number)) throw new DomainException($block?:'原单已归档或补发。');
        }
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
            [$phase==='WAITING' && $late<0 && $order['status']!=='cancelled'?$now:0,$ttl,$note,$review,$number]);
        xgpOpcRecord($db,$r,$r['_detail']??$note,$done || $next>=$end?0:$next,$delay);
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
            if ($phase==='REVIEW') throw $e;
            $r['_detail']=$block??'交易凭据冲突，已拦截发卡。';
            if ($r['_detail']==='') $r['_detail']='交易凭据冲突，已拦截发卡。';
            $r['_stage']='本站发卡';
            xgpOpcUpdate($db,$r,'REVIEW','交易凭据或发卡记录冲突，未自动发卡，请联系站长。');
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
    if ($order['status']==='expired' && in_array($r['phase'],['UNKNOWN','WAITING','PAID'],true)) {
        $order['evidence']=xgpOpcRecoveryInfo($db,$order)['status']?:$order['evidence'];
    }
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

// A recheck only reads the original purchase, transaction and access. No
// purchase creation, consumption, or renewal of the checkout is permitted.
function xgpOpcRecheck($db,string $number):array {
    $order=xgpPayOrder($db,$number);
    if (!$order || $order['route']!=='opcpay') throw new InvalidArgumentException('当前订单不支持一人付核验。');
    $result=xgpOpcRefresh($db,$number,true);
    $result['opc_status']=xgpOpcRow($db,$number)['phase'];
    return $result;
}

function xgpOpcRefresh($db,string $number,bool $admin=false):array {
    $t=$db->getTable('xgp_opc_orders');
    $history=$db->getTable('xgp_opc_recovery');
    $pdo=$db->getPdo();
    $lock=xgpMailSqlite($db)?'':' FOR UPDATE';
    $now=time();$lease=bin2hex(random_bytes(16));
    xgpOpcRecoveryEnsure($db);
    $pdo->beginTransaction();
    try {
        $r=xgpPaySql($db,"SELECT * FROM $t WHERE order_no=?$lock",[$number])->fetch(PDO::FETCH_ASSOC);
        $order=xgpPayOrder($db,$number);
        if (!$r || !$order || $order['route']!=='opcpay') throw new InvalidArgumentException('没有可核验的一人付订单。');
        $rec=xgpOpcRecoveryRow($db,$number);
        $eligible=$admin ? !$order['live_test'] && !$order['sandbox'] && $order['status']!=='cancelled'
                && (int)($rec['admin_after']??0)<=$now
            : (int)$r['next_at']<=$now && xgpOpcWindow($r,$rec)>$now;
        if (!$eligible || $r['lease_until']>$now || $order['paid_at'] || $order['review_ref']!=='' ||
            $r['channel']!==$order['channel'] || !in_array($r['phase'],['UNKNOWN','WAITING','PAID'],true) ||
            xgpOpcReplaced($db,$number) || xgpOpcArchived($db,$number)) {
            $pdo->rollBack();
            if ($admin) throw new InvalidArgumentException('订单已处理、正在核验或暂不可重试，请刷新后查看。');
            return $order;
        }
        $w=xgpPaySql($db,"UPDATE $t SET lease=?,lease_until=? WHERE order_no=? AND lease_until<=? AND phase=?",
            [$lease,$now+65,$number,$now,$r['phase']]);
        if (!$w->rowCount()) throw new InvalidArgumentException('核验状态已变化，请刷新。');
        if (!$rec) xgpPaySql($db,"INSERT INTO $history(order_no,history) VALUES (?,'[]')",[$number]);
        $r['lease']=$lease;
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack();throw $e; }
    $r['_via']=$admin?'管理员核验':($r['deadline']<=$now?'延迟查单':'自动查单');
    $r['_stage']='项目配置';
    try {
        $key=xgpOpcSecret($db,$r['channel']);
        $identity=['user_id'=>$r['uid'],'idempotency_key'=>$number];
        if (!$r['entry_locked']) {
            $r['_stage']='核对购买入口';
            $data=xgpOpcRequest($key,'purchase/query',$identity);
            xgpOpcEntry($db,$r,$data);
        } else {
            $r['_stage']='查询交易';
            $data=xgpOpcRequest($key,'transactions/query',$identity);
            xgpOpcCheckTrade($db,$r,$data,$key);
        }
    } catch (Throwable $e) {
        $r['_detail']=xgpOpcFaultDetail($e);
        if ($e instanceof PDOException) $r['_stage']='本站订单处理';
        xgpOpcUpdate($db,$r,$r['phase'],'平台暂时未返回核验结果，请勿重复支付。',[],(int)$e->getCode()===429?90:30);
    }
    return xgpPayOrder($db,$number);
}

// Some provider versions include the locked SKU or the paid amount.
function xgpOpcTradeMatches(array $tx,array $sku):bool {
    if ((isset($tx['sku_id']) && $tx['sku_id']!==$sku['sku']) ||
        (isset($tx['currency']) && $tx['currency']!=='CNY') ||
        (isset($tx['charging_option']) && (!is_array($tx['charging_option']) || xgpOpcPlan($tx['charging_option'])!==$sku))) return false;
    foreach (['paid_amount','total_amount','price'] as $field) {
        if (!array_key_exists($field,$tx)) continue;
        $value=$tx[$field];
        if ((!is_string($value) && !is_int($value)) || !preg_match('/\A(\d{1,8})(?:\.(\d{1,2})0*)?\z/',(string)$value,$m)
            || (int)($m[1].str_pad($m[2]??'',2,'0'))!==$sku['cents']) return false;
    }
    return true;
}

function xgpOpcCheckTrade($db,array $r,array $tx,#[\SensitiveParameter] string $key):void {
    if (($tx['user_id']??'')!==$r['uid']||($tx['idempotency_key']??'')!==$r['order_no']) {
        xgpOpcUpdate($db,$r,'REVIEW','核验返回的用户或购买编号与原单不符。');return;
    }
    if (($tx['status']??'')==='REFUNDED') {
        xgpOpcUpdate($db,$r,'REFUNDED','一人付已确认退款，未发卡。');return;
    }
    if (($tx['status']??'')!=='PAID') {
        $r['_detail']=match($tx['status']??null) {
            'PENDING'=>'平台未确认付款（PENDING）',
            'UNKNOWN'=>'平台暂时无法确定交易状态（UNKNOWN）',
            'CLOSED','EXPIRED'=>'平台返回交易已关闭或到期，继续核对延迟到账',
            default=>'未取得可确认的交易状态'
        };
        xgpOpcUpdate($db,$r,$r['phase'],'等待平台确认支付状态，请勿重复付款。');return;
    }
    $sku=json_decode($r['sku'],true,8,JSON_THROW_ON_ERROR);
    if (!xgpOpcTradeMatches($tx,$sku)) {
        xgpOpcUpdate($db,$r,'REVIEW','交易返回的套餐或实收金额与原单不符，已停止发卡。');return;
    }
    $trade=$tx['trade_no']??'';
    $checked=xgpOpcTime($tx['checked_at']??null);
    $now=time();
    $created=xgpPayOrder($db,$r['order_no'])['created_at'];
    if (!$checked||$checked<$created-120||$checked>$now+120||!is_string($trade)||!preg_match('/\A[0-9A-Za-z_-]{1,64}\z/',$trade)) {
        $r['_detail']=!$checked || $checked<$created-120 || $checked>$now+120
            ?'交易核验时间缺失或超出允许范围':'平台交易号缺失或格式异常';
        xgpOpcUpdate($db,$r,$r['trade_ref']===null?'UNKNOWN':'PAID','支付结果待核对，仍缺少有效的交易凭据。');return;
    }
    $ref=hash('sha256',$trade);
    if ($r['trade_ref']!==null&&!hash_equals($r['trade_ref'],$ref)) {
        xgpOpcUpdate($db,$r,'REVIEW','一人付交易编号已变化，请联系站长核对。');return;
    }
    $changes=['trade_ref'=>$ref];
    if ($r['phase']!=='PAID' && (int)$r['deadline']>$now) $changes['deadline']=max((int)$r['deadline'],$now+900);
    $r['_stage']='查询时长权益';
    try {
        $access=xgpOpcRequest($key,'access',['user_id'=>$r['uid'],'amount'=>1]);
    } catch(Throwable $e) {
        $r['_detail']='已确认交易，'.xgpOpcFaultDetail($e);
        xgpOpcUpdate($db,$r,'PAID','已确认付款，等待本次时长权益生效。',$changes,(int)$e->getCode()===429?90:30);return;
    }
    if (($access['user_id']??$r['uid'])!==$r['uid'] || ($access['sku_id']??$sku['sku'])!==$sku['sku']) {
        xgpOpcUpdate($db,$r,'REVIEW','平台权益与购买用户或套餐不符，未自动发卡。',$changes);return;
    }
    $start=xgpOpcTime($access['valid_from']??null);
    $until=xgpOpcTime($access['valid_until']??null);
    if (($access['access_granted']??null)!==true||($access['decision']??'')!=='ALLOW'||
        ($access['user_id']??$r['uid'])!==$r['uid']||(!$start&&!empty($access['valid_from']))||
        $start>$now||!$until||$until<=max((int)$r['baseline'],$now)) {
        $r['_detail']=($access['access_granted']??null)!==true || ($access['decision']??'')!=='ALLOW'
            ?'已确认交易，平台尚未授予权益':'已确认交易，权益起止时间无效或尚未更新';
        xgpOpcUpdate($db,$r,'PAID','已确认付款，等待本次时长权益生效。',$changes,20);return;
    }
    $r['_stage']='确认交易与权益';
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
        [$scope,$params]=xgpOpcPolling($db);
        $now=time();
        $offset=0;
        do {
            // Skip protected orders without starving the next eligible one.
            $rows=xgpPaySql($db,"SELECT p.order_no,p.next_at,p.lease_until FROM $scope
                ORDER BY p.lease_until,p.next_at,p.order_no LIMIT 16 OFFSET $offset",$params)->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $r) {
                if (xgpOpcReplaced($db,$r['order_no']) || xgpOpcArchived($db,$r['order_no'])) continue;
                if (!$tick) return true;
                if ($r['next_at']>$now || $r['lease_until']>$now) {
                    $waiting=true;
                    continue;
                }
                xgpOpcRefresh($db,$r['order_no']);
                return true;
            }
            $offset+=16;
        } while (count($rows)===16);
        return !empty($waiting);
    } catch (Throwable $e) {
        return false; // Optional, never block reconciliation of an existing method.
    }
}
