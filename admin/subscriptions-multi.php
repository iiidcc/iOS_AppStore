<?php
// Included only after the admin guard. No background queries to remote hosts.
if(!function_exists('xgps_form_fields')){http_response_code(404);exit;}

function xgps_multi_options():?array {
    if(!isset($_POST['priority']))return null; // pre-upgrade forms keep existing settings
    $p=xgps_revision($_POST['priority']);
    if($p===null || $p>999)throw new XgpsFormException('优先级应为 0 至 999 的整数。');
    return ['priority'=>$p,'probe'=>xgps_scalar($_POST,'probe')==='1',
        'probe_cdn'=>xgps_scalar($_POST,'probe_cdn')==='1' && xgps_scalar($_POST,'cdn_enabled')==='1'];
}
function xgps_multi_post($engine,string $action,array $view):void {
    if($action==='multi_save'){
        if(!isset($_POST['notify_mode']))throw new XgpsFormException('通知设置已更新，请刷新后再保存。');
        $v=['strategy'=>xgps_scalar($_POST,'strategy'),'notify_mode'=>xgps_scalar($_POST,'notify_mode'),
            'notify_enabled'=>(int)(xgps_scalar($_POST,'notify_enabled')==='1'),'notify'=>xgps_scalar($_POST,'notify')];
        foreach(XgpSubscriptionEngine::multiLimits() as $k=>$r){
            // A settings tab opened before the upgrade has neither field.
            if(($k==='orphan_restore' || $k==='recoveries') && !isset($_POST['recoveries']) && !isset($_POST['orphan_restore']))continue;
            $v[$k]=$r[2]===1?(int)(xgps_scalar($_POST,$k)==='1'):xgps_scalar($_POST,$k);
        }
        $rev=xgps_revision($_POST['revision']??null);
        if($rev===null)throw new XgpsFormException('请刷新设置后重试。');
        $engine->saveMultiSettings($v,$rev);
        xgps_finish(['tab'=>'multi','per_page'=>$view['per_page']],'ok','已保存。没有发起检测，也没有更改现有应用。');
    }
    if(!$engine->multiSettings()['enabled'])throw new XgpsFormException('请先在「同步设置」预览并开启多源聚合。');
    if($action==='multi_due'){
        $r=$engine->runMulti();
        xgps_finish($view,'ok',"本批检测 {$r['checked']} 项，切换 {$r['switched']} 项，下架 {$r['hidden']} 项，恢复 {$r['restored']} 项。已跳过关闭检测及未到期地址。");
    }
    if($action!=='multi_decide')throw new XgpsFormException('未知的聚合操作。');
    $ids=xgps_selected_ids(100);
    $op=xgps_scalar($_POST,'op');
    if($op==='probe_review'){
        $limit=XgpSubscriptionEngine::probeReviewLimit($engine->multiSettings());
        if(count($ids)>$limit)throw new XgpsFormException("每次最多复查 {$limit} 项，请分批选择。");
        $r=$engine->runMulti($ids,true,true,(array)($_POST['sig']??[]));
        $msg="已复查 {$r['checked']} 项。";
        if($r['invalid'])$msg.="其中 {$r['invalid']} 项在本地发现地址编码残缺，未发起下载请求。";
        if($r['skipped'])$msg.="已跳过 {$r['skipped']} 项，请核对检测开关、检测间隔和任务状态。";
        xgps_finish($view,$r['skipped']?'note':'ok',$msg.'本次仅更新检测结果。');
    }
    if($op==='manage'){
        $op=xgps_scalar($_POST,'manage');
        if(!in_array($op,['select','show','hide','exclude','review_delete'],true))throw new XgpsFormException('请先选择批量操作。');
    }
    if($op==='recheck'||$op==='select'||$op==='review_delete'){
        $selected=$engine->reviewMulti($ids,(array)($_POST['sig']??[]));
        if($op==='review_delete'){
            if(isset($selected[0]) || count($selected)>20)throw new XgpsFormException('仅可选择已入库的应用，最多 20 个。');
            require_once __DIR__.'/../includes/xgp-bulk-apps.php';
            $ticket=xgpBulkRemember('xgp_bulk_deletions',['path'=>'apps.php','selected'=>$selected,'managed'=>true]);
            header('Location: apps.php?bulk_review='.rawurlencode($ticket).'#bulk-delete-review',true,303);
            exit;
        }
        $r=$engine->runMulti($ids,$op==='recheck',$op==='recheck');
        xgps_finish($view,'ok',"已检测 {$r['checked']} 项，切换 {$r['switched']} 项，恢复 {$r['restored']} 项。关闭检测、暂停、限频或尚在检测的地址不会重复请求。");
    }
    if(in_array($op,['exclude','hide','separate','link'],true) && xgps_scalar($_POST,'confirm')!=='1')throw new XgpsFormException('请先确认这项变更。');
    $result=$engine->decideMulti($ids,$op,(array)($_POST['sig']??[]),xgps_id($_POST['target']??0));
    xgps_finish($view,'ok','已处理 '.$result.' 项，未删除本地应用。');
}

function xgps_multi_nav(array $view,array $cfg):void { ?>
<style>
.xs-wrap{max-width:1230px;min-width:0}
#source-settings{scroll-margin-top:80px}.xm-nav,.xm-band,.xm-check,.xm-stat,.xm-ops,.xm-badges,.xm-top,.xm-toolbar,.xm-checks,.xm-tabs,.xm-list-head{display:flex;align-items:center;gap:10px}
.xm-nav,.xm-band,.xm-top,.xm-list-head{justify-content:space-between}
.xm-nav,.xm-top,.xm-toolbar,.xm-ops,.xm-band,.xm-list-head,.xm-badges,.xm-checks{flex-wrap:wrap}
.xm-nav{border-bottom:1px solid #dee6f0;margin-bottom:18px;font-size:14px}
.xm-tabs{overflow-x:auto;gap:23px;max-width:100%}
.xm-tabs a{color:#4a607d;font-weight:600;text-decoration:none;white-space:nowrap;padding:13px 4px;border-bottom:3px solid transparent}
.xm-tabs a[aria-current]{border-color:#3478ff;color:#135ac4}
.xm-pill{font-size:12px;line-height:1.55;padding:3px 8px;background:#f0f3f7;border-radius:6px;font-weight:500;display:inline-block;color:#516781;white-space:nowrap}
.xm-pill.on{color:#057558;background:#e2f6ef}.xm-pill.warn{color:#9a5205;background:#fff1de}.xm-pill.bad{color:#b2312b;background:#ffebea}.xm-pill.blue{color:#195ad0;background:#eaf2ff}
.xm-metrics,.xm-grid,.xm-settings,.xm-pair{display:grid;gap:12px;grid-template-columns:repeat(4,minmax(0,1fr));margin-bottom:16px}
.xm-stat{border:1px solid #e0e7f0;border-radius:12px;background:white;align-items:flex-start;flex-direction:column;padding:16px 18px;gap:3px}
.xm-stat b{font-size:25px;line-height:1.4;color:#122845;font-variant-numeric:tabular-nums}.xm-stat small,.xm-unit{color:#64748b;font-size:13px}
.xm-stat b.warn{color:#b85b12}.xm-stat b.blue{color:#185dc9}
.xm-band{padding:12px 15px;border-radius:9px;background:#f5f8fc;font-size:13px;color:#425873;margin:13px 0}
.xm-band.good{background:#eef9f6;color:#076d56}.xm-band b{color:#142d4d}
.xm-settings{grid-template-columns:repeat(3,minmax(0,1fr));gap:16px;margin:15px 0 0}
.xm-pair{grid-template-columns:repeat(2,minmax(0,1fr));margin:12px 0 0}
.xm-check{font-size:14px;cursor:pointer;padding:8px 0}
.xm-check input{appearance:none;flex:none;position:relative;cursor:pointer;width:36px;height:21px;background:#c1ccd9;border-radius:14px;border:none;margin:0}
.xm-check input:before{content:'';display:block;width:15px;height:15px;border-radius:50%;background:white;position:absolute;left:3px;top:3px;box-shadow:0 1px 3px #1c355833}
.xm-check input:checked{background:#2672ee}.xm-check input:checked:before{left:18px}
.xm-toolbar{gap:8px;padding:10px 0}.xm-toolbar .btn,.xm-ops .btn{font-size:13px;min-height:32px;padding:6px 11px}
.xm-wrapword{overflow-wrap:anywhere;min-width:0}
.xm-group{border-top:1px solid #e4ebf3;padding:11px 0;font-size:13px}
.xm-group:last-child{padding-bottom:0}
.xm-group>summary{display:grid;grid-template-columns:minmax(160px,1.7fr) minmax(90px,1fr) minmax(85px,.8fr) minmax(100px,1.15fr) auto;align-items:center;gap:12px;min-height:45px}
.xm-group summary:after{content:'管理来源 ›';color:#1e64c6;font-size:13px}.xm-group[open] summary:after{content:'收起 ↑'}
.xm-group[open]>summary{margin-bottom:8px}
.xm-group strong{font-size:15px;color:#152d4b}.xm-group small{font-weight:400;display:block;line-height:1.6;color:#667892;font-size:12px}
.xm-row{padding:12px;background:#f7f9fc;border-radius:9px;margin:6px 0}
.xm-row .xm-top{font-weight:500}.xm-row .xm-ops{margin-top:10px;font-size:12px}
.xm-row input[name=target]{max-width:180px}
.xm-link{border:1px solid #d6e2f1;border-radius:7px;padding:6px 10px;color:#2257a7;background:#fff;cursor:pointer;font-weight:500;font-size:13px}
.xm-log{display:grid;grid-template-columns:165px 1fr;gap:12px;padding:12px 0;border-bottom:1px solid #e8edf3;font-size:13px}
.xm-actions{display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;margin-bottom:16px}
.xm-row label{display:flex;align-items:center;gap:6px;cursor:pointer}
.xm-current{display:grid;grid-template-columns:repeat(6,minmax(0,1fr));gap:8px;margin:12px 0}
.xm-current>*{border:1px solid #e0e7f0;padding:10px 12px;border-radius:10px;color:#50637a;font-size:13px;text-decoration:none}
.xm-current b{display:block;margin-top:5px;font-size:19px;color:#142e50;font-variant-numeric:tabular-nums}
.xm-current .on b{color:#087856}.xm-current .warn b{color:#a65504}.xm-current .bad b{color:#bc2420}
.xm-current a:hover,.xm-current a[aria-current]{border-color:#5697f9;background:#eef6ff}
.xs-wrap .xm-query{display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin:14px 0 6px}
.xs-wrap .xm-query>select{flex:1 1 155px;min-width:0;max-width:260px}
.xs-wrap .xm-query>input[type=search]{flex:2 1 210px;min-width:0}
.xs-wrap .xm-toolbar select[name=manage]{width:auto;max-width:100%;min-width:0;min-height:34px;font-size:13px}
.xm-toolbar label{display:inline-flex;align-items:center;gap:6px;cursor:pointer}
.xm-toolbar [hidden]{display:none}.xm-toolbar button:disabled{opacity:.55;cursor:default}
.xm-toolbar .xm-manage{display:flex;align-items:center;gap:6px;margin-left:auto;max-width:100%}
.xm-manage button{flex:none}.xm-group:has(input[type=checkbox]:checked)>summary{background:#edf6ff}
.xm-group .xm-row:has(input[type=checkbox]:checked){background:#edf6ff;box-shadow:inset 3px 0 #418fff}
.xm-group summary .xm-cause{color:#99540a;margin-top:3px;overflow-wrap:anywhere}
.xm-times{display:flex;flex-wrap:wrap;gap:4px 12px}
#xm-current{scroll-margin-top:78px}
@media(max-width:900px){
.xm-current{grid-template-columns:repeat(3,minmax(0,1fr))}.xm-current>*{padding:8px}
.xs-wrap .xm-query>select{max-width:none}.xm-toolbar .xm-manage{margin-left:0}
}
@media(max-width:600px){
.xs-wrap .xm-query>select{flex-basis:40%}.xs-wrap .xm-query>input[type=search]{flex-basis:100%}
.xm-query .xs-size{margin-left:auto}.xm-current>*{font-size:12px}.xm-current b{font-size:17px}
}
#xm-recovery .xm-settings{grid-template-columns:minmax(190px,25%) 1fr;align-items:center}
@media(max-width:640px){
 #xm-recovery .xm-settings{grid-template-columns:1fr;margin-top:4px;gap:12px}
 #xm-recovery .xm-check{padding:4px 0}
}
@media(max-width:800px){
.xm-settings,.xm-metrics{grid-template-columns:repeat(2,minmax(0,1fr));gap:9px}.xm-stat{padding:10px 13px}
.xm-tabs{gap:14px}.xm-nav>.xm-pill{display:none}.xm-nav{font-size:13px}
.xm-group>summary{grid-template-columns:1fr 1fr;gap:8px}.xm-group summary:after{grid-column:2;text-align:right;grid-row:1}
#xm-digest .xm-settings{grid-template-columns:minmax(0,1fr);gap:12px}
.xm-log,.xm-pair{grid-template-columns:1fr;gap:4px}.xm-group>summary>:first-child{max-width:100%}
.xm-row .xm-ops{gap:6px}.xm-toolbar .btn{white-space:normal}
}
@media(max-width:660px){
.xm-tabs{display:grid;grid-template-columns:1.05fr 1fr 1.35fr;width:100%;gap:0 6px}
.xm-tabs a{padding:10px 0;text-align:center}
}
@media(max-width:380px){.xm-tabs a{font-size:12px}}
</style>
<nav class="xm-nav"><div class="xm-tabs">
<?php foreach([''=>'订阅源列表','aggregate'=>'应用聚合','issues'=>'异常应用','history'=>'同步记录','multi'=>'同步设置','archive'=>'已删除的订阅源'] as $id=>$title): ?>
<a href="<?=xgps_h(xgps_link(['tab'=>$id,'per_page'=>$view['per_page']]))?>" <?=$view['tab']===$id?'aria-current="page"':''?>><?=$title?></a>
<?php endforeach; ?></div>
<span class="xm-pill <?=$cfg['enabled']?'blue':''?>"><?=$cfg['enabled']?'多源聚合已开启':'沿用原同步方式'?></span></nav>
<?php }
function xgps_multi_status(array $s,array $cfg,array $stats):void {
    $on=$s['probe'] && $s['enabled'] && $cfg['enabled'] && $cfg['checks']; ?>
<div class="xm-badges xs-muted">目录 <?=(int)$stats['total']?> 项　已订阅 <?=(int)$stats['selected']?>　待选择 <?=(int)$stats['pending']?>　上游缺失 <?=(int)$stats['absent']?></div>
<div class="xm-band <?=$on?'good':''?>"><div class="xm-badges"><b>优先级 <?=$s['priority']?></b><span>下载地址检测</span>
<span class="xm-pill <?=$on?'on':''?>"><?=$on?'已开启':(!$s['probe']?'此源关闭':(!$s['enabled']?'已暂停':(!$cfg['enabled']?'多源未开启':'总开关关闭')))?></span></div>
<span><?=$on?(!empty($s['probe_cdn'])?'按下载规则检测 · 仅已订阅应用':'检测原链接 · 仅已订阅应用'):'不会检测此源的下载链接'?> <a class="xs-link" href="?tab=issues&amp;src=<?=(int)$s['id']?>#xm-current">查看本源异常 →</a></span></div>
<?php }
function xgps_multi_switch($name,$title,$yes):void { ?>
<label class="xm-check"><input type="checkbox" name="<?=xgps_h($name)?>" value="1" <?=$yes?'checked':''?> role="switch"><?=xgps_h($title)?></label>
<?php }
function xgps_multi_fields(array $s,array $cfg):void { ?>
<label class="xs-field">源优先级（0–999，越大越优先）<input type="number" min="0" max="999" name="priority" required value="<?=$s['priority']?>"></label>
<div class="xs-field">下载地址检测<?php xgps_multi_switch('probe','允许检测此源的下载地址',$s['probe']); ?></div>
<p class="xs-muted wide">关闭后，定时、手动和批量检测都会跳过此源，仍可同步订阅目录。开启需同时满足：多源聚合、检测总开关及此源均启用。</p>
<?php }
function xgps_multi_tab(array $view,array $cfg,array $plan,array $history):void {
    if($view['tab']==='history'){ ?>
<section class="xs-panel"><div class="xs-head"><h3>同步记录</h3>
<form class="xs-row" action="subscriptions.php" method="get"><span class="xs-muted">保留 <?=$cfg['retention']?> 天</span>
<?php xgps_hidden('tab','history'); xgps_page_size($view); ?>
<button type="submit" class="btn btn-secondary xs-size-submit">应用</button></form></div>
<?php if(!$history): ?><div class="xs-empty">还没有多源同步记录</div><?php endif; ?>
<?php foreach(array_slice($history,0,$view['per_page']) as $entry): ?>
<div class="xm-log"><time class="xs-muted"><?=date('Y-m-d H:i:s',(int)$entry['stamp'])?></time><span><?=xgps_h($entry['detail'])?></span></div>
<?php endforeach; xgps_multi_pages($view,count($history)>$view['per_page']); ?></section>
<?php return; }
    if($view['tab']==='multi'){
    $t=$plan['totals']; ?>
<div class="xm-metrics">
<?php foreach([['聚合应用',$t['groups'],''],['多个来源',$t['duplicates'],'blue'],['异常应用',$t['alerts'],'warn'],['待检测链接',$t['pending'],'']] as $v): ?>
<div class="xm-stat"><small><?=$v[0]?></small><b class="<?=$v[2]?>"><?=$v[1]?></b></div>
<?php endforeach; ?></div>
<?php xgps_multi_settings($cfg,$plan,$view['per_page']);return;}
    if(!$cfg['enabled']): ?><div class="xm-band">当前是本地目录预览，尚未启用多源聚合，不会检测下载地址。<a class="xs-link" href="?tab=multi&amp;per_page=<?=$view['per_page']?>">同步设置 →</a></div><?php endif;
    xgps_multi_groups($view,$cfg,$plan);
}
function xgps_multi_pages(array $view,bool $next):void { ?>
<div class="xs-pages"><span class="xs-muted">第 <?=$view['page']?> 页</span><div class="xs-row">
<?php if($view['page']>1): ?><a class="xs-link" href="<?=xgps_h(xgps_link($view,['page'=>$view['page']-1]))?>">上一页</a><?php endif; ?>
<?php if($next): ?><a class="xs-link" href="<?=xgps_h(xgps_link($view,['page'=>$view['page']+1]))?>">下一页</a><?php endif; ?></div></div>
<?php }
function xgps_multi_settings(array $cfg,array $plan,int $size):void {
    require_once dirname(__DIR__).'/includes/xgp-mail.php';
    $inbox=xgpMailAdminInbox(Database::getInstance()); ?>
<form method="post" action="subscriptions.php"><?php xgps_form_fields('multi_save',['tab'=>'multi','per_page'=>$size]); xgps_hidden('revision',$cfg['revision']); ?>
<section class="xs-panel"><div class="xs-head"><h3>多源更新</h3><a href="?tab=aggregate&amp;per_page=<?=$size?>" class="xs-link">预览关联结果 →</a></div>
<div class="xm-settings">
<?php foreach(['enabled'=>'开启多源聚合','merge'=>'标识、名称和版本一致时自动合并','switch'=>'自动切换备用来源','hide'=>'确认链接失效后下架','restore'=>'有效后恢复自动下架项','downgrade'=>'允许版本降级'] as $k=>$label)xgps_multi_switch($k,$label,$cfg[$k]); ?>
</div>
<div class="xm-settings"><label class="xs-field">更新策略<select name="strategy"><?php xgps_price_options(['smart'=>'智能更新 · 版本与优先级','latest'=>'最新版本优先','priority'=>'来源优先级优先'],$cfg['strategy']); ?></select></label>
<?php xgps_multi_input('missing','连续缺失次数',$cfg);xgps_multi_input('drop','目录减少保护（%，0 关闭）',$cfg); ?></div>
<p class="xs-muted" style="margin-top:12px">首次合并时，名称相同但版本不同的应用需要你确认。已关联的应用仍可正常更新。源请求失败不累计缺失；缺失本身不会删除或隐藏应用。</p>
</section>
<section class="xs-panel" id="xm-recovery">
<div class="xs-head"><h3>原下载地址恢复上架</h3><?php xgps_multi_switch('orphan_restore','允许上游已移除的应用自动恢复',$cfg['orphan_restore']); ?></div>
<div class="xm-settings">
<?php xgps_multi_input('recoveries','连续恢复次数（1–30）',$cfg); ?>
<div class="xs-muted xm-recovery-note">原地址连续检测正常后即可恢复，不必等上游重新收录。中途异常会清零，复查按下方的「异常间隔」执行。</div>
</div>
<p class="xs-muted" style="margin-top:12px">需开启「有效后恢复自动下架项」、检测总开关和该源检测。仅恢复系统下架的应用，不改版本和地址。</p>
</section>
<section class="xs-panel"><div class="xs-head"><h3>下载地址检测</h3><?php xgps_multi_switch('checks','检测总开关',$cfg['checks']); ?></div>
<div class="xm-band">总开关与单源开关必须同时开启。新源默认关闭；手动检测也不能覆盖单源设置。</div>
<div class="xm-badges"><?php foreach($plan['sources'] as $s): ?><a class="xm-link" href="?edit=1&amp;src=<?=(int)$s['id']?>&amp;per_page=<?=$size?>#source-settings"><?=xgps_h($s['name'])?> · <?=$s['probe']?'允许':'关闭'?></a><?php endforeach;?></div>
<div class="xm-settings">
<?php foreach(['hours'=>'正常间隔（小时）','minutes'=>'异常间隔（分钟）','failures'=>'连续 404 / 410 次数','batch'=>'每批最多（项）','parallel'=>'最大并发数','timeout'=>'单项超时（秒）'] as $k=>$label)xgps_multi_input($k,$label,$cfg); ?>
</div><p class="xs-muted" style="margin-top:12px">自动检测会降低重复异常的复查频率，地址编码残缺时等待上游更新。访问受限、超时和接口错误仅提示核实。可在「异常应用」按来源和原因筛选，单独或批量复查。</p></section>
<section class="xs-panel" id="xm-digest" style="scroll-margin-top:76px">
<div class="xs-head"><h3>同步记录与通知</h3><?php xgps_multi_switch('notify_enabled','发送异常简报',$cfg['notify_enabled']); ?></div>
<div class="xm-settings">
<?php xgps_multi_input('retention','日志保留天数',$cfg); ?>
<label class="xs-field">管理员收件方式<select name="notify_mode"><?php xgps_price_options(['default'=>'全站默认邮箱 · '.xgpMailInboxLabel($inbox),'custom'=>'专用邮箱'],$cfg['notify_mode']); ?></select></label>
<label class="xs-field">专用邮箱<input type="email" name="notify" maxlength="254" autocomplete="off" placeholder="仅用于订阅源异常简报" value="<?=xgps_h($cfg['notify'])?>"></label>
</div>
<p class="xs-muted" style="margin-top:10px">多源聚合和发件服务均开启后，定时同步发现异常才发送，24 小时内最多一次。<span data-inbox-empty <?= $inbox!==''?'hidden':'' ?>>默认邮箱未设置，选用时暂停发送。</span>
<a class="xs-link" href="mail.php?tab=settings#admin-inbox">管理全站默认邮箱 →</a> · <a class="xs-link" href="mail.php?tab=digest">编辑简报模板 →</a></p>
</section>
<script>
(() => {
    const box = document.getElementById('xm-digest');
    const fields = box.closest('form').elements;
    const address = fields.notify, mode = fields.notify_mode, enabled = fields.notify_enabled;
    const refresh = () => {
        const custom = mode.value === 'custom';
        address.closest('label').style.display = custom ? '' : 'none';
        address.disabled = !enabled.checked || !custom;
        address.required = !address.disabled;
        box.querySelector('[data-inbox-empty]').style.display = custom ? 'none' : '';
    };
    box.addEventListener('change',refresh);
    refresh();
})();
</script>
<div class="xm-actions"><button class="btn btn-primary">保存同步设置</button><span class="xs-muted">保存不会立即访问下载地址，也不更改支付和收费设置。</span></div>
</form>
<?php }
function xgps_multi_input($k,$label,$cfg):void {
    $limit=XgpSubscriptionEngine::multiLimits()[$k]; ?>
<label class="xs-field"><?=xgps_h($label)?><input type="number" required min="<?=$limit[1]?>" max="<?=$limit[2]?>" name="<?=$k?>" value="<?=$cfg[$k]?>"></label>
<?php }

function xgps_probe_filters(string $tab):array {
    $options=['uncertain'=>'全部待核实']+XgpSubscriptionEngine::probeKinds()+['absent'=>'上游缺失','conflict'=>'关联冲突'];
    if($tab==='issues')unset($options['ok'],$options['off']);
    else $options=['current'=>'当前可检测链接']+$options;
    return $options;
}
// All predicates must match the same source item, even inside a merged app.
function xgps_probe_matches(array $view,array $g,array $r):bool {
    if($view['src'] && (int)$r['source_id']!==$view['src'])return false;
    if($view['tab']==='issues' && !$g['issue'])return false;
    $cause=$view['cause'];
    if($cause==='absent'){if($r['present'])return false;}
    elseif($cause==='conflict'){if(!$g['conflict'])return false;}
    elseif($cause==='off'){if($r['probe'])return false;}
    elseif($cause!==''){
        if(!$r['probe'] || !$r['present'])return false;
        if($cause!=='current' && ($cause==='uncertain'?$r['health']!=='uncertain':$r['probe_kind']!==$cause))return false;
    }elseif($view['tab']==='issues' && $view['src'] && !$r['reason'] && !$g['conflict'] && !$g['hidden']
        && $g['status']!=='hidden' && $r['health']==='ok')return false;
    if($view['q']==='')return true;
    $search=[$g['name'],(string)$g['aid'],$g['conflict'],$r['id'],$r['name'],$r['source'],$r['exact'],$r['reason'],$r['probe_label']];
    return stripos(implode(' ',$search),$view['q'])!==false;
}
// Read the catalog once. Keep only group keys, never historic probe rows or task totals.
function xgps_probe_summary(array $view,array $groups):array {
    $rows=$causes=[];
    $stats=['ok'=>0,'uncertain'=>0,'retry'=>0,'missing'=>0,'pending'=>0];
    $apps=$affected=0;
    foreach($groups as $key=>$g){
        $included=$alert=$match=false;
        foreach($g['items'] as $r){
            if($view['src'] && (int)$r['source_id']!==$view['src'])continue;
            if($r['probe'] && $r['present']){
                $included=true;
                ++$stats[$r['health']];
                if(in_array($r['health'],['uncertain','retry','missing'],true))$alert=true;
                $k=$r['probe_kind'];
                $causes[$k]=($causes[$k]??0)+1;
            }
            if(!$match && xgps_probe_matches($view,$g,$r))$match=true;
        }
        if($match)$rows[]=$key;
        if($included)++$apps;
        if($alert)++$affected;
    }
    $causes['uncertain']=$stats['uncertain'];
    $causes['current']=array_sum($stats);
    return compact('rows','stats','apps','affected','causes');
}
function xgps_multi_groups(array $view,array $cfg,array $plan):void {
    $issue=$view['tab']==='issues';
    $summary=xgps_probe_summary($view,$plan['groups']);
    $rows=$summary['rows'];
    $view['page']=min($view['page'],max(1,(int)ceil(count($rows)/$view['per_page'])));
    $offset=($view['page']-1)*$view['per_page'];
    $part=$byName=$byBundle=[];
    foreach(array_slice($rows,$offset,$view['per_page']) as $key){
        $g=$plan['groups'][$key];
        foreach($g['items'] as $id=>$member){
            if(!xgps_probe_matches($view,$g,$member))continue;
            $part[$key][$id]=$member;
            if(!$g['aid']){
                $byName[$member['namekey']]=[];
                if($member['exact'])$byBundle[$member['exact']]=[];
            }
        }
    }
    // Only collect association suggestions for unbound items on this page.
    if($byName || $byBundle)foreach($plan['groups'] as $sample)if($sample['aid']){
        foreach($sample['items'] as $member){
            if(isset($byName[$member['namekey']]))$byName[$member['namekey']][$sample['aid']]=$sample['name'];
            if(isset($byBundle[$member['exact']]))$byBundle[$member['exact']][$sample['aid']]=$sample['name'];
        }
    }
    $map=['ok'=>['正常','on'],'off'=>['不检测',''],'missing'=>['链接失效','bad'],'retry'=>['待复查','warn'],'uncertain'=>['待核实','warn'],'pending'=>['待检测','blue']];
    $reviewLimit=XgpSubscriptionEngine::probeReviewLimit($cfg);
    $sourceName=$view['src']?($plan['sources'][$view['src']]['name']??'来源已移除'):'全部订阅源';
    $now=time();
?>
<section class="xs-panel" id="xm-current">
<div class="xs-head"><div><h3 class="xm-wrapword"><?=xgps_h($sourceName)?> · 当前检测结果</h3>
<p class="xs-muted">按所选源统计，涉及 <b><?=$summary['apps']?></b> 个应用，其中 <b><?=$summary['affected']?></b> 个有异常链接。仅统计上游仍有、已订阅且允许检测的当前地址，每个来源条目计一次。</p></div>
<a class="xs-link" href="<?=xgps_h(xgps_link($view))?>#xm-current">刷新统计</a></div>
<div class="xm-current">
<?php foreach(['current'=>$summary['causes']['current']]+$summary['stats'] as $kind=>$count):
    [$caption,$tone]=$map[$kind]??['全部链接',''];
    $dest=in_array($kind,['current','ok'],true)?'aggregate':'issues'; ?>
<a href="<?=xgps_h(xgps_link($view,['cause'=>$kind,'tab'=>$dest,'q'=>'','page'=>1]))?>#xm-current" class="<?=$tone?>" <?=$view['cause']===$kind && $view['tab']===$dest?'aria-current="true"':''?>><?=$caption?><b><?=$count?></b></a>
<?php endforeach; ?>
</div>
<div class="xs-head"><div><h3><?=$issue?'异常应用':'应用与来源'?> <span class="xm-pill"><?=count($rows)?> 个应用</span></h3>
<p class="xs-muted"><?=$issue?'含异常链接、待检测、上游缺失和关联问题。':'全站共 '.$plan['totals']['groups'].' 个聚合应用，'.$plan['totals']['duplicates'].' 个有多个来源。'?>展开可管理匹配的来源。</p></div>
<?php if($cfg['enabled'] && $cfg['checks']): ?>
<form method="post" action="subscriptions.php"><?php xgps_form_fields('multi_due',$view); ?><button class="btn btn-secondary">全站到期检测 · 最多 <?=$reviewLimit?> 个地址</button></form>
<?php endif; ?></div>
<form class="xm-query" action="subscriptions.php#xm-current" method="get">
<?php xgps_hidden('tab',$view['tab']); ?>
<select name="src" aria-label="按订阅源筛选"><option value="">全部订阅源</option>
<?php if($view['src'] && !isset($plan['sources'][$view['src']])): ?><option value="<?=$view['src']?>" selected>来源已移除</option><?php endif; ?>
<?php foreach($plan['sources'] as $s): ?><option value="<?=(int)$s['id']?>" <?=$view['src']===(int)$s['id']?'selected':''?>><?=xgps_h($s['name'])?></option><?php endforeach; ?>
</select>
<select name="cause" aria-label="筛选原因或状态"><option value=""><?=$issue?'全部异常原因':'全部检测状态'?></option>
<?php foreach(xgps_probe_filters($view['tab']) as $kind=>$text): ?>
<option value="<?=xgps_h($kind)?>" <?=$view['cause']===$kind?'selected':''?>><?=xgps_h($text)?><?=isset($summary['causes'][$kind])?'（'.$summary['causes'][$kind].'）':''?></option>
<?php endforeach; ?></select>
<input type="search" placeholder="应用名称、ID、标识或异常原因" name="q" aria-label="搜索聚合应用" value="<?=xgps_h($view['q'])?>"><button type="submit" class="btn btn-primary">查询</button>
<a class="xs-link" href="<?=xgps_h(xgps_link(['tab'=>$view['tab'],'per_page'=>$view['per_page']]))?>#xm-current">重置</a>
<?php xgps_page_size($view); ?></form>
<?php if($cfg['enabled'] && $part):?>
<form method="post" action="subscriptions.php" class="xm-toolbar" id="xm-batch" data-limit="<?=$reviewLimit?>" onsubmit="return event.submitter?.value==='probe_review' || !['hide','exclude'].includes(this.manage.value) || confirm('确认对勾选的来源执行此操作？本地记录将保留。')">
<?php xgps_form_fields('multi_decide',$view);xgps_hidden('confirm','1'); ?>
<label hidden data-page-pick><input type="checkbox" class="xs-check">全选本页可复查项</label>
<button type="button" hidden data-batch-pick class="xm-link">选择一批</button>
<button type="button" hidden data-clear-pick class="xm-link">清空</button>
<?php if($cfg['checks']): ?><button class="btn btn-primary" name="op" value="probe_review">复查所选</button><?php endif; ?>
<span class="xs-muted" data-batch-count aria-live="polite">复查每批最多 <?=$reviewLimit?> 项，仅更新检测结果。</span>
<div class="xm-manage"><select name="manage" aria-label="其他批量操作"><option value="">其他批量操作</option><option value="select">按策略重新选源</option><option value="show">恢复已验证的自动下架应用</option><option value="hide">手动下架应用</option><option value="exclude">解除所选来源订阅</option><?php if(is_file(__DIR__.'/../includes/xgp-bulk-apps.php')): ?><option value="review_delete">前往应用管理确认删除</option><?php endif; ?></select>
<button class="xm-link" name="op" value="manage">执行</button></div>
</form>
<?php endif; ?>
<?php if(!$part): ?><div class="xs-empty"><?=$issue?'没有匹配的异常记录':'未找到匹配的已订阅应用'?></div><?php endif; ?>
<?php foreach($part as $groupKey=>$members):
    $g=$plan['groups'][$groupKey];
    $live=$g['items'][$g['active']]??null;
    $first=reset($members);
    $preview=$g['best']?$g['items'][$g['best']]:null;
    $alerts=[];
    foreach($members as $item)if($item['present'] && $item['probe'] && in_array($item['health'],['missing','uncertain','retry'],true))$alerts[$item['probe_label']]=true;
?>
<details class="xm-group" <?=$issue && count($part)<8?'open':''?>>
<summary>
<div class="xm-wrapword"><strong><?=xgps_h($g['name'])?></strong><small><?=$g['aid']?'应用 #'.$g['aid']:'尚未入库'?> · <?=xgps_h($first['exact']?:'源内标识')?></small></div>
<div class="xm-wrapword"><?=xgps_h($g['version']?:'—')?><small><?=xgps_h($live['source']??'尚未选源')?></small></div>
<div><?=$g['ready']?> / <?=count($g['items'])?> 可选<small><?=$g['pin']?'锁定来源':'按策略选择'?></small></div>
<div class="xm-wrapword"><span class="xm-pill <?=$g['issue']?'warn':'on'?>"><?=xgps_h($g['conflict']?'待确认':($g['hidden']?'自动下架':($g['issue']?'需关注':'正常')))?></span>
<?php if($alerts): ?><small class="xm-cause"><?=xgps_h(implode(' · ',array_keys($alerts)))?></small><?php endif; ?>
<?php if($preview && $preview['id']!=$g['active']): ?><small>建议：<?=xgps_h($preview['source'])?></small><?php endif; ?></div>
</summary>
<?php if($g['issue'] && !isset($alerts[$g['issue']])): ?><span class="xs-issue">整组提示　<?=xgps_h($g['issue'])?></span><?php endif; ?>
<?php if(count($members)<count($g['items'])): ?><span class="xs-muted">已按条件隐藏同组其他 <?=count($g['items'])-count($members)?> 个来源。</span><?php endif; ?>
<?php foreach($members as $key=>$r):
    [$label,$tone]=$map[$r['health']]??['待核实','warn']; ?>
<div class="xm-row">
<div class="xm-top"><div class="xm-badges xm-wrapword">
<label><?php if($cfg['enabled']): ?><input class="xs-check" type="checkbox" name="ids[]" form="xm-batch" value="<?=$key?>" <?=$r['probe'] && $r['present'] && (!$issue || $r['health']!=='ok')?'data-reviewable':''?>><input type="hidden" form="xm-batch" name="sig[<?=$key?>]" value="<?=$g['signature']?>"><?php endif; ?>
<b><?=xgps_h($r['source'])?></b></label>
<?php if($g['active']===$key): ?><span class="xm-pill blue">当前使用</span><?php endif; ?>
<span><?=xgps_h($r['version'])?></span><span class="xs-muted">优先级 <?=$r['priority']?></span>
<span class="xm-pill <?=$tone?>"><?=$label?><?=$r['probe'] && $r['code'] && $r['health']!=='uncertain'?' · '.$r['code']:''?></span>
<?php if(!empty($r['veto'])): ?><span class="xs-issue">与已关闭的来源同址，跳过检测</span><?php endif; ?>
<?php if($r['probe'] && $r['present'] && $r['health']==='uncertain'): ?><span class="xs-issue"><?=xgps_h($r['probe_label'])?></span>
<?php elseif($r['reason']): ?><span class="xs-issue"><?=xgps_h($r['reason'])?></span><?php endif; ?>
<?php if($g['active']===$key && $g['recoverable']): ?>
<span class="xm-pill blue">原地址连续正常 <?=$g['recovery']?>/<?=$cfg['recoveries']?><?=$g['recovery']>=$cfg['recoveries']?' · 待同步恢复':''?></span>
<?php endif; ?>
</div><div class="xs-muted xm-times"><span><?=$r['probe']?($r['at']?'上次检测 '.date('m-d H:i',$r['at']):'尚未检测'):'本次不请求下载地址'?></span>
<?php if($r['probe'] && $r['present']): ?>
<?php if($r['probe_kind']==='bad_escape'): ?><span>等待上游更新地址</span>
<?php elseif($r['probe_next']): ?><span><?=$r['probe_next']>$now?'最早自动复查 '.date('m-d H:i',$r['probe_next']):'已到复查时间'?></span><?php endif; ?>
<?php endif; ?></div></div>
<?php if($cfg['enabled']): ?>
<form class="xm-ops" method="post" action="subscriptions.php" onsubmit="return !['exclude','separate','link'].includes(event.submitter?.value) || confirm('请核实关联对象，确认执行此操作？')">
<?php xgps_form_fields('multi_decide',$view);xgps_hidden('ids[]',$key);xgps_hidden("sig[$key]",$g['signature']);xgps_hidden('confirm','1'); ?>
<?php if($r['probe'] && $r['present']): ?><button name="op" value="probe_review" class="xm-link" title="仅更新本条地址的检测结果">单独复查</button>
<?php elseif($r['probe']): ?><button name="op" value="recheck" class="xm-link">检测原地址并按策略处理</button><?php endif; ?>
<?php if($g['aid']): ?>
<?php if($g['pin']===$key): ?><button class="xm-link" name="op" value="unpin">解除锁定</button>
<?php elseif(!$r['reason']): ?><button class="xm-link" name="op" value="pin"><?=$g['active']===$key?'锁定当前来源':'切换并锁定'?></button><?php endif; ?>
<?php else: ?>
<?php $options=($byName[$r['namekey']]??[])+($byBundle[$r['exact']]??[]); if($options): ?>
<span class="xs-muted">可能关联：<?php foreach(array_slice($options,0,3,true) as $oid=>$oname): ?> #<?=$oid?> <?=xgps_h($oname)?><?php endforeach; ?></span>
<?php endif; ?>
<input name="target" type="number" min="1" list="xm-targets" placeholder="输入原应用 ID" aria-label="关联目标应用 ID"><button class="xm-link" name="op" value="link">关联原应用</button>
<?php endif; ?>
<?php if(!$r['local_app_id'] && $g['active']!==$key && $g['pin']!==$key): ?><button class="xm-link" name="op" value="separate">保留独立应用</button><?php endif; ?>
<button class="xm-link" name="op" value="exclude">不再订阅</button>
</form>
<?php endif; ?>
</div>
<?php endforeach; ?>
</details>
<?php endforeach; ?>
<datalist id="xm-targets"><?php foreach(array_slice($plan['groups'],0,500) as $g)if($g['aid']): ?><option value="<?=$g['aid']?>"><?=xgps_h($g['name'])?></option><?php endif; ?></datalist>
<?php xgps_multi_pages($view,$offset+$view['per_page']<count($rows)); ?>
</section>
<script>
(() => {
    const form=document.getElementById('xm-batch');
    if(!form)return;
    const boxes=Array.from(document.querySelectorAll('input[type=checkbox][form=xm-batch]')),
        eligible=boxes.filter(box=>box.hasAttribute('data-reviewable')),
        pick=form.querySelector('[data-page-pick]'), all=pick.querySelector('input'),
        batch=form.querySelector('[data-batch-pick]'), clear=form.querySelector('[data-clear-pick]'),
        review=form.querySelector('button[value=probe_review]'), manage=form.querySelector('button[value=manage]'),
        label=form.querySelector('[data-batch-count]'), limit=Number(form.dataset.limit);
    pick.hidden=!eligible.length;
    batch.hidden=eligible.length<=limit;
    batch.textContent='选前 '+limit+' 项';
    function update(){
        const count=boxes.filter(box=>box.checked).length, valid=eligible.filter(box=>box.checked).length;
        all.checked=valid>0 && valid===eligible.length;
        all.indeterminate=valid>0 && !all.checked;
        clear.hidden=!count;
        manage.disabled=!count || count>100 || !form.elements.manage.value;
        if(review)review.disabled=!count || valid!==count || count>limit;
        const note=count>100?'其他操作每批最多 100 项':!review?'检测已关闭':
            valid!==count?'含不参与批量复查的来源':count>limit?'复查每批最多 '+limit+' 项，请分批选择':
            '每批最多复查 '+limit+' 项，仅更新检测结果';
        label.textContent=(count?'已选 '+count+' 项 · ':'')+note;
    }
    function select(items){
        const included=new Set(items);
        boxes.forEach(box=>{box.checked=included.has(box);});
        update();
    }
    all.addEventListener('change',()=>select(all.checked?eligible:[]));
    batch.addEventListener('click',()=>select(eligible.slice(0,limit)));
    clear.addEventListener('click',()=>select([]));
    boxes.forEach(box=>box.addEventListener('change',update));
    form.elements.manage.addEventListener('change',update);
    form.addEventListener('submit',e=>{
        if(e.defaultPrevented)return;
        // Avoid sending a signature for every unselected sibling on a large page.
        boxes.forEach(box=>{box.nextElementSibling.disabled=!box.checked;});
    });
    update();
})();
</script>
<?php }

require_once __DIR__.'/subscriptions-cdn.php';
function xgps_cdn_options(bool $preview=false):?array {
    if(!isset($_POST['cdn_enabled'])
        && !isset($_POST['cdn_host']) && !isset($_POST['cdn_kind']) && !isset($_POST['cdn_origin']))return null;
    $fields=['host'=>'','kind'=>'jsdelivr','enabled'=>'0','origin'=>''];
    foreach($fields as $key=>$default){
        $v=$_POST['cdn_'.$key]??$default;
        if(!is_string($v)||strlen($v)>264)throw new XgpsFormException('请检查 CDN 设置。');
        $fields[$key]=$v;
    }
    if(!in_array($fields['enabled'],['1','0'],true))throw new XgpsFormException('CDN 开关无效。');
    $fields['enabled']=(int)$fields['enabled'];
    // Keep the neutral, disabled storage representation for an untouched
    // preset, so saving an unrelated field never creates a CDN table.
    if(!$preview && !$fields['enabled'] && $fields['kind']==='auto' && $fields['host']==='cdn.jsdelivr.net'
        && $fields['origin']===XgpSubscriptionEngine::CDN_PROXY)return ['enabled'=>0];
    return $fields;
}

function xgps_cdn_fields(?string $url,array $cdn,bool $probeCdn=false):void {
    $new=$url===null;
    $feed=$new?null:XgpSubscriptionEngine::cdnFeedOrigin($url);
    $can=!$new && XgpSubscriptionEngine::cdnDownloadsAllowed($url);
    $proxied=$feed!==null && $feed!==$url;
    $feedType='other';
    if($proxied)$feedType='proxy';
    elseif($feed!==null && stripos($url,'https://cdn.jsdelivr.net/')===0)$feedType='jsdelivr';
    elseif($feed!==null)$feedType=XgpSubscriptionEngine::cdnFilePath($url,true)===null?'release':'raw';
    // Preselect both providers only on an unconfigured source. Existing
    // enabled sources and saved custom domains retain their original type.
    $preset=!$cdn || $cdn===['enabled'=>0,'kind'=>'jsdelivr','host'=>'cdn.jsdelivr.net','origin'=>''];
    $kind=$preset?'auto':$cdn['kind'];
    $host=$cdn['host']??'cdn.jsdelivr.net';
    $origin=($cdn['origin']??'')?:XgpSubscriptionEngine::CDN_PROXY;
    $on=$can && !empty($cdn['enabled']);
    static $styles=false;
    if(!$styles){xgps_cdn_style();$styles=true;}
?>
<div class="wide xm-cdn" <?=$new?'data-cdn-new':''?> data-feed-type="<?=$feedType?>">
<div class="xm-top"><label class="xm-check">
<input name="cdn_enabled" type="checkbox" role="switch" value="1" <?=$can?'':'disabled'?> <?=$on?'checked':''?>>
智能 CDN 加速</label>
<span class="xm-pill <?=$can?'blue':''?>" data-cdn-tag><?=$can?($feed===null?'仅加速 GitHub 下载':($proxied?'GitHub · 目录走代理':'GitHub 来源')):($new?'请先填写订阅地址':'不支持此源')?></span>
</div>
<p class="xs-muted" data-cdn-note <?=$can?'hidden':''?>>填写原始 HTTPS 地址即可。自动识别公开的 GitHub 目录和应用链接，其他地址保持原样。</p>
<div data-cdn-editor <?=$can?'':'hidden'?>>
<p class="xs-muted" data-role="transport" aria-live="polite"></p>
<div class="xc-setup">
<label class="xs-field">CDN 类型
<select name="cdn_kind" <?=$can?'':'disabled'?>><?php xgps_price_options(['auto'=>'智能加速（推荐）','jsdelivr'=>'jsDelivr 加速','ghproxy'=>'GitHub 代理加速'],$kind); ?></select>
</label>
<label class="xs-field"><span data-role="primary"><?=$kind==='ghproxy'?'GitHub 加速域名':'jsDelivr 域名'?></span>
<input name="cdn_host" maxlength="263" value="<?=xgps_h($host)?>" autocomplete="off" autocapitalize="off" spellcheck="false" <?=$can?'':'disabled'?>>
</label>
<label class="xs-field" data-role="secondary" <?=$kind==='auto'?'':'hidden'?>>GitHub 加速域名
<input name="cdn_origin" maxlength="263" value="<?=xgps_h($origin)?>" autocomplete="off" autocapitalize="off" spellcheck="false" <?=$can&&$kind==='auto'?'':'disabled'?>>
</label>
</div>
<p class="xs-muted" data-role="description"></p>
<div class="xc-probe" data-role="probe-control" hidden>
<?php xgps_multi_switch('probe_cdn','下载地址检测也使用 CDN',$probeCdn); ?>
<span class="xs-muted" data-role="probe-note"></span>
</div>
<div class="xc-bar">
<button type="button" class="btn btn-secondary btn-sm" data-role="preview"><?=$new?'预览转换示例':'预览转换效果'?></button>
<span class="xs-muted"><?=$new?'使用示例文件，不读取此源':'仅使用本站已同步的目录'?> · 按开启后预览，不保存、不测速</span>
</div>
<noscript>请启用 JavaScript 后切换 CDN 类型或预览效果。</noscript>
<p class="xs-issue" data-role="error" role="alert" hidden></p>
<section class="xc-result" aria-label="CDN 转换预览" data-role="result" hidden>
<div class="xc-bar xc-between"><strong><?=$new?'转换示例':'转换效果预览'?></strong>
<button type="button" class="xm-link" data-role="close">收起预览</button></div>
<p class="xc-summary" data-role="summary" role="status"></p>
<div data-role="feed-preview"></div>
<div data-role="sample"></div>
<?php if(!$new): ?>
<button type="button" data-role="expand" class="xm-link" aria-expanded="false">查看转换明细 ↓</button>
<div data-role="details" hidden>
<div class="xc-tools">
<input type="search" data-role="query" maxlength="80" placeholder="搜索应用名称或下载域名" aria-label="搜索应用名称或下载域名">
<select data-role="filter" aria-label="筛选转换结果">
<option value="all">全部应用</option><option value="converted">可转换</option><option value="original">保留原链</option>
<option value="jsdelivr">jsDelivr 加速</option><option value="ghproxy">GitHub 代理加速</option>
<option value="release">Releases 附件</option><option value="raw">仓库文件</option>
</select>
<button type="button" class="btn btn-secondary btn-sm" data-role="search">搜索</button>
</div>
<div data-role="rows"></div>
<div class="xc-bar xc-between"><span class="xs-muted" data-role="page"></span>
<div class="xc-bar"><button type="button" class="xm-link" data-role="prev">上一页</button><button type="button" class="xm-link" data-role="next">下一页</button></div>
</div>
</div>
<?php endif; ?>
</section>
</div>
</div>
<?php }
