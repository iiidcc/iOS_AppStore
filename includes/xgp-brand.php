<?php
// New branding helper for the customizable site overlay.
declare(strict_types=1);

// Same-site relative image paths and configured http(s) image URLs; use the bundled
// fallback for invalid input. HTML escaping belongs at the attribute boundary.
function xgpBrandIconUrl($value): string {
    $fallback = '/assets/site-overlay/source-mark.svg';
    if (!is_string($value) || preg_match('/[\x00-\x1f\x7f]/', $value)) return $fallback;
    $value = trim($value);
    if ($value === '' || preg_match('/[\x00-\x20\x7f]/', $value) || strpos($value, chr(92)) !== false) return $fallback;
    if (preg_match('~^https?://~i', $value)) {
        $u = parse_url($value);
        if (!is_array($u) || empty($u['host']) || isset($u['user']) || isset($u['pass'])) return $fallback;
        return filter_var($value, FILTER_VALIDATE_URL) === false ? $fallback : $value;
    }
    if (strncmp($value, '//', 2) === 0 || preg_match('~^[a-z][a-z0-9+.-]*:~i', $value) || $value[0] === '#' || $value[0] === '?') return $fallback;
    return '/' . ltrim($value, '/');
}

// Feed readers may cache payURL indefinitely. Give them a stable, configured
// origin, never the saved shop, the unlock endpoint, or the request's Host.
function xgpPurchaseEntryUrl(): string {
    $base = defined('SYSTEM_URL') ? xgpSiteUrl(SYSTEM_URL) : '';
    return $base === '' ? '' : $base . '/purchase.php';
}

// The homepage and catalog show the actual destination instead of the feed URL.
function xgpPurchaseUrl($value, $route = 'external'): string {
    if ($route === 'alipay') {
        $authority = defined('SYSTEM_URL') ? xgpSiteAuthority(SYSTEM_URL) : '';
        return $authority === '' ? '' : 'https://' . $authority . '/buy.php';
    }
    if (!in_array($route, ['external', ''], true)) return '';
    if (!is_string($value) || preg_match('/[\x00-\x1f\x7f]/', $value)) return '';
    $url = trim($value);
    if ($url === '' || preg_match('/[\x00-\x20\x7f\\\\]/', $url)) return '';
    if (filter_var($url, FILTER_VALIDATE_URL) === false) return '';
    $parts = parse_url($url);
    if (!is_array($parts) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) return '';
    if (!in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)) return '';
    return $url;
}

// Return the first nonblank configured label. A literal "0" is legitimate content.
function xgpBrandSetting(array $settings, array $keys, string $fallback = ''): string {
    foreach ($keys as $key) {
        if (isset($settings[$key]) && is_string($settings[$key]) && trim($settings[$key]) !== '') {
            return $settings[$key];
        }
    }
    return $fallback;
}

// Derive an opaque identifier from the installation's configured public URL, not
// from a translated title. Ignore request fragments/query parameters and never
// expose a credential or URL in the identifier. Explicit identifiers are verbatim.
function xgpSourceIdentifier(array $settings, string $installationUrl): string {
    $saved = xgpBrandSetting($settings, ['identifier']);
    if ($saved !== '') return $saved;
    foreach ([$settings['sourceURL'] ?? '', $installationUrl] as $candidate) {
        if (!is_string($candidate)) continue;
        $u = parse_url(trim($candidate));
        if (!is_array($u) || empty($u['host']) || isset($u['user']) || isset($u['pass'])) continue;
        $scheme = strtolower((string)($u['scheme'] ?? ''));
        if ($scheme !== 'http' && $scheme !== 'https') continue;
        $host = strtolower((string)$u['host']);
        $port = (int)($u['port'] ?? 0);
        if ($port && !(($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80))) $host .= ':' . $port;
        $path = rtrim((string)($u['path'] ?? ''), '/');
        return 'org.source.s' . substr(hash('sha256', $host . $path), 0, 24);
    }
    // Unusual CLI installs can lack a public origin; the path digest stays opaque.
    return 'org.source.s' . substr(hash('sha256', dirname(__DIR__)), 0, 24);
}
