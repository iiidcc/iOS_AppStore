<?php
declare(strict_types=1);
require_once __DIR__.'/DownloadHealth.php';

/** The only outbound path for link checks. No queue can override a source veto. */
trait XgpMultiHealth {
    // Optional diagnostics are separate from health, leases and 404 streaks.
    // A worker already running at upgrade time can still read/write every row.
    private $probeNotesReady=false;
    private function hasProbeNotes():bool {
        return $this->probeNotesReady || ($this->probeNotesReady=$this->tableExists('xgp_multi_notes'));
    }
    /** Explicit admin setup only. A legacy database works without any DDL on reads or cron. */
    public function prepareProbeNotes():void {
        if(!$this->hasMulti() || $this->hasProbeNotes())return;
        if($this->db->inTransaction())throw new LogicException('Probe setup cannot run in a transaction');
        $end=$this->mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4':'';
        $this->db->exec("CREATE TABLE IF NOT EXISTS {$this->mt('notes')} (
            item_id BIGINT NOT NULL,url_hash CHAR(64) NOT NULL,checked_at BIGINT NOT NULL,
            reason VARCHAR(32) NOT NULL,PRIMARY KEY(item_id,url_hash))$end");
        $this->probeNotesReady=true;
    }
    public static function probeKinds():array {
        return ['bad_escape'=>'地址编码不完整','http_400'=>'HTTP 400 请求错误','nofile'=>'接口提示文件或路径不存在',
            'auth'=>'访问受限','expired'=>'链接或授权过期','busy'=>'请求受限或过于频繁','api'=>'其他接口数据',
            'html'=>'返回网页','file'=>'未确认文件','network'=>'网络或连接异常','other'=>'其他待核实',
            'retry'=>'待复查','missing'=>'已失效','pending'=>'等待检测','off'=>'未参与检测','ok'=>'正常'];
    }
    public static function probeReviewLimit(array $cfg):int {
        return min($cfg['batch'],$cfg['parallel']*max(1,intdiv(24,$cfg['timeout'])));
    }
    private static function probeDetails(array $r,array $h,array $cfg):array {
        $state=$h['health'];$code=$h['code'];$kind=$state;
        $label=self::probeKinds()[$state]??'';
        if($state==='uncertain'){
            $why=$h['diagnostic']?:($code>=100 && $code<=599?'http_'.$code:'unknown');
            $label=\Xgp\DownloadHealth\reasonLabel($why);
            if(\Xgp\DownloadHealth\hasInvalidEncoding($r['probe_url']) || $why==='bad_escape'){
                $kind='bad_escape';$label=($code?"HTTP $code · ":'').'地址编码不完整';
            }elseif($code===400)$kind='http_400';
            elseif($code===401 || $code===403)$kind='auth';
            elseif($code===429)$kind='busy';
            elseif(preg_match('/^http_(?:200|206)_(nofile|auth|expired|busy|api|html)$/D',$why,$m))$kind=$m[1];
            elseif($code===200 || $code===206)$kind='file';
            elseif(in_array($why,['timeout','connect','dns','tls','interrupted','transport'],true))$kind='network';
            else $kind='other';
            if($why==='unknown')$label='未记录具体原因，复查后更新';
        }elseif($code && ($state==='missing' || $state==='retry'))$label.=" · HTTP $code";
        $next=0;
        if($h['at'] && $kind!=='off' && $kind!=='bad_escape'){
            $next=$h['at']+self::probeInterval(['health'=>$state,'http_code'=>$code,'diagnostic'=>$h['diagnostic'],
                'url_hash'=>hash('sha256',$r['probe_url'])],$cfg,false,false,!empty($r['aid']));
        }
        return ['probe_kind'=>$kind,'probe_label'=>$label,'probe_next'=>$next];
    }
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
    private function probeTargets(iterable $items,array $published,array $meta,array $cfg,?array $chunk=null,?callable $skip=null):array {
        $targets=$blocked=$prefix=$active=[];
        foreach($meta as $m)if($m['active_item'])$active[(int)$m['active_item']]=null;
        foreach($items as $id=>$r){
            // Retain only rows that may have a previous approved URL.
            if(array_key_exists($id,$active))$active[$id]=$r;
            if($chunk===null && $r['url']!==$r['probe_url'])
                $prefix[]=[$this->probeKey($r['url']),$this->probeKey($r['probe_url'])];
            // Filter only eligible targets by destination, never vetoes. A
            // redirect may reach an entirely different disabled destination.
            if(!$r['probe']){
                if($skip)$skip($r);
                $blocked[$this->probeKey($r['url'])]=1;
                $blocked[$this->probeKey($r['probe_url'])]=1;
            }
            elseif($r['aid'] && (!isset($published[$r['aid']]) || trim((string)$published[$r['aid']]['bt1a'])==='' ||
                ($published[$r['aid']]['status']==='hidden' && empty($meta[$r['aid']]['auto_hidden'])))){
                if($skip)$skip($r);
                continue;
            }
            elseif($chunk===null || isset($chunk[$this->probeKey($r['probe_url'])])){
                $targets[$id]=['item'=>$id,'source_id'=>(int)$r['source_id'],'url'=>$r['probe_url'],'hash'=>hash('sha256',$r['probe_url']),'linked'=>!empty($r['aid'])];
            }
        }
        foreach($meta as $aid=>$m){
            $id=(int)$m['active_item']; $r=$active[$id]??null;
            if(!$r||!isset($published[$aid])||($published[$aid]['status']==='hidden' && !$m['auto_hidden']))continue;
            $url=(string)$published[$aid]['bt1a'];
            if(trim($url)==='')continue;
            $hash=hash('sha256',$url);
            if(!$r['probe'])$blocked[$this->probeKey($url)]=1;
            elseif($hash===$m['active_url_hash']){
                // Identify replacements by the approved raw URL. Changing a
                // detection CDN alone must not schedule a catalog replacement.
                if($hash!==$r['hash'] && isset($targets[$id]) && $r['present'] && $r['aid']===$aid
                    && $published[$aid]['status']==='normal' && (!$m['locked_item'] || (int)$m['locked_item']===$id)){
                    $targets[$id]['replacement']=true;
                }
                $key=$hash===$r['hash']?$id:-$id;
                if($key<0 && ($chunk===null || isset($chunk[$this->probeKey($url)]))){
                    $targets[$key]=['item'=>$id,'source_id'=>(int)$r['source_id'],'url'=>$url,'hash'=>$hash,'linked'=>true];
                }
                if(isset($targets[$key]) && $this->canRecoverOriginal($cfg,$r,$published[$aid],$m))
                    $targets[$key]['recovering']=true;
            }
        }
        return [$targets,$blocked,$prefix];
    }
    private function probeHistory(?array $ids=null):array {
        $history=[];
        if($ids!==[] && $this->hasMulti()){
            $where=$ids===null?'':' WHERE p.item_id IN ('.implode(',',array_map('intval',$ids)).')';
            foreach($this->scanRows($this->probeHistorySql().$where) as $r){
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
    private function probeHistorySql():string {
        $from=" FROM {$this->mt('probes')} p";
        if(!$this->hasProbeNotes())return 'SELECT p.*'.$from;
        return "SELECT p.*,d.reason AS diagnostic".$from." LEFT JOIN {$this->mt('notes')} d
            ON p.health='uncertain' AND d.item_id=p.item_id AND d.url_hash=p.url_hash AND d.checked_at=p.checked_at";
    }
    private function probeState(array $history,array $r,string $hash,array $cfg):array {
        $p=$history[$r['id']][$hash]??[];
        $state=$p['health']??'pending';
        if(!$r['probe'])$state='off';
        elseif($state==='missing' && (int)$p['failures']<$cfg['failures'])$state='retry';
        return ['health'=>$state,'failures'=>(int)($p['failures']??0),'code'=>(int)($p['http_code']??0),'at'=>(int)($p['checked_at']??0),'diagnostic'=>$p['diagnostic']??''];
    }
    // Per worker, per job. No queues, URLs, payloads or application status are
    // persisted here. Changes to a source or the global settings invalidate it.
    private $scanRunId=null,$scanIndex=null;

    private static function scanRoot(array &$parent,int $id):int {
        while(isset($parent[$id])){
            $next=$parent[$id];
            $id=$parent[$id]=$parent[$next]??$next;
        }
        return $id;
    }
    private function batchIndex(array $job,array $cfg,array $sources,bool $publish):array {
        $stamp=[$this->scanRunId,$job['snapshot'],$cfg['revision'],$publish];
        if($this->scanRunId!==null && ($this->scanIndex['stamp']??null)===$stamp)return $this->scanIndex;
        $this->scanIndex=null;
        $alias=$veto=$prefix=$raw=$owners=$parent=$members=[];
        foreach($this->multiItemRows($cfg,$sources,!$publish,null) as $id=>$r){
            $dest=$this->probeKey($r['probe_url']);
            $key=hex2bin($dest);
            if(!isset($alias[$key]))$alias[$key]=$id;
            elseif(is_array($alias[$key]))$alias[$key][]=$id;
            else $alias[$key]=[$alias[$key],$id];
            $origin=$r['url']===$r['probe_url']?$dest:$this->probeKey($r['url']);
            if($origin!==$dest)$prefix[]=[$origin,$dest];
            if(!$r['probe'])$veto[$origin]=$veto[$dest]=true;
            $raw[$id]=$r['probe']?hex2bin($r['hash']):false;
            if(!$publish)continue;

            // Union all possible competitors, including transitive conflicts.
            // Grouping itself will be rerun on fresh rows in primary-key order.
            // Automatic publication only links members of an existing component.
            $keys=['n'.$r['namekey']];
            if($r['exact']!=='')$keys[]='b'.$r['exact'];
            if($r['aid'])$keys[]='a'.$r['aid'];
            foreach($keys as $identity){
                if(!isset($owners[$identity])){$owners[$identity]=$id;continue;}
                $a=self::scanRoot($parent,$id);
                $b=self::scanRoot($parent,$owners[$identity]);
                if($a!==$b)$parent[max($a,$b)]=min($a,$b);
            }
        }
        unset($owners);
        $root=[];
        foreach($parent as $id=>$_){
            $root[$id]=self::scanRoot($parent,$id);
            $members[$root[$id]][]=$id;
        }
        unset($parent);
        $offCatalog=$this->disabledCatalogKeys($cfg,$sources);
        $index=compact('stamp','alias','veto','prefix','raw','root','members','offCatalog');
        if($this->scanRunId!==null)$this->scanIndex=$index;
        return $index;
    }

    private function batchTargets(array $cfg,array $sources,array $chunk,array $index):array {
        $ids=$aids=[];
        foreach($chunk as $digest=>$keys){
            foreach($keys as $id)$ids[abs((int)$id)]=true;
            foreach((array)($index['alias'][hex2bin($digest)]??[]) as $id)$ids[$id]=true;
        }
        // Active and manually changed URLs are mutable without a feed revision.
        // Stream only routing fields, not the local catalog or full feed rows.
        $blocked=$index['veto']+$index['offCatalog'];
        $sql="SELECT m.app_id,m.active_item,m.active_url_hash,c.bt1a
            FROM {$this->mt('apps')} m JOIN {$this->appsTable} c ON c.id=m.app_id
            WHERE m.active_item>0 AND (c.status<>'hidden' OR m.auto_hidden<>0)";
        foreach($this->scanRows($sql) as $m){
            $id=(int)$m['active_item'];
            $raw=$index['raw'][$id]??null;
            if($raw===null || trim((string)$m['bt1a'])==='')continue;
            if($raw===false){$blocked[$this->probeKey($m['bt1a'])]=true;continue;}
            // A changed publishing URL is eligible only if still approved.
            if(bin2hex($raw)!==$m['active_url_hash'] &&
                hash('sha256',$m['bt1a'])===$m['active_url_hash'] && isset($chunk[$this->probeKey($m['bt1a'])])){
                $ids[$id]=true;
            }
            if(isset($ids[$id]))$aids[(int)$m['app_id']]=true;
        }
        $items=$this->multiRows($cfg,$sources,true,array_keys($ids));
        foreach($items as $r)if($r['aid'])$aids[$r['aid']]=true;
        $published=$meta=[];
        if($aids){
            $list=implode(',',array_keys($aids));
            $published=array_column($this->all("SELECT id,bt1a,status FROM {$this->appsTable} WHERE id IN ($list)"),null,'id');
            $meta=array_column($this->all("SELECT app_id,active_item,locked_item,auto_hidden,active_url_hash FROM {$this->mt('apps')} WHERE app_id IN ($list)"),null,'app_id');
        }
        [$targets,$extra]=$this->probeTargets($items,$published,$meta,$cfg,$chunk);
        $blocked+=$extra;
        if($blocked)foreach($index['prefix'] as [$from,$to])if(isset($blocked[$from]))$blocked[$to]=true;
        return [$targets,$blocked];
    }

    private function probeInventory(array $cfg,array $sources,?callable $skip=null):array {
        $items=$this->multiItemRows($cfg,$sources,true,null);
        $published=array_column($this->all("SELECT id,bt1a,status FROM {$this->appsTable}"),null,'id');
        $meta=array_column($this->all("SELECT app_id,active_item,locked_item,auto_hidden,active_url_hash FROM {$this->mt('apps')}"),null,'app_id');
        [$targets,$blocked,$prefix]=$this->probeTargets($items,$published,$meta,$cfg,null,$skip);
        unset($published,$meta,$items);
        if($targets){
            $blocked+=$this->disabledCatalogKeys($cfg,$sources);
            // A prefix must never circumvent a disabled source's veto, including
            // during redirects to a destination outside the selected batch.
            if($blocked)foreach($prefix as [$from,$to])if(isset($blocked[$from]))$blocked[$to]=true;
        }
        return [$targets,$blocked];
    }
    private function disabledCatalogKeys(array $cfg,array $sources):array {
        $blocked=[];
        // Matching links from disabled catalogs are vetoed even if the second
        // copy lives in another feed or is reached through a redirect.
        $off=[];
        foreach($sources as $s)if(!$this->probeEnabled($cfg,$s))$off[]=(int)$s['id'];
        if($off){
            $sql="SELECT payload FROM {$this->itemTable} WHERE source_id IN (".implode(',',$off).") AND state<>'subscribed'";
            foreach($this->scanRows($sql) as $row){
                $link=json_decode($row['payload'],true,512,JSON_THROW_ON_ERROR)['fields']['bt1a']??'';
                if($link!=='')$blocked[$this->probeKey($link)]=1;
            }
        }
        return $blocked;
    }
    private function probeGuard(array $cfg,array $sources):callable {
        $snapshot=$this->probeSnapshot($sources);
        return function()use($cfg,$snapshot):bool{
            $current=$this->multiSettings();
            if($current['revision']!==$cfg['revision'] || !$current['checks'] || !$current['enabled'])return false;
            // Do not look up pricing, descriptions or credentials for every request.
            $rows=$this->all("SELECT s.id,s.revision,s.enabled,CASE WHEN m.probe IN (1,2) THEN 1 ELSE 0 END AS probe
                FROM {$this->sourcesTable} s LEFT JOIN {$this->mt('sources')} m ON m.source_id=s.id ORDER BY s.id");
            return $this->probeSnapshot($rows)===$snapshot;
        };
    }
    private static function probeInterval(array $prev,array $cfg,bool $manual,bool $recovering=false,bool $linked=false):int {
        $confirming=$recovering && ($prev['recoveries']??0)<$cfg['recoveries'];
        $interval=(!$confirming && ($prev['health']??'')==='ok')?$cfg['hours']*3600:$cfg['minutes']*60;
        $code=(int)($prev['http_code']??0);
        $detail=$prev['diagnostic']??'';
        // Never shorten a rate limit, even for an explicit retry.
        if($code===429 || preg_match('/_busy$/D',$detail))return $interval;
        if($manual)return 60;
        if(!$linked && !$recovering && ($prev['health']??'')==='uncertain'){
            // A deferred candidate stays uncertain. Keep linked apps and recovery
            // checks on the configured schedule. New URLs have no matching history.
            if(in_array($detail,['invalid_url','unsafe_dns'],true))return max(86400,$interval);
            $seed=(int)hexdec(substr($prev['url_hash']??'0',0,6));
            if(preg_match('/^http_(?:200|206)_(?:api|html|signature|range)$/D',$detail))
                return max(21600+$seed%3600,$interval);
            if($detail==='tls')return max(7200+$seed%3600,$interval);
            // Spread simultaneous transient failures over subsequent rounds.
            if(in_array($detail,['redirect','timeout','connect','interrupted'],true))
                return max(1800+$seed%5400,$interval);
            if(preg_match('/_nofile$/D',$detail))return max(86400,$interval);
            if(in_array($code,[400,401,403],true) || preg_match('/_(?:expired|auth)$/D',$detail))return max(21600,$interval);
        }
        return $interval;
    }
    private function probeDue(array $prev,array $cfg,int $now,bool $manual,array $target):bool {
        $at=(int)($prev['checked_at']??0);
        if(($prev['lease']??0)>$now)return false;
        if(!$at)return true;
        if(!$manual && ($prev['health']??'')==='uncertain' && \Xgp\DownloadHealth\hasInvalidEncoding($target['url']))return false;
        return $at+self::probeInterval($prev,$cfg,$manual,!empty($target['recovering']),!empty($target['linked']))<=$now;
    }
    // A candidate's extended delay is local to that row. A lease, another
    // job's fresh result, and the ordinary retry/rate limit still apply to
    // every alias, even one that was not selected for this scan.
    private function localProbeDelay(array $prev,array $cfg,int $now,bool $manual,array $t):bool {
        if($manual || !empty($t['linked']) || !empty($t['recovering']) || ($prev['health']??'')!=='uncertain')return false;
        $t['linked']=true;
        return $this->probeDue($prev,$cfg,$now,false,$t);
    }
    /** Called inside the same short transaction as the eligibility check. */
    private function probeClaim(array $target,array $prev,int $now):array {
        $table=$this->mt('probes');
        $id=$target['item'];$hash=$target['hash'];$lease=$now+120;
        if(!$prev)$this->query("INSERT INTO $table(item_id,url_hash) VALUES(?,?)",[$id,$hash]);
        if(!$this->query("UPDATE $table SET lease=? WHERE item_id=? AND url_hash=? AND lease<=?",[$lease,$id,$hash,$now])->rowCount())return [];
        // A failed HEAD can consume the entire time budget. For an unlinked
        // candidate retry the same pinned, size-bounded GET used for replacements.
        if(empty($target['linked']) && empty($target['recovering']) && ($prev['health']??'')==='uncertain'
            && in_array($prev['diagnostic']??'',['timeout','redirect','http_200_api','http_206_api',
                'http_200_signature','http_206_signature','http_206_range'],true)){
            $target['verify_first']=true;
        }
        return $target+['lease'=>$lease,'failures'=>(int)($prev['failures']??0),'recoveries'=>(int)($prev['recoveries']??0)];
    }
    private function multiCheck(array $only,bool $manual,?array $review=null,?int &$invalid=null):int {
        $cfg=$this->multiSettings();
        if(!$cfg['enabled']||!$cfg['checks'])return 0;
        $sources=$this->scanSources();
        $fresh=$this->probeGuard($cfg,$sources);
        if($review!==null){
            if(!$manual || !$only || count($only)>self::probeReviewLimit($cfg))$this->error('请按本批允许的数量选择复查项');
            $this->reviewMulti(array_keys($only),$review,true);
        }
        [$targets,$blocked]=$this->probeInventory($cfg,$sources);
        if(!$targets)return 0;
        // One request covers matching aliases, but only explicitly selected
        // records may be updated. Other aliases can still veto an active lease
        // or rate limit. A selected review never touches a previous live URL.
        $keys=$ids=[];
        foreach($targets as $key=>$t){
            if($only && !isset($only[$t['item']]) || ($review!==null && $key<0))continue;
            if($only){
                $digest=$this->probeKey($t['url']);
                if(!isset($blocked[$digest]))$keys[$digest]=true;
            }
        }
        if($only && !$keys)return 0;
        $groups=[];
        foreach($targets as $key=>$t){
            $digest=$this->probeKey($t['url']);
            if($only && !isset($keys[$digest]) || isset($blocked[$digest]))continue;
            if($only)$ids[$t['item']]=true;
            if(!isset($groups[$digest]))$groups[$digest]=$key;
            elseif(is_array($groups[$digest]))$groups[$digest][]=$key;
            else $groups[$digest]=[$groups[$digest],$key];
        }
        unset($keys);
        $selected=$this->tx(function()use($targets,$cfg,$only,$manual,$fresh,$review,$groups,$ids){
            if(!$fresh())return [];
            $history=$this->probeHistory($only?array_keys($ids):null);$due=$postponed=[];$now=time();
            foreach($groups as $digest=>$keys){
                $oldest=PHP_INT_MAX;
                foreach((array)$keys as $key){
                    $t=$targets[$key];
                    $prev=$history[$t['item']][$t['hash']]??[];
                    if(!$this->probeDue($prev,$cfg,$now,$manual,$t)){
                        if(!$this->localProbeDelay($prev,$cfg,$now,$manual,$t))continue 2;
                        $postponed[$key]=true;
                        continue;
                    }
                    $oldest=min($oldest,(int)($prev['checked_at']??0));
                }
                if($oldest!==PHP_INT_MAX)$due[$digest]=$oldest;
            }
            asort($due,SORT_NUMERIC);$take=[];$requests=0;
            foreach($due as $digest=>$at){
                $primary=null;
                foreach((array)$groups[$digest] as $key){
                    if(isset($postponed[$key]))continue;
                    $t=$targets[$key];$id=$t['item'];$h=$t['hash'];
                    if($only && !isset($only[$id]) || ($review!==null && $key<0))continue;
                    $claim=$this->probeClaim($t,$history[$id][$h]??[],$now);
                    if(!$claim)$this->error('检测任务发生变更，请重试');
                    if($primary===null)$primary=$key;
                    else $claim['alias']=$primary;
                    $take[$key]=$claim;
                }
                if($primary!==null && ++$requests>=self::probeReviewLimit($cfg))break;
            }
            return $take;
        });
        unset($targets,$groups,$ids);
        $counts=[];
        $saved=$this->probeBatch($selected,$cfg,$blocked,$fresh,$counts);
        $invalid=0;
        foreach($counts as $reasons)$invalid+=$reasons['bad_escape']??0;
        $this->logProbeReasons($counts,!$manual);
        return count($saved);
    }
    /** The network phase is shared by scheduled, selected and whole-catalog checks. */
    private function probeBatch(array $selected,array $cfg,array $blocked,callable $fresh,array &$counts):array {
        if(!$selected)return [];
        $table=$this->mt('probes');
        $urls=$verify=[];
        foreach($selected as $key=>$t){
            if(!isset($t['alias']))$urls[$key]=$t['url'];
            if(!empty($t['replacement']) || !empty($t['verify_first']))$verify[$t['alias']??$key]=true;
        }
        $allowed=function($key,$url)use($urls,$blocked,$fresh){
            return isset($urls[$key]) && !isset($blocked[$this->probeKey($url)]) && $fresh();
        };
        $results=[];
        try {
            require_once __DIR__.'/DownloadHealth.php';
            $check=$this->opts['multi_check']??'xgpDownloadChecks';
            foreach($urls as $key=>$url){
                if(!\Xgp\DownloadHealth\hasInvalidEncoding($url))continue;
                if($allowed($key,$url))$results[$key]=\Xgp\DownloadHealth\uncertain('bad_escape');
                unset($urls[$key]);
            }
            if($urls)$results+=$check($urls,$cfg['timeout'],$cfg['parallel'],$allowed,$verify);
        } finally {
            $saved=$this->tx(function()use($selected,$results,$fresh,$table,$cfg){
                $keep=$fresh();$states=[];$notes=[];$now=time();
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
                        ($state==='missing'?'failures+1':'0')." $where",array_merge([$stored,$code,$now],$args))->rowCount();
                    if($updated && $state==='uncertain'){
                        $why=\Xgp\DownloadHealth\reasonKey($result);
                        // HTTP status alone needs no second write. The joined
                        // timestamp invalidates old notes on every recheck.
                        if($why!=='http_'.$code && $why!=='unknown')$notes[]=[$t['item'],$t['hash'],$now,$why];
                    }
                    if($updated)$states[$key]=$state==='missing' && $t['failures']+1<$cfg['failures']?'retry':$state;
                }
                if($notes && $this->hasProbeNotes())foreach(array_chunk($notes,100) as $part){
                    $values=implode(',',array_fill(0,count($part),'(?,?,?,?)'));
                    $this->query("REPLACE INTO {$this->mt('notes')}(item_id,url_hash,checked_at,reason) VALUES $values",array_merge(...$part));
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
            $this->multiLog($kind.' · 源 #'.(int)$sid.' · 待核实 '.$total.' 项：'.implode('、',$parts).'（本次累计，含重复检测）');
        }
    }

    // Durable tasks call this while committing the final lease-checked checkpoint.
    private function logMultiScanCompletion(array $job):void {
        $automatic=!empty($job['automatic']);
        $this->logProbeReasons($job['reason_counts']??[],$automatic);
        $kind=$automatic?'自动检测':'手动检测';
        if($automatic && !empty($job['held'])){
            $count=array_sum($job['held']);
            $this->multiLog("本轮暂缓复查 {$count} 项待核实地址，保留原状态，不计入本轮检测结果。");
        }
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
    public function startMultiScan(string $scope,int $sid=0,array $ids=[],?array $preserve=null,array $refreshed=[],array $carry=[]):array {
        if(!in_array($scope,['all','source','issues','pending','selected'],true))$this->error('请选择有效的检测范围');
        $only=$scope==='selected'?array_diff_key(array_fill_keys($ids,true),$carry):[];
        $feeds=array_fill_keys($refreshed,true);
        $cfg=$this->multiSettings();
        if(!$cfg['enabled'] || !$cfg['checks'])$this->error('请先开启多源聚合和下载地址检测总开关');
        $sources=$this->scanSources();
        if($scope!=='source')$sid=0;
        elseif(!isset($sources[$sid]) || !$this->probeEnabled($cfg,$sources[$sid]))$this->error('该订阅源未启用或不允许检测');
        $job=['scope'=>$scope,'sid'=>$sid,'total'=>0,'done'=>0,'ok'=>0,'missing'=>0,'retry'=>0,
            'uncertain'=>0,'reason_counts'=>[],'skipped'=>0,'stopped'=>false,'finished'=>false,'queue'=>[],
            'started'=>time(),'revision'=>$cfg['revision'],'snapshot'=>$this->probeSnapshot($sources)];
        // A health membership set is enough when constructing the queue.
        $history=[];
        if($scope==='pending' || $scope==='issues'){
            $where=$scope==='issues'?"health IN ('missing','uncertain')":"health<>'pending'";
            foreach($this->scanRows("SELECT item_id,url_hash FROM {$this->mt('probes')} WHERE $where") as $p){
                $history[$p['item_id'].':'.$p['url_hash']]=true;
            }
        }
        $matches=static function(array $item)use($scope,$sid,$only,$history):bool{
            $id=$item['item']??$item['id'];
            if($scope==='selected')return isset($only[$id]);
            if($scope==='source')return (int)$item['source_id']===$sid;
            if($scope==='all')return true;
            $found=isset($history[$id.':'.$item['hash']]);
            return $scope==='pending'?!$found:$found;
        };
        // Count disabled and manually hidden rows while streaming them.
        $skip=static function(array $r)use(&$job,$matches){
            if($matches($r)){++$job['total'];++$job['skipped'];}
        };
        [$targets,$blocked]=$this->probeInventory($cfg,$sources,$skip);
        // Reuse the inventory and current address hashes. Never add the
        // negative (still published) counterpart as part of a replacement.
        $changes=[];
        if($scope==='selected' && ($feeds || $carry)){
            foreach($targets as $key=>$t){
                if($key<=0 || empty($t['replacement']) || isset($only[$key]))continue;
                if(isset($feeds[$t['source_id']]) || isset($carry[$key]))$changes[$key]=true;
            }
        }
        // Only automatic feed refreshes may prune the NEW part of a queue.
        // Preserve every outstanding key, cached successes awaiting publication
        // and the user's manual scan. Never carry a delay across a URL change.
        if(($preserve!==null || $changes) && $scope==='selected' && $targets){
            $now=time();
            $filter=$changes?'':" WHERE p.health IN ('uncertain','missing')";
            foreach($this->scanRows($this->probeHistorySql().$filter) as $prev){
                $id=(int)$prev['item_id'];
                if(!isset($targets[$id]) || $prev['url_hash']!==$targets[$id]['hash'])continue;
                // Only the first check of the new address belongs in the
                // automatic queue. Later retries use normal due-time rules.
                if(isset($changes[$id]) && $prev['health']!=='pending' && !isset($carry[$id]))unset($changes[$id]);
                if($preserve===null || !isset($only[$id]) || isset($preserve[$id]) || !in_array($prev['health'],['uncertain','missing'],true))continue;
                $t=$targets[$id];
                if(!$this->probeDue($prev,$cfg,$now,false,$t)){
                    // Report postponed addresses separately; never count them as
                    // checked, successful or removed from the unresolved list.
                    if($prev['health']==='uncertain'){
                        $src=$t['source_id'];
                        $job['held'][$src]=($job['held'][$src]??0)+1;
                    }
                    unset($targets[$id]);
                }
            }
        }
        if($scope==='selected')$job['replacements']=0;
        foreach($targets as $key=>$t){
            $change=isset($changes[$key]);
            if(!$change && !$matches($t))continue;
            $digest=$this->probeKey($t['url']);
            if($change){
                if(isset($blocked[$digest]))continue;
                $job['change_ids'][$key]=true;
                ++$job['replacements'];
            }
            ++$job['total'];
            if(isset($blocked[$digest]))++$job['skipped'];
            else $job['queue'][$digest][]=$key;
        }
        $job['done']=$job['skipped'];
        $job['finished']=!$job['queue'];
        return $job;
    }

    /** One request per distinct destination. Scope limits writes, never the
     * shared-address veto, active leases or server backoff on a matching URL. */
    private function scanClaims(array $job,array $chunk,array $cfg,array $sources,callable $fresh,bool $wait,array $index):array {
        [$targets,$blocked]=$this->batchTargets($cfg,$sources,$chunk,$index);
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
                foreach($group as $key=>$t){
                    $prev=$history[$t['item']][$t['hash']]??[];
                    if($wait && ($prev['lease']??0)>$now){$deferred[$digest]=true;continue 2;}
                    if(($prev['checked_at']??0)>=$job['started'])continue 2;
                    if(!$this->probeDue($prev,$cfg,$now,empty($job['automatic']),$t)){
                        if(!$this->localProbeDelay($prev,$cfg,$now,empty($job['automatic']),$t))continue 2;
                        unset($group[$key]);
                    }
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
        $sources=$this->scanSources();
        if($this->probeSnapshot($sources)!==$job['snapshot'])return $this->stopMultiScan($job);
        $guard=$this->probeGuard($cfg,$sources);
        $fresh=static fn():bool=>$guard() && ($valid===null || $valid());
        // Reserve time for all waves within the transport's 25-second budget.
        $size=self::probeReviewLimit($cfg);
        $chunk=array_slice($job['queue'],0,$size,true);
        $index=$this->batchIndex($job,$cfg,$sources,$publish);
        [$selected,$blocked,$deferred]=$this->scanClaims($job,$chunk,$cfg,$sources,$fresh,$publish,$index);
        $job['reason_counts']=$job['reason_counts']??[];
        $saved=$this->probeBatch($selected,$cfg,$blocked,$fresh,$job['reason_counts']);
        if($publish){
            $only=$changes=[];
            foreach($chunk as $digest=>$keys)if(!isset($deferred[$digest]))foreach($keys as $key){
                if(isset($job['change_ids'][$key])){
                    if(($saved[$key]??null)!=='ok' || empty($selected[$key]['replacement']))continue;
                    $changes[$key]=$selected[$key]['hash'];
                }
                $only[abs((int)$key)]=true;
            }
            $sum=$only?$this->tx(function()use($only,$fresh,$index,$changes){return $fresh()?$this->applyMulti($only,true,$index,$changes):[];}):[];
            foreach(['created','updated','switched','restored','conflicts'] as $key)$job[$key]=($job[$key]??0)+($sum[$key]??0);
        }
        foreach($chunk as $digest=>$keys){
            if(isset($deferred[$digest]))continue;
            unset($job['queue'][$digest]);
            foreach($keys as $key){
                unset($job['change_ids'][$key]);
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
