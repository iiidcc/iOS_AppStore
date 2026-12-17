<?php
declare(strict_types=1);

// No HTTP trigger or key-bearing URL. Only the installed site's CLI may enter.
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
ini_set('display_errors','0');
$root = dirname(__DIR__);
if (!is_file($root.'/install.lock') || !is_file($root.'/config.php')) {
    fwrite(STDERR,"Site is not installed.\n");
    exit(2);
}
define('IN_SYSTEM',true);
require_once $root.'/config.php';
require_once __DIR__.'/class.database.php';
require_once __DIR__.'/xgp-payment.php';

function paymentStopping(): bool
{
    $file = getenv('XGP_PAY_STOP_FILE');
    if (!$file) return false;
    clearstatcache(true,$file);
    return is_file($file);
}

function paymentPause(int $seconds): void
{
    for ($i=0; $i<$seconds && !paymentStopping(); ++$i) sleep(1);
}

function paymentGuardClaim($db,string $id): bool
{
    $table = $db->getTable('xgp_pay_watch');
    xgpPayEnsureWatch($db,'worker');
    $now = time();
    return xgpPaySql($db,"UPDATE $table SET owner_id=?,last_poll=?,lease_until=?
        WHERE watch_key='worker' AND (lease_until<=? OR owner_id=?)",[$id,$now,$now+15,$now,$id])->rowCount()===1;
}

function paymentGuardRelease($db,string $id): void
{
    $table = $db->getTable('xgp_pay_watch');
    xgpPaySql($db,"UPDATE $table SET owner_id='',lease_until=0 WHERE watch_key='worker' AND owner_id=?",[$id]);
}

function paymentDrain(): int
{
    // One private pipe from the supervisor. No credentials or checkout data in argv.
    $ids = trim((string)fgets(STDIN,68));
    if (!preg_match('/\A([0-9a-f]{32}):([0-9a-f]{32})\z/',$ids,$m)) return 2;
    [, $guard,$child] = $m;
    $db = Database::getInstance();
    $table = $db->getTable('xgp_pay_watch');
    $heartbeat = static function() use ($db,$table,$guard,$child): bool {
        static $last = 0;
        $now = time();
        if ($last===$now) return true;
        if (!xgpPaySql($db,"SELECT 1 FROM $table WHERE watch_key='worker' AND owner_id=? AND lease_until>?",
            [$guard,$now])->fetchColumn()) return false;
        $last = $now;
        return xgpPaySql($db,"UPDATE $table SET last_poll=?,lease_until=?
            WHERE watch_key='worker:child' AND owner_id=?",[$now,$now+20,$child])->rowCount()===1;
    };
    while (!paymentStopping() && $heartbeat()) {
        $stats = xgpPayWorkerTick($db,$child,$heartbeat);
        if (!$stats['groups']) return 0;
        paymentPause(1);
    }
    return 0;
}

function paymentSpawn($db,string $guard,string $child)
{
    $table = $db->getTable('xgp_pay_watch');
    xgpPayEnsureWatch($db,'worker:child');
    xgpPaySql($db,"UPDATE $table SET last_poll=?,owner_id=?,lease_until=0 WHERE watch_key='worker:child'",[time(),$child]);
    $command = [PHP_BINARY];
    if (php_ini_loaded_file()) array_push($command,'-c',php_ini_loaded_file());
    foreach (['disable_functions','allow_url_fopen','extension_dir'] as $key) {
        array_push($command,'-d',$key.'='.ini_get($key));
    }
    // The disposable regression installation may load SQLite with a CLI -d switch.
    if ($db->getPdo()->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite' && PHP_OS_FAMILY==='Windows') {
        array_push($command,'-d','extension=pdo_sqlite');
    }
    array_push($command,__FILE__,'--drain');
    $process = proc_open($command,[0=>['pipe','r'],1=>STDOUT,2=>STDERR],$pipes,__DIR__,null,['bypass_shell'=>true]);
    if (!is_resource($process)) throw new RuntimeException('Cannot launch worker');
    fwrite($pipes[0],$guard.':'.$child."\n");
    fclose($pipes[0]);
    return $process;
}

/** Release only a dead child's leases. Never unlock an active HTTP request. */
function paymentReap($db,$process,string $child): void
{
    proc_close($process);
    $table = $db->getTable('xgp_pay_watch');
    xgpPaySql($db,"UPDATE $table SET owner_id='',lease_until=0 WHERE owner_id=? AND watch_key<>'worker'",[$child]);
}

function paymentSupervise($db,bool $stay,string $guard): void
{
    $table = $db->getTable('xgp_pay_watch');
    if (!paymentGuardClaim($db,$guard)) {
        if ($stay) paymentPause(5);
        return;
    }
    $process = null;
    $child = '';
    $lastSweep = 0;
    $idle = false;
    try {
        while (!paymentStopping()) {
            $now = time();
            xgpPaySql($db,"UPDATE $table SET last_poll=?,lease_until=? WHERE watch_key='worker' AND owner_id=?",
                [$now,$now+15,$guard]);
            if (!xgpPaySql($db,"SELECT 1 FROM $table WHERE watch_key='worker' AND owner_id=?",[$guard])->fetchColumn()) return;
            if ($process) {
                if (!proc_get_status($process)['running']) {
                    paymentReap($db,$process,$child);
                    $process = null;
                    $lastSweep = 0;
                } else {
                    $beat = xgpPaySql($db,"SELECT last_poll FROM $table WHERE watch_key='worker:child' AND owner_id=?",[$child])->fetchColumn();
                    if (!$beat || $now-(int)$beat>100) proc_terminate($process);
                }
            }
            if ($lastSweep===0 || $now-$lastSweep>=($idle ? 60 : 5)) {
                xgpPayWorkerSweep($db);
                $lastSweep = $now;
            }
            if (!$process) {
                $idle = !xgpPayWorkerHasWork($db);
                if (!$idle) {
                    $child = bin2hex(random_bytes(16));
                    $process = paymentSpawn($db,$guard,$child);
                } elseif (!$stay) {
                    // Clear the boot limiter first. Release, then check once more:
                    // a racing checkout either sees no owner or is picked up here.
                    xgpPaySql($db,"UPDATE $table SET last_poll=0 WHERE watch_key='worker:boot'");
                    paymentGuardRelease($db,$guard);
                    if (!xgpPayWorkerHasWork($db) || !paymentGuardClaim($db,$guard)) return;
                    continue;
                }
            }
            paymentPause($idle ? 4 : 2);
        }
    } finally {
        if (is_resource($process)) {
            if (proc_get_status($process)['running']) proc_terminate($process);
            paymentReap($db,$process,$child);
        }
        paymentGuardRelease($db,$guard);
    }
}

$mode = $argv[1] ?? '';
if (!in_array($mode,['--once','--drain','--guard','--watch'],true)) {
    fwrite(STDERR,"Usage: php includes/pay-worker.php --watch | --guard | --once\n");
    exit(2);
}
if (in_array($mode,['--watch','--guard'],true)) {
    foreach (['proc_open','proc_get_status','proc_close','proc_terminate'] as $fn) {
        if (!function_exists($fn)) {
            fwrite(STDERR,"Missing CLI process support: $fn\n");
            exit(2);
        }
    }
}
// Retain identity across DB reconnects: a short outage may prevent releasing
// our own 15-second lease, but must not make an on-demand guard exit early.
$guard = bin2hex(random_bytes(16));
$failureSince = null;
do {
    try {
        if ($mode==='--drain') exit(paymentDrain());
        $db = Database::getInstance();
        xgpPayEnsure($db);
        if ($mode==='--once') {
            $review = xgpPayWorkerSweep($db);
            $stats = xgpPayWorkerTick($db);
            echo json_encode($stats+['review'=>$review],JSON_THROW_ON_ERROR)."\n";
            exit($stats['errors'] ? 1 : 0);
        }
        paymentSupervise($db,$mode==='--watch',$guard);
        $failureSince = null;
    } catch (Throwable $error) {
        fwrite(STDERR,"Payment worker: database or runtime unavailable.\n");
        $failureSince ??= time();
        if ($mode==='--once' || $mode==='--drain' || ($mode==='--guard' && time()-$failureSince>=1800)) exit(1);
        unset($db);
        Database::disconnectWorker();
        paymentPause(3);
        continue;
    }
    if ($mode!=='--watch') break;
} while (!paymentStopping());
