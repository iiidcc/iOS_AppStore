<?php
declare(strict_types=1);
require_once __DIR__.'/MultiHealth.php';
require_once __DIR__.'/MultiAutomation.php';

/** Additive state for selective sync. Never migrate a site on a read or a cron run. */
trait XgpMultiSource {
    use XgpMultiHealth;
    use XgpMultiAutomation;
    private $multiReady=false;

    public static function multiLimits():array {
        return [
            'enabled'=>[0,0,1], 'checks'=>[0,0,1], 'merge'=>[1,0,1], 'switch'=>[1,0,1],
            'hide'=>[1,0,1], 'restore'=>[1,0,1], 'downgrade'=>[0,0,1],
            'orphan_restore'=>[1,0,1], 'recoveries'=>[2,1,30],
            'missing'=>[3,1,30], 'failures'=>[3,2,20], 'drop'=>[30,0,100],
            'hours'=>[24,1,720], 'minutes'=>[30,5,1440], 'batch'=>[20,1,30],
            'parallel'=>[3,1,3], 'timeout'=>[8,2,15], 'retention'=>[30,1,365]
        ];
    }
    private function mt(string $t):string {return chr(96).$this->prefix.'xgp_multi_'.$t.chr(96);}
    private function hasMulti():bool {
        return $this->multiReady || ($this->multiReady=$this->tableExists('xgp_multi_config'));
    }
    private function ensureMulti():void {
        if(!$this->installed())$this->error('请先启用选择性订阅');
        if($this->hasMulti())return;
        if($this->mysql && strlen($this->prefix.'xgp_multi_sources')>64)$this->error('当前表前缀过长，无法启用多源聚合');
        $this->locked(function(){
            $end=$this->mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4':'';
            $key=$this->mysql?'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY':'INTEGER PRIMARY KEY AUTOINCREMENT';
            $tables=[
                'sources'=>"source_id BIGINT PRIMARY KEY, priority INTEGER NOT NULL DEFAULT 50, probe SMALLINT NOT NULL DEFAULT 0",
                'links'=>"item_id BIGINT PRIMARY KEY, app_id BIGINT NOT NULL DEFAULT 0, mode VARCHAR(16) NOT NULL DEFAULT 'auto', misses INTEGER NOT NULL DEFAULT 0",
                'apps'=>"app_id BIGINT PRIMARY KEY, active_item BIGINT NOT NULL DEFAULT 0, locked_item BIGINT NOT NULL DEFAULT 0, auto_hidden SMALLINT NOT NULL DEFAULT 0, active_url_hash CHAR(64) NOT NULL DEFAULT '', identity_key CHAR(64) NOT NULL DEFAULT '', note VARCHAR(255) NOT NULL DEFAULT ''",
                'probes'=>"item_id BIGINT NOT NULL,url_hash CHAR(64) NOT NULL,health VARCHAR(16) NOT NULL DEFAULT 'pending',http_code INTEGER NOT NULL DEFAULT 0, failures INTEGER NOT NULL DEFAULT 0,checked_at BIGINT NOT NULL DEFAULT 0,lease BIGINT NOT NULL DEFAULT 0,PRIMARY KEY(item_id,url_hash)",
                'log'=>"id $key, stamp BIGINT NOT NULL, detail VARCHAR(1000) NOT NULL",
                'config'=>"id INTEGER PRIMARY KEY,enabled SMALLINT NOT NULL DEFAULT 0,settings TEXT NOT NULL,revision BIGINT NOT NULL DEFAULT 0"
            ];
            foreach($tables as $name=>$sql)$this->db->exec("CREATE TABLE IF NOT EXISTS {$this->mt($name)} ($sql)$end");
            $this->multiReady=true;
        });
    }
    public function multiSettings():array {
        $out=['strategy'=>'smart','revision'=>0,'notify'=>'','notify_mode'=>'default','notify_enabled'=>0];
        foreach(self::multiLimits() as $k=>$r)$out[$k]=$r[0];
        if(!$this->hasMulti())return $out;
        $row=$this->query("SELECT * FROM {$this->mt('config')} WHERE id=1")->fetch(PDO::FETCH_ASSOC);
        if(!$row)return $out;
        $saved=json_decode($row['settings'],true,32,JSON_THROW_ON_ERROR);
        $out=array_replace($out,$saved);
        // On older installations an empty address meant OFF, not "use default".
        if(!array_key_exists('notify_mode',$saved)&&$out['notify']!==''){
            $out['notify_mode']='custom';
            $out['notify_enabled']=1;
        }
        $out['enabled']=(int)$row['enabled'];
        $out['revision']=(int)$row['revision'];
        return $out;
    }
    public function saveMultiSettings(array $values,?int $revision=null):void {
        $this->ensureMulti();
        $this->prepareProbeNotes();
        $this->tx(function()use($values,$revision){
            $o=$this->multiSettings();
            if($revision!==null && $revision!==$o['revision'])$this->error('设置已变更，请刷新后再保存');
            foreach(self::multiLimits() as $k=>$r){
                if(!array_key_exists($k,$values))continue;
                $n=filter_var($values[$k],FILTER_VALIDATE_INT);
                if($n===false || $n<$r[1] || $n>$r[2])$this->error("请填写 {$r[1]} 至 {$r[2]} 之间的整数");
                $o[$k]=$n;
            }
            $o['strategy']=$values['strategy']??$o['strategy'];
            if(!in_array($o['strategy'],['smart','latest','priority'],true))$this->error('请选择更新策略');
            if(array_key_exists('notify_mode',$values)){
                $mode=$values['notify_mode'];
                $on=$values['notify_enabled']??$o['notify_enabled'];
                if(!in_array($mode,['custom','default'],true) || !in_array($on,[1,0,'1','0'],true))$this->error('请选择管理员通知方式');
                $o['notify_enabled']=(int)$on;
                $o['notify_mode']=$mode;
                if($mode==='custom' && $o['notify_enabled']){
                    $address=$values['notify']??$o['notify'];
                    if(!is_string($address)||$address==='')$this->error('启用异常简报时请填写专用邮箱');
                    $o['notify']=$address;
                }
            }elseif(array_key_exists('notify',$values)){
                // Compatibility with the old address-only API.
                $o['notify']=$values['notify'];
                $o['notify_enabled']=(int)($o['notify']!=='');
                $o['notify_mode']=$o['notify_enabled']?'custom':'default';
            }
            if($o['notify']!==''){
                require_once dirname(__DIR__).'/includes/xgp-smtp.php';
                if(!is_string($o['notify']))$this->error('请输入有效的管理员通知邮箱');
                try{xgpSmtpNormalizeEmail($o['notify']);}
                catch(InvalidArgumentException $e){$this->error('请输入有效的管理员通知邮箱');}
            }
            $next=$o['revision']+1;
            unset($o['revision']);
            $this->query("REPLACE INTO {$this->mt('config')}(id,enabled,settings,revision) VALUES (1,?,?,?)",[$o['enabled'],json_encode($o,JSON_THROW_ON_ERROR),$next]);
            if(!$o['enabled'] || !$o['checks'] || !$o['restore'] || !$o['orphan_restore']){
                // Forget in-flight streaks, not the last successful check or its time.
                $this->query("UPDATE {$this->mt('probes')} SET health='ok' WHERE health LIKE 'ok:%'");
            }
            $this->multiLog('保存同步设置 · 多源'.($o['enabled']?'开启':'关闭').' · 下载检测总开关'.($o['checks']?'开启':'关闭'));
        });
    }
    private function multiLog(string $message):void {
        $this->query("INSERT INTO {$this->mt('log')} (stamp,detail) VALUES(?,?)",[time(),$message]);
    }
    public function multiHistory(int $page=1,int $limit=20):array {
        $limit=max(1,min(200,$limit));
        $skip=(max(1,min(1000000,$page))-1)*$limit;
        $take=$limit+1;
        return $this->hasMulti()?$this->all("SELECT stamp,detail FROM {$this->mt('log')} ORDER BY id DESC LIMIT $take OFFSET $skip"):[];
    }
    private function scanSources():array {
        // The scan needs routing and identity, never the per-application price list.
        $rows=$this->all("SELECT s.id,s.name,s.url,s.enabled,s.revision,COALESCE(m.priority,50) AS priority,
            CASE WHEN m.probe IN (1,2) THEN 1 ELSE 0 END AS probe,
            CASE WHEN m.probe=2 THEN 1 ELSE 0 END AS probe_cdn
            FROM {$this->sourcesTable} s LEFT JOIN {$this->mt('sources')} m ON m.source_id=s.id ORDER BY s.id");
        return array_column($rows,null,'id');
    }
    public function multiSources():array {
        $custom=$this->hasMulti()?array_column($this->all("SELECT * FROM {$this->mt('sources')}"),null,'source_id'):[];
        $sources=[];
        foreach($this->sources() as $s){
            $id=(int)$s['id'];
            // Existing SMALLINT values stay unchanged: 0 off, 1 original URL, 2 follow download CDN.
            $route=(int)($custom[$id]['probe']??0);
            $sources[$id]=$s+['priority'=>(int)($custom[$id]['priority']??50),
                'probe'=>(int)in_array($route,[1,2],true),'probe_cdn'=>(int)($route===2)];
        }
        return $sources;
    }
    public function multiCounts(int $sid):array {
        return $this->query("SELECT COUNT(*) AS total, SUM(CASE WHEN state='subscribed' THEN 1 ELSE 0 END) AS selected, SUM(CASE WHEN state='pending' THEN 1 ELSE 0 END) AS pending, SUM(CASE WHEN state='subscribed' AND present=0 THEN 1 ELSE 0 END) AS absent FROM {$this->itemTable} WHERE source_id=?",[$sid])->fetch(PDO::FETCH_ASSOC);
    }
    private function prepareMultiSource(?array $opts):?array {
        // An unchanged source form on a legacy site must not create tables.
        if($opts===null)return null;
        if(filter_var($opts['priority']??null,FILTER_VALIDATE_INT)===50 && empty($opts['probe']) && !$this->hasMulti())return null;
        $this->ensureMulti();
        return $opts;
    }
    private function writeMultiSource(int $sid,array $opts):void {
        $p=filter_var($opts['priority']??null,FILTER_VALIDATE_INT);
        if($p===false || $p<0 || $p>999)$this->error('优先级应为 0 至 999 的整数');
        $on=(int)($opts['probe']??0)===1;
        $route=$on?(!empty($opts['probe_cdn'])?2:1):0;
        $this->query("REPLACE INTO {$this->mt('sources')}(source_id,priority,probe) VALUES(?,?,?)",[$sid,$p,$route]);
        if(!$on)$this->clearSourceRecovery($sid);
        $this->multiLog("源 #$sid · 优先级 $p · 下载地址检测".(['已关闭','已允许（原链）','已允许（跟随下载）'][$route]));
    }
    private function clearSourceRecovery(int $sid):void {
        if($this->hasMulti())$this->query("UPDATE {$this->mt('probes')} SET health='ok'
            WHERE health LIKE 'ok:%' AND item_id IN (SELECT id FROM {$this->itemTable} WHERE source_id=?)",[$sid]);
    }
    public function setSourceMulti(int $sid,int $priority,bool $checks):void {
        $this->ensureMulti();
        $this->tx(function()use($sid,$priority,$checks){
            $this->source($sid);
            $this->writeMultiSource($sid,['priority'=>$priority,'probe'=>$checks]);
            $this->query("UPDATE {$this->sourcesTable} SET revision=revision+1 WHERE id=?",[$sid]);
        });
    }
    private function multiForgetSource(int $sid):void {
        if(!$this->hasMulti())return;
        $sub="SELECT id FROM {$this->itemTable} WHERE source_id=?";
        foreach(['links','probes'] as $table)$this->query("DELETE FROM {$this->mt($table)} WHERE item_id IN ($sub)",[$sid]);
        if($this->hasProbeNotes())$this->query("DELETE FROM {$this->mt('notes')} WHERE item_id IN ($sub)",[$sid]);
        $this->query("DELETE FROM {$this->mt('sources')} WHERE source_id=?",[$sid]);
        $this->query("UPDATE {$this->mt('apps')} SET active_item=0,active_url_hash='' WHERE active_item IN ($sub)",[$sid]);
        $this->query("UPDATE {$this->mt('apps')} SET locked_item=0 WHERE locked_item IN ($sub)",[$sid]);
        $this->multiLog("已移除源 #$sid ，保留本地应用");
    }
    private function multiDeleted(array $ids):void {
        if(!$this->hasMulti())return;
        $ph=implode(',',array_fill(0,count($ids),'?'));
        $this->query("UPDATE {$this->itemTable} SET state='excluded',local_app_id=NULL,issue='本地应用已删除' WHERE id IN (SELECT item_id FROM {$this->mt('links')} WHERE app_id IN ($ph))",$ids);
        $this->query("DELETE FROM {$this->mt('links')} WHERE app_id IN ($ph)",$ids);
        $this->query("DELETE FROM {$this->mt('apps')} WHERE app_id IN ($ph)",$ids);
    }
    private function multiPresence(array $existing,array $lost,bool $protected):void {
        $links=$this->mt('links');
        $found=[];$missing=[];$returned=[];
        foreach($existing as $k=>$r){
            if($r['state']!=='subscribed')continue;
            if(isset($lost[$k])){if(!$protected)$missing[]=$r['id'];}
            else {
                $found[]=$r['id'];
                if(!$r['present'])$returned[]=$r['id'];
            }
        }
        foreach(array_chunk($found,300) as $chunk){
            $ph=implode(',',array_fill(0,count($chunk),'?'));
            $this->query("UPDATE $links SET misses=0 WHERE misses>0 AND item_id IN ($ph)",$chunk);
        }
        foreach(array_chunk($returned,300) as $chunk){
            $ph=implode(',',array_fill(0,count($chunk),'?'));
            $this->query("UPDATE {$this->mt('probes')} SET health='ok' WHERE health LIKE 'ok:%' AND item_id IN ($ph)",$chunk);
        }
        foreach(array_chunk($missing,300) as $chunk){
            $ph=implode(',',array_fill(0,count($chunk),'?'));
            $this->query("INSERT INTO $links (item_id) SELECT i.id FROM {$this->itemTable} i LEFT JOIN $links l ON l.item_id=i.id WHERE i.id IN ($ph) AND l.item_id IS NULL",$chunk);
            $this->query("UPDATE $links SET misses=misses+1 WHERE item_id IN ($ph)",$chunk);
        }
    }

    // During a full pass the PDO buffer can dwarf the useful data. Always
    // release the cursor and restore the caller's mode, including on bad JSON.
    // Consumers must finish streaming before running another SQL statement.
    private function scanRows(string $sql):Generator {
        if($this->mysql){
            $attr=defined('Pdo\\Mysql::ATTR_USE_BUFFERED_QUERY')?constant('Pdo\\Mysql::ATTR_USE_BUFFERED_QUERY'):PDO::MYSQL_ATTR_USE_BUFFERED_QUERY;
            $buffered=$this->db->getAttribute($attr);
            if($buffered)$this->db->setAttribute($attr,false);
        }
        try{
            $q=$this->query($sql);
            try{while($row=$q->fetch(PDO::FETCH_ASSOC))yield $row;}
            finally{$q->closeCursor();}
        }finally{
            if($this->mysql && $buffered)$this->db->setAttribute($attr,true);
        }
    }
    /**
     * A link is a candidate, not ownership of the published row. Keep the old
     * unique local_app_id anchor intact for pricing and pre-upgrade sites.
     */
    private function multiItemRows(array $cfg,array $sources,bool $forProbe,?array $ids):Generator {
        $routes=$this->probeCdnRules($sources);
        $linked=$this->hasMulti();
        $fields=$linked?"l.app_id,l.mode,l.misses":"NULL AS app_id,NULL AS mode,0 AS misses";
        $join=$linked?"LEFT JOIN {$this->mt('links')} l ON i.id=l.item_id":'';
        $detail=$forProbe?'':'i.bundle,i.name,i.version,i.state,i.issue,';
        if($ids===[])return;
        $filter=$ids===null?'':' AND i.id IN ('.implode(',',array_map('intval',$ids)).')';
        $sql="SELECT i.id,i.source_id,{$detail}i.present,i.local_app_id,i.payload,$fields FROM {$this->itemTable} i $join WHERE i.state='subscribed'$filter ORDER BY i.id";
        foreach($this->scanRows($sql) as $r){
            $id=(int)$r['id'];$sid=(int)$r['source_id'];
            $s=$sources[$sid]??null;
            if(!$s)continue;
            $app=json_decode($r['payload'],true,512,JSON_THROW_ON_ERROR);
            unset($r['payload']);
            $r['url']=$app['fields']['bt1a'];
            $r['hash']=hash('sha256',$r['url']);
            $probeUrl=$this->probeDestination($r['url'],$app,$routes[$sid]??null);
            $r['probe_url']=$probeUrl;
            if($forProbe){
                // Keep the full set of destinations for the shared-URL veto, not the full catalog.
                yield $id=>['id'=>$id,'source_id'=>$sid,'url'=>$r['url'],'hash'=>$r['hash'],'probe_url'=>$probeUrl,
                    'probe'=>$this->probeEnabled($cfg,$s),'aid'=>(int)($r['local_app_id']?:$r['app_id']),
                    'present'=>(int)$r['present'],'misses'=>(int)$r['misses']];
                continue;
            }
            $r['priority']=$s['priority']; $r['source']=$s['name'];
            $r['enabled']=(int)$s['enabled'];$r['mode']=$r['mode']??'auto';
            // Explicitly selected historical versions are independent entries,
            // never candidates for merging solely because their names match.
            if($r['mode']==='auto' && strpos($r['bundle'],'@version:')===0)$r['mode']='separate';
            $r['misses']=(int)$r['misses'];
            $r['aid']=(int)($r['local_app_id']?:$r['app_id']);
            $r['probe']=$this->probeEnabled($cfg,$s);
            // Older feeds have display values only. At the truncation boundary we
            // cannot prove equality; wait for a refresh rather than guessing.
            $r['namekey']=$app['name_key']??$this->nameKey($r['name']);
            $nameKnown=isset($app['name_key']) || !preg_match('/^.{100}/us',$r['name']);
            $r['release_key']=$nameKnown?($app['release_hash']??(
                trim($r['version'])!=='' && !preg_match('/^.{50}/us',$r['version'])?hash('sha256',$r['version']):''
            )):'';
            $r['exact']=($r['bundle'][0]??'@')==='@'?'':$r['bundle'];
            yield $id=>$r;
        }
    }
    private function multiRows(array $cfg,array $sources,bool $forProbe=false,?array $ids=null):array {
        return iterator_to_array($this->multiItemRows($cfg,$sources,$forProbe,$ids));
    }

    /** First keep explicit decisions and existing IDs. Then match unowned
     * selections only by a real identifier, normalized title and exact release. */
    private function multiGroup(array $items,array $cfg):array {
        $groups=[];$names=[];$bundles=[];$pairs=[];
        foreach([true,false] as $bound)foreach($items as $id=>$r){
            if($bound!==($r['aid']>0))continue;
            $b=$r['exact'];$name=$r['namekey'];$release=$r['release_key'];
            $pair=$b.'|'.$name.'|'.$release;
            $error='';$key=$bound?'a'.$r['aid']:'i'.$id;
            if(!$bound && $r['mode']!=='separate'){
                $match=$pairs[$pair]??'';
                if($b!=='' && $name!=='' && $release!=='' && $r['mode']==='auto' && $cfg['merge'] && $match!==''){
                    $key=$match;
                }elseif(isset($bundles[$b]) || isset($names[$name])){
                    $different=$release!=='' && isset($names[$name]) && $names[$name]!=='' && $names[$name]!==$release;
                    $error=$different?'同名但版本不同，未合并，请核实':'疑似重复或重新发布，请确认关联';
                }
            }
            if(!isset($groups[$key]))$groups[$key]=['aid'=>$r['aid'],'items'=>[],'conflict'=>$error];
            $groups[$key]['items'][$id]=$r;
            if(!$error && $r['mode']!=='separate'){
                // A mixed set is ambiguous; do not label it as one distinct version.
                $names[$name]=isset($names[$name]) && $names[$name]!==$release?'':$release;
                if($b!==''){
                    $bundles[$b]=true;
                    // One group key or a permanent ambiguity marker, not a
                    // separate set of candidates for every item in the feed.
                    $pairs[$pair]=($pairs[$pair]??$key)===$key?$key:'';
                }
            }
        }
        return $groups;
    }
    private static function compareRelease(string $a,string $b):?int {
        if($a===$b)return 0;
        $rx='/\Av?\d+(?:\.\d+){0,4}(?:[-.]?(?:alpha|beta|rc|pre)\d*)?\z/iD';
        if(!preg_match($rx,$a)||!preg_match($rx,$b))return null;
        return version_compare(ltrim($a,'vV'),ltrim($b,'vV'));
    }


    /** Build a deterministic plan from a single snapshot. No network or writes. */
    public function multiCatalog(bool $lock=false,array $focus=[]):array {
        return $this->multiPlan($lock,$focus,null);
    }
    public function multiAdminCatalog():array {
        return $this->multiPlan(false,[],null,true);
    }
    private function multiPlan(bool $lock,array $focus,?array $index,bool $admin=false):array {
        $visible=$admin?array_flip(['id','source_id','name','version','source','priority','present','local_app_id','probe','veto','namekey','exact',
            'health','reason','code','at','probe_kind','probe_label','probe_next']):[];
        $cfg=$this->multiSettings();$sources=$index===null?$this->multiSources():$this->scanSources();
        $ids=null;
        if($focus && $index!==null){
            // Recompute the original two-pass grouping over the entire connected
            // component. A direct name or bundle match alone misses conflicts.
            $wanted=$focus;
            foreach($focus as $id=>$_){
                $root=$index['root'][$id]??$id;
                $wanted[$root]=true;
                foreach($index['members'][$root]??[] as $other)$wanted[$other]=true;
            }
            $ids=array_keys($wanted);
        }
        $items=$this->multiRows($cfg,$sources,false,$ids);
        $groups=$this->multiGroup($items,$cfg);
        $veto=$index['veto']??[];$recoveryVeto=null;
        foreach($items as $item)if(!$item['probe']){
            $veto[$this->probeKey($item['url'])]=true;
            $veto[$this->probeKey($item['probe_url'])]=true;
        }
        unset($items,$item);
        // Identity, alternative sources and disabled destinations are global.
        // Expand only touched groups after that pass, never just the chosen item.
        $appWhere=$metaWhere='';$historyIds=null;
        if($focus){
            $appIds=[];$historyIds=[];
            foreach($groups as $gk=>$candidate){
                if(!array_intersect_key($candidate['items'],$focus)){unset($groups[$gk]);continue;}
                if($candidate['aid'])$appIds[(int)$candidate['aid']]=true;
                foreach($candidate['items'] as $key=>$_)$historyIds[]=(int)$key;
            }
            unset($candidate,$_);
            $filter=' IN ('.(implode(',',array_keys($appIds))?:'0').')';
            $appWhere=' WHERE id'.$filter;$metaWhere=' WHERE app_id'.$filter;
        }
        $suffix=$lock && $this->mysql?' FOR UPDATE':'';
        $apps=array_column($this->all("SELECT id,name,nickname,bt1a,bt2a,status FROM {$this->appsTable}$appWhere ORDER BY id".$suffix),null,'id');
        $metadata=$this->hasMulti()?array_column($this->all("SELECT * FROM {$this->mt('apps')}$metaWhere".$suffix),null,'app_id'):[];
        $history=$this->probeHistory($historyIds);
        $totals=['groups'=>count($groups),'duplicates'=>0,'alerts'=>0,'conflicts'=>0,'off'=>0,'pending'=>0];
        foreach($sources as $s)if(!$this->probeEnabled($cfg,$s))++$totals['off'];
        foreach($groups as &$g){
            $id=$g['aid'];$app=$apps[$id]??null;
            $m=($metadata[$id]??[])+['active_item'=>0,'locked_item'=>0,'auto_hidden'=>0,'active_url_hash'=>'','identity_key'=>'','note'=>''];
            if($id)unset($apps[$id],$metadata[$id]);
            $active=(int)$m['active_item'];$pin=(int)$m['locked_item'];
            if(!$active && $m['identity_key']==='')foreach($g['items'] as $key=>$r)if($r['local_app_id']){$active=$key;break;}
            $g+=['active'=>$active,'pin'=>$pin,'name'=>$app['name']??reset($g['items'])['name'],'version'=>$app['nickname']??'',
                'locked'=>$pin,'meta'=>$m,'status'=>$app['status']??'','issue'=>'','hidden'=>(int)$m['auto_hidden'],'ready'=>0];
            if(!$id)foreach($g['items'] as $candidate){
                if($candidate['mode']!=='separate' && $candidate['issue']==='本地已有同名或同标识应用，请确认关联')$g['conflict']=$candidate['issue'];
            }
            if($id && !$app)$g['conflict']='本地记录已删除';
            $emptyUrl=$app && trim((string)$app['bt1a'])==='';
            if($emptyUrl)$g['conflict']='本地下载地址为空，请人工核对';
            elseif($app && $m['active_url_hash']!=='' && $m['active_url_hash']!==hash('sha256',$app['bt1a']))$g['conflict']='本地下载地址已修改，保留手动设置';
            $best=0;$reasons=[];$invalid=false;$activeStable=false;$warnings=[];
            foreach($g['items'] as $key=>&$r){
                if($emptyUrl || ($app && $app['status']==='hidden' && !$m['auto_hidden']))$r['probe']=false;
                if($r['probe'] && (isset($veto[$this->probeKey($r['url'])]) || isset($veto[$this->probeKey($r['probe_url'])]))){$r['probe']=false;$r['veto']=true;}
                $probeHash=hash('sha256',$r['probe_url']);
                $health=$this->probeState($history,$r,$probeHash,$cfg);
                $r+=$health;
                if(!$lock)$r+=self::probeDetails($r,$health,$cfg);
                $published=$active===$key && $app;
                if($published && !$emptyUrl){
                    $old=$this->probeState($history,$r,$app['bt1a']===$r['url']?$probeHash:hash('sha256',$app['bt1a']),$cfg);
                    $invalid=$old['health']==='missing';
                    $activeStable=$r['enabled'] && !$invalid && ($r['present'] || $r['misses']<$cfg['missing']);
                }
                $reason='';
                if(!$r['enabled'])$reason='源已暂停';
                elseif(!$r['present'])$reason=$r['misses']>=$cfg['missing']?'上游已移除':'来源缺失 '.$r['misses'].'/'.$cfg['missing'];
                elseif(!empty($r['veto']) && $published && $app['bt1a']!==$r['url'])$reason='新地址受共享来源检测设置保护';
                elseif($r['health']==='missing')$reason='链接失效';
                elseif($r['health']==='pending'){$reason='等待检测';++$totals['pending'];}
                elseif($r['health']==='retry')$reason='待复查 '.$r['failures'].'/'.$cfg['failures'];
                elseif($r['health']==='uncertain')$reason=$r['probe_label']??'访问待核实';
                $cmp=$app?self::compareRelease($r['version'],$g['version']):0;
                if(!$reason && $cmp===null)$reason='版本无法比较';
                if(!$reason && $cmp<0 && !$cfg['downgrade'])$reason='保留较高版本';
                $r['reason']=$reason;
                if($reason){
                    if($published || !$app || !in_array($reason,['保留较高版本','源已暂停'],true))$reasons[]=$reason;
                    continue;
                }
                ++$g['ready'];
                if($pin && $pin!==$key)continue;
                if(!$pin && !$cfg['switch'] && $active && $key!==$active)continue;
                if(!$best){$best=$key;continue;}
                $other=$g['items'][$best];
                $ver=self::compareRelease($r['version'],$other['version']);
                if($ver===null){$warnings[]='候选版本无法比较';continue;}
                $pri=$r['priority']<=>$other['priority'];
                $prefer=$cfg['strategy']==='priority'?($pri?:$ver):($ver?:($cfg['strategy']==='latest'?0:$pri));
                if($prefer>0 || ($prefer===0 && $key===$active))$best=$key;
            }
            unset($r);
            if(!$id && in_array('候选版本无法比较',$warnings,true))$g['conflict']='候选版本无法比较，请单独选择需要的来源';
            if(!$best && !$g['conflict'] && $app && !$warnings && !$reasons)$warnings[]='没有符合策略的来源';
            if($active && !isset($g['items'][$active]))$warnings[]='原来源已解除';
            if($activeStable && !$pin && $best && $best!==$active){
                $old=$g['items'][$active];$new=$g['items'][$best];
                // Keep a working current release through a temporary disappearance,
                // or through 403, rate limiting and transport problems.
                if($old['reason'] && self::compareRelease($new['version'],$g['version'])<=0)$best=0;
            }
            // A removed source must never become a selectable candidate. Use
            // only the still approved local URL, after ordinary failover.
            $g['recovery']=0;
            $g['recoverable']=false;
            if(!$best && !$g['conflict'] && $app && isset($g['items'][$active])
                && $this->canRecoverOriginal($cfg,$g['items'][$active],$app,$m)){
                if($recoveryVeto===null)$recoveryVeto=$veto+$this->disabledCatalogKeys($cfg,$sources);
                $original=$g['items'][$active];
                $recoveryUrl=$app['bt1a']===$original['url']?$original['probe_url']:$app['bt1a'];
                if(!isset($recoveryVeto[$this->probeKey($app['bt1a'])]) && !isset($recoveryVeto[$this->probeKey($recoveryUrl)])){
                    $p=$history[$active][hash('sha256',$recoveryUrl)]??[];
                    $g['recoverable']=true;
                    $g['recovery']=min($cfg['recoveries'],(int)($p['recoveries']??0));
                }
            }
            if($pin && !$best)$warnings[]='锁定来源不可用';
            if($invalid && !$best)$warnings[]='当前下载地址失效';
            if($app && $app['status']==='hidden')$warnings[]=$m['auto_hidden']?'已自动下架':'管理员已禁用';
            $g['issue']=implode(' · ',array_unique(array_filter(array_merge([$g['conflict']],$warnings,$reasons))));
            $g['change']=$app && $best && ($g['version']!==$g['items'][$best]['version'] || $app['bt1a']!==$g['items'][$best]['url']);
            $g['best']=$g['conflict']?0:$best;
            $g['hide']=$app && !$g['conflict'] && $invalid && !$best && $cfg['hide'] && $app['status']==='normal';
            $g['signature']=hash('sha256',json_encode([$id,$active,$pin,$g['status'],$g['version'],$cfg['revision'],$g['hidden'],$g['recovery'],
                array_map(static function($r)use($sources){return [$r['id'],$r['hash'],$r['mode'],$r['version'],$r['health'],$sources[$r['source_id']]['revision']];},$g['items'])]));
            if($g['issue'])++$totals['alerts'];
            if($g['conflict'])++$totals['conflicts'];
            if(count($g['items'])>1)++$totals['duplicates'];
            // Each subscription belongs to one group. Release its old URL history
            // after signing, and never carry transport details into admin markup.
            foreach($g['items'] as $key=>$member){
                unset($history[$key]);
                if($admin)$g['items'][$key]=array_intersect_key($member,$visible);
            }
            if($admin)unset($g['meta'],$g['locked'],$g['hide'],$g['change']);
        }
        unset($g);
        return compact('groups','totals','cfg','sources');
    }

    private function rememberMulti(int $key,int $id,string $mode,int $misses):void {
        $this->query("REPLACE INTO {$this->mt('links')} (item_id,app_id,mode,misses) VALUES(?,?,?,?)",[$key,$id,$mode,$misses]);
    }
    private function storeMultiApp(int $id,array $m):void {
        $this->query("REPLACE INTO {$this->mt('apps')} (app_id,active_item,locked_item,auto_hidden,active_url_hash,identity_key,note) VALUES(?,?,?,?,?,?,?)",
            [$id,$m['active_item'],$m['locked_item'],$m['auto_hidden'],$m['active_url_hash'],$m['identity_key']?:bin2hex(random_bytes(32)),$m['note']]);
    }
    private function applyMulti(array $only,bool $publishOnly=false,?array $index=null,array $verifiedChanges=[]):array {
        $plan=$this->multiPlan(true,$only,$index);$cfg=$plan['cfg'];
        $sum=$this->summary()+['created'=>0,'updated'=>0,'switched'=>0,'hidden'=>0,'restored'=>0,'alerts'=>0];
        if(!$cfg['enabled'])return $sum;
        $writer=null;$rules=[];$hasPrices=$this->hasPrices();
        $winners=[];
        if($hasPrices && $only)foreach($plan['groups'] as $group){
            if($key=$group['best'])$winners[(int)$group['items'][$key]['source_id']][]=(int)$key;
        }
        foreach($plan['groups'] as $g){
            if($only && !array_intersect_key($g['items'],$only))continue;
            $id=$g['aid'];$m=$g['meta'];$best=$g['best'];$original=$m;
            // A replacement is authorized for this exact active item only.
            // Recheck under the publication lock, after the network phase.
            if($verifiedChanges && array_intersect_key($g['items'],$verifiedChanges)){
                if(!$id || !$best || !isset($verifiedChanges[$best]) || (int)$m['active_item']!==$best ||
                    $g['status']!=='normal' || !$g['change'] || !$m['active_url_hash'] ||
                    $verifiedChanges[$best]!==hash('sha256',$g['items'][$best]['probe_url'])){
                    ++$sum[$g['conflict']?'conflicts':'skipped'];continue;
                }
            }
            // Automatic scan publication never hides applications or publishes
            // an unchecked/uncertain candidate. Scheduled failover is unchanged.
            if($publishOnly && (!$best || $g['conflict'] || $g['items'][$best]['health']!=='ok')){
                ++$sum[$g['conflict']?'conflicts':'skipped'];continue;
            }
            if($g['issue'])++$sum['alerts'];
            if($g['conflict']){
                ++$sum['conflicts'];
                foreach($g['items'] as $item)if($item['issue']!==$g['conflict'])$this->query("UPDATE {$this->itemTable} SET issue=? WHERE id=?",[$g['conflict'],$item['id']]);
                continue;
            }
            if($id && $g['status']==='hidden' && !$g['hidden']){++$sum['skipped'];continue;}
            if(!$best && $g['recoverable'] && $g['recovery']>=$cfg['recoveries']){
                // The application and routing rows are locked by multiCatalog(true).
                // Do not copy stale upstream metadata, change prices or mark it present.
                $restored=$this->query("UPDATE {$this->appsTable} SET status='normal' WHERE id=? AND status='hidden'",[$id]);
                if($restored->rowCount()===1){
                    $m['auto_hidden']=0;
                    $this->storeMultiApp($id,$m);
                    $this->query("UPDATE {$this->mt('probes')} SET health='ok' WHERE item_id=? AND url_hash=? AND health LIKE 'ok:%'",[$m['active_item'],$m['active_url_hash']]);
                    ++$sum['restored'];
                    $this->multiLog("应用 #$id · 上游已移除，原地址连续 {$g['recovery']} 次检测正常，自动恢复上架");
                }
                continue;
            }
            if(!$best){
                ++$sum['skipped'];
                if($g['hide']){
                    if(!$m['active_item'])$m['active_item']=$g['active'];
                    $this->query("UPDATE {$this->appsTable} SET status='hidden' WHERE id=? AND status='normal'",[$id]);
                    $m['auto_hidden']=1;++$sum['hidden'];
                    $this->multiLog("应用 #$id · 已确认下载失效，自动下架");
                }
            }else{
                $r=$g['items'][$best];$sid=(int)$r['source_id'];
                $changed=$g['change'];
                // A same-version URL rotation is not a new release. Preserve
                // the original pricing, metadata, order and update timestamp.
                if($id && $changed && $r['health']==='ok' && (int)$m['active_item']===$best &&
                    $g['status']==='normal' && $g['version']===$r['version'] && $m['active_url_hash']!==$r['hash']){
                    $this->query("UPDATE {$this->appsTable} SET bt1a=? WHERE id=?",[$r['url'],$id]);
                    $this->query("UPDATE {$this->mt('apps')} SET active_url_hash=? WHERE app_id=? AND active_item=?",[$r['hash'],$id,$best]);
                    ++$sum['updated'];++$sum['applied'];
                    continue;
                }
                if($hasPrices && !isset($rules[$sid])){
                    $ids=$winners[$sid]??null;
                    $rules[$sid]=$this->priceRules($sid,$ids && count($ids)<900?$ids:null);
                }
                $rule=$rules[$sid][$best]??null;
                if(!$id || $changed || ($r['local_app_id'] && $rule)){
                    $payload=$this->value("SELECT payload FROM {$this->itemTable} WHERE id=?",[$best]);
                    $a=json_decode($payload,true,512,JSON_THROW_ON_ERROR);
                    $mode=$rule['pricing']??'inherit';
                    if($mode==='inherit')$mode=$rules[$sid][0]['pricing']??'free';
                    if(!$id){
                        if(!$writer)$writer=new XgpAppWriter($this->db,$this->appsTable,$this->opts,true);
                        $result=$writer->createSelected($a,$this->resolveLock($mode,$a),$r['mode']==='separate');
                        if(!$result){
                            ++$sum['conflicts'];
                            $notice='本地已有同名或同标识应用，请确认关联';
                            if($r['issue']!==$notice)$this->query("UPDATE {$this->itemTable} SET issue=? WHERE id=?",[$notice,$best]);
                            continue;
                        }
                        $id=$result;
                        $a['_created_app']=$id;
                        $payload=json_encode($a,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
                        $this->query("UPDATE {$this->itemTable} SET local_app_id=?,payload=? WHERE id=?",[$id,$payload,$best]);
                        $this->syncPrice($sid,$best,$rule,$mode,$a,['id'=>$id,'created'=>true,'local_lock'=>$this->resolveLock($mode,$a)]);
                        ++$sum['created'];
                    }else{
                        if($changed){
                            // Never change local pricing, description, sort, icon or ID on failover.
                            $f=$a['fields'];
                            $this->query("UPDATE {$this->appsTable} SET nickname=?,bt1a=?,bt2a=?,updatetime=? WHERE id=?",
                                [$f['nickname'],$f['bt1a'],$f['bt2a'],$a['release_ts']?:time(),$id]);
                            ++$sum['updated'];
                        }
                        if(!isset($verifiedChanges[$best]) && $rule && $r['local_app_id'] && $g['active']===$best){
                            $lock=$this->value("SELECT bt2b FROM {$this->appsTable} WHERE id=?",[$id]);
                            $this->syncPrice($sid,$best,$rule,$mode,$a,['id'=>$id,'created'=>false,'local_lock'=>(string)$lock==='1'?'1':'0']);
                        }
                    }
                }
                if($g['active'] && $g['active']!==$best){
                    ++$sum['switched'];
                    $this->multiLog("应用 #$id · 来源切换到源 #$sid");
                }
                if($m['auto_hidden'] && $cfg['restore'] && $r['health']==='ok'){
                    $this->query("UPDATE {$this->appsTable} SET status='normal' WHERE id=? AND status='hidden'",[$id]);
                    $m['auto_hidden']=0;++$sum['restored'];
                    $this->multiLog("应用 #$id · 下载恢复，自动上架");
                }
                $m['active_item']=$best;$m['active_url_hash']=$r['hash'];
                ++$sum['applied'];
            }
            if(!$id)continue;
            foreach($g['items'] as $key=>$item){
                if((int)$item['app_id']!==$id)$this->rememberMulti($key,$id,$item['mode'],$item['misses']);
                if($item['issue']!=='')$this->query("UPDATE {$this->itemTable} SET issue='' WHERE id=?",[$key]);
            }
            if($m!==$original)$this->storeMultiApp($id,$m);
        }
        return $sum;
    }
    // Admin-only decisions are bound to the reviewed version of the group.
    public function decideMulti(array $keys,string $action,array $signatures,int $target=0):int {
        $keys=$this->checkedIds($keys);
        return $this->tx(function()use($keys,$action,$signatures,$target){
            $plan=$this->multiCatalog(true);
            if(!$plan['cfg']['enabled'])$this->error('请先开启多源聚合');
            $byItem=[];
            foreach($plan['groups'] as $k=>$g)foreach($g['items'] as $id=>$r)$byItem[$id]=$k;
            foreach($keys as $key){
                $g=$plan['groups'][$byItem[$key]??'']??null;
                if(!$g || !is_string($signatures[$key]??null) || !hash_equals($g['signature'],$signatures[$key]))$this->error('目录已更新，请重新确认');
                $r=$g['items'][$key];$id=$g['aid'];$m=$g['meta'];
                if($action==='link'){
                    if($id || !$target || !isset($plan['groups']['a'.$target]) || $plan['groups']['a'.$target]['conflict'] || count($keys)!==1)$this->error('请选择已有的订阅应用进行关联');
                    $this->rememberMulti($key,$target,'manual',$r['misses']);
                    $this->query("UPDATE {$this->itemTable} SET issue='' WHERE id=?",[$key]);
                }elseif($action==='separate'){
                    if($r['local_app_id'] || ($id && ($g['active']===$key || $g['pin']===$key)))$this->error('当前来源、锁定来源或原始绑定不能直接拆分');
                    $this->rememberMulti($key,0,'separate',$r['misses']);
                }elseif($action==='exclude'){
                    $this->query("UPDATE {$this->itemTable} SET state='excluded',issue='',local_app_id=CASE WHEN bundle LIKE '@%' THEN local_app_id ELSE NULL END WHERE id=?",[$key]);
                    if($id && $g['pin']===$key)$m['locked_item']=0;
                    if($id && $g['active']===$key){$m['active_item']=0;$m['active_url_hash']='';}
                }elseif($id && in_array($action,['pin','unpin'],true)){
                    if($action==='pin' && ($r['reason'] || $g['conflict']))$this->error('此来源暂不可选');
                    $m['locked_item']=$action==='pin'?$key:0;
                }elseif($id && in_array($action,['hide','show'],true)){
                    if($action==='show' && (!$m['auto_hidden'] || !$g['best'] || $g['items'][$g['best']]['health']!=='ok'))$this->error('只能恢复检测正常的自动下架应用');
                    if($action==='hide' && $g['status']==='hidden' && !$m['auto_hidden'])$this->error('应用已经手动下架');
                    $this->query("UPDATE {$this->appsTable} SET status=? WHERE id=?",[$action==='show'?'normal':'hidden',$id]);
                    $m['auto_hidden']=0;
                }else $this->error('此操作不适用于所选来源');
                if($id && $m!==$g['meta']){
                    $this->storeMultiApp($id,$m);
                    $plan['groups'][$byItem[$key]]['meta']=$m;
                }
                $this->query("UPDATE {$this->sourcesTable} SET revision=revision+1 WHERE id=?",[$r['source_id']]);
                $this->multiLog("目录项 #$key · 管理员操作：".['link'=>'关联应用','separate'=>'独立应用','exclude'=>'解除订阅','pin'=>'锁定来源','unpin'=>'智能选择','hide'=>'手动下架','show'=>'恢复上架'][$action]);
            }
            if(!in_array($action,['hide','exclude'],true))$this->applyMulti(array_fill_keys($keys,true));
            return count($keys);
        });
    }
    /** Revalidate the admin's snapshot before selecting any network targets. */
    public function reviewMulti(array $keys,array $signatures,bool $currentOnly=false):array {
        $wanted=array_fill_keys($this->checkedIds($keys),true);
        $selected=[];
        foreach($this->multiCatalog(false,$wanted)['groups'] as $group){
            foreach(array_intersect_key($group['items'],$wanted) as $key=>$item){
                if(!is_string($signatures[$key]??null) || !hash_equals($group['signature'],$signatures[$key]))$this->error('目录已变更，请刷新后重新确认');
                if($currentOnly && (!$item['present'] || !$item['probe']))$this->error('选择包含已停用、缺失或不允许检测的来源，请重新选择');
                unset($wanted[$key]);
                $selected[$group['aid']]=$group['name'];
            }
        }
        if($wanted)$this->error('选择已失效，请刷新后重新选择');
        return $selected;
    }

    /** Optional daily CLI summary. Reserve the interval before contacting SMTP. */
    public function multiNotify(array $summary,int $failed,callable $send):bool {
        $cfg=$this->multiSettings();
        $alerts=(int)($summary['alerts']??0);$hidden=(int)($summary['hidden']??0);
        if(!$cfg['enabled'] || !$cfg['notify_enabled'] || !($failed || $alerts || $hidden))return false;
        $to='';
        if($cfg['notify_mode']==='custom')$to=$cfg['notify'];
        if($cfg['notify_mode']==='default'){
            require_once dirname(__DIR__).'/includes/xgp-mail.php';
            $to=xgpMailReadAdminInbox($this->db,$this->prefix.'xgp_mail_settings');
        }
        // A missing default must not consume the daily notification slot.
        if($to==='')return false;
        $reserved=$this->tx(function()use($cfg){
            if($this->multiSettings()['revision']!==$cfg['revision'])return false;
            if($this->value("SELECT 1 FROM {$this->mt('log')} WHERE stamp>? AND detail=?",[time()-86400,'已安排管理员异常简报']))return false;
            $this->multiLog('已安排管理员异常简报');
            return true;
        });
        if(!$reserved)return false;
        try{
            $send($to,'订阅源同步异常简报',"同步失败的源：$failed 个，需关注的应用：$alerts 个，自动下架：$hidden 个。请在后台「订阅源管理」核实。",compact('failed','alerts','hidden'));
            $this->multiLog('已提交管理员异常简报');
            return true;
        }catch(Throwable $e){$this->multiLog('异常简报未发送，请检查邮件中心设置');return false;}
    }
    /** Empty selection = one scheduled batch. Selection = strictly these items only. */
    public function runMulti(array $ids=[],bool $manual=false,bool $probe=true,?array $review=null):array {
        if($review!==null){
            $cfg=$this->multiSettings();
            if(!$manual || !$ids || !$probe || !$cfg['enabled'] || !$cfg['checks'])$this->error('请开启检测并选择需要复查的来源');
            $only=array_fill_keys($this->checkedIds($ids),true);
            if(count($only)>self::probeReviewLimit($cfg))$this->error('选择项超过本批复查上限，请分批提交');
            $lane=$this->takeJobLock('batch');
            if($lane===null)$this->error('后台正在处理一批地址，请稍后再复查');
            try{
                $this->prepareProbeNotes();
                $invalid=0;
                $count=$this->multiCheck($only,true,$review,$invalid);
                return ['checked'=>$count,'invalid'=>$invalid,'skipped'=>count($only)-$count];
            }finally{$this->releaseJobLock($lane);}
        }
        if(!$this->multiSettings()['enabled'])return $this->summary()+['checked'=>0];
        $only=$ids?array_fill_keys($this->checkedIds($ids),true):[];
        if($manual && !$only)$this->error('请先选择需要检测的来源');
        $count=$probe?$this->multiCheck($only,$manual):0;
        return $this->tx(function()use($count,$only){
            $sum=$this->applyMulti($only)+['checked'=>$count];
            $this->multiLog("检测 {$count} 项 · 新增 {$sum['created']} · 更新 {$sum['updated']} · 切源 {$sum['switched']} · 下架 {$sum['hidden']} · 恢复 {$sum['restored']} · 冲突 {$sum['conflicts']}");
            $before=time()-86400*$this->multiSettings()['retention'];
            $this->query("DELETE FROM {$this->mt('log')} WHERE stamp<?",[$before]);
            $p=$this->multiSettings();
            $old=min($before,time()-max($p['hours']*3600,$p['minutes']*60)-86400);
            $this->query("DELETE FROM {$this->mt('probes')} WHERE checked_at<? AND lease<?",[$old,time()]);
            if($this->hasProbeNotes())$this->query("DELETE FROM {$this->mt('notes')} WHERE checked_at<?",[$old]);
            return $sum;
        });
    }
}
