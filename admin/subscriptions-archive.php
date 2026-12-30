<?php
// Included after the admin and session guards in subscriptions.php.
if(!function_exists('xgps_form_fields')){http_response_code(404);exit;}

function xgps_archive_post($engine,string $action,array $view):void {
    $id=$view['src']; // On this tab src always identifies the saved list, not a live source.
    if($view['tab']!=='archive'||!$id)throw new XgpsFormException('请先打开要管理的清单。');
    if($action==='archive_prepare'){
        unset($_SESSION['xgp_archive_review']);
        $scope=xgps_scalar($_POST,'scope');
        $ids=[];
        if($scope==='single'){
            $app=xgps_id($_POST['app_id']??0);
            if(!$app)throw new XgpsFormException('应用编号无效。');
            $ids=[$app];
            $scope='selected';
        }elseif($scope==='selected'){
            $ids=xgps_selected_ids($view['per_page']);
        }elseif(!in_array($scope,['all','forget'],true)){
            throw new XgpsFormException('请选择要执行的清理操作。');
        }
        if($scope==='all'&&$view['q']!=='')throw new XgpsFormException('请先清空搜索，查看完整清单后再清理全部独有应用。');
        $review=$engine->previewRemovedApps($id,$scope,$ids);
        if($scope!=='forget'&&(!$review['count']||($scope==='selected'&&count($ids)!==(int)$review['count'])))
            throw new XgpsFormException('可清理的应用已变化，请重新选择。');
        $_SESSION['xgp_archive_review']=[
            'token'=>bin2hex(random_bytes(32)),'expires'=>time()+300,'view'=>$view,
            'scope'=>$scope,'ids'=>$ids,'review'=>$review
        ];
        header('Location: '.xgps_link($view).'&review=1',true,303);
        exit;
    }
    if(!in_array($action,['archive_cancel','archive_confirm'],true))throw new XgpsFormException('清单操作无效。');
    $ticket=$_SESSION['xgp_archive_review']??null;
    if(!$ticket||$ticket['view']!==$view||!hash_equals($ticket['token'],xgps_scalar($_POST,'archive_ticket')))
        throw new XgpsFormException('清单确认已失效，请重新预览。');
    unset($_SESSION['xgp_archive_review']);
    if($action==='archive_cancel')xgps_finish($view,'ok','已取消，应用与清单均未更改。');
    if($ticket['expires']<=time())throw new XgpsFormException('确认已过期，请重新预览。');
    // Read targets only from the one-time ticket. The engine rechecks the live relationships.
    $review=$ticket['review'];
    $result=$engine->confirmRemovedApps($id,$ticket['scope'],$ticket['ids'],$review['fingerprint']);
    $name='「'.$review['archive']['name'].'」';
    if($result['forgotten'])xgps_finish(['tab'=>'archive','per_page'=>$view['per_page']],'ok','已移除'.$name.'的清单，本地应用未更改。');
    xgps_finish($view,'ok','已从应用库永久删除'.$name.'的 '.(int)$result['deleted'].' 个独有应用。');
}

function xgps_archive_data($engine,array $view):array {
    $index=['tab'=>'archive','per_page'=>$view['per_page']];
    if($view['src']&&xgps_scalar($_GET,'review')==='1'){
        $ticket=$_SESSION['xgp_archive_review']??null;
        if(!$ticket||$ticket['view']!==$view||$ticket['expires']<=time())
            xgps_finish($view,'note','确认已过期或已处理，请检查当前清单。');
        return ['ticket'=>$ticket];
    }
    if($view['src']){
        try{$data=$engine->removedApps($view['src'],$view['page'],$view['per_page'],$view['q']);}
        catch(XgpSubscriptionException $e){xgps_finish($index,'error',$e->getMessage());}
    }else{
        $data=$engine->removedSources($view['page'],$view['per_page']);
    }
    $data['pages']=max(1,(int)ceil($data['total']/$view['per_page']));
    if($view['page']>$data['pages']){
        header('Location: '.xgps_link($view,['page'=>$data['pages']]),true,302);
        exit;
    }
    return $data;
}

function xgps_archive_review(array $ticket):void {
    $review=$ticket['review'];
    $source=$review['archive'];
    $forget=$ticket['scope']==='forget';
    $all=$ticket['scope']==='all';
    $count=(int)$review['count']; ?>
<section class="xs-panel xs-confirmbox" aria-labelledby="xa-review-title">
    <div class="xs-head"><h3 id="xa-review-title"><?= $forget?'仅移除这份清单？':'确认永久删除 '.$count.' 个应用？' ?></h3>
        <span class="xm-pill warn">等待确认</span></div>
    <p class="xm-wrapword"><strong><?=xgps_h($source['name'])?></strong> · 原订阅源 #<?=(int)$source['source_id']?> · <?=date('Y-m-d H:i:s',(int)$source['removed_at'])?> 删除</p>
    <?php if($forget): ?>
    <p>只删除这份清单，不删除任何应用。移除后无法再通过这份清单查找或清理应用。</p>
    <?php else: ?>
    <p><?=$all?'将清理整份清单中所有可清理的独有应用，包含其他分页。':'只清理本次选中的应用。'?>这些应用将从应用库永久删除，无法撤销。</p>
    <p class="xs-muted xm-wrapword"><?=xgps_h(implode('、',$review['names']))?><?=$count>count($review['names'])?' 等 '.$count.' 项':''?></p>
    <?php endif; ?>
    <p class="xs-muted">请在 5 分钟内确认。清单或应用状态变化时，请重新预览。</p>
    <form class="xs-row" method="post" action="subscriptions.php">
        <?php xgps_form_fields('',$ticket['view']);xgps_hidden('archive_ticket',$ticket['token']); ?>
        <button type="submit" name="action" value="archive_cancel" class="btn btn-secondary">取消</button>
        <button type="submit" name="action" value="archive_confirm" class="btn xs-confirm"><?=$forget?'确认移除清单':'确认永久删除 '.$count.' 项'?></button>
    </form>
</section>
<?php }

function xgps_archive_tab(array $view,array $data):void {
    if(isset($data['ticket'])){xgps_archive_review($data['ticket']);return;}
    $index=['tab'=>'archive','per_page'=>$view['per_page']]; ?>
<style>
.xa-list{padding:0;margin:0;list-style:none}
.xa-list li{display:grid;gap:14px;align-items:center;font-size:14px;border-top:1px solid #e4ebf3;padding:14px 0}
.xa-list li:last-child{padding-bottom:0}
.xa-list li>div{min-width:0;overflow-wrap:anywhere}
.xa-list .xs-muted{display:block;margin-top:3px}
.xa-lists li{grid-template-columns:minmax(0,1fr) minmax(180px,30%) auto}
.xa-apps li{grid-template-columns:20px minmax(0,1fr) minmax(0,1fr) 68px}
.xa-status{display:flex;align-items:center;gap:6px 10px;flex-wrap:wrap}
.xa-status .xs-muted{margin:0}
.xa-toolbar{display:flex;gap:8px 12px;flex-wrap:wrap;align-items:center;justify-content:space-between;padding:10px 0}
.xa-toolbar label{font-size:13px;cursor:pointer}
.xa-toolbar [hidden]{display:none!important}
.xa-toolbar .btn,.xa-list .btn{font-size:13px;padding:7px 12px}
.xa-toolbar input:disabled,.xa-apps input:disabled{cursor:default}
.xa-panel .xs-searchline{margin-bottom:4px}
.xa-panel .xs-head{margin-bottom:6px}
.xa-panel .xm-metrics{margin:16px 0}
.xa-panel .xm-stat{background:#f8fafe;padding:12px 16px;gap:2px}
.xa-panel .xm-stat b{font-size:21px}
.xa-panel .xs-empty{padding:36px 12px}
.xa-panel .xs-empty h3{margin-bottom:6px}
.xa-actions{gap:8px}
.xa-actions .btn{font-size:13px;padding:7px 12px}
.xa-title{flex:1 1 240px;min-width:0;overflow-wrap:anywhere}
.xa-list .xa-clear{color:#ad3434;border:1px solid transparent;background:none}
.xa-list .xa-clear:hover{background:#fff2f2;border-color:#efcece}
@media(max-width:700px){
 .xa-list li{gap:5px 9px}
 .xa-lists li{grid-template-columns:minmax(0,1fr) auto}
 .xa-lists li>a{grid-area:1/2/3/3}
 .xa-lists li>div:nth-child(2){grid-column:1;font-size:13px}
 .xa-apps li{grid-template-columns:18px minmax(0,1fr) 58px}
 .xa-apps .xa-status{grid-column:2/4}
 .xa-apps li>button{grid-area:1/3/2/4}
 .xa-panel .xm-stat{padding:9px 11px}
 .xa-panel .xs-searchline input[type=search]{min-width:100px;flex-basis:55%}
 .xa-panel .xs-searchline .xs-size{margin-left:0}
 .xa-toolbar .xs-row{gap:8px}
}
</style>
<section class="xs-panel xa-panel">
<?php if(!$view['src']): ?>
    <div class="xs-head">
        <div class="xs-row"><h3>已删除的订阅源</h3><span class="xs-tag"><?=(int)$data['total']?> 份清单</span></div>
        <?php if($data['total']): ?>
        <form class="xs-row" method="get" action="subscriptions.php">
            <?php xgps_hidden('tab','archive');xgps_page_size($view); ?>
            <button type="submit" class="btn btn-secondary xs-size-submit">应用</button>
        </form>
        <?php endif; ?>
    </div>
    <p class="xs-muted">这里只记录启用此功能后删除并保留应用的订阅源。查看清单不会重新订阅或访问上游。</p>
    <?php if(!$data['rows']): ?>
    <div class="xs-empty"><h3>暂无应用清单</h3><p class="xs-muted">以后删除订阅源时，保留已关联的本地应用，就能在这里查看和清理。</p></div>
    <?php else: ?>
    <ul class="xa-list xa-lists">
    <?php foreach($data['rows'] as $source): ?>
        <li><div><strong><?=xgps_h($source['name'])?></strong> <span class="xm-pill">#<?=(int)$source['source_id']?></span>
            <span class="xs-muted">删除于 <?=date('Y-m-d H:i:s',(int)$source['removed_at'])?></span></div>
            <div>原有 <?=(int)$source['total']?> 项　<span class="xm-pill <?=$source['remaining']?'blue':'on'?>"><?=$source['remaining']?'清单剩余 '.(int)$source['remaining'].' 项':'已清理'?></span></div>
            <a class="btn btn-secondary" href="<?=xgps_h(xgps_link($index,['src'=>(int)$source['id']]))?>" aria-label="查看 <?=xgps_h($source['name'])?> 的清单">查看清单 →</a>
        </li>
    <?php endforeach; ?>
    </ul>
    <?php endif; ?>
<?php else: xgps_archive_apps($view,$data,$index); endif; ?>
<?php if($data['total']): ?>
    <div class="xs-pages"><span class="xs-muted">共 <?=(int)$data['total']?> 项 · 第 <?=$view['page']?> / <?=$data['pages']?> 页</span>
    <div class="xs-row">
    <?php if($view['page']>1): ?><a class="xs-link" href="<?=xgps_h(xgps_link($view,['page'=>$view['page']-1]))?>">上一页</a><?php endif; ?>
    <?php if($view['page']<$data['pages']): ?><a class="xs-link" href="<?=xgps_h(xgps_link($view,['page'=>$view['page']+1]))?>">下一页</a><?php endif; ?>
    </div></div>
<?php endif; ?>
</section>
<?php }

function xgps_archive_apps(array $view,array $data,array $index):void {
    $source=$data['archive'];
    $labels=['available'=>['on','可清理'],'protected'=>['blue','受保护'],'missing'=>['','已不存在']];
    $onPage=count(array_filter($data['rows'],fn($r)=>$r['state']==='available'));
    $unfiltered=$view['q']==='';
    ?>
    <a class="xs-link" href="<?=xgps_h(xgps_link($index))?>">← 已删除的订阅源</a>
    <div class="xs-head">
        <div class="xa-title"><h3><?=xgps_h($source['name'])?></h3>
            <p class="xs-muted">原订阅源 #<?=(int)$source['source_id']?> · <?=date('Y-m-d H:i:s',(int)$source['removed_at'])?> 删除</p></div>
        <div class="xs-row xa-actions">
            <form method="post" action="subscriptions.php">
                <?php xgps_form_fields('archive_prepare',$view); ?>
                <button class="btn btn-secondary" type="submit" name="scope" value="forget">仅移除清单</button>
            </form>
            <?php if($unfiltered): ?>
            <form method="post" action="subscriptions.php">
                <?php xgps_form_fields('archive_prepare',$view); ?>
                <button class="btn xs-danger" type="submit" name="scope" value="all" <?=$data['available']?'':'disabled'?>>清理全部独有应用 (<?=(int)$data['available']?>)</button>
            </form>
            <?php endif; ?>
        </div>
    </div>
    <div class="xm-metrics">
        <div class="xm-stat"><small>删源时保留</small><b><?=number_format($source['total'])?></b></div>
        <div class="xm-stat"><small>可清理</small><b class="blue"><?=number_format($data['available'])?></b></div>
        <div class="xm-stat"><small>受保护</small><b><?=number_format($data['protected'])?></b></div>
        <div class="xm-stat"><small>已不存在</small><b><?=number_format($data['missing'])?></b></div>
    </div>
    <p class="xs-muted">只清理由该源独立导入的应用。共享、手动添加或关联、已修改及来源不明的应用均会保留。仅移除清单不删除应用。</p>
    <?php if(!$source['remaining']): ?>
    <div class="xs-empty">清单内的应用已全部清理，可以移除这份清单。</div>
    <?php return;endif; ?>
    <hr class="xs-divider">
    <form class="xs-searchline" method="get" action="subscriptions.php">
        <?php xgps_hidden('tab','archive');xgps_hidden('src',$view['src']); ?>
        <input type="search" name="q" maxlength="100" aria-label="搜索清单" placeholder="搜索应用名称、版本或 #ID" value="<?=xgps_h($view['q'])?>">
        <button type="submit" class="btn btn-secondary">搜索</button>
        <?php if(!$unfiltered): ?><a class="xs-link" href="<?=xgps_h(xgps_link($view,['q'=>'','page'=>1]))?>">显示全部</a><?php endif; ?>
        <?php xgps_page_size($view); ?>
    </form>
    <?php if(!$data['rows']): ?>
    <div class="xs-empty">没有找到匹配的应用，请更换关键词或显示全部。</div>
    <?php return;endif; ?>
    <form method="post" action="subscriptions.php" id="xa-single"><?php xgps_form_fields('archive_prepare',$view);xgps_hidden('scope','single'); ?></form>
    <form class="xa-toolbar" id="xa-batch" method="post" action="subscriptions.php">
        <?php xgps_form_fields('archive_prepare',$view); ?>
        <div class="xs-row">
            <label id="xa-select-label" hidden><input type="checkbox" class="xs-check" id="xa-select"> 全选本页可清理项</label>
            <span class="xs-muted" id="xa-count" aria-live="polite">本页可清理 <?=$onPage?> 项</span>
        </div>
        <button type="submit" class="btn xs-danger" name="scope" value="selected" <?=$onPage?'':'disabled'?>>清理选中应用</button>
    </form>
    <ul class="xa-list xa-apps">
    <?php foreach($data['rows'] as $row):
        $id=(int)$row['id'];$can=$row['state']==='available';[$color,$status]=$labels[$row['state']]??$labels['protected']; ?>
        <li>
            <input type="checkbox" class="xs-check" name="ids[]" form="xa-batch" value="<?=$id?>" aria-label="选择 <?=xgps_h($row['name'])?> #<?=$id?>" <?=$can?'':'disabled'?>>
            <div><strong><?=xgps_h($row['name'])?></strong><span class="xs-muted">#<?=$id?><?=$row['version']!==''?' · '.xgps_h($row['version']):''?></span></div>
            <div class="xa-status"><span class="xm-pill <?=$color?>"><?=$status?></span>
                <?php if(!$can): ?><span class="xs-muted"><?=xgps_h($row['reason'])?></span><?php endif; ?></div>
            <?php if($can): ?><button class="btn xa-clear" form="xa-single" type="submit" name="app_id" value="<?=$id?>" aria-label="清理 <?=xgps_h($row['name'])?> #<?=$id?>">清理</button><?php endif; ?>
        </li>
    <?php endforeach; ?>
    </ul>
<script>
(function(){
    const boxes=Array.from(document.querySelectorAll('.xa-apps input[form="xa-batch"]:enabled'));
    const select=document.getElementById('xa-select'), count=document.getElementById('xa-count');
    const button=document.querySelector('#xa-batch button[type="submit"]');
    function update(){
        const n=boxes.filter(box=>box.checked).length;
        count.textContent='本页已选 '+n+' / '+boxes.length+' 项';
        button.disabled=n===0;
        select.checked=n>0&&n===boxes.length;
        select.indeterminate=n>0&&n<boxes.length;
    }
    document.getElementById('xa-select-label').hidden=!boxes.length;
    select.addEventListener('change',()=>{boxes.forEach(box=>box.checked=select.checked);update();});
    boxes.forEach(box=>box.addEventListener('change',update));
    window.addEventListener('pageshow',update);
    update();
})();
</script>
<?php }
