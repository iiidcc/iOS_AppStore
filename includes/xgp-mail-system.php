<?php
declare(strict_types=1);

require_once __DIR__.'/xgp-mail.php';
require_once __DIR__.'/xgp-mail-editor.php';
require_once __DIR__.'/xgp-mail-otp.php';
require_once __DIR__.'/xgp-mail-digest.php';
require_once __DIR__.'/xgp-update-mail.php';
require_once __DIR__.'/xgp-affiliate-mail.php';

/** System mail has no buyer, order, card, feed URL or SMTP configuration fields. */
function xgpSystemMailFields(string $scope): array
{
    if($scope==='aff_verify')return xgpSystemMailFields('otp');
    if(isset(XGP_AFF_MAIL_SCOPES[$scope])){
        $fields=['login'=>$scope==='aff_invite'?'邀请称呼':'推广员登录账号'];
        if(isset(XGP_AFF_SECURITY_MAIL[$scope]))$fields['password_status']='密码状态';
        return $fields+['event'=>'事件标题','detail'=>'变动说明','url'=>XGP_AFF_ACTION_BUTTONS[$scope]??(isset(XGP_AFF_ADMIN_MAIL[$scope])?'推广管理':'推广员中心'),
            'site'=>'站点名称','logo'=>'Logo 地址','date'=>'发生日期','time'=>'发生时间','year'=>'年份'];
    }
    if ($scope==='update') return xgpUpdateMailFields();
    return match ($scope) {
        'otp'=>['code'=>'验证码（仅正文）','minutes'=>'有效分钟数'],
        'digest'=>['failed'=>'同步异常源数','alerts'=>'需关注应用数','hidden'=>'自动下架数','subscriptions_url'=>'订阅源管理页'],
        default=>throw new InvalidArgumentException('请选择有效的系统邮件类型。'),
    } + ['site'=>'站点名称','logo'=>'Logo 地址','date'=>'当前日期','time'=>'当前时间','year'=>'年份'];
}

function xgpSystemMailPresets(string $scope): array
{
    if($scope==='aff_verify'){
        $base=xgpSystemMailPresets('otp');
        foreach($base as $id=>$preset){
            $base[$id]['subject']='{{site}} · 推广员注册验证码';
            foreach(['body','text'] as $part)$base[$id][$part]=str_replace('购买卡密、领取卡密或查询订单时验证邮箱','通过邀请链接注册推广员账号',$preset[$part]);
        }
        return ['site'=>$base['site'],'classic'=>$base['classic']];
    }
    if(isset(XGP_AFF_MAIL_SCOPES[$scope]))return xgpAffMailPresets($scope);
    if ($scope==='update') {
        $site=xgpUpdateMailPreset();
        $classic=<<<'HTML'
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" bgcolor="#f2f5fc" style="width:100%;font-family:Arial,Microsoft YaHei,sans-serif;">
<tr><td align="center" style="padding:24px 12px;">
  <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" bgcolor="#ffffff" style="width:100%;max-width:558px;table-layout:fixed;border-radius:16px;">
    <tr><td bgcolor="#1e2d63" style="padding:20px;color:#ffffff;border-radius:16px 16px 0 0;font-weight:700;">{{site}} &nbsp;·&nbsp; 站长通知</td></tr>
    <tr><td style="padding:24px;color:#35425c;font-size:15px;line-height:25px;overflow-wrap:anywhere;">
      <p style="color:#65728a;margin:0 0 8px;">{{date}} &nbsp;·&nbsp; 当前版本 {{current_version}}</p>
      <h1 style="font-size:22px;line-height:30px;color:#192957;margin:0 0 18px;">新版本 {{version}} 已发布</h1>
      <div style="padding:16px;border-radius:12px;background-color:#eef2ff;"><strong>更新说明</strong>
        <p style="white-space:pre-line;margin:6px 0 0;">{{note}}</p></div>
      <p>请登录管理后台核对更新内容。更新前请先备份网站文件和数据库。</p>
      <a href="{{update_url}}" style="display:block;text-align:center;padding:12px;background-color:#3544b3;color:#ffffff;text-decoration:none;font-weight:700;border-radius:10px;">查看系统更新 →</a>
    </td></tr>
  </table>
</td></tr></table>
HTML;
        return ['site'=>$site,'classic'=>['label'=>'经典蓝','body'=>$classic]+$site];
    }
    if ($scope==='otp') {
        $subject='{{site}} · 邮箱验证码';
        $text="本次验证码：{{code}}\n\n请在 {{minutes}} 分钟内返回刚才的页面输入验证码。\n"
            ."此验证码仅用于在「{{site}}」购买卡密、领取卡密或查询订单时验证邮箱。\n\n请勿向他人透露验证码。如果不是你本人操作，请忽略此邮件。";
        $logo='<td width="52" valign="middle"><img src="{{logo}}" width="40" height="40" alt="" style="display:block;border:0;border-radius:11px;"></td>';
        $classic=xgpMailOtpPanel('{{site}}',$logo,'{{code}}','{{minutes}}');
        $content=<<<'HTML'
<h1 style="margin:0 0 8px;color:#162c38;font-size:22px;line-height:30px;">确认你的邮箱</h1>
<p style="margin:0 0 16px;">请返回刚才的页面，输入以下 6 位验证码。</p>
<div style="padding:18px 6px;text-align:center;background-color:#eef8f7;border-radius:16px;">
  <strong dir="ltr" style="display:block;color:#0c686a;font-family:Menlo,Consolas,monospace;font-size:33px;line-height:44px;letter-spacing:5px;white-space:nowrap;">{{code}}</strong>
  <p style="margin:4px 0 0;color:#425962;font-size:14px;">验证码 {{minutes}} 分钟内有效</p>
</div>
<p style="margin:18px 0 0;">仅用于购买卡密、领取卡密或查询订单时验证邮箱。<strong>请勿向他人透露验证码。</strong></p>
<p style="margin:6px 0 0;color:#65728a;font-size:13px;">如果不是你本人操作，请忽略此邮件。</p>
HTML;
        $site=xgpMailSiteFrame('邮箱验证',$content,'','',false);
    } elseif ($scope==='digest') {
        $subject='{{site}} · 订阅源同步异常简报';
        $foot='仅在同步出现异常时通知管理员，24 小时内最多发送一封。';
        $guide='请在后台核对同步记录、应用来源和下载地址，确认应用状态。';
        $text=$subject."\n同步时间：{{date}} {{time}}\n\n同步异常源：{{failed}} 个\n需关注应用：{{alerts}} 个\n自动下架：{{hidden}} 个\n\n"
            .$guide."\n查看订阅源：{{subscriptions_url}}\n\n".$foot;
        $logo='<td width="48" valign="middle"><img src="{{logo}}" height="36" width="36" alt="" style="display:block;border-radius:9px;"></td>';
        $classic=xgpMailDigestPanel('{{site}}',$logo,'{{date}} {{time}}',['{{failed}}','{{alerts}}','{{hidden}}'],
            '<tr><td style="color:#455674;font-size:14px;line-height:23px;">'.$guide.'</td></tr>',
            xgpMailDigestButton('{{subscriptions_url}}','查看订阅源'),$foot);
        $content=<<<HTML
<p style="margin:0 0 8px;color:#607080;font-size:13px;">同步时间 &nbsp; {{date}} {{time}}</p>
<h1 style="margin:0 0 16px;color:#162c38;font-size:22px;line-height:30px;">订阅源同步异常简报</h1>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="width:100%;table-layout:fixed;background-color:#eef8f7;border-radius:14px;">
  <tr>
    <td align="center" style="padding:16px 2px;font-size:12px;"><strong style="display:block;font-size:23px;line-height:31px;color:#984500;word-break:break-all;">{{failed}}</strong>同步异常源</td>
    <td align="center" style="padding:16px 2px;font-size:12px;"><strong style="display:block;font-size:23px;line-height:31px;color:#0c686a;word-break:break-all;">{{alerts}}</strong>需关注应用</td>
    <td align="center" style="padding:16px 2px;font-size:12px;"><strong style="display:block;font-size:23px;line-height:31px;color:#b23847;word-break:break-all;">{{hidden}}</strong>自动下架</td>
  </tr>
</table>
<p style="margin:16px 0 8px;">$guide</p>
<p style="margin:0 0 18px;color:#65728a;font-size:13px;">$foot</p>
HTML;
        $site=xgpMailSiteFrame('站长通知',$content,'查看订阅源','{{subscriptions_url}}',false);
    } else {
        throw new InvalidArgumentException('请选择有效的系统邮件类型。');
    }
    return [
        'classic'=>['label'=>'经典蓝','subject'=>$subject,'body'=>$classic,'text'=>$text],
        'site'=>['label'=>'站点同款','subject'=>$subject,'body'=>$site,'text'=>$text],
    ];
}

/** Reads must also work on sites which have never opened the editor. */
function xgpSystemMailRead($db,string $key): ?array
{
    if (!$db) return null;
    try {
        return xgpMailEditorRead($db,$key);
    } catch (PDOException $e) {
        if ($e->getCode()==='42S02' || (xgpMailSqlite($db) && str_contains($e->getMessage(),'no such table'))) return null;
        throw $e;
    }
}

function xgpSystemMailCurrent($db,string $scope): string
{
    $presets=xgpSystemMailPresets($scope);
    $id=xgpSystemMailRead($db,'system-'.$scope.'-current')['id']??array_key_first($presets);
    if (!is_string($id) || !isset($presets[$id])) throw new RuntimeException('当前系统邮件模板不可用。');
    return $id;
}

function xgpSystemMailKey(string $scope,string $preset): string
{
    // Read previous update customizations in place, without migrating or rewriting them.
    return $scope==='update' && $preset==='site' ? 'system-update' : 'system-'.$scope.'-'.$preset;
}

function xgpSystemMailLoad($db,string $scope,string $preset): array
{
    $presets=xgpSystemMailPresets($scope);
    if (!isset($presets[$preset])) throw new InvalidArgumentException('请选择有效的系统邮件模板。');
    return xgpSystemMailRead($db,xgpSystemMailKey($scope,$preset)) ?? xgpMailEditorDefaults($presets[$preset]);
}

function xgpSystemMailSave($db,string $scope,string $preset,array $copy): void
{
    if (!isset(xgpSystemMailPresets($scope)[$preset])) throw new InvalidArgumentException('请选择有效的系统邮件模板。');
    $copy=array_intersect_key($copy,['subject'=>1,'body'=>1,'format'=>1]);
    foreach (['subject','body','format'] as $field) {
        if (!is_string($copy[$field]??null)) throw new InvalidArgumentException('请填写邮件主题、正文并选择格式。');
    }
    xgpSystemMailPreview($db,$scope,$copy['subject'],$copy['body'],$copy['format']);
    $pdo=$db->getPdo();
    if ($pdo->inTransaction()) throw new LogicException('请在事务外保存系统邮件模板。');
    xgpMailEditorEnsure($db);
    $pdo->beginTransaction();
    try {
        xgpMailEditorWrite($db,xgpSystemMailKey($scope,$preset),$copy);
        xgpMailEditorWrite($db,'system-'.$scope.'-current',['id'=>$preset]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/** Only fixed, non-deliverable demonstration data; never issue a code or inspect a feed. */
function xgpSystemMailPreview($db,string $scope,string $subject,string $body,string $format): array
{
    if(isset(XGP_AFF_MAIL_SCOPES[$scope]))return xgpSystemMailRender($scope,compact('subject','body','format'),xgpMailBrand($db),'',xgpAffMailSample($scope));
    if ($scope==='update') return xgpUpdateMailPreview($db,$subject,$body,$format);
    return xgpSystemMailRender($scope,compact('subject','body','format'),xgpMailBrand($db),'246810',
        ['failed'=>2,'alerts'=>3,'hidden'=>1]);
}

function xgpSystemMailOtp($db,#[\SensitiveParameter] string $pin,?array $brand=null): array
{
    $brand??=xgpMailBrand($db);
    $id=xgpSystemMailCurrent($db,'otp');
    $copy=xgpSystemMailRead($db,xgpSystemMailKey('otp',$id));
    // Keep the built-in HTML+text verification even on installations without DOM.
    if ($copy===null) return xgpMailOtp($brand,$pin);
    return xgpSystemMailRender('otp',$copy,$brand,$pin,[]);
}

function xgpSystemMailDigest($db,array $stats): array
{
    $brand=xgpMailBrand($db);
    $id=xgpSystemMailCurrent($db,'digest');
    $copy=xgpSystemMailRead($db,xgpSystemMailKey('digest',$id));
    if ($copy===null) return xgpDefaultMailDigest($brand,$stats);
    return xgpSystemMailRender('digest',$copy,$brand,'',$stats);
}

function xgpSystemMailRender(string $scope,array $copy,array $brand,#[\SensitiveParameter] string $pin,array $stats): array
{
    if($scope==='aff_verify')return xgpSystemMailRender('otp',$copy,$brand,$pin,[]);
    if (!isset(XGP_AFF_MAIL_SCOPES[$scope])&&!in_array($scope,['otp','digest'],true)) throw new InvalidArgumentException('请选择有效的系统邮件类型。');
    $otp=$scope==='otp';
    if ($otp && !preg_match('/\A[0-9]{6}\z/',$pin)) throw new InvalidArgumentException('验证码必须为六位数字。');
    $counts=[];
    foreach (['failed','alerts','hidden'] as $key) $counts[$key]=max(0,(int)($stats[$key]??0));
    $partner=isset(XGP_AFF_MAIL_SCOPES[$scope]);
    $preset=xgpSystemMailPresets($scope)['classic'];
    // Restoring an unedited classic preset also restores its dynamic advice.
    $body=trim(str_replace(["\r\n","\r"],"\n",$copy['body']));
    $setupLabel=empty($stats['legacy'])?(XGP_AFF_ACTION_BUTTONS[$scope]??''):'';
    if($setupLabel!==''){
        // Adapt old built-in wording at render time; never overwrite saved editor copies.
        $body=strtr($body,[
            '请使用站长单独提供的初始密码登录，并尽快修改密码。'=>'首次使用请点击设置密码，切勿转发本邮件。',
            '首次登录后，请在推广员中心修改初始密码。'=>'首次使用请点击设置密码，切勿转发本邮件。',
            '原密码和旧登录状态已失效。如果不是你本人操作，请立即联系站长。'=>'如非本人申请，请忽略本邮件并联系管理员。',
            '进入推广员中心 &nbsp;→'=>$setupLabel.' &nbsp;→','进入推广员中心 →'=>$setupLabel.' →',
            '推广员中心：{{url}}'=>$setupLabel.'：{{url}}',
        ]);
    }
    if (!$partner && $copy['format']==='html' && $copy['subject']===$preset['subject'] && $body===$preset['body']) {
        return $otp ? xgpMailOtp($brand,$pin) : xgpDefaultMailDigest($brand,$counts);
    }
    $name=trim((string)preg_replace('/[\p{Cc}\x{2028}\x{2029}]+/u',' ',(string)($brand['site']??'')));
    $site=preg_match('/\A.{1,60}/us',$name,$m)?trim($m[0]):'软件源';
    $logo=(string)($brand['logo']??'');
    if (!str_starts_with($logo,'https://') || xgpBrandIconUrl($logo)!==$logo) $logo='';
    $now=time();
    $values=['site'=>$site,'logo'=>$logo,'date'=>date('Y-m-d',$now),'time'=>date('H:i',$now),'year'=>date('Y',$now)];
    // Real digits are inserted only into a validated body, never into URLs or attributes.
    if($partner)$values=xgpAffMailVars($stats,$brand)+$values;
    elseif ($otp) $values+=['minutes'=>'5','code'=>'{{code}}'];
    else $values+=$counts+['subscriptions_url'=>xgpMailDigestDestination((string)($brand['url']??''),$counts['alerts'] || $counts['hidden'])];
    $vars=[];
    foreach (xgpSystemMailFields($scope) as $key=>$_) $vars['{{'.$key.'}}']=(string)$values[$key];
    $subject=trim($copy['subject']);
    if ($subject==='' || strlen($subject)>480 || $body==='' || strlen($body)>30000
        || preg_match('/[\x00-\x08\x0B-\x1F\x7F]/u',$body)!==0 || !in_array($copy['format'],['html','text'],true)) {
        throw new InvalidArgumentException('请填写有效的邮件主题和正文，并选择纯文本或 HTML 格式。');
    }
    $unknown=str_replace(array_keys($vars),'',$subject."\n".$body);
    if (str_contains($unknown,'{{') || str_contains($unknown,'}}')) throw new InvalidArgumentException('请使用当前模板支持的动态字段。');
    if ($otp && (str_contains($subject,'{{code}}') || substr_count($body,'{{code}}')!==1)) {
        throw new InvalidArgumentException('请在可见正文中保留一次 {{code}}，不要放入主题。');
    }
    if($partner&&(!str_contains($body,'{{event}}')||!str_contains($body,'{{detail}}')))throw new InvalidArgumentException('推广通知正文请保留 {{event}} 和 {{detail}}。');
    if (!$otp&&!$partner) foreach (['{{failed}}','{{alerts}}','{{hidden}}'] as $field) {
        if (!str_contains($body,$field)) throw new InvalidArgumentException('简报正文请保留 {{failed}}、{{alerts}} 和 {{hidden}} 三项统计。');
    }
    $subject=strtr($subject,$vars);
    if (trim($subject)==='' || strlen($subject)>2048 || preg_match('/[\p{Cc}\x{2028}\x{2029}]/u',$subject)!==0)
        throw new InvalidArgumentException('主题过长或含换行，请调整后重试。');
    $html=null;
    if ($copy['format']==='html') {
        ['body'=>$body,'html'=>$html]=xgpMailHtml($body,$vars,true);
        if($setupLabel!==''){
            // The HTML sanitizer may have added its standard fallback link.
            $html=str_replace('进入推广员中心 '."\u{a0}".'→',$setupLabel.' '."\u{a0}".'→',$html);
            $body=str_replace('进入推广员中心 →',$setupLabel.' →',$body);
        }
    } else {
        if($partner){
            if(!str_contains($body,'{{url}}'))$body.="\n\n".($setupLabel?: (isset(XGP_AFF_ADMIN_MAIL[$scope])?'推广管理':'推广员中心'))."：{{url}}";
        } elseif (!$otp) {
            if ($values['subscriptions_url']==='') $body.="\n\n请登录后台，进入「订阅源管理」查看详情。";
            elseif (!str_contains($body,'{{subscriptions_url}}')) $body.="\n\n查看订阅源：{{subscriptions_url}}";
        }
        $body=strtr($body,$vars);
    }
    if($partner&&(!str_contains($body,$values['event'])||!str_contains($body,$values['detail'])))throw new InvalidArgumentException('请在可见正文中保留事件标题和变动说明。');
    if ($otp) {
        if (substr_count($body,'{{code}}')!==1 || ($html!==null && substr_count($html,'{{code}}')!==1)
            || preg_match('~(?:[a-z][\w.+-]*://|www\.|mailto:|[\w.-]+\.[a-z]{2,}[/#?]|[?&]\w+=|/)\S*\{\{code\}\}|<[^>]*\{\{code\}\}~iu',$body)) {
            throw new InvalidArgumentException('验证码只能放在正文文字中，不能用于链接或属性。');
        }
        if (preg_match('/(?<![\d.])(?!5\s*分钟)\d+(?:\.\d+)?\s*分钟/u',$body)) {
            throw new InvalidArgumentException('验证码有效期固定为 5 分钟，请使用 {{minutes}}。');
        }
        $reminder=[];
        if (!preg_match('/(?<!\d)5\s*分钟/u',$body)) $reminder[]='验证码 5 分钟内有效。';
        if (!str_contains($body,'请勿向他人透露验证码')) $reminder[]='请勿向他人透露验证码。';
        if ($reminder) {
            $body.="\n\n".implode('',$reminder);
            if ($html!==null) $html=str_replace('</body>','<p style="text-align:center;color:#53647a;font-size:13px;">'.implode('',$reminder).'</p></body>',$html);
        }
        $body=str_replace('{{code}}',$pin,$body);
        if ($html!==null) {
            $html=preg_replace('/<body[^>]*>/','$0<div style="display:none;max-height:0;overflow:hidden;opacity:0;mso-hide:all;">请返回刚才的页面完成邮箱验证，验证码 5 分钟内有效。</div>',$html,1);
            $html=str_replace('{{code}}',$pin,$html);
        }
    }
    if (max(strlen($body),strlen($html??''))>245760) throw new InvalidArgumentException('替换变量后邮件过长。');
    return compact('subject','body','html');
}
