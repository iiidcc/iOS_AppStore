<?php
declare(strict_types=1);

require_once __DIR__.'/xgp-card-meta.php';
require_once __DIR__.'/class.cardkey.php';

// Shared evidence for lookup, bulk notifications and delivery. Never infer
// ownership from an IP, UDID, email input or a recycled numeric card ID.
function xgpClaimMailSource($db): string
{
    if (!xgpCardMetaTableExists($db,'card_keys')) return '';
    $parts=[];
    if (xgpCardMetaTableExists($db,'xgp_card_claims')) {
        $claims=$db->getTable('xgp_card_claims');
        $parts[]="SELECT card_id,card_hash,buyer,device_id,claimed_at,NULL AS plan_name,'claim' AS origin FROM $claims";
    }
    if (xgpCardMetaTableExists($db,'xgp_card_grants')) {
        $grants=$db->getTable('xgp_card_grants');
        $parts[]="SELECT card_id,card_hash,buyer,NULL AS device_id,issued_at AS claimed_at,plan_name,'grant' AS origin FROM $grants";
    }
    if (!$parts) return '';
    $source=implode(' UNION ALL ',$parts);
    $cards=$db->getTable('card_keys');
    $digest='SHA2(c.card_key,256)';
    if (xgpMailSqlite($db)) {
        static $registered;
        $registered??=new WeakMap();
        $p=$db->getPdo();
        if (!isset($registered[$p])) {
            $p->sqliteCreateFunction('claim_key_digest',static fn($s)=>hash('sha256',(string)$s),1);
            $registered[$p]=true;
        }
        $digest='claim_key_digest(c.card_key)';
    }
    return "($source) q JOIN $cards c ON c.id=q.card_id AND q.card_hash=$digest";
}

// This short queue reference is a locator, not authorization. Every consumer
// also checks the current owner and live card. No card is copied to mail_jobs.
function xgpClaimMailRef(int $id,string $hash,string $buyer,string $date,string $kind='claim'): string
{
    return sprintf('%08x',$id).substr(hash('sha256',"$kind:$id:$hash:$buyer:$date"),0,24);
}

function xgpClaimMailRows($db,string $buyer,?string $ref,int $offset=0,bool $lock=false,bool $grantDelivery=false): array
{
    if ($ref!==null && !preg_match('/\A[0-9a-f]{32}\z/',$ref)) return [];
    $from=xgpClaimMailSource($db);
    if (!$from) return [];
    $users=xgpMailTable($db,'buyers');
    $devices=$db->getTable('devices');
    $name="''";
    if (xgpCardMetaTableExists($db,'card_key_batch_items') && xgpCardMetaTableExists($db,'card_key_batches')) {
        $items=$db->getTable('card_key_batch_items');
        $batches=$db->getTable('card_key_batches');
        $name="(SELECT a.batch_name FROM $items i JOIN $batches a ON a.id=i.batch_id
            WHERE i.card_key=c.card_key AND i.status=1 AND i.claim_time=q.claimed_at
            ORDER BY i.id DESC LIMIT 1)";
    }
    $args=[$buyer];
    $filter='';
    if ($ref!==null) {
        $filter=' AND q.card_id=?';
        $args[]=(int)hexdec(substr($ref,0,8));
    }
    $suffix=$lock && !xgpMailSqlite($db)?' FOR UPDATE':'';
    // Only a grant delivery to its recorded destination may precede OTP.
    // Public retrieval and public resend always require a verified buyer.
    $ownership=$grantDelivery && $ref!==null?"q.origin='grant'":"u.verified_at>0";
    $sql="SELECT q.card_id,q.card_hash,COALESCE(q.device_id,c.bind_device_id) AS device_id,q.claimed_at,q.origin,q.plan_name,c.card_key,c.card_type,c.expire_days,
        c.status,c.use_time,COALESCE(d.expire_time,c.expire_time) AS expires,d.status AS device_status,$name AS activity
        FROM $from JOIN $users u ON u.buyer=q.buyer AND $ownership
        LEFT JOIN $devices d ON d.device_id=c.bind_device_id AND d.card_key=c.card_key
        WHERE q.buyer=? AND q.claimed_at IS NOT NULL $filter
        ORDER BY q.claimed_at DESC,q.card_id DESC LIMIT 10 OFFSET $offset$suffix";
    $result=[];
    foreach (xgpMailSql($db,$sql,$args) as $r) {
        $key=xgpClaimMailRef((int)$r['card_id'],$r['card_hash'],$buyer,$r['claimed_at'],$r['origin']);
        if ($ref!==null && !hash_equals($ref,$key)) continue;
        $grant=$r['origin']==='grant';
        $type=(int)$r['card_type'];
        $days=(int)$r['expire_days'];
        $blocked=(int)$r['status']===2;
        $activated=(int)$r['status']===1 || $r['use_time']!==null || $r['device_status']!==null;
        $expired=(int)$r['device_status']===2 || ($r['expires'] && $r['expires']<=date('Y-m-d H:i:s'));
        $udid=(string)$r['device_id'];
        $result[]=[
            'ref'=>$key,'origin'=>$r['origin'],'plan'=>$r['plan_name'],
            'name'=>$grant?'手动发卡 · '.$r['plan_name']:(trim((string)$r['activity'])?:'活动领取'),
            'card'=>$blocked?'':$r['card_key'],
            'type'=>match($type){4=>'永久卡',5=>'自定义卡',default=>CardKey::getTypeName($type)},
            'term'=>$type===4 || $days===0?'永久':$days.' 天',
            'device'=>strlen($udid)>9?substr($udid,0,4).'…'.substr($udid,-4):($grant?'':'未记录'),
            'time'=>$r['claimed_at'],'status'=>$blocked?'已禁用':(!$activated?'待激活':($expired?'已过期':'已激活')),
            'resend'=>!$blocked && (!$grant || !$expired),
        ];
    }
    return $result;
}

function xgpClaimMailList($db,int $page=1): array
{
    $buyer=xgpMailBuyer();
    $from=xgpClaimMailSource($db);
    $users=xgpMailTable($db,'buyers');
    $total=$from?(int)xgpMailSql($db,"SELECT COUNT(*) FROM $from JOIN $users u ON u.buyer=q.buyer
        WHERE q.buyer=? AND u.verified_at>0 AND q.claimed_at IS NOT NULL",[$buyer])->fetchColumn():0;
    $pages=max(1,(int)ceil($total/10));
    $page=min($pages,max(1,$page));
    $items=$total?xgpClaimMailRows($db,$buyer,null,($page-1)*10):[];
    if ($items && !xgpMailCheckoutReady($db)) {
        foreach ($items as &$row) $row['resend']=false;
        unset($row);
    }
    return compact('items','total','page','pages');
}

function xgpClaimMailMessage($db,string $buyer,string $ref,string $to,array $brand,string $kind='claim'): ?array
{
    if (!hash_equals($buyer,xgpMailHash($to)) || !xgpMailCheckoutReady($db)) return null;
    $r=xgpClaimMailRows($db,$buyer,$ref,0,false,$kind==='grant')[0]??null;
    if (!$r || !$r['resend'] || $r['origin']!==$kind) return null;
    if ($kind==='grant') return xgpGrantTemplateMessage($db,$brand+[
        'email'=>$to,'card'=>$r['card'],'plan'=>$r['plan'],'term'=>$r['term'],'issued_at'=>$r['time'],
        'activate_url'=>!empty($brand['url'])?rtrim($brand['url'],'/').'/#activate':'',
    ]);
    return xgpClaimTemplateMessage($db,$brand+[
        'card'=>$r['card'],'activity'=>$r['name'],'type'=>$r['type'],'term'=>$r['term'],
        'device'=>$r['device'],'claimed_at'=>$r['time'],
        'activate_url'=>!empty($brand['url'])?rtrim($brand['url'],'/').'/#activate':'',
    ]);
}

// The worker starts after commit. The queue stores neither card nor address.
function xgpClaimMailEnqueue($db,string $ref,string $buyer,string $kind='claim'): string
{
    if (!$db->getPdo()->inTransaction() || !in_array($kind,['claim','grant'],true)) {
        throw new LogicException('请在对应的发卡事务内入队。');
    }
    $jobs=xgpMailTable($db,'jobs');
    $job=hash('sha256',$kind.':'.$ref);
    $now=time();
    xgpMailSql($db,"INSERT INTO $jobs(job,kind,ref,buyer,status,created_at,touched)
        VALUES (?,?,?,?,'queued',?,?)",[$job,$kind,$ref,$buyer,$now,$now]);
    return $job;
}

// Caller owns the card lock. Both admin and self-service resends must reuse
// the original job and the same cooldown, including after SMTP failures.
function xgpClaimMailRequeue($db,string $buyer,string $ref,string $kind): string
{
    if (!$db->getPdo()->inTransaction()) throw new LogicException('请在补发事务内入队。');
    $jobs=xgpMailTable($db,'jobs');
    $job=hash('sha256',$kind.':'.$ref);
    $lock=xgpMailSqlite($db)?'':' FOR UPDATE';
    if (!xgpMailSql($db,"SELECT job FROM $jobs WHERE job=?$lock",[$job])->fetchColumn()) {
        return xgpClaimMailEnqueue($db,$ref,$buyer,$kind);
    }
    $now=time();
    if (!xgpMailSql($db,"UPDATE $jobs SET status='queued',touched=?,error=''
            WHERE job=? AND kind=? AND ref=? AND buyer=? AND touched<=?
            AND status IN ('failed','sent','uncertain','skipped')",
            [$now,$job,$kind,$ref,$buyer,$now-60])->rowCount()) {
        throw new InvalidArgumentException('邮件正在处理或刚刚发送，请间隔一分钟后再试。');
    }
    return $job;
}

function xgpClaimMailResend($db,string $ref): void
{
    $buyer=xgpMailBuyer();
    xgpMailRate($db,'claim-resend:'.$buyer,600,6);
    $p=$db->getPdo();
    $p->beginTransaction();
    try {
        if (!xgpMailCheckoutReady($db,true)) throw new InvalidArgumentException('邮件服务暂不可用。');
        $record=xgpClaimMailRows($db,$buyer,$ref,0,true)[0]??null;
        if (!$record || !$record['resend']) throw new InvalidArgumentException('暂无可补发的领取记录。');
        $job=xgpClaimMailRequeue($db,$buyer,$ref,$record['origin']);
        $p->commit();
    } catch (Throwable $e) {
        if ($p->inTransaction()) $p->rollBack();
        throw $e;
    }
    xgpMailSchedule($db,$job);
}
