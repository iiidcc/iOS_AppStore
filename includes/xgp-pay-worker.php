<?php
declare(strict_types=1);

// The order and its frozen terms ARE the queue. Never enqueue an amount or
// recipient from a browser, or use the *current* admin selection to resume work.
function xgpPayWorkerHealthy($db,bool $requireChild=false): bool
{
    try {
        $watch = $db->getTable('xgp_pay_watch');
        $keys = $requireChild ? "('worker','worker:child')" : "('worker')";
        $count = xgpPaySql($db,"SELECT COUNT(*) FROM $watch WHERE watch_key IN $keys
            AND owner_id<>'' AND lease_until>?",[time()])->fetchColumn();
        return (int)$count===($requireChild ? 2 : 1);
    } catch (Throwable $e) {
        return false; // Includes an installation without payment tables.
    }
}

function xgpPayCanWake(): bool
{
    return PHP_SAPI==='fpm-fcgi' && PHP_OS_FAMILY==='Linux'
        && (!defined('XGP_PAY_AUTOSTART') || XGP_PAY_AUTOSTART)
        && function_exists('exec') && function_exists('escapeshellarg')
        && @is_executable(PHP_BINDIR.'/php') && is_readable(__DIR__.'/pay-worker.php');
}

/** Optional Linux FPM wakeup. Only fixed, installation-owned paths reach the
 * shell. The CLI must claim its own lease; successful exec is NOT a heartbeat. */
function xgpPayWake($db): void
{
    if (!xgpPayCanWake()) return;
    try {
        if (xgpPayWorkerHealthy($db) || !xgpPayWorkerHasWork($db)) return;
        $watch = $db->getTable('xgp_pay_watch');
        xgpPayEnsureWatch($db,'worker:boot');
        // At most one launch attempt per 5s, even for simultaneous checkouts.
        $now = time();
        if (!xgpPaySql($db,"UPDATE $watch SET last_poll=? WHERE watch_key='worker:boot'
            AND last_poll<=?",[$now,$now-5])->rowCount()) return;
        $cmd = escapeshellarg(PHP_BINDIR.'/php').' '.escapeshellarg(__DIR__.'/pay-worker.php');
        exec($cmd.' --guard </dev/null >/dev/null 2>&1 &');
    } catch (Throwable $e) {
        // The existing checkout path still works; the UI reports missing heartbeat.
        error_log('Payment monitor: CLI wakeup unavailable');
    }
}

function xgpPayWorkerSelect($db, bool $firstOnly): array
{
    $cancel = $db->getTable('xgp_pay_cancel');
    $orders = $db->getTable('xgp_pay_orders');
    $terms = $db->getTable('xgp_pay_terms');
    $now = time();
    $tail = $firstOnly ? ' LIMIT 1' : ' ORDER BY o.created_at, o.order_no';
    return xgpPaySql($db,"SELECT o.order_no AS number,o.channel,o.sandbox,t.route,t.recipient,t.interval_s
        FROM $orders o JOIN $terms t ON t.order_no=o.order_no
        WHERE o.created_at>? AND o.created_at+t.ttl>(?+0) AND o.paid_at IS NULL
        AND NOT EXISTS (SELECT 1 FROM $cancel x WHERE x.order_no=o.order_no)
        AND t.review_ref IS NULL AND t.route IN ('balance','bill','hybrid')$tail",
        [$now-1800,$now])->fetchAll(PDO::FETCH_ASSOC);
}

function xgpPayWorkerHasWork($db): bool
{
    return (bool)xgpPayWorkerSelect($db,true) || (function_exists('xgpOpcWork') && xgpOpcWork($db,false));
}

/** An expired order with a missing final interval is not proof of nonpayment.
 * Only surface interrupted checks for previously released QRs. No gateway
 * request or issuance is allowed in this path. The checkpoint survives restarts. */
function xgpPayWorkerSweep($db): int
{
    $cancel = $db->getTable('xgp_pay_cancel');
    $watch = $db->getTable('xgp_pay_watch');
    $orders = $db->getTable('xgp_pay_orders');
    $terms = $db->getTable('xgp_pay_terms');
    $now = time();
    xgpPayEnsureWatch($db,'worker:sweep');
    $last = (int)xgpPaySql($db,"SELECT last_poll FROM $watch WHERE watch_key='worker:sweep'")->fetchColumn();
    if ($last >= $now) return 0;
    $affected = 0;
    // An order can only expire once; advance the checkpoint after the entire scan.
    // Each update rechecks payment and review status to tolerate multiple callers.
    do {
        $rows = xgpPaySql($db,"SELECT o.order_no FROM $orders o JOIN $terms t ON t.order_no=o.order_no
            WHERE o.created_at>? AND o.created_at<=? AND o.created_at+t.ttl>(?+0) AND o.created_at+t.ttl<=(?+0)
            AND o.paid_at IS NULL AND t.review_ref IS NULL AND t.route IN ('balance','bill','hybrid') AND t.ready_at>0
            AND NOT EXISTS (SELECT 1 FROM $cancel x WHERE x.order_no=o.order_no)
            AND o.last_poll>0 AND o.created_at+t.ttl-o.last_poll>t.interval_s+4 LIMIT 100",
            [max(0,$last-1800),$now-60,$last,$now])->fetchAll(PDO::FETCH_COLUMN);
        foreach ($rows as $number) {
            $affected += xgpPaySql($db,"UPDATE $terms SET review_ref=?,evidence=?
                WHERE order_no=? AND review_ref IS NULL
                AND EXISTS (SELECT 1 FROM $orders WHERE order_no=? AND paid_at IS NULL
                    AND created_at+$terms.ttl-last_poll>$terms.interval_s+4)",
                [bin2hex(random_bytes(32)),'付款截止前未能完成最后一轮核对，已停止查款，请按实际入账确认。',$number,$number])->rowCount();
        }
    } while (count($rows)===100);
    xgpPaySql($db,"UPDATE $watch SET last_poll=? WHERE watch_key='worker:sweep' AND last_poll<?",[$now,$now]);
    return $affected;
}

/** One pass per due group. Terminal/manual/F2F orders never enter this function's
 * gateway path; the monitor rechecks membership, locks and throttles against HTTP. */
function xgpPayWorkerTick($db, ?string $workerId=null, ?callable $heartbeat=null): array
{
    $groups = [];
    foreach (xgpPayWorkerSelect($db,false) as $order) {
        $key = xgpPayWatchKey($order['route'],$order['recipient'],$order['channel']);
        if (!isset($groups[$key])) $groups[$key] = $order;
        $groups[$key]['interval_s'] = min((int)$groups[$key]['interval_s'],(int)$order['interval_s']);
    }
    $stats = ['groups'=>count($groups),'errors'=>0];
    if (!$groups) {
        if (function_exists('xgpOpcWork') && xgpOpcWork($db,true)) ++$stats['groups'];
        return $stats;
    }
    $watch = $db->getTable('xgp_pay_watch');
    foreach (array_chunk(array_keys($groups),200) as $keys) {
        $in = implode(',',array_fill(0,count($keys),'?'));
        $times = xgpPaySql($db,"SELECT watch_key,last_poll,lease_until FROM $watch WHERE watch_key IN ($in)",
            $keys)->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
        foreach ($keys as $key) {
            // A prior group's network call may have crossed this group's deadline.
            $now = time();
            $order = $groups[$key];
            $poll = $times[$key] ?? ['lease_until'=>0,'last_poll'=>0];
            if ($poll['lease_until']>$now || $poll['last_poll']+$order['interval_s']>$now) continue;
            // One ledger can take multiple requests. Report progress between
            // accounts rather than timing out a whole pass of healthy accounts.
            if ($heartbeat && !$heartbeat()) break 2;
            try {
                xgpPayMonitor($db,$order,null,$workerId);
            } catch (Throwable $e) {
                // Never log keys, identifiers, signed messages or raw provider errors.
                ++$stats['errors'];
                error_log('Payment monitor: '.$order['route'].' query failed; retry on next interval');
            }
        }
    }
    if (function_exists('xgpOpcWork') && (!$heartbeat || $heartbeat()) && xgpOpcWork($db,true)) ++$stats['groups'];
    return $stats;
}
