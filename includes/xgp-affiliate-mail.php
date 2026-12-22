<?php
declare(strict_types=1);

// Each kind has its own currently selected layout and independent editable copies.
const XGP_AFF_SECURITY_MAIL=[
    'aff_new'=>'推广账号开通','aff_change'=>'自助修改密码','aff_reset'=>'管理员重置密码',
];
const XGP_AFF_SETUP_SECONDS=1800;
const XGP_AFF_SETUP_BUTTONS=['aff_new'=>'设置登录密码','aff_reset'=>'重新设置密码'];
const XGP_AFF_INVITE_MAIL=['aff_invite'=>'邀请注册'];
const XGP_AFF_ACTION_BUTTONS=XGP_AFF_SETUP_BUTTONS+['aff_invite'=>'注册推广账号'];
const XGP_AFF_BUSINESS_MAIL=[
    'aff_sale'=>'推广订单成交','aff_refund'=>'推广订单退款','aff_commission'=>'佣金审核变动','aff_payout'=>'提现处理结果',
];
const XGP_AFF_ADMIN_MAIL=[
    'aff_adm_request'=>'新的提现申请','aff_adm_cancel'=>'提现申请撤销','aff_adm_sale'=>'推广订单成交',
    'aff_adm_refund'=>'推广订单退款','aff_adm_review'=>'佣金待核对',
];
const XGP_AFF_MAIL_SCOPES=XGP_AFF_SECURITY_MAIL+XGP_AFF_BUSINESS_MAIL+XGP_AFF_ADMIN_MAIL+XGP_AFF_INVITE_MAIL;
const XGP_AFF_VERIFY_MAIL=['aff_verify'=>'邀请注册验证码'];
const XGP_AFF_EDITOR_MAIL=XGP_AFF_MAIL_SCOPES+XGP_AFF_VERIFY_MAIL;
const XGP_AFF_MAIL_EVENTS=[
    'agent_create'=>'aff_new','agent_reinvite'=>'aff_new','password_changed'=>'aff_change','agent_reset'=>'aff_reset',
    'withdraw_approve'=>'aff_payout','withdraw_reject'=>'aff_payout','withdraw_pay'=>'aff_payout',
    'commission'=>'aff_sale','refund'=>'aff_refund','review'=>'aff_commission',
];
const XGP_AFF_ADMIN_EVENTS=[
    'withdraw_request'=>'aff_adm_request','withdraw_cancel'=>'aff_adm_cancel',
    'commission'=>'aff_adm_sale','refund'=>'aff_adm_refund',
];
// The site policy is independent of the financial settings (1) and email index (2).
function xgpAffMailPolicy($db,bool $resolveRecipient=true):array {
    $defaults=['recipient'=>'site','address'=>'','aff_adm_sale'=>0]+array_fill_keys(array_keys(XGP_AFF_EDITOR_MAIL),1);
    $raw=xgpMailSql($db,'SELECT body FROM '.xgpMailTableForAff($db,'settings').' WHERE id=3')->fetchColumn();
    $saved=$raw===false?[]:json_decode(xgpMailOpen('aff-mail-policy',$raw),true,4,JSON_THROW_ON_ERROR);
    if(!is_array($saved))throw new RuntimeException('推广邮件设置不可用。');
    $cfg=array_intersect_key($saved,$defaults)+$defaults;
    // Before separate routes, "site" referred to the update centre. Keep the old
    // destination as a dedicated inbox, never follow a newly edited update inbox.
    if($resolveRecipient&&$cfg['recipient']==='site'){
        try {
            require_once __DIR__.'/xgp-updates.php';
            $legacy=(new XgpUpdates(dirname(__DIR__)))->siteMailbox();
            if($legacy==='')$cfg['recipient']='default';
            else{
                $cfg['address']=xgpSmtpNormalizeEmail($legacy);
                $cfg['recipient']='custom';
            }
        }catch(Throwable $e){
            $cfg['recipient']='custom';
            $cfg['address']='';
        }
    }
    return $cfg;
}
function xgpAffAdminAddress(array $policy,$db=null):string {
    try {
        if($policy['recipient']==='custom')return xgpSmtpNormalizeEmail($policy['address']);
        if($policy['recipient']==='default'&&$db)return xgpMailAdminInbox($db);
    }catch(Throwable $e){}
    return '';
}
function xgpAffSaveMailPolicy($db,array $input,string $actor):void {
    $mode=$input['recipient']??'';
    if(!in_array($mode,['default','custom'],true)||!is_string($input['address']??''))throw new XgpAffiliateInput('请选择管理员收件方式。');
    $address=$input['address']??'';
    if($mode==='default'&&$address!=='')throw new XgpAffiliateInput('填写专用地址时，请选择「专用邮箱」。');
    xgpAffTx($db,static function()use($db,$input,$actor,$mode,$address){
        xgpAffSettings($db,true);
        $cfg=xgpAffMailPolicy($db);
        $cfg['recipient']=$mode;
        if($mode==='custom')$cfg['address']=xgpSmtpNormalizeEmail($address!==''?$address:$cfg['address']);
        foreach(XGP_AFF_EDITOR_MAIL as $key=>$_)$cfg[$key]=(int)(($input[$key]??'')==='1');
        $t=xgpAffTable($db,'settings');
        $body=xgpMailSeal('aff-mail-policy',json_encode($cfg,JSON_THROW_ON_ERROR));
        xgpAffInsertIgnore($db,$t,'id,body','3,?',[$body]);
        xgpAffSql($db,"UPDATE $t SET body=? WHERE id=3",[$body]);
        xgpAffAudit($db,$actor,'mail_policy','3',['recipient'=>$mode,'enabled'=>array_keys(array_filter(array_intersect_key($cfg,XGP_AFF_EDITOR_MAIL)))]);
    });
}
function xgpAffStoreContact($db,string $id,string $email):void {
    // Not a buyer and not a campaign subscription.
    xgpMailSql($db,'INSERT INTO '.xgpAffTable($db,'contacts').' (id,address) VALUES (?,?)',
        [$id,xgpMailSeal('aff-contact:'.$id,$email)]);
}
function xgpAffMailOptions(?string $raw):array {
    $defaults=['enabled'=>1]+array_fill_keys(array_keys(XGP_AFF_BUSINESS_MAIL),1);
    if($raw===null)return $defaults;
    $saved=json_decode($raw,true,4,JSON_THROW_ON_ERROR);
    if(!is_array($saved))throw new RuntimeException('通知设置不可用。');
    return array_intersect_key($saved,$defaults)+$defaults;
}
function xgpAffMailPreferences($db,string $id):array {
    $raw=xgpMailSql($db,'SELECT preferences FROM '.xgpMailTableForAff($db,'contacts').' WHERE id=?',[$id])->fetchColumn();
    return xgpAffMailOptions(is_string($raw)?$raw:null);
}
function xgpAffSaveMailPreferences($db,array $input):void {
    $identity=xgpAffIdentity($db);
    if(!$identity)throw new XgpAffiliateInput('请重新登录。');
    $id=$identity['id'];$revision=$_SESSION['xgp_aff_auth']['revision'];
    xgpAffTx($db,static function()use($db,$id,$revision,$input){
        $cfg=xgpAffSettings($db,true);$agent=xgpAffAgentLock($db,$id);
        if(!$cfg['login']||$agent['state']!=='active'||(int)$agent['revision']!==$revision)throw new XgpAffiliateInput('账号状态已更改，请重新登录。');
        $t=xgpAffTable($db,'contacts');
        xgpAffInsertIgnore($db,$t,'id,address','?,?',[$id,'']);
        $settings=xgpAffMailPreferences($db,$id);
        $policy=xgpAffMailPolicy($db,false);
        $settings['enabled']=(int)(($input['enabled']??'')==='1');
        foreach(XGP_AFF_BUSINESS_MAIL as $key=>$_){
            if($policy[$key]&&isset($input['shown'][$key]))$settings[$key]=(int)(($input[$key]??'')==='1');
        }
        xgpAffSql($db,"UPDATE $t SET preferences=? WHERE id=?",[json_encode($settings,JSON_THROW_ON_ERROR),$id]);
        xgpAffAudit($db,'affiliate:'.$id,'mail_preferences',$id,['enabled'=>$settings['enabled']]);
    });
}
function xgpAffMailEvent($db,string $ref,bool $checkPreferences=true,string $kind='partner'):?array {
    $admin=$kind==='promoadmin';
    if(!$admin&&$kind!=='partner')return null;
    $row=xgpMailSql($db,'SELECT action,ref,detail,created_at FROM '.xgpMailTableForAff($db,'audit').' WHERE id=?',[$ref])->fetch(PDO::FETCH_ASSOC);
    if(!$row)return null;
    $scope=($admin?XGP_AFF_ADMIN_EVENTS:XGP_AFF_MAIL_EVENTS)[$row['action']]??null;
    if(!$scope)return null;
    $detail=json_decode($row['detail'],true,8,JSON_THROW_ON_ERROR);
    $id=$detail['agent']??'';
    // A disputed sale is a single actionable alert for the admin, not two copies.
    if($scope==='aff_adm_sale'&&($detail['state']??'')==='review')$scope='aff_adm_review';
    if(!$id&&$scope!=='aff_adm_review')return null;
    $policy=xgpAffMailPolicy($db,$admin);
    if($checkPreferences&&!$policy[$scope])return null;
    $agent=!$id?['login'=>'原订单未指定推广员']:xgpMailSql($db,'SELECT a.id,a.login,a.revision,a.email_hash,a.state,c.address,c.preferences FROM '.xgpMailTableForAff($db,'agents').' a LEFT JOIN '.
        xgpMailTableForAff($db,'contacts').' c ON c.id=a.id WHERE a.id=?',[$id])->fetch(PDO::FETCH_ASSOC);
    if(!$agent)return null;
    if($admin){
        $email=xgpAffAdminAddress($policy,$db);
        if($email==='')return null;
        $hash=xgpMailHash($email);
    }else{
        if($agent['state']==='deleted')return null;
        $hash=$agent['email_hash'];
        if($checkPreferences&&isset(XGP_AFF_BUSINESS_MAIL[$scope])){
            $prefs=xgpAffMailOptions($agent['preferences']);
            if(!$prefs['enabled']||!$prefs[$scope])return null;
        }
        // The affiliate contact is the only delivery address. A buyer record is not a contact.
        if(empty($agent['address']))return null;
        $email=xgpMailOpen('aff-contact:'.$id,$agent['address']);
        if(!filter_var($email,FILTER_VALIDATE_EMAIL)||!hash_equals($hash,xgpMailHash($email)))return null;
    }
    $setup=[];
    if(isset(XGP_AFF_SETUP_BUTTONS[$scope])&&($detail['setup']??0)===1){
        require_once __DIR__.'/xgp-affiliate-access.php';
        if($agent['state']!=='active')return null;
        $setup=['request_id'=>$ref,'binding'=>xgpAffContactVersion($agent,$agent['address'])];
    }
    return $setup+['hash'=>$hash,'to'=>$email,'login'=>$agent['login'],'scope'=>$scope,
        'action'=>$row['action'],'time'=>(int)$row['created_at'],'ref'=>$row['ref'],'data'=>$detail];
}
function xgpMailTableForAff($db,string $table):string {
    return $db->getTable('xgp_aff_'.$table);
}

// Read the committed audit ID before enqueuing. Duplicate payment callbacks and
// rolled-back transactions cannot produce a second or phantom notification.
function xgpAffMailFlush($db):void {
    $id=spl_object_id($db);
    $events=$GLOBALS['xgp_aff_mail'][$id]??[];
    if(!$events||$db->getPdo()->inTransaction())return;
    unset($GLOBALS['xgp_aff_mail'][$id]);
    foreach($events as $ref=>$action)foreach(['partner'=>XGP_AFF_MAIL_EVENTS,'promoadmin'=>XGP_AFF_ADMIN_EVENTS] as $kind=>$routes)try {
        if(!isset($routes[$action]))continue;
        if(!xgpMailEnabled($db))continue;
        $event=xgpAffMailEvent($db,(string)$ref,true,$kind);
        if(!$event)continue;
        $job=hash('sha256',($kind==='partner'?'affiliate:':'promoadmin:').$ref);$now=time();
        $insert=xgpMailSqlite($db)?'INSERT OR IGNORE':'INSERT IGNORE';
        $sent=xgpMailSql($db,$insert.' INTO '.xgpMailTable($db,'jobs').
            " (job,kind,ref,buyer,status,created_at,touched) VALUES (?,?,?,?,'queued',?,?)",
            [$job,$kind,$ref,$event['hash'],$now,$now]);
        if($sent->rowCount()&&PHP_SAPI!=='cli')xgpMailSchedule($db,$job);
    } catch(Throwable $e) {
        error_log('Affiliate notification not queued; check mail service.');
    }
}
function xgpAffMailPresets(string $scope):array {
    $label=XGP_AFF_MAIL_SCOPES[$scope];
    $admin=isset(XGP_AFF_ADMIN_MAIL[$scope]);
    $security=isset(XGP_AFF_SECURITY_MAIL[$scope]);
    $center=$admin?'推广管理':'推广员中心';
    $cta=XGP_AFF_ACTION_BUTTONS[$scope]??('进入'.$center);
    $linkLabel=XGP_AFF_ACTION_BUTTONS[$scope]??$center;
    $salutation=$security?'你好！':($admin?'管理员你好，推广员：{{login}}':'你好，{{login}}：');
    $subject='{{site}} · '.($admin?'管理员 · ':'').$label;
    $hint=match($scope){
        'aff_invite'=>'本邀请仅可注册一个账号，请勿转发。若你没有申请加入，请忽略本邮件。',
        'aff_new'=>'如果你不认识这个账号，请忽略本邮件，不要转发链接。',
        'aff_change'=>'如果不是你本人修改的密码，请立即联系管理员。',
        'aff_reset'=>'如果你没有申请重置，请忽略本邮件并联系管理员。原密码保持有效。',
        'aff_adm_request'=>'请登录后台核对申请金额和收款资料，再处理提现。',
        'aff_adm_cancel'=>'这笔申请已撤销，无需打款。请以后台最新状态为准。',
        'aff_adm_review'=>'这笔订单需要人工核对归属。请先复核，再决定是否结算佣金。',
        'aff_adm_sale'=>'订单已计佣，可在推广订单中查看结算进度。',
        'aff_adm_refund'=>'请在推广订单中核对退款金额及佣金冲减记录。',
        'aff_payout'=>'请在推广员中心查看提现记录。若非本人申请，请联系站长。',
        default=>'登录推广员中心查看明细，实际结算以账户记录为准。',
    };
    $accountText=$security?"登录账号：{{login}}\n密码状态：{{password_status}}\n":'';
    $accountHtml=$security
        ? '<p style="margin:14px 0 4px;color:#244457;line-height:24px;overflow-wrap:anywhere">登录账号：<strong>{{login}}</strong></p>'
            .'<p style="margin:0;color:#244457;line-height:24px">密码状态：{{password_status}}</p>'
        : '';
    $text=$salutation."\n\n{{event}}\n".$accountText."{{detail}}\n发生时间：{{date}} {{time}}\n\n".$hint."\n".$linkLabel."：{{url}}\n{{site}}";
    $content='<p style="font-size:15px;color:#284459;margin:0 0 14px">'.$salutation.'</p>'
        .'<div style="background-color:#f0f7f8;padding:18px;border-radius:12px;border-left:4px solid #087c75">'
        .'<strong style="font-size:18px;color:#15384a">{{event}}</strong>'
        .$accountHtml
        .'<p style="color:#244457;line-height:24px">{{detail}}</p>'
        .'<span style="color:#5e7282;font-size:13px">{{date}} {{time}}</span></div>'
        .'<p style="color:#5e7282;font-size:14px;line-height:22px">'.$hint.'</p>';
    $site=xgpMailSiteFrame($center,$content,$cta,'{{url}}',false);
    $ctaStyle=isset(XGP_AFF_ACTION_BUTTONS[$scope])?'display:block;text-align:center;padding:12px;color:#ffffff;background-color:#285cc1;border-radius:9px;text-decoration:none':'color:#285cc1';
    $classic='<div style="background-color:#eff4fc;padding:20px"><div style="max-width:560px;margin:0 auto;background-color:#ffffff;padding:24px;border-radius:14px;border-top:4px solid #285cc1">'
        .'<h2 style="color:#183970">{{site}} · '.$label.'</h2>'.$content
        .'<p><a href="{{url}}" style="'.$ctaStyle.'">'.$cta.' →</a></p></div></div>';
    return ['site'=>['label'=>'站点同款','subject'=>$subject,'body'=>$site,'text'=>$text],
        'classic'=>['label'=>'经典蓝','subject'=>$subject,'body'=>$classic,'text'=>$text]];
}
function xgpAffMailSample(string $scope):array {
    $action=array_search($scope,isset(XGP_AFF_ADMIN_MAIL[$scope])?XGP_AFF_ADMIN_EVENTS:XGP_AFF_MAIL_EVENTS,true);
    if($scope==='aff_adm_review')$action='commission';
    if($scope==='aff_invite')$action='registration_invite';
    if($scope==='aff_payout')$action='withdraw_pay';
    return ['scope'=>$scope,'login'=>'示例推广员','time'=>time(),'action'=>$action,'ref'=>'DEMO012345',
        'data'=>['paid'=>3000,'cents'=>$action==='commission'?600:1000,'reversed'=>200,'after'=>'earned','state'=>$scope==='aff_adm_review'?'review':'earned']];
}
function xgpAffMailVars(array $event,array $brand):array {
    $d=$event['data'];$at=$event['time'];
    $admin=isset(XGP_AFF_ADMIN_MAIL[$event['scope']]);
    $url=$admin?'admin/affiliates.php?tab='.(str_starts_with($event['action'],'withdraw_')?'withdrawals':'orders'):'partners.php';
    if(isset(XGP_AFF_SETUP_BUTTONS[$event['scope']]))$url.='?setup=1';
    if($event['scope']==='aff_invite')$url.='?register=1';
    $money=static fn($c)=>'¥'.number_format((int)$c/100,2,'.','');
    $amount=$money($d['cents']??0);
    $tail='尾号 '.substr($event['ref'],-6);
    [$status,$detail]=match($event['action']){
        'registration_invite'=>['邀请你成为推广员','请自行填写名称、登录账号、推广码和密码，在 '.date('Y-m-d H:i',$d['expires']??($at+86400)).' 前完成注册。将使用收到邀请的邮箱，无需再输入验证码。'],
        'agent_create','agent_reinvite'=>['你的推广账号已开通','请先设置密码，再使用推广账号登录。链接自申请起 30 分钟内有效，仅可使用一次。'],
        'password_changed'=>['登录密码已修改','原密码和旧登录状态已失效，请使用你刚设置的新密码重新登录。'],
        'agent_reset'=>['管理员已发起密码重置','链接自申请起 30 分钟内有效，仅可使用一次。成功设置新密码后，所有设备都需要重新登录。'],
        'withdraw_request'=>['有新的提现申请',"提现单{$tail}，申请金额 {$amount}，待审核。"],
        'withdraw_cancel'=>['提现申请已撤销',"提现单{$tail}，{$amount} 已解除冻结。"],
        'withdraw_approve'=>['提现审核已通过',"提现单{$tail}，{$amount} 等待打款。"],
        'withdraw_reject'=>['提现申请未通过',"提现单{$tail}，{$amount} 已解除冻结。".(empty($d['share_reason'])||empty($d['reason'])?'':'驳回原因：'.preg_replace('/[\s\p{Cc}\x{00a0}]+/u',' ',$d['reason']))],
        'withdraw_pay'=>['提现已打款',"提现单{$tail}，打款金额 {$amount}，请核对到账情况。"],
        'commission'=>[$event['scope']==='aff_adm_review'?'推广佣金待核对':'推广订单已成交',"订单{$tail}，实付 ".$money($d['paid']).'。'.($d['state']==='review'?'佣金待核对，暂不计入收益。':"本单佣金 {$amount}。")],
        'refund'=>['推广订单有退款',"订单{$tail}，本次退款 {$amount}，对应冲减佣金 ".$money($d['reversed']).'。'],
        'review'=>[$d['after']==='earned'?'佣金核对通过':'佣金核对未通过',"订单{$tail}，本次核对后计入佣金 {$amount}。"],
    };
    $vars=['login'=>$event['login'],'event'=>$status,'detail'=>$detail,'date'=>date('Y-m-d',$at),
        'time'=>date('H:i:s',$at),'year'=>date('Y',$at),'url'=>($brand['url']??'')!==''?$brand['url'].$url:''];
    // Describe the recorded operation only, never read a password or hash into a template.
    if(isset(XGP_AFF_SECURITY_MAIL[$event['scope']])){
        $vars['password_status']=match($event['scope']){
            'aff_new'=>'等待首次设置',
            'aff_change'=>'已自助修改',
            'aff_reset'=>'等待重新设置',
        };
    }
    if(!empty($event['legacy'])){
        $vars['url']=$brand['url'].'partners.php';
        $vars['event']=$event['scope']==='aff_new'?'你的推广账号已开通':'管理员已重置密码';
        $vars['detail']='这是之前的账号操作通知。需要设置密码时，请联系管理员发送新链接。';
        $vars['password_status']='已设置';
    }
    return $vars;
}
function xgpAffMailMessage($db,array $event):?array {
    $scope=$event['scope'];
    $copy=xgpSystemMailLoad($db,$scope,xgpSystemMailCurrent($db,$scope));
    $brand=xgpMailBrand($db);
    if($brand['url']==='')throw new RuntimeException('请配置站点网址。');
    if(!isset(XGP_AFF_SETUP_BUTTONS[$scope]))return xgpSystemMailRender($scope,$copy,$brand,'',$event);
    // Pre-upgrade messages cannot mint a new ticket for a previously set password.
    if(!isset($event['request_id'])){
        $copy=['subject'=>$copy['subject'],'format'=>'html','body'=>'<p>登录账号：{{login}}</p><p>{{event}}</p><p>{{detail}}</p>'];
        $event['legacy']=true;
        return xgpSystemMailRender($scope,$copy,$brand,'',$event);
    }
    $message=xgpSystemMailRender($scope,$copy,$brand,'',$event);
    if(!str_starts_with($brand['url'],'https://'))throw new RuntimeException('请配置本站 HTTPS 地址。');
    $ticket=xgpAffSetupTicket($db,$event);
    if($ticket===null)return null;
    // Only a complete local href can receive a ticket. Never expand it in
    // editable fields, subjects, attributes of other links or image URLs.
    $landing=$brand['url'].'partners.php?setup=1';
    return xgpAffPersonalLink($message,$landing,$ticket,XGP_AFF_SETUP_BUTTONS[$scope]);
}
function xgpAffPersonalLink(array $message,string $landing,#[\SensitiveParameter] string $ticket,string $label):array {
    $url=$landing.'#'.$ticket;
    if($message['html']!==null){
        $needle=' href="'.$landing.'"';
        $message['html']=str_replace($needle,' href="'.$url.'"',$message['html'],$count);
        if(!$count)throw new RuntimeException('缺少邮件操作入口。');
    }
    $plain=str_replace([$label.'：'.$landing,$label.' → '.$landing,$landing],'',$message['body']);
    $message['body']=trim($plain)."\n\n".$label."：".$url;
    return $message;
}
