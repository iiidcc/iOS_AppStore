<?php
declare(strict_types=1);
require_once __DIR__.'/xgp-affiliate.php';
function xgpAffSaveSettings($db,array $input,string $actor):void {
    $cfg=[];
    foreach(['enabled','codes','login','withdraw'] as $key)$cfg[$key]=empty($input[$key])?0:1;
    if(array_key_exists('payout_channels',$input))foreach(['payout_alipay','payout_wechat'] as $key)$cfg[$key]=empty($input[$key])?0:1;
    if(!empty($cfg['payout_wechat'])&&(!extension_loaded('gd')||!extension_loaded('fileinfo')))throw new XgpAffiliateInput('开启微信提现需要 PHP GD 与 Fileinfo 图像扩展。');
    foreach(['days'=>3650,'minimum'=>99999999] as $key=>$max) {
        $raw=$input[$key]??'';
        if(!is_scalar($raw)||!preg_match('/\A[0-9]{1,8}\z/',(string)$raw)||(int)$raw>$max)throw new XgpAffiliateInput('结算天数或最低提现金额无效。');
        $cfg[$key]=(int)$raw;
    }
    xgpAffTx($db,function()use($db,$cfg,$actor){$before=xgpAffSettings($db,true);$cfg+=array_intersect_key($before,array_flip(['payout_alipay','payout_wechat']));xgpAffSql($db,'UPDATE '.xgpAffTable($db,'settings').' SET body=? WHERE id=1',[json_encode($cfg,JSON_THROW_ON_ERROR)]);xgpAffAudit($db,$actor,'settings','1',['before'=>$before,'after'=>$cfg]);});
}
function xgpAffPassword(string $password):string {
    if(strlen($password)>72)throw new XgpAffiliateInput('密码最长 72 字节。');
    if(!preg_match('/\A[^\p{C}\p{Zl}\p{Zp}]{8,}\z/u',$password)||!preg_match('/[A-Z]/',$password)||!preg_match('/[a-z]/',$password)||!preg_match('/[\p{P}\p{S}]/u',$password))
        throw new XgpAffiliateInput('密码至少 8 个字符，包含大写字母、小写字母和特殊符号，数字可选。');
    return password_hash($password,PASSWORD_DEFAULT);
}
function xgpAffLoginName(string $value):string {
    $login=strtolower(trim($value));
    if(!preg_match('/\A[\p{Han}a-z0-9_.-]{2,64}\z/u',$login))throw new XgpAffiliateInput('登录账号须为 2–64 个字符，可用中文、英文、数字、点、下划线和短横线。');
    return $login;
}
function xgpAffChangePassword($db,string $current,string $next,string $confirm):void {
    $identity=xgpAffIdentity($db);
    if(!$identity)throw new XgpAffiliateInput('请重新登录。');
    $id=$identity['id'];
    $revision=$_SESSION['xgp_aff_auth']['revision'];
    if(!hash_equals($next,$confirm))throw new XgpAffiliateInput('两次输入的新密码不一致。');
    xgpAffLimit($db,'password:'.$id,8,900);
    $t=xgpAffTable($db,'agents');
    $before=xgpAffSql($db,"SELECT pass_hash FROM $t WHERE id=? AND revision=?",[$id,$revision])->fetchColumn();
    if(!$before||strlen($current)>72||str_contains($current,"\0")||!password_verify($current,$before))throw new XgpAffiliateInput('当前密码不正确。');
    if(hash_equals($current,$next))throw new XgpAffiliateInput('新密码不能与当前密码相同。');
    // No expensive password hashing while holding the shared settlement lock.
    $hash=xgpAffPassword($next);
    xgpAffTx($db,static function()use($db,$id,$revision,$hash,$t){
        $cfg=xgpAffSettings($db,true);
        $agent=xgpAffAgentLock($db,$id);
        if(!$cfg['login']||$agent['state']!=='active'||(int)$agent['revision']!==$revision)throw new XgpAffiliateInput('账号状态已更改，请重新登录。');
        if(xgpAffSql($db,"UPDATE $t SET pass_hash=?,revision=revision+1 WHERE id=? AND revision=?",[$hash,$id,$revision])->rowCount()!==1)throw new XgpAffiliateInput('账号状态已更改，请重新登录。');
        xgpAffRevokeSetup($db,$id);
        xgpAffAudit($db,'affiliate:'.$id,'password_changed',$id,['agent'=>$id]);
    });
    unset($_SESSION['xgp_aff_auth'],$_SESSION['xgp_aff_csrf']);
    if(session_status()===PHP_SESSION_ACTIVE)session_regenerate_id(true);
}
function xgpAffCreateAgent($db,string $code,string $login,string $label,string $email,?string $password,bool $self,string $actor):string {
    $code=xgpAffCode($code);$login=xgpAffLoginName($login);$label=trim($label);$email=xgpSmtpNormalizeEmail($email);
    if($label===''||strlen($label)>80)throw new XgpAffiliateInput('账号或名称无效。');
    // The admin form always invites by email. Only existing offline provisioners can supply a password.
    if($password!==null&&PHP_SAPI!=='cli')throw new XgpAffiliateInput('请通过邮件让推广员自行设置密码。');
    if($password===null)xgpAffPrepareSetup($db,$actor);
    $hash=$password===null?'':xgpAffPassword($password);
    if(preg_match('/\p{Han}/u',$login))xgpAffPrepareHanLogin($db);
    $job=null;
    $id=xgpAffTx($db,function()use($db,$code,$login,$label,$email,$hash,$self,$actor,&$job){
        xgpAffSettings($db,true);$t=xgpAffTable($db,'agents');
        $conflicts=xgpAffSql($db,"SELECT code,login,state FROM $t WHERE code=? OR login=?",[$code,$login])->fetchAll(PDO::FETCH_ASSOC);
        if($conflicts){
            $fields=[];
            foreach($conflicts as $conflict){
                $what=$conflict['code']===$code?($conflict['login']===$login?'推广码和登录账号':'推广码'):'登录账号';
                $fields[]=$what.($conflict['state']==='deleted'?'已归档。请在「已归档」中核对，无关联记录时可彻底删除后复用。':'已被占用。');
            }
            throw new XgpAffiliateInput(implode('',$fields));
        }
        $id=bin2hex(random_bytes(16));
        xgpAffSql($db,"INSERT INTO $t (id,code,label,login,pass_hash,state,revision,email_hash,self_allowed,created_at) VALUES (?,?,?,?,?,'active',1,?,?,?)",[$id,$code,$label,$login,$hash,xgpMailHash($email),(int)$self,time()]);
        xgpAffStoreContact($db,$id,$email);
        $detail=['agent'=>$id,'code'=>$code,'login'=>$login,'self_allowed'=>$self];
        if($hash==='')$job=xgpAffQueueSetup($db,xgpAffAgentLock($db,$id),$actor,'agent_create',$detail);
        else xgpAffAudit($db,$actor,'agent_create',$id,$detail);
        return $id;
    });
    if($job!==null&&PHP_SAPI!=='cli')xgpMailSchedule($db,$job);
    return $id;
}
// One pending request per agent. Existing agents need no migration. DDL never
// runs inside payment, mail delivery or password redemption transactions.
function xgpAffPrepareSetup($db,string $actor):void {
    xgpAffRequireAccountAdmin($actor);
    if($db->getPdo()->inTransaction())throw new LogicException('请在独立事务中操作。');
    if(!xgpMailCheckoutReady($db))throw new XgpAffiliateInput('请先在邮件中心配置并开启发件服务。');
    if(!str_starts_with(xgpMailBrand($db)['url'],'https://'))throw new XgpAffiliateInput('请先配置本站 HTTPS 地址。');
    $end=xgpMailSqlite($db)?'':' ENGINE=InnoDB DEFAULT CHARSET=ascii COLLATE=ascii_bin';
    $table=xgpAffTable($db,'setups');
    $db->getPdo()->exec("CREATE TABLE IF NOT EXISTS $table (
        id CHAR(32) PRIMARY KEY, request_id CHAR(32) NOT NULL UNIQUE, binding CHAR(64) NOT NULL,
        digest CHAR(64) NOT NULL, expires_at BIGINT NOT NULL
    )$end");
}
function xgpAffRevokeSetup($db,string $id):void {
    try{
        xgpAffSql($db,'DELETE FROM '.xgpAffTable($db,'setups').' WHERE id=?',[$id]);
    }catch(PDOException $e){
        // Sites that have not issued an invitation have no setup table yet.
        if($e->getCode()!=='42S02'&&!(xgpMailSqlite($db)&&str_contains($e->getMessage(),'no such table')))throw $e;
    }
}
function xgpAffQueueSetup($db,array $agent,string $actor,string $action,array $detail):string {
    if(!$db->getPdo()->inTransaction())throw new LogicException('账号操作需要事务。');
    $id=$agent['id'];
    if($agent['state']!=='active')throw new XgpAffiliateInput('请先启用推广员账号。');
    $scope=XGP_AFF_MAIL_EVENTS[$action];
    if(!xgpAffMailPolicy($db,false)[$scope])throw new XgpAffiliateInput('请先在推广设置中开启「'.XGP_AFF_SECURITY_MAIL[$scope].'」邮件。');
    $sealed=(string)xgpAffSql($db,'SELECT address FROM '.xgpAffTable($db,'contacts').' WHERE id=?'.xgpAffLock($db),[$id])->fetchColumn();
    if($sealed===''||!hash_equals($agent['email_hash'],xgpMailHash(xgpSmtpNormalizeEmail(xgpMailOpen('aff-contact:'.$id,$sealed)))))
        throw new XgpAffiliateInput('请先核对推广员邮箱。');
    $tpl=xgpSystemMailLoad($db,$scope,xgpSystemMailCurrent($db,$scope));
    xgpSystemMailPreview($db,$scope,$tpl['subject'],$tpl['body'],$tpl['format']);
    // The mail job, audit and invitation either all commit or all roll back.
    $now=time();
    $request=xgpAffAudit($db,$actor,$action,$id,['agent'=>$id,'setup'=>1]+$detail,false);
    xgpAffRevokeSetup($db,$id);
    xgpAffSql($db,'INSERT INTO '.xgpAffTable($db,'setups').' (id,request_id,binding,digest,expires_at) VALUES (?,?,?,?,?)',
        [$id,$request,xgpAffContactVersion($agent,$sealed),'',$now+XGP_AFF_SETUP_SECONDS]);
    $job=hash('sha256','affiliate:'.$request);
    xgpAffSql($db,'INSERT INTO '.xgpMailTable($db,'jobs')." (job,kind,ref,buyer,status,created_at,touched) VALUES (?,'partner',?,?,'queued',?,?)",
        [$job,$request,$agent['email_hash'],$now,$now]);
    return $job;
}
function xgpAffRequestPassword($db,string $id,string $version,string $reason,string $actor):bool {
    $reason=xgpAffReason($reason);
    xgpAffPrepareSetup($db,$actor);
    [$job,$first]=xgpAffTx($db,static function()use($db,$id,$version,$reason,$actor){
        xgpAffSettings($db,true);
        $a=xgpAffAgentLock($db,$id);
        $sealed=(string)xgpAffSql($db,'SELECT address FROM '.xgpAffTable($db,'contacts').' WHERE id=?'.xgpAffLock($db),[$id])->fetchColumn();
        if(!hash_equals(xgpAffContactVersion($a,$sealed),$version))throw new XgpAffiliateInput('账号或邮箱已变更，请刷新后核对。');
        $first=$a['pass_hash']==='';
        $job=xgpAffQueueSetup($db,$a,$actor,$first?'agent_reinvite':'agent_reset',['reason'=>$reason]);
        return [$job,$first];
    });
    if(PHP_SAPI!=='cli')xgpMailSchedule($db,$job);
    return $first;
}

// Mint only at delivery, never when editing, previewing or listing jobs. A retry
// rotates the secret but cannot extend the request window or revive an old job.
function xgpAffSetupTicket($db,array $event):?string {
    $id=$event['data']['agent'];$request=$event['request_id'];
    $secret=bin2hex(random_bytes(32));
    $t=xgpAffTable($db,'setups');
    $changed=xgpAffSql($db,"UPDATE $t SET digest=? WHERE id=? AND request_id=? AND binding=? AND expires_at>?",
        [hash('sha256',$secret),$id,$request,$event['binding'],time()])->rowCount();
    return $changed===1?$request.'.'.$secret:null;
}
function xgpAffSetupLookup($db,#[\SensitiveParameter] string $ticket):array {
    $invalid='链接已失效或已使用，请联系管理员重新发送。';
    if(!preg_match('/\A([a-f0-9]{32})\.([a-f0-9]{64})\z/',$ticket,$parts))throw new XgpAffiliateInput($invalid);
    $s=xgpAffTable($db,'setups');$a=xgpAffTable($db,'agents');$c=xgpAffTable($db,'contacts');
    $row=xgpAffSql($db,"SELECT s.id,s.digest,s.binding,s.expires_at,a.login,a.state,a.revision,a.email_hash,c.address,
        (a.pass_hash='') AS pending FROM $s s JOIN $a a ON a.id=s.id JOIN $c c ON c.id=s.id WHERE s.request_id=?",[$parts[1]])->fetch(PDO::FETCH_ASSOC);
    if(!$row||$row['state']!=='active'||(int)$row['expires_at']<=time()||
        !hash_equals($row['digest'],hash('sha256',$parts[2]))||
        !hash_equals($row['binding'],xgpAffContactVersion($row,$row['address'])))throw new XgpAffiliateInput($invalid);
    return ['id'=>$row['id'],'login'=>$row['login'],'pending'=>(bool)$row['pending'],'request'=>$parts[1],'digest'=>$row['digest']];
}
function xgpAffFinishSetup($db,#[\SensitiveParameter] string $ticket,#[\SensitiveParameter] string $next,#[\SensitiveParameter] string $confirm):void {
    $info=xgpAffSetupLookup($db,$ticket);
    if(!hash_equals($next,$confirm))throw new XgpAffiliateInput('两次输入的新密码不一致。');
    $hash=xgpAffPassword($next);
    $id=$info['id'];
    $before=xgpAffSql($db,'SELECT pass_hash FROM '.xgpAffTable($db,'agents').' WHERE id=?',[$id])->fetchColumn();
    if($before!==''&&password_verify($next,(string)$before))throw new XgpAffiliateInput('新密码不能与当前密码相同。');
    xgpAffTx($db,static function()use($db,$info,$hash,$id){
        xgpAffSettings($db,true);
        $a=xgpAffAgentLock($db,$id);
        $sealed=(string)xgpAffSql($db,'SELECT address FROM '.xgpAffTable($db,'contacts').' WHERE id=?'.xgpAffLock($db),[$id])->fetchColumn();
        // Serialize on the same agent row as self-change, reissue and address changes.
        $take='DELETE FROM '.xgpAffTable($db,'setups').' WHERE id=? AND request_id=? AND digest=? AND binding=? AND expires_at>?';
        if($a['state']!=='active'||$sealed===''||xgpAffSql($db,$take,[$id,$info['request'],$info['digest'],xgpAffContactVersion($a,$sealed),time()])->rowCount()!==1)
            throw new XgpAffiliateInput('链接已失效或已使用，请联系管理员重新发送。');
        if(xgpAffSql($db,'UPDATE '.xgpAffTable($db,'agents').' SET pass_hash=?,revision=revision+1 WHERE id=? AND revision=?',[$hash,$id,$a['revision']])->rowCount()!==1)
            throw new XgpAffiliateInput('账号状态已变化，请重试。');
        xgpAffAudit($db,'affiliate:'.$id,$info['pending']?'password_initialized':'password_reset_done',$id);
    });
}

const XGP_AFF_INVITE_LIFETIMES=[1800=>'30 分钟',3600=>'1 小时',86400=>'24 小时',259200=>'3 天',604800=>'7 天'];
function xgpAffInviteReady($db,string $scope):void {
    if(!xgpMailCheckoutReady($db))throw new XgpAffiliateInput('请先在邮件中心配置并开启发件服务。');
    if(!xgpAffMailPolicy($db,false)[$scope])throw new XgpAffiliateInput('请在推广设置中开启「'.XGP_AFF_EDITOR_MAIL[$scope].'」邮件。');
    if(!str_starts_with(xgpMailBrand($db)['url'],'https://'))throw new XgpAffiliateInput('请先配置本站 HTTPS 地址。');
}
function xgpAffInvitations($db,int $page):array {
    $t=xgpAffTable($db,'invites');
    try{
        $count=(int)xgpAffSql($db,"SELECT COUNT(*) FROM $t")->fetchColumn();
    }catch(PDOException $e){
        if($e->getCode()==='42S02'||(xgpMailSqlite($db)&&str_contains($e->getMessage(),'no such table')))return [[],1,1];
        throw $e;
    }
    $pages=max(1,(int)ceil($count/10));$page=max(1,min($pages,$page));
    $rows=xgpAffSql($db,"SELECT id,address,expires_at,created_at,used_at,revoked_at FROM $t ORDER BY created_at DESC,id DESC LIMIT 10 OFFSET ".(($page-1)*10))->fetchAll(PDO::FETCH_ASSOC);
    foreach($rows as &$row){
        $row['status']=$row['used_at']?'已注册':($row['revoked_at']?'已撤销':($row['expires_at']<=time()?'已过期':'待注册'));
        $row['to']=$row['address']===''?'可复制链接':xgpMailOpen('aff-invite:'.$row['id'],$row['address']);
        unset($row['address']);
    }
    return [$rows,$page,$pages];
}
function xgpAffRevokeInvitation($db,string $id,string $actor):void {
    xgpAffRequireAccountAdmin($actor);
    xgpAffTx($db,static function()use($db,$id,$actor){
        $now=time();
        if(xgpAffSql($db,"UPDATE ".xgpAffTable($db,'invites')." SET revoked_at=?,digest='' WHERE id=? AND used_at=0 AND revoked_at=0 AND expires_at>?",[$now,$id,$now])->rowCount()!==1)
            throw new XgpAffiliateInput('该邀请已结束。');
        xgpAffAudit($db,$actor,'invite_revoked',$id);
    });
}
function xgpAffIssueInvitation($db,string $mode,string $address,string $duration,bool $self,string $actor):?string {
    xgpAffRequireAccountAdmin($actor);
    if(!in_array($mode,['email','link'],true)||!isset(XGP_AFF_INVITE_LIFETIMES[$duration]))throw new XgpAffiliateInput('请选择邀请方式和有效期。');
    $target=$mode==='email';
    $to=$target?xgpSmtpNormalizeEmail($address):'';
    xgpAffInviteReady($db,$target?'aff_invite':'aff_verify');
    if($db->getPdo()->inTransaction())throw new LogicException('需要独立事务。');
    $t=xgpAffTable($db,'invites');
    $end=xgpMailSqlite($db)?'':' ENGINE=InnoDB DEFAULT CHARSET=ascii COLLATE=ascii_bin';
    $db->getPdo()->exec("CREATE TABLE IF NOT EXISTS $t (
        id CHAR(32) PRIMARY KEY, digest CHAR(64) NOT NULL, address TEXT NOT NULL, self_allowed INT NOT NULL,
        created_at BIGINT NOT NULL, expires_at BIGINT NOT NULL, used_at BIGINT NOT NULL DEFAULT 0, revoked_at BIGINT NOT NULL DEFAULT 0
    )$end");
    $id=bin2hex(random_bytes(16));$secret=bin2hex(random_bytes(32));
    $proof=hash('sha256',$secret);$now=time();$expires=$now+(int)$duration;
    $sealed=$target?xgpMailSeal('aff-invite:'.$id,$to):'';
    $brand=xgpMailBrand($db);
    $landing=$brand['url'].'partners.php?register=1';
    $ticket=$id.'.'.$secret;
    if($target){
        $copy=xgpSystemMailLoad($db,'aff_invite',xgpSystemMailCurrent($db,'aff_invite'));
        $event=['scope'=>'aff_invite','login'=>'推广员朋友','time'=>$now,'action'=>'registration_invite','ref'=>$id,'data'=>['expires'=>$expires]];
        $mail=xgpAffPersonalLink(xgpSystemMailRender('aff_invite',$copy,$brand,'',$event),$landing,$ticket,XGP_AFF_ACTION_BUTTONS['aff_invite']);
    }
    xgpAffTx($db,static function()use($db,$id,$proof,$t,$now,$expires,$sealed,$self,$actor,$mode){
        xgpAffSql($db,"INSERT INTO $t (id,digest,address,self_allowed,created_at,expires_at) VALUES (?,?,?,?,?,?)",[$id,$proof,$sealed,(int)$self,$now,$expires]);
        xgpAffAudit($db,$actor,'invite_issued',$id,['mode'=>$mode,'expires'=>$expires,'self_allowed'=>$self]);
    });
    if(!$target)return $landing.'#'.$ticket;
    try{xgpSmtpSend(xgpMailSettings($db),$to,$mail['subject'],$mail['body'],$mail['html']);}
    catch(Throwable $e){
        xgpAffRevokeInvitation($db,$id,$actor);
        throw new XgpAffiliateInput('邀请邮件未确认投递，链接已撤销。请核对邮件设置后重新邀请。');
    }
    return null;
}
function xgpAffInviteLookup($db,#[\SensitiveParameter] string $ticket,bool $lock=false):array {
    $invalid='邀请已过期、撤销或完成注册，请联系管理员。';
    if(!preg_match('/\A([a-f0-9]{32})\.([a-f0-9]{64})\z/',$ticket,$m))throw new XgpAffiliateInput($invalid);
    $row=xgpAffSql($db,'SELECT * FROM '.xgpAffTable($db,'invites').' WHERE id=?'.($lock?xgpAffLock($db):''),[$m[1]])->fetch(PDO::FETCH_ASSOC);
    if(!$row||$row['used_at']||$row['revoked_at']||$row['expires_at']<=time()||!hash_equals($row['digest'],hash('sha256',$m[2])))throw new XgpAffiliateInput($invalid);
    $row['email']=$row['address']===''?'':xgpMailOpen('aff-invite:'.$row['id'],$row['address']);
    return $row;
}
function xgpAffSendInviteCode($db,#[\SensitiveParameter] string $ticket,string $address):void {
    $r=xgpAffInviteLookup($db,$ticket);
    if($r['address']!=='')throw new XgpAffiliateInput('指定邮箱邀请无需再次验证。');
    xgpAffInviteReady($db,'aff_verify');
    $to=xgpSmtpNormalizeEmail($address);
    xgpMailRate($db,'aff-reg-id:'.$r['id'],600,5);
    xgpMailRate($db,'aff-reg-to:'.$to,60,1);
    xgpMailRate($db,'aff-reg-ip:'.($_SERVER['REMOTE_ADDR']??''),600,10);
    xgpMailRate($db,'aff-reg-all',600,90);
    $pin=sprintf('%06d',random_int(0,999999));
    unset($_SESSION['xgp_aff_signup']);
    try{
        $copy=xgpSystemMailLoad($db,'aff_verify',xgpSystemMailCurrent($db,'aff_verify'));
        $mail=xgpSystemMailRender('aff_verify',$copy,xgpMailBrand($db),$pin,[]);
        xgpSmtpSend(xgpMailSettings($db),$to,$mail['subject'],$mail['body'],$mail['html']);
    }catch(Throwable $e){throw new XgpAffiliateInput('验证码发送失败，请稍后重试或联系管理员。');}
    // No buyer verification, mailing-list subscription or order access.
    $_SESSION['xgp_aff_signup']=['invite'=>$r['id'],'digest'=>xgpMailHash('signup:'.$r['id'].'|'.$to.'|'.$pin),
        'expires'=>min(time()+300,(int)$r['expires_at']),'tries'=>5];
}
function xgpAffRegister($db,#[\SensitiveParameter] string $ticket,string $name,string $login,string $code,string $address,
    #[\SensitiveParameter] string $pin,#[\SensitiveParameter] string $next,#[\SensitiveParameter] string $confirm):string {
    $r=xgpAffInviteLookup($db,$ticket);
    $name=trim($name);$login=xgpAffLoginName($login);$code=xgpAffCode($code);
    if($name===''||strlen($name)>80||preg_match('/\p{C}/u',$name))throw new XgpAffiliateInput('请填写名称，最多 80 字节。');
    if(!hash_equals($next,$confirm))throw new XgpAffiliateInput('两次输入的密码不一致。');
    $to=$r['email'];
    if($to===''){
        $to=xgpSmtpNormalizeEmail($address);
        $check=$_SESSION['xgp_aff_signup']??[];
        if(($check['invite']??'')!==$r['id']||$check['expires']<=time()||$check['tries']<1)
            throw new XgpAffiliateInput('请先获取注册验证码，验证码 5 分钟内有效。');
        if(!preg_match('/\A\d{6}\z/',$pin)||!hash_equals($check['digest'],xgpMailHash('signup:'.$r['id'].'|'.$to.'|'.$pin))){
            --$_SESSION['xgp_aff_signup']['tries'];
            throw new XgpAffiliateInput('邮箱或验证码不正确。');
        }
    }elseif($address!==''&&$address!==$to)throw new XgpAffiliateInput('此邀请已绑定邮箱，不可更换。');
    $hash=xgpAffPassword($next);
    if(preg_match('/\p{Han}/u',$login))xgpAffPrepareHanLogin($db);
    $id=xgpAffTx($db,static function()use($db,$ticket,$name,$login,$code,$hash,$to){
        xgpAffSettings($db,true);
        $current=xgpAffInviteLookup($db,$ticket,true);
        $agents=xgpAffTable($db,'agents');
        if(xgpAffSql($db,"SELECT 1 FROM $agents WHERE login=? OR code=?",[$login,$code])->fetchColumn())
            throw new XgpAffiliateInput('登录账号或推广码已被使用，请更换后重试。');
        $id=bin2hex(random_bytes(16));$now=time();
        xgpAffSql($db,"INSERT INTO $agents (id,code,label,login,pass_hash,state,revision,email_hash,self_allowed,created_at)
            VALUES (?,?,?,?,?,'active',1,?,?,?)",[$id,$code,$name,$login,$hash,xgpMailHash($to),(int)$current['self_allowed'],$now]);
        xgpAffStoreContact($db,$id,$to);
        if(xgpAffSql($db,"UPDATE ".xgpAffTable($db,'invites')." SET used_at=?,digest='' WHERE id=? AND used_at=0 AND revoked_at=0 AND expires_at>?",[$now,$current['id'],time()])->rowCount()!==1)
            throw new XgpAffiliateInput('邀请已失效，请联系管理员。');
        xgpAffAudit($db,'affiliate:'.$id,'invite_registered',$id,['invitation'=>$current['id']]);
        return $id;
    });
    unset($_SESSION['xgp_aff_signup']);
    return $id;
}

// Admin-only migration of legacy contacts. Never change identity, eligibility or preferences.
function xgpAffConfirmOriginalEmail($db,string $id,#[\SensitiveParameter] string $email,string $actor):void {
    if(!preg_match('/\Aadmin:[0-9]+\z/',$actor))throw new XgpAffiliateInput('仅管理员可确认原邮箱。');
    if(!preg_match('/\A[a-f0-9]{32}\z/',$id))throw new XgpAffiliateInput('请选择有效的推广员。');
    $email=xgpSmtpNormalizeEmail($email);
    xgpAffTx($db,static function()use($db,$id,$email,$actor){
        // Same lock order as personal preferences. A preferences-only row has an empty address.
        xgpAffSettings($db,true);
        $agent=xgpAffAgentLock($db,$id);
        if($agent['state']==='deleted')throw new XgpAffiliateInput('已归档的账号不能确认邮箱。');
        $contacts=xgpAffTable($db,'contacts');
        $existing=xgpAffSql($db,"SELECT address FROM $contacts WHERE id=?".xgpAffLock($db),[$id])->fetchColumn();
        if($existing!==false&&$existing!=='')throw new XgpAffiliateInput('通知邮箱已登记，请使用「修改邮箱」。');
        if(!hash_equals($agent['email_hash'],xgpMailHash($email)))throw new XgpAffiliateInput('与创建账号时填写的邮箱不一致，请核对原邮箱。');
        if($existing===false){
            xgpAffStoreContact($db,$id,$email);
        }else{
            $sealed=xgpMailSeal('aff-contact:'.$id,$email);
            if(xgpAffSql($db,"UPDATE $contacts SET address=? WHERE id=? AND address='' ",[$sealed,$id])->rowCount()!==1)
                throw new XgpAffiliateInput('邮箱状态已变化，请刷新后核对。');
        }
        xgpAffAudit($db,$actor,'agent_email_confirm',$id,['agent'=>$id]);
    });
}
function xgpAffRequireAccountAdmin(string $actor):void {
    if(!preg_match('/\Aadmin:[1-9][0-9]*\z/',$actor))throw new XgpAffiliateInput('仅管理员可管理推广员账号。');
}
// This opaque form version changes even when a contact changes from A to B and back.
function xgpAffContactVersion(array $agent,string $sealed):string {
    return hash('sha256',implode(':',[$agent['id'],$agent['revision'],$agent['email_hash'],$sealed]));
}
// All orders count, including cancelled or unpaid ones: a late payment can still settle.
function xgpAffPurgeBlocks($db,array $ids):array {
    if(!$ids)return [];
    $in=implode(',',array_fill(0,count($ids),'?'));
    $blocks=array_fill_keys($ids,[]);
    foreach(['orders'=>'推广订单','customers'=>'客户归属','withdrawals'=>'提现记录'] as $part=>$label){
        $table=xgpAffTable($db,$part);
        $matches=xgpAffSql($db,"SELECT DISTINCT agent_id FROM $table WHERE agent_id IN ($in)",$ids);
        foreach($matches->fetchAll(PDO::FETCH_COLUMN) as $id)$blocks[$id][]=$label;
    }
    return $blocks;
}
function xgpAffAdminContacts($db,array $rows,string $actor):array {
    xgpAffRequireAccountAdmin($actor);
    $ids=array_column($rows,'id');
    if(!$ids)return [];
    $agents=xgpAffTable($db,'agents');$contacts=xgpAffTable($db,'contacts');
    $in=implode(',',array_fill(0,count($ids),'?'));
    $result=[];$blocks=xgpAffPurgeBlocks($db,$ids);
    // Only open contacts on this administrator page. No buyer table lookup.
    $records=xgpAffSql($db,"SELECT a.id,a.revision,a.email_hash,c.address,(a.pass_hash='') AS needs_setup FROM $agents a
        LEFT JOIN $contacts c ON c.id=a.id WHERE a.id IN ($in)",$ids);
    foreach($records as $a){
        $id=$a['id'];$sealed=(string)$a['address'];$email='';
        if($sealed!==''){
            try{
                $candidate=xgpSmtpNormalizeEmail(xgpMailOpen('aff-contact:'.$id,$sealed));
                if(hash_equals($a['email_hash'],xgpMailHash($candidate)))$email=$candidate;
            }catch(InvalidArgumentException|RuntimeException $e){ /* Keep the other rows usable. */ }
        }
        $result[$id]=['email'=>$email,'missing'=>$sealed==='','pending'=>(bool)$a['needs_setup'],'version'=>xgpAffContactVersion($a,$sealed),'blocks'=>$blocks[$id]];
    }
    return $result;
}
// Stop retries for this account only. Two partners, a buyer and the admin can share one mailbox.
function xgpAffRetirePartnerJobs($db,array $agent):void {
    $jobs=xgpMailTable($db,'jobs');$audit=xgpAffTable($db,'audit');
    $where="kind='partner' AND buyer=? AND status IN ('failed','queued')";
    try{
        $rows=xgpAffSql($db,"SELECT j.job,a.detail FROM $jobs j JOIN $audit a ON a.id=j.ref
            WHERE j.kind='partner' AND j.buyer=? AND j.status IN ('failed','queued')",[$agent['email_hash']])->fetchAll(PDO::FETCH_ASSOC);
    }catch(PDOException $e){
        // A fresh installation can use affiliates before the mail centre creates its queue.
        if($e->getCode()==='42S02'||(xgpMailSqlite($db)&&str_contains($e->getMessage(),'no such table')))return;
        throw $e;
    }
    foreach($rows as $row){
        $data=json_decode($row['detail'],true);
        if(($data['agent']??null)!==$agent['id'])continue;
        xgpAffSql($db,"UPDATE $jobs SET status='skipped',error=?,touched=? WHERE job=? AND $where",
            ['推广员收件地址已变更或账号已删除。',time(),$row['job'],$agent['email_hash']]);
    }
}
function xgpAffChangeAgentEmail($db,string $id,#[\SensitiveParameter] string $email,string $version,string $actor):void {
    xgpAffRequireAccountAdmin($actor);
    if(!preg_match('/\A[0-9a-f]{32}\z/',$id))throw new XgpAffiliateInput('请选择有效的推广员。');
    $email=xgpSmtpNormalizeEmail($email);
    xgpAffTx($db,static function()use($db,$id,$email,$version,$actor){
        xgpAffSettings($db,true);
        $a=xgpAffAgentLock($db,$id);
        if(!in_array($a['state'],['active','disabled'],true))throw new XgpAffiliateInput('已归档的推广员不能修改邮箱。');
        $contacts=xgpAffTable($db,'contacts');
        $old=xgpAffSql($db,"SELECT address FROM $contacts WHERE id=?".xgpAffLock($db),[$id])->fetchColumn();
        if(!hash_equals(xgpAffContactVersion($a,(string)$old),$version))throw new XgpAffiliateInput('账号或邮箱已变化，请核对当前邮箱后再保存。');
        $hash=xgpMailHash($email);
        if($old!==false&&$old!==''&&hash_equals($hash,$a['email_hash'])){
            try{$same=xgpMailOpen('aff-contact:'.$id,$old)===$email;}catch(RuntimeException $e){$same=false;}
            if($same)throw new XgpAffiliateInput('新邮箱与当前邮箱相同。');
        }
        xgpAffRetirePartnerJobs($db,$a);
        xgpAffRevokeSetup($db,$id);
        if($old===false)xgpAffStoreContact($db,$id,$email);
        else xgpAffSql($db,"UPDATE $contacts SET address=? WHERE id=?",[xgpMailSeal('aff-contact:'.$id,$email),$id]);
        // The index is also used for self-purchase checks on future orders.
        xgpAffSql($db,'UPDATE '.xgpAffTable($db,'agents').' SET email_hash=? WHERE id=?',[$hash,$id]);
        xgpAffAudit($db,$actor,'agent_email_change',$id,['agent'=>$id]);
    });
}
function xgpAffPurgeAgent($db,string $id,string $confirmCode,string $version,string $actor):void {
    xgpAffRequireAccountAdmin($actor);
    if(!preg_match('/\A[0-9a-f]{32}\z/',$id))throw new XgpAffiliateInput('请选择有效的推广员。');
    xgpAffTx($db,static function()use($db,$id,$confirmCode,$version,$actor){
        // Same lock as checkout, attribution, withdrawals, rule edits and account creation.
        xgpAffSettings($db,true);
        $a=xgpAffAgentLock($db,$id);
        if($a['code']===''||$a['code']!==trim($confirmCode))throw new XgpAffiliateInput('推广码不一致，账号未删除。');
        $contacts=xgpAffTable($db,'contacts');
        $old=xgpAffSql($db,"SELECT address FROM $contacts WHERE id=?".xgpAffLock($db),[$id])->fetchColumn();
        if(!hash_equals(xgpAffContactVersion($a,(string)$old),$version))throw new XgpAffiliateInput('账号已变化，请重新核对后操作。');
        $blocks=xgpAffPurgeBlocks($db,[$id])[$id];
        if($blocks)throw new XgpAffiliateInput('关联'.implode('、',$blocks).'，不能彻底删除。请保留记录并停用或归档。');
        xgpAffRetirePartnerJobs($db,$a);
        xgpAffRevokeSetup($db,$id);
        xgpAffSql($db,'DELETE FROM '.xgpAffTable($db,'rules').' WHERE agent_id=?',[$id]);
        xgpAffSql($db,"DELETE FROM $contacts WHERE id=?",[$id]);
        if(xgpAffSql($db,'DELETE FROM '.xgpAffTable($db,'agents').' WHERE id=?',[$id])->rowCount()!==1)
            throw new XgpAffiliateInput('账号已变化，未执行删除。');
        xgpAffAudit($db,$actor,'agent_purged',$id,['before'=>$a['state']]);
    });
}
function xgpAffChangeAgent($db,string $id,string $action,string $reason,string $actor,string $password=''):void {
    if($action==='reset'&&PHP_SAPI!=='cli')throw new XgpAffiliateInput('请发送重置密码邮件。');
    $reason=xgpAffReason($reason);$hash=$action==='reset'?xgpAffPassword($password):'';
    if(!in_array($action,['active','disabled','deleted','reset','allow_self','deny_self'],true))throw new XgpAffiliateInput('账号操作无效。');
    xgpAffTx($db,function()use($db,$id,$action,$reason,$actor,$hash){
        xgpAffSettings($db,true);$a=xgpAffAgentLock($db,$id);$t=xgpAffTable($db,'agents');
        if($a['state']==='deleted')throw new XgpAffiliateInput('已归档账号不能恢复或修改。');
        if($action==='reset')xgpAffSql($db,"UPDATE $t SET pass_hash=?,revision=revision+1 WHERE id=?",[$hash,$id]);
        elseif(in_array($action,['allow_self','deny_self'],true))xgpAffSql($db,"UPDATE $t SET self_allowed=? WHERE id=?",[(int)($action==='allow_self'),$id]);
        else xgpAffSql($db,"UPDATE $t SET state=?,revision=revision+1 WHERE id=?",[$action,$id]);
        if(!in_array($action,['allow_self','deny_self'],true))xgpAffRevokeSetup($db,$id);
        xgpAffAudit($db,$actor,'agent_'.$action,$id,['agent'=>$id,'before'=>$a['state'],'reason'=>$reason]);
    });
}
function xgpAffLimit($db,string $bucket,int $max,int $seconds):void {
    $key=xgpMailHash('affiliate-limit:'.$bucket);$slot=intdiv(time(),$seconds);
    xgpAffTx($db,function()use($db,$key,$slot,$max){
        $t=xgpAffTable($db,'limits');
        xgpAffInsertIgnore($db,$t,'bucket,slot,hits','?,?,0',[$key,$slot]);
        $r=xgpAffSql($db,"SELECT slot,hits FROM $t WHERE bucket=?".xgpAffLock($db),[$key])->fetch();
        if((int)$r['slot']===$slot&&(int)$r['hits']>=$max)throw new XgpAffiliateInput('登录尝试过多，请稍后重试。');
        xgpAffSql($db,"UPDATE $t SET slot=?,hits=? WHERE bucket=?",[$slot,(int)$r['slot']===$slot?(int)$r['hits']+1:1,$key]);
    });
}
function xgpAffLogin($db,string $login,string $password,string $ip):void {
    try{$login=xgpAffLoginName($login);}catch(XgpAffiliateInput $e){throw new XgpAffiliateInput('账号或密码不正确。');}
    if(str_contains($password,chr(0))||strlen($password)>72)throw new XgpAffiliateInput('账号或密码不正确。');
    xgpAffLimit($db,'ip:'.$ip,30,900);xgpAffLimit($db,'login:'.$login,10,900);xgpAffLimit($db,'all',1000,900);
    // A real hash gives unknown accounts the same password verification path.
    $dummy='$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi';
    $match=xgpMailSqlite($db)?'login=?':'login=CAST(? AS BINARY)';
    $a=xgpAffSql($db,'SELECT id,state,pass_hash,revision FROM '.xgpAffTable($db,'agents').' WHERE '.$match,[$login])->fetch();
    $valid=password_verify($password,($a['pass_hash']??'')?:$dummy)&&!empty($a['pass_hash']);
    if(!$valid||!$a||$a['state']!=='active'||!xgpAffSettings($db)['login']) {
        xgpAffAudit($db,'guest','login_failed','',['login_hash'=>xgpMailHash($login),'ip_hash'=>xgpMailHash($ip)]);
        throw new XgpAffiliateInput('账号或密码不正确，或登录已暂停。');
    }
    session_regenerate_id(true);
    $_SESSION['xgp_aff_auth']=['id'=>$a['id'],'revision'=>(int)$a['revision'],'until'=>time()+7200];
    $_SESSION['xgp_aff_csrf']=bin2hex(random_bytes(32));
    xgpAffAudit($db,'affiliate:'.$a['id'],'login',$a['id']);
}
function xgpAffIdentity($db):?array {
    $s=$_SESSION['xgp_aff_auth']??[];
    if(!is_string($s['id']??null)||($s['until']??0)<=time()||!xgpAffSettings($db)['login']){unset($_SESSION['xgp_aff_auth']);return null;}
    $a=xgpAffSql($db,'SELECT id,code,label,state,revision FROM '.xgpAffTable($db,'agents').' WHERE id=?',[$s['id']])->fetch();
    if(!$a||$a['state']!=='active'||(int)$a['revision']!==($s['revision']??0)){unset($_SESSION['xgp_aff_auth']);return null;}
    return array_intersect_key($a,array_flip(['id','code','label']));
}
function xgpAffRemoveRule($db,string $agent,int $plan,string $actor):void {
    xgpAffTx($db,function()use($db,$agent,$plan,$actor){xgpAffSettings($db,true);$t=xgpAffTable($db,'rules');$before=xgpAffSql($db,"SELECT * FROM $t WHERE agent_id=? AND plan_id=?",[$agent,$plan])->fetch();xgpAffSql($db,"DELETE FROM $t WHERE agent_id=? AND plan_id=?",[$agent,$plan]);xgpAffAudit($db,$actor,'rule_remove',$agent.':'.$plan,['before'=>$before]);});
}
function xgpAffReview($db,string $order,bool $approve,string $reason,string $actor):void {
    $reason=xgpAffReason($reason);
    xgpAffTx($db,function()use($db,$order,$approve,$reason,$actor){xgpAffSettings($db,true);$t=xgpAffTable($db,'orders');$r=xgpAffSql($db,"SELECT state,agent_id,commission,reversed FROM $t WHERE order_no=?".xgpAffLock($db),[$order])->fetch(PDO::FETCH_ASSOC);if(!$r||$r['state']!=='review')throw new XgpAffiliateInput('订单不在待核对状态。');xgpAffSql($db,"UPDATE $t SET state=? WHERE order_no=?",[$approve?'earned':'void',$order]);xgpAffAudit($db,$actor,'review',$order,['agent'=>$r['agent_id'],'after'=>$approve?'earned':'void','cents'=>$approve?max(0,(int)$r['commission']-(int)$r['reversed']):0,'reason'=>$reason]);});
}
