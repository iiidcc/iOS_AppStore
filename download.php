<?php
declare(strict_types=1);

// Only a signed GET/HEAD may redirect to the current catalog entry. No request
// data is appended to the upstream URL, and the site never proxies the file.
ini_set('display_errors', '0');
$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    http_response_code(405);
    exit;
}
if (!is_file(__DIR__ . '/install.lock')) {
    http_response_code(404);
    exit;
}

define('IN_SYSTEM', true);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/class.database.php';
require_once __DIR__ . '/includes/xgp-download.php';
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
header('Cache-Control: private, no-store, max-age=0');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');

try {
    $db = Database::getInstance();
    $event = xgpDownloadResolve($db, is_string($_GET['file'] ?? null) ? $_GET['file'] : '');
} catch (Throwable $e) {
    http_response_code(503);
    exit;
}
if (!$event) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    exit('下载链接已失效或设备未获授权，请刷新软件源后重试。');
}

header('Location: ' . $event['app']['bt1a'], true, 302);
try {
    xgpDownloadRecord($db, $event);
} catch (Throwable $e) {
    // A failed analytics write must not block the authorized redirect.
}
exit;
