<?php
declare(strict_types=1);

// The public host is configuration, not request data. A TLS terminator can
// explicitly supply the original scheme, never the destination authority.
function xgpRequestIsHttps(): bool
{
    $peer = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    $trusted = function_exists('getenv') ? getenv('IOS_TRUSTED_PROXIES') : false;
    if ($peer !== '' && $trusted && isset($_SERVER['HTTP_X_FORWARDED_PROTO'])
        && in_array($peer, array_map('trim', explode(',', $trusted)), true)) {
        return strtolower(trim((string)$_SERVER['HTTP_X_FORWARDED_PROTO'])) === 'https';
    }
    return in_array(strtolower((string)($_SERVER['HTTPS'] ?? '')), ['on', '1'], true);
}

// Return only a configured root URL's authority, preserving nonstandard ports.
function xgpSiteAuthority(string $base): string
{
    $base = strtolower(rtrim(trim($base), '/'));
    if (!preg_match('~\A(https?)://([a-z0-9.-]+|\[[a-f0-9:]+\])(?::([0-9]{1,5}))?\z~', $base, $m)) {
        return '';
    }
    if (!isset($m[3])) return $m[2];
    $port = (int)$m[3];
    if ($port < 1 || $port > 65535) return '';
    return $m[2] . ($port === ($m[1] === 'https' ? 443 : 80) ? '' : ':' . $port);
}

function xgpSiteUrl(string $configuredBase): string
{
    $authority = xgpSiteAuthority($configuredBase);
    if ($authority === '') return '';
    // CLI jobs have no browser transport, even when they set server variables.
    $https = in_array(PHP_SAPI, ['cli', 'phpdbg'], true)
        ? strtolower(substr(trim($configuredBase), 0, 6)) === 'https:'
        : xgpRequestIsHttps();
    return ($https ? 'https://' : 'http://') . $authority;
}

function xgpUdidAvailable(): bool
{
    if (!defined('SYSTEM_URL') || !xgpRequestIsHttps()) return false;
    $host = preg_replace('~:443$~D', '', strtolower((string)($_SERVER['HTTP_HOST'] ?? '')));
    $base = xgpSiteUrl(SYSTEM_URL);
    return $host !== '' && $base === 'https://' . $host
        && preg_match('~\A[a-z0-9.-]+(?::[0-9]{1,5})?\z~', $host) === 1;
}

// Earlier releases saved their default as an absolute URL. Match only that
// exact same-site endpoint. An explicit custom choice always wins, even there.
function xgpFeedAuto(array $settings, string $name): bool
{
    $mode = $settings[$name . '_mode'] ?? '';
    $url = (string)($settings[$name] ?? '');
    if ($mode === 'auto' || trim($url) === '') return true;
    if ($mode === 'custom') return false;
    if (!preg_match('~\A((?i:https?)://[^/?#\s]+)/appstore/?\z~', $url, $m)) return false;
    $authority = xgpSiteAuthority($m[1]);
    return $authority !== '' && $authority === xgpSiteAuthority(SYSTEM_URL);
}

function xgpFeedEndpoint(array $settings, string $name): string
{
    if (!xgpFeedAuto($settings, $name)) return (string)$settings[$name];
    $base = xgpSiteUrl(SYSTEM_URL);
    return $base === '' ? '' : $base . '/appstore/';
}

function xgpFeedLinkParam(array $settings): string
{
    // Escape nested query delimiters without changing the tools' https:// prefix.
    return strtr(rawurlencode(xgpFeedEndpoint($settings, 'sourceURL')), ['%3A'=>':', '%2F'=>'/']);
}
