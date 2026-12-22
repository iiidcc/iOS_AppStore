<?php
declare(strict_types=1);

require_once __DIR__.'/xgp-update-package.php';

/** One private directory per installation. Never fall back to uploads or public caches. */
final class XgpUpdates {
    private string $root;
    private string $work;
    private string $current;
    private XgpUpdateFeed $feed;
    private $db;
    private $notify;
    private array $cache=[];
    private const DEFAULTS=['auto'=>true,'notify'=>false,'email'=>'','route'=>'auto','proxy'=>''];
    private const LIFE=86400;

    public function __construct(string $root,$db=null,?XgpUpdateFeed $feed=null,?callable $notify=null) {
        $this->root=(string)realpath($root);
        if ($this->root==='') throw new RuntimeException('无法定位网站目录。');
        $this->work=defined('XGP_UPDATE_DIR')?rtrim((string)XGP_UPDATE_DIR,'/\\'):
            XgpUpdateFiles::defaultWork($this->root);
        $this->current=$this->version();
        $this->feed=$feed??new XgpUpdateFeed();
        $this->db=$db;
        $this->notify=$notify;
        $this->load();
    }
    private function version(): string {
        $file=$this->root.'/version.txt';
        $v=@is_file($file)&&!@is_link($file)?trim((string)@file_get_contents($file,false,null,0,64)):'';
        return XgpUpdatePackage::version($v)?$v:'未知';
    }
    private static function norm(string $path): string {
        return PHP_OS_FAMILY==='Windows'?strtolower(str_replace('\\','/',$path)):$path;
    }
    private function directory(bool $create=false): bool {
        $p=$this->work;
        $doc=(string)($_SERVER['DOCUMENT_ROOT']??'');
        $paths=[$this->root];
        if ($doc!=='' && ($real=@realpath($doc))!==false) $paths[]=$real;
        $dir=self::norm($p);
        if (!$p || !preg_match('~^(?:/[^\x00/]|[a-z]:/)~D',$dir) || @is_link($p)
            || !preg_match('/^[a-zA-Z0-9_.-]+$/D',basename($p)) || in_array(basename($p),['.','..'],true)) return false;
        foreach ($paths as $root) {
            $base=self::norm($root);
            if (str_starts_with($dir.'/',$base.'/') || str_starts_with($base.'/',$dir.'/')) return false;
        }
        if (!@is_dir($p)) {
            $parent=@realpath(dirname($p));
            if (!$parent || self::norm($parent)!==self::norm(dirname($p)) || !@is_writable($parent)) return false;
            if (!$create) return !@file_exists($p);
            if (!@mkdir($p,0700) && !@is_dir($p)) return false;
        }
        return self::norm((string)@realpath($p))===$dir && @is_writable($p) && !@is_link($p)
            && (PHP_OS_FAMILY==='Windows' || ((int)@fileperms($p)&0077)===0);
    }
    private function load(): void {
        $this->cache=[];
        if (!$this->directory() || !@is_dir($this->work)) return;
        $path=$this->work.'/state.json';
        if (!is_file($path)) return;
        if (is_link($path) || filesize($path)>2097152 || !is_array($state=json_decode((string)@file_get_contents($path),true,16))
            || ($state['site']??null)!==hash('sha256',$this->root)) throw new RuntimeException('更新工作目录不属于本站或状态损坏。');
        $this->cache=$state;
    }
    // Compatibility only: the old promotion policy inherited the original site email.
    public function siteMailbox(): string {
        if(isset($this->cache['settings']['mail_mode']))return (string)($this->cache['legacy_site_email']??'');
        return (string)$this->settings()['email'];
    }
    private function defaultInbox(): string {
        if(!$this->db)return '';
        require_once __DIR__.'/xgp-mail.php';
        return xgpMailAdminInbox($this->db);
    }
    private function notificationAddress(array $s): string {
        return match($s['mail_mode']){
            'default'=>$this->defaultInbox(),
            'custom'=>(string)$s['email'],
            default=>'',
        };
    }
    public function badge(): bool {
        $v=$this->cache['available']??'';
        return XgpUpdatePackage::version($v) && version_compare($v,$this->current,'>')
            && $v!==($this->cache['ignored']??'');
    }
    public function due(): bool {
        return $this->directory() && $this->settings()['auto'] && time()>=($this->cache['next']??0);
    }
    private function write(string $name,string $value): void {
        $path=$this->work.'/'.$name;
        $tmp=$this->work.'/.save-'.bin2hex(random_bytes(10));
        $f=@fopen($tmp,'xb');
        if (!$f) throw new RuntimeException('更新目录写入失败。');
        try {
            try {
                if (fwrite($f,$value)!==strlen($value) || !fflush($f)) throw new RuntimeException('暂存失败，请检查磁盘空间。');
            } finally { fclose($f); }
            if (is_link($path) || !@rename($tmp,$path)) throw new RuntimeException('无法保存更新工作文件。');
        } finally { if (is_file($tmp)) @unlink($tmp); }
    }
    private function save(): void {
        $this->cache['site']=hash('sha256',$this->root);
        $this->write('state.json',json_encode($this->cache,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
    }
    private function settings(): array {
        $s=($this->cache['settings']??[])+self::DEFAULTS;
        return $s+['mail_mode'=>$s['email']===''?'default':'custom'];
    }
    private function package(): XgpUpdatePackage {
        $key=$this->root.'/includes/xgp-update-key.php';
        XgpUpdatePackage::need(is_file($key) && !is_link($key) && is_readable($key),'请核对本站的更新公钥文件。');
        return new XgpUpdatePackage($this->root,require $key);
    }
    private function verify(string $raw,string $sig,string $tag=''): array {
        $pkg=$this->package();
        return $pkg->release($raw,$sig,$tag,$this->current,$pkg->installed($this->current)[XgpUpdatePackage::INVENTORY]);
    }
    private function available(): ?array {
        if (empty($this->cache['release'])) return null;
        $r=$this->verify(...$this->cache['release']);
        return version_compare($r['version'],$this->current,'>')?$r:null;
    }
    private function checks(?array $release): array {
        $rows=[];
        $check=static function(string $name,bool $ok,string $good,string $bad) use (&$rows) {
            $rows[]=['name'=>$name,'ok'=>$ok,'detail'=>$ok?$good:$bad];
        };
        $check('更新组件',PHP_VERSION_ID>=80000 && function_exists('token_get_all') && class_exists('ZipArchive') &&
            function_exists('sodium_crypto_sign_verify_detached') && function_exists('curl_init') && function_exists('gethostbynamel'),
            'PHP '.PHP_VERSION.' · cURL / ZIP / Sodium','需 PHP 8、cURL、ZIP、Sodium、Tokenizer 和 DNS 解析。');
        $reason='';
        try { $this->package()->installed($this->current); }
        catch (Throwable $e) { $reason=self::explain($e); }
        $check('本地签名',$reason==='','当前版本清单已验证',$reason);
        $storage=str_starts_with($this->work,'/tmp/')?'站外临时目录 · 系统清理后可能丢失更新设置及在线回退副本':'独立站外目录';
        $check('备份目录',$this->directory(),$storage,'请在站点外准备可写的私有目录（0700），在 config.php 指定 XGP_UPDATE_DIR，核对 PHP 目录限制。');
        $w=true;
        foreach (['','admin','includes','alt-sync','assets','admin/assets'] as $d) $w=$w && @is_writable($this->root.'/'.$d);
        $check('程序目录',$w,'允许写入','请核对站点程序目录的写入权限。');
        $space=function_exists('disk_free_space')?@disk_free_space($this->root):false;
        $free=$this->directory() && function_exists('disk_free_space')?@disk_free_space(@is_dir($this->work)?$this->work:dirname($this->work)):false;
        $mb=(int)floor(min((float)$space,(float)$free)/1048576);
        $check('可用空间',$mb>=64,$mb>=1024?round($mb/1024,1).' GB':$mb.' MB','请确认网站与备份目录均有至少 64 MB 可用空间。');
        if ($release) $check('版本兼容',$release['eligible'],'支持直接升级','至少需要 v'.$release['minimum'].'，请先完成中间版本升级。');
        return $rows;
    }
    private static function explain(Throwable $e): string {
        if (get_class($e)===RuntimeException::class && preg_match('/^[\p{Han}]/u',$e->getMessage())) return $e->getMessage();
        return '操作未完成，请检查更新环境、文件权限及数据库状态。';
    }
    public function state(): array {
        $inbox=$this->defaultInbox();
        $s=['inbox'=>$inbox===''?'':xgpMailInboxLabel($inbox),'current'=>$this->current,'latest'=>null,'ignored'=>$this->cache['ignored']??'',
            'checked'=>empty($this->cache['checked'])?'':date('Y-m-d H:i',$this->cache['checked']),
            'settings'=>$this->settings(),'plan'=>null,'pending'=>false,'rollback'=>null,
            'history'=>$this->cache['history']??[],'warning'=>$this->cache['warning']??''];
        $r=null;
        try {
            if ($this->directory() && @is_dir($this->work)) $s=array_replace($s,(new XgpUpdateFiles($this->root,$this->work))->status());
            $r=$this->available();
            if ($r) {
                $s['latest']=['version'=>$r['version'],'id'=>$r['id'],'date'=>$r['date'],'note'=>$r['note'],
                    'url'=>XgpUpdateFeed::RELEASE.'tag/v'.$r['version'],'size'=>$r['asset']['size'],
                    'delta'=>isset($r['asset']['from']),
                    'schema'=>array_map(static fn($op)=>$op['table'].'.'.$op['column'].' ('.$op['type'].')',$r['steps'])];
                if ($this->prepared($r)) $s['plan']=$this->cache['prepared']['plan'];
            }
        } catch (Throwable $e) { $s['warning']=self::explain($e); }
        $s['checks']=$this->checks($r);
        return $s;
    }
    private function configure(array $input): string {
        $s=[];
        foreach(['auto','notify'] as $flag) {
            XgpUpdatePackage::need(in_array($input[$flag]??null,['0','1'],true),'开关参数无效。');
            $s[$flag]=$input[$flag]==='1';
        }
        $s['route']=$input['route']??'';
        XgpUpdatePackage::need(in_array($s['route'],['auto','direct','proxy','custom'],true),'请选择有效线路。');
        $s['proxy']=trim($input['proxy']??'');
        if ($s['proxy']!=='' || $s['route']==='custom') $s['proxy']=XgpUpdateFeed::proxyHost($s['proxy']);
        $old=$this->settings();
        $mode=$input['mail_mode']??null;
        if($mode===null) {
            XgpUpdatePackage::need(!isset($this->cache['settings']['mail_mode']),'页面已更新，请刷新后再保存。');
            $mode=empty($input['email'])?'default':'custom';
        }
        XgpUpdatePackage::need(in_array($mode,['default','custom'],true),'请选择有效的收件方式。');
        $s['mail_mode']=$mode;
        $s['email']=$old['email'];
        if($mode==='custom' && ($s['notify'] || !empty($input['email']))) {
            require_once __DIR__.'/xgp-smtp.php';
            try { $s['email']=xgpSmtpNormalizeEmail($input['email']??$old['email']); }
            catch(InvalidArgumentException $e){throw new RuntimeException('请填写有效的专用邮箱。');}
        }
        // Snapshot once, only for installations which actually used the old mailbox.
        if(!isset($this->cache['settings']['mail_mode']) && $old['email']!=='')
            $this->cache['legacy_site_email']=$old['email'];
        $this->cache['settings']=$s;
        unset($this->cache['next'],$this->cache['warning']);
        return '更新设置已保存。';
    }
    private function clearPlan(): void {
        unset($this->cache['prepared']);
        $p=$this->work.'/verified.zip';
        if (is_file($p) && !is_link($p)) @unlink($p);
    }
    private function check(): string {
        $settings=$this->settings();
        $this->cache['next']=time()+self::LIFE;
        $this->save();
        $signed=null;
        $r=$this->feed->check($settings,$this->current,function(string $raw,string $sig,string $tag) use (&$signed) {
            $meta=$this->verify($raw,$sig,$tag);
            $signed=[$raw,$sig];
            return $meta;
        });
        $higher=$r && version_compare($r['version'],$this->current,'>');
        $last=$this->cache['highest']??$this->current;
        if (version_compare($last,$this->current,'>') && (!$higher || version_compare($r['version'],$last,'<')))
            throw new RuntimeException('更新来源的版本低于上次已验证版本，请稍后再试。');
        if (!$higher || ($this->cache['prepared']['id']??null)!==$r['id']) $this->clearPlan();
        $this->cache['available']=$higher?$r['version']:'';
        $this->cache['release']=$higher?$signed:null;
        $this->cache['checked']=time();
        $this->cache['next']=time()+self::LIFE;
        unset($this->cache['warning']);
        if (!$higher) return '当前已是最新正式版。';
        $v=$r['version'];
        $this->cache['highest']=$v;
        if ($settings['notify'] && $this->notify && $this->badge() && ($this->cache['notified']??'')!==$v) {
            $to=$this->notificationAddress($settings);
            if($to===''){
                $this->cache['warning']='已发现更新，未发送邮件。请在邮件中心设置全站默认邮箱或选择专用邮箱。';
                return '发现新版本 v'.$v.'，签名验证通过。';
            }
            $this->cache['notified']=$v;
            $this->save();
            try { ($this->notify)($this->db,$v,$r['note'],$to); }
            catch (Throwable $e) {
                unset($this->cache['notified']);
                $this->cache['warning']='已发现更新，但通知未发出，请检查邮件中心的 SMTP 和收件地址。';
            }
        }
        return '发现新版本 v'.$v.'，签名验证通过。';
    }
    private function prepared(array $r): bool {
        $p=$this->cache['prepared']??[];
        return ($p['id']??'')===$r['id'] && ($p['from']??'')===$this->current && ($p['expires']??0)>time()
            && is_file($this->work.'/verified.zip');
    }
    private function plan(XgpUpdateFiles $engine,array $old,array $new): array {
        $plan=$engine->plan($old,$new);
        $hashes=[];
        foreach($plan['conflict'] as $n) {
            $actual=is_file($this->root.'/'.$n)?hash_file('sha256',$this->root.'/'.$n):null;
            $hashes[$n]=$actual;
            $plan['comparisons'][$n]=['old'=>isset($old[$n])?substr($old[$n],0,12):'原版不存在',
                'current'=>$actual?substr($actual,0,12):'本地不存在','target'=>isset($new[$n])?substr($new[$n],0,12):'移除',
                'keep'=>$actual && isset($new[$n]) && str_ends_with($n,'.css')];
        }
        return [$plan,$hashes];
    }
    private function prepare(XgpUpdateFiles $engine,array $r): string {
        $this->clearPlan();
        $pkg=$this->package();
        $old=$pkg->installed($this->current);
        $this->write('verified.zip',$this->feed->package($this->settings(),$r['version'],$r['asset']));
        $new=$pkg->inspect($this->work.'/verified.zip',$r,$old);
        [$plan,$hashes]=$this->plan($engine,$old,$new);
        $this->cache['prepared']=['id'=>$r['id'],'from'=>$this->current,'plan'=>$plan,'hashes'=>$hashes,'expires'=>time()+1800];
        return $plan['conflict']?'存在本地修改，请逐项处理后再更新。':'文件校验完成，请确认变更清单。';
    }

    private static function discardStage(string $dir): void {
        if (is_link($dir) || !is_dir($dir)) return;
        foreach ((@scandir($dir)?:[]) as $n) {
            if ($n==='.' || $n==='..') continue;
            $p=$dir.'/'.$n;
            if (is_link($p)) continue;
            if (is_dir($p)) self::discardStage($p);
            elseif (is_file($p)) @unlink($p);
        }
        @rmdir($dir);
    }
    private function install(XgpUpdateFiles $engine,array $r,array $in): string {
        XgpUpdatePackage::need($this->prepared($r) && ($in['confirm']??null)==='1','请重新准备更新并确认。');
        $pkg=$this->package();
        $old=$pkg->installed($this->current);
        $dir=$this->work.'/stage-'.bin2hex(random_bytes(16));
        XgpUpdatePackage::need(@mkdir($dir,0700),'无法创建暂存目录。');
        try {
            $new=$pkg->inspect($this->work.'/verified.zip',$r,$old,$dir);
            [$plan,$hashes]=$this->plan($engine,$old,$new);
            $preview=$this->cache['prepared'];
            if ($plan!==$preview['plan'] || $hashes!==$preview['hashes']) {
                $this->clearPlan();
                throw new RuntimeException('准备后本地文件发生变化，请重新核对。');
            }
            $choices=json_decode($in['resolutions']??'{}',true);
            XgpUpdatePackage::need(is_array($choices) && count($choices)===count($hashes),'请明确处理所有冲突文件。');
            foreach($hashes as $n=>$actual) {
                if (($choices[$n]??'')==='keep' && $plan['comparisons'][$n]['keep']) {
                    $old[$n]=$new[$n];
                } else {
                    XgpUpdatePackage::need(($choices[$n]??'')==='replace','请先确认本地文件冲突。');
                    if ($actual) $old[$n]=$actual; else unset($old[$n]);
                }
            }
            $engine->apply($old,$new,$dir,function() use ($pkg,$r) {
                clearstatcache(true);
                XgpUpdatePackage::need($this->version()===$r['version'],'更新后版本不匹配。');
                $pkg->installed($r['version']);
                foreach(['index.php','admin/index.php','admin/updates.php','config.php','install.lock'] as $path)
                    XgpUpdatePackage::need(is_readable($this->root.'/'.$path),'站点必要文件不完整。');
                XgpUpdatePackage::migrate($this->db,$r['steps']);
                if ($this->db && (int)$this->db->getPdo()->query('SELECT 1')->fetchColumn()!==1)
                    throw new RuntimeException('数据库连接检查未通过。');
            });
        } finally { self::discardStage($dir); }
        $this->clearPlan();
        $this->current=$this->version();
        unset($this->cache['available'],$this->cache['release'],$this->cache['ignored'],$this->cache['warning']);
        return '已更新至 v'.$this->current.'，上一版已备份。';
    }
    private function action(string $action,array $in): string {
        $engine=new XgpUpdateFiles($this->root,$this->work);
        $status=$engine->status();
        if ($action==='rollback') {
            XgpUpdatePackage::need(($in['confirm']??'')==='1' && ($in['current']??'')===$this->current,'请重新核对当前版本并确认恢复。');
            $engine->rollback();
            $this->current=$this->version();
            $this->clearPlan();
            unset($this->cache['available'],$this->cache['release'],$this->cache['next'],$this->cache['warning'],$this->cache['checked']);
            return '已恢复到 v'.$this->current.'。';
        }
        XgpUpdatePackage::need(!$status['pending'],'上次更新中断，请先恢复。');
        if ($action==='settings') return $this->configure($in);
        if ($action==='auto' || $action==='check') {
            if ($action==='auto' && !$this->due()) return '';
            return $this->check();
        }
        $r=$this->available();
        XgpUpdatePackage::need($r && hash_equals($r['id'],$in['id']??''),'更新信息已变化，请重新检查版本。');
        if ($action==='ignore') {
            $this->cache['ignored']=($this->cache['ignored']??'')===$r['version']?'':$r['version'];
            return $this->cache['ignored']?'已忽略此版本提醒。':'已恢复版本提醒。';
        }
        XgpUpdatePackage::need(($this->cache['checked']??0)>time()-self::LIFE,'请先重新检查最新版本。');
        foreach($this->checks($r) as $row) XgpUpdatePackage::need($row['ok'],'环境检查未通过：'.$row['detail']);
        return match($action) {
            'prepare'=>$this->prepare($engine,$r),
            'apply'=>$this->install($engine,$r,$in),
            default=>throw new RuntimeException('操作无效。')
        };
    }
    public function run(string $action,array $input): string {
        if ($action==='auto' && !$this->due()) return '';
        XgpUpdatePackage::need($this->directory(true),'站外工作目录不可写，请核对权限和 PHP 目录限制。');
        $path=$this->work.'/update.lock';
        $attrs=@lstat($path);
        XgpUpdatePackage::need(!is_link($path) && (!$attrs || (is_file($path) && $attrs['nlink']===1)),'更新锁不可用。');
        $lock=@fopen($path,'c+b');
        if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) {
            if ($lock) fclose($lock);
            throw new RuntimeException('已有操作正在进行，请稍后再试。');
        }
        try {
            $this->load();
            $this->current=$this->version();
            $from=$this->current;
            $to=$action==='rollback'?'':($this->cache['available']??'');
            $error=null;
            try { $msg=$this->action($action,$input); }
            catch (Throwable $e) {
                $error=$e; $msg=self::explain($e);
                if (in_array($action,['auto','check'],true)) {
                    $this->cache['warning']=$msg;
                    $this->clearPlan();
                    unset($this->cache['available'],$this->cache['release'],$this->cache['checked']);
                }
                if ($action==='prepare' || ($action==='apply' && ($input['confirm']??'')==='1')) $this->clearPlan();
            }
            if (in_array($action,['apply','rollback'],true)) {
                $this->current=$this->version();
                $history=$this->cache['history']??[];
                array_unshift($history,['from'=>$from,'to'=>$error?$to:$this->current,'ok'=>!$error,
                    'time'=>date('Y-m-d H:i:s'),'message'=>$msg]);
                $this->cache['history']=array_slice($history,0,30);
            }
            $this->save();
            if ($error) throw new RuntimeException($msg,0,$error);
            return $msg;
        } finally { flock($lock,LOCK_UN); fclose($lock); }
    }
}

function xgpUpdateBadge(): bool {
    return (new XgpUpdates(dirname(__DIR__)))->badge();
}
