<?php
declare(strict_types=1);
require_once __DIR__.'/xgp-payment-dedupe.php';

/** Monetary inputs are always integer fen. Each transfer route has its own matching rules. */
function xgpPayOptions(array $cfg, string $route): array
{
    $fields = ['timeout'=>[60,1800,300],'step_cents'=>[1,10,1],'max_cents'=>[0,100,10],'interval'=>[5,60,10]];
    $options = [];
    foreach ($fields as $field=>[$min,$max,$default]) {
        $value = ($route==='alipay' && $field!=='timeout') ? $default : ($cfg[$field] ?? $default);
        if ((!is_int($value) && !is_string($value)) || !preg_match('/\A[0-9]{1,4}\z/',(string)$value)
            || (int)$value<$min || (int)$value>$max || ($field==='timeout' && (int)$value%60!==0)) {
            throw new InvalidArgumentException('请检查订单有效期（1–30 整分钟）、查询间隔（5–60 秒）和金额调整范围。');
        }
        $options[$field] = (int)$value;
    }
    if ($route==='alipay') return $options + ['pay_qr'=>''];
    $qr = $cfg['pay_qr'] ?? '';
    $collection = $cfg['collection'] ?? 'fixed';
    $strategy = $cfg['distinguish'] ?? ($route==='balance' ? 'increment' : 'legacy');
    if (!in_array($collection,['fixed','personal','scan'],true)
        || !in_array($strategy,['increment','decrement','memo','legacy'],true)) {
        throw new InvalidArgumentException('请选择有效的收款方式和订单区分方式。');
    }
    if ($route==='balance' && !in_array($strategy,['increment','decrement'],true)) {
        throw new InvalidArgumentException('余额模式无法读取备注，请使用金额递增或递减。');
    }
    if ($collection!=='fixed' && (($cfg['env'] ?? '')!=='production' || !is_string($cfg['seller_id'] ?? null)
        || !preg_match('/^[0-9]{16}$/D',$cfg['seller_id']))) {
        throw new InvalidArgumentException('动态转账仅限正式环境，请填写当前收款账户的 16 位支付宝 PID。');
    }
    if ($options['interval'] >= $options['timeout']) {
        throw new InvalidArgumentException('查询间隔必须短于支付时限，否则超时前无法自动查账。');
    }
    if (!is_string($qr) || (($collection==='fixed' || trim($qr)!=='')
        && !preg_match('~\Ahttps://qr\.alipay\.com/[A-Za-z0-9_-]{5,256}/?\z~D',trim($qr)))) {
        throw new InvalidArgumentException('请填写支付宝收款码中的 https://qr.alipay.com/… 链接，不是图片地址。');
    }
    return $options + ['pay_qr'=>trim($qr),'collection'=>$collection,'distinguish'=>$strategy];
}

// Never cast an identifier to a number. Its wire format is a decimal string.
function xgpPayIsOrderId(string $value): bool
{
    return preg_match('/^[1-9][0-9]{7,9}$/D',$value)===1;
}

// The existing column is CHAR(12) ASCII. I* holds the original verbatim code;
// C* is a legacy Chinese memo. N* freezes the strategy plus the numeric order ID.
// Resolve old orders from their stored version, never from today's settings.
function xgpPayMemo(string $marker, string $number): string
{
    if (str_starts_with($marker,'N')) {
        if (!preg_match('/^N[ASMD]([0-9]{10})$/D',$marker,$parts)
            || !xgpPayIsOrderId($id=ltrim($parts[1],'0'))) {
            throw new RuntimeException('订单数字 ID 无效。');
        }
        return $id;
    }
    if (!str_starts_with($marker,'C')) return $marker;
    if (!preg_match('/^C[ASMD]([A-F0-9]{10})$/D',$marker,$parts)) {
        throw new RuntimeException('订单备注标识无效。');
    }
    $digits=base_convert($parts[1],16,10);
    if (strlen($digits)>12) throw new RuntimeException('订单备注编号超出范围。');
    return (str_starts_with($number,'T') ? '实付测试' : '软件源授权').str_pad($digits,12,'0',STR_PAD_LEFT);
}

function xgpPayNewMarker(string $rule, ?string $orderId): string
{
    $letter=match ($rule) {
        'legacy'=>'S','memo'=>'M','increment'=>'A','decrement'=>'D',
    };
    if ($orderId===null) return 'I'.$letter.strtoupper(bin2hex(random_bytes(5)));
    if (!xgpPayIsOrderId($orderId)) throw new RuntimeException('无法分配订单数字 ID。');
    return 'N'.$letter.str_pad($orderId,10,'0',STR_PAD_LEFT);
}

// Pure balance orders deliberately have no ledger marker. For display only,
// recover their prefilled note from the frozen QR, never from the current PID.
function xgpPayBalanceMemo(string $qr, string $number): string
{
    if (!str_starts_with($qr,'https://ds.alipay.com/?from=pc&')) return '';
    if (str_contains($qr,'&memo=')) {
        $text=rawurldecode(explode('&memo=',$qr,2)[1]);
    } elseif (str_contains($qr,'&biz_data=')) {
        $data=json_decode(explode('&biz_data=',$qr,2)[1],true,4);
        $text=$data['m'] ?? '';
    } else return '';
    if (is_string($text) && xgpPayIsOrderId($text)) return $text;
    $prefix=str_starts_with($number,'T') ? '实付测试' : '软件源授权';
    return is_string($text) && preg_match('/^'.$prefix.'[0-9]{12}$/D',$text) ? $text : '';
}

// Client hints only. Neither a generated URL nor a return to the checkout
// confirms payment. No buyer-controlled host, redirect, amount or description.
function xgpPayTransferQr(array $options,string $pid,int $cents,string $memo): string
{
    $method=$options['collection'];
    if ($method==='fixed') return $options['pay_qr'];
    if (!preg_match('/^[0-9]{16}$/D',$pid) || $cents<=0 || $cents>99999999
        || (!xgpPayIsOrderId($memo) && !preg_match('/^(?:I[ASMD][A-F0-9]{10}|(?:软件源授权|实付测试)[0-9]{12})$/D',$memo))) {
        throw new InvalidArgumentException('收款账户、金额或订单标识无效。');
    }
    $amount=xgpPayMoney($cents);
    // The QR encodes the destination itself, not the browser's app launcher.
    // The reference image endpoint already decoded the query parameter once:
    // biz_data is compact JSON here, not a percent-encoded URL inside another URL.
    $base='https://ds.alipay.com/?from=pc&';
    return $base.match ($method) {
        'personal'=>'appId=20000116&actionType=toAccount&goBack=NO&amount='.$amount.'&userId='.$pid.'&memo='.rawurlencode($memo),
        'scan'=>'appId=20000123&actionType=scan&biz_data='.json_encode(
            ['s'=>'money','u'=>$pid,'a'=>$amount,'m'=>$memo],JSON_THROW_ON_ERROR),
        default=>throw new InvalidArgumentException('请选择个人转账或扫码转账。'),
    };
}

function xgpPayAmountMarker(string $marker): bool
{
    return preg_match('/^(?:[IC][AD][0-9A-F]{10}|N[AD][0-9]{10})$/D',$marker)===1;
}

function xgpPayEnsureWatch($db, string $key): void
{
    $watch = $db->getTable('xgp_pay_watch');
    $suffix = $db->getPdo()->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'
        ? 'ON CONFLICT(watch_key) DO UPDATE SET watch_key=excluded.watch_key'
        : 'ON DUPLICATE KEY UPDATE watch_key=watch_key';
    xgpPaySql($db,"INSERT INTO $watch (watch_key) VALUES (?) $suffix",[$key]);
}

// Lock in a fixed order before reading or allocating any amounts.
function xgpPayLockRecipient($db, string $recipient, string $channel): void
{
    xgpPayEnsureWatch($db,'r:'.$recipient);
    xgpPayEnsureWatch($db,'c:'.$channel);
}

function xgpPayFreezeTerms($db, string $number, string $route, string $recipient, array $options, string $pid=''): void
{
    $orders = $db->getTable('xgp_pay_orders');
    $terms = $db->getTable('xgp_pay_terms');
    $row = xgpPaySql($db,"SELECT channel,cents,created_at,sandbox FROM $orders WHERE order_no=?",[$number])->fetch(PDO::FETCH_ASSOC);
    $base = (int)$row['cents'];
    $marker = '';
    if ($route!=='alipay') {
        // Expiry stops polling immediately. Keep a short reuse buffer for late payments.
        $now = (int)$row['created_at'];
        $strategy=$options['distinguish'];
        $offset=match ($strategy) {
            'decrement'=>-$options['max_cents'],'memo'=>0,default=>$options['max_cents'],
        };
        $lower=max(1,$base+min(0,$offset));
        $upper=min(99999999,$base+max(0,$offset));
        // Unknown PIDs cannot establish that two apps use different accounts.
        $used = xgpPaySql($db,"SELECT o.cents,t.marker FROM $orders o JOIN $terms t ON o.order_no=t.order_no
            WHERE o.sandbox=? AND (t.recipient=? OR SUBSTR(t.recipient,1,1)='u' OR (?+0)=1)
            AND t.route<>'alipay' AND o.created_at>? AND o.created_at+t.ttl>(?+0) AND o.cents BETWEEN ? AND ?",
            [(int)$row['sandbox'],
             $recipient,(int)str_starts_with($recipient,'u'),$now-1920,$now-120,$lower,$upper])->fetchAll(PDO::FETCH_ASSOC);
        $busy=[];
        foreach ($used as $taken) {
            // Only two explicitly memo-only orders may share an amount.
            if ($strategy==='memo' && preg_match('/^(?:[IC]M[0-9A-F]{10}|NM[0-9]{10})$/D',$taken['marker'])) continue;
            $busy[(int)$taken['cents']]=true;
        }
        $amount = $base;
        $step = $strategy==='decrement' ? -$options['step_cents'] : $options['step_cents'];
        while (isset($busy[$amount])) $amount += $step;
        if ($amount<$lower || $amount>$upper) {
            throw new OverflowException('可分配金额已用完，请稍后重试。');
        }
        $orderId=$options['collection']==='fixed' ? null : xgpPayAllocateOrderId($db,$number);
        $reference=xgpPayNewMarker($strategy,$orderId);
        if ($route!=='balance') $marker=$reference;
        $qr=xgpPayTransferQr($options,$pid,$amount,xgpPayMemo($reference,$number));
        xgpPaySql($db,"UPDATE $orders SET cents=?,qr=? WHERE order_no=?",[$amount,$qr,$number]);
        // Never compare the first balance in a new batch with a stale idle snapshot.
        $key = xgpPayWatchKey($route,$recipient,$row['channel']);
        if ($route==='hybrid') xgpPayEnsureWatch($db,$key);
        $pending = xgpPayActiveTransfers($db,$row['channel'],$now,$route,$recipient);
        if (!$pending) {
            $watch = $db->getTable('xgp_pay_watch');
            xgpPaySql($db,"UPDATE $watch SET last_poll=0,balance=NULL,owner_id='',lease_until=0 WHERE watch_key=?",[$key]);
        }
    }
    xgpPaySql($db,"INSERT INTO $terms (order_no,route,recipient,ttl,base_cents,interval_s,marker) VALUES (?,?,?,?,?,?,?)",
        [$number,$route,$recipient,$options['timeout'],$base,$options['interval'],$marker]);
}

function xgpPayActiveTransfers($db, string $channel, int $now, ?string $route=null, string $recipient=''): array
{
    $cancel = $db->getTable('xgp_pay_cancel');
    $orders = $db->getTable('xgp_pay_orders');
    $terms = $db->getTable('xgp_pay_terms');
    $matches = $db->getTable('xgp_pay_matches');
    // A balance belongs to one receiving account, not one tab or one application.
    $scope = $route==='balance' ? 't.recipient=?' : 'o.channel=?';
    $params = [$route==='balance' ? $recipient : $channel];
    if ($route!==null) {
        $scope .= ' AND t.route=?';
        $params[] = $route;
    }
    return xgpPaySql($db,"SELECT t.*,o.cents,o.created_at,o.channel,o.sandbox,COALESCE(m.delta_at,0) AS delta_at,
        COALESCE(m.probe_at,0) AS probe_at,COALESCE(m.last_scan,0) AS last_scan
        FROM $orders o JOIN $terms t ON t.order_no=o.order_no LEFT JOIN $matches m ON m.order_no=o.order_no
        WHERE $scope AND o.paid_at IS NULL AND t.route<>'alipay' AND t.review_ref IS NULL
        AND NOT EXISTS (SELECT 1 FROM $cancel x WHERE x.order_no=o.order_no)
        AND o.created_at>? AND o.created_at+t.ttl>(?+0)",[...$params,$now-1800,$now])->fetchAll(PDO::FETCH_ASSOC);
}

/** A stable opaque identifier instead of persisting personal names, balances on orders or raw memos. */
function xgpPayLogRef(string $recipient, string $logId): string
{
    return hash('sha256', "log:".$recipient.':'.trim($logId));
}

/** Only fixed, non-identifying diagnostics are eligible for the admin test page. */
function xgpPayUnlinkedTradeHint(bool $multiple): string
{
    return ($multiple ? '有多笔同额「交易」' : '有一笔同额「交易」')
        .'，支付宝账单未返回备注码，商户订单号也与本站不同。无法确认归属。';
}

/** The ledger driver verifies signatures and filters direction, currency, status and reversals.
 * A missing or conflicting identifier is never replaced with "closest amount wins".
 * Returns [automatic, explanation, bindable incoming transfer or null, diagnostic only].
 */
function xgpPayDecision(array $row, array $lines, int $now, array $owners): array
{
    $due = (int)$row['cents'];
    $number = $row['order_no'];
    $expected=xgpPayMemo($row['marker'],$number);
    $memoOnly=in_array(substr($row['marker'],0,2),['IM','CM','NM'],true);
    $hits = [];
    $unlinked = 0;
    foreach ($lines as $line) {
        if ($line['at']<(int)$row['ready_at'] || $line['at']>$now
            || $line['at']>=(int)$row['created_at']+(int)$row['ttl'] || trim($line['log_id'])==='') continue;
        // A fixed-price memo must identify this specific order, not another
        // equal-price order (including one that already left the active batch).
        if ($memoOnly && !hash_equals($expected,trim($line['memo']))) {
            if ($line['amount']===$due && trim($line['memo'])==='' && $line['kind']==='trade'
                && $line['merchant_no']!=='' && $line['merchant_no']!==$number) ++$unlinked;
            continue;
        }
        if ($line['kind']!=='transfer' && !($memoOnly && $line['kind']==='trade')) {
            // Local face-to-face receipts have already been excluded. A foreign
            // order reference is never a candidate, even if there is only one.
            if ($line['kind']==='trade' && $line['amount']===$due && trim($line['memo'])===''
                && $line['merchant_no']!=='' && $line['merchant_no']!==$number) ++$unlinked;
            continue;
        }
        $memo = trim($line['memo']);
        $merchant = $line['merchant_no'];
        $byCode = $memo!=='' && hash_equals($expected,$memo);
        $byOrder = $merchant!=='' && hash_equals($number,$merchant);
        if (!$byCode && !$byOrder) {
            // A payment carrying another active order's code must not claim this order
            // even if the buyer entered this order's amount by mistake.
            if ($line['amount']!==$due || $merchant!=='' || isset($owners[$memo])) continue;
        }
        $reason = '';
        if ($line['amount']!==$due) $reason = '应付 ¥'.xgpPayMoney($due).'，金额不符';
        elseif ($merchant!=='' && !$byOrder) $reason = '商户订单号冲突';
        elseif ($memo!=='' && !$byCode) $reason = '转账备注码不符';
        elseif (!$byCode && !$byOrder) $reason = '账单未返回转账备注码';
        elseif ($byCode && ($owners[$memo] ?? 0)!==1) $reason = '备注码对应多笔订单';
        elseif (!empty($line['duplicate'])) $reason = '流水号或交易号重复';
        $hits[] = [$line,$reason];
    }
    if (!$hits) return [false,'',null,$unlinked ? xgpPayUnlinkedTradeHint($unlinked>1) : ''];
    if (count($hits)!==1) return [false,'有多笔可能对应的入账，请核对实际流水。',null,''];
    [$line,$reason] = $hits[0];
    $tail = preg_replace('/[^A-Za-z0-9]/','',substr($line['log_id'],-4));
    $hint = date('m-d H:i:s',$line['at']).' 转入 ¥'.xgpPayMoney($line['amount']).' · 流水尾号 '.$tail.' · ';
    if ($reason!=='') {
        return [false,$hint.$reason,$line['amount']===$due && empty($line['duplicate']) ? $line : null,''];
    }
    return [true,$hint.($line['merchant_no']!=='' ? '商户订单号匹配' : '备注码匹配'),$line,''];
}

function xgpPayMatchRow($db,string $number): void
{
    $table = $db->getTable('xgp_pay_matches');
    $suffix = $db->getPdo()->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'
        ? 'ON CONFLICT(order_no) DO NOTHING' : 'ON DUPLICATE KEY UPDATE order_no=order_no';
    xgpPaySql($db,"INSERT INTO $table (order_no) VALUES (?) $suffix",[$number]);
}

function xgpPayRecheckAt(array $row): int
{
    return (int)$row['probe_at'] + max(10,(int)$row['interval_s']);
}

/**
 * Explicit amount-only ledger orders. A signed, complete window must show
 * the same unique credit on two separate polls. Empty memos are permitted;
 * a conflicting memo, another site's order reference in a transfer, or an
 * overlapping face-to-face price never authorizes a card by itself.
 * Returns [auto, terminal reason, bindable proof, non-terminal notice].
 */
function xgpPayAmountDecision($db,array $row,array $lines,int $now,bool $face): array
{
    $id=$row['order_no'];
    $expected=xgpPayMemo($row['marker'],$id);
    $due=(int)$row['cents'];
    $end=(int)$row['created_at']+(int)$row['ttl'];
    $found=null;
    foreach ($lines as $line) {
        if ($line['at']<(int)$row['ready_at'] || $line['at']>$now || $line['at']>=$end
            || !in_array($line['kind'],['trade','transfer'],true)) continue;
        $memo=trim($line['memo']);
        if ($line['amount']!==$due) {
            if ($memo===$expected) return [false,'备注对应本单，但实付金额不符。',null,''];
            continue;
        }
        if ($found!==null || !empty($line['duplicate'])) {
            return [false,'存在多笔同额入账或重复交易，无法按金额唯一确认。',null,''];
        }
        if ($face) return [false,'有同额当面付订单，不能仅凭金额确定归属。',null,''];
        if (trim($line['log_id'])==='' || ($memo!=='' && $memo!==$expected)) {
            return [false,'账务流水号缺失或备注与本单冲突，请核对。',null,''];
        }
        // A QR “交易” has an Alipay-side merchant number, unlike a transfer.
        // xgpPayExcludeFaceReceipts has removed known F2F numbers/trades.
        $merchant=$line['merchant_no'];
        if ($merchant!=='' && $merchant!==$id && ($line['kind']!=='trade' ||
            preg_match('/^(?:T|2)[0-9]{13}[A-F0-9]{18}$/Di',$merchant))) {
            return [false,'存在冲突的商户订单号，不能按金额确认。',null,''];
        }
        if ($line['kind']==='trade' && $line['trade_no']==='' && $merchant==='') {
            return [false,'交易标识不完整，请核对原始入账。',null,''];
        }
        $found=$line;
    }
    if (!$found && empty($row['probe_at'])) return [false,'',null,''];
    if (!$found) return [false,'复核时未再查到原入账，请核对。',null,''];
    // The short fingerprint is only a cross-sample stability check. The
    // transaction still enforces the full receipt and trade hashes on commit.
    $fingerprint=(int)hexdec(substr(hash('sha256',json_encode([$found['log_id'],$found['trade_no'],
        $found['merchant_no'],$found['amount'],$found['kind'],$found['memo']],JSON_THROW_ON_ERROR)),0,15));
    $probe=(int)$row['probe_at'];
    if ($probe && $fingerprint!==(int)$row['last_scan']) {
        return [false,'复核时同额流水已变化，请核对。',null,''];
    }
    $needDelta=$row['route']==='hybrid' && !$row['delta_at'];
    $interval=(int)$row['interval_s'];
    if (!$probe || $now<xgpPayRecheckAt($row) || $needDelta) {
        if ($end-$now<=$interval) return [false,'已发现同额流水，但截止前未完成复核。',null,''];
        if (!$probe) {
            xgpPayMatchRow($db,$id);
            $matches=$db->getTable('xgp_pay_matches');
            xgpPaySql($db,"UPDATE $matches SET probe_at=?,last_scan=? WHERE order_no=? AND probe_at=0",[$now,$fingerprint,$id]);
        }
        return [false,'',null,$needDelta ? '已查到同额流水，等待余额核对。' : '已查到同额流水，等待再次核对。'];
    }
    return [true,date('m-d H:i:s',$found['at']).' · ¥'.xgpPayMoney($due).' 唯一入账复核通过',$found,''];
}

/** Receipt IDs are stable even if a PID is added later or multiple apps read
 * the same ledger. Preserve the original per-recipient hashes, but check all
 * historical namespaces, including pre-upgrade reviews and manual issues.
 * Call under the shared receipts lock, acquired before the first snapshot read.
 */
function xgpPayProofUsed($db, string $number, string $logId, string $tradeId=''): bool
{
    $matches = $db->getTable('xgp_pay_matches');
    $orders = $db->getTable('xgp_pay_orders');
    $terms = $db->getTable('xgp_pay_terms');
    // An administrator may paste a transaction number instead of a ledger
    // number. Neither spelling may re-use a receipt, in either direction.
    $ids = array_values(array_diff(array_unique([trim($logId),trim($tradeId)]),['']));
    if (!$ids) throw new LogicException('缺少收款凭证。');
    // An OPC transaction can be reserved while duration access is still pending.
    if (xgpPaymentDedupeExists($db,true)) {
        $opc=$db->getTable('xgp_opc_orders');
        foreach ($ids as $proof) {
            if (xgpPaySql($db,"SELECT 1 FROM $opc WHERE trade_ref=? AND order_no<>? LIMIT 1",
                [hash('sha256',$proof),$number])->fetchColumn()) return true;
        }
    }
    // The recipient index supplies distinct scopes, not a scan of payment details.
    $hasHistory=xgpPaymentDedupeExists($db);
    $scopeSql="SELECT DISTINCT recipient FROM $terms WHERE recipient<>''";
    if ($hasHistory) {
        $watch=$db->getTable('xgp_pay_watch');
        $scopeSql.=" UNION SELECT SUBSTR(watch_key,3) FROM $watch WHERE watch_key LIKE 'r:%'";
        $sandbox=(int)xgpPaySql($db,"SELECT sandbox FROM $orders WHERE order_no=?",[$number])->fetchColumn();
    }
    $scopes = xgpPaySql($db,$scopeSql)->fetchAll(PDO::FETCH_COLUMN);
    // A signed F2F ledger line can bind a trade before the callback arrives.
    if ($tradeId!=='') {
        $observed = xgpPaySql($db,"SELECT m.trade_hash FROM $matches m LEFT JOIN $terms t ON t.order_no=m.order_no
            WHERE m.order_no=? AND COALESCE(t.route,'alipay')='alipay'",[$number])->fetchColumn();
        if ($observed && !in_array($observed,array_map(static fn($id)=>hash('sha256','trade:'.$id.':'.$tradeId),$scopes),true)) return true;
    }
    if (!$scopes || $hasHistory) $scopes[]=''; // pre-upgrade orders may have no terms yet
    foreach (array_chunk($scopes,100) as $batch) {
        $logs = $trades = [];
        foreach ($batch as $id) foreach ($ids as $ref) {
            $logs[] = xgpPayLogRef($id,$ref);
            $trades[] = hash('sha256','trade:'.$id.':'.$ref);
        }
        $in = implode(',',array_fill(0,count($logs),'?'));
        $raw = implode(',',array_fill(0,count($ids),'?'));
        $tradeNos=[...$ids,...array_map(static fn($h)=>'T'.substr($h,0,63),$logs)];
        if ($hasHistory) {
            $proofs=[];
            foreach ($tradeNos as $receipt) $proofs[]=xgpPaymentDedupeDigest('trade',$sandbox,hash('sha256',$receipt));
            foreach ([...$logs,...$trades] as $hash) $proofs[]=xgpPaymentDedupeDigest('ledger',$sandbox,$hash);
            if (xgpPaymentDedupeHas($db,$proofs)) return true;
        }
        $params = [...$logs,...$logs,...$trades,...$tradeNos];
        $union = "SELECT order_no FROM $matches WHERE log_hash IN ($in)
            UNION ALL SELECT order_no FROM $terms WHERE review_ref IN ($in)
            UNION ALL SELECT order_no FROM $matches WHERE trade_hash IN ($in)
            UNION ALL SELECT order_no FROM $orders WHERE trade_no IN ($raw,$in)";
        if (xgpPaySql($db,"SELECT 1 FROM ($union) hits JOIN $orders o ON o.order_no=hits.order_no
            WHERE o.order_no<>? AND o.sandbox=(SELECT sandbox FROM $orders WHERE order_no=?) LIMIT 1",
            [...$params,$number,$number])->fetchColumn()) return true;
    }
    return false;
}

/** Under the shared receipt lock, identify signed ledger lines belonging to
 * local F2F orders. A merchant reference may arrive BEFORE the notify, and a
 * trade reference AFTER it. Reserve the log ID too, but never settle F2F from
 * a ledger line: only its own verified callback/query may do that. */
function xgpPayExcludeFaceReceipts($db, array &$lines, string $recipient, int $sandbox, array $owners): void
{
    $orders = $db->getTable('xgp_pay_orders');
    $terms = $db->getTable('xgp_pay_terms');
    $matches = $db->getTable('xgp_pay_matches');
    $numbers = $trades = [];
    $refs = array_unique(array_merge(array_column($lines,'merchant_no'),array_column($lines,'trade_no')));
    foreach (array_chunk(array_diff($refs,['']),100) as $batch) {
        $in = implode(',',array_fill(0,count($batch),'?'));
        $stmt = xgpPaySql($db,"SELECT o.order_no,o.trade_no,o.cents,t.recipient,m.log_hash,m.trade_hash
            FROM $orders o LEFT JOIN $terms t ON t.order_no=o.order_no
            LEFT JOIN $matches m ON m.order_no=o.order_no
            WHERE o.sandbox=? AND COALESCE(t.route,'alipay')='alipay'
            AND (o.order_no IN ($in) OR o.trade_no IN ($in))",[$sandbox,...$batch,...$batch]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $face) {
            $numbers[$face['order_no']]=$face;
            if ($face['trade_no']!==null) $trades[$face['trade_no']]=$face;
        }
    }
    foreach ($lines as &$line) {
        $face = $numbers[$line['merchant_no']] ?? $trades[$line['trade_no']] ?? null;
        if (!$face) continue;
        // Explicit conflicting transfer memos without an F2F merchant number
        // stay visible to the existing duplicate-trade review, never auto-paid.
        if (isset($numbers[$line['merchant_no']]) || !isset($owners[trim($line['memo'])])) $line['kind']='other';
        if (($face['log_hash']!==null && ($face['trade_hash']!==null || $line['trade_no']===''))
            || (int)$face['cents']!==$line['amount'] || $line['log_id']==='' || !empty($line['duplicate'])
            || ($face['recipient']!==$recipient && preg_match('/^[a-f0-9]{32}$/D',$recipient)
                && preg_match('/^[a-f0-9]{32}$/D',$face['recipient'] ?? ''))
            || ($face['trade_no']!==null && $line['trade_no']!=='' && $face['trade_no']!==$line['trade_no'])
            || xgpPayProofUsed($db,$face['order_no'],$line['log_id'],$line['trade_no'])) continue;
        $scope = $face['recipient'] ?: $recipient;
        $logHash = xgpPayLogRef($scope,$line['log_id']);
        $tradeHash = $line['trade_no']==='' ? null : hash('sha256','trade:'.$scope.':'.$line['trade_no']);
        xgpPayMatchRow($db,$face['order_no']);
        xgpPaySql($db,"UPDATE $matches SET log_hash=?,trade_hash=COALESCE(trade_hash,?)
            WHERE order_no=? AND (log_hash IS NULL OR log_hash=?)",[$logHash,$tradeHash,$face['order_no'],$logHash]);
    }
}

/** A balance delta has no transaction ID. Look for an overlapping F2F order,
 * including a delayed callback after a method change. Unknown PIDs cannot
 * prove accounts are separate. Only settled or still payable windows count. */
function xgpPayFaceAmounts($db, array $active, int $now): array
{
    $orders = $db->getTable('xgp_pay_orders');
    $terms = $db->getTable('xgp_pay_terms');
    $since = min(array_filter(array_column($active,'ready_at')) ?: [$now]);
    $recipient = $active[0]['recipient'];
    $stmt = xgpPaySql($db,"SELECT DISTINCT o.cents,t.recipient FROM $orders o
        LEFT JOIN $terms t ON t.order_no=o.order_no
        WHERE o.sandbox=? AND COALESCE(t.route,'alipay')='alipay'
        AND (o.paid_at>=? OR (o.paid_at IS NULL AND o.created_at>?
            AND o.created_at+COALESCE(t.ttl,600)>(?+0)))",
        [(int)$active[0]['sandbox'],$since-120,$since-1920,$since-120]);
    $amounts=[];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $other = $row['recipient'] ?? '';
        if ($recipient!==$other && preg_match('/^[a-f0-9]{32}$/D',$recipient)
            && preg_match('/^[a-f0-9]{32}$/D',$other)) continue;
        $amounts[(int)$row['cents']]=true;
    }
    return $amounts;
}

/** One atomic transition: reserve the receipt and issue a bound card, or stop in exception review. */
function xgpPayApplyDecision($db,array $row,bool $auto,string $hint,?array $line,?string $balanceEvent=null): void
{
    $orders = $db->getTable('xgp_pay_orders');
    $terms = $db->getTable('xgp_pay_terms');
    $matches = $db->getTable('xgp_pay_matches');
    $number = $row['order_no'];
    $hash = $tradeHash = $blockedRef = null;
    if ($line!==null) {
        $hash = xgpPayLogRef($row['recipient'],$line['log_id']);
        if ($line['trade_no']!=='') $tradeHash = hash('sha256','trade:'.$row['recipient'].':'.$line['trade_no']);
        if (xgpPayProofUsed($db,$number,$line['log_id'],$line['trade_no'])) {
            $auto = false;
            $hint = '该流水或交易已关联其他订单，未重复发卡。请核查是否另有入账。';
            // The same trade can appear under a second ledger ID. A manual retry must
            // supply a different receipt, not the already disqualified candidate.
            $blockedRef = hash('sha256','blocked:'.$number.':'.$hash);
            $hash = $tradeHash = null;
        }
    }
    if ($row['route']==='balance') {
        if ($line!==null || ($auto && !$balanceEvent)) throw new LogicException('余额核对缺少有效的采样编号。');
        $tradeHash = $balanceEvent;
    } elseif ($balanceEvent!==null || ($auto && !$hash)) {
        throw new LogicException('自动发卡缺少入账流水。');
    }
    // A review token is not a proof of payment. It never leaves the admin page.
    $liveTest = str_starts_with($number,'T');
    if ($auto) $hint .= $liveTest ? '，实付测试不发卡' : '，已自动发卡';
    $ref = $balanceEvent ?? $hash ?? $blockedRef ?? bin2hex(random_bytes(32));
    $cancel = $db->getTable('xgp_pay_cancel');
    $saved = xgpPaySql($db,"UPDATE $terms SET evidence=?,review_ref=? WHERE order_no=? AND review_ref IS NULL
        AND NOT EXISTS (SELECT 1 FROM $cancel x WHERE x.order_no=$terms.order_no)
        AND EXISTS (SELECT 1 FROM $orders WHERE order_no=? AND paid_at IS NULL AND created_at>?)",
        [$hint,$ref,$number,$number,time()-(int)$row['ttl']]);
    if (!$saved->rowCount()) return;
    xgpPayMatchRow($db,$number);
    xgpPaySql($db,"UPDATE $matches SET log_hash=?,trade_hash=?,auto_issued=? WHERE order_no=?",
        [$hash,$tradeHash,(int)($auto && !$liveTest),$number]);
    if ($auto) {
        // B is our own sample ID, not a fictitious provider transaction number.
        $trade = ($balanceEvent!==null ? 'B' : 'T').substr($ref,0,63);
        xgpPayIssueInTransaction($db,$number,$trade,(int)$row['cents'],$row['channel'],$ref);
    }
}

/** Balance-only orders share a single sampling cursor per recipient. Ledger and
 * hybrid jobs have their own cursors, even when all three use the same APPID. */
function xgpPayWatchKey(string $route,string $recipient,string $channel): string
{
    return match($route) {
        'balance'=>'r:'.$recipient,
        'bill'=>'c:'.$channel,
        'hybrid'=>'h:'.$channel,
        default=>throw new LogicException('未知转账方式。')
    };
}

/** Return order numbers that could sum to this increase. Never split an observed
 * increase into payments. Bound memory/work; a complex collision fails closed. */
function xgpPayPossibleGroup(array $rows,int $delta): ?array
{
    $smaller = array_values(array_filter($rows,static fn($r)=>(int)$r['cents']<$delta));
    if (count($smaller)<2 || array_sum(array_column($smaller,'cents'))<$delta) return [];
    usort($smaller,static fn($a,$b)=>$a['cents']<=>$b['cents']);
    if ((int)$smaller[0]['cents']+(int)$smaller[1]['cents']>$delta) return [];
    if (count($smaller)>128) return null;
    // Each sum carries the union of the participating orders as a small bitset.
    $empty = str_repeat("\0",16);
    $sums = [0=>$empty];
    $budget = 80000;
    foreach ($smaller as $i=>$row) {
        $bit = $empty;
        $bit[intdiv($i,8)] = chr(1<<($i%8));
        $before = $sums;
        foreach ($before as $sum=>$mask) {
            if (--$budget<0 || count($sums)>8192) return null;
            $next = $sum+(int)$row['cents'];
            if ($next<=$delta) $sums[$next] = ($sums[$next] ?? $empty) | $mask | $bit;
        }
    }
    if (!isset($sums[$delta])) return [];
    $ids = [];
    foreach ($smaller as $i=>$row) {
        if (ord($sums[$delta][intdiv($i,8)]) & (1<<($i%8))) $ids[]=$row['order_no'];
    }
    return $ids;
}

/** Only already displayed, unexpired QRs compete for a positive net change.
 * Never infer a gateway transaction number from a balance snapshot. */
function xgpPayMatchIncrease($db,array $rows,int $delta,string $sampleId): void
{
    if ($delta<=0 || !$rows) return;
    $exact = array_filter($rows,static fn($row)=>(int)$row['cents']===$delta);
    $group = xgpPayPossibleGroup($rows,$delta);
    if (count($exact)===1 && $group===[]) {
        $row = reset($exact);
        $event = hash('sha256','balance:'.$row['recipient'].':'.$sampleId);
        $hint = date('m-d H:i:s').' 余额净增 ¥'.xgpPayMoney($delta).' · 唯一金额匹配';
        xgpPayApplyDecision($db,$row,true,$hint,null,$event);
        return;
    }
    // No match: advance the shared cursor, never accumulate unrelated or split payments.
    // A combined credit or a duplicated price is ambiguous: review only plausible orders.
    foreach ($rows as $row) {
        if ((int)$row['cents']!==$delta && !in_array($row['order_no'],$group ?? [],true)) continue;
        xgpPayApplyDecision($db,$row,false,'单次余额净增可能对应多笔订单，未自动拆分发卡。',null);
    }
}

/** Keep the two gateway paths separate. In particular, the balance path never
 * fetches a ledger, even during setup, retries, expiry or a route change. */
function xgpPayMonitor($db, array $order, ?callable $factory=null, ?string $workerId=null): void
{
    $pdo = $db->getPdo();
    if ($pdo->inTransaction()) throw new LogicException('查账不能在数据库事务中进行。');
    $watch = $db->getTable('xgp_pay_watch');
    $terms = $db->getTable('xgp_pay_terms');
    $matches = $db->getTable('xgp_pay_matches');
    $channel = $order['channel'];
    $number = $order['number'];
    $termsRow = xgpPaySql($db,"SELECT recipient,route FROM $terms WHERE order_no=?",[$number])->fetch(PDO::FETCH_ASSOC);
    if (!$termsRow || $termsRow['route']==='alipay') return;
    $recipient = $termsRow['recipient'];
    $route = $termsRow['route'];
    $key = xgpPayWatchKey($route,$recipient,$channel);
    $batch = static fn()=>xgpPayActiveTransfers($db,$channel,time(),$route,$recipient);
    $active = $batch();
    if (!in_array($number,array_column($active,'order_no'),true)) return;
    $interval = min(array_column($active,'interval_s'));
    $now = time();
    // Throttling starts at request time, but the second sample is timed from
    // the first response. Let the one-second worker loop wait for that boundary
    // instead of using a whole polling slot a second or two too early.
    if ($workerId!==null && count($active)===1 && $active[0]['probe_at']
        && xgpPayAmountMarker($active[0]['marker'])
        && ($route==='bill' || ($route==='hybrid' && $active[0]['delta_at']))) {
        $due = xgpPayRecheckAt($active[0]);
        $end = (int)$active[0]['created_at']+(int)$active[0]['ttl'];
        if ($due>$now && $due<=$now+2 && $due+4<$end) return;
    }
    $owner = $workerId ?? bin2hex(random_bytes(16));
    // One balance call has a 12 s timeout. Paged ledgers may need much longer.
    $lease = $route==='balance' ? 25 : 90;
    // Older hybrid orders predate separate watch rows.
    if ($route==='hybrid') xgpPayEnsureWatch($db,$key);
    $claimed = xgpPaySql($db,"UPDATE $watch SET last_poll=?,lease_until=?,owner_id=?
        WHERE watch_key=? AND last_poll<=? AND lease_until<=?",[$now,$now+$lease,$owner,$key,$now-$interval,$now]);
    if (!$claimed->rowCount()) return;
    try {
        $active = $batch();
        if (!$active) return;
        $prior = xgpPaySql($db,"SELECT balance FROM $watch WHERE watch_key=? AND owner_id=?",[$key,$owner])->fetch(PDO::FETCH_ASSOC);
        if (!$prior) return;
        $client = $factory ? $factory() : xgpPayOrderClient($db,$order);
        // Do not hold DB locks while waiting for signed gateway responses.
        $sampledAt = time();
        $balance = $route==='bill' ? null : $client->balanceCents();
        $delta = $balance!==null && $prior['balance']!==null ? $balance-(int)$prior['balance'] : null;
        $lines = $owners = [];
        if ($route!=='balance') {
            $now = time();
            $billRows = array_filter($active,static fn($r)=>$r['created_at']+$r['ttl']>$now);
            if (!$billRows) return;
            $owners = array_count_values(array_map(
                static fn($r)=>xgpPayMemo($r['marker'],$r['order_no']), $billRows
            ));
            $lines = $client->incomeSince((int)min(array_column($billRows,'created_at')),$now+1);
            $logCounts = array_count_values(array_column($lines,'log_id'));
            $tradeCounts = array_count_values(array_column($lines,'trade_no'));
            foreach ($lines as &$line) {
                $line['duplicate'] = $logCounts[$line['log_id']]>1 ||
                    ($line['trade_no']!=='' && $tradeCounts[$line['trade_no']]>1);
            }
            unset($line);
        }
        $pdo->beginTransaction();
        $checkFace = $delta>0 || ($route==='hybrid' && array_filter(array_column($active,'delta_at')))
            || ($lines && array_filter(array_column($active,'marker'),'xgpPayAmountMarker'));
        if ($lines || $checkFace) xgpPayEnsureWatch($db,'receipts');
        xgpPayLockRecipient($db,$recipient,$channel);
        // The cursor and delivery commit together. Failed or superseded reads never advance it.
        $updated = xgpPaySql($db,"UPDATE $watch SET balance=?,owner_id='',lease_until=0
            WHERE watch_key=? AND owner_id=? AND lease_until>(?+0)",[$balance,$key,$owner,time()]);
        if (!$updated->rowCount()) { $pdo->rollBack(); return; }
        $finished = time();
        if ($lines) xgpPayExcludeFaceReceipts($db,$lines,$recipient,(int)$active[0]['sandbox'],$owners);
        $faceAmounts = $checkFace ? xgpPayFaceAmounts($db,$active,$finished) : [];
        $eligible = [];
        $sampled = [];
        foreach ($active as $row) {
            $left = (int)$row['created_at']+(int)$row['ttl']-$finished;
            if ($left<=0) continue;
            $id = $row['order_no'];
            $sampled[] = $id;
            if (!$row['ready_at']) {
                // A new QR first participates in the NEXT measurement, not the one
                // establishing its baseline. No stale increase can pay a new order.
                xgpPaySql($db,"UPDATE $terms SET ready_at=? WHERE order_no=? AND ready_at=0",[$finished,$id]);
                continue;
            }
            if ($route==='balance') {
                // A late F2F credit may be one part of the net change. Do not
                // infer ownership even when the sum matches a single price.
                if ($delta===(int)$row['cents'] && $faceAmounts) {
                    xgpPayApplyDecision($db,$row,false,'可能混入当面付入账，余额变化无法确认归属，未自动发卡。',null);
                    continue;
                }
                $eligible[]=$row;
                continue;
            }
            if ($route==='hybrid' && isset($faceAmounts[(int)$row['cents']]) &&
                ($delta===(int)$row['cents'] || $row['delta_at'])) {
                // Do not turn an F2F credit into a stale transfer alert. A
                // distinct signed transfer can still settle this order below.
                if ($row['delta_at']) xgpPaySql($db,"UPDATE $matches SET delta_at=0 WHERE order_no=?",[$id]);
                $row['delta_at']=0;
                xgpPaySql($db,"UPDATE $terms SET evidence=? WHERE order_no=? AND review_ref IS NULL",
                    ['存在同额当面付订单，等待独立转账流水。',$id]);
            } elseif ($route==='hybrid' && $delta===(int)$row['cents'] && !$row['delta_at']) {
                xgpPayMatchRow($db,$id);
                $row['delta_at']=$finished;
                xgpPaySql($db,"UPDATE $matches SET delta_at=? WHERE order_no=?",[$finished,$id]);
            }
            [$automatic,$hint,$line,$diagnostic] = xgpPayAmountMarker($row['marker'])
                ? xgpPayAmountDecision($db,$row,$lines,$finished,isset($faceAmounts[(int)$row['cents']]))
                : xgpPayDecision($row,$lines,$finished,$owners);
            if ($hint==='') {
                // Keep polling for an independent transfer. An unlinked trade
                // neither reserves a receipt nor changes the review deadline.
                $hasDelta = $route==='hybrid' && $row['delta_at'];
                if (!$hasDelta || $left>(int)$row['interval_s'] || $finished-(int)$row['delta_at']<15) {
                    $note = $diagnostic ?: ($hasDelta ? '余额有等额变动，等待支付宝账单入账。' : '');
                    if ($note!=='' && $note!==$row['evidence']) {
                        xgpPaySql($db,"UPDATE $terms SET evidence=? WHERE order_no=? AND review_ref IS NULL",[$note,$id]);
                    }
                    continue;
                }
                $hint = $diagnostic ?: '临近超时，余额有等额变动但账单未能唯一匹配。';
            }
            xgpPayApplyDecision($db,$row,$automatic,$hint,$line);
        }
        // A supervised process may own many polls; each sample still has its own identity.
        if ($route==='balance' && $delta!==null) xgpPayMatchIncrease($db,$eligible,$delta,bin2hex(random_bytes(16)));
        // For transfers last_poll records a successful sample only. A failed or
        // rolled-back attempt must not hide an outage at the payment deadline.
        $orders = $db->getTable('xgp_pay_orders');
        foreach (array_chunk($sampled,200) as $ids) {
            $in = implode(',',array_fill(0,count($ids),'?'));
            xgpPaySql($db,"UPDATE $orders SET last_poll=? WHERE paid_at IS NULL AND order_no IN ($in)",
                [$sampledAt,...$ids]);
        }
        if (!$batch()) xgpPaySql($db,"UPDATE $watch SET balance=NULL WHERE watch_key=?",[$key]);
        $pdo->commit();
    } finally {
        if ($pdo->inTransaction()) $pdo->rollBack();
        xgpPaySql($db,"UPDATE $watch SET owner_id='',lease_until=0 WHERE watch_key=? AND owner_id=?",[$key,$owner]);
    }
    xgpMailAfterCommit($db);
}

/** Admin only, after CSRF and explicit verification. Shares the same receipt namespace as automatic issuance. */
function xgpPayApprove($db,string $number,string $reviewRef,string $logId=''): array
{
    $order = xgpPayOrder($db,$number);
    if (!$order || $order['sandbox'] || $order['status']!=='review' || $reviewRef==='' ||
        !hash_equals($order['review_ref'],$reviewRef)) throw new InvalidArgumentException('订单不在待核对状态，请刷新。');
    if (!preg_match('/\A[A-Za-z0-9_-]{6,256}\z/',trim($logId))) {
        throw new InvalidArgumentException('请核对收款后填写真实支付宝账务流水号。');
    }
    $terms = $db->getTable('xgp_pay_terms');
    $matches = $db->getTable('xgp_pay_matches');
    $recipient = xgpPaySql($db,"SELECT recipient FROM $terms WHERE order_no=?",[$number])->fetchColumn();
    $hash = xgpPayLogRef($recipient,$logId);
    $pdo = $db->getPdo();
    $pdo->beginTransaction();
    try {
        xgpPayEnsureWatch($db,'receipts');
        xgpPayLockRecipient($db,$recipient,$order['channel']);
        $order = xgpPayOrder($db,$number);
        if (!$order || $order['status']!=='review' || !hash_equals($order['review_ref'],$reviewRef)) {
            throw new InvalidArgumentException('核对状态已更新，请刷新。');
        }
        xgpPayMatchRow($db,$number);
        $bound = xgpPaySql($db,"SELECT log_hash FROM $matches WHERE order_no=?",[$number])->fetchColumn();
        if ($bound && !hash_equals($bound,$hash)) throw new InvalidArgumentException('所填流水号与这笔异常入账不一致。');
        if (hash_equals($reviewRef,hash('sha256','blocked:'.$number.':'.$hash)) || xgpPayProofUsed($db,$number,trim($logId))) {
            throw new InvalidArgumentException('该流水已关联其他订单。');
        }
        xgpPaySql($db,"UPDATE $matches SET log_hash=? WHERE order_no=?",[$hash,$number]);
        $paid = xgpPayIssueInTransaction($db,$number,'T'.substr($hash,0,63),$order['cents'],$order['channel'],$reviewRef);
        $pdo->commit();
        xgpMailAfterCommit($db);
        return $paid;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}
