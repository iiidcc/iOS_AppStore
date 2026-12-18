<?php
declare(strict_types=1);
// Intentionally no config.php, database bootstrap, HTTP or session.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$action = $argv[1] ?? '';
$installed = basename(__DIR__) === 'alt-sync';
if (!in_array($action, ['--status', '--restore'], true) || $argc > 3) {
    fwrite(STDERR, "php recover-update.php --status|--restore ".($installed ? "[--work=/absolute/work]" : "--root=/absolute/site")."\n");
    exit(2);
}

$lock = null;
$code = 0;
try {
    if ($installed) {
        $root = realpath(dirname(__DIR__));
        require_once $root.'/includes/xgp-update-files.php';
        $work = XgpUpdateFiles::defaultWork($root);
        if (isset($argv[2])) {
            if (!str_starts_with($argv[2], '--work=')) throw new RuntimeException('自定义目录请使用 --work=绝对路径。');
            $work = substr($argv[2], 7);
        }
    } else {
        if (basename(dirname(__DIR__)) !== 'backups' || !preg_match('/\A[0-9a-f]{32}\z/', basename(__DIR__))
            || !str_starts_with($argv[2] ?? '', '--root=')) {
            throw new RuntimeException('从备份目录恢复时请指定 --root=网站绝对路径。');
        }
        $root = substr($argv[2], 7);
        $work = dirname(__DIR__, 2);
        require_once __DIR__.'/xgp-update-files.php';
    }
    $engine = new XgpUpdateFiles($root, $work);
    $path = $work.'/update.lock';
    $s = @lstat($path);
    if (is_link($path) || ($s && (($s['mode'] & 0170000) !== 0100000 || $s['nlink'] !== 1))) {
        throw new RuntimeException('更新锁无效。');
    }
    $lock = @fopen($path, 'c+b');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) throw new RuntimeException('更新正在进行或无法加锁。');
    if ($action === '--restore') {
        $engine->rollback();
        fwrite(STDOUT, "已恢复并校验，未操作配置或数据库。\n");
    }
    fwrite(STDOUT, json_encode($engine->status(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n");
} catch (Throwable $e) {
    fwrite(STDERR, '恢复工具：'.$e->getMessage()."\n");
    $code = 1;
} finally {
    if (is_resource($lock)) { flock($lock, LOCK_UN); fclose($lock); }
}
exit($code);
