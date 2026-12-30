<?php
declare(strict_types=1);
// Selected application writer, with the existing sync module's identity and introduction handling.
final class XgpAppWriter {
    private const INTRO_START = '【上游应用简介】';
    private const INTRO_END = '【本地说明与来源】';
    private const INTRO_TITLE = '应用简介';
    private $pdo, $table, $options;
    private $rows=[], $byBundle=[], $byName=[];
    private $creationOnly;
    public function __construct(PDO $pdo,string $table,array $opts,bool $creationOnly=false){
        $this->pdo=$pdo; $this->table=$table; $this->options=$opts;
        $this->creationOnly=$creationOnly;
        $lock=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
        if($creationOnly){
            // Preserve the same lock order, but keep only the two existence sets.
            $buffered=null;
            if($lock!==''){
                $buffered=defined('Pdo\\Mysql::ATTR_USE_BUFFERED_QUERY')?constant('Pdo\\Mysql::ATTR_USE_BUFFERED_QUERY'):PDO::MYSQL_ATTR_USE_BUFFERED_QUERY;
            }
            $restore=$buffered!==null && $pdo->getAttribute($buffered);
            try {
                if($restore)$pdo->setAttribute($buffered,false);
                $q=$pdo->query('SELECT name,keywords FROM '.$table.' ORDER BY id'.$lock);
                try {
                    while($r=$q->fetch(PDO::FETCH_ASSOC))$this->indexRow($r);
                } finally {
                    $q->closeCursor();
                }
            } finally {
                if($restore)$pdo->setAttribute($buffered,true);
            }
            return;
        }
        $q=$pdo->query('SELECT id,name,nickname,keywords,bt1a,image,bt2a,bt2b,updatetime FROM '.$table.' ORDER BY id'.$lock);
        while ($r=$q->fetch(PDO::FETCH_ASSOC)) $this->indexRow($r);
        $q->closeCursor();
    }
    public function idsForKeywords(string $s):array {
        $m=$this->identityMarkers($s);
        return !$m['invalid'] && count($m['ids'])===1 ? array_keys($m['ids']) : [];
    }
    private function indexRow(array $r):void {
        if($this->creationOnly){
            $this->byName[$r['name']]=true;
            foreach($this->identityMarkers((string)($r['keywords']??''))['ids'] as $k=>$v)$this->byBundle[$k]=true;
            return;
        }
        $id=(int)$r['id'];
        if(isset($this->rows[$id])) {
            $old=$this->rows[$id]; unset($this->byName[$old['name']][$id]);
            foreach ($old['markers']['ids'] as $k=>$v) unset($this->byBundle[$k][$id]);
        }
        $r['markers']=$this->identityMarkers((string)($r['keywords']??''));
        $this->rows[$id]=$r; $this->byName[$r['name']][$id]=true;
        foreach ($r['markers']['ids'] as $k=>$v) $this->byBundle[$k][$id]=true;
    }
    /** Fresh multi-source imports never claim a manually maintained row. */
    public function createSelected(array $a,string $lock,bool $independent):int {
        $bundle=strtolower($a['bundle_id']);$f=$a['fields'];
        if(!$independent && (isset($this->byBundle[$bundle]) || isset($this->byName[$f['name']])))return 0;
        if($bundle!==''){
            $intro=$this->mergeKeywords('', $bundle, $a['intro']??'', $a['source_url']??'');
            if(!isset($intro['value']))return 0;
            $f['keywords']=$intro['value'];
        }else $f['keywords']=trim(($a['intro']??'')."\n\n".$f['keywords']);
        if(strlen($f['keywords'])>65535)return 0;
        $f+=['pid'=>0,'weigh'=>0,'createtime'=>time(),'updatetime'=>$a['release_ts'],'type'=>$a['local_type']??'default','bt2b'=>$lock,'status'=>'normal'];
        $keys=['name','nickname','bt1a','bt1b','bt2a','bt2b','flag','image','keywords','weigh','createtime','updatetime','type','pid','status'];
        $this->pdo->prepare('INSERT INTO '.$this->table.' ('.implode(',',$keys).') VALUES ('.implode(',',array_fill(0,count($keys),'?')).')')->execute(array_map(static function($k)use($f){return $f[$k];},$keys));
        $id=(int)$this->pdo->lastInsertId();
        $this->indexRow(['id'=>$id]+$f);
        return $id;
    }
    public function apply(array $app,?int $mapped,array &$owners,int $itemId,string $initialLock='0'):array {
        if($this->creationOnly)throw new LogicException('The creation-only writer cannot update existing applications');
        if(!in_array($initialLock,['0','1'],true))throw new InvalidArgumentException('Invalid initial lock');
        $bundle=strtolower($app['bundle_id']); $f=$app['fields'];
        $fail=static function($s){return ['result'=>'conflicts','issue'=>$s];};
        $scoped=isset($app['source_key']) && $bundle==='';
        // A name or source-local ID is never evidence for taking ownership of
        // any existing local row. Only the saved subscription link can do that.
        $ids=$scoped ? ($mapped===null?[]:[$mapped]) : array_keys($this->byBundle[$bundle]??[]);
        if($mapped!==null && !isset($this->rows[$mapped])) return ['result'=>'skipped','deleted'=>true,'issue'=>'本地应用已删除，不会自动重新加入'];
        if(count($ids)>1) return $fail('本地有重复的 Bundle ID，未覆盖');
        $id=$ids?(int)$ids[0]:null;
        if ($id!==null && ($this->rows[$id]['markers']['invalid']||count($this->rows[$id]['markers']['ids'])!==($scoped?0:1))) return $fail('本地身份标记不明确');
        if($mapped!==null && $mapped!==$id) return $fail('本地身份标记已变更，未覆盖');
        if ($id===null && !$scoped) {
            $same=array_keys($this->byName[$f['name']]??[]); $matches=[];
            foreach($same as $sid){
                $r=$this->rows[$sid];
                if(!$r['markers']['ids']&&!$r['markers']['invalid']&&$r['bt1a']===$f['bt1a']) $matches[]=$sid;
            }
            if(count($matches)===1) $id=(int)$matches[0];
            elseif($same) return $fail('本地已有同名应用，无法确认身份');
        }
        if ($id!==null && isset($owners[$id]) && $owners[$id]!==$itemId) return $fail('已由其他订阅源管理，未覆盖');
        $r=$id!==null?$this->rows[$id]:null;
        if($r && $this->versionSkip($app,$r)!=='') {
            $result=['result'=>'skipped','issue'=>'保留本地较新版本或无法比较的版本'];
            if($ids)$result['id']=$id; // do not claim a legacy unmarked row until safely adopted
            return $result;
        }
        $extra=[];
        if($scoped){
            $text=trim(($app['intro']??'')."\n\n".$f['keywords']);
            // Replace only text that still matches the last successful write.
            // Preserve an operator's changes, and do not erase a missing intro.
            $current=(string)($r['keywords']??'');
            if(!$r || ($text!=='' && hash('sha256',$current)===($app['description_hash']??null))){
                $extra['description_hash']=hash('sha256',$text);
            }else $text=$current;
        }else{
            $merged=$this->mergeKeywords($r?(string)$r['keywords']:$f['keywords'],$bundle,$app['intro']??'', $app['source_url']??'');
            if(isset($merged['reason'])) return $fail('简介或身份标记无法安全合并');
            $text=$merged['value'];
        }
        $values=['name'=>$f['name'],'nickname'=>$f['nickname'],'bt1a'=>$f['bt1a'],'keywords'=>$text];
        if($r){
            if($f['image']!=='') $values['image']=$f['image'];
            if(ltrim($f['bt2a'],'0')!=='') $values['bt2a']=$f['bt2a'];
            if($app['release_ts']>0) $values['updatetime']=$f['nickname']===$r['nickname']?max((int)$r['updatetime'],$app['release_ts']):$app['release_ts'];
            $changes=[];
            foreach($values as $k=>$v) if(!isset($r[$k]) || (string)$r[$k] !== (string)$v) $changes[$k]=$v;
            if($changes) {
                $sql='UPDATE '.$this->table.' SET '.implode('=?,',array_keys($changes)).'=? WHERE id=?';
                $this->pdo->prepare($sql)->execute(array_merge(array_values($changes),[$id]));
                $this->indexRow(array_merge($r,$changes));
            }
        } else {
            $values+=['image'=>$f['image'],'bt1b'=>$f['bt1b'],'bt2a'=>$f['bt2a'],'flag'=>$f['flag'],'pid'=>0,'weigh'=>0,'createtime'=>time(),'updatetime'=>$app['release_ts'],
            'type'=>$app['local_type']??'default', 'bt2b'=>$initialLock,'status'=>'normal'];
            $sql='INSERT INTO '.$this->table.' ('.implode(',',array_keys($values)).') VALUES ('.implode(',',array_fill(0,count($values),'?')).')';
            $this->pdo->prepare($sql)->execute(array_values($values)); $id=(int)$this->pdo->lastInsertId();
            $this->indexRow(['id'=>$id]+$values);
        }
        $owners[$id]=$itemId;
        return ['result'=>'applied','id'=>$id,'issue'=>'','created'=>$r===null,
            'local_lock'=>$r===null?$initialLock:((string)($r['bt2b']??'')==='1'?'1':'0')]+$extra;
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

    private function versionSkip(array $app, array $row): string
    {
        $newVersion = $app['fields']['nickname'];
        $oldVersion = (string) $row['nickname'];
        if ($newVersion === $oldVersion) { return ''; }
        $numeric = '/\Av?\d+(?:\.\d+){0,3}(?:[-.]?(?:alpha|beta|rc|pre)\d*)?\z/i';
        if ($app['release_ts'] === 0) {
            // Some flat catalogs omit dates. Only a strictly higher,
            // comparable version is sufficient for an undated local-key app.
            if(isset($app['source_key']) && preg_match($numeric,$oldVersion) && preg_match($numeric,$newVersion) &&
                version_compare(ltrim($newVersion,'vV'),ltrim($oldVersion,'vV'),'>'))return '';
            return 'version_changed_without_upstream_date';
        }
        if (preg_match($numeric, $oldVersion) && preg_match($numeric, $newVersion) &&
            version_compare(ltrim($newVersion, 'vV'), ltrim($oldVersion, 'vV'), '<')) {
            return 'numeric_version_downgrade';
        }
        if ($app['release_ts'] < max(0, (int) $row['updatetime'])) {
            return 'release_older_than_local_update_time';
        }
        return '';
    }

}
