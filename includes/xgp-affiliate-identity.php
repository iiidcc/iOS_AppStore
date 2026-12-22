<?php
declare(strict_types=1);
require_once __DIR__.'/xgp-affiliate.php';
function xgpAffEmailBegin($db):void {
    $email=xgpMailVerified();
    if($email==='')throw new XgpAffiliateInput('请先验证原邮箱。');
    $row=xgpAffSql($db,'SELECT customer_id FROM '.xgpAffTable($db,'emails').' WHERE email_hash=?',[xgpMailHash($email)])->fetchColumn();
    if(!$row)throw new XgpAffiliateInput('该邮箱尚无客户档案，无需改绑。');
    $_SESSION['xgp_aff_email_change']=['id'=>$row,'old'=>xgpMailHash($email),'until'=>time()+600];
    xgpMailLogout();
}
function xgpAffEmailFinish($db):void {
    $proof=$_SESSION['xgp_aff_email_change']??[];$email=xgpMailVerified();
    if(($proof['until']??0)<=time()||$email===''){unset($_SESSION['xgp_aff_email_change']);throw new XgpAffiliateInput('改绑已超时，请重新验证原邮箱。');}
    $hash=xgpMailHash($email);
    xgpAffTx($db,function()use($db,$proof,$email,$hash){
        xgpAffSettings($db,true);$e=xgpAffTable($db,'emails');$c=xgpAffTable($db,'customers');
        $owner=xgpAffSql($db,"SELECT customer_id FROM $e WHERE email_hash=?".xgpAffLock($db),[$proof['old']])->fetchColumn();
        if($owner!==$proof['id'])throw new XgpAffiliateInput('原邮箱归属已变化，请联系站长。');
        if($hash!==$proof['old']) {
            if(xgpAffSql($db,"SELECT 1 FROM $e WHERE email_hash=?",[$hash])->fetchColumn()||xgpAffSql($db,'SELECT 1 FROM '.xgpAffTable($db,'legacy').' WHERE email_hash=?',[$hash])->fetchColumn())throw new XgpAffiliateInput('新邮箱已有客户或历史记录，请联系站长核对身份，不能自动合并。');
            $legacy=xgpAffSql($db,'SELECT 1 FROM '.xgpMailTable($db,'orders').' m JOIN '.$db->getTable('xgp_pay_orders').' p ON p.order_no=m.order_no WHERE m.buyer=? AND p.sandbox=0 AND p.plan_id>0 AND p.paid_at IS NOT NULL LIMIT 1',[$hash])->fetchColumn();
            if($legacy)throw new XgpAffiliateInput('新邮箱已有历史付款记录，请联系站长核对身份。');
            xgpAffSql($db,"INSERT INTO $e (email_hash,customer_id,verified_at) VALUES (?,?,?)",[$hash,$owner,time()]);
            xgpAffSql($db,"DELETE FROM $e WHERE email_hash=?",[$proof['old']]);
            xgpAffInsertIgnore($db,xgpAffTable($db,'legacy'),'email_hash,noted_at','?,?',[$proof['old'],time()]);
        }
        xgpAffSql($db,"UPDATE $c SET current_email=?,changed_at=? WHERE id=?",[xgpMailSeal('aff-customer:'.$owner,$email),time(),$owner]);
        xgpAffAudit($db,'customer:'.$owner,'email_change',$owner,['before_hash'=>$proof['old'],'after_hash'=>$hash,'verified_both'=>true]);
    });
    unset($_SESSION['xgp_aff_email_change']);
}
