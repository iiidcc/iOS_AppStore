<?php
declare(strict_types=1);

final class XgpMailUncertain extends RuntimeException {}

// Single-recipient UTF-8 mail. This module does not store or log mail or credentials.
function xgpSmtpNormalizeEmail(string $email): string
{
    if (preg_match('/[\x00-\x1f\x7f]/', $email)) {
        throw new InvalidArgumentException('邮箱地址不能包含换行或控制字符。');
    }
    $email = strtolower(trim($email));
    if (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)
        || strpbrk($email, '"\\[]') !== false) {
        throw new InvalidArgumentException('请填写一个有效邮箱地址。');
    }
    return $email;
}

function xgpSmtpValidate(#[\SensitiveParameter] array $cfg): array
{
    $limits = ['host'=>253, 'mode'=>8, 'username'=>254, 'sender'=>254, 'sender_name'=>240, 'password'=>1024];
    $clean = [];
    foreach ($limits as $key=>$max) {
        $value = $cfg[$key] ?? '';
        if (!is_string($value) || strlen($value) > $max
            || preg_match('/[\p{Cc}\x{2028}\x{2029}]/u', $value) !== 0) {
            throw new InvalidArgumentException('SMTP 参数格式无效，请检查长度和换行。');
        }
        if ($key !== 'sender_name' && trim($value) === '') {
            throw new InvalidArgumentException('请填写完整的 SMTP 服务器、加密方式、登录账号、发件邮箱及授权码。');
        }
        $clean[$key] = $key === 'password' ? $value : trim($value);
    }
    $host = $clean['host'] = strtolower($clean['host']);
    if (!filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
        || !preg_match('/\.[a-z][a-z0-9-]*[a-z0-9]\z/', $host)
        || preg_match('/\.(?:localhost|local|localdomain|lan|home|internal|corp|arpa|onion|test|invalid|example)\z/', $host)) {
        throw new InvalidArgumentException('请填写公网 SMTP 域名，不要包含协议、端口或路径。');
    }
    $ports = ['ssl'=>[465, 2465, 8465], 'starttls'=>[25, 587, 2525, 2587]];
    $mode = $clean['mode'] = strtolower($clean['mode']);
    $port = $cfg['port'] ?? null;
    if (is_string($port) && preg_match('/\A[0-9]{1,5}\z/', $port)) $port = (int)$port;
    if (!in_array($port, $ports[$mode] ?? [], true)) {
        throw new InvalidArgumentException('请使用 SSL（465、2465、8465）或 STARTTLS（25、587、2525、2587）。');
    }
    $clean['port'] = $port;
    $clean['sender'] = xgpSmtpNormalizeEmail($clean['sender']);
    return $clean;
}

function xgpSmtpPublicIp(string $ip): bool
{
    $flags = defined('FILTER_FLAG_GLOBAL_RANGE') ? FILTER_FLAG_GLOBAL_RANGE
        : FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
    if (!filter_var($ip, FILTER_VALIDATE_IP, $flags)) return false;
    // The PHP 8.0/8.1 flags do not cover shared, multicast, transition and documentation ranges.
    $packed = inet_pton($ip);
    if (strlen($packed) === 4) {
        return ord($packed[0]) < 224 && !preg_match(
            '/\A(?:0\.|10\.|127\.|100\.(?:6[4-9]|[7-9][0-9]|1[01][0-9]|12[0-7])\.|169\.254\.'
            . '|172\.(?:1[6-9]|2[0-9]|3[01])\.|192\.(?:168\.|0\.[02]\.|88\.99\.)|198\.(?:1[89]\.|51\.100\.)'
            . '|203\.0\.113\.|168\.63\.129\.16\z)/', $ip);
    }
    $prefix = bin2hex(substr($packed, 0, 4));
    return preg_match('/\A[23]/', $prefix) === 1
        && !preg_match('/\A(?:20010[01]|20010db8|2002|3fff0)/', $prefix);
}

function xgpSmtpAddresses(string $host): array
{
    if (!function_exists('dns_get_record')) {
        throw new RuntimeException('请在 PHP 中启用 dns_get_record 以解析 SMTP 服务器。');
    }
    $records = @dns_get_record($host . '.', DNS_A | DNS_AAAA);
    $addresses = [];
    foreach ($records ?: [] as $record) {
        $ip = $record['ip'] ?? $record['ipv6'] ?? null;
        if ($ip === null) continue;
        if (!xgpSmtpPublicIp($ip)) throw new RuntimeException('只允许连接公网 SMTP 服务器。');
        $addresses[$ip] = str_contains($ip, ':') ? '[' . $ip . ']' : $ip;
    }
    if (!$addresses) throw new RuntimeException('SMTP 域名解析失败，请检查主机名和服务器网络。');
    return array_values($addresses);
}

function xgpSmtpHeader(string $text, int $firstBytes = 39): string
{
    // RFC 2047: allow 12 bytes for each encoded-word wrapper. "Subject: "
    // leaves 39 input bytes, "From: " 42, and continuation lines allow 45.
    // Count bytes, not characters; never split a UTF-8 character or base64 run.
    if (preg_match('/[\p{Cc}\x{2028}\x{2029}]/u', $text) !== 0) {
        throw new InvalidArgumentException('邮件标题或发件人名称格式无效。');
    }
    $limit = $firstBytes === 42 ? 42 : 39;
    $words = [];
    $length = strlen($text);
    for ($start = 0; $start < $length; $start = $end) {
        $end = min($length, $start + $limit);
        while ($end < $length && (ord($text[$end]) & 0xc0) === 0x80) --$end;
        $words[] = '=?UTF-8?B?' . base64_encode(substr($text, $start, $end - $start)) . '?=';
        $limit = 45;
    }
    return implode("\r\n ", $words);
}

function xgpSmtpMessage(#[\SensitiveParameter] array $cfg, string $recipient, string $subject,
    #[\SensitiveParameter] string $body, #[\SensitiveParameter] ?string $html = null): string
{
    $recipient = xgpSmtpNormalizeEmail($recipient);
    $from = xgpSmtpNormalizeEmail($cfg['sender'] ?? '');
    $name = $cfg['sender_name'] ?? '';
    if (!is_string($name) || strlen($name) > 240 || preg_match('/[\p{Cc}\x{2028}\x{2029}]/u', $name) !== 0) {
        throw new InvalidArgumentException('请检查发件人名称的长度及字符。');
    }
    if (trim($subject) === '' || strlen($subject) > 2048 || preg_match('/[\p{Cc}\x{2028}\x{2029}]/u', $subject) !== 0) {
        throw new InvalidArgumentException('邮件主题不能为空、过长或包含换行。');
    }
    if (trim($body) === '' || strlen($body) > 262144 || str_contains($body, "\0") || !preg_match('//u', $body)) {
        throw new InvalidArgumentException('请使用有效的 UTF-8 邮件正文，最多 256 KB。');
    }
    if ($html !== null && $html !== '' && (strlen($html) > 262144 || trim($html) === ''
        || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f-\x9f]/u', $html) !== 0)) {
        throw new InvalidArgumentException('请使用有效的 UTF-8 HTML 正文，最多 256 KB。');
    }
    $domain = explode('@', $from, 2)[1];
    $fromHeader = 'From: ';
    if ($name !== '') {
        $fromHeader .= xgpSmtpHeader($name, 42);
        $lastBreak = strrpos($fromHeader, "\n");
        $lineLength = strlen($fromHeader) - ($lastBreak === false ? 0 : $lastBreak + 1);
        $fromHeader .= $lineLength + strlen($from) + 3 > 76 ? "\r\n " : ' ';
    }
    $headers = implode("\r\n", [
        'Date: ' . gmdate('D, d M Y H:i:s +0000'),
        'Message-ID: <' . bin2hex(random_bytes(16)) . '@' . $domain . '>',
        $fromHeader . '<' . $from . '>',
        'To: <' . $recipient . '>',
        'Subject: ' . xgpSmtpHeader($subject),
        'MIME-Version: 1.0',
    ]) . "\r\n";
    $part = static function (string $type, #[\SensitiveParameter] string $content): string {
        $content = str_replace(["\r\n", "\r", "\n"], ["\n", "\n", "\r\n"], $content);
        return 'Content-Type: text/' . $type . "; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($content), 76, "\r\n");
    };
    if ($html === null || $html === '') return $headers . $part('plain', $body);
    $boundary = '=_xgp_' . bin2hex(random_bytes(16));
    return $headers . "Content-Type: multipart/alternative;\r\n boundary=\"" . $boundary . "\"\r\n\r\n"
        . '--' . $boundary . "\r\n" . $part('plain', $body)
        . '--' . $boundary . "\r\n" . $part('html', $html)
        . '--' . $boundary . "--\r\n";
}

function xgpSmtpSend(#[\SensitiveParameter] array $cfg, string $recipient, string $subject,
    #[\SensitiveParameter] string $body, #[\SensitiveParameter] ?string $html = null): void
{
    $cfg = xgpSmtpValidate($cfg);
    $recipient = xgpSmtpNormalizeEmail($recipient);
    $message = xgpSmtpMessage($cfg, $recipient, $subject, $body, $html);
    if (!extension_loaded('openssl') || !function_exists('stream_socket_client')
        || !function_exists('stream_socket_enable_crypto') || !function_exists('stream_set_timeout')) {
        throw new RuntimeException('请启用 PHP OpenSSL 扩展及加密套接字相关函数。');
    }
    $from = $cfg['sender'];
    $domain = explode('@', $from, 2)[1];
    $deadline = microtime(true) + 25;
    $tls = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
    if (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT')) $tls |= STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
    $context = stream_context_create(['ssl'=>[
        'verify_peer'=>true, 'verify_peer_name'=>true, 'allow_self_signed'=>false,
        'peer_name'=>$cfg['host'], 'SNI_enabled'=>true, 'disable_compression'=>true,
    ]]);
    $stream = false;
    try {
        // Resolve once and connect to a validated numeric endpoint. SNI and peer verification
        // must still use the configured host, not the pinned address.
        foreach (array_slice(xgpSmtpAddresses($cfg['host']), 0, 3) as $address) {
            $timeout = min(4.0, $deadline - microtime(true));
            if ($timeout <= 0) break;
            $stream = @stream_socket_client('tcp://' . $address . ':' . $cfg['port'], $errno, $error,
                $timeout, STREAM_CLIENT_CONNECT, $context);
            if ($stream) break;
        }
        if (!$stream) throw new RuntimeException('SMTP 连接失败，请检查服务器、端口和出站网络。');
        $limit = static function () use ($stream, $deadline): void {
            $left = (int)(min(8.0, $deadline - microtime(true)) * 1000000);
            if ($left <= 0 || !@stream_set_timeout($stream, intdiv($left, 1000000), $left % 1000000)) {
                throw new RuntimeException('SMTP 连接已超时，请查看收件箱后重试。');
            }
        };
        $secure = static function () use ($stream, $tls, $limit): void {
            $limit();
            if (@stream_socket_enable_crypto($stream, true, $tls) !== true) {
                throw new RuntimeException('SMTP 加密握手或证书校验失败，请核对域名、端口和 CA 证书。');
            }
        };
        // Only local, fixed error messages are exposed. Never echo a server's reply or a command.
        $exchange = static function (#[\SensitiveParameter] ?string $command, array $expected,
            string $failure) use ($stream, $limit): string {
            if ($command !== null) {
                $data = $command . "\r\n";
                for ($n = 0; $n < strlen($data); $n += $written) {
                    $limit();
                    $written = @fwrite($stream, substr($data, $n));
                    if (!$written) throw new RuntimeException('SMTP 连接中断，请查看收件箱后重试。');
                }
            }
            $reply = '';
            $code = null;
            for ($i = 0; $i < 64; $i++) {
                $limit();
                $line = @fgets($stream, 2049);
                if (!$line || !preg_match('/\A([0-9]{3})(?:([- ])[^\r\n]*)?\r\n\z/', $line, $match)) {
                    throw new RuntimeException('SMTP 响应超时、中断或格式异常，请核对服务器设置。');
                }
                $code ??= (int)$match[1];
                if ($code !== (int)$match[1] || !in_array($code, $expected, true)) throw new RuntimeException($failure);
                $reply .= substr($line, 4);
                if (($match[2] ?? '') !== '-') return $reply;
            }
            throw new RuntimeException('SMTP 服务器响应过长。');
        };
        if ($cfg['mode'] === 'ssl') $secure();
        $exchange(null, [220], 'SMTP 服务器暂时不可用。');
        $ehlo = 'EHLO ' . $domain;
        $caps = $exchange($ehlo, [250], 'SMTP 握手失败。');
        if ($cfg['mode'] === 'starttls') {
            if (!preg_match('/^STARTTLS[ \t]*\r?$/im', $caps)) throw new RuntimeException('服务器不支持 STARTTLS。');
            $exchange('STARTTLS', [220], '服务器拒绝启用 STARTTLS。');
            $secure();
            $caps = $exchange($ehlo, [250], 'SMTP 加密握手失败。');
        }
        $authError = 'SMTP 登录失败，请检查账号、授权码和邮箱的 SMTP 开关。';
        if (preg_match('/^AUTH[ =][^\r\n]*\bLOGIN\b/im', $caps)) {
            $exchange('AUTH LOGIN', [334], $authError);
            $exchange(base64_encode($cfg['username']), [334], $authError);
            $exchange(base64_encode($cfg['password']), [235], $authError);
        } elseif (preg_match('/^AUTH[ =][^\r\n]*\bPLAIN\b/im', $caps)) {
            $exchange('AUTH PLAIN ' . base64_encode("\0" . $cfg['username'] . "\0" . $cfg['password']), [235], $authError);
        } else {
            throw new RuntimeException('SMTP 服务器未提供 LOGIN 或 PLAIN 认证。');
        }
        $exchange('MAIL FROM:<' . $from . '>', [250], 'SMTP 服务器拒绝发件地址，请核对发件邮箱。');
        $exchange('RCPT TO:<' . $recipient . '>', [250,251,252], 'SMTP 服务器拒绝收件地址，请核对邮箱。');
        $exchange('DATA', [354], 'SMTP 服务器未接受邮件发送请求。');
        // MIME parts are base64; both single- and multipart messages already end in CRLF.
        try {
            $exchange($message . '.', [250], 'SMTP 服务器未确认接收邮件。');
        } catch (Throwable $e) {
            throw new XgpMailUncertain('SMTP 投递结果未确认，请查看收件箱。');
        }
        // DATA was accepted; a broken connection during QUIT must not trigger another send.
        @fwrite($stream, "QUIT\r\n");
    } finally {
        if (is_resource($stream)) @fclose($stream);
    }
}
