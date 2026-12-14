<?php
declare(strict_types=1);

if (!defined('IN_SYSTEM')) {
    http_response_code(404);
    exit;
}

// Presence only. The admin page should never need to open a private key.
function xgpUdidSigningMode(): string
{
    $cert = defined('UDID_SIGN_CERT_FILE');
    $key = defined('UDID_SIGN_KEY_FILE');
    if (!$cert && !$key && !defined('UDID_SIGN_KEY_PASSWORD_FILE')) return 'unsigned';
    return $cert && $key && function_exists('openssl_cms_sign') ? 'configured' : 'incomplete';
}

// Only the operator's private config.php selects local files. No form field,
// database setting or request header can supply signing material or its path.
function xgpUdidPrivateFile(string $constant, int $limit): string
{
    $path = defined($constant) ? constant($constant) : null;
    if (!is_string($path) || str_contains($path, "\0") ||
        !(DIRECTORY_SEPARATOR === '\\' ? preg_match('~\A[a-zA-Z]:[\\\\/]~', $path) : str_starts_with($path, '/'))) {
        throw new RuntimeException('Missing absolute path for ' . $constant);
    }
    $file = @realpath($path);
    if (!$file || !@is_file($file) || !@is_readable($file)) {
        throw new RuntimeException('Cannot access ' . $constant);
    }
    foreach ([dirname(__DIR__), $_SERVER['DOCUMENT_ROOT'] ?? ''] as $root) {
        if ($root === '') continue;
        $dir = @realpath($root);
        if ($dir === false || str_starts_with(strtolower($file), strtolower(rtrim($dir, '/\\') . DIRECTORY_SEPARATOR))) {
            throw new RuntimeException('Signing material must be outside the web root.');
        }
    }
    $bytes = @file_get_contents($file, false, null, 0, $limit + 1);
    if (!is_string($bytes) || $bytes === '' || strlen($bytes) > $limit) {
        throw new RuntimeException('Invalid file for ' . $constant);
    }
    return $bytes;
}

/** Leaf first, optionally followed by its intermediates. Device trust is NOT inferred here. */
function xgpUdidCertificateChain(string $pem): array
{
    $parts = preg_split('/(?=-----BEGIN CERTIFICATE-----)/', trim($pem), -1, PREG_SPLIT_NO_EMPTY);
    if (!$parts || count($parts) > 10) throw new RuntimeException('Invalid certificate bundle.');
    $previous = null;
    $now = time();
    foreach ($parts as $i => $part) {
        if (!preg_match('~\A-----BEGIN CERTIFICATE-----\s+[a-zA-Z0-9+/=\s]+-----END CERTIFICATE-----\s*\z~', $part)) {
            throw new RuntimeException('Expected a PEM certificate bundle.');
        }
        $cert = @openssl_x509_read($part);
        $info = $cert ? @openssl_x509_parse($cert) : false;
        if (!$info || ($info['validFrom_time_t'] ?? PHP_INT_MAX) > $now || ($info['validTo_time_t'] ?? 0) <= $now) {
            throw new RuntimeException('Certificate is unreadable or outside its validity period.');
        }
        if ($i === 0) {
            $leaf = $cert;
            $usage = $info['extensions']['keyUsage'] ?? null;
            if (str_contains($info['extensions']['basicConstraints'] ?? '', 'CA:TRUE') ||
                ($usage !== null && stripos($usage, 'Digital Signature') === false)) {
                throw new RuntimeException('A non-CA digital signing certificate is required.');
            }
        } else {
            $pub = @openssl_pkey_get_public($cert);
            if (!$pub || @openssl_x509_verify($previous, $pub) !== 1) {
                throw new RuntimeException('Certificate bundle is out of order or unrelated.');
            }
        }
        $previous = $cert;
    }
    return [$leaf, implode("\n", array_slice($parts, 1))];
}

/** Produce only this site's single-purpose Profile Service payload, never caller-supplied XML. */
function xgpUdidDownload(string $origin, string $challenge, array $settings): string
{
    $xml = xgpUdidProfile($origin . '/udid.php?action=receive', $challenge, $settings);
    $mode = xgpUdidSigningMode();
    if ($mode === 'unsigned') return $xml;
    if ($mode !== 'configured') throw new RuntimeException('Incomplete CMS configuration.');
    [$leaf, $chain] = xgpUdidCertificateChain(xgpUdidPrivateFile('UDID_SIGN_CERT_FILE', 131072));
    $passphrase = defined('UDID_SIGN_KEY_PASSWORD_FILE')
        ? rtrim(xgpUdidPrivateFile('UDID_SIGN_KEY_PASSWORD_FILE', 4096), "\r\n") : '';
    $pem = xgpUdidPrivateFile('UDID_SIGN_KEY_FILE', 65536);
    if (!preg_match('/\A\s*-----BEGIN (?:ENCRYPTED |EC |RSA )?PRIVATE KEY-----/', $pem)) {
        throw new RuntimeException('Expected a private PEM key.');
    }
    $key = @openssl_pkey_get_private($pem, $passphrase);
    unset($pem, $passphrase);
    if (!$key || !@openssl_x509_check_private_key($leaf, $key)) {
        throw new RuntimeException('Cannot unlock key or certificate mismatch.');
    }

    // PHP's CMS functions require file names. Only public certificates and the
    // generated profile use temporary files, not the private key or passphrase.
    $input = $output = $extra = null;
    try {
        $input = @tmpfile();
        $output = @tmpfile();
        if (!$input || !$output || fwrite($input, $xml) !== strlen($xml) || !fflush($input)) {
            throw new RuntimeException('Cannot prepare profile.');
        }
        if ($chain !== '') {
            $extra = @tmpfile();
            if (!$extra || fwrite($extra, $chain) !== strlen($chain) || !fflush($extra)) {
                throw new RuntimeException('Cannot prepare intermediate certificates.');
            }
        }
        $ok = @openssl_cms_sign(stream_get_meta_data($input)['uri'], stream_get_meta_data($output)['uri'],
            $leaf, $key, null, OPENSSL_CMS_BINARY, OPENSSL_ENCODING_DER,
            $extra ? stream_get_meta_data($extra)['uri'] : null);
        $der = $ok ? stream_get_contents($output) : false;
        if (!$der) throw new RuntimeException('Profile signing failed.');
        return $der;
    } finally {
        foreach ([$input, $output, $extra] as $stream) {
            if (is_resource($stream)) fclose($stream);
        }
    }
}
