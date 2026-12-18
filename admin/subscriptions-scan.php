<?php
// Included after checkAdminLogin(). Only the existing CSRF-checked POST handler may start work.
if(!function_exists('xgps_form_fields')){http_response_code(404);exit;}

function xgps_scan_current():?array {
    $run=$_SESSION['xgp_link_scan']??null;
    if(!$run || $run['at']<time()-3600){
        unset($_SESSION['xgp_link_scan']);
        return null;
    }
    return $run;
}
function xgps_scan_summary(?array $run):?array {
    if(!$run)return null;
    $keys=['scope','sid','total','done','ok','missing','retry','uncertain','skipped','finished','stopped'];
    return ['id'=>$run['id'],'seq'=>$run['seq'],'state'=>$run['state']]
        +array_intersect_key($run['job'],array_flip($keys));
}
function xgps_scan_request($engine,bool $installed):void {
    header('Content-Type: application/json; charset=UTF-8');
    $run=xgps_scan_current();
    try{
        if(!$installed)throw new XgpsFormException('请先启用订阅源管理。');
        $cmd=xgps_scalar($_POST,'command');
        if($cmd==='start'){
            if($run && in_array($run['state'],['active','paused'],true))throw new XgpsFormException('已有检测任务，请继续或取消后再开始。');
            $scope=xgps_scalar($_POST,'scope');
            $sid=xgps_id($_POST['source_id']??0);
            $job=$engine->startMultiScan($scope,$sid);
            $run=['id'=>bin2hex(random_bytes(12)),'seq'=>0,'state'=>$job['finished']?'done':'active','job'=>$job];
        }else{
            // Never accept target IDs, URLs, progress or queue data from the browser.
            if(!$run || !hash_equals($run['id'],xgps_scalar($_POST,'run_id')) ||
               $run['seq']!==xgps_revision($_POST['seq']??null))throw new XgpsFormException('进度已变化，请刷新页面查看当前任务。');
            if(!in_array($run['state'],['active','paused'],true))throw new XgpsFormException('这次检测已经结束。');
            if($cmd==='cancel'){
                $run['state']='cancelled';
                $run['job']=xgps_scan_summary($run);
            }elseif($cmd==='pause'){
                $run['state']='paused';
            }elseif($cmd==='resume'){
                $run['state']='active';
            }elseif($cmd==='step' && $run['state']==='active'){
                // One bounded batch per POST. PHP serializes requests on the same admin session.
                $run['job']=$engine->stepMultiScan($run['job']);
                if($run['job']['finished'])$run['state']='done';
            }else throw new XgpsFormException('检测指令无效或任务已暂停。');
            ++$run['seq'];
        }
        $run['at']=time();
        $_SESSION['xgp_link_scan']=$run;
        echo json_encode(['progress'=>xgps_scan_summary($run)],JSON_THROW_ON_ERROR);
    }catch(Throwable $e){
        http_response_code(409);
        $known=$e instanceof XgpSubscriptionException || $e instanceof XgpsFormException;
        if(!$known)error_log('Subscription link check failed: '.get_class($e));
        echo json_encode(['error'=>$known?$e->getMessage():'本批检测未完成，请刷新后继续。']);
    }
    exit;
}
function xgps_scan_reason(array $cfg,?array $source=null):string {
    if(!$cfg['enabled'])return '请先在同步设置开启多源聚合';
    if(!$cfg['checks'])return '下载地址检测总开关已关闭';
    if($source && !$source['enabled'])return '该源已暂停';
    if($source && !$source['probe'])return '此源未允许下载地址检测';
    return '';
}
function xgps_scan_source(array $s,array $cfg):void {
    $reason=xgps_scan_reason($cfg,$s); ?>
<button type="button" class="btn btn-secondary" data-scan="source" data-sid="<?=(int)$s['id']?>" title="<?=xgps_h($reason?:'检测此源所有已订阅应用的下载地址')?>" <?=$reason?'disabled':''?>>检测此源</button>
<?php }
function xgps_scan_panel(array $view,array $cfg,array $sources):void {
    $reason=xgps_scan_reason($cfg);
    $active=count(array_filter($sources,static function($s){return $s['enabled'] && $s['probe'];}));
    if(!$reason && !$active)$reason='暂无允许检测的订阅源，请先在订阅源设置中开启';
    $summary=xgps_scan_summary(xgps_scan_current());
    $size=$view['per_page']; ?>
<style>
.xs-wrap .xl-panel{padding:16px 20px}
.xl-title,.xl-commands,.xl-status{display:flex;align-items:center;gap:9px;flex-wrap:wrap}
.xl-title,.xl-status{justify-content:space-between}
.xl-title h3{display:flex;align-items:center;gap:8px;flex-wrap:wrap;font-size:15px}
.xl-title .xs-muted{margin-top:5px}
.xs-wrap [data-scan]:disabled{opacity:.55;cursor:not-allowed}
.xl-result{border-top:1px solid #e2eaf4;padding-top:14px;margin-top:14px}
.xl-status{font-size:13px;color:#314766}
.xl-result progress{display:block;accent-color:#2972ed;width:100%;height:8px;border:0;border-radius:7px;overflow:hidden;background:#e9f0f9;margin:12px 0}
.xl-result progress::-webkit-progress-bar{background:#e9f0f9}.xl-result progress::-webkit-progress-value{background:#2972ed;border-radius:7px}
.xl-counts{display:grid;grid-template-columns:repeat(5,minmax(0,1fr));gap:8px;margin:12px 0}
.xl-counts>span{font-size:13px;color:#536780;padding:10px 12px;background:#f5f8fc;border-radius:9px;display:flex;justify-content:space-between;align-items:center;gap:5px;flex-wrap:wrap}
.xl-counts b{font-size:17px;color:#1d3653;font-variant-numeric:tabular-nums}
.xl-counts [data-stat=ok]{color:#007957}.xl-counts [data-stat=missing]{color:#b22822}
.xl-panel [hidden]{display:none!important}
@media(max-width:760px){.xl-counts{grid-template-columns:repeat(3,minmax(0,1fr))}.xl-counts>span{flex-direction:column;align-items:start;padding:8px}.xl-commands{gap:6px}.xs-wrap .xl-panel{padding:14px}}
</style>
<section id="xl-panel" class="xs-panel xl-panel" data-csrf="<?=xgps_h($_SESSION['csrf_token'])?>" data-progress="<?=xgps_h(json_encode($summary))?>">
<div class="xl-title"><div>
<h3>下载地址检测 <span class="xm-pill <?=$reason?'':'on'?>"><?=$reason?'未开启':$active.' 个源可检测'?></span></h3>
<p class="xs-muted"><?php if($reason): ?><?=xgps_h($reason)?> · <a class="xs-link" href="?tab=multi&amp;per_page=<?=$size?>">前往设置 →</a>
<?php else: ?>跨页检查已订阅应用，跳过关闭检测的源。只记录结果，不切源或下架。<?php endif; ?></p>
</div>
<div class="xl-commands">
<?php foreach(['all'=>'一键检测全部','issues'=>'仅检测异常','pending'=>'检测剩余链接'] as $mode=>$title): ?>
<button type="button" class="btn <?=$mode==='all'?'btn-primary':'btn-secondary'?> btn-sm" data-scan="<?=$mode?>" <?=$reason?'disabled':''?>><?=$title?></button>
<?php endforeach; ?>
</div></div>
<noscript>需要启用 JavaScript 才能连续分批检测。</noscript>
<div class="xl-result" hidden>
<div class="xl-status"><strong id="xl-label" role="status"></strong><div class="xl-commands">
<button type="button" id="xl-pause" class="xm-link">暂停检测</button>
<button type="button" id="xl-cancel" class="xm-link">取消检测</button>
<a class="xs-link" href="?tab=issues&amp;per_page=<?=$size?>">查看异常 →</a>
</div></div>
<progress id="xl-progress" max="100" value="0" aria-label="下载地址检测进度"></progress>
<div class="xl-counts"><?php foreach(['ok'=>'正常','missing'=>'已失效','retry'=>'待复查','uncertain'=>'待核实','skipped'=>'已跳过'] as $k=>$title): ?>
<span><?=$title?><b data-stat="<?=$k?>">0</b></span><?php endforeach; ?></div>
<p class="xs-muted" id="xl-hint"></p>
</div>
<p class="xs-issue" id="xl-error" role="alert" hidden></p>
</section>
<script>
document.addEventListener('DOMContentLoaded',function(){
    const panel=document.getElementById('xl-panel'), label=document.getElementById('xl-label'),
        bar=document.getElementById('xl-progress'), pause=document.getElementById('xl-pause'),
        cancel=document.getElementById('xl-cancel'), hint=document.getElementById('xl-hint'),
        error=document.getElementById('xl-error'), starters=Array.from(document.querySelectorAll('button[data-scan]'));
    const scopes={all:'全部链接',source:'单源检测',issues:'异常链接',pending:'未检测链接'};
    const off=new Set(starters.filter(b=>b.disabled));
    let task=JSON.parse(panel.dataset.progress), driving=false, busy=false, pending='', timer;
    function render(){
        const active=task && ['active','paused'].includes(task.state);
        starters.forEach(b=>b.disabled=off.has(b)||!!active||busy);
        if(!task)return;
        panel.querySelector('.xl-result').hidden=false;
        let title=task.scope==='source'?'订阅源 #'+task.sid:scopes[task.scope];
        let status=task.stopped?'已停止':task.state==='cancelled'?'已取消':task.state==='done'?'已完成':driving?'检测中':task.state==='paused'?'已暂停':'待继续';
        if(pending)status=pending==='pause'?'本批完成后暂停':'本批完成后取消';
        const percent=task.total?Math.floor(task.done*100/task.total):100;
        label.textContent=title+' · '+status+'　'+task.done+' / '+task.total+'（'+percent+'%）';
        bar.value=percent;
        panel.querySelectorAll('[data-stat]').forEach(n=>n.textContent=task[n.dataset.stat]);
        pause.hidden=cancel.hidden=!active;
        pause.disabled=cancel.disabled=!!pending;
        pause.textContent=driving?'暂停检测':'继续检测';
        hint.textContent=task.stopped?'目录或设置已变化，剩余链接已跳过。请重新开始。':
            active?'保持此页打开可连续分批检测。离开页面会停止派发新批次，返回后可继续。':
            task.state==='cancelled'?'已保留完成的结果，不再派发新批次。':
            !task.total?'没有符合本次范围的链接。':'已跳过关闭、暂停、限频或正在检测的链接。刷新列表可查看最新结果。';
    }
    async function send(command,button){
        if(busy)return;
        clearTimeout(timer);
        busy=true;
        error.hidden=true;
        error.textContent='';
        render();
        const body=new URLSearchParams({csrf_token:panel.dataset.csrf,action:'multi_scan',command});
        if(button){
            body.set('scope',button.dataset.scan);
            body.set('source_id',button.dataset.sid||'0');
        }else{
            body.set('run_id',task.id);
            body.set('seq',task.seq);
        }
        try {
            const res=await fetch('subscriptions.php',{method:'POST',body,credentials:'same-origin',cache:'no-store',redirect:'error'});
            if(!(res.headers.get('content-type')||'').includes('application/json'))throw new Error('登录状态已变化，请刷新页面。');
            const json=await res.json();
            if(!res.ok||!json.progress)throw new Error(json.error||'检测未完成，请刷新页面。');
            task=json.progress;
            driving=task.state==='active';
        }catch(e){
            pending='';driving=false;
            error.hidden=false;
            error.textContent=e instanceof TypeError?'连接中断，请刷新后查看进度。':e.message;
        }finally{
            busy=false;
            render();
        }
        if(pending){
            const next=pending;
            pending='';
            if(driving)return send(next);
            render();
        }
        if(driving)timer=setTimeout(()=>send('step'),550);
    }
    function control(command){
        clearTimeout(timer);
        if(busy){pending=command;render();return;}
        send(command);
    }
    starters.forEach(b=>b.addEventListener('click',function(){
        panel.scrollIntoView({block:'nearest'});
        send('start',b);
    }));
    pause.addEventListener('click',()=>control(driving?'pause':'resume'));
    cancel.addEventListener('click',()=>control('cancel'));
    window.addEventListener('pagehide',()=>{clearTimeout(timer);driving=false;});
    window.addEventListener('pageshow',e=>{if(e.persisted)location.reload();});
    render();
});
</script>
<?php }
