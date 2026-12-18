<?php
// Modified from XooUooX/iOS_AppStore (Ning.Si): distribution-aware card administration.
require_once __DIR__.'/../config.php';
require_once __DIR__.'/../includes/class.database.php';
require_once __DIR__.'/common.php';
checkAdminLogin();
require_once __DIR__.'/../includes/xgp-card-admin.php';
require_once __DIR__.'/../includes/xgp-manual-issue.php';
header('Cache-Control: private, no-store');
header('Referrer-Policy: same-origin');

function ckEsc($s): string { return htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
// One dispatch per rendered page, without invalidating other open admin tabs.
function ckDispatchFields(string $action,string $requestId): void { ?>
    <?= csrfField() ?><input type="hidden" name="action" value="<?= ckEsc($action) ?>">
    <input type="hidden" name="request_id" value="<?= ckEsc($requestId) ?>">
<?php }
function ckConsumeDispatch(array $input): void {
    $id=$input['request_id']??null;
    if (($input['confirmed']??null)!=='yes') throw new InvalidArgumentException('请先核对收件邮箱并确认操作。');
    if (!is_string($id) || !preg_match('/\A[0-9a-f]{32}\z/',$id) || empty($_SESSION['ck_dispatch'][$id])) {
        throw new InvalidArgumentException('请求已提交或页面已过期，请先查看手动发卡记录，避免重复发卡。');
    }
    unset($_SESSION['ck_dispatch'][$id]);
}
function ckOptions(array $items,$selected): string {
    $html='';
    foreach ($items as $id=>$text) {
        $html.='<option value="'.ckEsc($id).'"'.((string)$id===(string)$selected?' selected':'').'>'.ckEsc($text).'</option>';
    }
    return $html;
}
function ckTermFields(): void {
    $options=CardKey::typeOptions();
    ?>
    <div class="ck-pair">
        <label>卡密类型<select class="form-control" name="type" data-ck-term required><?= ckOptions($options,1) ?></select></label>
        <label>有效期（天）<input class="form-control" type="number" name="expire_days" min="1" max="36500" step="1" value="30" required></label>
    </div>
    <small style="display:block;margin-top:6px">天卡可设 1–36500 个整天，周卡固定 7 天。</small>
<?php }
function ckHead(string $title): void { ?>
    <header><h3><?= ckEsc($title) ?></h3><button class="ck-x" type="button" aria-label="关闭" data-ck-close>×</button></header>
<?php }
function ckFoot(string $submit): void { ?>
    <footer><button type="button" class="btn btn-secondary" data-ck-close>取消</button><button type="submit" class="btn btn-primary"><?= ckEsc($submit) ?></button></footer>
<?php }
$filters=XgpCardAdmin::filters($_GET);
$page=max(1,(int)($_GET['page']??1));
$base='card_keys.php?'.http_build_query($filters);
$back=$base.'&page='.$page;
try {
    $db=Database::getInstance();
    $admin=new XgpCardAdmin($db);
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        if (!is_string($_POST['csrf_token']??null) || !validateCsrfToken($_POST['csrf_token'])) throw new InvalidArgumentException('页面已过期，请刷新后重试。');
        $action=$_POST['action']??'';
        if (!is_string($action)) throw new InvalidArgumentException('操作无效。');
        if ($action==='export') {
            $admin->export($_POST,$filters);
            exit;
        }
        if ($action==='manual_issue' || $action==='manual_resend') {
            if ($action==='manual_issue') $back='card_keys.php?source=grant';
            ckConsumeDispatch($_POST);
            $message=$action==='manual_issue'?xgpManualIssue($db,$_POST):xgpManualAdminResend($db,$_POST);
        } elseif ($action==='generate') {
            $keys=$admin->generate($_POST);
            $_SESSION['ck_generated']=$keys;
            $message='已生成 '.count($keys).' 张卡密。';
            $back='card_keys.php';
        } elseif (str_starts_with($action,'group_')) {
            $message=$admin->changeGroup($action,$_POST);
            if ($action==='group_remove' && $filters['group']===(string)$_POST['group_id']) $back='card_keys.php';
        } else {
            $message=$admin->mutate($action,$_POST);
        }
        logOperation('卡密管理',$message);
        redirectAfterPost($back,$message);
    }
    $list=$admin->listing($filters,$page);
    $groups=$admin->groups();
} catch (Throwable $e) {
    if (headers_sent()) exit;
    $error=$e instanceof InvalidArgumentException?$e->getMessage():'卡密管理暂时不可用，请检查数据库连接及建表权限。';
    if (!($e instanceof InvalidArgumentException) && in_array($action??'',['manual_issue','manual_resend'],true)) {
        $error='暂时无法确认发送结果。请先核对手动发卡记录和发信队列，不要重复发卡。';
    }
    if ($_SERVER['REQUEST_METHOD']==='POST') redirectAfterPost($back,$error,'danger');
    renderHeader('卡密管理','card_keys');
    echo showMessage($error,'danger');
    renderFooter();
    exit;
}
$manualReady=false;
$manualPlans=[];
$manualUnavailable=false;
try {
    $manualReady=xgpManualReady($db);
    $manualPlans=xgpManualPlans($db);
} catch (Throwable $e) {
    // A mail or plan configuration error must not disable existing card tools.
    $manualUnavailable=true;
}
$requestId=bin2hex(random_bytes(16));
$_SESSION['ck_dispatch']=array_slice($_SESSION['ck_dispatch']??[],-15,null,true);
$_SESSION['ck_dispatch'][$requestId]=true;
$keys=$_SESSION['ck_generated']??[];
unset($_SESSION['ck_generated']);
$groupNames=[0=>'未分组']+array_column($groups,'name','id');
$counts=$list['counts'];
$states=XgpCardAdmin::STATES;
$sources=XgpCardAdmin::SOURCES;
$limits=[20,50,100,150,200];
renderHeader('卡密管理','card_keys');
echo getPrgMessage();
?>
<section class="ck" id="ck-manager">
    <div class="ck-top">
        <h2>卡密列表 <small>共 <?= $counts[''] ?> 张</small></h2>
        <div class="ck-actions">
            <button type="button" class="btn btn-secondary" data-open="ck-groups">分组管理</button>
            <button type="button" class="btn btn-secondary" data-open="ck-export">导出</button>
            <button type="button" class="btn ck-dispatch" data-open="ck-manual">手动发卡</button>
            <button type="button" class="btn btn-primary" data-open="ck-generate"><span aria-hidden="true">＋</span> 批量生成</button>
        </div>
    </div>
    <nav class="ck-stats" aria-label="按卡密状态筛选">
    <?php foreach ($states as $state=>$label):
        $active=$state===$filters['status'];
        $url='card_keys.php?'.http_build_query(['status'=>$active?'':$state]+$filters); ?>
        <a href="<?= ckEsc($url) ?>" class="ck-<?= $state ?>" <?= $active?'aria-current="true"':'' ?>>
            <span><?= $label ?></span><strong><?= $counts[$state] ?></strong>
        </a>
    <?php endforeach; ?>
    </nav>
    <form method="get" id="ck-filters">
        <select class="form-control" aria-label="卡密状态" name="status"><?= ckOptions([''=>'全部状态']+$states,$filters['status']) ?></select>
        <select class="form-control" aria-label="分组" name="group"><?= ckOptions([''=>'全部分组']+$groupNames,$filters['group']) ?></select>
        <select class="form-control" aria-label="来源" name="source"><?= ckOptions([''=>'全部来源']+$sources,$filters['source']) ?></select>
        <input type="search" aria-label="搜索卡密" class="form-control" name="keyword" placeholder="卡密、UDID、完整邮箱或备注" value="<?= ckEsc($filters['keyword']) ?>" maxlength="255">
        <input type="hidden" name="limit" value="<?= $filters['limit'] ?>">
        <button class="btn btn-primary" type="submit">搜索</button>
        <a class="ck-link" href="card_keys.php">重置</a>
    </form>
    <div class="ck-tools">
        <label><input type="checkbox" id="ck-all" <?= !$list['rows']?'disabled':'' ?>> 全选本页</label>
        <span id="ck-count" aria-live="polite">共 <?= $list['total'] ?> 张</span>
        <div class="ck-actions">
            <button data-act="edit" class="btn btn-sm btn-secondary" disabled>批量修改</button>
            <button data-act="disable" class="btn btn-sm btn-secondary" disabled>批量禁用</button>
            <button data-act="enable" class="btn btn-sm btn-secondary" hidden>批量恢复</button>
            <button data-act="delete" class="btn btn-sm ck-danger" disabled>批量删除</button>
        </div>
        <select class="form-control" aria-label="每页条数" id="ck-limit"><?= ckOptions(array_combine($limits,array_map(fn($i)=>"每页 $i 张",$limits)),$filters['limit']) ?></select>
    </div>
    <div class="ck-table">
        <table id="ck-list">
        <thead><tr><th aria-label="选择"></th><th>卡密 / 分组</th><th>类型 / 有效期</th><th>状态 / 来源</th><th>设备 UDID / 邮箱</th><th>创建时间 / 激活时间</th><th>备注</th><th>操作</th></tr></thead>
        <tbody>
        <?php foreach ($list['rows'] as $r):
            $id=(int)$r['id'];
            $state=$r['state'];
            $enabled=$state!=='disabled';
            $canEnable=!$enabled && $r['disabled_from']!==null;
            $grant=$r['source']==='grant';
            $plan=$grant?(string)($r['grant_name']??''):'';
            $detail=$r['received']?'领取：'.$r['received']:'';
            if ($r['activated']) $detail='到期：'.($r['expires']?:'暂无记录');
            if ($grant) $detail=trim('手动发卡 · '.$plan.' · '.$r['grant_time']."\n".$detail); ?>
            <tr data-id="<?= $id ?>" data-state="<?= $state ?>" data-unused="<?= (int)$r['unused'] ?>" data-enable="<?= (int)$canEnable ?>"
                data-group="<?= (int)$r['group_id'] ?>" data-note="<?= ckEsc($r['edit_note']) ?>" data-type="<?= (int)$r['card_type'] ?>" data-days="<?= (int)$r['expire_days'] ?>"
                data-info="<?= ckEsc($detail) ?>" data-source="<?= $r['source'] ?>" data-device="<?= (int)$r['has_device'] ?>"
                data-can-mail="<?= (int)xgpCardEmailEditable($r) ?>" data-email="<?= ckEsc($r['email']) ?>"
                data-issued="<?= (int)$r['claimed'] ?>" data-activated="<?= (int)$r['activated'] ?>">
                <td><input type="checkbox" aria-label="选择第 <?= $id ?> 号卡密" class="ck-pick" value="<?= ckEsc($r['version']) ?>"></td>
                <td class="ck-key"><code><?= ckEsc($r['card_key']) ?></code><small><?= ckEsc($r['group_name']??'未分组') ?></small></td>
                <td data-label="类型"><?= ckEsc($plan!==''?$plan:CardKey::getTypeName($r['card_type'])) ?><small><?php
                    if ($plan!=='' && in_array((int)$r['card_type'],[CardKey::TYPE_DAY,CardKey::TYPE_WEEK],true)) {
                        echo ckEsc(CardKey::getTypeName($r['card_type'])).' · ';
                    }
                ?><?= (int)$r['card_type']===4?'永久有效':(int)$r['expire_days'].' 天' ?></small></td>
                <td data-label="状态"><span class="ck-badge ck-<?= $state ?>"><?= $states[$state] ?></span><small><?= $sources[$r['source']] ?></small></td>
                <td data-label="绑定信息" class="ck-binding"><code><?= ckEsc($r['udid']?:'—') ?></code><small><?= ckEsc($r['email']?:'—') ?></small></td>
                <td data-label="创建 / 激活" class="ck-times"><?= ckEsc($r['create_time']?:'—') ?><small><?= ckEsc($r['use_time']?:($r['activated']?'时间未记录':'未激活')) ?></small></td>
                <td data-label="备注" class="ck-note"><?= ckEsc($r['edit_note']!==''?$r['edit_note']:($r['sold']?'':'—')) ?><?php if ($r['sold']): ?><small><?= ckEsc($r['remark']) ?></small><?php endif; ?></td>
                <td><div class="ck-actions">
                    <button class="ck-link" data-act="edit">编辑</button>
                    <?php if ($grant && in_array($state,['pending','active'],true) && $r['email']!==''): ?>
                    <button data-act="resend" data-plan="<?= ckEsc($plan) ?>" <?= $manualReady?'':'disabled title="请先启用发件服务"' ?>>补发</button>
                    <?php endif; ?>
                    <?php if ($enabled && $state!=='reserved'): ?><button data-act="disable">禁用</button>
                    <?php elseif ($canEnable): ?><button data-act="enable">恢复</button><?php endif; ?>
                    <button data-act="delete">删除</button>
                </div></td>
            </tr>
        <?php endforeach; ?>
        </tbody></table>
        <?php if (!$list['rows']): ?><p class="ck-empty">暂无符合条件的卡密</p><?php endif; ?>
    </div>
    <?= pagination($list['page'],$list['pages'],$base) ?>
</section>

<dialog class="ck-modal" id="ck-manual" aria-label="手动发卡">
<?php if ($manualUnavailable || !$manualReady || !$manualPlans): ?>
    <?php ckHead('手动发卡'); ?>
    <div class="ck-body">
        <?php if ($manualUnavailable): ?>
            <p>暂时无法读取发卡设置，请稍后刷新重试。其他卡密管理功能仍可使用。</p>
        <?php else: ?>
            <?php if (!$manualReady): ?><p>请先到 <a class="ck-link" href="mail.php">邮件中心</a> 配置并启用发件服务。</p><?php endif; ?>
            <?php if (!$manualPlans): ?><p>暂无可用套餐，请先到 <a class="ck-link" href="payments.php?tab=products">套餐管理</a> 添加套餐。</p><?php endif; ?>
        <?php endif; ?>
    </div>
    <footer><button type="button" class="btn btn-secondary" data-ck-close>关闭</button></footer>
<?php else: ?>
<form method="post">
    <?php ckDispatchFields('manual_issue',$requestId); ckHead('手动发卡'); ?>
    <input type="hidden" name="revision">
    <div class="ck-body" id="ck-manual-fields">
        <p class="ck-hint">每次发放 1 张新卡，不计入营收。首次激活时绑定设备并开始计算有效期。<a class="ck-link" href="mail.php?tab=template&amp;type=grant" target="_blank" rel="noopener">预览邮件模板 ↗</a></p>
        <label>收件邮箱<input type="email" name="email" class="form-control" placeholder="填写用户的邮箱" required maxlength="254" autocomplete="off" autocapitalize="none" spellcheck="false" autofocus></label>
        <label>授权套餐<select class="form-control" name="plan_id" required>
            <option value="">请选择套餐</option>
            <?php foreach ($manualPlans as $plan):
                $term=(int)$plan['days']===0?'永久有效':(int)$plan['days'].' 天';
                $label=$plan['name'].' · '.$term.($plan['enabled']?'':'（已下架）'); ?>
                <option value="<?= (int)$plan['id'] ?>" data-revision="<?= ckEsc($plan['revision']) ?>"><?= ckEsc($label) ?></option>
            <?php endforeach; ?>
        </select></label>
        <label>卡密分组<select class="form-control" name="group_id"><?= ckOptions($groupNames,(int)$filters['group']) ?></select></label>
        <label>后台备注<input class="form-control" name="note" maxlength="255" placeholder="选填，仅后台可见"></label>
    </div>
    <div class="ck-body" id="ck-manual-review" hidden>
        <dl class="ck-summary">
            <dt>收件邮箱</dt><dd id="ck-review-email"></dd>
            <dt>授权套餐</dt><dd id="ck-review-plan"></dd>
            <dt>卡密分组</dt><dd id="ck-review-group"></dd>
            <dt>后台备注</dt><dd id="ck-review-note"></dd>
        </dl>
        <p>此邮箱将收到卡密，验证邮箱后可在「我的订单」中找回和补发。若发信失败，请在列表补发原卡。</p>
        <label><input type="checkbox" name="confirmed" value="yes" required disabled> 已核对邮箱和套餐，确认发放 1 张新卡</label>
    </div>
    <footer>
        <button type="button" class="btn btn-secondary" data-ck-close>取消</button>
        <button type="button" class="btn btn-secondary" id="ck-manual-back" hidden>返回修改</button>
        <button type="submit" class="btn btn-primary">下一步：核对信息</button>
    </footer>
</form>
<?php endif; ?>
</dialog>
<dialog class="ck-modal" id="ck-resend" aria-label="补发原卡">
<form method="post">
    <?php ckDispatchFields('manual_resend',$requestId); ckHead('补发原卡'); ?>
    <input type="hidden" name="card_id"><input type="hidden" name="version">
    <input type="hidden" name="confirmed" value="yes">
    <div class="ck-body">
        <dl class="ck-summary">
            <dt>收件邮箱</dt><dd id="ck-resend-email"></dd>
            <dt>授权套餐</dt><dd id="ck-resend-plan"></dd>
            <dt>卡密尾号</dt><dd id="ck-resend-tail"></dd>
        </dl>
        <p>仅向当前绑定邮箱重新发送原卡密，不生成新卡，不改变设备授权或有效期。</p>
    </div>
    <?php ckFoot('确认补发'); ?>
</form>
</dialog>
<dialog class="ck-modal" id="ck-edit" aria-label="编辑卡密">
<form method="post">
    <?= csrfField() ?><input type="hidden" name="action" value="edit">
    <?php ckHead('编辑卡密'); ?>
    <div class="ck-body">
        <p class="ck-hint" id="ck-target"></p>
        <label><input type="checkbox" name="set_group"> 修改分组</label>
        <select name="group_id" aria-label="目标分组" class="form-control"><?= ckOptions($groupNames,0) ?></select>
        <label><input type="checkbox" name="set_note"> 修改备注</label>
        <input type="text" name="note" class="form-control" aria-label="备注" placeholder="留空将清除备注" maxlength="255">
        <div id="ck-email-box" hidden>
            <label><input type="checkbox" name="set_email"> 修改绑定邮箱</label>
            <input class="form-control" name="card_email" type="email" aria-label="绑定邮箱" placeholder="填写接收这张卡的邮箱" maxlength="254" autocomplete="off" required disabled>
            <div id="ck-email-impact" hidden>
                <p id="ck-email-summary"></p>
                <label><input type="checkbox" name="ack_email" value="yes" required disabled> 已核对新邮箱，确认转移这张卡的记录</label>
            </div>
        </div>
        <label><input type="checkbox" name="set_term"> 修改类型和有效期</label>
        <fieldset><?php ckTermFields(); ?></fieldset>
        <small id="ck-edit-note"></small>
    </div>
    <?php ckFoot('保存修改'); ?>
</form>
</dialog>
<dialog class="ck-modal" id="ck-confirm" aria-label="确认操作">
<form method="post">
    <?= csrfField() ?><input type="hidden" name="action"><input type="hidden" name="confirm" value="yes">
    <?php ckHead('确认操作'); ?>
    <div class="ck-body">
        <p class="ck-hint"></p><p id="ck-description"></p>
        <ul id="ck-effects" hidden></ul>
        <label id="ck-ack" hidden><input type="checkbox" name="ack_related" value="yes"> 我已核对关联影响，确认永久删除所选卡密</label>
    </div>
    <?php ckFoot('确认'); ?>
</form>
</dialog>
<dialog class="ck-modal" id="ck-groups" aria-label="分组管理">
    <?php ckHead('分组管理'); ?>
    <div class="ck-body">
        <form method="post" class="ck-group">
            <?= csrfField() ?><input type="hidden" name="action" value="group_add">
            <input type="text" class="form-control" aria-label="新分组名称" name="name" required maxlength="40" placeholder="新分组名称">
            <button class="btn btn-primary" type="submit">添加分组</button>
        </form>
        <small>分组只用于整理卡密，不改变领取活动或授权。移除分组后，卡密回到未分组。</small>
        <?php foreach ($groups as $g): ?>
        <form method="post" class="ck-group">
            <?= csrfField() ?><input type="hidden" name="group_id" value="<?= (int)$g['id'] ?>">
            <input type="hidden" name="original" value="<?= ckEsc($g['name']) ?>">
            <input type="text" aria-label="分组名称" name="name" maxlength="40" class="form-control" required value="<?= ckEsc($g['name']) ?>">
            <small><?= (int)$g['total'] ?> 张</small>
            <button type="submit" name="action" value="group_rename" class="ck-link">重命名</button>
            <button type="button" class="ck-link ck-red" data-remove-group>移除</button>
        </form>
        <?php endforeach; ?>
    </div>
</dialog>
<dialog class="ck-modal" id="ck-generate" aria-label="批量生成">
<form method="post">
    <?= csrfField() ?><input type="hidden" name="action" value="generate">
    <?php ckHead('批量生成卡密'); ?>
    <div class="ck-body">
        <div class="ck-pair">
            <label>生成数量<input class="form-control" type="number" name="count" min="1" max="1000" value="10" required></label>
            <label>分组<select class="form-control" name="group_id"><?= ckOptions($groupNames,(int)$filters['group']) ?></select></label>
        </div>
        <?php ckTermFields(); ?>
        <label>卡密前缀<input class="form-control" name="prefix" placeholder="可选，例如 VIP-" maxlength="32"></label>
        <label>备注<input class="form-control" name="remark" maxlength="255" placeholder="可选"></label>
    </div>
    <?php ckFoot('生成卡密'); ?>
</form>
</dialog>
<dialog class="ck-modal" id="ck-export" aria-label="导出卡密">
<form method="post">
    <?= csrfField() ?><input type="hidden" name="action" value="export">
    <?php ckHead('导出卡密'); ?>
    <div class="ck-body">
        <label>导出范围<select class="form-control" name="scope">
            <?= ckOptions(['selected'=>'本页选中','filtered'=>'当前筛选结果','stock'=>'全部未发放库存','active'=>'全部已激活卡密','all'=>'全部卡密'],'filtered') ?>
        </select></label>
        <label>文件格式<select class="form-control" name="format">
            <option value="csv">CSV · 含状态及分组，不含邮箱</option>
            <option value="txt">TXT · 仅卡密，每行一张</option>
        </select></label>
        <small>用于发放时请选择未发放库存，避免重复发放已领、已售或已手动发放的卡密。</small>
    </div>
    <?php ckFoot('确认导出'); ?>
</form>
</dialog>
<?php if ($keys): ?>
<dialog class="ck-modal" id="ck-generated" aria-label="生成结果">
    <?php ckHead('已生成 '.count($keys).' 张卡密'); ?>
    <div class="ck-body"><textarea readonly class="form-control" rows="10" aria-label="生成的卡密"><?= ckEsc(implode("\n",$keys)) ?></textarea></div>
    <footer><button class="btn btn-secondary" data-ck-close>关闭</button><button class="btn btn-primary" id="ck-copy">复制全部卡密</button></footer>
</dialog>
<?php endif; ?>
<?php renderFooter(); ?>
