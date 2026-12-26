<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/normalize.php';
require_once __DIR__ . '/StatelessSync.php';
require_once __DIR__ . '/SubscriptionEngine.php';

/** Fetch only the source JSON; do not fetch icons, IPA files or other sources. */
function alt_nh_fetch(array $config): array
{
    require_once __DIR__.'/SubscriptionFetch.php';
    return xgpFetchFeed((string)$config['source_url']);
}

/** Only process-local storage: deliberately never opens or writes a session file. */
class AltNoHistorySession implements SessionHandlerInterface
{
    private $data = [];
    public function open($path, $name): bool { return true; }
    public function close(): bool { $this->data = []; return true; }
    public function read($id): string { return $this->data[$id] ?? ''; }
    public function write($id, $data): bool { $this->data[$id] = $data; return true; }
    public function destroy($id): bool { unset($this->data[$id]); return true; }
    public function gc($maxLifetime): int { return 0; }
}

/** The original site config starts a session; keep it in process memory, not session files. */
function alt_nh_memory_session(): void
{
    if (session_status() !== PHP_SESSION_NONE) {
        throw new RuntimeException('CLI session already started; use the supplied run.sh launcher');
    }
    $registered = session_set_save_handler(new AltNoHistorySession(), true);
    if (!$registered || !session_start(['use_cookies' => 0, 'cache_limiter' => ''])) {
        throw new RuntimeException('Could not start the in-memory CLI session');
    }
}

function alt_nh_connect(array $config): PDO
{
    $root = realpath($config['site_root']);
    if ($root === false || !is_file($root . '/config.php') || !is_file($root . '/includes/class.database.php')) {
        throw new RuntimeException('Upload alt-sync beside the website config.php; website configuration was not found');
    }
    $_SERVER['HTTP_HOST'] = (string)$config['site_host'];
    $_SERVER['HTTPS'] = 'on';
    $_SERVER['SERVER_PORT'] = 443;
    if (!defined('IN_SYSTEM')) define('IN_SYSTEM', true);
    $level = ob_get_level();
    ob_start();
    try {
        alt_nh_memory_session();
        require_once $root . '/config.php';
        require_once $root . '/includes/class.database.php';
        $pdo = Database::getInstance()->getPdo();
    } finally {
        if (session_status() === PHP_SESSION_ACTIVE) session_abort();
        while (ob_get_level() > $level) ob_end_clean();
    }
    if (!$pdo instanceof PDO || $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
        throw new RuntimeException('Production sync requires the website PDO MySQL connection');
    }
    return $pdo;
}

function alt_nh_emit(array $data): void
{
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
}

function alt_nh_main(array $args): int
{
    $flags = array_slice($args, 1);
    foreach ($flags as $flag) {
        if (!in_array($flag, ['--check', '--preview', '--verbose', '--help'], true)) {
            throw new RuntimeException('Unknown argument: ' . $flag);
        }
    }
    if (in_array('--help', $flags, true)) {
        echo "Usage: sh run.sh [--check | --preview] [--verbose]\n";
        echo "Default: sync enabled subscriptions if initialized; otherwise use the legacy configuration.\n";
        echo "--check: validate the configured legacy feed without a database; if unset, do not fetch.\n";
        echo "--preview: in managed mode show chosen counts without fetching/writes; legacy mode compares local data.\n";
        echo "--verbose: print one result summary, without saving it to a file.\n";
        return 0;
    }
    $check = in_array('--check', $flags, true);
    $preview = in_array('--preview', $flags, true);
    $verbose = in_array('--verbose', $flags, true);
    if ($check && $preview) throw new RuntimeException('--check and --preview are mutually exclusive');
    $config = require __DIR__ . '/sync-config.php';
    if (!is_array($config)) throw new RuntimeException('Invalid sync-config.php');
    if (!in_array((string)$config['new_app_type'], ['default', '1', '2', '3', '4', '5'], true) ||
        !in_array((string)$config['new_app_lock'], ['0', '1'], true) ||
        !in_array((string)$config['new_app_status'], ['normal', 'hidden'], true)) {
        throw new RuntimeException('Invalid new-application defaults');
    }
    // --check retains the original offline-database contract and validates only the legacy configured URL.
    if ($check && empty($config['source_url'])) { alt_nh_emit(['mode'=>'check', 'legacy_source_configured'=>false,'network_requested'=>false]); return 0; }
    if ($check) {
        $normalized=alt_normalize(alt_nh_fetch($config), $config['source_url']);
        alt_nh_emit(['mode'=>'check_legacy_url','apps'=>count($normalized['apps']), 'warnings'=>$normalized['warnings'], 'database_connected'=>false]);
        return 0;
    }
    $pdo=alt_nh_connect($config);
    $prefix=defined('DB_PREFIX')?(string)DB_PREFIX:'';
    $subscriptions=new XgpSubscriptionEngine($pdo,$prefix);
    $refresh=static function()use($subscriptions,$config,$pdo,$verbose,$preview):int{
        return alt_nh_refresh($subscriptions,$config,$pdo,$verbose,$preview);
    };
    if($preview)return $refresh();
    $code=$subscriptions->scheduledSync($refresh);
    if($code===null){
        alt_nh_emit(['mode'=>'busy_skip','reason'=>'上一轮同步仍在运行']);
        return 0;
    }
    return $code;
}

function alt_nh_refresh(XgpSubscriptionEngine $subscriptions,array $config,PDO $pdo,bool $verbose,bool $preview):int
{
    // Recheck mode under the SAME named lock used by install and old jobs. An in-flight
    // legacy pass must finish before activation; after that, no path falls back to full import.
    $legacyResult=$subscriptions->locked(function()use($subscriptions,$config,$pdo,$verbose,$preview){
        if($subscriptions->installed()) return null;
        if(empty($config['source_url'])) { if($verbose||$preview)alt_nh_emit(['mode'=>'inactive']); return 0; }
        $normalized=alt_normalize(alt_nh_fetch($config),$config['source_url']);
        $engine = new AltStatelessSync($pdo, defined('DB_PREFIX') ? (string)DB_PREFIX : '', $config);
        $summary = $engine->sync($normalized['apps'], !$preview);
        $summary['upstream_warnings'] = count($normalized['warnings']);
        if ($verbose || $preview) alt_nh_emit($summary);
        if ($summary['conflicts'] > 0) {
            $effect = $preview ? 'Preview only; no application changes applied.' : 'Other valid changes may have committed.';
            file_put_contents('php://stderr', 'ALT_SYNC_PARTIAL: ' . $summary['conflicts'] . ' identity conflict(s) skipped. ' . $effect . " Use --preview --verbose to inspect.\n");
            return 2;
        }
        return 0;
    });
    if($legacyResult!==null)return $legacyResult;
    $reports=[]; $errors=0; $refreshed=[];
    foreach($subscriptions->sources() as $s) {
        if(!$s['enabled'])continue;
        if($preview){
            $reports[]=['source_id'=>(int)$s['id'],'mode'=>'configured_selection_only',
              'subscribed'=>$subscriptions->items((int)$s['id'],'subscribed','',1,1)['total'],
              'policy'=>$s['policy']];
            continue;
        }
        try{
            $info=$subscriptions->refresh((int)$s['id']);
            $refreshed[]=(int)$s['id'];
            $reports[]=['source_id'=>(int)$s['id']]+$info;
            if($info['conflicts'])$errors++;
        }catch(Throwable $err){$reports[]=['source_id'=>(int)$s['id'],'error'=>true]; $errors++;}
        XgpSubscriptionEngine::releaseIdleMemory();
    }
    // Aggregate once after all sources. Preview never performs health requests or writes.
    if(!$preview && $subscriptions->multiSettings()['enabled']){
        try{$subscriptions->queueMultiSources($refreshed);}
        catch(Throwable $err){$reports[]=['mode'=>'queue','error'=>true];$errors++;}
        XgpSubscriptionEngine::releaseIdleMemory();
        $aggregate=$subscriptions->runMulti();
        $reports[]=['mode'=>'multi']+$aggregate;
        $subscriptions->multiNotify($aggregate,$errors,static function($recipient,$subject,$body,?array $stats=null){
            require_once dirname(__DIR__).'/includes/xgp-mail.php';
            $db=Database::getInstance();
            if(!xgpMailEnabled($db))throw new RuntimeException('Mail not enabled');
            // A presentation failure must not suppress the original text alert.
            // Submit to SMTP once, never retry an uncertain delivery as plain text.
            $html=null;
            if($stats!==null){
                try{
                    require_once dirname(__DIR__).'/includes/xgp-mail-digest.php';
                    $message=xgpMailDigest(xgpMailBrand($db),$stats);
                    $subject=$message['subject'];
                    $body=$message['body'];
                    $html=$message['html'];
                }catch(Throwable $e){ /* use the original subject and counts */ }
            }
            xgpSmtpSend(xgpMailSettings($db),$recipient,$subject,$body,$html);
        });
        if($aggregate['conflicts'])$errors++;
    }
    if($verbose||$preview)alt_nh_emit(['mode'=>$preview?'managed_selection_preview_no_fetch':'managed','sources'=>$reports]);
    if($errors){
        file_put_contents('php://stderr',"ALT_SYNC_PARTIAL: Some subscribed sources could not be applied. See subscription management for source details.\n");
        return 2;
    }
    return 0;
}

if (defined('ALT_STATELESS_LIBRARY_ONLY') && ALT_STATELESS_LIBRARY_ONLY === true) return;

ini_set('display_errors', '0');
ini_set('log_errors', '0');
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);
set_error_handler(function ($severity, $message, $file, $line) {
    if (!(error_reporting() & $severity)) return false;
    throw new ErrorException($message, 0, $severity, $file, $line);
});
try {
    exit(alt_nh_main($argv));
} catch (Throwable $error) {
    $message = $error->getMessage();
    if ($error instanceof PDOException || strpos($message, 'SQLSTATE[') !== false) {
        $message = 'Database operation failed. Check database settings, PHP CLI MySQL socket, table engine and permissions; active sync transactions are rolled back.';
    }
    file_put_contents('php://stderr', 'ALT_SYNC_ERROR: ' . preg_replace('/[\r\n]+/', ' ', $message) . "\n");
    exit(1);
}
