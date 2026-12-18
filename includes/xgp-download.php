<?php
declare(strict_types=1);

/**
 * Statistics concern a redirect request, not file delivery. No IPA data,
 * upstream address, card, IP or clear device identifier goes into the event table.
 */
function xgpDownloadAvailable(): bool
{
    return function_exists('openssl_encrypt') && function_exists('openssl_decrypt')
        && function_exists('openssl_get_cipher_methods')
        && in_array('aes-256-gcm', openssl_get_cipher_methods(), true);
}

function xgpDownloadEnabled(array $settings): bool
{
    return (string)($settings['download_stats_enabled'] ?? '1') === '1';
}

function xgpDownloadEnabledOnSite($db): bool
{
    $row = $db->fetch("SELECT value FROM " . $db->getTable('config') . " WHERE name='download_stats_enabled'");
    return !$row || (string)$row['value'] === '1';
}

/** No ALTERs, triggers or changes to the catalog or subscription tables. */
function xgpDownloadEnsureTable($db): void
{
    $table = $db->getTable('xgp_download_events');
    try {
        $db->fetch("SELECT hit_at FROM $table LIMIT 1");
    } catch (Throwable $e) {
        $db->query("CREATE TABLE IF NOT EXISTS $table (
            app_id INT UNSIGNED NOT NULL,
            device_tag CHAR(32) CHARACTER SET ascii NOT NULL,
            time_slot INT UNSIGNED NOT NULL,
            hit_at INT UNSIGNED NOT NULL,
            app_name VARCHAR(100) NOT NULL,
            app_version VARCHAR(50) NOT NULL,
            PRIMARY KEY (app_id, device_tag, time_slot),
            INDEX by_time (hit_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }
}

/**
 * Separate per-installation key. The reserved system row is not a site
 * configuration variable: it must never be available to message templates.
 */
function xgpDownloadKey($db, bool $create): ?string
{
    $table = $db->getTable('admin_settings');
    $sql = "SELECT setting_value FROM $table WHERE admin_id=0 AND setting_key='xgp_download_v1'";
    $row = $db->fetch($sql);
    if (!$row && $create) {
        xgpDownloadEnsureTable($db);
        $db->query("INSERT INTO $table (admin_id, setting_key, setting_value) VALUES (0,'xgp_download_v1',?)
            ON DUPLICATE KEY UPDATE setting_value=setting_value", [bin2hex(random_bytes(32))]);
        $row = $db->fetch($sql);
    }
    $hex = (string)($row['setting_value'] ?? '');
    return preg_match('/\A[a-f0-9]{64}\z/', $hex) ? hex2bin($hex) : null;
}

function xgpDownloadBase(): string
{
    if (!defined('SYSTEM_URL')) return '';
    $base = rtrim((string)SYSTEM_URL, '/');
    if (!preg_match('~\Ahttps?://(?:[a-zA-Z0-9.-]+|\[[a-fA-F0-9:]+\])(?::\d{1,5})?(?:/[\w.-]+)*\z~', $base)) {
        return '';
    }
    // Some installations declare the site origin only and use a subdirectory.
    if (empty(parse_url($base, PHP_URL_PATH))
        && preg_match('~\A((?:/[\w.-]+)*)/(?:api\.php|appstore\.php|appstore/(?:index\.php)?)\z~',
            (string)($_SERVER['SCRIPT_NAME'] ?? ''), $match)) {
        $base .= $match[1];
    }
    return $base . '/download.php?file=';
}

function xgpDownloadIpBlocked(array $settings): bool
{
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    foreach (explode("\n", (string)($settings['forbiddenip'] ?? '')) as $pattern) {
        $pattern = trim($pattern);
        if ($pattern !== '' && ($ip === $pattern || fnmatch($pattern, $ip))) return true;
    }
    return false;
}

/** One lookup per source response, not per app; rechecked for every redirect. */
function xgpDownloadDevice($db, string $field, $value): ?array
{
    $devices = $db->getTable('devices');
    $blocked = $db->getTable('blacklist');
    $column = $field === 'id' ? 'id' : 'device_id';
    $device = $db->fetch("SELECT d.id, d.device_id, d.expire_time FROM $devices d
        WHERE d.$column=? AND d.status=1 AND NOT EXISTS (
          SELECT 1 FROM $blocked b WHERE b.batch_id IS NULL
          AND (b.expire_time IS NULL OR b.expire_time > NOW())
          AND ((b.type=1 AND b.value=d.device_id) OR (b.type=2 AND b.value=?))
        ) LIMIT 1", [$value, (string)($_SERVER['REMOTE_ADDR'] ?? '')]);
    if (!$device || strtotime((string)$device['expire_time']) <= time()) return null;
    return $device;
}

function xgpDownloadTag(array $device, string $key): string
{
    return substr(hash_hmac('sha256', "download-tag\0" . $device['device_id'], $key, true), 0, 16);
}

/** Same eligibility for issuing a new handoff and redeeming a cached one. */
function xgpDownloadMultiFrom($db): string
{
    return ' FROM ' . $db->getTable('xgp_multi_apps') . ' m JOIN ' . $db->getTable('xgp_multi_config') . " cfg
        ON cfg.id=1 AND cfg.enabled=1 AND m.auto_hidden=0 AND m.active_item>0
        AND m.active_url_hash<>'' AND m.identity_key<>''";
}

function xgpDownloadApproved(array $route, string $url): bool
{
    if (!preg_match('/\A[a-f0-9]{64}\z/', (string)$route['identity_key'])
        || !hash_equals((string)$route['active_url_hash'], hash('sha256', $url))) return false;
    try {
        if (!function_exists('xgpFeedHost')) {
            $validator = __DIR__ . '/../alt-sync/SubscriptionFetch.php';
            if (!is_file($validator)) return false;
            require_once $validator;
        }
        xgpFeedHost($url); // Syntax only. Health checks belong to sync, not a client request.
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

/** Optional, pure URL helpers. Do not bootstrap subscriptions or create tables on a download. */
function xgpDownloadCdnLoad(): bool
{
    if (!class_exists('XgpSubscriptionEngine', false)) {
        $dir = __DIR__ . '/../alt-sync/';
        foreach (['SubscriptionEngine.php','normalize.php','XgpAppWriter.php','MultiSource.php','MultiHealth.php'] as $module) {
            if (!is_file($dir . $module)) return false;
        }
        require_once $dir . 'SubscriptionEngine.php';
    }
    return method_exists('XgpSubscriptionEngine', 'cdnDecision');
}

function xgpDownloadCdnAggregated($db): bool
{
    try {
        return (bool)$db->fetch('SELECT enabled FROM ' . $db->getTable('xgp_multi_config') . ' WHERE id=1 AND enabled=1');
    } catch (Throwable $e) {
        // An uninstalled optional module is distinct from a failed ownership check.
        if (preg_match('/42S02|no such table/i', $e->getMessage())) return false;
        throw $e;
    }
}

/** One shared decision for the live route and the admin preview. No network I/O.
 * Published URL, owner and snapshot must agree; never route a manual edit. */
function xgpDownloadCdnCandidate(array $row): array
{
    $payload = json_decode((string)$row['payload'], true);
    $fields = $payload['fields'] ?? null;
    $url = is_string($fields['bt1a'] ?? null) ? $fields['bt1a'] : '';
    $bytes = $fields['bt2a'] ?? null;
    $size = (is_int($bytes) || is_string($bytes)) && preg_match('/\A[1-9][0-9]*\z/', (string)$bytes)
        && (string)(int)$bytes === (string)$bytes ? (int)$bytes : null;
    $options = ['enabled'=>1, 'kind'=>$row['kind'], 'host'=>$row['host'], 'origin'=>$row['origin']];
    $decision = XgpSubscriptionEngine::cdnDecision($options, (string)$row['source_url'], $url, $size);
    $reason = $row['blocked'] ?? '';
    if ($reason === '') {
        if ($url === '') $reason = '订阅快照缺少下载地址';
        elseif (isset($payload['source_url']) && $payload['source_url'] !== $row['source_url']) $reason = '订阅源地址已变更';
        elseif ($row['bt1a'] !== $url) $reason = '本站地址与订阅快照不一致';
        elseif (!xgpDownloadTrackable($row)) $reason = '不是普通应用下载地址';
        elseif ($row['active_url_hash'] !== null && !xgpDownloadApproved($row, $url)) $reason = '生效来源或地址尚未核准';
        elseif ($decision['type'] === 'raw' && $size !== null && (string)$size !== (string)$row['bt2a']) {
            $reason = '本站大小与订阅快照不一致';
        }
    }
    // Never expose unrecognized hosts, private URLs, query strings or fragments
    // to a preview response, even when a source is paused or an item excluded.
    $public = in_array($decision['type'], ['raw','release'], true)
        && !preg_match('~[?#]|^https://[^/]*@~i', $url);
    return [
        'source'=>$public ? $url : ($url === '' ? '暂无地址' : '原链接已隐藏'),
        'target'=>$reason === '' && $public ? $decision['target'] : null,
        'size'=>$size, 'reason'=>$reason !== '' ? $reason : $decision['reason'], 'type'=>$decision['type'],
    ];
}

function xgpDownloadCdnFile(array $row): ?string
{
    return xgpDownloadCdnCandidate($row)['target'];
}

/**
 * Fixed query count. An active item supersedes its original local_app_id
 * anchor in aggregation mode. Both consumers use the very same ownership SQL.
 * Preview uses LEFT JOINs so it retains candidates even when not published.
 */
function xgpDownloadCdnRows($db, ?int $appId, ?int $sourceId)
{
    $apps = $db->getTable('category');
    $items = $db->getTable('xgp_sub_items');
    $sources = $db->getTable('xgp_sub_sources');
    $multi = $db->getTable('xgp_multi_apps');
    $preview = $sourceId !== null;
    $aggregate = xgpDownloadCdnAggregated($db);
    $cols = 'a.id,a.bt1a,a.bt2a,a.flag,a.status,i.payload,s.url AS source_url';
    $join = $preview ? 'LEFT JOIN' : 'JOIN';
    $from = " FROM $items i JOIN $sources s ON s.id=i.source_id";
    $owner = 'i.local_app_id';
    if ($aggregate) {
        // Scope both parts of the union for a single-ticket lookup or one preview.
        $filter = $preview ? ' AND t.source_id=' . $sourceId : '';
        $scope = $appId === null ? '' : ' AND t.local_app_id=' . $appId;
        $active = $appId === null ? '' : ' AND m.app_id=' . $appId;
        $from .= " $join (
            SELECT t.id AS item_id,t.local_app_id AS app_id,NULL AS active_url_hash,NULL AS identity_key,0 AS auto_hidden
              FROM $items t WHERE t.local_app_id IS NOT NULL $filter $scope
              AND NOT EXISTS (SELECT 1 FROM $multi x WHERE x.app_id=t.local_app_id)
            UNION ALL
            SELECT t.id,m.app_id,m.active_url_hash,m.identity_key,m.auto_hidden
              FROM $multi m JOIN $items t ON t.id=m.active_item
              WHERE (t.local_app_id IS NULL OR t.local_app_id=m.app_id) $filter $active
        ) own ON own.item_id=i.id";
        $owner = 'own.app_id';
        $cols .= ',own.active_url_hash,own.identity_key,own.auto_hidden';
    } else {
        $cols .= ',NULL AS active_url_hash,NULL AS identity_key,0 AS auto_hidden';
    }
    $from .= " $join $apps a ON a.id=$owner";
    if ($preview) {
        $cols .= ",i.id AS item_id,i.name,i.state,i.present,i.local_app_id,s.enabled AS source_enabled,$owner AS owner_id";
        $where = ' WHERE i.source_id=? ORDER BY i.name,i.id';
        if ($aggregate) {
            // The optional relationship tells a standby item apart from one
            // that has never been published. It never grants routing rights.
            $links = $db->getTable('xgp_multi_links');
            try {
                return $db->query("SELECT $cols,peer.active_item AS current_item $from
                    LEFT JOIN $links l ON l.item_id=i.id
                    LEFT JOIN $multi peer ON peer.app_id=COALESCE(i.local_app_id,l.app_id)$where", [$sourceId]);
            } catch (Throwable $e) {
                if (!preg_match('/42S02|no such table/i', $e->getMessage())) throw $e;
            }
        }
        return $db->query("SELECT $cols $from$where", [$sourceId]);
    }
    $cdn = $db->getTable('xgp_sub_cdn');
    $sql = "SELECT $cols,c.kind,c.host,c.origin $from JOIN $cdn c ON c.source_id=s.id
        WHERE s.enabled=1 AND c.enabled=1 AND i.state='subscribed' AND i.present=1 AND a.status='normal'";
    if ($aggregate) $sql .= ' AND own.auto_hidden=0';
    if ($appId !== null) $sql .= ' AND a.id=' . $appId;
    return $db->query($sql);
}

/** Preview the draft as enabled without persisting it or exposing unrelated URL data. */
function xgpDownloadCdnPreview($db, int $sourceId, array $options): array
{
    if (!xgpDownloadCdnLoad()) throw new RuntimeException('CDN 模块暂不可用');
    $source = $db->fetch('SELECT url FROM ' . $db->getTable('xgp_sub_sources') . ' WHERE id=?', [$sourceId]);
    if (!$source) throw new XgpSubscriptionException('该订阅源不存在');
    $rule = XgpSubscriptionEngine::cdnOptions(['enabled'=>1] + $options, (string)$source['url']);
    $statement = xgpDownloadCdnRows($db, null, $sourceId);
    $list = [];
    while ($row = $statement->fetch(PDO::FETCH_ASSOC)) {
        $reason = '';
        if (!(int)$row['source_enabled']) $reason = '订阅源已暂停';
        elseif (!(int)$row['present']) $reason = '上游已下架';
        elseif ($row['state'] !== 'subscribed') $reason = $row['state'] === 'excluded' ? '已排除，未订阅' : '未订阅';
        elseif (!$row['owner_id']) {
            $other = (int)($row['current_item'] ?? 0) > 0 || (!array_key_exists('current_item', $row) && $row['local_app_id']);
            $reason = $other ? '当前由其他来源生效' : '尚未发布到应用中心';
        } elseif (!$row['id']) $reason = '本站应用已移除';
        elseif ($row['status'] !== 'normal' || $row['auto_hidden']) $reason = '本站已下架';
        $name = (string)$row['name'];
        if ($name === '' || str_contains($name, '://')) $name = '应用 #' . $row['item_id'];
        $list[] = ['name'=>$name] + xgpDownloadCdnCandidate(['blocked'=>$reason] + $rule + $row);
    }
    return $list;
}

function xgpDownloadCdnRoutes($db, ?int $appId = null): array
{
    try {
        $cdn = $db->getTable('xgp_sub_cdn');
        if (!$db->fetch("SELECT source_id FROM $cdn WHERE enabled=1 LIMIT 1") || !xgpDownloadCdnLoad()) return [];
        $statement = xgpDownloadCdnRows($db, $appId, null);
        $routes = [];
        while ($row = $statement->fetch(PDO::FETCH_ASSOC)) {
            try {
                $target = xgpDownloadCdnFile($row);
            } catch (XgpSubscriptionException $e) {
                continue; // A stale rule should not disable other sources.
            }
            if ($target !== null) {
                $routes[$row['id']] = ['url'=>$row['bt1a'], 'target'=>$target, 'identity'=>$row['identity_key']];
            }
        }
        return $routes;
    } catch (Throwable $e) {
        return []; // Optional schema absent or stale; keep the original link.
    }
}

/** The public path can only change a non-empty, already-visible free URL. */
function xgpDownloadPublicContext($db): array
{
    $cdn = xgpDownloadCdnRoutes($db);
    return $cdn ? ['cdn'=>$cdn] : [];
}

function xgpDownloadContext($db, string $deviceId, array $settings): array
{
    try {
        if ($deviceId === '' || xgpDownloadIpBlocked($settings)) return xgpDownloadPublicContext($db);
        $device = xgpDownloadDevice($db, 'device_id', $deviceId);
        if (!$device) return xgpDownloadPublicContext($db);
    } catch (Throwable $e) {
        return []; // Never publish a paid link without confirmed authorization.
    }
    $stats = xgpDownloadEnabled($settings);
    try {
        // One optional read per feed; never create subscription tables here.
        $multi = array_column($db->fetchAll('SELECT m.app_id,m.identity_key,m.active_url_hash' .
            xgpDownloadMultiFrom($db)), null, 'app_id');
    } catch (Throwable $e) {
        $multi = []; // Legacy installation without aggregation.
    }
    $direct = ['active' => true, 'stats' => $stats, 'multi' => $multi];
    try {
        if ((!$stats && !$multi) || !xgpDownloadAvailable()) return $direct + xgpDownloadPublicContext($db);
        $base = xgpDownloadBase();
        if ($base === '') return $direct + xgpDownloadPublicContext($db);
        // With statistics off, reuse an existing key but do not bootstrap analytics.
        $key = xgpDownloadKey($db, $stats);
        if (!$key) return $direct + xgpDownloadPublicContext($db);
        // Tracked exports always mint tickets, whose final route is resolved
        // at redemption. Only direct exports need a catalog-wide CDN map.
        if (!$stats) $direct += xgpDownloadPublicContext($db);
        $expires = min(time() + 7 * 86400, strtotime((string)$device['expire_time']));
        return $direct + [
            'base' => $base, 'key' => $key,
            'binding' => pack('NN', (int)$device['id'], $expires) . xgpDownloadTag($device, $key),
        ];
    } catch (Throwable $e) {
        return $direct + xgpDownloadPublicContext($db); // Older sites without statistics.
    }
}

function xgpDownloadTrackable(array $app): bool
{
    $url = (string)($app['bt1a'] ?? '');
    if (!in_array((string)($app['flag'] ?? ''), ['0', ''], true)
        || preg_match('/[\x00-\x20\x7f]/', $url) || str_contains($url, '\\')) return false;
    $parts = parse_url($url);
    return !empty($parts['host']) && !isset($parts['user']) && !isset($parts['pass'])
        && in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true);
}

function xgpDownloadApp(array $context, array $app, array $data): array
{
    if (empty($context['active']) && (string)($data['lock'] ?? '') === '1') {
        $data['downloadURL'] = '';
        return $data;
    }
    if (empty($data['downloadURL']) || empty($app['id'])
        || !xgpDownloadTrackable($app) || $app['bt1a'] !== $data['downloadURL']) return $data;
    $cdn = $context['cdn'][$app['id']] ?? null;
    if ($cdn && $cdn['url'] === $app['bt1a']) $data['downloadURL'] = $cdn['target'];
    if (empty($context['active']) || !isset($context['key'])) return $data;
    $route = $context['multi'][$app['id']] ?? null;
    // A manual URL or an old HTTP link can only get a fresh, exact-URL ticket.
    if ($route && !xgpDownloadApproved($route, $app['bt1a'])) $route = null;
    if (!$route && !($context['stats'] ?? true)) return $data;

    // V1 stays bound to one exact URL. V2 binds a random, stable application
    // identity; only a URL approved for that identity can resolve the ticket.
    try {
        $target = $route ? hex2bin($route['identity_key']) : substr(hash('sha256', $app['bt1a'], true), 0, 16);
        $payload = $context['binding'] . pack('N', (int)$app['id']) . $target;
        $iv = random_bytes(12);
        $cipher = openssl_encrypt($payload, 'aes-256-gcm', $context['key'], OPENSSL_RAW_DATA,
            $iv, $tag, $route ? 'ios-download-multi-v2' : 'ios-download-v1');
        if (is_string($cipher) && strlen($tag) === 16) {
            $data['downloadURL'] = $context['base'] . bin2hex($iv . $tag . $cipher) . '.ipa';
        }
    } catch (Throwable $e) {
        // Optional metadata must not interrupt a valid source response.
    }
    return $data;
}

/** A valid ticket never substitutes for the live visibility/authorization checks. */
function xgpDownloadResolve($db, string $ticket): ?array
{
    if (!preg_match('/\A([a-f0-9]{144}|[a-f0-9]{176})\.ipa\z/', $ticket, $match)) return null;
    $key = xgpDownloadKey($db, false);
    if (!$key || !xgpDownloadAvailable()) return null;
    $multi = strlen($match[1]) === 176;
    $raw = hex2bin($match[1]);
    $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA,
        substr($raw, 0, 12), substr($raw, 12, 16), $multi ? 'ios-download-multi-v2' : 'ios-download-v1');
    if (!is_string($plain) || strlen($plain) !== ($multi ? 60 : 44)) return null;
    $info = unpack('Ndevice/Nexpires/a16tag/Napp/a*target', $plain);
    if ($info['expires'] <= time()) return null;

    $device = xgpDownloadDevice($db, 'id', $info['device']);
    if (!$device || !hash_equals(xgpDownloadTag($device, $key), $info['tag'])) return null;
    $ipSettings = $db->fetch("SELECT value AS forbiddenip FROM " . $db->getTable('config') . " WHERE name='forbiddenip'");
    if (xgpDownloadIpBlocked($ipSettings ?: [])) return null;
    $category = $db->getTable('category');
    if ($multi) {
        // Use a single snapshot; never fall back to a URL-only ticket or a request parameter.
        $app = $db->fetch('SELECT a.id,a.name,a.nickname,a.bt1a,a.flag,m.identity_key,m.active_url_hash' .
            xgpDownloadMultiFrom($db) . " JOIN $category a ON a.id=m.app_id
            WHERE a.id=? AND a.status='normal' LIMIT 1", [$info['app']]);
        if (!$app || !xgpDownloadTrackable($app)
            || !hash_equals(bin2hex($info['target']), (string)$app['identity_key'])
            || !xgpDownloadApproved($app, $app['bt1a'])) return null;
        unset($app['identity_key'], $app['active_url_hash']);
    } else {
        $app = $db->fetch("SELECT id, name, nickname, bt1a, flag FROM $category
            WHERE id=? AND status='normal' LIMIT 1", [$info['app']]);
        if (!$app || !xgpDownloadTrackable($app)
            || !hash_equals($info['target'], substr(hash('sha256', $app['bt1a'], true), 0, 16))) return null;
    }
    // The original file URL or stable application identity above remains the
    // ticket binding. Only the final location uses the current source setting.
    $cdn = xgpDownloadCdnRoutes($db, (int)$app['id'])[$app['id']] ?? null;
    if ($cdn && $cdn['url'] === $app['bt1a'] && (!$multi || $cdn['identity'] === bin2hex($info['target']))) {
        $app['bt1a'] = $cdn['target'];
    }
    return ['app' => $app, 'device_tag' => bin2hex($info['tag'])];
}

function xgpDownloadCountable(array $server): bool
{
    if (($server['REQUEST_METHOD'] ?? '') !== 'GET') return false;
    foreach (['HTTP_PURPOSE','HTTP_SEC_PURPOSE','HTTP_X_PURPOSE','HTTP_X_MOZ'] as $name) {
        if (preg_match('/prefetch|prerender|preview/i', (string)($server[$name] ?? ''))) return false;
    }
    // Count the start of a segmented request, not later chunks or resumes.
    return empty($server['HTTP_RANGE']) || preg_match('/^bytes=0-/i', (string)$server['HTTP_RANGE']) === 1;
}

function xgpDownloadPurge($db): void
{
    $db->query("DELETE FROM " . $db->getTable('xgp_download_events') . " WHERE hit_at < ? LIMIT 300",
        [time() - 30 * 86400]);
}

function xgpDownloadRecord($db, array $event): void
{
    if (!xgpDownloadCountable($_SERVER) || !xgpDownloadEnabledOnSite($db)) return;
    $app = $event['app'];
    $now = time();
    // The compound primary key also deduplicates simultaneous client retries.
    $db->query("INSERT INTO " . $db->getTable('xgp_download_events') .
        " (app_id, device_tag, time_slot, hit_at, app_name, app_version) VALUES (?,?,?,?,?,?)
        ON DUPLICATE KEY UPDATE hit_at=hit_at",
        [$app['id'], $event['device_tag'], intdiv($now, 600), $now, $app['name'], $app['nickname']]);
    if (random_int(1, 32) === 1) xgpDownloadPurge($db);
}
