<?php
// Modified from XooUooX/iOS_AppStore (Ning.Si): field hints and optional UDID profile branding.
// Upstream attribution and license notices are retained; see the distribution LICENSE.
/**
 * 后台管理 - 网站设置
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/class.database.php';
require_once __DIR__ . '/../includes/xgp-origin.php';
require_once __DIR__ . '/common.php';

checkAdminLogin();

$db = Database::getInstance();
$udidAvailable = xgpUdidAvailable();
$udidRequirement = '请启用 HTTPS，再通过本站正式域名的 HTTPS 地址访问后台。当前仅支持手动填写 UDID。';

// 保存设置
if (isset($_POST['action']) && $_POST['action'] === 'save') {
    if (!$udidAvailable && isset($_POST['udid_enabled']) && $_POST['udid_enabled'] !== '0') {
        redirectAfterPost('site_settings.php', $udidRequirement, 'warning');
    }
    $settings = [
        'site_title' => $_POST['site_title'] ?? '',
        'site_keywords' => $_POST['site_keywords'] ?? '',
        'site_description' => $_POST['site_description'] ?? '',
        'frontend_title' => $_POST['frontend_title'] ?? '',
        'icp_number' => $_POST['icp_number'] ?? '',
        'copyright' => $_POST['copyright'] ?? '',
        'show_shortcut_after_activate' => $_POST['show_shortcut_after_activate'] ?? '0'
    ];
    // HTTP、非本站地址和旧表单保存其他设置时，不覆盖原有 UDID 偏好。
    if ($udidAvailable && isset($_POST['udid_enabled'])) {
        $settings['udid_enabled'] = $_POST['udid_enabled'] === '1' ? '1' : '0';
    }
    if ($udidAvailable && isset($_POST['udid_organization'])) {
        $organization = $_POST['udid_organization'];
        if (!is_string($organization) || !preg_match('/\A[^\p{C}\p{Zl}\p{Zp}]{0,80}\z/u', $organization)) {
            redirectAfterPost('site_settings.php', '描述文件组织名称须为单行，最多 80 个字符。', 'warning');
        }
        $settings['udid_organization'] = preg_replace('/\A\p{Zs}+|\p{Zs}+\z/u', '', $organization);
    }
    
    $debugMessage = '';
    
    foreach ($settings as $name => $value) {
        try {
            $db->query("INSERT INTO " . $db->getTable('config') . " (name, `group`, title, tip, type, value, content, rule, extend, createtime, updatetime) VALUES (?, 'system', ?, '', 'string', ?, '', '', '', UNIX_TIMESTAMP(), UNIX_TIMESTAMP()) ON DUPLICATE KEY UPDATE value = VALUES(value), updatetime = VALUES(updatetime)", [
                $name,
                $name,
                $value
            ]);
        } catch (Exception $e) {
            $debugMessage .= "{$name} 错误: " . $e->getMessage() . "<br>";
        }
    }
    
    logOperation('修改网站设置', '更新网站配置');
    
    if (empty($debugMessage)) {
        redirectAfterPost('site_settings.php', '网站设置已保存', 'success');
    } else {
        redirectAfterPost('site_settings.php', '部分设置保存异常: ' . $debugMessage, 'warning');
    }
}

// 获取设置
$settings = [];
$noticePost = ($_POST['action'] ?? '') === 'save_announcement';
$noticeTab = $noticePost || ($_GET['tab'] ?? '') === 'announcement';
$settingNames = ['site_title', 'site_keywords', 'site_description', 'frontend_title', 'icp_number', 'copyright', 'show_shortcut_after_activate', 'udid_enabled', 'udid_organization'];
if ($noticeTab) {
    $noticeKeys = ['announcement', 'announcement_enabled', 'announcement_mode', 'announcement_visual'];
    array_push($settingNames, 'name', ...$noticeKeys);
}
$placeholders = implode(',', array_fill(0, count($settingNames), '?'));
$rows = $db->fetchAll("SELECT name, value FROM " . $db->getTable('config') . " WHERE name IN ($placeholders)", $settingNames);
foreach ($rows as $row) {
    $settings[$row['name']] = $row['value'];
}

if ($noticeTab) {
    require_once __DIR__ . '/../includes/xgp-announcement.php';
    require_once __DIR__ . '/../includes/xgp-brand.php';
    $noticeSite = xgpBrandSetting($settings, ['frontend_title', 'site_title', 'name'], '软件源');
    // Refuse a stale tab instead of overwriting the other editor's saved draft.
    $noticeFingerprint = static function (array $values) use ($noticeKeys): string {
        $state = [];
        foreach ($noticeKeys as $key) $state[] = $values[$key] ?? null;
        return hash('sha256', serialize($state));
    };
    $noticeRevision = $noticeFingerprint($settings);
    $noticeMode = xgpNoticeMode($settings);
    $noticeOn = ($settings['announcement_enabled'] ?? '0') === '1';
    $noticeHtml = $settings['announcement'] ?? '';
    $visual = xgpNoticeLoad($settings);
    $noticeErrors = [];
    $noticeUrl = 'site_settings.php?tab=announcement';
    if ($noticePost) {
        if (!is_string($_POST['csrf_token'] ?? null) || !validateCsrfToken($_POST['csrf_token'])) {
            redirectAfterPost($noticeUrl, '页面已过期，公告未保存。请刷新后重试。', 'warning');
        }
        if (($_POST['notice_complete'] ?? '') !== '1' || !is_array($_POST['visual'] ?? null)
            || !is_string($_POST['announcement'] ?? null) || !is_string($_POST['notice_revision'] ?? null)
            || !in_array($_POST['announcement_enabled'] ?? null, ['0', '1'], true)
            || !in_array($_POST['announcement_mode'] ?? null, ['visual', 'html'], true)) {
            redirectAfterPost($noticeUrl, '表单不完整，原公告未变更。', 'warning');
        }
        $noticeRevision = $_POST['notice_revision'];
        $noticeMode = $_POST['announcement_mode'];
        $noticeOn = $_POST['announcement_enabled'] === '1';
        // An editor tab opened before an upgrade may not have the new fields.
        $visual = xgpNoticeNormalize($_POST['visual'] + $visual);
        // Preserve the exact saved HTML when the browser only normalized newlines.
        if (str_replace(["\r\n", "\r"], "\n", $_POST['announcement']) !== str_replace(["\r\n", "\r"], "\n", $noticeHtml)) {
            $noticeHtml = $_POST['announcement'];
        }
        if ($noticeOn && $noticeMode === 'visual') {
            $noticeErrors = xgpNoticeErrors($visual);
        } elseif ($noticeOn && trim($noticeHtml) === '') {
            $noticeErrors['announcement'] = '请填写要在首页显示的 HTML。';
        }
        $json = json_encode($visual, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json) || strlen($json) > 65535 || strlen($noticeHtml) > 65535 || !preg_match('//u', $noticeHtml)) {
            $noticeErrors['form'] = '两份公告各限 65,535 字节，请检查内容长度与编码。';
        }
        if (!$noticeErrors) {
            // Both drafts and the active selection must change together.
            $updates = [
                'announcement' => $noticeHtml, 'announcement_visual' => $json,
                'announcement_mode' => $noticeMode, 'announcement_enabled' => $noticeOn ? '1' : '0',
            ];
            $started = false;
            try {
                $started = $db->beginTransaction();
                if (!$started) throw new RuntimeException('transaction');
                $latest = $db->fetchAll("SELECT name, value FROM " . $db->getTable('config') .
                    " WHERE name IN (?, ?, ?, ?) FOR UPDATE", $noticeKeys);
                if (!hash_equals($noticeFingerprint(array_column($latest, 'value', 'name')), $noticeRevision)) {
                    $noticeErrors['form'] = '公告已在其他页面修改，本次未覆盖。请先复制需要保留的内容，再重新打开首页公告。';
                    throw new RuntimeException('stale form');
                }
                foreach ($updates as $key => $value) {
                    $db->query("INSERT INTO " . $db->getTable('config') .
                        " (name, `group`, title, tip, type, value, content, rule, extend, createtime, updatetime)
                           VALUES (?, 'system', ?, '', 'string', ?, '', '', '', UNIX_TIMESTAMP(), UNIX_TIMESTAMP())
                           ON DUPLICATE KEY UPDATE value = VALUES(value), updatetime = VALUES(updatetime)",
                        [$key, $key, $value]);
                }
                if (!$db->commit()) throw new RuntimeException('commit');
            } catch (Throwable $e) {
                if ($started) $db->rollback();
                $noticeErrors['form'] ??= '公告保存失败，请检查数据库后重试。';
            }
            if (!$noticeErrors) {
                logOperation('修改首页公告', $noticeOn ? ($noticeMode === 'visual' ? '可视化公告' : '手写 HTML') : '关闭首页公告');
                redirectAfterPost($noticeUrl, $noticeOn ? '首页公告已保存' : '内容已保存，首页公告已关闭');
            }
        }
    }
}

renderHeader('网站设置', 'site_settings');
?>

<link rel="stylesheet" href="assets/css/notice-editor.css?v=2">
<nav class="xn-nav" aria-label="网站设置">
    <a href="site_settings.php" <?= !$noticeTab ? 'aria-current="page"' : '' ?>>基础设置</a>
    <a href="site_settings.php?tab=announcement" <?= $noticeTab ? 'aria-current="page"' : '' ?>>首页公告</a>
</nav>
<?php echo getPrgMessage(); ?>

<?php
if ($noticeTab) {
    require __DIR__ . '/notice-editor.php';
    renderFooter();
    return;
}
?>
<div class="panel">
    <div class="panel-header">
        <h2>网站设置</h2>
    </div>
    <div class="panel-body">
        <form method="POST">
            <input type="hidden" name="action" value="save">
            
            <div class="form-group">
                <label>网站标题 (Title)</label>
                <input type="text" name="site_title" class="form-control" value="<?php echo htmlspecialchars($settings['site_title'] ?? ''); ?>" placeholder="网站标题，显示在浏览器标签页">
                <small style="color: var(--gray-500);">用于浏览器标签页标题和SEO</small>
            </div>
            
            <div class="form-group">
                <label>网站关键词 (Keywords)</label>
                <input type="text" name="site_keywords" class="form-control" value="<?php echo htmlspecialchars($settings['site_keywords'] ?? ''); ?>" placeholder="关键词1, 关键词2, 关键词3">
                <small style="color: var(--gray-500);">多个关键词用逗号分隔</small>
            </div>
            
            <div class="form-group">
                <label>网站描述 (Description)</label>
                <textarea name="site_description" class="form-control" rows="3" placeholder="网站描述信息"><?php echo htmlspecialchars($settings['site_description'] ?? ''); ?></textarea>
                <small style="color: var(--gray-500);">网站简介，用于搜索引擎展示</small>
            </div>
            
            <div class="form-group">
                <label>前台标题</label>
                <input type="text" name="frontend_title" class="form-control" value="<?php echo htmlspecialchars($settings['frontend_title'] ?? ''); ?>" placeholder="前台页面显示的大标题">
                <small style="color: var(--gray-500);">显示在网站前台页面顶部</small>
            </div>
            
            <div class="form-group">
                <label>备案号 (ICP)</label>
                <input type="text" name="icp_number" class="form-control" value="<?php echo htmlspecialchars($settings['icp_number'] ?? ''); ?>" placeholder="网站备案号（如适用）">
                <small style="color: var(--gray-500);">显示在网站底部</small>
            </div>
            
            <div class="form-group">
                <label>版权信息</label>
                <input type="text" name="copyright" class="form-control" value="<?php echo htmlspecialchars($settings['copyright'] ?? ''); ?>" placeholder="可选：此站点的版权声明">
                <small style="color: var(--gray-500);">显示在网站底部版权位置</small>
            </div>
            
            <div class="form-group" style="margin-top: 30px; padding-top: 20px; border-top: 1px solid var(--gray-200);">
                <label>在首页显示添加软件源的快捷入口</label>
                <label class="switch">
                    <input type="checkbox" name="show_shortcut_after_activate" value="1" <?php echo ($settings['show_shortcut_after_activate'] ?? '0') === '1' ? 'checked' : ''; ?>>
                    <span class="slider"></span>
                </label>
                <small style="color: var(--gray-500); display: block; margin-top: 8px;">开启后，首页显示支持的客户端入口，方便用户添加当前软件源。</small>
            </div>
            
            <div class="form-group" style="margin-top: 30px; padding-top: 20px; border-top: 1px solid var(--gray-200);">
                <label for="udid-enabled">在线获取 UDID</label>
                <?php if ($udidAvailable): ?>
                <input type="hidden" name="udid_enabled" value="0">
                <?php endif; ?>
                <label class="switch">
                    <input id="udid-enabled" type="checkbox" name="udid_enabled" value="1" aria-describedby="udid-help"
                           <?= !$udidAvailable ? 'disabled' : (($settings['udid_enabled'] ?? '1') === '1' ? 'checked' : '') ?>>
                    <span class="slider"></span>
                </label>
                <small id="udid-help" style="color: var(--gray-500); display: block; margin-top: 8px;">
                    <?= $udidAvailable ? '开启后，用户可在 iPhone 或 iPad 的 Safari 下载描述文件，确认安装后自动填写 UDID。关闭后仅支持手动填写。' : $udidRequirement ?>
                </small>
            </div>

            <div class="form-group">
                <label for="udid-organization">描述文件组织名称（选填）</label>
                <input id="udid-organization" type="text" name="udid_organization" class="form-control" maxlength="80"
                       value="<?= htmlspecialchars($settings['udid_organization'] ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>"
                       placeholder="留空使用网站标题" aria-describedby="udid-organization-help" <?= $udidAvailable ? '' : 'disabled' ?>>
                <small id="udid-organization-help" style="color: var(--gray-500);">
                    描述文件名称跟随前台标题，未填写时依次使用网站标题、软件源名称或域名。组织名称留空时使用网站标题，若也为空则使用描述文件名称。
                </small>
            </div>

            <div class="form-group" style="margin-top: 30px;">
                <button type="submit" class="btn btn-primary">保存设置</button>
            </div>
        </form>
    </div>
</div>

<?php renderFooter(); ?>
