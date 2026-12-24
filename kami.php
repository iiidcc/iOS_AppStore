<?php
// Modified from XooUooX/iOS_AppStore (Ning.Si): responsive card claims, opt-in UDID fill and activation handoff.
// Upstream attribution and license notices are retained; see the distribution LICENSE.

/**
 * 卡密领取页面 - 用户前台自助领取卡密
 * 
 * @author Ning.Si
 * @version 1.0.4
 * @date 2026-02-13
 */
if (!is_file(__DIR__.'/install.lock')) {
    header('Location: ./install.php');
    exit;
}
define('IN_SYSTEM', true);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/class.database.php';
require_once __DIR__ . '/includes/class.cardkeyclaim.php';
require_once __DIR__ . '/includes/xgp-origin.php';
require_once __DIR__ . '/includes/xgp-mail.php';
if (session_status() === PHP_SESSION_NONE) session_start();
header('Cache-Control: private, no-store, max-age=0');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');

function claimJson(array $data, int $status=200): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
    exit;
}
function claimField(string $name): string {
    return is_string($_POST[$name] ?? null) ? $_POST[$name] : '';
}

$db = Database::getInstance();
$cardKeyClaim = new CardKeyClaim();
$error = $success = $claimedCardKey = $claimPrefill = '';
$batchId = 0;
$deviceUuid = $deviceName = '';
$siteSettings = [];
$settingNames = ['site_title', 'frontend_title', 'icp_number', 'copyright', 'card_claim_enabled', 'sourceicon', 'name', 'site_description', 'udid_enabled'];
$placeholders = implode(',', array_fill(0, count($settingNames), '?'));
$rows = $db->fetchAll("SELECT name, value FROM " . $db->getTable('config') . " WHERE name IN ($placeholders)", $settingNames);
foreach ($rows as $row) {
    $siteSettings[$row['name']] = $row['value'];
}

$claimEnabled = $siteSettings['card_claim_enabled'] ?? '1';
$csrf = $_SESSION['xgp_claim_csrf'] ??= bin2hex(random_bytes(32));
$verified = xgpMailVerified();
$activeBatches = [];
$paused = '';
if ($claimEnabled === '1') {
    try {
        if (!xgpUdidAvailable()) {
            $paused = '请通过本站的 HTTPS 地址访问领取页。';
        } elseif (!xgpMailCheckoutReady($db)) {
            $paused = '邮箱验证暂不可用，领取已暂停。';
        } else {
            $activeBatches = $cardKeyClaim->getActiveBatches();
        }
    } catch (Throwable $e) {
        $paused = '领取服务暂不可用，请稍后再试。';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = claimField('action');
    $mailAction = in_array($action,['mail_send','mail_verify','mail_logout'],true);
    if (!xgpUdidAvailable() || !hash_equals($csrf,claimField('csrf'))
        || ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '') === 'cross-site') {
        http_response_code(403);
        $error = '请刷新本站领取页面后操作。';
    } elseif ($claimEnabled !== '1' || $paused !== '' || !$activeBatches) {
        $error = $paused ?: '当前暂无可领取的卡密。';
    }
    if ($mailAction) {
        if ($error !== '') claimJson(['error'=>$error],http_response_code()===403 ? 403 : 503);
        if (!hash_equals($verified,claimField('buyer'))) {
            claimJson(['error'=>'邮箱验证已过期或已切换，请刷新页面。'],409);
        }
        try {
            if ($action === 'mail_logout') {
                xgpMailLogout();
                $verified = '';
            } else {
                if ($verified !== '') claimJson(['error'=>'如需更换邮箱，请先点击切换邮箱。'],409);
                if ($action === 'mail_send') {
                    xgpMailSendCode($db,claimField('email'));
                    claimJson(['sent'=>true]);
                }
                $verified = xgpMailVerify($db,claimField('email'),trim(claimField('code')));
            }
            // A verified purchase/claim prefill must not survive changing the shared mailbox.
            foreach ($_SESSION['xgp_claim_prefills'] ?? [] as $id=>$prefill) {
                if (!empty($prefill['mail'])) unset($_SESSION['xgp_claim_prefills'][$id]);
            }
            claimJson(['email'=>$verified]);
        } catch (InvalidArgumentException $e) {
            claimJson(['error'=>$e->getMessage()],400);
        } catch (Throwable $e) {
            claimJson(['error'=>'邮箱验证暂不可用，请稍后再试。'],503);
        }
    }
    $batchId = (int)claimField('batch_id');
    $deviceUuid = trim(claimField('device_uuid'));
    $deviceName = trim(claimField('device_name'));
    if ($error === '') {
        if ($action !== 'claim') {
            $error = '请刷新页面后重新领取。';
        } elseif ($verified === '' || !hash_equals($verified,claimField('buyer'))) {
            $error = '请先验证领取邮箱，或确认当前邮箱后重新领取。';
        } elseif ($batchId < 1) {
            $error = '请选择领取活动。';
        } elseif (!preg_match('/\A(?:[a-f0-9]{8}-[a-f0-9]{16}|[a-f0-9]{40})\z/i',$deviceUuid)) {
            $error = '请填写 8 位-16 位或旧设备的 40 位十六进制 UDID。';
        } else {
            require_once __DIR__.'/includes/xgp-monitor.php';
            xgpMonitorEvent($db,$deviceUuid,'频繁领卡');
            try {
                xgpMailRate($db,'claim-ip:'.($_SERVER['REMOTE_ADDR'] ?? ''),60,30);
                xgpMailRate($db,'claim-buyer:'.xgpMailBuyer(),60,10);
                $result = $cardKeyClaim->claimCard($batchId,$deviceUuid,$deviceName,$verified,claimField('claim_password'));
                if (!$result['success']) {
                    $error = $result['message'];
                } else {
                    $success = '领取成功！';
                    $claimedCardKey = $result['card_key'];
                    $pending = $_SESSION['xgp_claim_prefills'] ?? [];
                    $now = time();
                    foreach ($pending as $id=>$item) {
                        if ($item['expires'] <= $now) unset($pending[$id]);
                    }
                    $claimPrefill = bin2hex(random_bytes(16));
                    $pending[$claimPrefill] = [
                        'card'=>$claimedCardKey,'udid'=>$deviceUuid,'mail'=>true,
                        'expires'=>min($now+600,(int)$_SESSION['xgp_mail_verified']['until']),
                    ];
                    $_SESSION['xgp_claim_prefills'] = array_slice($pending,-5,null,true);
                }
            } catch (InvalidArgumentException $e) {
                $error = $e->getMessage();
            } catch (Throwable $e) {
                $error = '领取服务暂不可用，请稍后再试。';
            }
        }
    }
}
session_write_close();
require_once __DIR__ . '/includes/xgp-brand.php';
$xgpBrandIcon = xgpBrandIconUrl($siteSettings['sourceicon'] ?? '');
$siteTitle = xgpBrandSetting($siteSettings, ['site_title', 'frontend_title', 'name'], '软件源');
$frontendTitle = xgpBrandSetting($siteSettings, ['frontend_title', 'site_title', 'name'], '软件源');
$siteDescription = $siteSettings['site_description'] ?? '';
$icpNumber = $siteSettings['icp_number'] ?? '';
$copyright = $siteSettings['copyright'] ?? '';
$udidEnabled = !$success && !empty($activeBatches)
    && ($siteSettings['udid_enabled'] ?? '1') === '1' && xgpUdidAvailable();
// Match checkout: the profile form posts to this site and requires a valid Origin.
if ($udidEnabled) header('Referrer-Policy: same-origin');
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>卡密领取 - <?php echo htmlspecialchars($siteTitle); ?></title>
    <?php if ($udidEnabled): ?>
    <script src="assets/js/udid.js?v=20261215-1" defer></script>
    <?php endif; ?>
    <?php if (!$success && $activeBatches): ?>
    <script src="assets/js/claim-mail.js?v=1" defer></script>
    <?php endif; ?>
    <link rel="stylesheet" href="assets/css/tailwind.css">
    <link rel="stylesheet" href="assets/css/font-awesome.min.css">
    <link rel="stylesheet" href="assets/css/style.css">
<link rel="icon" href="<?= htmlspecialchars($xgpBrandIcon, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
<style id="xgp-front-design-20261212">
/* Frontend presentation only. Inline after existing styles; page rules follow. */
.xgp-front {
    --xgp-bg: #f4f5f7;
    --xgp-surface: #ffffff;
    --xgp-text: #1f2933;
    --xgp-muted: #606b7a;
    --xgp-line: #e7eaf0;
    --xgp-focus: #07505a;
    --xgp-radius: 28px;
    --xgp-shadow: 0 8px 30px rgba(32, 44, 77, 0.055);
    --xgp-hero: linear-gradient(135deg, #ff6161, #7afffb);
    --xgp-shortcut: linear-gradient(135deg, #7afffb, #ff6161);
    --el-color-primary: #07505a;
    --el-color-primary-light-3: #246873;
    --el-color-primary-light-5: #8bb8bd;
    --el-color-primary-light-7: #c4dddf;
    --el-color-primary-light-8: #dceced;
    --el-color-primary-light-9: #eef7f7;
    --el-color-success: #14734f;
    --el-color-danger: #b73440;
    --el-color-info: #606b7a;
    --el-text-color: #475362;
    --el-text-color-primary: #1f2933;
    --el-text-color-regular: #475362;
    --el-text-color-secondary: #606b7a;
    --el-border-color: #e7eaf0;
    --el-border-color-light: #e7eaf0;
    --el-bg-color: #ffffff;
    --el-fill-color: #e8edf1;
    --el-fill-color-light: #f3f5f7;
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

.xgp-front *,
.xgp-front *::before,
.xgp-front *::after {
    box-sizing: border-box;
}

.xgp-front button,
.xgp-front input,
.xgp-front select,
.xgp-front textarea {
    font: inherit;
}

.xgp-front button {
    min-height: 44px;
}

.xgp-front a,
.xgp-front button,
.xgp-front input,
.xgp-front select,
.xgp-front textarea {
    -webkit-tap-highlight-color: rgba(7, 80, 90, 0.14);
}

.xgp-front a:focus-visible,
.xgp-front button:focus-visible,
.xgp-front input:focus-visible,
.xgp-front select:focus-visible,
.xgp-front textarea:focus-visible,
.xgp-front summary:focus-visible,
.xgp-front [tabindex]:focus-visible {
    outline: 3px solid var(--xgp-focus);
    outline-offset: 4px;
}

.xgp-front .el-header {
    margin: 0;
    padding: 42px 24px 36px;
    border: 0;
    border-radius: 0 0 32px 32px;
    background: var(--xgp-hero);
    box-shadow: 0 8px 28px rgba(32, 44, 77, 0.06);
}

.xgp-front .el-header__content {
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

.xgp-front .el-header__logo {
    display: flex;
    flex-direction: column;
    align-items: center;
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

.xgp-front .xgp-brand-icon {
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

.xgp-front .xgp-hero-description {
    max-width: 620px;
    margin: 12px 0 0;
    color: #1f2d35;
    font-size: 16px;
    line-height: 1.7;
    overflow-wrap: anywhere;
}

.xgp-front .el-header__nav {
    display: flex;
    flex-wrap: wrap;
    justify-content: center;
    gap: 10px;
    max-width: 100%;
    margin-top: 24px;
}

.xgp-front .el-header__nav a {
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

.xgp-front .el-header__nav .fa {
    color: inherit;
    font-size: 15px;
}

.xgp-front .el-header__nav a[aria-current="page"] {
    border-color: #253c43;
    background: #253c43;
    color: #fff;
    box-shadow: 0 4px 12px rgba(37, 60, 67, 0.12);
}

.xgp-front .el-container {
    width: calc(100% - 48px);
    max-width: 1160px;
    min-width: 0;
    margin: 34px auto 0;
    padding: 0;
}

.xgp-front .el-page-header {
    margin-bottom: 24px;
}

.xgp-front .el-page-header__title {
    color: var(--xgp-text);
    font-size: 28px;
    font-weight: 750;
    letter-spacing: -0.025em;
    line-height: 1.35;
}

.xgp-front .el-page-header__subtitle {
    margin-top: 8px;
    color: var(--xgp-muted);
    font-size: 15px;
    line-height: 1.7;
}

.xgp-front .el-card {
    border-color: var(--xgp-line);
    border-radius: var(--xgp-radius);
    background: var(--xgp-surface);
    box-shadow: var(--xgp-shadow);
}

.xgp-front .el-form-item__label {
    margin-bottom: 9px;
    color: #354453;
    font-size: 14px;
    font-weight: 650;
    line-height: 1.5;
}

.xgp-front .el-form-item__label.is-required::before {
    color: #b73440;
}

.xgp-front .el-input {
    min-width: 0;
}

.xgp-front .el-input__inner,
.xgp-front .el-select {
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

.xgp-front .el-input__inner::placeholder {
    color: #687585;
    opacity: 1;
}

.xgp-front .el-input__icon {
    left: 17px;
    color: #627383;
    font-size: 17px;
    pointer-events: none;
}

.xgp-front .el-input__icon + .el-input__inner {
    padding-left: 46px;
}

.xgp-front .el-input__inner:focus,
.xgp-front .el-select:focus {
    border-color: var(--xgp-focus);
    outline: 3px solid rgba(7, 80, 90, 0.2);
    outline-offset: 2px;
    background: #fff;
    box-shadow: none;
}

.xgp-front .el-input__inner:focus-visible,
.xgp-front .el-select:focus-visible {
    outline-color: var(--xgp-focus);
}

.xgp-front .el-button {
    gap: 8px;
    min-height: 48px;
    padding: 11px 22px;
    border-radius: 14px;
    font-size: 16px;
    line-height: 1.5;
    font-weight: 600;
    text-align: center;
    white-space: normal;
    transition: background-color 160ms ease, border-color 160ms ease, box-shadow 160ms ease;
}

.xgp-front .el-button--primary,
.xgp-front .el-button--primary.is-round {
    min-height: 52px;
    padding: 12px 24px;
    border-color: #253c43;
    border-radius: 15px;
    background: #253c43;
    color: #fff;
    box-shadow: 0 4px 12px rgba(37, 60, 67, 0.12);
}

.xgp-front .el-button--success {
    border-color: #14734f;
    background: #14734f;
    color: #fff;
}

.xgp-front .el-button:disabled {
    opacity: 0.6;
    cursor: not-allowed;
}

.xgp-front .el-alert {
    align-items: flex-start;
    gap: 12px;
    margin-bottom: 22px;
    padding: 16px 20px;
    border-radius: 18px;
    font-size: 14px;
    line-height: 1.7;
}

.xgp-front .el-alert--error {
    border-color: #f2ced2;
    background: #fff1f3;
    color: #a12a37;
}

.xgp-front .el-alert--success {
    border-color: #cde9db;
    background: #edf8f2;
    color: #126545;
}

.xgp-front .el-alert > .fa,
.xgp-front .el-alert__icon {
    flex: none;
    margin-top: 4px;
    font-size: 17px;
}

.xgp-front .el-alert > div,
.xgp-front .el-alert__content {
    min-width: 0;
    font-size: 14px;
    line-height: 1.7;
    overflow-wrap: anywhere;
}

.xgp-front .el-footer {
    width: calc(100% - 48px);
    max-width: 1160px;
    margin: 0 auto;
    padding: 24px 0 30px;
    color: #606b7a;
    font-size: 13px;
    line-height: 1.8;
    text-align: center;
    overflow-wrap: anywhere;
}

.xgp-front .el-footer a {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-height: 44px;
    margin: 0;
    border-radius: 6px;
    color: inherit;
}

@media (hover: hover) and (pointer: fine) {
    .xgp-front .el-header__nav a:not([aria-current="page"]):hover {
        background: #fff;
        color: #25363e;
        box-shadow: 0 4px 12px rgba(32, 44, 77, 0.08);
        transform: translateY(-1px);
    }

    .xgp-front .el-button--primary:hover {
        border-color: #35545c;
        background: #35545c;
    }

    .xgp-front .el-button--success:hover {
        border-color: #115f43;
        background: #115f43;
    }
}

@media (max-width: 760px) {
    .xgp-front .el-header {
        padding: 32px 20px;
        border-radius: 0 0 28px 28px;
    }

    .xgp-front .el-header__logo {
        gap: 14px;
        font-size: 32px;
    }

    .xgp-front .xgp-brand-icon {
        width: 68px;
        height: 68px;
        border-radius: 20px;
    }

    .xgp-front .el-container,
    .xgp-front .el-footer {
        width: calc(100% - 36px);
    }

    .xgp-front .el-container {
        margin-top: 28px;
    }
}

@media (max-width: 560px) {
    .xgp-front .el-header {
        padding: 30px 16px 28px;
    }

    .xgp-front .el-header__logo {
        gap: 12px;
        font-size: 28px;
        letter-spacing: -0.025em;
    }

    .xgp-front .xgp-brand-icon {
        width: 64px;
        height: 64px;
        border-radius: 19px;
    }

    .xgp-front .xgp-hero-description {
        max-width: 340px;
        font-size: 15px;
    }

    .xgp-front .el-header__nav {
        gap: 7px;
        margin-top: 20px;
    }

    .xgp-front .el-header__nav a {
        gap: 6px;
        padding: 10px 13px;
        font-size: 13px;
    }

    .xgp-front .el-header__nav .fa {
        font-size: 14px;
    }

    .xgp-front .el-container,
    .xgp-front .el-footer {
        width: calc(100% - 32px);
    }

    .xgp-front .el-page-header__title {
        font-size: 24px;
    }

    .xgp-front .el-page-header__subtitle {
        font-size: 14px;
    }

    .xgp-front .el-alert {
        padding: 15px 17px;
    }
}

@media (prefers-reduced-motion: reduce) {
    .xgp-front *,
    .xgp-front *::before,
    .xgp-front *::after {
        animation-duration: 0.01ms !important;
        animation-iteration-count: 1 !important;
        transition-duration: 0.01ms !important;
        scroll-behavior: auto !important;
    }

    .xgp-front .el-header__nav a:hover {
        transform: none;
    }
}

/* Frontend content skin. Load after the original styles; PHP and handlers stay intact. */
.xgp-front.xgp-docs,
.xgp-front.xgp-kami {
    --el-color-primary: #07505a;
    --el-color-success: #14734f;
    --el-color-danger: #b73440;
    --el-border-color: #e7eaf0;
    --el-text-color: #475362;
    --el-text-color-primary: #1f2933;
    --xgp-content-shadow: 0 8px 30px rgba(32, 44, 77, .055);
    --xgp-content-radius: 22px;
    background: #f4f5f7;
    color: #475362;
    font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", "PingFang SC", "Hiragino Sans GB", "Microsoft YaHei", sans-serif;
    -webkit-text-size-adjust: 100%;
}

.xgp-front.xgp-docs .el-container,
.xgp-front.xgp-kami .el-container {
    width: 100%;
    min-width: 0;
    max-width: 1160px;
    margin: 0 auto;
    padding: 28px 24px 40px;
}

.xgp-front.xgp-docs .el-container *,
.xgp-front.xgp-kami .el-container * {
    box-sizing: border-box;
}

.xgp-front.xgp-docs .el-container :is(a, button, input, select):focus-visible,
.xgp-front.xgp-kami .el-container :is(a, button, input, select):focus-visible {
    outline: 3px solid #147a83;
    outline-offset: 4px;
}

.xgp-front.xgp-docs .el-button,
.xgp-front.xgp-kami .el-button {
    min-height: 48px;
    max-width: 100%;
    padding: 12px 22px !important;
    border-radius: 14px !important;
    font-size: 15px;
    font-weight: 650;
    line-height: 1.5;
    gap: 9px;
    text-align: center;
    text-decoration: none;
    transition: background-color .18s ease, border-color .18s ease, box-shadow .18s ease;
}

.xgp-front.xgp-docs .el-button--primary,
.xgp-front.xgp-kami .el-button--primary {
    border-color: #07505a;
    background: #07505a;
    color: #fff;
    box-shadow: 0 4px 12px rgba(7, 80, 90, .13);
}

.xgp-front.xgp-docs .el-button--primary:hover,
.xgp-front.xgp-kami .el-button--primary:hover {
    border-color: #063e46;
    background: #063e46;
    color: #fff;
}

.xgp-front.xgp-kami .el-button--success {
    border-color: #14734f;
    background: #14734f;
    color: #fff;
}

.xgp-front.xgp-kami .el-button--success:hover {
    border-color: #105c3f;
    background: #105c3f;
}

.xgp-front.xgp-kami .el-button:disabled {
    opacity: .6;
    cursor: not-allowed;
    box-shadow: none;
}

/* Documentation index and article hero. The article's original gradient is inline. */
.xgp-front.xgp-docs .docs-header,
.xgp-front.xgp-docs .el-container > div[style*="linear-gradient"] {
    position: relative;
    overflow: hidden;
    margin-bottom: 28px !important;
    padding: 38px 32px !important;
    border: 1px solid rgba(255, 255, 255, .7);
    border-radius: var(--xgp-content-radius) !important;
    background: linear-gradient(135deg, #ff6161, #7afffb) !important;
    color: #17333c !important;
    box-shadow: var(--xgp-content-shadow) !important;
    text-align: center;
    overflow-wrap: anywhere;
}

.xgp-front.xgp-docs .docs-header::before {
    background: radial-gradient(circle at 12% 0, rgba(255, 255, 255, .33), transparent 52%);
}

.xgp-front.xgp-docs .docs-header::after {
    background: rgba(255, 255, 255, .16);
}

.xgp-front.xgp-docs .docs-header-icon {
    width: 54px;
    height: 54px;
    margin-bottom: 14px;
    border: 1px solid rgba(255, 255, 255, .8);
    border-radius: 17px;
    background: rgba(255, 255, 255, .6);
    color: #07505a;
    font-size: 25px;
}

.xgp-front.xgp-docs .docs-header h1,
.xgp-front.xgp-docs .el-container > div[style*="linear-gradient"] > h1 {
    margin-bottom: 10px !important;
    color: #17333c;
    font-size: clamp(26px, 3.4vw, 36px) !important;
    line-height: 1.35;
    font-weight: 750;
    letter-spacing: -.5px;
}

.xgp-front.xgp-docs .docs-header p {
    color: #28464d;
    font-size: 15px;
    line-height: 1.7;
    font-weight: 500;
    opacity: 1;
}

.xgp-front.xgp-docs .docs-header-stats {
    gap: 48px;
    margin-top: 22px;
    padding-top: 20px;
    border-color: rgba(23, 51, 60, .14);
}

.xgp-front.xgp-docs .docs-header-stat-value {
    color: #17333c;
    font-size: 23px;
    line-height: 1.3;
    font-variant-numeric: tabular-nums;
}

.xgp-front.xgp-docs .docs-header-stat-label {
    margin-top: 5px;
    color: #28464d;
    font-size: 12px;
    opacity: 1;
}

.xgp-front.xgp-docs .docs-search {
    max-width: 600px;
    margin-bottom: 22px;
}

.xgp-front.xgp-docs .docs-search input {
    min-height: 54px;
    padding: 14px 18px 14px 54px;
    border: 1px solid #e0e5eb;
    border-radius: 16px;
    background: #fff;
    color: #1f2933;
    font-size: 16px;
    box-shadow: var(--xgp-content-shadow);
}

.xgp-front.xgp-docs .docs-search input::placeholder {
    color: #6b7683;
}

.xgp-front.xgp-docs .docs-search input:focus {
    border-color: #147a83;
    box-shadow: 0 0 0 4px rgba(20, 122, 131, .1);
}

.xgp-front.xgp-docs .docs-search button {
    left: 5px;
    width: 44px;
    height: 44px;
    border-radius: 12px;
    color: #5b6a76;
}

.xgp-front.xgp-docs .tabs {
    gap: 10px;
    margin-bottom: 26px;
    flex-wrap: wrap;
}

.xgp-front.xgp-docs .tab-btn {
    min-height: 44px;
    padding: 10px 24px;
    border: 1px solid #e1e6eb;
    border-radius: 13px;
    background: #fff;
    color: #475362;
    font-size: 14px;
    font-weight: 600;
    box-shadow: 0 3px 12px rgba(32, 44, 77, .025);
}

.xgp-front.xgp-docs .tab-btn:hover {
    border-color: #93c7c8;
    background: #f1fbfa;
    color: #07505a;
}

.xgp-front.xgp-docs .tab-btn.active {
    border-color: #07505a;
    background: #07505a;
    color: #fff;
    box-shadow: 0 4px 12px rgba(7, 80, 90, .14);
}

.xgp-front.xgp-docs .docs-grid {
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 20px;
    margin-bottom: 20px;
}

.xgp-front.xgp-docs .doc-card {
    min-width: 0;
    padding: 26px;
    border: 1px solid #e7eaf0;
    border-radius: var(--xgp-content-radius);
    background: #fff;
    box-shadow: var(--xgp-content-shadow);
    overflow-wrap: anywhere;
    transition: transform .2s ease, box-shadow .2s ease, border-color .2s ease;
}

.xgp-front.xgp-docs .doc-card::before {
    height: 4px;
    background: linear-gradient(90deg, #ff6161, #7afffb);
}

.xgp-front.xgp-docs .doc-card:hover {
    transform: translateY(-3px);
    border-color: #a1d5d2;
    box-shadow: 0 14px 34px rgba(32, 44, 77, .09);
}

.xgp-front.xgp-docs .doc-card-icon {
    width: 50px;
    height: 50px;
    border-radius: 16px;
    background: #eaf8f5;
    color: #07505a;
    font-size: 24px;
}

.xgp-front.xgp-docs .doc-card[data-category="help"] .doc-card-icon {
    background: #fff0eb;
    color: #ad4942;
}

.xgp-front.xgp-docs .doc-card[data-category="guide"] .doc-card-icon {
    background: #fff6e2;
    color: #8f641b;
}

.xgp-front.xgp-docs .doc-card h3 {
    margin-bottom: 12px;
    color: #1f2933;
    font-size: 18px;
    font-weight: 700;
    line-height: 1.55;
}

.xgp-front.xgp-docs .doc-card p {
    color: #596673;
    font-size: 14px;
    line-height: 1.8;
}

.xgp-front.xgp-docs .doc-card .doc-meta {
    gap: 10px;
    margin-top: 4px;
    padding-top: 16px;
    border-top: 1px solid #edf0f3;
    color: #65727f;
    font-size: 12px;
    flex-wrap: wrap;
}

.xgp-front.xgp-docs .doc-category {
    padding: 4px 10px;
    border-radius: 8px;
    background: #eef8f5;
    color: #07505a;
    font-weight: 600;
}

.xgp-front.xgp-docs .empty {
    padding: 64px 24px;
    border: 1px solid #e7eaf0;
    border-radius: var(--xgp-content-radius);
    background: #fff;
    color: #596673;
    box-shadow: var(--xgp-content-shadow);
}

.xgp-front.xgp-docs .empty i {
    color: #739591;
    font-size: 46px;
    opacity: 1;
}

/* Reading view. Long preformatted content scrolls inside its own box. */
.xgp-front.xgp-docs .el-container > div[style*="linear-gradient"] .doc-meta {
    justify-content: center;
    gap: 22px;
    flex-wrap: wrap;
    color: #28464d;
    font-size: 13px;
}

.xgp-front.xgp-docs .breadcrumb {
    min-width: 0;
    margin: 0 0 22px;
    color: #64717d;
    font-size: 13px;
    flex-wrap: wrap;
    overflow-wrap: anywhere;
}

.xgp-front.xgp-docs .breadcrumb a {
    display: inline-flex;
    align-items: center;
    min-height: 44px;
    gap: 6px;
    color: #07505a;
    font-weight: 600;
}

.xgp-front.xgp-docs .doc-wrapper {
    display: flex;
    gap: 24px;
    align-items: flex-start;
}

.xgp-front.xgp-docs .doc-sidebar {
    flex: 0 0 246px;
    min-width: 0;
    order: 1;
}

.xgp-front.xgp-docs .doc-main {
    flex: 1 1 0;
    min-width: 0;
    max-width: 100%;
    order: 2;
}

.xgp-front.xgp-docs .sidebar-card {
    border: 1px solid #e7eaf0;
    border-radius: 18px;
    background: #fff;
    box-shadow: var(--xgp-content-shadow);
}

.xgp-front.xgp-docs .sidebar-card-header {
    padding: 18px;
    border-bottom: 1px solid #e4eeeb;
    background: #edf8f4;
    color: #07505a;
    font-size: 14px;
    font-weight: 700;
}

.xgp-front.xgp-docs .sidebar-item {
    padding: 0;
    border-color: #eef0f3;
}

.xgp-front.xgp-docs .sidebar-item a {
    display: flex;
    align-items: center;
    min-height: 48px;
    padding: 13px 18px;
    color: #475362;
    font-size: 14px;
    line-height: 1.65;
    overflow-wrap: anywhere;
}

.xgp-front.xgp-docs .sidebar-item a:hover {
    padding-left: 18px;
    background: #f5faf8;
    color: #07505a;
}

.xgp-front.xgp-docs .sidebar-item.active {
    background: #eef8f5;
}

.xgp-front.xgp-docs .sidebar-item.active a {
    color: #07505a;
}

.xgp-front.xgp-docs .sidebar-item.active::before {
    background: #ff7770;
}

.xgp-front.xgp-docs .doc-content {
    min-width: 0;
    max-width: 100%;
    margin-bottom: 24px !important;
    padding: 32px 36px !important;
    border: 1px solid #e7eaf0 !important;
    border-radius: var(--xgp-content-radius) !important;
    background: #fff !important;
    color: #475362;
    font-size: 15px;
    line-height: 1.85;
    overflow-wrap: anywhere;
    box-shadow: var(--xgp-content-shadow) !important;
}

.xgp-front.xgp-docs .doc-content > :first-child {
    margin-top: 0;
}

.xgp-front.xgp-docs .doc-content > :last-child {
    margin-bottom: 0;
}

.xgp-front.xgp-docs .doc-content :is(h1, h2, h3, h4, h5, h6) {
    color: #1f2933;
    font-weight: 700;
    line-height: 1.5;
    scroll-margin-top: 100px;
}

.xgp-front.xgp-docs .doc-content h1 {
    margin: 30px 0 18px;
    font-size: 28px;
}

.xgp-front.xgp-docs .doc-content h2 {
    margin: 30px 0 16px;
    padding-bottom: 12px;
    border-bottom: 1px solid #e7eee9;
    font-size: 22px;
}

.xgp-front.xgp-docs .doc-content h3 {
    font-size: 18px;
}

.xgp-front.xgp-docs .doc-content :is(p, li) {
    color: #475362;
    line-height: 1.85;
}

.xgp-front.xgp-docs .doc-content a {
    color: #07505a;
    text-decoration: underline;
    text-decoration-color: #a8d6cf;
    text-underline-offset: 3px;
}

.xgp-front.xgp-docs .doc-content a:hover {
    color: #a34842;
    text-decoration-color: currentColor;
}

.xgp-front.xgp-docs .doc-content code {
    padding: 3px 7px;
    border-radius: 6px;
    background: #f3f6f6;
    color: #975044;
    font-family: ui-monospace, SFMono-Regular, Consolas, "Liberation Mono", monospace;
    font-size: .88em;
}

.xgp-front.xgp-docs .doc-content pre {
    display: block;
    min-width: 0;
    max-width: 100%;
    margin: 18px 0;
    padding: 20px;
    border: 1px solid #263a45;
    border-radius: 14px;
    background: #1e2c35;
    color: #f0f6f5;
    overflow-x: auto;
    overscroll-behavior-x: contain;
    white-space: pre;
    overflow-wrap: normal;
    word-break: normal;
    -webkit-overflow-scrolling: touch;
}

.xgp-front.xgp-docs .doc-content pre code {
    padding: 0;
    border: 0;
    background: transparent;
    color: inherit;
    font-size: 13px;
    line-height: 1.75;
    white-space: pre;
    overflow-wrap: normal;
    word-break: normal;
}

.xgp-front.xgp-docs .doc-content blockquote {
    margin: 18px 0;
    padding: 16px 20px;
    border-left: 4px solid #79c7bb;
    border-radius: 0 12px 12px 0;
    background: #f0f9f6;
    color: #375952;
}

.xgp-front.xgp-docs .doc-content blockquote p:last-child {
    margin-bottom: 0;
}

.xgp-front.xgp-docs .doc-content table {
    display: block;
    width: 100%;
    max-width: 100%;
    margin: 20px 0;
    border: 1px solid #dfe7e5;
    border-radius: 12px;
    border-spacing: 0;
    border-collapse: collapse;
    overflow-x: auto;
    overscroll-behavior-x: contain;
    -webkit-overflow-scrolling: touch;
}

.xgp-front.xgp-docs .doc-content table :is(th, td) {
    min-width: 120px;
    padding: 12px 16px;
    border-color: #e4eae8;
    color: #475362;
    font-size: 14px;
}

.xgp-front.xgp-docs .doc-content table th {
    background: #eff7f3;
    color: #24544c;
    font-weight: 650;
}

.xgp-front.xgp-docs .doc-content table tr:hover {
    background: #f7faf9;
}

.xgp-front.xgp-docs .doc-content :is(img, video, iframe) {
    max-width: 100%;
    border-radius: 12px;
}

.xgp-front.xgp-docs .doc-content img {
    height: auto;
    border-color: #e7eaf0;
}

.xgp-front.xgp-docs .doc-content hr {
    margin: 26px 0;
    border: 0;
    border-top: 1px solid #e7eaf0;
}

/* The 404 template has an unclassed inline-styled state card. */
.xgp-front.xgp-docs .el-container > div[style*="60px 20px"] {
    margin: 12px 0 30px;
    padding: 64px 28px !important;
    border: 1px solid #e7eaf0;
    border-radius: var(--xgp-content-radius);
    background: #fff;
    box-shadow: var(--xgp-content-shadow);
}

.xgp-front.xgp-docs .el-container > div[style*="60px 20px"] > h1 {
    color: #07505a !important;
    font-size: clamp(64px, 12vw, 96px) !important;
    font-weight: 750;
    line-height: 1.15;
    letter-spacing: -4px;
}

.xgp-front.xgp-docs .el-container > div[style*="60px 20px"] > p {
    color: #596673 !important;
    line-height: 1.8;
}

/* Card-key claim: form, batch details, success and unavailable states. */
.xgp-front.xgp-kami .el-container {
    max-width: 800px;
}

.xgp-front.xgp-kami .xgp-page-heading {
    margin-bottom: 26px;
    padding: 34px 28px;
    border: 1px solid rgba(255, 255, 255, .7);
    border-radius: var(--xgp-content-radius);
    background: linear-gradient(135deg, #ff6161, #7afffb);
    color: #17333c;
    text-align: center;
    box-shadow: var(--xgp-content-shadow);
}

.xgp-front.xgp-kami .xgp-page-heading h1 {
    margin: 0 0 12px;
    color: #17333c;
    font-size: clamp(26px, 3.4vw, 34px);
    font-weight: 750;
    line-height: 1.35;
    letter-spacing: -.5px;
}

.xgp-front.xgp-kami .xgp-page-heading p {
    margin: 0;
    color: #28464d;
    font-size: 15px;
    line-height: 1.8;
    overflow-wrap: anywhere;
}

.xgp-front.xgp-kami .el-card {
    margin-bottom: 24px;
    border: 1px solid #e7eaf0 !important;
    border-radius: var(--xgp-content-radius);
    background: #fff !important;
    box-shadow: var(--xgp-content-shadow);
}

.xgp-front.xgp-kami .el-card:hover {
    border-color: #e7eaf0;
    box-shadow: var(--xgp-content-shadow);
}

.xgp-front.xgp-kami .el-card__header {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 22px 28px;
    border-bottom: 1px solid #e9efed;
    background: #fff;
}

.xgp-front.xgp-kami .el-card__header > i {
    display: inline-flex;
    flex: 0 0 38px;
    align-items: center;
    justify-content: center;
    height: 38px;
    border-radius: 12px;
    background: #eef8f4;
    color: #07505a !important;
    font-size: 18px;
}

.xgp-front.xgp-kami .el-card__title {
    color: #1f2933;
    font-size: 18px;
    font-weight: 700;
}

.xgp-front.xgp-kami .el-card__body {
    padding: 28px;
}

.xgp-front.xgp-kami .el-card[style] .el-card__body {
    padding-top: 18px;
}

.xgp-front.xgp-kami .el-card__body ul {
    margin-left: 20px !important;
    color: #596673 !important;
    font-size: 14px !important;
    line-height: 1.9 !important;
}

.xgp-front.xgp-kami .el-card__body li + li {
    margin-top: 7px;
}

.xgp-front.xgp-kami .el-form-item {
    min-width: 0;
    margin-bottom: 22px;
}

.xgp-front.xgp-kami .el-form-item__label {
    margin-bottom: 9px;
    color: #344550;
    font-size: 14px;
    font-weight: 650;
}

.xgp-front.xgp-kami .el-form-item small {
    color: #66737f !important;
    font-size: 12px;
    line-height: 1.7;
    overflow-wrap: anywhere;
}

.xgp-front.xgp-kami .el-input {
    min-width: 0;
}

.xgp-front.xgp-kami .el-input__inner,
.xgp-front.xgp-kami .el-select {
    width: 100%;
    min-width: 0;
    height: 52px;
    min-height: 48px;
    border: 1px solid #dfe5e9;
    border-radius: 13px;
    background: #fcfdfd;
    color: #273b46;
    font-size: 16px;
    line-height: 1.5;
    transition: border-color .18s ease, box-shadow .18s ease;
}

.xgp-front.xgp-kami .el-input__inner {
    padding-right: 14px;
}

.xgp-front.xgp-kami .el-input__icon + .el-input__inner,
.xgp-front.xgp-kami .el-select {
    padding-left: 44px !important;
}

.xgp-front.xgp-kami .el-select {
    padding-right: 28px;
    text-overflow: ellipsis;
}

.xgp-front.xgp-kami .el-input__icon {
    left: 16px;
    color: #70818b;
    font-size: 16px;
    pointer-events: none;
}

.xgp-front.xgp-kami .el-input__inner::placeholder {
    color: #6c7a86;
}

.xgp-front.xgp-kami .el-input__inner:focus,
.xgp-front.xgp-kami .el-select:focus {
    border-color: #147a83;
    box-shadow: 0 0 0 4px rgba(20, 122, 131, .1);
    background: #fff;
}

.xgp-front.xgp-kami .el-input__inner:disabled,
.xgp-front.xgp-kami .el-select:disabled {
    background: #f0f3f4;
    cursor: not-allowed;
}

.xgp-front.xgp-kami form > .el-button {
    width: 100%;
    min-height: 52px;
    margin-top: 4px;
    font-size: 16px;
}

/* Keep the action inside the input outline, with a separate, shrinkable text field. */
.xgp-kami .udid-field [hidden] { display: none !important; }
.xgp-kami .udid-line, .xgp-kami .udid-tools {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 6px 14px;
}
.xgp-kami .udid-line { justify-content: space-between; margin-bottom: 9px; }
.xgp-front.xgp-kami .udid-line .el-form-item__label { margin: 0; }
.xgp-kami .udid-prefs {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    color: #47596b;
    font-size: 13px;
    cursor: pointer;
}
.xgp-kami .udid-prefs input { width: 16px; height: 16px; margin: 0; accent-color: var(--xgp-focus); }
.xgp-kami .udid-input {
    display: flex;
    align-items: center;
    border: 1px solid #dfe5e9;
    border-radius: 13px;
    background: #fcfdfd;
}
.xgp-kami .udid-input:focus-within {
    border-color: #147a83;
    box-shadow: 0 0 0 4px rgba(20, 122, 131, .1);
    background: white;
}
.xgp-front.xgp-kami .el-container .udid-input input.el-input__inner {
    flex: 1 1 0%;
    height: 52px;
    padding-right: 8px;
    border: 0;
    outline: none;
    box-shadow: none;
    background: transparent;
}
.xgp-kami .udid-actions { padding: 4px 4px 4px 0; flex: none; }
.xgp-kami .udid-get, .xgp-kami .udid-guide button {
    border: 0;
    border-radius: 10px;
    padding: 8px 15px;
    background: #08756f;
    color: white;
    font-size: 14px;
    font-weight: 650;
    cursor: pointer;
    white-space: nowrap;
}
.xgp-kami .udid-get:hover, .xgp-kami .udid-get[aria-expanded="true"] { background: #07505a; }
.xgp-kami .udid-tools { justify-content: flex-end; }
.xgp-kami .udid-link {
    min-height: 36px;
    padding: 4px 0;
    background: transparent;
    border: 0;
    font-size: 14px;
    font-weight: 600;
    color: #07505a;
    cursor: pointer;
}
.xgp-kami .udid-link:hover { text-decoration: underline; }
.xgp-kami .udid-guide {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 13px 16px;
    margin-top: 12px;
    background: #eef6ff;
    border: 1px solid #b8d7fa;
    border-radius: 13px;
    color: #24476b;
    font-size: 14px;
    overflow-wrap: anywhere;
}
.xgp-kami .udid-guide i { font-size: 23px; color: #126ace; }
.xgp-kami .udid-guide strong { color: #104e90; }
.xgp-kami .udid-guide p { margin: 0; }
.xgp-kami .udid-guide button { margin-left: auto; background: #105da8; }
.xgp-kami .udid-guide button:hover { background: #104e90; }
.xgp-kami .udid-note { margin: 6px 0 0; font-size: 14px; color: #07505a; overflow-wrap: anywhere; }
.xgp-kami .udid-note:empty { display: none; }
.xgp-kami .udid-error { color: var(--el-color-danger); }
.xgp-kami .udid-complete { display: block; font-family: monospace; }
@media (max-width: 700px) {
    .xgp-kami .udid-guide { display: grid; grid-template-columns: auto minmax(0,1fr); align-items: start; gap: 10px; padding: 12px; }
    .xgp-kami .udid-guide button { grid-column: 1 / -1; width: 100%; white-space: normal; }
    .xgp-kami .udid-get { padding: 8px 11px; }
}
@media (max-width: 380px) {
    .xgp-kami .udid-input .el-input__icon { display: none; }
    .xgp-front.xgp-kami .udid-input .el-input__icon + .el-input__inner { padding-left: 12px !important; }
}

.xgp-front.xgp-kami #batchInfo {
    margin-bottom: 24px !important;
    padding: 20px !important;
    border: 1px solid #dceee7;
    border-radius: 15px !important;
    background: #f3faf6 !important;
    overflow-wrap: anywhere;
}

.xgp-front.xgp-kami #batchInfo > div {
    gap: 10px;
    flex-wrap: wrap;
}

.xgp-front.xgp-kami #batchInfo #batchName {
    color: #24544c;
    font-size: 15px;
    font-weight: 700 !important;
}

.xgp-front.xgp-kami #batchType {
    height: auto;
    padding: 4px 10px;
    border: 1px solid #d3e9de;
    border-radius: 8px;
    background: #e4f4e9;
    color: #225c45;
    font-size: 12px;
    line-height: 1.5;
}

.xgp-front.xgp-kami #batchDetails,
.xgp-front.xgp-kami #progressText,
.xgp-front.xgp-kami #remainingText {
    color: #526f64 !important;
    line-height: 1.7;
}

.xgp-front.xgp-kami .el-progress {
    height: 8px;
    margin: 14px 0;
    border-radius: 999px;
    background: #dfebe4;
}

.xgp-front.xgp-kami .el-progress-bar {
    border-radius: inherit;
    background: linear-gradient(90deg, #61a995, #a2d8c7);
}

.xgp-front.xgp-kami .el-alert {
    align-items: flex-start;
    gap: 12px;
    margin-bottom: 22px;
    padding: 17px 20px;
    border-radius: 15px;
    font-size: 14px;
    line-height: 1.7;
    overflow-wrap: anywhere;
}

.xgp-front.xgp-kami .el-alert > i {
    padding-top: 3px;
    font-size: 18px;
}

.xgp-front.xgp-kami .el-alert--error {
    border: 1px solid #f3d5d4;
    background: #fff1ef;
    color: #a23b3e;
}

.xgp-front.xgp-kami .el-alert--success {
    border: 1px solid #d0e8da;
    background: #edf8f0;
    color: #236345;
}

.xgp-front.xgp-kami .el-result {
    margin-bottom: 24px;
    padding: 30px;
    border: 1px solid #d8e8df;
    border-radius: var(--xgp-content-radius);
    background: #fff;
    box-shadow: var(--xgp-content-shadow);
}

.xgp-front.xgp-kami .el-result__title {
    margin-bottom: 14px;
    color: #416b58;
    font-size: 15px;
    font-weight: 600;
}

.xgp-front.xgp-kami .el-result__content {
    padding: 18px;
    border: 1px dashed #bdd9c8;
    border-radius: 12px;
    background: #f4faf6;
    color: #175c3d;
    font-family: ui-monospace, SFMono-Regular, Consolas, "Liberation Mono", monospace;
    font-size: 20px;
    line-height: 1.7;
    overflow-wrap: anywhere;
    word-break: break-all;
    user-select: all;
}

.xgp-front.xgp-kami .claim-actions {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(130px, 1fr));
    gap: 12px;
    margin-bottom: 20px;
}

.xgp-front.xgp-kami .claim-actions > .el-button {
    width: 100%;
    margin: 0 !important;
}

.xgp-front.xgp-kami .claim-actions .claim-again {
    color: var(--xgp-focus);
    background: #fff;
    border-color: #cfdee0;
}

.xgp-front.xgp-kami .claim-actions .claim-again:hover { background: #eef7f7; }

@media (max-width: 560px) {
    .xgp-front.xgp-kami .claim-actions { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; }
    .xgp-front.xgp-kami .claim-actions .claim-activate { grid-column: 1 / -1; }
    .xgp-front.xgp-kami .claim-actions > .el-button { padding: 11px 8px !important; }
}

.xgp-front.xgp-kami .el-empty {
    margin: 8px 0 24px;
    padding: 64px 28px;
    border: 1px solid #e7eaf0;
    border-radius: var(--xgp-content-radius);
    background: #fff;
    box-shadow: var(--xgp-content-shadow);
}

.xgp-front.xgp-kami .el-empty__icon {
    width: 84px;
    height: 84px;
    margin-bottom: 24px;
    border: 1px solid #e2eee9;
    border-radius: 26px;
    background: #eff8f4;
    color: #5c9182;
    font-size: 34px;
}

.xgp-front.xgp-kami .el-empty h3 {
    color: #273b46;
    font-size: 20px;
    font-weight: 700;
    line-height: 1.5;
}

.xgp-front.xgp-kami .el-empty p {
    color: #65727f !important;
    font-size: 14px;
    line-height: 1.8;
}

@media (max-width: 1024px) {
    .xgp-front.xgp-docs .docs-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }

    .xgp-front.xgp-docs .doc-sidebar {
        flex-basis: 215px;
    }

    .xgp-front.xgp-docs .doc-content {
        padding: 26px !important;
    }
}

@media (max-width: 768px) {
    .xgp-front.xgp-docs .el-container,
    .xgp-front.xgp-kami .el-container {
        padding: 20px 16px 30px;
    }

    .xgp-front.xgp-docs .docs-header,
    .xgp-front.xgp-docs .el-container > div[style*="linear-gradient"] {
        padding: 28px 20px !important;
        margin-bottom: 22px !important;
        border-radius: 20px !important;
    }

    .xgp-front.xgp-docs .docs-header h1,
    .xgp-front.xgp-docs .el-container > div[style*="linear-gradient"] > h1 {
        font-size: 26px !important;
    }

    .xgp-front.xgp-docs .docs-header-stats {
        gap: 38px;
        margin-top: 18px;
        padding-top: 16px;
    }

    .xgp-front.xgp-docs .docs-grid {
        grid-template-columns: minmax(0, 1fr);
        gap: 16px;
    }

    .xgp-front.xgp-docs .doc-card {
        padding: 24px;
        border-radius: 20px;
    }

    .xgp-front.xgp-docs .tabs {
        justify-content: center;
        gap: 8px;
        padding-bottom: 0;
    }

    .xgp-front.xgp-docs .tab-btn {
        flex: 1 1 0;
        min-width: 0;
        padding: 10px 8px;
    }

    .xgp-front.xgp-docs .doc-wrapper {
        flex-direction: column;
        gap: 20px;
    }

    .xgp-front.xgp-docs .doc-main {
        flex: auto;
        width: 100%;
        order: 1;
    }

    .xgp-front.xgp-docs .doc-sidebar {
        flex: auto;
        width: 100%;
        order: 2;
    }

    .xgp-front.xgp-docs .doc-content {
        padding: 24px 20px !important;
        border-radius: 20px !important;
        font-size: 15px;
    }

    .xgp-front.xgp-docs .doc-content pre {
        padding: 16px;
    }

    .xgp-front.xgp-docs .doc-content h1 {
        font-size: 24px;
    }

    .xgp-front.xgp-docs .doc-content h2 {
        font-size: 21px;
    }

    .xgp-front.xgp-docs .breadcrumb {
        margin-bottom: 16px;
    }

    .xgp-front.xgp-kami .xgp-page-heading {
        padding: 28px 22px;
        margin-bottom: 22px;
        border-radius: 20px;
    }

    .xgp-front.xgp-kami .el-card__header {
        padding: 22px;
    }

    .xgp-front.xgp-kami .el-card__body {
        padding: 24px 22px;
    }

    .xgp-front.xgp-kami .el-result {
        padding: 24px 20px;
    }

    .xgp-front.xgp-kami .el-result__content {
        padding: 16px;
        font-size: 18px;
    }
}

@media (max-width: 380px) {
    .xgp-front.xgp-docs .el-container,
    .xgp-front.xgp-kami .el-container {
        padding-right: 12px;
        padding-left: 12px;
    }

    .xgp-front.xgp-kami .el-card__body {
        padding-right: 16px;
        padding-left: 16px;
    }

    .xgp-front.xgp-kami #batchInfo {
        padding: 16px !important;
    }
}

@media (prefers-reduced-motion: reduce) {
    .xgp-front.xgp-docs .el-container *,
    .xgp-front.xgp-docs .el-container *::before,
    .xgp-front.xgp-docs .el-container *::after,
    .xgp-front.xgp-kami .el-container *,
    .xgp-front.xgp-kami .el-container *::before,
    .xgp-front.xgp-kami .el-container *::after {
        transition: none !important;
        animation: none !important;
    }

    .xgp-front.xgp-docs .doc-card:hover {
        transform: none;
    }
}

#claim-mail{margin-bottom:22px;padding-bottom:20px;border-bottom:1px solid var(--xgp-line)}
#claim-mail [hidden]{display:none!important}
#claim-mail .mail-line{display:flex;gap:8px;align-items:center;margin-top:8px}
#claim-mail .mail-line input{flex:1;min-width:0}
#claim-mail button{flex:none;padding:8px 12px;border:1px solid var(--xgp-line);border-radius:12px;font-size:14px;font-weight:600;color:#07505a;background:#eef7f7;cursor:pointer}
#claim-mail button:disabled{opacity:.6}
#claim-mail .mail-confirmed{display:flex;align-items:center;justify-content:space-between;gap:8px;color:#07505a;overflow-wrap:anywhere;font-size:14px}
#claim-mail .mail-status{font-size:13px;margin-top:8px;color:#606b7a}
#claim-mail .mail-status.bad{color:#a12a37}
</style>
</head>
<body class="xgp-front xgp-kami">
    <header class="el-header">
        <div class="el-header__content">
            <a href="/" class="el-header__logo">
                <img class="xgp-brand-icon" src="<?= htmlspecialchars($xgpBrandIcon, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>" alt="" width="72" height="72">
                <?php echo htmlspecialchars($frontendTitle); ?>
            </a>
            <?php if (trim((string)$siteDescription) !== ''): ?><p class="xgp-hero-description"><?= htmlspecialchars($siteDescription, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></p><?php endif; ?>
<nav class="el-header__nav" aria-label="网站导航">
                <a href="/"><i class="fa fa-key"></i> 卡密激活</a>
                <a href="/app.php"><i class="fa fa-th-large"></i> 应用中心</a>
                <a href="/docs.php"><i class="fa fa-book"></i> 文档</a>
            </nav>
        </div>
    </header>

    <div class="el-container">
        <div class="xgp-page-heading">
            <h1>领取卡密</h1>
            <p><?= $success ? '点「去激活」自动填好卡密和 UDID' : '验证邮箱，选择活动并填写设备信息' ?></p>
        </div>

        <?php if ($error): ?>
        <div class="el-alert el-alert--error">
            <i class="fa fa-exclamation-circle"></i>
            <div><?= htmlspecialchars($error, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></div>
        </div>
        <?php endif; ?>

        <?php if ($success): ?>
        <div class="el-alert el-alert--success">
            <i class="fa fa-check-circle"></i>
            <div><?= $success ?>请在邮箱验证有效期内尽快去激活，自动填写最多保留 10 分钟。</div>
        </div>

        <div class="el-result">
            <div class="el-result__title">您的卡密</div>
            <div class="el-result__content" id="claimedCardKey"><?php echo htmlspecialchars($claimedCardKey); ?></div>
        </div>

        <p style="text-align:center;line-height:1.8;margin:14px 0;font-size:14px">
            <?= !empty($result['mail_queued'])?'卡密邮件已加入发送队列。':'' ?>
            可在 <a href="buy.php#claims" style="color:#08756e;font-weight:600">我的订单 → 领取记录</a> 中找回卡密或申请补发。
        </p>
        <?php if ($claimPrefill !== ''): ?>
        <form id="claim-prefill" method="post" action="/index.php#activate" hidden>
            <input type="hidden" name="claim_prefill" value="<?= $claimPrefill ?>">
        </form>
        <?php endif; ?>
        <div class="claim-actions">
            <?php if ($claimPrefill !== ''): ?>
            <button type="submit" form="claim-prefill" class="el-button el-button--primary claim-activate">
                <i class="fa fa-bolt" aria-hidden="true"></i> 去激活
            </button>
            <?php endif; ?>
            <button type="button" onclick="copyCardKey()" class="el-button el-button--success">
                <i class="fa fa-copy"></i> 复制卡密
            </button>
            <a href="/kami.php" class="el-button claim-again">
                <i class="fa fa-refresh"></i> 再领一张
            </a>
        </div>

        <?php elseif ($claimEnabled !== '1'): ?>
        <div class="el-empty">
            <div class="el-empty__icon"><i class="fa fa-pause-circle"></i></div>
            <h3>卡密领取功能已暂停</h3>
            <p style="color: #909399; margin-top: 10px;">请稍后再来或联系管理员</p>
        </div>

        <?php elseif ($paused !== ''): ?>
        <div class="el-empty">
            <div class="el-empty__icon"><i class="fa fa-pause-circle"></i></div>
            <h3>卡密领取已暂停</h3>
            <p><?= htmlspecialchars($paused,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?></p>
        </div>
        <?php elseif (empty($activeBatches)): ?>
        <div class="el-empty">
            <div class="el-empty__icon"><i class="fa fa-inbox"></i></div>
            <h3>暂无可用领取活动</h3>
            <p style="color: #909399; margin-top: 10px;">请稍后再来或联系管理员</p>
        </div>

        <?php else: ?>
        <div class="el-card">
            <div class="el-card__header">
                <i class="fa fa-ticket" style="color: var(--el-color-primary);"></i>
                <span class="el-card__title">领取卡密</span>
            </div>
            <div class="el-card__body">
                <?php if ($udidEnabled): ?>
                <!-- Separate form: obtaining a profile must never submit a card claim or its password. -->
                <form method="post" action="udid.php?action=profile" id="udid-download" hidden>
                    <input type="hidden" name="consent" value="udid">
                    <input type="hidden" name="from" value="kami">
                    <input type="hidden" name="batch_id" value="">
                    <input type="hidden" name="device_name" value="">
                </form>
                <?php endif; ?>
                <form id="claim-mail" method="post" action="kami.php" aria-label="验证领取邮箱">
                    <div class="el-form-item__label is-required">领取邮箱</div>
                    <div id="claim-mail-inputs" <?= $verified !== '' ? 'hidden' : '' ?>>
                        <div class="mail-line">
                            <input type="email" class="el-input__inner" name="email" maxlength="254" required aria-label="领取邮箱"
                                   placeholder="请输入邮箱" autocomplete="email" autocapitalize="none" spellcheck="false">
                            <button type="button" id="claim-send">发送验证码</button>
                        </div>
                        <div class="mail-line" id="claim-code" hidden>
                            <input type="text" class="el-input__inner" name="code" maxlength="6" pattern="[0-9]{6}" inputmode="numeric"
                                   aria-label="邮箱验证码" placeholder="6 位验证码" autocomplete="one-time-code">
                            <button type="submit" id="claim-verify">验证邮箱</button>
                        </div>
                    </div>
                    <div class="mail-confirmed" id="claim-confirmed" <?= $verified === '' ? 'hidden' : '' ?>>
                        <span><i class="fa fa-check-circle" aria-hidden="true"></i> <strong><?= htmlspecialchars($verified,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?></strong> 已验证</span>
                        <button type="button" id="claim-switch">切换邮箱</button>
                    </div>
                    <p class="mail-status" role="status">领取记录将关联此邮箱，首次激活请使用领取时填写的设备。</p>
                    <noscript>请开启 JavaScript 后验证邮箱。</noscript>
                </form>
                <form method="POST" action="kami.php" id="claim-form" aria-label="卡密领取">
                    <input type="hidden" name="action" value="claim">
                    <input type="hidden" name="csrf" value="<?= $csrf ?>">
                    <input type="hidden" name="buyer" value="<?= htmlspecialchars($verified, ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?>">
                    <div class="el-form-item">
                        <label for="batchSelect" class="el-form-item__label is-required">选择领取活动</label>
                        <div class="el-input">
                            <i class="fa fa-ticket el-input__icon"></i>
                            <select name="batch_id" id="batchSelect" required class="el-select" style="padding-left: 35px;" onchange="updateBatchInfo()">
                                <option value="">请选择活动</option>
                                <?php foreach ($activeBatches as $batch): 
                                    $remaining = (int)$batch['available'];
                                ?>
                                <option value="<?= (int)$batch['id'] ?>" <?= (int)$batch['id'] === $batchId ? 'selected' : '' ?>
                                        data-total="<?php echo $batch['total_count']; ?>"
                                        data-used="<?php echo $batch['used_count']; ?>"
                                        data-remaining="<?php echo $remaining; ?>"
                                        data-type="<?php echo CardKeyClaim::getTypeName($batch['batch_type']); ?>"
                                        data-days="<?php echo $batch['expire_days']; ?>"
                                        data-remark="<?php echo htmlspecialchars($batch['remark']); ?>"
                                        data-password="<?= (string)($batch['password'] ?? '') !== '' ? '1' : '' ?>">
                                    <?php echo htmlspecialchars($batch['batch_name']); ?> (剩余<?php echo $remaining; ?>张)
                                </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>

                    <div id="batchInfo" class="hidden" style="background: #f5f7fa; border-radius: 4px; padding: 15px; margin-bottom: 18px;">
                        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px;">
                            <span style="font-weight: 500;" id="batchName">-</span>
                            <span class="el-tag" id="batchType">-</span>
                        </div>
                        <div style="font-size: 13px; color: #909399; margin-bottom: 10px;" id="batchDetails">-</div>
                        <div class="el-progress">
                            <div class="el-progress-bar" id="progressFill" style="width: 0%"></div>
                        </div>
                        <div style="display: flex; justify-content: space-between; font-size: 12px; color: #909399;">
                            <span id="progressText">0/0</span>
                            <span id="remainingText">剩余 0 张</span>
                        </div>
                    </div>

                    <div id="passwordField" class="el-form-item hidden">
                        <label for="xgp-claim-password" class="el-form-item__label is-required">领取口令</label>
                        <div class="el-input">
                            <i class="fa fa-lock el-input__icon"></i>
                            <input type="text" name="claim_password" id="xgp-claim-password" class="el-input__inner" placeholder="请输入领取口令">
                        </div>
                    </div>

                    <div class="el-form-item udid-field" id="udid-field">
                        <div class="udid-line">
                            <label for="xgp-device-uuid" class="el-form-item__label is-required">设备 UDID</label>
                            <?php if ($udidEnabled): ?>
                            <label class="udid-prefs" id="udid-prefs" hidden>
                                <input type="checkbox" form="udid-download" name="remember" value="1" id="udid-remember">在此浏览器记住 UDID
                            </label>
                            <?php endif; ?>
                        </div>
                        <div class="el-input udid-input">
                            <i class="fa fa-mobile el-input__icon"></i>
                            <input type="text" name="device_uuid" id="xgp-device-uuid" class="el-input__inner"
                                   placeholder="请输入设备 UDID" autocapitalize="off" autocomplete="off" spellcheck="false"
                                   pattern="[a-fA-F0-9]{8}-[a-fA-F0-9]{16}|[a-fA-F0-9]{40}" maxlength="40"
                                   value="<?= htmlspecialchars(substr($deviceUuid, 0, 40), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>" required>
                            <?php if ($udidEnabled): ?>
                            <div class="udid-actions" id="udid-actions" hidden>
                                <button type="button" class="udid-get" id="udid-get" aria-expanded="false" aria-controls="udid-guide">获取 UDID</button>
                            </div>
                            <?php endif; ?>
                        </div>
                        <?php if ($udidEnabled): ?>
                        <output id="udid-complete" class="udid-note udid-complete" for="xgp-device-uuid" hidden></output>
                        <div class="udid-tools">
                            <button type="button" class="udid-link" id="udid-copy" hidden>复制 UDID</button>
                            <button type="button" class="udid-link" id="udid-clear" hidden>清除记录</button>
                        </div>
                        <p id="udid-status" class="udid-note" role="status" aria-live="polite"></p>
                        <div id="udid-tip" class="udid-guide" hidden>
                            <i class="fab fa-safari" aria-hidden="true"></i>
                            <p>请用 <strong>iPhone 或 iPad 的 Safari</strong> 打开本页获取 UDID，也可以直接手动填写。</p>
                        </div>
                        <div id="udid-guide" class="udid-guide" hidden>
                            <i class="fab fa-safari" aria-hidden="true"></i>
                            <div>
                                <strong id="udid-guide-title">安装描述文件，自动填写 UDID</strong>
                                <p id="udid-instructions">下载后，请在 8 分钟内前往「设置 → 已下载描述文件」确认安装。设备仅向本站回传 UDID。本站会临时保留所选活动和设备名称，不保存领取口令，也不会自动领取。</p>
                            </div>
                            <button type="submit" id="udid-consent" form="udid-download">同意并下载描述文件</button>
                            <button type="button" id="udid-manual" hidden>手动填写</button>
                        </div>
                        <?php else: ?>
                        <small>例如：00000000-0000000000000000，也支持旧设备的 40 位 UDID。</small>
                        <?php endif; ?>
                    </div>

                    <div class="el-form-item">
                        <label for="xgp-device-name" class="el-form-item__label">设备名称 <small style="color: #909399; font-weight: normal;">(可选)</small></label>
                        <div class="el-input">
                            <i class="fa fa-tag el-input__icon"></i>
                            <input type="text" name="device_name" id="xgp-device-name" class="el-input__inner" maxlength="100"
                                   value="<?= htmlspecialchars($deviceName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>" placeholder="如: iPhone 14 Pro">
                        </div>
                    </div>

                    <button type="submit" class="el-button el-button--primary" id="claim-submit" <?= $verified === '' ? 'disabled' : '' ?>>
                        <i class="fa fa-gift"></i> 立即领取
                    </button>
                </form>
            </div>
        </div>

        <div class="el-card" style="background: #ecf5ff; border-color: #d9ecff;">
            <div class="el-card__header">
                <i class="fa fa-info-circle" style="color: var(--el-color-primary);"></i>
                <span class="el-card__title">领取说明</span>
            </div>
            <div class="el-card__body">
                <ul style="margin-left: 20px; color: #606266; font-size: 14px; line-height: 1.8;">
                    <li>请先验证领取邮箱，再选择可用的领取活动。</li>
                    <li><?= $udidEnabled ? '在 Safari 中点「获取 UDID」，或手动填写设备 UDID' : '请手动填写设备 UDID' ?>（支持 8 位-16 位或 40 位十六进制）</li>
                    <li>领取成功后，点击「去激活」即可在首页自动填好卡密和 UDID，也可复制卡密留存</li>
                    <li>找回卡密或补发邮件，请在「我的订单 → 领取记录」验证领取邮箱，无需重复领取</li>
                </ul>
            </div>
        </div>
        <?php endif; ?>
    </div>

    <footer class="el-footer">
        <?php if ($icpNumber || $copyright): ?>
        <div style="margin-top: 15px; line-height: 1.8;">
            <?php if ($icpNumber): ?><div><a href="https://beian.miit.gov.cn/" target="_blank" rel="noopener noreferrer" style="color: inherit; text-decoration: none; transition: color 0.3s ease;" onmouseover="this.style.color='var(--el-color-primary)'" onmouseout="this.style.color='inherit'"><?php echo htmlspecialchars($icpNumber); ?></a></div><?php endif; ?>
            <?php if ($copyright): ?><div><?php echo htmlspecialchars($copyright); ?></div><?php endif; ?>
        </div>
        <?php endif; ?>
    </footer>

    <script src="assets/js/kami.js"></script>
    <?php if ($error && $batchId && $claimEnabled === '1' && $activeBatches): ?>
    <script>updateBatchInfo();</script>
    <?php endif; ?>
    <script>console.log("\n %c Ning.Si软件源管理系统 %c by Ning.Si | https://github.com/XooUooX/iOS_AppStore ", "color:#fff;background:#409EFF;padding:5px 0;", "color:#eee;background:#444;padding:5px 10px;");</script>
</body>
</html>
