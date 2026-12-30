<?php
// Modified from XooUooX/iOS_AppStore (Ning.Si): catalog filters, pagination, source notices, purchase navigation and configurable branding.
// Upstream attribution and license notices are retained; see the distribution LICENSE.

/**
 * Ning.Si软件源 - 应用列表页面
 */

define('IN_SYSTEM', true);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/class.database.php';

$db = Database::getInstance();
// Read the latest saved announcement and purchase address on every page load.
header('Cache-Control: private, no-store, max-age=0');

// 获取网站设置
$siteSettings = [];
$settingNames = ['site_title', 'site_keywords', 'site_description', 'frontend_title', 'icp_number', 'copyright', 'sourceicon', 'name', 'message', 'payURL', 'xgp_pay_route', 'timezone', 'sourceURL', 'sourceURL_mode'];
$placeholders = implode(',', array_fill(0, count($settingNames), '?'));
$rows = $db->fetchAll("SELECT name, value FROM " . $db->getTable('config') . " WHERE name IN ($placeholders)", $settingNames);
foreach ($rows as $row) {
    $siteSettings[$row['name']] = $row['value'];
}
require_once __DIR__ . '/includes/xgp-brand.php';
require_once __DIR__ . '/includes/xgp-origin.php';
$xgpBrandIcon = xgpBrandIconUrl($siteSettings['sourceicon'] ?? '');
$siteTitle = xgpBrandSetting($siteSettings, ['site_title', 'frontend_title', 'name'], '软件源');
$frontendTitle = xgpBrandSetting($siteSettings, ['frontend_title', 'site_title', 'name'], '软件源');
$siteKeywords = $siteSettings['site_keywords'] ?? '';
$siteDescription = $siteSettings['site_description'] ?? '';
$icpNumber = $siteSettings['icp_number'] ?? '';
$copyright = $siteSettings['copyright'] ?? '';
$sourceIcon = $siteSettings['sourceicon'] ?? '';

// Catalog presentation queries only; no records or subscription settings are changed.
$totalApps = (int)($db->fetch("SELECT COUNT(*) as total FROM " . $db->getTable('category') . " WHERE status = 'normal'")['total'] ?? 0);
$freeApps = (int)($db->fetch("SELECT COUNT(*) as total FROM " . $db->getTable('category') . " WHERE status = 'normal' AND (bt2b IS NULL OR bt2b != '1')")['total'] ?? 0);
$paidApps = (int)($db->fetch("SELECT COUNT(*) as total FROM " . $db->getTable('category') . " WHERE status = 'normal' AND bt2b = '1'")['total'] ?? 0);
$recentApps = (int)($db->fetch("SELECT COUNT(*) as total FROM " . $db->getTable('category') . " WHERE status = 'normal' AND updatetime >= ?", [time() - 7 * 86400])['total'] ?? 0);

// Public catalog presentation of the saved source settings; no configuration writes.
function xgpCatalogTimezone(array $settings): DateTimeZone {
    $default = new DateTimeZone(date_default_timezone_get());
    $zone = xgpBrandSetting($settings, ['timezone']);
    if ($zone === '') return $default;
    try { return new DateTimeZone($zone); } catch (Exception $e) { return $default; }
}

function xgpCatalogSourceNotice($template, $settings, $database, $totalApps) {
    if (!is_string($template) || trim($template) === '') return '';
    $now = new DateTimeImmutable('now', xgpCatalogTimezone($settings));
    $values = [
        '[站点名称]' => xgpBrandSetting($settings, ['name', 'frontend_title', 'site_title'], '软件源'),
        '[刷新时间]' => $now->format('Y-m-d H:i:s'),
        '[到期时间]' => '请在签名工具中查看',
        '[软件个数]' => (string)$totalApps,
        '[设备ID]' => '网页端不提供设备标识',
        '[IP地址]' => (string)($_SERVER['REMOTE_ADDR'] ?? '未知'),
    ];
    if (strpos($template, '[更新数量]') !== false) {
        try {
            $start = $now->setTime(0, 0);
            $row = $database->fetch("SELECT COUNT(*) AS total FROM " . $database->getTable('category') . " WHERE status = 'normal' AND updatetime >= ? AND updatetime < ?", [$start->getTimestamp(), $start->modify('+1 day')->getTimestamp()]);
            $values['[更新数量]'] = isset($row['total']) ? (string)(int)$row['total'] : '暂不可用';
        } catch (Exception $error) {
            $values['[更新数量]'] = '暂不可用';
            error_log('Catalog notice daily count unavailable.');
        }
    }
    if (strpos($template, '[拉黑数量]') !== false) {
        try {
            $row = $database->fetch("SELECT COUNT(*) AS total FROM " . $database->getTable('blacklist') . " WHERE type = 1 AND (expire_time IS NULL OR expire_time > NOW())");
            $values['[拉黑数量]'] = isset($row['total']) ? (string)(int)$row['total'] : '暂不可用';
        } catch (Exception $error) {
            $values['[拉黑数量]'] = '暂不可用';
            error_log('Catalog notice blacklist count unavailable.');
        }
    }
    return strtr($template, $values);
}

$purchaseUrl = xgpPurchaseUrl($siteSettings['payURL'] ?? '', $siteSettings['xgp_pay_route'] ?? 'external');
$sourceNotice = xgpCatalogSourceNotice($siteSettings['message'] ?? '', $siteSettings, $db, $totalApps);


$searchKeyword = isset($_GET['search']) && is_string($_GET['search']) ? trim($_GET['search']) : '';
$appTypes = ['all'=>'全部','paid'=>'收费','free'=>'免费','1'=>'应用','2'=>'游戏','3'=>'影音','4'=>'工具','5'=>'插件'];
$typeIcons = ['all'=>'fa-th-large','paid'=>'fa-lock','free'=>'fa-lock-open','1'=>'fa-mobile-alt','2'=>'fa-gamepad','3'=>'fa-film','4'=>'fa-tools','5'=>'fa-puzzle-piece'];
$selectedType = isset($_GET['type']) && is_string($_GET['type']) && isset($appTypes[$_GET['type']]) ? $_GET['type'] : 'all';
// Only static SQL fragments are allowed. IDs reflect local insertion order,
// even for imported records with missing or identical timestamps.
$sortOptions = [
    'newest'  => ['最新添加', 'id DESC'],
    'updated' => ['最近更新', 'updatetime DESC, id DESC'],
    'oldest'  => ['最早添加', 'id ASC'],
];
$sort = isset($_GET['sort']) && is_string($_GET['sort']) && isset($sortOptions[$_GET['sort']]) ? $_GET['sort'] : 'newest';
$orderBy = 'weigh DESC, ' . $sortOptions[$sort][1];
$page = isset($_GET['page']) && is_scalar($_GET['page']) ? max(1, min(1000000, intval($_GET['page']))) : 1;
$perPage = 24;
$whereClause = "status = 'normal'";
$params = [];
if ($selectedType === 'paid') { $whereClause .= " AND bt2b = '1'"; }
elseif ($selectedType === 'free') { $whereClause .= " AND (bt2b IS NULL OR bt2b != '1')"; }
elseif ($selectedType !== 'all') { $whereClause .= ' AND type = ?'; $params[] = $selectedType; }
if ($searchKeyword !== '') { $whereClause .= ' AND name LIKE ?'; $params[] = '%' . $searchKeyword . '%'; }
$catalogZone = xgpCatalogTimezone($siteSettings);
$filteredTotal = (int)($db->fetch("SELECT COUNT(*) as total FROM " . $db->getTable('category') . " WHERE $whereClause", $params)['total'] ?? 0);
$totalPages = max(1, (int)ceil($filteredTotal / $perPage));
$offset = ($page - 1) * $perPage;
$apps = $db->fetchAll("SELECT id, name, nickname, image, keywords, type, bt1a, bt1b, bt2a, bt2b, flag, updatetime FROM " . $db->getTable('category') . " WHERE $whereClause ORDER BY $orderBy LIMIT $perPage OFFSET $offset", $params);
$filters = ['type'=>$selectedType, 'search'=>$searchKeyword, 'sort'=>$sort];
$nextUrl = $page < $totalPages ? '/app.php?' . http_build_query($filters + ['page'=>$page+1]) : '';
$previousUrl = $page > 1 ? '/app.php?' . http_build_query($filters + ['page'=>$page-1]) : '';
$appstoreUrl = xgpFeedLinkParam($siteSettings);

// Filter only the catalog's copy; keep saved descriptions and client feeds intact.
function xgpCatalogDescription(string $text): string {
    if (strpos($text, '上游项目') === false) return $text;
    $filtered = preg_replace('/(*ANYCRLF)^\h*上游项目\h*[:：][^\r\n]*(?:\R|\z)/mu', '', $text);
    if ($filtered === null || $filtered === $text) return $text;
    // A project line between two paragraphs can leave adjacent blank lines.
    return trim(preg_replace('/(\R)(?:\h*\R){2,}/u', '$1$1', $filtered) ?? $filtered, "\r\n");
}

function xgpCatalogDate($value, DateTimeZone $zone) {
    $timestamp = is_numeric($value) ? (int)$value : 0;
    if ($timestamp <= 0) return ['label'=>'更新日期未知','full'=>'更新日期未知','iso'=>''];
    $date = (new DateTimeImmutable('@' . $timestamp))->setTimezone($zone);
    $today = new DateTimeImmutable('today', $zone);
    if ($date->format('Y-m-d') === $today->format('Y-m-d')) $label = '今天 ' . $date->format('H:i');
    elseif ($date->format('Y-m-d') === $today->modify('-1 day')->format('Y-m-d')) $label = '昨天 ' . $date->format('H:i');
    else $label = $date->format($date->format('Y') === $today->format('Y') ? 'm-d H:i' : 'Y-m-d H:i');
    return ['label'=>$label,'full'=>$date->format('Y-m-d H:i:s') . '（' . $zone->getName() . '）','iso'=>$date->format(DATE_ATOM)];
}
?>

<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>应用列表 - <?php echo htmlspecialchars($siteTitle); ?></title>
    <?php if ($siteKeywords): ?><meta name="keywords" content="<?php echo htmlspecialchars($siteKeywords); ?>"><?php endif; ?>
    <?php if ($siteDescription): ?><meta name="description" content="<?php echo htmlspecialchars($siteDescription); ?>"><?php endif; ?>
    <link rel="stylesheet" href="assets/css/tailwind.css">
    <link rel="stylesheet" href="assets/css/font-awesome.min.css">
    <link rel="stylesheet" href="assets/css/style.css">
    <link rel="stylesheet" href="assets/css/app.css">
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

/* Application-center presentation only. Load after app.css and the shared frontend theme. */
.xgp-front.xgp-app {
    --xgp-app-text: #1f2933;
    --xgp-app-muted: #606b7a;
    --xgp-app-line: #e7eaf0;
    --xgp-app-focus: #07505a;
    --xgp-app-shadow: 0 8px 30px rgba(32, 44, 77, 0.055);
    background: #f4f5f7;
    color: var(--xgp-app-text);
}

.xgp-front.xgp-app *,
.xgp-front.xgp-app *::before,
.xgp-front.xgp-app *::after {
    box-sizing: border-box;
}

.xgp-front.xgp-app .el-container {
    width: calc(100% - 48px);
    max-width: 1160px;
    min-width: 0;
    margin: 32px auto 0;
    padding: 0;
}

.xgp-front.xgp-app .el-page-header {
    margin: 0 2px 24px;
    padding: 0;
}

.xgp-front.xgp-app .el-page-header__title {
    margin: 0;
    color: var(--xgp-app-text);
    font-size: 28px;
    font-weight: 750;
    line-height: 1.4;
}

.xgp-front.xgp-app .el-page-header__subtitle {
    margin: 6px 0 0;
    color: var(--xgp-app-muted);
    font-size: 15px;
    line-height: 1.65;
}

.xgp-front.xgp-app .stats-section,
.xgp-front.xgp-app .quick-actions,
.xgp-front.xgp-app .search-form {
    margin: 0 0 22px;
}

.xgp-front.xgp-app .stats-grid {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 14px;
}

.xgp-front.xgp-app .stat-card {
    display: flex;
    flex-direction: row;
    align-items: center;
    justify-content: flex-start;
    min-width: 0;
    gap: 14px;
    padding: 20px;
    border: 1px solid var(--xgp-app-line);
    border-radius: 24px;
    background: #fff;
    box-shadow: var(--xgp-app-shadow);
    text-align: left;
    transform: none;
}

.xgp-front.xgp-app .stat-icon {
    flex: 0 0 42px;
    width: 42px;
    height: 42px;
    border-radius: 12px;
}

.xgp-front.xgp-app .stat-content {
    min-width: 0;
    align-items: flex-start;
}

.xgp-front.xgp-app .stat-value {
    color: var(--xgp-app-focus);
    font-size: 25px;
    line-height: 1.25;
    font-variant-numeric: tabular-nums;
    overflow-wrap: anywhere;
}

.xgp-front.xgp-app .stat-label {
    margin-top: 4px;
    color: var(--xgp-app-muted);
    font-size: 13px;
    line-height: 1.5;
}

.xgp-front.xgp-app .actions-grid {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 14px;
}

.xgp-front.xgp-app .action-button {
    display: flex;
    flex-direction: row;
    align-items: center;
    justify-content: center;
    min-width: 0;
    min-height: 86px;
    gap: 12px;
    padding: 17px 14px;
    border: 1px solid rgba(255, 255, 255, 0.8);
    border-radius: 24px;
    background: linear-gradient(135deg, #7afffb, #ff6161);
    box-shadow: var(--xgp-app-shadow);
    color: #20323a;
    text-decoration: none;
    transition: transform 180ms ease, box-shadow 180ms ease;
}

.xgp-front.xgp-app .action-icon-wrapper {
    flex: 0 0 44px;
    width: 44px;
    height: 44px;
    margin: 0;
    border: 2px solid rgba(255, 255, 255, 0.9);
    border-radius: 13px;
    background: #fff;
}

.xgp-front.xgp-app .action-label {
    min-width: 0;
    color: #20323a;
    font-size: 16px;
    font-weight: 700;
    line-height: 1.5;
    overflow-wrap: anywhere;
}

.xgp-front.xgp-app .search-form {
    padding: 14px;
    border: 1px solid var(--xgp-app-line);
    border-radius: 24px;
    background: #fff;
    box-shadow: var(--xgp-app-shadow);
    overflow-wrap: anywhere;
}

.xgp-front.xgp-app .search-form .el-input-group {
    max-width: none;
    margin: 0;
    display: flex;
    width: 100%;
    min-width: 0;
    min-height: 52px;
    border: 1px solid #d7dfe7;
    border-radius: 15px;
    background: #f8fafb;
}

.xgp-front.xgp-app .search-form .el-input-group__prepend {
    display: inline-flex;
    flex: 0 0 44px;
    align-items: center;
    justify-content: center;
    width: 44px;
    padding: 0;
    border: 0;
    border-radius: 15px 0 0 15px;
    background: transparent;
    color: #637585;
}

.xgp-front.xgp-app .search-form .el-input__inner {
    flex: 1 1 0;
    width: 0;
    min-width: 0;
    height: auto;
    min-height: 50px;
    padding: 10px 12px 10px 0;
    border: 0;
    border-radius: 0;
    background: transparent;
    color: var(--xgp-app-text);
    font-size: 16px;
    line-height: 1.5;
    box-shadow: none;
}

.xgp-front.xgp-app .search-form .el-input-group__append {
    display: inline-flex;
    flex: 0 0 auto;
    align-items: center;
    justify-content: center;
    min-width: 78px;
    min-height: 50px;
    padding: 10px 20px;
    border: 0;
    border-radius: 0 14px 14px 0;
    background: #253c43;
    color: #fff;
    font-size: 15px;
    font-weight: 650;
    cursor: pointer;
}

.xgp-front.xgp-app .el-tabs__header {
    display: flex;
    flex-wrap: nowrap;
    justify-content: flex-start;
    gap: 10px;
    margin: 0 0 24px;
    padding: 12px;
    border: 1px solid var(--xgp-app-line);
    border-radius: 24px;
    background: #fff;
    box-shadow: var(--xgp-app-shadow);
    overflow-x: auto;
    overscroll-behavior-x: contain;
    scroll-padding-inline: 12px;
}

.xgp-front.xgp-app .el-tabs__item {
    flex: 0 0 auto;
    height: auto;
    min-height: 44px;
    gap: 8px;
    padding: 10px 17px;
    border: 1px solid var(--xgp-app-line);
    border-radius: 14px;
    background: #f8fafb;
    color: #465564;
    font-size: 14px;
    font-weight: 650;
    line-height: 1.5;
}

.xgp-front.xgp-app .el-tabs__item.is-active {
    border-color: #253c43;
    background: #253c43;
    color: #fff;
}

.xgp-front.xgp-app .tab-count {
    min-width: 24px;
    min-height: 22px;
    background: #e8edf1;
    color: #465564;
    font-variant-numeric: tabular-nums;
}

.xgp-front.xgp-app .el-tabs__item.is-active .tab-count {
    background: rgba(255, 255, 255, 0.17);
    color: #fff;
}

.xgp-front.xgp-app #appContent {
    min-width: 0;
    scroll-margin-top: 24px;
}

.xgp-front.xgp-app .app-panel .el-row--grid {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    align-items: stretch;
    width: 100%;
    gap: 20px;
    margin: 0;
}

.xgp-front.xgp-app .app-card {
    position: relative;
    min-width: 0;
    margin: 0;
    border: 1px solid var(--xgp-app-line);
    border-radius: 26px;
    background: #fff;
    box-shadow: var(--xgp-app-shadow);
    text-align: left;
    transform: none;
    transition: transform 180ms ease, box-shadow 180ms ease, border-color 180ms ease;
}

.xgp-front.xgp-app .app-card .el-card__body {
    display: grid;
    grid-template-columns: 64px minmax(0, 1fr);
    grid-template-rows: auto auto auto 1fr auto;
    column-gap: 14px;
    height: 100%;
    min-width: 0;
    padding: 22px;
    text-align: left;
}

.xgp-front.xgp-app .app-card .el-avatar {
    grid-column: 1;
    grid-row: 1 / span 2;
    align-self: start;
    width: 64px;
    height: 64px;
    margin: 0;
    border-radius: 18px;
    background: #f0f4f7;
    box-shadow: 0 4px 12px rgba(32, 44, 77, 0.1);
}

.xgp-front.xgp-app .app-card .el-card__name {
    grid-column: 2;
    grid-row: 1;
    align-self: end;
    min-width: 0;
    margin: 0 0 5px;
    padding-right: 48px;
    color: var(--xgp-app-text);
    font-size: 17px;
    font-weight: 750;
    line-height: 1.5;
    white-space: normal;
    overflow-wrap: anywhere;
    overflow: visible;
    text-overflow: clip;
}

.xgp-front.xgp-app .app-card .el-card__version {
    grid-column: 2;
    grid-row: 2;
    align-self: start;
    min-width: 0;
    margin: 0;
    color: var(--xgp-app-muted);
    font-size: 13px;
    line-height: 1.6;
    overflow-wrap: anywhere;
}

.xgp-front.xgp-app .app-card .el-card__lock {
    position: absolute;
    top: 14px;
    right: 14px;
    display: inline-flex;
    width: auto;
    height: auto;
    align-items: center;
    gap: 4px;
    padding: 4px 7px;
    border: 1px solid #f3dfb5;
    border-radius: 9px;
    background: #fff4dc;
    color: #80520b;
    font-size: 11px;
    line-height: 1.5;
    transform: none;
}

.xgp-front.xgp-app .app-card .el-card__footer {
    grid-column: 1 / -1;
    grid-row: 3;
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 8px;
    margin-top: 18px;
    padding-top: 14px;
    border-top: 1px solid var(--xgp-app-line);
    font-size: 12px;
}

.xgp-front.xgp-app .el-card__size {
    min-width: 0;
    color: var(--xgp-app-muted);
    overflow-wrap: anywhere;
}

.xgp-front.xgp-app .el-tag {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    height: auto;
    min-height: 25px;
    padding: 3px 8px;
    border-radius: 8px;
    font-size: 12px;
    line-height: 1.5;
}

.xgp-front.xgp-app .el-tag--primary {
    border-color: #f3dfb5;
    background: #fff4dc;
    color: #80520b;
}

.xgp-front.xgp-app .el-tag--success {
    border-color: #cde9db;
    background: #edf8f2;
    color: #14734f;
}

.xgp-front.xgp-app .xgp-app-description {
    grid-column: 1 / -1;
    grid-row: 4;
    display: -webkit-box;
    align-self: start;
    -webkit-box-orient: vertical;
    -webkit-line-clamp: 4;
    line-clamp: 4;
    min-width: 0;
    max-height: 7em;
    margin: 13px 0 0;
    color: #475362;
    font-size: 14px;
    line-height: 1.75;
    white-space: pre-line;
    overflow-wrap: anywhere;
    overflow: hidden;
}

.xgp-front.xgp-app .xgp-app-detail-hint {
    grid-column: 1 / -1;
    grid-row: 5;
    display: block;
    align-self: end;
    margin-top: 14px;
    color: var(--xgp-app-focus);
    font-size: 13px;
    font-weight: 650;
    line-height: 1.6;
}

.xgp-front.xgp-app .el-pagination-wrapper {
    gap: 16px;
    margin-top: 30px;
    padding: 22px 12px;
    border: 1px solid var(--xgp-app-line);
    border-radius: 24px;
    background: #fff;
}

.xgp-front.xgp-app .el-pagination,
.xgp-front.xgp-app .el-pagination__pages {
    gap: 6px;
}

.xgp-front.xgp-app .el-pagination__btn {
    min-width: 44px;
    height: 44px;
    padding: 0 10px;
    border-color: var(--xgp-app-line);
    border-radius: 12px;
    background: #f8fafb;
    color: #465564;
}

.xgp-front.xgp-app .el-pagination__btn.is-active {
    border-color: #253c43;
    background: #253c43;
    color: #fff;
}

.xgp-front.xgp-app .el-pagination__info {
    color: var(--xgp-app-muted);
    text-align: center;
}

.xgp-front.xgp-app .el-pagination__info strong {
    color: var(--xgp-app-focus);
}

.xgp-front.xgp-app .el-empty {
    padding: 54px 22px;
    border: 1px solid var(--xgp-app-line);
    border-radius: 28px;
    background: #fff;
    box-shadow: var(--xgp-app-shadow);
}

.xgp-front.xgp-app .back-to-top {
    right: max(18px, env(safe-area-inset-right));
    bottom: max(18px, env(safe-area-inset-bottom));
    width: 48px;
    height: 48px;
    background: #253c43;
    color: #fff;
}

/* Keep the original .active visibility and pointer-event state machine. */
.xgp-front.xgp-app .sheet-modal {
    inset: 0;
    align-items: center;
    justify-content: center;
    width: 100%;
    height: 100%;
    height: 100dvh;
    padding: 24px;
}

.xgp-front.xgp-app .sheet-modal-overlay {
    background: rgba(25, 38, 48, 0.48);
    backdrop-filter: blur(5px);
    -webkit-backdrop-filter: blur(5px);
}

.xgp-front.xgp-app .sheet-modal-container {
    width: 100%;
    max-width: 660px;
    max-height: calc(100vh - 48px);
    max-height: calc(100dvh - 48px);
    min-height: 0;
    border: 1px solid rgba(255, 255, 255, 0.85);
    border-radius: 28px;
    background: #fff;
    box-shadow: 0 24px 70px rgba(17, 30, 43, 0.22);
    opacity: 0;
    transform: translateY(18px);
    transition: transform 180ms ease, opacity 180ms ease;
}

.xgp-front.xgp-app .sheet-modal.active .sheet-modal-container {
    opacity: 1;
    transform: translateY(0);
}

.xgp-front.xgp-app .sheet-modal-handle-wrapper {
    flex: none;
    padding: 13px 0 2px;
}

.xgp-front.xgp-app .sheet-modal-handle {
    background: #d5dfe4;
}

.xgp-front.xgp-app .sheet-modal-content {
    min-height: 0;
    padding: 0 26px 24px;
    overflow-y: auto;
    overscroll-behavior: contain;
}

.xgp-front.xgp-app .sheet-app-header {
    gap: 16px;
    padding: 18px 0;
    border-color: var(--xgp-app-line);
}

.xgp-front.xgp-app .sheet-app-icon {
    flex: 0 0 72px;
    width: 72px;
    height: 72px;
    margin: 0;
    border-radius: 20px;
    background: #f0f4f7;
}

.xgp-front.xgp-app .sheet-app-name {
    margin-bottom: 7px;
    color: var(--xgp-app-text);
    font-size: 23px;
    font-weight: 750;
    line-height: 1.45;
    white-space: normal;
    overflow-wrap: anywhere;
    overflow: visible;
    text-overflow: clip;
}

.xgp-front.xgp-app .sheet-app-meta {
    flex-wrap: wrap;
    gap: 6px 12px;
    color: var(--xgp-app-muted);
    font-size: 13px;
    line-height: 1.6;
    overflow-wrap: anywhere;
}

.xgp-front.xgp-app .sheet-app-meta > span {
    min-width: 0;
    max-width: 100%;
}

.xgp-front.xgp-app .sheet-app-body {
    min-height: 0;
    max-height: 50vh;
    max-height: 50dvh;
    padding: 18px 0;
    overflow-y: auto;
    overscroll-behavior: contain;
}

.xgp-front.xgp-app .sheet-app-description {
    color: #394757;
    font-size: 15px;
    line-height: 1.85;
    overflow-wrap: anywhere;
}

.xgp-front.xgp-app .sheet-download-button,
.xgp-front.xgp-app .sheet-close-button {
    min-height: 48px;
    height: auto;
    padding: 12px 18px;
    border-radius: 15px;
    font-size: 16px;
    font-weight: 650;
    line-height: 1.5;
    transition: background-color 160ms ease;
}

.xgp-front.xgp-app .sheet-download-button {
    margin-top: 16px;
    background: #253c43;
    color: #fff;
}

.xgp-front.xgp-app .sheet-close-button {
    margin-top: 12px;
    border: 1px solid var(--xgp-app-line);
    background: #f2f5f7;
    color: #394757;
}

.xgp-front.xgp-app .sign-tools-grid {
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 12px;
    padding: 16px 0;
}

.xgp-front.xgp-app .sign-tool-item {
    min-width: 0;
    gap: 9px;
    padding: 17px 10px;
    border: 1px solid rgba(255, 255, 255, 0.8);
    border-radius: 19px;
    background: linear-gradient(135deg, #7afffb, #ff6161);
}

.xgp-front.xgp-app .sign-tool-icon {
    width: 52px;
    height: 52px;
    margin: 0;
    border: 2px solid rgba(255, 255, 255, 0.9);
    border-radius: 15px;
    background: #fff;
}

.xgp-front.xgp-app .sign-tool-name {
    color: #20323a;
    font-size: 14px;
    font-weight: 650;
    line-height: 1.5;
    text-align: center;
    overflow-wrap: anywhere;
}

.xgp-front.xgp-app .app-card:focus-visible,
.xgp-front.xgp-app .action-button:focus-visible,
.xgp-front.xgp-app .el-tabs__item:focus-visible,
.xgp-front.xgp-app .el-pagination__btn:focus-visible,
.xgp-front.xgp-app .sheet-modal button:focus-visible,
.xgp-front.xgp-app .sign-tool-item:focus-visible,
.xgp-front.xgp-app .search-form input:focus-visible,
.xgp-front.xgp-app .search-form button:focus-visible {
    outline: 3px solid var(--xgp-app-focus);
    outline-offset: 3px;
}

@media (hover: hover) and (pointer: fine) {
    .xgp-front.xgp-app .app-card:hover {
        border-color: #b9d7d9;
        box-shadow: 0 14px 32px rgba(32, 44, 77, 0.1);
        transform: translateY(-3px);
    }

    .xgp-front.xgp-app .action-button:hover {
        box-shadow: 0 12px 26px rgba(32, 44, 77, 0.1);
        transform: translateY(-2px);
    }

    .xgp-front.xgp-app .el-tabs__item:hover:not(.is-active),
    .xgp-front.xgp-app .el-pagination__btn:hover:not(.is-active):not(.is-disabled) {
        border-color: #bdd5d8;
        background: #edf6f5;
        color: var(--xgp-app-focus);
    }

    .xgp-front.xgp-app .sheet-download-button:hover {
        background: #35545c;
        transform: none;
        box-shadow: none;
    }

    .xgp-front.xgp-app .sheet-close-button:hover {
        background: #e7edf1;
    }
}

@media (max-width: 1024px) {
    .xgp-front.xgp-app .app-panel .el-row--grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 18px;
    }

    .xgp-front.xgp-app .stat-card {
        gap: 10px;
        padding: 17px 13px;
    }

    .xgp-front.xgp-app .stat-icon {
        flex-basis: 36px;
        width: 36px;
        height: 36px;
    }

    .xgp-front.xgp-app .action-button {
        gap: 10px;
        padding-inline: 12px;
    }

    .xgp-front.xgp-app .action-label {
        font-size: 14px;
    }
}

@media (max-width: 760px) {
    .xgp-front.xgp-app .stats-grid,
    .xgp-front.xgp-app .actions-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 12px;
    }

    .xgp-front.xgp-app .stat-card {
        padding: 17px;
    }

    .xgp-front.xgp-app .action-button {
        justify-content: flex-start;
        padding: 16px;
    }

    .xgp-front.xgp-app .el-container {
        width: calc(100% - 36px);
        margin-top: 28px;
    }
}

@media (max-width: 640px) {
    .xgp-front.xgp-app .el-container {
        width: calc(100% - 32px);
    }

    .xgp-front.xgp-app .el-page-header__title {
        font-size: 24px;
    }

    .xgp-front.xgp-app .el-page-header__subtitle {
        font-size: 14px;
    }

    .xgp-front.xgp-app .app-panel .el-row--grid {
        grid-template-columns: minmax(0, 1fr);
        gap: 16px;
    }

    .xgp-front.xgp-app .app-card .el-card__body {
        padding: 22px;
    }

    .xgp-front.xgp-app .xgp-app-description {
        font-size: 15px;
    }

    .xgp-front.xgp-app .search-form {
        padding: 10px;
        border-radius: 22px;
    }

    .xgp-front.xgp-app .el-tabs__header {
        gap: 8px;
        padding: 10px;
        border-radius: 22px;
    }

    .xgp-front.xgp-app .el-pagination-wrapper {
        padding-inline: 10px;
    }

    .xgp-front.xgp-app .sheet-modal {
        align-items: stretch;
        justify-content: flex-end;
        padding: 0;
    }

    .xgp-front.xgp-app .sheet-modal-container {
        max-width: none;
        max-height: calc(100vh - 12px);
        max-height: calc(100dvh - 12px);
        border-radius: 28px 28px 0 0;
        transform: translateY(100%);
    }

    .xgp-front.xgp-app .sheet-modal.active .sheet-modal-container {
        transform: translateY(0);
    }

    .xgp-front.xgp-app .sheet-modal-content {
        padding: 0 20px max(20px, env(safe-area-inset-bottom));
    }

    .xgp-front.xgp-app .sheet-app-header {
        gap: 13px;
    }

    .xgp-front.xgp-app .sheet-app-icon {
        flex-basis: 64px;
        width: 64px;
        height: 64px;
        border-radius: 18px;
    }

    .xgp-front.xgp-app .sheet-app-name {
        font-size: 20px;
    }

    .xgp-front.xgp-app .sign-tools-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
}

@media (max-width: 360px) {
    .xgp-front.xgp-app .action-button {
        gap: 8px;
        padding: 14px 11px;
    }

    .xgp-front.xgp-app .action-icon-wrapper {
        flex-basis: 38px;
        width: 38px;
        height: 38px;
    }

    .xgp-front.xgp-app .stat-card {
        gap: 9px;
        padding: 14px 12px;
    }

    .xgp-front.xgp-app .app-card .el-card__body {
        column-gap: 12px;
        padding: 19px;
    }
}

@media (prefers-reduced-motion: reduce) {
    .xgp-front.xgp-app .app-panel,
    .xgp-front.xgp-app .app-card,
    .xgp-front.xgp-app .action-button,
    .xgp-front.xgp-app .sheet-modal-container,
    .xgp-front.xgp-app .sheet-modal-overlay {
        animation: none;
        transition: none;
    }

    .xgp-front.xgp-app .app-card:hover,
    .xgp-front.xgp-app .app-card:active,
    .xgp-front.xgp-app .action-button:hover {
        transform: none;
    }
}

</style>
<style id="xgp-catalog-refinement-20261212">
/* Catalog-only refinement. Load after the existing frontend base and app themes. */
.xgp-front.xgp-app .el-container {
    max-width: 1400px;
}

.xgp-front.xgp-app .xgp-catalog-stats,
.xgp-front.xgp-app .xgp-catalog-search,
.xgp-front.xgp-app .xgp-catalog-tabs,
.xgp-front.xgp-app .xgp-catalog-notice {
    min-width: 0;
    border: 1px solid #e7eaf0;
    background: #fff;
    box-shadow: 0 8px 26px rgba(32, 44, 77, 0.055);
}

.xgp-front.xgp-app .xgp-catalog-stats {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 14px;
    margin: 0 0 16px;
    padding: 14px;
    border-radius: 28px;
}

.xgp-front.xgp-app .xgp-stat-item {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: center;
    min-width: 0;
    min-height: 52px;
    gap: 5px 7px;
    padding: 12px 10px;
    border: 1px solid #e8ebf3;
    border-radius: 16px;
    background: #f7f8fc;
    color: #66758b;
    font-size: 14px;
    font-weight: 600;
    line-height: 1.6;
    text-align: center;
}

.xgp-front.xgp-app .xgp-stat-item > i {
    color: #00cbd6;
    font-size: 16px;
}

.xgp-front.xgp-app .xgp-stat-item > strong {
    color: #48566c;
    font-size: 17px;
    font-weight: 750;
    font-variant-numeric: tabular-nums;
    overflow-wrap: anywhere;
}

.xgp-front.xgp-app .xgp-catalog-search {
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    gap: 12px;
    margin: 0 0 16px;
    padding: 14px;
    border-radius: 28px;
}

.xgp-front.xgp-app .xgp-search-field,
.xgp-front.xgp-app .xgp-sort-control {
    position: relative;
    display: block;
    margin: 0;
    min-width: 0;
}

.xgp-front.xgp-app .xgp-search-field > input,
.xgp-front.xgp-app .xgp-sort-control > select {
    display: block;
    box-sizing: border-box;
    width: 100%;
    max-width: none;
    min-width: 0;
    min-height: 52px;
    margin: 0;
    padding: 13px 52px 13px 16px;
    border: 1px solid #e8ebf3;
    border-radius: 16px;
    outline: none;
    background: #f7f8fc;
    color: #334155;
    font: inherit;
    font-size: 16px;
    line-height: 1.5;
    box-shadow: none;
}

.xgp-front.xgp-app .xgp-search-field > input::placeholder {
    color: #8c99ae;
    opacity: 1;
}

.xgp-front.xgp-app .xgp-sort-control > select {
    appearance: none;
    -webkit-appearance: none;
    width: 146px;
    padding: 13px 30px 13px 38px;
    font-weight: 600;
    cursor: pointer;
}

.xgp-front.xgp-app .xgp-sort-control > i {
    position: absolute;
    top: 50%;
    transform: translateY(-50%);
    pointer-events: none;
    color: #52677a;
    font-size: 14px;
    left: 15px;
}

.xgp-front.xgp-app .xgp-sort-control > i:last-child {
    left: auto;
    right: 14px;
    font-size: 12px;
}

.xgp-front.xgp-app .xgp-search-submit {
    position: absolute;
    top: 50%;
    right: 4px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-width: 44px;
    min-height: 44px;
    padding: 8px 13px;
    border: 0;
    border-radius: 12px;
    background: transparent;
    color: #52677a;
    font: inherit;
    font-size: 14px;
    font-weight: 650;
    line-height: 1.5;
    cursor: pointer;
    transform: translateY(-50%);
}

.xgp-front.xgp-app .xgp-catalog-tabs {
    display: grid;
    grid-template-columns: repeat(8, minmax(0, 1fr));
    align-items: center;
    gap: 12px;
    margin: 0 0 28px;
    padding: 14px;
    border-radius: 28px;
}

.xgp-front.xgp-app .xgp-catalog-tab {
    display: inline-flex;
    flex: 0 0 auto;
    align-items: center;
    justify-content: center;
    min-height: 48px;
    gap: 8px;
    padding: 11px 4px;
    border: 1px solid #e7ebf2;
    border-radius: 17px;
    background: #fff;
    color: #66758b;
    font-size: 15px;
    font-weight: 650;
    line-height: 1.5;
    white-space: nowrap;
    text-decoration: none;
    transition: background-color 160ms ease, color 160ms ease, box-shadow 160ms ease;
}

.xgp-front.xgp-app .xgp-catalog-tab > i {
    font-size: 15px;
}

.xgp-front.xgp-app .xgp-catalog-tab[aria-current="page"] {
    border-color: transparent;
    background: linear-gradient(135deg, #00e4ec, #7153ff);
    color: #fff;
    box-shadow: 0 6px 18px rgba(92, 94, 249, 0.16);
}

.xgp-front.xgp-app .xgp-catalog-notice {
    display: flex;
    align-items: flex-start;
    min-height: 54px;
    gap: 10px;
    margin: 0 0 24px;
    padding: 15px 18px;
    border-radius: 28px;
    color: #748197;
    font-size: 14px;
    line-height: 1.65;
}

.xgp-front.xgp-app .xgp-catalog-notice > i {
    flex: 0 0 auto;
    margin-top: 4px;
    color: #f0a000;
    font-size: 15px;
}

.xgp-front.xgp-app .xgp-catalog-notice > span {
    min-width: 0;
    overflow-wrap: anywhere;
}

.xgp-front.xgp-app #xgp-catalog-region {
    min-width: 0;
    scroll-margin-top: 24px;
}

.xgp-front.xgp-app .xgp-result-heading {
    display: flex;
    flex-wrap: wrap;
    align-items: baseline;
    justify-content: space-between;
    gap: 6px 16px;
    margin: 0 3px 16px;
}

.xgp-front.xgp-app .xgp-result-heading > h2 {
    margin: 0;
    color: #1f2933;
    font-size: 24px;
    font-weight: 750;
    line-height: 1.4;
}

.xgp-front.xgp-app .xgp-result-heading > span {
    color: #7c899d;
    font-size: 14px;
    line-height: 1.6;
    overflow-wrap: anywhere;
}

.xgp-front.xgp-app .xgp-catalog-grid {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    align-items: stretch;
    gap: 24px;
    min-width: 0;
    margin: 0;
    padding: 0;
}

.xgp-front.xgp-app .xgp-catalog-card {
    position: relative;
    display: block;
    min-width: 0;
    min-height: 250px;
    margin: 0;
    padding: 23px 22px;
    border: 1px solid #edf0f5;
    border-radius: 28px;
    background: #fff;
    box-shadow: 0 10px 28px rgba(32, 44, 77, 0.07);
    color: #1f2933;
    text-align: left;
    overflow: hidden;
    cursor: pointer;
    transform: none;
    transition: transform 180ms ease, box-shadow 180ms ease, border-color 180ms ease;
}

.xgp-front.xgp-app .xgp-catalog-card:active {
    transform: none;
}

.xgp-front.xgp-app .xgp-category-ribbon {
    position: absolute;
    top: 0;
    left: 0;
    z-index: 2;
    width: 78px;
    height: 78px;
    border-top-left-radius: 28px;
    overflow: hidden;
    pointer-events: none;
}

.xgp-front.xgp-app .xgp-category-ribbon > span {
    position: absolute;
    top: 14px;
    left: -32px;
    display: flex;
    align-items: center;
    justify-content: center;
    width: 112px;
    height: 26px;
    gap: 4px;
    padding: 0 8px;
    background: #1bc76e;
    color: #fff;
    font-size: 12px;
    font-weight: 700;
    line-height: 26px;
    white-space: nowrap;
    box-shadow: 0 3px 9px rgba(19, 166, 88, 0.16);
    transform: rotate(-45deg);
}

.xgp-front.xgp-app .xgp-category-ribbon i {
    font-size: 12px;
}

.xgp-front.xgp-app .xgp-card-access {
    position: absolute;
    top: 21px;
    right: 21px;
    z-index: 1;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 42px;
    height: 42px;
    border-radius: 50%;
    font-size: 18px;
    line-height: 1;
}

.xgp-front.xgp-app .xgp-card-access.is-paid {
    background: #ffc122;
    color: #815900;
    box-shadow: 0 7px 18px rgba(242, 182, 24, 0.23);
}

.xgp-front.xgp-app .xgp-card-access.is-free {
    background: #dcf8e9;
    color: #17945c;
    box-shadow: 0 7px 18px rgba(32, 180, 109, 0.12);
}

.xgp-front.xgp-app .xgp-card-header {
    display: flex;
    align-items: flex-start;
    min-width: 0;
    min-height: 110px;
    gap: 16px;
}

.xgp-front.xgp-app .xgp-card-icon {
    display: block;
    flex: 0 0 80px;
    width: 80px;
    height: 80px;
    margin: 0;
    border-radius: 21px;
    background: #eef2f6;
    object-fit: cover;
    box-shadow: 0 6px 18px rgba(63, 79, 151, 0.1);
}

.xgp-front.xgp-app .xgp-card-info {
    flex: 1 1 0;
    min-width: 0;
}

.xgp-front.xgp-app .xgp-card-name {
    display: -webkit-box;
    -webkit-box-orient: vertical;
    -webkit-line-clamp: 2;
    line-clamp: 2;
    min-height: 44px;
    max-height: 2.8em;
    margin: 0;
    padding: 1px 49px 0 0;
    color: #202632;
    font-size: 18px;
    font-weight: 750;
    line-height: 1.4;
    white-space: normal;
    overflow-wrap: anywhere;
    overflow: hidden;
}

.xgp-front.xgp-app .xgp-card-meta {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    min-width: 0;
    gap: 5px 12px;
    margin-top: 10px;
    color: #7c879a;
    font-size: 13px;
    font-weight: 500;
    line-height: 1.6;
}

.xgp-front.xgp-app .xgp-card-meta > span {
    display: inline-flex;
    align-items: baseline;
    min-width: 0;
    max-width: 100%;
    gap: 5px;
    overflow-wrap: anywhere;
}

.xgp-front.xgp-app .xgp-card-meta > span > i {
    flex: 0 0 auto;
}

.xgp-front.xgp-app .xgp-card-updated {
    display: flex;
    align-items: baseline;
    min-width: 0;
    gap: 6px;
    margin-top: 7px;
    color: #7c879a;
    font-size: 13px;
    font-weight: 500;
    line-height: 1.6;
}

.xgp-front.xgp-app .xgp-card-updated > i {
    flex: 0 0 auto;
}

.xgp-front.xgp-app .xgp-card-updated > time {
    min-width: 0;
    overflow-wrap: anywhere;
}

.xgp-front.xgp-app .xgp-card-description {
    display: -webkit-box;
    -webkit-box-orient: vertical;
    -webkit-line-clamp: 2;
    line-clamp: 2;
    min-width: 0;
    min-height: calc(3.4em + 17px);
    max-height: calc(3.4em + 17px);
    margin: 17px 0 0;
    padding: 16px 0 0;
    border-top: 1px solid #e8ecf3;
    color: #758095;
    font-size: 14px;
    font-weight: 400;
    line-height: 1.7;
    white-space: normal;
    overflow-wrap: anywhere;
    overflow: hidden;
}

.xgp-front.xgp-app .xgp-load-more-wrap {
    margin: 30px 0 12px;
    text-align: center;
}

.xgp-front.xgp-app .xgp-load-more {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-height: 52px;
    min-width: 224px;
    max-width: 100%;
    gap: 10px;
    padding: 13px 32px;
    border: 0;
    border-radius: 16px;
    background: linear-gradient(135deg, #00e4ec, #7153ff);
    color: #fff;
    font: inherit;
    font-size: 16px;
    font-weight: 700;
    line-height: 1.6;
    box-shadow: 0 8px 24px rgba(92, 94, 249, 0.16);
    cursor: pointer;
    transition: transform 180ms ease, box-shadow 180ms ease, opacity 180ms ease;
}

.xgp-front.xgp-app .xgp-load-more:disabled {
    opacity: 0.62;
    cursor: not-allowed;
    transform: none;
    box-shadow: none;
}

.xgp-front.xgp-app #xgp-load-status {
    min-height: 1.6em;
    margin: 12px 0 0;
    color: #7c899d;
    font-size: 14px;
    line-height: 1.6;
    overflow-wrap: anywhere;
}

.xgp-front.xgp-app .xgp-catalog-empty {
    padding: 54px 24px;
    border: 1px solid #e7eaf0;
    border-radius: 28px;
    background: #fff;
    color: #66758b;
    font-size: 16px;
    line-height: 1.8;
    text-align: center;
    box-shadow: 0 8px 26px rgba(32, 44, 77, 0.055);
}

.xgp-front.xgp-app .xgp-catalog-card[hidden],
.xgp-front.xgp-app .xgp-catalog-empty[hidden],
.xgp-front.xgp-app .xgp-load-more[hidden],
.xgp-front.xgp-app .xgp-load-more-wrap[hidden] {
    display: none;
}

.xgp-front.xgp-app .xgp-sr-only {
    position: absolute;
    width: 1px;
    height: 1px;
    margin: -1px;
    padding: 0;
    border: 0;
    clip: rect(0, 0, 0, 0);
    clip-path: inset(50%);
    white-space: nowrap;
    overflow: hidden;
}

/* Only the application detail is refined; the separate signing-tool dialog is untouched. */
.xgp-front.xgp-app #app-sheet-modal {
    align-items: center;
    justify-content: center;
    padding: 24px;
}

.xgp-front.xgp-app #app-sheet-modal .sheet-modal-overlay {
    background: rgba(50, 60, 77, 0.5);
    backdrop-filter: blur(6px);
    -webkit-backdrop-filter: blur(6px);
}

.xgp-front.xgp-app #app-sheet-modal .sheet-modal-container {
    position: relative;
    width: 100%;
    max-width: 700px;
    max-height: calc(100vh - 48px);
    max-height: calc(100dvh - 48px);
    min-height: 0;
    border: 1px solid rgba(255, 255, 255, 0.85);
    border-radius: 28px;
    background: #fff;
    box-shadow: 0 24px 70px rgba(17, 30, 43, 0.22);
}

.xgp-front.xgp-app #app-sheet-modal .xgp-modal-close {
    position: absolute;
    top: 10px;
    right: 10px;
    z-index: 3;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 44px;
    height: 44px;
    min-width: 44px;
    min-height: 44px;
    margin: 0;
    padding: 0;
    border: 1px solid #e8edf3;
    border-radius: 50%;
    background: #f7f9fb;
    color: #69758a;
    font: inherit;
    font-size: 27px;
    line-height: 1;
    cursor: pointer;
}

.xgp-front.xgp-app #app-sheet-modal .sheet-modal-content {
    min-height: 0;
    padding: 26px;
    overflow-y: auto;
    overscroll-behavior: contain;
}

.xgp-front.xgp-app #app-sheet-modal .sheet-app-header {
    display: flex;
    align-items: center;
    min-width: 0;
    gap: 18px;
    margin: 0 0 18px;
    padding: 0;
    border: 0;
}

.xgp-front.xgp-app #app-sheet-modal .sheet-app-icon {
    display: block;
    flex: 0 0 86px;
    width: 86px;
    height: 86px;
    margin: 0;
    border-radius: 23px;
    background: #eef2f6;
    object-fit: cover;
}

.xgp-front.xgp-app #app-sheet-modal .sheet-app-title-area {
    flex: 1 1 0;
    min-width: 0;
}

.xgp-front.xgp-app #app-sheet-modal .sheet-app-name {
    margin: 0 35px 10px 0;
    color: #252b35;
    font-size: 20px;
    font-weight: 750;
    line-height: 1.45;
    white-space: normal;
    overflow-wrap: anywhere;
}

.xgp-front.xgp-app #app-sheet-modal .sheet-app-meta {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    min-width: 0;
    gap: 8px;
    margin: 0;
    color: #68758c;
    font-size: 13px;
    line-height: 1.5;
}

.xgp-front.xgp-app #app-sheet-modal .sheet-app-meta > span:not(.xgp-sr-only) {
    display: inline-flex;
    align-items: center;
    min-height: 32px;
    max-width: 100%;
    gap: 6px;
    padding: 5px 10px;
    border: 1px solid #e8ebf3;
    border-radius: 999px;
    background: #f7f8fc;
    font-size: 13px;
    font-weight: 600;
    line-height: 1.5;
    overflow-wrap: anywhere;
}

.xgp-front.xgp-app #app-sheet-modal .sheet-app-meta > span > i {
    flex: 0 0 auto;
}

.xgp-front.xgp-app #app-sheet-modal .sheet-app-body {
    min-height: 0;
    max-height: min(48vh, 420px);
    max-height: min(48dvh, 420px);
    margin: 0;
    padding: 18px;
    border: 1px solid #e8ebf3;
    border-radius: 20px;
    background: #f7f8fc;
    overflow-y: auto;
    overscroll-behavior: contain;
}

.xgp-front.xgp-app #app-sheet-modal .sheet-app-description {
    display: block;
    max-height: none;
    margin: 0;
    color: #667085;
    font-size: 14px;
    font-weight: 400;
    line-height: 1.8;
    white-space: normal;
    overflow-wrap: anywhere;
    overflow: visible;
}

.xgp-front.xgp-app #app-sheet-modal .xgp-modal-shortcuts {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 12px;
    margin: 18px 0 0;
}

.xgp-front.xgp-app #app-sheet-modal .xgp-modal-shortcut {
    display: flex;
    align-items: center;
    justify-content: center;
    min-width: 0;
    min-height: 74px;
    gap: 10px;
    padding: 16px 10px;
    border: 1px solid rgba(255, 255, 255, 0.8);
    border-radius: 18px;
    background: linear-gradient(135deg, #7afffb, #ff6161);
    color: #20323a;
    font-size: 14px;
    font-weight: 700;
    line-height: 1.5;
    text-decoration: none;
    transition: box-shadow 180ms ease, transform 180ms ease;
}

.xgp-front.xgp-app #app-sheet-modal .xgp-modal-shortcut > img {
    display: block;
    flex: 0 0 30px;
    width: 30px;
    height: 30px;
    padding: 3px;
    border-radius: 9px;
    background: rgba(255, 255, 255, 0.4);
    object-fit: cover;
}

.xgp-front.xgp-app #app-sheet-modal .xgp-modal-shortcut > span {
    min-width: 0;
    overflow-wrap: anywhere;
}

.xgp-front.xgp-app .xgp-catalog-card:focus-visible,
.xgp-front.xgp-app .xgp-catalog-tab:focus-visible,
.xgp-front.xgp-app .xgp-search-field > input:focus-visible,
.xgp-front.xgp-app .xgp-sort-control > select:focus-visible,
.xgp-front.xgp-app .xgp-search-submit:focus-visible,
.xgp-front.xgp-app .xgp-load-more:focus-visible,
.xgp-front.xgp-app #app-sheet-modal .xgp-modal-close:focus-visible,
.xgp-front.xgp-app #app-sheet-modal .xgp-modal-shortcut:focus-visible {
    outline: 3px solid #07505a;
    outline-offset: 3px;
}

@media (hover: hover) and (pointer: fine) {
    .xgp-front.xgp-app .xgp-catalog-card:hover {
        border-color: #dde5ed;
        box-shadow: 0 14px 32px rgba(32, 44, 77, 0.11);
        transform: translateY(-3px);
    }

    .xgp-front.xgp-app .xgp-catalog-tab:hover:not([aria-current="page"]),
    .xgp-front.xgp-app .xgp-search-submit:hover {
        background: #f0f4f9;
        color: #41566b;
    }

    .xgp-front.xgp-app .xgp-load-more:hover:not(:disabled) {
        box-shadow: 0 12px 28px rgba(92, 94, 249, 0.23);
        transform: translateY(-2px);
    }

    .xgp-front.xgp-app #app-sheet-modal .xgp-modal-close:hover {
        background: #eaf0f5;
        color: #334155;
    }

    .xgp-front.xgp-app #app-sheet-modal .xgp-modal-shortcut:hover {
        box-shadow: 0 7px 18px rgba(32, 44, 77, 0.1);
        transform: translateY(-1px);
    }
}

@media (max-width: 1100px) {
    .xgp-front.xgp-app .xgp-catalog-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 22px;
    }

    .xgp-front.xgp-app .xgp-stat-item {
        gap: 4px 6px;
        padding-inline: 7px;
        font-size: 13px;
    }
}

@media (max-width: 760px) {
    .xgp-front.xgp-app .xgp-catalog-stats {
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 10px;
        padding: 12px;
        border-radius: 24px;
    }

    .xgp-front.xgp-app .xgp-stat-item {
        font-size: 13px;
    }

    .xgp-front.xgp-app .xgp-catalog-search {
        padding: 10px;
        gap: 8px;
        border-radius: 24px;
    }

    .xgp-front.xgp-app .xgp-search-field > input {
        padding-left: 12px;
        padding-right: 46px;
    }

    .xgp-front.xgp-app .xgp-sort-control > select {
        width: 104px;
        padding-left: 10px;
        padding-right: 24px;
    }

    .xgp-front.xgp-app .xgp-sort-control > i:first-child {
        display: none;
    }

    .xgp-front.xgp-app .xgp-sort-control > i:last-child {
        right: 10px;
    }

    .xgp-front.xgp-app .xgp-catalog-tabs {
        grid-template-columns: repeat(4, minmax(0, 1fr));
        gap: 8px;
        margin-bottom: 20px;
        padding: 12px;
        border-radius: 24px;
    }

    .xgp-front.xgp-app .xgp-catalog-tab {
        min-height: 44px;
        padding: 8px 2px;
        gap: 5px;
        font-size: 14px;
    }

    .xgp-front.xgp-app .xgp-catalog-notice {
        margin-bottom: 22px;
        padding: 14px 16px;
        border-radius: 24px;
        font-size: 13px;
    }
}

@media (max-width: 700px) {
    .xgp-front.xgp-app .xgp-catalog-grid {
        grid-template-columns: minmax(0, 1fr);
        gap: 20px;
    }

    .xgp-front.xgp-app .xgp-catalog-card {
        min-height: 246px;
        padding: 23px 21px;
    }

    .xgp-front.xgp-app .xgp-card-header {
        gap: 14px;
    }

    .xgp-front.xgp-app .xgp-card-name {
        font-size: 17px;
    }

    .xgp-front.xgp-app .xgp-card-access {
        right: 19px;
    }

    .xgp-front.xgp-app .xgp-load-more {
        width: 100%;
        max-width: 380px;
    }

    .xgp-front.xgp-app .xgp-result-heading > h2 {
        font-size: 22px;
    }

    .xgp-front.xgp-app #app-sheet-modal {
        align-items: stretch;
        justify-content: flex-end;
        padding: 0;
    }

    .xgp-front.xgp-app #app-sheet-modal .sheet-modal-container {
        max-width: none;
        max-height: calc(100vh - 12px);
        max-height: calc(100dvh - 12px);
        border-radius: 28px 28px 0 0;
    }

    .xgp-front.xgp-app #app-sheet-modal .sheet-modal-content {
        padding: 26px 20px max(22px, env(safe-area-inset-bottom));
    }

    .xgp-front.xgp-app #app-sheet-modal .sheet-app-header {
        align-items: flex-start;
        gap: 14px;
        margin-bottom: 18px;
    }

    .xgp-front.xgp-app #app-sheet-modal .sheet-app-icon {
        flex-basis: 72px;
        width: 72px;
        height: 72px;
        border-radius: 20px;
    }

    .xgp-front.xgp-app #app-sheet-modal .sheet-app-name {
        margin-right: 34px;
        font-size: 19px;
    }

    .xgp-front.xgp-app #app-sheet-modal .sheet-app-meta {
        gap: 6px;
    }

    .xgp-front.xgp-app #app-sheet-modal .sheet-app-meta > span:not(.xgp-sr-only) {
        gap: 5px;
        padding: 5px 8px;
        font-size: 12px;
    }

    .xgp-front.xgp-app #app-sheet-modal .sheet-app-body {
        max-height: 38vh;
        max-height: 38dvh;
        padding: 16px;
        border-radius: 18px;
    }

    .xgp-front.xgp-app #app-sheet-modal .sheet-app-description {
        font-size: 15px;
    }

    .xgp-front.xgp-app #app-sheet-modal .xgp-modal-shortcuts {
        grid-template-columns: minmax(0, 1fr);
        gap: 10px;
        margin-top: 16px;
    }

    .xgp-front.xgp-app #app-sheet-modal .xgp-modal-shortcut {
        min-height: 58px;
        padding: 12px 16px;
        font-size: 15px;
    }
}

@media (max-width: 380px) {
    .xgp-front.xgp-app .xgp-catalog-tabs {
        gap: 6px;
        padding: 9px;
    }

    .xgp-front.xgp-app .xgp-catalog-card {
        padding: 22px 18px;
    }

    .xgp-front.xgp-app .xgp-card-header {
        gap: 12px;
    }

    .xgp-front.xgp-app .xgp-card-icon {
        flex-basis: 72px;
        width: 72px;
        height: 72px;
        border-radius: 19px;
    }

    .xgp-front.xgp-app .xgp-card-name {
        padding-right: 42px;
        font-size: 16px;
    }

    .xgp-front.xgp-app .xgp-card-access {
        right: 15px;
        width: 38px;
        height: 38px;
        font-size: 17px;
    }

    .xgp-front.xgp-app .xgp-card-meta,
    .xgp-front.xgp-app .xgp-card-updated {
        font-size: 12px;
    }

    .xgp-front.xgp-app .xgp-card-meta {
        gap: 4px 8px;
    }
}

@media (prefers-reduced-motion: reduce) {
    .xgp-front.xgp-app .xgp-catalog-card,
    .xgp-front.xgp-app .xgp-catalog-tab,
    .xgp-front.xgp-app .xgp-load-more,
    .xgp-front.xgp-app #app-sheet-modal .sheet-modal-container,
    .xgp-front.xgp-app #app-sheet-modal .sheet-modal-overlay,
    .xgp-front.xgp-app #app-sheet-modal .xgp-modal-shortcut {
        animation: none;
        transition: none;
    }

    .xgp-front.xgp-app .xgp-catalog-card:hover,
    .xgp-front.xgp-app .xgp-catalog-card:active,
    .xgp-front.xgp-app .xgp-load-more:hover,
    .xgp-front.xgp-app #app-sheet-modal .xgp-modal-shortcut:hover {
        transform: none;
    }
}

</style>
<style id="xgp-source-config-display-20261212">
.xgp-front.xgp-app .xgp-source-notice-copy {
    display: block;
    min-width: 0;
    white-space: pre-wrap;
    overflow-wrap: anywhere;
}
@media (max-width: 600px) {
    .xgp-front.xgp-app .el-header__nav.xgp-nav-has-purchase {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        width: 100%;
        max-width: 340px;
    }
}

</style>
</head>
<body class="xgp-front xgp-app">
    <header class="el-header">
        <div class="el-header__content">
            <a href="/" class="el-header__logo">
                <img class="xgp-brand-icon" src="<?= htmlspecialchars($xgpBrandIcon, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>" alt="" width="72" height="72">
                <?php echo htmlspecialchars($frontendTitle); ?>
            </a>
            <?php if (trim((string)$siteDescription) !== ''): ?><p class="xgp-hero-description"><?= htmlspecialchars($siteDescription, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></p><?php endif; ?>
<nav class="el-header__nav<?php echo $purchaseUrl !== '' ? ' xgp-nav-has-purchase' : ''; ?>" aria-label="网站导航">
                <a href="/app.php" aria-current="page"><i class="fa fa-th-large"></i> 应用中心</a>
                <?php if ($purchaseUrl !== ''): ?>
                <a id="xgp-purchase-entry" href="<?php echo htmlspecialchars($purchaseUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" target="_blank" rel="noopener noreferrer" aria-label="购买卡密（在新窗口打开）"><i class="fa fa-shopping-cart" aria-hidden="true"></i> 购买卡密</a>
                <?php endif; ?>
                <a href="/kami.php"><i class="fa fa-gift"></i> 领取卡密</a>
                <a href="/docs.php"><i class="fa fa-book"></i> 文档</a>
            </nav>
        </div>
    </header>

    <main class="el-container" id="main-content">
        <!-- 快捷操作按钮 -->
        <section class="quick-actions">
            <div class="actions-grid">
                <a href="esign://addsource?url=<?php echo $appstoreUrl; ?>" class="action-button">
                    <div class="action-icon-wrapper"><img src="uploads/qingsong.png" alt="轻松签" class="action-icon"></div>
                    <span class="action-label">轻松签</span>
                </a>
                <a href="nsk-sign://addsource?url=<?php echo $appstoreUrl; ?>" class="action-button">
                    <div class="action-icon-wrapper"><img src="uploads/quanneng.png" alt="全能签" class="action-icon"></div>
                    <span class="action-label">全能签</span>
                </a>
                <a href="wnq-signtool://addsource?url=<?php echo $appstoreUrl; ?>" class="action-button">
                    <div class="action-icon-wrapper"><img src="uploads/wanneng.png" alt="万能签" class="action-icon"></div>
                    <span class="action-label">万能签</span>
                </a>
                <a href="/index.php" class="action-button">
                    <div class="action-icon-wrapper"><img src="uploads/Key.png" alt="卡密激活" class="action-icon"></div>
                    <span class="action-label">卡密激活</span>
                </a>
            </div>
        </section>
        <section class="xgp-catalog-stats" aria-label="应用统计">
            <div class="xgp-stat-item"><i class="fa fa-cube" aria-hidden="true"></i><span>总计应用：</span><strong><?php echo $totalApps; ?></strong></div>
            <div class="xgp-stat-item" title="最近7天更新的应用"><i class="fa fa-sync-alt" aria-hidden="true"></i><span>近期更新：</span><strong><?php echo $recentApps; ?></strong></div>
            <div class="xgp-stat-item"><i class="fa fa-lock-open" aria-hidden="true"></i><span>免费应用：</span><strong><?php echo $freeApps; ?></strong></div>
            <div class="xgp-stat-item"><i class="fa fa-lock" aria-hidden="true"></i><span>付费应用：</span><strong><?php echo $paidApps; ?></strong></div>
        </section>

        <form method="GET" action="/app.php" class="xgp-catalog-search" role="search">
            <input type="hidden" name="type" value="<?php echo htmlspecialchars($selectedType, ENT_QUOTES, 'UTF-8'); ?>">
            <div class="xgp-search-field">
                <input type="search" name="search" value="<?php echo htmlspecialchars($searchKeyword, ENT_QUOTES, 'UTF-8'); ?>" placeholder="搜索应用" aria-label="搜索应用，按回车搜索" autocomplete="off">
                <button type="submit" class="xgp-search-submit" aria-label="搜索应用"><i class="fa fa-search" aria-hidden="true"></i></button>
            </div>
            <label class="xgp-sort-control">
                <i class="fa fa-sort-amount-down" aria-hidden="true"></i>
                <select id="xgp-sort" name="sort" aria-label="应用排序" title="按后台权重优先，同权重按所选方式排序">
                    <?php foreach ($sortOptions as $key => $option): ?>
                    <option value="<?php echo $key; ?>"<?php if ($sort === $key) echo ' selected'; ?>><?php echo $option[0]; ?></option>
                    <?php endforeach; ?>
                </select>
                <i class="fa fa-chevron-down" aria-hidden="true"></i>
            </label>
        </form>

        <nav class="xgp-catalog-tabs" aria-label="应用分类">
            <?php foreach ($appTypes as $typeId => $typeName): $typeHref = '/app.php?' . http_build_query(['type'=>(string)$typeId] + $filters); ?>
            <a class="xgp-catalog-tab" href="<?php echo htmlspecialchars($typeHref, ENT_QUOTES, 'UTF-8'); ?>" <?php echo (string)$typeId === $selectedType ? 'aria-current="page"' : ''; ?>><i class="fa <?php echo $typeIcons[$typeId]; ?>" aria-hidden="true"></i><?php echo $typeName; ?></a>
            <?php endforeach; ?>
        </nav>

        <?php if (trim($sourceNotice) !== ''): ?>
        <aside id="xgp-source-notice" class="xgp-catalog-notice" aria-label="软件源公告">
            <i class="fa fa-bullhorn" aria-hidden="true"></i>
            <span class="xgp-source-notice-copy"><?php echo htmlspecialchars($sourceNotice, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></span>
        </aside>
        <?php endif; ?>

        <section id="xgp-catalog-region" aria-label="应用列表" data-search="<?php echo htmlspecialchars($searchKeyword, ENT_QUOTES, 'UTF-8'); ?>" data-type="<?php echo htmlspecialchars($selectedType, ENT_QUOTES, 'UTF-8'); ?>" data-sort="<?php echo $sort; ?>" data-page="<?php echo $page; ?>">
            <div class="xgp-result-heading"><h2><?php echo htmlspecialchars($appTypes[$selectedType], ENT_QUOTES, 'UTF-8'); ?><?php if ($searchKeyword !== ''): ?> · 搜索结果<?php endif; ?></h2><span>共 <?php echo $filteredTotal; ?> 个应用</span></div>
            <div id="xgp-app-grid" class="xgp-catalog-grid">
                <?php foreach ($apps as $app):
                    $appIcon = !empty($app['image']) ? $app['image'] : $xgpBrandIcon;
                    $appSize = !empty($app['bt2a']) ? round($app['bt2a'] / 1024 / 1024, 1) . ' MB' : '';
                    $isPaid = !empty($app['bt2b']) && $app['bt2b'] == '1';
                    $typeValue = (string)($app['type'] ?? '');
                    $typeName = $appTypes[$typeValue] ?? '其他';
                    $typeIcon = $typeIcons[$typeValue] ?? 'fa-layer-group';
                    $updated = xgpCatalogDate($app['updatetime'] ?? 0, $catalogZone);
                    $description = xgpCatalogDescription((string)($app['keywords'] ?? ''));
                    $appData = json_encode(['id'=>$app['id'],'name'=>$app['name'],'nickname'=>$app['nickname'],'image'=>$appIcon,'size'=>$appSize,'keywords'=>$description,'isPaid'=>$isPaid], JSON_UNESCAPED_UNICODE);
                    $excerpt = trim(strip_tags($description));
                    $excerpt = preg_replace('/^(?:应用简介|【上游应用简介】)\s*/u', '', $excerpt) ?? $excerpt;
                    $parts = preg_split('/\R\s*\R(?=(?:作者[：:]|最低\s*OS[：:]|Bundle\s*ID[：:]|【本地说明与来源】))/u', $excerpt, 2);
                    $excerpt = trim($parts[0] ?? $excerpt);
                ?>
                <article class="app-card xgp-catalog-card" data-app-id="<?php echo (int)$app['id']; ?>" data-app-type="<?php echo htmlspecialchars($typeName, ENT_QUOTES, 'UTF-8'); ?>" data-app-type-icon="<?php echo $typeIcon; ?>" data-updated-label="<?php echo htmlspecialchars($updated['label'], ENT_QUOTES, 'UTF-8'); ?>" data-updated-full="<?php echo htmlspecialchars($updated['full'], ENT_QUOTES, 'UTF-8'); ?>" role="button" tabindex="0" aria-haspopup="dialog" aria-label="查看<?php echo htmlspecialchars($app['name'], ENT_QUOTES, 'UTF-8'); ?>的完整简介" onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();this.click();}" onclick='showAppModal(<?php echo htmlspecialchars($appData, ENT_QUOTES, 'UTF-8'); ?>, this)'>
                    <div class="xgp-category-ribbon"><span><i class="fa <?php echo $typeIcon; ?>" aria-hidden="true"></i><?php echo htmlspecialchars($typeName, ENT_QUOTES, 'UTF-8'); ?></span></div>
                    <span class="xgp-card-access <?php echo $isPaid ? 'is-paid' : 'is-free'; ?>" title="<?php echo $isPaid ? '付费应用' : '免费应用'; ?>" aria-label="<?php echo $isPaid ? '付费应用' : '免费应用'; ?>"><i class="fa <?php echo $isPaid ? 'fa-lock' : 'fa-lock-open'; ?>" aria-hidden="true"></i></span>
                    <div class="xgp-card-header">
                        <img class="xgp-card-icon" src="<?php echo htmlspecialchars($appIcon, ENT_QUOTES, 'UTF-8'); ?>" alt="<?php echo htmlspecialchars($app['name'], ENT_QUOTES, 'UTF-8'); ?>" width="84" height="84" loading="lazy" onerror="this.onerror=null;this.src=this.dataset.fallback" data-fallback="<?= htmlspecialchars($xgpBrandIcon, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
                        <div class="xgp-card-info">
                            <h3 class="xgp-card-name"><?php echo htmlspecialchars($app['name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></h3>
                            <div class="xgp-card-meta"><span><i class="fa fa-code-branch" aria-hidden="true"></i> <?php echo htmlspecialchars($app['nickname'] ?: '版本未知', ENT_QUOTES, 'UTF-8'); ?></span><span><i class="fa fa-file-alt" aria-hidden="true"></i> <?php echo $appSize ?: '大小未知'; ?></span></div>
                            <div class="xgp-card-updated" title="<?php echo htmlspecialchars($updated['full'], ENT_QUOTES, 'UTF-8'); ?>"><i class="fa fa-history" aria-hidden="true"></i> <?php echo htmlspecialchars($updated['iso'] !== '' ? '更新于 ' . $updated['label'] : '更新日期未知', ENT_QUOTES, 'UTF-8'); ?></div>
                        </div>
                    </div>
                    <p class="xgp-card-description"><?php echo htmlspecialchars($excerpt !== '' ? $excerpt : '暂无应用简介', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></p>
                </article>
                <?php endforeach; ?>
            </div>
            <?php if (empty($apps)): ?><div class="xgp-catalog-empty"><i class="fa fa-inbox" aria-hidden="true"></i><h3>暂无符合条件的应用</h3><p>试试其他分类或搜索关键词</p></div><?php endif; ?>
            <div class="xgp-load-more-wrap">
                <button type="button" id="xgp-load-more" class="xgp-load-more" <?php echo $nextUrl !== '' ? 'data-next-url="' . htmlspecialchars($nextUrl, ENT_QUOTES, 'UTF-8') . '"' : 'disabled'; ?>><i class="fa fa-angle-double-down" aria-hidden="true"></i><span><?php echo $nextUrl !== '' ? '加载更多应用' : '已加载全部应用'; ?></span></button>
                <p id="xgp-load-status" role="status" aria-live="polite"></p>
                <noscript><nav aria-label="分页"><?php if ($previousUrl): ?><a href="<?php echo htmlspecialchars($previousUrl, ENT_QUOTES, 'UTF-8'); ?>">上一页</a><?php endif; ?> <?php if ($nextUrl): ?><a href="<?php echo htmlspecialchars($nextUrl, ENT_QUOTES, 'UTF-8'); ?>">下一页</a><?php endif; ?></nav></noscript>
            </div>
        </section>

    </main>

    <footer class="el-footer">
        <?php if ($icpNumber || $copyright): ?>
        <div style="margin-top: 15px; line-height: 1.8;">
            <?php if ($icpNumber): ?><div><a href="https://beian.miit.gov.cn/" target="_blank" rel="noopener noreferrer" style="color: inherit; text-decoration: none; transition: color 0.3s ease;" onmouseover="this.style.color='var(--el-color-primary)'" onmouseout="this.style.color='inherit'"><?php echo htmlspecialchars($icpNumber); ?></a></div><?php endif; ?>
            <?php if ($copyright): ?><div><?php echo htmlspecialchars($copyright); ?></div><?php endif; ?>
        </div>
        <?php endif; ?>
    </footer>
    <script>console.log("\n %c Ning.Si软件源管理系统 %c by Ning.Si | https://github.com/XooUooX/iOS_AppStore ", "color:#fff;background:#409EFF;padding:5px 0;", "color:#eee;background:#444;padding:5px 10px;");</script>
    
    <!-- 返回顶部按钮 -->
    <button id="backToTop" class="back-to-top" onclick="scrollToTop()" title="返回顶部">
        <i class="fa fa-arrow-up"></i>
    </button>

    <div id="app-sheet-modal" class="sheet-modal" role="dialog" aria-modal="true" aria-labelledby="sheet-app-name" onclick="if(event.target===this)hideAppModal()">
        <div class="sheet-modal-overlay" onclick="hideAppModal()"></div>
        <div class="sheet-modal-container">
            <button type="button" class="xgp-modal-close" onclick="hideAppModal()" aria-label="关闭应用详情"><i class="fa fa-times" aria-hidden="true"></i></button>
            <div class="sheet-modal-content">
                <div class="sheet-app-header">
                    <img id="sheet-app-icon" class="sheet-app-icon" src="<?= htmlspecialchars($xgpBrandIcon, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>" alt="应用图标">
                    <div class="sheet-app-title-area">
                        <div id="sheet-app-name" class="sheet-app-name"></div>
                        <div class="sheet-app-meta"><span id="xgp-sheet-type"></span><span id="sheet-app-version"></span><span id="sheet-app-size"></span><span id="xgp-sheet-updated"></span><span id="sheet-app-tag" class="xgp-sr-only"></span></div>
                    </div>
                </div>
                <div class="sheet-app-body"><div id="sheet-app-description" class="sheet-app-description"></div></div>
                <div class="xgp-modal-shortcuts">
                    <a class="xgp-modal-shortcut" href="esign://addsource?url=<?php echo $appstoreUrl; ?>"><img src="uploads/qingsong.png" alt="" width="28" height="28"><span>添加到轻松签</span></a>
                    <a class="xgp-modal-shortcut" href="nsk-sign://addsource?url=<?php echo $appstoreUrl; ?>"><img src="uploads/quanneng.png" alt="" width="28" height="28"><span>添加到全能签</span></a>
                    <a class="xgp-modal-shortcut" href="wnq-signtool://addsource?url=<?php echo $appstoreUrl; ?>"><img src="uploads/wanneng.png" alt="" width="28" height="28"><span>添加到万能签</span></a>
                </div>
            </div>
        </div>
    </div>

    <!-- 签名工具选择弹窗 -->
    <div id="sign-tools-modal" class="sheet-modal" role="dialog" aria-modal="true" aria-labelledby="xgp-sign-tools-title" onclick="if(event.target===this)hideSignToolsModal()">
        <div class="sheet-modal-overlay" onclick="hideSignToolsModal()"></div>
        <div class="sheet-modal-container">
            <div class="sheet-modal-handle-wrapper"><div class="sheet-modal-handle"></div></div>
            <div class="sheet-modal-content">
                <div class="sheet-app-header" style="border-bottom: none; padding-bottom: 8px;">
                    <div class="sheet-app-title-area">
                        <div id="xgp-sign-tools-title" class="sheet-app-name">选择签名工具</div>
                        <div class="sheet-app-meta">点击下方工具快速添加软件源</div>
                    </div>
                </div>
                <div class="sign-tools-grid">
                    <a href="esign://addsource?url=<?php echo $appstoreUrl; ?>" class="sign-tool-item">
                        <div class="sign-tool-icon"><img src="uploads/qingsong.png" alt="轻松签"></div>
                        <span class="sign-tool-name">轻松签</span>
                    </a>
                    <a href="nsk-sign://addsource?url=<?php echo $appstoreUrl; ?>" class="sign-tool-item">
                        <div class="sign-tool-icon"><img src="uploads/quanneng.png" alt="全能签"></div>
                        <span class="sign-tool-name">全能签</span>
                    </a>
                    <a href="wnq-signtool://addsource?url=<?php echo $appstoreUrl; ?>" class="sign-tool-item">
                        <div class="sign-tool-icon"><img src="uploads/wanneng.png" alt="万能签"></div>
                        <span class="sign-tool-name">万能签</span>
                    </a>
                    <a href="/index.php" class="sign-tool-item">
                        <div class="sign-tool-icon"><img src="uploads/Key.png" alt="卡密激活"></div>
                        <span class="sign-tool-name">卡密激活</span>
                    </a>
                </div>
                <button class="sheet-close-button" onclick="hideSignToolsModal()">关闭</button>
            </div>
        </div>
    </div>

    <script src="assets/js/app.js"></script>
<script id="xgp-catalog-interactions">
/* Append existing server-rendered app cards; search and category links remain GET navigation. */
(function () {
    'use strict';

    function initializeCatalog() {
        var region = document.getElementById('xgp-catalog-region');
        if (!region) return;

        var grid = region.querySelector('#xgp-app-grid');
        var button = region.querySelector('#xgp-load-more');
        var status = region.querySelector('#xgp-load-status');
        if (!grid || !button || !status || button.tagName !== 'BUTTON') return;
        if (button.dataset.xgpLoadBound === 'true') return;
        button.dataset.xgpLoadBound = 'true';
        button.type = 'button';
        var sort = document.getElementById('xgp-sort');
        if (sort) sort.addEventListener('change', function () {
            if (sort.form.requestSubmit) sort.form.requestSubmit();
            else sort.form.submit();
        });

        var currentUrl = new URL(window.location.href);
        var currentType = region.getAttribute('data-type') || currentUrl.searchParams.get('type') || 'all';
        var currentSort = region.getAttribute('data-sort') || 'newest';
        var currentSearch = region.hasAttribute('data-search') ? region.getAttribute('data-search') : (currentUrl.searchParams.get('search') || '');
        var lastPage = pageNumber(region.getAttribute('data-page') || currentUrl.searchParams.get('page') || '1');
        var loadedUrls = new Set();
        var batchSize = <?php echo (int)$perPage; ?>;
        var pending = [];
        var busy = false;
        var idleMarkup = button.innerHTML;

        function pageNumber(value) {
            if (!/^[1-9]\d*$/.test(value)) return null;
            var number = Number(value);
            return Number.isSafeInteger(number) ? number : null;
        }

        function validatePageUrl(value, previousPage) {
            if (typeof value !== 'string' || value.trim() === '') {
                throw new Error('缺少下一页地址。');
            }
            var url;
            try {
                url = new URL(value, currentUrl.href);
            } catch (error) {
                throw new Error('下一页地址无效。');
            }
            if (!/^https?:$/.test(url.protocol) || url.origin !== currentUrl.origin ||
                    url.pathname !== '/app.php' || url.username || url.password || url.hash) {
                throw new Error('下一页地址必须是本站应用列表。');
            }
            if (url.searchParams.getAll('page').length !== 1 ||
                    url.searchParams.getAll('type').length > 1 ||
                    url.searchParams.getAll('sort').length !== 1 ||
                    url.searchParams.getAll('search').length > 1) {
                throw new Error('下一页参数无效。');
            }
            var type = url.searchParams.get('type') || 'all';
            if (type !== currentType || url.searchParams.get('sort') !== currentSort ||
                    (url.searchParams.get('search') || '') !== currentSearch) {
                throw new Error('下一页的分类、排序或搜索条件不一致。');
            }
            var page = pageNumber(url.searchParams.get('page') || '');
            if (page === null || previousPage === null || page <= previousPage) {
                throw new Error('下一页页码无效。');
            }
            if (loadedUrls.has(url.href)) {
                throw new Error('下一页地址重复，请刷新列表后重试。');
            }
            return { url: url, page: page };
        }

        function directCards(container) {
            return Array.prototype.filter.call(container.children, function (element) {
                return element.classList.contains('app-card');
            });
        }

        function cardId(card) {
            var id = card.getAttribute('data-app-id');
            if (id === null || id.trim() === '') {
                throw new Error('返回的应用卡片缺少标识。');
            }
            return id.trim();
        }

        function setComplete(message) {
            button.removeAttribute('data-next-url');
            button.disabled = true;
            button.textContent = '已加载全部应用';
            status.textContent = message || '已加载全部应用。';
        }

        if (!(button.getAttribute('data-next-url') || '').trim()) {
            setComplete();
        }

        async function readPage(request, signal) {
            var response = await fetch(request.url.href, {
                method: 'GET',
                credentials: 'same-origin',
                redirect: 'error',
                cache: 'no-store',
                headers: { 'Accept': 'text/html' },
                signal: signal
            });
            if (!response.ok) {
                throw new Error('服务器暂时无法提供下一页（' + response.status + '）。');
            }
            var responseUrl = new URL(response.url);
            if (responseUrl.origin !== currentUrl.origin || responseUrl.pathname !== '/app.php' ||
                    response.redirected) {
                throw new Error('服务器返回了非应用列表页面。');
            }
            var contentType = response.headers.get('Content-Type') || '';
            if (contentType && !/^(?:text\/html|application\/xhtml\+xml)(?:\s*;|\s*$)/i.test(contentType)) {
                throw new Error('服务器返回的内容格式不正确。');
            }

            var html = await response.text();
            var pageDocument = new DOMParser().parseFromString(html, 'text/html');
            var nextRegion = pageDocument.getElementById('xgp-catalog-region');
            var nextGrid = nextRegion && nextRegion.querySelector('#xgp-app-grid');
            if (!nextRegion || !nextGrid || !nextRegion.querySelector('.xgp-result-heading')) {
                throw new Error('下一页缺少完整的应用列表结构。');
            }
            if (nextRegion.getAttribute('data-sort') !== currentSort ||
                    nextRegion.getAttribute('data-type') !== currentType ||
                    nextRegion.getAttribute('data-search') !== currentSearch ||
                    pageNumber(nextRegion.getAttribute('data-page')) !== request.page) {
                throw new Error('返回的列表与当前筛选或排序不一致，请刷新页面。');
            }

            var incomingCards = directCards(nextGrid);
            var nextButton = nextRegion.querySelector('#xgp-load-more');
            if (nextButton && nextButton.tagName !== 'BUTTON') {
                throw new Error('下一页加载控件格式不正确。');
            }
            var followingUrl = nextButton ? (nextButton.getAttribute('data-next-url') || '').trim() : '';
            var following = followingUrl ? validatePageUrl(followingUrl, request.page) : null;
            if (incomingCards.length === 0 && following) {
                throw new Error('下一页没有应用卡片，请稍后重试。');
            }

            return { cards: incomingCards, following: following };
        }

        button.addEventListener('click', async function () {
            if (busy || button.disabled) return;
            var rawNextUrl = (button.getAttribute('data-next-url') || '').trim();
            if (!rawNextUrl && pending.length === 0) {
                setComplete();
                return;
            }

            busy = true;
            button.disabled = true;
            button.textContent = '正在加载…';
            button.setAttribute('aria-busy', 'true');
            region.setAttribute('aria-busy', 'true');
            status.textContent = '正在加载更多应用…';

            var controller = new AbortController();
            var timedOut = false;
            var timeout = window.setTimeout(function () {
                timedOut = true;
                controller.abort();
            }, 20000);

            try {
                // Keep a verified page in memory if the following request fails.
                // A moving catalog can repeat IDs across page boundaries.
                var existing = directCards(grid);
                var wanted = batchSize - (existing.length % batchSize);
                var seenIds = new Set(existing.concat(pending).map(cardId));
                var following = rawNextUrl ? validatePageUrl(rawNextUrl, lastPage) : null;
                var reads = 0;
                while (pending.length < wanted && following && reads < 4) {
                    var request = following;
                    var result = await readPage(request, controller.signal);
                    var fresh = [];
                    result.cards.forEach(function (card) {
                        var id = cardId(card);
                        if (seenIds.has(id)) return;
                        seenIds.add(id);
                        fresh.push(document.importNode(card, true));
                    });
                    pending = pending.concat(fresh);
                    lastPage = request.page;
                    loadedUrls.add(request.url.href);
                    following = result.following;
                    if (following) button.setAttribute('data-next-url', following.url.pathname + following.url.search);
                    else button.removeAttribute('data-next-url');
                    reads += 1;
                }
                // Bound work on heavily reordered feeds, without losing partial results.
                if (following && pending.length < wanted) {
                    button.innerHTML = idleMarkup;
                    status.textContent = '列表有变化，已保留新应用，请继续加载。';
                    return;
                }
                var fragment = document.createDocumentFragment();
                var batch = pending.slice(0, wanted);
                batch.forEach(function (card) {
                    fragment.appendChild(card);
                });

                grid.appendChild(fragment);
                pending = pending.slice(batch.length);
                var totalCount = existing.length + batch.length;
                if (following || pending.length) {
                    button.innerHTML = idleMarkup;
                    status.textContent = '本次新增 ' + batch.length + ' 个应用，已显示 ' + totalCount + ' 个。';
                } else {
                    setComplete('已加载全部应用，当前共 ' + totalCount + ' 个。');
                }
            } catch (error) {
                button.textContent = '重试加载';
                var detail = timedOut ? '请求超时。' :
                    (error instanceof TypeError ? '网络连接失败。' : (error.message || '请求失败。'));
                status.textContent = '加载失败：' + detail + ' 已有应用保持不变，可点击重试。';
            } finally {
                window.clearTimeout(timeout);
                busy = false;
                button.removeAttribute('aria-busy');
                region.removeAttribute('aria-busy');
                button.disabled = !pending.length && !(button.getAttribute('data-next-url') || '').trim();
            }
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initializeCatalog, { once: true });
    } else {
        initializeCatalog();
    }
}());

(function () {
    'use strict';
    var originalShow = window.showAppModal;
    var originalHide = window.hideAppModal;
    var returnFocus = null;
    window.showAppModal = function (app, card) {
        returnFocus = card || document.activeElement;
        originalShow(app);
        var type = document.getElementById('xgp-sheet-type');
        var updated = document.getElementById('xgp-sheet-updated');
        type.textContent = card ? card.getAttribute('data-app-type') : '应用';
        var icon = document.createElement('i');
        var iconName = card && card.getAttribute('data-app-type-icon');
        icon.className = 'fa ' + (/^fa-[a-z-]+$/.test(iconName || '') ? iconName : 'fa-mobile-alt');
        icon.setAttribute('aria-hidden', 'true');
        type.prepend(icon);
        updated.textContent = card ? card.getAttribute('data-updated-label') : '更新日期未知';
        updated.title = card ? card.getAttribute('data-updated-full') : '';
        [['sheet-app-version','fa-code-branch'],['sheet-app-size','fa-file-alt'],['xgp-sheet-updated','fa-history']].forEach(function (entry) {
            var chipIcon = document.createElement('i');
            chipIcon.className = 'fa ' + entry[1];
            chipIcon.setAttribute('aria-hidden', 'true');
            document.getElementById(entry[0]).prepend(chipIcon);
        });
        requestAnimationFrame(function () { document.querySelector('#app-sheet-modal .xgp-modal-close').focus({preventScroll:true}); });
    };
    window.hideAppModal = function () {
        var wasOpen = document.getElementById('app-sheet-modal').classList.contains('active');
        originalHide();
        if (wasOpen && returnFocus && returnFocus.isConnected) returnFocus.focus({preventScroll:true});
    };
    document.addEventListener('keydown', function (event) {
        var modal = document.getElementById('app-sheet-modal');
        if (event.key !== 'Tab' || !modal.classList.contains('active')) return;
        var controls = Array.from(modal.querySelectorAll('a[href],button:not([disabled])')).filter(function (el) { return el.getClientRects().length; });
        if (!controls.length) return;
        var first = controls[0], last = controls[controls.length - 1];
        if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); }
        else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
    });
}());

</script>
</body>
</html>
