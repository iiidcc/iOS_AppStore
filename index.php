<?php
// Modified from XooUooX/iOS_AppStore (Ning.Si): responsive activation page, claim prefill, optional UDID fill and branding.
// Upstream attribution and license notices are retained; see the distribution LICENSE.

/**
 * Ning.Si软件源管理系统 - 前台激活页面
 */

// 判断是否已安装
if (!is_file(__DIR__ . '/install.lock')) {
    header("location:./install.php");
    exit;
}

define('IN_SYSTEM', true);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/class.database.php';
require_once __DIR__ . '/includes/class.cardkey.php';
require_once __DIR__ . '/includes/class.device.php';
header('Cache-Control: private, no-store, max-age=0');
header('X-Frame-Options: SAMEORIGIN');

$result = null;
$error = '';
$deviceId = '';
$prefillKey = '';
$activation = null;
$fromClaim = $_SERVER['REQUEST_METHOD'] === 'POST' && array_key_exists('claim_prefill', $_POST);

if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['activated'])) {
    header('Referrer-Policy: no-referrer');
    $ref = $_GET['activated'];
    if (is_string($ref) && preg_match('/\A[0-9a-f]{32}\z/', $ref)) {
        if (session_status() === PHP_SESSION_NONE && isset($_COOKIE[session_name()])) session_start();
        $saved = $_SESSION['xgp_activation_results'][$ref] ?? null;
        if (is_array($saved) && ($saved['expires'] ?? 0) > time()) {
            $activation = $saved;
        } else {
            unset($_SESSION['xgp_activation_results'][$ref]);
            $error = '当前浏览器无法查看这份激活详情，或详情已过期。已激活的设备无需重复激活。';
        }
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    }
} elseif ($fromClaim) {
    // A handoff only renders the form. Even a missing/expired reference must
    // never fall through to activation or trust card/device fields in the POST.
    if (session_status() === PHP_SESSION_NONE) session_start();
    $ref = $_POST['claim_prefill'];
    $prefill = null;
    if (is_string($ref) && preg_match('/\A[0-9a-f]{32}\z/', $ref)) {
        $prefill = $_SESSION['xgp_claim_prefills'][$ref] ?? null;
        unset($_SESSION['xgp_claim_prefills'][$ref]);
    }
    if (!empty($prefill['mail']) && $prefill['expires'] > time()) {
        require_once __DIR__.'/includes/xgp-card-email.php';
        try {
            if (!xgpCardEmailPrefill(Database::getInstance(),$prefill['card'])) $prefill=null;
        } catch (Throwable $e) { $prefill=null; }
        if (!$prefill) $error='邮箱验证或记录已变化，请重新验证邮箱后查看。';
    }
    if ($prefill && $prefill['expires'] > time()) {
        $prefillKey = $prefill['card'];
        $deviceId = $prefill['udid'];
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $cardKey = is_string($_POST['card_key'] ?? null) ? $_POST['card_key'] : '';
    $deviceId = is_string($_POST['device_id'] ?? null) ? trim($_POST['device_id']) : '';
    
    // Match the two device identifier formats accepted by the optional form fill.
    $udidPattern = '/\A(?:[a-f0-9]{8}-[a-f0-9]{16}|[a-f0-9]{40})\z/i';
    
    if (empty($cardKey) || empty($deviceId)) {
        $error = '卡密和UDID不能为空';
    } elseif (!preg_match($udidPattern, $deviceId)) {
        $error = 'UDID 格式不正确，请填写 8 位-16 位或旧设备的 40 位十六进制标识。';
    } else {
        $cardKeyObj = new CardKey();
        $result = $cardKeyObj->activate($cardKey, $deviceId);
        
        if ($result['success']) {
            // Refreshing the result must not submit the activation again.
            // Each tab gets its own short-lived, session-bound receipt.
            $type = (int)($cardKeyObj->get($cardKey)['card_type'] ?? 0);
            $activation = [
                'type' => $result['data']['grant_name'] ?? CardKey::getTypeName($type),
                'duration' => $type === 4 ? '永久有效' : (int)$result['data']['expire_days'].' 天',
                'until' => $type === 4 ? '永久有效' : $result['data']['expire_time'],
                'device' => $result['data']['device_id'],
                'expires' => time() + 300,
            ];
            header('Referrer-Policy: no-referrer');
            if (session_status() === PHP_SESSION_NONE) session_start();
            if (session_status() === PHP_SESSION_ACTIVE) {
                $ref = bin2hex(random_bytes(16));
                $results = array_filter($_SESSION['xgp_activation_results'] ?? [],
                    static fn($row) => ($row['expires'] ?? 0) > time());
                $results[$ref] = $activation;
                $_SESSION['xgp_activation_results'] = array_slice($results, -5, null, true);
                if (session_write_close()) {
                    header('Location: /index.php?activated='.$ref, true, 303);
                    exit;
                }
            }
        } else {
            $error = $result['message'];
        }
    }
}

// 获取网站设置
$db = Database::getInstance();
$siteSettings = [];
$settingNames = ['site_title', 'site_keywords', 'site_description', 'frontend_title', 'icp_number', 'copyright', 'announcement', 'announcement_enabled', 'announcement_mode', 'announcement_visual', 'show_shortcut_after_activate', 'sourceicon', 'name', 'payURL', 'xgp_pay_route', 'udid_enabled', 'sourceURL', 'sourceURL_mode'];
$placeholders = implode(',', array_fill(0, count($settingNames), '?'));
$rows = $db->fetchAll("SELECT name, value FROM " . $db->getTable('config') . " WHERE name IN ($placeholders)", $settingNames);
foreach ($rows as $row) {
    $siteSettings[$row['name']] = $row['value'];
}
require_once __DIR__ . '/includes/xgp-brand.php';
require_once __DIR__ . '/includes/xgp-origin.php';
$purchaseUrl = xgpPurchaseUrl($siteSettings['payURL'] ?? '', $siteSettings['xgp_pay_route'] ?? 'external');
$xgpBrandIcon = xgpBrandIconUrl($siteSettings['sourceicon'] ?? '');
$siteTitle = xgpBrandSetting($siteSettings, ['site_title', 'frontend_title', 'name'], '软件源');
$frontendTitle = xgpBrandSetting($siteSettings, ['frontend_title', 'site_title', 'name'], '软件源');
$siteKeywords = $siteSettings['site_keywords'] ?? '';
$siteDescription = $siteSettings['site_description'] ?? '';
$icpNumber = $siteSettings['icp_number'] ?? '';
$copyright = $siteSettings['copyright'] ?? '';
$announcement = $siteSettings['announcement'] ?? '';
$announcementEnabled = ($siteSettings['announcement_enabled'] ?? '0') === '1';
$showNotice = !$activation && !$fromClaim && $announcementEnabled;
$visualNotice = null;
if ($showNotice && ($siteSettings['announcement_mode'] ?? '') === 'visual') {
    require_once __DIR__ . '/includes/xgp-announcement.php';
    $visualNotice = xgpNoticePublic(xgpNoticeLoad($siteSettings), $frontendTitle);
}
$showShortcutAfterActivate = ($siteSettings['show_shortcut_after_activate'] ?? '0') === '1';
$udidEnabled = ($siteSettings['udid_enabled'] ?? '1') === '1' && xgpUdidAvailable();
// An expired receipt shows the form again. Keep valid receipts private.
if ($udidEnabled && !$activation) header('Referrer-Policy: same-origin');
$appstoreUrl = xgpFeedLinkParam($siteSettings);

// 与应用中心默认排序一致：权重优先，同权重按本站入库顺序倒排。
$latestApps = $db->fetchAll("SELECT id, name, nickname, image, bt2b FROM " . $db->getTable('category') .
    " WHERE status = 'normal' ORDER BY weigh DESC, id DESC LIMIT 12");
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php if ($udidEnabled && !$activation): ?>
    <script src="assets/js/udid.js?v=20261214-1" defer></script>
    <?php endif; ?>
    <title><?php echo htmlspecialchars($siteTitle); ?></title>
    <?php if ($siteKeywords): ?><meta name="keywords" content="<?php echo htmlspecialchars($siteKeywords); ?>"><?php endif; ?>
    <?php if ($siteDescription): ?><meta name="description" content="<?php echo htmlspecialchars($siteDescription); ?>"><?php endif; ?>
    <link rel="stylesheet" href="assets/css/tailwind.css">
    <link rel="stylesheet" href="assets/css/font-awesome.min.css">
    <link rel="stylesheet" href="assets/css/style.css">
    <?php if ($visualNotice !== null): ?>
    <link rel="stylesheet" href="assets/css/announcement.css?v=3">
    <script defer src="assets/js/announcement.js?v=3"></script>
    <?php endif; ?>
    <link rel="icon" href="<?= htmlspecialchars($xgpBrandIcon, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
    <style id="xgp-home-design-20261212">
/* Homepage-only presentation. Load after the shared stylesheet. */
.xgp-home {
    --xgp-bg: #f4f5f7;
    --xgp-surface: #ffffff;
    --xgp-text: #1f2933;
    --xgp-muted: #606b7a;
    --xgp-line: #e7eaf0;
    --xgp-focus: #07505a;
    --xgp-radius: 28px;
    --xgp-shadow: 0 8px 30px rgba(32, 44, 77, 0.055);
    --el-color-primary: #07505a;
    --el-color-success: #14734f;
    --el-color-danger: #b73440;
    --el-text-color: #475362;
    --el-text-color-primary: #1f2933;
    --el-border-color: #e7eaf0;
    margin: 0;
    min-width: 0;
    min-height: 100vh;
    background: var(--xgp-bg);
    color: var(--xgp-text);
    font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", "PingFang SC", "Hiragino Sans GB", "Microsoft YaHei", sans-serif;
    font-size: 16px;
    line-height: 1.6;
    -webkit-font-smoothing: antialiased;
    -moz-osx-font-smoothing: grayscale;
}

.xgp-home *,
.xgp-home *::before,
.xgp-home *::after {
    box-sizing: border-box;
}

.xgp-home button,
.xgp-home input {
    font: inherit;
}

.xgp-home a,
.xgp-home button,
.xgp-home input {
    -webkit-tap-highlight-color: rgba(7, 94, 104, 0.14);
}

.xgp-home a:focus-visible,
.xgp-home button:focus-visible,
.xgp-home input:focus-visible {
    outline: 3px solid var(--xgp-focus);
    outline-offset: 4px;
}

.xgp-home .el-header {
    margin: 0;
    padding: 42px 24px 36px;
    border: 0;
    border-radius: 0 0 32px 32px;
    background: linear-gradient(135deg, #ff6161, #7afffb);
    box-shadow: 0 8px 28px rgba(32, 44, 77, 0.06);
}

.xgp-home .el-header__content {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    width: 100%;
    max-width: 1160px;
    height: auto;
    margin: 0 auto;
    padding: 0;
    text-align: center;
}

.xgp-home .el-header__logo {
    display: flex;
    flex-direction: column;
    gap: 16px;
    max-width: 100%;
    border-radius: 20px;
    color: #1f2d35;
    font-size: 40px;
    font-weight: 800;
    letter-spacing: -0.035em;
    line-height: 1.2;
    text-decoration: none;
    overflow-wrap: anywhere;
}

.xgp-home .xgp-brand-icon {
    display: block;
    flex: none;
    width: 80px;
    height: 80px;
    border: 2px solid rgba(255, 255, 255, 0.75);
    border-radius: 23px;
    background: #fff;
    box-shadow: 0 10px 26px rgba(51, 60, 85, 0.15);
    object-fit: cover;
}

.xgp-home .xgp-hero-description {
    max-width: 620px;
    margin: 12px 0 0;
    color: #1f2d35;
    font-size: 16px;
    line-height: 1.7;
    overflow-wrap: anywhere;
}

.xgp-home .el-header__nav {
    display: flex;
    flex-wrap: wrap;
    justify-content: center;
    gap: 10px;
    max-width: 100%;
    margin-top: 24px;
}

.xgp-home .el-header__nav a {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
    min-height: 44px;
    padding: 10px 21px;
    border: 1px solid rgba(255, 255, 255, 0.8);
    border-radius: 999px;
    background: rgba(255, 255, 255, 0.8);
    color: #25363e;
    font-size: 14px;
    font-weight: 650;
    line-height: 1.4;
    text-decoration: none;
    transition: background-color 160ms ease, box-shadow 160ms ease, transform 160ms ease;
}

.xgp-home .el-header__nav .fa {
    color: #385a60;
    font-size: 15px;
}

.xgp-home .el-container {
    width: calc(100% - 48px);
    max-width: 1160px;
    margin: 34px auto 0;
    padding: 0;
}

.xgp-home .xgp-section-heading {
    display: flex;
    flex-wrap: wrap;
    align-items: baseline;
    justify-content: space-between;
    gap: 6px 20px;
    margin: 0 2px 16px;
}

.xgp-home .xgp-section-heading h2 {
    margin: 0;
    color: var(--xgp-text);
    font-size: 24px;
    font-weight: 750;
    letter-spacing: -0.025em;
    line-height: 1.4;
}

.xgp-home .xgp-section-heading p {
    margin: 0;
    color: var(--xgp-muted);
    font-size: 14px;
    line-height: 1.6;
}

.xgp-home .el-row {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 18px;
    margin: 0 0 30px;
}

.xgp-home .el-col-8 {
    width: auto;
    min-width: 0;
    max-width: 100%;
}

.xgp-home .shortcut-card {
    display: flex;
    flex-direction: row;
    align-items: center;
    gap: 16px;
    min-width: 0;
    min-height: 124px;
    height: 100%;
    padding: 23px;
    border: 1px solid rgba(255, 255, 255, 0.8);
    border-radius: var(--xgp-radius);
    background: linear-gradient(135deg, #7afffb, #ff6161);
    color: #23343c;
    box-shadow: var(--xgp-shadow);
    text-align: left;
    text-decoration: none;
    transition: transform 180ms ease, box-shadow 180ms ease;
}

.xgp-home .shortcut-icon {
    display: flex;
    flex: 0 0 54px;
    align-items: center;
    justify-content: center;
    width: 54px;
    height: 54px;
    padding: 3px;
    border-radius: 17px;
    background: rgba(255, 255, 255, 0.85);
    box-shadow: 0 5px 12px rgba(32, 44, 77, 0.1);
}

.xgp-home .shortcut-icon img {
    display: block;
    max-width: 100%;
}

.xgp-home .shortcut-card > div:last-child {
    min-width: 0;
}

.xgp-home .shortcut-title {
    margin-bottom: 4px;
    color: #20323a;
    font-size: 18px;
    font-weight: 750;
    line-height: 1.45;
    overflow-wrap: anywhere;
}

.xgp-home .shortcut-desc {
    color: #1f2d35;
    font-size: 13px;
    line-height: 1.5;
    overflow-wrap: anywhere;
}

.xgp-home .el-card,
.xgp-home .el-card:hover {
    margin: 0 0 24px;
    border: 1px solid var(--xgp-line);
    border-radius: var(--xgp-radius);
    background: var(--xgp-surface);
    box-shadow: var(--xgp-shadow);
    overflow: visible;
}

.xgp-home .el-card__header {
    padding: 28px 30px 0;
    border: 0;
    border-radius: var(--xgp-radius) var(--xgp-radius) 0 0;
    background: transparent;
}

.xgp-home .el-card__title {
    color: var(--xgp-text);
    font-size: 23px;
    font-weight: 750;
    letter-spacing: -0.025em;
    line-height: 1.4;
}

.xgp-home .xgp-form-description {
    margin: 8px 0 0;
    color: var(--xgp-muted);
    font-size: 14px;
    line-height: 1.7;
    overflow-wrap: anywhere;
}

.xgp-home #activate { scroll-margin-top: 16px; }
.xgp-home .xgp-card-heading { display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:6px 14px; }
.xgp-home .xgp-card-query { font-size:14px; font-weight:600; color:#075c63; padding:6px 0; text-decoration:none; }
.xgp-home .xgp-card-query:hover { text-decoration:underline; }
.xgp-home .xgp-form-description.prefilled { color: #106445; }
.xgp-home .xgp-form-description.prefill-expired { color: var(--el-color-danger); }

.xgp-home .el-card__body {
    min-width: 0;
    padding: 24px 30px 30px;
}

.xgp-home .el-card__body form {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 22px 24px;
}

.xgp-home .el-form-item {
    min-width: 0;
    margin: 0;
}

.xgp-home .el-form-item__label {
    margin-bottom: 9px;
    color: #354453;
    font-size: 14px;
    font-weight: 650;
    line-height: 1.5;
}

.xgp-home .el-form-item__label.is-required::before {
    color: #b73440;
}

.xgp-home .el-input {
    display: flex;
    min-width: 0;
}

.xgp-home .el-input__inner {
    min-width: 0;
    width: 100%;
    height: 54px;
    padding: 0 16px;
    border: 1px solid #cbd3dd;
    border-radius: 14px;
    background: #fafbfc;
    color: #263747;
    font-size: 16px;
    line-height: 1.5;
    transition: border-color 160ms ease, background-color 160ms ease, box-shadow 160ms ease;
}

.xgp-home .el-input__inner::placeholder {
    color: #687585;
    opacity: 1;
}

.xgp-home .el-input__icon {
    left: 17px;
    color: #627383;
    font-size: 17px;
    pointer-events: none;
}

.xgp-home .el-input__icon + .el-input__inner {
    padding-left: 46px;
}

.xgp-home .el-input__inner:focus {
    border-color: var(--xgp-focus);
    outline: 3px solid rgba(7, 94, 104, 0.2);
    outline-offset: 2px;
    background: #fff;
    box-shadow: none;
}

.xgp-home .el-input__inner:focus-visible {
    outline-color: var(--xgp-focus);
}

.xgp-home .udid-field [hidden],
.xgp-home .udid-guide[hidden],
.xgp-home .udid-guide [hidden] { display: none !important; }
.xgp-home .udid-field { scroll-margin-top: 20px; }
.xgp-home .udid-line, .xgp-home .udid-tools {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 6px 14px;
}
.xgp-home .udid-line { justify-content: space-between; margin-bottom: 9px; }
.xgp-home .udid-line .el-form-item__label { margin: 0; }
.xgp-home .udid-prefs {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 4px 0;
    margin: -4px 0;
    cursor: pointer;
    color: #47596b;
    font-size: 13px;
    line-height: 21px;
}
.xgp-home .udid-prefs input { margin: 0; width: 16px; height: 16px; accent-color: var(--xgp-focus); }
.xgp-home .udid-input {
    align-items: center;
    border: 1px solid #cbd3dd;
    border-radius: 14px;
    background: #fafbfc;
}
.xgp-home .udid-input:focus-within {
    border-color: var(--xgp-focus);
    outline: 3px solid rgba(7, 94, 104, 0.2);
    outline-offset: 2px;
    background: #fff;
}
.xgp-home .udid-input .el-input__inner {
    height: 52px;
    padding-right: 8px;
    border: 0;
    outline: none;
    background: transparent;
}
.xgp-home .udid-actions { flex: none; padding: 5px 5px 5px 0; }
.xgp-home .udid-get, .xgp-home .udid-guide button {
    min-height: 42px;
    padding: 8px 16px;
    border: 0;
    border-radius: 10px;
    background: #08756f;
    color: #fff;
    font-size: 14px;
    font-weight: 650;
    line-height: 1.5;
    cursor: pointer;
    white-space: nowrap;
}
.xgp-home .udid-get:hover, .xgp-home .udid-get[aria-expanded="true"] { background: var(--xgp-focus); }
.xgp-home .udid-tools { justify-content: flex-end; }
.xgp-home .udid-link {
    padding: 6px 0 0;
    border: 0;
    background: transparent;
    color: var(--xgp-focus);
    font-size: 14px;
    font-weight: 650;
    line-height: 21px;
    cursor: pointer;
}
.xgp-home .udid-link:hover { text-decoration: underline; }
.xgp-home .udid-guide {
    grid-column: 1 / -1;
    display: flex;
    align-items: center;
    gap: 14px;
    padding: 14px 18px;
    border: 1px solid #b8d7fa;
    border-radius: 14px;
    background: #eef6ff;
    color: #24476b;
    font-size: 15px;
    line-height: 1.6;
    overflow-wrap: anywhere;
}
.xgp-home .udid-guide .fa-safari { color: #126ace; font-size: 28px; }
.xgp-home .udid-guide strong { color: #104e90; font-weight: 700; }
.xgp-home .udid-guide p { margin: 0; }
.xgp-home .udid-guide-title { display: block; margin-bottom: 3px; font-size: 16px; }
.xgp-home .udid-guide button { margin-left: auto; background: #105da8; }
.xgp-home .udid-guide button:hover { background: #104e90; }
@media (max-width: 760px) {
    .xgp-home .udid-guide {
        display: grid;
        grid-template-columns: auto minmax(0, 1fr);
        align-items: start;
        gap: 12px 10px;
        padding: 14px;
        font-size: 14px;
    }
    .xgp-home .udid-guide .fa-safari { font-size: 22px; }
    .xgp-home .udid-guide button { grid-column: 1 / -1; width: 100%; min-height: 44px; white-space: normal; }
    .xgp-home .udid-get { min-height: 44px; padding: 8px 12px; }
    .xgp-home .udid-actions { padding: 4px 4px 4px 0; }
}
@media (max-width: 359px) {
    .xgp-home .udid-input .el-input__icon { display: none; }
    .xgp-home .udid-input .el-input__inner { padding-left: 12px; }
}
.xgp-home .udid-note:empty { display: none; }
.xgp-home .udid-note { margin-top: 8px; color: var(--xgp-focus); font-size: 14px; overflow-wrap: anywhere; }
.xgp-home .udid-note.udid-error { color: var(--el-color-danger); }
.xgp-home .udid-complete { display: block; color: var(--xgp-text); font-family: monospace; }

.xgp-home .el-button {
    min-height: 48px;
    font-size: 16px;
    line-height: 1.5;
}

.xgp-home .el-card__body form > .el-button {
    grid-column: 1 / -1;
}

.xgp-home .el-button--primary,
.xgp-home .el-button--primary.is-round {
    gap: 9px;
    min-height: 52px;
    padding: 12px 24px;
    border: 1px solid #253c43;
    border-radius: 15px;
    background: #253c43;
    color: #fff;
    font-weight: 650;
    box-shadow: 0 4px 12px rgba(37, 60, 67, 0.12);
    transition: background-color 160ms ease, border-color 160ms ease, transform 160ms ease;
}

.xgp-home .el-button--primary:active {
    transform: translateY(1px);
}

.xgp-home .el-button:disabled {
    opacity: 0.6;
    cursor: not-allowed;
    transform: none;
}

.xgp-home .el-alert {
    align-items: flex-start;
    gap: 12px;
    margin-bottom: 22px;
    padding: 16px 20px;
    border-radius: 18px;
}

.xgp-home .el-alert--error {
    border-color: #f2ced2;
    background: #fff1f3;
    color: #a12a37;
}

.xgp-home .el-alert__icon {
    flex: none;
    margin-top: 4px;
    font-size: 17px;
}

.xgp-home .el-alert__content {
    min-width: 0;
    font-size: 14px;
    line-height: 1.7;
    overflow-wrap: anywhere;
}

.xgp-home .el-footer {
    width: calc(100% - 48px);
    max-width: 1160px;
    margin: 0 auto;
    padding: 4px 0 30px;
    color: #606b7a;
    font-size: 13px;
    line-height: 1.8;
    text-align: center;
    overflow-wrap: anywhere;
}

.xgp-home .el-footer a {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-height: 44px;
    margin: 0;
    border-radius: 6px;
    color: inherit;
}

.xgp-home .el-dialog {
    padding: 24px;
    background: rgba(25, 38, 48, 0.48);
    backdrop-filter: blur(5px);
    -webkit-backdrop-filter: blur(5px);
}

.xgp-home .el-dialog__body {
    display: flex;
    flex-direction: column;
    width: 100%;
    max-width: 540px;
    max-height: calc(100vh - 48px);
    max-height: calc(100dvh - 48px);
    min-height: 0;
    border: 1px solid rgba(255, 255, 255, 0.85);
    border-radius: var(--xgp-radius);
    background: #fff;
    box-shadow: 0 24px 70px rgba(17, 30, 43, 0.22);
}

.xgp-home .el-dialog__header {
    flex: none;
    gap: 16px;
    padding: 16px 20px 16px 26px;
    border-bottom-color: var(--xgp-line);
}

.xgp-home .el-dialog__title {
    color: var(--xgp-text);
    font-size: 19px;
    font-weight: 700;
    overflow-wrap: anywhere;
}

.xgp-home .el-dialog__close {
    display: inline-flex;
    flex: 0 0 44px;
    align-items: center;
    justify-content: center;
    width: 44px;
    height: 44px;
    padding: 0;
    border-radius: 50%;
    background: #f2f4f7;
    color: #445261;
    font-size: 27px;
    line-height: 1;
}

.xgp-home .el-dialog__content {
    min-height: 0;
    padding: 24px 26px 28px;
    color: #394757;
    font-size: 15px;
    line-height: 1.85;
    overflow: auto;
    overscroll-behavior: contain;
    overflow-wrap: anywhere;
}

.xgp-home .el-dialog__content img,
.xgp-home .el-dialog__content video,
.xgp-home .el-dialog__content iframe {
    max-width: 100%;
}

.xgp-home .el-dialog__content img,
.xgp-home .el-dialog__content video {
    height: auto;
}

.xgp-home .el-dialog__content a {
    color: var(--xgp-focus);
    text-decoration: underline;
    text-underline-offset: 3px;
}

.xgp-home .el-dialog__content pre {
    max-width: 100%;
    white-space: pre-wrap;
    overflow-wrap: anywhere;
}

@media (hover: hover) and (pointer: fine) {
    .xgp-home .el-header__nav a:hover {
        background: #fff;
        color: #25363e;
        box-shadow: 0 4px 12px rgba(32, 44, 77, 0.08);
        transform: translateY(-1px);
    }

    .xgp-home .shortcut-card:hover {
        border-color: rgba(255, 255, 255, 0.8);
        box-shadow: 0 12px 28px rgba(32, 44, 77, 0.12);
        transform: translateY(-3px);
    }

    .xgp-home .el-button--primary:hover {
        border-color: #35545c;
        background: #35545c;
    }

    .xgp-home .el-dialog__close:hover {
        background: #e7edf1;
    }
}

@media (max-width: 980px) {
    .xgp-home .el-row {
        gap: 14px;
    }

    .xgp-home .shortcut-card {
        gap: 12px;
        padding: 20px 16px;
    }

    .xgp-home .shortcut-icon {
        flex-basis: 48px;
        width: 48px;
        height: 48px;
        border-radius: 15px;
    }

    .xgp-home .shortcut-title {
        font-size: 16px;
    }
}

@media (max-width: 760px) {
    .xgp-home .el-header {
        padding: 32px 20px;
        border-radius: 0 0 28px 28px;
    }

    .xgp-home .el-header__logo {
        gap: 14px;
        font-size: 32px;
    }

    .xgp-home .xgp-brand-icon {
        width: 68px;
        height: 68px;
        border-radius: 20px;
    }

    .xgp-home .el-container,
    .xgp-home .el-footer {
        width: calc(100% - 36px);
    }

    .xgp-home .el-container {
        margin-top: 28px;
    }

    .xgp-home .shortcut-card {
        flex-direction: column;
        gap: 12px;
        min-height: 162px;
        padding: 20px 12px;
        text-align: center;
    }

    .xgp-home .shortcut-title {
        font-size: 15px;
    }

    .xgp-home .shortcut-desc {
        font-size: 12px;
    }

    .xgp-home .el-card__body form {
        grid-template-columns: minmax(0, 1fr);
        gap: 20px;
    }

    .xgp-home .el-card__header {
        padding: 24px 24px 0;
    }

    .xgp-home .el-card__body {
        padding: 22px 24px 24px;
    }
}

@media (max-width: 560px) {
    .xgp-home .el-header {
        padding: 30px 16px 28px;
    }

    .xgp-home .el-header__logo {
        gap: 12px;
        font-size: 28px;
        letter-spacing: -0.025em;
    }

    .xgp-home .xgp-brand-icon {
        width: 64px;
        height: 64px;
        border-radius: 19px;
    }

    .xgp-home .xgp-hero-description {
        max-width: 340px;
        font-size: 15px;
    }

    .xgp-home .el-header__nav {
        gap: 7px;
        margin-top: 20px;
    }

    .xgp-home .el-header__nav a {
        gap: 6px;
        padding: 10px 13px;
        font-size: 13px;
    }

    .xgp-home .el-header__nav .fa {
        font-size: 14px;
    }

    .xgp-home .el-container,
    .xgp-home .el-footer {
        width: calc(100% - 32px);
    }

    .xgp-home .xgp-section-heading {
        display: block;
        margin-bottom: 14px;
    }

    .xgp-home .xgp-section-heading h2 {
        font-size: 22px;
    }

    .xgp-home .xgp-section-heading p {
        margin-top: 4px;
        font-size: 13px;
    }

    .xgp-home .el-row {
        grid-template-columns: minmax(0, 1fr);
        gap: 12px;
        margin-bottom: 26px;
    }

    .xgp-home .shortcut-card {
        flex-direction: row;
        justify-content: flex-start;
        gap: 16px;
        min-height: 98px;
        padding: 19px 22px;
        border-radius: 24px;
        text-align: left;
    }

    .xgp-home .shortcut-icon {
        flex-basis: 52px;
        width: 52px;
        height: 52px;
        border-radius: 16px;
    }

    .xgp-home .shortcut-title {
        font-size: 17px;
    }

    .xgp-home .shortcut-desc {
        font-size: 13px;
    }

    .xgp-home .el-card__header {
        padding: 24px 20px 0;
    }

    .xgp-home .el-card__title {
        font-size: 22px;
    }

    .xgp-home .el-card__body {
        padding: 22px 20px 24px;
    }

    .xgp-home .el-alert {
        padding: 15px 17px;
    }

    .xgp-home .el-dialog {
        padding: 16px;
    }

    .xgp-home .el-dialog__body {
        max-height: calc(100vh - 32px);
        max-height: calc(100dvh - 32px);
        border-radius: 24px;
    }

    .xgp-home .el-dialog__header {
        padding: 14px 16px 14px 20px;
    }

    .xgp-home .el-dialog__content {
        padding: 20px;
    }
}

@media (prefers-reduced-motion: reduce) {
    .xgp-home *,
    .xgp-home *::before,
    .xgp-home *::after {
        animation-duration: 0.01ms !important;
        animation-iteration-count: 1 !important;
        transition-duration: 0.01ms !important;
        scroll-behavior: auto !important;
    }

    .xgp-home .el-header__nav a:hover,
    .xgp-home .shortcut-card:hover,
    .xgp-home .el-button--primary:active {
        transform: none;
    }
}

@media (max-width: 600px) {
    .xgp-home .el-header__nav.xgp-nav-has-purchase {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        width: min(100%, 340px);
        margin-inline: auto;
    }
}
.xgp-home .xgp-latest .xgp-section-heading {
    display: flex;
    align-items: center;
    gap: 4px 8px;
    margin: 0 0 10px;
}
.xgp-home .xgp-latest-nav {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 0 18px;
}
.xgp-home .xgp-latest-nav a {
    padding: 10px 0;
    color: var(--xgp-focus);
    font-size: 14px;
    font-weight: 600;
    text-decoration: none;
}
.xgp-home .xgp-latest-nav .fa { margin-right: 3px; }
.xgp-home .xgp-latest-list {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 0 24px;
}
.xgp-home .xgp-latest-item {
    display: flex;
    align-items: center;
    gap: 12px;
    min-width: 0;
    padding: 12px 0;
    border-top: 1px solid var(--xgp-line);
    color: var(--xgp-text);
    text-decoration: none;
}
.xgp-home .xgp-latest-item img {
    flex: none;
    width: 44px;
    height: 44px;
    border-radius: 11px;
    object-fit: cover;
    background: var(--xgp-bg);
}
.xgp-home .xgp-latest-info { min-width: 0; }
.xgp-home .xgp-latest-info strong,
.xgp-home .xgp-latest-info small {
    display: block;
    overflow: hidden;
    white-space: nowrap;
    text-overflow: ellipsis;
}
.xgp-home .xgp-latest-info strong { font-size: 15px; font-weight: 650; }
.xgp-home .xgp-latest-info small { font-size: 13px; color: var(--xgp-muted); }
.xgp-home .xgp-latest-item:hover strong,
.xgp-home .xgp-latest-nav a:hover { color: var(--xgp-focus); text-decoration: underline; }
@media (max-width: 980px) {
    .xgp-home .xgp-latest-list { grid-template-columns: repeat(3, minmax(0, 1fr)); }
}
@media (max-width: 760px) {
    .xgp-home .xgp-latest-list { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 0 14px; }
    .xgp-home .xgp-latest-item { gap: 8px; padding: 10px 0; }
    .xgp-home .xgp-latest-item img { width: 36px; height: 36px; border-radius: 9px; }
    .xgp-home .xgp-latest-info strong { font-size: 14px; }
    .xgp-home .xgp-latest-info small { font-size: 12px; }
}
@media (max-width: 420px) {
    .xgp-home .xgp-latest-nav { gap: 0 12px; }
    .xgp-home .xgp-latest-nav a { font-size: 13px; }
    .xgp-home .xgp-latest-nav .fa { display: none; }
}
<?php if ($activation): ?>
.xgp-home { overflow: hidden; }
.xgp-home .activation-layer {
    position: fixed; inset: 0; z-index: 10000; display: flex; overflow: auto;
    padding: max(18px,env(safe-area-inset-top)) 16px max(18px,env(safe-area-inset-bottom));
    background: rgba(12,35,43,.45);
    -webkit-backdrop-filter: blur(5px); backdrop-filter: blur(5px);
}
.xgp-home #activation-success {
    display: block; position: relative; inset: auto; margin: auto; flex: none;
    width: min(100%,424px); max-width: none; max-height: none; border: 0;
    border-radius: 24px; padding: 30px 24px 24px; color: #19353b; text-align: center;
    background: linear-gradient(180deg,#ecfaf6 0,#fff 145px);
    box-shadow: 0 22px 70px rgba(3,30,37,.2);
}
#activation-success .activation-tick { display:block; margin: 0 auto 14px; width:64px; height:64px; }
#activation-success h2 { margin:0; font-size:24px; font-weight:750; line-height:1.35; }
#activation-success p { margin:6px 0 22px; color:#5e747a; font-size:14px; }
#activation-success dl {
    margin:0 0 22px; padding:4px 16px; border-radius:16px; border:1px solid #e0ebe9;
    background:#f7faf9; text-align:left; font-size:14px;
}
#activation-success dl div { display:flex; align-items:baseline; gap:8px; justify-content:space-between; padding:12px 0; }
#activation-success dl div + div { border-top:1px solid #e1ebe9; }
#activation-success dt { color:#617479; flex:none; }
#activation-success dd { margin:0; text-align:right; font-weight:600; font-variant-numeric:tabular-nums; }
#activation-success .activation-until { color:#007769; }
#activation-success .activation-device { display:block; }
#activation-success .activation-device dd {
    text-align:left; font: 13px/1.55 ui-monospace,Menlo,Consolas,monospace; margin-top:4px;
    overflow-wrap:anywhere; user-select:all;
}
#activation-success .activation-go {
    display:flex; justify-content:center; gap:10px; align-items:center; min-height:50px;
    background:#07565a; color:white; border-radius:13px; text-decoration:none;
    font-weight:650; font-size:16px; box-shadow:0 4px 12px #07565a21;
}
#activation-success .activation-go:hover { background:#06484b; }
@media(max-width:370px){
    .xgp-home #activation-success { padding:22px 16px 16px; }
    #activation-success dl { padding:2px 12px; font-size:13px; }
    #activation-success .activation-device dd { font-size:12px; }
}
<?php endif; ?>
    </style>
</head>
<body class="xgp-home">
    <?php if ($activation): ?>
    <?php $escapeReceipt = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>
    <div class="activation-layer">
        <dialog id="activation-success" open aria-modal="true" aria-labelledby="activation-label" aria-describedby="activation-info">
            <svg class="activation-tick" viewBox="0 0 64 64" fill="none" aria-hidden="true">
                <circle cx="32" cy="32" r="32" fill="#d5f3e9"/>
                <circle cx="32" cy="32" r="24" fill="#07846c"/>
                <path d="m21 32 7.5 7.5L44 24" stroke="white" stroke-width="4" stroke-linecap="round" stroke-linejoin="round"/>
            </svg>
            <h2 id="activation-label">卡密激活成功</h2>
            <p id="activation-info">此设备已获得软件源访问权限</p>
            <dl aria-label="激活详情">
                <div><dt>卡密类型</dt><dd><?= $escapeReceipt($activation['type']) ?></dd></div>
                <div><dt>有效期</dt><dd><?= $escapeReceipt($activation['duration']) ?></dd></div>
                <div><dt>到期时间</dt><dd class="activation-until"><?= $escapeReceipt($activation['until']) ?></dd></div>
                <div class="activation-device"><dt>设备 UDID</dt><dd><?= $escapeReceipt($activation['device']) ?></dd></div>
            </dl>
            <a class="activation-go" href="/app.php" referrerpolicy="no-referrer">确认并进入应用中心
                <svg width="18" height="18" viewBox="0 0 20 20" fill="none" aria-hidden="true"><path d="M3 10h14m-6-6 6 6-6 6" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>
            </a>
        </dialog>
    </div>
    <div inert aria-hidden="true">
    <?php endif; ?>
    <header class="el-header">
        <div class="el-header__content">
            <a href="/" class="el-header__logo">
                <img class="xgp-brand-icon" src="<?= htmlspecialchars($xgpBrandIcon, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>" alt="" width="80" height="80">
                <?php echo htmlspecialchars($frontendTitle); ?>
            </a>
            <?php if (trim((string)$siteDescription) !== ''): ?><p class="xgp-hero-description"><?= htmlspecialchars($siteDescription, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></p><?php endif; ?>
            <nav class="el-header__nav<?= $purchaseUrl !== '' ? ' xgp-nav-has-purchase' : '' ?>" aria-label="首页导航">
                <a href="app.php"><i class="fa fa-th-large"></i> 应用中心</a>
                <?php if ($purchaseUrl !== ''): ?>
                <a id="xgp-purchase-entry" href="<?= htmlspecialchars($purchaseUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer" aria-label="购买卡密（在新窗口打开）"><i class="fa fa-shopping-cart" aria-hidden="true"></i> 购买卡密</a>
                <?php endif; ?>
                <a href="kami.php"><i class="fa fa-gift"></i> 领取卡密</a>
                <a href="docs.php"><i class="fa fa-book"></i> 文档</a>
            </nav>
        </div>
    </header>

    <main class="el-container" id="main-content">

        <?php if ($showNotice && ($visualNotice !== null || $announcement !== '')): ?>
        <div id="announcementModal" class="el-dialog" onclick="if(event.target===this)closeAnnouncement()">
            <div class="el-dialog__body">
                <div class="el-dialog__header">
                    <span class="el-dialog__title"><i class="fa fa-bullhorn" style="color: var(--el-color-primary); margin-right: 8px;"></i>公告</span>
                    <button class="el-dialog__close" onclick="closeAnnouncement()">&times;</button>
                </div>
                <?php if ($visualNotice !== null): ?>
                <div class="el-dialog__content">
                    <div id="src-news" data-notice="<?= htmlspecialchars(json_encode($visualNotice, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), ENT_QUOTES, 'UTF-8') ?>">
                        <?php // The JS renderer handles formatting. The fallback is always escaped text.
                        $noticeText = static function ($key) use ($visualNotice) {
                            $text = $visualNotice[$key];
                            if (!in_array($key, $visualNotice['formatted'] ?? [], true)) return $text;
                            $lines = preg_replace('~<br\s*/?>|</(?:li|p|div)>~i', "\n", $text);
                            return trim(html_entity_decode(strip_tags($lines), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                        }; ?>
                        <div><?= nl2br(htmlspecialchars(implode("\n", array_filter([
                            $visualNotice['greeting'], $visualNotice['title'],
                            $visualNotice['activationTitle'], $noticeText('activationText'),
                            $visualNotice['orderTitle'], $noticeText('orderText'),
                            $visualNotice['extraTitle'], $noticeText('extraText')
                        ], 'strlen')), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')) ?></div>
                        <?php if ($visualNotice['footer'] !== ''): ?>
                        <div class="sn-foot"><?= htmlspecialchars($noticeText('footer'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></div>
                        <?php endif; ?>
                    </div>
                </div>
                <?php else: ?>
                <div class="el-dialog__content"><?php echo $announcement; ?></div>
                <?php endif; ?>
            </div>
        </div>
        <script src="assets/js/index.js"></script>
        <?php endif; ?>

        <?php if ($showShortcutAfterActivate): ?>
        <div class="xgp-section-heading"><h2>添加软件源</h2><p>选择你的签名工具，一键订阅</p></div>
        <div class="el-row">
            <div class="el-col-8">
                <a href="nsk-sign://addsource/?url=<?php echo $appstoreUrl; ?>" class="shortcut-card">
                    <div class="shortcut-icon"><img src="uploads/quanneng.png" alt="全能签" style="width: 100%; height: 100%; object-fit: cover; border-radius: 12px;"></div>
                    <div>
                        <div class="shortcut-title">添加至全能签</div>
                        <div class="shortcut-desc">一键添加软件源</div>
                    </div>
                </a>
            </div>
            <div class="el-col-8">
                <a href="esign://addsource?url=<?php echo $appstoreUrl; ?>" class="shortcut-card">
                    <div class="shortcut-icon"><img src="uploads/qingsong.png" alt="轻松签" style="width: 100%; height: 100%; object-fit: cover; border-radius: 12px;"></div>
                    <div>
                        <div class="shortcut-title">添加至轻松签</div>
                        <div class="shortcut-desc">一键添加软件源</div>
                    </div>
                </a>
            </div>
            <div class="el-col-8">
                <a href="wnq-signtool://addsource?url=<?php echo $appstoreUrl; ?>" class="shortcut-card">
                    <div class="shortcut-icon"><img src="uploads/wanneng.png" alt="万能签" style="width: 100%; height: 100%; object-fit: cover; border-radius: 12px;"></div>
                    <div>
                        <div class="shortcut-title">添加至万能签</div>
                        <div class="shortcut-desc">一键添加软件源</div>
                    </div>
                </a>
            </div>
        </div>
        <?php endif; ?>
        <?php if ($error): ?>
        <div class="el-alert el-alert--error">
            <i class="fa fa-exclamation-circle el-alert__icon"></i>
            <div class="el-alert__content" role="alert"><?= htmlspecialchars($error, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></div>
        </div>
        <?php endif; ?>

        <div class="el-card" id="activate">
            <div class="el-card__header">
                <div class="xgp-card-heading"><span class="el-card__title">卡密激活</span>
                    <a class="xgp-card-query" href="buy.php#device">查询设备授权 →</a></div>
                <?php if ($prefillKey !== ''): ?>
                <p class="xgp-form-description prefilled" role="status"><i class="fa fa-check-circle" aria-hidden="true"></i> 卡密和 UDID 已填好，请核对后激活。</p>
                <?php elseif ($fromClaim): ?>
                <p class="xgp-form-description prefill-expired" role="alert">本次自动填写已失效，请手动填写卡密和对应的 UDID。无需重新领取。</p>
                <?php else: ?>
                <p class="xgp-form-description">填写卡密和 UDID，完成软件源授权</p>
                <?php endif; ?>
            </div>
            <?php if ($udidEnabled): ?>
            <!-- A separate form ensures requesting the profile never submits the card or device field. -->
            <form method="post" action="udid.php?action=profile" id="udid-download" hidden>
                <input type="hidden" name="consent" value="udid">
            </form>
            <?php endif; ?>
            <div class="el-card__body">
                <form method="POST" action="/index.php" aria-label="软件源卡密激活">
                    <div class="el-form-item">
                        <label for="xgp-card-key" class="el-form-item__label is-required">卡密</label>
                        <div class="el-input">
                            <i class="fa fa-key el-input__icon"></i>
                            <input id="xgp-card-key" autocapitalize="off" autocomplete="off" spellcheck="false" type="text" name="card_key" class="el-input__inner" placeholder="请输入卡密" value="<?= htmlspecialchars($prefillKey, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>" required>
                        </div>
                    </div>
                    <div class="el-form-item udid-field" id="udid-field">
                        <div class="udid-line">
                            <label for="xgp-device-id" class="el-form-item__label is-required">UDID</label>
                            <?php if ($udidEnabled): ?>
                            <label class="udid-prefs" id="udid-prefs" hidden><input type="checkbox" form="udid-download" name="remember" value="1" id="udid-remember">在此浏览器记住 UDID</label>
                            <?php endif; ?>
                        </div>
                        <div class="el-input udid-input">
                            <i class="fa fa-mobile el-input__icon"></i>
                            <input id="xgp-device-id" autocapitalize="off" autocomplete="off" spellcheck="false" type="text" name="device_id" class="el-input__inner" placeholder="请输入设备 UDID" maxlength="40" value="<?= htmlspecialchars(substr($deviceId, 0, 40), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>" required>
                            <?php if ($udidEnabled): ?>
                            <div class="udid-actions" id="udid-actions" hidden>
                                <button type="button" class="udid-get" id="udid-get" aria-expanded="false" aria-controls="udid-guide">获取 UDID</button>
                            </div>
                            <?php endif; ?>
                        </div>
                        <?php if ($udidEnabled): ?>
                        <output id="udid-complete" class="udid-note udid-complete" for="xgp-device-id" hidden></output>
                        <div class="udid-tools">
                            <button type="button" class="udid-link" id="udid-copy" hidden>复制 UDID</button>
                            <button type="button" class="udid-link" id="udid-clear" hidden>清除记录</button>
                        </div>
                        <p id="udid-status" class="udid-note" role="status" aria-live="polite"></p>
                        <?php endif; ?>
                    </div>
                    <?php if ($udidEnabled): ?>
                    <div id="udid-tip" class="udid-guide" hidden>
                        <i class="fab fa-safari" aria-hidden="true"></i>
                        <p>请用 <strong>iPhone 或 iPad 的 Safari</strong> 打开本站 HTTPS 首页获取 UDID。已有 UDID 可直接填写。</p>
                    </div>
                    <div id="udid-guide" class="udid-guide" hidden>
                        <i class="fab fa-safari" aria-hidden="true"></i>
                        <div>
                            <strong class="udid-guide-title" id="udid-guide-title">安装描述文件，自动填写 UDID</strong>
                            <p id="udid-instructions">下载后，请在 8 分钟内前往「设置 → 已下载描述文件」确认安装。设备只向本站回传 UDID，不会自动激活卡密。请勿分享描述文件。</p>
                        </div>
                        <button type="submit" class="udid-consent" id="udid-consent" form="udid-download">同意并下载描述文件</button>
                        <button type="button" id="udid-manual" hidden>手动填写</button>
                    </div>
                    <?php endif; ?>
                    <button type="submit" class="el-button el-button--primary is-round" style="width: 100%;">
                        <i class="fa fa-bolt"></i> 立即激活
                    </button>
                </form>
                <p class="xgp-form-description">若卡密来自推广订单，对应推广员可查看订单邮箱、订单号与绑定的设备 UDID，用于提供售后服务。</p>
            </div>
        </div>
        <?php if ($latestApps): ?>
        <section class="el-card xgp-latest" aria-labelledby="xgp-latest-title">
            <div class="el-card__body">
                <div class="xgp-section-heading">
                    <h2 id="xgp-latest-title">最新添加</h2>
                    <nav class="xgp-latest-nav" aria-label="按收费状态浏览应用">
                        <a href="app.php?type=paid#xgp-catalog-region"><i class="fa fa-lock" aria-hidden="true"></i>收费</a>
                        <a href="app.php?type=free#xgp-catalog-region"><i class="fa fa-lock-open" aria-hidden="true"></i>免费</a>
                        <a href="app.php">查看全部 <i class="fa fa-angle-right" aria-hidden="true"></i></a>
                    </nav>
                </div>
                <div class="xgp-latest-list">
                    <?php foreach ($latestApps as $app):
                        $appName = (string)$app['name'];
                        $appVersion = trim((string)($app['nickname'] ?? ''));
                        $appIcon = xgpBrandIconUrl($app['image'] ?? '');
                    ?>
                    <a class="xgp-latest-item" data-app-id="<?= (int)$app['id'] ?>" href="app.php?search=<?= rawurlencode($appName) ?>#xgp-catalog-region">
                        <img src="<?= htmlspecialchars($appIcon, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>" width="44" height="44" loading="lazy" alt="" referrerpolicy="no-referrer" onerror="this.onerror=null;this.src='/assets/site-overlay/source-mark.svg'">
                        <span class="xgp-latest-info">
                            <strong><?= htmlspecialchars($appName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></strong>
                            <small><?= (string)($app['bt2b'] ?? '') === '1' ? '收费' : '免费' ?> · <?= htmlspecialchars($appVersion !== '' ? $appVersion : '版本未知', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></small>
                        </span>
                    </a>
                    <?php endforeach; ?>
                </div>
            </div>
        </section>
        <?php endif; ?>
    </main>

    <footer class="el-footer">
        <?php if ($icpNumber || $copyright): ?>
        <div style="margin-top: 15px; line-height: 1.8;">
            <?php if ($icpNumber): ?><div><a href="https://beian.miit.gov.cn/" target="_blank" rel="noopener noreferrer" style="color: inherit; text-decoration: none; transition: color 0.3s ease;" onmouseover="this.style.color='var(--el-color-primary)'" onmouseout="this.style.color='inherit'"><?php echo htmlspecialchars($icpNumber); ?></a></div><?php endif; ?>
            <?php if ($copyright): ?><div><?php echo htmlspecialchars($copyright); ?></div><?php endif; ?>
        </div>
        <?php endif; ?>
    </footer>
    <?php if ($activation): ?></div><?php endif; ?>
    <script>console.log("\n %c Ning.Si软件源管理系统 %c by Ning.Si | https://github.com/XooUooX/iOS_AppStore ", "color:#fff;background:#409EFF;padding:5px 0;", "color:#eee;background:#444;padding:5px 10px;");</script>
</body>
</html>
