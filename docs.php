<?php
// Modified from XooUooX/iOS_AppStore (Ning.Si): documentation layout and configurable branding.
// Upstream attribution and license notices are retained; see the distribution LICENSE.

/**
 * 前台 - 文档/帮助页面
 */
define('IN_SYSTEM', true);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/class.database.php';
require_once __DIR__ . '/includes/class.docs.php';
require_once __DIR__ . '/includes/class.markdown.php';

header('Content-Type: text/html; charset=utf-8');

$db = Database::getInstance();

// 获取网站设置
$siteSettings = [];
$settingNames = ['site_title', 'site_keywords', 'site_description', 'frontend_title', 'icp_number', 'copyright', 'sourceicon', 'name'];
$placeholders = implode(',', array_fill(0, count($settingNames), '?'));
$rows = $db->fetchAll("SELECT name, value FROM " . $db->getTable('config') . " WHERE name IN ($placeholders)", $settingNames);
foreach ($rows as $row) {
    $siteSettings[$row['name']] = $row['value'];
}
require_once __DIR__ . '/includes/xgp-brand.php';
$xgpBrandIcon = xgpBrandIconUrl($siteSettings['sourceicon'] ?? '');
$siteTitle = xgpBrandSetting($siteSettings, ['site_title', 'frontend_title', 'name'], '软件源');
$frontendTitle = xgpBrandSetting($siteSettings, ['frontend_title', 'site_title', 'name'], '软件源');
$siteKeywords = $siteSettings['site_keywords'] ?? '';
$siteDescription = $siteSettings['site_description'] ?? '';
$icpNumber = $siteSettings['icp_number'] ?? '';
$copyright = $siteSettings['copyright'] ?? '';

$docs = new Docs();

// 获取请求的文档
$slug = null;

// 从URL获取slug - 支持多种格式
// 1. /docs.php?slug=xxx
// 2. /docs.php?id=xxx
// 3. /docs/xxx.html (需要 .htaccess 支持)
// 4. /docs/xxx (需要 .htaccess 支持)

if (isset($_GET['slug'])) {
    $slug = $_GET['slug'];
} elseif (isset($_GET['id'])) {
    $id = intval($_GET['id']);
    $doc = $docs->getDocById($id);
    if ($doc) {
        $slug = $doc['slug'];
    }
} else {
    // 从 REQUEST_URI 解析 slug
    $requestUri = $_SERVER['REQUEST_URI'];
    $scriptName = dirname($_SERVER['SCRIPT_NAME']);
    
    // 移除脚本目录前缀
    if (strpos($requestUri, $scriptName) === 0) {
        $requestUri = substr($requestUri, strlen($scriptName));
    }
    
    // 移除查询字符串
    if (strpos($requestUri, '?') !== false) {
        $requestUri = substr($requestUri, 0, strpos($requestUri, '?'));
    }
    
    // 解析 /docs/slug.html 或 /docs/slug 格式
    if (preg_match('#^/docs/([a-zA-Z0-9_-]+)(?:\.html)?/?$#', $requestUri, $matches)) {
        $slug = $matches[1];
    }
}

// 如果有slug，显示单个文档
if ($slug) {
    $doc = $docs->getDocBySlug($slug);
    if (!$doc) {
        http_response_code(404);
        ?>
        <!DOCTYPE html>
        <html lang="zh-CN">
        <head>
            <meta charset="UTF-8">
            <meta name="viewport" content="width=device-width, initial-scale=1.0">
            <title>文档不存在</title>
            <link rel="stylesheet" href="/assets/css/tailwind.css">
            <link rel="stylesheet" href="/assets/css/font-awesome.min.css">
            <link rel="stylesheet" href="/assets/css/style.css">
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

.xgp-front.xgp-kami .el-result + div {
    display: flex;
    justify-content: center;
    gap: 12px;
    flex-wrap: wrap;
}

.xgp-front.xgp-kami .el-result + div > .el-button {
    margin: 0 !important;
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

    .xgp-front.xgp-kami .el-result + div > .el-button {
        width: 100% !important;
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

.xgp-front.xgp-docs .doc-content table :is(th, td) { overflow-wrap: normal; word-break: normal; }

</style>
</head>
        <body class="xgp-front xgp-docs">
            <header class="el-header">
                <div class="el-header__content">
                    <a href="/" class="el-header__logo">
                        <img class="xgp-brand-icon" src="<?= htmlspecialchars($xgpBrandIcon, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>" alt="" width="72" height="72">
                        <?php echo htmlspecialchars($frontendTitle); ?>
                    </a>
                    <?php if (trim((string)$siteDescription) !== ''): ?><p class="xgp-hero-description"><?= htmlspecialchars($siteDescription, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></p><?php endif; ?>
<nav class="el-header__nav" aria-label="网站导航">
                        <a href="/app.php"><i class="fa fa-th-large"></i> 应用中心</a>
                        <a href="/kami.php"><i class="fa fa-gift"></i> 领取卡密</a>
                        <a href="/docs.php" aria-current="page"><i class="fa fa-book"></i> 文档</a>
                    </nav>
                </div>
            </header>
            <div class="el-container">
                <div style="text-align: center; padding: 60px 20px;">
                    <h1 style="font-size: 48px; color: #999; margin-bottom: 20px;">404</h1>
                    <p style="font-size: 16px; color: #666; margin-bottom: 30px;">抱歉，您访问的文档不存在</p>
                    <a href="/docs.php" class="el-button el-button--primary">返回文档列表</a>
                </div>
            </div>
            <footer class="el-footer">
                <div class="el-footer__content">
                    <?php if ($copyright): ?><p><?php echo $copyright; ?></p><?php endif; ?>
                    <?php if ($icpNumber): ?><p><a href="https://beian.miit.gov.cn/" target="_blank"><?php echo htmlspecialchars($icpNumber); ?></a></p><?php endif; ?>
                </div>
            </footer>
        </body>
        </html>
        <?php
        exit;
    }
    
    // 显示单个文档
    ?>
    <!DOCTYPE html>
    <html lang="zh-CN">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title><?php echo htmlspecialchars($doc['title']); ?> - 文档</title>
        <?php if ($siteKeywords): ?><meta name="keywords" content="<?php echo htmlspecialchars($siteKeywords); ?>"><?php endif; ?>
        <?php if ($siteDescription): ?><meta name="description" content="<?php echo htmlspecialchars($siteDescription); ?>"><?php endif; ?>
        <link rel="stylesheet" href="/assets/css/tailwind.css">
        <link rel="stylesheet" href="/assets/css/font-awesome.min.css">
        <link rel="stylesheet" href="/assets/css/style.css">
        <style>
            .doc-wrapper { display: flex; gap: 24px; }
            .doc-sidebar { flex: 0 0 260px; order: 1; }
            .doc-main { flex: 1; min-width: 0; order: 2; }
            
            .sidebar-card { 
                background: white; 
                border-radius: 12px; 
                box-shadow: 0 2px 8px rgba(0,0,0,0.08); 
                overflow: hidden; 
                margin-bottom: 24px;
                border: 1px solid #f0f0f0;
            }
            .sidebar-card-header { 
                background: linear-gradient(135deg, var(--el-color-primary) 0%, #5a67d8 100%);
                color: white; 
                padding: 16px 18px; 
                font-weight: 600;
                font-size: 14px;
                display: flex;
                align-items: center;
                gap: 8px;
            }
            .sidebar-card-body { padding: 0; }
            .sidebar-item { 
                padding: 12px 16px; 
                border-bottom: 1px solid #f5f5f5; 
                transition: all 0.3s ease;
                position: relative;
            }
            .sidebar-item:last-child { border-bottom: none; }
            .sidebar-item a { 
                color: #555; 
                text-decoration: none; 
                display: block; 
                font-size: 13px; 
                line-height: 1.6;
                transition: all 0.3s ease;
            }
            .sidebar-item a:hover { 
                color: var(--el-color-primary);
                padding-left: 8px;
            }
            .sidebar-item.active { background: rgba(102, 126, 234, 0.05); }
            .sidebar-item.active a { 
                color: var(--el-color-primary); 
                font-weight: 600;
            }
            .sidebar-item.active::before {
                content: '';
                position: absolute;
                left: 0;
                top: 0;
                bottom: 0;
                width: 3px;
                background: var(--el-color-primary);
            }
            
            .doc-content { max-width: 100%; }
            .doc-content h2 { 
                margin-top: 32px; 
                margin-bottom: 16px; 
                font-size: 22px; 
                font-weight: 700;
                color: #222;
                padding-bottom: 12px;
                border-bottom: 2px solid #f0f0f0;
            }
            .doc-content h3 { 
                margin-top: 24px; 
                margin-bottom: 12px; 
                font-size: 18px; 
                font-weight: 600;
                color: #333;
            }
            .doc-content h4 {
                margin-top: 16px;
                margin-bottom: 10px;
                font-size: 15px;
                font-weight: 600;
                color: #444;
            }
            .doc-content p { 
                margin-bottom: 14px; 
                line-height: 1.8;
                color: #555;
            }
            .doc-content code { 
                background: #f5f5f5; 
                padding: 3px 8px; 
                border-radius: 4px; 
                font-family: 'Courier New', monospace;
                font-size: 13px;
                color: #d63384;
            }
            .doc-content pre { 
                background: #2d2d2d; 
                color: #f8f8f2;
                padding: 16px; 
                border-radius: 8px; 
                overflow-x: auto; 
                margin-bottom: 16px;
                border: 1px solid #3e3d32;
            }
            .doc-content pre code { 
                background: none; 
                padding: 0;
                color: #f8f8f2;
            }
            .doc-content ul, .doc-content ol { 
                margin-left: 24px; 
                margin-bottom: 16px;
            }
            .doc-content li { 
                margin-bottom: 10px;
                line-height: 1.7;
                color: #555;
            }
            .doc-content blockquote { 
                border-left: 4px solid var(--el-color-primary); 
                padding: 12px 16px;
                margin-left: 0; 
                margin-bottom: 16px; 
                color: #666;
                background: #f9f9f9;
                border-radius: 4px;
            }
            .doc-content table { 
                border-collapse: collapse; 
                width: 100%; 
                margin: 16px 0;
                border: 1px solid #ddd;
                border-radius: 6px;
                overflow: hidden;
            }
            .doc-content table th, .doc-content table td { 
                border: 1px solid #ddd; 
                padding: 12px 14px; 
                text-align: left;
            }
            .doc-content table th { 
                background: #f5f5f5;
                font-weight: 600;
                color: #333;
            }
            .doc-content table tr:hover { background: #fafafa; }
            .doc-content img { 
                max-width: 100%; 
                height: auto; 
                margin: 16px 0;
                border-radius: 8px;
                border: 1px solid #e0e0e0;
            }
            .doc-meta { 
                display: flex; 
                gap: 24px; 
                font-size: 13px; 
                color: rgba(255,255,255,0.85);
                margin-bottom: 0;
            }
            .doc-meta span {
                display: flex;
                align-items: center;
                gap: 6px;
            }
            
            .breadcrumb {
                display: flex;
                align-items: center;
                gap: 8px;
                font-size: 13px;
                margin-bottom: 20px;
                color: #999;
            }
            .breadcrumb a {
                color: var(--el-color-primary);
                text-decoration: none;
                transition: all 0.3s ease;
            }
            .breadcrumb a:hover {
                text-decoration: underline;
            }
            
            @media (max-width: 768px) {
                .doc-wrapper { 
                    flex-direction: column; 
                    gap: 16px;
                }
                .doc-sidebar { 
                    flex: 1; 
                    order: 3;
                }
                .doc-main { 
                    order: 1;
                }
            }
        </style>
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

.xgp-front.xgp-kami .el-result + div {
    display: flex;
    justify-content: center;
    gap: 12px;
    flex-wrap: wrap;
}

.xgp-front.xgp-kami .el-result + div > .el-button {
    margin: 0 !important;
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

    .xgp-front.xgp-kami .el-result + div > .el-button {
        width: 100% !important;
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

.xgp-front.xgp-docs .doc-content table :is(th, td) { overflow-wrap: normal; word-break: normal; }

</style>
</head>
    <body class="xgp-front xgp-docs">
        <header class="el-header">
            <div class="el-header__content">
                <a href="/index.php" class="el-header__logo">
                    <img class="xgp-brand-icon" src="<?= htmlspecialchars($xgpBrandIcon, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>" alt="" width="72" height="72">
                    <?php echo htmlspecialchars($frontendTitle); ?>
                </a>
                <?php if (trim((string)$siteDescription) !== ''): ?><p class="xgp-hero-description"><?= htmlspecialchars($siteDescription, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></p><?php endif; ?>
<nav class="el-header__nav" aria-label="网站导航">
                    <a href="/app.php"><i class="fa fa-th-large"></i> 应用中心</a>
                    <a href="/kami.php"><i class="fa fa-gift"></i> 领取卡密</a>
                    <a href="/docs.php" aria-current="page"><i class="fa fa-book"></i> 文档</a>
                </nav>
            </div>
        </header>

        <div class="el-container">
            <div style="background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); color: white; padding: 48px 24px; border-radius: 12px; margin-bottom: 32px; text-align: center; box-shadow: 0 8px 24px rgba(102, 126, 234, 0.3);">
                <h1 style="font-size: 32px; margin-bottom: 12px; font-weight: 700;"><?php echo htmlspecialchars($doc['title']); ?></h1>
                <div class="doc-meta">
                    <span><i class="fa fa-calendar"></i> <?php echo date('Y-m-d', strtotime($doc['create_time'])); ?></span>
                    <span><i class="fa fa-eye"></i> <?php echo $doc['views']; ?> 次浏览</span>
                </div>
            </div>
            
            <div class="breadcrumb">
                <a href="/docs.php" aria-current="page"><i class="fa fa-home"></i> 文档首页</a>
                <span>/</span>
                <span><?php echo htmlspecialchars($doc['title']); ?></span>
            </div>
            
            <div class="doc-wrapper">
                <!-- 左侧边栏 -->
                <div class="doc-sidebar">
                    <?php
                    // 获取同分类的其他文章
                    $relatedDocs = $docs->getAllDocs($doc['category'], 1);
                    if (!empty($relatedDocs)):
                    ?>
                    <div class="sidebar-card">
                        <div class="sidebar-card-header">
                            <i class="fa fa-list"></i> 本分类文章
                        </div>
                        <div class="sidebar-card-body">
                            <?php foreach ($relatedDocs as $relatedDoc): ?>
                            <div class="sidebar-item <?php echo $relatedDoc['id'] == $doc['id'] ? 'active' : ''; ?>">
                                <a href="/docs/<?php echo urlencode($relatedDoc['slug']); ?>.html" title="<?php echo htmlspecialchars($relatedDoc['title']); ?>">
                                    <?php echo htmlspecialchars($relatedDoc['title'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>
                                </a>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>
                
                <!-- 主内容区 -->
                <div class="doc-main">
                    <div class="doc-content" style="background: white; padding: 32px; border-radius: 12px; box-shadow: 0 2px 8px rgba(0,0,0,0.08); border: 1px solid #f0f0f0; margin-bottom: 32px;">
                        <?php 
                        $content = Markdown::parse($doc['content']);
                        // 检查是否包含未解析的占位符
                        if (preg_match('/(PLACEHOLDER\d+_?|INLINECODE\d+|CODEBLOCK\d+)/', $content)) {
                            echo '<div style="background: #fff3cd; border: 1px solid #ffc107; border-radius: 4px; padding: 15px; margin-bottom: 20px; color: #856404;">';
                            echo '<strong>⚠️ 文档内容异常</strong><br>';
                            echo '文档内容包含未解析的占位符。这通常是因为：<br>';
                            echo '• 文档编辑器保存时出现问题<br>';
                            echo '• 文档从其他系统导入时格式不兼容<br>';
                            echo '• 数据库中的内容被损坏<br><br>';
                            echo '建议：请联系管理员重新编辑并保存此文档。';
                            echo '</div>';
                        }
                        echo $content;
                        ?>
                    </div>
                    
                    <div style="text-align: center; margin-bottom: 32px;">
                        <a href="/docs.php" class="el-button el-button--primary" style="display: inline-flex; align-items: center; gap: 8px; padding: 10px 24px; border-radius: 6px; text-decoration: none; font-weight: 500; transition: all 0.3s ease;">
                            <i class="fa fa-arrow-left"></i> 返回文档列表
                        </a>
                    </div>
                </div>
            </div>
        </div>

        <footer class="el-footer">
            <div class="el-footer__content">
                <?php if ($copyright): ?><p><?php echo $copyright; ?></p><?php endif; ?>
                <?php if ($icpNumber): ?><p><a href="https://beian.miit.gov.cn/" target="_blank"><?php echo htmlspecialchars($icpNumber); ?></a></p><?php endif; ?>
            </div>
        </footer>
    </body>
    </html>
    <?php
} else {
    // 显示文档列表
    $allDocs = $docs->getAllDocs(null, 1);
    ?>
    <!DOCTYPE html>
    <html lang="zh-CN">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>文档中心 - <?php echo htmlspecialchars($siteTitle); ?></title>
        <?php if ($siteKeywords): ?><meta name="keywords" content="<?php echo htmlspecialchars($siteKeywords); ?>"><?php endif; ?>
        <?php if ($siteDescription): ?><meta name="description" content="<?php echo htmlspecialchars($siteDescription); ?>"><?php endif; ?>
        <link rel="stylesheet" href="/assets/css/tailwind.css">
        <link rel="stylesheet" href="/assets/css/font-awesome.min.css">
        <link rel="stylesheet" href="/assets/css/style.css">
        <style>
            .docs-header {
                background: linear-gradient(135deg, rgba(59, 130, 246, 0.8) 0%, rgba(99, 102, 241, 0.8) 100%), url('/uploads/footer-bg.jpg') center/cover;
                color: white;
                padding: 40px 24px;
                border-radius: 12px;
                margin-bottom: 32px;
                text-align: center;
                box-shadow: 0 4px 12px rgba(59, 130, 246, 0.2);
                position: relative;
                overflow: hidden;
            }
            .docs-header::before {
                content: '';
                position: absolute;
                top: 0;
                left: 0;
                right: 0;
                bottom: 0;
                background-image: 
                    radial-gradient(circle at 20% 50%, rgba(255,255,255,0.08) 0%, transparent 50%),
                    radial-gradient(circle at 80% 80%, rgba(255,255,255,0.03) 0%, transparent 50%);
                pointer-events: none;
            }
            .docs-header::after {
                content: '';
                position: absolute;
                top: -60%;
                right: -15%;
                width: 300px;
                height: 300px;
                background: rgba(255,255,255,0.03);
                border-radius: 50%;
                pointer-events: none;
            }
            .docs-header-content {
                position: relative;
                z-index: 1;
            }
            .docs-header-icon {
                width: 50px;
                height: 50px;
                background: rgba(255,255,255,0.15);
                border-radius: 10px;
                display: flex;
                align-items: center;
                justify-content: center;
                margin: 0 auto 12px;
                font-size: 28px;
                backdrop-filter: blur(10px);
                border: 1px solid rgba(255,255,255,0.2);
            }
            .docs-header h1 {
                font-size: 28px;
                margin-bottom: 8px;
                font-weight: 700;
                letter-spacing: -0.3px;
            }
            .docs-header p {
                font-size: 14px;
                opacity: 0.9;
                margin: 0;
                font-weight: 300;
                letter-spacing: 0.2px;
            }
            .docs-header-stats {
                display: flex;
                justify-content: center;
                gap: 30px;
                margin-top: 16px;
                padding-top: 16px;
                border-top: 1px solid rgba(255,255,255,0.15);
            }
            .docs-header-stat {
                display: flex;
                flex-direction: column;
                align-items: center;
            }
            .docs-header-stat-value {
                font-size: 18px;
                font-weight: 700;
                margin-bottom: 2px;
            }
            .docs-header-stat-label {
                font-size: 11px;
                opacity: 0.8;
                text-transform: uppercase;
                letter-spacing: 0.8px;
            }
            
            .docs-search {
                position: relative;
                width: 100%;
                max-width: 500px;
                margin: 0 auto 40px;
            }
            .docs-search input {
                width: 100%;
                padding: 14px 18px 14px 44px;
                border: 1px solid #e0e0e0;
                border-radius: 8px;
                font-size: 14px;
                transition: all 0.3s ease;
                box-shadow: 0 2px 8px rgba(0,0,0,0.06);
            }
            .docs-search input:focus {
                outline: none;
                border-color: var(--el-color-primary);
                box-shadow: 0 4px 12px rgba(102, 126, 234, 0.2);
            }
            .docs-search button {
                position: absolute;
                left: 12px;
                top: 50%;
                transform: translateY(-50%);
                background: none;
                border: none;
                color: #999;
                cursor: pointer;
                font-size: 16px;
                transition: all 0.3s ease;
            }
            .docs-search input:focus ~ button {
                color: var(--el-color-primary);
            }
            
            .tabs {
                display: flex;
                gap: 12px;
                margin-bottom: 32px;
                flex-wrap: wrap;
                justify-content: center;
            }
            .tab-btn {
                padding: 10px 24px;
                background: white;
                border: 2px solid #e0e0e0;
                border-radius: 8px;
                cursor: pointer;
                font-size: 14px;
                font-weight: 500;
                transition: all 0.3s ease;
                color: #555;
            }
            .tab-btn:hover {
                border-color: var(--el-color-primary);
                color: var(--el-color-primary);
            }
            .tab-btn.active {
                background: var(--el-color-primary);
                color: white;
                border-color: var(--el-color-primary);
                box-shadow: 0 4px 12px rgba(102, 126, 234, 0.3);
            }
            
            .docs-grid {
                display: grid;
                grid-template-columns: repeat(auto-fill, minmax(320px, 1fr));
                gap: 24px;
                margin-bottom: 40px;
            }
            
            .doc-card {
                background: white;
                padding: 24px;
                border-radius: 12px;
                box-shadow: 0 2px 8px rgba(0,0,0,0.08);
                transition: all 0.3s ease;
                cursor: pointer;
                text-decoration: none;
                color: inherit;
                display: flex;
                flex-direction: column;
                border: 1px solid #f0f0f0;
                position: relative;
                overflow: hidden;
            }
            .doc-card::before {
                content: '';
                position: absolute;
                top: 0;
                left: 0;
                right: 0;
                height: 4px;
                background: linear-gradient(90deg, var(--el-color-primary), #5a67d8);
                transform: scaleX(0);
                transform-origin: left;
                transition: transform 0.3s ease;
            }
            .doc-card:hover {
                transform: translateY(-6px);
                box-shadow: 0 12px 24px rgba(0,0,0,0.12);
                border-color: var(--el-color-primary);
            }
            .doc-card:hover::before {
                transform: scaleX(1);
            }
            
            .doc-card-icon {
                width: 48px;
                height: 48px;
                background: linear-gradient(135deg, rgba(102, 126, 234, 0.1), rgba(90, 103, 216, 0.1));
                border-radius: 8px;
                display: flex;
                align-items: center;
                justify-content: center;
                margin-bottom: 16px;
                font-size: 24px;
                color: var(--el-color-primary);
            }
            
            .doc-card h3 {
                font-size: 18px;
                margin-bottom: 10px;
                color: #222;
                font-weight: 600;
                line-height: 1.4;
            }
            .doc-card p {
                color: #666;
                font-size: 13px;
                margin-bottom: 16px;
                line-height: 1.6;
                flex: 1;
            }
            .doc-meta {
                display: flex;
                justify-content: space-between;
                align-items: center;
                font-size: 12px;
                color: #999;
                padding-top: 12px;
                border-top: 1px solid #f5f5f5;
            }
            .doc-category {
                display: inline-block;
                padding: 4px 10px;
                background: rgba(102, 126, 234, 0.1);
                color: var(--el-color-primary);
                border-radius: 4px;
                font-weight: 500;
            }
            
            .empty {
                text-align: center;
                padding: 60px 20px;
                color: #999;
                grid-column: 1 / -1;
            }
            .empty i {
                font-size: 64px;
                margin-bottom: 20px;
                opacity: 0.3;
                display: block;
            }
            .empty p {
                font-size: 16px;
                margin: 0;
            }
            
            @media (max-width: 768px) {
                  .docs-header {
                      padding: 30px 16px;
                  }
                  .docs-header h1 {
                      font-size: 22px;
                  }
                  .docs-header p {
                      font-size: 13px;
                  }
                  .docs-header-icon {
                      width: 40px;
                      height: 40px;
                      font-size: 22px;
                  }
                  .docs-header-stats {
                      gap: 20px;
                      margin-top: 12px;
                      padding-top: 12px;
                  }
                  .docs-header-stat-value {
                      font-size: 16px;
                  }
                  .docs-header-stat-label {
                      font-size: 10px;
                  }
                 .docs-grid {
                     grid-template-columns: 1fr;
                     gap: 16px;
                 }
                 .tabs {
                     justify-content: flex-start;
                     overflow-x: auto;
                     padding-bottom: 8px;
                 }
             }
        </style>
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

.xgp-front.xgp-kami .el-result + div {
    display: flex;
    justify-content: center;
    gap: 12px;
    flex-wrap: wrap;
}

.xgp-front.xgp-kami .el-result + div > .el-button {
    margin: 0 !important;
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

    .xgp-front.xgp-kami .el-result + div > .el-button {
        width: 100% !important;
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

.xgp-front.xgp-docs .doc-content table :is(th, td) { overflow-wrap: normal; word-break: normal; }

</style>
</head>
    <body class="xgp-front xgp-docs">
        <header class="el-header">
            <div class="el-header__content">
                <a href="/index.php" class="el-header__logo">
                    <img class="xgp-brand-icon" src="<?= htmlspecialchars($xgpBrandIcon, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>" alt="" width="72" height="72">
                    <?php echo htmlspecialchars($frontendTitle); ?>
                </a>
                <?php if (trim((string)$siteDescription) !== ''): ?><p class="xgp-hero-description"><?= htmlspecialchars($siteDescription, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></p><?php endif; ?>
<nav class="el-header__nav" aria-label="网站导航">
                    <a href="/app.php"><i class="fa fa-th-large"></i> 应用中心</a>
                    <a href="/kami.php"><i class="fa fa-gift"></i> 领取卡密</a>
                    <a href="/docs.php" aria-current="page"><i class="fa fa-book"></i> 文档</a>
                </nav>
            </div>
        </header>

        <div class="el-container">
            <div class="docs-header">
                <div class="docs-header-content">
                    <div class="docs-header-icon">
                        <i class="fa fa-book"></i>
                    </div>
                    <h1>文档中心</h1>
                    <p>查看帮助文档、使用指南和常见问题</p>
                    <div class="docs-header-stats">
                        <div class="docs-header-stat">
                            <div class="docs-header-stat-value"><?php echo count($allDocs); ?></div>
                            <div class="docs-header-stat-label">篇文档</div>
                        </div>
                        <div class="docs-header-stat">
                            <div class="docs-header-stat-value"><?php echo array_sum(array_column($allDocs, 'views')); ?></div>
                            <div class="docs-header-stat-label">次浏览</div>
                        </div>
                    </div>
                </div>
            </div>
            
            <div class="docs-search">
                <input type="text" id="search-input" aria-label="搜索文档" placeholder="搜索文档..." onkeyup="searchDocs()">
                <button type="button" onclick="searchDocs()" aria-label="搜索文档"><i class="fa fa-search"></i></button>
            </div>

            <div class="tabs">
                <button class="tab-btn active" onclick="filterDocs('all', this)">全部</button>
                <button class="tab-btn" onclick="filterDocs('help', this)">帮助</button>
                <button class="tab-btn" onclick="filterDocs('docs', this)">文档</button>
                <button class="tab-btn" onclick="filterDocs('guide', this)">指南</button>
            </div>

            <div class="docs-grid" id="docs-container">
                <?php if (empty($allDocs)): ?>
                    <div class="empty">
                        <i class="fa fa-inbox"></i>
                        <p>暂无文档</p>
                    </div>
                <?php else: ?>
                    <?php foreach ($allDocs as $doc): ?>
                    <a href="/docs/<?php echo urlencode($doc['slug']); ?>.html" class="doc-card" data-category="<?php echo htmlspecialchars($doc['category']); ?>" data-title="<?php echo htmlspecialchars($doc['title']); ?>">
                        <div class="doc-card-icon">
                            <?php 
                            $icons = ['help' => 'fa-question-circle', 'docs' => 'fa-book', 'guide' => 'fa-compass'];
                            $icon = $icons[$doc['category']] ?? 'fa-file-alt';
                            ?>
                            <i class="fa <?php echo $icon; ?>"></i>
                        </div>
                        <h3><?php echo htmlspecialchars($doc['title']); ?></h3>
                        <p><?php echo htmlspecialchars($doc['description'] ?? substr(strip_tags($doc['content']), 0, 100)); ?></p>
                        <div class="doc-meta">
                            <span class="doc-category"><?php echo ['help' => '帮助', 'docs' => '文档', 'guide' => '指南'][$doc['category']] ?? $doc['category']; ?></span>
                            <span><i class="fa fa-eye"></i> <?php echo $doc['views']; ?></span>
                        </div>
                    </a>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>

        <footer class="el-footer">
            <div class="el-footer__content">
                <?php if ($copyright): ?><p><?php echo $copyright; ?></p><?php endif; ?>
                <?php if ($icpNumber): ?><p><a href="https://beian.miit.gov.cn/" target="_blank"><?php echo htmlspecialchars($icpNumber); ?></a></p><?php endif; ?>
            </div>
        </footer>

        <script>
        function filterDocs(category, button) {
            const cards = document.querySelectorAll('.doc-card');
            const buttons = document.querySelectorAll('.tab-btn');
            
            buttons.forEach(btn => btn.classList.remove('active'));
            button.classList.add('active');
            
            cards.forEach(card => {
                if (category === 'all' || card.dataset.category === category) {
                    card.style.display = 'flex';
                } else {
                    card.style.display = 'none';
                }
            });
        }
        
        function searchDocs() {
            const searchInput = document.getElementById('search-input').value.toLowerCase();
            const cards = document.querySelectorAll('.doc-card');
            
            cards.forEach(card => {
                const title = card.dataset.title.toLowerCase();
                if (title.includes(searchInput)) {
                    card.style.display = 'flex';
                } else {
                    card.style.display = 'none';
                }
            });
        }
        </script>
    <script>console.log("\n %c Ning.Si软件源管理系统 %c by Ning.Si | https://github.com/XooUooX/iOS_AppStore ", "color:#fff;background:#409EFF;padding:5px 0;", "color:#eee;background:#444;padding:5px 10px;");</script>
</body>
</html>
    <?php
}
?>
