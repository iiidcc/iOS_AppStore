<?php
// Site monitoring: fail open on telemetry errors; never store submitted card keys or passwords.
function xgpMonitorIdentities(): array {
    return ['添加者', '破解者', '激活失败', '频繁刷新', '频繁领卡', '未授权访问'];
}

function xgpMonitorValidUdid($udid): bool {
    return is_string($udid) && preg_match('/\A(?:[a-f0-9]{8}-[a-f0-9]{16}|[a-f0-9]{40})\z/i', $udid) === 1;
}

function xgpMonitorEnsure($db): void {
    static $ready;
    if ($ready === $db) return;
    $monitor = $db->getTable('monitor');
    $windows = $db->getTable('monitor_windows');
    // No schema changes on an up-to-date installation. Never run DDL inside business transactions.
    try {
        $db->query("SELECT m.last_time, w.hits FROM $monitor m, $windows w LIMIT 0");
    } catch (Throwable $e) {
        if ($db->getPdo()->inTransaction()) throw $e;
        if (!$db->fetch("SHOW COLUMNS FROM $monitor LIKE 'last_time'")) {
            try {
                $db->query("ALTER TABLE $monitor ADD COLUMN last_time INT UNSIGNED NOT NULL DEFAULT 0, ADD INDEX idx_monitor_last (last_time)");
            } catch (Throwable $race) {
                if (!$db->fetch("SHOW COLUMNS FROM $monitor LIKE 'last_time'")) throw $race;
            }
        }
        $db->query("CREATE TABLE IF NOT EXISTS $windows (
            bucket CHAR(64) CHARACTER SET ascii PRIMARY KEY,
            started INT UNSIGNED NOT NULL,
            hits INT UNSIGNED NOT NULL,
            INDEX idx_started (started)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }
    $ready = $db;
}

function xgpMonitorSettings($db): array {
    $row = $db->fetch("SELECT setting_value FROM ".$db->getTable('admin_settings')." WHERE admin_id=0 AND setting_key='monitor_v2'");
    $cfg = json_decode($row['setting_value'] ?? '', true);
    return [
        'enabled' => ($cfg['enabled'] ?? true) !== false,
        'auto_block' => ($cfg['auto_block'] ?? false) === true,
        'retention' => in_array($cfg['retention'] ?? 0, [7,30,90], true) ? $cfg['retention'] : 30,
        'epoch' => $cfg['epoch'] ?? 'initial'
    ];
}

function xgpMonitorSave($db, bool $enabled, bool $autoBlock, int $retention): void {
    if (!in_array($retention, [7,30,90], true)) throw new InvalidArgumentException('无效保留时间');
    $prev = xgpMonitorSettings($db);
    // Never turn old observation counts into automatic blocks when changing modes.
    $epoch = ($prev['auto_block'] !== $autoBlock || $prev['enabled'] !== $enabled)
        ? bin2hex(random_bytes(8)) : $prev['epoch'];
    $data = json_encode(['enabled'=>$enabled, 'auto_block'=>$autoBlock, 'retention'=>$retention, 'epoch'=>$epoch]);
    $db->execute("INSERT INTO ".$db->getTable('admin_settings')." (admin_id,setting_key,setting_value)
        VALUES(0,'monitor_v2',?) ON DUPLICATE KEY UPDATE setting_value=?", [$data,$data]);
}

function xgpMonitorCleanup($db, int $days): void {
    // Bounded, opportunistic collection. Keep imported rows with no last event timestamp.
    try {
        if (!in_array($days, [7,30,90], true)) return;
        $db->execute("DELETE FROM ".$db->getTable('monitor')." WHERE last_time > 0 AND last_time < ? LIMIT 200", [time()-86400*$days]);
        $db->execute("DELETE FROM ".$db->getTable('monitor_windows')." WHERE started < ? LIMIT 500", [time()-1200]);
    } catch (Throwable $e) {
        error_log('Monitor housekeeping deferred.');
    }
}

function xgpMonitorBlocked($db, $id): bool {
    if (!is_string($id) || $id === '') return false;
    return (bool)$db->fetch("SELECT id FROM ".$db->getTable('blacklist')."
        WHERE batch_id IS NULL AND type=1 AND value=? AND (expire_time IS NULL OR expire_time>NOW()) LIMIT 1", [$id]);
}

function xgpMonitorBlock($db, string $udid, string $reason, bool $temporary = false): bool {
    if (!xgpMonitorValidUdid($udid)) throw new InvalidArgumentException('UDID 格式不正确');
    $udid = strtoupper($udid);
    $table = $db->getTable('blacklist');
    $expiry = $temporary ? 'DATE_ADD(NOW(), INTERVAL 1 HOUR)' : 'NULL';
    return $db->execute("INSERT INTO $table (batch_id,type,value,reason,expire_time)
        SELECT NULL,1,?,?,$expiry FROM DUAL WHERE NOT EXISTS (
            SELECT 1 FROM $table WHERE batch_id IS NULL AND type=1 AND value=?
            AND (expire_time IS NULL OR expire_time>NOW())
        )", [$udid,$reason,$udid]) > 0;
}

function xgpMonitorManual($db, string $udid, string $identity): void {
    if (!xgpMonitorValidUdid($udid) || !in_array($identity,xgpMonitorIdentities(),true)) {
        throw new InvalidArgumentException('设备或事件无效');
    }
    xgpMonitorWrite($db, strtoupper($udid), $identity, true);
}

// First number: reporting threshold. Second number: temporary blocking threshold (0 = never).
function xgpMonitorWrite($db, string $udid, string $identity, bool $manual = false): void {
    $thresholds = ['频繁刷新'=>[30,120], '频繁领卡'=>[5,20], '激活失败'=>[1,10]];
    [$recordLimit, $blockLimit] = $thresholds[$identity] ?? [1,0];
    $settings = xgpMonitorSettings($db);
    if (!$manual && !$settings['enabled'] && (!$settings['auto_block'] || !$blockLimit)) return;
    if ($db->getPdo()->inTransaction()) return;
    xgpMonitorEnsure($db);
    $now = time();
    $windows = $db->getTable('monitor_windows');
    $monitor = $db->getTable('monitor');
    $bucket = hash('sha256', $settings['epoch'].'|'.$udid.'|'.$identity);
    $db->beginTransaction();
    try {
        // One locked row per device/event, even across concurrent requests. Manual entries
        // share the lock but never count towards automatic restrictions.
        $db->execute("INSERT INTO $windows (bucket,started,hits) VALUES (?,?,0)
            ON DUPLICATE KEY UPDATE bucket=bucket", [$bucket,$now]);
        $counter = $db->fetch("SELECT started,hits FROM $windows WHERE bucket=? FOR UPDATE", [$bucket]);
        if (!$manual) {
            $start = (int)$counter['started'];
            if ($now - $start >= 600) {
                $start = $now;
                $counter['hits'] = 0;
            }
            $hits = (int)$counter['hits'] + 1;
            $db->execute("UPDATE $windows SET started=?,hits=? WHERE bucket=?", [$start,$hits,$bucket]);
        }
        if ($manual || ($settings['enabled'] && $hits >= $recordLimit)) {
            $row = $db->fetch("SELECT id FROM $monitor WHERE udid=? AND identity=? ORDER BY id LIMIT 1 FOR UPDATE", [$udid,$identity]);
            if ($row) {
                $db->execute("UPDATE $monitor SET count=count+1,last_time=? WHERE id=?", [$now,$row['id']]);
            } else {
                $db->insert('monitor', ['udid'=>$udid,'identity'=>$identity,'count'=>1,'add_time'=>$now,'last_time'=>$now]);
            }
        }
        if (!$manual && $settings['auto_block'] && $blockLimit && $hits === $blockLimit) {
            xgpMonitorBlock($db,$udid,"自动拉黑：{$identity}（10 分钟 {$hits} 次，限 1 小时）",true);
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->getPdo()->inTransaction()) $db->rollback();
        throw $e;
    }
    if (random_int(1,100) === 1) xgpMonitorCleanup($db,$settings['retention']);
}

function xgpMonitorEvent($db, $udid, string $identity): void {
    if (!xgpMonitorValidUdid($udid) || !in_array($identity, xgpMonitorIdentities(), true)) return;
    try {
        xgpMonitorWrite($db, strtoupper($udid), $identity);
    } catch (Throwable $e) {
        error_log('Monitoring unavailable. Check the admin monitoring page.');
    }
}

function xgpMonitorReports($db): void {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') return;
    $body = json_decode((string)file_get_contents('php://input', false, null, 0, 4096), true);
    $value = $body['value'] ?? null;
    if (!is_string($value) || strlen($value)>128) return;
    $report = base64_decode($value,true);
    if ($report === false) return;
    $pair = explode('|',$report);
    if (count($pair)>2) return;
    xgpMonitorEvent($db, $pair[0], '添加者');
    xgpMonitorEvent($db, $pair[1] ?? '', '破解者');
}
