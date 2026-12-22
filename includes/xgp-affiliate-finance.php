<?php
declare(strict_types=1);
function xgpAffAgentLock($db,string $id):array {
    $a=xgpAffSql($db,'SELECT * FROM '.xgpAffTable($db,'agents').' WHERE id=?'.xgpAffLock($db),[$id])->fetch(PDO::FETCH_ASSOC);
    if(!$a)throw new XgpAffiliateInput('推广员不存在。');
    return $a;
}
function xgpAffBalance($db,string $id):array {
    $t=xgpAffTable($db,'orders');$w=xgpAffTable($db,'withdrawals');
    $r=xgpAffSql($db,"SELECT COUNT(*) orders,COALESCE(SUM(paid_cents),0) sales,COALESCE(SUM(refunded),0) refunds,COALESCE(SUM(CASE WHEN state='earned' AND ready_at<=? THEN commission-reversed ELSE 0 END),0) mature,COALESCE(SUM(CASE WHEN state='earned' AND ready_at>? THEN commission-reversed ELSE 0 END),0) pending FROM $t WHERE agent_id=? AND paid_at>0",[time(),time(),$id])->fetch(PDO::FETCH_ASSOC);
    $v=xgpAffSql($db,"SELECT COALESCE(SUM(CASE WHEN state IN ('requested','approved') THEN cents ELSE 0 END),0) frozen,COALESCE(SUM(CASE WHEN state='paid' THEN cents ELSE 0 END),0) paid FROM $w WHERE agent_id=?",[$id])->fetch(PDO::FETCH_ASSOC);
    foreach($r as &$n)$n=(int)$n;unset($n);foreach($v as &$n)$n=(int)$n;unset($n);
    $net=$r['mature']-$v['frozen']-$v['paid'];
    return $r+$v+['available'=>max(0,$net),'debt'=>max(0,-$net)];
}
function xgpAffReason(string $reason):string {
    $reason=trim($reason);
    if(strlen($reason)<3||strlen($reason)>1000)throw new XgpAffiliateInput('请填写具体原因（3 至 1000 字节）。');
    return $reason;
}
function xgpAffRefund($db,string $no,int $cents,string $ref,string $reason,string $actor):void {
    $reason=xgpAffReason($reason);
    if($cents<1||!preg_match('/\A[0-9A-Za-z_-]{1,80}\z/',$ref))throw new XgpAffiliateInput('退款金额或唯一流水无效。');
    xgpAffTx($db,function()use($db,$no,$cents,$ref,$reason,$actor){
        xgpAffSettings($db,true);
        $t=xgpAffTable($db,'orders');$f=xgpAffTable($db,'refunds');
        $r=xgpAffSql($db,"SELECT * FROM $t WHERE order_no=?".xgpAffLock($db),[$no])->fetch(PDO::FETCH_ASSOC);
        if(!$r||!$r['paid_at']||(int)$r['paid_cents']<1)throw new XgpAffiliateInput('没有可退款的已付款记录。');
        if($r['agent_id'])xgpAffAgentLock($db,$r['agent_id']);
        $old=xgpAffSql($db,"SELECT order_no,cents FROM $f WHERE ref=?",[$ref])->fetch(PDO::FETCH_ASSOC);
        if($old){if($old['order_no']!==$no||(int)$old['cents']!==$cents)throw new XgpAffiliateInput('退款流水已被其他操作使用。');return;}
        $total=(int)$r['refunded']+$cents;
        if($total>(int)$r['paid_cents'])throw new XgpAffiliateInput('累计退款不能超过实收。');
        $reversed=intdiv((int)$r['commission']*$total+intdiv((int)$r['paid_cents'],2),(int)$r['paid_cents']);
        $delta=$reversed-(int)$r['reversed'];
        xgpAffSql($db,"INSERT INTO $f (ref,order_no,cents,reversed,created_at) VALUES (?,?,?,?,?)",[$ref,$no,$cents,$delta,time()]);
        xgpAffSql($db,"UPDATE $t SET refunded=?,reversed=? WHERE order_no=?",[$total,$reversed,$no]);
        // Revoke only an automatically established first-payment binding, never a later administrator adjustment.
        $c=xgpAffTable($db,'customers');
        $u=xgpAffSql($db,"SELECT * FROM $c WHERE id=?".xgpAffLock($db),[$r['customer_id']])->fetch(PDO::FETCH_ASSOC);
        // The last refund may be on a repeat order. Manual adjustments clear
        // bound_order, and must never be undone by a subsequent refund.
        if($total===(int)$r['paid_cents'] && $u['bound_order']!=='') {
            $release=xgpAffSql($db,"SELECT 1 FROM $t first_sale
                WHERE first_sale.order_no=? AND first_sale.customer_id=? AND first_sale.paid_at>0
                  AND first_sale.paid_cents>0 AND first_sale.refunded=first_sale.paid_cents
                  AND NOT EXISTS (SELECT 1 FROM $t remaining WHERE remaining.customer_id=first_sale.customer_id
                                  AND remaining.paid_at>0 AND remaining.paid_cents>remaining.refunded)",
                [$u['bound_order'],$u['id']])->fetchColumn();
            if($release){
                xgpAffSql($db,"UPDATE $c SET agent_id='',bound_order='',paid_once=0,changed_at=? WHERE id=? AND bound_order=?",
                    [time(),$u['id'],$u['bound_order']]);
                xgpAffAudit($db,$actor,'refund_unbind',$u['id'],['before'=>$u['agent_id'],'after'=>'','first'=>$u['bound_order'],'last'=>$no]);
            }
        }
        xgpAffAudit($db,$actor,'refund',$no,['agent'=>$r['agent_id'],'ref'=>$ref,'cents'=>$cents,'reversed'=>$delta,'reason'=>$reason]);
    });
}
function xgpAffWithdraw($db,string $id,int $cents,string $destination,string $request,string $image=''):string {
    if($cents<1||strlen(trim($destination))<5||strlen($destination)>2000||!preg_match('/\A[0-9a-f]{32}\z/',$request))throw new XgpAffiliateInput('提现金额、收款资料或请求编号无效。');
    $meta=xgpAffPayoutDetails($destination);
    if($meta&&xgpAffPayoutDestination($meta['channel'],$meta['real_name'],$meta['account'],$image)!==$destination)throw new XgpAffiliateInput('收款资料快照不匹配。');
    if(!$meta&&$image!=='')throw new XgpAffiliateInput('收款码缺少渠道信息。');
    return xgpAffTx($db,function()use($db,$id,$cents,$destination,$request,$meta,$image){
        $cfg=xgpAffSettings($db,true);$a=xgpAffAgentLock($db,$id);$t=xgpAffTable($db,'withdrawals');
        $prior=xgpAffSql($db,"SELECT * FROM $t WHERE request_key=?",[$request])->fetch(PDO::FETCH_ASSOC);
        if($prior){if($prior['agent_id']!==$id||(int)$prior['cents']!==$cents||xgpMailOpen('aff-destination:'.$prior['id'],$prior['destination'])!==$destination)throw new XgpAffiliateInput('提现请求已处理，请刷新。');return $prior['id'];}
        if(!$cfg['withdraw']||$a['state']!=='active')throw new XgpAffiliateInput('当前暂停提现。');
        if($meta&&empty($cfg['payout_'.$meta['channel']]))throw new XgpAffiliateInput('所选提现渠道已关闭。');
        if($cents<(int)$cfg['minimum']||$cents>xgpAffBalance($db,$id)['available'])throw new XgpAffiliateInput('未达到最低提现额或可提现余额不足。');
        $key=bin2hex(random_bytes(16));
        xgpAffSql($db,"INSERT INTO $t (id,agent_id,request_key,cents,state,destination,created_at,changed_at) VALUES (?,?,?,?,'requested',?,?,?)",[$key,$id,$request,$cents,xgpMailSeal('aff-destination:'.$key,$destination),time(),time()]);
        if($meta)xgpAffSql($db,'INSERT INTO '.xgpAffTable($db,'payouts').' (id,channel,name_hash,account_hash,image) VALUES (?,?,?,?,?)',[$key,$meta['channel'],xgpMailHash('aff-name:'.$meta['real_name']),xgpMailHash('aff-account:'.$meta['account']),$image===''?'':xgpMailSeal('aff-receipt:'.$key,$image)]);
        xgpAffAudit($db,'affiliate:'.$id,'withdraw_request',$key,['agent'=>$id,'cents'=>$cents,'channel'=>$meta['channel']??'legacy']);return $key;
    });
}
function xgpAffWithdrawalAction($db,string $key,string $action,string $actor,string $reason,string $ref='',string $owner='',bool $shareReason=false):void {
    $reason=xgpAffReason($reason);
    xgpAffTx($db,function()use($db,$key,$action,$actor,$reason,$ref,$owner,$shareReason){
        xgpAffSettings($db,true);
        $t=xgpAffTable($db,'withdrawals');
        // Read identity, acquire the shared agent lock, then reread withdrawal under lock.
        $id=xgpAffSql($db,"SELECT agent_id FROM $t WHERE id=?",[$key])->fetchColumn();
        if(!$id||($owner!==''&&$owner!==$id))throw new XgpAffiliateInput('提现记录不存在。');
        xgpAffAgentLock($db,$id);
        $r=xgpAffSql($db,"SELECT * FROM $t WHERE id=?".xgpAffLock($db),[$key])->fetch(PDO::FETCH_ASSOC);
        $states=['approve'=>[['requested'],'approved'],'reject'=>[['requested','approved'],'rejected'],'cancel'=>[['requested'],'cancelled'],'pay'=>[['approved'],'paid']];
        if(!isset($states[$action])||!in_array($r['state'],$states[$action][0],true)||($owner!==''&&$action!=='cancel'))throw new XgpAffiliateInput('提现状态已变化或操作不允许。');
        if($action==='pay') {
            $cfg=xgpAffSettings($db);$b=xgpAffBalance($db,$id);
            if(!$cfg['withdraw']||$b['debt']>0)throw new XgpAffiliateInput('结算暂停或发生退款，需先核对余额。');
            if(!preg_match('/\A[0-9A-Za-z_-]{3,120}\z/',$ref))throw new XgpAffiliateInput('请填写唯一打款流水。');
        }
        xgpAffSql($db,"UPDATE $t SET state=?,transfer_ref=?,changed_at=? WHERE id=?",[$states[$action][1],$action==='pay'?$ref:null,time(),$key]);
        xgpAffAudit($db,$actor,'withdraw_'.$action,$key,['agent'=>$id,'cents'=>(int)$r['cents'],'from'=>$r['state'],'reason'=>$reason,'transfer'=>$ref,'share_reason'=>$action==='reject'&&$shareReason]);
    });
}
function xgpAffAdjust($db,string $customer,string $agent,string $reason,string $actor):void {
    $reason=xgpAffReason($reason);
    xgpAffTx($db,function()use($db,$customer,$agent,$reason,$actor){
        xgpAffSettings($db,true);
        $t=xgpAffTable($db,'customers');
        $r=xgpAffSql($db,"SELECT * FROM $t WHERE id=?".xgpAffLock($db),[$customer])->fetch(PDO::FETCH_ASSOC);
        if(!$r)throw new XgpAffiliateInput('客户不存在。');
        if($agent!==''&&xgpAffAgentLock($db,$agent)['state']!=='active')throw new XgpAffiliateInput('请选择有效推广员。');
        xgpAffSql($db,"UPDATE $t SET agent_id=?,bound_order='',paid_once=1,changed_at=? WHERE id=?",[$agent,time(),$customer]);
        xgpAffAudit($db,$actor,'attribution',$customer,['before'=>$r['agent_id'],'after'=>$agent,'reason'=>$reason]);
    });
}
function xgpAffOrderUdids($db,array $row):array {
    if((int)$row['card_id']<1||$row['card_hash']==='')return [];
    $card=xgpAffSql($db,'SELECT card_key FROM '.$db->getTable('card_keys').' WHERE id=?',[(int)$row['card_id']])->fetchColumn();
    if(!is_string($card)||!hash_equals((string)$row['card_hash'],hash('sha256',$card)))return [];
    return xgpAffSql($db,'SELECT d.device_id FROM '.$db->getTable('devices').' d JOIN '.$db->getTable('card_keys').' k ON k.card_key=d.card_key WHERE k.id=? AND k.card_key=?',[(int)$row['card_id'],$card])->fetchAll(PDO::FETCH_COLUMN);
}
function xgpAffOrders($db,string $agent,int $page=1,string $actor='',array $filters=[]):array {
    $filters['page']=(string)$page;
    return xgpAffOrderPage($db,$agent,$filters,$actor)['rows'];
}
function xgpAffOrderPage($db,string $agent,array $filters=[],string $actor=''):array {
    if($agent==='')throw new XgpAffiliateInput('缺少推广员范围。');
    $listing=xgpAffBrowse($db,'orders',$filters,$agent);$rows=$listing['rows'];
    $result=[];
    foreach($rows as $r){
        $email=xgpMailOpen('aff-payer:'.$r['order_no'],$r['payer_email']);
        $current=xgpAffSql($db,'SELECT current_email FROM '.xgpAffTable($db,'customers').' WHERE id=?',[$r['customer_id']])->fetchColumn();
        $current=$current?xgpMailOpen('aff-customer:'.$r['customer_id'],$current):$email;
        $udids=xgpAffOrderUdids($db,$r);
        $result[]=['order_no'=>$r['order_no'],'email'=>$email,'current_email'=>$current,'customer_id'=>$r['customer_id'],'product'=>$r['product'],'paid_cents'=>(int)$r['paid_cents'],'commission'=>(int)$r['commission'],'refund'=>(int)$r['refunded'],'reversed'=>(int)$r['reversed'],'state'=>$r['state'],'paid_at'=>(int)$r['paid_at'],'udids'=>$udids,
            'display_state'=>$r['display_state'],'net_commission'=>$r['net_commission']];
    }
    xgpAffAudit($db,$actor?:'affiliate:'.$agent,'order_details',$agent,['orders'=>array_column($result,'order_no'),'page'=>$listing['page']]);
    $listing['rows']=$result;
    return $listing;
}
function xgpAffSetRule($db,string $agent,int $plan,bool $enabled,string $mode,int $value,string $actor):void {
    xgpAffCommission(100,$mode,$value);
    if($plan<0||$value>99999999)throw new XgpAffiliateInput('商品或规则无效。');
    xgpAffTx($db,function()use($db,$agent,$plan,$enabled,$mode,$value,$actor){
        xgpAffSettings($db,true);
        if($agent!=='')xgpAffAgentLock($db,$agent);
        if($plan>0&&!xgpAffSql($db,'SELECT 1 FROM '.$db->getTable('xgp_pay_plans').' WHERE id=?',[$plan])->fetchColumn())throw new XgpAffiliateInput('商品不存在。');
        xgpAffWriteRule($db,$agent,$plan,['enabled'=>(int)$enabled,'mode'=>$mode,'value'=>$value],$actor);
    });
}

// Both editors hold the settings lock. Never rewrite an inherited row as a copy
// of today's default: new defaults must still apply to it on the next order.
function xgpAffWriteRule($db,string $agent,int $plan,?array $rule,string $actor):void {
    if(!$db->getPdo()->inTransaction())throw new LogicException('规则变更需要事务。');
    $t=xgpAffTable($db,'rules');
    $before=xgpAffSql($db,"SELECT * FROM $t WHERE agent_id=? AND plan_id=?",[$agent,$plan])->fetch(PDO::FETCH_ASSOC);
    xgpAffSql($db,"DELETE FROM $t WHERE agent_id=? AND plan_id=?",[$agent,$plan]);
    if($rule===null){
        xgpAffAudit($db,$actor,'rule_remove',$agent.':'.$plan,['before'=>$before]);
        return;
    }
    xgpAffSql($db,"INSERT INTO $t (agent_id,plan_id,enabled,mode,value) VALUES (?,?,?,?,?)",
        [$agent,$plan,$rule['enabled'],$rule['mode'],$rule['value']]);
    xgpAffAudit($db,$actor,'rule',$agent.':'.$plan,['before'=>$before]+$rule);
}

function xgpAffRuleGrid($db,string $agent,array $plans):array {
    $own=$site=[];
    $t=xgpAffTable($db,'rules');
    $rows=xgpAffSql($db,"SELECT agent_id,plan_id,enabled,mode,value FROM $t WHERE agent_id='' OR agent_id=? ORDER BY agent_id,plan_id",[$agent]);
    foreach($rows->fetchAll(PDO::FETCH_ASSOC) as $row){
        $rule=['enabled'=>(int)$row['enabled'],'mode'=>$row['mode'],'value'=>(int)$row['value']];
        if($row['agent_id']===$agent)$own[(int)$row['plan_id']]=$rule;
        else $site[(int)$row['plan_id']]=$rule;
    }
    $revision=hash('sha256',json_encode([$agent,$plans,$own,$site],JSON_THROW_ON_ERROR));
    return compact('own','site','revision');
}

// Percentage points and yuan both have two decimals. Convert to basis points
// or cents as integers, including the legitimate explicit zero.
function xgpAffReadRule(array $input,?array $previous,string $label):?array {
    $mode=$input['mode']??'';
    if($mode==='inherit')return null;
    if($mode==='off')return ['enabled'=>0]+($previous??['mode'=>'percent','value'=>0]);
    $raw=$input['value']??null;
    if(!in_array($mode,['percent','fixed'],true)||!is_string($raw)||
       !preg_match('/\A([0-9]{1,6})(?:\.([0-9]{1,2}))?\z/',trim($raw),$m)){
        throw new XgpAffiliateInput($label.'：请填写非负数，最多两位小数。');
    }
    $value=(int)$m[1]*100+(int)str_pad($m[2]??'',2,'0');
    if($mode==='percent'&&$value>10000)throw new XgpAffiliateInput($label.'：返佣比例不能超过 100%。');
    xgpAffCommission(100,$mode,$value);
    return ['enabled'=>1,'mode'=>$mode,'value'=>$value];
}

function xgpAffSaveRuleGrid($db,string $agent,array $post,string $actor):int {
    if(($post['agent_id']??null)!==$agent||($post['complete']??null)!=='1'||
       !is_array($post['rules']??null)||!is_string($post['revision']??null)){
        throw new XgpAffiliateInput('规则表单不完整，请刷新后重新提交。');
    }
    return xgpAffTx($db,function()use($db,$agent,$post,$actor){
        xgpAffSettings($db,true);
        if($agent!==''&&xgpAffAgentLock($db,$agent)['state']==='deleted')throw new XgpAffiliateInput('该推广员已删除。');
        $plans=xgpPayPlans($db,false);
        $grid=xgpAffRuleGrid($db,$agent,$plans);
        if(!hash_equals($grid['revision'],$post['revision']))throw new XgpAffiliateInput('套餐或规则已被修改，本次未保存。请按最新内容重新设置。');
        $names=[0=>'默认规则']+array_column($plans,'name','id');
        $changes=[];
        foreach($post['rules'] as $id=>$input){
            if(!is_int($id)||!isset($names[$id])||!is_array($input))throw new XgpAffiliateInput('套餐不存在或数据错误。');
            $previous=$grid['own'][$id]??null;
            $rule=xgpAffReadRule($input,$previous,$names[$id]);
            if($rule!==$previous)$changes[$id]=$rule;
        }
        foreach($changes as $id=>$rule)xgpAffWriteRule($db,$agent,$id,$rule,$actor);
        return count($changes);
    });
}
