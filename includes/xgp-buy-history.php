<?php
declare(strict_types=1);

// Only admin tests have session history. Public orders are resolved by
// xgpMailRecent() from the verified mailbox, never from a browser cookie.
const XGP_HISTORY_LIMIT = 10;
function xgpBuyHistory(bool $liveTest=false): array
{
    if (empty($_SESSION['admin_logged_in'])) return [];
    return $_SESSION[$liveTest ? 'xgp_live_recent' : 'xgp_sandbox_recent'] ?? [];
}

function xgpBuyRemember(array $recent, array $order, string $token): void
{
    if (empty($_SESSION['admin_logged_in']) || (empty($order['live_test']) && empty($order['sandbox']))) return;
    $key = $order['live_test'] ? 'xgp_live_recent' : 'xgp_sandbox_recent';
    $recent[$order['number']] = ['token'=>$token,'session'=>true];
    $_SESSION[$key] = array_slice($recent, -XGP_HISTORY_LIMIT, null, true);
}

/** Local reads only. No gateway contact, payment details or card keys. */
function xgpBuySummaries($db, array $recent, bool $admin): array
{
    if (!$recent) return [];
    $orders = $db->getTable('xgp_pay_orders');
    $terms = $db->getTable('xgp_pay_terms');
    $cancel = $db->getTable('xgp_pay_cancel');
    $failed = xgpPayEntryFailedSql($db);
    $marks = implode(',',array_fill(0,count($recent),'?'));
    $stmt = xgpPaySql($db, "SELECT o.order_no,o.plan_id,o.card_id,o.name,o.days,o.cents,o.created_at,o.paid_at,o.sandbox,o.token_hash,
        o.channel,t.route,t.ttl,t.review_ref,x.cancelled_at,$failed AS entry_failed,'' AS qr,NULL AS card_key,NULL AS trade_no
        FROM $orders o LEFT JOIN $terms t ON t.order_no=o.order_no
        LEFT JOIN $cancel x ON x.order_no=o.order_no
        WHERE o.order_no IN ($marks) ORDER BY o.created_at DESC,o.order_no DESC", array_keys($recent));
    $list = [];
    $now = time();
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $entry = $recent[$row['order_no']] ?? null;
        if (!$entry || !hash_equals($row['token_hash'],hash('sha256',$entry['token']))
            || ($row['sandbox'] || (int)$row['plan_id']===0
                ? !$admin || empty($entry['session']) || !empty($entry['mail'])
                : empty($entry['mail']))) continue;
        $o = xgpPayProjectOrder($row,$now);
        if ($row['entry_failed']) $o['status']='failed';
        $list[] = ($o['live_test'] ? ['live_test'=>true,'route'=>$o['route']] : []) +
            ['number'=>$o['number'],'status'=>$o['status'],'name'=>$o['name'],
            'amount'=>xgpPayMoney($o['cents']),'created'=>date('m-d H:i',$o['created_at']),'sandbox'=>(bool)$o['sandbox']];
    }
    return $list;
}
