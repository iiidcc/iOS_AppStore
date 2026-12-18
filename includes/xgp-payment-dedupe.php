<?php
declare(strict_types=1);

// Once an order is purged, a receipt must remain spent. There is deliberately
// no order key, amount, date, buyer, card, channel, or link between the digests.
// Only the purge path creates this table. Older installations need no DDL on
// checkout, signed callbacks, or worker polls.
function xgpPaymentDedupeEnsure($db): void
{
    $pdo=$db->getPdo();
    if ($pdo->inTransaction()) throw new LogicException('请在清理事务外初始化收款防重记录。');
    $table=$db->getTable('xgp_pay_dedupe');
    $end=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'?'':' ENGINE=InnoDB DEFAULT CHARSET=ascii COLLATE=ascii_bin';
    $pdo->exec("CREATE TABLE IF NOT EXISTS $table (digest CHAR(64) NOT NULL PRIMARY KEY)$end");
}

function xgpPaymentDedupeExists($db, bool $opc=false): bool
{
    $pdo=$db->getPdo();
    $table=$db->getTable($opc?'xgp_opc_orders':'xgp_pay_dedupe');
    try {
        $pdo->query("SELECT 1 FROM $table WHERE 1=0");
        return true;
    } catch (PDOException $e) {
        if ($e->getCode()==='42S02' || ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'
            && str_contains($e->getMessage(),'no such table'))) return false;
        throw $e;
    }
}

// Inputs are already SHA-256 values. In particular, the OPC trade_ref and
// hash(trade_no) describe the same receipt. No dependence on a mutable profile.
function xgpPaymentDedupeDigest(string $kind, int $sandbox, string $hash): string
{
    return hash('sha256','ios-source-manager/paid/v1:'.$kind.':'.$sandbox.':'.$hash);
}

function xgpPaymentDedupeHas($db, array $digests): bool
{
    $table=$db->getTable('xgp_pay_dedupe');
    foreach (array_chunk(array_unique($digests),400) as $chunk) {
        $marks=implode(',',array_fill(0,count($chunk),'?'));
        if (xgpPaySql($db,"SELECT 1 FROM $table WHERE digest IN ($marks) LIMIT 1",$chunk)->fetchColumn()) return true;
    }
    return false;
}

// The caller owns the receipts lock and the selected orders' row locks. Insert
// the proofs and erase the live rows in the SAME transaction, never afterwards.
function xgpPaymentDedupePreserve($db, array $orderNumbers): void
{
    $pdo=$db->getPdo();
    if (!$pdo->inTransaction()) throw new LogicException('只可在清理事务内保存收款防重记录。');
    if (!$orderNumbers) return;
    $orders=$db->getTable('xgp_pay_orders');
    $terms=$db->getTable('xgp_pay_terms');
    $matches=$db->getTable('xgp_pay_matches');
    $table=$db->getTable('xgp_pay_dedupe');
    $extra='NULL AS request_hash,NULL AS trade_ref';
    $join='';
    if (xgpPaymentDedupeExists($db,true)) {
        $extra='p.request_hash,p.trade_ref';
        $join=' LEFT JOIN '.$db->getTable('xgp_opc_orders').' p ON p.order_no=o.order_no';
    }
    $suffix=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'
        ?' ON CONFLICT(digest) DO NOTHING':' ON DUPLICATE KEY UPDATE digest=digest';
    foreach (array_chunk(array_unique($orderNumbers),100) as $batch) {
        $marks=implode(',',array_fill(0,count($batch),'?'));
        $rows=xgpPaySql($db,"SELECT o.sandbox,o.trade_no,t.recipient,t.route,t.review_ref,m.log_hash,m.trade_hash,$extra
            FROM $orders o LEFT JOIN $terms t ON t.order_no=o.order_no
            LEFT JOIN $matches m ON m.order_no=o.order_no $join
            WHERE o.order_no IN ($marks)",$batch)->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows)!==count($batch)) throw new RuntimeException('清理订单已变化，请刷新重试。');
        $proofs=$scopes=[];
        foreach ($rows as $row) {
            $env=(int)$row['sandbox'];
            if ($row['trade_no']!==null && $row['trade_no']!=='') {
                $proofs[]=xgpPaymentDedupeDigest('trade',$env,hash('sha256',$row['trade_no']));
            }
            if ($row['request_hash']) $proofs[]=xgpPaymentDedupeDigest('request',$env,$row['request_hash']);
            if ($row['trade_ref']) $proofs[]=xgpPaymentDedupeDigest('trade',$env,$row['trade_ref']);
            // Earlier transfers sometimes kept the log digest only in review_ref.
            // Balance sample IDs and OPC reviews are not ledger identifiers.
            $legacy=in_array($row['route'],['bill','hybrid'],true)?$row['review_ref']:null;
            $scopedTrade=$row['trade_hash'];
            // A balance sample is represented by its B-prefixed trade, not by a provider log.
            if ($scopedTrade && $row['route']==='balance' && $row['trade_no']==='B'.substr($scopedTrade,0,63)) $scopedTrade=null;
            foreach ([$row['log_hash'],$scopedTrade,$legacy] as $hash) {
                if (!$hash) continue;
                $proofs[]=xgpPaymentDedupeDigest('ledger',$env,$hash);
                if ((string)$row['recipient']!=='') $scopes['r:'.$row['recipient']]=true;
            }
        }
        // These are the existing opaque per-recipient locks, not order data.
        // Keep the namespace available after the last order or a PID change.
        $watch=$db->getTable('xgp_pay_watch');
        foreach (array_keys($scopes) as $key) {
            if (!xgpPaySql($db,"SELECT 1 FROM $watch WHERE watch_key=?",[$key])->fetchColumn()) xgpPayEnsureWatch($db,$key);
        }
        foreach (array_chunk(array_unique($proofs),300) as $part) {
            $values=implode(',',array_fill(0,count($part),'(?)'));
            xgpPaySql($db,"INSERT INTO $table (digest) VALUES $values$suffix",$part);
        }
    }
}
