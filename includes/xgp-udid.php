<?php
declare(strict_types=1);

if (!defined('IN_SYSTEM')) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/xgp-brand.php';

/** Keep labels single-line and XML-safe even on older installations with unrestricted titles. */
function xgpUdidLabels(array $settings, string $host): array
{
    $labels = [];
    foreach (['frontend_title', 'site_title', 'name', 'udid_organization'] as $field) {
        $raw = $settings[$field] ?? '';
        if (!is_string($raw)) continue;
        $clean = preg_replace('/[\p{C}\p{Z}]+/u', ' ', $raw);
        if ($clean !== null && preg_match('/\A.{1,80}/u', trim($clean), $match)) {
            $labels[$field] = rtrim($match[0]);
        }
    }
    $display = xgpBrandSetting($labels, ['frontend_title', 'site_title', 'name'], $host);
    $organization = xgpBrandSetting($labels, ['udid_organization', 'site_title'], $display);
    return [$display, $organization];
}

function xgpUdidProfile(string $callbackUrl, string $challenge, array $settings = []): string
{
    $parts = parse_url($callbackUrl);
    if (!filter_var($callbackUrl, FILTER_VALIDATE_URL) || ($parts['scheme'] ?? '') !== 'https'
        || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
        || isset($parts['fragment']) || str_contains($callbackUrl, '\\')
        || !preg_match('/\A[0-9a-f]{64}\z/', $challenge)) {
        throw new InvalidArgumentException('Invalid profile request.');
    }
    $host = htmlspecialchars($parts['host'], ENT_XML1 | ENT_QUOTES, 'UTF-8');
    $url = htmlspecialchars($callbackUrl, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    [$display, $organization] = xgpUdidLabels($settings, $parts['host']);
    $display = htmlspecialchars($display, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    $organization = htmlspecialchars($organization, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    $bytes = random_bytes(16);
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
    $uuid = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    $site = substr(hash('sha256', $host), 0, 16);

    return <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0"><dict>
    <key>PayloadType</key><string>Profile Service</string>
    <key>PayloadVersion</key><integer>1</integer>
    <key>PayloadIdentifier</key><string>org.iossource.udid.s{$site}</string>
    <key>PayloadUUID</key><string>{$uuid}</string>
    <key>PayloadDisplayName</key><string>{$display}</string>
    <key>PayloadOrganization</key><string>{$organization}</string>
    <key>PayloadDescription</key><string>安装后，本机 UDID 将发送至 {$host}，仅用于表单回填（{$display} · 卡密购买、领取或激活）。请勿分享描述文件。</string>
    <key>PayloadContent</key><dict>
        <key>URL</key><string>{$url}</string>
        <key>Challenge</key><string>{$challenge}</string>
        <key>DeviceAttributes</key><array><string>UDID</string></array>
    </dict>
</dict></plist>
XML;
}

/** Check CMS integrity only. The signer is not authenticated; never use this as proof of device ownership. */
function xgpUdidParse(string $cms): ?array
{
    if ($cms === '' || strlen($cms) > 131072 || !function_exists('openssl_cms_verify')
        || !class_exists('DOMDocument')) {
        return null;
    }
    // OpenSSL's CMS API requires filenames. Use private auto-removing handles,
    // never a path in the site's upload area or a caller-supplied filename.
    $input = $output = null;
    try {
        $input = @tmpfile();
        $output = @tmpfile();
        if (!$input || !$output || fwrite($input, $cms) !== strlen($cms) || !fflush($input)) {
            return null;
        }
        $ok = @openssl_cms_verify(
            stream_get_meta_data($input)['uri'], OPENSSL_CMS_BINARY | OPENSSL_CMS_NOVERIFY,
            null, [], null, stream_get_meta_data($output)['uri'], null, null, OPENSSL_ENCODING_DER
        );
        if (!$ok) {
            return null;
        }
        $xml = stream_get_contents($output, 131073);
        return is_string($xml) ? xgpUdidPlist($xml) : null;
    } finally {
        if (is_resource($input)) fclose($input);
        if (is_resource($output)) fclose($output);
    }
}

function xgpUdidPlist(string $xml): ?array
{
    // Accept only UTF-8. Strip Apple's standard public DOCTYPE before parsing;
    // no internal subset, alternate encodings or entity declarations are allowed.
    if ($xml === '' || strlen($xml) > 131072 || str_contains($xml, "\0") || !preg_match('//u', $xml)) {
        return null;
    }
    $xml = preg_replace('~\A(?:\xEF\xBB\xBF)?\s*(?:<\?xml\s+version="1\.0"(?:\s+encoding="(?i:UTF-8)")?\s*\?>)?\s*~', '', $xml);
    $xml = preg_replace('~\A<!DOCTYPE\s+plist\s+PUBLIC\s+"-//Apple(?: Computer)?//DTD PLIST 1\.0//EN"\s+"https?://www\.apple\.com/DTDs/PropertyList-1\.0\.dtd"\s*>~', '', $xml);
    if ($xml === '' || str_contains($xml, '<!') || str_contains($xml, '<?')) return null;
    $doc = new DOMDocument();
    if (!@$doc->loadXML($xml, LIBXML_NONET | LIBXML_NOBLANKS | LIBXML_NOERROR | LIBXML_NOWARNING)) return null;
    $root = $doc->documentElement;
    if (!$root || $root->nodeName !== 'plist' || $root->childNodes->length !== 1) return null;
    $dict = $root->firstChild;
    if ($dict->nodeName !== 'dict' || $dict->childNodes->length % 2 !== 0) return null;

    $values = [];
    for ($key = $dict->firstChild; $key; $key = $value->nextSibling) {
        $value = $key->nextSibling;
        if ($key->nodeName !== 'key' || $key->childElementCount !== 0 || !$value) return null;
        $name = $key->textContent;
        if (!in_array($name, ['UDID', 'CHALLENGE', 'Challenge'], true)) continue;
        $field = strtolower($name);
        if (isset($values[$field]) || $value->nodeName !== 'string' || $value->childElementCount !== 0) return null;
        $values[$field] = $value->textContent;
    }
    if (!preg_match('/\A(?:[0-9a-f]{8}-[0-9a-f]{16}|[0-9a-f]{40})\z/i', $values['udid'] ?? '')
        || !preg_match('/\A[0-9a-f]{64}\z/', $values['challenge'] ?? '')) {
        return null;
    }
    return ['udid' => $values['udid'], 'challenge' => $values['challenge']];
}
