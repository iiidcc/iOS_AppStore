<?php
declare(strict_types=1);

require_once __DIR__.'/../alt-sync/SubscriptionFetch.php';

/** Only HTTPS GET of public metadata and named release assets. Never attach site or GitHub credentials. */
final class XgpUpdateFeed {
    // Stable project ID in signed schema-1 manifests. Never derive request URLs from it.
    public const REPO = 'iiidcc/ios-source-manager';
    private const GITHUB_REPO = 'iiidcc/iOS_AppStore';
    public const RELEASE = 'https://github.com/'.self::GITHUB_REPO.'/releases/';
    public const API = 'https://api.github.com/repos/'.self::GITHUB_REPO.'/releases/latest';
    public const MAX_PACKAGE = 16777216;
    private const ALLOWED = ['github.com','api.github.com','objects.githubusercontent.com',
        'github-releases.githubusercontent.com','release-assets.githubusercontent.com'];
    private $reader;
    private float $until = 0;

    public function __construct(?callable $reader = null) { $this->reader = $reader; }

    public static function proxyHost(string $name): string {
        $host = strtolower(trim($name));
        if (preg_match('~^https://([^/]+)/?$~D',$host,$m)) $host=$m[1];
        if (!preg_match('~^[a-z0-9.-]+\.[a-z]{2,63}$~D',$host) ||
            preg_match('~\.(local|localhost|localdomain|home|internal|lan|test|private|invalid|onion|example|arpa|intranet|alt)$~D',$host)
            || in_array($host,self::ALLOWED,true) || !filter_var($host,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME)) {
            throw new RuntimeException('自定义线路请填写公网 HTTPS 域名，不含端口、路径或参数。');
        }
        return $host;
    }

    private function fetch(string $url, int $limit, string $proxy): string {
        if ($this->reader) {
            $bytes=($this->reader)($url,$limit);
            if (!is_string($bytes) || strlen($bytes)>$limit) throw new RuntimeException('文件大小不符合要求。');
            return $bytes;
        }
        for ($hops=0;$hops<5;$hops++) {
            $host=xgpFeedHost($url);
            if ($host!==$proxy && !in_array($host,self::ALLOWED,true)) throw new RuntimeException('更新请求跳转到了未知域名。');
            $ips=@gethostbynamel($host);
            if (!$ips || array_filter($ips,'xgpFeedPublicIp')!==$ips) break;
            $remaining=(int)ceil($this->until-microtime(true));
            if ($remaining<1) break;
            $body=''; $next=''; $status=0; $ch=curl_init($url);
            if (!$ch) break;
            try {
                $opts=[
                    CURLOPT_RESOLVE=>[$host.':443:'.$ips[0]], CURLOPT_IPRESOLVE=>CURL_IPRESOLVE_V4,
                    CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_FOLLOWLOCATION=>false,
                    CURLOPT_PROXY=>'', CURLOPT_CONNECTTIMEOUT=>min(4,$remaining),
                    CURLOPT_TIMEOUT=>min($limit>1048576?22:7,$remaining),CURLOPT_USERAGENT=>'iOS-Source-Manager-Updater',
                    CURLOPT_HEADERFUNCTION=>static function($ch,$line) use (&$next,&$status) {
                        if (preg_match('~^HTTP/[^ ]+ ([0-9]{3})~i',$line,$match)) {
                            $status=(int)$match[1];
                            $next='';
                        }
                        if (stripos($line,'Location:')===0) $next=trim(substr($line,9));
                        return strlen($line);
                    },
                    CURLOPT_WRITEFUNCTION=>static function($ch,$part) use (&$body,&$status,$limit) {
                        // A 302 landing page can be much larger than the actual detached signature.
                        if ($status!==200) return strlen($part);
                        if (strlen($part)+strlen($body)>$limit) return 0;
                        $body.=$part;
                        return strlen($part);
                    }
                ];
                if (defined('CURLOPT_PROTOCOLS_STR')) $opts[constant('CURLOPT_PROTOCOLS_STR')]='https';
                else $opts[CURLOPT_PROTOCOLS]=CURLPROTO_HTTPS;
                if (!curl_setopt_array($ch,$opts) || !curl_exec($ch)) break;
                $code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);
            } finally { unset($ch); }
            if ($code===200) return $body;
            if (!in_array($code,[301,302,303,307,308],true) || $next==='') break;
            $url=str_starts_with($next,'/') && !str_starts_with($next,'//') ? 'https://'.$host.$next : $next;
        }
        throw new RuntimeException('无法读取更新文件，请检查网络或更换下载线路。');
    }

    private static function proxies(array $s): array {
        return match ($s['route']) {
            'auto'=>['','gh-proxy.com'], 'direct'=>[''], 'proxy'=>['gh-proxy.com'],
            'custom'=>[self::proxyHost($s['proxy'])],
            default=>throw new RuntimeException('未知下载线路。')
        };
    }

    private function asset(string $version, string $file, string $proxy, int $limit): string {
        $base=$version!==''?'download/v'.$version.'/':'latest/download/';
        return $this->fetch(($proxy?'https://'.$proxy.'/':'').self::RELEASE.$base.$file,$limit,$proxy);
    }

    /** On a restricted network, a proxy can supply signed metadata, but cannot set its URL or signing key. */
    public function check(array $s, string $current, callable $validate): ?array {
        $this->until=microtime(true)+21;
        $tag='';
        if (in_array($s['route'],['auto','direct'],true)) {
            try {
                $r=json_decode($this->fetch(self::API,524288,''),true);
                if (!is_array($r) || ($r['draft']??true)!==false || ($r['prerelease']??true)!==false
                    || !is_string($r['tag_name']??null) || !preg_match('/^v([0-9]{1,5}\.[0-9]{1,5}\.[0-9]{1,5})$/D',$r['tag_name'],$m)) {
                    throw new RuntimeException('未找到可用的正式版。');
                }
                $tag=$m[1];
            } catch (RuntimeException $e) {
                if ($s['route']==='direct') throw $e;
            }
            if ($tag!=='' && version_compare($tag,$current,'<=')) return null;
        }
        foreach (self::proxies($s) as $host) {
            try {
                $raw=$this->asset($tag,'update.json',$host,65536);
                $sig=trim($this->asset($tag,'update.sig',$host,256));
            } catch (RuntimeException $e) { continue; }
            // No fallback after a bad signature.
            return $validate($raw,$sig,$tag);
        }
        throw new RuntimeException('未取得签名更新清单，请检查网络和下载线路。原站未更改。');
    }

    public function package(array $s, string $version, array $asset): string {
        $this->until=microtime(true)+27;
        foreach (self::proxies($s) as $host) {
            try { $raw=$this->asset($version,$asset['name'],$host,$asset['size']); }
            catch (RuntimeException $e) { continue; }
            if (strlen($raw)!==$asset['size'] || !hash_equals($asset['sha256'],hash('sha256',$raw)))
                throw new RuntimeException('更新包校验不通过，未写入站点。');
            return $raw;
        }
        throw new RuntimeException('下载未完成，请重试或切换下载线路。');
    }
}
