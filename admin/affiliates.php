<?php
declare(strict_types=1);
require_once __DIR__.'/../config.php';
require_once __DIR__.'/../includes/class.database.php';
require_once __DIR__.'/common.php';
checkAdminLogin();
header('Cache-Control: private, no-store, max-age=0');header('Referrer-Policy: no-referrer');header('X-Frame-Options: DENY');header('X-Content-Type-Options: nosniff');
require_once __DIR__.'/../includes/xgp-orders.php';
require_once __DIR__.'/../includes/xgp-affiliate-access.php';
require_once __DIR__.'/../includes/xgp-affiliate-ui.php';
$db=Database::getInstance();$h=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$field=static fn(string $key)=>is_string($_POST[$key]??null)?trim($_POST[$key]):'';
$detailJson=($_SERVER['REQUEST_METHOD']??'GET')==='POST'&&$field('action')==='details'&&$field('format')==='json';
$supportId='';$supportHtml='';
$contactResult=$_SESSION['xgp_aff_contact_result']??[];unset($_SESSION['xgp_aff_contact_result']);
$actor='admin:'.(int)($_SESSION['admin_id']??0);$error='';$ok=$_SESSION['xgp_aff_flash']??'';unset($_SESSION['xgp_aff_flash']);
$tabs=['agents'=>'推广员账号','rules'=>'佣金规则','orders'=>'推广订单','customers'=>'客户归属','withdrawals'=>'提现审核','audit'=>'审计记录','settings'=>'推广设置'];
$stateLabels=['active'=>'正常推广','disabled'=>'已停用','deleted'=>'已归档','requested'=>'待审核','approved'=>'待打款','paid'=>'已打款','rejected'=>'已驳回','cancelled'=>'已撤销'];
$tab=is_string($_GET['tab']??null)&&isset($tabs[$_GET['tab']])?$_GET['tab']:'agents';
$inviteLink='';$invites=[];$invitePage=$invitePages=1;
$invitePanel=isset($_GET['invitations']);
if($tab==='agents'&&isset($_SESSION['xgp_aff_once'])){
    $once=$_SESSION['xgp_aff_once'];unset($_SESSION['xgp_aff_once']);
    if($invitePanel&&$once['until']>time()&&$once['actor']===$actor)$inviteLink=xgpMailOpen('aff-once:'.$actor,$once['link']);
}
$page=1;$filters=[];$listing=['rows'=>[],'total'=>0,'page'=>1,'pages'=>1];
$manage=is_string($_GET['manage']??null)&&preg_match('/\A[0-9A-Za-z]{32}\z/',$_GET['manage'])?$_GET['manage']:'';
$returnFilters=[];
if(is_string($_GET['back']??null)&&strlen($_GET['back'])<=4096){
    parse_str($_GET['back'],$returnInput);
    try {$returnFilters=xgpAffFilters($returnInput);}catch(InvalidArgumentException $e){$returnFilters=[];}
}
$returnUrl=xgpAffQueryUrl('affiliates.php',$returnFilters,['tab'=>$tab==='withdrawals'?'withdrawals':'orders']);
$agents=$list=$rules=$plans=$agentChoices=$agentContacts=[];$cfg=[];$selected=is_string($_GET['agent']??null)?$_GET['agent']:'';
if($tab==='agents'){
    $error=$_SESSION['xgp_aff_account_error']??'';
    unset($_SESSION['xgp_aff_account_error']);
}
try {
    xgpPayEnsure($db);
    if(isset($_GET['receipt'])){
        try {if(!is_string($_GET['receipt']))throw new XgpAffiliateInput('收款码不存在。');xgpAffSendReceipt(xgpAffReceipt($db,$_GET['receipt'],null,$actor));}
        catch(Throwable $e){http_response_code(404);exit;}
    }
    $filters=xgpAffFilters($_GET);$page=$filters['page'];
    if($manage!==''&&($_SERVER['REQUEST_METHOD']??'GET')==='GET'){
        header('Location: '.$returnUrl,true,303);exit;
    }
    if(($_SERVER['REQUEST_METHOD']??'GET')==='POST') {
        if(!validateCsrfToken($field('csrf_token')))throw new XgpAffiliateInput('表单已失效，请刷新。');
        $action=$field('action');
        if($action==='settings')xgpAffSaveSettings($db,$_POST,$actor);
        elseif($tab==='agents'&&in_array($action,['invite','revoke_invite'],true)){
            try{
                if($action==='revoke_invite'){
                    xgpAffRevokeInvitation($db,$field('invite_id'),$actor);
                    $_SESSION['xgp_aff_flash']='邀请已撤销。';
                }else{
                    $link=xgpAffIssueInvitation($db,$field('mode'),$field('email'),$field('ttl'),isset($_POST['self_allowed']),$actor);
                    if($link===null)$_SESSION['xgp_aff_flash']='注册邀请已发送至指定邮箱。';
                    else $_SESSION['xgp_aff_once']=['actor'=>$actor,'until'=>time()+90,'link'=>xgpMailSeal('aff-once:'.$actor,$link)];
                }
            }catch(InvalidArgumentException $e){$_SESSION['xgp_aff_account_error']=$e->getMessage();}
            header('Location: affiliates.php?tab=agents&invitations=1#invite-manager',true,303);exit;
        }
        elseif($action==='mail_policy'&&$tab==='settings')xgpAffSaveMailPolicy($db,$_POST,$actor);
        elseif($tab==='agents'&&in_array($action,['create','agent','confirm_agent_email','change_agent_email','purge_agent'],true)){
            $id=$field('id');
            $anchor='';
            try{
                if($action!=='create'&&!preg_match('/\A[a-f0-9]{32}\z/',$id))throw new XgpAffiliateInput('请选择有效的推广员。');
                if(array_key_exists('password',$_POST))throw new XgpAffiliateInput('表单已更新，请刷新后使用邮件设密。');
                if($action==='create'){
                    xgpAffCreateAgent($db,$field('code'),$field('login'),$field('label'),$field('email'),null,isset($_POST['self_allowed']),$actor);
                    $_SESSION['xgp_aff_flash']='推广员账号已创建，首次设置密码邮件已加入队列。';
                    $filters=[];
                }elseif($action==='agent'&&$field('change')==='reset'){
                    $first=xgpAffRequestPassword($db,$id,$field('version'),$field('reason'),$actor);
                    $_SESSION['xgp_aff_flash']=($first?'首次设置密码':'重置密码').'邮件已加入队列。此前的链接已失效。';
                }elseif($action==='agent'){
                    xgpAffChangeAgent($db,$id,$field('change'),$field('reason'),$actor);
                    $_SESSION['xgp_aff_flash']=$field('change')==='deleted'?'账号已归档，保留历史记录、登录账号和推广码。':'操作已保存。';
                }elseif($action==='purge_agent'){
                    xgpAffPurgeAgent($db,$id,$field('confirm_code'),$field('version'),$actor);
                    $_SESSION['xgp_aff_flash']='账号已彻底删除，登录账号和推广码可以重新使用。';
                }else{
                    $anchor='#agent-'.$id;
                    if($action==='change_agent_email'){
                        xgpAffChangeAgentEmail($db,$id,is_string($_POST['new_email']??null)?$_POST['new_email']:'',$field('version'),$actor);
                        // A filter containing the former address would hide the edited row.
                        if(str_contains($filters['q'],'@')){$filters['q']=$id;$filters['page']=1;}
                    }else{
                        xgpAffConfirmOriginalEmail($db,$id,is_string($_POST['original_email']??null)?$_POST['original_email']:'',$actor);
                    }
                    $_SESSION['xgp_aff_contact_result']=['id'=>$id,'action'=>$action,'error'=>''];
                }
            }catch(InvalidArgumentException $e){
                if($anchor!=='')$_SESSION['xgp_aff_contact_result']=['id'=>$id,'action'=>$action,'error'=>$e->getMessage()];
                else $_SESSION['xgp_aff_account_error']=$e->getMessage();
            }
            header('Location: '.xgpAffQueryUrl('affiliates.php',$filters,['tab'=>'agents']).$anchor,true,303);
            exit;
        }
        elseif($action==='plan_rules'&&$tab==='rules'){
            try {
                $count=xgpAffSaveRuleGrid($db,$filters['agent'],$_POST,$actor);
                $_SESSION['xgp_aff_flash']=$count?'已更新 '.$count.' 条佣金规则，已建订单保持不变。':'规则未发生变化。';
            }catch(InvalidArgumentException $e){
                $_SESSION['xgp_aff_rules_error']=$e->getMessage();
            }
            header('Location: '.xgpAffQueryUrl('affiliates.php',$filters,['tab'=>'rules']),true,303);exit;
        }
        elseif($action==='rule')xgpAffSetRule($db,$field('agent_id'),(int)$field('plan_id'),isset($_POST['enabled']),$field('mode'),ctype_digit($field('value'))?(int)$field('value'):-1,$actor);
        elseif($action==='remove_rule')xgpAffRemoveRule($db,$field('agent_id'),(int)$field('plan_id'),$actor);
        elseif($action==='adjust')xgpAffAdjust($db,$field('customer_id'),$field('agent_id'),$field('reason'),$actor);
        elseif($action==='refund')xgpAffRefund($db,$field('order_no'),xgpPayParseCents($field('amount')),$field('ref'),$field('reason'),$actor);
        elseif($action==='review')xgpAffReview($db,$field('order_no'),$field('decision')==='approve',$field('reason'),$actor);
        elseif($action==='withdrawal')xgpAffWithdrawalAction($db,$field('id'),$field('change'),$actor,$field('reason'),$field('ref'),'',$field('share_reason')==='1');
        elseif($action==='details') {
            // Each explicitly requested page is authenticated, CSRF checked and audited.
            $supportAgent=xgpAffSql($db,'SELECT id,label,code FROM '.xgpAffTable($db,'agents').' WHERE id=?',[$field('agent_id')])->fetch();
            if(!$supportAgent)throw new XgpAffiliateInput('推广员不存在。');
            $detailPage=$field('details_page');
            if($detailPage!==''&&(!ctype_digit($detailPage)||(int)$detailPage<1||(int)$detailPage>100000))throw new XgpAffiliateInput('明细页码无效。');
            $supportPage=xgpAffOrderPage($db,$supportAgent['id'],['page'=>$detailPage===''?'1':$detailPage],$actor);
            $supportId=$supportAgent['id'];$supportHtml=xgpAffSupportMarkup($supportAgent,$supportPage);
            if($detailJson){header('Content-Type: application/json; charset=utf-8');echo json_encode(['html'=>$supportHtml,'page'=>$supportPage['page'],'total'=>$supportPage['total']],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);exit;}
        } else throw new XgpAffiliateInput('操作不存在。');
        if($action!=='details'){$_SESSION['xgp_aff_flash']='操作已保存。';header('Location: '.($manage!==''&&in_array($action,['refund','review','withdrawal'],true)?$returnUrl:xgpAffQueryUrl('affiliates.php',$filters,['tab'=>$tab])),true,303);exit;}
    }
    $cfg=xgpAffSettings($db);
    if($tab==='settings'){
        $mailPolicy=xgpAffMailPolicy($db);
        $siteAddress=xgpMailAdminInbox($db);
        $mailActive=xgpMailEnabled($db);
    }
    $plans=xgpPayPlans($db,false);
    if(in_array($tab,['rules','orders','customers','withdrawals'],true)){
        $agentChoices=array_column(xgpAffSql($db,'SELECT id,label,code,state,login FROM '.xgpAffTable($db,'agents').' ORDER BY label,id')->fetchAll(),null,'id');
    }
    if($tab==='rules'){
        $scope=$filters['agent'];
        $error=$_SESSION['xgp_aff_rules_error']??'';unset($_SESSION['xgp_aff_rules_error']);
        if($scope!==''&&!isset($agentChoices[$scope]))throw new XgpAffiliateInput('推广员不存在，请重新选择。');
        $grid=xgpAffRuleGrid($db,$scope,$plans);
    }
    if($tab!=='settings'){
        $listing=xgpAffBrowse($db,$tab,$filters);$page=$listing['page'];
        if($tab==='agents'){
            $agentContacts=xgpAffAdminContacts($db,$listing['rows'],$actor);
            $agents=$listing['rows'];
            if($invitePanel)[$invites,$invitePage,$invitePages]=xgpAffInvitations($db,(int)($_GET['invitations']??1));
        }elseif($tab==='rules')$rules=$listing['rows'];else $list=$listing['rows'];
        xgpAffAudit($db,$actor,'admin_view',$tab,['page'=>$page,'ids'=>array_column($listing['rows'],$tab==='orders'?'order_no':'id')]);
    }
} catch(InvalidArgumentException $e){$error=$e->getMessage();}catch(Throwable $e){$error='分佣操作暂时失败，请检查数据库结构及权限。';error_log('Affiliate administration operation failed.');}
if($detailJson){http_response_code(400);header('Content-Type: application/json; charset=utf-8');echo json_encode(['error'=>$error?:'无法读取售后明细。'],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);exit;}
$form=static function(string $action)use($h){echo csrfField().'<input type="hidden" name="action" value="'.$h($action).'">';};
$agentTitle=static function(string $id)use($agentChoices):string{return isset($agentChoices[$id])?$agentChoices[$id]['label'].'（'.$agentChoices[$id]['code'].'）':($id?:'无推广员');};
// On large customer pages use the filter's single catalog instead of repeating it for each row.
$compactChoices=$tab==='customers'&&count($list)>1&&count($list)*count($agentChoices)>1500;
$agentSelect=static function(string $customer,string $selected)use($agentChoices,$compactChoices,$agentTitle,$h,$stateLabels):void {
    $fieldId='customer-agent-'.$h($customer);
    echo '<div class="agent-choice"><label for="'.$fieldId.'">调整客户归属</label><select id="'.$fieldId.'" name="agent_id" data-agent-picker="assign">';
    echo '<option value="">解除归属，禁止自动认领</option>';
    if($selected!==''){
        $state=$agentChoices[$selected]['state']??'deleted';
        echo '<option selected value="'.$h($selected).'">'.$h($agentTitle($selected).($state==='active'?'':' · '.($stateLabels[$state]??'不可用'))).'</option>';
    }
    if(!$compactChoices)foreach($agentChoices as $a){
        if($a['state']==='active'&&$a['id']!==$selected)echo '<option value="'.$h($a['id']).'">'.$h($agentTitle($a['id'])).'</option>';
    }
    echo '</select></div>';
};
renderHeader($tabs[$tab],'affiliates_'.$tab);
?>
<link rel="stylesheet" href="../assets/css/affiliate.css?v=21"><div class="affiliate admin-affiliate" data-tab="<?= $h($tab) ?>"><nav class="admin-tabs" aria-label="推广员管理分类"><?php foreach($tabs as $key=>$name): ?><a href="?tab=<?= $key ?>" <?= $tab===$key?'aria-current="page"':'' ?>><?= $h($name) ?></a><?php endforeach; ?></nav>
<?php if(in_array($tab,['rules','orders','customers','withdrawals'],true)): ?>
<template id="agent-picker-template">
    <div class="scope-picker" hidden>
        <button type="button" class="scope-trigger" aria-expanded="false"><span></span></button>
        <div class="scope-menu" hidden>
            <input type="search" role="combobox" aria-label="搜索推广员" aria-expanded="false" aria-autocomplete="list"
                   placeholder="搜索名称、账号或推广码" autocomplete="off" spellcheck="false" maxlength="100">
            <div class="scope-results" role="listbox" aria-label="选择适用范围"></div>
            <p role="status"></p>
        </div>
    </div>
</template>
<?php endif; ?>
<?php if($error): ?><p class="alert" role="alert"><?= $h($error) ?></p><?php endif; ?><?php if($ok): ?><p role="status"><?= $h($ok) ?></p><?php endif; ?>
<?php if($tab==='agents'): ?>
<section class="agent-create-section">
    <h2>创建推广员</h2>
    <p class="help-text">支持中文账号，推广码请用英文字母或数字。创建后由推广员在邮件中设置密码，链接 30 分钟内有效。<a href="mail.php?tab=affiliate&amp;type=aff_new">开通邮件模板 →</a> · <a href="../partners.php" target="_blank" rel="noopener">推广员登录 ↗</a></p>
    <form method="post" class="agent-create-form"><?php $form('create'); ?>
        <label>名称<input name="label" placeholder="推广员名称" maxlength="80" required></label>
        <label>推广码（4–32 位）<input name="code" placeholder="例如 TEAM01" maxlength="32" required></label>
        <label>登录账号<input name="login" placeholder="如：小林推广" minlength="2" maxlength="64" required autocomplete="off"></label>
        <label>推广员邮箱<input name="email" placeholder="用于设置密码和接收通知" maxlength="254" type="email" required></label>
        <label class="agent-self-setting"><input name="self_allowed" type="checkbox"> 允许本人邮箱购买返佣</label>
        <button>创建并发送邮件</button>
    </form>
</section>
<section class="invite-manager" id="invite-manager">
    <div class="section-heading">
        <h2>邀请注册</h2>
        <a href="?tab=agents&amp;invitations=1#invite-manager">邀请记录与撤销 →</a>
    </div>
    <p class="help-text">推广员自行填写名称、登录账号、推广码和密码。每份邀请只可注册一次，打开链接不会占用名额。</p>
    <form method="post" class="invite-form"><?php $form('invite'); ?>
        <label>邀请方式<select name="mode"><option value="email">指定邮箱邀请</option><option value="link">可复制邀请链接</option></select></label>
        <label data-invite-email>收件邮箱<input type="email" required name="email" maxlength="254" placeholder="邮箱固定，无需再填验证码"></label>
        <span data-invite-note class="help-text" hidden>推广员自行填写邮箱，输入邮件中的 6 位验证码后注册。</span>
        <label>有效期<select name="ttl"><?php foreach(XGP_AFF_INVITE_LIFETIMES as $seconds=>$caption): ?>
            <option value="<?= $seconds ?>" <?= $seconds===86400?'selected':'' ?>><?= $caption ?></option>
        <?php endforeach; ?></select></label>
        <label class="agent-self-setting"><input name="self_allowed" type="checkbox"> 允许本人邮箱购买返佣</label>
        <button>发送邀请邮件</button>
    </form>
    <?php if($inviteLink!==''): ?>
    <div class="invite-result">
        <strong>邀请链接已生成，仅本次显示，请复制后再离开。</strong>
        <div class="code-row"><input type="text" aria-label="一次性注册链接" readonly value="<?= $h($inviteLink) ?>"><button type="button" data-aff-copy>复制链接</button></div>
    </div>
    <?php endif; ?>
    <?php if($invitePanel): ?>
    <div class="invite-history">
        <?php if(!$invites): ?><p class="help-text">暂无邀请记录。</p><?php endif; ?>
        <?php foreach($invites as $invite): ?>
        <div class="invite-row">
            <strong><?= $h($invite['to']) ?></strong>
            <span>编号 <?= $h(substr($invite['id'],0,8)) ?></span>
            <span>到期 <?= date('Y-m-d H:i',(int)$invite['expires_at']) ?></span>
            <span class="status"><?= $invite['status'] ?></span>
            <?php if($invite['status']==='待注册'): ?>
            <form method="post"><?php $form('revoke_invite'); ?><input type="hidden" name="invite_id" value="<?= $h($invite['id']) ?>"><button class="quiet-button">撤销邀请</button></form>
            <?php endif; ?>
        </div>
        <?php endforeach; ?>
        <div class="section-heading">
            <?php if($invitePage>1): ?><a href="?tab=agents&amp;invitations=<?= $invitePage-1 ?>#invite-manager">← 上一页</a><?php endif; ?>
            <a href="?tab=agents#invite-manager">收起记录</a>
            <?php if($invitePage<$invitePages): ?><a href="?tab=agents&amp;invitations=<?= $invitePage+1 ?>#invite-manager">下一页 →</a><?php endif; ?>
        </div>
    </div>
    <?php endif; ?>
</section>
<?php endif; ?>
<?php if(!in_array($tab,['settings','rules'],true)):
$searchOptions=['placeholder'=>match($tab){'agents'=>'名称 / 账号 / 推广码 / 完整邮箱','orders'=>'订单号 / 完整邮箱 / UDID / 商品','customers'=>'客户编号 / 完整邮箱 / 推广员','withdrawals'=>'申请编号 / 流水 / 完整姓名或账号',default=>'操作者 / 操作名称 / 记录编号'},'states'=>match($tab){'agents'=>array_intersect_key($stateLabels,array_flip(['active','disabled','deleted'])),'orders'=>xgpAffOrderLabels(),'withdrawals'=>array_intersect_key($stateLabels,array_flip(['requested','approved','paid','rejected','cancelled'])),default=>[]},'dates'=>true,'channels'=>$tab==='withdrawals'];
if(in_array($tab,['orders','customers','withdrawals'],true))$searchOptions['agents']=$agentChoices;
xgpAffSearchForm('affiliates.php',$tab,$filters,$searchOptions); ?>
<p class="search-result-count">共找到 <?= (int)$listing['total'] ?> 条记录</p>
<?php endif; ?>
<?php if($tab==='settings'&&$cfg): ?>
<section><h2>功能设置</h2><form method="post" class="aff-settings-form"><?php $form('settings'); ?><?php foreach(['enabled'=>'新推广及新订单计佣','codes'=>'允许手填推广码','login'=>'允许推广员登录','withdraw'=>'允许提现申请和打款'] as $key=>$label): ?><label><input type="checkbox" name="<?= $key ?>" value="1" <?= $cfg[$key]?'checked':'' ?>> <?= $label ?></label><?php endforeach; ?><input type="hidden" name="payout_channels" value="1"><fieldset class="payout-channel-settings"><legend>提现渠道</legend><label><input type="checkbox" name="payout_alipay" value="1" <?= $cfg['payout_alipay']?'checked':'' ?>> 支付宝提现（真实姓名与支付宝账号）</label><label><input type="checkbox" name="payout_wechat" value="1" <?= $cfg['payout_wechat']?'checked':'' ?>> 微信提现（真实姓名与收款码）</label><p class="help-text">渠道开关控制新申请，已有申请仍可审核处理。收款码需服务器启用 GD 与 Fileinfo，仅接受经重新编码的 PNG/JPEG 图片。</p></fieldset><label>结算等待天数<input name="days" type="number" min="0" max="3650" value="<?= (int)$cfg['days'] ?>" required></label><label>最低提现金额（分）<span class="minimum-hint" aria-live="polite"></span><input name="minimum" type="number" min="0" max="99999999" value="<?= (int)$cfg['minimum'] ?>" required></label><button>保存设置</button></form><p class="settings-note" role="status" hidden></p><p class="help-text">关闭新推广后，专属链接和手填码暂停使用，保留手填码偏好。原有客户归属不变，已建订单仍按原规则和等待天数结算。</p></section>
<?php if(isset($mailPolicy,$siteAddress,$mailActive)):
$custom=$mailPolicy['recipient']==='custom';
?>
<section id="mail-policy" class="notify-panel">
    <div class="section-heading"><h2>推广邮件通知</h2><a href="mail.php?tab=affiliate">编辑邮件模板 →</a></div>
    <p class="help-text"><?= $mailActive?'仅对新事件生效，不补发历史邮件。':'邮件中心尚未开启发件服务，以下规则暂不发送邮件。' ?> 保存通知不改变计佣、登录或提现设置。</p>
    <form method="post" action="affiliates.php?tab=settings#mail-policy">
        <?php $form('mail_policy'); ?>
        <div class="policy-grid">
            <fieldset>
                <legend>管理员收件</legend>
                <div class="policy-address">
                    <label>收件方式<select name="recipient">
                        <option value="default" <?= $custom?'':'selected' ?>>全站默认邮箱 · <?= $h(xgpMailInboxLabel($siteAddress)) ?></option>
                        <option value="custom" <?= $custom?'selected':'' ?>>专用邮箱 · <?= $h(xgpMailInboxLabel($mailPolicy['address'])) ?></option>
                    </select></label>
                    <label>专用邮箱<input type="email" name="address" data-saved="<?= (int)($mailPolicy['address']!=='') ?>" autocomplete="off" maxlength="254" placeholder="<?= $mailPolicy['address']!==''?'留空保留已保存的地址':'选择专用邮箱时填写' ?>"></label>
                </div>
                <p class="help-text"><a href="mail.php?tab=settings#admin-inbox">管理全站默认邮箱 →</a> <?= $siteAddress===''?'默认邮箱未设置，选用时管理员暂不收信。':'默认地址会跟随邮件中心的设置。' ?>专用邮箱不受影响。</p>
                <p class="help-text">不受推广员个人设置影响。待核对的成交只发「佣金待核对」，不重复提醒。</p>
                <?php $showOptions=static function(array $options)use($mailPolicy,$h){
                    foreach($options as $kind=>$title): ?>
                    <label class="notify-option"><span><?= $h($title) ?></span>
                        <input type="checkbox" role="switch" name="<?= $kind ?>" value="1" <?= $mailPolicy[$kind]?'checked':'' ?>></label>
                <?php endforeach; };
                $showOptions(XGP_AFF_ADMIN_MAIL); ?>
            </fieldset>
            <fieldset>
                <legend>推广员收件</legend>
                <h3>账号安全</h3>
                <p class="help-text">关闭开通通知后不能新建账号或补发首次设密邮件。关闭重置通知后不能发起重置。均不影响已有密码登录。</p>
                <?php $showOptions(XGP_AFF_SECURITY_MAIL); ?>
                <h3>邀请注册</h3>
                <p class="help-text">指定邮箱邀请使用邀请邮件；可复制链接使用独立的邮箱验证码。<a href="mail.php?tab=affiliate&amp;type=aff_invite">编辑模板 →</a></p>
                <?php $showOptions(XGP_AFF_INVITE_MAIL+XGP_AFF_VERIFY_MAIL); ?>
                <h3>业务提醒</h3>
                <p class="help-text">站点允许后，推广员可以自行选择接收。关闭不清空个人偏好。</p>
                <?php $showOptions(XGP_AFF_BUSINESS_MAIL); ?>
            </fieldset>
        </div>
        <button type="submit">保存通知设置</button>
    </form>
</section>
<?php endif; ?>
<?php elseif($tab==='agents'): ?>
<section class="agent-list-section">
<h2>推广员列表</h2>
<p class="help-text">旧版删除的账号在<a href="?tab=agents&amp;status=deleted">已归档</a>中。有关联记录的账号仅可停用或归档；彻底删除后才会释放登录账号和推广码。</p>
<?php foreach($agents as $a):
    $id=$a['id'];
    $contact=$agentContacts[$id]??null;
    if(!$contact)continue;
    $b=xgpAffBalance($db,$id);
    $archived=$a['state']==='deleted';
    $pendingContact=!$archived&&$contact['missing'];
    $contactFeedback=($contactResult['id']??'')===$id;
    $contactEdit=($contactResult['action']??'')==='change_agent_email';
    $editFailed=$contactFeedback&&$contactEdit&&$contactResult['error']!=='';
?>
<article class="agent-record" id="agent-<?= $h($id) ?>">
    <div class="agent-record-heading">
        <h3><?= $h($a['label']) ?> · <?= $h($a['code']) ?></h3>
        <span class="status status-<?= $h($a['state']) ?>"><?= $h($stateLabels[$a['state']]??$a['state']) ?></span>
        <?php if(!$archived&&$contact['pending']): ?><span class="status">待设置密码</span><?php endif; ?>
        <?php if($contact['blocks']): ?><small class="agent-protected">已关联<?= $h(implode('、',$contact['blocks'])) ?>，不可彻底删除</small><?php endif; ?>
    </div>
    <div class="agent-meta">
        <span>登录账号 <bdi><?= $h($a['login']) ?></bdi></span>
        <span>推广员邮箱 <?php if($contact['email']!==''): ?><bdi class="contact-ready"><?= $h($contact['email']) ?></bdi><?php else: ?><?= $contact['missing']?'未登记可显示的地址':'地址无法读取' ?><?php endif; ?></span>
        <span><?= !empty($a['self_allowed'])?'允许自购返佣':'不允许自购返佣' ?></span>
        <span>ID <?= $h($id) ?></span>
    </div>
    <div class="agent-actions">
        <?php if(!$archived): ?>
        <details class="agent-account-actions" data-account-panel="account">
            <summary>账号操作</summary>
            <form method="post">
                <?php $form('agent'); ?><input type="hidden" name="id" value="<?= $h($id) ?>">
                <input type="hidden" name="version" value="<?= $h($contact['version']) ?>">
                <label>操作<select name="change" required>
                    <option value="">请选择操作</option>
                    <option value="disabled">停用</option><option value="active">启用</option>
                    <?php if($a['state']==='active'&&$contact['email']!==''): ?><option value="reset"><?= $contact['pending']?'重新发送首次设密邮件':'发送重置密码邮件' ?></option><?php endif; ?>
                    <option value="allow_self">允许自购返佣</option><option value="deny_self">禁止自购返佣</option>
                    <option value="deleted">归档账号（保留记录）</option>
                </select></label>
                <p class="help-text" data-for-change="reset">链接将发至登记邮箱，30 分钟内有效。新链接会替代旧链接，在本人完成设置前不会更改已有密码。</p>
                <label>原因<textarea name="reason" required maxlength="1000"></textarea></label>
                <button>执行操作</button>
            </form>
        </details>
        <details class="agent-account-actions" data-account-panel="email" <?= $editFailed?'open':'' ?>>
            <summary>修改邮箱</summary>
            <form method="post" autocomplete="off">
                <?php $form('change_agent_email'); ?>
                <input type="hidden" name="id" value="<?= $h($id) ?>">
                <input type="hidden" name="version" value="<?= $h($contact['version']) ?>">
                <label>新的推广员邮箱<input type="email" name="new_email" value="<?= $h($contact['email']) ?>" required maxlength="254" spellcheck="false" autocomplete="off" placeholder="填写新的通知邮箱"></label>
                <button type="submit">保存邮箱</button>
                <p>新邮箱用于后续推广通知和自购返佣判断。保留个人通知开关，不改买家邮箱、历史订单或佣金。</p>
            </form>
        </details>
        <?php endif; ?>
        <form method="post" class="agent-support-form" data-agent-support="<?= $h($id) ?>">
            <?php $form('details'); ?><input type="hidden" name="agent_id" value="<?= $h($id) ?>">
            <input type="hidden" name="details_page" value="1"><button><?= $supportId===$id?'收起售后明细':'查看售后明细' ?></button>
        </form>
        <?php if(!$contact['blocks']): ?>
        <details class="agent-account-actions" data-account-panel="purge">
            <summary>彻底删除</summary>
            <form method="post" autocomplete="off">
                <?php $form('purge_agent'); ?>
                <input type="hidden" name="id" value="<?= $h($id) ?>">
                <input type="hidden" name="version" value="<?= $h($contact['version']) ?>">
                <p><strong>彻底删除「<?= $h($a['login']) ?>」后无法恢复。</strong> 登录账号、通知邮箱、个人设置和专属佣金规则将被删除，保留操作审计。若复用推广码，原推广链接将指向新账号。</p>
                <label>输入推广码 <?= $h($a['code']) ?> 确认<input name="confirm_code" type="text" autocomplete="off" maxlength="32" required placeholder="请手动输入推广码"></label>
                <button type="submit">确认彻底删除</button>
            </form>
        </details>
        <?php endif; ?>
    </div>
    <?php if($contactFeedback): ?>
        <?php if($contactResult['error']!==''): ?><p class="contact-result alert" role="alert"><?= $h($contactResult['error']) ?></p>
        <?php else: ?><p class="contact-result" role="status"><?= $contactEdit?'推广员邮箱已修改。':'原邮箱已确认。' ?>后续按通知设置发送，不补发历史邮件。</p><?php endif; ?>
    <?php endif; ?>
    <?php if($pendingContact): ?>
    <details class="contact-pending" <?= $contactFeedback&&!$contactEdit?'open':'' ?>>
        <summary>旧账号仅保留了邮箱校验值<span>确认原邮箱</span></summary>
        <form method="post" autocomplete="off">
            <?php $form('confirm_agent_email'); ?>
            <input type="hidden" name="id" value="<?= $h($id) ?>">
            <label>创建「<?= $h($a['login']) ?>」时填写的邮箱
                <input name="original_email" type="email" maxlength="254" autocomplete="off" spellcheck="false" placeholder="请输入原邮箱" required>
            </label>
            <button type="submit">确认并保存</button>
        </form>
        <p class="help-text">可核对原邮箱，也可直接使用「修改邮箱」指定新地址，无需买家验证。</p>
    </details>
    <?php endif; ?>
    <div class="agent-summary"><?php foreach(['orders'=>'成交','pending'=>'待结算','available'=>'可提现','frozen'=>'冻结','paid'=>'已打款','debt'=>'待抵扣'] as $key=>$label): ?><div><small><?= $h($label) ?></small><strong><?= $key==='orders'?$b[$key].' 单':'¥'.xgpPayMoney($b[$key]) ?></strong></div><?php endforeach; ?></div>
<div id="agent-support-<?= $h($a['id']) ?>" class="agent-support-panel" aria-live="polite" <?= $supportId!==$a['id']?'hidden':'' ?>><?= $supportId===$a['id']?$supportHtml:'' ?></div>
</article><?php endforeach; ?><?php if(!$agents): ?><p class="help-text">暂无符合条件的推广员。</p><?php endif; ?></section>
<?php elseif($tab==='rules'):
    $names=array_column($plans,'name','id');
    $formatRule=static function(?array $r):string {
        if(!$r||!$r['enabled'])return '不返佣';
        $money=xgpPayMoney((int)$r['value']);
        return $r['mode']==='fixed'?'¥'.$money.'/张':rtrim(rtrim($money,'0'),'.').'%';
    };
?>
<section class="commission-panel">
    <div class="commission-toolbar">
        <div><h2>套餐佣金 <span><?= count($plans) ?> 个套餐</span></h2>
        <p>按实收比例或每张卡的固定金额返佣，只影响新订单。</p></div>
        <form method="get" class="commission-scope">
            <input type="hidden" name="tab" value="rules">
            <label for="commission-agent">适用范围</label>
            <select id="commission-agent" data-agent-picker="scope" name="agent" aria-label="适用范围">
                <option value="">全站通用</option>
                <?php foreach($agentChoices as $a): if($a['state']==='deleted'&&$selected!==$a['id'])continue; ?>
                <option value="<?= $h($a['id']) ?>" data-login="<?= $h($a['login']) ?>" <?= $selected===$a['id']?'selected':'' ?>><?= $h($agentTitle($a['id']).($a['state']==='active'?'':' · '.$stateLabels[$a['state']])) ?></option>
                <?php endforeach; ?>
            </select>
            <button type="submit" class="secondary-button">切换</button>
        </form>
    </div>
    <?php if(isset($grid)&&($scope===''||$agentChoices[$scope]['state']!=='deleted')):
        $personal=$scope!=='';
        $defaults=['id'=>0,'name'=>$personal?'推广员默认':'全站默认','cents'=>0,'enabled'=>1];
    ?>
    <?php if(!$cfg['enabled']): ?><p class="commission-paused">推广总开关已关闭，可先设置规则。保存不会开启推广。</p><?php endif; ?>
    <form method="post" class="commission-grid" data-personal="<?= (int)$personal ?>" autocomplete="off">
        <?php $form('plan_rules'); ?>
        <input type="hidden" name="agent_id" value="<?= $h($scope) ?>">
        <input type="hidden" name="revision" value="<?= $h($grid['revision']) ?>">
        <div class="commission-line commission-labels" aria-hidden="true">
            <span>套餐 / 有效期</span><span>售价</span><span>返佣方式</span><span>返佣数值</span><span>规则来源</span><span>预计每张返佣</span>
        </div>
        <?php foreach([$defaults,...$plans] as $plan):
            $id=$plan['id'];$direct=$grid['own'][$id]??null;
            $mode=$direct?($direct['enabled']?$direct['mode']:'off'):'inherit';
            $value=$direct?xgpPayMoney($direct['value']):'';
            if($mode==='percent')$value=rtrim(rtrim($value,'0'),'.');
            $site=$grid['site'][$id]??$grid['site'][0]??null;
            $siteLabel=isset($grid['site'][$id])&&$id?'全站套餐':($site?'全站默认':'未设置');
            $effective=$direct??$grid['own'][0]??$site;
            $source=$direct&&$id?'单独设置':(isset($grid['own'][0])?$defaults['name']:$siteLabel);
            $estimate=$effective&&$effective['enabled']?xgpAffCommission($plan['cents'],$effective['mode'],$effective['value']):0;
            $inherit=$id?'跟随默认':($personal?'跟随全站':'不设默认');
        ?>
        <div class="commission-line commission-item <?= !$id?'commission-default':'' ?>" data-plan="<?= $id ?>" data-cents="<?= $plan['cents'] ?>"
             data-site="<?= $h(json_encode($site,JSON_THROW_ON_ERROR)) ?>" data-site-label="<?= $siteLabel ?>">
            <div class="commission-name"><strong><?= $h($plan['name']) ?></strong>
                <?php if(!$plan['enabled']): ?><span>已下架</span><?php endif; ?>
                <small><?= !$id?'未单独设置时使用':($plan['days']?$plan['days'].' 天':'永久有效') ?></small>
            </div>
            <div class="commission-price"><?= $id?'¥'.xgpPayMoney($plan['cents']):'—' ?></div>
            <select name="rules[<?= $id ?>][mode]" aria-label="<?= $h($plan['name']) ?>返佣方式">
                <?php foreach(['inherit'=>$inherit,'percent'=>'按比例','fixed'=>'固定金额','off'=>'不返佣'] as $key=>$title): ?>
                <option value="<?= $key ?>" <?= $mode===$key?'selected':'' ?>><?= $title ?></option>
                <?php endforeach; ?>
            </select>
            <div class="commission-amount">
                <input type="text" inputmode="decimal" name="rules[<?= $id ?>][value]" value="<?= $h($value) ?>"
                       aria-label="<?= $h($plan['name']) ?>返佣数值" maxlength="9" placeholder="输入数值">
                <span><?= $mode==='fixed'?'元':($mode==='percent'?'%':'') ?></span>
                <output hidden><?= $formatRule($effective) ?></output>
            </div>
            <span class="commission-source"><?= $source ?></span>
            <div class="commission-estimate"><strong><?= $id?'¥'.xgpPayMoney($estimate):$formatRule($effective) ?></strong><small><?= $id&&($effective['enabled']??false)&&$effective['mode']==='fixed'&&$effective['value']>$plan['cents']?'按实收封顶':'' ?></small></div>
        </div>
        <?php endforeach; ?>
        <?php if(!$plans): ?><p>还没有套餐，请先到 <a href="payments.php?tab=products">套餐管理</a> 添加。</p><?php endif; ?>
        <input type="hidden" name="complete" value="1">
        <div class="commission-actions">
            <p><?= $personal?'优先使用推广员套餐、推广员默认，再使用全站套餐、全站默认。':'新套餐自动跟随全站默认，推广员专属规则优先。' ?>选择「不返佣」会覆盖默认规则。预计金额按售价计算，实际不超过本单实收。</p>
            <span role="status"></span>
            <button type="reset" class="secondary-button" hidden>撤销修改</button><button type="submit">保存修改</button>
        </div>
    </form>
    <?php elseif(isset($grid)): ?><p>该推广员已归档，只能查看已保存的规则。</p><?php endif; ?>
</section>
<details class="commission-history" <?= !empty($filters['q'])||!empty($filters['status'])||!empty($_GET['history'])||$page>1?'open':'' ?>>
    <summary>已保存规则 · <?= (int)$listing['total'] ?> 条</summary>
    <?php xgpAffSearchForm('affiliates.php','rules',$filters,['placeholder'=>'推广员 / 套餐名称','states'=>['enabled'=>'正常计佣','disabled'=>'不返佣'],'agents'=>$agentChoices,'dates'=>false]); ?>
    <?php foreach($rules as $r): ?>
    <article><p><?= $h($r['agent_id']?$agentTitle($r['agent_id']):'全站通用') ?> / <?= $h($r['plan_id']?($names[$r['plan_id']]??'已删除套餐 #'.$r['plan_id']):'默认规则') ?> / <?= $formatRule($r) ?></p>
        <form method="post"><?php $form('remove_rule'); ?><input type="hidden" name="agent_id" value="<?= $h($r['agent_id']) ?>"><input type="hidden" name="plan_id" value="<?= (int)$r['plan_id'] ?>"><button class="remove-rule">删除规则</button></form>
    </article>
    <?php endforeach; ?>
    <?php xgpAffPagination('affiliates.php','rules',$filters,$listing); ?>
</details>
<?php elseif($tab==='orders'): ?>
<section><div class="section-heading"><h2>分佣订单账本</h2><p>只显示有推广员的订单。待核对和不结算的订单不计入净佣金。</p></div>
<?php if($list): ?><div class="table-scroll"><table class="orders-table order-grid"><thead><tr><th>订单号</th><th>商品</th><th>客户邮箱</th><th>实收金额</th><th>净佣金</th><th>佣金状态</th><th>设备 UDID</th><th>操作</th></tr></thead><tbody>
<?php foreach($list as $r): $devices=xgpAffOrderUdids($db,$r); ?><tr><td><code class="order-number"><?= $h($r['order_no']) ?></code></td><td><?= $h($r['product']) ?></td><td><?= $h(xgpMailOpen('aff-payer:'.$r['order_no'],$r['payer_email'])) ?></td><td>¥<?= xgpPayMoney((int)$r['paid_cents']) ?></td><td>¥<?= xgpPayMoney($r['net_commission']) ?></td><td><span class="status status-<?= $h($r['display_state']) ?>"><?= $h(xgpAffOrderLabels()[$r['display_state']]??'处理中') ?></span></td><td><?= $h($devices?implode(' / ',$devices):'未绑定设备') ?></td><td><button type="button" class="record-toggle" data-record-toggle="order-detail-<?= $h($r['order_no']) ?>" aria-controls="order-detail-<?= $h($r['order_no']) ?>" aria-expanded="false">展开</button></td></tr><?php endforeach; ?>
</tbody></table></div><?php else: ?><p class="muted">暂无符合条件的订单。</p><?php endif; ?>
<?php foreach($list as $r): ?>
<article id="order-detail-<?= $h($r['order_no']) ?>" class="admin-order-actions record-detail-panel" hidden><h3>订单详情与处理</h3><p>订单 <?= $h($r['order_no']) ?> · <?= $h(date('Y-m-d H:i',(int)$r['created_at'])) ?></p><p>客户 <?= $h($r['customer_id']) ?>，推广员 <?= $h($agentTitle($r['agent_id'])) ?></p><p>实收 ¥<?= xgpPayMoney((int)$r['paid_cents']) ?> / 原佣金 ¥<?= xgpPayMoney((int)$r['commission']) ?> / 已退款 ¥<?= xgpPayMoney((int)$r['refunded']) ?> / 已冲佣 ¥<?= xgpPayMoney((int)$r['reversed']) ?></p>
<?php if($r['state']==='review'): ?><form method="post"><?php $form('review'); ?><input type="hidden" name="order_no" value="<?= $h($r['order_no']) ?>"><label>核对结果<select name="decision"><option value="void">不结算本单佣金</option><option value="approve">按本单冻结推广员和规则结算</option></select></label><label>原因<textarea name="reason" required></textarea></label><button>保存核对结果</button></form><?php endif; ?>
<?php if($r['paid_at']): ?><details><summary>登记实际退款</summary><p>只登记已经实际退给买家的款项，不会调用支付平台退款。</p><form method="post"><?php $form('refund'); ?><input type="hidden" name="order_no" value="<?= $h($r['order_no']) ?>"><label>本次退款金额（元）<input name="amount" inputmode="decimal" required></label><label>唯一退款流水<input name="ref" maxlength="80" required></label><label>原因<textarea name="reason" required></textarea></label><button>登记并冲佣</button></form></details><?php endif; ?></article>
<?php endforeach; ?></section>
<?php elseif($tab==='customers'): ?>
<section><h2>永久归属调整</h2><p>调整只影响未来订单，历史订单的推广员保持原记录。清空归属后不会被新链接自动认领。</p>
<?php foreach($list as $r): ?>
<article>
    <p>客户 <?= $h($r['id']) ?>，当前推广员 <?= $h($agentTitle($r['agent_id'])) ?></p>
    <p>邮箱 <?= $h(xgpMailOpen('aff-customer:'.$r['id'],$r['current_email'])) ?></p>
    <details class="compact-action">
        <summary>调整客户归属</summary>
        <?php if($compactChoices): ?>
        <a class="agent-fallback" href="<?= $h(xgpAffQueryUrl('affiliates.php',[],['tab'=>'customers','q'=>$r['id']])) ?>">打开该客户的完整调整表单</a>
        <?php endif; ?>
        <form method="post" <?= $compactChoices?'hidden':'' ?>>
            <?php $form('adjust'); ?><input type="hidden" name="customer_id" value="<?= $h($r['id']) ?>">
            <?php $agentSelect($r['id'],$r['agent_id']); ?>
            <label>调整原因<textarea name="reason" required></textarea></label><button type="submit">调整归属</button>
        </form>
    </details>
</article>
<?php endforeach; ?></section>
<?php elseif($tab==='withdrawals'): ?>
<section><div class="section-heading"><h2>提现审核与手工打款</h2></div><p class="help-text">审核通过后，需站长实际打款，再登记唯一流水。已审核申请可驳回释放冻结。</p>
<?php if($list): ?><div class="table-scroll"><table class="orders-table order-grid payout-grid"><thead><tr><th>申请时间</th><th>推广员</th><th>金额</th><th>渠道</th><th>收款人</th><th>账号 / 收款码</th><th>状态</th><th>申请编号 / 流水</th><th>操作</th></tr></thead><tbody><?php foreach($list as $r): ?><tr><td><?= $h(date('Y-m-d H:i',(int)$r['created_at'])) ?></td><td><?= $h($agentTitle($r['agent_id'])) ?></td><td>¥<?= xgpPayMoney((int)$r['cents']) ?></td><?php xgpAffPayoutCells($r,'affiliates.php'); ?><td><span class="status status-<?= $h($r['state']) ?>"><?= $h($stateLabels[$r['state']]??$r['state']) ?></span></td><td><code><?= $h($r['id']) ?></code><?php if($r['transfer_ref']): ?> / <code><?= $h($r['transfer_ref']) ?></code><?php endif; ?></td><td><button type="button" class="record-toggle" data-record-toggle="payout-detail-<?= $h($r['id']) ?>" aria-controls="payout-detail-<?= $h($r['id']) ?>" aria-expanded="false">展开</button></td></tr><?php endforeach; ?></tbody></table></div><?php else: ?><p class="muted">暂无符合条件的提现记录。</p><?php endif; ?>
<?php foreach($list as $r): ?><article id="payout-detail-<?= $h($r['id']) ?>" class="record-detail-panel" hidden><h3>提现详情与处理</h3><p><?= $h($r['id']) ?> · <?= $h($agentTitle($r['agent_id'])) ?> · ¥<?= xgpPayMoney((int)$r['cents']) ?></p><?php xgpAffPayoutView($r,'affiliates.php'); ?><p>打款流水 <?= $h($r['transfer_ref']??'未打款') ?></p><?php if(in_array($r['state'],['requested','approved'],true)): ?><form method="post"><?php $form('withdrawal'); ?><input type="hidden" name="id" value="<?= $h($r['id']) ?>"><label>操作<select name="change"><?php if($r['state']==='requested'): ?><option value="approve">审核通过</option><?php else: ?><option value="pay">确认已实际打款</option><?php endif; ?><option value="reject">驳回并释放冻结</option></select></label><label data-for-change="pay">唯一打款流水<input name="ref" maxlength="120"></label><label>处理原因<textarea name="reason" required></textarea></label><label data-for-change="reject"><input type="checkbox" name="share_reason" value="1" checked> 驳回时将原因告知推广员（含内部信息请取消勾选）</label><button>保存</button></form><?php endif; ?></article><?php endforeach; ?></section>
<?php elseif($tab==='audit'): ?>
<section><h2>审计记录</h2>
<?php $auditNames=['invite_issued'=>'创建邀请','invite_revoked'=>'撤销邀请','invite_registered'=>'邀请注册完成','agent_create'=>'新增推广员','agent_email_confirm'=>'确认推广员原邮箱','agent_email_change'=>'修改推广员邮箱','agent_purged'=>'彻底删除推广员','agent_active'=>'启用推广员','agent_disabled'=>'停用推广员','agent_reset'=>'发起密码重置','agent_reinvite'=>'补发首次设密邮件','password_initialized'=>'完成首次设密','password_reset_done'=>'完成密码重置','password_changed'=>'推广员自助改密','mail_policy'=>'设置推广邮件规则','mail_preferences'=>'修改个人邮件通知','agent_deleted'=>'归档推广员','agent_allow_self'=>'允许自购返佣','agent_deny_self'=>'禁止自购返佣','login'=>'登录','login_failed'=>'登录失败','rule_remove'=>'删除佣金规则','review'=>'核对佣金','admin_view'=>'后台查阅','rule'=>'佣金规则','commission'=>'订单计佣','first_payment'=>'首次成交','refund_unbind'=>'退款解除归属','refund'=>'登记退款','withdraw_request'=>'申请提现','withdraw_cancel'=>'撤销提现','withdraw_approve'=>'审核通过','withdraw_pay'=>'登记打款','withdraw_reject'=>'驳回提现','attribution'=>'调整归属','order_details'=>'查看售后订单','customer_details'=>'查看客户','receipt_view'=>'查看收款码','email_change'=>'变更邮箱','settings'=>'修改设置']; ?>
<?php foreach($list as $r): ?><article><p><?= $h(date('Y-m-d H:i:s',(int)$r['created_at'])) ?> · <?= $h($r['actor']) ?> · <strong><?= $h($auditNames[$r['action']]??$r['action']) ?></strong> · <?= $h($r['ref']) ?></p><details class="compact-action"><summary>查看变更详情</summary><pre><?php $detail=json_decode((string)$r['detail'], true); echo $h(is_array($detail)?json_encode($detail,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES):$r['detail']); ?></pre></details></article><?php endforeach; ?></section>
<?php endif; ?>
<?php if(!in_array($tab,['settings','rules'],true))xgpAffPagination('affiliates.php',$tab,$filters,$listing); ?></div><script defer src="../assets/js/affiliate.js?v=13"></script><?php renderFooter(); ?>
