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

function xgpDownloadContext($db, string $deviceId, array $settings): array
{
    try {
        if ($deviceId === '' || xgpDownloadIpBlocked($settings)) return [];
        $device = xgpDownloadDevice($db, 'device_id', $deviceId);
        if (!$device) return [];
    } catch (Throwable $e) {
        return []; // Never publish a paid link without confirmed authorization.
    }
    $direct = ['active' => true];
    try {
        if (!xgpDownloadEnabled($settings) || !xgpDownloadAvailable()) return $direct;
        $base = xgpDownloadBase();
        if ($base === '') return $direct;
        $key = xgpDownloadKey($db, true);
        if (!$key) return $direct;
        $expires = min(time() + 7 * 86400, strtotime((string)$device['expire_time']));
        return $direct + [
            'base' => $base, 'key' => $key,
            'binding' => pack('NN', (int)$device['id'], $expires) . xgpDownloadTag($device, $key),
        ];
    } catch (Throwable $e) {
        return $direct; // Older installations without statistics can still download.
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
    if (empty($context['active'])) {
        if ((string)($data['lock'] ?? '') === '1') $data['downloadURL'] = '';
        return $data;
    }
    if (!isset($context['key']) || empty($data['downloadURL']) || empty($app['id'])
        || !xgpDownloadTrackable($app) || $app['bt1a'] !== $data['downloadURL']) return $data;

    // Bind the URL without exposing it. No arbitrary destination is ever read
    // from the request. The signature also covers the app id and expiry.
    try {
        $payload = $context['binding'] . pack('N', (int)$app['id']) .
            substr(hash('sha256', $app['bt1a'], true), 0, 16);
        $iv = random_bytes(12);
        $cipher = openssl_encrypt($payload, 'aes-256-gcm', $context['key'], OPENSSL_RAW_DATA,
            $iv, $tag, 'ios-download-v1');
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
    if (!preg_match('/\A([a-f0-9]{144})\.ipa\z/', $ticket, $match)) return null;
    $key = xgpDownloadKey($db, false);
    if (!$key || !xgpDownloadAvailable()) return null;
    $raw = hex2bin($match[1]);
    $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA,
        substr($raw, 0, 12), substr($raw, 12, 16), 'ios-download-v1');
    if (!is_string($plain) || strlen($plain) !== 44) return null;
    $info = unpack('Ndevice/Nexpires/a16tag/Napp/a16url', $plain);
    if ($info['expires'] <= time()) return null;

    $device = xgpDownloadDevice($db, 'id', $info['device']);
    if (!$device || !hash_equals(xgpDownloadTag($device, $key), $info['tag'])) return null;
    $ipSettings = $db->fetch("SELECT value AS forbiddenip FROM " . $db->getTable('config') . " WHERE name='forbiddenip'");
    if (xgpDownloadIpBlocked($ipSettings ?: [])) return null;
    $app = $db->fetch("SELECT id, name, nickname, bt1a, flag FROM " . $db->getTable('category') .
        " WHERE id=? AND status='normal' LIMIT 1", [$info['app']]);
    if (!$app || !xgpDownloadTrackable($app)
        || !hash_equals($info['url'], substr(hash('sha256', $app['bt1a'], true), 0, 16))) return null;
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
