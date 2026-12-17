<?php
declare(strict_types=1);

// Never put a card, plaintext receipt or reusable session ID in persistent Web
// Storage. Keep at most 10 encrypted receipts, each with its own expiry.
const XGP_HISTORY_COOKIE = '__Secure-xgp-orders';
const XGP_HISTORY_LIMIT = 10;
const XGP_HISTORY_TTL = 30 * 86400;

function xgpBuyHistoryKey(): string
{
    if (!defined('API_SECRET') || strlen(API_SECRET)<32) throw new RuntimeException('未配置站点密钥。');
    return hash_hkdf('sha256', API_SECRET, 32, 'ios-source-manager/pay/buyer-history/v1');
}

function xgpBuyCookie(string $value, int $expires): void
{
    setcookie(XGP_HISTORY_COOKIE, $value, [
        'expires'=>$expires, 'path'=>'/buy.php', 'secure'=>true,
        'httponly'=>true, 'samesite'=>'Lax',
    ]);
}

function xgpBuyLoadCookie(): array
{
    $value = $_COOKIE[XGP_HISTORY_COOKIE] ?? '';
    if (!is_string($value) || strlen($value)>3072 || $value==='') return [];
    $raw = base64_decode(strtr($value, '-_', '+/'), true);
    if ($raw===false || strlen($raw)<29) return [];
    try {
        $plain = openssl_decrypt(substr($raw,28), 'aes-256-gcm', xgpBuyHistoryKey(), OPENSSL_RAW_DATA,
            substr($raw,0,12), substr($raw,12,16), xgpPayNotifyUrl());
        if ($plain===false) return [];
        $rows = json_decode($plain, true, 5, JSON_THROW_ON_ERROR);
        return is_array($rows) ? $rows : [];
    } catch (Throwable $e) {
        return []; // A stale cookie must not break checkout or manual recovery.
    }
}

/** Merge cookie and session under the session lock. A second tab may have
 * submitted an order before receiving the first tab's Set-Cookie response. */
function xgpBuyHistory(bool $liveTest=false): array
{
    // Keep admin-only checks out of buyer cookies and out of the normal history.
    if ($liveTest) return empty($_SESSION['admin_logged_in']) ? [] : ($_SESSION['xgp_live_recent'] ?? []);
    $now = time();
    $saved = xgpBuyLoadCookie();
    foreach ($_SESSION['xgp_pay_recent'] ?? [] as $number=>$entry) {
        // Legacy sessions stored the raw token; keep those session-only.
        if (is_string($entry)) $entry = ['token'=>$entry,'expires'=>$now+XGP_HISTORY_TTL,'session'=>true];
        $saved[$number] = $entry;
    }
    $valid = [];
    foreach ($saved as $number=>$entry) {
        if (!is_array($entry) || !is_string($number) || !preg_match('/\A[0-9A-F]{32}\z/',$number)
            || !is_string($entry['token'] ?? null) || !preg_match('/\A[0-9a-f]{64}\z/',$entry['token'])
            || !is_int($entry['expires'] ?? null) || $entry['expires']<=$now || $entry['expires']>$now+XGP_HISTORY_TTL) continue;
        $valid[$number] = $entry;
    }
    return array_slice($valid, -XGP_HISTORY_LIMIT, null, true);
}

function xgpBuyRemember(array $recent, array $order, string $token): void
{
    $number = $order['number'];
    $expires = time()+XGP_HISTORY_TTL;
    unset($recent[$number]);
    if (!empty($order['live_test'])) {
        $recent[$number] = ['token'=>$token,'session'=>true];
        $_SESSION['xgp_live_recent'] = array_slice($recent, -XGP_HISTORY_LIMIT, null, true);
        return;
    }
    $recent[$number] = ['token'=>$token,'expires'=>$expires,'session'=>(bool)$order['sandbox']];
    $recent = array_slice($recent, -XGP_HISTORY_LIMIT, null, true);
    $_SESSION['xgp_pay_recent'] = $recent;
    if ($order['sandbox']) return;
    try {
        $items = array_filter($recent, static fn($entry)=>empty($entry['session']));
        $iv = random_bytes(12);
        $cipher = openssl_encrypt(json_encode($items,JSON_THROW_ON_ERROR), 'aes-256-gcm',
            xgpBuyHistoryKey(), OPENSSL_RAW_DATA, $iv, $tag, xgpPayNotifyUrl());
        if ($cipher!==false) {
            xgpBuyCookie(rtrim(strtr(base64_encode($iv.$tag.$cipher), '+/', '-_'),'='), $expires);
        }
    } catch (Throwable $e) {
        // The session and explicit recovery receipt still work. A cookie
        // failure must not turn a committed order into a failed checkout.
    }
}

function xgpBuyForget(bool $liveTest=false): void
{
    if ($liveTest) {
        unset($_SESSION['xgp_live_recent'], $_SESSION['xgp_live_attempts']);
        return;
    }
    unset($_SESSION['xgp_pay_recent'], $_SESSION['xgp_pay_attempts']);
    xgpBuyCookie('', 1);
}

/** One local read only. No gateway contact, payment details or card keys. */
function xgpBuySummaries($db, array $recent, bool $admin): array
{
    if (!$recent) return [];
    $orders = $db->getTable('xgp_pay_orders');
    $terms = $db->getTable('xgp_pay_terms');
    $cancel = $db->getTable('xgp_pay_cancel');
    $marks = implode(',',array_fill(0,count($recent),'?'));
    $stmt = xgpPaySql($db, "SELECT o.order_no,o.plan_id,o.card_id,o.name,o.days,o.cents,o.created_at,o.paid_at,o.sandbox,o.token_hash,
        o.channel,t.route,t.ttl,t.review_ref,x.cancelled_at,'' AS qr,NULL AS card_key,NULL AS trade_no
        FROM $orders o LEFT JOIN $terms t ON t.order_no=o.order_no
        LEFT JOIN $cancel x ON x.order_no=o.order_no
        WHERE o.order_no IN ($marks) ORDER BY o.created_at DESC,o.order_no DESC", array_keys($recent));
    $list = [];
    $now = time();
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $entry = $recent[$row['order_no']] ?? null;
        if (!$entry || !hash_equals($row['token_hash'],hash('sha256',$entry['token']))
            || (($row['sandbox'] || (int)$row['plan_id']===0) && (!$admin || empty($entry['session'])))) continue;
        $o = xgpPayProjectOrder($row,$now);
        $list[] = ($o['live_test'] ? ['live_test'=>true,'route'=>$o['route']] : []) +
            ['number'=>$o['number'],'status'=>$o['status'],'name'=>$o['name'],
            'amount'=>xgpPayMoney($o['cents']),'created'=>date('m-d H:i',$o['created_at']),'sandbox'=>(bool)$o['sandbox']];
    }
    return $list;
}
