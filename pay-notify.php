<?php
declare(strict_types=1);

// Alipay notifies the merchant, not the user's browser. No activation or card
// number is returned to the notification endpoint, even on success.
ini_set('display_errors', '0');
header('Content-Type: text/plain; charset=UTF-8');
header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !is_file(__DIR__.'/install.lock')
    || !is_string($_POST['out_trade_no'] ?? null) || !isset($_POST['sign'])
    || (int)($_SERVER['CONTENT_LENGTH'] ?? 0)>131072) {
    http_response_code(400);
    exit('failure');
}
try {
    define('IN_SYSTEM', true);
    require_once __DIR__.'/config.php';
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    require_once __DIR__.'/includes/class.database.php';
    require_once __DIR__.'/includes/xgp-payment.php';
    if (xgpPayNotifyUrl()==='') throw new RuntimeException();
    $db = Database::getInstance();
    xgpPayEnsure($db);
    $order = xgpPayOrder($db, $_POST['out_trade_no']);
    if (!$order || $order['route'] !== 'alipay') throw new RuntimeException();
    $trade = xgpPayOrderClient($db, $order)->confirmedNotify($_POST, $order['number'], $order['cents']);
    if ($trade !== null) {
        xgpPaySettle($db, $order['number'], $trade, $order['cents'], $order['channel']);
    }
    echo 'success';
} catch (Throwable $e) {
    http_response_code(400);
    echo 'failure';
}
