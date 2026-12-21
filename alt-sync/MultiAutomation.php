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
        $row=$this->taskRow();
        if(!$row)return null;
        $run=json_decode($row['payload'],true,512,JSON_THROW_ON_ERROR);
        $run['background']=(int)$row['watch_until']>time();
        return $run;
    }
    private function writeMultiTask(array $run):void {
        $json=json_encode($run,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        if(strlen($json)>12000000)$this->error('自动任务过大，请分批提交');
        $args=[$json,$run['id'],$run['seq'],$run['state']];
        if($this->taskRow())$this->query("UPDATE {$this->mt('task')} SET payload=?,run_id=?,revision=?,task_state=? WHERE id=1",$args);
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
    /** IDs came from a committed subscription choice, never from a worker request. */
    public function enqueueMultiTask(array $ids,bool $explicit=true):?array {
        if(!$ids || !$this->multiSettings()['enabled'] || !$this->multiSettings()['checks'])return null;
        $this->ensureMultiTask();
        return $this->tx(function()use($ids,$explicit){
            $old=$this->multiTask();
            if(!$explicit && $old && $old['state']==='cancelled')return $old;
            $take=array_fill_keys(array_map('intval',$ids),true);
            if($old && in_array($old['state'],['active','paused'],true))foreach($old['job']['queue'] as $keys)
                foreach($keys as $id)$take[abs((int)$id)]=true;
            unset($take[0]);
            $job=$this->startMultiScan('selected',0,array_keys($take));$job['automatic']=true;
            $run=$this->taskEnvelope($job);
            if($old && $old['state']==='paused' && !$job['finished']){
                $run['id']=$old['id'];$run['seq']=$old['seq']+1;
                $run['state']='paused';$run['error']=$old['error']??'';
            }
            $this->writeMultiTask($run);return $run;
        });
    }
    public function queueMultiSource(int $sid):?array {
        if(!$this->multiSettings()['enabled'] || !$this->multiSettings()['checks'])return null;
        $ids=$this->query("SELECT i.id FROM {$this->itemTable} i LEFT JOIN {$this->mt('links')} l ON l.item_id=i.id
            WHERE i.source_id=? AND i.state='subscribed' AND i.present=1 AND i.local_app_id IS NULL AND COALESCE(l.app_id,0)=0",[$sid])->fetchAll(PDO::FETCH_COLUMN);
        return $this->enqueueMultiTask($ids,false);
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
    /** At most one worker owns the shared task; network never holds a transaction. */
    public function workMultiTask(int $seconds=0):void {
        if(!$this->hasMultiTask())return;
        $token=bin2hex(random_bytes(16));$end=microtime(true)+max(0,min(45,$seconds));
        $claimed=$this->tx(function()use($token){
            $row=$this->taskRow();if(!$row || (int)$row['lease_until']>time())return false;
            $run=json_decode($row['payload'],true,512,JSON_THROW_ON_ERROR);
            if($run['state']!=='active')return false;
            return $this->query("UPDATE {$this->mt('task')} SET lease_token=?,lease_until=? WHERE id=1 AND lease_until<=?",[$token,time()+90,time()])->rowCount()===1;
        });
        if(!$claimed)return;
        try{
            do{
                $run=$this->multiTask();if(!$run || $run['state']!=='active')break;
                $id=$run['id'];$seq=$run['seq'];
                $fresh=function()use($id,$seq,$token):bool{
                    $row=$this->query("SELECT run_id,revision,task_state,lease_token,lease_until FROM {$this->mt('task')} WHERE id=1")->fetch(PDO::FETCH_ASSOC);
                    return $row && $row['lease_token']===$token && (int)$row['lease_until']>time()
                        && $row['run_id']===$id && (int)$row['revision']===$seq && $row['task_state']==='active';
                };
                $this->query("UPDATE {$this->mt('task')} SET lease_until=? WHERE id=1 AND lease_token=?",[time()+90,$token]);
                try{
                    $before=$run['job'];$run['job']=$this->stepMultiScan($before,true,$fresh);
                    // A routine feed refresh changes revisions. Re-snapshot only
                    // the remaining IDs; never replay already completed work.
                    if($run['job']['stopped'] && $fresh()){
                        $cfg=$this->multiSettings();
                        if($cfg['enabled'] && $cfg['checks']){
                            $ids=[];foreach($before['queue'] as $keys)foreach($keys as $key)$ids[abs((int)$key)]=true;
                            $next=$this->startMultiScan('selected',0,array_keys($ids));
                            foreach(['done','ok','missing','retry','uncertain','skipped'] as $k)$next[$k]+=$before[$k];
                            $next['total']+=$before['done'];
                            foreach(['created','updated','switched','restored','conflicts'] as $k)$next[$k]=$before[$k]??0;
                            $next['automatic']=$before['automatic']??false;$run['job']=$next;
                        }else{$run['job']=$before;$run['state']='paused';$run['error']='检测开关已关闭，请开启后继续任务。';}
                    }
                    if($run['job']['finished'] && $run['state']==='active')$run['state']='done';
                }catch(Throwable $e){
                    if($this->multiTaskBusy($e))throw $e;
                    $run['state']='paused';$run['error']='本批处理未完成，请查看异常或继续重试。';
                    error_log('Subscription automatic task failed: '.get_class($e));
                }
                $saved=$this->tx(function()use(&$run,$fresh){
                    if(!$fresh())return false;
                    $run['seq']++;$run['at']=time();$this->writeMultiTask($run);return true;
                });
                if(!$saved || $run['state']!=='active')break;
                if($seconds>0)usleep(200000);
            }while(microtime(true)<$end);
        }finally{
            $this->query("UPDATE {$this->mt('task')} SET lease_token='',lease_until=0 WHERE id=1 AND lease_token=?",[$token]);
        }
    }
    /** Optional native launcher. Restricted hosts use run.sh's shell launcher. */
    public function kickMultiWorker():bool {
        if(isset($this->opts['multi_worker']))return (bool)($this->opts['multi_worker'])();
        $run=$this->multiTask();
        if(!$run || $run['state']!=='active' || PHP_OS_FAMILY==='Windows' || !function_exists('proc_open') || !function_exists('proc_close'))return false;
        $php=PHP_BINDIR.'/php';if(!is_executable($php))return false;
        $line='nohup '.escapeshellarg($php).' -d session.auto_start=0 '.escapeshellarg(__DIR__.'/subscription-worker.php').' --watch </dev/null >/dev/null 2>&1 &';
        $p=@proc_open(['/bin/sh','-c',$line],[0=>['file','/dev/null','r'],1=>['file','/dev/null','a'],2=>['file','/dev/null','a']],$pipes,__DIR__);
        return is_resource($p) && proc_close($p)===0;
    }
    private function multiTaskBusy(Throwable $e):bool {
        return $e instanceof XgpSubscriptionException && $e->getMessage()==='另一个同步或编辑操作正在进行，请稍后重试';
    }
    /** One resident consumer, including while the browser is closed. */
    public function watchMultiTasks(int $seconds=3600):void {
        $lock='xgp-worker:'.substr(hash('sha256',($this->mysql?(string)$this->value('SELECT DATABASE()'):'sqlite').':'.$this->prefix),0,48);
        if($this->mysql && (int)$this->value('SELECT GET_LOCK(?,0)',[$lock])!==1)return;
        $until=microtime(true)+max(1,min(86400,$seconds));
        try{
            do{
                if($this->hasMultiTask())$this->query("UPDATE {$this->mt('task')} SET watch_until=? WHERE id=1",[time()+90]);
                try{$this->workMultiTask(0);}catch(Throwable $e){if(!$this->multiTaskBusy($e))throw $e;}
                usleep(1000000);
            }while($seconds===0 || microtime(true)<$until);
        }finally{
            if($this->hasMultiTask())$this->query("UPDATE {$this->mt('task')} SET watch_until=0 WHERE id=1");
            if($this->mysql)$this->value('SELECT RELEASE_LOCK(?)',[$lock]);
        }
    }
}
