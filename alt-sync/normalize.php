<?php
declare(strict_types=1);

// Shared by the HTTP reader and managed subscriptions, including legacy feed checks.
const ALT_SYNC_MAX_APPS = 20000;

/**
 * Normalize an AltSource document without any network or filesystem access.
 * PHP 7.4+; no extensions beyond PHP's standard library are required.
 * Dates without a timezone use UTC. Equal dates retain the first input entry.
 * Bundle identifiers keep their spelling but are deduplicated case-insensitively.
 * Empty usable output is an error, so callers cannot mistake bad input for deletion.
 *
 * @param array $sourceKeys Optional, trusted per-index keys from the managed
 * subscription engine only. The standalone legacy importer remains strict.
 * @param bool $withIdentity Return the original name and chosen version for
 * managed subscriptions before display fields are shortened.
 * @return array{apps: array, warnings: array}
 * @throws RuntimeException
 */
function alt_normalize(array $doc, string $sourceUrl, array $sourceKeys = [], bool $withIdentity = false): array
{
    $sourceUrl = alt_sync_norm_url($sourceUrl);
    if ($sourceUrl === '') {
        throw new RuntimeException('Source URL must be an absolute HTTP(S) URL without credentials.');
    }
    if (!isset($doc['apps']) || !is_array($doc['apps']) ||
        !alt_sync_norm_is_list($doc['apps']) || count($doc['apps']) === 0) {
        throw new RuntimeException('Source document must contain a non-empty apps list.');
    }

    $warnings = [];
    $byBundle = [];
    foreach ($doc['apps'] as $index => $app) {
        $where = 'apps[' . $index . ']';
        if (!is_array($app)) {
            $warnings[] = $where . ': skipped non-object application.';
            continue;
        }
        $bundle = alt_sync_norm_first_string($app, ['bundleIdentifier', 'bundleId', 'bundleID']);
        $sourceKey = $bundle === '' ? ($sourceKeys[$index] ?? '') : '';
        if ($bundle === '' ? !preg_match('/\A@(name|id|version):[0-9a-f]{64}\z/D', $sourceKey)
            : (strlen($bundle) > 255 || !preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]*\z/D', $bundle))) {
            $warnings[] = $where . ': skipped missing or invalid Bundle ID.';
            continue;
        }
        if (!isset($app['versions']) || !is_array($app['versions']) ||
            !alt_sync_norm_is_list($app['versions']) || count($app['versions']) === 0) {
            $warnings[] = $where . ': skipped missing or invalid versions list.';
            continue;
        }

        $chosen = null;
        $chosenVersion = '';
        $chosenUrl = '';
        $chosenTs = -1;
        $chosenWhere = '';
        foreach ($app['versions'] as $versionIndex => $release) {
            $releaseWhere = $where . '.versions[' . $versionIndex . ']';
            if (!is_array($release)) {
                $warnings[] = $releaseWhere . ': skipped non-object release.';
                continue;
            }
            $version = alt_sync_norm_first_string($release, ['version']);
            if ($version === '' || preg_match('//u', $version) !== 1 ||
                preg_match('/[\x00-\x1F\x7F]/', $version) === 1) {
                $warnings[] = $releaseWhere . ': skipped missing or invalid version.';
                continue;
            }
            $download = isset($release['downloadURL']) && is_string($release['downloadURL'])
                ? alt_sync_norm_url($release['downloadURL']) : '';
            if ($download === '') {
                $warnings[] = $releaseWhere . ': skipped invalid HTTP(S) downloadURL.';
                continue;
            }
            $ts = alt_sync_norm_date($release, $releaseWhere, $warnings);
            if ($chosen === null || $ts > $chosenTs) {
                $chosen = $release;
                $chosenVersion = $version;
                $chosenUrl = $download;
                $chosenTs = $ts;
                $chosenWhere = $releaseWhere;
            }
        }
        if ($chosen === null) {
            $warnings[] = $where . ': skipped application with no valid release.';
            continue;
        }

        $sourceName = $name = alt_sync_norm_first_string($app, ['name']);
        if ($name === '') {
            $name = $bundle;
            $warnings[] = $where . ': missing name; using Bundle ID.';
        }
        $name = alt_sync_norm_text($name, 100, $where . '.name', $warnings);
        if ($name === '') {
            $name = alt_sync_norm_text($bundle, 100, $where . '.name', $warnings);
        }
        $icon = '';
        if (isset($app['iconURL']) && $app['iconURL'] !== '') {
            $icon = is_string($app['iconURL']) ? alt_sync_norm_url($app['iconURL']) : '';
            if ($icon === '' || strlen($icon) > 255) {
                $warnings[] = $where . ': invalid or over-255-character iconURL left empty; URL was not truncated.';
                $icon = '';
            }
        }

        $facts = [];
        $author = alt_sync_norm_first_string($app, ['developerName', 'author']);
        if ($author !== '') {
            $author = alt_sync_norm_text($author, 120, $where . '.developerName', $warnings);
            if ($author !== '') {
                $facts[] = '作者：' . $author;
            }
        }
        $minimumOs = alt_sync_norm_first_string($chosen, ['minOSVersion']);
        if ($minimumOs === '') {
            $minimumOs = alt_sync_norm_first_string($app, ['minOSVersion']);
        }
        if ($minimumOs !== '') {
            $minimumOs = alt_sync_norm_text($minimumOs, 50, $chosenWhere . '.minOSVersion', $warnings);
            if ($minimumOs !== '') {
                $facts[] = '最低 OS：' . $minimumOs;
            }
        }
        if ($bundle !== '') $facts[] = 'Bundle ID：' . $bundle;

        $tint = alt_sync_norm_first_string($app, ['tintColor']);
        $row = [
            'bundle_id' => $bundle,
            'source_url' => $sourceUrl,
            'release_ts' => $chosenTs,
            'intro' => alt_sync_norm_intro($app, $where, $warnings),
            'fields' => [
                'name' => $name,
                'nickname' => alt_sync_norm_text($chosenVersion, 50, $chosenWhere . '.version', $warnings),
                'image' => $icon,
                'keywords' => implode("\n", $facts),
                'bt1a' => $chosenUrl,
                'bt1b' => $tint === '' ? '018084' : alt_sync_norm_text($tint, 255, $where . '.tintColor', $warnings),
                'bt2a' => alt_sync_norm_size($chosen['size'] ?? null, $chosenWhere, $warnings),
                'flag' => '0',
            ],
        ];

        // Only accept the explicit lock flag of the winning release's app.
        // A missing or malformed flag is not an instruction to unlock an app.
        $lock = $app['lock'] ?? $app['bt2b'] ?? null;
        if (in_array($lock, [0, 1, '0', '1', false, true], true)) {
            $row['upstream_lock'] = (string)(int)$lock;
        }
        // Keep local subscription keys out of exported application descriptions.
        $key = $sourceKey !== '' ? $sourceKey : strtolower($bundle);
        if ($sourceKey !== '') {
            $row['source_key'] = $sourceKey;
        }
        if ($withIdentity) {
            $row['source_name'] = $sourceName;
        }
        if ($withIdentity || $sourceKey !== '') {
            $row['source_version'] = $chosenVersion;
        }
        if (isset($byBundle[$key])) {
            $warnings[] = $where . ': duplicate Bundle ID; kept newest dated release (first on ties).';
            if ($row['release_ts'] > $byBundle[$key]['release_ts']) {
                $byBundle[$key] = $row;
            }
        } else {
            $byBundle[$key] = $row;
        }
    }
    if (count($byBundle) === 0) {
        $detail = count($warnings) > 0 ? ' ' . implode(' ', array_slice($warnings, 0, 5)) : '';
        throw new RuntimeException('Source has no usable applications; refusing empty normalization.' . $detail);
    }
    return ['apps' => array_values($byBundle), 'warnings' => $warnings];
}

function alt_sync_norm_is_list(array $value): bool
{
    return $value === [] || array_keys($value) === range(0, count($value) - 1);
}

function alt_sync_norm_first_string(array $value, array $keys): string
{
    foreach ($keys as $key) {
        if (isset($value[$key]) && is_string($value[$key]) && trim($value[$key]) !== '') {
            return trim($value[$key]);
        }
    }
    return '';
}

function alt_sync_norm_url(string $value): string
{
    if ($value === '' || preg_match('/[\x00-\x20\x7F]/', $value) === 1 ||
        strpos($value, '\\') !== false || filter_var($value, FILTER_VALIDATE_URL) === false) {
        return '';
    }
    $parts = parse_url($value);
    if ($parts === false || !isset($parts['scheme'], $parts['host']) || $parts['host'] === '' ||
        !in_array(strtolower($parts['scheme']), ['http', 'https'], true) ||
        isset($parts['user']) || isset($parts['pass'])) {
        return '';
    }
    return $value;
}

function alt_sync_norm_text(string $value, int $limit, string $where, array &$warnings): string
{
    if (preg_match('//u', $value) !== 1) {
        $warnings[] = $where . ': invalid UTF-8 text left empty.';
        return '';
    }
    $value = trim((string) preg_replace('/[\x00-\x1F\x7F]/u', ' ', $value));
    preg_match_all('/./us', $value, $characters);
    if (count($characters[0]) > $limit) {
        $warnings[] = $where . ': text shortened to ' . $limit . ' characters.';
        return implode('', array_slice($characters[0], 0, $limit));
    }
    return $value;
}

function alt_sync_norm_size($value, string $where, array &$warnings): string
{
    if ($value === null || $value === '') {
        return '0';
    }
    if (is_int($value) && $value >= 0) {
        return (string) $value;
    }
    if (is_string($value) && preg_match('/\A[0-9]+\z/D', $value) === 1) {
        $number = ltrim($value, '0');
        $number = $number === '' ? '0' : $number;
        $maximum = (string) PHP_INT_MAX;
        if (strlen($number) < strlen($maximum) ||
            (strlen($number) === strlen($maximum) && strcmp($number, $maximum) <= 0)) {
            return $number;
        }
    }
    $warnings[] = $where . ': invalid or out-of-range size; using 0 bytes.';
    return '0';
}

function alt_sync_norm_date(array $release, string $where, array &$warnings): int
{
    $value = alt_sync_norm_first_string($release, ['date', 'versionDate']);
    if ($value === '') {
        $warnings[] = $where . ': missing upstream date; release_ts is 0.';
        return 0;
    }
    $pattern = '/\A(\d{4})-(\d{2})-(\d{2})(?:[Tt ](\d{2}):(\d{2}):(\d{2})(?:\.\d{1,6})?(?:[Zz]|([+-])(\d{2}):?(\d{2}))?)?\z/D';
    $valid = preg_match($pattern, $value, $parts) === 1;
    if ($valid) {
        $valid = checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
        if (isset($parts[4]) && $parts[4] !== '') {
            $valid = $valid && (int) $parts[4] <= 23 && (int) $parts[5] <= 59 && (int) $parts[6] <= 59;
        }
        if (isset($parts[8]) && $parts[8] !== '') {
            $valid = $valid && (int) $parts[8] <= 14 && (int) $parts[9] <= 59 &&
                ((int) $parts[8] !== 14 || (int) $parts[9] === 0);
        }
    }
    if ($valid) {
        try {
            $timestamp = (new DateTimeImmutable($value, new DateTimeZone('UTC')))->getTimestamp();
            if ($timestamp >= 0) {
                return $timestamp;
            }
        } catch (Exception $exception) {
            // Malformed dates are represented as unknown, never replaced by today.
        }
    }
    $warnings[] = $where . ': invalid upstream date; release_ts is 0.';
    return 0;
}

/**
 * App-level introduction only; release notes are never used as a description.
 * Return plain text for the site's existing output escaping. Any remaining
 * angle brackets become fullwidth characters. The cap is 6000 UTF-8 bytes.
 */
function alt_sync_norm_intro(array $app, string $where, array &$warnings): string
{
    foreach (['localizedDescription', 'subtitle'] as $field) {
        if (!array_key_exists($field, $app) || $app[$field] === null || $app[$field] === '') {
            continue;
        }
        if (!is_string($app[$field]) || preg_match('//u', $app[$field]) !== 1) {
            $warnings[] = $where . '.' . $field . ': invalid introduction text; trying fallback.';
            continue;
        }
        $text = html_entity_decode($app[$field], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = str_replace(["\r\n", "\r", "\u{0085}", "\u{2028}", "\u{2029}"], "\n", $text);
        $withoutControls = preg_replace('/(?!\n|\t)\p{Cc}/u', '', $text);
        if ($withoutControls !== $text) {
            $warnings[] = $where . '.' . $field . ': control characters removed from introduction.';
        }
        $text = $withoutControls;
        $withoutActiveBlocks = preg_replace('~<(script|style)\b[^>]*>.*?(?:</\1\s*>|\z)~is', '', $text);
        if ($withoutActiveBlocks !== $text) {
            $warnings[] = $where . '.' . $field . ': script/style content removed from introduction.';
        }
        $text = $withoutActiveBlocks;
        $text = preg_replace('~<br\b[^>]*>|</(?:p|div|li|h[1-6]|blockquote|pre|tr)\s*>~i', "\n", $text);
        $text = strip_tags($text);
        $text = preg_replace('/\A[\p{Z}\s]+|[\p{Z}\s]+\z/u', '', $text);
        if ($text === '') {
            continue;
        }

        $neutral = preg_replace('/^(\h*)Bundle\h+ID\h*[:：]\h*(.*)$/miu', '$1包名说明：$2', $text);
        if ($neutral !== $text) {
            $warnings[] = $where . '.' . $field . ': Bundle ID lines neutralized inside introduction.';
        }
        $text = str_replace(['【上游应用简介】', '【本地说明与来源】'], ['上游应用简介', '本地说明与来源'], $neutral);
        if ($text !== $neutral) {
            $warnings[] = $where . '.' . $field . ': reserved section headings neutralized inside introduction.';
        }
        $neutral = preg_replace(
            ['/^(\h*)应用简介\h*$/mu', '/^(\h*)作者\h*[:：]\h*(.*)$/mu', '/^(\h*)最低\h+OS\h*[:：]\h*(.*)$/miu'],
            ['$1应用简介说明', '$1作者说明：$2', '$1最低 OS 说明：$2'],
            $text
        );
        if ($neutral !== $text) {
            $warnings[] = $where . '.' . $field . ': introduction heading and metadata lines neutralized inside introduction.';
        }
        $text = $neutral;

        $text = str_replace(['<', '>'], ['＜', '＞'], $text);
        if (strlen($text) <= 6000) {
            return $text;
        }
        $warnings[] = $where . '.' . $field . ': introduction shortened to at most 6000 UTF-8 bytes.';
        // Keep complete code points so UTF-8 sequences cannot be cut in the
        // middle at the byte boundary. Quotes and ampersands stay plain text.
        preg_match_all('/./us', $text, $characters);
        $limited = '';
        foreach ($characters[0] as $character) {
            if (strlen($limited) + strlen($character) > 6000) {
                break;
            }
            $limited .= $character;
        }
        return $limited;
    }
    return '';
}
