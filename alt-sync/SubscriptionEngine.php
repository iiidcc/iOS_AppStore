<?php
declare(strict_types=1);
require_once __DIR__.'/normalize.php';
require_once __DIR__.'/XgpAppWriter.php';

final class XgpSubscriptionException extends RuntimeException {}

final class XgpSubscriptionEngine {
    private $db, $prefix, $mysql, $sys, $sourcesTable, $itemTable, $appsTable, $opts;
    private $pricesTable, $pricesReady=false;
    public function __construct(PDO $pdo,string $prefix,array $opts=[]) {
        if (!preg_match('/\A[a-zA-Z0-9_]{0,48}\z/D',$prefix)) throw new InvalidArgumentException('Invalid prefix');
        $this->db=$pdo; $this->prefix=$prefix;
        $driver=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if (!in_array($driver,['mysql','sqlite'],true)) throw new RuntimeException('Unsupported PDO driver');
        $this->mysql=$driver==='mysql';
        $pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
        $this->sys="`{$prefix}xgp_sub_system`";
        $this->sourcesTable="`{$prefix}xgp_sub_sources`";
        $this->itemTable="`{$prefix}xgp_sub_items`";
        $this->pricesTable="`{$prefix}xgp_sub_pricing`";
        $this->appsTable="`{$prefix}category`";
        $this->opts=$opts;
    }
    private function query(string $q,array $p=[]):PDOStatement {
        $s=$this->db->prepare($q); $s->execute($p); return $s;
    }
    private function value(string $q,array $p=[]) {return $this->query($q,$p)->fetchColumn();}
    private function all(string $q,array $p=[]):array {return $this->query($q,$p)->fetchAll(PDO::FETCH_ASSOC);}
    private function error(string $s):void {throw new XgpSubscriptionException($s);}
    private function tableExists(string $suffix):bool {
        $sql=$this->mysql?'SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?':"SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name=?";
        return (bool)$this->value($sql,[$this->prefix.$suffix]);
    }
    public function installed():bool {
        if(!$this->tableExists('xgp_sub_system'))return false;
        $version=$this->value("SELECT schema_version FROM {$this->sys} WHERE id=1");
        if($version===false)return false; // activation finishes by writing marker 1
        if((string)$version!=='1')$this->error('订阅管理数据版本不匹配，为避免误导入已停止同步');
        return true;
    }
    public function isManaged():bool{return $this->installed();}
    public function locked(callable $fn) {
        if(!$this->mysql) return $fn();
        $name='alt-stateless:'.substr(hash('sha256',(string)$this->value('SELECT DATABASE()').':'.$this->prefix),0,48);
        if((int)$this->value('SELECT GET_LOCK(?,5)',[$name])!==1) $this->error('另一个同步或编辑操作正在进行，请稍后重试');
        try { return $fn(); }
        finally { $this->value('SELECT RELEASE_LOCK(?)',[$name]); }
    }
    private function tx(callable $fn) {
        return $this->locked(function() use($fn) {
            if($this->db->inTransaction()) throw new LogicException('Unexpected nested transaction');
            $this->db->beginTransaction();
            try {$out=$fn(); $this->db->commit(); return $out;}
            catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
        });
    }
    public function install():void {
        $this->locked(function(){
            if($this->installed())return;
            if($this->mysql && strtoupper((string)$this->value("SELECT ENGINE FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?",[$this->prefix.'category']))!=='INNODB')$this->error('应用表必须使用 InnoDB');
            $pk=$this->mysql?'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY':'INTEGER PRIMARY KEY AUTOINCREMENT';
            $end=$this->mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4':'';
            $ascii=$this->mysql?' CHARACTER SET ascii COLLATE ascii_bin':'';
            $this->db->exec("CREATE TABLE IF NOT EXISTS {$this->sourcesTable} (id $pk, name VARCHAR(120) NOT NULL,url TEXT NOT NULL,url_hash CHAR(64)$ascii NOT NULL UNIQUE,policy VARCHAR(12) NOT NULL,enabled SMALLINT NOT NULL DEFAULT 1,initialized SMALLINT NOT NULL DEFAULT 0,revision BIGINT NOT NULL DEFAULT 0,last_sync BIGINT NOT NULL DEFAULT 0,last_error VARCHAR(255) NOT NULL DEFAULT '')$end");
            $this->db->exec("CREATE TABLE IF NOT EXISTS {$this->itemTable} (id $pk, source_id BIGINT NOT NULL,bundle VARCHAR(255)$ascii NOT NULL,name VARCHAR(120) NOT NULL,version VARCHAR(60) NOT NULL,state VARCHAR(12) NOT NULL,present SMALLINT NOT NULL DEFAULT 1,local_app_id BIGINT NULL UNIQUE,issue VARCHAR(255) NOT NULL DEFAULT '',payload MEDIUMTEXT NOT NULL,UNIQUE(source_id,bundle))$end");
            $this->db->exec("CREATE TABLE IF NOT EXISTS {$this->sys} (id INTEGER PRIMARY KEY,schema_version INTEGER NOT NULL)$end");
            $this->query("INSERT INTO {$this->sys}(id,schema_version) VALUES(1,1)");
        });
    }
    private function source(int $id):array {
        $r=$this->query("SELECT * FROM {$this->sourcesTable} WHERE id=?",[$id])->fetch(PDO::FETCH_ASSOC);
        if(!$r)$this->error('该订阅源不存在');
        return $r;
    }
    // Pricing is additive. Old sites do not require a migration on page load or
    // during sync. The first explicit pricing write creates this separate table
    // before the transaction (MySQL DDL commits implicitly). Item 0 = default.
    private function hasPrices():bool {
        if(!$this->pricesReady)$this->pricesReady=$this->tableExists('xgp_sub_pricing');
        return $this->pricesReady;
    }
    private function ensurePrices():void {
        if($this->hasPrices())return;
        if($this->db->inTransaction())throw new LogicException('Unexpected transaction during pricing setup');
        $end=$this->mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4':'';
        $this->db->exec("CREATE TABLE IF NOT EXISTS {$this->pricesTable} (
            source_id BIGINT NOT NULL, item_id BIGINT NOT NULL,
            pricing VARCHAR(12) NOT NULL, last_lock CHAR(1) NULL,
            PRIMARY KEY(source_id,item_id))$end");
        $this->pricesReady=true;
    }
    private function priceRules(int $sid,?array $ids=null):array {
        if(!$this->hasPrices())return [];
        $args=[$sid];$where='';
        if($ids!==null){
            $where=' AND item_id IN ('.implode(',',array_fill(0,count($ids)+1,'?')).')';
            $args=array_merge($args,[0],$ids);
        }
        $rows=$this->all("SELECT item_id,pricing,last_lock FROM {$this->pricesTable} WHERE source_id=?$where",$args);
        return array_column($rows,null,'item_id');
    }
    private function savePrice(int $sid,int $item,string $pricing,?string $lock):void {
        $this->query("REPLACE INTO {$this->pricesTable} (source_id,item_id,pricing,last_lock) VALUES (?,?,?,?)",[$sid,$item,$pricing,$lock]);
    }
    private function validatePrice(string $pricing):void {
        if(!in_array($pricing,['free','paid','upstream'],true))$this->error('无效的新增应用收费策略');
    }
    private function upstreamLock(array $app):?string {
        $lock=$app['upstream_lock']??null;
        return in_array($lock,['0','1'],true)?$lock:null;
    }
    private function resolveLock(string $mode,array $app,string $fallback='0'):string {
        if($mode==='upstream')return $this->upstreamLock($app)??$fallback;
        return $mode==='paid'?'1':'0';
    }
    public function sources():array {
        $rows=$this->all("SELECT id,name,url,policy,enabled,initialized,revision,last_sync,last_error FROM {$this->sourcesTable} ORDER BY id");
        $defaults=$this->hasPrices()?array_column($this->all("SELECT source_id,pricing FROM {$this->pricesTable} WHERE item_id=0"),'pricing','source_id'):[];
        foreach($rows as &$s)$s['pricing']=$defaults[$s['id']]??'free';
        return $rows;
    }
    private function meta(string $name,string $policy):void {
        if(trim($name)===''||strlen($name)>120||preg_match('/[\x00-\x1f\x7f]/',$name))$this->error('名称不能为空，最多 120 字节');
        if(!in_array($policy,['auto','pending'],true))$this->error('新增策略无效');
    }
    // '@' is outside the Bundle ID alphabet. Only the engine, not a feed,
    // may assign these keys. Source IDs survive mirror changes and renames.
    private function nameKey(string $name):string {
        $name=trim((string)preg_replace('/[\p{Z}\s]+/u',' ',$name));
        return $name===''?'':'@name:'.hash('sha256',strtolower($name));
    }
    private function fallbackKey(array $app,string $nameKey):string {
        if($nameKey==='' || preg_match('/[\x00-\x1f\x7f]/',$app['name']))return '';
        foreach(['appId','appID','app_id','id'] as $field){
            $value=$app[$field]??null;
            if(!is_int($value) && !is_string($value))continue;
            $value=trim((string)$value);
            if($value!=='' && $value!=='0' && strlen($value)<=255 && !preg_match('/[\x00-\x1f\x7f]/',$value)){
                return '@id:'.hash('sha256',$value);
            }
        }
        return $nameKey;
    }
    private function scopedApps(int $sid,array $apps):array {
        $out=[];
        foreach($apps as $key=>$app){
            if(isset($app['source_key'])){
                $key=$app['source_key'].':'.$sid;
                $app['source_key']=$key;
            }
            $out[$key]=$app;
        }
        return $out;
    }
    private function document(string $url):array {
        if(strlen($url)>2048||alt_sync_norm_url($url)===''||strtolower((string)parse_url($url,PHP_URL_SCHEME))!=='https')$this->error('请填写有效的 HTTPS 软件源地址');
        try {
            if(!function_exists('xgpFetchFeed'))require_once __DIR__.'/SubscriptionFetch.php';
            $doc=xgpFetchFeed($url);
        } catch(Throwable $e){$this->error('无法读取软件源：请检查地址、网络、HTTPS 证书、JSON 格式和大小限制');}
        if(!isset($doc['apps'])||!is_array($doc['apps'])||count($doc['apps'])>10000)$this->error('需要包含 apps 列表的兼容 JSON，最多一万个应用');
        // Group IDs, when used by the feed, only look up *that source's* labels.
        $groupNames=[];
        foreach(['groups','categories'] as $key)foreach((array)($doc[$key]??[]) as $k=>$g){
            if(is_array($g)&&isset($g['id'],$g['name'])&&is_scalar($g['id'])&&is_string($g['name']))$groupNames[(string)$g['id']]=trim($g['name']);
            elseif(is_string($g))$groupNames[(string)$k]=trim($g);
        }
        $types=['应用'=>'1','游戏'=>'2','影音'=>'3','工具'=>'4','插件'=>'5','默认'=>'default'];
        // The Ning.Si exporter has an explicit contract for numeric type codes.
        // A mere apps/type field is not sufficient to identify that format.
        $siteFormat=isset($doc['identifier'],$doc['sourceURL'],$doc['sourceicon'],$doc['unlockURL'],$doc['payURL']);
        $siteNames=['0'=>'默认','default'=>'默认','1'=>'应用','2'=>'游戏','3'=>'影音','4'=>'工具','5'=>'插件'];
        $groups=[]; $keys=[]; $nameCounts=[];
        foreach($doc['apps'] as $index=>&$app) {
            if(!is_array($app))continue;
            $nameKey=$this->nameKey(alt_sync_norm_first_string($app,['name']));
            if($nameKey!=='')$nameCounts[$nameKey]=($nameCounts[$nameKey]??0)+1;
            if(empty($app['versions']) && isset($app['version'],$app['downloadURL'])){
                $app['versions']=[array_intersect_key($app,array_flip(['version','downloadURL','size','date','versionDate','minOSVersion']))];
            }
            if(empty($app['localizedDescription']) && isset($app['versionDescription']) && is_string($app['versionDescription'])){
                $app['localizedDescription']=$app['versionDescription'];
            }
            $bundle=alt_sync_norm_first_string($app,['bundleIdentifier','bundleId','bundleID']);
            if($bundle===''&&isset($app['versionDescription'])&&is_string($app['versionDescription'])&&preg_match_all('/^\h*Bundle ID\h*[:：]\h*([a-zA-Z0-9][a-zA-Z0-9._-]{0,254})\h*\r?$/miu',$app['versionDescription'],$m)===1)$bundle=$app['bundleIdentifier']=$m[1][0];
            $key=strtolower($bundle);
            if($bundle===''){
                // Do not reinterpret a malformed or conflicting explicit ID as a name.
                foreach(['bundleIdentifier','bundleId','bundleID'] as $field){
                    if(isset($app[$field])&&!is_string($app[$field]))continue 2;
                }
                if(is_string($app['versionDescription']??null) && preg_match('/^\h*Bundle ID\h*[:：]/miu',$app['versionDescription']))continue;
                $key=$this->fallbackKey($app,$nameKey);
                if($key==='')continue;
                $keys[$index]=$key;
            }
            $label='';$explicit=false;
            foreach(['groupName','categoryName','group','category','typeName','type','groupId','categoryId'] as $k){
                $g=$app[$k]??null;
                if(is_array($g))$g=$g['name']??$g['id']??null;
                if(!is_string($g)&&!is_int($g))continue;
                $val=trim((string)$g);
                if($val==='')continue;
                $explicit=$explicit||$k!=='type'||isset($groupNames[$val])||!ctype_digit($val);
                $label=$types[$val]??($types[$groupNames[$val]??'']??null);
                if($label!==null)break;
            }
            if(!$label&&!$explicit&&$siteFormat&&isset($app['lock'],$app['isLanZouCloud'],$app['type'])&&is_scalar($app['type'])){
                $foreignName=$siteNames[(string)$app['type']]??'';
                $label=$types[$foreignName]??'default';
            }
            $type=$label?:'default';
            $groups[$key]=isset($groups[$key])&&$groups[$key]!==$type?'default':$type;
        }
        unset($app);
        // No first/last-wins rule for ambiguous identities, even if one
        // duplicate happens to have a later timestamp than the other.
        $counts=array_count_values($keys); $duplicates=0;
        foreach($keys as $i=>$key){
            if($counts[$key]>1 || ($nameCounts[$key]??0)>1){unset($keys[$i]);++$duplicates;}
        }
        $notice=$duplicates?"已跳过 {$duplicates} 条源内编号或名称重复的无 Bundle ID 应用，未覆盖本地记录。":'';
        try {$norm=alt_normalize($doc,$url,$keys);}
        catch(Throwable $e){$this->error($notice.'未发现可订阅 App：请检查应用名称、版本号和下载地址。');}
        $out=[];
        foreach($norm['apps'] as $a){
            // Local category.bt1a is TEXT; do not silently truncate oversized links
            // or let a malformed single URL abort a whole source transaction.
            if(strlen($a['fields']['bt1a'])>65535)continue;
            $key=$a['source_key']??strtolower($a['bundle_id']); $a['local_type']=$groups[$key]??'default';
            $out[$key]=$a;
        }
        if(!$out)$this->error('源中没有可入库的兼容应用（请核对名称、版本和下载地址长度）');
        return [$out,$notice];
    }
    // Only compare the URL origin canonically; path, query order and escapes can be significant.
    private function urlIdentity(string $url):string {
        $p=parse_url($url);
        if(!$p || !isset($p['scheme'],$p['host'])) return $url;
        $origin=strtolower($p['scheme']).'://'.strtolower($p['host']);
        if(isset($p['port']) && $p['port']!==443)$origin.=':'.$p['port'];
        return $origin.((($p['path']??'')==='')?'/':$p['path']).(isset($p['query'])?'?'.$p['query']:'').(isset($p['fragment'])?'#'.$p['fragment']:'');
    }
    private function availableUrl(string $url,int $except=0):void {
        $key=$this->urlIdentity($url);
        foreach($this->all("SELECT id,url FROM {$this->sourcesTable}") as $r){
            if((int)$r['id']!==$except && $this->urlIdentity($r['url'])===$key)$this->error('该地址已经由其他订阅源使用');
        }
    }
    private function checkedSource(int $sid,int $revision):array {
        $source=$this->source($sid);
        if((int)$source['revision']!==$revision)$this->error('订阅源内容或选择已变更，请刷新后重新确认');
        return $source;
    }
    public function changeSourceUrl(int $sid,string $url,int $expectedRevision):array {
        $url=trim($url);
        $before=$this->checkedSource($sid,$expectedRevision);
        if($this->urlIdentity($before['url'])===$this->urlIdentity($url))$this->error('订阅地址没有变化');
        $this->availableUrl($url,$sid);
        // Network fetch must stay outside the transaction and the cross-process sync lock.
        [$apps,$notice]=$this->document($url);
        $apps=$this->scopedApps($sid,$apps);
        return $this->tx(function()use($sid,$url,$expectedRevision,$apps,$notice){
            $this->checkedSource($sid,$expectedRevision);
            $this->availableUrl($url,$sid);
            $result=['matched'=>0,'new_pending'=>0,'absent'=>0,'retained_subscribed'=>0,'revision'=>$expectedRevision+1];
            $existing=[];$subscribed=0;
            foreach($this->inventory($sid) as $r){
                $existing[$r['bundle']]=$r;
                // A new server may recycle sequential IDs starting at one.
                if(strpos($r['bundle'],'@id:')===0 && isset($apps[$r['bundle']]) &&
                    $this->nameKey($r['name'])!==$this->nameKey($apps[$r['bundle']]['fields']['name'])){
                    $this->error('新地址有同编号但名称不同的应用，无法确认是同一来源，请单独添加订阅源');
                }
                if($r['state']==='subscribed'){
                    ++$subscribed;
                    if(isset($apps[$r['bundle']]))++$result['retained_subscribed'];
                }
            }
            if($subscribed && !$result['retained_subscribed'])$this->error('新地址未包含任何已订阅 App。若是不同来源，请单独添加订阅源');
            foreach($apps as $bundle=>$a){
                $args=$this->itemValues($a,$existing[$bundle]??null);
                if(isset($existing[$bundle])){
                    $this->query("UPDATE {$this->itemTable} SET name=?,version=?,payload=?,present=1 WHERE id=?",array_merge($args,[$existing[$bundle]['id']]));
                    unset($existing[$bundle]);++$result['matched'];
                }else{
                    $this->query("INSERT INTO {$this->itemTable}(name,version,payload,source_id,bundle,state,present) VALUES(?,?,?,?,?,'pending',1)",array_merge($args,[$sid,$bundle]));
                    ++$result['new_pending'];
                }
            }
            foreach($existing as $r){
                if($r['present'])$this->query("UPDATE {$this->itemTable} SET present=0 WHERE id=?",[$r['id']]);
                ++$result['absent'];
            }
            $this->query("UPDATE {$this->sourcesTable} SET url=?,url_hash=?,initialized=1,last_sync=?,last_error=?,revision=revision+1 WHERE id=?",[ $url,hash('sha256',$url),time(),$notice,$sid ]);
            return $result;
        });
    }
    public function removeSource(int $sid,int $expectedRevision):array {
        return $this->tx(function()use($sid,$expectedRevision){
            $this->checkedSource($sid,$expectedRevision);
            $row=$this->query("SELECT COUNT(*) AS removed_items, COUNT(local_app_id) AS unlinked_apps FROM {$this->itemTable} WHERE source_id=?",[$sid])->fetch(PDO::FETCH_ASSOC);
            if($this->hasPrices())$this->query("DELETE FROM {$this->pricesTable} WHERE source_id=?",[$sid]);
            $this->query("DELETE FROM {$this->itemTable} WHERE source_id=?",[$sid]);
            $this->query("DELETE FROM {$this->sourcesTable} WHERE id=?",[$sid]);
            return ['removed_items'=>(int)$row['removed_items'],'unlinked_apps'=>(int)$row['unlinked_apps']];
        });
    }
    public function addSource(string $name,string $url,string $policy,string $pricing='free'):int {
        $this->meta($name,$policy); $url=trim($url);
        $this->validatePrice($pricing);
        $apps=$this->document($url);
        if($pricing!=='free')$this->ensurePrices();
        return $this->tx(function()use($name,$url,$policy,$apps,$pricing){
            $hash=hash('sha256',$url);
            $this->availableUrl($url);
            $this->query("INSERT INTO {$this->sourcesTable} (name,url,url_hash,policy) VALUES(?,?,?,?)",[trim($name),$url,$hash,$policy]);
            $id=(int)$this->db->lastInsertId();
            if($pricing!=='free')$this->savePrice($id,0,$pricing,null);
            $this->ingest($this->source($id),$apps);return $id;
        });
    }
    public function updateSource(int $id,string $name,string $policy,bool $enabled,?string $pricing=null,?int $expectedRevision=null):void {
        $this->meta($name,$policy);
        if($pricing!==null){
            $this->validatePrice($pricing);
            if($expectedRevision!==null)$this->checkedSource($id,$expectedRevision);
            if($pricing!=='free')$this->ensurePrices();
        }
        $this->tx(function()use($id,$name,$policy,$enabled,$pricing,$expectedRevision){
            if($expectedRevision===null)$this->source($id);
            else $this->checkedSource($id,$expectedRevision);
            if($pricing!==null && ($this->priceRules($id,[])[0]['pricing']??'free')!==$pricing){
                // Freeze existing inherited prices at the local value. A new
                // default applies only to unimported apps or explicit reapply.
                $this->query("DELETE FROM {$this->pricesTable} WHERE source_id=? AND item_id>0 AND pricing='inherit' AND last_lock IS NOT NULL",[$id]);
                $this->savePrice($id,0,$pricing,null);
            }
            $this->query("UPDATE {$this->sourcesTable} SET name=?,policy=?,enabled=?,revision=revision+1 WHERE id=?",[trim($name),$policy,(int)$enabled,$id]);
        });
    }
    public function items(int $id,string $state='',string $search='',int $page=1,int $limit=40):array {
        $where='source_id=?'; $args=[$id];
        if($state!==''){
            if(!in_array($state,['pending','subscribed','excluded'],true))$this->error('无效筛选');
            $where.=' AND state=?';$args[]=$state;
        }
        if(trim($search)!==''){$where.=" AND (name LIKE ? ESCAPE '!' OR bundle LIKE ? ESCAPE '!')"; $p='%'.strtr(trim($search),['!'=>'!!','%'=>'!%','_'=>'!_']).'%';$args[]=$p;$args[]=$p;}
        $limit=max(1,min(100,$limit));$offset=(max(1,min(100000,$page))-1)*$limit;
        $total=(int)$this->value("SELECT COUNT(*) FROM {$this->itemTable} WHERE $where",$args);
        $rows=$this->all("SELECT id,bundle,name,version,state,present,local_app_id,issue,payload,
            (SELECT CASE WHEN c.bt2b='1' THEN '1' ELSE '0' END FROM {$this->appsTable} c WHERE c.id=i.local_app_id) AS local_lock
            FROM {$this->itemTable} i WHERE $where ORDER BY id LIMIT $limit OFFSET $offset",$args);
        $rules=$this->priceRules($id,array_column($rows,'id'));
        foreach($rows as &$row){
            $rule=$rules[$row['id']]??null;
            $local=$row['local_lock'];
            $row['upstream_lock']=$this->upstreamLock(json_decode($row['payload'],true)?:[]);
            unset($row['payload']);
            // For old links or an external edit show the actual, protected
            // price, never imply that it tracks the current source default.
            $row['pricing']=$rule['pricing']??'inherit';
            if($local!==null && (!$rule || ($rule['last_lock']!==null && $rule['last_lock']!==$local)))
                $row['pricing']=$local==='1'?'paid':'free';
        }
        return ['total'=>$total,'rows'=>$rows];
    }
    public function setItemPricing(int $sid,array $ids,string $pricing,int $expectedRevision):array {
        if(!in_array($pricing,['free','paid','inherit'],true))$this->error('无效的应用收费设置');
        $ids=$this->checkedIds($ids);
        $this->checkedSource($sid,$expectedRevision);
        $this->ensurePrices();
        return $this->tx(function()use($sid,$ids,$pricing,$expectedRevision){
            $this->checkedSource($sid,$expectedRevision);
            $ph=implode(',',array_fill(0,count($ids),'?'));
            $lock=$this->mysql?' FOR UPDATE':'';
            $rows=$this->all("SELECT id,state,local_app_id,payload FROM {$this->itemTable}
                WHERE source_id=? AND id IN ($ph) ORDER BY id".$lock,array_merge([$sid],$ids));
            if(count($rows)!==count($ids))$this->error('选择的条目不属于当前源，请刷新');
            $mode=$pricing==='inherit'?($this->priceRules($sid,[])[0]['pricing']??'free'):$pricing;
            $linked=0;
            foreach($rows as $row){
                $target=null;
                if($row['state']==='subscribed' && $row['local_app_id']!==null){
                    $appId=(int)$row['local_app_id'];
                    $old=$this->value("SELECT bt2b FROM {$this->appsTable} WHERE id=?".$lock,[$appId]);
                    if($old===false)$this->error('已关联的应用不存在，请刷新后重试');
                    $current=(string)$old==='1'?'1':'0';
                    $target=$this->resolveLock($mode,json_decode($row['payload'],true,512,JSON_THROW_ON_ERROR),$current);
                    if($current!==$target)$this->query("UPDATE {$this->appsTable} SET bt2b=? WHERE id=?",[$target,$appId]);
                    ++$linked;
                }
                $this->savePrice($sid,(int)$row['id'],$pricing,$target);
            }
            $this->query("UPDATE {$this->sourcesTable} SET revision=revision+1 WHERE id=?",[$sid]);
            return ['count'=>count($ids),'linked'=>$linked];
        });
    }
    private function summary():array {return ['applied'=>0,'conflicts'=>0,'skipped'=>0,'discovered'=>0];}
    private function inventory(int $sid):array {
        // Keep a checksum of the last description we wrote, never a fake
        // Bundle ID in the public application text. No schema migration.
        return $this->all("SELECT id,bundle,name,state,present,
            CASE WHEN bundle LIKE '@%' AND local_app_id IS NOT NULL THEN payload END AS previous
            FROM {$this->itemTable} WHERE source_id=?",[$sid]);
    }
    private function itemValues(array $app,?array $old):array {
        if(isset($app['source_key'],$old['previous'])){
            $previous=json_decode($old['previous'],true,512,JSON_THROW_ON_ERROR);
            if(isset($previous['description_hash']))$app['description_hash']=$previous['description_hash'];
        }
        return [$app['fields']['name'],$app['fields']['nickname'],json_encode($app,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)];
    }
    private function ingest(array $source,array $document):array {
        $sum=$this->summary(); $sid=(int)$source['id'];
        [$apps,$notice]=$document;
        $apps=$this->scopedApps($sid,$apps);
        $existing=[];$missingNames=[];$missingFallback=[];$lostNameKey=false;
        foreach($this->inventory($sid) as $r){
            $existing[$r['bundle']]=$r;
            if(!isset($apps[$r['bundle']])){
                $nameKey=$this->nameKey($r['name']);
                $missingNames[$nameKey]=true;
                if(strpos($r['bundle'],'@')===0)$missingFallback[$nameKey]=true;
                if($r['present'] && strpos($r['bundle'],'@name:')===0)$lostNameKey=true;
            }
        }
        $todo=[]; $newState=$source['initialized'] && $source['policy']==='auto'?'subscribed':'pending';
        foreach($apps as $key=>$a){
            $args=$this->itemValues($a,$existing[$key]??null);
            if(isset($existing[$key])){
                $r=$existing[$key]; $id=(int)$r['id'];
                $this->query("UPDATE {$this->itemTable} SET name=?,version=?,payload=?,present=1 WHERE id=?",array_merge($args,[$id]));
                $state=$r['state']; unset($existing[$key]);
            }else{
                // An apparent rename or change of identity method needs a
                // human choice, not a second auto-import or a guessed mapping.
                $nameKey=$this->nameKey($args[0]);
                $uncertain=isset($missingFallback[$nameKey]) ||
                    (isset($a['source_key']) && ($lostNameKey || isset($missingNames[$nameKey])));
                $state=$uncertain?'pending':$newState;
                $this->query("INSERT INTO {$this->itemTable} (name,version,payload,source_id,bundle,state) VALUES(?,?,?,?,?,?)",array_merge($args,[$sid,$key,$state]));
                $id=(int)$this->db->lastInsertId();$sum['discovered']++;
            }
            if($state==='subscribed')$todo[]=$id;
        }
        foreach($existing as $r)if($r['present'])$this->query("UPDATE {$this->itemTable} SET present=0 WHERE id=?",[$r['id']]);
        if($todo)$this->applyIds($sid,$todo,$sum);
        $this->query("UPDATE {$this->sourcesTable} SET initialized=1,last_sync=?,last_error=?,revision=revision+1 WHERE id=?",[time(),$notice,$sid]);
        return $sum;
    }
    // Any confirmation/ongoing refresh for an affected source must become stale atomically.
    private function excludeDeletedBundles(array $keys,int $alreadyTouched=0):void {
        foreach(array_chunk(array_unique($keys),200) as $chunk){
            $ph=implode(',',array_fill(0,count($chunk),'?'));
            $where="bundle IN ($ph) AND (state<>'excluded' OR local_app_id IS NOT NULL OR issue<>?)";
            $args=array_merge($chunk,['本地应用已删除']);
            $this->query("UPDATE {$this->sourcesTable} SET revision=revision+1 WHERE id<>? AND id IN (SELECT source_id FROM {$this->itemTable} WHERE $where)",array_merge([$alreadyTouched],$args));
            $this->query("UPDATE {$this->itemTable} SET state='excluded',local_app_id=NULL,issue=? WHERE $where",array_merge(['本地应用已删除'],$args));
        }
    }
    // Called only after the writer has verified ownership, identity and version.
    // Unrelated existing apps have no rule and must never be repriced on a match.
    private function syncPrice(int $sid,int $id,?array $rule,string $mode,array $app,array $result):void {
        $current=$result['local_lock'];
        $pricing=$rule['pricing']??'inherit';
        if($result['created']){
            if($rule || $mode!=='free')$this->savePrice($sid,$id,$pricing,$current);
            return;
        }
        if(!$rule)return;
        $last=$rule['last_lock'];
        if($last!==null && $last!==$current){
            // A change made in application management takes precedence.
            $this->query("DELETE FROM {$this->pricesTable} WHERE source_id=? AND item_id=?",[$sid,$id]);
            return;
        }
        if($last!==null && $mode!=='upstream')return;
        $target=$this->resolveLock($mode,$app,$current);
        if($target!==$current)$this->query("UPDATE {$this->appsTable} SET bt2b=? WHERE id=?",[$target,$result['id']]);
        if($last!==$target)$this->savePrice($sid,$id,$pricing,$target);
    }
    private function applyIds(int $sid,array $ids,array &$sum):void {
        $writer=new XgpAppWriter($this->db,$this->appsTable,$this->opts);
        $rules=$this->priceRules($sid);
        $default=$rules[0]['pricing']??'free';
        $owners=[];$claimed=[];
        foreach($this->all("SELECT id,bundle,local_app_id FROM {$this->itemTable} WHERE local_app_id IS NOT NULL AND (state='subscribed' OR bundle LIKE '@%') ORDER BY id") as $r){
            $owners[(int)$r['local_app_id']]=(int)$r['id'];
            $claimed[$r['bundle']]=(int)$r['id'];
        }
        foreach(array_chunk($ids,200) as $chunk){
            $ph=implode(',',array_fill(0,count($chunk),'?'));
            foreach($this->all("SELECT id,bundle,payload,local_app_id FROM {$this->itemTable} WHERE state='subscribed' AND present=1 AND source_id=? AND id IN ($ph) ORDER BY id",array_merge([$sid],$chunk)) as $row){
                $id=(int)$row['id']; $key=$row['bundle'];
                if(isset($claimed[$key]) && $claimed[$key]!==$id)$result=['result'=>'conflicts','issue'=>'同一 Bundle ID 已由其他订阅源管理'];
                else {
                    $app=json_decode($row['payload'],true,512,JSON_THROW_ON_ERROR);
                    $rule=$rules[$id]??null;
                    $mode=$rule['pricing']??'inherit';
                    if($mode==='inherit')$mode=$default;
                    $result=$writer->apply($app,$row['local_app_id']===null?null:(int)$row['local_app_id'],$owners,$id,$this->resolveLock($mode,$app));
                    if($result['result']==='applied')$this->syncPrice($sid,$id,$rule,$mode,$app,$result);
                }
                $sum[$result['result']]++;
                if(!empty($result['deleted'])){
                    // A local deletion is a tombstone for every known source with this identity.
                    $this->excludeDeletedBundles([$key],$sid);
                    unset($claimed[$key]);
                }elseif(isset($result['id'])){
                    $claimed[$key]=$id;$owners[$result['id']]=$id;
                    if(isset($result['description_hash'])){
                        $app['description_hash']=$result['description_hash'];
                        $payload=json_encode($app,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
                        $this->query("UPDATE {$this->itemTable} SET local_app_id=?,issue=?,payload=? WHERE id=?",[$result['id'],$result['issue'],$payload,$id]);
                    }else $this->query("UPDATE {$this->itemTable} SET local_app_id=?,issue=? WHERE id=?",[$result['id'],$result['issue'],$id]);
                }else $this->query("UPDATE {$this->itemTable} SET issue=? WHERE id=?",[$result['issue'],$id]);
            }
        }
    }
    private function checkedIds(array $ids):array {
        if(!$ids||count($ids)>200)$this->error('请选择 1 至 200 条有效记录');
        foreach($ids as $id)if((!is_string($id)&&!is_int($id))||!ctype_digit((string)$id)||(int)$id<1||(string)(int)$id!==(string)$id)$this->error('无效的目录记录');
        return array_values(array_unique(array_map('intval',$ids)));
    }
    public function setItems(int $sid,array $ids,string $state):array {
        if(!in_array($state,['subscribed','excluded'],true))$this->error('无效的订阅状态');
        $ids=$this->checkedIds($ids);
        return $this->tx(function()use($sid,$ids,$state){
            $s=$this->source($sid);
            $ph=implode(',',array_fill(0,count($ids),'?')); $args=array_merge([$sid],$ids);
            $where="source_id=? AND id IN ($ph)";
            if((int)$this->value("SELECT COUNT(*) FROM {$this->itemTable} WHERE $where",$args)!==count($ids))$this->error('选择的条目不属于当前源，请刷新');
            if($state==='subscribed' && (!$s['enabled'] || $this->value("SELECT COUNT(*) FROM {$this->itemTable} WHERE $where AND present=0",$args)))$this->error('请先启用此源，并仅选择上游仍存在的应用');
            // A source-only identity has no global marker to rediscover on
            // resubscribe. Reserve its link, but never refresh an excluded item.
            $unlink=$state==='excluded'?",local_app_id=CASE WHEN bundle LIKE '@%' THEN local_app_id ELSE NULL END":'';
            $this->query("UPDATE {$this->itemTable} SET state=?,issue=''".$unlink." WHERE $where",array_merge([$state],$args));
            $sum=$this->summary();
            if($state==='subscribed')$this->applyIds($sid,$ids,$sum);
            $this->query("UPDATE {$this->sourcesTable} SET revision=revision+1 WHERE id=?",[$sid]);
            return $sum;
        });
    }
    public function refresh(int $sid):array {
        $s=$this->source($sid);
        if(!$s['enabled'])$this->error('此源已暂停');
        try{
            $doc=$this->document($s['url']);
            return $this->tx(function()use($sid,$s,$doc){
                $current=$this->source($sid);
                if(!$current['enabled'] || $current['revision']!=$s['revision'])$this->error('抓取期间源已更新，请刷新后重试');
                return $this->ingest($current,$doc);
            });
        }catch(Throwable $e){
            $msg=$e instanceof XgpSubscriptionException?$e->getMessage():'同步未完成，当前源的事务未提交';
            $this->query("UPDATE {$this->sourcesTable} SET last_error=? WHERE id=? AND revision=?",[$msg,$sid,$s['revision']]);
            throw new XgpSubscriptionException($msg);
        }
    }
    public function markDeletedInTransaction(array $ids):void {
        if(!$this->db->inTransaction())throw new LogicException('Expected active application deletion transaction');
        $ids=array_values(array_unique(array_map('intval',$ids)));
        if(!$ids||!$this->installed())return;
        foreach(array_chunk($ids,200) as $chunk){
            $ph=implode(',',array_fill(0,count($chunk),'?'));
            $keys=$this->query("SELECT bundle FROM {$this->itemTable} WHERE local_app_id IN ($ph)",$chunk)->fetchAll(PDO::FETCH_COLUMN);
            foreach($this->all("SELECT keywords FROM {$this->appsTable} WHERE id IN ($ph)",$chunk) as $r){
                if(preg_match_all('/^\h*Bundle ID\h*[:：]\h*([a-zA-Z0-9][a-zA-Z0-9._-]{0,254})\h*\r?$/miu',(string)$r['keywords'],$m)===1)$keys[]=strtolower($m[1][0]);
            }
            $this->excludeDeletedBundles($keys);
        }
    }
}
