<?php
declare(strict_types=1);
ini_set('display_errors','0');
if(!is_file(__DIR__.'/install.lock')){http_response_code(404);exit;}
define('IN_SYSTEM',true);
// Separate cookie and session namespace from buyers and site administrators.
ini_set('session.use_strict_mode','1');
session_name('xgp_partner_session');
session_set_cookie_params(['lifetime'=>0,'path'=>rtrim(str_replace('\\','/',dirname($_SERVER['SCRIPT_NAME']??'/partners.php')),'/').'/','secure'=>true,'httponly'=>true,'samesite'=>'Lax']);
require_once __DIR__.'/config.php';
require_once __DIR__.'/includes/class.database.php';
require_once __DIR__.'/includes/xgp-affiliate-access.php';
require_once __DIR__.'/includes/xgp-affiliate-ui.php';
require_once __DIR__.'/includes/xgp-payment.php';
require_once __DIR__.'/includes/xgp-brand.php';
if(session_status()!==PHP_SESSION_ACTIVE)session_start();
header('Cache-Control: private, no-store, max-age=0');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow, noarchive');
$signup=($_GET['register']??'')==='1';
$setup=$signup||($_GET['setup']??'')==='1';
$connect=$setup?"connect-src 'self'; ":'';
header("Content-Security-Policy: default-src 'none'; ".$connect."style-src 'self'; script-src 'self'; img-src 'self' data: blob: https:; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
$h=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$field=static fn(string $key)=>is_string($_POST[$key]??null)?$_POST[$key]:'';
$db=Database::getInstance();$error='';$a=null;$rows=[];$withdrawals=[];$balance=[];
$cfg=['minimum'=>0,'withdraw'=>0];$brand='软件源';$icon='';
$notice=$_SESSION['xgp_aff_notice']??'';unset($_SESSION['xgp_aff_notice']);
$tabs=['overview'=>'收益概览','promotion'=>'推广链接','orders'=>'订单明细','withdraw'=>'提现管理'];
$accountTabs=['notifications','password'];
$tab=is_string($_GET['tab']??null)&&(isset($tabs[$_GET['tab']])||in_array($_GET['tab'],$accountTabs,true))?$_GET['tab']:'overview';
$filters=[];$listing=['rows'=>[],'total'=>0,'page'=>1,'pages'=>1];$customers=[];
$originTab=($_GET['origin_tab']??'')==='promotion'?'promotion':'';
$returnFilters=[];
if(is_string($_GET['back']??null)&&strlen($_GET['back'])<=4096){
    parse_str($_GET['back'],$returnInput);
    try {$returnFilters=xgpAffFilters($returnInput);}catch(InvalidArgumentException $e){$returnFilters=[];}
}
$backQuery=http_build_query($returnFilters);
$returnUrl=xgpAffQueryUrl('partners.php',$returnFilters,['tab'=>'promotion']);
$page=1;
$url=static function(array $extra=[])use(&$filters,$tab,$originTab,$backQuery):string{return xgpAffQueryUrl('partners.php',array_merge($filters,['tab'=>$tab],$originTab!==''?['origin_tab'=>$originTab,'back'=>$backQuery]:[]),$extra);};
if($setup&&($_SERVER['REQUEST_METHOD']??'GET')==='POST'){
    header('Content-Type: application/json; charset=utf-8');
    try{
        if(xgpPayNotifyUrl()===''||empty($_SESSION['xgp_aff_csrf'])||!hash_equals($_SESSION['xgp_aff_csrf'],$field('csrf')))
            throw new XgpAffiliateInput('会话已失效，请重新打开邮件中的链接。');
        $action=$field('action');
        xgpAffLimit($db,'setup:'.($_SERVER['REMOTE_ADDR']??''),60,900);
        if($signup){
            if($action==='inspect_invite'){
                $info=xgpAffInviteLookup($db,$field('ticket'));
                $result=['invited'=>true,'bound'=>$info['address']!=='','until'=>date('Y-m-d H:i',(int)$info['expires_at'])];
            }elseif($action==='invite_code'){
                xgpAffSendInviteCode($db,$field('ticket'),$field('email'));
                $result=['sent'=>true];
            }elseif($action==='register'){
                xgpAffRegister($db,$field('ticket'),$field('label'),$field('login'),$field('code'),$field('email'),$field('pin'),$field('new_password'),$field('confirm_password'));
                unset($_SESSION['xgp_aff_auth'],$_SESSION['xgp_aff_csrf']);
                session_regenerate_id(true);
                $_SESSION['xgp_aff_notice']='推广员注册成功，请用刚设置的账号和密码登录。';
                $result=['done'=>true];
            }else throw new XgpAffiliateInput('无效的邀请操作。');
        }elseif($action==='inspect_setup'){
            $info=xgpAffSetupLookup($db,$field('ticket'));
            $result=['login'=>$info['login'],'first'=>$info['pending']];
        }elseif($action==='finish_setup'){
            xgpAffFinishSetup($db,$field('ticket'),$field('new_password'),$field('confirm_password'));
            unset($_SESSION['xgp_aff_auth'],$_SESSION['xgp_aff_csrf']);
            session_regenerate_id(true);
            $_SESSION['xgp_aff_notice']='密码已设置成功，请使用新密码登录。';
            $result=['done'=>true];
        }else throw new XgpAffiliateInput('操作无效。');
    }catch(InvalidArgumentException $e){$result=['error'=>$e->getMessage()];}
    catch(Throwable $e){$result=['error'=>'暂时无法处理，请重新打开原链接或联系管理员。'];}
    echo json_encode($result,JSON_THROW_ON_ERROR);exit;
}
try {
    if(xgpPayNotifyUrl()==='')throw new XgpAffiliateInput('请通过本站 HTTPS 地址登录。');
    xgpAffEnsure($db);$cfg=xgpAffSettings($db);$a=$setup?null:xgpAffIdentity($db);
    if(isset($_GET['receipt'])){
        try {if(!$a||!is_string($_GET['receipt']))throw new XgpAffiliateInput('收款码不存在。');xgpAffSendReceipt(xgpAffReceipt($db,$_GET['receipt'],$a['id'],'affiliate:'.$a['id']));}
        catch(Throwable $e){http_response_code(404);exit;}
    }
    $filters=xgpAffFilters($_GET);$page=$filters['page'];
    $brandSettings=array_column($db->fetchAll('SELECT name,value FROM '.$db->getTable('config')." WHERE name IN ('site_title','frontend_title','name','sourceicon')"),'value','name');
    $brand=xgpBrandSetting($brandSettings,['frontend_title','site_title','name'],'软件源');
    $icon=xgpBrandIconUrl($brandSettings['sourceicon']??'');
    $csrf=$_SESSION['xgp_aff_csrf']??=bin2hex(random_bytes(32));
    if(($_SERVER['REQUEST_METHOD']??'GET')==='POST') {
        if(!hash_equals($csrf,$field('csrf')))throw new XgpAffiliateInput('表单已失效，请刷新。');
        $action=$field('action');
        if($action==='login')xgpAffLogin($db,$field('login'),$field('password'),(string)($_SERVER['REMOTE_ADDR']??''));
        elseif($action==='logout'){
            if($a)xgpAffAudit($db,'affiliate:'.$a['id'],'logout',$a['id']);
            $_SESSION=[];session_regenerate_id(true);
        } else {
            if(!$a)throw new XgpAffiliateInput('请先登录。');
            if($action==='notifications'){
                $tab='notifications';
                xgpAffSaveMailPreferences($db,$_POST);
                $_SESSION['xgp_aff_notice']='邮件通知设置已保存。';
                header('Location: partners.php?tab=notifications',true,303);exit;
            } elseif($action==='password'){
                $tab='password';
                xgpAffChangePassword($db,$field('current_password'),$field('new_password'),$field('confirm_password'));
                $_SESSION['xgp_aff_notice']='密码已修改，所有设备已退出。请使用新密码重新登录。';
                header('Location: partners.php',true,303);exit;
            } elseif($action==='withdraw'){
                xgpAffLimit($db,'withdrawal:'.$a['id'],10,60);
                xgpAffSubmitWithdrawal($db,$a['id'],xgpPayParseCents($field('amount')),$field('channel'),$field('real_name'),$field('account'),is_array($_FILES['receipt']??null)?$_FILES['receipt']:null,$field('request'));
                $_SESSION['xgp_aff_notice']='提现申请已提交，金额已冻结。站长审核后将手工打款。';
            } elseif($action==='cancel'){
                xgpAffWithdrawalAction($db,$field('id'),'cancel','affiliate:'.$a['id'],'推广员撤销申请','',$a['id']);
                $_SESSION['xgp_aff_notice']='提现申请已撤销，冻结金额已释放。';
            } elseif($action==='export') {
                $listing=xgpAffOrderPage($db,$a['id'],$filters);$rows=$listing['rows'];
                xgpAffAudit($db,'affiliate:'.$a['id'],'order_export',$a['id'],['page'=>$page,'orders'=>array_column($rows,'order_no')]);
                header('Content-Type: text/csv; charset=utf-8');
                header('Content-Disposition: attachment; filename="partner-orders.csv"');
                $out=fopen('php://output','wb');fwrite($out,"\xEF\xBB\xBF");
                fputcsv($out,['订单号','下单邮箱','当前邮箱','商品','实收分','原佣金分','退款分','冲佣分','状态','UDID','净佣金分'],',','"','');
                foreach($rows as $r){
                    $values=[$r['order_no'],$r['email'],$r['current_email'],$r['product'],$r['paid_cents'],$r['commission'],$r['refund'],$r['reversed'],$r['display_state'],implode(' ',$r['udids']),$r['net_commission']];
                    foreach($values as &$v)if(preg_match('/\A[=+@\-\t\r\n]/',(string)$v))$v="'".$v;
                    unset($v);fputcsv($out,$values,',','"','');
                }
                fclose($out);exit;
            } else throw new XgpAffiliateInput('操作不存在。');
        }
        header('Location: '.($action==='withdraw'||$action==='cancel'?'partners.php?tab=withdraw':$url()),true,303);exit;
    }
} catch(InvalidArgumentException $e){$error=$e->getMessage();}
catch(Throwable $e){$error='暂时无法处理，请稍后重试。';error_log('Affiliate portal operation failed.');}
if($a) {
    try {
        if($tab==='notifications'){
            $mailPolicy=xgpAffMailPolicy($db);
            $preferences=xgpAffMailPreferences($db,$a['id']);
        }
        if(!in_array($tab,$accountTabs,true))$balance=xgpAffBalance($db,$a['id']);
        if($tab==='orders'){$listing=xgpAffOrderPage($db,$a['id'],$filters);$rows=$listing['rows'];}
        elseif($tab==='promotion'){$listing=xgpAffCustomerPage($db,$a['id'],$filters);$customers=$listing['rows'];}
        elseif($tab==='withdraw'){$listing=xgpAffBrowse($db,'withdrawals',$filters,$a['id']);$withdrawals=$listing['rows'];}
        $page=$listing['page'];
    } catch(Throwable $e){$error='收益与订单暂时无法读取，请稍后刷新。';}
}
$csrf=$_SESSION['xgp_aff_csrf']??'';
$form=static function(string $action)use($h,$csrf){echo '<input type="hidden" name="csrf" value="'.$h($csrf).'"><input type="hidden" name="action" value="'.$h($action).'">';};
$money=static fn(int $cents)=>'¥'.xgpPayMoney($cents);
$stateLabels=['requested'=>'待审核','approved'=>'待打款','paid'=>'已打款','rejected'=>'已驳回','cancelled'=>'已撤销'];
?>
<!doctype html>
<html lang="zh-CN">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>推广员中心 · <?= $h($brand) ?></title><link rel="stylesheet" href="assets/css/affiliate.css?v=21"></head>
<body class="partner-page">
<header class="partner-hero">
    <div class="partner-hero-inner">
        <?php if($icon): ?><img class="partner-brand-icon" src="<?= $h($icon) ?>" alt="" width="72" height="72"><?php endif; ?>
        <p class="partner-brand-name"><?= $h($brand) ?></p>
        <h1>推广员中心</h1>
        
    </div>
</header>
<main class="affiliate partner-shell">
<?php if($error): ?><div class="alert" role="alert"><strong>暂未完成</strong><p><?= $h($error) ?></p></div><?php endif; ?>
<?php if($notice): ?><div class="notice" role="status"><?= $h($notice) ?></div><?php endif; ?>
<?php if($setup): ?>
    <section class="partner-login" data-setup>
        <div class="section-heading"><div><span class="eyebrow">账号安全</span><h2 id="setup-title"><?= $signup?'注册推广账号':'设置登录密码' ?></h2>
            <p id="setup-status" role="status">正在核对链接…</p></div></div>
        <noscript>请在支持 JavaScript 的浏览器中打开原链接。</noscript>
        <form method="post" action="partners.php?<?= $signup?'register':'setup' ?>=1" class="partner-login-form" id="setup-form" hidden>
            <?php $form($signup?'register':'finish_setup'); ?>
            <?php if($signup): ?>
            <label>推广员名称<input name="label" required maxlength="80" placeholder="你的显示名称"></label>
            <label>登录账号<input name="login" required minlength="2" maxlength="64" autocomplete="username" autocapitalize="none" placeholder="2–64 个字符，支持中文"></label>
            <label>推广码<input name="code" required minlength="4" maxlength="32" pattern="[A-Za-z0-9]{4,32}" placeholder="自定 4–32 位字母或数字，自动转大写"></label>
            <div id="invite-verification" hidden>
                <label>邮箱<input type="email" name="email" autocomplete="email" maxlength="254" placeholder="用于接收验证码和推广通知" required disabled></label>
                <label>邮箱验证码<span class="signup-pin"><input name="pin" autocomplete="one-time-code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" required disabled placeholder="6 位验证码"><button type="button" id="send-pin">获取验证码</button></span></label>
                <span class="help-text" id="pin-status" role="status"></span>
            </div>
            <?php else: ?>
            <label>登录账号<input name="login" autocomplete="username" readonly></label>
            <?php endif; ?>
            <label>新密码<input type="password" name="new_password" autocomplete="new-password" minlength="8" maxlength="72" aria-describedby="password-help" required></label>
            <p class="help-text" id="password-help">至少 8 个字符，需包含大写字母、小写字母和特殊符号，数字可选，最多 72 字节。</p>
            <label>确认新密码<input type="password" name="confirm_password" autocomplete="new-password" minlength="8" maxlength="72" required></label>
            <p class="alert" id="setup-error" role="alert" hidden></p>
            <button class="primary-button" type="submit"><?= $signup?'完成注册':'确认设置密码' ?></button>
        </form>
        <p class="help-text"><a href="partners.php">返回登录</a></p>
    </section>
<?php elseif(!$a): ?>
    <section class="partner-login">
        <div class="section-heading"><div><span class="eyebrow">欢迎回来</span><h2>登录你的推广账户</h2><p>查看成交、管理收益，随时跟进客户售后。</p></div></div>
        <form method="post" class="partner-login-form">
            <?php $form('login'); ?>
            <label>登录账号<input name="login" required maxlength="64" autocomplete="username" autocapitalize="none" spellcheck="false" placeholder="请输入站长分配的账号"></label>
            <label>登录密码<input type="password" name="password" required maxlength="72" autocomplete="current-password" placeholder="请输入登录密码"></label>
            <button class="primary-button">登录推广员中心 <span aria-hidden="true">→</span></button>
        </form>
        <p class="help-text">首次登录请先查收开通邮件并设置密码。链接已过期或忘记密码，请联系管理员重新发送邮件。</p>
    </section>
    <p class="partner-footer">独立账户 · 收益明细 · 售后协作</p>
<?php else: ?>
    <div class="partner-welcome"><div><span class="eyebrow">推广员</span><h2><?= $h($a['label']) ?></h2></div><div class="account-tools"><a href="partners.php?tab=notifications" <?= $tab==='notifications'?'aria-current="page"':'' ?>>邮件通知</a><a href="partners.php?tab=password" <?= $tab==='password'?'aria-current="page"':'' ?>>修改密码</a><form method="post"><?php $form('logout'); ?><button class="quiet-button">退出登录</button></form></div></div>
    <nav class="partner-tabs" aria-label="推广中心导航"><?php foreach($tabs as $key=>$label): ?><a href="partners.php?tab=<?= $key ?>" <?= $tab===$key?'aria-current="page"':'' ?>><?= $h($label) ?></a><?php endforeach; ?></nav>
    <?php if($tab==='notifications'): ?>
    <?php if(isset($preferences)): ?>
    <section class="notify-panel">
        <form method="post" action="partners.php?tab=notifications">
            <?php $form('notifications'); ?>
            <label class="notify-option notify-master"><span><strong>接收业务邮件</strong><small>只影响我的订单、佣金和提现提醒。暂停后保留下方选择。</small></span>
                <input type="checkbox" role="switch" name="enabled" value="1" <?= $preferences['enabled']?'checked':'' ?>></label>
            <div class="notify-options">
            <?php foreach([
                'aff_sale'=>'订单成交时一并告知初始佣金。',
                'aff_refund'=>'收到退款金额和佣金冲减明细。',
                'aff_commission'=>'人工核对佣金后通知审核结果。',
                'aff_payout'=>'审核通过、驳回或打款后通知。'
            ] as $kind=>$info): $open=!empty($mailPolicy[$kind]); ?>
                <label class="notify-option<?= $open?'':' notify-locked' ?>">
                    <span><strong><?= $h(XGP_AFF_BUSINESS_MAIL[$kind]) ?></strong><small><?= $open?$h($info):'站点暂未开放，已保留你的选择。' ?></small></span>
                    <?php if($open): ?><input type="hidden" name="shown[<?= $kind ?>]" value="1"><?php endif; ?>
                    <input type="checkbox" role="switch" name="<?= $kind ?>" value="1" <?= $open?($preferences[$kind]?'checked':''):'disabled' ?>>
                </label>
            <?php endforeach; ?>
            </div>
            <p class="help-text">邮件发至你的登记邮箱。账号开通、修改密码和重置密码等安全提醒由站点统一管理，不受业务开关影响。重新开启不会补发历史邮件。</p>
            <button class="primary-button">保存通知设置</button>
        </form>
    </section>
    <?php endif; ?>
    <?php elseif($tab==='password'): ?>
    <section class="partner-login" aria-labelledby="password-heading">
        <div class="section-heading"><div><h2 id="password-heading">修改登录密码</h2><p>修改成功后，所有设备都需要用新密码重新登录。</p></div></div>
        <form class="partner-login-form" method="post" action="partners.php?tab=password">
            <?php $form('password'); ?>
            <label>当前密码<input type="password" name="current_password" autocomplete="current-password" maxlength="72" required></label>
            <label>新密码<input type="password" name="new_password" autocomplete="new-password" minlength="8" maxlength="72" aria-describedby="password-help" required></label>
            <p id="password-help" class="help-text">至少 8 个字符，包含大写字母、小写字母和特殊符号（如 ! 或 @），数字可选。最长 72 字节。</p>
            <label>确认新密码<input type="password" name="confirm_password" autocomplete="new-password" minlength="8" maxlength="72" placeholder="再输入一次新密码" required></label>
            <button class="primary-button">保存并重新登录</button>
            <a class="password-back" href="partners.php">取消，返回收益概览</a>
        </form>
    </section>
    <?php elseif($tab==='overview'): ?>
    <section id="overview" class="overview-section">
        <div class="section-heading"><div><h2>收益概览</h2><p>可提现金额已扣除冻结款项和待抵扣金额。</p></div><span class="subtle-tag">按实收计佣</span></div>
        <?php if($balance): ?><div class="metrics">
        <?php foreach(['orders'=>['成交订单','已成功付款的订单'],'pending'=>['待结算','等待结算期结束'],'available'=>['可提现','已扣除冻结与待抵扣'],'frozen'=>['提现冻结','申请中的提现金额'],'paid'=>['累计打款','站长已确认打款'],'debt'=>['待抵扣','后续收益优先抵扣']] as $key=>[$label,$hint]): ?>
            <div class="metric <?= $key==='available'?'metric-featured':'' ?>"><small><?= $h($label) ?></small><strong><?= $key==='orders'?(int)$balance[$key]:$money($balance[$key]) ?><?php if($key==='orders'): ?><em>单</em><?php endif; ?></strong><span><?= $h($hint) ?></span></div>
        <?php endforeach; ?></div><?php else: ?><p class="muted">收益数据暂时不可用，请刷新重试。</p><?php endif; ?>
    </section>
    <div class="overview-actions"><a href="partners.php?tab=promotion"><?= $cfg['enabled']?'查看推广链接与客户':'查看已绑定客户' ?> →</a><a href="partners.php?tab=withdraw">管理提现 →</a></div>
    <?php elseif($tab==='promotion'): ?>
    <div class="promotion-layout" id="promotion">
        <?php if($cfg['enabled']): ?>
        <section class="share-section"><div class="section-heading"><div><h2>专属推广链接</h2><p>访客通过此链接购买卡密，系统会记录推广来源。</p></div></div><div class="copy-link"><input readonly aria-label="推广链接" value="<?= $h(rtrim(dirname(xgpPayNotifyUrl()),'/').'/buy.php?ref='.rawurlencode($a['code'])) ?>"><button type="button" data-aff-copy aria-live="polite">复制链接</button></div><?php if(xgpAffCodesEnabled($cfg)): ?><div class="code-row"><span>专属推广码</span><code><?= $h($a['code']) ?></code><span class="muted">客户也可以在下单时填写</span></div><?php endif; ?></section>
        <section class="rules-section"><details><summary>收益与归属规则</summary><ol class="step-list"><li><span>01</span><div><strong>分享专属链接</strong><p>首次有效访问保留 30 天。</p></div></li><li><span>02</span><div><strong>客户完成付款</strong><p>首次成功付款后锁定推广归属。</p></div></li><li><span>03</span><div><strong>佣金结算后提现</strong><p>按订单冻结规则计佣，到账后可申请提现。</p></div></li></ol></details></section>
        <?php else: ?>
        <section class="share-section"><h2>新推广已暂停</h2><p class="muted">暂不接受推广链接和推广码。已绑定客户仍可查看，已有订单按下单时的规则结算。</p></section>
        <?php endif; ?>
    </div>
    <section class="customer-section"><div class="section-heading"><div><h2>已绑定客户</h2><p>点击「查看订单」可以查看该客户的订单和设备。</p></div><span class="subtle-tag"><?= (int)$listing['total'] ?> 位客户</span></div>
    <?php xgpAffSearchForm('partners.php','promotion',$filters,['placeholder'=>'完整客户邮箱 / 客户编号','dates'=>true]); ?>
    <?php if($customers): ?><div class="table-scroll"><table class="orders-table order-grid customer-table"><thead><tr><th>客户邮箱 / 编号</th><th>归属时间</th><th>成交笔数</th><th>实收合计</th><th>最近付款</th><th>跟进</th></tr></thead><tbody><?php foreach($customers as $customer): ?><tr><td data-label="客户邮箱 / 编号"><strong><?= $h($customer['email']) ?></strong> · <code class="order-number"><?= $h($customer['id']) ?></code></td><td data-label="归属时间"><?= $h(date('Y-m-d H:i',$customer['bound_at'])) ?></td><td data-label="成交笔数"><?= $customer['orders'] ?> 单</td><td data-label="实收合计" title="已扣除实际退款"><strong class="money"><?= $money($customer['net_paid']) ?></strong></td><td data-label="最近付款"><?= $customer['last_paid']?$h(date('Y-m-d H:i',$customer['last_paid'])):'暂无付款' ?></td><td data-label="跟进"><a href="<?= $h(xgpAffQueryUrl('partners.php',['tab'=>'orders','q'=>$customer['id'],'origin_tab'=>'promotion','back'=>http_build_query(array_merge($filters,['page'=>$page]))])) ?>">查看订单</a></td></tr><?php endforeach; ?></tbody></table></div><?php else: ?><div class="empty-state"><h3>暂无符合条件的绑定客户</h3><p>请尝试更换搜索条件。</p></div><?php endif; ?>
    <?php xgpAffPagination('partners.php','promotion',$filters,$listing); ?><p class="privacy-note">仅供本人客户售后使用。成交与实收统计只包含归属于你的订单，查看操作会记入审计。</p></section>
    <?php elseif($tab==='orders'): ?>
    <section id="orders" class="orders-section">
        <div class="section-heading"><div><h2><?= $originTab!==''?'客户订单明细':'订单明细' ?></h2><p>查看客户订单与设备信息，及时提供售后支持。</p></div><?php if($originTab!==''): ?><a class="list-back" href="<?= $h($returnUrl) ?>">← 返回已绑定客户</a><?php endif; ?><form method="post"><?php $form('export'); ?><button class="secondary-button">导出本页</button></form></div>
        <?php xgpAffSearchForm('partners.php','orders',$filters,['placeholder'=>'订单号 / 完整邮箱 / UDID / 商品','carry'=>$originTab!==''?['origin_tab'=>$originTab,'back'=>$backQuery]:[],'states'=>xgpAffOrderLabels(true)]); ?>
        <p class="privacy-note">共 <?= (int)$listing['total'] ?> 条符合条件的订单。仅供本人订单售后使用，导出保留当前筛选，每页最多 30 条。</p>
        <?php if($rows): ?><div class="table-scroll"><table class="orders-table order-grid"><thead><tr><th>订单号</th><th>商品</th><th>客户邮箱</th><th>实收金额</th><th>净佣金</th><th>佣金状态</th><th>设备 UDID</th></tr></thead><tbody>
        <?php foreach($rows as $r): ?><tr><td data-label="订单号" title="付款时间 <?= $h(date('Y-m-d H:i',(int)$r['paid_at'])) ?>"><code class="order-number"><?= $h($r['order_no']) ?></code></td><td data-label="商品"><?= $h($r['product']) ?></td><td data-label="客户邮箱"><span><?= $h($r['email']) ?></span><?php if($r['current_email']!==$r['email']): ?> <span class="muted">（当前 <?= $h($r['current_email']) ?>）</span><?php endif; ?></td><td data-label="实收金额" title="已退款 <?= $money($r['refund']) ?>"><strong class="money"><?= $money($r['paid_cents']) ?></strong></td><td data-label="净佣金" title="已冲减 <?= $money($r['reversed']) ?>"><strong class="money commission-value"><?= $money($r['net_commission']) ?></strong></td><td data-label="佣金状态"><span class="status status-<?= $h($r['display_state']) ?>"><?= $h(xgpAffOrderLabels(true)[$r['display_state']]??'处理中') ?></span></td><td data-label="设备 UDID"><?php if($r['udids']): ?><div class="device-list"><?php foreach($r['udids'] as $udid): ?><code><?= $h($udid) ?></code><?php endforeach; ?></div><?php else: ?><span class="unbound">未绑定设备</span><?php endif; ?></td></tr><?php endforeach; ?>
        </tbody></table></div><?php else: ?><div class="empty-state"><span class="empty-symbol" aria-hidden="true">↗</span><h3>暂无符合条件的订单</h3><?php if($cfg['enabled']): ?><p>客户通过专属链接付款后，订单会显示在这里。</p><a href="partners.php?tab=promotion">去复制推广链接 →</a><?php endif; ?></div><?php endif; ?>
        <?php xgpAffPagination('partners.php','orders',$originTab!==''?array_merge($filters,['origin_tab'=>$originTab,'back'=>$backQuery]):$filters,$listing); ?>
    </section>
    <?php elseif($tab==='withdraw'): ?>
    <div class="withdraw-layout" id="withdraw">
        <section class="withdraw-form-section"><div class="section-heading"><div><h2>申请提现</h2><p>审核通过后，站长将按你填写的资料打款。</p></div></div><div class="withdraw-available"><span>当前可提现</span><strong><?= $balance?$money($balance['available']):'—' ?></strong><small>最低提现 <?= $money((int)$cfg['minimum']) ?></small></div>
        <?php if(!$cfg['withdraw']): ?><p class="inline-notice">提现暂时暂停，已有记录仍可查看。</p><?php endif; ?>
        <?php $firstChannel=$cfg['payout_alipay']?'alipay':'wechat';$payoutOpen=$cfg['withdraw']&&($cfg['payout_alipay']||$cfg['payout_wechat']); ?>
        <form method="post" enctype="multipart/form-data" class="withdraw-form">
        <?php $form('withdraw'); ?><input type="hidden" name="request" value="<?= bin2hex(random_bytes(16)) ?>"><input type="hidden" name="MAX_FILE_SIZE" value="2097152">
        <label>提现金额 <span class="label-hint">人民币 / 元</span><input name="amount" inputmode="decimal" required placeholder="例如 100.00" <?= !$payoutOpen?'disabled':'' ?>></label>
        <label>提现渠道<select name="channel" id="payout-channel" required <?= !$payoutOpen?'disabled':'' ?>><?php if($cfg['payout_alipay']): ?><option value="alipay">支付宝</option><?php endif; ?><?php if($cfg['payout_wechat']): ?><option value="wechat">微信</option><?php endif; ?><?php if(!$cfg['payout_alipay']&&!$cfg['payout_wechat']): ?><option value="">暂未开放提现渠道</option><?php endif; ?></select></label>
        <label>收款人真实姓名<input name="real_name" maxlength="80" autocomplete="name" required placeholder="请填写与收款账户一致的真实姓名" <?= !$payoutOpen?'disabled':'' ?>></label>
        <div data-payout-channel="alipay" <?= $firstChannel!=='alipay'?'hidden':'' ?>><label>支付宝账号<input name="account" maxlength="120" required placeholder="支付宝绑定邮箱或手机号" <?= !$payoutOpen||$firstChannel!=='alipay'?'disabled':'' ?>></label></div>
        <div data-payout-channel="wechat" <?= $firstChannel!=='wechat'?'hidden':'' ?>><label>微信收款码<input name="receipt" id="payout-receipt" type="file" accept="image/png,image/jpeg" required <?= !$payoutOpen||$firstChannel!=='wechat'?'disabled':'' ?>></label><p class="help-text">仅支持 PNG、JPG、JPEG，最大 2 MB，长宽 64–2048 像素。图片将重新编码并加密保存，仅本人和站长可查看。</p><img id="receipt-preview" class="receipt-preview" alt="本次选择的微信收款码预览" hidden><p id="receipt-feedback" class="help-text" role="status"></p></div>
        <p class="help-text">提交后将冻结对应金额。请核对收款信息，提交后不能修改。</p><button class="primary-button" <?= !$payoutOpen?'disabled':'' ?>>提交提现申请</button></form></section>
        <section class="withdraw-history"><div class="section-heading"><div><h2>提现记录</h2><p>审核前可以撤销申请，撤销后金额退回可提现余额。</p></div></div>
        <?php xgpAffSearchForm('partners.php','withdraw',$filters,['placeholder'=>'申请编号 / 流水 / 完整姓名或账号','states'=>$stateLabels,'channels'=>true]); ?>
        <?php if(!$withdrawals): ?><div class="empty-state compact"><span class="empty-symbol" aria-hidden="true">¥</span><h3>还没有提现记录</h3><p>佣金完成结算后，就可以提交第一笔提现。</p></div><?php endif; ?>
        <?php if($withdrawals): ?><div class="table-scroll"><table class="orders-table order-grid payout-grid"><thead><tr><th>申请时间</th><th>金额</th><th>渠道</th><th>收款人</th><th>账号 / 收款码</th><th>状态</th><th>申请编号 / 流水</th><th>操作</th></tr></thead><tbody>
        <?php foreach($withdrawals as $w): ?><tr><td><?= $h(date('Y-m-d H:i',(int)$w['created_at'])) ?></td><td><strong><?= $money((int)$w['cents']) ?></strong></td><?php xgpAffPayoutCells($w,'partners.php'); ?><td><span class="status status-<?= $h($w['state']) ?>"><?= $h($stateLabels[$w['state']]??'处理中') ?></span></td><td><code title="申请编号"><?= $h($w['id']) ?></code><?php if($w['transfer_ref']): ?> / <code title="打款流水"><?= $h($w['transfer_ref']) ?></code><?php endif; ?></td><td><?php if($w['state']==='requested'): ?><form method="post"><?php $form('cancel'); ?><input type="hidden" name="id" value="<?= $h($w['id']) ?>"><button class="text-button">撤销申请</button></form><?php else: ?>—<?php endif; ?></td></tr><?php endforeach; ?>
        </tbody></table></div><?php endif; ?>
        <?php xgpAffPagination('partners.php','withdraw',$filters,$listing); ?></section>
    </div>
    <?php endif; ?>
    <p class="partner-footer">推荐真实成交 · 收益透明可查 · 客户资料仅供售后</p>
<?php endif; ?>
</main><script src="assets/js/affiliate.js?v=13" defer></script>
</body></html>
