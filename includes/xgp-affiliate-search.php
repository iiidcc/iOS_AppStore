<?php
declare(strict_types=1);
// Index immutable payer mailboxes without storing plaintext search data.
function xgpAffIndexEmails($db,bool $force=false):void {
    $settings=xgpAffTable($db,'settings');
    if(!$force&&xgpAffSql($db,"SELECT body FROM $settings WHERE id=2")->fetchColumn()==='email-index-v1')return;
    $orders=xgpAffTable($db,'orders');$lookup=xgpAffTable($db,'order_emails');
    do {
        $batch=xgpAffSql($db,"SELECT o.order_no,o.payer_email FROM $orders o WHERE NOT EXISTS (SELECT 1 FROM $lookup e WHERE e.id=o.order_no) LIMIT 100")->fetchAll();
        foreach($batch as $row){$email=xgpMailOpen('aff-payer:'.$row['order_no'],$row['payer_email']);xgpAffInsertIgnore($db,$lookup,'id,email_hash','?,?',[$row['order_no'],xgpMailHash($email)]);}
    } while(count($batch)===100);
    xgpAffInsertIgnore($db,$settings,'id,body','2,?',['email-index-v1']);
}
function xgpAffFilters(array $input):array {
    $read=static fn($key)=>is_string($input[$key]??null)?trim($input[$key]):($key==='page'&&is_int($input[$key]??null)?(string)$input[$key]:'');
    $f=[];
    foreach(['q','status','agent','channel','from','to'] as $key)$f[$key]=$read($key);
    if(strlen($f['q'])>254)throw new XgpAffiliateInput('搜索内容最多 254 字节。');
    if($f['agent']!==''&&!preg_match('/\A[0-9a-f]{32}\z/',$f['agent']))throw new XgpAffiliateInput('推广员筛选无效。');
    if(!in_array($f['channel'],['','alipay','wechat','legacy'],true))throw new XgpAffiliateInput('提现渠道筛选无效。');
    foreach(['from','to'] as $key)if($f[$key]!==''){
        $date=DateTimeImmutable::createFromFormat('!Y-m-d',$f[$key]);
        if(!$date||$date->format('Y-m-d')!==$f[$key])throw new XgpAffiliateInput('请选择有效日期。');
    }
    if($f['from']!==''&&$f['to']!==''&&$f['from']>$f['to'])throw new XgpAffiliateInput('开始日期不能晚于结束日期。');
    $f['page']=ctype_digit($read('page'))?max(1,min(100000,(int)$read('page'))):1;
    return $f;
}
function xgpAffLike(string $q):string{return '%'.str_replace(['!','%','_'],['!!','!%','!_'],$q).'%';}
function xgpAffOrderLabels(bool $paidOnly=false):array {
    $paid=['earned'=>'已计佣','review'=>'待核对','void'=>'不结算','zero'=>'不计佣','refunded'=>'已全额退款'];
    if($paidOnly)return $paid;
    return ['created'=>'待付款','checking'=>'付款待核对','cancelled'=>'已取消','expired'=>'已超时',
            'failed'=>'支付入口失败','removed'=>'支付记录已清理']+$paid;
}
// The ledger is a snapshot, not a second payment state machine. Resolve the
// current label before COUNT and LIMIT. A late payment can still settle the
// original 'created' record. Paid records survive deletion of the parent.
function xgpAffOrderSource($db,bool $paidOnly):string {
    $ledger=xgpAffTable($db,'orders');
    $joins='';
    $unpaid='';
    // Standalone ledger fixtures and the partner's paid-only view do not
    // need any payment tables. The admin controller calls xgpPayEnsure first.
    if(!$paidOnly && function_exists('xgpPayEntryFailedSql')){
        $pay=$db->getTable('xgp_pay_orders');
        $terms=$db->getTable('xgp_pay_terms');
        $cancel=$db->getTable('xgp_pay_cancel');
        $failed=xgpPayEntryFailedSql($db);
        $now=time();
        $joins="LEFT JOIN $pay o ON a.state='created' AND o.order_no=a.order_no
                LEFT JOIN $terms t ON t.order_no=o.order_no
                LEFT JOIN $cancel x ON x.order_no=o.order_no";
        $unpaid="WHEN a.state='created' THEN CASE
                   WHEN o.order_no IS NULL THEN 'removed'
                   WHEN o.paid_at IS NOT NULL THEN 'checking'
                   WHEN x.cancelled_at IS NOT NULL THEN 'cancelled'
                   WHEN t.review_ref IS NOT NULL THEN 'checking'
                   WHEN $failed=1 THEN 'failed'
                   WHEN o.created_at+COALESCE(t.ttl,600)<=$now THEN 'expired'
                   ELSE 'created' END";
    }
    // Unattributed orders are still needed for first-payment and legacy
    // protection. Never delete them or show them as referral sales.
    return "(SELECT a.*, CASE
                $unpaid
                WHEN a.state='earned' AND a.paid_cents>0 AND a.refunded>=a.paid_cents THEN 'refunded'
                WHEN a.state='earned' AND a.commission=0 THEN 'zero'
                ELSE a.state END AS display_state
             FROM $ledger a $joins WHERE a.agent_id<>'')";
}
function xgpAffBrowse($db,string $scope,array $filters,?string $owner=null):array {
    if($owner!==null&&($owner===''||!in_array($scope,['orders','withdrawals','customers'],true)))throw new LogicException('缺少有效推广员数据范围。');
    $f=xgpAffFilters($filters);$args=[];$where=['1=1'];
    $agents=xgpAffTable($db,'agents');$emails=xgpAffTable($db,'emails');$lookup=xgpAffTable($db,'order_emails');$payouts=xgpAffTable($db,'payouts');
    $states=match($scope){'agents'=>['active','disabled','deleted'],'orders'=>array_keys(xgpAffOrderLabels($owner!==null)),'withdrawals'=>['requested','approved','paid','rejected','cancelled'],'rules'=>['enabled','disabled'],default=>[]};
    if($f['status']!==''&&!in_array($f['status'],$states,true))throw new XgpAffiliateInput('状态筛选无效。');
    $alias=match($scope){'agents'=>'a','orders'=>'o','customers'=>'c','withdrawals'=>'w','rules'=>'r','audit'=>'u',default=>throw new LogicException('搜索范围无效。')};
    $table=xgpAffTable($db,$scope);$select=match($scope){'agents'=>'a.id,a.code,a.label,a.login,a.state,a.self_allowed,a.created_at',default=>$alias.'.*'};
    if($scope==='agents'){
        $contacts=xgpAffTable($db,'contacts');
        $select.=",EXISTS(SELECT 1 FROM $contacts ac WHERE ac.id=a.id AND ac.address<>'') AS has_contact";
    }
    if($scope==='orders')$table=xgpAffOrderSource($db,$owner!==null);
    $time=match($scope){'customers'=>'c.changed_at','rules'=>'',default=>$alias.'.'.($scope==='orders'&&$owner!==null?'paid_at':'created_at')};
    $sort=$scope==='rules'?'r.agent_id,r.plan_id':$time.' DESC,'.$alias.'.'.($scope==='orders'?'order_no':'id').' DESC';
    if($owner!==null){$where[]="$alias.agent_id=?";$args[]=$owner;if($scope==='orders')$where[]='o.paid_at>0';}
    elseif($f['agent']!==''&&in_array($scope,['orders','customers','withdrawals','rules'],true)){$where[]="$alias.agent_id=?";$args[]=$f['agent'];}
    if($f['status']!==''){
        if($scope==='rules'){$where[]='r.enabled=?';$args[]=(int)($f['status']==='enabled');}
        elseif($scope==='orders'){$where[]='o.display_state=?';$args[]=$f['status'];}
        else {$where[]="$alias.state=?";$args[]=$f['status'];}
    }
    foreach(['from'=>'>=','to'=>'<'] as $key=>$op)if($time!==''&&$f[$key]!==''){
        $date=new DateTimeImmutable($f[$key]);if($key==='to')$date=$date->modify('+1 day');
        $where[]="$time $op ?";$args[]=$date->getTimestamp();
    }
    if($scope==='withdrawals'&&$f['channel']!==''){
        if($f['channel']==='legacy')$where[]="NOT EXISTS (SELECT 1 FROM $payouts p WHERE p.id=w.id)";
        else {$where[]="EXISTS (SELECT 1 FROM $payouts p WHERE p.id=w.id AND p.channel=?)";$args[]=$f['channel'];}
    }
    if($f['q']!==''){
        $like=xgpAffLike($f['q']);$hash=xgpMailHash(strtolower($f['q']));
        // A non-ASCII term cannot match byte-only identifiers. Don't send
        // such patterns to ascii_bin columns on MySQL/MariaDB.
        $asciiLike=preg_match('/[^\x00-\x7F]/',$f['q']) ? null : $like;
        $loginLike=xgpAffLike(strtolower($f['q']));
        $login=static fn(string $alias)=>xgpMailSqlite($db)?$alias.'.login':"CONVERT($alias.login USING utf8mb4) COLLATE utf8mb4_bin";
        $agentMatch="EXISTS (SELECT 1 FROM $agents aa WHERE aa.id=$alias.agent_id AND (aa.label LIKE ? ESCAPE '!' OR aa.code LIKE ? ESCAPE '!' OR ".$login('aa')." LIKE ? ESCAPE '!'))";
        if($scope==='agents'){
            $where[]="(a.id LIKE ? ESCAPE '!' OR a.label LIKE ? ESCAPE '!' OR a.code LIKE ? ESCAPE '!' OR ".$login('a')." LIKE ? ESCAPE '!' OR a.email_hash=?)";array_push($args,$asciiLike,$like,$asciiLike,$loginLike,$hash);
        } elseif($scope==='orders'){
            if(xgpMailSqlite($db))$db->getPdo()->sqliteCreateFunction('xgp_aff_sha256',static fn($s)=>hash('sha256',(string)$s),1);
            // SHA2 uses the connection collation; the stored digest is ASCII binary.
            $digest=xgpMailSqlite($db)?'xgp_aff_sha256(k.card_key)':'CONVERT(SHA2(k.card_key,256) USING ascii) COLLATE ascii_bin';
            $devices=$db->getTable('devices');$cards=$db->getTable('card_keys');
            $where[]="(o.order_no LIKE ? ESCAPE '!' OR o.customer_id LIKE ? ESCAPE '!' OR o.product LIKE ? ESCAPE '!' OR $agentMatch OR EXISTS (SELECT 1 FROM $lookup e WHERE e.id=o.order_no AND e.email_hash=?) OR EXISTS (SELECT 1 FROM $emails e WHERE e.customer_id=o.customer_id AND e.email_hash=?) OR EXISTS (SELECT 1 FROM $devices d JOIN $cards k ON k.card_key=d.card_key WHERE k.id=o.card_id AND o.card_hash=$digest AND (d.device_id=? OR d.device_id=?)))";
            array_push($args,$asciiLike,$asciiLike,$like,$like,$asciiLike,$loginLike,$hash,$hash,strtolower($f['q']),strtoupper($f['q']));
        } elseif($scope==='customers'){
            $orders=xgpAffTable($db,'orders');
            $where[]="(c.id LIKE ? ESCAPE '!' OR $agentMatch OR EXISTS (SELECT 1 FROM $emails e WHERE e.customer_id=c.id AND e.email_hash=?) OR EXISTS (SELECT 1 FROM $orders oo JOIN $lookup e ON e.id=oo.order_no WHERE oo.customer_id=c.id AND e.email_hash=?))";array_push($args,$asciiLike,$like,$asciiLike,$loginLike,$hash,$hash);
        } elseif($scope==='withdrawals'){
            $where[]="(w.id LIKE ? ESCAPE '!' OR w.transfer_ref LIKE ? ESCAPE '!' OR $agentMatch OR EXISTS (SELECT 1 FROM $payouts p WHERE p.id=w.id AND (p.name_hash=? OR p.account_hash=?)))";
            array_push($args,$asciiLike,$asciiLike,$like,$asciiLike,$loginLike,xgpMailHash('aff-name:'.$f['q']),xgpMailHash('aff-account:'.strtolower($f['q'])));
        } elseif($scope==='rules'){
            $plans=$db->getTable('xgp_pay_plans');$where[]="($agentMatch OR EXISTS (SELECT 1 FROM $plans p WHERE p.id=r.plan_id AND p.name LIKE ? ESCAPE '!'))";array_push($args,$like,$asciiLike,$loginLike,$like);
        } else {
            $where[]="(u.actor LIKE ? ESCAPE '!' OR u.action LIKE ? ESCAPE '!' OR u.ref LIKE ? ESCAPE '!')";array_push($args,$like,$like,$like);
        }
    }
    $condition=implode(' AND ',$where);$total=(int)xgpAffSql($db,"SELECT COUNT(*) FROM $table $alias WHERE $condition",$args)->fetchColumn();
    $pages=max(1,(int)ceil($total/30));$page=min($f['page'],$pages);$offset=($page-1)*30;
    $rows=xgpAffSql($db,"SELECT $select FROM $table $alias WHERE $condition ORDER BY $sort LIMIT 30 OFFSET $offset",$args)->fetchAll();
    if($scope==='orders'){
        foreach($rows as $i=>$row){
            $rows[$i]['net_commission']=$row['state']==='earned'
                ? max(0,(int)$row['commission']-(int)$row['reversed']) : 0;
        }
    }
    return ['rows'=>$rows,'total'=>$total,'page'=>$page,'pages'=>$pages,'filters'=>$f];
}
function xgpAffCustomerPage($db,string $agent,array $filters=[]):array {
    if($agent==='')throw new XgpAffiliateInput('缺少推广员范围。');
    $page=xgpAffBrowse($db,'customers',$filters,$agent);$rows=[];$t=xgpAffTable($db,'orders');
    foreach($page['rows'] as $row){
        $stats=xgpAffSql($db,"SELECT COUNT(*) orders,COALESCE(SUM(paid_cents-refunded),0) net_paid,MIN(paid_at) first_paid,MAX(paid_at) last_paid FROM $t WHERE customer_id=? AND agent_id=? AND paid_at>0",[$row['id'],$agent])->fetch();
        $rows[]=['id'=>$row['id'],'email'=>xgpMailOpen('aff-customer:'.$row['id'],$row['current_email']),'orders'=>(int)$stats['orders'],'net_paid'=>(int)$stats['net_paid'],'first_paid'=>(int)$stats['first_paid'],'last_paid'=>(int)$stats['last_paid'],'bound_at'=>(int)$row['changed_at']];
    }
    xgpAffAudit($db,'affiliate:'.$agent,'customer_details',$agent,['page'=>$page['page'],'customers'=>array_column($rows,'id')]);
    $page['rows']=$rows;return $page;
}
function xgpAffQueryUrl(string $file,array $filters,array $extra=[]):string {
    $query=array_merge($filters,$extra);$query=array_filter($query,static fn($value)=>$value!==''&&$value!==null);
    return $file.'?'.http_build_query($query);
}
