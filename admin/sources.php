<?php
// Modified from XooUooX/iOS_AppStore (Ning.Si): field hints and separate monitoring settings.
// Upstream attribution and license notices are retained; see the distribution LICENSE.
/**
 * 后台管理 - 软件源配置管理
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/class.database.php';
require_once __DIR__ . '/../includes/xgp-origin.php';
require_once __DIR__ . '/../includes/xgp-brand.php';
require_once __DIR__ . '/common.php';

/**
 * 验证文件类型（检查文件头魔数）
 */
function validateFileType($filePath) {
    // 优先使用 mime_content_type（支持更广泛）
    if (function_exists('mime_content_type')) {
        $mimeType = mime_content_type($filePath);
    } elseif (function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mimeType = finfo_file($finfo, $filePath);
        finfo_close($finfo);
    } else {
        // 后备方案：使用 getimagesize 或检查文件扩展名
        $imageInfo = @getimagesize($filePath);
        if ($imageInfo) {
            $mimeType = $imageInfo['mime'];
        } else {
            return false;
        }
    }
    
    $allowedTypes = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
    return in_array($mimeType, $allowedTypes);
}

/**
 * 生成安全的文件名
 */
function generateSecureFilename($originalName) {
    $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    $allowedExts = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
    
    if (!in_array($ext, $allowedExts)) {
        return false;
    }
    
    // 使用随机字符串而非时间戳，防止猜测
    $random = bin2hex(random_bytes(16));
    return $random . '.' . $ext;
}

/**
 * 上传图标文件
 * @param array $file $_FILES数组中的文件信息
 * @return array ['success' => bool, 'url' => string, 'error' => string]
 */
function uploadIcon($file) {
    $result = ['success' => false, 'url' => '', 'error' => ''];
    
    // 验证文件类型（通过文件头魔数，防止伪造）
    if (!validateFileType($file['tmp_name'])) {
        $result['error'] = '只允许上传 JPG、PNG、GIF、WEBP 格式的图片';
        return $result;
    }
    
    // 获取并验证文件扩展名
    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    $allowedExts = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
    if (!in_array($ext, $allowedExts)) {
        $result['error'] = '文件扩展名不合法';
        return $result;
    }
    
    // 检查文件大小 (最大 5MB)
    if ($file['size'] > 5 * 1024 * 1024) {
        $result['error'] = '文件大小不能超过 5MB';
        return $result;
    }
    
    // 创建上传目录 /update/年/月/
    $year = date('Y');
    $month = date('n');
    $uploadDir = __DIR__ . '/../update/' . $year . '/' . $month;
    
    if (!is_dir($uploadDir)) {
        if (!mkdir($uploadDir, 0755, true)) {
            $result['error'] = '创建上传目录失败';
            return $result;
        }
    }
    
    // 生成安全的随机文件名
    $filename = generateSecureFilename($file['name']);
    if (!$filename) {
        $result['error'] = '文件名生成失败';
        return $result;
    }
    
    $filepath = $uploadDir . '/' . $filename;
    
    // 移动上传文件
    if (move_uploaded_file($file['tmp_name'], $filepath)) {
        // 设置文件权限，防止执行
        chmod($filepath, 0644);
        
        // 构建完整URL路径
        $protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' || $_SERVER['SERVER_PORT'] == 443) ? "https://" : "http://";
        $fullUrl = $protocol . $_SERVER['HTTP_HOST'] . '/update/' . $year . '/' . $month . '/' . $filename;
        $result['success'] = true;
        $result['url'] = $fullUrl;
    } else {
        $result['error'] = '文件保存失败';
    }
    
    return $result;
}

checkAdminLogin();
header('Cache-Control: private, no-store');

$db = Database::getInstance();
$message = '';

// payURL stores only the external shop. Use the same effective destination
// as the storefront without writing a generated URL back to that setting.
function sourcePurchaseField(array $settings): array {
    $route = $settings['xgp_pay_route'] ?? 'external';
    if ($route === 'private') {
        return ['mode'=>'private', 'label'=>'仅管理员实测', 'value'=>'',
            'placeholder'=>'已暂停公开购买', 'tip'=>'买家暂时看不到购买入口，原发卡地址已保留。'];
    }
    if ($route === 'alipay') {
        $url = xgpPurchaseUrl('', $route);
        return ['mode'=>'onsite', 'label'=>'站内支付', 'value'=>$url,
            'placeholder'=>'请检查本站网址', 'tip'=>$url !== ''
                ? '已自动使用本站购买页。切回外部发卡后可继续编辑原地址。'
                : '暂时无法生成本站购买地址，请检查站点网址。'];
    }
    return ['mode'=>'external', 'label'=>'外部发卡', 'value'=>(string)($settings['payURL'] ?? ''),
        'placeholder'=>'https://example.com/shop/', 'tip'=>'填写外部发卡平台的购买链接，留空则隐藏购买入口。'];
}

// Recheck just this field when returning from payment settings in another tab.
if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['purchase_state'] ?? '') === '1') {
    $rows = $db->fetchAll("SELECT name, value FROM " . $db->getTable('config') . " WHERE name IN ('xgp_pay_route','payURL')");
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(sourcePurchaseField(array_column($rows, 'value', 'name')), JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

// 软件源配置项定义
$configFields = [
    'name' => ['title' => '站点名称', 'type' => 'string', 'group' => 'basic', 'tip' => '填写向客户端展示的软件源名称'],
    'version' => ['title' => '版本号', 'type' => 'string', 'group' => 'basic', 'tip' => '如：1.0.1'],
    'timezone' => ['title' => '时区', 'type' => 'string', 'group' => 'basic', 'tip' => '如：Asia/Shanghai'],
    'forbiddenip' => ['title' => '禁止IP', 'type' => 'text', 'group' => 'basic', 'tip' => '一行一条记录'],
    'sourceURL' => ['title' => '软件来源', 'type' => 'string', 'group' => 'basic', 'tip' => '软件来源地址'],
    'sourceicon' => ['title' => '源图标', 'type' => 'string', 'group' => 'basic', 'tip' => '源图标URL'],
    'payURL' => ['title' => '解锁发卡地址', 'type' => 'string', 'group' => 'basic', 'tip' => '发卡地址'],
    'unlockURL' => ['title' => '解锁接口地址', 'type' => 'string', 'group' => 'basic', 'tip' => '如用本后台卡密验证请填写源地址'],
    'identifier' => ['title' => '源标识符', 'type' => 'string', 'group' => 'basic', 'tip' => '源标识符'],
    'message' => ['title' => '软件源公告板', 'type' => 'text', 'group' => 'basic', 'tip' => '支持模板变量：[刷新时间]、[到期时间]、[软件个数]、[更新数量]、[拉黑数量]、[设备ID]、[IP地址]'],
    'opencry' => ['title' => '软件源加密', 'type' => 'switch', 'group' => 'basic', 'tip' => '开启加密'],
    'api_key' => ['title' => 'API密钥', 'type' => 'string', 'group' => 'basic', 'tip' => '用于API接口认证，留空则不验证（不推荐）'],
];

// 模式和地址必须一起保存。旧版页面没有模式字段，不应覆盖新页面的设置。
$feedFields = ['sourceURL', 'unlockURL'];
foreach ($feedFields as $key) {
    $configFields[$key . '_mode'] = [
        'title' => $configFields[$key]['title'] . '模式', 'type' => 'string', 'group' => 'basic', 'tip' => '自动或自定义'
    ];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_config'])) {
    $changes = $_POST;
    if (!is_string($changes['csrf_token'] ?? null) || !validateCsrfToken($changes['csrf_token'])) {
        $message = showMessage('页面已过期，请刷新后重新保存。', 'warning');
    }
    foreach ($feedFields as $key) {
        $modeKey = $key . '_mode';
        if (!isset($changes[$modeKey])) {
            unset($changes[$key]);
            continue;
        }
        if ($changes[$modeKey] === 'auto') {
            $changes[$key] = ''; // 不把本次请求的协议写死
        } elseif ($changes[$modeKey] !== 'custom' || !is_string($changes[$key] ?? null) || trim($changes[$key]) === '') {
            $message = showMessage('请填写' . $configFields[$key]['title'] . '，或选择跟随本站协议。配置未保存。', 'warning');
            break;
        }
    }
    if ($message === '') {
        if (isset($_FILES['sourceicon_file']) && $_FILES['sourceicon_file']['error'] === UPLOAD_ERR_OK) {
            $uploadResult = uploadIcon($_FILES['sourceicon_file']);
            if ($uploadResult['success']) $changes['sourceicon'] = $uploadResult['url'];
        }
        $db->beginTransaction();
        try {
            if (array_key_exists('payURL', $changes)) {
                // A form left open before a channel change must not replace the saved shop.
                $lock = $db->getPdo()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
                $route = $db->fetch("SELECT value FROM " . $db->getTable('config') . " WHERE name=?" . $lock, ['xgp_pay_route']);
                if (!in_array($route['value'] ?? '', ['', 'external'], true) || !is_string($changes['payURL'])) {
                    unset($changes['payURL']);
                } else {
                    $changes['payURL'] = trim($changes['payURL']);
                }
            }
            foreach ($configFields as $name => $field) {
                if (!isset($changes[$name])) continue;
                $value = $changes[$name];
                $db->query("INSERT INTO " . $db->getTable('config') . " (name, `group`, title, tip, type, value, content, rule, extend, createtime, updatetime) VALUES (?, ?, ?, ?, ?, ?, '', '', '', ?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value), updatetime = VALUES(updatetime)", [
                    $name, $field['group'], $field['title'], $field['tip'], $field['type'], $value, time(), time()
                ]);
            }
            $db->commit();
        } catch (Throwable $e) {
            $db->rollback();
            $message = showMessage('软件源配置保存失败，请稍后重试。', 'danger');
        }
        if ($message === '') {
            $message = showMessage('软件源配置保存成功');
            logOperation('更新软件源配置', '更新系统配置');
        }
    }
}

// 获取当前配置
$currentConfig = array_fill_keys(array_keys($configFields), '');
$configRows = $db->fetchAll("SELECT name, value FROM " . $db->getTable('config') . " WHERE `group` = 'basic'");
foreach ($configRows as $row) {
    $currentConfig[$row['name']] = (string)($row['value'] ?? '');
}
$purchase = sourcePurchaseField($currentConfig);

function renderFeedAddress(string $key, string $label, array $settings): void {
    $auto = xgpFeedAuto($settings, $key);
    $value = xgpFeedEndpoint($settings, $key);
    $default = xgpFeedEndpoint([], $key);
    ?>
    <div class="form-group feed-address">
        <div class="feed-heading">
            <label for="<?= $key ?>"><?= htmlspecialchars($label) ?></label>
            <select name="<?= $key ?>_mode" aria-label="<?= htmlspecialchars($label) ?>模式">
                <option value="auto" <?= $auto ? 'selected' : '' ?>>跟随本站协议</option>
                <option value="custom" <?= !$auto ? 'selected' : '' ?>>自定义地址</option>
            </select>
        </div>
        <input type="text" id="<?= $key ?>" name="<?= $key ?>" class="form-control"
               value="<?= htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>"
               data-default="<?= htmlspecialchars($default, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
        <div class="form-tip">跟随本站时自动使用 HTTP 或 HTTPS。自定义地址按填写内容使用。</div>
    </div>
    <?php
}

renderHeader('软件源配置', 'sources');
?>

<?php echo $message; ?>

<div class="panel">
    <div class="panel-header">
        <h2>软件源基础配置</h2>
    </div>
    <div class="panel-body">
        <form method="POST" enctype="multipart/form-data">
            <?= csrfField() ?>
            <input type="hidden" name="save_config" value="1">
            
            <div class="config-section">
                <h4 style="color: var(--primary); margin-bottom: 20px; padding-bottom: 10px; border-bottom: 2px solid var(--gray-200);">站点信息</h4>
                <div class="form-row">
                    <div class="form-group">
                        <label>站点名称</label>
                        <input type="text" name="name" class="form-control" value="<?php echo htmlspecialchars($currentConfig['name']); ?>">
                        <div class="form-tip">显示在软件源顶部的名称</div>
                    </div>
                    <div class="form-group">
                        <label>版本号</label>
                        <input type="text" name="version" class="form-control" value="<?php echo htmlspecialchars($currentConfig['version']); ?>">
                    </div>
                    <div class="form-group">
                        <label>时区</label>
                        <input type="text" name="timezone" class="form-control" value="<?php echo htmlspecialchars($currentConfig['timezone']); ?>">
                    </div>
                </div>
            </div>

            <div class="config-section">
                <h4 style="color: var(--primary); margin-bottom: 20px; padding-bottom: 10px; border-bottom: 2px solid var(--gray-200);">软件源地址</h4>
                <div class="form-row">
                    <?php renderFeedAddress('sourceURL', '软件来源', $currentConfig); ?>
                    <div class="form-group icon-upload-group">
                        <label>源图标</label>
                        <div class="icon-upload-wrapper">
                            <div class="icon-preview-container">
                                <div class="icon-preview">
                                    <?php if (!empty($currentConfig['sourceicon'])): ?>
                                    <img src="<?php echo htmlspecialchars($currentConfig['sourceicon']); ?>" alt="源图标">
                                    <?php else: ?>
                                    <span class="icon-placeholder">📷</span>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <div class="icon-inputs">
                                <div class="icon-input-row">
                                    <input type="url" name="sourceicon" class="form-control image-url-input" value="<?php echo htmlspecialchars($currentConfig['sourceicon']); ?>" placeholder="输入URL或选择文件">
                                    <label class="btn btn-secondary file-select-btn">
                                        <input type="file" name="sourceicon_file" class="icon-file-input" accept="image/jpeg,image/png,image/gif,image/webp">
                                        📁 上传
                                    </label>
                                </div>
                                <div class="form-tip icon-tip">支持 JPG、PNG、GIF、WEBP，最大 5MB</div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="form-row">
                    <div class="form-group shop-address">
                        <div class="feed-heading">
                            <label for="payURL">解锁发卡地址</label>
                            <a class="shop-mode" href="payments.php" title="前往支付管理" id="shop-mode"><?= htmlspecialchars($purchase['label']) ?></a>
                        </div>
                        <input id="payURL" type="text" inputmode="url" autocomplete="off" class="form-control"
                               <?= $purchase['mode'] === 'external' ? 'name="payURL"' : 'readonly' ?>
                               data-mode="<?= $purchase['mode'] ?>" aria-describedby="shop-tip"
                               placeholder="<?= htmlspecialchars($purchase['placeholder']) ?>"
                               value="<?= htmlspecialchars($purchase['value'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
                        <div class="form-tip"><span id="shop-tip" aria-live="polite"><?= htmlspecialchars($purchase['tip']) ?></span> <a href="payments.php">支付管理 →</a></div>
                    </div>
                    <?php renderFeedAddress('unlockURL', '解锁接口地址', $currentConfig); ?>
                </div>
            </div>

            <div class="config-section">
                <h4 style="color: var(--primary); margin-bottom: 20px; padding-bottom: 10px; border-bottom: 2px solid var(--gray-200);">其他配置</h4>
                <div class="form-row">
                    <div class="form-group">
                        <label>源标识符</label>
                        <input type="text" name="identifier" class="form-control" value="<?php echo htmlspecialchars($currentConfig['identifier']); ?>">
                        <div class="form-tip">用于识别软件源的唯一标识</div>
                    </div>
                    <div class="form-group">
                        <label>API密钥</label>
                        <input type="text" name="api_key" class="form-control" value="<?php echo htmlspecialchars($currentConfig['api_key']); ?>" placeholder="留空则不验证（不推荐）">
                        <div class="form-tip">用于API接口认证，建议使用强密钥。可使用以下命令生成：php -r "echo bin2hex(random_bytes(32));"</div>
                    </div>
                </div>
                <div class="form-group">
                    <label>禁止IP</label>
                    <textarea name="forbiddenip" class="form-control" rows="3"><?php echo htmlspecialchars($currentConfig['forbiddenip']); ?></textarea>
                    <div class="form-tip">一行一条IP记录</div>
                </div>
            </div>

            <div class="config-section">
                <h4 style="color: var(--primary); margin-bottom: 20px; padding-bottom: 10px; border-bottom: 2px solid var(--gray-200);">公告与开关</h4>
                <div class="form-group">
                    <label>软件源公告板</label>
                    <textarea name="message" class="form-control" rows="8"><?php echo htmlspecialchars($currentConfig['message']); ?></textarea>
                    <div class="form-tip">支持模板变量：[刷新时间]、[到期时间]、[软件个数]、[更新数量]、[拉黑数量]、[设备ID]、[IP地址]</div>
                </div>
                
                <div class="form-row" style="margin-top: 20px;">
                    <div class="form-group">
                        <label>软件源加密</label>
                        <input type="hidden" name="opencry" value="">
                        <label class="switch">
                            <input type="checkbox" name="opencry" value="1" <?php echo $currentConfig['opencry'] == '1' ? 'checked' : ''; ?>>
                            <span class="slider"></span>
                        </label>
                    </div>
                    <div class="form-group">
                        <a class="btn btn-secondary" href="monitor.php">设置监控与自动拉黑</a>
                        <div class="form-tip">两个开关分别设置，默认只监控、不拉黑。</div>
                    </div>
                </div>
            </div>

            <button type="submit" class="btn btn-primary">保存配置</button>
        </form>
    </div>
</div>

<style>
.feed-heading { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 6px; margin-bottom: 8px; }
.feed-heading label { margin: 0; }
.feed-heading select { font: inherit; font-size: 13px; color: inherit; background: transparent; border: 1px solid var(--gray-300); border-radius: 6px; padding: 3px 6px; }
.feed-address input[readonly], .shop-address input[readonly] { background: var(--gray-50); }
.shop-mode { padding: 3px 9px; font-size: 12px; line-height: 18px; border-radius: 6px; background: #edf4ff; color: #205bc1; text-decoration: none; }
/* 软件源设置页响应式优化 */
.form-row {
    display: flex;
    gap: 20px;
    flex-wrap: wrap;
}
.form-row .form-group {
    flex: 1;
    min-width: 150px;
}
.form-row .icon-upload-group {
    flex: 1;
    min-width: 300px;
}
/* 图标上传区域在一行 */
.icon-upload-group .icon-upload-wrapper {
    display: flex;
    gap: 12px;
    align-items: flex-start;
}
.icon-upload-group .icon-preview-container {
    flex-shrink: 0;
    width: 80px;
    height: 80px;
}
.icon-upload-group .icon-inputs {
    flex: 0 1 auto;
    display: flex;
    flex-direction: column;
    gap: 8px;
    min-width: 0;
}
.icon-input-row {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    align-items: center;
}
.icon-input-row .form-control {
    flex: 1;
    min-width: 200px;
}
.icon-input-row .file-select-btn {
    margin-top: 0;
    flex-shrink: 0;
    white-space: nowrap;
}

@media (max-width: 768px) {
    /* 手机端垂直堆叠 */
    .form-row {
        flex-direction: column;
        gap: 15px;
    }
    .form-row .form-group {
        min-width: 100%;
    }
    /* 图标上传区域手机端垂直布局 */
    .icon-upload-group .icon-upload-wrapper {
        flex-direction: column;
        gap: 15px;
    }
    .icon-upload-group .icon-preview-container {
        align-self: center;
    }
    .icon-upload-group .icon-inputs {
        width: 100%;
    }
    .icon-input-row .form-control {
        min-width: 100%;
    }
}

/* 图标预览 */
.icon-preview {
    width: 100%;
    height: 100%;
    border: 2px dashed var(--gray-300);
    border-radius: 12px;
    display: flex;
    align-items: center;
    justify-content: center;
    overflow: hidden;
    background: var(--gray-50);
}
.icon-preview img {
    max-width: 100%;
    max-height: 100%;
    object-fit: contain;
}
.icon-placeholder {
    font-size: 32px;
    color: var(--gray-400);
}
/* 图标上传按钮 */
.icon-file-input {
    display: none;
}
.file-select-btn {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    cursor: pointer;
    margin-top: 8px;
}
.icon-tip {
    margin-top: 8px;
}
</style>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const shop = document.getElementById('payURL');
    let request = 0;
    async function refreshShop() {
        if (document.hidden) return;
        const sequence = ++request;
        try {
            const response = await fetch('sources.php?purchase_state=1', {cache:'no-store', redirect:'error'});
            if (!response.ok) return;
            const field = await response.json();
            if (sequence !== request || !['external','onsite','private'].includes(field.mode)) return;
            // Preserve an unsaved external address when switching browser tabs.
            if (shop.dataset.mode === 'external' && field.mode === 'external' && shop.value !== shop.defaultValue) return;
            shop.dataset.mode = field.mode;
            shop.readOnly = field.mode !== 'external';
            if (shop.readOnly) shop.removeAttribute('name');
            else shop.name = 'payURL';
            shop.value = shop.defaultValue = field.value;
            shop.placeholder = field.placeholder;
            document.getElementById('shop-mode').textContent = field.label;
            document.getElementById('shop-tip').textContent = field.tip;
        } catch (_) { /* The server always checks the active mode again on save. */ }
    }
    document.addEventListener('visibilitychange', refreshShop);
    window.addEventListener('pageshow', event => { if (event.persisted) refreshShop(); });

    document.querySelectorAll('.feed-address').forEach(function(group) {
        const mode = group.querySelector('select');
        const input = group.querySelector('input');
        let custom = input.value;
        function refresh() {
            input.readOnly = mode.value === 'auto';
            input.required = !input.readOnly;
            input.value = input.readOnly ? input.dataset.default : custom;
        }
        mode.addEventListener('change', function() {
            if (!input.readOnly) custom = input.value;
            refresh();
        });
        refresh();
    });

    // 源图标文件选择预览
    var sourceIconFile = document.querySelector('input[name="sourceicon_file"]');
    var sourceIconInput = document.querySelector('input[name="sourceicon"]');
    var sourceIconPreview = document.querySelector('.icon-upload-group .icon-preview');
    
    if (sourceIconFile && sourceIconPreview) {
        sourceIconFile.addEventListener('change', function(e) {
            var file = e.target.files[0];
            if (file) {
                // 验证文件类型
                var allowedTypes = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
                if (!allowedTypes.includes(file.type)) {
                    alert('只允许上传 JPG、PNG、GIF、WEBP 格式的图片');
                    e.target.value = '';
                    return;
                }
                // 验证文件大小 (5MB)
                if (file.size > 5 * 1024 * 1024) {
                    alert('文件大小不能超过 5MB');
                    e.target.value = '';
                    return;
                }
                // 显示预览
                var reader = new FileReader();
                reader.onload = function(e) {
                    sourceIconPreview.innerHTML = '<img src="' + e.target.result + '" alt="预览">';
                };
                reader.readAsDataURL(file);
            }
        });
        
        // 监听URL输入变化，更新预览
        if (sourceIconInput) {
            sourceIconInput.addEventListener('input', function() {
                var url = this.value.trim();
                if (url) {
                    sourceIconPreview.innerHTML = '<img src="' + url + '" alt="预览">';
                } else {
                    sourceIconPreview.innerHTML = '<span class="icon-placeholder">📷</span>';
                }
            });
        }
    }
});
</script>

<?php renderFooter(); ?>
