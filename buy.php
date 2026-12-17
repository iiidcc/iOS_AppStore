<?php
declare(strict_types=1);

if (!is_file(__DIR__.'/install.lock')) {
    header('Location: ./install.php');
    exit;
}
ini_set('display_errors', '0');
define('IN_SYSTEM', true);
require_once __DIR__.'/config.php';
require_once __DIR__.'/includes/class.database.php';
require_once __DIR__.'/includes/xgp-brand.php';
require_once __DIR__.'/includes/xgp-payment.php';
require_once __DIR__.'/includes/xgp-buy-history.php';
if (session_status()===PHP_SESSION_NONE) session_start();
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'; img-src 'self' data: https:; object-src 'none'");
header('X-Content-Type-Options: nosniff');

function buyJson(array $data, int $status=200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    exit;
}
function buyError(string $msg, int $status=400): void { buyJson(['error'=>$msg], $status); }
function buyField(string $name): string
{
    return is_string($_POST[$name] ?? null) ? trim($_POST[$name]) : '';
}
// Only a public method id and a fingerprint go to checkout. The recipient,
// reconciliation rule, amount policy and payment credentials stay server-side.
function buyPolicy(array $methods, string $method): string
{
    $cfg = $methods[$method];
    $options = xgpPayOptions($cfg, $cfg['route']);
    // Keep quotes from already-open pages valid only when both rules are unchanged.
    if (($options['collection'] ?? '')==='fixed'
        && ($options['distinguish'] ?? '')===($cfg['route']==='balance' ? 'increment' : 'legacy')) {
        unset($options['collection'],$options['distinguish']);
    }
    return hash('sha256', json_encode([
        array_keys($methods), $method, xgpPayChannel($cfg), $cfg['route'], $cfg['env'],
        $options,
    ], JSON_THROW_ON_ERROR));
}
// A quote does not reserve a slot. Creation checks it again under the shared order lock.
function buyLiveOffers($db, array $methods): array
{
    $now = time();
    $byRecipient = $offers = [];
    foreach ($methods as $method=>$cfg) {
        $recipient = xgpPayRecipientKey($cfg);
        $slot = $byRecipient[$recipient] ??= xgpPayLiveSlot($db,$recipient,$now);
        $fen = $slot['cents'];
        $offers[$method] = [
            'amount'=>$fen ? xgpPayMoney($fen) : '',
            'quote'=>$fen ? xgpPayPlanQuote(xgpPayLivePlan($fen)) : '',
            'wait'=>max(0,$slot['refresh_at']-$now),
            'policy'=>buyPolicy($methods,$method),
        ];
    }
    return $offers;
}
function buyResult(array $o, string $token, string $notice=''): void
{
    // Keep this an explicit allowlist, never send the accounting record itself.
    $left = max(0, $o['expires_at']-time());
    $status = $o['status']==='pending' && !$left ? 'expired' : $o['status'];
    $pending = $status==='pending';
    $base = $o['base_cents'];
    $ready = $pending && $o['ready'];
    // A later change to the storefront must not change how this order is paid.
    // IA/ID are internal references for amount matching, not buyer instructions.
    $needsMarker = in_array($o['route'],['bill','hybrid'],true) && !xgpPayAmountMarker((string)$o['marker']);
    $memo = $ready ? xgpPayMemo((string)$o['marker'],$o['number']) : '';
    $prefill = in_array(substr((string)$o['marker'],0,1),['C','N'],true) ? $memo : '';
    if ($ready && $o['route']==='balance') $prefill=xgpPayBalanceMemo($o['qr'],$o['number']);
    // Never expose ledger activity to public buyers or forward arbitrary evidence.
    if ($o['live_test'] && $needsMarker && $notice==='' && in_array($status,['pending','review','expired'],true)
        && function_exists('xgpPayUnlinkedTradeHint')
        && in_array($o['evidence'],[xgpPayUnlinkedTradeHint(false),xgpPayUnlinkedTradeHint(true)],true)) {
        $notice = $o['evidence'].($pending ? '仍在查账，请勿重复付款。' : '已停止查账，请在后台核对。');
    }
    $background = false;
    if ($pending && $o['route']!=='alipay') {
        $db = Database::getInstance();
        $background = xgpPayWorkerHealthy($db,true);
        if (!$background) xgpPayWake($db);
    }
    buyJson(['number'=>$o['number'],'name'=>$o['name'],'days'=>$o['days'],'amount'=>xgpPayMoney($o['cents']),
        'background'=>$background,'live_test'=>$o['live_test'],
        'base'=>xgpPayMoney($base),'extra'=>xgpPayMoney(max(0,$o['cents']-$base)),'route'=>$o['route'],
        'discount'=>xgpPayMoney(max(0,$base-$o['cents'])),'needs_marker'=>$needsMarker,
        'interval'=>$o['interval'],'ready'=>$ready,'marker'=>$needsMarker ? $memo : '','prefill_memo'=>$prefill,
        'status'=>$status,'remaining'=>$pending ? $left : 0,'qr'=>$ready ? $o['qr'] : '',
        'card'=>$status==='paid' ? $o['card_key'] : '','sandbox'=>(bool)$o['sandbox'],
        'receipt'=>$o['number'].'.'.$token,'notice'=>$notice]);
}

$post = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
$admin = !empty($_SESSION['admin_logged_in']);
$liveTest = ($_GET['live_test'] ?? '')==='1';
if ($liveTest && !$admin) buyError('页面不存在。',404);
$db = Database::getInstance();
$secure = xgpPayNotifyUrl()!=='';
$attemptKey = $liveTest ? 'xgp_live_attempts' : 'xgp_pay_attempts';
$csrf = $_SESSION['xgp_buy_csrf'] ??= bin2hex(random_bytes(32));
$plans = $settings = $methods = $cfg = $offers = [];
$active = $sandbox = $transfer = false;
$problem = '';
try {
    $storefront = !$post || buyField('action')==='create' || ($liveTest && buyField('action')==='preview');
    if ($storefront) {
        $settings = array_column($db->fetchAll("SELECT name,value FROM ".$db->getTable('config').
            " WHERE name IN ('site_title','frontend_title','name','sourceicon','payURL','udid_enabled','xgp_pay_route')"), 'value','name');
    }
    if (!$secure) {
        $problem = '请通过本站的 HTTPS 地址访问购卡页。';
    } elseif ($storefront) {
        // Queries and retries of existing orders use the order's frozen terms.
        $methods = xgpPayAvailable($db, $admin, $liveTest);
        if (!$liveTest && ($settings['xgp_pay_route'] ?? '')==='private') $problem='暂不接受新订单';
        if ($methods) {
            xgpPayEnsure($db);
            if ($liveTest && !$post) $offers = buyLiveOffers($db,$methods);
            $active = true;
            if (!$post) {
                $plans = $liveTest ? [xgpPayLivePlan()] : xgpPayPlans($db);
                $cfg = reset($methods);
                $sandbox = $cfg['env']==='sandbox';
                $transfer = $cfg['route']!=='alipay';
            }
        }
    }
} catch (Throwable $e) {
    $active = false;
    $problem = '购卡服务暂不可用，请稍后重试。';
}

if ($post) {
    if (!$secure || !hash_equals($csrf, buyField('csrf')) || ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '')==='cross-site') {
        buyError('请刷新本站购卡页面后操作。',403);
    }
    $action = buyField('action');
    try {
        if ($action==='preview') {
            if (!$liveTest) buyError('页面不存在。',404);
            if (!$active) buyError('实测渠道不可用，请刷新页面。',409);
            buyJson(['offers'=>buyLiveOffers($db,$methods)]);
        }
        if ($action==='forget') {
            xgpBuyForget($liveTest);
            buyJson(['cleared'=>true]);
        }
        $recent = xgpBuyHistory($liveTest);
        if ($action==='history') {
            session_write_close();
            buyJson(['items'=>xgpBuySummaries($db,$recent,$admin)]);
        }
        if ($action==='create') {
            $planField = buyField('plan');
            if ($liveTest ? $planField!=='0' : !preg_match('/\A[1-9][0-9]{0,9}\z/',$planField)) {
                buyError('请刷新页面后重新选择套餐。',409);
            }
            $attempt = buyField('attempt');
            if (!preg_match('/\A[a-f0-9]{32}\z/', $attempt)) buyError('请刷新页面重新选择。');
            $last = $_SESSION[$attemptKey][$attempt] ?? '';
            if ($last!=='' && isset($recent[$last])) {
                $prev = xgpPayOrder($db,$last,$recent[$last]['token']);
                if ($prev && $prev['live_test']===$liveTest && (!$prev['sandbox'] || $admin)) buyResult($prev,$recent[$last]['token']);
            }
            if (!$active) buyError('本站暂未开启在线支付。',403);
            $legacy = !$liveTest && count($methods)===1 && !array_key_exists('pay_method', $_POST);
            $method = $legacy ? array_key_first($methods) : buyField('pay_method');
            if (!isset($methods[$method])) buyError('请选择可用的支付方式，或刷新后重试。',409);
            $cfg = $methods[$method];
            $sandbox = $cfg['env']==='sandbox';
            $transfer = $cfg['route']!=='alipay';
            if ((!$legacy || $transfer || isset($_POST['policy'])) && !hash_equals(buyPolicy($methods,$method),buyField('policy'))) {
                buyError('支付方式或价格规则已变更，请刷新后重新确认。',409);
            }
            if (!xgpPayReserve($db,(string)($_SERVER['REMOTE_ADDR']??''),$liveTest)) buyError('操作频繁，请稍后再试。',429);
            $plan = (int)$planField;
            if (!$transfer) $client = new XgpAlipay($cfg);
            $token = bin2hex(random_bytes(32));
            try { $order = xgpPayCreate($db,$plan,xgpPayChannel($cfg),$token,$sandbox,buyField('quote'),$cfg,$liveTest,true); }
            catch (XgpSalesPaused $e) { buyError('暂不接受新订单。',403); }
            catch (XgpLivePriceChanged $e) { buyJson(['error'=>$e->getMessage(),'reprice'=>true],409); }
            catch (XgpPaymentOverlap $e) {
                buyError($liveTest ? '该账户还有订单处于付款或到账缓冲期，暂不能交叉测试纯余额与其他渠道。请稍后再试，或改用账单核对。' : '收款方式正在切换，请稍后重试或选择其他支付方式。',409);
            }
            catch (OverflowException $e) {
                if ($liveTest) buyJson(['error'=>'¥0.01–¥0.10 的实测金额都在保留期内，请等待金额释放。','reprice'=>true],409);
                buyError('当前可用付款金额已占满，请稍后再试。',409);
            }
            catch (InvalidArgumentException $e) {
                buyError('套餐已更新，请刷新后确认最新价格。',409);
            }
            $number = $order['number'];
            xgpBuyRemember($recent,$order,$token);
            $attempts = $_SESSION[$attemptKey] ?? [];
            $attempts[$attempt] = $number;
            $_SESSION[$attemptKey] = array_slice($attempts,-10,null,true);
            session_write_close();
            if ($transfer) {
                // Wake only after commit, before waiting on the first gateway sample.
                xgpPayWake($db);
                try { $order = xgpPayRefresh($db,$number); }
                catch (Throwable $e) {
                    buyResult($order,$token,'收款信息暂时无法核对，系统将自动重试。请先不要付款。');
                }
                buyResult($order,$token);
            }
            try {
                $subject = $order['name'];
                $qr = $client->precreate($number,$order['cents'],$subject,xgpPayNotifyUrl(),(int)$cfg['timeout']);
                xgpPaySetQr($db,$number,$qr);
                buyResult(xgpPayOrder($db,$number,$token),$token);
            } catch (Throwable $e) {
                buyResult($order,$token,'未取得二维码。如已付款请先查单，不要重复支付。');
            }
        }
        if (!in_array($action,['lookup','poll','refresh','activate','cancel'],true)) buyError('请选择有效操作。');
        $number = strtoupper(buyField('number'));
        $token = $recent[$number]['token'] ?? '';
        if ($action==='lookup' && buyField('receipt')!=='') {
            $parts = explode('.',buyField('receipt'),2);
            $number = strtoupper($parts[0]);
            $token = $parts[1] ?? '';
        }
        $notFound = '未找到匹配的订单，请检查完整查询凭证。';
        $pattern = $liveTest ? '/\AT[0-9A-F]{31}\z/' : '/\A[0-9A-F]{32}\z/';
        if (!preg_match($pattern,$number) || !preg_match('/\A[a-f0-9]{64}\z/',$token)) buyError($notFound,404);
        $order = xgpPayOrder($db,$number,$token);
        if (!$order || $order['live_test']!==$liveTest || ($order['sandbox'] && !$admin)) buyError($notFound,404);
        if ($action==='cancel') {
            if (buyField('unpaid')!=='1') buyError('请先确认未付款。');
            session_write_close();
            try { buyResult(xgpPayCancel($db,$number,$token),$token); }
            catch (InvalidArgumentException $e) { buyError($e->getMessage(),409); }
        }
        if ($action==='lookup' && buyField('receipt')!=='') xgpBuyRemember($recent,$order,$token);
        if ($action==='activate') {
            if ($liveTest || $order['status']!=='paid' || $order['sandbox'] || $order['card_key']==='') buyError('暂无可用卡密。');
            $udid = buyField('udid');
            if ($udid!=='' && !preg_match('/\A(?:[0-9a-f]{8}-[0-9a-f]{16}|[0-9a-f]{40})\z/i',$udid)) buyError('请核对设备 UDID 或留空。');
            $ref = bin2hex(random_bytes(16));
            $list = $_SESSION['xgp_claim_prefills'] ?? [];
            $list[$ref] = ['card'=>$order['card_key'],'udid'=>$udid,'expires'=>time()+600];
            $_SESSION['xgp_claim_prefills'] = array_slice($list,-5,null,true);
            buyJson(['ref'=>$ref]);
        }
        session_write_close();
        if ($action==='refresh' && $order['status']==='pending') {
            try { $order = xgpPayRefresh($db,$number); }
            catch (Throwable $e) { buyResult($order,$token,'暂时无法向支付宝核对，请稍后查询。'); }
        }
        buyResult($order,$token);
    } catch (Throwable $e) {
        buyError($action==='create' ? '暂时无法下单，请刷新页面确认套餐或联系站长。' : '订单暂时无法查询，请稍后重试。',503);
    }
}

$h = static fn($s)=>htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$title = xgpBrandSetting($settings,['frontend_title','site_title','name'],'软件源');
$icon = xgpBrandIconUrl($settings['sourceicon']??'');
$external = ($settings['xgp_pay_route'] ?? '')==='private' ? '' : xgpPurchaseUrl($settings['payURL']??'');
$udid = !$liveTest && $active && ($settings['udid_enabled']??'1')==='1';
$chosen = 0;
foreach ($plans as $i=>$plan) if ($plan['featured']) { $chosen=$i;break; }
$selected = $plans[$chosen]??null;
session_write_close();
$term = static fn($days)=>$liveTest ? '不发卡' : ((int)$days===0?'永久有效':$days.' 天');
$multiple = count($methods)>1;
$first = array_key_first($methods);
$firstAmount = $offers[$first]['amount'] ?? '';
$intro = $multiple ? '选择授权时长和支付方式，付款后在「我的订单」查看卡密。' : '选择授权时长，付款成功后即可领取卡密。';
$heading = $liveTest ? '实付测试' : '购买卡密';
$historyTitle = $liveTest ? '测试订单' : '我的订单';
if ($liveTest) $intro = '仅管理员可用。实付 ¥0.01–¥0.10，到账后只记录结果，不发卡、不激活。';
$choices = [];
if ($selected) foreach ($methods as $id=>$channel) {
    $isTransfer = $channel['route']!=='alipay';
    $rule = $channel['distinguish'] ?? ($channel['route']==='balance' ? 'increment' : 'legacy');
    $memo = in_array($channel['route'],['bill','hybrid'],true) && in_array($rule,['memo','legacy'],true);
    $choices[$id] = ['policy'=>buyPolicy($methods,$id),'rule'=>$rule,'memo'=>$memo];
    $test = $channel['env']==='sandbox';
    if ($liveTest) {
        $choices[$id] += [
            'name'=>$isTransfer ? '支付宝免挂支付' : '支付宝当面付',
            'hint'=>$isTransfer ? implode(' · ', [
                ['fixed'=>'收款码支付','personal'=>'个人转账','scan'=>'扫码转账'][$channel['collection'] ?? 'fixed'],
                ['balance'=>'余额模式','bill'=>'账单模式','hybrid'=>'余额 + 账单'][$channel['route']],
                ['increment'=>'金额递增','decrement'=>'金额递减','memo'=>'固定金额 + 备注码','legacy'=>'金额递增 + 备注码'][$rule],
            ]) : '扫码付款 · 金额自动填入',
            'label'=>'实付金额','button'=>$offers[$id]['amount']!=='' ? '生成 ¥'.$offers[$id]['amount'].' 付款码' : '暂无可用金额',
            'assure'=>'正式收款 · 不发卡 · 不自动退款',
        ];
        continue;
    }
    $choices[$id] += [
        'name'=>$channel['display_name'].($test ? '（沙箱）' : ''),
        'hint'=>$channel['display_description'],
        'label'=>$isTransfer ? '套餐原价' : '应付金额',
        'button'=>$test ? '创建沙箱测试订单' : ($isTransfer ? '下单并查看实付金额' : '立即支付'),
        'assure'=>$test ? '仅管理员测试 · 不发放真实卡密' : ($isTransfer ? ($memo ? '备注码必填' : '一次付清，请勿分笔').' · 到账匹配后自动发卡' : '支付宝收款 · 付款成功自动发卡'),
    ];
}
?>
<!doctype html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<link rel="icon" href="<?= $h($icon) ?>">
<title><?= $heading ?> · <?= $h($title) ?></title>
<link rel="stylesheet" href="assets/css/font-awesome.min.css">
<link rel="stylesheet" href="assets/css/buy.css?v=9">
<script defer src="assets/js/qrcode.js"></script>
<script defer src="assets/js/buy.js?v=14"></script>
<?php if ($udid): ?><script defer src="assets/js/udid.js?v=pay1"></script><?php endif; ?>
</head>
<body data-csrf="<?= $csrf ?>"<?= $liveTest ? ' data-live-test="1"' : '' ?>>
<header class="nav"><div class="wrap bar">
 <a href="index.php" class="brand"><img src="<?= $h($icon) ?>" width="34" height="34" alt=""><span><?= $h($title) ?></span></a>
 <nav><?php if ($liveTest): ?><a href="admin/payments.php?tab=settings">支付设置</a>
 <?php else: ?><a href="index.php">卡密激活</a><a href="app.php">应用中心</a><?php endif; ?>
 <button type="button" class="soft" id="find"><i class="fa fa-list" aria-hidden="true"></i> <?= $historyTitle ?></button></nav>
</div></header>
<main class="wrap">
 <?php if ($active && $sandbox): ?><div class="alert">支付宝沙箱 · 仅管理员可见，测试订单不会发放真实卡密或计入营收。</div><?php endif; ?>
 <div class="intro"><div><h1><?= $heading ?></h1><p><?= $h($intro) ?></p></div>
 <?php if ($liveTest): ?><a href="admin/payments.php?tab=orders">订单管理 →</a>
 <?php else: ?><a href="index.php"><i class="fa fa-key"></i> 已有卡密？去激活 <span>→</span></a><?php endif; ?></div>
 <?php if (!$selected): ?>
 <section class="panel empty">
 <?php if ($liveTest): ?>
 <h2><?= $h($problem ?: '暂无已保存的正式资料') ?></h2>
 <p>请先在支付设置切到「仅管理员实测」，再保存正式应用资料。无需开放购买。</p>
 <a href="admin/payments.php?tab=settings" class="primary">查看支付设置 →</a>
 <?php else: ?>
 <h2><?= $h($problem ?: ($active?'暂无在售套餐':'本站未开启在线支付')) ?></h2>
 <?php if (!$active && $external!==''): ?><a href="<?= $h($external) ?>" rel="noreferrer" class="primary">前往外部发卡平台 →</a><?php endif; ?>
 <p>已付款的订单可以通过「我的订单」找回。</p>
 <?php endif; ?>
 </section>
 <?php else: ?>
 <div class="layout">
 <section class="panel catalog">
 <?php if ($liveTest): ?>
 <input type="radio" name="plan" value="0" data-quote="<?= $h($offers[$first]['quote']) ?>" data-term="不发卡" data-name="<?= $h($selected['name']) ?>" data-price="<?= $h($firstAmount) ?>" checked hidden>
 <h2>正式渠道</h2>
 <dl><?php foreach (['alipay'=>'支付宝当面付','transfer'=>'支付宝免挂支付'] as $key=>$label): ?>
 <div><dt><?= $label ?></dt><dd><?= isset($methods[$key]) ? '可实测' : '暂无可用正式资料' ?></dd></div>
 <?php endforeach; ?></dl>
 <div class="guide"><strong><?= ($settings['xgp_pay_route'] ?? '')==='private' ? '仅管理员实测 · 买家不能新下单' : '实测不会自动暂停原购买入口' ?></strong>
 <p>从 ¥0.01 起，遇到占用就加 ¥0.01，最高 ¥0.10。金额保留到原付款截止时间后 2 分钟，已付或取消也不提前释放。释放后优先用最低可用金额。</p>
 <p>先确认上一笔结果，再切换渠道。纯余额模式不能区分同一账户的其他入账，同一商户建议用账单模式。</p>
 <a href="admin/payments.php?tab=orders">查看后台订单记录 →</a></div>
 <?php else: ?>
 <h2>选择套餐</h2>
 <div class="plans" role="radiogroup" aria-label="授权套餐">
 <?php foreach ($plans as $i=>$p): $price=explode('.',xgpPayMoney($p['cents'])); ?>
 <label class="plan">
  <input type="radio" name="plan" value="<?= (int)$p['id'] ?>" data-quote="<?= xgpPayPlanQuote($p) ?>" data-term="<?= $h($term($p['days'])) ?>" data-name="<?= $h($p['name']) ?>" data-price="<?= $h(xgpPayMoney($p['cents'])) ?>" <?= $chosen===$i?'checked':'' ?>>
  <span class="tile">
   <span class="pname"><?= $h($p['name']) ?><?php if ($p['featured']): ?><em>推荐</em><?php endif; ?></span>
   <b class="price"><small>¥</small><?= $price[0] ?><small>.<?= $price[1] ?></small></b>
   <span class="term"><?= $h($term($p['days'])) ?></span>
   <span class="tick" aria-hidden="true"></span>
  </span>
 </label>
 <?php endforeach; ?>
 </div>
 <div id="udid-field">
  <label for="xgp-device-id" class="field-title">设备 UDID <small>选填</small></label>
  <div class="entry">
   <input id="xgp-device-id" type="text" placeholder="<?= $udid ? '可手动填写 UDID' : '填写后，激活时自动带入' ?>" maxlength="40" autocapitalize="off" autocomplete="off" spellcheck="false">
   <?php if ($udid): ?><div id="udid-actions" hidden><button type="button" id="udid-get" aria-controls="udid-guide" aria-expanded="false">获取 UDID</button></div><?php endif; ?>
  </div>
  <?php if ($udid): ?>
  <form method="post" action="udid.php?action=profile" id="udid-download" hidden>
   <input type="hidden" name="consent" value="udid"><input type="hidden" name="from" value="buy">
  </form>
  <output id="udid-complete" hidden></output>
  <div class="smallrow"><label id="udid-prefs" hidden><input type="checkbox" form="udid-download" name="remember" value="1" id="udid-remember"> 在此浏览器记住 UDID</label>
   <button type="button" id="udid-copy" hidden>复制 UDID</button><button type="button" id="udid-clear" hidden>清除记录</button>
  </div>
  <div id="udid-status" role="status"></div>
  <div id="udid-tip" class="guide" hidden><i class="fa fa-info-circle" aria-hidden="true"></i> 自动获取请用 <strong>iPhone 或 iPad 的 Safari</strong> 打开本页。也可手动填写或留空购买。</div>
  <div id="udid-guide" class="guide" hidden><b id="udid-guide-title">安装描述文件，自动填写 UDID</b>
   <p id="udid-instructions">同意后请在 8 分钟内前往「设置 → 已下载描述文件」确认安装，仅向本站回传 UDID。此操作不会下单或付款。</p>
   <button type="submit" id="udid-consent" form="udid-download">同意并下载描述文件</button>
   <button type="button" id="udid-manual" hidden>手动填写</button>
  </div>
  <?php else: ?><p class="muted">不绑定设备，购买后可自行激活。</p><?php endif; ?>
 </div>
 <?php endif; ?>
 </section>
 <aside>
 <section class="panel summary">
 <h2>确认订单</h2>
 <dl><div><dt><?= $liveTest?'订单类型':'授权套餐' ?></dt><dd id="chosen-name"><?= $h($selected['name']) ?></dd></div>
 <div><dt><?= $liveTest?'到账处理':'有效时长' ?></dt><dd id="chosen-term"><?= $h($term($selected['days'])) ?></dd></div></dl>
 <?php if ($multiple): ?><h3 id="methods-title">选择支付方式</h3><?php endif; ?>
 <div class="methods" <?= $multiple?'role="radiogroup" aria-labelledby="methods-title"':'' ?>>
 <?php foreach ($choices as $id=>$option): ?>
  <label class="pay-option">
   <input type="<?= $multiple?'radio':'hidden' ?>" name="pay_method" value="<?= $h($id) ?>" data-policy="<?= $h($option['policy']) ?>"
    <?php if ($liveTest): ?>data-live-amount="<?= $h($offers[$id]['amount']) ?>" data-live-quote="<?= $h($offers[$id]['quote']) ?>" data-live-wait="<?= (int)$offers[$id]['wait'] ?>"<?php endif; ?>
    data-label="<?= $h($option['label']) ?>" data-button="<?= $h($option['button']) ?>" data-assure="<?= $h($option['assure']) ?>" <?= $multiple && $id===$first?'checked':'' ?>>
   <span class="method"><span class="ali" aria-hidden="true">支</span>
    <span class="method-copy"><?= $h($option['name']) ?><small class="sub"><?= $h($option['hint']) ?></small></span>
    <i class="fa fa-check-circle" aria-hidden="true"></i>
   </span>
  </label>
 <?php endforeach; ?>
 </div>
 <div class="total"><span id="amount-label"><?= $h($choices[$first]['label']) ?></span> <b>¥<span id="amount"><?= $h($liveTest ? ($firstAmount !== '' ? $firstAmount : '—') : xgpPayMoney($selected['cents'])) ?></span></b></div>
 <?php if ($liveTest): ?><p id="live-price-note" class="sub" aria-live="polite"></p><?php endif; ?>
 <div id="pay-rules" aria-live="polite">
 <?php foreach ($methods as $id=>$channel): $isTransfer=$channel['route']!=='alipay'; ?>
  <div class="<?= $isTransfer?'rules':'pay-deadline' ?>" data-rules="<?= $h($id) ?>" <?= $id===$first?'':'hidden' ?>>
   <?php if ($channel['env']==='sandbox' && !$sandbox): ?><div class="alert">仅管理员测试，不发卡。请勿使用真实账户付款。</div><?php endif; ?>
   <strong><i class="fa fa-clock"  aria-hidden="true"></i> 下单后 <?= intdiv((int)$channel['timeout'],60) ?> 分钟内付款</strong>
    <?php if ($isTransfer && ($channel['collection'] ?? 'fixed')==='fixed'): ?>
    <p>使用支付宝扫码后，请手动输入订单显示的实付金额。</p>
    <?php endif; ?>
    <?php if ($isTransfer && $liveTest): ?>
   <p>按本单实付金额一次付清。<?= $choices[$id]['memo']?'请核对备注码。':'无需填写备注。' ?></p>
   <?php elseif ($isTransfer): ?>
   <?php if ($choices[$id]['rule']!=='memo' && (int)$channel['max_cents']>0): ?>
   <p>遇到同额订单时，付款金额按 ¥<?= $h(xgpPayMoney((int)$channel['step_cents'])) ?> <?= $choices[$id]['rule']==='decrement'?'递减，最多减':'递增，最多加' ?> ¥<?= $h(xgpPayMoney((int)$channel['max_cents'])) ?>。请先确认实付金额，再转账。</p>
   <?php else: ?><p>请按订单显示的金额转账，每笔订单只支付一次。</p><?php endif; ?>
   <p><?= $choices[$id]['memo']?'请在付款前核对备注码。':'无需填写备注。' ?>若已付款但未确认，请保留付款凭证联系站长，不要重复付款。</p>
   <?php endif; ?>
  </div>
 <?php endforeach; ?>
 </div>
 <button id="create" class="primary" type="button" aria-describedby="pay-rules<?= $liveTest?' live-price-note':'' ?>"<?= $liveTest && $firstAmount===''?' disabled':'' ?>><i class="fa fa-qrcode"></i> <span id="create-label"><?= $h($choices[$first]['button']) ?></span></button>
 <div class="form-error" id="error" role="alert"></div>
 <p class="assure"><i class="fa fa-lock"></i> <span id="pay-assure"><?= $h($choices[$first]['assure']) ?></span></p>
 </section>
 <?php if (!$liveTest): ?><section class="tips"><h3>购买须知</h3><p>有效期从激活时开始计算。付款后可在「我的订单」查看卡密。换设备或清除浏览器数据前，请先保存查询凭证。</p></section><?php endif; ?>
 </aside>
 </div>
 <?php endif; ?>
 <footer><a href="index.php">返回首页</a> · <a href="app.php">应用中心</a></footer>
</main>
<dialog id="lookup" aria-labelledby="lookup-title">
 <button class="close" type="button" aria-label="关闭">×</button><h2 id="lookup-title"><?= $historyTitle ?></h2>
 <?php if ($liveTest): ?><p class="history-tip">这里显示本次登录最近 10 笔测试订单。完整记录可在后台「订单管理」查看。</p>
 <?php else: ?>
 <p class="history-tip">此浏览器最多保留 10 笔订单的查询凭证，每笔 30 天。<?php if ($admin): ?>沙箱订单仅本次会话可见。<?php endif; ?></p>
 <?php endif; ?>
 <div class="history-tools">
  <button type="button" id="history-refresh"><i class="fa fa-refresh" aria-hidden="true"></i> 刷新状态</button>
  <button type="button" id="history-clear" hidden>清除本机记录</button>
 </div>
 <p id="history-info" role="status"></p>
 <div id="history"></div>
 <form id="recover">
 <label for="receipt">凭证找回订单</label>
 <div class="entry"><input id="receipt" type="password" required placeholder="粘贴完整查询凭证" autocomplete="off" maxlength="97"><button>找回</button></div>
  <?php if (!$liveTest): ?><p>找回后会保存在此浏览器。仅凭订单编号无法查看卡密。</p><?php endif; ?>
 <div id="recover-error" class="form-error" role="alert"></div>
 </form>
</dialog>
<dialog id="checkout" aria-labelledby="pay-title" aria-describedby="detail">
 <button class="close" type="button" aria-label="关闭">×</button>
 <h2 id="pay-title" aria-live="polite">支付宝扫码付款</h2>
 <p id="detail"></p>
 <div id="pay-now" hidden>
  <div id="time" aria-live="off"></div>
  <div id="pay-code" hidden>
   <div id="qrbox"><canvas id="qr" aria-label="支付宝付款二维码"></canvas></div>
   <div id="qr-help">
    <div id="transfer-info" hidden>
     <div class="pay-line"><div><span>实付金额</span><strong>¥<span id="exact"></span></strong></div>
      <button class="soft" type="button" id="copy-amount">复制金额</button>
     </div>
     <p id="adjustment"></p>
     <div class="pay-line" id="marker-row" hidden></div>
    </div>
    <p id="instructions"></p>
    <a id="open-alipay" class="primary" rel="noreferrer" hidden>打开支付宝转账 <i class="fa fa-external-link" aria-hidden="true"></i></a>
    <a id="save" download="alipay-order.png"><i class="fa fa-download" aria-hidden="true"></i> 保存二维码</a>
   </div>
  </div>
 </div>
 <p id="payment-note" role="status" hidden></p>
 <button class="primary" type="button" id="refresh">查询付款结果</button>
 <div id="success" hidden><div class="check" aria-hidden="true">✓</div>
  <p id="card-label">你的卡密</p><p id="card"></p>
  <button type="button" id="copy-card" class="soft" hidden>复制卡密</button>
  <button type="button" id="activate" class="primary" hidden>去激活 →</button>
  <form action="index.php#activate" method="post" id="forward" hidden><input name="claim_prefill" type="hidden"></form>
 </div>
 <p id="feedback" role="status"></p>
 <div class="receipt"><span>订单编号</span><code id="number"></code>
  <button type="button" id="copy-receipt">复制查询凭证</button><p><?= $liveTest?'实付测试仅核对到账，不发卡。':'凭证可用于找回卡密，请妥善保管，不要转发。' ?></p></div>
 <button id="cancel-order" type="button" hidden>取消订单</button>
 <button type="button" id="history-back"><?= $historyTitle ?> →</button>
</dialog>
</body>
</html>
