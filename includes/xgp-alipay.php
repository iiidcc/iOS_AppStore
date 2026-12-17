<?php
declare(strict_types=1);

/**
 * Keep the exact signed JSON bytes and reject duplicate keys. For bill responses
 * keep number tokens as decimal strings too: json_decode rounds bare decimals.
 */
final class XgpAlipayResponse
{
    private int $pos = 0;
    private int $values = 0;
    private array $offsets = [];

    public function __construct(private string $text, private bool $decimalStrings) {}

    private static function check(bool $ok): void
    {
        if (!$ok) throw new RuntimeException('支付宝响应结构不正确。');
    }

    private function peek(): string
    {
        $this->pos += strspn($this->text, " \t\n\r", $this->pos);
        return $this->text[$this->pos] ?? '';
    }

    private function quoted(): string
    {
        $start = $this->pos;
        self::check(($this->text[$start] ?? '') === '"');
        ++$this->pos;
        while (true) {
            $this->pos += strcspn($this->text, "\"\\", $this->pos);
            self::check(isset($this->text[$this->pos]));
            if ($this->text[$this->pos++] === '"') break;
            self::check(isset($this->text[$this->pos]));
            ++$this->pos; // escaped character
        }
        $value = json_decode(substr($this->text, $start, $this->pos - $start));
        self::check(is_string($value));
        return $value;
    }

    private function value(int $depth): mixed
    {
        self::check($depth <= 32 && ++$this->values <= 100000);
        $char = $this->peek();
        if ($char === '"') return $this->quoted();
        if ($char !== '{' && $char !== '[') {
            $length = strcspn($this->text, " \t\n\r,]}", $this->pos);
            self::check($length > 0 && $length <= 128);
            $token = substr($this->text, $this->pos, $length);
            $this->pos += $length;
            if ($this->decimalStrings && preg_match('/\A-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?\z/', $token)) {
                return $token;
            }
            $value = json_decode($token, false, 2, JSON_BIGINT_AS_STRING);
            self::check(json_last_error() === JSON_ERROR_NONE);
            return $value;
        }
        ++$this->pos;
        $object = $char === '{';
        $end = $object ? '}' : ']';
        $items = [];
        if ($this->peek() !== $end) {
            while (true) {
                if ($object) {
                    $name = $this->quoted();
                    self::check(!str_contains($name, "\0") && !array_key_exists($name, $items) && $this->peek() === ':');
                    ++$this->pos;
                    $this->peek();
                    $start = $this->pos;
                    $items[$name] = $this->value($depth + 1);
                    if ($depth === 0) $this->offsets[$name] = [$start, $this->pos - $start];
                } else {
                    $items[] = $this->value($depth + 1);
                }
                if ($this->peek() === $end) break;
                self::check($this->peek() === ',');
                ++$this->pos;
                $this->peek();
            }
        }
        ++$this->pos;
        return $object ? (object)$items : $items;
    }

    public function read(string $name): array
    {
        if (str_starts_with($this->text, "\xEF\xBB\xBF")) $this->pos = 3;
        $root = $this->value(0);
        self::check($root instanceof stdClass && $this->peek() === '' && !property_exists($root, 'error_response')
            && ($root->$name ?? null) instanceof stdClass);
        return [(array)$root->$name, substr($this->text, ...$this->offsets[$name]),
            $root->sign ?? null, $root->alipay_cert_sn ?? null];
    }
}

/**
 * Direct Alipay Open API v2, merchant mode (no ISV delegation).
 * Protocol reference: github.com/alipay/alipay-sdk-php-all/tree/master/v2/aop
 * All amounts passed to this class are integer fen from the stored order.
 */
final class XgpAlipay
{
    private const BILL_PAGE_SIZE = 1000;
    private const BILL_MAX_PAGES = 5;
    private const BILL_TIME = 'Y-m-d H:i:s';
    private string $appId;
    private string $sellerId;
    private string $gateway;
    private OpenSSLAsymmetricKey $signingKey;
    private OpenSSLAsymmetricKey $verifyKey;
    private array $serials = [];
    private ?string $alipaySn = null;
    private ?Closure $transport;

    /** Optional in-memory transport for offline tests only. Construction never calls the network. */
    public function __construct(#[\SensitiveParameter] array $config, ?callable $transport = null)
    {
        if (!extension_loaded('openssl') || (!extension_loaded('curl') && !$transport)) {
            throw new InvalidArgumentException('支付宝接口需要启用 PHP OpenSSL 和 cURL 扩展。');
        }
        $this->transport = $transport === null ? null : Closure::fromCallable($transport);
        $this->gateway = match ($config['env'] ?? '') {
            'production' => 'https://openapi.alipay.com/gateway.do',
            'sandbox' => 'https://openapi-sandbox.dl.alipaydev.com/gateway.do',
            default => throw new InvalidArgumentException('请选择支付宝支付环境。'),
        };
        if (!self::validId($config['app_id'] ?? null)) {
            throw new InvalidArgumentException('应用 APPID 应为 16 位数字。');
        }
        $sellerId = array_key_exists('seller_id', $config) ? $config['seller_id'] : '';
        if ($sellerId !== '' && !self::validId($sellerId)) {
            throw new InvalidArgumentException('商户 PID 可留空，填写时应为 16 位数字。');
        }
        $this->appId = $config['app_id'];
        $this->sellerId = $sellerId;
        $this->signingKey = self::loadKey($config['private_key'] ?? '', true);
        $mode = $config['mode'] ?? 'key';
        if ($mode === 'key') {
            $this->verifyKey = self::loadKey($config['public_key'] ?? '', false);
        } elseif ($mode === 'cert') {
            $this->configureCertificates($config);
        } else {
            throw new InvalidArgumentException('请选择支付宝接口加签方式。');
        }
        if (openssl_pkey_get_details($this->signingKey)['key'] === openssl_pkey_get_details($this->verifyKey)['key']) {
            throw new InvalidArgumentException('请使用支付宝公钥或其证书，不能用应用自身公钥验签。');
        }
    }

    private static function validId(mixed $id): bool
    {
        return is_string($id) && preg_match('/\A[0-9]{16}\z/', $id) === 1;
    }

    // Direct API responses can omit merchant fields; signed notifications must include both.
    private function verifyMerchant(array $data, bool $notify): void
    {
        if (($notify || array_key_exists('app_id', $data)) && ($data['app_id'] ?? null) !== $this->appId) {
            throw new RuntimeException('支付宝应用不一致。');
        }
        if ($notify || array_key_exists('seller_id', $data)) {
            $seller = $data['seller_id'] ?? null;
            if (!self::validId($seller) || ($this->sellerId !== '' && $seller !== $this->sellerId)) {
                throw new RuntimeException('支付宝收款商户缺失或不一致。');
            }
        }
    }

    private static function loadKey(#[\SensitiveParameter] mixed $text, bool $private): OpenSSLAsymmetricKey
    {
        $message = $private ? '请检查应用私钥，需使用未加密的 RSA 私钥。' : '请检查支付宝 RSA 公钥。';
        if (!is_string($text) || strlen($text) > 32768) throw new InvalidArgumentException($message);
        $text = trim($text);
        // Accept raw Base64 or PEM bodies only. Never pass a path/URI to OpenSSL.
        $labels = $private ? ['PRIVATE KEY', 'RSA PRIVATE KEY'] : ['PUBLIC KEY', 'RSA PUBLIC KEY'];
        foreach ($labels as $label) {
            if (preg_match('~\A-----BEGIN '.$label.'-----\s*([A-Za-z0-9+/=\s]+)-----END '.$label.'-----\z~', $text, $m)) {
                $text = $m[1];
                break;
            }
        }
        $der = base64_decode($text, true);
        if ($der !== false && $der !== '') {
            foreach ($labels as $label) {
                $pem = "-----BEGIN $label-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END $label-----\n";
                $key = $private ? @openssl_pkey_get_private($pem) : @openssl_pkey_get_public($pem);
                if ($key && self::validRsa($key)) return $key;
            }
        }
        throw new InvalidArgumentException($message);
    }

    private static function validRsa(OpenSSLAsymmetricKey $key): bool
    {
        $details = openssl_pkey_get_details($key);
        return $details && $details['type'] === OPENSSL_KEYTYPE_RSA && $details['bits'] >= 2048;
    }

    /** Read all PEM blocks: an Alipay RSA certificate can include intermediates. */
    private static function certificates(mixed $pem, string $label): array
    {
        $error = new InvalidArgumentException('请检查' . $label . '内容，需要完整的 PEM 证书。');
        if (!is_string($pem) || strlen($pem) > 262144) throw $error;
        $pem = trim(preg_replace('/^\xEF\xBB\xBF/', '', $pem));
        $pattern = '~-----BEGIN CERTIFICATE-----[A-Za-z0-9+/=\s]+-----END CERTIFICATE-----~';
        if (!preg_match_all($pattern, $pem, $parts) || count($parts[0]) > 32 || trim(preg_replace($pattern, '', $pem)) !== '') {
            throw $error;
        }
        $list = [];
        foreach ($parts[0] as $block) {
            $cert = @openssl_x509_read($block);
            $data = $cert ? @openssl_x509_parse($cert) : false;
            if (!$data || empty($data['issuer']) || !isset($data['serialNumber'])) throw $error;
            $list[] = ['cert' => $cert, 'data' => $data, 'sn' => self::serial($data)];
        }
        return $list;
    }

    // Alipay defines the certificate identifier as MD5(issuer DN + decimal serial),
    // not as a certificate fingerprint. Convert large OpenSSL hex serials without BCMath.
    private static function serial(array $data): string
    {
        $issuer = [];
        foreach (array_reverse($data['issuer']) as $name => $value) {
            foreach ((array)$value as $item) $issuer[] = $name . '=' . $item;
        }
        $number = (string)$data['serialNumber'];
        if (str_starts_with(strtolower($number), '0x')) {
            $hex = substr($number, 2);
            $number = '0';
            foreach (str_split($hex) as $nibble) {
                $carry = hexdec($nibble);
                for ($i = strlen($number) - 1; $i >= 0; $i--) {
                    $carry += 16 * (int)$number[$i];
                    $number[$i] = (string)($carry % 10);
                    $carry = intdiv($carry, 10);
                }
                if ($carry) $number = $carry . $number;
            }
        }
        return md5(implode(',', $issuer) . $number);
    }

    private static function current(array $data): bool
    {
        $now = time();
        return isset($data['validFrom_time_t'], $data['validTo_time_t'])
            && $data['validFrom_time_t'] <= $now && $now < $data['validTo_time_t'];
    }

    /** Follow verified issuer signatures only; trust anchors come from the configured bundle. */
    private static function trusted(array $leaf, array $roots, array $chain): bool
    {
        foreach ([$roots, $chain] as $group => $issuers) {
            foreach ($issuers as $index => $ca) {
                $info = $ca['data'];
                if ($leaf['data']['issuer'] != $info['subject'] || !self::current($info)
                    || !str_contains($info['extensions']['basicConstraints'] ?? '', 'CA:TRUE')) continue;
                $key = @openssl_pkey_get_public($ca['cert']);
                if (!$key || @openssl_x509_verify($leaf['cert'], $key) !== 1) continue;
                if ($group === 0) return true;
                unset($chain[$index]);
                if (self::trusted($ca, $roots, $chain)) return true;
            }
        }
        return false;
    }

    private function configureCertificates(#[\SensitiveParameter] array $config): void
    {
        $app = self::certificates($config['app_cert'] ?? '', '应用公钥证书')[0];
        $chain = self::certificates($config['alipay_cert'] ?? '', '支付宝公钥证书');
        $alipay = array_shift($chain);
        $roots = self::certificates($config['root_cert'] ?? '', '支付宝根证书');
        if (!self::current($app['data']) || !self::current($alipay['data'])) {
            throw new InvalidArgumentException('应用或支付宝公钥证书不在有效期内。');
        }
        if (!openssl_x509_check_private_key($app['cert'], $this->signingKey)) {
            throw new InvalidArgumentException('应用公钥证书和应用私钥不匹配。');
        }
        $key = @openssl_pkey_get_public($alipay['cert']);
        if (!$key || !self::validRsa($key) || count($chain) > 6 || !self::trusted($alipay, $roots, $chain)) {
            throw new InvalidArgumentException('请核对支付宝 RSA2 公钥证书、完整证书链及根证书。');
        }
        $rootSns = [];
        foreach ($roots as $root) {
            if (in_array($root['data']['signatureTypeLN'] ?? '', ['sha1WithRSAEncryption', 'sha256WithRSAEncryption'], true)) {
                $rootSns[] = $root['sn'];
            }
        }
        if (!$rootSns) throw new InvalidArgumentException('支付宝根证书缺少 RSA 证书。');
        $this->serials = ['app_cert_sn' => $app['sn'], 'alipay_root_cert_sn' => implode('_', $rootSns)];
        $this->verifyKey = $key;
        $this->alipaySn = $alipay['sn'];
    }

    private static function validateOrder(string $number, int $cents): void
    {
        if (!preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $number) || $cents < 1 || $cents > 10000000000) {
            throw new InvalidArgumentException('订单号或金额不正确。');
        }
    }

    private static function canonical(array $fields): string
    {
        ksort($fields, SORT_STRING);
        $parts = [];
        foreach ($fields as $name => $value) {
            if (!is_string($value) || !is_string($name) || !preg_match('/\A[a-zA-Z0-9_]+\z/', $name)) {
                throw new RuntimeException('支付参数格式错误。');
            }
            $parts[] = $name . '=' . $value;
        }
        return implode('&', $parts);
    }

    private function verify(string $message, mixed $encoded, mixed $serial): void
    {
        if ($serial !== null && $serial !== $this->alipaySn) {
            throw new RuntimeException('支付宝证书序列号不一致，请检查平台证书是否更新。');
        }
        $bytes = is_string($encoded) ? base64_decode($encoded, true) : false;
        if (!$bytes || @openssl_verify($message, $bytes, $this->verifyKey, OPENSSL_ALGO_SHA256) !== 1) {
            throw new RuntimeException('支付宝签名验证未通过。');
        }
    }

    private function http(array $fields): string
    {
        // A complete ledger page can contain 1,000 entries, much larger than a trade.
        $limit = $fields['method'] === 'alipay.data.bill.accountlog.query' ? 8388608 : 262144;
        if ($this->transport !== null) {
            $body = ($this->transport)($this->gateway, $fields);
            if (strlen($body) > $limit) throw new RuntimeException('支付宝响应过大。');
            return $body;
        }
        $curl = curl_init($this->gateway);
        $body = '';
        if (!$curl || !curl_setopt_array($curl, [
            CURLOPT_POST => true, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_TIMEOUT => 12,
            CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded; charset=UTF-8'],
            CURLOPT_POSTFIELDS => http_build_query($fields, '', '&', PHP_QUERY_RFC3986),
            CURLOPT_WRITEFUNCTION => static function ($ch, $chunk) use (&$body, $limit): int {
                if (strlen($body) + strlen($chunk) > $limit) return 0;
                $body .= $chunk;
                return strlen($chunk);
            },
        ]) || curl_exec($curl) === false || curl_getinfo($curl, CURLINFO_HTTP_CODE) !== 200) {
            throw new RuntimeException('支付网关暂时不可用，请稍后查单。');
        }
        return $body;
    }

    private function request(string $method, array $business, ?string $notifyUrl = null): array
    {
        $fields = $this->serials + [
            'app_id' => $this->appId, 'method' => $method, 'format' => 'JSON', 'charset' => 'utf-8',
            'sign_type' => 'RSA2', 'version' => '1.0',
            'timestamp' => (new DateTimeImmutable('now', new DateTimeZone('Asia/Shanghai')))->format('Y-m-d H:i:s'),
            'biz_content' => json_encode((object)$business, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ];
        if ($notifyUrl !== null) $fields['notify_url'] = $notifyUrl;
        if (!@openssl_sign(self::canonical($fields), $signature, $this->signingKey, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('支付请求签名失败。');
        }
        $fields['sign'] = base64_encode($signature);
        $bill = str_starts_with($method, 'alipay.data.bill.');
        $name = str_replace('.', '_', $method) . '_response';
        [$result, $bytes, $signature, $serial] = (new XgpAlipayResponse($this->http($fields), $bill))->read($name);
        if ($bill && $serial !== $this->alipaySn) {
            throw new RuntimeException('支付宝账单响应证书序列号与所选证书或模式不一致。');
        }
        $this->verify($bytes, $signature, $serial);
        if (($result['code'] ?? '') !== '10000') {
            // Before a buyer scans, the signed query may legitimately say the trade does not exist yet.
            if ($method === 'alipay.trade.query' && ($result['sub_code'] ?? '') === 'ACQ.TRADE_NOT_EXIST') return [];
            throw new RuntimeException('支付宝未受理请求，请核对应用权限、证书和支付环境。');
        }
        if (!$bill && ($result['out_trade_no'] ?? '') !== $business['out_trade_no']) {
            throw new RuntimeException('支付宝返回的订单号不匹配。');
        }
        $this->verifyMerchant($result, false);
        return $result;
    }

    /** Parse a signed decimal token directly into fen; no floating-point conversion. */
    private static function billCents(mixed $value): int
    {
        if (!is_string($value) || !preg_match('/\A([+-]?)([0-9]{1,16})(?:\.([0-9]{1,2}))?\z/', $value, $m)) {
            throw new RuntimeException('支付宝账单金额格式异常。');
        }
        $digits = ltrim($m[2] . str_pad($m[3] ?? '', 2, '0'), '0') ?: '0';
        $cents = (int)$digits;
        if ((string)$cents !== $digits) throw new RuntimeException('支付宝账单金额超出整数范围。');
        return $m[1] === '-' ? -$cents : $cents;
    }

    /** Only the application's own total balance. Available/frozen amounts are not substitutes. */
    public function balanceCents(): int
    {
        $bill = $this->request('alipay.data.bill.balance.query', []);
        if (!isset($bill['total_amount'])) throw new RuntimeException('支付宝未返回账户总余额。');
        return self::billCents($bill['total_amount']);
    }

    private static function billCount(mixed $value): int
    {
        if (!is_string($value) || !preg_match('/\A[0-9]{1,9}\z/', $value)) {
            throw new RuntimeException('支付宝账单分页信息异常。');
        }
        return (int)$value;
    }

    private static function billText(mixed $value, bool $id = false): string
    {
        if ($value === null) return '';
        if (!is_string($value) || strlen($value) > ($id ? 256 : 2048)
            || preg_match($id ? '/[\p{Cc}\p{Cf}\p{Z}]/u' : '/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $value) !== 0) {
            throw new RuntimeException('支付宝账单明细字段异常。');
        }
        return $value;
    }

    /** Only platform metadata, never the payer-supplied memo, can identify a transfer. */
    private static function incomeKind(stdClass $row): ?string
    {
        $kind = 'other';
        foreach (['type', 'biz_desc', 'bill_source'] as $name) {
            $label = trim(self::billText($row->$name ?? null));
            if (preg_match('/退款|退回|退费|退货|撤销|撤回|冲正|冲销|失败|冻结|解冻|分账|结算|提现|充值|手续费|'
                . 'REFUND|REVERS|CHARGEBACK|CANCEL|FAIL|FREEZE|SETTLE|WITHDRAW|RECHARGE|FEE/i', $label)) return null;
            if (preg_match('/\A(?:(?:个人|好友|支付宝|账户|普通|即时到账)?转[账帐](?:到账|收入|收款|到支付宝(?:账户)?|到[账帐]户)?'
                . '|(?:PERSONAL_|ACCOUNT_)?TRANSFER(?:_IN|_INCOME)?)\z/iu', $label)) $kind = 'transfer';
        }
        // A signed “交易” is useful for diagnosing a QR payment, but is not
        // proof of a transfer. Never promote it just because its price matches.
        if ($kind==='other' && trim(self::billText($row->type ?? null))==='交易') return 'trade';
        return $kind;
    }

    /**
     * Complete signed ledger window [from,to), in Unix seconds. Reject partial
     * and shifting pages rather than attributing a credit from a partial set.
     * @return list<array{log_id:string,amount:int,at:int,memo:string,merchant_no:string,trade_no:string,kind:string}>
     */
    public function incomeSince(int $from, int $to): array
    {
        if ($from < 0 || $to <= $from || $to - $from > 3600 || $to > 253402271999) {
            throw new InvalidArgumentException('支付宝账单查询时段须在 1 秒至 1 小时内。');
        }
        $zone = new DateTimeZone('Asia/Shanghai');
        $clock = new DateTimeImmutable('now', $zone);
        $window = [
            'start_time' => $clock->setTimestamp($from)->format(self::BILL_TIME),
            'end_time' => $clock->setTimestamp($to)->format(self::BILL_TIME),
            'page_size' => (string)self::BILL_PAGE_SIZE,
        ];
        $income = $seen = [];
        $total = $size = null;
        $page = 1;
        do {
            $bill = $this->request('alipay.data.bill.accountlog.query', $window + ['page_no' => (string)$page]);
            $number = self::billCount($bill['page_no'] ?? (string)$page);
            $pageSize = self::billCount($bill['page_size'] ?? $window['page_size']);
            $pageTotal = self::billCount($bill['total_size'] ?? null);
            $size ??= $pageSize;
            $total ??= $pageTotal;
            $rows = $bill['detail_list'] ?? null;
            if ($rows instanceof stdClass) $rows = $rows->account_log_item_result ?? null;
            if ($rows === null && $total === 0) $rows = [];
            $offset = ($page - 1) * $size;
            if ($page !== $number || $size !== $pageSize || $size < 1 || $size > self::BILL_PAGE_SIZE
                || $total !== $pageTotal || $total > $size * self::BILL_MAX_PAGES
                || !is_array($rows) || count($rows) !== min($size, $total - $offset)) {
                throw new RuntimeException('支付宝账单分页不完整、数据有变动或超过查询上限。');
            }
            foreach ($rows as $row) {
                if (!$row instanceof stdClass) throw new RuntimeException('支付宝账单明细结构异常。');
                $id = self::billText($row->account_log_id ?? null, true);
                if ($id !== '') {
                    if (isset($seen[$id])) throw new RuntimeException('支付宝账单存在重复流水号。');
                    $seen[$id] = true;
                }
                $direction = strtoupper(trim(self::billText($row->direction ?? null)));
                if (!in_array($direction, ['收入', 'IN', 'INCOME'], true)
                    || !in_array($row->status ?? 'SUCCESS', ['SUCCESS', 'TRADE_SUCCESS', '成功', '转账成功'], true)
                    || ($row->currency ?? 'CNY') !== 'CNY' || ($row->trans_currency ?? 'CNY') !== 'CNY') continue;
                $kind = self::incomeKind($row);
                if ($kind === null) continue;
                $amount = self::billCents($row->trans_amount ?? null);
                if ($amount <= 0) continue;
                $date = self::billText($row->trans_dt ?? null);
                $time = DateTimeImmutable::createFromFormat('!' . self::BILL_TIME, $date, $zone);
                if (!$time || $time->format(self::BILL_TIME) !== $date || $id === '') {
                    throw new RuntimeException('支付宝入账时间或流水号异常。');
                }
                $at = $time->getTimestamp();
                if ($at < $from || $at >= $to) continue;
                $income[] = [
                    'log_id' => $id, 'amount' => $amount, 'at' => $at,
                    'memo' => self::billText($row->trans_memo ?? null),
                    'merchant_no' => self::billText($row->merchant_order_no ?? null, true),
                    'trade_no' => self::billText($row->alipay_order_no ?? null, true), 'kind' => $kind,
                ];
            }
            unset($rows, $bill);
        } while ($page++ * $size < $total);
        return $income;
    }

    public function precreate(string $number, int $cents, string $subject, string $notifyUrl, int $ttl = 300): string
    {
        self::validateOrder($number, $cents);
        if ($ttl < 60 || $ttl > 1800 || $ttl % 60 !== 0) throw new InvalidArgumentException('支付时限应为 1–30 个整分钟。');
        if (!filter_var($notifyUrl, FILTER_VALIDATE_URL) || parse_url($notifyUrl, PHP_URL_SCHEME) !== 'https'
            || parse_url($notifyUrl, PHP_URL_USER) !== null || parse_url($notifyUrl, PHP_URL_FRAGMENT) !== null
            || str_contains($notifyUrl, '&') || strlen($notifyUrl) > 256) {
            throw new InvalidArgumentException('支付宝异步通知地址必须是固定的 HTTPS 地址。');
        }
        if (trim($subject) === '' || strlen($subject) > 256 || preg_match('/[\x00-\x1f&=]/', $subject)) {
            throw new InvalidArgumentException('请检查订单标题，不能包含换行、& 或 =。');
        }
        $business = [
            'out_trade_no' => $number, 'subject' => $subject,
            'total_amount' => sprintf('%d.%02d', intdiv($cents, 100), $cents % 100),
            'timeout_express' => intdiv($ttl, 60) . 'm',
        ];
        // Omitting seller_id selects the application's contracted account.
        if ($this->sellerId !== '') $business['seller_id'] = $this->sellerId;
        $response = $this->request('alipay.trade.precreate', $business, $notifyUrl);
        $qr = $response['qr_code'] ?? null;
        if (!is_string($qr) || !filter_var($qr, FILTER_VALIDATE_URL) || !str_starts_with($qr, 'https://') || strlen($qr) > 2048) {
            throw new RuntimeException('支付宝未返回有效付款二维码。');
        }
        return $qr;
    }

    /** Query uses the application merchant scope. The API does not always return seller_id. */
    public function query(string $number, int $cents, ?string $notifySeller = null): ?string
    {
        self::validateOrder($number, $cents);
        $data = $this->request('alipay.trade.query', ['out_trade_no' => $number]);
        if ($notifySeller !== null && isset($data['seller_id']) && $data['seller_id'] !== $notifySeller) {
            throw new RuntimeException('支付宝查单与通知的收款商户不一致。');
        }
        return $data ? $this->paidTrade($data, $number, $cents) : null;
    }

    /** Pass the original $_POST, and the order number/amount from the local database. */
    public function verifyNotify(array $post, string $number, int $cents): ?string
    {
        self::validateOrder($number, $cents);
        if (($post['sign_type'] ?? '') !== 'RSA2') throw new RuntimeException('只接受 RSA2 支付通知。');
        $signature = $post['sign'] ?? null;
        unset($post['sign'], $post['sign_type']);
        $this->verify(self::canonical($post), $signature, $post['alipay_cert_sn'] ?? null);
        $this->verifyMerchant($post, true);
        return $this->paidTrade($post, $number, $cents);
    }

    /** Without a pinned PID, confirm the signed notification against this application's own order. */
    public function confirmedNotify(array $post, string $number, int $cents): ?string
    {
        $trade = $this->verifyNotify($post, $number, $cents);
        if ($trade !== null && $this->sellerId === '' && $this->query($number, $cents, $post['seller_id']) !== $trade) {
            // Fail the callback for retry rather than acknowledging a pending or inconsistent trade.
            throw new RuntimeException('支付宝查单未确认通知中的交易。');
        }
        return $trade;
    }

    private function paidTrade(array $data, string $number, int $cents): ?string
    {
        if (($data['out_trade_no'] ?? '') !== $number
            || (isset($data['trans_currency']) && $data['trans_currency'] !== 'CNY')) {
            throw new RuntimeException('订单或币种不一致。');
        }
        $amount = $data['total_amount'] ?? null;
        if (!is_string($amount) || !preg_match('/\A([0-9]{1,9})(?:\.([0-9]{1,2}))?\z/', $amount, $m)
            || (int)$m[1] * 100 + (int)str_pad($m[2] ?? '', 2, '0') !== $cents) {
            throw new RuntimeException('支付金额和订单不一致。');
        }
        if (!in_array($data['trade_status'] ?? '', ['TRADE_SUCCESS', 'TRADE_FINISHED'], true)) return null;
        // A refund message may carry the original successful trade status.
        if (!empty($data['gmt_refund']) || !empty($data['out_biz_no'])
            || (isset($data['refund_fee']) && !preg_match('/\A0(?:\.00?)?\z/', (string)$data['refund_fee']))) return null;
        $trade = $data['trade_no'] ?? null;
        if (!is_string($trade) || !preg_match('/\A[0-9]{1,64}\z/', $trade)) {
            throw new RuntimeException('支付宝交易号无效。');
        }
        return $trade;
    }
}
