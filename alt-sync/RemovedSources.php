<?php
declare(strict_types=1);

/** Removed source manifests are independent of the synced catalog and contain no request data. */
trait XgpRemovedSources {
    private function archiveTable(bool $items=false):string {
        return chr(96).$this->prefix.($items?'xgp_sub_saved':'xgp_sub_archive').chr(96);
    }
    private function hasRemovedSources():bool {
        return $this->tableExists('xgp_sub_archive') && $this->tableExists('xgp_sub_saved');
    }
    private function ensureRemovedSources():void {
        if($this->hasRemovedSources())return;
        // MySQL DDL must precede, never interrupt, the removal transaction.
        if($this->db->inTransaction())throw new LogicException('Archive setup inside transaction');
        $pk=$this->mysql?'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY':'INTEGER PRIMARY KEY AUTOINCREMENT';
        $end=$this->mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4':'';
        $this->db->exec("CREATE TABLE IF NOT EXISTS {$this->archiveTable()} (
            id $pk, source_id BIGINT NOT NULL, name VARCHAR(120) NOT NULL,
            removed_at BIGINT NOT NULL, total INTEGER NOT NULL)$end");
        $this->db->exec("CREATE TABLE IF NOT EXISTS {$this->archiveTable(true)} (
            archive_id BIGINT NOT NULL, app_id BIGINT NOT NULL, name VARCHAR(100) NOT NULL,
            version VARCHAR(50) NOT NULL, bundle_hash CHAR(64) NOT NULL,
            app_hash CHAR(64) NOT NULL, guard VARCHAR(24) NOT NULL,
            PRIMARY KEY(archive_id,app_id))$end");
    }
    private function archiveLock():string {
        return $this->mysql && $this->db->inTransaction()?' FOR UPDATE':'';
    }
    private static function archivedAppHash(array $app):string {
        // Ordinary downloads are not editorial changes.
        unset($app['cs'],$app['cstime']);
        ksort($app);
        foreach($app as &$v)if($v!==null)$v=(string)$v;
        return hash('sha256',serialize($app));
    }
    /** Current references include paused sources and retained bindings, even when their items are excluded. */
    private function sourceReferences(int $except=0):array {
        $ids=$bundles=[];
        $hasMulti=$this->hasMulti();
        $field=$hasMulti?'l.app_id':'NULL AS app_id';
        $join=$hasMulti?"LEFT JOIN {$this->mt('links')} l ON l.item_id=i.id":'';
        $q=$this->query("SELECT i.state,i.bundle,i.local_app_id,$field FROM {$this->itemTable} i $join
            WHERE i.source_id<>?".$this->archiveLock(),[$except]);
        while($r=$q->fetch(PDO::FETCH_ASSOC)){
            if($r['local_app_id'])$ids[(int)$r['local_app_id']]=true;
            if($r['app_id'])$ids[(int)$r['app_id']]=true;
            if($r['state']==='subscribed')$bundles[hash('sha256',$r['bundle'])]=true;
        }
        return [$ids,$bundles];
    }
    /** Query at most one small page of full application bodies at a time. */
    private function localArchiveRows(array $ids):array {
        if(!$ids)return [];
        $ph=implode(',',array_fill(0,count($ids),'?'));
        $q=$this->query("SELECT * FROM {$this->appsTable} WHERE id IN ($ph) ORDER BY id".$this->archiveLock(),$ids);
        $rows=[];
        while($row=$q->fetch(PDO::FETCH_ASSOC)){
            $rows[(int)$row['id']]=[
                'name'=>$row['name'],'version'=>(string)($row['nickname']??''),
                'app_hash'=>self::archivedAppHash($row),
                'url_hash'=>isset($row['bt1a'])?hash('sha256',$row['bt1a']):null
            ];
        }
        return $rows;
    }
    private function removalCandidates(int $sid):array {
        $multi=$this->hasMulti();
        $fields=$multi?'l.app_id,l.mode,m.active_item,m.active_url_hash':'NULL AS app_id';
        $joins=$multi?"LEFT JOIN {$this->mt('links')} l ON l.item_id=i.id
            LEFT JOIN {$this->mt('apps')} m ON m.app_id=i.local_app_id":'';
        $last=0;$found=[];
        do{
            $batch=$this->all("SELECT i.id,i.bundle,i.local_app_id,i.payload,$fields
                FROM {$this->itemTable} i $joins WHERE i.source_id=? AND i.state='subscribed' AND i.id>?
                ORDER BY i.id LIMIT 100".$this->archiveLock(),[$sid,$last]);
            $ids=[];
            foreach($batch as $r){
                $last=(int)$r['id'];
                if($r['local_app_id'])$ids[(int)$r['local_app_id']]=true;
                if($r['app_id'])$ids[(int)$r['app_id']]=true;
            }
            $local=$this->localArchiveRows(array_keys($ids));
            foreach($batch as $r){
                $data=json_decode($r['payload'],true,512,JSON_THROW_ON_ERROR);
                $bundle=hash('sha256',$r['bundle']);
                foreach(array_unique([(int)$r['local_app_id'],(int)$r['app_id']]) as $id){
                    if(!$id || !isset($local[$id]))continue;
                    if(isset($found[$id])){
                        $found[$id]['bundles'][$bundle]=true;
                        $found[$id]['guard']='ambiguous';
                        continue;
                    }
                    $app=$local[$id];$guard='';
                    $active=$multi && (int)$r['active_item']===(int)$r['id'];
                    // Scoped keys can only create new local records. A historical real
                    // Bundle ID could have matched a hand-entered app, even if it later
                    // became a primary multi-source candidate.
                    if(($r['mode']??'')==='manual' ||
                        (isset($data['_created_app']) && $data['_created_app']!==$id))$guard='adopted';
                    elseif((int)$r['local_app_id']!==$id || (!isset($data['_created_app']) && $r['bundle'][0]!=='@'))$guard='unknown';
                    elseif($app['name']!==$data['fields']['name'] || ($app['url_hash']!==null &&
                        $app['url_hash']!==($active?$r['active_url_hash']:hash('sha256',$data['fields']['bt1a']))))$guard='edited';
                    unset($app['url_hash']);
                    $found[$id]=$app+['guard'=>$guard,'bundles'=>[$bundle=>true]];
                }
            }
        }while(count($batch)===100);
        ksort($found,SORT_NUMERIC);
        return $found;
    }
    private function archiveSourceApps(array $source):int {
        $rows=$this->removalCandidates((int)$source['id']);
        if(!$rows)return 0;
        $this->query("INSERT INTO {$this->archiveTable()} (source_id,name,removed_at,total) VALUES (?,?,?,?)",
            [$source['id'],$source['name'],time(),count($rows)]);
        $archive=(int)$this->db->lastInsertId();
        foreach(array_chunk($rows,100,true) as $batch){
            $args=[];
            foreach($batch as $id=>$r){
                array_push($args,$archive,$id,$r['name'],$r['version'],array_key_first($r['bundles']),$r['app_hash'],$r['guard']);
            }
            $ph=implode(',',array_fill(0,count($batch),'(?,?,?,?,?,?,?)'));
            $this->query("INSERT INTO {$this->archiveTable(true)} (archive_id,app_id,name,version,bundle_hash,app_hash,guard) VALUES $ph",$args);
        }
        return $archive;
    }
    private function archivedSourceRows(string $suffix,array $args):array {
        $rows=$this->all("SELECT a.*,(SELECT COUNT(*) FROM {$this->archiveTable(true)} i WHERE i.archive_id=a.id) AS remaining
            FROM {$this->archiveTable()} a $suffix",$args);
        foreach($rows as &$r)foreach(['id','source_id','total','remaining','removed_at'] as $field)$r[$field]=(int)$r[$field];
        return $rows;
    }
    public function removedSources(int $page=1,int $perPage=20):array {
        if(!$this->hasRemovedSources())return ['total'=>0,'rows'=>[]];
        $perPage=max(1,min(200,$perPage));$offset=(max(1,min(1000000,$page))-1)*$perPage;
        return ['total'=>(int)$this->value("SELECT COUNT(*) FROM {$this->archiveTable()}"),
            'rows'=>$this->archivedSourceRows("ORDER BY a.id DESC LIMIT $perPage OFFSET $offset",[])];
    }
    private function archivedSource(int $archiveId):array {
        if($archiveId>0 && $this->hasRemovedSources()){
            $rows=$this->archivedSourceRows('WHERE a.id=?'.$this->archiveLock(),[$archiveId]);
            if($rows)return $rows[0];
        }
        $this->error('这份应用清单不存在或已移除，请刷新。');
    }
    private function archivedRows(int $archiveId):Generator {
        [$linked,$bundles]=$this->sourceReferences();
        if($this->hasMulti()){
            $q=$this->query("SELECT app_id FROM {$this->mt('apps')} WHERE active_item<>0 OR locked_item<>0".$this->archiveLock());
            while(($id=$q->fetchColumn())!==false)$linked[(int)$id]=true;
        }
        $last=0;
        do{
            $rows=$this->all("SELECT * FROM {$this->archiveTable(true)} WHERE archive_id=? AND app_id>?
                ORDER BY app_id LIMIT 100".$this->archiveLock(),[$archiveId,$last]);
            $current=$this->localArchiveRows(array_column($rows,'app_id'));
            foreach($rows as $r){
                $id=$last=(int)$r['app_id'];
                $state='protected';
                if(!isset($current[$id])){
                    $state='missing';$reason='本地应用已不存在';
                }elseif(isset($linked[$id]) || isset($bundles[$r['bundle_hash']]))$reason='其他订阅仍在使用';
                elseif($r['guard']==='adopted')$reason='手动关联或原有应用';
                elseif($r['guard']==='edited' || $current[$id]['app_hash']!==$r['app_hash'])$reason='本地应用已修改';
                elseif($r['guard']!=='')$reason='无法确认由此源新建';
                else{$state='available';$reason='仅此源使用';}
                yield ['id'=>$id,'name'=>$r['name'],'version'=>$r['version'],'state'=>$state,'reason'=>$reason,
                    'signature'=>$r['app_hash']];
            }
        }while(count($rows)===100);
    }
    public function removedApps(int $archiveId,int $page=1,int $perPage=20,string $q=''):array {
        $result=['archive'=>$this->archivedSource($archiveId),'total'=>0,'available'=>0,'protected'=>0,'missing'=>0,'rows'=>[]];
        $q=trim($q);$perPage=max(1,min(200,$perPage));$offset=(max(1,min(1000000,$page))-1)*$perPage;
        foreach($this->archivedRows($archiveId) as $row){
            ++$result[$row['state']];
            if($q!=='' && stripos($row['name'],$q)===false && stripos($row['version'],$q)===false && (string)$row['id']!==ltrim($q,'#'))continue;
            if($result['total']++<$offset || count($result['rows'])>=$perPage)continue;
            unset($row['signature']);$result['rows'][]=$row;
        }
        return $result;
    }
    private function archivePlan(int $archiveId,string $action,array $ids):array {
        $archive=$this->archivedSource($archiveId);
        if(!in_array($action,['selected','all','forget'],true) || ($action!=='selected' && $ids) || count($ids)>200)$this->error('清理范围无效。');
        $requested=$action==='selected'?array_fill_keys($this->checkedIds($ids),true):[];
        $targets=[];$names=[];$proof=hash_init('sha256');
        hash_update($proof,serialize([$archive,$action]));
        if($action!=='forget'){
            foreach($this->archivedRows($archiveId) as $row){
                if($action==='selected' && !isset($requested[$row['id']]))continue;
                hash_update($proof,serialize($row));
                if($row['state']!=='available')continue;
                $targets[]=$row['id'];
                if(count($names)<10)$names[]=$row['name'];
            }
            if(!$targets || ($requested && count($requested)!==count($targets)))$this->error('选择中包含其他来源、已受保护或不存在的应用，请刷新。');
        }
        return [['archive'=>$archive,'action'=>$action,'count'=>count($targets),'names'=>$names,'fingerprint'=>hash_final($proof)],$targets];
    }
    public function previewRemovedApps(int $archiveId,string $action,array $ids=[]):array {
        return $this->archivePlan($archiveId,$action,$ids)[0];
    }
    private function deleteExclusiveApps(array $ids):void {
        // Unlike application management, removing a source must never exclude other subscriptions.
        foreach(array_chunk($ids,200) as $chunk){
            $ph=implode(',',array_fill(0,count($chunk),'?'));
            if($this->hasMulti())$this->query("DELETE FROM {$this->mt('apps')} WHERE app_id IN ($ph)",$chunk);
            if($this->query("DELETE FROM {$this->appsTable} WHERE id IN ($ph)",$chunk)->rowCount()!==count($chunk))$this->error('应用删除未完整执行，本次操作已撤销');
        }
    }
    public function confirmRemovedApps(int $archiveId,string $action,array $ids,string $fingerprint):array {
        return $this->tx(function()use($archiveId,$action,$ids,$fingerprint){
            [$plan,$targets]=$this->archivePlan($archiveId,$action,$ids);
            if(!hash_equals($plan['fingerprint'],$fingerprint))$this->error('应用或来源已变化，请重新确认清理范围。');
            if($action==='forget'){
                $this->query("DELETE FROM {$this->archiveTable(true)} WHERE archive_id=?",[$archiveId]);
                $this->query("DELETE FROM {$this->archiveTable()} WHERE id=?",[$archiveId]);
            }else{
                $this->deleteExclusiveApps($targets);
                foreach(array_chunk($targets,200) as $chunk){
                    $ph=implode(',',array_fill(0,count($chunk),'?'));
                    if($this->query("DELETE FROM {$this->archiveTable(true)} WHERE archive_id=? AND app_id IN ($ph)",
                        array_merge([$archiveId],$chunk))->rowCount()!==count($chunk))$this->error('清单已变化，本次清理已撤销。');
                }
            }
            return ['deleted'=>count($targets),'forgotten'=>$action==='forget'];
        });
    }
}
