<?php
declare(strict_types=1);

/**
 * PHP 7.4+. Stateless metadata synchronization into the original category table.
 * No DDL, DELETE, history tables, snapshots, backups, filesystem access or output.
 * Different versions require a source date not older than local updatetime;
 * numeric version downgrades are rejected. Same-version URL/metadata refreshes
 * are allowed even when an operator moved local updatetime into the future.
 */
class AltStatelessSync
{
    private const INTRO_START = '【上游应用简介】';
    private const INTRO_END = '【本地说明与来源】';
    private const INTRO_TITLE = '应用简介';
    private $pdo;
    private $table;
    private $prefix;
    private $driver;
    private $options;

    public function __construct(PDO $pdo, string $prefix, array $options)
    {
        if (preg_match('/\A[A-Za-z0-9_]*\z/D', $prefix) !== 1 || strlen($prefix . 'category') > 64) {
            throw new RuntimeException('Invalid category table prefix.');
        }
        $this->pdo = $pdo;
        $this->prefix = $prefix;
        $this->table = '`' . $prefix . 'category`';
        $this->driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if (!in_array($this->driver, ['mysql', 'sqlite'], true)) {
            throw new RuntimeException('Only PDO MySQL and SQLite are supported.');
        }
        $this->options = array_merge([
            'new_app_type' => '1', 'new_app_lock' => '0', 'new_app_status' => 'normal', 'max_details' => 20,
        ], $options);
        if (!in_array((string) $this->options['new_app_type'], ['default', '0', '1', '2', '3', '4', '5'], true) ||
            !in_array((string) $this->options['new_app_lock'], ['0', '1'], true) ||
            !in_array((string) $this->options['new_app_status'], ['normal', 'hidden'], true)) {
            throw new RuntimeException('Invalid defaults for new applications.');
        }
        $this->options['max_details'] = max(0, min(100, (int) $this->options['max_details']));
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    }

    private function query(string $sql, array $parameters = []): PDOStatement
    {
        $statement = $this->pdo->prepare($sql);
        if ($statement === false || !$statement->execute($parameters)) {
            throw new RuntimeException('Category synchronization query failed.');
        }
        return $statement;
    }

    private function rows(string $sql, array $parameters = []): array
    {
        $statement = $this->query($sql, $parameters);
        try { return $statement->fetchAll(PDO::FETCH_ASSOC); }
        finally { $statement->closeCursor(); }
    }

    private function scalar(string $sql, array $parameters = [])
    {
        $statement = $this->query($sql, $parameters);
        try { return $statement->fetchColumn(); }
        finally { $statement->closeCursor(); }
    }

    private function validate(array $apps): array
    {
        if ($apps === [] || array_keys($apps) !== range(0, count($apps) - 1)) {
            throw new RuntimeException('Expected a non-empty normalized application list.');
        }
        $counts = [];
        foreach ($apps as $app) {
            if (!is_array($app) || !isset($app['bundle_id'], $app['release_ts'], $app['fields']) ||
                !is_string($app['bundle_id']) || strlen($app['bundle_id']) > 255 ||
                preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]*\z/D', $app['bundle_id']) !== 1 ||
                !is_int($app['release_ts']) || $app['release_ts'] < 0 || !is_array($app['fields'])) {
                throw new RuntimeException('Invalid normalized application identity/date.');
            }
            foreach (['name', 'nickname', 'image', 'keywords', 'bt1a', 'bt1b', 'bt2a', 'flag'] as $field) {
                if (!isset($app['fields'][$field]) || !is_string($app['fields'][$field])) {
                    throw new RuntimeException('Invalid normalized application field: ' . $field);
                }
            }
            if (array_key_exists('intro', $app) && (!is_string($app['intro']) || strlen($app['intro']) > 6000 ||
                preg_match('//u', $app['intro']) !== 1 || strpos($app['intro'], '<') !== false ||
                strpos($app['intro'], self::INTRO_START) !== false || strpos($app['intro'], self::INTRO_END) !== false ||
                preg_match('/(?:\A|[\r\n])[\t ]*应用简介[\t ]*(?:[\r\n]|\z)/u', $app['intro']) === 1 ||
                preg_match('/(?:\A|[\r\n])[\t ]*Bundle ID[\t ]*[:：]/iu', $app['intro']) === 1)) {
                throw new RuntimeException('Invalid normalized application introduction.');
            }
            if (array_key_exists('source_url', $app) && (!is_string($app['source_url']) || !$this->isHttpUrl($app['source_url']))) {
                throw new RuntimeException('Invalid normalized application source URL.');
            }
            if ($app['fields']['name'] === '' || $app['fields']['nickname'] === '' ||
                preg_match('/\A[0-9]+\z/D', $app['fields']['bt2a']) !== 1 ||
                !$this->isHttpUrl($app['fields']['bt1a']) ||
                ($app['fields']['image'] !== '' && !$this->isHttpUrl($app['fields']['image']))) {
                throw new RuntimeException('Invalid normalized application name/version/size/URL.');
            }
            $key = strtolower($app['bundle_id']);
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }
        return $counts;
    }

    private function isHttpUrl(string $value): bool
    {
        if (preg_match('/[\x00-\x20\x7F\\\\]/', $value) === 1 || filter_var($value, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        $parts = parse_url($value);
        return is_array($parts) && isset($parts['host'], $parts['scheme']) &&
            in_array(strtolower($parts['scheme']), ['http', 'https'], true) && !isset($parts['user']) && !isset($parts['pass']);
    }

    /** A full marker line is the only persistent identity recognized here. */
    private function markers(string $keywords): array
    {
        $ids = [];
        $invalid = false;
        foreach (preg_split('/\r\n|\n|\r/', $keywords) as $line) {
            if (preg_match('/\A[\t ]*Bundle ID[\t ]*[:：][\t ]*(.*?)[\t ]*\z/iu', $line, $match) !== 1) {
                continue;
            }
            if (strlen($match[1]) <= 255 && preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]*\z/D', $match[1]) === 1) {
                $ids[strtolower($match[1])] = true;
            } else {
                $invalid = true;
            }
        }
        return ['ids' => $ids, 'invalid' => $invalid];
    }

    /** Read either the old marked layout or the new plain-text metadata boundary. */
    private function introLayout(string $keywords): array
    {
        $parts = preg_split('/(\r\n|\n|\r)/', $keywords, -1, PREG_SPLIT_DELIM_CAPTURE);
        $starts = [];
        $ends = [];
        $titles = [];
        $lines = [];
        $offset = 0;
        for ($i = 0; $i < count($parts); $i += 2) {
            $line = $parts[$i];
            $separator = $parts[$i + 1] ?? '';
            $position = ['start' => $offset, 'after' => $offset + strlen($line) + strlen($separator)];
            if (trim($line, "\t ") === self::INTRO_START) $starts[] = $position;
            if (trim($line, "\t ") === self::INTRO_END) $ends[] = $position;
            if (trim($line, "\t ") === self::INTRO_TITLE) $titles[] = $position;
            $lines[] = $position + ['text' => $line];
            $offset = $position['after'];
        }
        if (!$starts && !$ends) {
            if (!$titles) return ['state' => 'none', 'local' => $keywords, 'intro' => ''];
            $invalid = ['state' => 'invalid', 'local' => $keywords, 'intro' => ''];
            if (count($titles) !== 1 || $titles[0]['start'] !== 0) return $invalid;
            $markerLines = [];
            foreach ($lines as $index => $line) {
                $markers = $this->markers($line['text']);
                if ($markers['invalid']) return $invalid;
                if ($markers['ids']) $markerLines[] = $index;
            }
            if (count($markerLines) !== 1) return $invalid;
            $boundary = $markerLines[0];
            while ($boundary > 1 && preg_match('/\A[\t ]*(?:作者|最低 OS)[\t ]*[:：][^\r\n]+\z/u', $lines[$boundary - 1]['text']) === 1) {
                $boundary--;
            }
            if ($boundary <= 1 || trim($lines[$boundary - 1]['text'], "\t ") !== '') return $invalid;
            return ['state' => 'valid', 'local' => substr($keywords, $lines[$boundary]['start']),
                'intro' => rtrim(substr($keywords, $titles[0]['after'], $lines[$boundary]['start'] - $titles[0]['after']), "\r\n")];
        }
        if (count($starts) !== 1 || count($ends) !== 1 || $starts[0]['start'] !== 0 || $ends[0]['start'] < $starts[0]['after']) {
            return ['state' => 'invalid', 'local' => $keywords, 'intro' => ''];
        }
        return ['state' => 'valid', 'local' => substr($keywords, $ends[0]['after']),
            'intro' => rtrim(substr($keywords, $starts[0]['after'], $ends[0]['start'] - $starts[0]['after']), "\r\n")];
    }

    private function identityMarkers(string $keywords): array
    {
        $layout = $this->introLayout($keywords);
        return $this->markers($layout['local']);
    }

    /** Replace current upstream text; never append old introductions or truncate operator text. */
    private function mergeKeywords(string $existing, string $bundle, string $intro, string $sourceUrl = ''): array
    {
        $layout = $this->introLayout($existing);
        if ($layout['state'] === 'invalid') return ['reason' => 'invalid_or_ambiguous_introduction_boundaries'];
        $body = $intro !== '' ? $intro : $layout['intro'];
        $local = $this->cleanLocal($layout['local'], $bundle, $sourceUrl, $body !== '');
        if ($body !== '') {
            $value = self::INTRO_TITLE . "\n" . $body . "\n\n" . $local;
        } else {
            $value = $local;
        }
        if (strlen($value) > 65535) return ['reason' => 'introduction_and_local_text_exceed_text_column_limit'];
        if ($body !== '') {
            $check = $this->introLayout($value);
            if ($check['state'] !== 'valid' || $check['intro'] !== rtrim($body, "\r\n")) {
                return ['reason' => 'invalid_or_ambiguous_introduction_boundaries'];
            }
        }
        return ['value' => $value];
    }

    /** Remove only generated source lines; keep manual text and its line endings. */
    private function cleanLocal(string $existing, string $bundle, string $sourceUrl, bool $withIntro): string
    {
        // Without an introduction there is no owned display block to migrate.
        // Keep legacy/manual text intact until an introduction becomes available.
        if (!$withIntro) return $this->keywords($existing, $bundle);
        $sources = [$sourceUrl, (string) ($this->options['source_url'] ?? '')];
        $parts = preg_split('/(\r\n|\n|\r)/', $existing, -1, PREG_SPLIT_DELIM_CAPTURE);
        $authors = [];
        $systems = [];
        $manual = '';
        $pastMarker = false;
        foreach (range(0, count($parts) - 1, 2) as $index) {
            $line = $parts[$index];
            $separator = $parts[$index + 1] ?? '';
            if (!$pastMarker && preg_match('/\A[\t ]*(?:来源|Source)[\t ]*[:：][\t ]*(\S+)[\t ]*\z/iu', $line, $match) === 1 &&
                $match[1] !== '' && in_array($match[1], $sources, true)) continue;
            $markers = $this->markers($line);
            if (isset($markers['ids'][strtolower($bundle)]) && count($markers['ids']) === 1 && !$markers['invalid']) {
                $pastMarker = true;
                continue;
            }
            if (!$pastMarker && preg_match('/\A[\t ]*作者[\t ]*[:：][^\r\n]+\z/u', $line) === 1) {
                $authors[] = $line;
            } elseif (!$pastMarker && preg_match('/\A[\t ]*最低 OS[\t ]*[:：][^\r\n]+\z/u', $line) === 1) {
                $systems[] = $line;
            } else {
                $manual .= $line . $separator;
            }
        }
        $metadata = implode("\n", array_merge($authors, $systems, ['Bundle ID: ' . strtolower($bundle)]));
        return $metadata . ($manual === '' ? '' : "\n" . $manual);
    }

    /** Keep all non-marker content and its line endings byte-for-byte. */
    private function keywords(string $existing, string $bundle): string
    {
        $key = strtolower($bundle);
        $parts = preg_split('/(\r\n|\n|\r)/', $existing, -1, PREG_SPLIT_DELIM_CAPTURE);
        $kept = '';
        for ($index = 0; $index < count($parts); $index += 2) {
            $line = $parts[$index];
            $markers = $this->markers($line);
            if (isset($markers['ids'][$key]) && count($markers['ids']) === 1 && !$markers['invalid']) {
                continue;
            }
            $kept .= $line . ($parts[$index + 1] ?? '');
        }
        $separator = $kept === '' || preg_match('/[\r\n]\z/D', $kept) === 1 ? '' : "\n";
        return $kept . $separator . 'Bundle ID: ' . $key;
    }

    private function candidate(array $app, array $rows): array
    {
        $bundle = strtolower($app['bundle_id']);
        $matches = [];
        $matchingMarkerRows = 0;
        $contradiction = false;
        $nameCollision = false;
        foreach ($rows as $id => $row) {
            $markers = $this->identityMarkers((string) ($row['keywords'] ?? ''));
            $sameName = (string) $row['name'] === $app['fields']['name'];
            $nameCollision = $nameCollision || $sameName;
            if (isset($markers['ids'][$bundle])) {
                $matchingMarkerRows++;
                if ($markers['invalid'] || count($markers['ids']) !== 1) {
                    $contradiction = true;
                } else {
                    $matches[$id] = ['row' => $row, 'adopt' => false];
                }
            } elseif ($sameName && (string) $row['bt1a'] === $app['fields']['bt1a'] &&
                $markers['ids'] === [] && !$markers['invalid']) {
                $matches[$id] = ['row' => $row, 'adopt' => true];
            }
        }
        if ($matchingMarkerRows > 1) { return ['reason' => 'duplicate_existing_bundle_id']; }
        if ($contradiction) { return ['reason' => 'contradictory_existing_bundle_markers']; }
        if (count($matches) > 1) { return ['reason' => 'ambiguous_existing_candidates']; }
        if (count($matches) === 1) { return array_values($matches)[0]; }
        if ($nameCollision) { return ['reason' => 'same_name_without_verified_identity']; }
        return ['row' => null, 'adopt' => false];
    }

    private function versionSkip(array $app, array $row): string
    {
        $newVersion = $app['fields']['nickname'];
        $oldVersion = (string) $row['nickname'];
        if ($newVersion === $oldVersion) { return ''; }
        if ($app['release_ts'] === 0) { return 'version_changed_without_upstream_date'; }
        $numeric = '/\Av?\d+(?:\.\d+){0,3}(?:[-.]?(?:alpha|beta|rc|pre)\d*)?\z/i';
        if (preg_match($numeric, $oldVersion) && preg_match($numeric, $newVersion) &&
            version_compare(ltrim($newVersion, 'vV'), ltrim($oldVersion, 'vV'), '<')) {
            return 'numeric_version_downgrade';
        }
        if ($app['release_ts'] < max(0, (int) $row['updatetime'])) {
            return 'release_older_than_local_update_time';
        }
        return '';
    }

    private function detail(array &$summary, array $app, string $action, string $reason): void
    {
        if (count($summary['details']) < $this->options['max_details']) {
            $summary['details'][] = ['bundle_id' => $app['bundle_id'], 'name' => $app['fields']['name'], 'action' => $action, 'reason' => $reason];
        } else {
            $summary['details_omitted']++;
        }
    }

    private function insert(array $values): int
    {
        $names = array_map(function (string $name): string { return '`' . $name . '`'; }, array_keys($values));
        $statement = $this->query('INSERT INTO ' . $this->table . ' (' . implode(',', $names) . ') VALUES (' .
            implode(',', array_fill(0, count($values), '?')) . ')', array_values($values));
        $statement->closeCursor();
        return (int) $this->pdo->lastInsertId();
    }

    private function update(int $id, array $values): void
    {
        $assignments = array_map(function (string $name): string { return '`' . $name . '`=?'; }, array_keys($values));
        $statement = $this->query('UPDATE ' . $this->table . ' SET ' . implode(',', $assignments) . ' WHERE id=?', array_merge(array_values($values), [$id]));
        $statement->closeCursor();
    }

    public function sync(array $normalizedApps, bool $apply = true): array
    {
        $inputCounts = $this->validate($normalizedApps);
        if ($this->pdo->inTransaction()) { throw new RuntimeException('Use a connection without an active transaction.'); }
        $summary = ['mode' => $apply ? 'apply' : 'dry-run', 'input_apps' => count($normalizedApps),
            'inserted' => 0, 'updated' => 0, 'adopted' => 0, 'unchanged' => 0,
            'skipped_older' => 0, 'conflicts' => 0, 'details' => [], 'details_omitted' => 0];
        $lock = '';
        try {
            if ($this->driver === 'mysql') {
                if ($apply) {
                    $database = (string) $this->scalar('SELECT DATABASE()');
                    if ($database === '') { throw new RuntimeException('No database selected.'); }
                    $lockName = 'alt-stateless:' . substr(hash('sha256', $database . ':' . $this->prefix), 0, 48);
                    if ((int) $this->scalar('SELECT GET_LOCK(?,0)', [$lockName]) !== 1) {
                        throw new RuntimeException('Another stateless sync is running.');
                    }
                    $lock = $lockName;
                }
                if ($this->pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ') === false) {
                    throw new RuntimeException('Cannot set transaction isolation.');
                }
            }
            $this->pdo->beginTransaction();
            $existing = $this->rows('SELECT id,pid,type,name,nickname,image,keywords,bt1a,bt1b,bt2a,bt2b,flag,status,weigh,createtime,updatetime FROM ' .
                $this->table . ($this->driver === 'mysql' && $apply ? ' FOR UPDATE' : ''));
            if ($this->driver === 'mysql') {
                $ddl = $this->rows('SHOW CREATE TABLE ' . $this->table);
                $create = $ddl === [] ? '' : (string) (array_values($ddl[0])[1] ?? '');
                if (preg_match('/\bENGINE\s*=\s*InnoDB\b/i', $create) !== 1) {
                    throw new RuntimeException('The original category table must use InnoDB.');
                }
            }
            $rows = [];
            foreach ($existing as $row) { $rows[(int) $row['id']] = $row; }
            $previewId = -1;
            foreach ($normalizedApps as $app) {
                if ($inputCounts[strtolower($app['bundle_id'])] > 1) {
                    $summary['conflicts']++;
                    $this->detail($summary, $app, 'skip', 'duplicate_input_bundle_id');
                    continue;
                }
                $candidate = $this->candidate($app, $rows);
                if (isset($candidate['reason'])) {
                    $summary['conflicts']++;
                    $this->detail($summary, $app, 'skip', $candidate['reason']);
                    continue;
                }
                $current = $candidate['row'];
                if ($current === null) {
                    $fields = $app['fields'];
                    $values = array_intersect_key($fields, array_flip(['name', 'nickname', 'image', 'keywords', 'bt1a', 'bt1b', 'bt2a', 'flag']));
                    $merged = $this->mergeKeywords($fields['keywords'], $app['bundle_id'], $app['intro'] ?? '', $app['source_url'] ?? '');
                    if (isset($merged['reason'])) {
                        $summary['conflicts']++;
                        $this->detail($summary, $app, 'skip', $merged['reason']);
                        continue;
                    }
                    $values['keywords'] = $merged['value'];
                    $values += ['type' => (string) $this->options['new_app_type'], 'bt2b' => (string) $this->options['new_app_lock'],
                        'status' => (string) $this->options['new_app_status'], 'weigh' => 0, 'pid' => 0,
                        'createtime' => time(), 'updatetime' => $app['release_ts']];
                    $id = $apply ? $this->insert($values) : $previewId--;
                    if ($apply && $id <= 0) { throw new RuntimeException('Inserted application has no ID.'); }
                    $rows[$id] = ['id' => $id] + $values;
                    $summary['inserted']++;
                    continue;
                }
                $reason = $this->versionSkip($app, $current);
                if ($reason !== '') {
                    $summary['skipped_older']++;
                    $this->detail($summary, $app, 'skip_older', $reason);
                    continue;
                }
                $merged = $this->mergeKeywords((string) ($current['keywords'] ?? ''), $app['bundle_id'], $app['intro'] ?? '', $app['source_url'] ?? '');
                if (isset($merged['reason'])) {
                    $summary['conflicts']++;
                    $this->detail($summary, $app, 'skip', $merged['reason']);
                    continue;
                }
                $values = [
                    'name' => $app['fields']['name'], 'nickname' => $app['fields']['nickname'],
                    'bt1a' => $app['fields']['bt1a'],
                    'keywords' => $merged['value'],
                ];
                if ($app['fields']['image'] !== '') { $values['image'] = $app['fields']['image']; }
                if (ltrim($app['fields']['bt2a'], '0') !== '') { $values['bt2a'] = $app['fields']['bt2a']; }
                if ($app['release_ts'] > 0) {
                    $values['updatetime'] = $app['fields']['nickname'] === (string) $current['nickname']
                        ? max($app['release_ts'], (int) $current['updatetime']) : $app['release_ts'];
                }
                $changed = [];
                foreach ($values as $field => $value) {
                    if (!array_key_exists($field, $current) || $current[$field] === null || (string) $current[$field] !== (string) $value) {
                        $changed[$field] = $value;
                    }
                }
                if ($changed === []) {
                    $summary['unchanged']++;
                    continue;
                }
                $id = (int) $current['id'];
                if ($apply) { $this->update($id, $changed); }
                $rows[$id] = array_merge($current, $changed);
                $summary[$candidate['adopt'] ? 'adopted' : 'updated']++;
            }
            if ($apply) { $this->pdo->commit(); }
            else { $this->pdo->rollBack(); }
            return $summary;
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) { $this->pdo->rollBack(); }
            throw $error;
        } finally {
            if ($lock !== '') { $this->scalar('SELECT RELEASE_LOCK(?)', [$lock]); }
        }
    }
}
