<?php
// Included after checkAdminLogin(). Only the existing CSRF-checked POST handler may start work.
if(!function_exists('xgps_form_fields')){http_response_code(404);exit;}

function xgps_scan_current(?bool &$persistent=null):?array {
    global $engine;
    $persistent=false;
    if($engine && ($saved=$engine->multiTask())){
        $persistent=true;
        return $saved;
    }
    $run=$_SESSION['xgp_link_scan']??null;
    if(!$run || $run['at']<time()-3600){
        unset($_SESSION['xgp_link_scan']);
        return null;
    }
    return $run;
}
function xgps_scan_summary(?array $run):?array {
    if(!$run)return null;
    $keys=['scope','sid','total','done','ok','missing','retry','uncertain','skipped','finished','stopped','created','updated','switched','restored','conflicts','replacements'];
    return ['id'=>$run['id'],'seq'=>$run['seq'],'state'=>$run['state'],'background'=>$run['background']??false,'error'=>$run['error']??'']
        +array_intersect_key($run['job'],array_flip($keys));
}
function xgps_scan_request($engine,bool $installed):void {
    header('Content-Type: application/json; charset=UTF-8');
    $run=xgps_scan_current($persistent);
    try{
        if(!$installed)throw new XgpsFormException('请先启用订阅源管理。');
        $cmd=xgps_scalar($_POST,'command');
        if($cmd==='start'){
            $run=$engine->startMultiTask(xgps_scalar($_POST,'scope'),xgps_id($_POST['source_id']??0));
            unset($_SESSION['xgp_link_scan']);
        }else{
            if($cmd!=='status' && $run && !$persistent){
                if(!hash_equals($run['id'],xgps_scalar($_POST,'run_id')))throw new XgpsFormException('任务已变化，请刷新后查看。');
                $run=$engine->adoptMultiTask($run);unset($_SESSION['xgp_link_scan']);
            }
            if($cmd==='step' && (!$run || !hash_equals($run['id'],xgps_scalar($_POST,'run_id'))))throw new XgpsFormException('任务已变化，请刷新后查看。');
            if(in_array($cmd,['pause','resume','cancel'],true))$run=$engine->controlMultiTask(xgps_scalar($_POST,'run_id'),$cmd);
            elseif(!in_array($cmd,['step','status'],true))throw new XgpsFormException('无效的任务操作。');
        }
        // Browser polls use 'step'. A live CLI heartbeat already owns the
        // work. Never deserialize the queue again just to render this snapshot.
        $poll=$cmd==='status' || ($cmd==='step' && $persistent && !empty($run['background']));
        if(!$poll && $run && $run['state']==='active'){
            // Native worker when supported, bounded browser fallback otherwise.
            // The task lease prevents overlap with the resident CLI consumer.
            if(!$engine->kickMultiWorker())$engine->workMultiTask(0);
        }
        if(!$poll)$run=$engine->multiTask()??$run;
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
<h3>全站检测与入库 <span class="xm-pill <?=$reason?'':'on'?>"><?=$reason?'未开启':$active.' 个源可检测'?></span></h3>
<p class="xs-muted"><?php if($reason): ?><?=xgps_h($reason)?> · <a class="xs-link" href="?tab=multi&amp;per_page=<?=$size?>">前往设置 →</a>
<?php else: ?>新增订阅和已上架应用的换址会自动分批检测。新地址通过后才替换原地址，手动禁用的应用不自动上架。<?php endif; ?></p>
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
<a class="xs-link" href="?tab=issues&amp;per_page=<?=$size?>#xm-current">查看当前异常 →</a>
</div></div>
<progress id="xl-progress" max="100" value="0" aria-label="下载地址检测进度"></progress>
<p class="xs-muted" id="xl-split" hidden>本轮范围　新增订阅 <b data-stat="newItems">0</b> 项 · 已上架换址 <b data-stat="replacements">0</b> 项</p>
<p class="xs-muted">以下为本次任务累计处理次数。同一应用可能重复计入，当前结果请查看「异常应用」。</p>
<div class="xl-counts"><?php foreach(['ok'=>'正常','missing'=>'已失效','retry'=>'待复查','uncertain'=>'待核实','skipped'=>'已跳过'] as $k=>$title): ?>
<span><?=$title?><b data-stat="<?=$k?>">0</b></span><?php endforeach; ?></div>
<p class="xs-muted">本次入库：新增 <b data-stat="created">0</b> · 更新 <b data-stat="updated">0</b> · 恢复上架 <b data-stat="restored">0</b> · 关联冲突 <b data-stat="conflicts">0</b></p>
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
    const scopes={all:'全部链接',source:'单源处理',issues:'异常链接',pending:'未检测链接',selected:'订阅应用自动处理'};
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
        const percent=task.total?Math.floor(task.done*1000/task.total)/10:100;
        label.textContent=title+' · '+status+'　'+task.done+' / '+task.total+'（'+percent+'%）';
        bar.value=percent;
        document.getElementById('xl-split').hidden=task.scope!=='selected'||typeof task.replacements!=='number';
        task.newItems=Math.max(0,task.total-(task.replacements||0));
        panel.querySelectorAll('[data-stat]').forEach(n=>n.textContent=task[n.dataset.stat]||0);
        pause.hidden=cancel.hidden=!active;
        pause.disabled=cancel.disabled=!!pending;
        pause.textContent=driving?'暂停检测':'继续检测';
        hint.textContent=task.error || (task.stopped?'目录或设置已变化，请重新开始。':
            active?(task.state==='paused'?'任务已暂停，已完成的结果与应用均保留。':task.background?'后台持续处理，关闭页面不影响；返回即可查看进度。':'正在自动处理；后台尚未接续时请保持此页打开。'):
            task.state==='cancelled'?'已保留完成的结果与入库应用，不再派发新批次。':
            !task.total?'没有符合本次范围的链接。':'本次处理已结束，符合条件的应用已逐批入库。');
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
        if(driving)timer=setTimeout(()=>send('step'),1500);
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
    if(task && task.state==='active'){
        driving=true;
        timer=setTimeout(()=>send('step'),0);
    }
    render();
});
</script>
<?php }
