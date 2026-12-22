<?php
// Modified from XooUooX/iOS_AppStore (Ning.Si): dashboard menu and subscriptions entry.
// Upstream attribution and license notices are retained; see the distribution LICENSE.
require_once __DIR__ . '/branding.php';

// Keep the dashboard available while a site is installing or replacing files.
// Reading a badge must never make a release or download request.
function xgpAdminUpdatesReady(): bool {
    return !empty($_SESSION['admin_logged_in']) && function_exists('generateCsrfToken')
        && is_file(__DIR__ . '/../install.lock') && is_file(__DIR__ . '/../includes/xgp-updates.php');
}

function xgpAdminUpdateBadge(): bool {
    static $badge = null;
    if (!xgpAdminUpdatesReady()) return false;
    if ($badge === null) {
        try {
            require_once __DIR__ . '/../includes/xgp-updates.php';
            $badge = xgpUpdateBadge();
        } catch (Throwable $e) {
            $badge = false;
        }
    }
    return (bool)$badge;
}

function xgpAdminUpdateDue(): bool {
    if (!xgpAdminUpdatesReady() || basename($_SERVER['SCRIPT_NAME'] ?? '') === 'updates.php') return false;
    try {
        require_once __DIR__.'/../includes/xgp-updates.php';
        return (new XgpUpdates(dirname(__DIR__)))->due();
    } catch (Throwable $ignore) {
        return false;
    }
}

function renderHeader($title, $activeMenu = '', $paymentChannel = '') {
    $menuItems = [
        ['id' => 'index', 'url' => 'index.php', 'icon' => 'chart', 'title' => '概览'],
        ['section' => '卡密相关'],
        ['id' => 'card_keys', 'url' => 'card_keys.php', 'icon' => 'credit-card', 'title' => '卡密管理'],
        ['id' => 'card_claim', 'url' => 'card_claim.php', 'icon' => 'gift', 'title' => '卡密领取'],
        ['id' => 'payments', 'url' => 'payments.php', 'icon' => 'credit-card', 'title' => '支付管理'],
        ['id' => 'pay_products', 'url' => 'payments.php?tab=products', 'icon' => 'package', 'title' => '套餐管理'],
        ['id' => 'pay_orders', 'url' => 'payments.php?tab=orders', 'icon' => 'receipt', 'title' => '订单管理'],
        ['id' => 'pay_stats', 'url' => 'payments.php?tab=stats', 'icon' => 'revenue', 'title' => '营收统计'],
        ['section' => '推广员管理'],
        ['id' => 'affiliates_agents', 'url' => 'affiliates.php?tab=agents', 'icon' => 'users', 'title' => '推广员账号'],
        ['id' => 'affiliates_rules', 'url' => 'affiliates.php?tab=rules', 'icon' => 'sliders', 'title' => '佣金规则'],
        ['id' => 'affiliates_orders', 'url' => 'affiliates.php?tab=orders', 'icon' => 'receipt', 'title' => '推广订单'],
        ['id' => 'affiliates_customers', 'url' => 'affiliates.php?tab=customers', 'icon' => 'link', 'title' => '客户归属'],
        ['id' => 'affiliates_withdrawals', 'url' => 'affiliates.php?tab=withdrawals', 'icon' => 'revenue', 'title' => '提现审核'],
        ['id' => 'affiliates_audit', 'url' => 'affiliates.php?tab=audit', 'icon' => 'book', 'title' => '审计记录'],
        ['id' => 'affiliates_settings', 'url' => 'affiliates.php?tab=settings', 'icon' => 'settings', 'title' => '推广设置'],
        ['section' => '设备管理'],
        ['id' => 'devices', 'url' => 'devices.php', 'icon' => 'smartphone', 'title' => '设备管理'],
        ['id' => 'black_list', 'url' => 'black_list.php', 'icon' => 'ban', 'title' => '设备黑名单'],
        ['section' => '软件源管理'],
        ['id' => 'sources', 'url' => 'sources.php', 'icon' => 'settings', 'title' => '软件源配置'],
        ['id' => 'copy_source', 'url' => 'copy_source.php', 'icon' => 'download', 'title' => '软件源复制'],
        ['id' => 'subscriptions', 'url' => 'subscriptions.php', 'icon' => 'download', 'title' => '订阅源管理'],
        ['section' => '资源管理'],
        ['id' => 'apps', 'url' => 'apps.php', 'icon' => 'package', 'title' => '应用管理'],
        ['id' => 'docs', 'url' => 'docs.php', 'icon' => 'book', 'title' => '文档管理'],
        ['section' => '监控与接口'],
        ['id' => 'api_request', 'url' => 'api_request.php', 'icon' => 'link', 'title' => 'API请求'],
        ['id' => 'monitor', 'url' => 'monitor.php', 'icon' => 'eye', 'title' => '监控记录'],
        ['id' => 'download_stats', 'url' => 'download_stats.php', 'icon' => 'chart', 'title' => '下载统计'],
        ['section' => '网站管理'],
        ['id' => 'site_settings', 'url' => 'site_settings.php', 'icon' => 'sliders', 'title' => '网站设置'],
        ['id' => 'mail', 'url' => 'mail.php', 'icon' => 'mail', 'title' => '邮件中心'],
        ['id' => 'site_security', 'url' => 'site_security.php', 'icon' => 'lock', 'title' => '网站安全'],
        ['id' => 'updates', 'url' => 'updates.php', 'icon' => 'refresh', 'title' => '系统更新'],
    ];
    
    // Use the first link as a stable key; native disclosures also work without JS.
    $section = $currentSection = null;
    foreach ($menuItems as $i => $item) {
        if (isset($item['section'])) $section = $menuItems[$i+1]['id'];
        elseif ($item['id'] === $activeMenu) $currentSection = $section;
    }
    $username = $_SESSION['admin_username'] ?? 'Admin';
    $userInitial = strtoupper(substr($username, 0, 1));
    
    $brand = xgpAdminBrand();
    $siteTitle = $brand['title'];
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php if (xgpAdminUpdatesReady()): ?>
    <meta name="xgp-update-token" content="<?= htmlspecialchars(generateCsrfToken(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
    <?php endif; ?>
    <style>
        [data-update-dot]{display:inline-block;flex:none;width:8px;height:8px;border-radius:50%;background:#e7374d;vertical-align:middle}
        [data-update-dot][hidden]{display:none!important}
        .sidebar-nav [data-update-dot]{margin-left:auto}
    </style>
    <title><?php echo htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?> - <?php echo htmlspecialchars($siteTitle, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></title>
    <link rel="stylesheet" href="assets/admin.css">
    <link rel="stylesheet" href="assets/css/header.css?v=2">
    <script defer src="assets/js/navigation.js?v=1"></script>
    <link rel="stylesheet" href="assets/css/forms.css">
    <link rel="stylesheet" href="assets/css/apps.css">
    <?php if ($activeMenu === 'card_keys'): ?><link rel="stylesheet" href="assets/css/card_keys.css?v=4"><?php endif; ?>
    <link rel="stylesheet" href="assets/css/devices.css?v=2">
    <link rel="stylesheet" href="assets/css/blacklist.css">
    <?php if ($activeMenu === 'mail'): ?><link rel="stylesheet" href="assets/css/mail.css?v=6"><?php endif; ?>
    <?php if ($paymentChannel === 'opcpay'): ?><link rel="stylesheet" href="assets/css/opcpay.css?v=1"><?php endif; ?>
    <?php if ($paymentChannel): ?>
    <style>
        .payment-tabs{display:flex;gap:24px;margin:0 0 20px;border-bottom:1px solid var(--gray-200)}
        .payment-tabs a{min-width:76px;padding:7px 12px 12px;text-align:center;border-bottom:3px solid transparent;font-size:15px;font-weight:600;color:var(--gray-600);text-decoration:none}
        .payment-tabs a:hover,.payment-tabs [aria-current]{color:#1d58b5;border-color:#367aeb;text-decoration:none}
        @media(max-width:600px){.payment-tabs{gap:0;margin-bottom:14px}.payment-tabs a{flex:1}}
    </style>
    <?php endif; ?>
</head>
<body<?= str_starts_with((string)$activeMenu,'affiliates_')?' class="admin-affiliate-page"':'' ?>>
    <div class="admin-wrapper">
        <aside class="admin-sidebar" id="sidebar">
            <div class="sidebar-header">
                <div class="sidebar-logo">
                    <div class="logo-icon">
                        <img src="<?php echo htmlspecialchars($brand['icon'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" alt="" class="logo-image">
                    </div>
                    <div class="logo-text">
                        <div class="logo-title"><?php echo htmlspecialchars($siteTitle); ?></div>
                        <div class="logo-subtitle">管理系统</div>
                    </div>
                </div>
            </div>
            <nav class="sidebar-nav" aria-label="后台导航">
                <?php $section = null; foreach ($menuItems as $i => $item): ?>
                    <?php if (isset($item['section'])): ?>
                        <?php if ($section !== null): ?></details><?php endif; ?>
                        <?php $section = $menuItems[$i+1]['id']; ?>
                        <details class="nav-section" data-section="<?= $section ?>"<?= $currentSection === $section ? ' open data-current' : '' ?>>
                            <summary class="nav-section-title"><?= $item['section'] ?><svg width="16" height="16" viewBox="0 0 16 16" fill="none" aria-hidden="true"><path d="m6 4 4 4-4 4" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg></summary>
                    <?php else: ?>
                        <a href="<?php echo $item['url']; ?>" class="nav-link <?php echo $activeMenu === $item['id'] ? 'active' : ''; ?>"<?= $activeMenu === $item['id'] ? ' aria-current="page"' : '' ?>>
                            <?php if ($item['icon'] === 'chart'): ?>
                                <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect width="7" height="9" x="3" y="3" rx="1"></rect><rect width="7" height="5" x="14" y="3" rx="1"></rect><rect width="7" height="9" x="14" y="12" rx="1"></rect><rect width="7" height="5" x="3" y="16" rx="1"></rect></svg>
                            <?php elseif ($item['icon'] === 'users'): ?>
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="9" cy="8" r="3"/><path d="M3 21v-2a6 6 0 0 1 12 0v2M16 5a3 3 0 0 1 0 6M21 21v-2a6 6 0 0 0-4-5.65"/></svg>
                            <?php elseif ($item['icon'] === 'credit-card'): ?>
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="1" y="4" width="22" height="16" rx="2" ry="2"/><line x1="1" y1="10" x2="23" y2="10"/></svg>
                            <?php elseif ($item['icon'] === 'receipt'): ?>
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 3h14v18l-3-2-4 2-4-2-3 2zM9 8h6M9 12h6"/></svg>
                            <?php elseif ($item['icon'] === 'revenue'): ?>
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 4v16h16M9 15v-3M14 15V6M19 15V9"/></svg>
                            <?php elseif ($item['icon'] === 'gift'): ?>
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="20 12 20 2 4 2 4 12"/><rect x="2" y="7" width="20" height="15" rx="2" ry="2"/><path d="M12 7v10M7 12h10"/></svg>
                            <?php elseif ($item['icon'] === 'smartphone'): ?>
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="5" y="2" width="14" height="20" rx="2" ry="2"/><line x1="12" y1="18" x2="12.01" y2="18"/></svg>
                            <?php elseif ($item['icon'] === 'ban'): ?>
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="4.93" y1="4.93" x2="19.07" y2="19.07"/></svg>
                            <?php elseif ($item['icon'] === 'settings'): ?>
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="3"/><path d="M12 1v6m0 6v6M4.22 4.22l4.24 4.24m5.08 5.08l4.24 4.24M1 12h6m6 0h6M4.22 19.78l4.24-4.24m5.08-5.08l4.24-4.24"/></svg>
                            <?php elseif ($item['icon'] === 'download'): ?>
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                            <?php elseif ($item['icon'] === 'package'): ?>
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="16.5" y1="9.4" x2="7.5" y2="4.21"/><path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/><polyline points="3.27 6.96 12 12.01 20.73 6.96"/><line x1="12" y1="22.08" x2="12" y2="12"/></svg>
                            <?php elseif ($item['icon'] === 'book'): ?>
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/></svg>
                            <?php elseif ($item['icon'] === 'link'): ?>
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/></svg>
                            <?php elseif ($item['icon'] === 'eye'): ?>
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                            <?php elseif ($item['icon'] === 'sliders'): ?>
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="4" y1="21" x2="4" y2="14"/><line x1="4" y1="10" x2="4" y2="3"/><line x1="12" y1="21" x2="12" y2="12"/><line x1="12" y1="8" x2="12" y2="3"/><line x1="20" y1="21" x2="20" y2="16"/><line x1="20" y1="12" x2="20" y2="3"/><line x1="1" y1="14" x2="7" y2="14"/><line x1="9" y1="8" x2="15" y2="8"/><line x1="17" y1="16" x2="23" y2="16"/></svg>
                            <?php elseif ($item['icon'] === 'mail'): ?>
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round" aria-hidden="true"><rect x="2" y="4.5" width="20" height="15" rx="2.5"/><path d="m3 6 9 7 9-7"/></svg>
                            <?php elseif ($item['icon'] === 'refresh'): ?>
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 4v6h-6M3 20v-6h6M21 10a9.2 9.2 0 0 0-16.7-3M3 14a9.2 9.2 0 0 0 16.7 3"/></svg>
                            <?php elseif ($item['icon'] === 'lock'): ?>
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                            <?php endif; ?>
                            <span><?php echo $item['title']; ?></span>
                            <?php if ($item['id'] === 'updates'): ?>
                                <i data-update-dot role="img" aria-label="有新版本"<?= xgpAdminUpdateBadge() ? '' : ' hidden' ?>></i>
                            <?php endif; ?>
                        </a>
                    <?php endif; ?>
                <?php endforeach; ?>
                <?php if ($section !== null): ?></details><?php endif; ?>
            </nav>
            <div class="sidebar-footer">
                <a href="logout.php" class="logout-btn">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9"/></svg>
                    <span>退出登录</span>
                </a>
            </div>
        </aside>
        <div class="sidebar-overlay" hidden></div>
        <main class="admin-main">
            <header class="admin-header">
                <div class="header-title">
                    <button type="button" class="mobile-toggle" aria-label="打开后台菜单" aria-controls="sidebar" aria-expanded="false">☰</button>
                    <h2><?php echo $title; ?></h2>
                </div>
            </header>
            <div class="admin-content">
                <?php if ($paymentChannel): ?>
                <nav class="payment-tabs" aria-label="支付渠道">
                    <a href="payments.php?tab=settings"<?= $paymentChannel === 'alipay' ? ' aria-current="page"' : '' ?>>支付宝</a>
                    <a href="opcpay.php"<?= $paymentChannel === 'opcpay' ? ' aria-current="page"' : '' ?>>一人付</a>
                </nav>
                <?php endif; ?>
    <?php
}

// 在页面底部添加脚本引入的函数
function renderFooter() {
    $copyright = xgpAdminBrand()['copyright'];
    ?>
            </div>
        </main>
    </div>
    <script src="assets/js/admin.js"></script>
    <script src="assets/js/apps.js"></script>
    <script src="assets/js/card_keys.js?v=5"></script>
    <script src="assets/js/devices.js"></script>
    <script src="assets/js/blacklist.js"></script>
    <?php if (xgpAdminUpdateDue() && is_file(__DIR__.'/assets/js/update-badge.js')): ?>
    <script defer src="assets/js/update-badge.js?v=1"></script>
    <?php endif; ?>
    <?php if ($copyright !== ''): ?>
    <footer class="admin-footer">
        <p class="footer-copyright"><?= htmlspecialchars($copyright, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></p>
    </footer>
    <style>
    .admin-footer {
        background: var(--white);
        border-top: 1px solid var(--gray-200);
        padding: 20px 32px;
        margin-top: 40px;
        text-align: center;
        font-size: 12px;
        color: var(--gray-600);
        font-weight: 500;
        overflow-wrap: anywhere;
    }

    .footer-copyright { margin: 0; }

    @media screen and (max-width: 768px) {
        .admin-footer { padding: 16px 20px; }
    }
    </style>
    <?php endif; ?>
</body>
</html>
    <?php
}
