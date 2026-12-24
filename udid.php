<?php
declare(strict_types=1);

// One-time form fill, never a login, device attestation or card activation.
// Safari downloads the profile, Settings submits the response without Safari's
// cookie, and Safari redeems the sealed result with its original session.
const XGP_UDID_TTL = 480;

function udidStop(int $code, string $message): void {
    http_response_code($code);
    header('Content-Type: text/plain; charset=utf-8');
    echo $message;
    exit;
}

function udidExpiryValid(string $nonce): bool {
    $until = hexdec(substr($nonce, 0, 8));
    return $until > time() && $until <= time() + XGP_UDID_TTL;
}

function udidChallenge(string $prefix, string $origin, bool $kami = false, bool $buy = false): string {
    // Settings posts without Safari cookies. Bind the return page to the challenge,
    // not a URL parameter. Existing home page profiles retain their original MAC.
    $purpose = $buy ? 'udid-request-buy-v1' : ($kami ? 'udid-request-kami-v1' : 'udid-request-v1');
    $mac = hash_hmac('sha256', $purpose . "\n" . $origin . "\n" . $prefix, API_SECRET);
    return $prefix . substr($mac, 0, 32);
}

function udidReturnKey(string $nonce, string $origin): string {
    return hash_hmac('sha256', "udid-return-v1\n" . $origin . "\n" . $nonce, API_SECRET, true);
}

header('Cache-Control: private, no-store, max-age=0');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
$action = $_GET['action'] ?? '';
if (!is_file(__DIR__ . '/install.lock') || !is_file(__DIR__ . '/config.php') ||
    !in_array($action, ['profile', 'receive', 'claim', 'cancel'], true)) {
    udidStop(404, '该功能未启用。');
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    udidStop(405, '请在首页激活、购买卡密或领取卡密页面点击「获取 UDID」。');
}
require_once __DIR__ . '/includes/xgp-origin.php';
if (!xgpRequestIsHttps()) {
    udidStop(403, '请使用本站的 HTTPS 地址。');
}
$limit = match ($action) { 'receive' => 131072, 'profile' => 1536, default => 1024 };
if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > $limit) {
    udidStop(413, '请求过大。');
}

try {
    // The installer-generated config may start a session. Keep this short-lived
    // challenge separate from the site's administrator and card sessions.
    if (session_status() !== PHP_SESSION_NONE || !session_start([
        'name' => '__Host-XgpUdid', 'use_strict_mode' => 1, 'use_only_cookies' => 1,
        'cookie_secure' => true, 'cookie_httponly' => true, 'cookie_samesite' => 'Lax',
        'cookie_domain' => '', 'cookie_path' => '/', 'cookie_lifetime' => XGP_UDID_TTL,
        'cache_limiter' => '',
    ])) {
        udidStop(503, '无法创建临时请求，请手动填写 UDID。');
    }
    define('IN_SYSTEM', true);
    require_once __DIR__ . '/config.php';
    require_once __DIR__ . '/includes/class.database.php';
    require_once __DIR__ . '/includes/xgp-udid.php';
    if ($action === 'receive') {
        session_abort();
        header_remove('Set-Cookie');
    }
    // Never send device information to a host supplied by a request or proxy.
    if (!xgpUdidAvailable()) {
        udidStop(403, '请通过安装时设置的 HTTPS 站点地址打开页面。');
    }
    $origin = xgpSiteUrl(SYSTEM_URL);
    if ($action !== 'receive') {
        $from = $_SERVER['HTTP_ORIGIN'] ?? null;
        $same = $from !== null ? $from === $origin :
            str_starts_with($_SERVER['HTTP_REFERER'] ?? '', $origin . '/');
        if (!$same || ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '') === 'cross-site') {
            udidStop(403, '请返回本站重新操作。');
        }
    }
    if ($action === 'cancel') {
        unset($_SESSION['udid_pending']);
        session_write_close();
        http_response_code(204);
        exit;
    }
    $db = Database::getInstance();
    $setting = $db->fetch('SELECT value FROM ' . $db->getTable('config') . ' WHERE name = ? LIMIT 1', ['udid_enabled']);
    if (($setting['value'] ?? '1') !== '1') {
        udidStop(404, '在线获取已关闭，请手动填写 UDID。');
    }
    if (!defined('API_SECRET') || strlen(API_SECRET) < 32 || !function_exists('openssl_cms_verify')
        || !class_exists('DOMDocument') || !function_exists('openssl_encrypt') || !function_exists('openssl_decrypt')) {
        udidStop(503, '在线获取暂不可用，请返回原页面手动填写 UDID。');
    }
    if ($action === 'profile') {
        if (($_POST['consent'] ?? '') !== 'udid') udidStop(400, '请先确认获取 UDID。');
        $names = ['frontend_title', 'site_title', 'name', 'udid_organization'];
        $rows = $db->fetchAll('SELECT name, value FROM ' . $db->getTable('config') .
            ' WHERE name IN (?, ?, ?, ?)', $names);
        $kami = ($_POST['from'] ?? '') === 'kami';
        $buy = ($_POST['from'] ?? '') === 'buy';
        $nonce = udidChallenge(sprintf('%08x', time() + XGP_UDID_TTL) . bin2hex(random_bytes(12)), $origin, $kami, $buy);
        require_once __DIR__ . '/includes/xgp-udid-sign.php';
        try {
            $profile = xgpUdidDownload($origin, $nonce, array_column($rows, 'value', 'name'));
        } catch (Throwable $e) {
            // Never expose a file path, a key, or an OpenSSL error to a visitor.
            udidStop(503, '暂时无法生成描述文件，请返回原页面手动填写 UDID，或联系管理员检查描述文件签名配置。');
        }
        // Refresh the cookie lifetime on each new attempt, invalidating the previous one.
        if (!session_regenerate_id(true)) udidStop(503, '请稍后重试。');
        $_SESSION['udid_pending'] = ['nonce' => $nonce, 'remember' => ($_POST['remember'] ?? '') === '1'];
        if ($kami) {
            // Safari may return in another tab. Keep only these two optional draft
            // fields with this one-time request, never a password or card key.
            $batch = $_POST['batch_id'] ?? '';
            $name = $_POST['device_name'] ?? '';
            $_SESSION['udid_pending']['kami'] = [
                'batch_id' => is_string($batch) && preg_match('/\A[1-9][0-9]{0,9}\z/', $batch) ? $batch : '',
                'device_name' => is_string($name) && preg_match('/\A[^\p{Cc}]{0,100}\z/u', $name) ? $name : '',
            ];
        }
        session_write_close();
        header('Content-Type: application/x-apple-aspen-config');
        header('Content-Disposition: attachment; filename="device-udid.mobileconfig"');
        echo $profile;
        exit;
    }
    if ($action === 'receive') {
        $body = file_get_contents('php://input', false, null, 0, 131073);
        $info = is_string($body) ? xgpUdidParse($body) : null;
        $nonce = $info['challenge'] ?? '';
        if (!$info || !udidExpiryValid($nonce)) {
            udidStop(400, '描述文件无效或已过期，请回到 Safari 重新获取。');
        }
        $prefix = substr($nonce, 0, 32);
        $kami = hash_equals(udidChallenge($prefix, $origin, true), $nonce);
        $buy = hash_equals(udidChallenge($prefix, $origin, false, true), $nonce);
        if (!$kami && !$buy && !hash_equals(udidChallenge($prefix, $origin), $nonce)) {
            udidStop(400, '描述文件无效或已过期，请回到 Safari 重新获取。');
        }
        // The fragment is not sent in HTTP requests. No raw UDID, session ID
        // or challenge is exposed in the link, and the server keeps no UDID list.
        $iv = random_bytes(12);
        $cipher = openssl_encrypt($info['udid'], 'aes-256-gcm', udidReturnKey($nonce, $origin),
            OPENSSL_RAW_DATA, $iv, $tag);
        if ($cipher === false) udidStop(503, '无法完成回填，请重新获取。');
        $result = rtrim(strtr(base64_encode($iv . $tag . $cipher), '+/', '-_'), '=');
        $returnPage = $buy ? '/buy.php' : ($kami ? '/kami.php' : '/index.php');
        header('Location: ' . $origin . $returnPage . '#xgp-udid=' . $result, true, 301);
        exit;
    }

    $pending = $_SESSION['udid_pending'] ?? null;
    if (!$pending || !udidExpiryValid($pending['nonce'])) {
        unset($_SESSION['udid_pending']);
        udidStop(410, '请在原来的 Safari 浏览器中重新获取。');
    }
    $result = $_POST['result'] ?? '';
    if (!is_string($result) || !preg_match('/\A[A-Za-z0-9_-]{71,91}\z/', $result)) {
        udidStop(400, '回填信息无效。');
    }
    $raw = base64_decode(strtr($result, '-_', '+/'), true);
    $udid = $raw === false ? false : openssl_decrypt(substr($raw, 28), 'aes-256-gcm',
        udidReturnKey($pending['nonce'], $origin), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    if ($udid === false) udidStop(400, '回填信息不匹配，请使用最新下载的描述文件。');
    unset($_SESSION['udid_pending']);
    session_write_close();
    header('Content-Type: application/json; charset=utf-8');
    $response = ['udid' => $udid, 'remember' => $pending['remember']];
    if (isset($pending['kami'])) $response['kami'] = $pending['kami'];
    echo json_encode($response);
} catch (Throwable $e) {
    udidStop(503, '暂时无法获取 UDID，请返回原页面手动填写。');
}
