<?php
declare(strict_types=1);

// Admin-only order operations. No credentials, raw card values or receipt tokens
// are copied into this journal. The original settlement remains authoritative.
function xgpPayActionsEnsure($db): void
{
    $pdo = $db->getPdo();
    if ($pdo->inTransaction()) throw new LogicException('不能在事务中初始化订单操作记录。');
    $archive = $db->getTable('xgp_pay_archive');
    $journal = $db->getTable('xgp_pay_actions');
    $sqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite';
    try {
        $pdo->query("SELECT a.revision,a.archived_at,a.reissued_at,j.action_name FROM $archive a,$journal j WHERE 1=0");
        return;
    } catch (PDOException $e) {
        if ($e->getCode()!=='42S02' && !($sqlite && str_contains($e->getMessage(),'no such table'))) throw $e;
    }
    $ascii = $sqlite ? '' : ' CHARACTER SET ascii COLLATE ascii_bin';
    $engine = $sqlite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
    $pdo->exec("CREATE TABLE IF NOT EXISTS $archive (
        order_no CHAR(32)$ascii PRIMARY KEY, revision INT NOT NULL, archived_at BIGINT NULL, reissued_at BIGINT NULL
    )$engine");
    $pdo->exec("CREATE TABLE IF NOT EXISTS $journal (
        order_no CHAR(32)$ascii NOT NULL, revision INT NOT NULL, action_name VARCHAR(16)$ascii NOT NULL,
        action_at BIGINT NOT NULL, actor VARCHAR(128) NOT NULL, reason VARCHAR(160) NOT NULL, paid_cents INT NULL,
        log_hash CHAR(64)$ascii NULL, trade_hash CHAR(64)$ascii NULL,
        PRIMARY KEY (order_no,revision)
    )$engine");
}

// Optimistic concurrency check for the version the admin actually reviewed.
// Authentication and CSRF are checked separately by the admin controller.
function xgpPayActionStamp(array $row): string
{
    return hash('sha256',json_encode([
        $row['number'],$row['status'],$row['cents'],$row['days'],$row['review_ref'],(int)($row['action_revision'] ?? 0),
    ],JSON_THROW_ON_ERROR));
}

function xgpPayActionChoices(array $row, bool $archived=false): array
{
    if ($archived) return ['restore'=>'恢复'];
    if (($row['route']??'')==='opcpay') {
        if ($row['status']==='cancelled' && !empty($row['expires_at']) && (int)$row['expires_at']+180<=time())
            return ['archive'=>'删除订单'];
        return in_array($row['status'],['paid','expired','review'],true)?['archive'=>'删除订单']:[];
    }
    if ($row['status']==='pending') return ['cancel'=>'取消订单'];
    $actions = $row['status']==='review' ? ['cancel'=>'取消订单'] : [];
    if (in_array($row['status'],['expired','cancelled','review'],true) && !$row['sandbox'] && !$row['live_test']
        && empty($row['trade_no']) && empty($row['paid_at']) && empty($row['card_key']) && ($row['can_reissue'] ?? true)) {
        $actions['reissue'] = '核实补发';
    }
    if (in_array($row['status'],['paid','cancelled','expired'],true)) $actions['archive'] = '删除订单';
    return $actions;
}

/** Only a missed payment can be reconciled. This never replaces or duplicates an existing card. */
function xgpPayManualReceipt($db, array $order, string $recipient, string $tradeNo, string $logId, string $reason, int $paidCents): array
{
    if (!$db->getPdo()->inTransaction()) throw new LogicException('补发须在订单事务中执行。');
    $orders = $db->getTable('xgp_pay_orders');
    $terms = $db->getTable('xgp_pay_terms');
    $matches = $db->getTable('xgp_pay_matches');
    $number = $order['number'];
    $transfer = $order['route']!=='alipay';
    if (!preg_match('/\A[0-9]{12,64}\z/',$tradeNo) || trim($tradeNo,'0')==='' ||
        xgpPaySql($db,"SELECT 1 FROM $orders WHERE order_no IN (?,?) LIMIT 1",[$tradeNo,strtoupper($logId)])->fetchColumn()) {
        throw new InvalidArgumentException('请填写真实支付宝交易号，不能填写本站订单号。');
    }
    if ($transfer && (!preg_match('/\A[A-Za-z0-9_-]{6,256}\z/',$logId) || $logId===$tradeNo)) {
        throw new InvalidArgumentException('免挂支付必须另填实际账务流水号，不能填交易号。');
    }
    if (!$transfer && $logId!=='') throw new InvalidArgumentException('当面付只填写支付宝交易号。');
    if ($order['cents']!==$paidCents) throw new InvalidArgumentException('实收金额与订单应付金额不一致，未补发。');
    if (!preg_match('/\A[^\p{Cc}<>]{1,160}\z/u',$reason)) throw new InvalidArgumentException('请填写 1 至 160 字的补发原因。');
    if (xgpPayProofUsed($db,$number,$logId,$tradeNo)) {
        throw new InvalidArgumentException('该笔交易或流水已被占用或与订单不符。');
    }
    $ref = $logHash = null;
    $tradeHash = hash('sha256','trade:'.$recipient.':'.$tradeNo);
    if ($transfer) {
        $logHash = xgpPayLogRef($recipient,$logId);
        $ref = $order['review_ref'];
        xgpPayMatchRow($db,$number);
        $bound = xgpPaySql($db,"SELECT log_hash,trade_hash,auto_issued FROM $matches WHERE order_no=?",[$number])
            ->fetch(PDO::FETCH_ASSOC);
        if (!$bound || $bound['auto_issued'] || hash_equals($ref,hash('sha256','blocked:'.$number.':'.$logHash))
            || ($bound['log_hash']!==null && !hash_equals($bound['log_hash'],$logHash))
            || ($bound['trade_hash']!==null && !hash_equals($bound['trade_hash'],$tradeHash))) {
            throw new InvalidArgumentException('收款凭证与原核对记录不一致，未补发。');
        }
        if ($ref==='') {
            $ref = $logHash;
            $claimed = xgpPaySql($db,"UPDATE $terms SET review_ref=? WHERE order_no=? AND route<>'alipay'
                AND review_ref IS NULL",[$ref,$number]);
            if ($claimed->rowCount()!==1) throw new InvalidArgumentException('订单核对状态已变，请刷新。');
        }
        xgpPaySql($db,"UPDATE $matches SET log_hash=?,trade_hash=? WHERE order_no=?",[$logHash,$tradeHash,$number]);
    }
    // Use the same atomic ledger claim and original order snapshot as a real callback.
    $paid = xgpPayIssueInTransaction($db,$number,$tradeNo,$paidCents,$order['channel'],$ref);
    if ($paid['card_key']==='') throw new RuntimeException('订单未能发卡。');
    return [$logHash,$tradeHash];
}

/** Call only after admin login, CSRF and explicit confirmation. */
function xgpPayAdminAction($db, string $number, string $action, string $stamp, string $actor='',
    string $tradeNo='', string $logId='', string $reason='', int $paidCents=0): void
{
    $opcReissue=$action==='opc_reissue';
    if ($opcReissue) $action='reissue';
    if (!in_array($action,['cancel','archive','restore','reissue'],true) ||
        !preg_match('/\A[a-f0-9]{64}\z/',$stamp)) throw new InvalidArgumentException('请重新打开订单列表。');
    xgpPayActionsEnsure($db);
    $initial = xgpPayOrder($db,$number);
    if (!$initial) throw new InvalidArgumentException('订单不存在。');
    if ($opcReissue) {
        if ($initial['route']!=='opcpay' || $actor==='' || $logId!=='') throw new InvalidArgumentException('一人付补发参数有误。');
        xgpOpcRecoveryEnsure($db);
    }
    $orders = $db->getTable('xgp_pay_orders');
    $archive = $db->getTable('xgp_pay_archive');
    $journal = $db->getTable('xgp_pay_actions');
    $cancel = $db->getTable('xgp_pay_cancel');
    $watch = $db->getTable('xgp_pay_watch');
    $terms = $db->getTable('xgp_pay_terms');
    $recipient = (string)xgpPaySql($db,"SELECT recipient FROM $terms WHERE order_no=?",[$number])->fetchColumn();
    $pdo = $db->getPdo();
    $lock = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite' ? '' : 'FOR UPDATE';
    $pdo->beginTransaction();
    try {
        // Same lock order as settlement. No gateway requests while holding a lock.
        xgpPayEnsureWatch($db,'receipts');
        if ($initial['route']==='opcpay' && ($opcReissue || $action==='archive')) {
            $opc=$db->getTable('xgp_opc_orders');
            $row=xgpPaySql($db,"SELECT * FROM $opc WHERE order_no=? $lock",[$number])->fetch(PDO::FETCH_ASSOC);
            if (!$row || (int)$row['lease_until']>time())
                throw new InvalidArgumentException('正在核验或缺少原单资料，请稍后重试。');
            if ($action==='archive' && in_array($row['phase'],['UNKNOWN','WAITING','PAID'],true) &&
                xgpOpcWindow($row,xgpOpcRecoveryRow($db,$number))>time() && !xgpOpcReplaced($db,$number))
                throw new InvalidArgumentException('订单仍在核对延迟到账，请稍后再删除。');
        }
        if (($action==='cancel' || $action==='reissue') && !in_array($initial['route'],['alipay','opcpay'],true)) {
            if ($recipient==='') throw new InvalidArgumentException('收款信息不完整，无法操作。');
            xgpPayLockRecipient($db,$recipient,$initial['channel']);
            $key = xgpPayWatchKey($initial['route'],$recipient,$initial['channel']);
            if ($initial['route']==='hybrid') xgpPayEnsureWatch($db,$key);
            $lease = xgpPaySql($db,"SELECT lease_until FROM $watch WHERE watch_key=? $lock",[$key])->fetchColumn();
            if ((int)$lease>time()) throw new InvalidArgumentException('正在核对到账情况，请稍后再试。');
        }
        $snapshot = xgpPaySql($db,"SELECT plan_id,card_id,card_hash,trade_no,paid_at FROM $orders WHERE order_no=? $lock",[$number])
            ->fetch(PDO::FETCH_ASSOC);
        $state = xgpPaySql($db,"SELECT revision,archived_at,reissued_at FROM $archive WHERE order_no=? $lock",[$number])
            ->fetch(PDO::FETCH_ASSOC);
        $order = xgpPayOrder($db,$number);
        if (!$order) throw new InvalidArgumentException('订单不存在。');
        $order['action_revision'] = (int)($state['revision'] ?? 0);
        if (!hash_equals(xgpPayActionStamp($order),$stamp)) {
            throw new InvalidArgumentException('订单已变化或操作已完成，请刷新后查看。');
        }
        $order['can_reissue'] = $snapshot && $snapshot['plan_id']>0 && $snapshot['card_id']===null &&
            $snapshot['card_hash']===null && $snapshot['paid_at']===null && $snapshot['trade_no']===null &&
            !isset($state['reissued_at']);
        if ($opcReissue ? isset($state['archived_at']) : !isset(xgpPayActionChoices($order,isset($state['archived_at']))[$action])) {
            throw new InvalidArgumentException('当前订单状态不支持此操作。');
        }
        $now = time();
        $logHash = $tradeHash = $amount = null;
        $memo = '';
        if ($action==='cancel') {
            // Local cancellation only. Preserve any later verified provider payment.
            xgpPaySql($db,"INSERT INTO $cancel(order_no,cancelled_at) VALUES (?,?)",[$number,$now]);
        } elseif ($action==='reissue') {
            $memo = trim($reason);
            $amount = $paidCents;
            [$logHash,$tradeHash] = $opcReissue
                ? xgpOpcManualReceipt($db,$order,trim($tradeNo),$memo,$amount)
                : xgpPayManualReceipt($db,$order,$recipient,trim($tradeNo),trim($logId),$memo,$amount);
        }
        $revision = $order['action_revision']+1;
        $hiddenAt = $action==='archive' ? $now : null;
        $reissuedAt = $action==='reissue' ? $now : ($state['reissued_at'] ?? null);
        if ($state) {
            $saved = xgpPaySql($db,"UPDATE $archive SET revision=?,archived_at=?,reissued_at=? WHERE order_no=? AND revision=?",
                [$revision,$hiddenAt,$reissuedAt,$number,$revision-1]);
            if ($saved->rowCount()!==1) throw new RuntimeException('订单版本已变化。');
        } else {
            xgpPaySql($db,"INSERT INTO $archive(order_no,revision,archived_at,reissued_at) VALUES (?,?,?,?)",[$number,$revision,$hiddenAt,$reissuedAt]);
        }
        xgpPaySql($db,"INSERT INTO $journal(order_no,revision,action_name,action_at,actor,reason,paid_cents,log_hash,trade_hash)
            VALUES (?,?,?,?,?,?,?,?,?)",[$number,$revision,$action,$now,$actor,$memo,$amount,$logHash,$tradeHash]);
        $pdo->commit();
        xgpMailAfterCommit($db);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}
