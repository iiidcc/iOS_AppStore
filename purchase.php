<?php
declare(strict_types=1);

// Resolve a cached software-source link at click time. No query, device ID,
// request host or client-supplied destination participates in this decision.
ini_set('display_errors', '0');
define('IN_SYSTEM', true);

function purchaseDestination(): string
{
    if (!is_file(__DIR__ . '/install.lock') || !is_file(__DIR__ . '/config.php')) return '';
    require_once __DIR__ . '/config.php';
    if (session_status() === PHP_SESSION_ACTIVE) session_abort();
    require_once __DIR__ . '/includes/class.database.php';
    require_once __DIR__ . '/includes/xgp-origin.php';
    require_once __DIR__ . '/includes/xgp-brand.php';

    $entry = xgpPurchaseEntryUrl();
    if ($entry === '') return '';
    $db = Database::getInstance();
    $rows = $db->fetchAll("SELECT name, value FROM " . $db->getTable('config')
        . " WHERE name IN ('xgp_pay_route', 'payURL')");
    $settings = array_column($rows, 'value', 'name');
    $url = xgpPurchaseUrl($settings['payURL'] ?? '', $settings['xgp_pay_route'] ?? 'external');
    if ($url === '') return '';

    // Reject a copy of the feed link saved as the shop, including changes
    // in protocol, port, query, encoded path, or trailing dot on the host.
    $host = static fn(string $address): string => strtolower(rtrim((string)parse_url($address, PHP_URL_HOST), '.'));
    if ($host($url) === $host($entry)
        && preg_match('~(?:^|/)purchase\.php(?:/|$)~i', rawurldecode((string)parse_url($url, PHP_URL_PATH)))) {
        return '';
    }
    return $url;
}

try {
    $target = purchaseDestination();
} catch (Throwable $e) {
    $target = '';
}
header('Cache-Control: no-store, private, max-age=0');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
if ($target !== '') {
    header('Location: ' . $target, true, 302);
    exit;
}

http_response_code(503);
header('Content-Type: text/html; charset=utf-8');
?>
<!doctype html>
<html lang="zh-CN">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>暂停购买</title>
<style>
body{margin:15vh auto;padding:0 24px;max-width:30em;font:16px/1.7 system-ui;color:#25374a}
h1{font-size:1.4rem}a{color:#00685e}
</style>
<main><h1>暂时无法购买</h1><p>购买入口已暂停，请稍后再试或联系站长。</p><a href="./">返回首页</a></main>
</html>
