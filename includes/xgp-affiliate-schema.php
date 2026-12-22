<?php
declare(strict_types=1);
// Old installations use ASCII. Only an explicit Chinese account creation may widen it.
// No ALTER on payment, checkout, login, or affiliate browsing.
function xgpAffPrepareHanLogin($db):void {
    if(xgpMailSqlite($db))return;
    $table=xgpAffTable($db,'agents');
    $info=static fn()=>xgpAffSql($db,"SELECT COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME='login' AND DATA_TYPE='varchar' AND CHARACTER_MAXIMUM_LENGTH=64 AND IS_NULLABLE='NO'",[$table])->fetchColumn();
    $collation=$info();
    if($collation==='utf8mb4_bin')return;
    if($collation!=='ascii_bin'||$db->getPdo()->inTransaction())throw new RuntimeException('推广登录账号字段不兼容。');
    $db->getPdo()->exec("ALTER TABLE $table MODIFY COLUMN login VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL");
    if($info()!=='utf8mb4_bin')throw new RuntimeException('无法启用中文登录账号。');
}
function xgpAffCheckSchema($db,string $part,string $declaration):void {
    $table=xgpAffTable($db,$part);$sqlite=xgpMailSqlite($db);
    preg_match_all('/(?:^|, )([a-z_]+) ((?:CHAR|VARCHAR)\([0-9]+\)|INT|BIGINT|TEXT|MEDIUMTEXT)([^,]*)/',$declaration,$matches,PREG_SET_ORDER);
    $columns=[];$keys=[];
    if($sqlite) {
        foreach(xgpAffSql($db,"PRAGMA table_info($table)")->fetchAll() as $col)$columns[$col['name']]=$col;
        $primary=[];
        foreach($columns as $col)if($col['pk'])$primary[(int)$col['pk']]=$col['name'];
        ksort($primary);$actualPrimary=array_values($primary);$keys[]=$actualPrimary;
        foreach(xgpAffSql($db,"PRAGMA index_list($table)")->fetchAll() as $index)if($index['unique']) {
            $name=str_replace('"','""',$index['name']);
            $keys[]=array_column(xgpAffSql($db,'PRAGMA index_info("'.$name.'")')->fetchAll(),'name');
        }
    } else {
        foreach(xgpAffSql($db,'SELECT COLUMN_NAME,DATA_TYPE,CHARACTER_MAXIMUM_LENGTH,IS_NULLABLE,COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?',[$table])->fetchAll() as $col)$columns[$col['COLUMN_NAME']]=$col;
        $indices=xgpAffSql($db,'SELECT INDEX_NAME,COLUMN_NAME,NON_UNIQUE,SEQ_IN_INDEX,SUB_PART FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY INDEX_NAME,SEQ_IN_INDEX',[$table])->fetchAll();
        $group=[];
        foreach($indices as $index)if(!(int)$index['NON_UNIQUE']&&$index['SUB_PART']===null)$group[$index['INDEX_NAME']][]=$index['COLUMN_NAME'];
        $actualPrimary=$group['PRIMARY']??[];
        $keys=array_values($group);
    }
    foreach($matches as $match) {
        [$all,$name,$type,$tail]=$match;$col=$columns[$name]??null;
        if(!$col)throw new RuntimeException('分佣结构缺少字段 '.$part.'.'.$name);
        if($sqlite) {
            if(strtoupper($col['type'])!==$type||((str_contains($tail,'NOT NULL'))&&!(int)$col['notnull']))throw new RuntimeException('分佣字段类型不匹配 '.$part.'.'.$name);
        } else {
            preg_match('/\A([A-Z]+)(?:\(([0-9]+)\))?\z/',$type,$t);
            if($part==='agents'&&$name==='login'&&!in_array($col['COLLATION_NAME'],['ascii_bin','utf8mb4_bin'],true))throw new RuntimeException('推广登录账号排序规则不兼容。');
            if(strtoupper($col['DATA_TYPE'])!==$t[1]||(isset($t[2])&&(int)$col['CHARACTER_MAXIMUM_LENGTH']!==(int)$t[2])||(str_contains($tail,'NOT NULL')&&$col['IS_NULLABLE']!=='NO')||(str_contains($tail,'ascii_bin')&&$col['COLLATION_NAME']!=='ascii_bin'))throw new RuntimeException('分佣字段类型不匹配 '.$part.'.'.$name);
        }
    }
    $primary=$part==='rules'?['agent_id','plan_id']:[match($part){'emails','legacy'=>'email_hash','orders'=>'order_no','refunds'=>'ref','limits'=>'bucket',default=>'id'}];
    if($actualPrimary!==$primary)throw new RuntimeException('分佣主键不匹配 '.$part);
    if($part==='withdrawals') {
        $nullable=$columns['transfer_ref'];
        if($sqlite?(bool)$nullable['notnull']:$nullable['IS_NULLABLE']!=='YES')throw new RuntimeException('打款流水必须允许空值。');
    }
    $required=[$primary];
    if($part==='agents')$required=array_merge($required,[['code'],['login']]);
    if($part==='withdrawals')$required=array_merge($required,[['request_key'],['transfer_ref']]);
    foreach($required as $key)if(!in_array($key,$keys,true))throw new RuntimeException('分佣唯一约束不匹配 '.$part);
}
function xgpAffIndexes($db):void {
    $indices=[['orders','agent_paid',['agent_id','paid_at','order_no']],['orders','customer_paid',['customer_id','paid_at']],['withdrawals','agent_state',['agent_id','state']],['audit','created',['created_at','id']],['emails','customer',['customer_id']],['order_emails','mailbox',['email_hash','id']],['payouts','name',['name_hash','id']],['payouts','account',['account_hash','id']],['payouts','channel',['channel','id']]];
    foreach($indices as [$part,$suffix,$cols]) {
        $table=xgpAffTable($db,$part);$name=$table.'_'.$suffix;
        if(xgpMailSqlite($db))$db->getPdo()->exec("CREATE INDEX IF NOT EXISTS $name ON $table (".implode(',',$cols).')');
        else {
            $actual=xgpAffSql($db,'SELECT COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME=? ORDER BY SEQ_IN_INDEX',[$table,$name])->fetchAll(PDO::FETCH_COLUMN);
            if(!$actual) {
                try {$db->getPdo()->exec("CREATE INDEX $name ON $table (".implode(',',$cols).')');}
                catch(PDOException $e){if((int)($e->errorInfo[1]??0)!==1061)throw $e;}
                $actual=xgpAffSql($db,'SELECT COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME=? ORDER BY SEQ_IN_INDEX',[$table,$name])->fetchAll(PDO::FETCH_COLUMN);
            }
            if($actual!==$cols)throw new RuntimeException('分佣查询索引不匹配。');
        }
    }
}
