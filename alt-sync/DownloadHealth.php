<?php
declare(strict_types=1);

namespace {
    require_once __DIR__.'/SubscriptionFetch.php';

    /**
     * $allowed($itemId, $currentUrl) is consulted before every request, including
     * redirects and range probes. Omitted results were not checked; do not age
     * their stored status. $seconds covers all requests for one item.
     */
    function xgpDownloadChecks(array $urls, int $seconds, int $concurrency, callable $allowed): array {
        return \Xgp\DownloadHealth\run($urls, $seconds, $concurrency, $allowed);
    }
}

namespace Xgp\DownloadHealth {

function now(): float {
    return hrtime(true) / 1e9;
}

function result(string $state, int $code, string $message): array {
    return compact('state', 'code', 'message');
}

// Only the first vetted address is used. Never leave a second DNS lookup to
// cURL; cache both successes and failures for the lifetime of this batch.
function resolve(string $host, array &$cache): string {
    if (!isset($cache[$host])) {
        $cache[$host] = '';
        $ips = @gethostbynamel($host);
        if (!$ips) return '';
        foreach ($ips as $ip) if (!\xgpFeedPublicIp($ip)) return '';
        $cache[$host] = $ips[0];
    }
    return $cache[$host];
}

// cURL removes dot segments before sending a request. Gate that effective
// address too, so a relative redirect cannot reach a vetoed file indirectly.
function effectiveUrl(string $url): string {
    $path = (string)parse_url($url, PHP_URL_PATH);
    if (!preg_match('~/\.{1,2}(?:/|$)~D', $path)) return $url;
    $parts = [];
    foreach (explode('/', substr($path, 1)) as $segment) {
        if ($segment === '..') array_pop($parts);
        elseif ($segment !== '.') $parts[] = $segment;
    }
    if ($segment === '.' || $segment === '..') $parts[] = '';
    return substr_replace($url, '/'.implode('/', $parts), strpos($url, '/', strlen('https://')), strlen($path));
}

final class Probe {
    public $url, $deadline;
    private $range = false, $hops = 0;
    private $location, $type, $length, $attachment, $prefix, $stopped;

    public function __construct(string $url) {
        $this->url = $url;
    }

    public function options(int $id, string $host, string $ip, int $ms): array {
        $this->location = $this->type = $this->prefix = '';
        $this->length = 0;
        $this->attachment = $this->stopped = false;
        $opts = [
            CURLOPT_PRIVATE => (string)$id, CURLOPT_CONNECTTIMEOUT_MS => min(3000, $ms), CURLOPT_TIMEOUT_MS => $ms,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROXY => '', CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_RESOLVE => [$host.':443:'.$ip], CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_USERAGENT => 'SoftwareSourceManager/1.0', CURLOPT_HTTPHEADER => ['Accept-Encoding: identity'],
            CURLOPT_NOBODY => !$this->range, CURLOPT_BUFFERSIZE => 1024,
            CURLOPT_HEADERFUNCTION => [$this, 'header'], CURLOPT_WRITEFUNCTION => [$this, 'body'],
        ];
        if ($this->range) $opts[CURLOPT_RANGE] = '0-3';
        if (defined('CURLOPT_PROTOCOLS_STR')) $opts[constant('CURLOPT_PROTOCOLS_STR')] = 'https';
        else $opts[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
        return $opts;
    }

    public function header($ch, string $line): int {
        if (stripos($line, 'HTTP/') === 0) { // discard interim responses (e.g. 103)
            $this->location = $this->type = '';
            $this->length = 0;
            $this->attachment = false;
        } elseif (stripos($line, 'Location:') === 0) {
            $this->location = trim(substr($line, 9), " \t\r\n");
        } elseif (stripos($line, 'Content-Type:') === 0) {
            $this->type = strtolower(trim(explode(';', substr($line, 13), 2)[0]));
        } elseif (stripos($line, 'Content-Length:') === 0) {
            $this->length = (int)trim(substr($line, 15));
        } elseif (stripos($line, 'Content-Disposition:') === 0) {
            $this->attachment = (bool)preg_match('~\bfilename\*?\s*=[^;]*\.ipa"?(?:\s*;|\s*$)~i', trim($line));
        }
        return strlen($line);
    }

    // Some servers ignore Range. Never buffer or continue receiving the file:
    // keep only the ZIP signature and intentionally interrupt the write.
    public function body($ch, string $part): int {
        $this->prefix .= substr($part, 0, 4 - strlen($this->prefix));
        if (strlen($this->prefix) < 4) return strlen($part);
        $this->stopped = true;
        return 0;
    }

    private function redirect(): string {
        $to = $this->location;
        if (preg_match('~^[a-z][a-z0-9+.-]*:~i', $to)) return $to;
        if (substr($to, 0, 2) === '//') return 'https:'.$to;
        $origin = 'https://'.\xgpFeedHost($this->url);
        if ($to[0] === '/') return $origin.$to;
        $path = parse_url($this->url, PHP_URL_PATH) ?: '/';
        return $origin.($to[0] === '?' ? $path : substr($path, 0, strrpos($path, '/') + 1)).$to;
    }

    // null schedules one more independently gated and pinned request.
    public function finish(int $code, int $error): ?array {
        if ($error !== CURLE_OK && !($error === CURLE_WRITE_ERROR && $this->stopped)) {
            return result('uncertain', 0, $error === CURLE_OPERATION_TIMEDOUT ? '检查超时' : '网络连接或证书校验失败');
        }
        if (in_array($code, [301,302,303,307,308], true)) {
            if ($this->location === '' || ++$this->hops > 3) return result('uncertain', $code, '重定向异常');
            $this->url = $this->redirect();
            return null;
        }
        if ($code === 404 || $code === 410) return result('missing', $code, '下载文件不存在');
        // Some download URLs permit GET but reject HEAD. Verify the file prefix
        // once, through the same per-hop gate and deadline, before reporting 403.
        if ($code === 403 && !$this->range) {
            $this->range = true;
            return null;
        }
        if ($code === 401 || $code === 403) return result('uncertain', $code, '下载站限制访问');
        if ($code === 429) return result('uncertain', $code, '下载站限制请求频率');
        if ($this->range) {
            if (($code === 200 || $code === 206) && $this->prefix === "PK\x03\x04") {
                return result('ok', $code, '可读取压缩包文件头');
            }
        } elseif (in_array($code, [200,206,405,501], true)) {
            $binary = in_array($this->type, ['application/octet-stream','binary/octet-stream','application/zip',
                'application/x-zip-compressed','application/x-itunes-ipa','application/ipa','application/x-ipa'], true);
            if ($code === 200 && $this->length >= 4 && ($binary || ($this->type === '' && $this->attachment))) {
                return result('ok', $code, '下载文件可访问');
            }
            $this->range = true;
            return null;
        }
        return result('uncertain', $code, '未能确认下载文件可用');
    }
}

function release($multi, $ch): void {
    curl_multi_remove_handle($multi, $ch);
    if (PHP_VERSION_ID < 80000) curl_close($ch);
}

function run(array $urls, int $seconds, int $concurrency, callable $allowed): array {
    if (!$urls) return [];
    $until = now() + 25;
    $seconds = max(1, min(25, $seconds));
    $concurrency = max(1, min(3, $concurrency));
    $queue = $active = $results = $cache = [];
    foreach (array_slice($urls, 0, 30, true) as $id => $url) $queue[$id] = new Probe($url);
    $multi = function_exists('curl_multi_init') ? curl_multi_init() : false;
    $timeout = result('uncertain', 0, '检查超时');
    try {
        while (($queue || $active) && now() < $until) {
            while ($queue && count($active) < $concurrency && now() < $until) {
                $id = array_key_first($queue);
                $probe = $queue[$id];
                unset($queue[$id]);
                $probe->deadline = $probe->deadline ?? min($until, now() + $seconds);
                if (!$allowed($id, $probe->url)) continue;
                if (!$multi) {
                    $results[$id] = result('uncertain', 0, '缺少 cURL 并发检查支持');
                    continue;
                }
                try {
                    $host = \xgpFeedHost($probe->url);
                } catch (\RuntimeException $e) {
                    $results[$id] = result('uncertain', 0, '仅检查公网 HTTPS 下载地址');
                    continue;
                }
                $target = effectiveUrl($probe->url);
                if ($target !== $probe->url && !$allowed($id, $target)) continue;
                $probe->url = $target;
                if (now() >= $probe->deadline) { $results[$id] = $timeout; continue; }
                $ip = resolve($host, $cache);
                $ms = (int)(($probe->deadline - now()) * 1000);
                if ($ms < 1) { $results[$id] = $timeout; continue; }
                if ($ip === '') {
                    $results[$id] = result('uncertain', 0, '未能解析到安全的公网地址');
                    continue;
                }
                if (!$allowed($id, $probe->url)) continue; // settings may have changed during DNS
                $ch = curl_init($probe->url);
                if (!$ch || !curl_setopt_array($ch, $probe->options($id, $host, $ip, $ms))
                    || curl_multi_add_handle($multi, $ch) !== CURLM_OK) {
                    if ($ch && PHP_VERSION_ID < 80000) curl_close($ch);
                    $results[$id] = result('uncertain', 0, '无法建立安全连接');
                    continue;
                }
                $active[$id] = [$probe, $ch];
            }
            // Synchronous system DNS for a new host may have used up the time
            // remaining on an earlier request. Never start it after expiry.
            foreach ($active as $id => [$probe, $ch]) {
                if (now() < $probe->deadline) continue;
                release($multi, $ch);
                unset($active[$id]);
                $results[$id] = $timeout;
            }
            if (!$active) continue;
            $status = curl_multi_exec($multi, $running);
            if ($status === CURLM_CALL_MULTI_PERFORM) continue;
            if ($status !== CURLM_OK) break;
            while ($info = curl_multi_info_read($multi)) {
                $ch = $info['handle'];
                $id = (int)curl_getinfo($ch, CURLINFO_PRIVATE);
                $probe = $active[$id][0];
                $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
                release($multi, $ch);
                unset($active[$id]);
                $answer = $probe->finish($code, $info['result']);
                if ($answer === null) $queue = [$id => $probe] + $queue;
                else $results[$id] = $answer;
            }
            if ($active && (!$queue || count($active) === $concurrency)) {
                $wait = min(0.2, $until - now());
                if ($wait > 0 && curl_multi_select($multi, $wait) === -1) usleep(10000);
            }
        }
        foreach ($active as $id => $_) {
            $results[$id] = now() >= $until ? $timeout : result('uncertain', 0, '并发检查失败');
        }
    } finally {
        foreach ($active as [, $ch]) release($multi, $ch);
        if ($multi && PHP_VERSION_ID < 80000) curl_multi_close($multi);
    }
    return $results;
}
}
