<?php
// Modified from XooUooX/iOS_AppStore (Ning.Si): separate monitoring policy and device review.
// Upstream attribution and license notices are retained; see the distribution LICENSE.
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/class.database.php';
require_once __DIR__ . '/common.php';
checkAdminLogin();
require_once __DIR__ . '/../includes/xgp-monitor.php';

$db = Database::getInstance();
$limit = 20;
$identities = xgpMonitorIdentities();
$retentionOptions = [7, 30, 90];
$events = array_combine($identities, $identities);
$events['添加者'] = '客户端上报 · 添加者';
$events['破解者'] = '客户端上报 · 破解者';
$escape = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$field = static fn($form, $key) => is_string($form[$key] ?? null) ? trim($form[$key]) : '';
$positiveId = static fn($id) => is_string($id) && filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false;

// 保留筛选条件，操作成功后重定向，刷新页面不会重复写入。
$identity = $field($_GET, 'identity');
if (!in_array($identity, $identities, true)) $identity = '';
$keyword = $field($_GET, 'keyword');
if (strlen($keyword) > 64) $keyword = '';
$days = (int)$field($_GET, 'days');
if (!in_array($days, [1, 7, 30, 90], true)) $days = 0;
$minCount = min(4294967295, max(1, (int)$field($_GET, 'min_count')));
$sort = $field($_GET, 'sort') === 'count' ? 'count' : 'recent';
$page = max(1, (int)$field($_GET, 'page'));
$filters = compact('identity', 'keyword', 'days', 'sort') + ['min_count' => $minCount];
$baseUrl = 'monitor.php?' . http_build_query($filters);
$returnUrl = $baseUrl . '&page=' . $page;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !validateCsrfToken($field($_POST, 'csrf_token'))) {
    redirectAfterPost($returnUrl, '页面已过期，请刷新后重试。', 'warning');
}

try {
    xgpMonitorEnsure($db);
    $settings = xgpMonitorSettings($db);
    xgpMonitorCleanup($db, $settings['retention']);
} catch (Throwable $e) {
    renderHeader('监控记录', 'monitor');
    echo showMessage('监控数据表未就绪，请检查数据库连接和建表、修改表权限后重试。', 'danger');
    renderFooter();
    exit;
}

$table = $db->getTable('monitor');
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $field($_POST, 'action');
    try {
        if ($action === 'settings') {
            $enabled = $_POST['enabled'] ?? '0';
            $autoBlock = $_POST['auto_block'] ?? '0';
            $retention = $field($_POST, 'retention');
            if (!in_array($enabled, ['0', '1'], true) || !in_array($autoBlock, ['0', '1'], true)
                || !in_array($retention, array_map('strval', $retentionOptions), true)) {
                redirectAfterPost($returnUrl, '请选择有效的监控策略。', 'warning');
            }
            xgpMonitorSave($db, $enabled === '1', $autoBlock === '1', (int)$retention);
            logOperation('更新监控策略', "监控：{$enabled}，自动拉黑：{$autoBlock}，保留天数：{$retention}");
            redirectAfterPost($returnUrl, '监控策略已保存。');
        }
        if ($action === 'add') {
            $udid = $field($_POST, 'udid');
            $event = $field($_POST, 'identity');
            if (!xgpMonitorValidUdid($udid) || !in_array($event, $identities, true)) {
                redirectAfterPost($returnUrl, '请输入有效的设备 UDID 并选择事件。', 'warning');
            }
            xgpMonitorManual($db, $udid, $event);
            logOperation('添加监控记录', "事件：$event");
            redirectAfterPost('monitor.php', '已记录该设备，不会因此自动拉黑。');
        }
        if ($action === 'black') {
            $id = $field($_POST, 'id');
            $record = $positiveId($id) ? $db->fetch("SELECT udid, identity FROM $table WHERE id = ?", [$id]) : null;
            if (!$record || !xgpMonitorValidUdid($record['udid'])) {
                redirectAfterPost($returnUrl, '记录不存在或设备 UDID 无效，未拉黑。', 'warning');
            }
            if (!xgpMonitorBlock($db, $record['udid'], '监控记录手动拉黑：' . $record['identity'])) {
                redirectAfterPost($returnUrl, '设备已在黑名单中，未重复添加。', 'info');
            }
            logOperation('手动拉黑监控设备', "监控记录 ID：$id");
            redirectAfterPost($returnUrl, '已加入设备黑名单，监控记录已保留。');
        }
        if ($action === 'delete' || $action === 'batch_delete') {
            $ids = $action === 'delete' ? [$field($_POST, 'id')] : ($_POST['ids'] ?? []);
            if (!is_array($ids) || !$ids || count($ids) > $limit || count(array_filter($ids, $positiveId)) !== count($ids)) {
                redirectAfterPost($returnUrl, '请在本页选择要删除的记录。', 'warning');
            }
            $ids = array_values(array_unique($ids));
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $deleted = $db->delete('monitor', "id IN ($placeholders)", $ids);
            logOperation('删除监控记录', '记录 ID：' . implode(',', $ids));
            redirectAfterPost($returnUrl, "已删除 $deleted 条监控记录，设备黑名单不变。");
        }
        redirectAfterPost($returnUrl, '未识别的操作。', 'warning');
    } catch (Throwable $e) {
        redirectAfterPost($returnUrl, '操作未完成，请检查数据库后重试。', 'danger');
    }
}

// 旧记录的 last_time 可能为零；次数是累计命中数，不是筛选时段内的增量。
$lastSeen = 'COALESCE(NULLIF(m.last_time, 0), m.add_time)';
$where = 'WHERE 1=1';
$params = [];
if ($identity !== '') {
    $where .= ' AND m.identity = ?';
    $params[] = $identity;
}
if ($keyword !== '') {
    $where .= ' AND INSTR(m.udid, ?) > 0';
    $params[] = $keyword;
}
if ($days) {
    $where .= " AND $lastSeen >= CAST(? AS SIGNED)";
    $params[] = time() - $days * 86400;
}
if ($minCount > 1) {
    $where .= ' AND m.count >= ?';
    $params[] = $minCount;
}
$stats = $db->fetch("SELECT COUNT(*) AS records, COUNT(DISTINCT m.udid) AS devices, SUM(m.count) AS hits
                     FROM $table m $where", $params);
$pages = max(1, (int)ceil($stats['records'] / $limit));
$page = min($pages, $page);
$offset = ($page - 1) * $limit;
$order = ($sort === 'count' ? 'm.count DESC, ' : '') . 'last_seen DESC, m.id DESC';
$blacklist = $db->getTable('blacklist');
$list = $db->fetchAll(
    "SELECT m.id, m.udid, m.identity, m.count, m.add_time, $lastSeen AS last_seen,
        EXISTS (SELECT 1 FROM $blacklist b WHERE b.batch_id IS NULL AND b.type = 1 AND b.value = m.udid
                AND (b.expire_time IS NULL OR b.expire_time > NOW())) AS blocked
     FROM $table m $where ORDER BY $order LIMIT $limit OFFSET $offset",
    $params
);

renderHeader('监控记录', 'monitor');
echo getPrgMessage();
?>

<div class="monitor-page">
    <section class="panel">
        <div class="panel-header">
            <h2>监控策略</h2>
            <a class="btn btn-secondary btn-sm" href="black_list.php">设备黑名单 →</a>
        </div>
        <form method="post" class="panel-body" id="monitor-settings">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="settings">
            <div class="monitor-policy">
                <div>
                    <div class="monitor-row">
                        <label for="monitor-enabled">记录设备异常</label>
                        <label class="switch">
                            <input id="monitor-enabled" type="checkbox" name="enabled" value="1" <?= $settings['enabled'] ? 'checked' : '' ?>>
                            <span class="slider"></span>
                        </label>
                    </div>
                    <p>记录激活失败、未授权访问和客户端上报。同一设备 10 分钟内刷新软件源达 30 次或尝试领卡达 5 次，也会记录。</p>
                </div>
                <div>
                    <div class="monitor-row">
                        <label for="monitor-auto">自动拉黑 1 小时</label>
                        <label class="switch">
                            <input id="monitor-auto" type="checkbox" name="auto_block" value="1" <?= $settings['auto_block'] ? 'checked' : '' ?>>
                            <span class="slider"></span>
                        </label>
                    </div>
                    <p>独立生效，默认关闭。同一设备 10 分钟内激活失败达 10 次、尝试领卡达 20 次或刷新软件源达 120 次时触发。</p>
                </div>
            </div>
            <div class="monitor-row monitor-save">
                <label>记录保留
                    <select name="retention" class="form-control">
                        <?php foreach ($retentionOptions as $option): ?>
                            <option value="<?= $option ?>" <?= $option === (int)$settings['retention'] ? 'selected' : '' ?>><?= $option ?> 天</option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <span>自最后一次命中起计算，过期自动清理，手动添加的记录也适用。</span>
                <button type="submit" class="btn btn-primary">保存策略</button>
            </div>
        </form>
    </section>

    <section class="panel">
        <div class="panel-header">
            <h2>异常记录</h2>
            <a class="btn btn-secondary btn-sm" href="#monitor-add" id="monitor-add-link">＋ 手动添加</a>
        </div>
        <div class="panel-body">
            <form method="get" class="monitor-line">
                <input class="form-control" type="search" name="keyword" aria-label="搜索设备 UDID" placeholder="搜索设备 UDID" maxlength="64" value="<?= $escape($keyword) ?>">
                <select class="form-control" name="identity" aria-label="事件">
                    <option value="">全部事件</option>
                    <?php foreach ($events as $key => $label): ?>
                        <option value="<?= $escape($key) ?>" <?= $key === $identity ? 'selected' : '' ?>><?= $escape($label) ?></option>
                    <?php endforeach; ?>
                </select>
                <select class="form-control" name="days" aria-label="最近命中时间">
                    <option value="0">全部时间</option>
                    <?php foreach ([1, 7, 30, 90] as $day): ?>
                        <option value="<?= $day ?>" <?= $days === $day ? 'selected' : '' ?>><?= $day === 1 ? '近 24 小时' : "近 $day 天" ?>有命中</option>
                    <?php endforeach; ?>
                </select>
                <input class="form-control" type="number" aria-label="最低累计次数" name="min_count" min="1" max="4294967295" placeholder="最低累计次数" value="<?= $minCount > 1 ? $minCount : '' ?>">
                <select class="form-control" name="sort" aria-label="排序">
                    <option value="recent">最近命中优先</option>
                    <option value="count" <?= $sort === 'count' ? 'selected' : '' ?>>累计次数优先</option>
                </select>
                <button type="submit" class="btn btn-primary">筛选</button>
                <a class="btn btn-secondary" href="monitor.php">重置</a>
            </form>
            <div class="monitor-summary">
                <span>匹配 <b><?= (int)$stats['devices'] ?></b> 台设备</span>
                <span><b><?= (int)$stats['records'] ?></b> 条记录</span>
                <span>累计命中 <b><?= (int)$stats['hits'] ?></b> 次</span>
            </div>
            <p class="monitor-note">“添加者”和“破解者”是客户端提供的标签，不代表违规。客户端上报和未授权访问不会单独触发自动拉黑。</p>

            <?php if (!$list): ?>
                <p class="monitor-empty">暂无匹配的监控记录。</p>
            <?php else: ?>
                <form method="post" id="monitor-batch" class="monitor-row" onsubmit="return confirm('只删除勾选的监控记录，不会解除拉黑。确定删除？')">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="batch_delete">
                    <label><input type="checkbox" id="monitor-all"> 全选本页</label>
                    <button type="submit" class="btn btn-sm btn-secondary">删除选中记录</button>
                </form>
                <table class="table">
                    <thead>
                        <tr><th>设备 UDID</th><th>事件</th><th>累计次数</th><th>最近命中 / 首次记录</th><th>操作</th></tr>
                    </thead>
                    <tbody>
                    <?php foreach ($list as $row): ?>
                        <tr>
                            <td>
                                <label class="monitor-device">
                                    <input type="checkbox" name="ids[]" value="<?= (int)$row['id'] ?>" form="monitor-batch">
                                    <code><?= $escape($row['udid']) ?></code>
                                </label>
                            </td>
                            <td><span class="badge badge-info"><?= $escape($events[$row['identity']] ?? $row['identity']) ?></span></td>
                            <td><?= (int)$row['count'] ?> 次</td>
                            <td class="monitor-dates">
                                <span>最近 <?= date('Y-m-d H:i:s', (int)$row['last_seen']) ?></span>
                                <span>首次 <?= date('Y-m-d H:i:s', (int)$row['add_time']) ?></span>
                            </td>
                            <td>
                                <form method="post" class="monitor-row monitor-actions">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="id" value="<?= (int)$row['id'] ?>">
                                    <?php if ($row['blocked']): ?>
                                        <span class="badge badge-danger">已拉黑</span>
                                    <?php elseif (xgpMonitorValidUdid($row['udid'])): ?>
                                        <button class="btn btn-sm btn-secondary" name="action" value="black" onclick="return confirm('确定将此设备永久加入黑名单？可在设备黑名单中解除。')">拉黑</button>
                                    <?php endif; ?>
                                    <button class="btn btn-sm btn-danger" name="action" value="delete" onclick="return confirm('只删除此条监控记录，不会解除拉黑。确定删除？')">删除</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <?= pagination($page, $pages, $baseUrl) ?>
            <?php endif; ?>
        </div>
    </section>

    <details class="panel" id="monitor-add">
        <summary class="panel-header">手动添加监控记录</summary>
        <form method="post" class="panel-body monitor-line">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="add">
            <input class="form-control" type="text" aria-label="设备 UDID" name="udid" maxlength="40" placeholder="请输入设备 UDID" required>
            <select class="form-control" name="identity" aria-label="事件" required>
                <option value="">请选择事件</option>
                <?php foreach ($events as $key => $label): ?>
                    <option value="<?= $escape($key) ?>"><?= $escape($label) ?></option>
                <?php endforeach; ?>
            </select>
            <button class="btn btn-primary" type="submit">仅添加记录</button>
        </form>
    </details>
</div>

<style>
.monitor-page { font-size: 14px; }
.monitor-page .panel-header, .monitor-row, .monitor-line, .monitor-summary {
    display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 10px;
}
.monitor-policy { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 20px; }
.monitor-policy > div { padding: 16px; border-radius: 10px; border: 1px solid var(--gray-200); }
.monitor-policy label, #monitor-add summary { cursor: pointer; font-weight: 600; }
.monitor-policy .switch:focus-within { outline: 2px solid var(--primary); outline-offset: 2px; }
.monitor-policy p, .monitor-note, .monitor-save span { color: var(--gray-600); font-size: 13px; }
.monitor-policy p { margin-top: 10px; }
.monitor-save { justify-content: flex-start; margin-top: 16px; }
.monitor-save select { width: auto; margin-left: 6px; }
.monitor-save span { flex: 1 1 240px; }
.monitor-line { justify-content: flex-start; }
.monitor-page .form-control { padding: 9px 10px; border-radius: 8px; min-width: 0; }
.monitor-line .form-control { flex: 1 1 130px; }
.monitor-line input[type="search"], .monitor-line select[name="identity"] { flex-basis: 185px; }
.monitor-summary { margin: 20px 0 4px; justify-content: flex-start; gap: 6px 20px; }
.monitor-summary b { color: var(--primary-dark); font-size: 18px; }
.monitor-note { margin-bottom: 14px; }
.monitor-empty { color: var(--gray-500); padding: 30px 0; text-align: center; }
.monitor-page input[type="checkbox"]:not(.switch input) { width: 16px; height: 16px; accent-color: var(--primary); vertical-align: middle; cursor: pointer; }
#monitor-batch { margin: 14px 0; }
.monitor-page .table th, .monitor-page .table td { padding: 12px 8px; }
.monitor-device { display: flex; gap: 10px; align-items: center; cursor: pointer; }
.monitor-device input { flex-shrink: 0; }
.monitor-device code { overflow-wrap: anywhere; max-width: 28ch; }
.monitor-page .badge { height: auto; padding: 4px 8px; overflow-wrap: anywhere; }
.monitor-dates span { display: block; white-space: nowrap; font-size: 12px; }
.monitor-dates span + span { color: var(--gray-500); }
.monitor-actions { justify-content: flex-start; gap: 6px; }
.monitor-actions .btn { white-space: nowrap; }
@media (max-width: 1160px) {
    .monitor-page .table, .monitor-page tbody { display: block; min-width: 0; }
    .monitor-page thead { display: none; }
    .monitor-page tr { display: grid; grid-template-columns: 1fr auto; gap: 10px; padding: 14px 0; border-top: 1px solid var(--gray-200); }
    .monitor-page .table td { padding: 0; border: 0; align-self: center; }
    .monitor-page td:first-child { grid-column: 1 / -1; }
    .monitor-device code { max-width: none; }
    .monitor-page td:nth-child(3), .monitor-page td:last-child { justify-self: end; }
}
@media (max-width: 680px) {
    .monitor-policy { grid-template-columns: 1fr; gap: 10px; }
    .monitor-save span, .monitor-save button, .monitor-line input[type="search"], .monitor-line select[name="identity"] { flex-basis: 100%; }
    .monitor-page .monitor-line .btn { flex: 1; }
    .monitor-page .table td:nth-child(4), .monitor-page .table td:last-child { grid-column: 1 / -1; justify-self: start; }
    .monitor-actions .btn, #monitor-batch .btn { min-height: 36px; min-width: 64px; }
}
</style>
<script>
document.getElementById('monitor-settings').addEventListener('submit', function (event) {
    const auto = this.elements.auto_block;
    const retention = this.elements.retention;
    if (auto.checked && !auto.defaultChecked && !confirm('确定开启自动拉黑？即使关闭监控，达到阈值的设备也会被临时拉黑 1 小时。')) {
        event.preventDefault();
        return;
    }
    if (Number(retention.value) < <?= (int)$settings['retention'] ?> && !confirm('缩短保留时间后，超期记录会被清理。确定保存？')) {
        event.preventDefault();
    }
});
document.getElementById('monitor-add-link').addEventListener('click', function () {
    document.getElementById('monitor-add').open = true;
});
const monitorAll = document.getElementById('monitor-all');
if (monitorAll) {
    const items = document.querySelectorAll('[form="monitor-batch"]');
    monitorAll.addEventListener('change', () => items.forEach(item => item.checked = monitorAll.checked));
    items.forEach(item => item.addEventListener('change', function () {
        const selected = Array.from(items).filter(item => item.checked).length;
        monitorAll.indeterminate = selected > 0 && selected < items.length;
        monitorAll.checked = selected === items.length;
    }));
}
</script>
<?php renderFooter(); ?>
