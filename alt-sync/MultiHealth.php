<?php
declare(strict_types=1);

/** The only outbound path for link checks. No queue can override a source veto. */
trait XgpMultiHealth {
    private function probeEnabled(array $cfg,array $source):bool {
        return !empty($cfg['enabled']) && !empty($cfg['checks']) && !empty($source['enabled']) && !empty($source['probe']);
    }
    // Load once per scan, never once per item. The default is the upstream URL.
    private function probeCdnRules(array $sources):array {
        $rules=[];
        if(!array_filter($sources,static fn($s)=>!empty($s['probe_cdn'])) || !$this->hasCdn())return [];
        foreach($this->all("SELECT source_id,enabled,kind,host,origin FROM {$this->cdnTable} WHERE enabled=1") as $row){
            $sid=(int)$row['source_id'];
            if(!empty($sources[$sid]['probe_cdn']))$rules[$sid]=$row+['url'=>$sources[$sid]['url']];
        }
        return $rules;
    }
    private function probeDestination(string $url,array $payload,?array $rule):string {
        if(!$rule || (isset($payload['source_url']) && $payload['source_url']!==$rule['url'])
            || !in_array((string)($payload['fields']['flag']??''),['','0'],true))return $url;
        $size=self::cdnSize($payload['fields']['bt2a']??null);
        return self::cdnDecision($rule,$rule['url'],$url,$size)['target']??$url;
    }
    private function probeKey(string $url):string {
        $url=explode('#',$this->urlIdentity($url),2)[0];
        $path=(string)parse_url($url,PHP_URL_PATH);
        if(preg_match('~/\.{1,2}(?:/|$)~D',$path)){
            $parts=[];
            foreach(explode('/',substr($path,1)) as $component){
                if($component==='..')array_pop($parts);
                elseif($component!=='.')$parts[]=$component;
            }
            if($component==='.'||$component==='..')$parts[]='';
            $url=substr_replace($url,'/'.implode('/',$parts),strpos($url,$path,strlen((string)parse_url($url,PHP_URL_SCHEME))+3),strlen($path));
        }
        return hash('sha256',$url);
    }
    private function probeSnapshot(array $sources):string {
        $versions=[];
        foreach($sources as $s)$versions[]=[(int)$s['id'],(int)$s['revision'],(int)$s['enabled'],(int)$s['probe']];
        return hash('sha256',json_encode($versions));
    }
    // Only an approved, still published URL belonging to the original active
    // item can earn recovery checks. A replacement candidate has its own hash.
    private function canRecoverOriginal(array $cfg,array $r,array $app,array $meta):bool {
        return $cfg['restore'] && $cfg['orphan_restore'] && $r['probe']
            && !$r['present'] && $r['misses']>=$cfg['missing']
            && $app['status']==='hidden' && $meta['auto_hidden']
            && (int)$meta['active_item']===(int)$r['id']
            && (!$meta['locked_item'] || (int)$meta['locked_item']===(int)$r['id'])
            && trim((string)$app['bt1a'])!==''
            && hash_equals((string)$meta['active_url_hash'],hash('sha256',$app['bt1a']));
    }
    // Negative key = still-published address after an upstream URL change.
    private function probeTargets(array $items,array $published,array $meta,array $cfg,?array $chunk=null):array {
        $targets=[];$blocked=[];
        foreach($items as $id=>$r){
            // Filter only eligible targets by destination, never vetoes. A
            // redirect may reach an entirely different disabled destination.
            if(!$r['probe']){
                $blocked[$this->probeKey($r['url'])]=1;
                $blocked[$this->probeKey($r['probe_url'])]=1;
            }
            elseif($r['aid'] && (!isset($published[$r['aid']]) || trim((string)$published[$r['aid']]['bt1a'])==='' ||
                ($published[$r['aid']]['status']==='hidden' && empty($meta[$r['aid']]['auto_hidden']))))continue;
            elseif($chunk===null || isset($chunk[$this->probeKey($r['probe_url'])])){
                $targets[$id]=['item'=>$id,'source_id'=>(int)$r['source_id'],'url'=>$r['probe_url'],'hash'=>hash('sha256',$r['probe_url'])];
            }
        }
        foreach($meta as $aid=>$m){
            $id=(int)$m['active_item']; $r=$items[$id]??null;
            if(!$r||!isset($published[$aid])||($published[$aid]['status']==='hidden' && !$m['auto_hidden']))continue;
            $url=(string)$published[$aid]['bt1a'];
            if(trim($url)==='')continue;
            $hash=hash('sha256',$url);
            if(!$r['probe'])$blocked[$this->probeKey($url)]=1;
            elseif($hash===$m['active_url_hash']){
                $key=$hash===$r['hash']?$id:-$id;
                if($key<0 && ($chunk===null || isset($chunk[$this->probeKey($url)]))){
                    $targets[$key]=['item'=>$id,'source_id'=>(int)$r['source_id'],'url'=>$url,'hash'=>$hash];
                }
                if(isset($targets[$key]) && $this->canRecoverOriginal($cfg,$r,$published[$aid],$m))
                    $targets[$key]['recovering']=true;
            }
        }
        return [$targets,$blocked];
    }
    private function probeHistory(?array $ids=null):array {
        $history=[];
        if($ids!==[] && $this->hasMulti()){
            $where=$ids===null?'':' WHERE item_id IN ('.implode(',',array_map('intval',$ids)).')';
            $q=$this->query("SELECT * FROM {$this->mt('probes')}$where");
            while($r=$q->fetch(PDO::FETCH_ASSOC)){
                // Existing VARCHAR(16), scoped by (item_id,url_hash). A legacy
                // "ok" has no streak. No DDL in cron, UI or upgrades.
                if(preg_match('/^ok:([1-9][0-9]?)$/D',$r['health'],$match)){
                    $r['health']='ok';
                    $r['recoveries']=(int)$match[1];
                }
                $history[$r['item_id']][$r['url_hash']]=$r;
            }
        }
        return $history;
    }
    private function probeState(array $history,array $r,string $hash,array $cfg):array {
        $p=$history[$r['id']][$hash]??[];
        $state=$p['health']??'pending';
        if(!$r['probe'])$state='off';
        elseif($state==='missing' && (int)$p['failures']<$cfg['failures'])$state='retry';
        return ['health'=>$state,'failures'=>(int)($p['failures']??0),'code'=>(int)($p['http_code']??0),'at'=>(int)($p['checked_at']??0)];
    }
    private function probeInventory(array $cfg,array $sources,?array $chunk=null):array {
        $items=$this->multiRows($cfg,$sources,true);
        $published=array_column($this->all("SELECT id,bt1a,status FROM {$this->appsTable}"),null,'id');
        $meta=array_column($this->all("SELECT app_id,active_item,locked_item,auto_hidden,active_url_hash FROM {$this->mt('apps')}"),null,'app_id');
        [$targets,$blocked]=$this->probeTargets($items,$published,$meta,$cfg,$chunk);
        unset($published,$meta);
        if($targets){
            $blocked+=$this->disabledCatalogKeys($cfg,$sources);
            // A prefix must never circumvent a disabled source's veto, including
            // during redirects to a destination outside the selected batch.
            if($blocked)foreach($items as $r){
                if($r['url']!==$r['probe_url'] && isset($blocked[$this->probeKey($r['url'])]))
                    $blocked[$this->probeKey($r['probe_url'])]=1;
            }
        }
        return [$items,$targets,$blocked];
    }
    private function disabledCatalogKeys(array $cfg,array $sources):array {
        $blocked=[];
        // Matching links from disabled catalogs are vetoed even if the second
        // copy lives in another feed or is reached through a redirect.
        $off=[];
        foreach($sources as $s)if(!$this->probeEnabled($cfg,$s))$off[]=(int)$s['id'];
        if($off){
            $q=$this->query("SELECT payload FROM {$this->itemTable} WHERE source_id IN (".implode(',',$off).") AND state<>'subscribed'");
            while(($v=$q->fetchColumn())!==false){
                $link=json_decode($v,true,512,JSON_THROW_ON_ERROR)['fields']['bt1a']??'';
                if($link!=='')$blocked[$this->probeKey($link)]=1;
            }
        }
        return $blocked;
    }
    private function probeGuard(array $cfg,array $sources):callable {
        $snapshot=$this->probeSnapshot($sources);
        return function()use($cfg,$snapshot):bool{
            $current=$this->multiSettings();
            return $current['revision']===$cfg['revision'] && $current['checks'] && $current['enabled']
                && $this->probeSnapshot($this->multiSources())===$snapshot;
        };
    }
    private function probeDue(array $prev,array $cfg,int $now,bool $manual,bool $recovering=false):bool {
        $at=(int)($prev['checked_at']??0);
        $confirming=$recovering && ($prev['recoveries']??0)<$cfg['recoveries'];
        $interval=(!$confirming && ($prev['health']??'')==='ok')?$cfg['hours']*3600:$cfg['minutes']*60;
        // Manual retries never shorten a 429 backoff or count twice in one minute.
        if($manual && (int)($prev['http_code']??0)!==429)$interval=60;
        return ($prev['lease']??0)<=$now && (!$at || $at+$interval<=$now);
    }
    /** Called inside the same short transaction as the eligibility check. */
    private function probeClaim(array $target,array $prev,int $now):array {
        $table=$this->mt('probes');
        $id=$target['item'];$hash=$target['hash'];$lease=$now+120;
        if(!$prev)$this->query("INSERT INTO $table(item_id,url_hash) VALUES(?,?)",[$id,$hash]);
        if(!$this->query("UPDATE $table SET lease=? WHERE item_id=? AND url_hash=? AND lease<=?",[$lease,$id,$hash,$now])->rowCount())return [];
        return $target+['lease'=>$lease,'failures'=>(int)($prev['failures']??0),'recoveries'=>(int)($prev['recoveries']??0)];
    }
    private function multiCheck(array $only,bool $manual):int {
        $cfg=$this->multiSettings();
        if(!$cfg['enabled']||!$cfg['checks'])return 0;
        $sources=$this->multiSources();
        [,$targets,$blocked]=$this->probeInventory($cfg,$sources);
        if(!$targets)return 0;
        $fresh=$this->probeGuard($cfg,$sources);
        $selected=$this->tx(function()use($targets,$cfg,$only,$manual,$blocked,$fresh){
            if(!$fresh())return [];
            $history=$this->probeHistory();$due=[];$now=time();
            foreach($targets as $key=>$t){
                $id=$t['item'];
                if($only && !isset($only[$id]))continue;
                if(isset($blocked[$this->probeKey($t['url'])]))continue;
                $prev=$history[$id][$t['hash']]??[];
                if($this->probeDue($prev,$cfg,$now,$manual,!empty($t['recovering'])))$due[$key]=(int)($prev['checked_at']??0);
            }
            asort($due,SORT_NUMERIC);$take=[];$used=[];
            foreach($due as $key=>$at){
                $t=$targets[$key];$id=$t['item'];$h=$t['hash'];
                if(isset($used[$h]))continue;
                $used[$h]=true;
                $claim=$this->probeClaim($t,$history[$id][$h]??[],$now);
                if($claim)$take[$key]=$claim;
                if(count($take)>=$cfg['batch'])break;
            }
            return $take;
        });
        unset($targets);
        $counts=[];
        $saved=$this->probeBatch($selected,$cfg,$blocked,$fresh,$counts);
        $this->logProbeReasons($counts,!$manual);
        return count($saved);
    }
    /** The network phase is shared by scheduled, selected and whole-catalog checks. */
    private function probeBatch(array $selected,array $cfg,array $blocked,callable $fresh,array &$counts):array {
        if(!$selected)return [];
        $table=$this->mt('probes');
        $urls=[];
        foreach($selected as $key=>$t)if(!isset($t['alias']))$urls[$key]=$t['url'];
        $allowed=function($key,$url)use($urls,$blocked,$fresh){
            return isset($urls[$key]) && !isset($blocked[$this->probeKey($url)]) && $fresh();
        };
        $results=[];
        try {
            require_once __DIR__.'/DownloadHealth.php';
            $check=$this->opts['multi_check']??'xgpDownloadChecks';
            $results=$check($urls,$cfg['timeout'],$cfg['parallel'],$allowed);
        } finally {
            $saved=$this->tx(function()use($selected,$results,$fresh,$table,$cfg){
                $keep=$fresh();$states=[];
                foreach($selected as $key=>$t){
                    $result=$results[$t['alias']??$key]??null;
                    $args=[$t['item'],$t['hash'],$t['lease']];
                    $where="WHERE item_id=? AND url_hash=? AND lease=?";
                    if(!$keep || !$result){
                        $this->query("UPDATE $table SET lease=0 $where",$args);
                        continue;
                    }
                    $code=(int)$result['code'];$state=$result['state'];
                    if(!in_array($state,['missing','ok'],true) || ($state==='missing' && !in_array($code,[404,410],true)))$state='uncertain';
                    if($state==='ok' && !in_array($code,[200,206],true))$state='uncertain';
                    // Commit progress exactly once with the leased result. All
                    // other outcomes replace the tag and break the streak.
                    $stored=$state;
                    if($state==='ok' && !empty($t['recovering'])){
                        $stored='ok:'.min($cfg['recoveries'],$t['recoveries']+1);
                    }
                    $updated=$this->query("UPDATE $table SET lease=0,health=?,http_code=?,checked_at=?,failures=".
                        ($state==='missing'?'failures+1':'0')." $where",array_merge([$stored,$code,time()],$args))->rowCount();
                    if($updated)$states[$key]=$state==='missing' && $t['failures']+1<$cfg['failures']?'retry':$state;
                }
                return $states;
            });
        }
        // Use the committed state and the alias's own source. No counting a
        // dropped result, revoked lease, skipped redirect or failed transaction.
        foreach($saved as $key=>$state){
            if($state!=='uncertain')continue;
            $t=$selected[$key];$sid=$t['source_id'];
            $reason=\Xgp\DownloadHealth\reasonKey($results[$t['alias']??$key]);
            $counts[$sid][$reason]=($counts[$sid][$reason]??0)+1;
        }
        return $saved;
    }

    private function logProbeReasons(array $counts,bool $automatic):void {
        if(!$counts)return;
        // The final batch may have been skipped, with reasons from an earlier request.
        require_once __DIR__.'/DownloadHealth.php';
        $kind=$automatic?'自动检测':'手动检测';
        foreach($counts as $sid=>$reasons){
            arsort($reasons,SORT_NUMERIC);
            $total=array_sum($reasons);$other=$total;$parts=[];
            // Bound each source's log line, including when HTTP codes vary widely.
            foreach(array_slice($reasons,0,10,true) as $key=>$n){
                $parts[]=\Xgp\DownloadHealth\reasonLabel((string)$key).' × '.(int)$n;
                $other-=$n;
            }
            if($other>0)$parts[]='其他 × '.$other;
            $this->multiLog($kind.' · 源 #'.(int)$sid.' · 待核实 '.$total.' 项：'.implode('、',$parts));
        }
    }

    // Durable tasks call this while committing the final lease-checked checkpoint.
    private function logMultiScanCompletion(array $job):void {
        $automatic=!empty($job['automatic']);
        $this->logProbeReasons($job['reason_counts']??[],$automatic);
        $kind=$automatic?'自动检测':'手动检测';
        $this->multiLog("{$kind}完成 · 正常 {$job['ok']} · 失效 {$job['missing']} · 待复查 {$job['retry']} · 待核实 {$job['uncertain']} · 跳过 {$job['skipped']}");
    }

    private function scanMatches(string $scope,int $sid,array $item,array $history):bool {
        if($scope==='all' || $scope==='selected')return true;
        if($scope==='source')return (int)$item['source_id']===$sid;
        $health=$history[$item['item']??$item['id']][$item['hash']]['health']??'pending';
        if($scope==='pending')return $health==='pending';
        // Missing includes both confirmed failures and the retry phase.
        return $scope==='issues' && in_array($health,['missing','uncertain'],true);
    }

    /**
     * Snapshot a finite list of subscribed links, independent of UI pagination.
     * Only the server stores the job. Its queue contains digests and signed item
     * IDs, never URLs. No lease, log entry, outbound request or application write.
     */
    public function startMultiScan(string $scope,int $sid=0,array $ids=[]):array {
        if(!in_array($scope,['all','source','issues','pending','selected'],true))$this->error('请选择有效的检测范围');
        $only=$scope==='selected'?array_fill_keys($ids,true):[];
        $cfg=$this->multiSettings();
        if(!$cfg['enabled'] || !$cfg['checks'])$this->error('请先开启多源聚合和下载地址检测总开关');
        $sources=$this->multiSources();
        if($scope!=='source')$sid=0;
        elseif(!isset($sources[$sid]) || !$this->probeEnabled($cfg,$sources[$sid]))$this->error('该订阅源未启用或不允许检测');
        $job=['scope'=>$scope,'sid'=>$sid,'total'=>0,'done'=>0,'ok'=>0,'missing'=>0,'retry'=>0,
            'uncertain'=>0,'reason_counts'=>[],'skipped'=>0,'stopped'=>false,'finished'=>false,'queue'=>[],
            'started'=>time(),'revision'=>$cfg['revision'],'snapshot'=>$this->probeSnapshot($sources)];
        [$items,$targets,$blocked]=$this->probeInventory($cfg,$sources);
        $history=in_array($scope,['pending','issues'],true)?$this->probeHistory():[];
        // Count disabled and manually hidden items as skipped, not failed.
        foreach($items as $key=>$r){
            if(($scope!=='selected' || isset($only[$r['id']])) && !isset($targets[$key]) && $this->scanMatches($scope,$sid,$r,$history)){
                ++$job['total'];++$job['skipped'];
            }
        }
        unset($items);
        foreach($targets as $key=>$t){
            if(($scope==='selected' && !isset($only[$t['item']])) || !$this->scanMatches($scope,$sid,$t,$history))continue;
            ++$job['total'];
            $digest=$this->probeKey($t['url']);
            if(isset($blocked[$digest]))++$job['skipped'];
            else $job['queue'][$digest][]=$key;
        }
        $job['done']=$job['skipped'];
        $job['finished']=!$job['queue'];
        return $job;
    }

    /** One request per distinct destination. Scope limits writes, never the
     * shared-address veto, active leases or server backoff on a matching URL. */
    private function scanClaims(array $job,array $chunk,array $cfg,array $sources,callable $fresh,bool $wait=false):array {
        [,$targets,$blocked]=$this->probeInventory($cfg,$sources,$chunk);
        $matches=$ids=[];
        foreach($targets as $key=>$t){
            $digest=$this->probeKey($t['url']);
            if(isset($blocked[$digest]))continue;
            $matches[$digest][$key]=$t;
            // Include every alias across sources, not just IDs in the requested scope.
            $ids[$t['item']]=true;
        }
        unset($targets);
        $deferred=[];
        $selected=$this->tx(function()use($job,$chunk,$cfg,$ids,$matches,$fresh,$wait,&$deferred){
            if(!$fresh())return [];
            $history=$this->probeHistory(array_keys($ids));
            $take=[];$now=time();
            foreach($matches as $digest=>$group){
                foreach($group as $t){
                    $prev=$history[$t['item']][$t['hash']]??[];
                    if($wait && ($prev['lease']??0)>$now){$deferred[$digest]=true;continue 2;}
                    if(($prev['checked_at']??0)>=$job['started'] || !$this->probeDue($prev,$cfg,$now,empty($job['automatic']),!empty($t['recovering'])))continue 2;
                }
                $primary=null;
                foreach($chunk[$digest] as $key){
                    if(!isset($group[$key]))continue;
                    $t=$group[$key];$id=$t['item'];$hash=$t['hash'];
                    if(!$this->scanMatches($job['scope'],$job['sid'],$t,$history))continue;
                    $claim=$this->probeClaim($t,$history[$id][$hash]??[],$now);
                    if(!$claim)$this->error('检测任务发生变更，请重试');
                    if($primary===null)$primary=$key;
                    else $claim['alias']=$primary;
                    $take[$key]=$claim;
                }
            }
            return $take;
        });
        return [$selected,$blocked,$deferred];
    }

    private function stopMultiScan(array $job):array {
        $job['queue']=[];
        $job['skipped']+=$job['total']-$job['done'];
        $job['done']=$job['total'];
        $job['finished']=$job['stopped']=true;
        return $job;
    }

    /** Consume at most one bounded batch. No catalog refresh or source changes. */
    public function stepMultiScan(array $job,bool $publish=false,?callable $valid=null):array {
        if(!empty($job['finished']))return $job;
        if(empty($job['queue']) || !is_array($job['queue']))$this->error('检测任务已失效，请重新开始');
        $cfg=$this->multiSettings();
        if(!$cfg['enabled'] || !$cfg['checks'] || $cfg['revision']!==$job['revision'])return $this->stopMultiScan($job);
        $sources=$this->multiSources();
        if($this->probeSnapshot($sources)!==$job['snapshot'])return $this->stopMultiScan($job);
        $guard=$this->probeGuard($cfg,$sources);
        $fresh=static fn():bool=>$guard() && ($valid===null || $valid());
        // Reserve time for all waves within the transport's 25-second budget.
        $size=min($cfg['batch'],$cfg['parallel']*max(1,intdiv(24,$cfg['timeout'])));
        $chunk=array_slice($job['queue'],0,$size,true);
        [$selected,$blocked,$deferred]=$this->scanClaims($job,$chunk,$cfg,$sources,$fresh,$publish);
        $job['reason_counts']=$job['reason_counts']??[];
        $saved=$this->probeBatch($selected,$cfg,$blocked,$fresh,$job['reason_counts']);
        if($publish){
            $only=[];foreach($chunk as $digest=>$keys)if(!isset($deferred[$digest]))foreach($keys as $key)$only[abs((int)$key)]=true;
            $sum=$only?$this->tx(function()use($only,$fresh){return $fresh()?$this->applyMulti($only,true):[];}):[];
            foreach(['created','updated','switched','restored','conflicts'] as $key)$job[$key]=($job[$key]??0)+($sum[$key]??0);
        }
        foreach($chunk as $digest=>$keys){
            if(isset($deferred[$digest]))continue;
            unset($job['queue'][$digest]);
            foreach($keys as $key){
                ++$job['done'];
                ++$job[$saved[$key]??'skipped'];
            }
        }
        if(!$fresh())return $this->stopMultiScan($job);
        if(!$job['queue']){
            $job['finished']=true;
            if($valid===null)$this->logMultiScanCompletion($job);
        }
        return $job;
    }
}
