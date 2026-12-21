<?php
declare(strict_types=1);
require_once __DIR__.'/normalize.php';

// Fetch metadata only. Pin each TLS connection to a vetted public IPv4 address;
// do not delegate DNS or redirects to a proxy. Never fetch application binaries.
function xgpFeedPublicIp(string $ip): bool {
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return false;
    $oct = array_map('intval', explode('.', $ip));
    return $oct[0] > 0 && $oct[0] < 224
        && !($oct[0] === 100 && $oct[1] >= 64 && $oct[1] <= 127)
        && !($oct[0] === 192 && (($oct[1] === 0 && in_array($oct[2], [0,2], true)) || ($oct[1] === 88 && $oct[2] === 99)))
        && !($oct[0] === 198 && (in_array($oct[1], [18,19], true) || ($oct[1] === 51 && $oct[2] === 100)))
        && !($oct[0] === 203 && $oct[1] === 0 && $oct[2] === 113);
}
function xgpFeedHost(string $url): string {
    if (strlen($url) > 2048 || preg_match('~[\x00-\x20\x7f\\\\]~', $url) || !filter_var($url, FILTER_VALIDATE_URL)) {
        throw new RuntimeException('源地址格式无效。');
    }
    $p = parse_url($url);
    if (!$p || strtolower($p['scheme'] ?? '') !== 'https' || isset($p['user']) || isset($p['pass'])
        || isset($p['fragment']) || ($p['port'] ?? 443) !== 443) throw new RuntimeException('仅支持无账号密码的公网 HTTPS 地址（443端口）。');
    $host = strtolower($p['host'] ?? '');
    // Only domain names with a conventional non-numeric TLD. This also rules
    // out alternative numeric IP representations interpreted specially by curl.
    if (strlen($host) > 253 || !preg_match('~\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,62}\z~D', $host)
        || preg_match('~(?:^|\.)(?:local|localhost|internal|home|lan)$~', $host)) throw new RuntimeException('源需要使用公网 HTTPS 域名。');
    return $host;
}
function xgpFeedDecode(string $body):array {
    if(substr($body,0,3)==="\xEF\xBB\xBF")$body=substr($body,3);
    $doc=json_decode($body,true,64,JSON_THROW_ON_ERROR);
    if(!is_array($doc) || !isset($doc['apps']) || !is_array($doc['apps']) || count($doc['apps'])>ALT_SYNC_MAX_APPS)
        throw new RuntimeException('不是兼容的软件源，或应用数超过 '.number_format(ALT_SYNC_MAX_APPS).' 项上限。');
    return $doc;
}
if(!function_exists('xgpFetchFeed')){
function xgpFetchFeed(string $url): array {
    if (!extension_loaded('curl')) throw new RuntimeException('PHP 缺少 cURL 扩展。');
    $deadline = microtime(true) + 28;
    for ($hop=0; $hop<=3; $hop++) {
        $host = xgpFeedHost($url);
        $ips = gethostbynamel($host);
        if (!$ips) throw new RuntimeException('无法解析源域名（需有公网 IPv4 地址）。');
        foreach ($ips as $ip) if (!xgpFeedPublicIp($ip)) throw new RuntimeException('源域名不能指向内网或保留地址。');
        $remain=(int)ceil($deadline - microtime(true));
        if ($remain<=0) throw new RuntimeException('获取源超时。');
        $ch=curl_init($url);
        if (!$ch) throw new RuntimeException('无法初始化源请求。');
        $body=''; $large=false; $location='';
        $opts = [
            CURLOPT_CONNECTTIMEOUT=>min(8,$remain), CURLOPT_TIMEOUT=>$remain,
            CURLOPT_FOLLOWLOCATION=>false, CURLOPT_PROXY=>'', CURLOPT_IPRESOLVE=>CURL_IPRESOLVE_V4,
            CURLOPT_RESOLVE=>[$host.':443:'.$ips[0]], CURLOPT_SSL_VERIFYHOST=>2, CURLOPT_SSL_VERIFYPEER=>true,
            CURLOPT_ENCODING=>'', CURLOPT_HTTPHEADER=>['Accept: application/json'], CURLOPT_USERAGENT=>'SoftwareSourceManager/1.0',
            CURLOPT_HEADERFUNCTION=>static function($ch,$line) use (&$location){if (stripos($line,'Location:')===0) $location=trim(substr($line,9));return strlen($line);},
            CURLOPT_WRITEFUNCTION=>static function($ch,$part) use (&$body,&$large){if(strlen($body)+strlen($part)>12*1024*1024){$large=true;return 0;} $body.=$part;return strlen($part);}
        ];
        if (defined('CURLOPT_PROTOCOLS_STR')) $opts[constant('CURLOPT_PROTOCOLS_STR')]='https';
        else $opts[CURLOPT_PROTOCOLS]=CURLPROTO_HTTPS;
        try {
            if (!curl_setopt_array($ch,$opts)) throw new RuntimeException('安全连接设置失败。');
            $ok=curl_exec($ch); $code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);
            if ($large) throw new RuntimeException('源文件超过 12 MiB 上限。');
            if ($ok===false) throw new RuntimeException('源连接失败（网络或 TLS 证书错误）。');
        } finally { if(PHP_VERSION_ID<80000) curl_close($ch); unset($ch); }
        if (in_array($code,[301,302,303,307,308],true) && $location!=='') {
            if ($hop===3) throw new RuntimeException('源重定向次数过多。');
            if ($location[0]==='/' && substr($location,0,2)!=='//') $location='https://'.$host.$location;
            $url=$location; continue;
        }
        if ($code!==200) throw new RuntimeException('源返回 HTTP '.$code.'。');
        return xgpFeedDecode($body);
    }
    throw new RuntimeException('无法获取源。');
}
}
