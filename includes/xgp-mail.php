<?php
declare(strict_types=1);
require_once __DIR__.'/xgp-smtp.php';
require_once __DIR__.'/xgp-mail-html.php';
require_once __DIR__.'/xgp-mail-retention.php';

require_once __DIR__.'/xgp-claim-template.php';
require_once __DIR__.'/xgp-claim-mail.php';
require_once __DIR__.'/xgp-mail-system.php';

// Verified ownership is independent of the payment and claim ledgers.
function xgpMailSql($db,string $sql,array $params=[]): PDOStatement {
    $s=$db->getPdo()->prepare($sql); $s->execute($params); return $s;
}

function xgpMailTable($db,string $part): string { return $db->getTable('xgp_mail_'.$part); }
function xgpMailSqlite($db): bool {return $db->getPdo()->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite';}

function xgpMailEnsure($db): void {
    $p=$db->getPdo();
    if ($p->inTransaction()) throw new LogicException('请在事务外初始化邮件中心。');
    $sqlite=xgpMailSqlite($db);
    $suffix=$sqlite?'':' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
    $ascii=$sqlite?'':' CHARACTER SET ascii COLLATE ascii_bin';
    $indexes=$sqlite?'':', INDEX mail_ready(status,kind,created_at), INDEX mail_time(created_at)';
    $byUser=$sqlite?'':', INDEX by_user(buyer,created_at)';
    $tables=[
        'buyers'=>"buyer CHAR(64)$ascii PRIMARY KEY, address TEXT NOT NULL, subscribed TINYINT NOT NULL DEFAULT 0,
            verified_at BIGINT NOT NULL, changed_at BIGINT NOT NULL",
        'orders'=>"order_no CHAR(32)$ascii PRIMARY KEY, buyer CHAR(64)$ascii NOT NULL,
            proof TEXT NOT NULL, created_at BIGINT NOT NULL $byUser",
        'rate'=>"bucket CHAR(64)$ascii PRIMARY KEY, last_at BIGINT NOT NULL, hits INT NOT NULL",
        'campaigns'=>"campaign CHAR(32)$ascii PRIMARY KEY, subject TEXT NOT NULL, body TEXT NOT NULL, created_at BIGINT NOT NULL",
        'jobs'=>"job CHAR(64)$ascii PRIMARY KEY, kind VARCHAR(10)$ascii NOT NULL, ref CHAR(32)$ascii NOT NULL,
            buyer CHAR(64)$ascii NOT NULL, status VARCHAR(12)$ascii NOT NULL, created_at BIGINT NOT NULL,
            touched BIGINT NOT NULL, tries INT NOT NULL DEFAULT 0, error VARCHAR(220) NOT NULL DEFAULT '' $indexes",
        'settings'=>"id INT PRIMARY KEY, enabled TINYINT NOT NULL, config TEXT NOT NULL"
    ];
    foreach($tables as $part=>$cols) $p->exec("CREATE TABLE IF NOT EXISTS ".xgpMailTable($db,$part)." ($cols)$suffix");
    xgpMailRetentionEnsure($db);
    require_once __DIR__.'/xgp-affiliate.php';
    xgpAffEnsure($db);
}
function xgpMailMaintenance($db):void {
    try { xgpMailCleanup($db); }
    catch (Throwable $e) { error_log('Mail log cleanup deferred.'); }
}
function xgpMailStored($db,bool $lock=false): ?array {
    try {
        $suffix=$lock&&!xgpMailSqlite($db)?' FOR UPDATE':'';
        $r=xgpMailSql($db,'SELECT enabled,config FROM '.xgpMailTable($db,'settings').' WHERE id=1'.$suffix)->fetch(PDO::FETCH_ASSOC);
        return $r?:null;
    } catch(PDOException $e) {
        if ($e->getCode()==='42S02'||(xgpMailSqlite($db)&&str_contains($e->getMessage(),'no such table'))) return null;
        throw $e;
    }
}
function xgpMailKey(string $type): string {
    if(!defined('API_SECRET')||strlen(API_SECRET)<32||!extension_loaded('openssl')) {
        throw new RuntimeException('邮件中心需要站点密钥和 OpenSSL。');
    }
    return hash_hkdf('sha256',API_SECRET,32,'ios-source-manager/mail/v1/'.$type);
}
function xgpMailHash(string $email): string { return hash_hmac('sha256',$email,xgpMailKey('index')); }
function xgpMailSeal(string $purpose,string $value): string {
    $iv=random_bytes(12);
    $data=openssl_encrypt($value,'aes-256-gcm',xgpMailKey('seal'),OPENSSL_RAW_DATA,$iv,$tag,$purpose);
    if ($data===false) throw new RuntimeException('邮件数据加密失败。');
    return base64_encode($iv.$tag.$data);
}
function xgpMailOpen(string $purpose,string $blob): string {
    $s=base64_decode($blob,true);
    if ($s===false||strlen($s)<29) throw new RuntimeException('邮件数据无法读取。');
    $v=openssl_decrypt(substr($s,28),'aes-256-gcm',xgpMailKey('seal'),OPENSSL_RAW_DATA,
        substr($s,0,12),substr($s,12,16),$purpose);
    if ($v===false) throw new RuntimeException('邮件数据无法读取。');
    return $v;
}
// Administrator inbox is independent from SMTP (row 1), buyers and mail templates.
// Reads must also work before the mail centre has ever been opened on an old site.
function xgpMailReadAdminInbox(PDO $pdo,string $table):string {
    try {
        $row=$pdo->query("SELECT config FROM $table WHERE id=2 AND enabled=1")->fetchColumn();
        return $row===false?'':xgpSmtpNormalizeEmail(xgpMailOpen('admin-inbox:v1',$row));
    } catch(Throwable $e) {
        // Never substitute the sender, a buyer or a test recipient on failure.
        return '';
    }
}
function xgpMailAdminInbox($db):string {
    return xgpMailReadAdminInbox($db->getPdo(),xgpMailTable($db,'settings'));
}
function xgpMailInboxLabel(string $address):string {
    if($address===''||!filter_var($address,FILTER_VALIDATE_EMAIL))return '未设置';
    return substr($address,0,1).'***@'.explode('@',$address,2)[1];
}
function xgpMailSaveAdminInbox($db,string $address,bool $clear=false):void {
    if($clear && $address!=='')throw new InvalidArgumentException('清除默认邮箱时请不要填写新地址。');
    $table=xgpMailTable($db,'settings');
    if($clear){
        xgpMailSql($db,"DELETE FROM $table WHERE id=2");
        return;
    }
    $sealed=xgpMailSeal('admin-inbox:v1',xgpSmtpNormalizeEmail($address));
    $sql="INSERT INTO $table (id,enabled,config) VALUES (2,1,?) ";
    $sql.=xgpMailSqlite($db)?'ON CONFLICT(id) DO UPDATE SET enabled=1,config=excluded.config'
        :'ON DUPLICATE KEY UPDATE enabled=1,config=VALUES(config)';
    xgpMailSql($db,$sql,[$sealed]);
}
function xgpMailEnabled($db): bool { return !empty(xgpMailStored($db)['enabled']); }
function xgpMailReady($db): bool {return !empty(xgpMailSettings($db)['password']);}
// Configured but disabled is useful for an admin SMTP test, never for checkout.
function xgpMailCheckoutReady($db,bool $lock=false):bool {
    $row=xgpMailStored($db,$lock);
    if (empty($row['enabled'])) return false;
    $cfg=json_decode(xgpMailOpen('settings',$row['config']),true,8,JSON_THROW_ON_ERROR);
    return !empty($cfg['password']) && !empty($cfg['host']) && !empty($cfg['sender']);
}
function xgpMailSettings($db): array {
    $r=xgpMailStored($db);
    $cfg=$r?json_decode(xgpMailOpen('settings',$r['config']),true,8,JSON_THROW_ON_ERROR):[];
    $html=!isset($cfg['body']) && class_exists('DOMDocument');
    return $cfg+['host'=>'','port'=>465,'mode'=>'ssl','username'=>'','password'=>'','sender'=>'','sender_name'=>'',
        'enabled'=>false,'template_id'=>'brand','subject'=>'【{{site}}】{{plan}} 购买成功','format'=>$html?'html':'text',
        'body'=>$html?xgpMailLayout():"你好，{{email}}：\n\n你的 {{plan}} 已付款，卡密如下：\n{{card}}\n\n有效期：{{days}}\n订单号：{{order_no}}\n实付：{{amount}}\n付款确认：{{paid_at}}\n\n请妥善保存卡密，不要转发此邮件。\n{{site}}\n前往首页激活：{{url}}"];
}
function xgpMailConfig($db): array {
    $c=xgpMailSettings($db); $c['has_password']=$c['password']!=='';
    unset($c['password']); return $c;
}
function xgpMailSave($db,array $data): void {
    if (!$db->getPdo()->inTransaction()) xgpMailEnsure($db);
    $old=xgpMailSettings($db);
    $c=array_intersect_key($data,$old)+$old;
    $c['enabled']=!empty($c['enabled']);
    if (!is_string($c['subject'])||!is_string($c['body'])) throw new InvalidArgumentException('邮件内容格式不正确。');
    xgpMailPreview($c['subject'],$c['body'],false,$c['format'],$db);
    if (($c['password']??'')==='') {
        foreach (['host','port','mode','username','sender'] as $k) {
            if ($old['password']!==''&&(string)$old[$k] !==(string)$c[$k])
                throw new InvalidArgumentException('修改发信账户或连接地址时，请重新填写 SMTP 授权码。');
        }
        $c['password']=$old['password'];
    }
    if ($c['enabled']||$c['host']!==''||$c['username']!==''||$c['password']!==''||$c['sender']!=='') {
        $c=xgpSmtpValidate($c)+$c;
    }
    $cfg=xgpMailSeal('settings',json_encode($c,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
    if (strlen($cfg)>64000) throw new InvalidArgumentException('邮件模板过长。');
    $sql='INSERT INTO '.xgpMailTable($db,'settings').' (id,enabled,config) VALUES (1,?,?) ';
    $sql.=xgpMailSqlite($db)?'ON CONFLICT(id) DO UPDATE SET enabled=excluded.enabled,config=excluded.config'
           :'ON DUPLICATE KEY UPDATE enabled=VALUES(enabled),config=VALUES(config)';
    xgpMailSql($db,$sql,[(int)$c['enabled'],$cfg]);
}
function xgpMailRender(string $subject,string $body,array $values,bool $notice=false,string $format='text',bool $claim=false,bool $grant=false): array {
    if(!in_array($format,['text','html'],true)) throw new InvalidArgumentException('请选择正文格式。');
    if(str_contains($body,"\x01")) throw new InvalidArgumentException('正文含无效字符。');
    $subject=trim($subject);$body=trim(str_replace(["\r\n","\r"],"\n",$body));
    if ($subject===''||strlen($subject)>480||preg_match('/[\x00-\x1F\x7F]/',$subject)||
        $body===''||strlen($body)>30000||preg_match('/[\x00-\x08\x0B-\x1F\x7F]/',$body))
        throw new InvalidArgumentException('请填写单行主题及正文（最多 160 个汉字的主题、10000 个汉字的正文）。');
    $vars=[];
    $now=time();
    $base=rtrim((string)($values['url']??''),'/');
    $values+=['date'=>date('Y-m-d',$now),'time'=>date('H:i',$now),'year'=>date('Y',$now),
        'weekday'=>'星期'.['日','一','二','三','四','五','六'][(int)date('w',$now)],
        'email_name'=>explode('@',(string)($values['email']??''),2)[0]];
    foreach (['apps'=>'app','buy'=>'buy','docs'=>'docs','claim'=>'kami'] as $key=>$page) {
        $values[$key.'_url']=$base===''?'':$base.'/'.$page.'.php';
    }
    $fields=['site','email','url','logo','date','time','year','weekday','email_name','apps_url','buy_url','docs_url','claim_url'];
    if ($grant && !$notice) $fields=array_merge($fields,['plan','term','issued_at','activate_url','card']);
    elseif (!$notice) $fields=array_merge($fields,$claim?['activity','type','term','device','claimed_at','activate_url','card']:['plan','order_no','amount','days','card','paid_at']);
    foreach($fields as $k)
        $vars['{{'.$k.'}}']=(string)($values[$k]??'');
    $test=str_replace(array_keys($vars),'',$subject."\n".$body);
    if (str_contains($test,'{{')||str_contains($test,'}}'))
        throw new InvalidArgumentException($notice?'请使用通知编辑器中的动态字段，群发不支持卡密或订单明细。':'模板中包含无法识别的变量。');
    if (!$notice&&(!str_contains($body,'{{card}}')||str_contains($subject,'{{card}}')))
        throw new InvalidArgumentException('请只在正文中保留 {{card}}，不要在主题中显示卡密。');
    $subject=strtr($subject,$vars);
    if (preg_match('/[\x00-\x1F\x7F]/',$subject)) throw new InvalidArgumentException('主题变量中不能有换行。');
    $html=null;
    if ($format==='html') {
        ['body'=>$body,'html'=>$html]=xgpMailHtml($body,$vars,$notice);
    } else {
        if (!str_contains($body,'{{url}}') && !(($claim || $grant) && str_contains($body,'{{activate_url}}')) && $vars['{{url}}']!=='')
            $body.="\n\n".($notice?'访问站点首页':'去首页激活').'：{{url}}';
        $body=strtr($body,$vars);
    }
    if ($notice) {
        $foot='这封站点通知发送至你在本站购买、领取或接收手动发卡时使用的已验证邮箱。';
        $body.="\n\n——\n".$foot;
        if ($html!==null) $html=str_replace('</body>', '<p style="text-align:center;margin:12px 20px;font-size:12px;line-height:20px;color:#64748b;">'.$foot.'</p></body>',$html);
    }
    return compact('subject','body','html');
}
function xgpMailPreview(string $subject,string $body,bool $notice=false,string $format='text',$db=null):array {
    return xgpMailRender($subject,$body,xgpMailBrand($db)+['email'=>'demo@example.com','plan'=>'月卡',
        'order_no'=>'DEMO-001','amount'=>'¥10.00','days'=>'30 天','card'=>'TEST-示例卡密-不可激活',
        'paid_at'=>date('Y-m-d H:i:s')],$notice,$format);
}
function xgpMailSite($db): string {
    return xgpMailBrand($db)['site'];
}
/** Read the selected saved layout with sample values only. Never enqueue jobs or issue credentials. */
function xgpMailTestPreview($db,string $scope):array {
    require_once __DIR__.'/xgp-mail-editor.php';
    if (isset(XGP_AFF_EDITOR_MAIL[$scope])||in_array($scope,['otp','update','digest'],true)) {
        $id=xgpSystemMailCurrent($db,$scope);
        $copy=xgpSystemMailLoad($db,$scope,$id);
        return xgpSystemMailPreview($db,$scope,$copy['subject'],$copy['body'],$copy['format']);
    }
    if ($scope==='paid') {
        $copy=xgpMailConfig($db);
        return xgpMailPreview($copy['subject'],$copy['body'],false,$copy['format'],$db);
    }
    if ($scope==='notice') {
        $presets=xgpMailPresets(true);
        try {
            $id=xgpMailEditorRead($db,'notice-current')['id']??'news';
            if (!isset($presets[$id])) $id='news';
            $copy=xgpMailEditorLoad($db,true,$id,[],$presets[$id]);
        } catch (PDOException $e) {
            if ($e->getCode()!=='42S02' && !(xgpMailSqlite($db) && str_contains($e->getMessage(),'no such table'))) throw $e;
            $copy=xgpMailEditorDefaults($presets['news']);
        }
        return xgpMailPreview($copy['subject'],$copy['body'],true,$copy['format'],$db);
    }
    if ($scope==='claim' || $scope==='grant') {
        $claim=$scope==='claim';
        $presets=xgpMailPresets(false,$claim,!$claim);
        $id=$claim?xgpClaimTemplateCurrent($db):xgpGrantTemplateCurrent($db);
        if (!isset($presets[$id])) $id=array_key_first($presets);
        $copy=$claim?xgpClaimTemplateLoad($db,$id,$presets[$id]):xgpGrantTemplateLoad($db,$id,$presets[$id]);
        return $claim?xgpClaimTemplatePreview($db,$copy['subject'],$copy['body'],$copy['format'])
            :xgpGrantTemplatePreview($db,$copy['subject'],$copy['body'],$copy['format']);
    }
    throw new InvalidArgumentException('请选择要试发的邮件类型。');
}

function xgpMailTest($db,string $recipient,string $scope='paid'): void {
    $cfg=xgpMailSettings($db); $to=xgpSmtpNormalizeEmail($recipient);
    $preview=xgpMailTestPreview($db,$scope);
    $label='这是一封测试邮件，使用示例数据，不对应真实订单或验证码。';
    $html=$preview['html']===null?null:preg_replace('/<body[^>]*>/', '$0<div style="text-align:center;background-color:#fff5db;padding:12px;color:#835100;">'.$label.'</div>', $preview['html'],1);
    xgpSmtpSend($cfg,$to,'【试发】'.$preview['subject'],$label."\n\n".$preview['body'],$html);
}

// Sliding short-lived proof, scoped to the buyer's existing CSRF-protected session.
function xgpMailVerified(): string {
    $v=$_SESSION['xgp_mail_verified']??[];
    if (($v['until']??0)<=time()) {unset($_SESSION['xgp_mail_verified']);return '';}
    return (string)$v['email'];
}
function xgpMailLogout(): void {unset($_SESSION['xgp_mail_verified'],$_SESSION['xgp_mail_code']);}
function xgpMailRate($db,string $key,int $period,int $max): void {
    $table=xgpMailTable($db,'rate'); $h=xgpMailHash($key);$now=time();
    $add=xgpMailSqlite($db)?'INSERT OR IGNORE':'INSERT IGNORE';
    xgpMailSql($db,"$add INTO $table (bucket,last_at,hits) VALUES (?,?,0)",[$h,$now]);
    $cut=$now-$period;
    $n=xgpMailSql($db,"UPDATE $table SET hits=CASE WHEN last_at<=? THEN 1 ELSE hits+1 END,
        last_at=CASE WHEN last_at<=? THEN ? ELSE last_at END
        WHERE bucket=? AND (last_at<=? OR hits<?)",[$cut,$cut,$now,$h,$cut,$max])->rowCount();
    if(!$n) throw new InvalidArgumentException('请求过于频繁，请稍后再试。');
    if (random_int(1,50)===1) xgpMailSql($db,"DELETE FROM $table WHERE last_at<?",[$now-86400]);
}
function xgpMailSendCode($db,string $email):void {
    $to=xgpSmtpNormalizeEmail($email); $cfg=xgpMailSettings($db);
    if (empty($cfg['enabled'])||!$cfg['password']) throw new InvalidArgumentException('邮箱验证暂未开启。');
    xgpMailRate($db,'otp-ip:'.($_SERVER['REMOTE_ADDR']??''),600,10);
    xgpMailRate($db,'otp-all',600,90);
    xgpMailRate($db,'otp-email:'.$to,60,1);
    $code=sprintf('%06d',random_int(0,999999));
    unset($_SESSION['xgp_mail_code']);
    try {
        $brand=xgpMailBrand($db);
        $message=xgpSystemMailOtp($db,$code,$brand);
        if (trim($cfg['sender_name']??'')==='' && preg_match('/\A[^\p{Cc}\x{2028}\x{2029}]{1,60}/u',$brand['site'],$match)) {
            $cfg['sender_name']=$match[0];
        }
        xgpSmtpSend($cfg,$to,$message['subject'],$message['body'],$message['html']);
    }
    catch(Throwable $e){throw new InvalidArgumentException('暂时无法发送验证码，请稍后重试或联系站长。');}
    $_SESSION['xgp_mail_code']=['email'=>$to,'digest'=>xgpMailHash($to.'|'.$code),'until'=>time()+300,'tries'=>5];
}
function xgpMailVerify($db,string $email,string $code):string {
    $to=xgpSmtpNormalizeEmail($email);
    $v=$_SESSION['xgp_mail_code']??[];
    if (($v['until']??0)<=time()||($v['tries']??0)<1) {
        unset($_SESSION['xgp_mail_code']); throw new InvalidArgumentException('验证码已过期或尝试次数过多，请重新获取。');
    }
    --$_SESSION['xgp_mail_code']['tries'];
    if ($to!==$v['email']||!preg_match('/\A[0-9]{6}\z/',$code)||!hash_equals($v['digest'],xgpMailHash($to.'|'.$code)))
        throw new InvalidArgumentException('邮箱或验证码不正确。');
    unset($_SESSION['xgp_mail_code']);
    $buyer=xgpMailHash($to); $now=time();
    $sql='INSERT INTO '.xgpMailTable($db,'buyers').' (buyer,address,verified_at,changed_at) VALUES (?,?,?,?) ';
    $sql.=xgpMailSqlite($db)?'ON CONFLICT(buyer) DO UPDATE SET verified_at=excluded.verified_at':
        'ON DUPLICATE KEY UPDATE verified_at=VALUES(verified_at)';
    xgpMailSql($db,$sql,[$buyer,xgpMailSeal('address:'.$buyer,$to),$now,$now]);
    if (session_status()===PHP_SESSION_ACTIVE&&!headers_sent()) session_regenerate_id(true);
    $_SESSION['xgp_mail_verified']=['email'=>$to,'until'=>$now+1800];
    return $to;
}
function xgpMailBuyer():string {
    $email=xgpMailVerified();
    if ($email==='') throw new InvalidArgumentException('请先验证订单邮箱。');
    return xgpMailHash($email);
}
function xgpMailBind($db,string $no,string $token,array $buyer):void {
    if (!$db->getPdo()->inTransaction()) throw new LogicException('邮箱必须在下单事务内绑定。');
    if (empty($buyer['email'])||$buyer['email']!==xgpMailVerified()) throw new InvalidArgumentException('请先验证邮箱。');
    // Serialize a concurrent switch-off with both Alipay and OPCPay order creation.
    if (!xgpMailCheckoutReady($db,true)) throw new XgpSalesPaused();
    $h=xgpMailBuyer();
    if (!xgpMailSql($db,'SELECT buyer FROM '.xgpMailTable($db,'buyers').' WHERE buyer=?',[$h])->fetchColumn())
        throw new InvalidArgumentException('请重新验证邮箱。');
    xgpMailSql($db,'INSERT INTO '.xgpMailTable($db,'orders').' (order_no,buyer,proof,created_at) VALUES (?,?,?,?)',
        [$no,$h,xgpMailSeal('proof:'.$no.':'.$h,$token),time()]);
    xgpAffFreeze($db,$no,$buyer);
}
function xgpMailRecent($db):array {
    $recent=[];
    $t=xgpMailTable($db,'orders');
    $buyer=xgpMailBuyer();
    foreach (xgpMailSql($db,"SELECT order_no,proof FROM $t WHERE buyer=? ORDER BY created_at DESC,order_no DESC LIMIT 200",[$buyer]) as $r) {
        $no=$r['order_no'];
        $recent[$no]=['mail'=>true,'session'=>true,'expires'=>$_SESSION['xgp_mail_verified']['until'],
            'token'=>xgpMailOpen('proof:'.$no.':'.$buyer,$r['proof'])];
    }
    return $recent;
}


// Delivery queue. Jobs store a reference, never a second copy of the card.
function xgpMailAudience($db):string {
    $buyers=xgpMailTable($db,'buyers'); $owners=xgpMailTable($db,'orders');
    $orders=$db->getTable('xgp_pay_orders');
    $paid='o.paid_at IS NOT NULL';
    // OPCPay can confirm payment before granting the entitlement. Do not
    // create provider tables on sites that have never used this channel.
    $opc=$db->getTable('xgp_opc_orders');
    try {
        $db->getPdo()->query("SELECT phase,trade_ref FROM $opc WHERE 1=0");
        $paid.=" OR EXISTS (SELECT 1 FROM $opc p WHERE p.order_no=o.order_no
                   AND p.channel=o.channel AND p.phase='PAID' AND p.trade_ref IS NOT NULL AND p.trade_ref<>'')";
    } catch (PDOException $e) {
        if ($e->getCode()!=='42S02' && !(xgpMailSqlite($db) && str_contains($e->getMessage(),'no such table'))) throw $e;
    }
    // One normalized mailbox, even if several purchases and claims overlap.
    // Keep the OR inside the verified-address guard and the final buyer filter.
    $eligible=[];
    if (xgpCardMetaTableExists($db,'xgp_pay_orders')) {
        $eligible[]="EXISTS (SELECT 1 FROM $owners x JOIN $orders o ON o.order_no=x.order_no
            WHERE x.buyer=b.buyer AND o.sandbox=0 AND o.plan_id>0 AND ($paid))";
    }
    if ($claims=xgpClaimMailSource($db)) {
        $eligible[]="EXISTS (SELECT 1 FROM $claims WHERE q.buyer=b.buyer AND q.claimed_at IS NOT NULL)";
    }
    return "SELECT b.buyer FROM $buyers b WHERE b.verified_at>0 AND (".(implode(' OR ',$eligible)?:'1=0').")";
}
function xgpMailAudienceCount($db):int {
    return (int)xgpMailSql($db,'SELECT COUNT(*) FROM ('.xgpMailAudience($db).') AS eligible')->fetchColumn();
}
// Bind approval to the exact set of buyer IDs, not just the number shown.
// Only enqueue needs the IDs. Previews retain a count and digest, not addresses.
function xgpMailAudienceSnapshot($db,?array &$targets=null):array {
    $rows=xgpMailSql($db,xgpMailAudience($db).' ORDER BY b.buyer');
    $hash=hash_init('sha256');
    $count=0;
    while (($buyer=$rows->fetchColumn())!==false) {
        hash_update($hash,$buyer."\n");
        if ($targets!==null) $targets[]=$buyer;
        ++$count;
    }
    return ['count'=>$count,'fingerprint'=>hash_final($hash)];
}
function xgpMailStats($db,bool $withAudience=true):array {
    $jobs=xgpMailTable($db,'jobs');
    xgpMailSql($db,"UPDATE $jobs SET status='uncertain',error='未确认投递结果，请先核对发件记录。' WHERE status='sending' AND touched<?",[time()-600]);
    $s=array_fill_keys(['queued','sent','failed','sending','uncertain','skipped'],0);
    foreach (xgpMailSql($db,"SELECT status,COUNT(*) AS n FROM $jobs GROUP BY status") as $r) $s[$r['status']]=(int)$r['n'];
    if ($withAudience) $s['buyers']=xgpMailAudienceCount($db);
    return $s;
}
// A non-printing prefix (rejected by the input validator) keeps immutable
// campaign snapshots typed without migrating existing plain-text campaigns.
const XGP_MAIL_HTML_PREFIX="\x01HTML\n";
function xgpMailCampaign($db,string $subject,string $body,string $id,int $expected,string $format,string $fingerprint):int {
    if (!preg_match('/\A[0-9a-f]{32}\z/',$id)||$expected<1) throw new InvalidArgumentException('没有符合条件的已验证收卡邮箱。');
    if(!xgpMailReady($db)) throw new InvalidArgumentException('请先配置发件邮箱。');
    xgpMailPreview($subject,$body,true,$format,$db);
    if ($format==='html') $body=XGP_MAIL_HTML_PREFIX.$body;
    $p=$db->getPdo();$p->beginTransaction();
    try {
        $campaigns=xgpMailTable($db,'campaigns');$jobs=xgpMailTable($db,'jobs');
        $now=time();
        if(xgpMailSql($db,"SELECT 1 FROM $campaigns WHERE campaign=?",[$id])->fetchColumn())
            throw new InvalidArgumentException('本次群发已经创建，不能重复提交。');
        $targets=[];
        $current=xgpMailAudienceSnapshot($db,$targets);
        if ($expected!==$current['count'] || !hash_equals($current['fingerprint'],$fingerprint))
            throw new InvalidArgumentException('收件邮箱有变化，请重新预览。');
        xgpMailSql($db,"INSERT INTO $campaigns (campaign,subject,body,created_at) VALUES (?,?,?,?)",[$id,$subject,$body,$now]);
        $stmt=$p->prepare("INSERT INTO $jobs(job,kind,ref,buyer,status,created_at,touched) VALUES (?,'notice',?,?,'queued',?,?)");
        foreach ($targets as $h) $stmt->execute([hash('sha256','notice:'.$id.':'.$h),$id,$h,$now,$now]);
        $p->commit();return count($targets);
    } catch(Throwable $e) {if($p->inTransaction())$p->rollBack();throw $e;}
}
function xgpMailLog($db):array {
    $t=xgpMailTable($db,'jobs'); $b=xgpMailTable($db,'buyers');
    $rows=xgpMailSql($db,"SELECT j.ref,j.kind,j.status,j.error,j.created_at,b.address,j.buyer FROM $t j
        LEFT JOIN $b b ON b.buyer=j.buyer AND j.kind NOT IN ('partner','promoadmin') WHERE j.kind IN ('partner','promoadmin') OR b.buyer IS NOT NULL ORDER BY j.touched DESC,j.job LIMIT 30");
    $list=[];
    foreach ($rows as $r) {
        if(in_array($r['kind'],['partner','promoadmin'],true)){
            try{
                $event=xgpAffMailEvent($db,$r['ref'],false,$r['kind']);
                $address=$event&&hash_equals($r['buyer'],$event['hash'])?$event['to']:'';
            }catch(Throwable $e){$address='';}
        }else $address=xgpMailOpen('address:'.$r['buyer'],$r['address']);
        $list[]=['kind'=>$r['kind'],'status'=>$r['status'],'error'=>$r['error'],
                 'created'=>date('Y-m-d H:i:s',(int)$r['created_at']),
                 'recipient'=>$address===''?'—':substr($address,0,1).'***@'.explode('@',$address,2)[1]];
    }
    return $list;
}
function xgpMailRetry($db):int {
    return xgpMailSql($db,'UPDATE '.xgpMailTable($db,'jobs').
        " SET status='queued',error='',touched=? WHERE status='failed'",[time()])->rowCount();
}
function xgpMailAddress($db,string $h):string {
    $v=xgpMailSql($db,'SELECT address FROM '.xgpMailTable($db,'buyers').' WHERE buyer=?',[$h])->fetchColumn();
    if (!$v) throw new RuntimeException('找不到收件邮箱。');
    $to=xgpMailOpen('address:'.$h,$v);
    if (!hash_equals($h,xgpMailHash($to))) throw new RuntimeException('收件邮箱校验失败。');
    return $to;
}
function xgpMailResend($db,string $number):void {
    $h=xgpMailBuyer();$t=xgpMailTable($db,'jobs');$job=hash('sha256','card:'.$number);
    $now=time();
    xgpMailRate($db,'resend:'.$h,600,6);
    // Recreate an expired log only on an explicit request by its verified
    // owner. This uses the existing order/card, never the issuance path.
    if (!xgpMailSql($db,"SELECT 1 FROM $t WHERE job=?",[$job])->fetchColumn()) {
        if (!xgpMailPrepareJob($db,['kind'=>'card','ref'=>$number,'buyer'=>$h],xgpMailVerified(),xgpMailSettings($db))) {
            throw new InvalidArgumentException('该订单暂无可重发的卡密。');
        }
        $insert=xgpMailSqlite($db)?'INSERT OR IGNORE':'INSERT IGNORE';
        // Recheck ownership in the write itself, in case the order was purged
        // since the mail preparation step. A purged order cannot recreate a job.
        $owners=xgpMailTable($db,'orders');
        $lock=xgpMailSqlite($db)?'':' FOR UPDATE';
        if (xgpMailSql($db,"$insert INTO $t(job,kind,ref,buyer,status,created_at,touched)
                SELECT ?,'card',order_no,buyer,'queued',?,? FROM $owners
                WHERE order_no=? AND buyer=?$lock",[$job,$now,$now,$number,$h])->rowCount()) {
            xgpMailSchedule($db,$job);
            return;
        }
    }
    if (!xgpMailSql($db,"UPDATE $t SET status='queued',error='',touched=?
        WHERE job=? AND buyer=? AND kind='card' AND status IN ('sent','failed','uncertain') AND touched<=?",
        [$now,$job,$h,$now-60])->rowCount())
        throw new InvalidArgumentException('该邮件尚不可重发或刚发送过，请间隔一分钟再试。');
    xgpMailSchedule($db,$job);
}
function xgpMailPrepareJob($db,array $job,string $to,array $cfg): ?array {
    $h=$job['buyer'];$ref=$job['ref'];$values=xgpMailBrand($db)+['email'=>$to];
    if (in_array($job['kind'],['claim','grant'],true)) return xgpClaimMailMessage($db,$h,$ref,$to,$values,$job['kind']);
    if ($job['kind']==='notice') {
        if (!xgpMailSql($db,xgpMailAudience($db).' AND b.buyer=?',[$h])->fetchColumn()) return null;
        $camp=xgpMailSql($db,'SELECT subject,body FROM '.xgpMailTable($db,'campaigns').' WHERE campaign=?',[$ref])->fetch(PDO::FETCH_ASSOC);
        if (!$camp) return null;
        $html=str_starts_with($camp['body'],XGP_MAIL_HTML_PREFIX);
        $body=$html?substr($camp['body'],strlen(XGP_MAIL_HTML_PREFIX)):$camp['body'];
        return xgpMailRender($camp['subject'],$body,$values,true,$html?'html':'text');
    }
    if ($job['kind']!=='card'||!xgpMailSql($db,'SELECT 1 FROM '.xgpMailTable($db,'orders').
        ' WHERE order_no=? AND buyer=?',[$ref,$h])->fetchColumn()) return null;
    $o=xgpPayOrder($db,$ref);
    if (!$o||$o['sandbox']||$o['live_test']||$o['status']!=='paid'||$o['card_key']==='') return null;
    return xgpMailRender($cfg['subject'],$cfg['body'],$values+['plan'=>$o['name'],
        'order_no'=>$ref,'amount'=>'¥'.xgpPayMoney($o['cents']),'days'=>$o['days']?$o['days'].' 天':'永久',
        'card'=>$o['card_key'],'paid_at'=>date('Y-m-d H:i:s',$o['paid_at'])],false,$cfg['format']??'text');
}
function xgpMailDrain($db,int $limit=2,?string $only=null):int {
    if ($db->getPdo()->inTransaction()) throw new LogicException('禁止在付款事务中调用 SMTP。');
    $t=xgpMailTable($db,'jobs'); $count=0;
    $sql="SELECT * FROM $t WHERE status='queued'".($only!==null?' AND job=?':'').
        " ORDER BY kind ASC,created_at ASC,job ASC LIMIT ".min(5,max(1,$limit));
    $rows=xgpMailSql($db,$sql,$only!==null?[$only]:[])->fetchAll(PDO::FETCH_ASSOC);
    foreach($rows as $row) {
        $job=$row['job'];$now=time();
        if(!xgpMailSql($db,"UPDATE $t SET status='sending',tries=tries+1,touched=? WHERE job=? AND status='queued' AND buyer=? AND kind=? AND ref=?",
                    [$now,$job,$row['buyer'],$row['kind'],$row['ref']])->rowCount()) continue;
        $count++;$state='failed';$error='发件配置或邮件数据不可用，请检查邮箱设置。';
        try {
            $cfg=xgpMailSettings($db);
            if(in_array($row['kind'],['partner','promoadmin'],true)){
                $event=xgpAffMailEvent($db,$row['ref'],true,$row['kind']);
                $to=$event['to']??'';
                $msg=$event&&hash_equals($row['buyer'],$event['hash'])&&xgpMailEnabled($db)?xgpAffMailMessage($db,$event):null;
            }else{
                $to=xgpMailAddress($db,$row['buyer']);
                $msg=xgpMailPrepareJob($db,$row,$to,$cfg);
            }
            if (!$msg) {
                $state='skipped';
                $error=match($row['kind']) {
                    'partner','promoadmin'=>'推广通知已关闭、收件地址已变更或发件服务不可用。',
                    'notice'=>'通知或收件资格已失效。',
                    'claim'=>'领取记录、邮箱或卡密已不可用。',
                    'grant'=>'手动发卡记录、邮箱或卡密已不可用。',
                    default=>'无法核对原订单及卡密。',
                };
            } else {
                try {
                    xgpSmtpSend($cfg,$to,$msg['subject'],$msg['body'],$msg['html']);
                    $state='sent';$error='';
                } catch(XgpMailUncertain $e) {
                    $state='uncertain';$error='发送结果不明，先核对收件箱，不自动重发。';
                } catch(Throwable $e) {
                    $error='SMTP 未投递，请检查服务器、授权码与邮箱。';
                }
            }
        } catch(Throwable $e) { /* Never expose the SMTP response, address, code or credentials. */ }
        xgpMailSql($db,"UPDATE $t SET status=?,error=?,touched=? WHERE job=? AND status='sending'",[$state,$error,time(),$job]);
    }
    xgpMailMaintenance($db);
    return $count;
}

// Only queue during the existing card-issuance transaction, so a rollback
// also rolls back the mail. Delivery cannot turn a paid order back into unpaid.
function xgpMailIssued($db,string $no): void {
    if (!xgpMailStored($db)) return;
    $owner=xgpMailTable($db,'orders');$t=xgpMailTable($db,'jobs');
    $job=hash('sha256','card:'.$no);$now=time();
    $created=xgpMailSql($db,"INSERT INTO $t(job,kind,ref,buyer,status,created_at,touched)
        SELECT ?,'card',order_no,buyer,'queued',?,? FROM $owner WHERE order_no=?",[$job,$now,$now,$no]);
    if ($created->rowCount()) $GLOBALS['xgp_mail_commit'][spl_object_id($db)][$job]=true;
}
function xgpMailSchedule($db,string $job):void {
    $send=static function()use($db,$job):void {
        try{if(!$db->getPdo()->inTransaction()) xgpMailDrain($db,1,$job);}
        catch(Throwable $e){error_log('Mail delivery pending; review the mail queue.');}
    };
    if (PHP_SAPI==='cli') { $send(); return; }
    register_shutdown_function(static function()use($send):void{
        if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
        if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();
        $send();
    });
}
function xgpMailAfterCommit($db):void {
    $id=spl_object_id($db);
    $jobs=$GLOBALS['xgp_mail_commit'][$id]??[];
    unset($GLOBALS['xgp_mail_commit'][$id]);
    foreach(array_keys($jobs) as $job) xgpMailSchedule($db,$job);
    xgpAffMailFlush($db);
}

