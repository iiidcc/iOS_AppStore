<?php
declare(strict_types=1);

// Both interfaces use PDO directly. The web wizard can connect only to a loopback database.
ini_set('display_errors','0');
class InstallProblem extends RuntimeException {}
function pathTaken(string $p): bool { return file_exists($p) || is_link($p); }
function closedSite(): bool { return pathTaken(__DIR__.'/config.php') || pathTaken(__DIR__.'/install.lock'); }
function createFile(string $path,string $body): void {
    $f=@fopen($path,'xb');
    if (!$f) throw new InstallProblem('无法独占创建安装文件，请检查目录权限和是否已安装。',409);
    try {
        if (fwrite($f,$body)!==strlen($body) || !fflush($f)) throw new InstallProblem('安装文件未能完整写入。',500);
    } finally { fclose($f); }
}
function publishPrivateConfig(string $staged,string $dest): void {
    if (pathTaken($dest)) throw new InstallProblem('已有配置文件，已停止安装。',409);
    // A hard link publishes the complete staged file atomically without replacement.
    if (function_exists('link') && @link($staged,$dest)) return;
    // Some panels disable link(). Exclusively reserve our own empty destination;
    // rename only over this reservation, under the same installer directory guard.
    $r=@fopen($dest,'xb');
    if (!$r) throw new InstallProblem('已有配置文件，或目录不可写。',409);
    $ours=fstat($r); fclose($r); clearstatcache(true,$dest); $now=@lstat($dest);
    if (!$ours || !$now || $now['dev']!==$ours['dev'] || $now['ino']!==$ours['ino'] || $now['size']!==0 ||
        !@rename($staged,$dest)) throw new InstallProblem('配置发布失败；请保留文件并离线检查。',500);
}
function configRows(string $title, string $base, string $key): array {
    // Administrative settings only; never seed apps, subscriptions, logs, downloads or card keys.
    return [
        'basic' => [
            'name' => ['站点名称','string',$title], 'version' => ['版本号','string','1'],
            'timezone' => ['时区','string','Asia/Shanghai'], 'forbiddenip' => ['禁止 IP','text',''],
            // Empty means this site's /appstore/; no protocol is frozen into the database.
            'sourceURL' => ['软件源地址','string',''],
            'sourceicon' => ['源图标','string',''], 'payURL' => ['购买地址','string',''],
            'unlockURL' => ['解锁接口地址','string',''],
            'identifier' => ['软件源标识','string','source.' . bin2hex(random_bytes(10))],
            'message' => ['软件源公告','text',''], 'opencry' => ['软件源加密','switch','0'],
            'download_stats_enabled' => ['下载统计','switch','1'],
            'card_claim_enabled' => ['启用卡密领取','switch','0'],
            'card_claim_password_enabled' => ['启用领取口令','switch','0'],
            'card_claim_password' => ['领取口令','string',''],
            'show_shortcut_after_activate' => ['激活后显示快捷入口','switch','0'],
            'api_key' => ['API 密钥','string',$key],
        ],
        'system' => [
            'site_title' => ['网站标题','string',$title], 'frontend_title' => ['前台标题','string',$title],
            'site_keywords' => ['网站关键词','string',''], 'site_description' => ['网站描述','text',''],
            'icp_number' => ['备案号','string',''], 'copyright' => ['版权信息','string',''],
            'udid_enabled' => ['在线获取 UDID','switch',str_starts_with($base,'https://') ? '1' : '0'],
        ],
    ];
}

/** The read-only web check and actual installation must agree on the required tables. */
function installationOriginDefinition(string $base): string {
    return "require_once __DIR__ . '/includes/xgp-origin.php';\n"
        . "define('SYSTEM_URL', xgpSiteUrl(" . var_export($base,true) . "));\n";
}

function installationSchema(): array {
    $schema = @file_get_contents(__DIR__ . '/install.sql');
    if (!is_string($schema)) throw new InstallProblem('install.sql is missing.');
    $schema = preg_replace('/^--[^\r\n]*$/m','',str_replace("\r\n","\n",$schema));
    $statements = array_values(array_filter(array_map('trim',explode(';',$schema)),'strlen'));
    $names = ['card_keys','devices','config','admins','operation_logs','api_logs','category','monitor','monitor_windows','xgp_download_events',
        'card_key_batches','card_key_batch_items','blacklist','docs','admin_settings'];
    if (count($statements) !== count($names)) throw new InstallProblem('Unexpected install.sql layout.');
    foreach ($names as $n => $name) if (strpos($statements[$n],'CREATE TABLE ios_' . $name . ' (') !== 0)
        throw new InstallProblem('Unexpected base table in install.sql.');
    return $statements;
}

function installSite(callable $get,bool $web): void {
$marker = __DIR__ . '/.installing';
$config = __DIR__ . '/config.php';
$lock = __DIR__ . '/install.lock';
$ownsMarker = false; $dbLocked = false; $ddlStarted = false;
$phase = 'environment'; $db = null; $dbLock = '';
$oldMask = umask(0077);
try {
    if (pathTaken($config) || pathTaken($lock)) throw new InstallProblem('Existing config.php or install.lock: refusing to install.');
    if (pathTaken($marker)) throw new InstallProblem('已有安装进行中，请稍后再试。',409);
    if (!is_readable(__DIR__.'/includes/xgp-origin.php')) throw new InstallProblem('请从完整安装包恢复 includes/xgp-origin.php。',503);
    if (!extension_loaded('pdo_mysql')) throw new InstallProblem('请为当前 PHP 启用 PDO MySQL 扩展。');
    $host = $get('IOS_DB_HOST','127.0.0.1');
    if (!preg_match('~\A[a-zA-Z0-9][a-zA-Z0-9.\-]{0,252}\z~D',$host)
        && !filter_var($host,FILTER_VALIDATE_IP,FILTER_FLAG_IPV6)) throw new InstallProblem('Invalid IOS_DB_HOST.');
    if ($web && !in_array($host,['127.0.0.1','::1'],true)) throw new InstallProblem('网页安装仅允许本机数字回环地址。');
    if (strcasecmp($host,'localhost') === 0) $host = '127.0.0.1'; // Use the configured TCP port.
    $port = $get('IOS_DB_PORT','3306');
    if (!ctype_digit($port) || (int)$port < 1 || (int)$port > 65535) throw new InstallProblem('Invalid IOS_DB_PORT.');
    $database = $get('IOS_DB_NAME'); $user = $get('IOS_DB_USER'); $password = $get('IOS_DB_PASSWORD');
    if (!preg_match('~\A[A-Za-z0-9_]{1,64}\z~D',$database)
        || in_array(strtolower($database),['information_schema','performance_schema','mysql','sys','test'],true)
        || ($web && strncmp(strtolower($database),'test_',5)===0))
        throw new InstallProblem('Use a dedicated database name containing only letters, digits and underscores.');
    $admin = $get('IOS_ADMIN_USER'); $adminPass = $get('IOS_ADMIN_PASSWORD');
    if (!preg_match('~\A[A-Za-z0-9_.@-]{1,50}\z~D',$admin)) throw new InstallProblem('Invalid IOS_ADMIN_USER (1–50 letters, digits, _, ., @, -).');
    if (strpos($adminPass,chr(0)) !== false || strlen($adminPass) < 12 || strlen($adminPass) > 72) throw new InstallProblem('IOS_ADMIN_PASSWORD must be 12–72 bytes.');
    $title = trim($get('IOS_SITE_TITLE','iOS 软件源'));
    if (!preg_match('/\A[^\p{C}<>]{1,80}\z/u',$title)) throw new InstallProblem('Invalid IOS_SITE_TITLE.');
    $siteUrl = $get('IOS_SITE_URL');
    if ($web && !in_array(parse_url($siteUrl,PHP_URL_PATH),[null,'','/'],true))
        throw new InstallProblem('请填写站点根地址，例如 https://source.example.org；不支持部署到子目录。',422);
    $base = rtrim($siteUrl,'/');
    $u = parse_url($base);
    if (!is_array($u) || !isset($u['scheme'],$u['host']) || !filter_var($base,FILTER_VALIDATE_URL)
        || isset($u['user']) || isset($u['pass']) || isset($u['query']) || isset($u['fragment'])
        || preg_match('~[\x00-\x20\x7F\\\\<>"\']~',$base)
        || ($u['scheme'] !== 'https' && !($u['scheme'] === 'http' && in_array(strtolower($u['host']),['localhost','127.0.0.1','[::1]'],true))))
        throw new InstallProblem('Invalid IOS_SITE_URL. Use a canonical HTTPS base URL (loopback HTTP allowed).');
    $phase = 'schema file';
    $statements = installationSchema();
    $phase = 'connection'; $hostPort = $host . ';port=' . (int)$port;
    if ($web && (!preg_match('/\A[A-Za-z0-9_.@-]{1,128}\z/D',$user) || trim($password)==='' ||
            in_array(strtolower($user),['root','mysql.sys','mysql.session','mysql.infoschema','mariadb.sys','anonymous'],true)))
        throw new InstallProblem('请输入数据库面板为这个空库创建的专用账号和非空密码，不能使用 root 或系统账号。',422);
    $attempt=$web ? beginDbAttempt() : null;
    $db = new PDO("mysql:host={$hostPort};dbname={$database};charset=utf8mb4",$user,$password,
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_TIMEOUT=>5,
         PDO::MYSQL_ATTR_LOCAL_INFILE=>false,PDO::MYSQL_ATTR_MULTI_STATEMENTS=>false]);
    if ($web) { verifyDbAccount($db,$user,$database); clearDbAttempt($attempt); }
    // Do not reserve this directory while an unauthenticated DB connection is attempted.
    clearstatcache();
    if (closedSite()) throw new InstallProblem('Existing config.php or install.lock: refusing to install.');
    if (!@mkdir($marker,0700)) throw new InstallProblem('另一个安装正在进行，或目录无法写入。',409);
    $ownsMarker=true; clearstatcache();
    if (closedSite()) throw new InstallProblem('Existing configuration: refusing to install.');
    // A server-scoped lock also serializes installs from different directories into the same database.
    $dbLock = 'ios-setup:' . substr(hash('sha256',strtolower((string)$db->query('SELECT DATABASE()')->fetchColumn())),0,52);
    $q = $db->prepare('SELECT GET_LOCK(?,0)'); $q->execute([$dbLock]); $dbLocked = (int)$q->fetchColumn() === 1;
    if (!$dbLocked) throw new InstallProblem('另一个安装正在使用此数据库。',409);
    $phase = 'empty database check';
    foreach (['TABLES'=>'TABLE_SCHEMA','ROUTINES'=>'ROUTINE_SCHEMA','TRIGGERS'=>'TRIGGER_SCHEMA','EVENTS'=>'EVENT_SCHEMA'] as $table=>$column) {
        if ((int)$db->query("SELECT COUNT(*) FROM information_schema.$table WHERE $column=DATABASE()")->fetchColumn() !== 0)
            throw new InstallProblem('Target database is not empty. Nothing was installed.');
    }
    // Prepare random secrets and config before the first implicitly committing DDL.
    $hash = password_hash($adminPass,PASSWORD_DEFAULT);
    if (!is_string($hash)) throw new InstallProblem('Could not hash administrator password.');
    $rows = configRows($title,$base,bin2hex(random_bytes(32)));
    $defs = ['DB_HOST'=>$hostPort,'DB_PORT'=>(int)$port,'DB_USER'=>$user,'DB_PASS'=>$password,
        'DB_NAME'=>$database,
        'DB_CHARSET'=>'utf8mb4','DB_PREFIX'=>'ios_','CARD_KEY_LENGTH'=>16,'DEFAULT_EXPIRE_DAYS'=>30,
        'API_SECRET'=>bin2hex(random_bytes(32)),'API_RATE_LIMIT'=>100];
    $php = "<?php\n// Private installation configuration. Do not distribute or commit.\nif (!defined('IN_SYSTEM')) define('IN_SYSTEM', true);\n";
    foreach ($defs as $k=>$v) $php .= 'define(' . var_export($k,true) . ', ' . var_export($v,true) . ");\n";
    $php .= installationOriginDefinition($base);
    // Upstream login/logout start their own sessions; other admin entrypoints rely on config.php.
    $php .= <<<'CONFIG'
date_default_timezone_set('Asia/Shanghai');
$sessionEntry = realpath($_SERVER['SCRIPT_FILENAME'] ?? '');
if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_NONE &&
    $sessionEntry !== realpath(__DIR__ . '/admin/login.php') &&
    $sessionEntry !== realpath(__DIR__ . '/admin/logout.php')) session_start();
unset($sessionEntry);
CONFIG;
    $php .= "\n";
    $phase = 'preparing configuration'; createFile($marker.'/config.php',$php);
    $phase = 'base tables'; $ddlStarted = true;
    foreach ($statements as $sql) $db->exec($sql);
    $phase = 'initial settings'; $db->beginTransaction();
    $q = $db->prepare('INSERT INTO ios_admins (username,password,nickname,status) VALUES (?,?,?,1)');
    $q->execute([$admin,$hash,$admin]);
    $q = $db->prepare("INSERT INTO ios_config (name,`group`,title,tip,type,value,content,rule,extend,createtime,updatetime) VALUES (?,?,?,'',?,?,'','','',UNIX_TIMESTAMP(),UNIX_TIMESTAMP())");
    foreach ($rows as $group=>$list) foreach ($list as $name=>$r) $q->execute([$name,$group,$r[0],$r[1],$r[2]]);
    $db->commit();
    $phase = 'publishing installation files';
    publishPrivateConfig($marker.'/config.php',$config);
    createFile($lock,"installed\n");
} catch (Throwable $e) {
    if ($db instanceof PDO && $db->inTransaction()) $db->rollBack();
    if ($ddlStarted) throw new InstallProblem('建表或配置发布中断；请保持站点离线，保留现场核对，使用新的空数据库和干净目录重试。不要删除原站配置或安装锁。',500);
    if ($e instanceof InstallProblem) throw $e;
    if ($phase === 'connection') throw new InstallProblem('无法连接数据库。请核对主机、端口、库名、账号和权限。',422);
    throw new InstallProblem('安装检查未完成。请核对站点文件、数据库权限与 PHP 扩展。',422);
} finally {
    if ($dbLocked && $db instanceof PDO) {
        try { $q=$db->prepare('SELECT RELEASE_LOCK(?)'); $q->execute([$dbLock]); }
        catch (Throwable $ignored) { /* Closing the connection releases the lock. */ }
    }
    $q = null; $db = null;
    if ($ownsMarker) { if (is_file($marker.'/config.php')) @unlink($marker.'/config.php'); @rmdir($marker); }
    umask($oldMask);
}
}

if (PHP_SAPI==='cli') {
$help = <<<'HELP'
Fresh installation into a dedicated, previously created empty MySQL/MariaDB database:
  php install.php
  php install.php --help
Required environment: IOS_DB_NAME, IOS_DB_USER, IOS_DB_PASSWORD,
  IOS_ADMIN_USER, IOS_ADMIN_PASSWORD (12–72 bytes), IOS_SITE_URL (canonical HTTPS URL).
Optional: IOS_DB_HOST (default 127.0.0.1), IOS_DB_PORT (3306),
  IOS_SITE_TITLE (default iOS 软件源). HTTP is accepted only on a loopback address.
The browser wizard is also available before installation. Passwords are not command-line arguments. Use a secret store or read -rs in Bash.
The installer creates the base tables, one administrator, configuration, config.php
and install.lock. The database user must see all objects in this dedicated database.
There is no overwrite/resume/upgrade mode. For a partial run use a NEW empty database.
HELP;
if ($argc === 2 && $argv[1] === '--help') { echo $help, "\n"; exit(0); }
if ($argc !== 1) { fwrite(STDERR, "Unexpected arguments. Run php install.php --help.\n"); exit(2); }

try {
    $get=static function(string $key,?string $fallback=null): string {
        $val=getenv($key); if($val===false && $fallback!==null) return $fallback;
        if($val===false || $val==='') throw new InstallProblem("Missing environment variable: ".$key);
        return $val;
    };
    installSite($get,false);
    echo "Installation complete. Base tables ready, 1 administrator, 0 applications. API key is available in authenticated settings.\n";
    exit(0);
} catch(Throwable $e) {
    fwrite(STDERR,($e instanceof InstallProblem ? $e->getMessage() : 'Installation failed; check PHP and database settings.')."\n"); exit(1);
}
}

// Web-only entry. Missing either private installation file is not an invitation to repair a live site.
function webStop(int $status): void { http_response_code($status); exit; }
function requestOrigin(): array {
    if (!is_readable(__DIR__.'/includes/xgp-origin.php')) throw new InstallProblem('请从完整安装包恢复 includes/xgp-origin.php。',503);
    require_once __DIR__.'/includes/xgp-origin.php';
    $tls=xgpRequestIsHttps();
    $authority=strtolower((string)($_SERVER['HTTP_HOST']??''));
    if ($authority==='' || strlen($authority)>260 || !preg_match('~\A(?:[a-z0-9][a-z0-9.\-]*|\[[a-f0-9:]+\])(?::[0-9]{1,5})?\z~D',$authority))
        throw new InstallProblem('请求主机名无效。',400);
    $p=parse_url(($tls?'https://':'http://').$authority);
    if (!$p || !isset($p['host']) || (isset($p['port']) && $p['port']<1)) throw new InstallProblem('请求主机名无效。',400);
    $addr=$_SERVER['REMOTE_ADDR']??'';
    if (!$tls && !(in_array($addr,['127.0.0.1','::1'],true) && in_array($p['host'],['127.0.0.1','localhost','[::1]'],true)))
        throw new InstallProblem('请在宝塔「网站 → 本站 → SSL」启用 HTTPS，再用 HTTPS 地址打开安装页。如已启用，请确认反向代理和 PHP 正确识别 HTTPS。',403);
    $port=(int)($p['port']??($tls?443:80));
    return [($tls?'https://':'http://').$p['host'].(($tls&&$port===443)||(!$tls&&$port===80)?'':':'.$port),$tls];
}
function senderMatches(string $origin): bool {
    $originHeader=$_SERVER['HTTP_ORIGIN']??null;
    $raw=$originHeader??($_SERVER['HTTP_REFERER']??'');
    if (!is_string($raw) || strlen($raw)>4096 || preg_match('~[\x00-\x20\x7f\\\\]~',$raw)) return false;
    $p=parse_url($raw);
    if (!$p || !isset($p['scheme'],$p['host']) || !in_array(strtolower($p['scheme']),['http','https'],true)
        || isset($p['user']) || isset($p['pass']) || ($originHeader!==null && (isset($p['query']) || isset($p['fragment']) || isset($p['path'])))) return false;
    $scheme=strtolower($p['scheme']); $port=(int)($p['port']??($scheme==='https'?443:80));
    $from=$scheme.'://'.strtolower($p['host']).(($scheme==='https'&&$port===443)||($scheme==='http'&&$port===80)?'':':'.$port);
    return hash_equals($origin,$from) && strtolower($_SERVER['HTTP_SEC_FETCH_SITE']??'')!=='cross-site';
}
function htmlVal(string $v): string { return htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }

// An empty message means the check passed. Never expose ini paths, exceptions or secrets.
function installerExtension(string $extension,array $functions): string {
    if (!extension_loaded($extension)) return '请安装或启用 PHP 扩展 '.$extension.'。';
    $missing=array_filter($functions,static function($f) { return !function_exists($f); });
    return !$missing ? '' : '请检查 '.$extension.' 版本及禁用函数，当前不可用：'.implode('、',$missing).'。';
}

/** Called after requestOrigin and installerCsrf validated the connection and session. */
function installRequirements(string $origin): array {
    $tls=strpos($origin,'https://')===0;
    $port=parse_url($origin,PHP_URL_PORT)??($tls?443:80);
    $pdo=extension_loaded('pdo') && class_exists('PDO',false);
    $mysql=$pdo && extension_loaded('pdo_mysql') && in_array('mysql',PDO::getAvailableDrivers(),true);
    $tmp=function_exists('sys_get_temp_dir') ? sys_get_temp_dir() : '';
    $schemaError='';
    try { installationSchema(); } catch (Throwable $e) {
        $schemaError='请从完整包恢复 install.sql，确保该文件与 install.php 同目录且 PHP 可读取。';
    }
    return [
        'PHP '.PHP_VERSION => PHP_VERSION_ID>=80000 ? '' : '请在宝塔「网站 → 本站 → PHP 版本」选择 PHP 8.x。',
        ($tls?'HTTPS':'本机 HTTP（仅回环测试）').' · 端口 '.$port => '',
        '安装会话（session）' => '',
        'PDO MySQL' => $mysql ? '' : ($pdo?'请安装或启用 pdo_mysql 扩展。':'请安装或启用 PDO 和 pdo_mysql 扩展。'),
        '端口检查（ctype）' => installerExtension('ctype',['ctype_digit']),
        '地址检查（filter）' => installerExtension('filter',['filter_var']),
        '站点目录' => is_writable(__DIR__) ? '' : '请给本站 PHP 运行用户授予站点目录写入权限，用于生成配置和安装锁。',
        '数据库结构（install.sql）' => $schemaError,
        'PHP 临时目录' => @is_dir($tmp) && @is_writable($tmp) ? '' :
            '请为本站 PHP 设置可写的 sys_temp_dir，并确认 open_basedir 允许访问。安装连接计数需要此目录。',
    ];
}

/** Exercise only local, auto-removed temp files; no connection to a site or database. */
function udidTempCheck(): string {
    $hint='请检查 tmpfile 是否可用、sys_temp_dir 读写权限及 open_basedir 允许的目录。';
    $f=null;
    try {
        $f=@tmpfile();
        if (!$f || @fwrite($f,'check')!==5 || !@rewind($f) || @fread($f,5)!=='check') return $hint;
        $path=stream_get_meta_data($f)['uri']??'';
        return @is_readable($path) && @is_writable($path) ? '' : $hint;
    } catch (Throwable $e) { return $hint; }
    finally { if (is_resource($f)) fclose($f); }
}

function udidCryptoCheck(): string {
    $error=installerExtension('openssl',['openssl_cms_verify','openssl_encrypt','openssl_decrypt']);
    if ($error!=='') return $error;
    if (!defined('OPENSSL_CMS_BINARY') || !defined('OPENSSL_CMS_NOVERIFY') || !defined('OPENSSL_ENCODING_DER'))
        return '请使用支持 OpenSSL CMS 验签的 PHP 8.x 版本。';
    try {
        $key=random_bytes(32); $iv=random_bytes(12);
        $data=@openssl_encrypt('test','aes-256-gcm',$key,OPENSSL_RAW_DATA,$iv,$tag);
        if (is_string($data) && @openssl_decrypt($data,'aes-256-gcm',$key,OPENSSL_RAW_DATA,$iv,$tag)==='test') return '';
    } catch (Throwable $e) { /* Unsupported cipher or restricted crypto provider. */ }
    return '请使用支持 AES-256-GCM 的 OpenSSL 和 PHP openssl 扩展。';
}

function renderCheckList(array $checks): void {
    echo '<ul>';
    foreach ($checks as $name=>$hint) {
        echo '<li><span>',htmlVal($name),'</span>',
            $hint==='' ? '<strong>正常</strong>' : '<strong class="issue">待处理</strong><span class="fix">'.htmlVal($hint).'</span>',
            '</li>';
    }
    echo '</ul>';
}

function renderEnvironment(string $origin): bool {
    $required=installRequirements($origin);
    $json=installerExtension('json',['json_encode','json_decode']);
    $sync=[
        '订阅同步 · cURL' => installerExtension('curl',['curl_init','curl_setopt_array','curl_exec','curl_getinfo']),
        '订阅和回填 · JSON' => $json,
    ];
    $udid=[
        '回传地址' => preg_match('~\Ahttps://[a-z0-9.-]+(?::[0-9]{1,5})?\z~',$origin) ? '' :
            '在线获取 UDID 需要 HTTPS。请用正式域名的 HTTPS 根地址安装。',
        '独立会话' => function_exists('ini_get') && ini_get('session.auto_start') ? '请将本站 PHP 的 session.auto_start 设为 0。' :
            installerExtension('session',['session_abort','session_regenerate_id']),
        'DOM' => class_exists('DOMDocument',false) && extension_loaded('libxml') ? '' :
            '请安装或启用 dom（常包含在 php-xml 中）及 libxml 扩展。',
        'OpenSSL CMS 验签 / AES-256-GCM' => udidCryptoCheck(),
        '临时文件（tmpfile）' => udidTempCheck(),
    ];
    $ready=!array_filter($required);
    $syncOK=!array_filter($sync);
    $udidOK=$json==='' && !array_filter($udid);
    $needsHelp=!$ready || !$syncOK || !$udidOK;
    ?>
<details class="checks" data-install="<?= $ready?'ready':'blocked' ?>" data-udid="<?= $udidOK?'ready':'unavailable' ?>" data-sync="<?= $syncOK?'ready':'unavailable' ?>"<?= $needsHelp?' open':'' ?>>
    <summary>环境检查 · <?= !$ready?'安装必需项待处理':($needsHelp?'可安装，部分可选功能不可用':'已就绪') ?></summary>
    <?php if ($needsHelp): ?><p class="guide">缺少扩展时，请在宝塔「软件商店 → 已安装 → 本站使用的 PHP <?=PHP_MAJOR_VERSION?>.<?=PHP_MINOR_VERSION?> → 设置 → 安装扩展」中安装。内置扩展请在对应 PHP 版本启用。修复后刷新本页。</p><?php endif; ?>
    <h3>安装必需</h3>
    <?php renderCheckList($required); ?>
    <h3>可选功能</h3>
    <p>以下项目不影响安装。订阅同步不可用时仍可手动管理应用，在线获取不可用时仍可手填 UDID。</p>
    <?php renderCheckList($sync); ?>
    <h4>在线获取 UDID · <?= $udidOK?'环境支持':'暂不可用' ?></h4>
    <?php renderCheckList($udid); ?>
</details>
<?php
    return $ready;
}

function webLabel(string $key,string $label,string $type,string $value='',string $attrs=''): void {
    echo '<label>',htmlVal($label),'<input type="',htmlVal($type),'" name="',htmlVal($key),'" required';
    if ($type!=='password') echo ' value="',htmlVal($value),'"';
    echo ' ',$attrs,'></label>';
}
function wizard(int $status,string $msg,string $csrf='',array $values=[],bool $done=false): void {
    http_response_code($status); header('Content-Type: text/html; charset=UTF-8');
    ?>
<!doctype html>
<html lang="zh-CN"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= $done?'安装完成':'站点安装' ?> · 软件源管理</title>
<style>
*{box-sizing:border-box}html{color-scheme:light}body{margin:0;font:16px/1.6 system-ui,"PingFang SC","Microsoft YaHei",sans-serif;background:#eff4f4;color:#172e32}main{max-width:820px;margin:5vh auto;padding:0 20px 46px}.mast{display:flex;align-items:center;gap:12px;font-size:14px;font-weight:700;letter-spacing:.06em;color:#295a5d}.mark{background:#0a5453;color:white;font:700 18px/36px monospace;width:36px;text-align:center;border-radius:10px}.hero{padding:24px 0 14px}.hero h1{font-size:clamp(27px,5vw,40px);line-height:1.18;letter-spacing:-.05em;margin:0 0 10px}.hero p,p{margin:0 0 12px}.muted,.hint{color:#496264}.hint{font-size:14px;margin:0 0 16px}section,.alert{background:#fff;border:1px solid #cddcdc;border-radius:15px;padding:22px 24px;margin:0 0 14px}h2{display:flex;align-items:center;gap:10px;font-size:18px;margin:0 0 14px}.step{color:#06605b;background:#e1f2ec;border-radius:7px;padding:1px 8px;font:600 13px/25px monospace}.grid{display:grid;grid-template-columns:1fr 1fr;gap:14px 18px}.wide{grid-column:1/-1}label{display:block;font-weight:650;font-size:14px}input,select{width:100%;margin-top:5px;min-height:43px;border:1px solid #9faeae;border-radius:8px;padding:7px 10px;background:#fff;color:#122e32;font:inherit;font-weight:400}input:focus,select:focus,a:focus-visible,button:focus-visible{outline:3px solid #76b6ad;outline-offset:2px}.alert{border-color:#e3b8a7;background:#fff6ef;color:#753314}code{font:500 .92em/1.4 ui-monospace,monospace;background:#e6eded;border-radius:4px;padding:2px 4px;overflow-wrap:anywhere}.button,button{display:inline-block;background:#095b57;color:#fff;border:0;border-radius:10px;padding:11px 22px;font:650 15px/1.45 inherit;text-decoration:none;cursor:pointer}button:hover,.button:hover{background:#074642}.action{display:flex;align-items:center;justify-content:space-between;gap:18px;flex-wrap:wrap}.action small{color:#466261}aside{border-left:3px solid #40948c;padding-left:12px;font-size:14px;margin:12px 0 18px}a{color:#075c57}summary{cursor:pointer;color:#215c59;font-size:14px;font-weight:650}details{margin:14px 0 0}details .grid{padding:12px 0}details.checks{margin:0 0 15px;padding:12px 20px;background:#e4efeb;border-radius:10px}details ul{margin:8px 0;font-size:14px}@media(max-width:620px){main{margin-top:22px;padding:0 14px 32px}.grid{grid-template-columns:1fr}section,.alert{padding:17px}.hero{padding-top:20px}.action button{width:100%}}
.checks h3,.checks h4{font-size:15px;margin:16px 0 4px}.checks p{font-size:14px;margin:5px 0 10px;color:#405c60}
.checks .guide{margin-top:12px;padding:10px 12px;background:#fff;border-radius:8px}
.checks ul{margin:0;padding:0;list-style:none}.checks li{display:grid;grid-template-columns:minmax(0,1fr) auto;gap:2px 10px;padding:6px 0;border-bottom:1px solid #d2e3df;overflow-wrap:anywhere}
.checks strong{color:#076055}.checks .issue,.checks .fix{color:#893801}.checks .fix{grid-column:1/-1}
button:disabled{background:#566869;cursor:not-allowed}
</style></head><body><main><div class="mast"><span class="mark" aria-hidden="true">S</span>软件源管理 / 安装向导</div>
<div class="hero"><h1><?= $done?'站点已安装':($csrf!==''?'设置你的软件源站点':'安装暂未完成') ?></h1>
<p class="muted"><?= $done?'现在可以登录后台，配置图标、公告并选择要订阅的应用。':'只用于新站。请准备一个专用空数据库，已有站点不要运行安装。' ?></p></div>
<?php if($msg!==''): ?><div class="<?= $done?'':'alert' ?>" role="status"><?=htmlVal($msg)?></div><?php endif; ?>
<?php if($done): ?><section><h2>下一步</h2><p>已创建基础表和管理员账户，没有预置应用或订阅源。安装入口已关闭。</p><a class="button" href="admin/login.php">登录管理后台</a></section>
<?php elseif($csrf!==''): ?>
<?php $ready=renderEnvironment(rtrim($values['site_url'], '/')); ?>
<form method="post" action="install.php" autocomplete="off"><input type="hidden" name="csrf_token" value="<?=htmlVal($csrf)?>">
<section><h2><span class="step">01</span>数据库配置</h2>
<p class="hint">填写主机面板为本站新建的空数据库和专用用户。请勿使用 root 或跨库账号。</p><div class="grid"><?php
    webLabel('db_name','数据库名称','text',$values['db_name'],'maxlength="64"');
    webLabel('db_user','数据库用户名','text',$values['db_user'],'maxlength="128"');
    webLabel('db_password',
        '数据库密码','password','','maxlength="1024" autocomplete="off"');
?></div><details><summary>连接选项 · 默认本机 3306</summary><div class="grid">
<label>数据库地址<select name="db_host"><option value="127.0.0.1">127.0.0.1（本机 IPv4）</option><option value="::1">::1（本机 IPv6）</option></select></label><?php
    webLabel('db_port','端口','number',$values['db_port'],'min="1" max="65535"');
?></div><p class="hint">远程数据库请使用 CLI 安装方式。</p></details></section>
<section><h2><span class="step">02</span>站点信息</h2><div class="grid"><?php
    webLabel('site_title','站点名称','text',$values['site_title'],'maxlength="80"');
    webLabel('site_url','站点公开地址（已自动填写）','url',$values['site_url'],'maxlength="2048"');
?></div><p class="hint" style="margin:10px 0 0">请核对用户实际访问的 HTTPS 域名和端口，非默认端口请保留。填写站点根地址，不含 /webroot 或其他子目录。在线获取 UDID 会回到此地址。</p></section>
<section><h2><span class="step">03</span>创建管理员</h2><div class="grid"><?php
    webLabel('admin_user','管理员账号','text',$values['admin_user'],'maxlength="50" autocomplete="off"');
    echo '<span></span>';
    webLabel('admin_password','管理员密码（12–72 字节）','password','','autocomplete="new-password"');
    webLabel('admin_password_confirm','再次输入管理员密码','password','','autocomplete="new-password"');
?></div></section><div class="action"><small><?= $ready?'不会覆盖原有配置、安装锁或数据库内容。':'请先修复上方的安装必需项，再刷新本页。' ?></small><button type="submit"<?= $ready?'':' disabled' ?>>安装并创建站点</button></div></form>
<?php else: ?><section><p>检查服务器和访问地址后返回向导。不要删除已有站点的配置文件或安装锁。</p><a href="install.php">重新打开安装向导</a></section><?php endif; ?>
</main></body></html>
<?php
}

if(closedSite()) webStop(404);
header('Cache-Control: no-store, max-age=0'); header('Referrer-Policy: same-origin');
header('X-Content-Type-Options: nosniff'); header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
$mask=umask(0077); $csrf=''; $values=[];
try {
    [$origin,$tls]=requestOrigin();
    $method=$_SERVER['REQUEST_METHOD']??'';
    if ($method!=='GET' && $method!=='POST') { header('Allow: GET, POST'); webStop(405); }
    if (($_SERVER['QUERY_STRING']??'')!=='') throw new InstallProblem('安装表单不接受 URL 查询参数。',400);
    if ($method==='POST') {
        if (!senderMatches($origin)) throw new InstallProblem('请求来源与当前站点不符，请从站点安装页重新提交。',403);
        if (strtolower(trim(explode(';',$_SERVER['CONTENT_TYPE']??'')[0]))!=='application/x-www-form-urlencoded') throw new InstallProblem('安装表单格式不正确。',415);
        if ((int)($_SERVER['CONTENT_LENGTH']??0)>16384) throw new InstallProblem('安装表单内容过长。',413);
    }
    // Dedicated PHP session: no additional secret files or database work on GET.
    $csrf=installerCsrf($origin,$tls,$method);
    $defaults=['site_title'=>'iOS 软件源','site_url'=>$origin.'/','db_host'=>'127.0.0.1','db_port'=>'3306','db_name'=>'','db_user'=>'','admin_user'=>''];
    $values=$defaults;
    if ($method==='GET') { wizard(200,'',$csrf,$values); }
    else {
        $field=static function(string $name,int $limit): string {
            $s=$_POST[$name]??null;
            if (!is_string($s) || strlen($s)>$limit || strpos($s,chr(0))!==false) throw new InstallProblem('表单缺少有效字段，请完整填写后重试。',422);
            return $s;
        };
        $limits=['site_title'=>320,'site_url'=>2048,'db_host'=>32,'db_port'=>5,'db_name'=>64,'db_user'=>128,'admin_user'=>50];
        foreach($limits as $name=>$limit) $values[$name]=$field($name,$limit);
        $pw=$field('admin_password',72);
        if (!hash_equals($pw,$field('admin_password_confirm',72))) throw new InstallProblem('两次输入的管理员密码不一致。',422);
        if (array_filter(installRequirements($origin))) throw new InstallProblem('安装必需项未通过，请按环境检查中的提示处理。',422);
        $inputs=$values+['db_password'=>$field('db_password',1024),'admin_password'=>$pw];
        $get=static function(string $key,?string $unused=null) use ($inputs): string {
            $k=strtolower(substr($key,4)); $s=$inputs[$k]??'';
            if ($s==='') throw new InstallProblem('请填写全部必填字段。',422);
            return $s;
        };
        installSite($get,true);
        setcookie(session_name(),'', ['expires'=>1,'path'=>'/','secure'=>$tls,'httponly'=>true,'samesite'=>'Strict']);
        wizard(200,'新站已创建。请妥善保管管理员账号与密码。','',[],true);
    }
} catch(Throwable $e) {
    $status=$e instanceof InstallProblem ? ($e->getCode()?:422) : 500;
    $msg=$e instanceof InstallProblem ? $e->getMessage() : '服务器未能完成安装检查，请检查 PHP 与文件权限。';
    $labels=[
        'Invalid IOS_DB_HOST.'=>'数据库主机无效。','Invalid IOS_DB_PORT.'=>'请输入 1 至 65535 的端口。',
        'Invalid IOS_ADMIN_USER (1–50 letters, digits, _, ., @, -).'=>'管理员账号限 1–50 位字母、数字或 _ . @ -。',
        'IOS_ADMIN_PASSWORD must be 12–72 bytes.'=>'管理员密码长度须为 12–72 字节。',
        'Invalid IOS_SITE_TITLE.'=>'站点名称限 1–80 个可显示字符，不得含尖括号。',
        'Invalid IOS_SITE_URL. Use a canonical HTTPS base URL (loopback HTTP allowed).'=>'公开地址应是规范的 HTTPS 地址，仅回环地址可用 HTTP。',
        'Use a dedicated database name containing only letters, digits and underscores.'=>'请使用专用空库，数据库名仅允许字母、数字和下划线。',
        'Target database is not empty. Nothing was installed.'=>'数据库不是空库，未写入数据。请选择一个专用空库。',
    ];
    if(closedSite() && $status!==500) webStop(404);
    // On errors redisplay only our defaults, never submitted fields (even if a secret was pasted into a label).
    wizard($status,$labels[$msg]??$msg,$status===422 || ($status===403 && $csrf!=='' && $values)?$csrf:'',$defaults??[]);
} finally { umask($mask); }

/** PHP manages a separate, short-lived first-party session. No submitted secret is stored in it. */
function installerCsrf(string $origin,bool $tls,string $method): string {
    $issue=installerExtension('session',['session_start','session_status','session_name','session_id',
        'session_cache_limiter','session_set_cookie_params','session_write_close']);
    if ($issue!=='') throw new InstallProblem('安装会话不可用。请在宝塔「软件商店 → 本站 PHP → 设置」中检查。'.$issue,503);
    if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
    $cookie=$tls?'__Host-ios-setup':'IOSSETUPLOCAL';
    if ($method==='POST' && (!isset($_COOKIE[$cookie]) || !is_string($_COOKIE[$cookie])))
        throw new InstallProblem('安装会话已失效，请从当前站点重新打开安装页。',403);
    if (session_status()!==PHP_SESSION_NONE || headers_sent())
        throw new InstallProblem('安装会话不可用，请检查 PHP session 配置。',503);
    session_name($cookie); session_cache_limiter('');
    ini_set('session.use_strict_mode','1');
    ini_set('session.use_only_cookies','1');
    ini_set('session.use_trans_sid','0');
    session_set_cookie_params(['lifetime'=>900,'path'=>'/','domain'=>'','secure'=>$tls,'httponly'=>true,'samesite'=>'Strict']);
    $sid=$_COOKIE[$cookie]??'';
    if (is_string($sid) && preg_match('/\A[a-zA-Z0-9,-]{16,256}\z/D',$sid)) {
        session_id($sid); // A previously auto-started session must not shadow our dedicated cookie.
    } elseif (session_id()!=='') {
        // A prior auto-started session exists but no valid installation cookie was supplied.
        session_id(bin2hex(random_bytes(24)));
    }
    $sessionError='无法读写安装会话，请检查 PHP 的 session.save_path、目录权限及会话存储服务。';
    if (!@session_start()) throw new InstallProblem($sessionError,503);
    try {
        $valid=isset($_SESSION['csrf'],$_SESSION['until'],$_SESSION['origin'])
            && is_string($_SESSION['csrf']) && $_SESSION['until']>time() && $_SESSION['origin']===$origin;
        if ($method==='POST') {
            if (!$valid || !is_string($_POST['csrf_token']??null) || !hash_equals($_SESSION['csrf'],$_POST['csrf_token']))
                throw new InstallProblem('表单已过期或页面验证失败，请重新打开安装页。',403);
        } elseif (!$valid) {
            $_SESSION=['csrf'=>bin2hex(random_bytes(32)), 'until'=>time()+900, 'origin'=>$origin];
        }
        $token=$_SESSION['csrf'];
    } finally { @session_write_close(); } // Never hold the client's session lock while connecting to MySQL.
    // session_start alone can succeed even when the storage backend drops writes.
    if ($method==='GET' && (!@session_start(['read_and_close'=>true]) || ($_SESSION['csrf']??null)!==$token))
        throw new InstallProblem($sessionError,503);
    return $token;
}

/** Reject anonymous/privileged/multi-schema credentials BEFORE creating any tables or reserving the site. */
function verifyDbAccount(PDO $db,string $submitted,string $schema): void {
    $fail=static function(): void {
        throw new InstallProblem('网页安装需要仅授权给这个空库的数据库用户。请从面板为该库创建专用账号；不要使用全局权限、授权权、角色或跨库账号。',422);
    };
    $actual=(string)$db->query('SELECT CURRENT_USER()')->fetchColumn();
    $pos=strrpos($actual,'@');
    if ($pos===false || $pos===0 || substr($actual,0,$pos)!==$submitted) $fail();
    $rights=[]; $hasAll=false; $publicTest=false; $publicTestPrefix=false;
    foreach ($db->query('SHOW GRANTS')->fetchAll(PDO::FETCH_COLUMN) as $grant) {
        // Never log SHOW GRANTS: some MariaDB versions include authentication metadata.
        if (!is_string($grant) || preg_match('/\bWITH\s+GRANT\s+OPTION\b/i',$grant)) $fail();
        if (preg_match('~\AGRANT USAGE ON \*\.\* TO\s~i',$grant)) continue;
        if (!preg_match('~\AGRANT ([A-Z_ ,]+) ON `([^`]+)`\.\* TO\s~i',$grant,$m)) $fail();
        // MariaDB may include server-wide default test database entries in a user's SHOW GRANTS.
        // Only these exact grants TO PUBLIC are incidental; a test grant to the user is still rejected.
        if (preg_match('~\sTO\s+PUBLIC\s*\z~iD',$grant)) {
            if ($m[2]==='test') { $publicTest=true; continue; }
            if ($m[2]==='test'.chr(92).'_%') { $publicTestPrefix=true; continue; }
            $fail();
        }
        // Panels may escape '_' in MySQL's grant syntax. Do not accept a wildcard '%', other schemas or roles.
        $dbname=str_replace(chr(92).'_','_',$m[2]);
        if ($dbname!==$schema) $fail();
        foreach (explode(',',$m[1]) as $priv) {
            $priv=strtoupper(trim($priv)); $rights[$priv]=true;
            if ($priv==='ALL PRIVILEGES' || $priv==='ALL') $hasAll=true;
        }
    }
    if (!$hasAll) foreach (['SELECT','INSERT','UPDATE','DELETE','CREATE','EXECUTE','EVENT','TRIGGER'] as $req)
        if (empty($rights[$req])) $fail();
    // Includes effective visibility from public/implicit grants, not only explicit grants.
    foreach ($db->query('SHOW DATABASES')->fetchAll(PDO::FETCH_COLUMN) as $visible) {
        if ($visible===$schema || in_array($visible,['information_schema','performance_schema','sys'],true)) continue;
        if (($publicTest && $visible==='test') || ($publicTestPrefix && strncmp($visible,'test_',5)===0)) continue;
        $fail();
    }
}

/** Bounded temporary counters only. One IP cannot hold the site-wide installation guard by guessing passwords. */
function beginDbAttempt(): array {
    $bucket=hash('sha256',__DIR__.'|'.($_SERVER['REMOTE_ADDR']??'local'));
    $dir=rtrim(sys_get_temp_dir(),'/'.chr(92)).DIRECTORY_SEPARATOR.'ios-setup-rate-'.substr(hash('sha256',__DIR__),0,20);
    if (!is_dir($dir) && !@mkdir($dir,0700) && !is_dir($dir))
        throw new InstallProblem('PHP 临时目录不可写，请检查主机面板的 PHP 临时目录设置。',503);
    if (is_link($dir) || (DIRECTORY_SEPARATOR==='/' && ((fileperms($dir)&0077)!==0 ||
        (function_exists('posix_geteuid') && fileowner($dir)!==posix_geteuid()))))
        throw new InstallProblem('PHP 临时目录权限不合适，请检查后重试。',503);
    $file=$dir.DIRECTORY_SEPARATOR.substr($bucket,0,2).'.count';
    if (is_link($file)) throw new InstallProblem('临时文件不可用，请检查 PHP 临时目录。',503);
    $f=@fopen($file,'c+b');
    if (!$f) throw new InstallProblem('无法创建临时连接计数，请检查 PHP 临时目录。',503);
    try {
        if (!flock($f,LOCK_EX|LOCK_NB)) { header('Retry-After: 1'); throw new InstallProblem('当前连接检查正在处理，请稍后重试。',429); }
        $v=explode(' ',trim((string)fread($f,128))); $now=time();
        $same=count($v)===3 && $v[0]===$bucket && (int)$v[1]>$now-60 && (int)$v[1]<=$now;
        $start=$same?(int)$v[1]:$now; $count=$same?(int)$v[2]:0;
        if ($count>=5) {
            header('Retry-After: '.max(1,$start+60-$now));
            throw new InstallProblem('当前来源短时间内多次连接失败，请稍后核对数据库信息再试。',429);
        }
        // Count in-flight attempts as well. On proven valid dedicated credentials only this attempt is refunded.
        $body=$bucket.' '.$start.' '.($count+1);
        rewind($f);
        if (!ftruncate($f,0) || fwrite($f,$body)!==strlen($body) || !fflush($f))
            throw new InstallProblem('无法写入临时计数，请检查 PHP 临时目录。',503);
        return [$file,$bucket,$start];
    } finally { fclose($f); }
}
function clearDbAttempt(array $attempt): void {
    [$file,$bucket,$start]=$attempt;
    $f=@fopen($file,'r+b'); if (!$f) return;
    try {
        if (!flock($f,LOCK_EX|LOCK_NB)) return;
        $parts=explode(' ',trim((string)fread($f,128)));
        if (count($parts)!==3 || $parts[0]!==$bucket || (int)$parts[1]!==$start) return;
        rewind($f);
        if (ftruncate($f,0) && (int)$parts[2]>1) fwrite($f,$bucket.' '.$start.' '.((int)$parts[2]-1));
    } finally { fclose($f); }
}
