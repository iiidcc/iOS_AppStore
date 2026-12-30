<?php
declare(strict_types=1);

// OPCPay duration packages only. No API keys, raw replies or checkout URLs in diagnostics.
function xgpOpcKey(#[\SensitiveParameter] string $key): string
{
    $key = preg_replace('/\ABearer(?: +|\z)/i', '', trim($key, " \t\r\n"));
    if (!is_string($key) || !preg_match('/\A[!-~]{1,4096}\z/', $key)) {
        throw new InvalidArgumentException('请填写完整的一人付项目 API Key，不能包含空格或换行。');
    }
    return $key;
}

// A fixed classification only. Never persist raw platform errors, URLs or credentials.
final class XgpOpcFault extends InvalidArgumentException {
    public string $diagnostic;
    public function __construct(string $message,int $status,string $diagnostic) {
        $this->diagnostic=$diagnostic;
        parent::__construct($message,$status);
    }
}

function xgpOpcRequest(#[\SensitiveParameter] string $key, string $path, ?array $body = null): array
{
    $key = xgpOpcKey($key);
    $fields = [
        'product'=>null, 'capabilities'=>null,
        'purchase'=>['user_id', 'idempotency_key', 'sku_id'],
        'purchase/query'=>['user_id', 'idempotency_key'],
        'transactions/query'=>['user_id', 'idempotency_key'],
        'access'=>['user_id', 'amount'],
    ];
    if (!array_key_exists($path, $fields) || ($body === null) !== ($fields[$path] === null)) {
        throw new InvalidArgumentException('不支持此一人付接口或请求方式。');
    }
    $json = null;
    if ($body !== null) {
        if ($path === 'access' && !array_key_exists('amount', $body)) $body['amount'] = 1;
        if (count($body) !== count($fields[$path])) throw new InvalidArgumentException('一人付请求参数不完整或多余。');
        foreach ($fields[$path] as $field) {
            $value = $body[$field] ?? null;
            if ($field === 'amount' ? $value !== 1 : !xgpOpcIdentifier($value)) {
                throw new InvalidArgumentException('一人付请求参数格式无效。');
            }
        }
        $json = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) throw new InvalidArgumentException('一人付请求格式无效。');
    }
    $errno=0;
    if (!function_exists('curl_init') || !function_exists('curl_exec')
        || !function_exists('curl_setopt_array') || !function_exists('curl_getinfo')) {
        throw new InvalidArgumentException('使用一人付需要启用 PHP cURL 扩展。');
    }
    $raw = '';
    $tooLarge = false;
    try {
        $ch = curl_init('https://ai6666.com/opcpay/api/pay/v1/' . $path);
        $opts = [
            CURLOPT_FOLLOWLOCATION=>false, CURLOPT_MAXREDIRS=>0, CURLOPT_PROXY=>'',
            CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2,
            CURLOPT_SSLVERSION=>CURL_SSLVERSION_TLSv1_2,
            CURLOPT_CONNECTTIMEOUT=>5, CURLOPT_TIMEOUT=>12, CURLOPT_NOSIGNAL=>true,
            CURLOPT_HTTPHEADER=>['Authorization: Bearer ' . $key, 'Accept: application/json', 'Content-Type: application/json'],
            CURLOPT_USERAGENT=>'ios-source-manager/OPCPay',
            CURLOPT_RETURNTRANSFER=>true,
            CURLOPT_WRITEFUNCTION=>static function ($handle, string $chunk) use (&$raw, &$tooLarge): int {
                if (strlen($raw) + strlen($chunk) > 524288) {
                    $tooLarge = true;
                    return 0;
                }
                $raw .= $chunk;
                return strlen($chunk);
            },
        ];
        if (defined('CURLOPT_PROTOCOLS_STR')) $opts[CURLOPT_PROTOCOLS_STR] = 'https';
        else $opts[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
        if ($json !== null) {
            $opts[CURLOPT_POST] = true;
            $opts[CURLOPT_POSTFIELDS] = $json;
        }
        // Do not follow redirects or retry a possibly accepted purchase.
        $ok = $ch !== false && @curl_setopt_array($ch, $opts) && @curl_exec($ch) !== false;
        if (!$ok && $ch!==false && function_exists('curl_errno')) $errno=curl_errno($ch);
        $http = $ok ? (int)curl_getinfo($ch, CURLINFO_HTTP_CODE) : 0;
    } catch (Throwable $e) {
        $http = 0;
    } finally {
        unset($ch, $opts);
    }
    if ($tooLarge) throw new XgpOpcFault('一人付响应过大，无法确认结果。',0,'响应超过大小限制');
    if ($http < 200 || $http >= 300) {
        $reason = match ($http) {
            0 => '连接超时或加密连接失败，尚未确认结果',
            400 => '请求参数未被接受',
            401 => '项目 API Key 未通过验证',
            403 => '项目受限或无权调用该接口',
            404 => '暂未找到对应记录或接口',
            409 => '订单或项目状态冲突',
            429 => '请求过于频繁，请稍后再试',
            501 => '接口尚未开放',
            default => '平台未确认本次操作',
        };
        $diagnostic=$http ? "HTTP $http · ".$reason : match ($errno) {
            6=>'域名解析失败',7=>'无法建立连接',28=>'连接或读取超时',
            35,51,60,77=>'TLS 握手或证书校验失败',52,56=>'连接中断或响应为空',
            default=>'未取得 HTTP 响应'
        };
        throw new XgpOpcFault('一人付：' . $reason . '。', $http,$diagnostic);
    }
    if (str_starts_with($raw, "\xef\xbb\xbf")) $raw = substr($raw, 3);
    $data = json_decode($raw, true, 32, JSON_BIGINT_AS_STRING);
    if (!is_array($data) || !str_starts_with(ltrim($raw), '{') || !empty($data['error_code']) || !empty($data['error'])) {
        throw new XgpOpcFault('一人付响应异常，尚未确认结果。',$http,
            !is_array($data)||!str_starts_with(ltrim($raw),'{')?'响应不是有效的 JSON 对象':'平台返回业务错误');
    }
    return $data;
}

function xgpOpcIdentifier($value): bool
{
    return is_string($value) && preg_match('/\A(?!\s)[^\p{Cc}\p{Zl}\p{Zp}]{1,128}(?<!\s)\z/u', $value) === 1;
}

// The API supplies a calendar period or an exact day count, not a local plan ID.
// Keep calendar bounds and the representative live-test duration in one place.
// Never infer entitlement length from a translated name, SKU or price.
function xgpOpcDuration(array $offer): ?array
{
    $period = $offer['period'] ?? '';
    if (!is_string($period) || !preg_match('/\A[A-Z][A-Z0-9_]{0,39}\z/', $period)) return null;
    $calendar = match ($period) {
        'DAY' => ['日包',1,1,1],
        'WEEK' => ['周包',7,7,7],
        'MONTH' => ['月包',30,28,31],
        'QUARTER' => ['季包',90,89,92],
        'YEAR' => ['年包',365,365,366],
        default => null,
    };
    if (array_key_exists('days', $offer)) {
        $days = $offer['days'];
        if ((!is_int($days) && !is_string($days)) || !preg_match('/\A[1-9][0-9]{0,4}\z/', (string)$days)
            || (int)$days > 36500) return null;
        $days = (int)$days;
        if ($calendar && $period !== 'DAY' && ($days < $calendar[2] || $days > $calendar[3])) return null;
        return ['label'=>$days.' 天包', 'days'=>$days, 'min'=>$days, 'max'=>$days];
    }
    if (!$calendar) return null;
    return ['label'=>$calendar[0], 'days'=>$calendar[1], 'min'=>$calendar[2], 'max'=>$calendar[3]];
}

function xgpOpcPlan(array $raw): ?array
{
    $period = $raw['duration_period'] ?? 'CUSTOM';
    $spec = ['period'=>$period];
    if (array_key_exists('duration_days', $raw) && $raw['duration_days'] !== null) {
        $spec['days'] = $raw['duration_days'];
    }
    $term = xgpOpcDuration($spec);
    $sku = $raw['sku_id'] ?? null;
    $price = $raw['price'] ?? null;
    $version = $raw['price_version'] ?? null;
    if (($raw['billing_mode'] ?? null) !== 'ONE_TIME_DURATION' || ($raw['currency'] ?? null) !== 'CNY'
        || ($raw['entitlement_rule'] ?? null) !== 'FIXED_DURATION' || !$term
        || !xgpOpcIdentifier($sku) || !is_int($version) || $version < 0
        || !is_string($price) || !preg_match('/\A([0-9]{1,12})(?:\.([0-9]{1,2})0*)?\z/', $price, $parts)) {
        return null;
    }
    // Exact decimal to cents. Never accept fractional cents or round a floating-point price.
    $digits = $parts[1] . str_pad($parts[2] ?? '', 2, '0');
    $cents = (int)$digits;
    if ($cents <= 0 || (string)$cents !== ltrim($digits, '0')) return null;
    $name = $raw['display_name'] ?? '';
    $name = is_string($name) ? trim($name) : '';
    if ($name === '' || preg_match('/[\p{Cc}\p{Zl}\p{Zp}]/u', $name) !== 0) $name = $term['label'];
    preg_match('/\A.{1,120}/us', $name, $short);
    // Preserve the serialized shape of existing calendar orders and their quotes.
    $plan = ['sku'=>$sku, 'name'=>$short[0] ?? $term['label'], 'period'=>$period, 'version'=>$version, 'cents'=>$cents];
    if (isset($spec['days'])) $plan['days'] = $term['days'];
    return $plan;
}

function xgpOpcOffers(#[\SensitiveParameter] string $key): array
{
    $product = xgpOpcRequest($key, 'product');
    if (($product['capability_status'] ?? null) !== 'ENABLED') {
        throw new InvalidArgumentException('一人付项目当前不允许新增购买。');
    }
    $info = xgpOpcRequest($key, 'capabilities');
    $flags = $info['capabilities'] ?? null;
    if (($info['provider_configured'] ?? true) !== true || !is_array($flags)
        || ($flags['purchase_entry'] ?? null) !== true || ($flags['transaction_query'] ?? null) !== true
        || ($flags['entitlement_query'] ?? null) !== true) {
        throw new InvalidArgumentException('一人付未确认同时支持购买、逐笔查单和权益查询。');
    }
    $plans = [];
    $options = $product['charging_options'] ?? null;
    foreach (is_array($options) ? $options : [] as $option) {
        $plan = is_array($option) ? xgpOpcPlan($option) : null;
        if (!$plan) continue;
        if (isset($plans[$plan['sku']])) throw new InvalidArgumentException('一人付返回了重复的套餐编号，请核对项目。');
        $plans[$plan['sku']] = $plan;
    }
    if (!$plans) throw new InvalidArgumentException('一人付未返回可识别的人民币固定时长包，请核对项目套餐。');
    return $plans;
}

function xgpOpcLink($link): string
{
    if (!is_string($link) || !preg_match('/\A[!-~]{8,8100}\z/', $link) || str_contains($link, '\\')) return '';
    // Accept only the official Alipay application entry point. Preserve the
    // original bytes, including encoded page parameters. Never build a URL.
    if (preg_match('~\Aalipays://platformapi/startapp\?appId=[0-9]{8,32}(?:&[A-Za-z0-9_-]+=[^&#]*)*\z~D', $link)
        && !preg_match('/%(?![a-fA-F0-9]{2})|%(?:00|0a|0d|5c)|&appId=/i', $link)) return $link;
    // Match the complete ASCII authority; do not accept credentials, arbitrary ports or lookalike suffixes.
    if (!preg_match('~\Ahttps://((?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*'
        . '(?:alipay\.com|alipay\.cn|alipayplus\.com|ai6666\.com))(?::443)?(?:[/?#]|\z)~i', $link, $m)
        || strlen($m[1]) > 253) return '';
    return $link;
}

function xgpOpcImage(string $url): bool
{
    return preg_match('~\Ahttps://mobilecodec\.alipay\.com(?::443)?/show\.htm\?[^#]+\z~iD', $url) === 1;
}

function xgpOpcTime($iso): ?int
{
    if (!is_string($iso) || strlen($iso) > 48
        || !preg_match('/\A(2[01][0-9]{2})-(\d{2})-(\d{2})[T ]([01]\d|2[0-3]):([0-5]\d)'
            . '(?::([0-5]\d)(?:\.[0-9]{1,12})?)?(Z|[+-](?:0\d|1\d|2[0-3]):?[0-5]\d)?\z/i', $iso, $m)
        || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) return null;
    $zone = strtoupper($m[7] ?? '+08:00');
    $zone = $zone === 'Z' ? '+0000' : str_replace(':', '', $zone);
    $offset = ((int)substr($zone, 1, 2) * 60 + (int)substr($zone, 3, 2)) * 60;
    $ts = gmmktime((int)$m[4], (int)$m[5], (int)($m[6] ?? 0), (int)$m[2], (int)$m[3], (int)$m[1]);
    return $ts === false ? null : $ts - ($zone[0] === '-' ? -$offset : $offset);
}

function xgpOpcPurchaseBody(string $uid, string $number, array $sku): array
{
    if (!xgpOpcIdentifier($uid) || !xgpOpcIdentifier($number) || !xgpOpcIdentifier($sku['sku'] ?? null)) {
        throw new InvalidArgumentException('一人付购买用户、订单或套餐编号无效。');
    }
    return ['user_id'=>$uid, 'idempotency_key'=>$number, 'sku_id'=>$sku['sku']];
}
