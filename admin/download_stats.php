<?php
declare(strict_types=1);
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/class.database.php';
require_once __DIR__ . '/common.php';
checkAdminLogin();
header('Cache-Control: private, no-store, max-age=0');
header('Referrer-Policy: no-referrer');
require_once __DIR__ . '/../includes/xgp-download.php';

// Resolve only the visible page. Reuse the original 128-bit tag, never its
// former ten-character display prefix. Expired and disabled devices still count.
function xgpRecentDownloadUdids($db, array $rows, ?string $key): array
{
    if (!$rows || $key === null) return [];
    $needed = array_fill_keys(array_column($rows, 'device_tag'), true);
    $matches = [];
    $table = $db->getTable('devices');
    $lastId = 0;
    do {
        $devices = $db->fetchAll("SELECT id, device_id FROM $table
            WHERE id > ? ORDER BY id LIMIT 500", [$lastId]);
        foreach ($devices as $device) {
            $lastId = (int)$device['id'];
            $tag = bin2hex(xgpDownloadTag($device, $key));
            if (isset($needed[$tag]) && $device['device_id'] !== '') {
                $matches[$tag] = $device['device_id'];
                unset($needed[$tag]);
                if (!$needed) return $matches;
            }
        }
    } while (count($devices) === 500);
    return $matches;
}

$db = Database::getInstance();
$windows = [1 => '今天', 7 => '近 7 天', 30 => '近 30 天'];
$days = (int)($_GET['days'] ?? 7);
if (!isset($windows[$days])) $days = 7;
$since = strtotime('today -' . ($days - 1) . ' days');
$encode = static fn($text) => htmlspecialchars((string)$text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $target = 'download_stats.php?days=' . $days;
    if (!is_string($_POST['csrf_token'] ?? null) || !validateCsrfToken($_POST['csrf_token'])
        || !in_array($_POST['enabled'] ?? null, ['0', '1'], true)) {
        redirectAfterPost($target, '表单已失效，请刷新后重试。', 'warning');
    }
    $value = $_POST['enabled'];
    try {
        if ($value === '1' && (!xgpDownloadAvailable() || !xgpDownloadKey($db, true))) {
            throw new RuntimeException('Download support unavailable');
        }
        $db->query("INSERT INTO " . $db->getTable('config') . "
            (name, `group`, title, type, value, content, createtime, updatetime)
            VALUES ('download_stats_enabled','basic','下载统计','switch',?,'',?,?)
            ON DUPLICATE KEY UPDATE value=VALUES(value), updatetime=VALUES(updatetime)", [$value, time(), time()]);
        logOperation('下载统计', $value === '1' ? '开启' : '关闭');
        redirectAfterPost($target, $value === '1' ? '已开启。设备刷新软件源后生效。' : '已停止记录。刷新软件源后普通应用恢复原始链接，聚合应用仍可通过本站切换下载源。');
    } catch (Throwable $e) {
        redirectAfterPost($target, '设置保存失败，请检查 PHP OpenSSL 扩展及数据库权限。', 'danger');
    }
}

$enabled = false;
$warning = '';
$stats = $popular = $recent = $udids = [];
$page = $pages = 1;
$perPage = 30;
try {
    $enabled = xgpDownloadEnabledOnSite($db);
    xgpDownloadEnsureTable($db);
    // Turning off new tracking must not hide earlier records.
    $key = xgpDownloadKey($db, $enabled && xgpDownloadAvailable());
    if ($enabled && (!xgpDownloadAvailable() || !$key)) {
        $warning = '下载统计暂不可用，请检查 PHP OpenSSL 扩展和统计密钥。已授权的应用继续使用原下载链接。';
    }
    $table = $db->getTable('xgp_download_events');
    $stats = $db->fetch("SELECT COUNT(*) AS hits, COUNT(DISTINCT device_tag) AS devices,
        COUNT(DISTINCT app_id) AS apps FROM $table WHERE hit_at>=?", [$since]);
    $popular = $db->fetchAll("SELECT app_id, MAX(app_name) AS app_name, COUNT(*) AS hits,
        COUNT(DISTINCT device_tag) AS devices, MAX(hit_at) AS latest FROM $table
        WHERE hit_at>=? GROUP BY app_id ORDER BY devices DESC, hits DESC, latest DESC, app_id DESC LIMIT 20", [$since]);
    $pages = max(1, (int)ceil((int)$stats['hits'] / $perPage));
    $page = min($pages, max(1, (int)($_GET['page'] ?? 1)));
    $offset = ($page - 1) * $perPage;
    $recent = $db->fetchAll("SELECT hit_at, device_tag, app_name, app_version FROM $table
        WHERE hit_at>=? ORDER BY hit_at DESC, app_id DESC, device_tag DESC, time_slot DESC
        LIMIT $perPage OFFSET $offset", [$since]);
    try {
        $udids = xgpRecentDownloadUdids($db, $recent, $key);
    } catch (Throwable $e) {
        $warning = '暂时无法匹配设备 UDID，下载统计仍可查看。';
    }
    try { xgpDownloadPurge($db); } catch (Throwable $e) {}
} catch (Throwable $e) {
    $warning = '暂时无法读取下载统计。请检查数据库的建表和读写权限。';
}

renderHeader('下载统计', 'download_stats');
echo getPrgMessage();
if ($warning !== '') echo showMessage($warning, 'warning');
?>
<style>
.dl-panel {background:var(--white);border:1px solid var(--gray-200);border-radius:14px;margin-bottom:18px;overflow:hidden}
.dl-row {display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;padding:18px 20px}
.dl-row strong {font-size:16px;color:var(--dark)}
.dl-muted {font-size:13px;color:var(--gray-600);line-height:1.7}
.dl-panel p {margin:0;padding:0 20px 16px}
.dl-panel .table {font-size:14px;white-space:nowrap}
.dl-panel .dl-name {white-space:normal;min-width:125px;overflow-wrap:anywhere}
.dl-panel .dl-udid {display:inline-block;max-width:42ch;white-space:normal;overflow-wrap:anywhere;user-select:all;-webkit-user-select:all;font:13px/1.6 ui-monospace,Consolas,monospace}
.dl-panel .dl-device {min-width:180px;white-space:normal}
.dl-panel .pagination {flex-wrap:wrap;padding:12px 16px;margin:0}
.dl-panel .dl-total {color:var(--primary);font-weight:700}
.dl-panel .dl-filters {display:flex;gap:5px}
.dl-panel .dl-filters .btn {padding:8px 12px}
.dl-panel .dl-empty {text-align:center;padding:24px 16px;border-top:1px solid var(--gray-200)}
.dl-grid {display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px;margin-bottom:18px}
.dl-grid .stat-card {display:block;padding:14px 18px}
.dl-grid strong {display:block;font-size:26px;color:var(--dark)}
@media(max-width:640px){.dl-grid{gap:6px}.dl-grid .stat-card{padding:10px}.dl-grid strong{font-size:20px}.dl-panel .table td,.dl-panel .table th{padding:12px 10px}}
</style>
<section class="dl-panel">
    <div class="dl-row">
        <strong>已激活设备 · 下载请求</strong>
        <form method="post">
            <?= csrfField() ?>
            <button class="btn <?= $enabled ? 'btn-secondary' : 'btn-primary' ?>" name="enabled"
                value="<?= $enabled ? '0' : '1' ?>"><?= $enabled ? '关闭下载统计' : '开启下载统计' ?></button>
        </form>
    </div>
    <p class="dl-muted"><?= $enabled ? '已开启。请让用户刷新软件源以使用新链接。' : '已关闭，仅显示保留期内的历史记录。' ?>
        记录本站发起的下载跳转，不能确认下载完成或安装成功。刷新目录、HEAD 探测、已标记的预取、未激活设备及蓝奏云等直连请求不计入统计。</p>
    <p class="dl-muted">同一设备对同一应用每个固定 10 分钟时段只计一次。记录保留 30 天并随访问分批清理。下载链接最长有效 7 天，失效后请刷新软件源。</p>
</section>
<section class="dl-panel">
    <div class="dl-row">
        <strong><?= $windows[$days] ?>概览</strong>
        <nav aria-label="统计周期" class="dl-filters">
            <?php foreach ($windows as $num => $label): ?>
                <a href="?days=<?= $num ?>" class="btn <?= $days === $num ? 'btn-primary' : 'btn-secondary' ?>"
                   <?= $days === $num ? 'aria-current="page"' : '' ?>><?= $label ?></a>
            <?php endforeach; ?>
        </nav>
    </div>
</section>
<div class="dl-grid">
    <?php foreach (['devices' => '独立设备', 'hits' => '下载请求', 'apps' => '涉及应用'] as $field => $label): ?>
        <div class="stat-card">
            <span class="dl-muted"><?= $label ?></span>
            <strong><?= isset($stats[$field]) ? number_format((int)$stats[$field]) : '—' ?></strong>
        </div>
    <?php endforeach; ?>
</div>
<section class="dl-panel">
    <div class="dl-row"><strong>热门应用 · 前 20 名</strong><span class="dl-muted">按独立设备数排序，同数时优先显示请求更多的应用</span></div>
    <?php if (!$popular): ?>
        <p class="dl-empty dl-muted">此时段暂无下载请求。</p>
    <?php else: ?>
        <div class="table-container"><table class="table">
            <thead><tr><th>排名</th><th>应用名称</th><th>独立设备</th><th>下载请求</th><th>最近请求</th></tr></thead>
            <tbody>
            <?php foreach ($popular as $index => $row): ?>
                <tr><td><?= $index + 1 ?></td><td class="dl-name"><?= $encode($row['app_name']) ?></td>
                    <td class="dl-total"><?= (int)$row['devices'] ?></td><td><?= (int)$row['hits'] ?></td>
                    <td><?= date('m-d H:i', (int)$row['latest']) ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
    <?php endif; ?>
</section>
<section class="dl-panel">
    <div class="dl-row"><strong>最近请求</strong><span class="dl-muted">共 <?= (int)($stats['hits'] ?? 0) ?> 条 · 每页 <?= $perPage ?> 条</span></div>
    <?php if (!$recent): ?>
        <p class="dl-empty dl-muted">此时段暂无记录。</p>
    <?php else: ?>
        <div class="table-container"><table class="table">
            <thead><tr><th>时间</th><th>应用名称</th><th>版本</th><th>设备 UDID</th></tr></thead>
            <tbody>
            <?php foreach ($recent as $row): ?>
                <tr><td><?= date('m-d H:i:s', (int)$row['hit_at']) ?></td><td class="dl-name"><?= $encode($row['app_name']) ?></td>
                    <td><?= $encode($row['app_version']) ?></td>
                    <td class="dl-device">
                        <?php if (isset($udids[$row['device_tag']])): ?>
                            <code class="dl-udid"><?= $encode($udids[$row['device_tag']]) ?></code>
                        <?php else: ?>
                            <span class="dl-muted">无法匹配</span>
                        <?php endif; ?>
                    </td></tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <?= pagination($page, $pages, 'download_stats.php?days=' . $days) ?>
        <p class="dl-muted">UDID 对应下载链接绑定的授权设备。设备记录已删除或变更时，旧请求可能无法匹配。</p>
    <?php endif; ?>
</section>
<?php renderFooter(); ?>
