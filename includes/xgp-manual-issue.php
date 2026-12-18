<?php
declare(strict_types=1);

require_once __DIR__.'/xgp-card-admin.php';
require_once __DIR__.'/xgp-orders.php';

// Read the same plan catalog, not the public sale switch. A hidden plan
// may be deliberately granted by an administrator without putting it on sale.
function xgpManualPlans($db): array
{
    if (!xgpCardMetaTableExists($db,'xgp_pay_plans')) return [];
    $list=[];
    foreach (xgpPayPlans($db,false) as $plan) {
        $list[]=['id'=>$plan['id'],'name'=>$plan['name'],'days'=>$plan['days'],
            'enabled'=>$plan['enabled'],'revision'=>xgpPayPlanRevision($plan)];
    }
    return $list;
}

function xgpManualReady($db,bool $lock=false): bool
{
    return xgpMailCheckoutReady($db,$lock) && xgpCardMetaTableExists($db,'xgp_mail_buyers')
        && xgpCardMetaTableExists($db,'xgp_mail_jobs');
}

function xgpManualNumber($value,int $minimum): int
{
    if ((!is_int($value) && !is_string($value)) || !preg_match('/\A(?:0|[1-9][0-9]{0,9})\z/',(string)$value)
        || $value<$minimum || $value>4294967295) throw new InvalidArgumentException('请选择有效的记录。');
    return (int)$value;
}

// A single commit creates a pending key, its assignment and one outbox job.
// No payment, inventory claim, verification, expiry or device is synthesized.
function xgpManualIssue($db,array $input): string
{
    $request=$input['request_id']??null;
    if (($input['confirmed']??null)!=='yes' || !is_string($request) || !preg_match('/\A[a-f0-9]{32}\z/',$request)) {
        throw new InvalidArgumentException('请重新核对邮箱和授权套餐。');
    }
    $email=xgpSmtpNormalizeEmail(is_string($input['email']??null)?$input['email']:'');
    $buyer=xgpMailHash($email);
    $planId=xgpManualNumber($input['plan_id']??null,1);
    $group=xgpManualNumber($input['group_id']??0,0);
    $note=$input['note']??'';
    if (!is_string($note) || !preg_match('/\A[^\x00-\x1f\x7f]{0,255}\z/u',$note)) {
        throw new InvalidArgumentException('备注限 255 字，不能包含控制字符。');
    }
    $p=$db->getPdo();
    xgpCardMetaEnsure($db);
    $plans=$db->getTable('xgp_pay_plans');
    $cards=$db->getTable('card_keys');
    $grants=$db->getTable('xgp_card_grants');
    $meta=$db->getTable('xgp_card_meta');
    $lock=xgpMailSqlite($db)?'':' FOR UPDATE';
    $p->beginTransaction();
    try {
        if (!xgpManualReady($db,true)) throw new InvalidArgumentException('请先启用邮件服务。未发卡。');
        if (xgpMailSql($db,"SELECT 1 FROM $grants WHERE request_id=?$lock",[$request])->fetchColumn()) {
            throw new InvalidArgumentException('已处理本次请求，请查看手动发卡记录，无需重复提交。');
        }
        $plan=xgpPaySql($db,"SELECT * FROM $plans WHERE id=?$lock",[$planId])->fetch(PDO::FETCH_ASSOC);
        if (!$plan || !is_string($input['revision']??null) || !hash_equals(xgpPayPlanRevision($plan),$input['revision'])
            || $plan['days']<0 || $plan['days']>36500 || trim($plan['name'])==='') {
            throw new InvalidArgumentException('套餐已变化或不可用，请刷新后重新核对。');
        }
        if ($group) xgpCardLockGroup($db,$group);
        xgpCardEmailDestination($db,$email,$buyer);
        $days=(int)$plan['days'];
        $type=CardKey::typeForPlanDays($days);
        $key='MNL'.strtoupper(bin2hex(random_bytes(14)));
        $hash=hash('sha256',$key);
        $time=date('Y-m-d H:i:s');
        xgpMailSql($db,"INSERT INTO $cards(card_key,card_type,status,expire_days,create_time,remark)
            VALUES(?,?,0,?,?,'')",[$key,$type,$days?:36500,$time]);
        $id=(int)$p->lastInsertId();
        if (!$id) throw new RuntimeException('未能建立卡密。');
        xgpMailSql($db,"INSERT INTO $grants(card_id,card_hash,buyer,plan_id,plan_name,issued_at,request_id)
            VALUES(?,?,?,?,?,?,?)",[$id,$hash,$buyer,$planId,$plan['name'],$time,$request]);
        xgpMailSql($db,"INSERT INTO $meta(card_id,card_hash,group_id,note) VALUES(?,?,?,?)",
            [$id,$hash,$group,trim($note)]);
        $ref=xgpClaimMailRef($id,$hash,$buyer,$time,'grant');
        $job=xgpClaimMailEnqueue($db,$ref,$buyer,'grant');
        $p->commit();
    } catch (Throwable $e) {
        if ($p->inTransaction()) $p->rollBack();
        throw $e;
    }
    xgpMailSchedule($db,$job);
    return '手动发卡成功，邮件已加入发信队列。未收到时请补发原卡，不要重新发卡。';
}

function xgpManualAdminResend($db,array $input): string
{
    $id=xgpManualNumber($input['card_id']??null,1);
    if (($input['confirmed']??null)!=='yes' || !is_string($input['version']??null)) {
        throw new InvalidArgumentException('请核对收件邮箱后再补发。');
    }
    $admin=new XgpCardAdmin($db);
    $p=$db->getPdo();
    $p->beginTransaction();
    try {
        if (!xgpManualReady($db,true)) throw new InvalidArgumentException('请先启用邮件服务。');
        $row=$admin->lockedGrant($id,$input['version']);
        // Recipient is always the current owner; never accept an address from the form.
        $buyer=$row['grant_buyer'];
        xgpMailAddress($db,$buyer);
        $job=xgpClaimMailRequeue($db,$buyer,xgpGrantRef($row),'grant');
        $p->commit();
    } catch (Throwable $e) {
        if ($p->inTransaction()) $p->rollBack();
        throw $e;
    }
    xgpMailSchedule($db,$job);
    return '原卡密已加入补发队列，未生成新卡。';
}
