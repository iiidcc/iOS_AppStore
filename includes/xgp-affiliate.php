<?php
declare(strict_types=1);
// Financial records deliberately have no cascading dependency on cards or payment retention.
require_once __DIR__.'/xgp-mail.php';
require_once __DIR__.'/xgp-affiliate-schema.php';

final class XgpAffiliateInput extends InvalidArgumentException {}
function xgpAffTable($db,string $name):string {return $db->getTable('xgp_aff_'.$name);}
function xgpAffSql($db,string $sql,array $args=[]):PDOStatement {return xgpMailSql($db,$sql,$args);}
function xgpAffLock($db):string {return xgpMailSqlite($db)?'':' FOR UPDATE';}
function xgpAffTx($db,callable $fn):mixed {
    $p=$db->getPdo();
    if ($p->inTransaction()) throw new LogicException('分佣操作需要独立事务。');
    $p->beginTransaction();
    try {$v=$fn();$p->commit();xgpAffMailFlush($db);return $v;} catch(Throwable $e) {if($p->inTransaction())$p->rollBack();throw $e;}
}
function xgpAffInsertIgnore($db,string $table,string $columns,string $values,array $args):void {
    xgpAffSql($db,(xgpMailSqlite($db)?'INSERT OR IGNORE':'INSERT IGNORE')." INTO $table ($columns) VALUES ($values)",$args);
}
function xgpAffEnsure($db):void {
    if($db->getPdo()->inTransaction()) throw new LogicException('分佣结构须在事务外初始化。');
    static $ready=null;
    $ready??=new WeakMap();
    if(isset($ready[$db->getPdo()]))return;
    $ascii=xgpMailSqlite($db)?'':' CHARACTER SET ascii COLLATE ascii_bin';
    $end=xgpMailSqlite($db)?'':' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
    $loginCharset=xgpMailSqlite($db)?'':' CHARACTER SET utf8mb4 COLLATE utf8mb4_bin';
    $tables=[
        'contacts'=>"id CHAR(32)$ascii PRIMARY KEY, address TEXT NOT NULL, preferences TEXT NULL",
        'settings'=>'id INT PRIMARY KEY, body TEXT NOT NULL',
        'agents'=>"id CHAR(32)$ascii PRIMARY KEY, code VARCHAR(32)$ascii NOT NULL UNIQUE, label VARCHAR(80) NOT NULL, login VARCHAR(64)$loginCharset NOT NULL UNIQUE, pass_hash VARCHAR(255) NOT NULL, state VARCHAR(12) NOT NULL, revision INT NOT NULL, email_hash CHAR(64)$ascii NOT NULL, self_allowed INT NOT NULL DEFAULT 0, created_at BIGINT NOT NULL",
        'customers'=>"id CHAR(32)$ascii PRIMARY KEY, current_email TEXT NOT NULL, agent_id CHAR(32)$ascii NOT NULL DEFAULT '', bound_order CHAR(32)$ascii NOT NULL DEFAULT '', paid_once INT NOT NULL DEFAULT 0, changed_at BIGINT NOT NULL",
        'emails'=>"email_hash CHAR(64)$ascii PRIMARY KEY, customer_id CHAR(32)$ascii NOT NULL, verified_at BIGINT NOT NULL",
        'legacy'=>"email_hash CHAR(64)$ascii PRIMARY KEY, noted_at BIGINT NOT NULL",
        'rules'=>"agent_id CHAR(32)$ascii NOT NULL, plan_id INT NOT NULL, enabled INT NOT NULL, mode VARCHAR(8) NOT NULL, value INT NOT NULL, PRIMARY KEY(agent_id,plan_id)",
        'orders'=>"order_no CHAR(32)$ascii PRIMARY KEY, customer_id CHAR(32)$ascii NOT NULL, payer_email TEXT NOT NULL, agent_id CHAR(32)$ascii NOT NULL, plan_id INT NOT NULL, product VARCHAR(60) NOT NULL, mode VARCHAR(8) NOT NULL, rule_value INT NOT NULL, settle_days INT NOT NULL, quantity INT NOT NULL, state VARCHAR(12) NOT NULL, paid_cents INT NOT NULL DEFAULT 0, commission INT NOT NULL DEFAULT 0, refunded INT NOT NULL DEFAULT 0, reversed INT NOT NULL DEFAULT 0, paid_at BIGINT NOT NULL DEFAULT 0, ready_at BIGINT NOT NULL DEFAULT 0, card_id INT NOT NULL DEFAULT 0, card_hash CHAR(64)$ascii NOT NULL DEFAULT '', created_at BIGINT NOT NULL",
        'refunds'=>"ref VARCHAR(80)$ascii PRIMARY KEY, order_no CHAR(32)$ascii NOT NULL, cents INT NOT NULL, reversed INT NOT NULL, created_at BIGINT NOT NULL",
        'withdrawals'=>"id CHAR(32)$ascii PRIMARY KEY, agent_id CHAR(32)$ascii NOT NULL, request_key CHAR(32)$ascii NOT NULL UNIQUE, cents INT NOT NULL, state VARCHAR(12) NOT NULL, destination TEXT NOT NULL, transfer_ref VARCHAR(120)$ascii NULL UNIQUE, created_at BIGINT NOT NULL, changed_at BIGINT NOT NULL",
        'audit'=>"id CHAR(32)$ascii PRIMARY KEY, actor VARCHAR(100) NOT NULL, action VARCHAR(40) NOT NULL, ref VARCHAR(100) NOT NULL, detail TEXT NOT NULL, created_at BIGINT NOT NULL",
        'limits'=>"bucket CHAR(64)$ascii PRIMARY KEY, slot BIGINT NOT NULL, hits INT NOT NULL",
        'order_emails'=>"id CHAR(32)$ascii PRIMARY KEY, email_hash CHAR(64)$ascii NOT NULL",
        'payouts'=>"id CHAR(32)$ascii PRIMARY KEY, channel VARCHAR(8) NOT NULL, name_hash CHAR(64)$ascii NOT NULL, account_hash CHAR(64)$ascii NOT NULL, image MEDIUMTEXT NOT NULL"
    ];
    foreach($tables as $part=>$columns) {
        $t=xgpAffTable($db,$part);
        $db->getPdo()->exec("CREATE TABLE IF NOT EXISTS $t ($columns)$end");
        // Explicit column projection also detects incomplete, incompatible old structures.
        preg_match_all('/(?:^|, )([a-z_]+) (?:CHAR|VARCHAR|INT|BIGINT|TEXT|MEDIUMTEXT)/',$columns,$m);
        $db->getPdo()->query('SELECT '.implode(',',$m[1])." FROM $t WHERE 1=0");
        xgpAffCheckSchema($db,$part,$columns);
        if(!xgpMailSqlite($db)) {
            $s=xgpAffSql($db,'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?',[$t])->fetchColumn();
            if(strtoupper((string)$s)!=='INNODB') throw new RuntimeException('分佣表必须使用 InnoDB。');
        }
    }
    xgpAffIndexes($db);
    xgpAffInsertIgnore($db,xgpAffTable($db,'settings'),'id,body','1,?',[
        json_encode(['enabled'=>0,'codes'=>0,'login'=>0,'withdraw'=>0,'days'=>7,'minimum'=>10000],JSON_THROW_ON_ERROR)
    ]);
    xgpAffIndexEmails($db);
    $ready[$db->getPdo()]=true;
}
function xgpAffSettings($db,bool $lock=false):array {
    $v=xgpAffSql($db,'SELECT body FROM '.xgpAffTable($db,'settings').' WHERE id=1'.($lock?xgpAffLock($db):''))->fetchColumn();
    if($v===false)throw new RuntimeException('分佣设置未初始化。');
    $cfg=json_decode($v,true,8,JSON_THROW_ON_ERROR);
    if(!is_array($cfg))throw new RuntimeException('分佣设置无效。');
    $cfg+=['payout_alipay'=>1,'payout_wechat'=>0];
    foreach(['enabled','codes','login','withdraw','payout_alipay','payout_wechat'] as $key)if(!in_array($cfg[$key]??null,[0,1],true))throw new RuntimeException('分佣开关无效。');
    foreach(['days'=>3650,'minimum'=>99999999] as $key=>$max)if(!is_int($cfg[$key]??null)||$cfg[$key]<0||$cfg[$key]>$max)throw new RuntimeException('分佣结算设置无效。');
    return $cfg;
}
// Keep the saved preference when the master switch is paused, but never
// accept a code unless both switches are on at the time of purchase.
function xgpAffCodesEnabled(array $cfg):bool {
    return !empty($cfg['enabled']) && !empty($cfg['codes']);
}
function xgpAffAudit($db,string $actor,string $action,string $ref,array $detail=[],bool $deferMail=true):string {
    $event=bin2hex(random_bytes(16));
    xgpAffSql($db,'INSERT INTO '.xgpAffTable($db,'audit').' (id,actor,action,ref,detail,created_at) VALUES (?,?,?,?,?,?)',
        [$event,$actor,$action,$ref,json_encode($detail,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),time()]);
    $review=$action==='commission'&&($detail['state']??'')==='review';
    if($deferMail&&($review||(!empty($detail['agent'])&&(isset(XGP_AFF_MAIL_EVENTS[$action])||isset(XGP_AFF_ADMIN_EVENTS[$action]))))){
        $GLOBALS['xgp_aff_mail'][spl_object_id($db)][$event]=$action;
    }
    return $event;
}
function xgpAffCode(string $code):string {
    $code=strtoupper(trim($code));
    if(!preg_match('/\A[A-Z0-9]{4,32}\z/',$code))throw new XgpAffiliateInput('推广码应为 4 至 32 位字母或数字。');
    return $code;
}
function xgpAffAgentByCode($db,string $code):?array {
    $r=xgpAffSql($db,'SELECT * FROM '.xgpAffTable($db,'agents')." WHERE code=? AND state='active'",[xgpAffCode($code)])->fetch(PDO::FETCH_ASSOC);
    return $r?:null;
}
function xgpAffCapture($db):void {
    if(session_status()!==PHP_SESSION_ACTIVE)throw new LogicException('推广链接需要活动会话。');
    $cfg=xgpAffSettings($db);
    if(!$cfg['enabled'])return;
    $prior=$_SESSION['xgp_aff_link']??[];
    if(!isset($prior['until'])&&is_string($_COOKIE['xgp_aff_touch']??null)&&strlen($_COOKIE['xgp_aff_touch'])<1024) {
        try {$prior=json_decode(xgpMailOpen('aff-first-touch',$_COOKIE['xgp_aff_touch']),true,4,JSON_THROW_ON_ERROR);}
        catch(Throwable $e){$prior=[];}
    }
    if(is_array($prior)&&is_string($prior['id']??null)&&preg_match('/\A[0-9a-f]{32}\z/',$prior['id'])&&is_int($prior['until']??null)&&$prior['until']>time()&&$prior['until']<=time()+2592000){
        // A purged ID never becomes the new owner's. Only a fresh link may replace that stale touch.
        if(!isset($_GET['ref'])||xgpAffSql($db,'SELECT 1 FROM '.xgpAffTable($db,'agents').' WHERE id=?',[$prior['id']])->fetchColumn()){
            $_SESSION['xgp_aff_link']=$prior;return;
        }
    }
    unset($_SESSION['xgp_aff_link']);
    if(!isset($_GET['ref'])||!is_string($_GET['ref']))return;
    try {$a=xgpAffAgentByCode($db,$_GET['ref']);}catch(XgpAffiliateInput $e){return;}
    if($a) {
        $touch=['id'=>$a['id'],'until'=>time()+2592000];
        $_SESSION['xgp_aff_link']=$touch;
        $path=rtrim(str_replace('\\','/',dirname($_SERVER['SCRIPT_NAME']??'/buy.php')),'/').'/';
        setcookie('xgp_aff_touch',xgpMailSeal('aff-first-touch',json_encode($touch,JSON_THROW_ON_ERROR)),['expires'=>$touch['until'],'path'=>$path,'secure'=>true,'httponly'=>true,'samesite'=>'Lax']);
    }
}
function xgpAffCustomer($db,string $email):array {
    if($email===''||$email!==xgpMailVerified()||!$db->getPdo()->inTransaction())throw new XgpAffiliateInput('请重新验证邮箱。');
    $h=xgpMailHash($email);$e=xgpAffTable($db,'emails');$c=xgpAffTable($db,'customers');
    // The unique mailbox row serializes simultaneous first checkouts without using a mutable mailbox hash as customer ID.
    $id=bin2hex(random_bytes(16));
    xgpAffInsertIgnore($db,$e,'email_hash,customer_id,verified_at','?,?,?',[$h,$id,time()]);
    $id=(string)xgpAffSql($db,"SELECT customer_id FROM $e WHERE email_hash=?".xgpAffLock($db),[$h])->fetchColumn();
    xgpAffInsertIgnore($db,$c,'id,current_email,changed_at','?,?,?',[$id,xgpMailSeal('aff-customer:'.$id,$email),time()]);
    return xgpAffSql($db,"SELECT * FROM $c WHERE id=?".xgpAffLock($db),[$id])->fetch(PDO::FETCH_ASSOC);
}
function xgpAffRule($db,string $agent,int $plan):array {
    foreach([[$agent,$plan],[$agent,0],['',$plan],['',0]] as [$a,$p]) {
        $r=xgpAffSql($db,'SELECT enabled,mode,value FROM '.xgpAffTable($db,'rules').' WHERE agent_id=? AND plan_id=?',[$a,$p])->fetch(PDO::FETCH_ASSOC);
        if($r)return $r;
    }
    return ['enabled'=>0,'mode'=>'percent','value'=>0];
}
function xgpAffPreserveLegacy($db,array $numbers):void {
    if(!$db->getPdo()->inTransaction())throw new LogicException('历史保护须与订单清理处于同一事务。');
    if(!$numbers)return;
    $in=implode(',',array_fill(0,count($numbers),'?'));
    $mail=xgpMailTable($db,'orders');$pay=$db->getTable('xgp_pay_orders');$aff=xgpAffTable($db,'orders');
    $hashes=xgpAffSql($db,"SELECT DISTINCT m.buyer FROM $mail m JOIN $pay p ON p.order_no=m.order_no WHERE p.order_no IN ($in) AND p.sandbox=0 AND p.plan_id>0 AND p.paid_at IS NOT NULL AND NOT EXISTS (SELECT 1 FROM $aff a WHERE a.order_no=p.order_no)",$numbers)->fetchAll(PDO::FETCH_COLUMN);
    foreach($hashes as $hash)xgpAffInsertIgnore($db,xgpAffTable($db,'legacy'),'email_hash,noted_at','?,?',[$hash,time()]);
}
function xgpAffFreeze($db,string $no,array $buyer):void {
    $cfg=xgpAffSettings($db,true);
    $supplied=array_key_exists('affiliate_code',$buyer);
    if($supplied&&!xgpAffCodesEnabled($cfg))throw new XgpAffiliateInput('推广码输入已关闭，请刷新页面。');
    $customer=xgpAffCustomer($db,$buyer['email']);$id=$customer['id'];$h=xgpMailHash($buyer['email']);
    // Existing recipient mappings only establish legacy protection, never historical payer ownership.
    $legacy=xgpAffSql($db,'SELECT 1 FROM '.xgpAffTable($db,'legacy').' WHERE email_hash=?',[$h])->fetchColumn();
    if(!$legacy) {
        $p=$db->getTable('xgp_pay_orders');$m=xgpMailTable($db,'orders');$a=xgpAffTable($db,'orders');
        $legacy=xgpAffSql($db,"SELECT 1 FROM $m m JOIN $p p ON p.order_no=m.order_no WHERE m.buyer=? AND p.sandbox=0 AND p.plan_id>0 AND p.paid_at IS NOT NULL AND NOT EXISTS (SELECT 1 FROM $a a WHERE a.order_no=p.order_no) LIMIT 1",[$h])->fetchColumn();
        if($legacy)xgpAffInsertIgnore($db,xgpAffTable($db,'legacy'),'email_hash,noted_at','?,?',[$h,time()]);
    }
    $agent=$customer['agent_id'];
    if(!$agent&&!$customer['paid_once']&&!$legacy&&$cfg['enabled']) {
        if($supplied&&trim((string)$buyer['affiliate_code'])!=='') {
            $a=xgpAffAgentByCode($db,(string)$buyer['affiliate_code']);
            if(!$a)throw new XgpAffiliateInput('推广码无效或已停用。');
            $agent=$a['id'];
        } elseif(($_SESSION['xgp_aff_link']['until']??0)>time())$agent=(string)$_SESSION['xgp_aff_link']['id'];
    }
    $a=$agent?xgpAffSql($db,'SELECT * FROM '.xgpAffTable($db,'agents')." WHERE id=? AND state='active'",[$agent])->fetch(PDO::FETCH_ASSOC):false;
    if(!$a&&$customer['agent_id']==='')$agent='';
    $order=xgpAffSql($db,'SELECT plan_id,name FROM '.$db->getTable('xgp_pay_orders').' WHERE order_no=?',[$no])->fetch(PDO::FETCH_ASSOC);
    $rule=$agent?xgpAffRule($db,$agent,(int)$order['plan_id']):['enabled'=>0,'mode'=>'percent','value'=>0];
    $eligible=$cfg['enabled']&&$rule['enabled']&&$a&&($a['self_allowed']||!hash_equals($a['email_hash'],$h));
    xgpAffSql($db,'INSERT INTO '.xgpAffTable($db,'orders').' (order_no,customer_id,payer_email,agent_id,plan_id,product,mode,rule_value,settle_days,quantity,state,created_at) VALUES (?,?,?,?,?,?,?,?,?,1,?,?)',
        [$no,$id,xgpMailSeal('aff-payer:'.$no,$buyer['email']),$agent,(int)$order['plan_id'],$order['name'],$rule['mode'],$eligible?(int)$rule['value']:0,(int)$cfg['days'],'created',time()]);
    xgpAffInsertIgnore($db,xgpAffTable($db,'order_emails'),'id,email_hash','?,?',[$no,$h]);
}
function xgpAffCommission(int $cents,string $mode,int $value,int $quantity=1):int {
    if($cents<0||$cents>99999999||$value<0||$value>99999999||$quantity<1||$quantity>10000||!in_array($mode,['percent','fixed'],true)||($mode==='percent'&&$value>10000))throw new InvalidArgumentException('佣金规则无效。');
    return min($cents,$mode==='fixed'?$value*$quantity:intdiv($cents*$value+5000,10000));
}
function xgpAffPaid($db,string $no,int $cents,int $cardId,string $cardHash):void {
    if(!$db->getPdo()->inTransaction())throw new LogicException('计佣必须与收款处于同一事务。');
    xgpAffSettings($db,true);
    $t=xgpAffTable($db,'orders');$c=xgpAffTable($db,'customers');
    $r=xgpAffSql($db,"SELECT * FROM $t WHERE order_no=?".xgpAffLock($db),[$no])->fetch(PDO::FETCH_ASSOC);
    if(!$r)return; // Pre-upgrade orders cannot invent attribution.
    if($r['state']!=='created')return;
    $u=xgpAffSql($db,"SELECT * FROM $c WHERE id=?".xgpAffLock($db),[$r['customer_id']])->fetch(PDO::FETCH_ASSOC);
    $state='earned';
    if(!$u['paid_once']) {
        xgpAffSql($db,"UPDATE $c SET paid_once=1,agent_id=?,bound_order=?,changed_at=? WHERE id=?",[$r['agent_id'],$no,time(),$u['id']]);
        xgpAffAudit($db,'payment','first_payment',$u['id'],['agent'=>$r['agent_id'],'order'=>$no]);
    } elseif($u['agent_id']!==$r['agent_id'])$state='review';
    $commission=xgpAffCommission($cents,$r['mode'],(int)$r['rule_value'],(int)$r['quantity']);
    xgpAffSql($db,"UPDATE $t SET state=?,paid_cents=?,commission=?,paid_at=?,ready_at=?,card_id=?,card_hash=? WHERE order_no=? AND state='created'",
        [$state,$cents,$commission,time(),time()+(int)$r['settle_days']*86400,$cardId,$cardHash,$no]);
    xgpAffAudit($db,'payment','commission',$no,['state'=>$state,'cents'=>$commission,'agent'=>$r['agent_id'],'paid'=>$cents]);
}
require_once __DIR__.'/xgp-affiliate-finance.php';
require_once __DIR__.'/xgp-affiliate-search.php';
require_once __DIR__.'/xgp-affiliate-payout.php';
