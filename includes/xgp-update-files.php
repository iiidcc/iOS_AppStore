<?php
declare(strict_types=1);

/**
 * File-only transaction engine. Caller holds the exclusive work/update.lock.
 * No database bootstrap or network: the emergency CLI also uses this class.
 * A journal points only at complete, checksummed snapshots, never at staging.
 */
final class XgpUpdateFiles
{
    private string $root;
    private string $work;
    private string $store;
    private const VERSION = 'version.txt';
    private const WINDOWS = PHP_OS_FAMILY === 'Windows';

    public function __construct(string $root, string $work)
    {
        $this->root = self::directory($root);
        $this->work = self::directory($work);
        if (self::inside($this->work, $this->root) || self::inside($this->root, $this->work)) {
            throw new RuntimeException('更新工作目录必须与网站目录分离。');
        }
        $this->store = $this->work.'/backups';
    }

    /** A root-provisioned, site-specific trial workspace. Never create it under shared /tmp automatically. */
    public static function defaultWork(string $root): string
    {
        $name = '/.xgp-update-'.substr(hash('sha256', $root), 0, 16);
        $normal = dirname($root).$name;
        if (PHP_OS_FAMILY !== 'Linux') return $normal;
        $trial = '/tmp'.$name;
        $dir = $trial.'/work';
        $parent = @lstat($trial);
        if (!$parent || ($parent['mode'] & 0177777) !== 0040711 || $parent['uid'] !== 0
            || @realpath($trial) !== $trial) return $normal;
        $work = @lstat($dir);
        $owner = @fileowner($root.'/admin/updates.php');
        if (!$work || $owner === false || ($work['mode'] & 0177777) !== 0040700
            || $work['uid'] !== $owner || @realpath($dir) !== $dir) return $normal;
        return $dir;
    }

    public static function allowed(string $relative): bool
    {
        if ($relative === self::VERSION || $relative === 'includes/xgp-update-inventory.json'
            || $relative === 'alt-sync/run.sh' || $relative === 'appstore/index.php'
            || $relative === 'admin/assets/admin.css' || $relative === 'includes/class.database.php') return true;

        // Only known code directories; no hidden files, backup suffixes, ADS or aliases.
        if (strlen($relative) > 180 || !preg_match(
            '~\A(?:(?:admin/|includes/|alt-sync/)?(?:class\.)?[A-Za-z][A-Za-z0-9_-]*\.php'
            .'|(?:admin/)?assets/(?:css/[A-Za-z][A-Za-z0-9_-]*(?:\.min)?\.css'
            .'|js/[A-Za-z][A-Za-z0-9_-]*(?:\.min)?\.js))\z~D', $relative)) return false;
        $base = basename($relative);
        if (preg_match('/\A(?:con|prn|aux|nul|com[0-9]|lpt[0-9])\./i', $base)) return false;
        if (preg_match('/(?:config|install|credential|password|secret|privatekey|private[-_]key|backup|database|passwd)/i', $base)) return false;
        return !preg_match('/(?:^|[-_.])(?:env|key|db|data|local|private|cache|dump|token|authkey|session|log|setup|lock)(?:[-_.]|$)/i', $base);
    }

    private static function key(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        return self::WINDOWS ? strtolower($path) : $path;
    }

    private static function inside(string $path, string $base): bool
    {
        return str_starts_with(self::key($path).'/', self::key($base).'/');
    }

    private static function directory(string $path): string
    {
        clearstatcache(true);
        $path = rtrim($path, '/\\');
        if (!preg_match('~\A(?:/[^/]|[A-Za-z]:[/\\\\])~', $path) || str_contains($path, "\0")
            || (!self::WINDOWS && str_contains($path, '\\'))) {
            throw new RuntimeException('更新目录必须为本机绝对路径。');
        }
        $real = realpath($path);
        if ($real === false || !is_dir($real) || is_link($path) || self::key($path) !== self::key($real)) {
            throw new RuntimeException('更新目录不存在或含链接。');
        }
        return str_replace('\\', '/', $real);
    }

    /** lstat distinguishes a dangling symlink from a missing file. */
    private static function statPath(string $path): ?array
    {
        clearstatcache(true);
        $s = @lstat($path);
        if (is_link($path)) throw new RuntimeException('不能更新包含链接的路径。');
        if ($s === false) {
            if (file_exists($path)) throw new RuntimeException('无法核对文件属性。');
            return null;
        }
        $real = realpath($path);
        if ($real === false || self::key($real) !== self::key($path)) throw new RuntimeException('文件路径已变化。');
        return $s;
    }

    private static function file(string $path): ?array
    {
        $s = self::statPath($path);
        if (!$s) return null;
        if (($s['mode'] & 0170000) !== 0100000 || $s['nlink'] !== 1 || ($s['mode'] & 07000)) {
            throw new RuntimeException('仅允许更新普通、非链接文件。');
        }
        $hash = hash_file('sha256', $path);
        if ($hash === false) throw new RuntimeException('读取更新文件失败。');
        return ['hash'=>$hash, 'mode'=>$s['mode'] & 0777, 'uid'=>$s['uid'], 'gid'=>$s['gid']];
    }

    /** All allowed directories already exist in a clean installation. Never create site directories. */
    private static function path(string $base, string $relative): string
    {
        if (!self::allowed($relative)) throw new RuntimeException('清单含不允许更新的路径。');
        $dir = self::directory($base);
        $parts = explode('/', $relative);
        $file = array_pop($parts);
        foreach ($parts as $part) $dir = self::directory($dir.'/'.$part);
        return $dir.'/'.$file;
    }

    private static function digest($hash): bool
    {
        return is_string($hash) && preg_match('/\A[0-9a-f]{64}\z/', $hash) === 1;
    }

    private static function paths(array $old, array $new): array
    {
        $seen = [];
        foreach ([$old, $new] as $list) {
            if (count($list) > 2048) throw new RuntimeException('更新清单超出限制。');
            foreach ($list as $p=>$hash) {
                if (!is_string($p) || !self::allowed($p) || !self::digest($hash)) {
                    throw new RuntimeException('更新清单的路径或摘要无效。');
                }
                if (($seen[strtolower($p)] ?? $p) !== $p) throw new RuntimeException('更新清单存在重名文件。');
                $seen[strtolower($p)] = $p;
            }
        }
        $all = array_values($seen);
        sort($all, SORT_STRING);
        return $all;
    }

    public function plan(array $old, array $new): array
    {
        $out = ['add'=>[], 'change'=>[], 'remove'=>[], 'conflict'=>[]];
        foreach (self::paths($old, $new) as $p) {
            $before = $old[$p] ?? null;
            $after = $new[$p] ?? null;
            $actual = self::file(self::path($this->root, $p))['hash'] ?? null;
            // An unchanged vendor file may intentionally differ on this site.
            if ($before === $after || $after === $actual) continue;
            if ($actual !== $before) $kind = 'conflict';
            elseif ($after === null) $kind = 'remove';
            elseif ($before === null) $kind = 'add';
            else $kind = 'change';
            $out[$kind][] = $p;
        }
        return $out;
    }

    private static function json(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";
    }

    private static function read(string $file): array
    {
        if (!self::file($file) || filesize($file) > 2097152) throw new RuntimeException('更新记录缺失或过大。');
        $value = json_decode((string)file_get_contents($file), true, 12, JSON_THROW_ON_ERROR);
        if (!is_array($value)) throw new RuntimeException('更新记录无效。');
        return $value;
    }

    private static function createDir(string $path): void
    {
        if (!mkdir($path, 0700) || self::directory($path) !== $path) throw new RuntimeException('创建更新备份目录失败。');
    }

    private static function writeFile(string $dest, string $content, int $mode): void
    {
        $fd = fopen($dest, 'xb');
        if (!$fd) throw new RuntimeException('不能创建更新临时文件。');
        try {
            if (!chmod($dest, $mode) || fwrite($fd, $content) !== strlen($content) || !fflush($fd)
                || (function_exists('fsync') && !fsync($fd))) throw new RuntimeException('写入更新记录失败。');
        } finally { fclose($fd); }
    }

    /** Move only complete files into view, never truncate a live file. */
    private static function copyFile(string $src, string $dest, string $expected, ?array $attrs = null): void
    {
        if ((self::file($src)['hash'] ?? null) !== $expected) throw new RuntimeException('文件内容与更新记录不符。');
        $in = fopen($src, 'rb');
        if (!$in) throw new RuntimeException('无法打开备份或更新文件。');
        try {
            $out = fopen($dest, 'xb');
            if (!$out) throw new RuntimeException('无法创建备份或更新文件。');
            try {
                if (!chmod($dest, 0600) || stream_copy_to_stream($in, $out) === false || !fflush($out)) {
                    throw new RuntimeException('更新文件复制失败。');
                }
                if ($attrs !== null) {
                    $s = fstat($out);
                    if (!self::WINDOWS && isset($attrs['uid']) && (
                        ($s['uid'] !== $attrs['uid'] && !chown($dest, $attrs['uid']))
                        || ($s['gid'] !== $attrs['gid'] && !chgrp($dest, $attrs['gid']))
                    )) throw new RuntimeException('不能保留原文件属主或属组。');
                    if (!chmod($dest, $attrs['mode'])) throw new RuntimeException('不能保留原文件权限。');
                }
                if (function_exists('fsync') && !fsync($out)) throw new RuntimeException('更新文件写入未完成。');
            } finally { fclose($out); }
        } finally { fclose($in); }
        if ((self::file($dest)['hash'] ?? null) !== $expected) throw new RuntimeException('更新文件写入校验失败。');
    }

    private function state(): array
    {
        self::directory($this->work);
        $empty = ['format'=>1, 'site'=>$this->root, 'pending'=>null, 'rollback'=>null, 'retired'=>[]];
        if (self::statPath($this->store) === null) return $empty;
        self::directory($this->store);
        $journal = $this->store.'/state.json';
        if (self::statPath($journal) === null) return $empty;
        $s = self::read($journal);
        if (array_keys($s) !== array_keys($empty) || $s['format'] !== 1 || $s['site'] !== $this->root || !is_array($s['retired'])) {
            throw new RuntimeException('更新记录与当前站点不符。');
        }
        $seen = [];
        foreach ([$s['pending'], $s['rollback'], ...array_values($s['retired'])] as $ref) {
            if ($ref === null) continue;
            if (!is_array($ref) || !is_string($ref['id'] ?? null) || !preg_match('/\A[a-f0-9]{32}\z/', $ref['id'])
                || isset($seen[$ref['id']]) || !self::digest($ref['sha256'] ?? null)) throw new RuntimeException('更新批次标识无效。');
            $seen[$ref['id']] = true;
        }
        return $s;
    }

    private function commit(array $state): void
    {
        self::directory($this->store);
        $tmp = $this->store.'/.journal-'.bin2hex(random_bytes(12));
        try {
            self::writeFile($tmp, self::json($state), 0600);
            if (!rename($tmp, $this->store.'/state.json')) throw new RuntimeException('更新状态写入失败。');
        } finally {
            if (is_file($tmp) && !is_link($tmp)) @unlink($tmp);
        }
    }

    private static function version($version): bool
    {
        return is_string($version) && preg_match('/\A(?:0|[1-9]\d{0,8})(?:\.(?:0|[1-9]\d{0,8})){2}\z/', $version) === 1;
    }

    private function manifest(array $ref, bool $verifyCopies = true): array
    {
        $dir = self::directory($this->store.'/'.$ref['id']);
        $file = $dir.'/manifest.json';
        if ((self::file($file)['hash'] ?? null) !== $ref['sha256']) throw new RuntimeException('备份清单校验失败。');
        $m = self::read($file);
        if (($m['format'] ?? null) !== 1 || ($m['site'] ?? null) !== $this->root || ($m['id'] ?? null) !== $ref['id']
            || !is_int($m['at'] ?? null) || !self::version($m['from'] ?? null) || !self::version($m['to'] ?? null)
            || !is_array($m['entries'] ?? null) || !isset($m['entries'][self::VERSION])
            || !is_array($m['tools'] ?? null) || array_keys($m['tools']) !== ['recover-update.php', 'xgp-update-files.php']) {
            throw new RuntimeException('当前备份不属于此站点或格式不正确。');
        }
        $seen = [];
        foreach ($m['entries'] as $path=>$entry) {
            if (!is_string($path) || !self::allowed($path) || isset($seen[strtolower($path)]) || !is_array($entry)
                || !array_key_exists('old', $entry) || !array_key_exists('new', $entry)
                || ($entry['new'] !== null && !self::digest($entry['new']))
                || ($entry['old'] === null && $entry['new'] === null)) throw new RuntimeException('备份文件清单无效。');
            $seen[strtolower($path)] = true;
            $old = $entry['old'];
            if ($old === null) continue;
            if (!is_array($old) || !self::digest($old['hash'] ?? null) || !is_int($old['mode'] ?? null)
                || ($old['mode'] & ~0777) !== 0 || !is_int($old['uid'] ?? null) || !is_int($old['gid'] ?? null)) {
                throw new RuntimeException('备份文件属性无效。');
            }
            if ($verifyCopies && (self::file($dir.'/'.hash('sha256', $path))['hash'] ?? null) !== $old['hash']) {
                throw new RuntimeException('备份原件校验失败，未覆盖网站。');
            }
        }
        foreach ($m['tools'] as $name=>$hash) {
            if (!self::digest($hash) || ($verifyCopies && (self::file($dir.'/'.$name)['hash'] ?? null) !== $hash)) {
                throw new RuntimeException('备份恢复工具校验失败。');
            }
        }
        return $m;
    }

    public function status(): array
    {
        $s = $this->state();
        $out = ['pending'=>$s['pending'] !== null, 'rollback'=>null];
        if ($s['rollback']) {
            $m = $this->manifest($s['rollback'], false);
            $out['rollback'] = ['from'=>$m['from'], 'to'=>$m['to'], 'at'=>$m['at']];
        }
        return $out;
    }

    /** Publish the journal pointer only after verifying every original and both recovery files. */
    private function snapshot(array $old, array $new, array $plan, string $stage): array
    {
        $vp = self::path($this->root, self::VERSION);
        $target = self::path($stage, self::VERSION);
        if (!in_array(self::VERSION, $plan['change'], true) || filesize($vp) > 64 || filesize($target) > 64) {
            throw new RuntimeException('升级必须包含新的版本文件。');
        }
        $from = trim((string)file_get_contents($vp));
        $to = trim((string)file_get_contents($target));
        if (!self::version($from) || !self::version($to) || version_compare($to, $from, '<=')) {
            throw new RuntimeException('必须更新到更高的正式版本。');
        }
        if (!self::statPath($this->store)) self::createDir($this->store);
        self::directory($this->store);
        $id = bin2hex(random_bytes(16));
        $dir = $this->store.'/'.$id;
        self::createDir($dir);
        $m = ['format'=>1, 'id'=>$id, 'site'=>$this->root, 'at'=>time(), 'from'=>$from, 'to'=>$to, 'entries'=>[], 'tools'=>[]];
        $files = [];
        try {
            $paths = array_merge($plan['add'], $plan['change'], $plan['remove']);
            foreach ($paths as $path) {
                $source = self::path($this->root, $path);
                $attr = self::file($source);
                if (($attr['hash'] ?? null) !== ($old[$path] ?? null)) throw new RuntimeException('文件在备份前发生变化。');
                $m['entries'][$path] = ['old'=>$attr, 'new'=>$new[$path] ?? null];
                if ($attr) {
                    $files[] = $dest = $dir.'/'.hash('sha256', $path);
                    self::copyFile($source, $dest, $attr['hash']);
                }
            }
            // The fallback can run even if the new site cannot load any of its PHP files.
            foreach (['recover-update.php'=>dirname(__DIR__).'/alt-sync/recover-update.php',
                      'xgp-update-files.php'=>__FILE__] as $name=>$source) {
                $hash = self::file($source)['hash'] ?? null;
                if (!$hash) throw new RuntimeException('缺少独立恢复工具。');
                $m['tools'][$name] = $hash;
                $files[] = $dest = $dir.'/'.$name;
                self::copyFile($source, $dest, $hash);
            }
            $files[] = $dest = $dir.'/manifest.json';
            $data = self::json($m);
            self::writeFile($dest, $data, 0600);
            $ref = ['id'=>$id, 'sha256'=>hash('sha256', $data)];
            $this->manifest($ref);
            return $ref;
        } catch (Throwable $e) {
            // Only our private, uncommitted batch; no site files have been touched.
            foreach ($files as $file) if (is_file($file) && !is_link($file)) @unlink($file);
            @rmdir($dir);
            throw $e;
        }
    }

    /** Refuse a changed live file before the first write and again at the actual replacement. */
    private function verify(array $m, bool $restore, bool $allowEither = false): void
    {
        foreach ($m['entries'] as $path=>$entry) {
            $current = self::file(self::path($this->root, $path));
            $before = $entry['old']['hash'] ?? null;
            $after = $entry['new'];
            $hash = $current['hash'] ?? null;
            if ($hash !== ($restore ? $before : $after) && (!$allowEither || ($hash !== $before && $hash !== $after))) {
                throw new RuntimeException('文件已被改动或校验失败：'.$path);
            }
            if ($current && $entry['old'] && !self::WINDOWS && ($current['mode'] !== $entry['old']['mode']
                || $current['uid'] !== $entry['old']['uid'] || $current['gid'] !== $entry['old']['gid'])) {
                throw new RuntimeException('文件权限或属主已改变：'.$path);
            }
        }
    }

    private function install(array $m, ?string $stage): void
    {
        $restore = $stage === null;
        $entries = $m['entries'];
        if ($restore) $entries = array_reverse($entries, true);
        $version = $entries[self::VERSION];
        unset($entries[self::VERSION]);
        $entries[self::VERSION] = $version;
        foreach ($entries as $path=>$entry) {
            $old = $entry['old'];
            $before = $old['hash'] ?? null;
            $after = $entry['new'];
            $expected = $restore ? $after : $before;
            $wanted = $restore ? $before : $after;
            $dest = self::path($this->root, $path);
            $tmp = dirname($dest).'/.xgp-'.$m['id'].'-'.substr(hash('sha256', $path), 0, 16).'.tmp';
            // A killed process may have left one unfinished same-directory file.
            if (self::file($tmp) && (!$restore || !unlink($tmp))) throw new RuntimeException('临时文件未能清理。');
            $current = self::file($dest);
            if ($restore && ($current['hash'] ?? null) === $wanted) continue;
            if (($current['hash'] ?? null) !== $expected) throw new RuntimeException('操作期间文件已变化：'.$path);
            if ($wanted === null) {
                if (!unlink($dest)) throw new RuntimeException('不能移除文件：'.$path);
            } else {
                $source = $restore ? self::directory($this->store.'/'.$m['id']).'/'.hash('sha256', $path) : self::path($stage, $path);
                try {
                    self::copyFile($source, $tmp, $wanted, $old ?? ['mode'=>$path === 'alt-sync/run.sh' ? 0755 : 0644]);
                    if (self::path($this->root, $path) !== $dest || self::file($dest) !== $current || !rename($tmp, $dest)) {
                        throw new RuntimeException('文件替换失败：'.$path);
                    }
                } finally {
                    if (is_file($tmp) && !is_link($tmp)) @unlink($tmp);
                }
            }
            clearstatcache(true, $dest);
            if (str_ends_with($path, '.php') && function_exists('opcache_invalidate')) @opcache_invalidate($dest, true);
        }
        $this->verify($m, $restore);
    }

    /** No wildcard deletion: only previously journalled copies, after a successful commit. */
    private function retire(array $s): void
    {
        if (!$s['retired'] || $s['pending']) return;
        foreach ($s['retired'] as $i=>$ref) {
            try {
                $m = $this->manifest($ref);
                $dir = self::directory($this->store.'/'.$ref['id']);
                $names = array_keys($m['tools']);
                foreach ($m['entries'] as $path=>$entry) if ($entry['old']) $names[] = hash('sha256', $path);
                $names[] = 'manifest.json';
                $actual = array_values(array_diff(scandir($dir), ['.', '..']));
                if (array_diff($actual, $names) || array_diff($names, $actual)) continue;
                foreach ($names as $name) if (!unlink($dir.'/'.$name)) throw new RuntimeException('旧备份清理未完成。');
                if (rmdir($dir)) unset($s['retired'][$i]);
            } catch (Throwable $e) {
                // A foreign or damaged directory is never retried by scanning unknown paths.
                continue;
            }
        }
        $s['retired'] = array_values($s['retired']);
        $this->commit($s);
    }

    public function apply(array $old, array $new, string $staged, callable $health): void
    {
        $s = $this->state();
        if ($s['pending']) throw new RuntimeException('上次更新尚未完成，请先恢复。');
        if ($s['rollback']) $this->manifest($s['rollback']);
        $stage = self::directory($staged);
        if ($stage === $this->work || !self::inside($stage, $this->work) || self::inside($stage, $this->store)) {
            throw new RuntimeException('更新包目录不在指定工作区内。');
        }
        $plan = $this->plan($old, $new);
        if ($plan['conflict']) throw new RuntimeException('存在本地修改，未覆盖：'.implode('、', array_slice($plan['conflict'], 0, 5)));
        foreach (['includes/xgp-update-files.php', 'alt-sync/recover-update.php', 'includes/xgp-update-inventory.json'] as $protected) {
            if (isset($old[$protected]) && !isset($new[$protected])) throw new RuntimeException('不能移除更新恢复组件。');
        }
        foreach (array_merge($plan['add'], $plan['change']) as $path) {
            $hash = $new[$path];
            if ((self::file(self::path($stage, $path))['hash'] ?? null) !== $hash) throw new RuntimeException('待更新文件校验失败：'.$path);
        }
        $s['pending'] = $this->snapshot($old, $new, $plan, $stage);
        $m = $this->manifest($s['pending']);
        $this->verify($m, true);
        $this->commit($s);
        try {
            $this->install($m, $stage);
            if ($health() === false) throw new RuntimeException('站点健康检查失败。');
            $this->verify($m, false);
            $this->manifest($s['pending']);
            if ($s['rollback']) $s['retired'][] = $s['rollback'];
            $s['rollback'] = $s['pending'];
            $s['pending'] = null;
            $this->commit($s);
        } catch (Throwable $e) {
            try { $this->rollback(); }
            catch (Throwable $recovery) { throw new RuntimeException('更新中断且自动恢复未完成，请用独立恢复工具核对。', 0, $recovery); }
            throw new RuntimeException('更新失败，已恢复到更新前。', 0, $e);
        }
        // Cleanup is never allowed to roll back a verified version.
        try { $this->retire($s); } catch (Throwable $e) { error_log('XGP: 更新成功，旧备份清理记录待核对。'); }
    }

    public function rollback(): void
    {
        $s = $this->state();
        $ref = $s['pending'] ?? $s['rollback'];
        if (!$ref) throw new RuntimeException('没有可恢复的更新。');
        $m = $this->manifest($ref);
        $this->verify($m, false, $s['pending'] !== null);
        if (!$s['pending']) {
            // If this manual restore is interrupted, resume the same snapshot.
            $s['pending'] = $ref;
            $s['rollback'] = null;
            $this->commit($s);
        }
        $this->install($m, null);
        $s['pending'] = null;
        $s['retired'][] = $ref;
        $this->commit($s);
        // Retain the just-restored copy until the next verified update.
    }
}
