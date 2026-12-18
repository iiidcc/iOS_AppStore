<?php
declare(strict_types=1);

require_once __DIR__.'/xgp-mail.php';

// Only the current issued record can be transferred. Never update the global
// address of a buyer: the same mailbox can own many unrelated orders.
function xgpCardEmailEditable(array $r): bool
{
    if (!empty($r['grant_buyer'])) return !$r['sold'] && !$r['claimed'] && !empty($r['grant_time']);
    if ($r['sold']) return !empty($r['issued_order']) && !$r['claimed'];
    return !empty($r['claimed']) && !empty($r['received']);
}

function xgpCardEmailRetireJobs($db,string $kind,string $ref): void
{
    $jobs=xgpMailTable($db,'jobs');
    $lock=xgpMailSqlite($db)?'':' FOR UPDATE';
    $params=[$kind,$ref];
    $rows=xgpMailSql($db,"SELECT status FROM $jobs WHERE kind=? AND ref=?$lock",$params)->fetchAll(PDO::FETCH_COLUMN);
    if (in_array('sending',$rows,true)) throw new InvalidArgumentException('原邮件正在发送，请稍后再修改邮箱。');
    // Old jobs must never be delivered or retried under a new owner.
    if ($rows) xgpMailSql($db,"DELETE FROM $jobs WHERE kind=? AND ref=?",$params);
}

function xgpCardEmailDestination($db,string $email,string $buyer): void
{
    $users=xgpMailTable($db,'buyers');
    // A newly entered address is a destination, not proof of verification.
    $add=xgpMailSqlite($db)?'INSERT OR IGNORE':'INSERT IGNORE';
    xgpMailSql($db,"$add INTO $users(buyer,address,verified_at,changed_at) VALUES(?,?,0,?)",
        [$buyer,xgpMailSeal('address:'.$buyer,$email),time()]);
    if (!hash_equals($email,xgpMailAddress($db,$buyer))) throw new RuntimeException('邮箱记录无法核对。');
}

function xgpGrantRef(array $r): string
{
    return xgpClaimMailRef((int)$r['id'],hash('sha256',$r['card_key']),$r['grant_buyer'],$r['grant_time'],'grant');
}

function xgpCardEmailMove($db,array $r,string $email): void
{
    if (!$db->getPdo()->inTransaction()) throw new LogicException('改绑必须在卡密事务内执行。');
    if (!xgpCardEmailEditable($r) || !xgpCardMetaTableExists($db,'xgp_mail_buyers')) {
        throw new InvalidArgumentException('只能修改已付款、已领取或手动发卡记录的邮箱。');
    }
    $email=xgpSmtpNormalizeEmail($email);
    $buyer=xgpMailHash($email);
    $old=(string)($r['grant_buyer']??($r['sold']?$r['order_buyer']:$r['claim_buyer']));
    if (hash_equals($old,$buyer)) throw new InvalidArgumentException('新旧邮箱相同，无需改绑。');
    $id=(int)$r['id'];
    $hash=hash('sha256',$r['card_key']);
    $lock=xgpMailSqlite($db)?'':' FOR UPDATE';
    xgpCardEmailDestination($db,$email,$buyer);
    $stale='卡密或邮箱归属已变化。请刷新后重新核对。';
    if (!empty($r['grant_buyer'])) {
        $grants=$db->getTable('xgp_card_grants');
        xgpCardEmailRetireJobs($db,'grant',xgpGrantRef($r));
        if (xgpMailSql($db,"UPDATE $grants SET buyer=? WHERE card_id=? AND card_hash=? AND buyer=? AND issued_at=?",
            [$buyer,$id,$hash,$old,$r['grant_time']])->rowCount()!==1) throw new InvalidArgumentException($stale);
        return;
    }
    if ($r['sold']) {
        $orders=$db->getTable('xgp_pay_orders');
        $owners=xgpMailTable($db,'orders');
        $no=$r['issued_order'];
        $order=xgpMailSql($db,"SELECT o.token_hash,m.buyer,m.proof,o.created_at FROM $orders o
            LEFT JOIN $owners m ON m.order_no=o.order_no WHERE o.order_no=? AND o.card_id=? AND o.card_hash=?
            AND o.paid_at IS NOT NULL AND o.plan_id>0 AND o.sandbox=0$lock",[$no,$id,$hash])->fetch(PDO::FETCH_ASSOC);
        if (!$order || (string)$order['buyer']!==$old) throw new InvalidArgumentException($stale);
        if ($old!=='') {
            $previous=xgpMailOpen('proof:'.$no.':'.$old,$order['proof']);
            if (!hash_equals($order['token_hash'],hash('sha256',$previous))) throw new InvalidArgumentException($stale);
        }
        xgpCardEmailRetireJobs($db,'card',$no);
        // Rotate only the local retrieval credential. Payment evidence and
        // channel transaction identifiers are unchanged.
        $token=bin2hex(random_bytes(32));
        $proof=xgpMailSeal('proof:'.$no.':'.$buyer,$token);
        if (xgpMailSql($db,"UPDATE $orders SET token_hash=? WHERE order_no=? AND token_hash=?",
            [hash('sha256',$token),$no,$order['token_hash']])->rowCount()!==1) throw new InvalidArgumentException($stale);
        if ($old==='') {
            xgpMailSql($db,"INSERT INTO $owners (order_no,buyer,proof,created_at) VALUES(?,?,?,?)",
                [$no,$buyer,$proof,$order['created_at']]);
        } elseif (xgpMailSql($db,"UPDATE $owners SET buyer=?,proof=? WHERE order_no=? AND buyer=?",
                [$buyer,$proof,$no,$old])->rowCount()!==1) throw new InvalidArgumentException($stale);
        return;
    }
    $claims=$db->getTable('xgp_card_claims');
    if ($r['claim_id']===null) {
        // A historical claim can predate email collection. Only an explicit
        // one-card administrator operation may attach an address to it.
        if ((int)$r['item_status']!==1 || !$r['claim_time']) throw new InvalidArgumentException($stale);
        xgpMailSql($db,"INSERT INTO $claims(card_id,card_hash,buyer,device_id,claimed_at) VALUES(?,?,?,?,?)",
            [$id,$hash,$buyer,$r['claim_udid'],$r['claim_time']]);
        return;
    }
    if ($old!=='') xgpCardEmailRetireJobs($db,'claim',xgpClaimMailRef($id,$hash,$old,(string)$r['received']));
    if (xgpMailSql($db,"UPDATE $claims SET buyer=? WHERE card_id=? AND card_hash=? AND COALESCE(buyer,'')=? AND claimed_at IS NOT NULL",
        [$buyer,$id,$hash,$old])->rowCount()!==1) throw new InvalidArgumentException($stale);
}

// A short-lived prefill may still exist in another browser after a transfer.
// Recheck it before rendering, without changing the manual activation path.
function xgpCardEmailPrefill($db,string $key): bool
{
    $buyer=xgpMailBuyer();
    $cards=$db->getTable('card_keys');
    $hash=hash('sha256',$key);
    foreach (['xgp_card_claims','xgp_card_grants'] as $table) {
        if (!xgpCardMetaTableExists($db,$table)) continue;
        $claims=$db->getTable($table);
        if (xgpMailSql($db,"SELECT 1 FROM $claims q JOIN $cards c ON c.id=q.card_id
            WHERE c.card_key=? AND q.card_hash=? AND q.buyer=? AND c.status<>2",[$key,$hash,$buyer])->fetchColumn()) return true;
    }
    if (!xgpCardMetaTableExists($db,'xgp_mail_orders') || !xgpCardMetaTableExists($db,'xgp_pay_orders')) return false;
    $owners=xgpMailTable($db,'orders');
    $orders=$db->getTable('xgp_pay_orders');
    return (bool)xgpMailSql($db,"SELECT 1 FROM $owners m JOIN $orders o ON m.order_no=o.order_no
        JOIN $cards c ON c.id=o.card_id WHERE c.card_key=? AND o.card_hash=? AND m.buyer=?
        AND o.paid_at IS NOT NULL AND o.sandbox=0 AND o.plan_id>0 AND c.status<>2",[$key,$hash,$buyer])->fetchColumn();
}
