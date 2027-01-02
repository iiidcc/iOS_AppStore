<?php
declare(strict_types=1);
require_once __DIR__.'/normalize.php';

// Only transport failures are eligible for a mirror. Never retry a rejected
// address, TLS verification error, oversized response or invalid document.
final class XgpFeedNetworkException extends RuntimeException {}
final class XgpFeedLimitException extends RuntimeException {}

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
    if(!is_array($doc) || !isset($doc['apps']) || !is_array($doc['apps']))
        throw new RuntimeException('软件源缺少有效的 apps 列表。');
    if(count($doc['apps'])>ALT_SYNC_MAX_APPS)
        throw new XgpFeedLimitException('该源包含 '.number_format(count($doc['apps'])).' 条应用记录，超过单个目录 '.number_format(ALT_SYNC_MAX_APPS).' 条的限制。');
    return $doc;
}
/** One HTTPS hop. The hostname stays in the URL for certificate verification. */
function xgpFeedAddresses(string $url):array {
    $ips=gethostbynamel(xgpFeedHost($url));
    if(!$ips)throw new XgpFeedNetworkException('域名解析失败。');
    foreach($ips as $ip)if(!xgpFeedPublicIp($ip))throw new RuntimeException('源域名不能指向内网或保留地址。');
    return array_values(array_unique($ips));
}
final class XgpFeedResponse {
    private $body='',$location='',$large=false;
    private $headers=false,$idleTimeout=false;
    public $lastByte;
    public function bytes():int {return strlen($this->body);}
    public function open(string $url,string $ip,float $deadline,bool $alternate=false){
        $host=xgpFeedHost($url);
        $this->lastByte=microtime(true);
        $ms=(int)(1000*($deadline-$this->lastByte));
        if($ms<1)throw new XgpFeedNetworkException('读取订阅超时。');
        $ch=curl_init($url);
        if(!$ch)throw new RuntimeException('无法初始化订阅请求。');
        $opts=[
            CURLOPT_CONNECTTIMEOUT_MS=>min(8000,$ms), CURLOPT_TIMEOUT_MS=>$ms,
            CURLOPT_FOLLOWLOCATION=>false, CURLOPT_PROXY=>'', CURLOPT_IPRESOLVE=>CURL_IPRESOLVE_V4,
            CURLOPT_FRESH_CONNECT=>true, CURLOPT_FORBID_REUSE=>true,
            CURLOPT_RESOLVE=>[$host.':443:'.$ip], CURLOPT_SSL_VERIFYHOST=>2, CURLOPT_SSL_VERIFYPEER=>true,
            CURLOPT_ENCODING=>'', CURLOPT_HTTPHEADER=>['Accept: application/json'], CURLOPT_USERAGENT=>'SoftwareSourceManager/1.0',
            CURLOPT_HEADERFUNCTION=>function($ch,$line){
                $this->headers=true;
                if(stripos($line,'Location:')===0)$this->location=trim(substr($line,9));
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION=>function($ch,$part){
                if(strlen($this->body)+strlen($part)>12*1024*1024){$this->large=true;return 0;}
                $this->body.=$part;
                $this->lastByte=microtime(true);
                return strlen($part);
            }
        ];
        // A silent node must not consume the entire direct-feed budget. Once
        // headers arrive, even a slow download keeps its full original deadline.
        if($alternate && $ms>=20000){
            $until=$deadline-12;
            $opts[CURLOPT_NOPROGRESS]=false;
            $cb=defined('CURLOPT_XFERINFOFUNCTION')?constant('CURLOPT_XFERINFOFUNCTION'):CURLOPT_PROGRESSFUNCTION;
            $opts[$cb]=function()use($until):int {
                if($this->headers || $this->bytes() || microtime(true)<$until)return 0;
                $this->idleTimeout=true;
                return 1;
            };
        }
        if(defined('CURLOPT_PROTOCOLS_STR'))$opts[constant('CURLOPT_PROTOCOLS_STR')]='https';
        else $opts[CURLOPT_PROTOCOLS]=CURLPROTO_HTTPS;
        if(!curl_setopt_array($ch,$opts))throw new RuntimeException('安全连接设置失败。');
        return $ch;
    }
    public function silentFailure(int $code,int $errno):bool {
        return !$code && !$this->headers && !$this->large && !$this->bytes()
            && ($errno===CURLE_COULDNT_CONNECT || $errno===CURLE_OPERATION_TIMEDOUT
                || ($this->idleTimeout && $errno===CURLE_ABORTED_BY_CALLBACK));
    }
    /** A redirect is returned as a string and is validated again at the next hop. */
    public function finish(string $url,int $hop,int $code,int $error){
        if($this->large)throw new XgpFeedLimitException('订阅文件超过 12 MiB，已停止读取。');
        if($error===CURLE_OPERATION_TIMEDOUT || $this->idleTimeout)throw new XgpFeedNetworkException($this->bytes()?'传输超时。':'连接或等待响应超时。');
        if(in_array($error,[CURLE_COULDNT_CONNECT,CURLE_COULDNT_RESOLVE_HOST,CURLE_RECV_ERROR,CURLE_PARTIAL_FILE,CURLE_GOT_NOTHING],true))
            throw new XgpFeedNetworkException($this->bytes()?'文件传输中断。':'订阅服务连接失败。');
        if($error)throw new RuntimeException('HTTPS 连接或证书校验失败。');
        if(in_array($code,[301,302,303,307,308],true) && $this->location!==''){
            if($hop>=3)throw new RuntimeException('源重定向次数过多。');
            $next=$this->location;
            if($next[0]==='/' && substr($next,0,2)!=='//')$next='https://'.xgpFeedHost($url).$next;
            return $next;
        }
        if($code===408 || ($code>=500 && $code<600))throw new XgpFeedNetworkException('HTTP '.$code.'。');
        if($code!==200)throw new RuntimeException('源返回 HTTP '.$code.'。');
        return xgpFeedDecode($this->body);
    }
}

if(!function_exists('xgpFetchFeed')){
function xgpFetchFeed(string $url,int $timeout=28,bool $allowAlternate=true):array {
    if(!extension_loaded('curl'))throw new RuntimeException('PHP 缺少 cURL 扩展。');
    $deadline=microtime(true)+min(28,max(1,$timeout));
    for($hop=0;$hop<=3;++$hop){
        $ips=xgpFeedAddresses($url);
        // One serial failover across all redirects, not one per hop. Only
        // addresses vetted for this exact URL are eligible. Never retry HTTP.
        do{
            $ip=array_shift($ips);
            $alternate=$allowAlternate && !empty($ips);
            $response=new XgpFeedResponse();
            $ch=$response->open($url,$ip,$deadline,$alternate);
            try{
                $ok=curl_exec($ch);
                $code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);
                $errno=$ok===false?curl_errno($ch):0;
                $retry=$alternate && $response->silentFailure($code,$errno) && microtime(true)+3<$deadline;
                if(!$retry)$value=$response->finish($url,$hop,$code,$errno);
            }finally{if(PHP_VERSION_ID<80000)curl_close($ch);unset($ch);}
            if($retry)$allowAlternate=false;
        }while($retry);
        if(is_array($value))return $value;
        $url=$value;
    }
    throw new RuntimeException('无法获取源。');
}

/** One of the two configured routes. A failed node can be replaced once,
 * with a fresh body and only an address already checked for this hop. */
final class XgpFeedRoute {
    public $url,$handle,$response,$error='',$started,$hop=0;
    private $ips=[],$retried=false,$bytes=0;
    public function __construct(string $url){$this->url=$url;}
    public function start($multi,float $deadline):void {
        if($this->started===null)$this->started=microtime(true);
        if(!$this->ips)$this->ips=xgpFeedAddresses($this->url);
        $this->response=new XgpFeedResponse();
        $ch=$this->response->open($this->url,array_shift($this->ips),$deadline);
        if(curl_multi_add_handle($multi,$ch)!==CURLM_OK)throw new RuntimeException('无法启动线路。');
        $this->handle=$ch;
    }
    public function stop($multi):void {
        if($this->handle!==null){
            curl_multi_remove_handle($multi,$this->handle);
            if(PHP_VERSION_ID<80000)curl_close($this->handle);
            $this->handle=null;
        }
        if($this->response!==null){
            $this->bytes+=$this->response->bytes();
            $this->response=null;
        }
    }
    public function complete(int $errno):?array {
        $value=$this->response->finish($this->url,$this->hop,(int)curl_getinfo($this->handle,CURLINFO_HTTP_CODE),$errno);
        if(is_array($value)){
            if(!$value['apps'])throw new RuntimeException('目录为空。');
            return $value;
        }
        $this->url=$value;
        ++$this->hop;
        $this->ips=[];
        return null;
    }
    public function failed(Throwable $failure,float $deadline):void {
        $now=microtime(true);
        if($failure instanceof XgpFeedNetworkException && !$this->retried && $this->ips && $now+2<$deadline){
            $this->retried=true;
            return;
        }
        $this->error=xgpFeedDiagnostic($failure,$now-($this->started??$now),$this->bytes,$this->retried);
    }
}

/** Hedge only slow public GitHub metadata. Activity renews the idle budget,
 * never the total budget. Neither a redirect nor a retry restarts the clock. */
function xgpRaceCdn(string $primary,string $mirror):array {
    $routes=[new XgpFeedRoute($primary),new XgpFeedRoute($mirror)];
    $multi=curl_multi_init();
    if(!$multi)throw new RuntimeException('无法初始化订阅连接。');
    $start=microtime(true);
    $deadline=$start+45;
    $launch=$start+3;
    try{
        while(microtime(true)<$deadline){
            foreach($routes as $index=>$route){
                if($route->handle!==null || $route->error!=='' || ($index===1 && microtime(true)<$launch))continue;
                try{
                    $route->start($multi,$deadline);
                }catch(Throwable $failure){
                    if(!$index && !($failure instanceof XgpFeedNetworkException))throw $failure;
                    $route->stop($multi);
                    $route->failed($failure,$deadline);
                    $launch=0;
                }
            }
            if(microtime(true)>=$deadline || ($routes[0]->error!=='' && $routes[1]->error!==''))break;
            $status=curl_multi_exec($multi,$running);
            if($status===CURLM_CALL_MULTI_PERFORM)continue;
            if($status!==CURLM_OK)throw new XgpFeedNetworkException('订阅连接调度失败。');
            $completed=[];
            while($info=curl_multi_info_read($multi)){
                $completed[spl_object_id($info['handle'])]=$info['result'];
            }
            $changed=false;
            foreach($routes as $index=>$route){
                if($route->handle===null)continue;
                $id=spl_object_id($route->handle);
                $now=microtime(true);
                if(!isset($completed[$id]) && $now-$route->response->lastByte<10)continue;
                $changed=true;
                try{
                    if(!isset($completed[$id]))throw new XgpFeedNetworkException($route->response->bytes()?'连续 10 秒未收到新数据。':'等待响应超时。');
                    $doc=$route->complete($completed[$id]);
                    if($doc!==null)return [$doc,$index===1];
                    $route->stop($multi); // A redirect will start a new, vetted hop.
                }catch(Throwable $failure){
                    // A rejected primary (TLS, host, size, JSON, non-retryable HTTP)
                    // must not silently switch to a stale copy.
                    if(!$index && !($failure instanceof XgpFeedNetworkException))throw $failure;
                    $route->stop($multi);
                    $route->failed($failure,$deadline);
                    $launch=0;
                }
            }
            if(!$changed && curl_multi_select($multi,0.2)===-1)usleep(10000);
        }
        foreach($routes as $route){
            $route->stop($multi);
            if($route->error==='')$route->failed(new XgpFeedNetworkException('达到 45 秒总时限。'),$deadline);
        }
        throw new XgpFeedNetworkException('GitHub 代理'.$routes[0]->error.' jsDelivr 备用线路'.$routes[1]->error);
    }finally{
        foreach($routes as $route)$route->stop($multi);
        if(PHP_VERSION_ID<80000)curl_multi_close($multi);
    }
}
}

function xgpFeedDiagnostic(Throwable $failure,float $duration,?int $bytes,bool $retried=false):string {
    // Only predefined transport messages may be rendered or stored. Never expose URLs or curl_error().
    $reason=$failure instanceof XgpFeedNetworkException || $failure instanceof XgpFeedLimitException
        ? $failure->getMessage() : ($failure instanceof JsonException?'返回 JSON 无效。':'地址、证书或目录校验失败。');
    return sprintf('（%.1f 秒%s%s）',$duration,$bytes===null?'':'，收到 '.number_format($bytes).' 字节',$retried?'，已换节点':'').$reason;
}

function xgpFetchSmartFeed(string $primary,string $mirror):array {
    if(function_exists('xgpRaceCdn') && function_exists('curl_multi_init') && function_exists('curl_multi_exec')
        && function_exists('curl_multi_select') && function_exists('curl_multi_info_read')
        && function_exists('curl_multi_add_handle') && function_exists('curl_multi_remove_handle')){
        return xgpRaceCdn($primary,$mirror);
    }
    // Hosts without curl_multi keep the single-request transport and bounded fallback.
    $start=microtime(true);
    try{return [xgpFetchFeed($primary,20,false),false];}
    catch(XgpFeedNetworkException $first){
        $next=microtime(true);
        try{return [xgpFetchFeed($mirror,25,false),true];}
        catch(Throwable $second){
            throw new XgpFeedNetworkException('GitHub 代理'.xgpFeedDiagnostic($first,$next-$start,null)
                .' jsDelivr 备用线路'.xgpFeedDiagnostic($second,microtime(true)-$next,null));
        }
    }
}
