<?php
declare(strict_types=1);
require_once __DIR__.'/class.cardkey.php';
require_once __DIR__.'/xgp-pay-monitor.php';
require_once __DIR__.'/xgp-mail.php';

// Local purchase records. No merchant keys, buyer identifiers or raw lookup
// credentials belong here. The only copy of a usable card is in card_keys.

function xgpPayParseCents(string $price): int
{
    if (!preg_match('/\A([0-9]{1,6})(?:\.([0-9]{1,2}))?\z/', trim($price), $parts)) {
        throw new InvalidArgumentException('价格请填写 0.01 至 999999.99 元，最多两位小数。');
    }
    $cents = 100 * (int)$parts[1] + (int)str_pad($parts[2] ?? '', 2, '0');
    if ($cents < 1) throw new InvalidArgumentException('价格至少为 0.01 元。');
    return $cents;
}

function xgpPayMoney(int $cents): string
{
    if ($cents < 0) throw new InvalidArgumentException('金额不能为负数。');
    return sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
}

function xgpPaySql($db, string $sql, array $params = []): PDOStatement
{
    $stmt = $db->getPdo()->prepare($sql);
    $stmt->execute($params);
    return $stmt;
}

/** Called separately, before starting a payment transaction. Never ALTER the original tables. */
function xgpPayEnsure($db): void
{
    $pdo = $db->getPdo();
    if ($pdo->inTransaction()) throw new LogicException('不能在事务中初始化支付表。');
    require_once __DIR__.'/xgp-affiliate.php';
    xgpAffEnsure($db);
    $plans = $db->getTable('xgp_pay_plans');
    $orders = $db->getTable('xgp_pay_orders');
    $limits = $db->getTable('xgp_pay_limits');
    $terms = $db->getTable('xgp_pay_terms');
    $watch = $db->getTable('xgp_pay_watch');
    $cancel = $db->getTable('xgp_pay_cancel');
    $matches = $db->getTable('xgp_pay_matches');
    $sqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    try {
        $pdo->query("SELECT p.id,o.order_no,v.hits,t.ttl,w.last_poll,m.auto_issued,x.cancelled_at FROM $plans p,$orders o,$limits v,$terms t,$watch w,$matches m,$cancel x WHERE 1=0");
        return;
    } catch (PDOException $e) {
        if ($e->getCode() !== '42S02' && !($sqlite && str_contains($e->getMessage(), 'no such table'))) throw $e;
    }

    $auto = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY';
    $engine = $sqlite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
    $ascii = $sqlite ? '' : ' CHARACTER SET ascii COLLATE ascii_bin';
    $orderIndexes = $sqlite ? '' : ', INDEX by_created (created_at, order_no), INDEX by_paid (sandbox, paid_at)';
    $limitIndex = $sqlite ? '' : ', INDEX by_slot (minute_slot)';
    $pdo->exec("CREATE TABLE IF NOT EXISTS $plans (
        id $auto, name VARCHAR(60) NOT NULL, days INT NOT NULL, cents INT NOT NULL,
        sort INT NOT NULL DEFAULT 0, featured TINYINT NOT NULL DEFAULT 0, enabled TINYINT NOT NULL DEFAULT 0
    )$engine");
    $pdo->exec("CREATE TABLE IF NOT EXISTS $orders (
        order_no CHAR(32)$ascii PRIMARY KEY, channel CHAR(32)$ascii NOT NULL,
        token_hash CHAR(64)$ascii NOT NULL, sandbox TINYINT NOT NULL, plan_id INT UNSIGNED NOT NULL,
        name VARCHAR(60) NOT NULL, days INT NOT NULL, cents INT NOT NULL, qr VARCHAR(2048) NOT NULL DEFAULT '',
        created_at BIGINT NOT NULL, paid_at BIGINT NULL, last_poll BIGINT NOT NULL DEFAULT 0,
        trade_no VARCHAR(64)$ascii NULL UNIQUE, card_id INT UNSIGNED NULL UNIQUE, card_hash CHAR(64)$ascii NULL
        $orderIndexes
    )$engine");
    $pdo->exec("CREATE TABLE IF NOT EXISTS $limits (
        visitor_hash CHAR(64)$ascii PRIMARY KEY, minute_slot BIGINT NOT NULL, hits INT NOT NULL DEFAULT 0
        $limitIndex
    )$engine");
    // Keep old F2F orders intact. The absence of a terms row means legacy 10-minute F2F.
    $scopeIndex = $sqlite ? '' : ', INDEX by_recipient (recipient,order_no)';
    $pdo->exec("CREATE TABLE IF NOT EXISTS $terms (
        order_no CHAR(32)$ascii PRIMARY KEY, route VARCHAR(12)$ascii NOT NULL, recipient CHAR(32)$ascii NOT NULL,
        ttl INT NOT NULL, base_cents INT NOT NULL, interval_s INT NOT NULL, marker CHAR(12)$ascii NOT NULL,
        ready_at BIGINT NOT NULL DEFAULT 0, evidence VARCHAR(255) NOT NULL DEFAULT '',
        review_ref CHAR(64)$ascii NULL UNIQUE $scopeIndex
    )$engine");
    $pdo->exec("CREATE TABLE IF NOT EXISTS $watch (
        watch_key VARCHAR(34)$ascii PRIMARY KEY, last_poll BIGINT NOT NULL DEFAULT 0,
        lease_until BIGINT NOT NULL DEFAULT 0, owner_id CHAR(32)$ascii NOT NULL DEFAULT '', balance BIGINT NULL
    )$engine");
    // Automatic and manual transfers share both unique keys. Never store payer details or raw bank IDs.
    $pdo->exec("CREATE TABLE IF NOT EXISTS $matches (
        order_no CHAR(32)$ascii PRIMARY KEY, probe_at BIGINT NOT NULL DEFAULT 0,
        delta_at BIGINT NOT NULL DEFAULT 0, last_scan BIGINT NOT NULL DEFAULT 0, log_hash CHAR(64)$ascii NULL UNIQUE,
        trade_hash CHAR(64)$ascii NULL UNIQUE, auto_issued TINYINT NOT NULL DEFAULT 0
    )$engine");
    $pdo->exec("CREATE TABLE IF NOT EXISTS $cancel (
        order_no CHAR(32)$ascii PRIMARY KEY, cancelled_at BIGINT NOT NULL
    )$engine");
    if ($sqlite) $pdo->exec("CREATE INDEX IF NOT EXISTS xgp_pay_recipient ON $terms (recipient,order_no)");
}

function xgpPayPlans($db, bool $activeOnly = true): array
{
    $table = $db->getTable('xgp_pay_plans');
    $filter = $activeOnly ? ' WHERE enabled=1' : '';
    $rows = xgpPaySql($db, "SELECT id,name,days,cents,sort,featured,enabled FROM $table$filter ORDER BY sort DESC,id ASC")
        ->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$row) {
        foreach (['id','days','cents','sort','featured','enabled'] as $field) $row[$field] = (int)$row[$field];
    }
    return $rows;
}

function xgpPaySavePlan($db, array $plan): int
{
    $name = is_string($plan['name'] ?? null) ? trim($plan['name']) : '';
    if (!preg_match('/\A[^\p{Cc}<>&=]{1,60}\z/u', $name)) {
        throw new InvalidArgumentException('套餐名称请填写 1 至 60 个字，不含控制字符、尖括号、& 或 =。');
    }
    foreach (['id'=>2147483647,'days'=>36500,'cents'=>99999999,'sort'=>999999,'featured'=>1,'enabled'=>1] as $field=>$max) {
        $value = $plan[$field] ?? (in_array($field, ['days','cents'], true) ? null : 0);
        if (is_bool($value) && in_array($field, ['featured','enabled'], true)) $value = (int)$value;
        if (!(is_int($value) || is_string($value)) || !preg_match('/\A[0-9]{1,10}\z/', (string)$value)
            || (int)$value > $max || ($field === 'cents' && (int)$value === 0)) {
            throw new InvalidArgumentException('请检查有效天数、套餐价格、排序和上架状态。');
        }
        $plan[$field] = (int)$value;
    }
    $table = $db->getTable('xgp_pay_plans');
    $values = [$name,$plan['days'],$plan['cents'],$plan['sort'],$plan['featured'],$plan['enabled']];
    if (!$plan['id']) {
        xgpPaySql($db, "INSERT INTO $table (name,days,cents,sort,featured,enabled) VALUES (?,?,?,?,?,?)", $values);
        return (int)$db->getPdo()->lastInsertId();
    }
    $values[] = $plan['id'];
    $saved = xgpPaySql($db, "UPDATE $table SET name=?,days=?,cents=?,sort=?,featured=?,enabled=? WHERE id=?", $values);
    if (!$saved->rowCount() && !xgpPaySql($db, "SELECT id FROM $table WHERE id=?", [$plan['id']])->fetchColumn()) {
        throw new InvalidArgumentException('套餐不存在。');
    }
    return $plan['id'];
}

// The purchase quote excludes presentation fields. Deleting must also reject
// changes to ordering, recommendation and availability since the list was read.
function xgpPayPlanRevision(array $plan): string
{
    return hash('sha256', json_encode([
        (int)$plan['id'], xgpPayPlanQuote($plan), (int)$plan['sort'],
        (int)$plan['featured'], (int)$plan['enabled']
    ], JSON_THROW_ON_ERROR));
}

function xgpPayDeletePlan($db, int $id, string $revision): void
{
    if ($id < 1 || !preg_match('/\A[a-f0-9]{64}\z/D', $revision)) {
        throw new InvalidArgumentException('请刷新套餐列表并重新确认删除。');
    }
    $pdo = $db->getPdo();
    $plans = $db->getTable('xgp_pay_plans');
    $lock = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
    $pdo->beginTransaction();
    try {
        // Same lock and acquisition order as xgpOpcChange. A binding cannot
        // appear between this check and deletion, even for a disabled channel.
        xgpPayEnsureWatch($db, 'opc:config');
        $plan = xgpPaySql($db, "SELECT id,name,days,cents,sort,featured,enabled FROM $plans WHERE id=?$lock", [$id])
            ->fetch(PDO::FETCH_ASSOC);
        if (!$plan || !hash_equals(xgpPayPlanRevision($plan), $revision)) {
            throw new InvalidArgumentException('套餐已修改或已删除，请刷新列表后重新核对。');
        }
        $opc = xgpOpcConfig($db);
        if (isset($opc['mapping'][$id]) || isset($opc['bindings'][$id])) {
            throw new InvalidArgumentException('该套餐已关联一人付。请先到「一人付」将此套餐改为「不关联」并保存，再删除。');
        }
        // Only the catalogue row is removed. Orders retain their original
        // name, duration, price and plan_id, including any still awaiting payment.
        if (xgpPaySql($db, "DELETE FROM $plans WHERE id=?", [$id])->rowCount() !== 1) {
            throw new InvalidArgumentException('套餐已变化，请刷新列表后再操作。');
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/** Separate per-minute checkout limits. The conditional update handles concurrent requests. */
function xgpPayReserve($db, string $visitor, bool $liveTest=false): bool
{
    $table = $db->getTable('xgp_pay_limits');
    $slot = intdiv(time(), 60);
    // An operator testing behind the same NAT must not consume a buyer's quota.
    $key = hash('sha256', $slot . ':' . ($liveTest ? 'live-test:' : '') . $visitor);
    $limit = $liveTest ? 20 : 5;
    $ignore = $db->getPdo()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
        ? 'ON CONFLICT(visitor_hash) DO NOTHING' : 'ON DUPLICATE KEY UPDATE hits=hits';
    xgpPaySql($db, "DELETE FROM $table WHERE minute_slot<?", [$slot - 1]);
    xgpPaySql($db, "INSERT INTO $table (visitor_hash,minute_slot) VALUES (?,?) $ignore", [$key,$slot]);
    return xgpPaySql($db, "UPDATE $table SET hits=hits+1 WHERE visitor_hash=? AND hits<$limit", [$key])->rowCount() === 1;
}

function xgpPayTakePoll($db, string $number): bool
{
    $orders = $db->getTable('xgp_pay_orders');
    $now = time();
    return xgpPaySql($db, "UPDATE $orders SET last_poll=? WHERE order_no=? AND paid_at IS NULL AND last_poll<=?",
        [$now,$number,$now - 10])->rowCount() === 1;
}

function xgpPayPlanQuote(array $plan): string
{
    return hash('sha256', json_encode([$plan['name'], (int)$plan['days'], (int)$plan['cents']], JSON_THROW_ON_ERROR));
}

// Keep existing PID-based hashes byte-for-byte. Unknown recipients must never
// share a balance cursor across apps. The 'u' prefix cannot be a legacy hash.
function xgpPayRecipientKey(array $cfg): string
{
    $pid = $cfg['seller_id'] ?? '';
    if (!in_array($cfg['env'] ?? '', ['sandbox','production'], true)
        || !is_string($cfg['app_id'] ?? null) || !preg_match('/^[0-9]{16}$/D',$cfg['app_id'])
        || !is_string($pid) || ($pid!=='' && !preg_match('/^[0-9]{16}$/D',$pid))) {
        throw new InvalidArgumentException('收款账户与订单不匹配。');
    }
    return $pid!==''
        ? substr(hash('sha256', $cfg['env'].':'.$pid),0,32)
        : 'u'.substr(hash('sha256', $cfg['env'].':app:'.$cfg['app_id']),0,31);
}

final class XgpPaymentOverlap extends RuntimeException {}
final class XgpSalesPaused extends RuntimeException {}
final class XgpLivePriceChanged extends RuntimeException {}

// An old QR can still be paid after a settings change. Serialize the short
// reservation phase, not the gateway calls. Check the previous order's frozen
// account, never the currently selected profile. Include the late-pay buffer.
function xgpPayGuardOutstanding($db, string $route, string $recipient, bool $sandbox): void
{
    $orders = $db->getTable('xgp_pay_orders');
    $terms = $db->getTable('xgp_pay_terms');
    $cancel = $db->getTable('xgp_pay_cancel');
    // Only a *new* balance sampler has to allow for late payments to old QRs.
    // In reverse, finished/cancelled balance orders no longer consume credits.
    $scope = $route==='balance' ? '' : " AND t.route='balance' AND t.review_ref IS NULL
        AND NOT EXISTS (SELECT 1 FROM $cancel x WHERE x.order_no=o.order_no)";
    $now = time();
    $cutoff = $route==='balance' ? $now-120 : $now;
    // A newly confirmed merchant payment may not have reached the observed
    // balance yet. Allow the same late-credit buffer before sampling it.
    $paidFace = $route==='balance' ? " OR (COALESCE(t.route,'alipay')='alipay' AND o.paid_at>?)" : '';
    $params = [(int)$sandbox,$cutoff-1800,$cutoff];
    if ($route==='balance') $params[] = $cutoff;
    $others = xgpPaySql($db,"SELECT DISTINCT o.channel,COALESCE(t.route,'alipay') AS route,t.recipient
        FROM $orders o LEFT JOIN $terms t ON o.order_no=t.order_no
        WHERE o.sandbox=? AND ((o.paid_at IS NULL AND o.created_at>?
        AND o.created_at+COALESCE(t.ttl,600)>(?+0) $scope) $paidFace)",$params);
    foreach ($others->fetchAll(PDO::FETCH_ASSOC) as $old) {
        if ($old['route']==='opcpay') continue; // distinct provider, not a personal balance/ledger account
        $other = $old['recipient'] ?? '';
        if ($old['route']==='alipay' && $other==='' && function_exists('xgpPayRead')) {
            // Orders predating recipient tracking for face-to-face payments.
            $prior = xgpPayRead($db,$old['channel']);
            if ($prior && xgpPayChannel($prior)===$old['channel']) $other = xgpPayRecipientKey($prior);
        }
        // Same-account transfers already share amount reservations. Independent
        // apps without a PID, however, are NOT proof of independent accounts.
        if ($recipient===$other && $route!=='alipay' && $old['route']!=='alipay') continue;
        if ($recipient!==$other && preg_match('/^[a-f0-9]{32}$/D',$recipient)
            && preg_match('/^[a-f0-9]{32}$/D',$other)) continue;
        throw new XgpPaymentOverlap('收款方式切换中，原订单的付款时限尚未结束。');
    }
}

const XGP_LIVE_MAX_FEN = 10;

/**
 * The slot is a preview, never a reservation. Re-read it after acquiring the
 * shared reserve:live lock on creation. Include normal orders, cancelled and
 * paid orders, and all methods on a potentially shared receiving account.
 * Dropping a paid order early could reuse the price of a delayed credit.
 */
function xgpPayLiveSlot($db, string $recipient, ?int $now=null): array
{
    $orders=$db->getTable('xgp_pay_orders');
    $terms=$db->getTable('xgp_pay_terms');
    $now ??= time();
    $known=(bool)preg_match('/^[a-f0-9]{32}$/D',$recipient);
    $rows=xgpPaySql($db,"SELECT o.cents,MAX(o.created_at+COALESCE(t.ttl,600)+120) AS release_at
        FROM $orders o LEFT JOIN $terms t ON t.order_no=o.order_no
        WHERE o.sandbox=0 AND o.cents BETWEEN 1 AND ? AND o.created_at>?
        AND (t.route IS NULL OR t.route<>'opcpay')
        AND ((?+0)=0 OR t.recipient IS NULL OR t.recipient='' OR t.recipient=? OR SUBSTR(t.recipient,1,1)='u')
        GROUP BY o.cents",[XGP_LIVE_MAX_FEN,$now-1920,(int)$known,$recipient]);
    $held=[];
    while ($row=$rows->fetch(PDO::FETCH_ASSOC)) {
        if ((int)$row['release_at']>$now) $held[(int)$row['cents']]=(int)$row['release_at'];
    }
    // Only a lower price becoming free can change the displayed quote.
    $refresh=0;
    for ($fen=1;$fen<=XGP_LIVE_MAX_FEN;$fen++) {
        if (!isset($held[$fen])) return ['cents'=>$fen,'refresh_at'=>$refresh];
        $refresh=$refresh ? min($refresh,$held[$fen]) : $held[$fen];
    }
    return ['cents'=>0,'refresh_at'=>$refresh];
}

// Never insert this into the public catalogue: zero days on a normal plan
// means a permanent card. The T prefix also fails closed on older workers.
function xgpPayLivePlan(int $cents=1): array
{
    if ($cents<1 || $cents>XGP_LIVE_MAX_FEN) throw new InvalidArgumentException('实付测试金额超出范围。');
    return ['id'=>0,'name'=>'管理员实付测试','days'=>0,'cents'=>$cents,'sort'=>0,'featured'=>0,'enabled'=>1];
}

// Public receipts still require the original order number and token. The
// shorter numeric ID is only a payment reference, never a lookup credential.
function xgpPayHasOrderIds($db): bool
{
    $pdo=$db->getPdo();
    $ids=$db->getTable('xgp_pay_order_ids');
    try {
        $pdo->query("SELECT id,order_no FROM $ids WHERE 1=0");
        return true;
    } catch (PDOException $e) {
        if ($e->getCode()==='42S02' || ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'
            && str_contains($e->getMessage(),'no such table'))) return false;
        throw $e;
    }
}

// DDL must precede the checkout transaction. Do not migrate old orders, or
// require a new table to accept notifications for orders already in flight.
function xgpPayEnsureOrderIds($db): void
{
    $pdo=$db->getPdo();
    if ($pdo->inTransaction()) throw new LogicException('不能在事务中初始化订单编号表。');
    if (xgpPayHasOrderIds($db)) return;
    $ids=$db->getTable('xgp_pay_order_ids');
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite') {
        $pdo->exec("CREATE TABLE IF NOT EXISTS $ids (
            id INTEGER PRIMARY KEY AUTOINCREMENT, order_no CHAR(32) NOT NULL UNIQUE)");
        xgpPaySql($db,'INSERT INTO sqlite_sequence(name,seq) SELECT ?,10000000
            WHERE NOT EXISTS (SELECT 1 FROM sqlite_sequence WHERE name=?)',[$ids,$ids]);
    } else {
        $pdo->exec("CREATE TABLE IF NOT EXISTS $ids (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            order_no CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE
        ) ENGINE=InnoDB AUTO_INCREMENT=10000001 DEFAULT CHARSET=utf8mb4");
    }
}

function xgpPayAllocateOrderId($db, string $number): string
{
    $pdo=$db->getPdo();
    if (!$pdo->inTransaction()) throw new LogicException('订单编号必须与订单一起保存。');
    $ids=$db->getTable('xgp_pay_order_ids');
    xgpPaySql($db,"INSERT INTO $ids (order_no) VALUES (?)",[$number]);
    $id=(string)$pdo->lastInsertId();
    if (!xgpPayIsOrderId($id)) throw new RuntimeException('分配订单编号失败。');
    return $id;
}

function xgpPayCreate($db, int $planId, string $channel, string $token, bool $sandbox = false, ?string $quote = null, array $cfg = [], bool $liveTest = false, bool $webCheckout = false, array $buyer = []): array
{
    $route = $cfg['route'] ?? 'alipay';
    if (!in_array($route, ['alipay','balance','bill','hybrid'], true)) throw new InvalidArgumentException('购买方式未开启。');
    $options = xgpPayOptions($cfg, $route);
    if ($liveTest) {
        if ($planId!==0 || $sandbox || ($cfg['env'] ?? '')!=='production') {
            throw new InvalidArgumentException('实付测试仅限正式渠道。');
        }
        // A test has its own price; the public adjustment policy cannot raise
        // or lower it, regardless of the configured step or matching strategy.
        $options['max_cents'] = 0;
    } elseif ($planId<=0) {
        throw new InvalidArgumentException('请选择在售套餐。');
    }
    if (in_array($options['collection'] ?? '',['personal','scan'],true)) xgpPayEnsureOrderIds($db);
    $pdo = $db->getPdo();
    $pdo->beginTransaction();
    try {
        if ($webCheckout && !$liveTest && xgpPayPrivate($db,true)) {
            throw new XgpSalesPaused('已暂停公开购买。');
        }
        $recipient = $cfg ? xgpPayRecipientKey($cfg) : '';
        if (($cfg || $route!=='alipay') && (!$cfg || xgpPayChannel($cfg)!==$channel || ($cfg['env']==='sandbox')!==$sandbox)) {
            throw new InvalidArgumentException('收款账户与订单不匹配。');
        }
        xgpPayEnsureWatch($db, $sandbox ? 'reserve:test' : 'reserve:live');
        if ($route !== 'alipay') xgpPayLockRecipient($db, $recipient, $channel);
        xgpPayGuardOutstanding($db,$route,$recipient,$sandbox);
        $liveCents=0;
        if ($liveTest) {
            $liveCents=xgpPayLiveSlot($db,$recipient)['cents'];
            if (!$liveCents) throw new OverflowException('全部实测金额均在保留期。');
        }
        $number = xgpPayInsert($db,$planId,$channel,$token,$sandbox,$quote,$liveTest,$liveCents);
        if (!$sandbox && !$liveTest && ($buyer || $webCheckout)) {
            xgpMailBind($db,$number,$token,$buyer);
        }
        xgpPayFreezeTerms($db,$number,$route,$recipient,$options,$cfg['seller_id'] ?? '');
        $order = xgpPayOrder($db,$number) ?? throw new RuntimeException('无法读取刚创建的订单。');
        $pdo->commit();
        return $order;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function xgpPayInsert($db, int $planId, string $channel, string $token, bool $sandbox, ?string $quote, bool $liveTest = false, int $liveCents=0): string
{
    if (!preg_match('/\A[0-9a-f]{32}\z/', $channel) || !preg_match('/\A[0-9a-f]{64}\z/', $token)) {
        throw new InvalidArgumentException('支付配置或查询凭证无效。');
    }
    $number = date('YmdHis') . strtoupper(bin2hex(random_bytes(9)));
    $plans = $db->getTable('xgp_pay_plans');
    $orders = $db->getTable('xgp_pay_orders');
    if ($liveTest) {
        $plan = xgpPayLivePlan($liveCents);
        if ($sandbox || $planId!==0) throw new InvalidArgumentException('请选择实付测试。');
        if (!hash_equals(xgpPayPlanQuote($plan), $quote ?? '')) {
            throw new XgpLivePriceChanged('实测金额已变化，请确认新金额后再生成付款码。');
        }
        $number = 'T'.substr($number,1);
        xgpPaySql($db, "INSERT INTO $orders (order_no,channel,token_hash,sandbox,plan_id,name,days,cents,created_at)
            VALUES (?,?,?,0,0,?,?,?,?)", [$number,$channel,hash('sha256',$token),$plan['name'],$plan['days'],$plan['cents'],time()]);
        return $number;
    }
    $params = [$number,$channel,hash('sha256',$token),(int)$sandbox,time(),$planId];
    $guard = '';
    if ($quote !== null) {
        $plan = xgpPaySql($db, "SELECT name,days,cents FROM $plans WHERE id=? AND enabled=1", [$planId])
            ->fetch(PDO::FETCH_ASSOC);
        if (!$plan || !hash_equals(xgpPayPlanQuote($plan), $quote)) {
            throw new InvalidArgumentException('套餐信息已变更，请刷新后重新确认。');
        }
        // Atomic compare-and-insert: guard even the interval after checking the
        // displayed quote. Compare exact name bytes independent of DB collation.
        $guard = ' AND HEX(name)=HEX(?) AND days=? AND cents=?';
        array_push($params,$plan['name'],$plan['days'],$plan['cents']);
    }
    $stmt = xgpPaySql($db, "INSERT INTO $orders (order_no,channel,token_hash,sandbox,plan_id,name,days,cents,created_at)
        SELECT ?,?,?,?,id,name,days,cents,? FROM $plans WHERE id=? AND enabled=1$guard", $params);
    if ($stmt->rowCount() !== 1) throw new InvalidArgumentException('套餐已变更或下架，请刷新后重新选择。');
    return $number;
}

function xgpPaySetQr($db, string $number, string $qr): void
{
    if (strlen($qr) > 2048 || !str_starts_with($qr, 'https://') || !filter_var($qr, FILTER_VALIDATE_URL)) {
        throw new InvalidArgumentException('付款二维码无效。');
    }
    $orders = $db->getTable('xgp_pay_orders');
    $order = xgpPayOrder($db,$number);
    if (!$order || $order['route']!=='alipay' || $order['status']!=='pending') return;
    xgpPaySql($db, "UPDATE $orders SET qr=? WHERE order_no=? AND paid_at IS NULL AND qr=''", [$qr,$number]);
}

/** Only the public projection. Never hand a PDO record containing token_hash to a page. */
function xgpPayProjectOrder(array $row, int $now): array
{
    $liveTest = str_starts_with($row['order_no'],'T');
    // Only OPCPay tests buy real duration SKUs. Missing terms still fail
    // closed under the original Alipay 1–10 fen / zero-day constraint.
    $opcTest = $liveTest && ($row['route'] ?? '') === 'opcpay';
    if ($liveTest !== ((int)$row['plan_id']===0) || ($liveTest &&
        ((int)$row['cents']<1 || (int)$row['cents']>($opcTest ? 99999999 : XGP_LIVE_MAX_FEN)
        || ($opcTest ? ((int)$row['days']<1 || (int)$row['days']>36500) : (int)$row['days']!==0)
        || $row['sandbox'] || isset($row['card_id']) || isset($row['card_hash'])))) {
        throw new RuntimeException('实付测试标记与订单不符。');
    }
    $paid = $row['paid_at'] !== null;
    $expires = (int)$row['created_at'] + (int)($row['ttl'] ?? 600);
    $status = match(true) {
        $paid => 'paid',
        !empty($row['cancelled_at']) => 'cancelled',
        !empty($row['review_ref']) => 'review',
        $expires > $now => 'pending',
        default => 'expired',
    };
    $route = $row['route'] ?? 'alipay';
    $ready = $route === 'alipay' || !empty($row['ready_at']);
    $card = '';
    if ($paid && $row['sandbox']) {
        $card = '沙箱模拟卡（不可激活）';
    } elseif ($paid && !$liveTest && is_string($row['card_key']) && hash_equals((string)$row['card_hash'], hash('sha256',$row['card_key']))) {
        // Do not disclose an unrelated card if an administrator deletes a card and its numeric id is reused.
        $card = $row['card_key'];
    }
    return [
        'number'=>$row['order_no'], 'channel'=>$row['channel'], 'sandbox'=>(int)$row['sandbox'],
        'name'=>$row['name'], 'days'=>(int)$row['days'], 'cents'=>(int)$row['cents'], 'status'=>$status,
        'route'=>$route,'expires_at'=>$expires,'marker'=>$route==='balance' ? '' : ($row['marker'] ?? ''), 'ready'=>$ready,
        'base_cents'=>(int)($row['base_cents'] ?? $row['cents']),'interval'=>(int)($row['interval_s'] ?? 10),
        'evidence'=>$row['evidence'] ?? '', 'review_ref'=>$row['review_ref'] ?? '',
        'live_test'=>$liveTest, 'auto_issued'=>$paid && !$liveTest && ($route==='alipay' || !empty($row['auto_issued'])),
        'qr'=>$status === 'pending' && $ready ? $row['qr'] : '', 'created_at'=>(int)$row['created_at'],
        'paid_at'=>(int)$row['paid_at'], 'trade_no'=>(string)$row['trade_no'], 'card_key'=>$card,
    ];
}

/** Null token is for trusted internal calls only. Public lookup must always supply a token. */
function xgpPayOrder($db, string $number, ?string $token = null): ?array
{
    if (!preg_match('/\A[T0-9A-F][0-9A-F]{31}\z/', $number)) return null;
    $orders = $db->getTable('xgp_pay_orders');
    $cards = $db->getTable('card_keys');
    $terms = $db->getTable('xgp_pay_terms');
    $matches = $db->getTable('xgp_pay_matches');
    $cancel = $db->getTable('xgp_pay_cancel');
    $row = xgpPaySql($db, "SELECT t.*,o.*,m.auto_issued,c.card_key,x.cancelled_at FROM $orders o LEFT JOIN $terms t ON t.order_no=o.order_no
        LEFT JOIN $cancel x ON x.order_no=o.order_no
        LEFT JOIN $matches m ON m.order_no=o.order_no
        LEFT JOIN $cards c ON c.id=o.card_id WHERE o.order_no=?",
        [$number])->fetch(PDO::FETCH_ASSOC);
    if (!$row || ($token !== null && !hash_equals($row['token_hash'], hash('sha256',$token)))) return null;
    return xgpPayProjectOrder($row, time());
}

/** Close a buyer-confirmed unpaid transfer only. Keep its original reserved
 * amount through the deadline + reuse buffer. This is not a provider refund. */
function xgpPayCancel($db,string $number,string $token): array
{
    $terms = $db->getTable('xgp_pay_terms');
    $watch = $db->getTable('xgp_pay_watch');
    $cancel = $db->getTable('xgp_pay_cancel');
    $order = xgpPayOrder($db,$number,$token);
    if (!$order || !in_array($order['route'],['balance','bill','hybrid'],true)) throw new InvalidArgumentException('该订单不支持取消。');
    $recipient = xgpPaySql($db,"SELECT recipient FROM $terms WHERE order_no=?",[$number])->fetchColumn();
    $key = xgpPayWatchKey($order['route'],$recipient,$order['channel']);
    $pdo = $db->getPdo();
    $pdo->beginTransaction();
    try {
        xgpPayLockRecipient($db,$recipient,$order['channel']);
        if ($order['route']==='hybrid') xgpPayEnsureWatch($db,$key);
        $fresh = xgpPayOrder($db,$number,$token);
        if (!$fresh) throw new InvalidArgumentException('订单不可用。');
        if ($fresh['status']==='pending') {
            $busy = xgpPaySql($db,"SELECT lease_until FROM $watch WHERE watch_key=?",[$key])->fetchColumn();
            if ((int)$busy>time()) throw new InvalidArgumentException('正在核对到账情况，请稍后再试。');
            xgpPaySql($db,"INSERT INTO $cancel (order_no,cancelled_at) VALUES (?,?)",[$number,time()]);
            $fresh = xgpPayOrder($db,$number,$token);
        }
        $pdo->commit();
        return $fresh;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/**
 * Only call after the provider has confirmed the payment. The first write takes
 * the row lock. A duplicate callback never generates a second card, even if the
 * original one was deleted. A delayed confirmation may settle an expired QR.
 */
function xgpPaySettle($db, string $number, string $tradeNo, int $cents, string $channel): array
{
    $pdo = $db->getPdo();
    $pdo->beginTransaction();
    try {
        xgpPayEnsureWatch($db,'receipts');
        if (xgpPayProofUsed($db,$number,'',$tradeNo)) {
            throw new RuntimeException('该交易已关联其他订单。');
        }
        $order = xgpPayIssueInTransaction($db,$number,$tradeNo,$cents,$channel,null);
        $pdo->commit();
        xgpMailAfterCommit($db);
        return $order;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($e instanceof PDOException) throw new RuntimeException('交易确认失败，请稍后重新查单。', 0, $e);
        throw $e;
    }
}

// The ledger claim, paid flag, generated card and binding must commit (or roll back) together.
function xgpPayIssueInTransaction($db, string $number, string $tradeNo, int $cents, string $channel, ?string $ref): array
{
    if (!preg_match('/\A[0-9A-Za-z_-]{1,64}\z/', $tradeNo) || !preg_match('/\A[0-9a-f]{32}\z/', $channel)
        || !preg_match('/\A[T0-9A-F][0-9A-F]{31}\z/', $number) || $cents < 1 || $cents > 99999999) {
        throw new InvalidArgumentException('支付确认参数无效。');
    }
    $pdo = $db->getPdo();
    $orders = $db->getTable('xgp_pay_orders');
    $cards = $db->getTable('card_keys');
    if (!$pdo->inTransaction()) throw new LogicException('发卡须在支付事务内执行。');
    // Includes balance samples (B...) that never enter the ledger-ID matcher.
    if (xgpPaymentDedupeExists($db)) {
        $sandbox=(int)xgpPaySql($db,"SELECT sandbox FROM $orders WHERE order_no=?",[$number])->fetchColumn();
        if (xgpPaymentDedupeHas($db,[xgpPaymentDedupeDigest('trade',$sandbox,hash('sha256',$tradeNo))])) {
            throw new RuntimeException('该交易已关联其他订单。');
        }
    }
    $now = time();
    $terms = $db->getTable('xgp_pay_terms');
    $guard = $ref===null
        ? "NOT EXISTS (SELECT 1 FROM $terms WHERE order_no=? AND route<>'alipay')"
        : "EXISTS (SELECT 1 FROM $terms WHERE order_no=? AND route<>'alipay' AND review_ref=?)";
    $args = [$tradeNo,$now,$number,$channel,$cents,$number];
    if ($ref!==null) $args[] = $ref;
    $claimed = xgpPaySql($db, "UPDATE $orders SET trade_no=?,paid_at=?,qr=''
        WHERE order_no=? AND channel=? AND cents=? AND paid_at IS NULL AND $guard", $args);
    $order = xgpPayOrder($db, $number);
    if (!$order || ($ref===null)!==($order['route']==='alipay') || ($ref!==null && !hash_equals($order['review_ref'],$ref))
        || $order['channel'] !== $channel || $order['trade_no'] !== $tradeNo
        || $order['cents'] !== $cents || $order['status'] !== 'paid') {
        throw new RuntimeException('订单、交易号、金额或收款配置不匹配。');
    }
    if ($claimed->rowCount() === 1 && !$order['sandbox'] && !$order['live_test']) {
        $days = $order['days'];
        $type = CardKey::typeForPlanDays((int)$days);
        $card = 'IOS' . strtoupper(bin2hex(random_bytes(14)));
        xgpPaySql($db, "INSERT INTO $cards (card_key,card_type,status,expire_days,create_time,remark)
            VALUES (?,?,0,?,?,?)", [$card,$type,$days ?: 36500,date('Y-m-d H:i:s',$now),($order['route']==='opcpay'?'一人付订单 ':'支付宝订单 ') . $number]);
        $cardId = (int)$pdo->lastInsertId();
        $bound = xgpPaySql($db, "UPDATE $orders SET card_id=?,card_hash=? WHERE order_no=? AND card_id IS NULL",
            [$cardId,hash('sha256',$card),$number]);
        if (!$cardId || $bound->rowCount() !== 1) throw new RuntimeException('发卡未完成。');
        $order['card_key'] = $card;
        xgpAffPaid($db,$number,$cents,$cardId,hash('sha256',$card));
        xgpMailIssued($db,$number);
    }
    return $order;
}

// List presentation only: zero lifetime is not necessarily a creation failure.
// Keep the settlement and archive state machine unchanged. OPCPay is optional
// and its table may not exist on stores that never enabled it.
function xgpPayEntryFailedSql($db): string
{
    $table=$db->getTable('xgp_opc_orders');
    $pdo=$db->getPdo();
    try {
        $pdo->query("SELECT phase FROM $table WHERE 1=0");
    } catch (PDOException $e) {
        if ($e->getCode()==='42S02' || ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'
            && str_contains($e->getMessage(),'no such table'))) return '0';
        throw $e;
    }
    return "(CASE WHEN t.route='opcpay' AND o.paid_at IS NULL AND x.cancelled_at IS NULL AND t.review_ref IS NULL
        AND EXISTS(SELECT 1 FROM $table p WHERE p.order_no=o.order_no AND p.phase='FAILED') THEN 1 ELSE 0 END)";
}

function xgpPayList($db, string $search, string $status, int $page, bool $archived=false): array
{
    require_once __DIR__.'/xgp-order-actions.php';
    xgpPayActionsEnsure($db);
    $archive = $db->getTable('xgp_pay_archive');
    $orders = $db->getTable('xgp_pay_orders');
    $cards = $db->getTable('card_keys');
    $now = time();
    $failed = xgpPayEntryFailedSql($db);
    $where = match ($status) {
        'paid' => 'o.paid_at IS NOT NULL',
        'pending' => 'o.paid_at IS NULL AND x.cancelled_at IS NULL AND t.review_ref IS NULL AND o.created_at+COALESCE(t.ttl,600)>(?+0)',
        'failed' => "$failed=1",
        'expired' => "o.paid_at IS NULL AND x.cancelled_at IS NULL AND t.review_ref IS NULL AND o.created_at+COALESCE(t.ttl,600)<=(?+0) AND $failed=0",
        'review' => 'o.paid_at IS NULL AND x.cancelled_at IS NULL AND t.review_ref IS NOT NULL',
        'cancelled' => 'o.paid_at IS NULL AND x.cancelled_at IS NOT NULL',
        '' => '1=1',
        default => throw new InvalidArgumentException('订单状态无效。'),
    };
    $params = in_array($status, ['pending','expired'], true) ? [$now] : [];
    $where .= $archived ? ' AND a.archived_at IS NOT NULL' : ' AND a.archived_at IS NULL';
    $ids=$db->getTable('xgp_pay_order_ids');
    $hasIds=xgpPayHasOrderIds($db);
    $joinIds=$hasIds ? " LEFT JOIN $ids n ON n.order_no=o.order_no" : '';
    $idColumn=$hasIds ? ',n.id AS payment_id' : '';
    $search = trim($search);
    if ($search !== '') {
        $where .= " AND (o.order_no LIKE ? ESCAPE '!' OR o.trade_no LIKE ? ESCAPE '!' OR c.card_key LIKE ? ESCAPE '!'";
        $like = '%' . strtr($search, ['!'=>'!!','%'=>'!%','_'=>'!_']) . '%';
        array_push($params,$like,$like,$like);
        if ($hasIds && xgpPayIsOrderId($search)) {
            $where .= ' OR n.id=?';
            $params[]=$search;
        }
        $where .= ')';
    }
    $terms = $db->getTable('xgp_pay_terms');
    $matches = $db->getTable('xgp_pay_matches');
    $cancel = $db->getTable('xgp_pay_cancel');
    $source = "FROM $orders o LEFT JOIN $terms t ON t.order_no=o.order_no LEFT JOIN $matches m ON m.order_no=o.order_no
        LEFT JOIN $archive a ON a.order_no=o.order_no
        LEFT JOIN $cancel x ON x.order_no=o.order_no
        LEFT JOIN $cards c ON c.id=o.card_id $joinIds WHERE $where";
    $total = (int)xgpPaySql($db, "SELECT COUNT(*) $source", $params)->fetchColumn();
    $offset = max(0, min($page, intdiv($total + 19, 20)) - 1) * 20;
    $rows = xgpPaySql($db, "SELECT t.*,o.*,m.auto_issued,c.card_key,x.cancelled_at,a.revision AS action_revision,a.reissued_at,$failed AS entry_failed$idColumn $source ORDER BY o.created_at DESC,o.order_no DESC LIMIT 20 OFFSET $offset",
        $params)->fetchAll(PDO::FETCH_ASSOC);
    $items = [];
    foreach ($rows as $row) {
        $item = xgpPayProjectOrder($row,$now);
        if ($row['entry_failed']) $item['entry_failed']=true;
        if (isset($row['payment_id'])) $item['payment_id']=(string)$row['payment_id'];
        if ($row['action_revision']) $item['action_revision']=(int)$row['action_revision'];
        if ($row['reissued_at']) {
            $item['reissued_at']=(int)$row['reissued_at'];
            $item['auto_issued']=false;
        }
        if (in_array($item['status'],['review','expired','cancelled'],true)) {
            $item['can_reissue'] = !$row['sandbox'] && !$item['live_test'] && !$row['reissued_at']
                && $row['card_id']===null && $row['card_hash']===null && $row['trade_no']===null;
        }
        $items[] = $item;
    }
    return ['items'=>$items,'total'=>$total];
}

function xgpPayTotals($db): array
{
    $orders = $db->getTable('xgp_pay_orders');
    $today = strtotime('today');
    $yesterday = strtotime('-1 day', $today);
    $month = strtotime('first day of this month', $today);
    $terms = $db->getTable('xgp_pay_terms');
    $cancel = $db->getTable('xgp_pay_cancel');
    $row = xgpPaySql($db, "SELECT
        SUM(CASE WHEN paid_at>=? THEN cents ELSE 0 END) AS today,
        SUM(CASE WHEN paid_at>=? AND paid_at<? THEN cents ELSE 0 END) AS yesterday,
        SUM(CASE WHEN paid_at>=? THEN cents ELSE 0 END) AS month_sum,
        SUM(CASE WHEN paid_at IS NOT NULL THEN cents ELSE 0 END) AS total_sum,
        SUM(CASE WHEN paid_at>=? THEN 1 ELSE 0 END) AS today_count,
        SUM(CASE WHEN paid_at IS NULL AND x.cancelled_at IS NULL AND t.review_ref IS NULL AND created_at+COALESCE(t.ttl,600)>(?+0) THEN 1 ELSE 0 END) AS pending
        FROM $orders o LEFT JOIN $terms t ON t.order_no=o.order_no LEFT JOIN $cancel x ON x.order_no=o.order_no
        WHERE sandbox=0 AND o.plan_id<>0", [$today,$yesterday,$today,$month,$today,time()])->fetch(PDO::FETCH_ASSOC);
    return ['today'=>(int)$row['today'],'yesterday'=>(int)$row['yesterday'],'month'=>(int)$row['month_sum'],
        'all'=>(int)$row['total_sum'],'today_count'=>(int)$row['today_count'],'pending'=>(int)$row['pending']];
}
