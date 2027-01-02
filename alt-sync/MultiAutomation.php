<?php
declare(strict_types=1);

/** Durable, single shared task. Only explicit POST/CLI actions create its table. */
trait XgpMultiAutomation {
    private $taskReady=false;
    private function hasMultiTask():bool {
        return $this->taskReady || ($this->taskReady=$this->tableExists('xgp_multi_task'));
    }
    private function ensureMultiTask():void {
        if($this->hasMultiTask())return;
        if(!$this->multiSettings()['enabled'])$this->error('请先开启多源聚合');
        $end=$this->mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4':'';
        $this->db->exec("CREATE TABLE IF NOT EXISTS {$this->mt('task')} (id INTEGER PRIMARY KEY,payload MEDIUMTEXT NOT NULL,run_id CHAR(32) NOT NULL,revision BIGINT NOT NULL,task_state VARCHAR(12) NOT NULL,lease_token CHAR(32) NOT NULL DEFAULT '',lease_until BIGINT NOT NULL DEFAULT 0,watch_until BIGINT NOT NULL DEFAULT 0)$end");
        $this->taskReady=true;
    }
    private function taskRow():?array {
        if(!$this->hasMultiTask())return null;
        return $this->query("SELECT * FROM {$this->mt('task')} WHERE id=1")->fetch(PDO::FETCH_ASSOC)?:null;
    }
    public function multiTask():?array {
        return $this->readMultiTask();
    }
    private function readMultiTask(?string &$previous=null):?array {
        $row=$this->taskRow();
        if(!$row)return null;
        $previous=$row['payload'];
        $run=json_decode($previous,true,512,JSON_THROW_ON_ERROR);
        $run['background']=(int)$row['watch_until']>time();
        return $run;
    }
    /** The UI and old workers still see an ordinary complete JSON document.
     * Copy only an exact, unchanged span from the locked row. Queue hashes and
     * item IDs are ASCII; the surrounding UTF-8 strings use byte offsets. */
    private static function checkpointParts(string $old,string $new):?array {
        if(strlen($new)<4096 || strlen($old)<4096)return null;
        $a=strpos($old,'"queue":{');$b=strpos($new,'"queue":{');
        if($a===false || $b===false)return null;
        $i=strpos($old,'},"started":',$a);$j=strpos($new,'},"started":',$b);
        if($i===false || $j===false)return null;
        // Entries may be deferred at the front. Align by the tail, then
        // allow a bounded number of changed entries without diffing every ID.
        $common=min($i-$a-9,$j-$b-9);
        foreach([0,512,2048,8192,32768] as $skip){
            $length=$common-$skip;
            if($length<3072)break;
            $pos=$j-$length;
            if(ord($new[$pos])>=128)continue;
            if(substr_compare($old,substr($new,$pos,$length),$i-$length,$length)!==0)continue;
            return [substr($new,0,$pos),$i-$length,$length,substr($new,$j)];
        }
        return null;
    }

    private function writeMultiTask(array $run,?string $previous=null):void {
        $json=json_encode($run,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        if(strlen($json)>12000000)$this->error('自动任务过大，请分批提交');
        // Called only by a claimed worker, inside tx(), after the lease and
        // revision check. No DDL, relaxed durability, or changes to SQL logging.
        if($this->mysql && $previous!==null && ($parts=self::checkpointParts($previous,$json))!==null){
            [$head,$offset,$length,$tail]=$parts;
            $sql="UPDATE {$this->mt('task')} SET payload=CONCAT(?,SUBSTRING(CAST(payload AS BINARY),?,?),?),revision=?,task_state=? WHERE id=1 AND run_id=? AND revision=? AND SHA2(CAST(payload AS BINARY),256)=?";
            $args=[$head,$offset+1,$length,$tail,$run['seq'],$run['state'],$run['id'],$run['seq']-1,hash('sha256',$previous)];
            if($this->query($sql,$args)->rowCount()!==1)
                $this->error('另一个同步或编辑操作正在进行，请稍后重试');
            if(!hash_equals(hash('sha256',$json),(string)$this->value("SELECT SHA2(CAST(payload AS BINARY),256) FROM {$this->mt('task')} WHERE id=1")))
                throw new RuntimeException('自动任务进度校验失败，已回滚');
            return;
        }
        $args=[$json,$run['id'],$run['seq'],$run['state']];
        if($this->value("SELECT 1 FROM {$this->mt('task')} WHERE id=1"))$this->query("UPDATE {$this->mt('task')} SET payload=?,run_id=?,revision=?,task_state=? WHERE id=1",$args);
        else $this->query("INSERT INTO {$this->mt('task')}(id,payload,run_id,revision,task_state) VALUES(1,?,?,?,?)",$args);
    }
    private function taskEnvelope(array $job):array {
        foreach(['created','updated','switched','restored','conflicts'] as $key)$job[$key]=$job[$key]??0;
        return ['id'=>bin2hex(random_bytes(16)),'seq'=>0,'state'=>$job['finished']?'done':'active',
            'background'=>true,'at'=>time(),'error'=>'','job'=>$job];
    }
    public function startMultiTask(string $scope,int $sid=0):array {
        if(!in_array($scope,['all','source','issues','pending'],true))$this->error('请选择有效的检测范围');
        $job=$this->startMultiScan($scope,$sid);
        $this->prepareProbeNotes();
        $this->ensureMultiTask();
        return $this->tx(function()use($job){
            $old=$this->multiTask();
            if($old && in_array($old['state'],['active','paused'],true))$this->error('已有自动任务，请继续或取消后再开始');
            $run=$this->taskEnvelope($job);$this->writeMultiTask($run);return $run;
        });
    }
    /** Migrate an in-flight pre-upgrade admin task only on its next authorized POST. */
    public function adoptMultiTask(array $old):array {
        $this->ensureMultiTask();
        return $this->tx(function()use($old){
            $run=$this->multiTask();
            if($run)return $run;
            $run=$this->taskEnvelope($old['job']);
            $run['id']=$old['id'];$run['state']=$old['state'];$run['seq']=$old['seq'];
            $this->writeMultiTask($run);return $run;
        });
    }
    /** Rebuild from current permitted URLs; never carry an old alias into a new snapshot. */
    private function resumeScan(array $next,array $before):array {
        $next['queue']=array_replace(array_intersect_key($before['queue'],$next['queue']),$next['queue']);
        foreach(['done','ok','missing','retry','uncertain','skipped'] as $key)$next[$key]+=$before[$key];
        $next['total']+=$before['done'];
        foreach(['created','updated','switched','restored','conflicts'] as $key)$next[$key]=$before[$key]??0;
        $next['reason_counts']=$before['reason_counts']??[];
        $next['automatic']=$before['automatic']??false;
        $next['replacements']=($next['replacements']??0)+max(0,($before['replacements']??0)-count($before['change_ids']??[]));
        return $next;
    }
    /** IDs came from a committed subscription choice, never from a worker request. */
    public function enqueueMultiTask(array $ids,bool $explicit=true):?array {
        if(!$ids || !$this->multiSettings()['enabled'] || !$this->multiSettings()['checks'])return null;
        $this->ensureMultiTask();
        return $this->tx(fn()=>$this->queueSelection($ids,$explicit,!$explicit));
    }
    /** Inside the source edit transaction. An explicit initial subscription
     * can start new work while retaining a previous task's ID and counts. */
    private function queueSelection(array $ids,bool $explicit,bool $preserveProgress,array $refreshed=[]):?array {
        $old=$this->multiTask();
        $pending=$old && in_array($old['state'],['active','paused'],true);
        if(!$explicit && $old && ($old['state']==='cancelled' || ($pending && empty($old['job']['automatic']))))return $old;
        // Keep unfinished subscriptions ahead of newly discovered ones.
        $take=[];
        if($pending)foreach($old['job']['queue'] as $keys)
            foreach($keys as $id)$take[abs((int)$id)]=true;
        $preserve=$explicit?null:$take;
        foreach($ids as $id)$take[(int)$id]=true;
        unset($take[0]);
        $job=$this->startMultiScan('selected',0,array_keys($take),$preserve,$refreshed,$pending?($old['job']['change_ids']??[]):[]);$job['automatic']=true;
        if(!$explicit && !$pending && !$job['total'])return $old;
        if($pending && $preserveProgress)$job=$this->resumeScan($job,$old['job']);
        elseif($pending)$job['queue']=array_replace(array_intersect_key($old['job']['queue'],$job['queue']),$job['queue']);
        $run=$this->taskEnvelope($job);
        if($pending && ($preserveProgress || $old['state']==='paused')){
            $run['id']=$old['id'];$run['seq']=$old['seq']+1;
            if(!$job['finished']){$run['state']=$old['state'];$run['error']=$old['error']??'';}
            elseif($preserveProgress)$this->logMultiScanCompletion($job);
        }
        $this->writeMultiTask($run);return $run;
    }
    public function queueMultiSource(int $sid):?array {
        return $this->queueMultiSources([$sid]);
    }
    /** One queue snapshot for the entire refresh, not one per feed. */
    public function queueMultiSources(array $sids):?array {
        $cfg=$this->multiSettings();
        if(!$sids || !$cfg['enabled'] || !$cfg['checks'])return null;
        $where=implode(',',array_unique(array_map('intval',$sids)));
        $ids=$this->query("SELECT i.id FROM {$this->itemTable} i LEFT JOIN {$this->mt('links')} l ON l.item_id=i.id
            WHERE i.source_id IN ($where) AND i.state='subscribed' AND i.present=1 AND i.local_app_id IS NULL AND COALESCE(l.app_id,0)=0")->fetchAll(PDO::FETCH_COLUMN);
        $this->ensureMultiTask();
        return $this->tx(fn()=>$this->queueSelection($ids,false,true,$sids));
    }
    /** Catch up just this feed's untested replacements. Never start a second
     * queue or touch a paused, cancelled or manually started scan. */
    public function queueChangedSource(int $sid):?array {
        if($sid<=0 || !$this->hasMultiTask())return null;
        $lane=$this->takeJobLock('batch');
        if($lane===null)$this->error('正在处理其他检测批次，请稍后再试');
        try{
            return $this->tx(function()use($sid){
                $old=$this->multiTask();
                if($old && $old['state']!=='done')$this->error('已有检测任务，请先核对进度');
                return $this->queueSelection([],false,true,[$sid]);
            });
        }finally{$this->releaseJobLock($lane);}
    }
    public function controlMultiTask(string $id,string $command):array {
        return $this->tx(function()use($id,$command){
            $run=$this->multiTask();
            if(!$run || !hash_equals($run['id'],$id))$this->error('任务已变化，请刷新后查看');
            if(!in_array($run['state'],['active','paused'],true))$this->error('这次任务已经结束');
            if(!in_array($command,['pause','resume','cancel'],true))$this->error('无效的任务操作');
            $run['state']=['pause'=>'paused','resume'=>'active','cancel'=>'cancelled'][$command];
            $run['seq']++;$run['at']=time();$run['error']='';
            if($command==='cancel')$run['job']['queue']=[];
            $this->writeMultiTask($run);return $run;
        });
    }
    // All production entry points share the same database and table prefix.
    // Never hold the short edit/transaction lock during upstream requests.
    private function takeJobLock(string $role,int $wait=0):?string {
        if(!$this->mysql)return ''; // SQLite fixtures use the durable task lease.
        $name='xgp-'.$role.':'.substr(hash('sha256',$this->value('SELECT DATABASE()').':'.$this->prefix),0,48);
        $acquired=$this->value('SELECT GET_LOCK(?,?)',[$name,$wait]);
        if((string)$acquired==='0')return null;
        if((string)$acquired!=='1')throw new RuntimeException('无法取得订阅任务锁');
        return $name;
    }
    private function releaseJobLock(string $name):void {
        if($name!=='')$this->value('SELECT RELEASE_LOCK(?)',[$name]);
    }
    public static function releaseIdleMemory():void {
        if(memory_get_usage(true)<16*1024*1024)return;
        if(function_exists('gc_collect_cycles'))gc_collect_cycles();
        if(function_exists('gc_mem_caches'))gc_mem_caches();
    }
    /** Serialize only this site's refresh and heavy detection work. */
    public function scheduledSync(callable $refresh):?int {
        $scheduler=$this->takeJobLock('refresh');
        if($scheduler===null)return null;
        try{
            $lane=$this->takeJobLock('batch',35);
            if($lane===null)throw new RuntimeException('订阅检测仍在运行，本轮没有刷新目录');
            try{$code=$refresh();}
            finally{$this->releaseJobLock($lane);self::releaseIdleMemory();}
            // A single ordinary cron job must still make progress on hosts
            // without proc_open or a supervisor. Never fork from the scheduler.
            if($this->installed() && $this->hasMultiTask() &&
                $this->value("SELECT 1 FROM {$this->mt('task')} WHERE id=1 AND task_state='active' AND watch_until<=?",[time()])){
                $this->workMultiTask(20);
            }
            return $code;
        }finally{$this->releaseJobLock($scheduler);}
    }
    /** One lane per batch; pending refreshes can start between batches. */
    public function workMultiTask(int $seconds=0):void {
        if(!$this->hasMultiTask())return;
        $end=microtime(true)+max(0,min(45,$seconds));
        do{
            if(!$this->value("SELECT 1 FROM {$this->mt('task')} WHERE id=1 AND task_state='active' AND lease_until<=?",[time()])){
                $this->scanIndex=null;
                return;
            }
            $lane=$this->takeJobLock('batch');
            if($lane===null)return;
            try{$progress=$this->workOneBatch();}
            finally{$this->releaseJobLock($lane);self::releaseIdleMemory();}
            if(!$progress || !$seconds || microtime(true)>=$end)return;
            usleep(200000);
        }while(microtime(true)<$end);
    }
    private function workOneBatch():bool {
        $token=bin2hex(random_bytes(16));
        $claimed=$this->tx(function()use($token){
            // Claim atomically from indexed metadata. Load the queue only after winning.
            return $this->query("UPDATE {$this->mt('task')} SET lease_token=?,lease_until=? WHERE id=1 AND task_state='active' AND lease_until<=?",[$token,time()+90,time()])->rowCount()===1;
        });
        if(!$claimed)return false;
        try{
            $previous=null;
            $run=$this->readMultiTask($previous);if(!$run || $run['state']!=='active')return false;
            $id=$run['id'];$seq=$run['seq'];
            $fresh=function()use($id,$seq,$token):bool{
                $row=$this->query("SELECT run_id,revision,task_state,lease_token,lease_until FROM {$this->mt('task')} WHERE id=1")->fetch(PDO::FETCH_ASSOC);
                return $row && $row['lease_token']===$token && (int)$row['lease_until']>time()
                    && $row['run_id']===$id && (int)$row['revision']===$seq && $row['task_state']==='active';
            };
            $this->query("UPDATE {$this->mt('task')} SET lease_until=? WHERE id=1 AND lease_token=?",[time()+90,$token]);
            try{
                $this->scanRunId=$id;
                $before=$run['job'];$run['job']=$this->stepMultiScan($before,true,$fresh);
                if($run['job']['stopped'] || $run['job']['finished'])$this->scanIndex=null;
                // A routine feed refresh changes revisions. Re-snapshot only
                // the remaining IDs; never replay already completed work.
                if($run['job']['stopped'] && $fresh()){
                    $cfg=$this->multiSettings();
                    if($cfg['enabled'] && $cfg['checks']){
                        $ids=[];foreach($before['queue'] as $keys)foreach($keys as $key)$ids[abs((int)$key)]=true;
                        $run['job']=$this->resumeScan($this->startMultiScan('selected',0,array_keys($ids),null,[],$before['change_ids']??[]),$before);
                    }else{$run['job']=$before;$run['state']='paused';$run['error']='检测开关已关闭，请开启后继续任务。';}
                }
                if($run['job']['finished'] && $run['state']==='active')$run['state']='done';
            }catch(Throwable $e){
                if($this->multiTaskBusy($e))throw $e;
                $run['state']='paused';$run['error']='本批处理未完成，请查看异常或继续重试。';
                error_log('Subscription automatic task failed: '.get_class($e));
            }
            // If another request owns every URL in this batch, don't busy-loop
            // or rewrite the queue. Leave the original checkpoint for the next run.
            if($run['state']==='active' && $run['job']===$before)return false;
            return $this->tx(function()use(&$run,$fresh,$previous){
                if(!$fresh())return false;
                if($run['state']==='done')$this->logMultiScanCompletion($run['job']);
                $run['seq']++;$run['at']=time();$this->writeMultiTask($run,$previous);return true;
            });
        }finally{
            $this->scanRunId=null;
            if(($run['state']??'')!=='active')$this->scanIndex=null;
            $this->query("UPDATE {$this->mt('task')} SET lease_token='',lease_until=0 WHERE id=1 AND lease_token=?",[$token]);
        }
    }
    /** Web saves may drain the current queue, never start a permanent service. */
    public function kickMultiWorker():bool {
        if(isset($this->opts['multi_worker']))return (bool)($this->opts['multi_worker'])();
        if(!$this->hasMultiTask())return false;
        $until=$this->value("SELECT watch_until FROM {$this->mt('task')} WHERE id=1 AND task_state='active'");
        if($until===false)return false;
        if((int)$until>time())return true;
        if(PHP_OS_FAMILY==='Windows' || !function_exists('proc_open') || !function_exists('proc_close'))return false;
        $php=PHP_BINDIR.'/php';if(!is_executable($php))return false;
        $line='nohup '.escapeshellarg($php).' -d session.auto_start=0 '.escapeshellarg(__DIR__.'/subscription-worker.php').' --drain </dev/null >/dev/null 2>&1 &';
        $p=@proc_open(['/bin/sh','-c',$line],[0=>['file','/dev/null','r'],1=>['file','/dev/null','a'],2=>['file','/dev/null','a']],$pipes,__DIR__);
        return is_resource($p) && proc_close($p)===0;
    }
    private function multiTaskBusy(Throwable $e):bool {
        return $e instanceof XgpSubscriptionException && $e->getMessage()==='另一个同步或编辑操作正在进行，请稍后重试';
    }
    /** One resident consumer, including while the browser is closed. */
    public function watchMultiTasks(int $seconds=3600,bool $untilIdle=false):void {
        $lock=$this->takeJobLock('worker');
        if($lock===null)return;
        $until=microtime(true)+max(1,min(86400,$seconds));
        $heartbeat=0;
        try{
            do{
                $ready=$this->hasMultiTask();
                if($untilIdle && (!$ready || $this->value("SELECT task_state FROM {$this->mt('task')} WHERE id=1")!=='active'))return;
                if($ready && time()>=$heartbeat){
                    $this->query("UPDATE {$this->mt('task')} SET watch_until=? WHERE id=1",[time()+90]);
                    $heartbeat=time()+15;
                }
                try{$this->workMultiTask(0);}catch(Throwable $e){if(!$this->multiTaskBusy($e))throw $e;}
                usleep(1000000);
            }while($seconds===0 || microtime(true)<$until);
        }finally{
            try{
                if($this->hasMultiTask())$this->query("UPDATE {$this->mt('task')} SET watch_until=0 WHERE id=1");
            }finally{$this->releaseJobLock($lock);}
        }
    }
}
