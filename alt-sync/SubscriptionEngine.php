<?php
declare(strict_types=1);
require_once __DIR__.'/normalize.php';
require_once __DIR__.'/XgpAppWriter.php';
require_once __DIR__.'/MultiSource.php';
require_once __DIR__.'/RemovedSources.php';

final class XgpSubscriptionException extends RuntimeException {}

final class XgpSubscriptionEngine {
    use XgpMultiSource, XgpRemovedSources;
    private $db, $prefix, $mysql, $sys, $sourcesTable, $itemTable, $appsTable, $opts;
    private $pricesTable, $pricesReady=false;
    private $cdnTable, $cdnReady=false;
    private $udidTable, $udidReady=false;
    private const UDID_DEFAULT=['enabled'=>0,'udid'=>''];
    private const CDN_DEFAULT=['enabled'=>0,'kind'=>'jsdelivr','host'=>'cdn.jsdelivr.net','origin'=>''];
    public const CDN_PROXY='gh-proxy.com';
    private const CDN_RAW_MAX=20000000;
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
        $this->cdnTable="`{$prefix}xgp_sub_cdn`";
        $this->udidTable="`{$prefix}xgp_sub_udid`";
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
    private static function cdnRepositoryValid(string $owner,string $repo,string $ref):bool {
        return preg_match('/\A[a-z0-9](?:[a-z0-9-]{0,37}[a-z0-9])?\z/i',$owner) && strpos($owner,'--')===false
            && preg_match('/\A[a-z0-9_.-]{1,100}\z/i',$repo) && $repo!=='.' && $repo!=='..'
            && preg_match('/\A[a-z0-9_][a-z0-9_.-]{0,254}\z/i',$ref) && strpos($ref,'..')===false && substr($ref,-1)!=='.';
    }
    private static function cdnSegmentValid(string $name):bool {
        return $name!=='.' && $name!=='..' && preg_match('/\A[\p{L}\p{M}\p{N}._~() +\[\]-]+\z/u',$name);
    }
    /** Reject even encoded credentials before forwarding a public path to a third party. */
    private static function cdnUnsigned(string $url):bool {
        return strlen($url)<=2048 && !preg_match('~[\x00-\x20\x7f?#\\\\]~',$url)
            && !preg_match('/(?:gh[pousr]_|github_pat_)/i',rawurldecode($url));
    }
    /** Accept only a concrete, unsigned GitHub file. No resolution or requests here. */
    public static function cdnFilePath(string $url,bool $allowBlob=false):?string {
        if(!self::cdnUnsigned($url) || !preg_match('~\Ahttps://(raw\.githubusercontent\.com|github\.com|cdn\.jsdelivr\.net)/(.+)\z~i',$url,$m))return null;
        $host=strtolower($m[1]);$path=explode('/',$m[2]);
        if(count($path)<4)return null;
        if($host==='cdn.jsdelivr.net'){
            if(array_shift($path)!=='gh')return null;
            $owner=array_shift($path);$spec=array_shift($path);
            if(substr_count($spec,'@')!==1)return null;
            [$repo,$ref]=explode('@',$spec);
        }else{
            $owner=array_shift($path);$repo=array_shift($path);
            if($host==='github.com'){
                $route=array_shift($path);
                if($route!=='raw' && !($allowBlob && $route==='blob'))return null;
            }
            $ref=array_shift($path);
            if($ref==='refs'){
                if(count($path)<3 || !in_array(array_shift($path),['heads','tags'],true))return null;
                $ref=array_shift($path);
            }
        }
        if(!$path || !self::cdnRepositoryValid($owner,$repo,$ref))return null;
        foreach($path as $i=>$segment){
            $name=rawurldecode($segment);
            if(!self::cdnSegmentValid($name))return null;
            $path[$i]=rawurlencode($name);
        }
        return '/gh/'.$owner.'/'.$repo.'@'.$ref.'/'.implode('/',$path);
    }
    private static function cdnReleaseAsset(string $url,string $extension):bool {
        if(!self::cdnUnsigned($url) || !preg_match('~\A(?i:https://github\.com)/([^/]+)/([^/]+)/releases/(?:download/([^/]+)|latest/download)/([^/]+)\z~',$url,$m))return false;
        return self::cdnRepositoryValid($m[1],$m[2],$m[3]===''?'latest':$m[3])
            && self::cdnSegmentValid(rawurldecode($m[4])) && strlen($m[4])>strlen($extension)
            && strcasecmp(substr($m[4],-strlen($extension)),$extension)===0;
    }
    public static function cdnFeedProxies():array {
        return array_values(array_unique(['gh-proxy.com',self::CDN_PROXY]));
    }
    // For eligibility only. Fetches, URL hashes and download snapshots use the full saved URL.
    public static function cdnFeedOrigin(string $url):?string {
        if(strlen($url)>2048)return null;
        foreach(self::cdnFeedProxies() as $host){
            $prefix='https://'.$host.'/';
            if(strncasecmp($url,$prefix,strlen($prefix))!==0)continue;
            $url=substr($url,strlen($prefix));
            if(!preg_match('~\Ahttps://(?:raw\.githubusercontent\.com|github\.com)/~i',$url))return null;
            break;
        }
        return (self::cdnFilePath($url,true)!==null || self::cdnReleaseAsset($url,'.json'))?$url:null;
    }
    public static function cdnSourceEligible(string $url):bool {
        return self::cdnFeedOrigin($url)!==null;
    }
    // A regular HTTPS catalogue can contain public GitHub IPAs. Never send that
    // catalogue (or its parameters) to a CDN based on the contents of its rows.
    public static function cdnDownloadsAllowed(string $url):bool {
        return strlen($url)<=2048 && filter_var($url,FILTER_VALIDATE_URL)
            && strcasecmp((string)parse_url($url,PHP_URL_SCHEME),'https')===0
            && parse_url($url,PHP_URL_USER)===null && parse_url($url,PHP_URL_FRAGMENT)===null;
    }
    private static function sameCdnFile(string $old,string $new):bool {
        $a=self::cdnFeedOrigin($old);
        $b=self::cdnFeedOrigin($new);
        if($a===null || $b===null)return false;
        if($a===$b)return true;
        // A pinned jsDelivr URL can migrate to the corresponding GitHub file.
        if(stripos($a,'https://cdn.jsdelivr.net/')!==0 && stripos($b,'https://cdn.jsdelivr.net/')!==0)return false;
        $path=self::cdnFilePath($a,true);
        return $path!==null && $path===self::cdnFilePath($b,true);
    }
    /** Canonical public hostname only; never accept a URL, IP literal or local suffix. */
    public static function cdnHostValid(string $host):bool {
        return strlen($host)<=253 && $host===strtolower($host)
            && filter_var($host,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME)
            && preg_match('/\.(?:[a-z]{2,63}|xn--[a-z0-9-]*[a-z0-9])\z/',$host)
            && !preg_match('/\.(?:localhost|local|localdomain|lan|home|internal|corp|intranet|private|arpa|onion|test|invalid|example|alt)\z/',$host);
    }
    private static function cdnDomain(string $value,bool $proxy):string {
        $host=strtolower(trim($value,' '));
        if($host==='')return $proxy?self::CDN_PROXY:self::CDN_DEFAULT['host'];
        if(preg_match('~\Ahttps://([^/]+)/?\z~',$host,$m))$host=$m[1];
        if(!self::cdnHostValid($host))throw new XgpSubscriptionException('请填写公网 HTTPS 域名，不含路径、端口或参数');
        if(in_array($host,['github.com','raw.githubusercontent.com',$proxy?self::CDN_DEFAULT['host']:self::CDN_PROXY],true))
            throw new XgpSubscriptionException('域名与所选 CDN 类型不匹配');
        return $host;
    }
    /** In auto mode, origin handles both the GitHub feed and Releases attachments. */
    public static function cdnOptions(array $options,string $sourceUrl):array {
        $o=$options+['host'=>'']+self::CDN_DEFAULT;
        if(!in_array($o['enabled'],[0,1,'0','1',false,true],true) || !in_array($o['kind'],['jsdelivr','ghproxy','auto'],true)
            || !is_string($o['host']) || !is_string($o['origin']) || ($o['kind']!=='auto' && $o['origin']!==''))
            throw new XgpSubscriptionException('CDN 设置无效，请刷新后重试');
        $host=self::cdnDomain($o['host'],$o['kind']==='ghproxy');
        $origin=$o['kind']==='auto'?self::cdnDomain($o['origin'],true):'';
        if($host===$origin)throw new XgpSubscriptionException('智能分流需要分别填写 jsDelivr 和 GitHub 代理域名');
        if($o['enabled'] && !self::cdnDownloadsAllowed($sourceUrl))
            throw new XgpSubscriptionException('请使用有效的 HTTPS 订阅地址');
        return ['enabled'=>(int)$o['enabled'],'kind'=>$o['kind'],'host'=>$host,'origin'=>$origin];
    }
    /** Build only the outgoing request. Do not rewrite source identity or the app payload.
     *  Private device requests must never be forwarded to a CDN by this switch. */
    private static function feedRequestUrl(string $url,?array $udid,?array $cdn):string {
        if(!empty($udid['enabled']))return self::udidRequestUrl($url,$udid);
        if(empty($cdn['enabled']) || self::cdnFeedOrigin($url)!==$url
            || stripos($url,'https://cdn.jsdelivr.net/')===0)return $url;
        $options=self::cdnOptions($cdn,$url);
        if($options['kind']==='jsdelivr'){
            $path=self::cdnFilePath($url,true);
            return $path===null?$url:'https://'.$options['host'].$path;
        }
        $host=$options['kind']==='auto'?$options['origin']:$options['host'];
        // A blob page contains HTML. Ask the proxy for the file itself.
        $file=preg_replace('~\Ahttps://github\.com/([^/]+)/([^/]+)/blob/~i','https://raw.githubusercontent.com/$1/$2/',$url);
        return 'https://'.$host.'/'.$file;
    }
    public static function cdnFeedPreview(string $url,array $options,bool $withUdid):?array {
        if($withUdid || !self::cdnSourceEligible($url))return null;
        return ['source'=>$url,'target'=>self::feedRequestUrl($url,null,$options)];
    }
    public static function cdnSize($bytes):?int {
        return (is_int($bytes)||is_string($bytes)) && preg_match('/\A[1-9][0-9]*\z/',(string)$bytes)
            && (string)(int)$bytes===(string)$bytes?(int)$bytes:null;
    }
    /** Pure routing shared by preview, checks and download. A null target means retain the original URL. */
    public static function cdnDecision(array $options,string $sourceUrl,string $url,?int $size):array {
        $type='other';
        $path=null;
        if(self::cdnReleaseAsset($url,'.ipa'))$type='release';
        elseif(stripos($url,'https://cdn.jsdelivr.net/')!==0 && preg_match('~/[^/]+\.ipa\z~i',$url)){
            $path=self::cdnFilePath($url);
            if($path!==null)$type='raw';
        }
        $keep=static fn(string $why)=>['target'=>null,'reason'=>$why,'type'=>$type];
        if($type==='other'){
            if(strpbrk($url,'?#')!==false)return $keep('含参数或片段，保留原链');
            if(stripos($url,'https://cdn.jsdelivr.net/')===0)return $keep('已经使用 jsDelivr，不重复加速');
            return $keep('不是可加速的公开 GitHub IPA 直链');
        }
        try{$o=self::cdnOptions($options,$sourceUrl);}
        catch(XgpSubscriptionException $e){return $keep($e->getMessage());}
        if(!$o['enabled'])return $keep('该订阅源未开启 CDN');
        if($type==='release'){
            if($o['kind']==='jsdelivr')return $keep('jsDelivr 不支持 Releases 附件');
            $host=$o['kind']==='auto'?$o['origin']:$o['host'];
        }else{
            if($o['kind']!=='ghproxy' && $size!==null && $size>0 && $size<=self::CDN_RAW_MAX)
                return ['target'=>'https://'.$o['host'].$path,'reason'=>'仓库文件使用 jsDelivr','type'=>$type];
            if($o['kind']==='jsdelivr')return $keep($size>self::CDN_RAW_MAX?'仓库文件超过 20 MB':'仓库文件大小未知');
            $host=$o['kind']==='auto'?$o['origin']:$o['host'];
        }
        // The proxy expects a complete HTTPS URL, not a second round of URL encoding.
        return ['target'=>'https://'.$host.'/'.$url,'reason'=>$type==='release'?'Releases 附件使用 GitHub 代理':'仓库文件使用 GitHub 代理','type'=>$type];
    }
    public static function udidOptions(array $options):array {
        $o=$options+self::UDID_DEFAULT;
        if(!in_array($o['enabled'],[0,1,'0','1',false,true],true) || !is_string($o['udid']))
            throw new XgpSubscriptionException('UDID 设置无效，请刷新后重试');
        $udid=trim($o['udid']);
        if($udid!=='' && !preg_match('/\A(?:[0-9a-f]{8}-[0-9a-f]{16}|[0-9a-f]{40})\z/iD',$udid))
            throw new XgpSubscriptionException('请填写有效的设备 UDID（40 位十六进制或 8 位-16 位格式）');
        if($o['enabled'] && $udid==='')throw new XgpSubscriptionException('开启 UDID 订阅后，请填写设备 UDID');
        return ['enabled'=>(int)$o['enabled'],'udid'=>$udid];
    }
    /** Change only the request URL. Keep source identity and stored payload metadata unchanged. */
    public static function udidRequestUrl(string $url,array $options):string {
        $o=self::udidOptions($options);
        if(!$o['enabled'])return $url;
        $pieces=explode('#',$url,2);
        $fragment=isset($pieces[1])?'#'.$pieces[1]:'';
        $parts=explode('?',$pieces[0],2);
        $query=[];
        foreach(isset($parts[1])?explode('&',$parts[1]):[] as $part){
            $key=urldecode(explode('=',$part,2)[0]);
            // Remove duplicates, encoded keys and PHP array variants of udid.
            if($part!=='' && !preg_match('/\Audid(?:\[.*\])?\z/D',$key))$query[]=$part;
        }
        $query[]='udid='.rawurlencode($o['udid']);
        return $parts[0].'?'.implode('&',$query).$fragment;
    }
    private function hasUdid():bool {
        return $this->udidReady || ($this->udidReady=$this->tableExists('xgp_sub_udid'));
    }
    public function sourceUdid(int $sid):array {
        if($sid<1 || !$this->hasUdid())return self::UDID_DEFAULT;
        $row=$this->query("SELECT enabled,udid FROM {$this->udidTable} WHERE source_id=?",[$sid])->fetch(PDO::FETCH_ASSOC);
        return $row?self::udidOptions($row):self::UDID_DEFAULT;
    }
    private function ensureUdid(?array $options):void {
        if($options===null || $options===self::UDID_DEFAULT || $this->hasUdid())return;
        if($this->db->inTransaction())throw new LogicException('Unexpected transaction during UDID setup');
        $end=$this->mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4':'';
        $this->db->exec("CREATE TABLE IF NOT EXISTS {$this->udidTable} (
            source_id BIGINT PRIMARY KEY, enabled SMALLINT NOT NULL DEFAULT 0, udid VARCHAR(40) NOT NULL)$end");
        $this->udidReady=true;
    }
    private function saveUdid(int $sid,?array $options):void {
        if($options===null)return;
        if($options===self::UDID_DEFAULT){
            if($this->hasUdid())$this->query("DELETE FROM {$this->udidTable} WHERE source_id=?",[$sid]);
            return;
        }
        $this->query("REPLACE INTO {$this->udidTable}(source_id,enabled,udid) VALUES (?,?,?)",[$sid,$options['enabled'],$options['udid']]);
    }
    private function normalizeCdn(?array $options,string $url):?array {
        return $options===null?null:self::cdnOptions($options,$url);
    }
    private function hasCdn():bool {
        return $this->cdnReady || ($this->cdnReady=$this->tableExists('xgp_sub_cdn'));
    }
    public function sourceCdn(int $sid):array {
        if($sid<1 || !$this->hasCdn())return self::CDN_DEFAULT;
        $row=$this->query("SELECT c.enabled,c.kind,c.host,c.origin,s.url FROM {$this->cdnTable} c
            JOIN {$this->sourcesTable} s ON s.id=c.source_id WHERE c.source_id=?",[$sid])->fetch(PDO::FETCH_ASSOC);
        if(!$row)return self::CDN_DEFAULT;
        try{return $this->normalizeCdn($row,$row['url']);}
        catch(XgpSubscriptionException $e){return self::CDN_DEFAULT;}
    }
    // Optional DDL must stay outside the MySQL source transaction.
    private function ensureCdn(?array $cdn):void {
        if($cdn===null || $cdn===self::CDN_DEFAULT || $this->hasCdn())return;
        if($this->db->inTransaction())throw new LogicException('Unexpected transaction during CDN setup');
        $end=$this->mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4':'';
        $this->db->exec("CREATE TABLE IF NOT EXISTS {$this->cdnTable} (
            source_id BIGINT PRIMARY KEY, enabled SMALLINT NOT NULL DEFAULT 0, kind VARCHAR(16) NOT NULL,
            host VARCHAR(253) NOT NULL, origin VARCHAR(253) NOT NULL)$end");
        $this->cdnReady=true;
    }
    private function saveCdn(int $sid,?array $cdn):void {
        if($cdn===null)return;
        if($cdn===self::CDN_DEFAULT){
            if($this->hasCdn())$this->query("DELETE FROM {$this->cdnTable} WHERE source_id=?",[$sid]);
            return;
        }
        $this->query("REPLACE INTO {$this->cdnTable}(source_id,enabled,kind,host,origin) VALUES (?,?,?,?,?)",
            [$sid,$cdn['enabled'],$cdn['kind'],$cdn['host'],$cdn['origin']]);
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
    private function versionKey(string $nameKey,string $version):string {
        return '@version:'.hash('sha256',json_encode([$nameKey,$version],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
    }
    // An older importer could leave both a name slot and a version slot for
    // one release. Never move a decision or link onto the pending duplicate.
    private static function slotPriority(array $row):array {
        return [$row['state']!=='pending',$row['local_app_id']!==null,(bool)$row['present'],-(int)$row['id']];
    }
    private function scopedApps(int $sid,array $apps,array $existing):array {
        $out=[];$history=[];
        foreach($existing as $row)if(isset($row['history_name']))$history[$row['history_name']]=true;
        foreach($apps as $key=>$app){
            if(isset($app['source_key'])){
                $key=$app['source_key'].':'.$sid;
                if(isset($app['variant_key'])){
                    $name=$app['name_key'].':'.$sid;
                    $version=$app['variant_key'].':'.$sid;
                    // Only a first-ever singleton can start a new name slot.
                    // A different release must use its own version slot even
                    // when the source has stopped listing its siblings.
                    if(isset($existing[$name]) || isset($existing[$version]) || isset($history[$app['name_key']]))$key=$version;
                    if($app['release_hash']!=='' && ($existing[$name]['release_hash']??'')===$app['release_hash'] &&
                        (!isset($existing[$version]) || self::slotPriority($existing[$name])>self::slotPriority($existing[$version]))){
                        $key=$name;
                    }
                    unset($app['variant_key']);
                }
                $app['source_key']=$key;
            }
            $out[$key]=$app;
        }
        return $out;
    }
    private function document(string $url,?array $udid=null,?array $cdn=null):array {
        if(strlen($url)>2048||alt_sync_norm_url($url)===''||strtolower((string)parse_url($url,PHP_URL_SCHEME))!=='https')$this->error('请填写有效的 HTTPS 软件源地址');
        $fallback=null;$usedMirror=false;
        try {
            $request=self::feedRequestUrl($url,$udid,$cdn);
            if(!function_exists('xgpFetchFeed'))require_once __DIR__.'/SubscriptionFetch.php';
            // Retry only the same unsigned public repo file. Never send device
            // identifiers, private URLs, prefixed addresses or Releases to a mirror.
            if(empty($udid['enabled']) && !empty($cdn['enabled']) && $cdn['kind']==='auto'
                && $request!==$url && self::cdnFeedOrigin($url)===$url && ($path=self::cdnFilePath($url,true))!==null){
                $fallback='https://'.self::cdnOptions($cdn,$url)['host'].$path;
            }
            if($fallback===null)$doc=xgpFetchFeed($request);
            else{
                require_once __DIR__.'/SubscriptionFetch.php';
                [$doc,$usedMirror]=xgpFetchSmartFeed($request,$fallback);
            }
        } catch(XgpFeedLimitException $e){
            $this->error($e->getMessage());
        } catch(XgpFeedNetworkException $e){
            $this->error($e->getMessage().'请稍后重试或检查订阅线路。');
        } catch(JsonException $e){
            $this->error('返回内容不是有效的 JSON，请检查订阅地址是否指向软件源文件。');
        } catch(Throwable $e){
            if(isset($request) && $request!==$url && empty($udid['enabled']))
                $this->error('通过 CDN 读取目录失败，请检查加速域名是否支持该源、JSON 格式和大小限制，或关闭 CDN 后重试');
            $this->error('无法读取软件源：请检查地址、网络、HTTPS 证书、JSON 格式和大小限制');
        }
        if(!isset($doc['apps'])||!is_array($doc['apps'])||count($doc['apps'])>ALT_SYNC_MAX_APPS)$this->error('需要包含 apps 列表的兼容 JSON，最多 '.number_format(ALT_SYNC_MAX_APPS).' 个应用');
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
        // Same-name historical versions are separate entries. Give each a
        // temporary key until normalization has selected its actual release.
        // Duplicate explicit upstream IDs remain ambiguous and are rejected.
        $counts=array_count_values($keys);$duplicates=0;$variantNames=[];
        foreach($keys as $i=>$key){
            if($counts[$key]>1 || ($nameCounts[$key]??0)>1){
                if(strpos($key,'@name:')===0){
                    $keys[$i]='@version:'.hash('sha256',$key.':'.$i);
                    $variantNames[$keys[$i]]=$key;
                }else{unset($keys[$i]);++$duplicates;}
            }
        }
        try {$norm=alt_normalize($doc,$url,$keys,true);}
        catch(Throwable $e){$this->error('未发现可订阅 App：请检查重复编号、应用名称、版本号和下载地址。');}
        $entries=[];$versionCounts=[];
        foreach($norm['apps'] as $a){
            // Local category.bt1a is TEXT; do not silently truncate oversized links
            // or let a malformed single URL abort a whole source transaction.
            if(strlen($a['fields']['bt1a'])>65535)continue;
            $base=$a['source_key']??strtolower($a['bundle_id']);
            $nameKey=$variantNames[$base]??null;
            $a['local_type']=$groups[$nameKey??$base]??'default';
            // Keep compact identities of the winning release, not its
            // potentially truncated display name/version or download URL.
            $a['name_key']=$nameKey??(strpos($base,'@name:')===0?$base:$this->nameKey($a['source_name']??''));
            $a['release_hash']=($a['source_version']??'')===''?'':hash('sha256',$a['source_version']);
            if($nameKey!==null){
                $base=$a['source_key']=$a['variant_key']=$this->versionKey($nameKey,$a['source_version']);
                $versionCounts[$base]=($versionCounts[$base]??0)+1;
            }elseif(strpos($base,'@name:')===0){
                $a['variant_key']=$this->versionKey($base,$a['source_version']);
            }
            unset($a['source_name'],$a['source_version']);
            $entries[]=[$base,$a];
        }
        $out=[];$versions=0;
        foreach($entries as [$key,$a]){
            // No first/last-wins for identical names AND versions, regardless
            // of date, list order or download URL.
            if(($versionCounts[$key]??0)>1){++$duplicates;continue;}
            if(isset($versionCounts[$key]))++$versions;
            $out[$key]=$a;
        }
        $notice=$versions?"已按名称与版本分别保留 {$versions} 条同名应用。":'';
        if($duplicates)$notice.="已跳过 {$duplicates} 条编号重复或同名同版本的无 Bundle ID 应用，未覆盖本地记录。";
        if(!$out)$this->error($notice.'源中没有可入库的兼容应用（请核对名称、版本和下载地址长度）');
        if($usedMirror)$notice='已通过 jsDelivr 备用线路读取。镜像可能有延迟，本次不会累计缺失。'.$notice;
        // A cached mirror must never count as proof that an upstream app was removed.
        return [$out,$notice,!$usedMirror && count($out)===count($doc['apps']),$usedMirror];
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
        $sameFeed=self::sameCdnFile($before['url'],$url);
        [$apps,$notice,,$mirror]=$this->document($url,$this->sourceUdid($sid),$sameFeed?$this->sourceCdn($sid):null);
        return $this->tx(function()use($sid,$url,$expectedRevision,$apps,$notice,$sameFeed,$mirror){
            $this->checkedSource($sid,$expectedRevision);
            $this->availableUrl($url,$sid);
            $existing=$this->inventory($sid);
            $apps=$this->scopedApps($sid,$apps,$existing);
            $result=['matched'=>0,'new_pending'=>0,'absent'=>0,'retained_subscribed'=>0,'revision'=>$expectedRevision+1];
            $subscribed=0;
            foreach($existing as $r){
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
                    $this->updateItemValues($existing[$bundle],$args);
                    unset($existing[$bundle]);++$result['matched'];
                }else{
                    $this->query("INSERT INTO {$this->itemTable}(name,version,payload,source_id,bundle,state,present) VALUES(?,?,?,?,?,'pending',1)",array_merge($args,[$sid,$bundle]));
                    ++$result['new_pending'];
                }
            }
            if(!$mirror)foreach($existing as $r){
                if($r['present'])$this->query("UPDATE {$this->itemTable} SET present=0 WHERE id=?",[$r['id']]);
                ++$result['absent'];
            }
            $this->clearSourceRecovery($sid);
            // Switching transport for the exact same GitHub file keeps its CDN settings.
            if(!$sameFeed && $this->hasCdn()){
                $this->query("UPDATE {$this->cdnTable} SET enabled=0 WHERE source_id=?",[$sid]);
            }
            $this->query("UPDATE {$this->sourcesTable} SET url=?,url_hash=?,initialized=1,last_sync=?,last_error=?,revision=revision+1 WHERE id=?",[ $url,hash('sha256',$url),time(),$notice,$sid ]);
            return $result;
        });
    }
    public function sourceRemovalImpact(int $sid,int $expectedRevision):array {
        $this->checkedSource($sid,$expectedRevision);
        $counts=$this->query("SELECT COUNT(*) AS items,SUM(CASE WHEN state='subscribed' THEN 1 ELSE 0 END) AS subscribed FROM {$this->itemTable} WHERE source_id=?",[$sid])->fetch(PDO::FETCH_ASSOC);
        [$otherApps,$otherBundles]=$this->sourceReferences($sid);
        $candidates=$this->removalCandidates($sid);
        $delete=[];$names=[];$proof=hash_init('sha256');$shared=$protected=0;
        foreach($candidates as $id=>$row){
            $keep=isset($otherApps[$id]) || (bool)array_intersect_key($row['bundles'],$otherBundles);
            hash_update($proof,serialize([$id,$row,$keep]));
            if($keep){++$shared;continue;}
            if($row['guard']!==''){++$protected;continue;}
            $delete[]=$id;
            if(count($names)<10)$names[]=$row['name'];
        }
        $this->checkedSource($sid,$expectedRevision);
        return ['items'=>(int)$counts['items'],'subscribed'=>(int)$counts['subscribed'],'local_apps'=>count($candidates),
            'delete_apps'=>count($delete),'shared_apps'=>$shared,'protected_apps'=>$protected,'delete_ids'=>$delete,'names'=>$names,
            'fingerprint'=>hash_final($proof)];
    }
    public function removeSource(int $sid,int $expectedRevision,bool $deleteApps=false,?string $expectedFingerprint=null,bool $includeArchiveId=false):array {
        if(!$deleteApps){
            $this->checkedSource($sid,$expectedRevision);
            // A catalogue with no subscriptions has no local apps to archive.
            if($this->query("SELECT 1 FROM {$this->itemTable} WHERE source_id=? AND state='subscribed' LIMIT 1",[$sid])->fetchColumn()){
                $this->ensureRemovedSources();
            }
        }
        return $this->tx(function()use($sid,$expectedRevision,$deleteApps,$expectedFingerprint,$includeArchiveId){
            $source=$this->checkedSource($sid,$expectedRevision);
            $row=$this->query("SELECT COUNT(*) AS removed_items, COUNT(local_app_id) AS unlinked_apps FROM {$this->itemTable} WHERE source_id=?",[$sid])->fetch(PDO::FETCH_ASSOC);
            $impact=null;$archiveId=0;
            if($deleteApps){
                $impact=$this->sourceRemovalImpact($sid,$expectedRevision);
                if($expectedFingerprint===null || !hash_equals($impact['fingerprint'],$expectedFingerprint))$this->error('关联应用或共享关系已变化，请重新查看删除影响');
                foreach(array_chunk($impact['delete_ids'],200) as $chunk){
                    $ph=implode(',',array_fill(0,count($chunk),'?'));
                    $rows=$this->all("SELECT id FROM {$this->appsTable} WHERE id IN ($ph)".($this->mysql?' FOR UPDATE':''),$chunk);
                    if(count($rows)!==count($chunk))$this->error('关联应用已变化，请重新查看删除影响');
                }
                if(!hash_equals($this->sourceRemovalImpact($sid,$expectedRevision)['fingerprint'],$expectedFingerprint))$this->error('关联应用已变化，请重新查看删除影响');
                $this->deleteExclusiveApps($impact['delete_ids']);
            }else $archiveId=$this->archiveSourceApps($source);
            $this->multiForgetSource($sid);
            $this->saveCdn($sid,self::CDN_DEFAULT);
            $this->saveUdid($sid,self::UDID_DEFAULT);
            if($this->hasPrices())$this->query("DELETE FROM {$this->pricesTable} WHERE source_id=?",[$sid]);
            $this->query("DELETE FROM {$this->itemTable} WHERE source_id=?",[$sid]);
            $this->query("DELETE FROM {$this->sourcesTable} WHERE id=?",[$sid]);
            $result=['removed_items'=>(int)$row['removed_items'],'unlinked_apps'=>(int)$row['unlinked_apps']];
            if($includeArchiveId)$result['archive_id']=$archiveId;
            if($deleteApps){
                $result+=['deleted_apps'=>$impact['delete_apps'],'retained_shared'=>$impact['shared_apps']];
                if($this->hasMulti())$this->multiLog('源 #'.$sid.' 同时删除本地 App '.$impact['delete_apps'].' 项，保留共享 App '.$impact['shared_apps'].' 项');
            }
            return $result;
        });
    }
    public function addSource(string $name,string $url,string $policy,string $pricing='free',?array $multi=null,?array $cdn=null,?array $udid=null,string $initialPolicy='pending'):int {
        $this->meta($name,$policy); $url=trim($url);
        if(!in_array($initialPolicy,['auto','pending'],true))$this->error('请选择首次添加时的订阅方式');
        $this->validatePrice($pricing);
        $cdn=$this->normalizeCdn($cdn,$url);
        $udid=$udid===null?null:self::udidOptions($udid);
        $this->availableUrl($url); // Recheck under the write lock after the fetch.
        $apps=$this->document($url,$udid,$cdn);
        $multi=$this->prepareMultiSource($multi);
        $this->ensureCdn($cdn);
        $this->ensureUdid($udid);
        if($pricing!=='free')$this->ensurePrices();
        // Creating a feed changes the scan snapshot. Wait for an active batch
        // outside the edit transaction, after the upstream request has finished.
        $cfg=$this->multiSettings();
        $scanning=$cfg['enabled'] && $cfg['checks'];
        if($initialPolicy==='auto' && $scanning && !empty($multi['probe']))$this->ensureMultiTask();
        $lane=$scanning?$this->takeJobLock('batch',30):'';
        if($lane===null)$this->error('检测批次还在运行，请稍后重试添加。当前源尚未写入。');
        try{
            return $this->tx(function()use($name,$url,$policy,&$apps,$pricing,$multi,$cdn,$udid,$initialPolicy){
                $hash=hash('sha256',$url);
                $this->availableUrl($url);
                $this->query("INSERT INTO {$this->sourcesTable} (name,url,url_hash,policy) VALUES(?,?,?,?)",[trim($name),$url,$hash,$policy]);
                $id=(int)$this->db->lastInsertId();
                $this->saveCdn($id,$cdn);
                $this->saveUdid($id,$udid);
                if($pricing!=='free')$this->savePrice($id,0,$pricing,null);
                if($multi!==null)$this->writeMultiSource($id,$multi);
                $result=$this->ingest($this->source($id),$apps,$initialPolicy);
                $apps=null; // Release the feed before reading the aggregation catalog.
                if(!empty($result['initial_ids'])){
                    $ids=$result['initial_ids'];
                    $this->applyMulti(array_fill_keys($ids,true));
                    if($this->multiSettings()['checks'] && !empty($multi['probe'])){
                        if(!$this->hasMultiTask())$this->error('检测设置已变化，请重新添加订阅源。');
                        $this->queueSelection($ids,true,true);
                    }
                }
                return $id;
            });
        }finally{$this->releaseJobLock($lane);}
    }
    public function updateSource(int $id,string $name,string $policy,bool $enabled,?string $pricing=null,?int $expectedRevision=null,?array $multi=null,?array $cdn=null,?array $udid=null):void {
        $this->meta($name,$policy);
        if($pricing!==null)$this->validatePrice($pricing);
        if($cdn!==null || $udid!==null){
            $source=$expectedRevision===null?$this->source($id):$this->checkedSource($id,$expectedRevision);
            $cdn=$this->normalizeCdn($cdn,$source['url']);
            if($udid!==null)$udid=self::udidOptions(array_replace($this->sourceUdid($id),$udid));
        }elseif($expectedRevision!==null)$this->checkedSource($id,$expectedRevision);
        if($pricing!==null && $pricing!=='free')$this->ensurePrices();
        $multi=$this->prepareMultiSource($multi);
        $this->ensureCdn($cdn);
        $this->ensureUdid($udid);
        $this->tx(function()use($id,$name,$policy,$enabled,$pricing,$expectedRevision,$multi,$cdn,$udid){
            $current=$expectedRevision===null?$this->source($id):$this->checkedSource($id,$expectedRevision);
            $this->saveCdn($id,$this->normalizeCdn($cdn,$current['url']));
            $this->saveUdid($id,$udid);
            if($multi!==null)$this->writeMultiSource($id,$multi);
            if(!$enabled && ($multi===null || !empty($multi['probe'])))$this->clearSourceRecovery($id);
            if($pricing!==null && ($this->priceRules($id,[])[0]['pricing']??'free')!==$pricing){
                // Freeze existing inherited prices at the local value. A new
                // default applies only to unimported apps or explicit reapply.
                $this->query("DELETE FROM {$this->pricesTable} WHERE source_id=? AND item_id>0 AND pricing='inherit' AND last_lock IS NOT NULL",[$id]);
                $this->savePrice($id,0,$pricing,null);
            }
            $this->query("UPDATE {$this->sourcesTable} SET name=?,policy=?,enabled=?,revision=revision+1 WHERE id=?",[trim($name),$policy,(int)$enabled,$id]);
        });
    }
    private function itemFilter(int $id,string $state,string $search):array {
        $where='source_id=?'; $args=[$id];
        if($state!==''){
            if(!in_array($state,['pending','subscribed','excluded'],true))$this->error('无效筛选');
            $where.=' AND state=?';$args[]=$state;
        }
        if(trim($search)!==''){$where.=" AND (name LIKE ? ESCAPE '!' OR bundle LIKE ? ESCAPE '!')"; $p='%'.strtr(trim($search),['!'=>'!!','%'=>'!%','_'=>'!_']).'%';$args[]=$p;$args[]=$p;}
        return [$where,$args];
    }
    /** Resolve the same filter as the paginated catalog, bound to its displayed revision/count. */
    public function matchingItemIds(int $sid,string $state,string $search,int $revision,int $expectedCount,bool $presentOnly=false):array {
        $this->checkedSource($sid,$revision);
        [$where,$args]=$this->itemFilter($sid,$state,$search);
        $rows=$this->all("SELECT id,present FROM {$this->itemTable} WHERE $where ORDER BY id LIMIT ".(ALT_SYNC_MAX_APPS+1),$args);
        if(!$rows || count($rows)>ALT_SYNC_MAX_APPS || count($rows)!==$expectedCount)$this->error('筛选结果已变化或超出批量上限，请刷新后重新全选');
        $this->checkedSource($sid,$revision);
        $ids=[];$skipped=0;
        foreach($rows as $row){
            if($presentOnly && !(int)$row['present']){++$skipped;continue;}
            $ids[]=(int)$row['id'];
        }
        return ['ids'=>$ids,'skipped'=>$skipped];
    }
    public function items(int $id,string $state='',string $search='',int $page=1,int $limit=40):array {
        [$where,$args]=$this->itemFilter($id,$state,$search);
        $limit=max(1,min(200,$limit));$offset=(max(1,min(1000000,$page))-1)*$limit;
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
            $lock=$this->mysql?' FOR UPDATE':'';
            $mode=$pricing==='inherit'?($this->priceRules($sid,[])[0]['pricing']??'free'):$pricing;
            $linked=0;
            foreach(array_chunk($ids,200) as $chunk){
                $ph=implode(',',array_fill(0,count($chunk),'?'));
                $rows=$this->all("SELECT id,state,local_app_id,payload FROM {$this->itemTable}
                    WHERE source_id=? AND id IN ($ph) ORDER BY id".$lock,array_merge([$sid],$chunk));
                if(count($rows)!==count($chunk))$this->error('选择的条目不属于当前源，请刷新');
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
            }
            $this->query("UPDATE {$this->sourcesTable} SET revision=revision+1 WHERE id=?",[$sid]);
            return ['count'=>count($ids),'linked'=>$linked];
        });
    }
    private function summary():array {return ['applied'=>0,'conflicts'=>0,'skipped'=>0,'discovered'=>0];}
    private function inventory(int $sid):array {
        // Stream the original metadata only when resolving a slot or local link.
        // For other MySQL rows send a digest instead of the full MEDIUMTEXT.
        $history="bundle LIKE '@%' OR local_app_id IS NOT NULL";
        $digest=$this->mysql?'SHA2(CAST(payload AS BINARY),256)':'payload';
        $sql="SELECT id,bundle,name,version,state,present,local_app_id,
            CASE WHEN $history THEN payload END AS previous,
            CASE WHEN NOT ($history) THEN $digest END AS payload_hash
            FROM {$this->itemTable} WHERE source_id=$sid";
        $rows=[];
        foreach($this->scanRows($sql) as $r){
            if(!$this->mysql || isset($r['previous']))$r['payload_hash']=hash('sha256',$r['previous']??$r['payload_hash']);
            if(isset($r['previous'])){
                $old=json_decode($r['previous'],true,512,JSON_THROW_ON_ERROR);
                if(isset($r['local_app_id'],$old['_created_app']))$r['_created_app']=$old['_created_app'];
                if(isset($r['local_app_id'],$old['description_hash']))$r['description_hash']=$old['description_hash'];
                if(strpos($r['bundle'],'@name:')===0){
                    // Legacy payloads lost everything beyond the 50-character
                    // display limit. At that limit an exact match is unproven.
                    $r['release_hash']=$old['release_hash']??(preg_match('/\A.{1,49}\z/us',$r['version'])?hash('sha256',$r['version']):'');
                }elseif(strpos($r['bundle'],'@version:')===0){
                    $r['history_name']=$old['name_key']??$this->nameKey($r['name']);
                }
            }
            unset($r['previous']);
            $rows[$r['bundle']]=$r;
        }
        return $rows;
    }
    private function itemValues(array $app,?array $old):array {
        unset($app['_created_app']);
        if(isset($old['_created_app']))$app['_created_app']=$old['_created_app'];
        if(isset($app['source_key'],$old['description_hash']))$app['description_hash']=$old['description_hash'];
        return [$app['fields']['name'],$app['fields']['nickname'],json_encode($app,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)];
    }
    private function updateItemValues(array $row,array $values):void {
        [$name,$version,$payload]=$values;
        if($row['payload_hash']!==hash('sha256',$payload)){
            $this->query("UPDATE {$this->itemTable} SET name=?,version=?,payload=?,present=1 WHERE id=?",[$name,$version,$payload,$row['id']]);
        }elseif($row['name']!==$name || $row['version']!==$version){
            $this->query("UPDATE {$this->itemTable} SET name=?,version=?,present=1 WHERE id=?",[$name,$version,$row['id']]);
        }elseif((int)$row['present']!==1){
            $this->query("UPDATE {$this->itemTable} SET present=1 WHERE id=?",[$row['id']]);
        }
    }
    private function ingest(array $source,array $document,string $initialPolicy='pending'):array {
        $sum=$this->summary(); $sid=(int)$source['id'];
        [$apps,$notice]=$document;
        $existing=$this->inventory($sid);
        $apps=$this->scopedApps($sid,$apps,$existing);
        $missingNames=[];$missingFallback=[];$lostNameKey=false;
        foreach($existing as $r){
            if(!isset($apps[$r['bundle']])){
                $nameKey=$this->nameKey($r['name']);
                $missingNames[$nameKey]=true;
                if(strpos($r['bundle'],'@')===0)$missingFallback[$nameKey]=true;
                if($r['present'] && strpos($r['bundle'],'@name:')===0)$lostNameKey=true;
            }
        }
        $multi=$this->multiSettings();
        $lost=array_diff_key($existing,$apps);
        $protected=!empty($document[3]);
        if($multi['enabled'] && $source['initialized']){
            $previous=count(array_filter($existing,static function($r){return (int)$r['present'];}));
            $loss=count(array_filter($lost,static function($r){return (int)$r['present'];}));
            $protected=!(bool)($document[2]??false) || ($multi['drop'] && $previous>0 && $loss*100 >= $previous*$multi['drop']);
            if($protected && $lost)$notice='目录不完整或应用减少达到保护阈值，已暂停缺失计数。'.$notice;
            $this->multiPresence($existing,$lost,$protected);
        }
        // The initial choice is consumed only on creation. The stored policy
        // always controls later discoveries, never a previously pending item.
        $first=!$source['initialized'];
        $auto=($first?$initialPolicy:$source['policy'])==='auto';
        $deleted=[];
        if($auto && ($first || $multi['enabled'])){
            $deleted=array_fill_keys($this->query("SELECT DISTINCT bundle FROM {$this->itemTable} WHERE state='excluded' AND issue='本地应用已删除' AND bundle NOT LIKE '@%'")->fetchAll(PDO::FETCH_COLUMN),true);
        }
        $todo=[]; $newState=$auto?'subscribed':'pending';
        foreach($apps as $key=>$a){
            $args=$this->itemValues($a,$existing[$key]??null);
            if(isset($existing[$key])){
                $r=$existing[$key]; $id=(int)$r['id'];
                $this->updateItemValues($r,$args);
                $state=$r['state']; unset($existing[$key]);
            }else{
                // An apparent rename or change of identity method needs a
                // human choice, not a second auto-import or a guessed mapping.
                $nameKey=$this->nameKey($args[0]);
                $uncertain=strpos($key,'@version:')===0 || isset($missingFallback[$nameKey]) ||
                    (isset($a['source_key']) && ($lostNameKey || isset($missingNames[$nameKey])));
                $state=(!$first && $uncertain)||isset($deleted[$key])?'pending':$newState;
                $this->query("INSERT INTO {$this->itemTable} (name,version,payload,source_id,bundle,state) VALUES(?,?,?,?,?,?)",array_merge($args,[$sid,$key,$state]));
                $id=(int)$this->db->lastInsertId();$sum['discovered']++;
            }
            if($state==='subscribed')$todo[]=$id;
        }
        if($multi['enabled'])$this->multiLog('源 #'.$sid.' · 目录 '.count($apps).' 项 · 新发现 '.$sum['discovered'].' · '.($protected?'目录保护，未累计缺失':'未匹配 '.count($existing).' 项'));
        if(!$protected)foreach($existing as $r)if($r['present'])$this->query("UPDATE {$this->itemTable} SET present=0 WHERE id=?",[$r['id']]);
        if($todo && !$multi['enabled'])$this->applyIds($sid,$todo,$sum);
        elseif($first && $todo)$sum['initial_ids']=$todo;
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
            foreach($this->all("SELECT id,bundle,payload,local_app_id,issue FROM {$this->itemTable} WHERE state='subscribed' AND present=1 AND source_id=? AND id IN ($ph) ORDER BY id",array_merge([$sid],$chunk)) as $row){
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
                    // A single-source match may have adopted an existing, hand-entered application.
                    $payload=$row['payload'];
                    if(isset($result['description_hash']) || $row['local_app_id']===null){
                        if($row['local_app_id']===null)$app['_created_app']=!empty($result['created'])?(int)$result['id']:0;
                        if(isset($result['description_hash']))$app['description_hash']=$result['description_hash'];
                        $payload=json_encode($app,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
                    }
                    if($payload!==$row['payload']){
                        $this->query("UPDATE {$this->itemTable} SET local_app_id=?,issue=?,payload=? WHERE id=?",[$result['id'],$result['issue'],$payload,$id]);
                    }elseif($row['local_app_id']===null || (int)$row['local_app_id']!==(int)$result['id'] || $row['issue']!==$result['issue']){
                        $this->query("UPDATE {$this->itemTable} SET local_app_id=?,issue=? WHERE id=?",[$result['id'],$result['issue'],$id]);
                    }
                }elseif($row['issue']!==$result['issue'])$this->query("UPDATE {$this->itemTable} SET issue=? WHERE id=?",[$result['issue'],$id]);
            }
        }
    }
    private function checkedIds(array $ids):array {
        if(!$ids||count($ids)>ALT_SYNC_MAX_APPS)$this->error('请选择 1 至 '.number_format(ALT_SYNC_MAX_APPS).' 条有效记录');
        foreach($ids as $id)if((!is_string($id)&&!is_int($id))||!ctype_digit((string)$id)||(int)$id<1||(string)(int)$id!==(string)$id)$this->error('无效的目录记录');
        return array_values(array_unique(array_map('intval',$ids)));
    }
    public function setItems(int $sid,array $ids,string $state,?int $expectedRevision=null):array {
        if(!in_array($state,['subscribed','excluded'],true))$this->error('无效的订阅状态');
        $ids=$this->checkedIds($ids);
        return $this->tx(function()use($sid,$ids,$state,$expectedRevision){
            $s=$expectedRevision===null?$this->source($sid):$this->checkedSource($sid,$expectedRevision);
            foreach(array_chunk($ids,200) as $chunk){
                $ph=implode(',',array_fill(0,count($chunk),'?')); $args=array_merge([$sid],$chunk);
                $where="source_id=? AND id IN ($ph)";
                if((int)$this->value("SELECT COUNT(*) FROM {$this->itemTable} WHERE $where",$args)!==count($chunk))$this->error('选择的条目不属于当前源，请刷新');
                if($state==='subscribed' && (!$s['enabled'] || $this->value("SELECT COUNT(*) FROM {$this->itemTable} WHERE $where AND present=0",$args)))$this->error('请先启用此源，并仅选择上游仍存在的应用');
                // Keep every chunk in the same transaction; a late failure rolls back the whole selection.
                if($state==='excluded' && $this->hasMulti()){
                    $this->query("UPDATE {$this->mt('apps')} SET locked_item=0 WHERE locked_item IN ($ph)",$chunk);
                    $this->query("UPDATE {$this->mt('apps')} SET active_item=0,active_url_hash='' WHERE active_item IN ($ph)",$chunk);
                }
                $unlink=$state==='excluded'?",local_app_id=CASE WHEN bundle LIKE '@%' THEN local_app_id ELSE NULL END":'';
                $this->query("UPDATE {$this->itemTable} SET state=?,issue=''".$unlink." WHERE $where",array_merge([$state],$args));
            }
            $sum=$this->summary();
            if($state==='subscribed' && !$this->multiSettings()['enabled'])$this->applyIds($sid,$ids,$sum);
            $this->query("UPDATE {$this->sourcesTable} SET revision=revision+1 WHERE id=?",[$sid]);
            return $sum;
        });
    }
    public function refresh(int $sid):array {
        $s=$this->source($sid);
        if(!$s['enabled'])$this->error('此源已暂停');
        try{
            $doc=$this->document($s['url'],$this->sourceUdid($sid),$this->sourceCdn($sid));
            return $this->tx(function()use($sid,$s,$doc){
                $current=$this->source($sid);
                if(!$current['enabled'] || $current['revision']!=$s['revision'])$this->error('抓取期间源已更新，请刷新后重试');
                return $this->ingest($current,$doc);
            });
        }catch(Throwable $e){
            $msg=$e instanceof XgpSubscriptionException?$e->getMessage():'同步未完成，当前源的事务未提交';
            $this->query("UPDATE {$this->sourcesTable} SET last_error=? WHERE id=? AND revision=?",[$msg,$sid,$s['revision']]);
            if($this->multiSettings()['enabled'])$this->multiLog('源 #'.$sid.' · 同步失败，保留上次目录');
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
            // Explicit variants can share a package id. Keep the other
            // variant's ownership and its independently selected candidates.
            if($this->hasMulti()){
                $this->multiDeleted($chunk);
                $stillUsed=$this->query("SELECT DISTINCT i.bundle FROM {$this->itemTable} i LEFT JOIN {$this->mt('links')} l ON l.item_id=i.id WHERE (i.local_app_id IS NOT NULL AND i.local_app_id NOT IN ($ph)) OR l.app_id>0",$chunk)->fetchAll(PDO::FETCH_COLUMN);
                $keys=array_diff($keys,$stillUsed);
            }
            $this->excludeDeletedBundles($keys);
        }
    }
}
