<?php
declare(strict_types=1);

require_once __DIR__.'/xgp-update-feed.php';
require_once __DIR__.'/xgp-update-files.php';

/** Verify the publisher's signed byte strings before interpreting any destination path. */
final class XgpUpdatePackage {
    public const INVENTORY='includes/xgp-update-inventory.json';
    private const KEY='includes/xgp-update-key.php';
    private const REQUIRED=['version.txt','admin/index.php','index.php','admin/updates.php','includes/xgp-updates.php',
        'includes/xgp-update-files.php','includes/xgp-update-package.php','includes/xgp-update-feed.php',
        'alt-sync/recover-update.php','admin/header.php','admin/update-view.php','admin/assets/js/updates.js',
        'admin/assets/css/updates.css'];
    private string $root;
    private string $key;
    public function __construct(string $root,string $publicHex) {
        self::need(function_exists('sodium_crypto_sign_verify_detached'),'请先启用 PHP sodium 扩展。');
        self::need(self::hashText($publicHex),'缺少可信更新公钥。');
        $this->root=$root;
        $this->key=hex2bin($publicHex);
    }
    public static function need(bool $ok, string $message='更新文件格式不符合要求。'): void {
        if (!$ok) throw new RuntimeException($message);
    }
    public static function version($s): bool {
        return is_string($s) && (bool)preg_match('/^(?:0|[1-9]\d{0,4})(?:\.(?:0|[1-9]\d{0,4})){2}$/D',$s);
    }
    private static function hashText($v): bool {
        return is_string($v) && preg_match('/^[a-f0-9]{64}$/D',$v)===1;
    }
    private function verify(string $type,string $data,$sig): void {
        self::need(is_string($sig) && preg_match('/^[a-f0-9]{128}$/D',$sig)
            && sodium_crypto_sign_verify_detached(hex2bin($sig),"xgp-".$type."-v1\n".$data,$this->key),
            '更新签名验证失败，操作已停止。');
    }

    /** Include the signed inventory itself in the file transaction, without a self-hash cycle. */
    public function inventory(string $raw,string $version): array {
        self::need(strlen($raw)<=262144,'程序清单过大。');
        $doc=json_decode($raw,true,8);
        self::need(is_array($doc) && ($doc['schema']??null)===1 && ($doc['version']??null)===$version
            && is_array($doc['files']??null) && count($doc['files'])<=1500,'程序清单缺失或版本不一致。');
        $sig=$doc['sig']??null;
        unset($doc['sig']);
        $files=$doc['files'];
        $this->verify('inventory',json_encode($doc,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),$sig);
        self::need(!isset($files[self::INVENTORY]) && !array_diff(self::REQUIRED,array_keys($files))
            && $files['version.txt']===hash('sha256',$version."\n")
            && !isset($files[self::KEY]),'版本、可信公钥或必要的系统文件不匹配。');
        $seen=[];
        foreach($files as $n=>$h) {
            self::need(is_string($n) && XgpUpdateFiles::allowed($n) && self::hashText($h)
                && !isset($seen[strtolower($n)]),'清单包含不允许更新或重复的路径：'.$n);
            $seen[strtolower($n)]=true;
        }
        $files[self::INVENTORY]=hash('sha256',$raw);
        return $files;
    }

    public function installed(string $current): array {
        $file=$this->root.'/'.self::INVENTORY;
        self::need(!is_link($file) && is_file($file) && filesize($file)<=262144,'未找到已签名的本地程序清单。');
        return $this->inventory((string)file_get_contents($file),$current);
    }

    public function release(string $raw,string $signature,string $tag,string $current,string $base): array {
        self::need(strlen($raw)<=65536);
        $this->verify('release',$raw,$signature);
        $m=json_decode($raw,true,12);
        $v=$m['version']??null;
        self::need(($m['schema']??null)===1 && ($m['repository']??'')===XgpUpdateFeed::REPO
            && self::version($v) && (!$tag || $tag===$v) && self::version($m['minimum']??null)
            && self::hashText($m['inventory']??null) && is_string($m['note']??null) && strlen($m['note'])<=4096
            && is_string($m['date']??null) && preg_match('/^\d{4}-\d{2}-\d{2}$/D',$m['date']),
            '更新来源、签名版本或项目不一致。');
        $m['eligible']=version_compare($current,$m['minimum'],'>=');
        $a=$m['full']??[];
        $name='ios-source-manager-update.zip';
        if (($m['delta']['base']??null)===$base && ($m['delta']['from']??null)===$current) {
            $a=$m['delta'];
            $name='ios-source-manager-update-from-'.$current.'.zip';
        }
        self::need(is_array($a) && ($a['name']??null)===$name && self::hashText($a['sha256']??null)
            && is_int($a['size']??null) && $a['size']>0 && $a['size']<=XgpUpdateFeed::MAX_PACKAGE);
        $m['asset']=$a;
        $m['id']=hash('sha256',$raw);
        $m['steps']=self::steps($m['migrations']??[],$current,$v);
        return $m;
    }

    /** Only monotone, backwards compatible additions are supported. Never execute SQL from an archive. */
    private static function steps($list,string $current,string $target): array {
        self::need(is_array($list) && count($list)<=100);
        $steps=[]; $last='0.0.0';
        foreach($list as $op) {
            self::need(is_array($op) && count($op)===5 && ($op['action']??null)==='add_nullable'
                && self::version($op['version']??null) && version_compare($op['version'],$last,'>=')
                && version_compare($op['version'],$target,'<=') && in_array($op['type']??'', ['int','text','datetime'],true),
                '此版本需要其他数据库升级步骤，请手动升级。');
            foreach(['table','column'] as $name) self::need(is_string($op[$name]??null)
                && preg_match('/^[a-z][a-z0-9_]{0,47}$/D',$op[$name]));
            $last=$op['version'];
            if (version_compare($last,$current,'>')) $steps[]=$op;
        }
        return $steps;
    }

    public static function migrate($db,array $steps): void {
        if (!$steps) return;
        $pdo=$db->getPdo();
        $driver=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        self::need(in_array($driver,['mysql','sqlite'],true) && !$pdo->inTransaction(),'请先结束数据库事务。');
        foreach ($steps as $op) {
            $table=$db->getTable($op['table']);
            $column=$op['column'];
            self::need(preg_match('/^[a-zA-Z0-9_]{1,64}$/D',$table)===1 && preg_match('/^[a-z][a-z0-9_]{0,47}$/D',$column)===1);
            $type=match ($op['type']) {'int'=>'INT','text'=>'TEXT','datetime'=>'DATETIME'};
            if ($driver==='mysql') {
                $q=$pdo->prepare('SELECT DATA_TYPE AS t, IS_NULLABLE AS n FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=?');
                $q->execute([$table,$column]);
            } else {
                $q=$pdo->prepare('SELECT type AS t, CASE WHEN "notnull"=0 THEN \'YES\' ELSE \'NO\' END AS n FROM pragma_table_info(?) WHERE name=?');
                $q->execute([$table,$column]);
            }
            $row=$q->fetch(PDO::FETCH_ASSOC);
            $q->closeCursor();
            if ($row) {
                self::need(strtoupper($row['t'])===$type && $row['n']==='YES','数据库字段与预期不一致，已暂停。');
                continue;
            }
            $sql='ALTER TABLE @'.$table.'@ ADD COLUMN @'.$column.'@ '.$type.' NULL';
            self::need($pdo->exec(str_replace('@',chr(96),$sql))!==false,'新增数据库字段失败。');
        }
    }

    /** Inspect every member under fixed budgets; write bytes into a fresh private directory, never extractTo(). */
    public function inspect(string $file,array $release,array $old,?string $stage=null): array {
        self::need(class_exists('ZipArchive'),'请先启用 PHP zip 扩展。');
        $asset=$release['asset'];
        clearstatcache(true,$file);
        self::need(is_file($file) && !is_link($file) && filesize($file)===$asset['size']
            && hash_file('sha256',$file)===$asset['sha256'],'暂存包缺失或已变化，请重新准备更新。');
        $z=new ZipArchive();
        self::need($z->open($file,ZipArchive::RDONLY)===true,'无法打开更新包。');
        try {
            self::need($z->numFiles>0 && $z->numFiles<=1501);
            $entries=[]; $sum=0;
            for($i=0;$i<$z->numFiles;$i++) {
                $s=$z->statIndex($i);
                $n=$s['name']??'';
                self::need(!isset($entries[$n]) && XgpUpdateFiles::allowed($n) && $s['size']>=0
                    && $s['size']<=8388608 && ($sum+=$s['size'])<=67108864 && ($s['encryption_method']??0)===0,
                    '压缩包含受保护路径、重复文件或体积异常。');
                self::need($z->getExternalAttributesIndex($i,$os,$attrs) &&
                    ($os!==3 || in_array(($attrs>>16)&0170000,[0,0100000],true)),'更新包禁止链接与特殊文件。');
                $entries[$n]=$i;
            }
            self::need(isset($entries[self::INVENTORY]));
            $inv=$z->getFromIndex($entries[self::INVENTORY],262145);
            self::need(is_string($inv) && hash('sha256',$inv)===$release['inventory'],'更新包与签名清单不匹配。');
            $new=$this->inventory($inv,$release['version']);
            $expected=$asset['name']==='ios-source-manager-update.zip'?$new:array_diff_assoc($new,$old);
            self::need(!array_diff_key($expected,$entries) && !array_diff_key($entries,$expected),'更新包内容与文件清单不一致。');
            foreach($entries as $n=>$i) {
                $raw=$z->getFromIndex($i);
                self::need(is_string($raw) && hash('sha256',$raw)===$new[$n],'文件校验失败：'.$n);
                if (str_ends_with($n,'.php')) {
                    try { token_get_all($raw,TOKEN_PARSE); }
                    catch (Throwable $e) { throw new RuntimeException('PHP 语法不兼容：'.$n); }
                }
                if ($stage!==null) {
                    $dest=$stage.'/'.$n;
                    self::need((is_dir(dirname($dest)) || @mkdir(dirname($dest),0700,true))
                        && !is_link($dest) && !file_exists($dest) && file_put_contents($dest,$raw)===strlen($raw),
                        '无法写入临时目录，请核对磁盘空间和权限。');
                }
            }
            return $new;
        } finally { $z->close(); }
    }
}
