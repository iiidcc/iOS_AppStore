<?php
// Custom extension for the XooUooX/iOS_AppStore platform; not part of the upstream base.

// Helpers for the authenticated application list. This file has no HTTP actions.
require_once __DIR__ . '/class.app.php';

final class XgpBulkInput extends RuntimeException {}

function xgpBulkEsc($s) {
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function xgpBulkToken() {
    if (!isset($_SESSION['xgp_bulk_csrf']) || !is_string($_SESSION['xgp_bulk_csrf'])) {
        $_SESSION['xgp_bulk_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['xgp_bulk_csrf'];
}

function xgpBulkCheckCsrf($post) {
    if (!is_string($post['bulk_csrf'] ?? null) || !hash_equals(xgpBulkToken(), $post['bulk_csrf'])) {
        throw new XgpBulkInput('会话校验失败，请刷新应用列表后重试。');
    }
}

function xgpBulkRemember($bucket, $value) {
    foreach ($_SESSION[$bucket] ?? [] as $key => $entry) {
        if ($entry['expires'] < time()) unset($_SESSION[$bucket][$key]);
    }
    if (!isset($_SESSION[$bucket])) $_SESSION[$bucket] = [];
    while (count($_SESSION[$bucket]) >= 16) array_shift($_SESSION[$bucket]);
    $key = bin2hex(random_bytes(20));
    $value['expires'] = time() + 1800;
    $_SESSION[$bucket][$key] = $value;
    return $key;
}

function xgpBulkSaved($bucket, $key) {
    if (!is_string($key) || !preg_match('/^[0-9a-f]{40}$/D', $key)) return null;
    $value = $_SESSION[$bucket][$key] ?? null;
    if (!$value || $value['expires'] < time()) return null;
    return $value;
}

function xgpBulkScope($rows, $query) {
    $allowed = [];
    foreach ($rows as $row) $allowed[(int)$row['id']] = (string)$row['name'];
    $params = [];
    foreach (['page','type','status','keyword'] as $key) {
        if (isset($query[$key]) && is_scalar($query[$key]) && (string)$query[$key] !== '') {
            $params[$key] = (string)$query[$key];
        }
    }
    $path = 'apps.php' . ($params ? '?' . http_build_query($params) : '');
    return xgpBulkRemember('xgp_bulk_pages', ['allowed' => $allowed, 'path' => $path]);
}

function xgpBulkSelection($input, $allowed) {
    if (!is_array($input) || !$input || count($input) > 20) throw new XgpBulkInput('请先在当前页勾选 1 至 20 个应用。');
    $selected = [];
    foreach ($input as $id) {
        if (!is_string($id) || !preg_match('/^[1-9][0-9]{0,9}$/D', $id) || (string)(int)$id !== $id ||
            !array_key_exists((int)$id, $allowed) || isset($selected[(int)$id])) {
            throw new XgpBulkInput('所选记录与当前页不一致，请刷新后重新选择。');
        }
        $selected[(int)$id] = $allowed[(int)$id];
    }
    ksort($selected, SORT_NUMERIC);
    return $selected;
}

function xgpBulkExecute(PDO $pdo, $prefix, $operation, array $selected, $engine = null, $legacyConfirmed = false) {
    if (!preg_match('/^[a-zA-Z0-9_]*$/D', $prefix) || !in_array($operation, ['hide','enable','delete'], true) ||
        !$selected || count($selected) > 20 || $pdo->inTransaction()) throw new LogicException('Invalid bulk request');
    $ids = array_keys($selected);
    foreach ($ids as $id) if (!is_int($id) || $id < 1) throw new LogicException('Invalid selection');
    $table = $prefix . 'category';
    $in = implode(',', array_fill(0, count($ids), '?'));
    $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    $lock = null;
    try {
        if ($mysql) {
            $engineCheck = $pdo->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
            $engineCheck->execute([$table]);
            if (strtoupper((string)$engineCheck->fetchColumn()) !== 'INNODB') throw new XgpBulkInput('应用表不支持本次原子批量操作。未修改任何记录。');
            $database = $pdo->query('SELECT DATABASE()')->fetchColumn();
            if (!$database) throw new RuntimeException('No selected database');
            $candidate = 'alt-stateless:' . substr(hash('sha256', $database . ':' . $prefix), 0, 48);
            $stmt = $pdo->prepare('SELECT GET_LOCK(?, 5)');
            $stmt->execute([$candidate]);
            if ((int)$stmt->fetchColumn() !== 1) throw new XgpBulkInput('应用正在同步，未执行操作，请稍后重试。');
            $lock = $candidate;
        }
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("SELECT id,name FROM `$table` WHERE id IN ($in) ORDER BY id" . ($mysql ? ' FOR UPDATE' : ''));
        $stmt->execute($ids);
        $actual = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
        if (count($selected) !== count($actual)) throw new XgpBulkInput('所选记录已发生变化，本次没有修改，请刷新列表。');
        foreach ($selected as $id => $name) {
            if (!isset($actual[$id]) || (string)$actual[$id] !== $name) throw new XgpBulkInput('应用名称已变化，本次没有修改，请重新核对。');
        }
        if ($operation === 'delete') {
            if ($engine === null) throw new RuntimeException('Subscription state unavailable');
            if ($engine->isManaged()) {
                $engine->markDeletedInTransaction($ids);
            } elseif (!$legacyConfirmed) {
                throw new XgpBulkInput('旧全量同步尚未切换，请先确认上游应用可能重新导入。未删除。');
            }
            $stmt = $pdo->prepare("DELETE FROM `$table` WHERE id IN ($in)");
            $stmt->execute($ids);
            if ($stmt->rowCount() !== count($ids)) throw new RuntimeException('Partial delete');
        } else {
            $stmt = $pdo->prepare("UPDATE `$table` SET status=? WHERE id IN ($in)");
            $stmt->execute(array_merge([$operation === 'hide' ? 'hidden' : 'normal'], $ids));
        }
        App::clearAutoHidden($pdo, $prefix, $ids);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    } finally {
        if ($lock !== null) {
            try { $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]); }
            catch (Throwable $e) { error_log('Application bulk lock release failed; it will expire on disconnect.'); }
        }
    }
}

function xgpBulkEngine($pdo, $prefix) {
    require_once __DIR__.'/../alt-sync/SubscriptionEngine.php';
    return new XgpSubscriptionEngine($pdo, $prefix);
}

function xgpBulkHandlePost($post) {
    $returnPath = 'apps.php';
    try {
        xgpBulkCheckCsrf($post);
        $op = $post['bulk_op'] ?? null;
        if (!is_string($op) || !in_array($op, ['hide','enable','prepare_delete','confirm_delete'], true)) {
            throw new XgpBulkInput('未知操作，未更改应用。');
        }
        if ($op === 'confirm_delete') {
            $pending = xgpBulkSaved('xgp_bulk_deletions', $post['bulk_ticket'] ?? '');
            if (!$pending) throw new XgpBulkInput('删除确认已失效，请重新选择应用。');
            unset($_SESSION['xgp_bulk_deletions'][$post['bulk_ticket']]);
            $selected = $pending['selected'];
            $returnPath = $pending['path'];
        } else {
            $scope = xgpBulkSaved('xgp_bulk_pages', $post['bulk_scope'] ?? '');
            if (!$scope) throw new XgpBulkInput('页面已过期，请刷新后重新选择。');
            $returnPath = $scope['path'];
            $selected = xgpBulkSelection($post['bulk_ids'] ?? null, $scope['allowed']);
        }
        $db = Database::getInstance();
        $pdo = $db->getPdo();
        $prefix = $db->getTable('');
        $engine = null;
        if ($op === 'prepare_delete' || $op === 'confirm_delete') $engine = xgpBulkEngine($pdo, $prefix);
        if ($op === 'prepare_delete') {
            $ticket = xgpBulkRemember('xgp_bulk_deletions', ['path'=>$returnPath, 'selected'=>$selected, 'managed'=>$engine->isManaged()]);
            header('Location: '.$returnPath.(strpos($returnPath, '?') === false ? '?' : '&').'bulk_review='.$ticket.'#bulk-delete-review', true, 303);
            exit;
        }
        $op = $op === 'confirm_delete' ? 'delete' : $op;
        xgpBulkExecute($pdo, $prefix, $op, $selected, $engine, ($post['bulk_legacy_confirm'] ?? '') === '1');
        $label = ['hide'=>'禁用','enable'=>'启用','delete'=>'删除'][$op];
        $message = '已完成'.$label.'，共 '.count($selected).' 个所选应用。';
        try { logOperation('应用'.$label, '选中 ID: '.implode(',', array_keys($selected))); }
        catch (Throwable $e) {error_log('Failed to log application bulk operation');}
        redirectAfterPost($returnPath, $message, 'success');
    } catch (XgpBulkInput $e) {
        redirectAfterPost($returnPath, $e->getMessage(), 'danger');
    } catch (Throwable $e) {
        error_log('Application bulk operation failed: '.get_class($e));
        redirectAfterPost($returnPath, '操作未完成。请检查订阅模块和数据库后重试。', 'danger');
    }
    exit;
}
