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
require_once __DIR__.'/includes/xgp-mail.php';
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
// Bind actions to the identity displayed in this tab. The posted address
// guards against a session switch, but is never used as proof of ownership.
function buyMailIdentity(): string
{
    $email = xgpMailVerified();
    if ($email === '' || !hash_equals($email,buyField('buyer'))) {
        buyJson(['error'=>'邮箱验证已失效或已切换，请重新验证。','reset_email'=>true],403);
    }
    return $email;
}
function buyMailToken($db,string $number): string
{
    buyMailIdentity();
    $buyer = xgpMailBuyer();
    $proof = xgpMailSql($db,'SELECT proof FROM '.xgpMailTable($db,'orders').' WHERE order_no=? AND buyer=?',
        [$number,$buyer])->fetchColumn();
    if (!$proof) buyError('该邮箱下未找到对应订单。',404);
    return xgpMailOpen('proof:'.$number.':'.$buyer,$proof);
}
function buyForgetMailView(): void
{
    // A prefill handoff created under the previous address must not outlive
    // switching mailboxes. Keep unrelated, non-email claim handoffs intact.
    foreach (($_SESSION['xgp_claim_prefills'] ?? []) as $ref=>$prefill) {
        if (!empty($prefill['mail'])) unset($_SESSION['xgp_claim_prefills'][$ref]);
    }
}
// One catalogue for both entry points. Optional providers can register their
// own live catalogue and creator; the admin page must never assume penny pricing.
function buyProviders():array
{
    return [
        'alipay'=>['name'=>'支付宝当面付','test'=>'slot','settings'=>'payments.php?tab=settings'],
        'transfer'=>['name'=>'支付宝免挂支付','test'=>'slot','settings'=>'payments.php?tab=settings'],
        'opcpay'=>['name'=>'一人付','test'=>'catalog','settings'=>'opcpay.php',
            'public'=>'xgpOpcMethod','live'=>'xgpOpcLiveMethod','live_create'=>'xgpOpcLiveCreate'],
    ];
}
function buyMethods($db,bool $admin,bool $liveTest,bool $mailEnabled):array
{
    if ($liveTest && !$admin) return [];
    $providers=buyProviders();
    $methods=xgpPayAvailable($db,$admin,$liveTest);
    foreach ($providers as $id=>$provider) {
        $load=$provider[$liveTest?'live':'public']??null;
        if (!$load || (!$liveTest && (!$methods || !$mailEnabled))) continue;
        try {
            $channel=$load($db);
            if (!$channel || ($liveTest && ($channel['env']??'')!=='production')) continue;
            if ($liveTest && $provider['test']==='catalog' && empty($channel['plans'])) continue;
            $methods[$id]=$channel;
        } catch (Throwable $e) { /* A missing optional channel must not block the rest. */ }
    }
    return $methods;
}

// Only a public method id and a fingerprint go to checkout. The recipient,
// reconciliation rule, amount policy and payment credentials stay server-side.
function buyPolicy(array $methods, string $method): string
{
    $cfg = $methods[$method];
    if (isset(buyProviders()[$method]['public'])) return $cfg['policy'];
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
        if (isset($cfg['plans'])) {
            $first=reset($cfg['plans']);
            $offers[$method]=['amount'=>xgpPayMoney($first['cents']),'quote'=>$first['quote'],
                'wait'=>0,'policy'=>buyPolicy($methods,$method)];
            continue;
        }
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
function buyResult(array $o, string $notice=''): void
{
    if ($o['route']==='opcpay') {
        $o=xgpOpcResult(Database::getInstance(),$o);
        if ($notice==='') $notice=$o['evidence'];
    }
    // Keep this an explicit allowlist, never send the accounting record itself.
    $left = max(0, $o['expires_at']-time());
    $status = $o['status']==='pending' && !$left ? 'expired' : $o['status'];
    $pending = $status==='pending';
    $base = $o['base_cents'];
    $ready = $pending && $o['ready'];
    // A later change to the storefront must not change how this order is paid.
    // IA/ID are internal references for amount matching, not buyer instructions.
    $needsMarker = in_array($o['route'],['bill','hybrid'],true) && !xgpPayAmountMarker((string)$o['marker']);
    $memo = $ready && $o['route']!=='opcpay' ? xgpPayMemo((string)$o['marker'],$o['number']) : '';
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
        'purchase_url'=>$ready?($o['purchase_url']??''):'','opc_status'=>$o['opc_status']??'',
        'opc_valid_until'=>$o['live_test'] && $status==='paid' ? (int)($o['opc_valid_until']??0) : 0,
        'base'=>xgpPayMoney($base),'extra'=>xgpPayMoney(max(0,$o['cents']-$base)),'route'=>$o['route'],
        'discount'=>xgpPayMoney(max(0,$base-$o['cents'])),'needs_marker'=>$needsMarker,
        'interval'=>$o['interval'],'ready'=>$ready,'marker'=>$needsMarker ? $memo : '','prefill_memo'=>$prefill,
        'status'=>$status,'remaining'=>$pending ? $left : 0,'qr'=>$ready ? $o['qr'] : '',
        'card'=>$status==='paid' && !$o['sandbox'] && !$o['live_test'] ? $o['card_key'] : '','sandbox'=>(bool)$o['sandbox'],
        'mail'=>!$o['live_test'] && !$o['sandbox'],'receipt'=>'','notice'=>$notice]);
}

$post = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
$admin = !empty($_SESSION['admin_logged_in']);
$liveTest = ($_GET['live_test'] ?? '')==='1';
if ($liveTest && !$admin) buyError('页面不存在。',404);
$providers=buyProviders();
$db = Database::getInstance();
$secure = xgpPayNotifyUrl()!=='';
$attemptKey = $liveTest ? 'xgp_live_attempts' : 'xgp_pay_attempts';
$csrf = $_SESSION['xgp_buy_csrf'] ??= bin2hex(random_bytes(32));
$plans = $settings = $methods = $cfg = $offers = [];
$active = $sandbox = $transfer = false;
$mailReady = false;
$mailPaused = '邮箱验证暂不可用，站内购买已暂停。';
$mailEmail = '';
$problem = '';
$affiliateCodes = false;
try {
    if(!$liveTest) {
        require_once __DIR__.'/includes/xgp-affiliate.php';
        xgpAffEnsure($db);
        xgpAffCapture($db);
        $affiliateCodes = xgpAffCodesEnabled(xgpAffSettings($db));
    }
    $storefront = !$post || buyField('action')==='create' || ($liveTest && buyField('action')==='preview');
    if ($storefront) {
        $settings = array_column($db->fetchAll("SELECT name,value FROM ".$db->getTable('config').
            " WHERE name IN ('site_title','frontend_title','name','sourceicon','payURL','udid_enabled','xgp_pay_route')"), 'value','name');
    }
    if (!$secure) {
        $problem = '请通过本站的 HTTPS 地址访问购卡页。';
    } elseif ($storefront) {
        if (!$liveTest) {
            $mailReady = xgpMailCheckoutReady($db);
            if (!$post) $mailEmail = xgpMailVerified();
        }
        // Queries and retries of existing orders use the order's frozen terms.
        $methods = buyMethods($db,$admin,$liveTest,$mailReady);
        if (!$liveTest && !$mailReady) {
            $methods = array_filter($methods,static fn($m)=>$admin && $m['env']==='sandbox');
            if (!$methods && ($settings['xgp_pay_route'] ?? '')==='alipay') $problem=$mailPaused;
        }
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
        if ($action==='device_cards') {
            if ($liveTest) buyError('该页面不支持设备查询。',403);
            require_once __DIR__.'/includes/xgp-device-cards.php';
            $id=buyField('udid');
            if (!xgpMonitorValidUdid($id)) buyError('请填写 8 位-16 位或旧设备的 40 位 UDID。');
            $verified=buyField('buyer')!=='';
            if ($verified) buyMailIdentity();
            $now=time();
            $window=$_SESSION['xgp_card_reads'] ?? [];
            if (($window['until']??0)<=$now) $window=['until'=>$now+60,'hits'=>0];
            if ($window['hits']>=20) buyError('设备查询过于频繁，请稍后再试。',429);
            ++$window['hits'];
            $_SESSION['xgp_card_reads']=$window;
            buyJson(xgpDeviceCards($db,$id,$verified));
        }
        if ($action==='preview') {
            if (!$liveTest) buyError('页面不存在。',404);
            if (!$active) buyError('实测渠道不可用，请刷新页面。',409);
            buyJson(['offers'=>buyLiveOffers($db,$methods)]);
        }
        if (buyField('receipt')!=='' || buyField('scope')==='legacy' || $action==='forget')
            buyError('请验证下单邮箱。未绑定邮箱的历史订单请联系管理员核对。',403);
        if(!$liveTest&&$action==='affiliate_email_begin') {
            buyMailIdentity();
            require_once __DIR__.'/includes/xgp-affiliate-identity.php';
            xgpAffEmailBegin($db);buyForgetMailView();
            buyJson(['email'=>'','rebind'=>true]);
        }
        if (!$liveTest && in_array($action,['mail_send','mail_verify','mail_logout'],true)) {
            if ($action==='mail_logout') {
                xgpMailLogout();
                unset($_SESSION['xgp_aff_email_change']);
                buyForgetMailView();
                buyJson(['email'=>'']);
            }
            if ($action==='mail_send') {
                if (!xgpMailCheckoutReady($db)) buyError('暂时无法发送验证码，请稍后重试或联系管理员。',503);
                xgpMailSendCode($db,buyField('email'));
                buyJson(['sent'=>true]);
            }
            $email=xgpMailVerify($db,buyField('email'),buyField('code'));
            if(isset($_SESSION['xgp_aff_email_change'])) {
                require_once __DIR__.'/includes/xgp-affiliate-identity.php';
                xgpAffEmailFinish($db);
            }
            buyForgetMailView();
            buyJson(['email'=>$email]);
        }
        if ($action==='mail_claim_history' || $action==='mail_claim_resend') {
            if ($liveTest || !in_array(buyField('scope'),['','email'],true)) buyError('请在「我的订单」中验证收卡邮箱。',403);
            buyMailIdentity();
            if ($action==='mail_claim_history') {
                $page=buyField('page');
                if ($page!=='' && !preg_match('/\A[1-9][0-9]{0,8}\z/',$page)) buyError('请选择有效的页码。');
                buyJson(xgpClaimMailList($db,$page===''?1:(int)$page));
            }
            $ref=buyField('ref');
            if (!preg_match('/\A[a-f0-9]{32}\z/',$ref)) buyError('请重新选择领取记录。');
            if (!xgpMailCheckoutReady($db)) buyError('邮件服务暂不可用，请稍后再试。',503);
            xgpClaimMailResend($db,$ref);
            buyJson(['requested'=>true]);
        }
        // A test session can never stand in for a verified order mailbox.
        $recent = $admin ? xgpBuyHistory($liveTest) : [];
        if ($action==='history') {
            if (!$liveTest && !($admin && buyField('scope')==='sandbox')) {
                if (!in_array(buyField('scope'),['','email'],true)) buyError('请使用邮箱验证查单。',403);
                buyMailIdentity();
                $recent = xgpMailRecent($db);
            }
            session_write_close();
            buyJson(['items'=>xgpBuySummaries($db,$recent,$admin)]);
        }
        if ($action==='create') {
            if(array_key_exists('affiliate_code',$_POST)&&($liveTest||!xgpAffCodesEnabled(xgpAffSettings($db))))buyError('推广码输入已关闭，请刷新页面。',409);
            $planField = buyField('plan');
            $catalog=$liveTest && ($providers[buyField('pay_method')]['test']??'')==='catalog';
            if (($liveTest && !$catalog) ? $planField!=='0' : !preg_match('/\A[1-9][0-9]{0,9}\z/',$planField)) {
                buyError('请刷新页面后重新选择套餐。',409);
            }
            $attempt = buyField('attempt');
            if (!preg_match('/\A[a-f0-9]{32}\z/', $attempt)) buyError('请刷新页面重新选择。');
            $last = $_SESSION[$attemptKey][$attempt] ?? '';
            if ($last!=='') {
                $test = $liveTest || isset($recent[$last]);
                $priorToken = $test ? ($recent[$last]['token'] ?? '') : buyMailToken($db,$last);
                $prev = $priorToken!=='' ? xgpPayOrder($db,$last,$priorToken) : null;
                if (!$prev || $prev['live_test']!==$liveTest || (bool)$prev['sandbox']!==($test && !$liveTest))
                    buyError('此次请求已处理，请查看原订单。',409);
                buyResult($prev);
            }
            if (!$liveTest && !$mailReady && !$methods) buyError($mailPaused,503);
            if (!$active) buyError('本站暂未开启在线支付。',403);
            $legacy = !$liveTest && count($methods)===1 && !array_key_exists('pay_method', $_POST);
            $method = $legacy ? array_key_first($methods) : buyField('pay_method');
            if (!isset($methods[$method])) buyError('请选择可用的支付方式，或刷新后重试。',409);
            $cfg = $methods[$method];
            $sandbox = $cfg['env']==='sandbox';
            $transfer = $cfg['route']!=='alipay';
            $buyer = [];
            if ($catalog) {
                $pricedPlan=array_column($cfg['plans'],null,'id')[(int)$planField]??null;
                if (!$admin || $sandbox || !$pricedPlan || (string)$pricedPlan['cents']!==buyField('confirm_price')
                    || !hash_equals($pricedPlan['quote'],buyField('quote'))) {
                    buyError('请核对平台套餐和实际金额后再确认实测。',409);
                }
            }
            if ($sandbox && !$admin) buyError('该渠道不可用。',403);
            if (!$liveTest && !$sandbox) {
                if (!$mailReady) buyError($mailPaused,503);
                $buyer = ['email'=>buyMailIdentity()];
                if(array_key_exists('affiliate_code',$_POST))$buyer['affiliate_code']=buyField('affiliate_code');
            }
            if ((!$legacy || $transfer || isset($_POST['policy'])) && !hash_equals(buyPolicy($methods,$method),buyField('policy'))) {
                buyError('支付方式或价格规则已变更，请刷新后重新确认。',409);
            }
            if (!xgpPayReserve($db,(string)($_SERVER['REMOTE_ADDR']??''),$liveTest)) buyError('操作频繁，请稍后再试。',429);
            $plan = (int)$planField;
            if (!$transfer) $client = new XgpAlipay($cfg);
            $token = bin2hex(random_bytes(32));
            try {
                if ($catalog) {
                    $order=$providers[$method]['live_create']($db,$plan,$token,buyField('quote'),$attempt,$cfg['policy']);
                } elseif ($method==='opcpay') {
                    if (!$buyer||$liveTest||$sandbox||!in_array($plan,$cfg['plan_ids'],true)) buyError('该套餐无法使用一人付。',409);
                    $order=xgpOpcCreate($db,$plan,$token,buyField('quote'),$buyer,$attempt,$cfg['policy']);
                } else {
                    $order=xgpPayCreate($db,$plan,xgpPayChannel($cfg),$token,$sandbox,buyField('quote'),$cfg,$liveTest,true,$buyer);
                }
            }
            catch (XgpAffiliateInput $e) { buyError($e->getMessage(),409); }
            catch (XgpSalesPaused $e) { buyError('暂不接受新订单。',403); }
            catch (XgpOpcActiveDuration $e) { buyJson(['error'=>$e->getMessage(),'opc_active'=>true],409); }
            catch (XgpLivePriceChanged $e) { buyJson(['error'=>$e->getMessage(),'reprice'=>true],409); }
            catch (XgpPaymentOverlap $e) {
                buyError($liveTest ? '该账户还有订单处于付款或到账缓冲期，暂不能交叉测试纯余额与其他渠道。请稍后再试，或改用账单核对。' : '收款方式正在切换，请稍后重试或选择其他支付方式。',409);
            }
            catch (OverflowException $e) {
                if ($liveTest) buyJson(['error'=>'¥0.01–¥0.10 的实测金额都在保留期内，请等待金额释放。','reprice'=>true],409);
                buyError('当前可用付款金额已占满，请稍后再试。',409);
            }
            catch (InvalidArgumentException $e) {
                if ($method==='opcpay') buyError($e->getMessage(),409);
                buyError('套餐已更新，请刷新后确认最新价格。',409);
            }
            $number = $order['number'];
            if ($liveTest || $sandbox) xgpBuyRemember($recent,$order,$token);
            $attempts = $_SESSION[$attemptKey] ?? [];
            $attempts[$attempt] = $number;
            $_SESSION[$attemptKey] = array_slice($attempts,-10,null,true);
            session_write_close();
            if ($method==='opcpay' || $catalog) buyResult($order);
            if ($transfer) {
                // Wake only after commit, before waiting on the first gateway sample.
                xgpPayWake($db);
                try { $order = xgpPayRefresh($db,$number); }
                catch (Throwable $e) {
                    buyResult($order,'收款信息暂时无法核对，系统将自动重试。请先不要付款。');
                }
                buyResult($order);
            }
            try {
                $subject = $order['name'];
                $qr = $client->precreate($number,$order['cents'],$subject,xgpPayNotifyUrl(),(int)$cfg['timeout']);
                xgpPaySetQr($db,$number,$qr);
                buyResult(xgpPayOrder($db,$number,$token));
            } catch (Throwable $e) {
                buyResult($order,'未取得二维码。如已付款请先查单，不要重复支付。');
            }
        }
        if (!in_array($action,['lookup','poll','refresh','activate','cancel','mail_resend'],true)) buyError('请选择有效操作。');
        $number = strtoupper(buyField('number'));
        $notFound = '未找到对应订单，请确认下单邮箱。';
        $pattern = $liveTest ? '/\AT[0-9A-F]{31}\z/' : '/\A[0-9A-F]{32}\z/';
        if (!preg_match($pattern,$number)) buyError($notFound,404);
        $bound = !$liveTest && !isset($recent[$number]);
        $token = $bound ? buyMailToken($db,$number) : ($recent[$number]['token'] ?? '');
        if (!preg_match('/\A[a-f0-9]{64}\z/',$token)) buyError($notFound,404);
        $order = xgpPayOrder($db,$number,$token);
        if (!$order || $order['live_test']!==$liveTest || (bool)$order['sandbox']!==(!$bound && !$liveTest)) buyError($notFound,404);
        if ($action==='mail_resend') {
            if (!$bound || $liveTest || $order['sandbox'] || $order['status']!=='paid' || empty($order['card_key'])) {
                buyError('该订单暂不可重发卡密。',409);
            }
            if (!xgpMailCheckoutReady($db)) buyError('邮件服务暂不可用，请稍后再试。',503);
            xgpMailResend($db,$number);
            buyJson(['requested'=>true]);
        }
        if ($action==='cancel') {
            if (buyField('unpaid')!=='1') buyError('请先确认未付款。');
            session_write_close();
            try {
                buyResult($order['route']==='opcpay'
                    ? xgpOpcCancel($db,$number,$token)
                    : xgpPayCancel($db,$number,$token));
            }
            catch (InvalidArgumentException $e) { buyError($e->getMessage(),409); }
        }
        if ($action==='activate') {
            if ($liveTest || $order['status']!=='paid' || $order['sandbox'] || $order['card_key']==='') buyError('暂无可用卡密。');
            $udid = buyField('udid');
            if ($udid!=='' && !preg_match('/\A(?:[0-9a-f]{8}-[0-9a-f]{16}|[0-9a-f]{40})\z/i',$udid)) buyError('请核对设备 UDID 或留空。');
            $ref = bin2hex(random_bytes(16));
            $list = $_SESSION['xgp_claim_prefills'] ?? [];
            $list[$ref] = ['card'=>$order['card_key'],'udid'=>$udid,
                'expires'=>min(time()+600,(int)$_SESSION['xgp_mail_verified']['until']),
                'mail'=>true];
            $_SESSION['xgp_claim_prefills'] = array_slice($list,-5,null,true);
            buyJson(['ref'=>$ref]);
        }
        session_write_close();
        if ($action==='refresh' && ($order['status']==='pending' ||
            ($order['route']==='opcpay' && $order['status']==='cancelled'))) {
            try { $order = xgpPayRefresh($db,$number); }
            catch (Throwable $e) { buyResult($order,'暂时无法核对支付结果，请稍后查询。'); }
        }
        buyResult($order);
    } catch (InvalidArgumentException $e) {
        if (str_starts_with($action,'mail_')) buyError($e->getMessage());
        buyError('订单信息不完整，请刷新页面后重试。');
    } catch (Throwable $e) {
        buyError($action==='create' ? '暂时无法下单，请刷新页面确认套餐或联系站长。' : '订单暂时无法查询，请稍后重试。',503);
    }
}

$h = static fn($s)=>htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$title = xgpBrandSetting($settings,['frontend_title','site_title','name'],'软件源');
$icon = xgpBrandIconUrl($settings['sourceicon']??'');
$external = ($settings['xgp_pay_route'] ?? 'external')==='external' ? xgpPurchaseUrl($settings['payURL']??'') : '';
$udid = !$liveTest && $active && ($settings['udid_enabled']??'1')==='1';
$chosen = 0;
foreach ($plans as $i=>$plan) if ($plan['featured']) { $chosen=$i;break; }
$selected = $plans[$chosen]??null;
// A native profile POST needs the site's Origin. no-referrer makes it "null".
// Keep the stricter default on API, test and inactive checkout responses.
if ($udid && $selected) header('Referrer-Policy: same-origin');
session_write_close();
$term = static fn($days)=>$liveTest ? '不发卡' : ((int)$days===0?'永久有效':$days.' 天');
$multiple = count($methods)>1;
$first = array_key_first($methods);
$firstAmount = $offers[$first]['amount'] ?? '';
$intro = $multiple ? '选择授权时长和支付方式，付款后在「我的订单」查看卡密。' : '选择授权时长，付款成功后即可领取卡密。';
$heading = $liveTest ? '实付测试' : '购买卡密';
$historyTitle = $liveTest ? '测试订单' : '我的订单';
$mailUI = !$liveTest;
$requireMail = !$liveTest && (bool)array_filter($methods,static fn($m)=>$m['env']!=='sandbox');
if ($requireMail) $intro = '选择套餐，验证收件邮箱。付款后将自动发送卡密，也可在「我的订单」查看。';
if ($liveTest) $intro = '仅管理员可用。金额以选中渠道为准，到账后只记录结果，不发本站卡密、不激活。';
$choices = [];
if ($selected) foreach ($methods as $id=>$channel) {
    if ($liveTest && isset($channel['plans'])) {
        $choices[$id]=['policy'=>buyPolicy($methods,$id),'name'=>$channel['display_name']?:$providers[$id]['name'],
            'hint'=>'平台时长包 · 按套餐原价实付','label'=>'套餐实付','button'=>'确认套餐和金额',
            'assure'=>'真实付款 · 不发本站卡密 · 不自动退款'];
        continue;
    }
    if ($id==='opcpay') {
        // Only the eligible local plan IDs go to the browser. A server-side
        // recheck still controls the final SKU, amount and payment channel.
        if ($liveTest || !$requireMail || !$mailReady || $channel['env']!=='production') continue;
        $eligible=[];
        foreach ($plans as $p) {
            if ($p['days']>0 && in_array($p['id'],$channel['plan_ids'],true)) $eligible[]=$p['id'];
        }
        if (!$eligible) continue;
        $choices[$id] = [
            'policy'=>buyPolicy($methods,$id),'plan_ids'=>$eligible,
            'name'=>$channel['display_name'] ?: '一人付',
            'hint'=>$channel['display_description'] ?: '支付宝扫码或打开官方付款页',
            'label'=>'应付金额','button'=>'生成付款码','assure'=>'付款与权益核实后自动发卡',
        ];
        continue;
    }
    $isTransfer = $channel['route']!=='alipay';
    $rule = $channel['distinguish'] ?? ($channel['route']==='balance' ? 'increment' : 'legacy');
    $memo = in_array($channel['route'],['bill','hybrid'],true) && in_array($rule,['memo','legacy'],true);
    $choices[$id] = ['policy'=>buyPolicy($methods,$id),'rule'=>$rule,'memo'=>$memo];
    $test = $channel['env']==='sandbox';
    if ($liveTest) {
        $choices[$id] += [
            'name'=>$channel['display_name'] ?: $providers[$id]['name'],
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
// Sort only the rendered options; do not change the method set used for order quotes.
$displayOrder = xgpPayMethodOrder($db);
$providers = xgpPaySortChoices($providers, $displayOrder);
$choices = xgpPaySortChoices($choices, $displayOrder);
if (!$liveTest && $admin) {
    $choices = array_filter($choices, static fn($opt, $id) =>
        $methods[$id]['env'] !== 'sandbox', ARRAY_FILTER_USE_BOTH) + $choices;
}
$multiple = count($choices)>1;
if ($selected && !$choices) {
    $selected=null;
    $problem='该套餐暂时没有可用的支付方式。';
}
if ($selected) {
    $first=array_key_first($choices);
    foreach ($choices as $id=>$option) {
        if (!isset($option['plan_ids']) || in_array($selected['id'],$option['plan_ids'],true)) {
            $first=$id;
            break;
        }
    }
    if ($liveTest && is_string($_GET['channel']??null) && isset($choices[$_GET['channel']])) $first=$_GET['channel'];
    $firstAmount=$offers[$first]['amount']??'';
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
<link rel="stylesheet" href="assets/css/buy.css?v=111">
<script defer src="assets/js/qrcode.js"></script>
<?php if ($mailUI): ?><script defer src="assets/js/buy-mail.js?v=4"></script><?php endif; ?>
<script defer src="assets/js/buy.js?v=112"></script>
<?php if ($udid): ?><script defer src="assets/js/udid.js?v=pay1"></script><?php endif; ?>
</head>
<body data-csrf="<?= $csrf ?>"<?= $liveTest ? ' data-live-test="1"' : '' ?>>
<?php if ($mailUI): ?>
<template id="mail-template" data-ready="<?= $mailReady?'1':'0' ?>" data-email="<?= $h($mailEmail) ?>" data-rebind="<?= isset($_SESSION['xgp_aff_email_change'])?'1':'0' ?>">
 <div class="mail-inputs">
  <div class="entry">
   <input type="email" name="email" aria-label="收件邮箱" placeholder="请输入收件邮箱" required maxlength="254" autocomplete="email" autocapitalize="none" spellcheck="false">
   <button type="button" class="send-code">发送验证码</button>
  </div>
  <div class="entry mail-code" hidden>
   <input type="text" name="code" aria-label="邮箱验证码" placeholder="6 位邮箱验证码" autocomplete="one-time-code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6">
   <button type="submit">验证邮箱</button>
  </div>
 </div>
 <div class="mail-confirmed" hidden>
  <span><i class="fa fa-check-circle" aria-hidden="true"></i> <strong></strong> 已验证</span>
  <button type="button" class="mail-switch">切换邮箱</button>
  <details><summary>改绑客户邮箱</summary><p>验证原邮箱后开始改绑，接下来验证的新邮箱将接替客户身份并保留推广归属。原卡密的收卡邮箱和历史订单保持原记录，不会转赠卡密。</p><button type="button" class="mail-rebind">开始改绑，验证新邮箱</button></details>
 </div>
 <p class="mail-feedback" role="status"></p>
</template>
<?php endif; ?>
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
 <p>请在支付管理保存正式渠道资料或读取平台套餐，无需开放购买。</p>
 <dl><?php foreach ($providers as $provider): ?>
 <div><dt><?= $h($provider['name']) ?></dt><dd><a href="admin/<?= $h($provider['settings']) ?>">查看设置 →</a></dd></div>
 <?php endforeach; ?></dl>
 <?php else: ?>
 <h2><?= $h($problem ?: ($active?'暂无在售套餐':'本站未开启在线支付')) ?></h2>
 <?php if (!$active && $external!==''): ?><a href="<?= $h($external) ?>" rel="noreferrer" class="primary">前往外部发卡平台 →</a><?php endif; ?>
 <p>在「我的订单」验证邮箱即可找回站内购买、活动领取或管理员手动发放的卡密。站外购买的卡密在本站激活后，可在「设备查卡」查询授权。</p>
 <?php endif; ?>
 </section>
 <?php else: ?>
 <div class="layout">
 <section class="panel catalog">
 <?php if ($liveTest): ?>
 <input type="radio" name="plan" value="0" data-quote="<?= $h($offers[$first]['quote']) ?>" data-term="不发卡" data-name="<?= $h($selected['name']) ?>" data-price="<?= $h($firstAmount) ?>" <?= isset($methods[$first]['plans'])?'':'checked' ?> hidden>
 <h2>正式渠道</h2>
 <?php if (($_GET['channel']??'')==='opcpay' && !isset($methods['opcpay'])): ?>
 <p class="alert">一人付暂无可用时长包，请先在支付管理读取套餐。下方其他渠道不能代替一人付实测。</p>
 <?php endif; ?>
 <dl id="live-channels"><?php foreach ($providers as $key=>$provider): ?>
 <div><dt><?= $h($provider['name']) ?></dt><dd><?php if (isset($methods[$key])): ?>
 <?= $provider['test']==='catalog'?'可实测 · 套餐原价':'可实测 · ¥0.01–¥0.10' ?>
 <?php else: ?><a href="admin/<?= $h($provider['settings']) ?>"><?= $provider['test']==='catalog'?'请先读取套餐':'暂无可用正式资料' ?> →</a><?php endif; ?></dd></div>
 <?php endforeach; ?></dl>
 <?php foreach ($methods as $id=>$method): if (!isset($method['plans'])) continue; ?>
 <div data-live-catalog="<?= $h($id) ?>" class="live-plans" <?= $id===$first?'':'hidden' ?>>
 <h3><?= $h($providers[$id]['name']) ?> · 选择平台套餐</h3>
 <div class="plans" role="radiogroup" aria-label="实测时长包">
 <?php foreach ($method['plans'] as $i=>$p): $price=explode('.',xgpPayMoney($p['cents'])); ?>
 <label class="plan">
  <input type="radio" name="plan" value="<?= (int)$p['id'] ?>" data-quote="<?= $h($p['quote']) ?>" data-cents="<?= (int)$p['cents'] ?>" data-term="核验权益 · 不发卡" data-name="<?= $h($p['name']) ?>" data-price="<?= $h(xgpPayMoney($p['cents'])) ?>" <?= $id===$first && $i===0?'checked':'' ?>>
  <span class="tile">
   <span class="pname"><?= $h($p['name']) ?></span>
   <b class="price"><small>¥</small><?= $price[0] ?><small>.<?= $price[1] ?></small></b>
   <span class="term">平台原价</span><span class="tick" aria-hidden="true"></span>
  </span>
 </label>
 <?php endforeach; ?>
 </div>
 <p class="sub">实际购买所选时长包，平台可能产生真实权益。本站仅核验付款及权益，不发卡、不发邮件、不自动退款。</p>
 </div>
 <?php endforeach; ?>
 <div class="guide"><strong><?= ($settings['xgp_pay_route'] ?? '')==='private' ? '仅管理员实测 · 买家不能新下单' : '实测不会自动暂停原购买入口' ?></strong>
 <div id="live-slot-guide" <?= isset($methods[$first]['plans'])?'hidden':'' ?>>
 <p>从 ¥0.01 起，遇到占用就加 ¥0.01，最高 ¥0.10。金额保留到原付款截止时间后 2 分钟，已付或取消也不提前释放。释放后优先用最低可用金额。</p>
 <p>先确认上一笔结果，再切换渠道。纯余额模式不能区分同一账户的其他入账，同一商户建议用账单模式。</p>
 </div>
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
 <?php if ($requireMail): ?>
 <form class="mail-box" id="mail-checkout" hidden>
  <h3>收件邮箱 <small>必填</small></h3>
  <div class="mail-controls"></div>
  <p class="muted">付款后，卡密和站点通知发送到此邮箱。无需注册，验证后即可查单。</p>
 </form>
 <?php endif; ?>
 <?php if ($affiliateCodes && $requireMail): ?>
 <div class="entry"><label for="affiliate-code">推广码（选填）</label><input id="affiliate-code" maxlength="32" autocomplete="off" spellcheck="false" placeholder="已有永久归属不会改变"></div>
 <?php endif; ?>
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
  <label class="pay-option" <?= !$liveTest && isset($option['plan_ids']) && !in_array($selected['id'],$option['plan_ids'],true)?'hidden':'' ?>>
   <input type="<?= $multiple?'radio':'hidden' ?>" name="pay_method" value="<?= $h($id) ?>" data-policy="<?= $h($option['policy']) ?>"
    <?php if (isset($option['plan_ids'])): ?>data-plan-ids="<?= $h(implode(',',$option['plan_ids'])) ?>"<?php endif; ?>
    <?php if ($liveTest): ?>data-live-kind="<?= $h($providers[$id]['test']) ?>"<?php endif; ?>
    <?php if ($liveTest): ?>data-live-amount="<?= $h($offers[$id]['amount']) ?>" data-live-quote="<?= $h($offers[$id]['quote']) ?>" data-live-wait="<?= (int)$offers[$id]['wait'] ?>"<?php endif; ?>
    data-verify="<?= $requireMail && $methods[$id]['env']!=='sandbox' ? '1' : '0' ?>" data-label="<?= $h($option['label']) ?>" data-button="<?= $h($option['button']) ?>" data-assure="<?= $h($option['assure']) ?>" <?= $multiple && $id===$first?'checked':'' ?>>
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
 <?php foreach ($choices as $id=>$option): $channel=$methods[$id]; ?>
  <?php if ($id==='opcpay'): ?>
  <div class="rules" data-rules="opcpay" <?= $id===$first?'':'hidden' ?>>
   <strong><i class="fa fa-shield" aria-hidden="true"></i> 官方付款页</strong>
   <p><?= $liveTest?'按平台原价实付，非一分钱测试。结果可在「测试订单」查看。':'请核对时长包和金额。时长包有效期内不能通过一人付续购或换套餐。已付款请在「我的订单」查看。' ?></p>
  </div>
  <?php continue; endif; $isTransfer=$channel['route']!=='alipay'; ?>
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
 <?php if ($requireMail): ?><section class="tips"><h3>购买须知</h3><p>有效期从激活时开始计算。请使用本人邮箱下单，换设备后可在「我的订单」验证同一邮箱找回卡密。若订单归属推广员，该推广员可查看本单邮箱、订单号和关联设备 UDID，用于售后服务。</p></section><?php endif; ?>
 </aside>
 </div>
 <?php endif; ?>
 <footer><a href="index.php">返回首页</a> · <a href="app.php">应用中心</a></footer>
</main>
<dialog id="lookup" aria-labelledby="lookup-title">
 <button class="close" type="button" aria-label="关闭">×</button><h2 id="lookup-title"><?= $historyTitle ?></h2>
 <?php if ($mailUI): ?>
 <div class="query-switch" role="group" aria-label="查询方式">
  <button type="button" id="order-mode" aria-pressed="true" aria-controls="mail-lookup history"><i class="fa fa-shopping-cart" aria-hidden="true"></i> 购买记录</button>
  <button type="button" id="claim-mode" aria-pressed="false" aria-controls="mail-lookup claim-records"><i class="fa fa-gift" aria-hidden="true"></i> 领取记录</button>
  <button type="button" id="device-mode" aria-pressed="false" aria-controls="device-lookup"><i class="fa fa-mobile" aria-hidden="true"></i> 设备查卡</button>
 </div>
 <section id="device-lookup" data-view="<?= $admin?'admin':'buyer' ?>" hidden>
  <form id="device-form" method="post" autocomplete="off">
   <label for="device-query">设备 UDID</label>
   <div class="entry">
    <input id="device-query" placeholder="输入激活时绑定的 UDID" maxlength="40" required autocapitalize="off" spellcheck="false" aria-describedby="device-hint">
    <button type="submit" id="device-submit">查询授权</button>
   </div>
  </form>
  <p id="device-hint" class="muted"><?= $admin?'管理员视图 · 显示已绑定的完整卡密及关联的本站订单。':'在网站或签名工具激活后即可查询。找回本站卡密，请在「购买记录」或「领取记录」验证对应邮箱。' ?></p>
  <p role="status" id="device-message"></p>
  <div id="device-results"></div>
 </section>
 <form class="mail-box" id="mail-lookup" method="post">
  <h3 id="mail-lookup-label">验证下单邮箱</h3>
  <div class="mail-controls"></div>
  <p class="muted" id="mail-tip">验证后可查看该邮箱最近 200 笔站内订单和完整卡密。已激活的站外卡请选择「设备查卡」。</p>
  <p class="muted" id="claim-tip" hidden>这里显示活动领取和管理员手动发放的卡密。补发只发送原卡密，不会发放新卡。</p>
 </form>
 <?php if ($admin && (xgpBuyHistory(false) || array_filter($methods,static fn($m)=>$m['env']==='sandbox'))): ?>
 <button type="button" id="sandbox-history">查看会话沙箱订单</button>
 <?php endif; ?>
 <?php else: ?>
 <p class="history-tip">这里显示本次登录最近 10 笔测试订单。完整记录可在后台「订单管理」查看。</p>
 <?php endif; ?>
 <div class="history-tools">
  <button type="button" id="history-refresh"><i class="fa fa-refresh" aria-hidden="true"></i> 刷新状态</button>
 </div>
 <p id="history-info" role="status"></p>
 <div id="history"></div>
 <?php if ($mailUI): ?><div id="claim-records"></div><?php endif; ?>
 <div id="recover-error" class="form-error" role="alert"></div>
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
    <a id="open-opcpay" class="primary" rel="noopener noreferrer" target="_blank" hidden><span id="opc-open-label">打开官方付款页</span> <i class="fa fa-external-link" aria-hidden="true"></i></a>
    <a id="save" download="alipay-order.png"><i class="fa fa-download" aria-hidden="true"></i> 保存二维码</a>
   </div>
  </div>
 </div>
 <p id="payment-note" role="status" hidden></p>
 <div id="payment-actions">
  <button class="primary" type="button" id="refresh">查询付款结果</button>
  <button id="opc-cancel" type="button" hidden>取消订单</button>
 </div>
 <div id="success" hidden><div class="check" aria-hidden="true">✓</div>
  <p id="card-label">你的卡密</p><p id="card"></p>
  <button type="button" id="copy-card" class="soft" hidden>复制卡密</button>
  <button type="button" id="activate" class="primary" hidden>去激活 →</button>
  <?php if ($mailUI): ?><button type="button" id="mail-resend" hidden>重发卡密至原邮箱</button><?php endif; ?>
  <form action="index.php#activate" method="post" id="forward" hidden><input name="claim_prefill" type="hidden"></form>
 </div>
 <p id="feedback" role="status"></p>
 <div class="receipt"><span>订单编号</span><code id="number"></code>
  <?php if ($liveTest): ?><p>实付测试仅核对到账，不发卡。</p>
  <?php else: ?><p id="mail-help" hidden>请在「我的订单」验证下单邮箱找回本单。</p><?php endif; ?></div>
 <button id="cancel-order" type="button" hidden>取消订单</button>
 <button type="button" id="history-back"><?= $historyTitle ?> →</button>
</dialog>
</body>
</html>
