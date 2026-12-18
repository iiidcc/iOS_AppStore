<?php
declare(strict_types=1);
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/class.database.php';
require_once __DIR__ . '/common.php';
checkAdminLogin();
header('Cache-Control: private, no-store, max-age=0');
header('Referrer-Policy: same-origin');
header('X-Frame-Options: DENY');
require_once __DIR__ . '/../includes/xgp-payment.php';
require_once __DIR__ . '/../includes/xgp-mail.php';
require_once __DIR__ . '/../includes/xgp-mail-layout.php';
require_once __DIR__ . '/../includes/xgp-mail-editor.php';
require_once __DIR__ . '/../includes/xgp-mail-otp.php';

$db = Database::getInstance();
$tabs = ['settings'=>'发件设置','template'=>'卡密模板','broadcast'=>'群发通知','queue'=>'发信队列','update'=>'更新通知'];
$states = ['queued'=>'待投递','sending'=>'投递中','sent'=>'已提交','failed'=>'失败','uncertain'=>'结果待核实','skipped'=>'已跳过'];
$h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$read = static fn(array $src, string $key): string => is_string($src[$key] ?? null) ? $src[$key] : '';
$tab = $read($_GET, 'tab');
if (!isset($tabs[$tab])) $tab = 'settings';
$action = $read($_POST,'action');
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
$update = $tab === 'update';
if ($update) require_once __DIR__.'/../includes/xgp-update-mail.php';
$editor = in_array($tab,['template','broadcast','update'],true);
$notice = $tab==='broadcast';
$scope = $tab==='template' ? $read($_GET,'type') : '';
if (!in_array($scope,['claim','grant'],true)) $scope='';
if ($update) $scope='update';
$claim = $scope==='claim';
$grant = $scope==='grant';
$templateName = match ($scope) {'update'=>'更新通知','grant'=>'手动发卡', 'claim'=>'领取卡密', default=>'购买卡密'};
$restoreSlot='xgp_mail_restore_'.($scope?:$tab);
$previewCopy=static function(string $subject,string $body,string $format) use ($notice,$scope,$db): array {
    return match ($scope) {
        'update'=>xgpUpdateMailPreview($db,$subject,$body,$format),
        'grant'=>xgpGrantTemplatePreview($db,$subject,$body,$format),
        'claim'=>xgpClaimTemplatePreview($db,$subject,$body,$format),
        default=>xgpMailPreview($subject,$body,$notice,$format,$db),
    };
};
$json = $isPost && ($action==='render' || ($action === 'drain' && ($_SERVER['HTTP_ACCEPT'] ?? '') === 'application/json'));
$reply = static function (array $data, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};
$target = 'mail.php?tab='.$tab.($tab==='template' && $scope!==''?'&type='.$scope:'');
$warning = '';
$editing = false;
$alternate = '';
$format = 'text';
$draft = $_SESSION['xgp_mail_notice'] ?? null;
if (!is_array($draft) || ($draft['until'] ?? 0) <= time()) {
    unset($_SESSION['xgp_mail_notice']);
    $draft = null;
}
try {
    if ($isPost && !validateCsrfToken($read($_POST, 'csrf_token'))) {
        throw new InvalidArgumentException('表单已失效，请刷新页面后重试。');
    }
    if ($isPost && ($tab==='template' || $update) && $scope!==$read($_POST,'template_scope')) {
        throw new InvalidArgumentException('模板类型已变化，请刷新后重试。');
    }
    if ($isPost && $action==='render' && $editor) {
        $sample=$previewCopy($read($_POST,'subject'),$read($_POST,'body'),$read($_POST,'format'));
        if (!empty($sample['html'])) $sample['html']=xgpMailPreviewDocument($sample['html']);
        $reply(['ok'=>true]+$sample);
    }
    if (!$update) {
        xgpPayEnsure($db);
        xgpMailEnsure($db);
        xgpMailMaintenance($db);
    }
    $cfg = xgpMailConfig($db);
    if ($editor) {
        if ($scope==='') xgpMailEditorEnsure($db);
        $presets=$update ? ['site'=>xgpUpdateMailPreset()] : xgpMailPresets($notice,$claim,$grant);
        if ($update) {
            $activeId='site';
        } elseif ($grant) {
            $activeId=xgpGrantTemplateCurrent($db);
        } elseif ($claim) {
            $claimEnabled=xgpClaimTemplateEnabled($db);
            $activeId=xgpClaimTemplateCurrent($db);
        } else {
            $activeId=$notice?(xgpMailEditorRead($db,'notice-current')['id']??'news'):$cfg['template_id'];
        }
        $preset=$read($isPost ? $_POST : $_GET,'preset');
        if ($preset==='') $preset=$activeId;
        if (!isset($presets[$preset])) {
            if ($isPost) throw new InvalidArgumentException('模板无效，请刷新后重试。');
            $preset=array_key_first($presets);
        }
        $target.='&preset='.rawurlencode($preset);
    }
    if ($isPost) {
        $message = '';
        if ($editor && (in_array($action,['save-template','preview'],true)||($notice&&$action==='review'))) {
            $format = $_POST['format'] ?? 'text';
            if (!in_array($format, ['text','html'], true)) throw new InvalidArgumentException('请选择纯文本或 HTML 源码。');
            $subject = trim($read($_POST, 'subject'));
            $body = $read($_POST, 'body');
            $alternate = $read($_POST, 'alternate');
            if (strlen($subject) + strlen($body) + strlen($alternate) > 200000) {
                throw new InvalidArgumentException('邮件草稿过长，请精简后重试。');
            }
            $editing = true;
            if ($tab === 'broadcast') unset($_SESSION['xgp_mail_notice']);
            $previewCopy($subject,$body,$format);
        }
        if ($tab === 'settings' && $action === 'save') {
            $in = ['enabled'=>$read($_POST, 'enabled') === '1'];
            foreach (['host','mode','username','sender','sender_name'] as $key) $in[$key] = trim($read($_POST,$key));
            $in['port'] = (int)filter_var($read($_POST, 'port'), FILTER_VALIDATE_INT);
            $in['password'] = $read($_POST, 'password');
            xgpMailSave($db, $in);
            unset($in);
            $message = $read($_POST,'enabled') === '1' ? '发件设置已保存，已开启邮箱验证与购买发卡邮件。领取通知沿用独立开关设置。' : '发件设置已保存。邮箱验证未开启，站内正式下单、活动领卡和手动发卡已暂停。';
        } elseif ($tab === 'settings' && $action === 'test') {
            xgpMailTest($db, trim($read($_POST,'recipient')));
            $message = '测试邮件已提交给发件服务器，请检查收件箱。';
        } elseif ($claim && $action==='save-claim-setting') {
            $auto=$read($_POST,'enabled')==='1';
            xgpClaimTemplateWrite($db,['auto'=>['enabled'=>$auto]]);
            $message='领取后自动通知已'.($auto?'开启':'关闭').'。购买发卡和主动补发不受影响。';
        } elseif ($editor && in_array($action,['save-template','reset-template'],true)) {
            $reset=$action==='reset-template';
            if ($reset && $read($_POST,'reset_confirm')!=='1') throw new InvalidArgumentException('请先确认恢复默认模板。');
            $copy=$reset?xgpMailEditorDefaults($presets[$preset]):compact('subject','body','format');
            if ($update) xgpUpdateMailSave($db,$copy);
            elseif ($grant) xgpGrantTemplateSave($db,$preset,$copy);
            elseif ($claim) xgpClaimTemplateSave($db,$preset,$copy);
            else xgpMailEditorSave($db,$notice,$preset,$copy);
            if ($notice) unset($_SESSION['xgp_mail_notice']);
            $message='「'.$presets[$preset]['label'].'」'.($reset?'已恢复默认':'已保存').
                ($notice?'，未发送通知。':'，已用于'.$templateName.'邮件。');
        } elseif ($editor && $action==='preview') {
            $_SESSION[$restoreSlot]=[$subject,$body,$format,$alternate,$preset,true];
            redirectAfterPost($target);
        } elseif ($tab === 'broadcast' && $action === 'review') {
            $_SESSION['xgp_mail_notice'] = xgpMailAudienceSnapshot($db) + [
                'id'=>bin2hex(random_bytes(16)), 'until'=>time()+600,
                'subject'=>$subject, 'body'=>$body, 'format'=>$format, 'alternate'=>$alternate, 'preset'=>$preset,
            ];
            redirectAfterPost($target.'&confirm=1');
        } elseif ($tab === 'broadcast' && $action === 'enqueue') {
            if (!isset($draft['fingerprint']) || !hash_equals($draft['id'],$read($_POST,'id')) || $read($_POST,'agree') !== '1') {
                throw new InvalidArgumentException('请重新预览并核对本次通知。');
            }
            if (!$cfg['enabled'] || !$cfg['has_password']) throw new InvalidArgumentException('请先开启并完成发件设置。');
            if ($draft['count'] < 1) {
                throw new InvalidArgumentException('暂无符合条件的购买、活动领取或手动发卡邮箱。');
            }
            $n = xgpMailCampaign($db, $draft['subject'], $draft['body'], $draft['id'], $draft['count'], $draft['format'] ?? 'text', $draft['fingerprint']);
            unset($_SESSION['xgp_mail_notice']);
            $message = '已将 '.$n.' 封通知加入发信队列。批次 '.substr($draft['id'],0,8).'。';
            $target = 'mail.php?tab=queue';
        } elseif ($tab === 'queue' && $action === 'drain') {
            $n = xgpMailDrain($db, 2);
            $message = '已处理 '.$n.' 封邮件，请查看投递记录。';
            if ($json) {
                $numbers = array_intersect_key(xgpMailStats($db,false), $states);
                logOperation('邮件中心', $message);
                $reply(['ok'=>true,'processed'=>$n,'stats'=>array_map('intval',$numbers)]);
            }
        } elseif ($tab === 'queue' && $action === 'retry') {
            $n = xgpMailRetry($db);
            $message = '已将 '.$n.' 封明确失败的邮件重新加入队列，未重新生成卡密。';
        } else {
            throw new InvalidArgumentException('请在相应页面执行操作。');
        }
        logOperation('邮件中心', $message);
        redirectAfterPost($target, $message);
    }
    $ready = !empty($cfg['has_password']);
    $enabled = !empty($cfg['enabled']);
    $restore = $_SESSION[$restoreSlot] ?? null;
    unset($_SESSION[$restoreSlot]);
    if ($editor) {
        $confirm=$notice && $read($_GET,'confirm')==='1';
        if ($confirm && $draft) {
            $current=xgpMailAudienceSnapshot($db);
            $changed=$draft['count']!==$current['count'] || !hash_equals($current['fingerprint'],$draft['fingerprint']??'');
        }
        $resume=$notice && $draft && ($confirm || $read($_GET,'resume')==='1');
        if ($resume && isset($presets[$draft['preset']??''])) $preset=$draft['preset'];
        $source=$presets[$preset];
        if (($restore[4]??null)!==$preset || $resume) $restore=null;
        $unsaved=$restore!==null || $resume;
        if ($restore) {
            [$subject,$body,$format,$alternate]=$restore;
        } else {
            $copy=match ($scope) {
                'update'=>xgpUpdateMailLoad($db),
                'grant'=>xgpGrantTemplateLoad($db,$preset,$source),
                'claim'=>xgpClaimTemplateLoad($db,$preset,$source),
                default=>$resume?$draft:xgpMailEditorLoad($db,$notice,$preset,$cfg,$source),
            };
            ['subject'=>$subject,'body'=>$body,'format'=>$format]=$copy;
            $alternate=$copy['alternate']??($format==='html'?$source['text']:$source['body']);
        }
        $invalid=$restore && empty($restore[5]);
        if (!$invalid) $preview=$previewCopy($subject,$body,$format);
    }
    if ($tab === 'queue') {
            $stats = xgpMailStats($db,false);
            $records = xgpMailLog($db);
            $total = array_sum(array_intersect_key($stats,$states));
            $done = $total - $stats['queued'] - $stats['sending'];
    }
} catch (Throwable $e) {
    if ($isPost) {
        if ($editing) $_SESSION[$restoreSlot] = [$subject,$body,$format,$alternate,$preset,false];
        $message = $e instanceof InvalidArgumentException ? $e->getMessage() : '本次操作未能确认完成，请核对设置和投递记录。';
        if ($json) $reply(['ok'=>false, 'message'=>$message], 400);
        redirectAfterPost($target, $message, 'danger');
    }
    $warning = '暂时无法读取邮件信息，请检查站点配置和数据库权限。';
}

renderHeader('邮件中心','mail');
?>
<div class="xmail">
<nav class="xm-tabs" aria-label="邮件中心">
    <?php foreach ($tabs as $key=>$label): ?>
        <a href="mail.php?tab=<?= $h($key) ?>"<?= $key === $tab ? ' aria-current="page"' : '' ?>><?= $h($label) ?></a>
    <?php endforeach; ?>
</nav>
<?= getPrgMessage() ?>
<?php if ($warning): ?>
    <?= showMessage($warning, 'danger') ?>
<?php elseif ($tab === 'settings'): ?>
<section class="xm-card">
    <form method="post" autocomplete="off" id="xm-settings">
        <?= csrfField() ?><input type="hidden" name="action" value="save">
        <div class="xm-block xm-row xm-between">
            <div>
                <h3>邮箱验证与自动发卡</h3>
                <p>站内购买、活动领卡和邮箱查单都需要验证邮箱。付款发卡后自动发送到下单邮箱。<a href="mail.php?tab=template&amp;type=claim">领取后自动通知</a>可单独设置。管理员<a href="mail.php?tab=template&amp;type=grant">手动发卡</a>使用独立模板。</p>
                <p>关闭后暂停站内正式下单、活动领取、手动发卡和发送验证码。已验证的邮箱在有效期内仍可查单。无绑定邮箱的历史订单请在「订单管理」核对。</p>
            </div>
            <label class="switch"><input type="checkbox" name="enabled" aria-label="邮箱验证与自动发卡" value="1"<?= $enabled ? ' checked' : '' ?>><span class="slider"></span></label>
        </div>
        <div class="xm-block">
            <div class="xm-row xm-between"><h3>SMTP 发件服务</h3><span class="xm-pill<?= $ready ? ' xm-good' : '' ?>"><?= $ready ? '已保存授权码' : '尚未配置' ?></span></div>
            <p>建议先关闭上方开关，保存后向自己的邮箱试发。能收到测试邮件后再开启。</p>
            <div class="xm-grid xm-top">
                <label>SMTP 服务器<input class="form-control" name="host" placeholder="如 smtp.qq.com" value="<?= $h($cfg['host']) ?>" required spellcheck="false"></label>
                <div class="xm-pair">
                    <label>加密方式<select name="mode" class="form-control"><option value="ssl">SSL / TLS</option><option value="starttls"<?= $cfg['mode']==='starttls' ? ' selected' : '' ?>>STARTTLS</option></select></label>
                    <label>端口<input class="form-control" name="port" type="number" min="1" max="65535" required value="<?= (int)$cfg['port'] ?>"></label>
                </div>
                <label>登录账号<input class="form-control" name="username" value="<?= $h($cfg['username']) ?>" placeholder="通常是完整邮箱地址" required spellcheck="false"></label>
                <label>SMTP 授权码 / 密码<input class="form-control" type="password" name="password" autocomplete="new-password" placeholder="<?= $ready ? '连接信息不变时留空沿用' : '输入邮箱服务商提供的授权码' ?>"<?= $ready ? '' : ' required' ?>></label>
                <label>发件邮箱<input class="form-control" name="sender" type="email" value="<?= $h($cfg['sender']) ?>" placeholder="发件人邮箱地址" required></label>
                <label>发件人名称<input class="form-control" name="sender_name" placeholder="如 软件源管理" value="<?= $h($cfg['sender_name']) ?>"></label>
            </div>
            <div class="xm-row xm-top"><button class="btn btn-primary">保存发件设置</button><small id="xm-dirty" hidden>有未保存的修改，试发前请先保存。</small></div>
        </div>
    </form>
</section>
<section class="xm-card">
    <div class="xm-block">
        <h3>发送测试邮件</h3>
        <p>使用已保存的发件设置，单独发送一封测试邮件，不创建订单。</p>
        <form method="post" class="xm-row xm-top" id="xm-test" autocomplete="off">
            <?= csrfField() ?><input type="hidden" name="action" value="test">
            <input class="form-control" type="email" name="recipient" aria-label="测试收件邮箱" placeholder="输入测试收件邮箱" required>
            <button type="submit" class="btn btn-secondary"<?= !$ready ? ' disabled' : '' ?>>发送测试邮件</button>
        </form>
    </div>
</section>
<details class="xm-card xm-block xm-otp">
    <summary>查看验证码邮件示例</summary>
    <?php $otp=xgpMailOtp(xgpMailBrand($db),'246810'); ?>
    <div class="xm-preview">
        <strong><?= $h($otp['subject']) ?></strong>
        <iframe title="验证码邮件示例" loading="lazy" sandbox="" referrerpolicy="no-referrer" srcdoc="<?= $h(xgpMailPreviewDocument($otp['html'])) ?>"></iframe>
    </div>
</details>
<?php elseif ($editor): ?>
<?php
    $notice = $tab === 'broadcast';
    $fields = ['site'=>'站点名称','email'=>'收件邮箱','email_name'=>'邮箱前缀','url'=>'站点网址','logo'=>'Logo 地址'];
    if ($grant) $fields += ['plan'=>'套餐名称','term'=>'授权时长','card'=>'卡密','issued_at'=>'发放时间','activate_url'=>'激活地址'];
    elseif ($claim) $fields += ['activity'=>'领取活动','type'=>'卡密类型','term'=>'授权时长','card'=>'卡密','device'=>'领取设备（脱敏）','claimed_at'=>'领取时间','activate_url'=>'激活地址'];
    elseif ($update) $fields = xgpUpdateMailFields();
    elseif (!$notice) $fields += ['plan'=>'套餐名称','order_no'=>'订单号','amount'=>'支付金额','days'=>'授权时长','card'=>'卡密','paid_at'=>'支付时间'];
    if (!$update) $fields+=['apps_url'=>'应用中心','docs_url'=>'帮助文档','claim_url'=>'领取卡密页','buy_url'=>'购买页','date'=>'当前日期','weekday'=>'星期','time'=>'当前时间','year'=>'年份'];
    $review = $notice && $confirm && $draft;
    $displayPreview = static function(array $rendered) use ($h): void { ?>
        <div class="xm-preview">
            <strong><?= $h($rendered['subject']) ?></strong>
            <?php if (!empty($rendered['html'])): ?>
                <iframe title="HTML 邮件预览" sandbox="" referrerpolicy="no-referrer" srcdoc="<?= $h(xgpMailPreviewDocument($rendered['html'])) ?>"></iframe>
            <?php else: ?>
                <div><?= $h($rendered['body']) ?></div>
            <?php endif; ?>
        </div>
    <?php };
?>
<?php if ($notice): ?>
<?php if (!$enabled || !$ready): ?><p class="xm-callout">可编辑、保存和预览模板。群发前请<a href="mail.php">开启发件服务</a>。</p><?php endif; ?>
<?php if ($confirm && !$draft): ?><p class="xm-callout">上一次预览已失效，请重新填写并预览。</p><?php endif; ?>
<?php elseif ($update): ?>
<section class="xm-card xm-block">
    <div class="xm-row xm-between"><h3>站长更新通知</h3><a href="updates.php">设置通知开关和站长邮箱 →</a></div>
    <p>开启通知后，发现通过签名验证的新版本时仅发送给站长，不会群发给用户。保存模板不会开启通知或发送邮件。</p>
    <?php if (!$enabled || !$ready): ?><p>可先编辑和预览模板。发送通知前请<a href="mail.php?tab=settings">配置并开启发件服务</a>。</p><?php endif; ?>
</section>
<?php else: ?>
<nav class="xm-kinds" aria-label="卡密邮件类型">
    <a href="mail.php?tab=template"<?= $scope===''?' aria-current="page"':'' ?>>购买卡密</a>
    <a href="mail.php?tab=template&amp;type=claim"<?= $claim?' aria-current="page"':'' ?>>领取卡密</a>
    <a href="mail.php?tab=template&amp;type=grant"<?= $grant?' aria-current="page"':'' ?>>手动发卡</a>
</nav>
<?php if ($grant): ?>
<section class="xm-card xm-block">
    <h3>手动发卡通知</h3>
    <p>管理员确认发卡后，系统按此模板发送卡密。用户验证收件邮箱后，可在「我的订单 → 领取记录」找回或补发。</p>
    <?php if (!$enabled || !$ready): ?><p>发件服务尚未就绪，<a href="mail.php">完成发件设置</a>后才可发卡。</p><?php endif; ?>
</section>
<?php elseif ($claim): ?>
<form class="xm-card xm-block xm-row xm-between" method="post" action="<?= $h($target) ?>" id="xm-claim-settings">
    <?= csrfField() ?>
    <input type="hidden" name="template_scope" value="claim">
    <input type="hidden" name="preset" value="<?= $h($preset) ?>">
    <input type="hidden" name="action" value="save-claim-setting">
    <div>
        <h3>领取后自动通知</h3>
        <p>领取成功后向已验证的邮箱发送卡密。关闭后仍可在「我的订单 → 领取记录」主动补发，不影响购买发卡。</p>
        <?php if (!$enabled || !$ready): ?><p>发件服务尚未就绪，<a href="mail.php">完成发件设置</a>后才可领取和发信。</p><?php endif; ?>
    </div>
    <div class="xm-row">
        <label class="switch"><input type="checkbox" name="enabled" value="1" aria-label="领取后自动通知"<?= $claimEnabled?' checked':'' ?>><span class="slider"></span></label>
        <button type="submit" class="btn btn-secondary">保存开关</button>
    </div>
</form>
<?php endif; ?>
<?php endif; ?>
<?php if ($review): ?>
<section class="xm-card">
    <div class="xm-block">
        <div class="xm-row xm-between"><h3>确认群发内容</h3><span class="xm-pill">收件邮箱为示例数据</span></div>
        <?php $displayPreview($preview); ?>
    </div>
    <div class="xm-block">
        <h3><?= $changed ? '请重新核对收件范围' : '本次将向 '.(int)$draft['count'].' 个邮箱发送通知' ?></h3>
        <p>收件范围包括正式付款邮箱，以及已验证的活动领卡和手动发卡邮箱。三类记录合并去重，同一邮箱每批只发一封。</p>
        <p>批次 <?= $h(substr($draft['id'],0,8)) ?> · <?= $h(date('H:i:s',$draft['until'])) ?> 前有效。确认后加入队列，不会立即在本页群发。</p>
        <?php if ($changed): ?>
            <p class="xm-callout xm-top">收件范围已变化，请返回编辑并重新预览。</p>
        <?php elseif ($draft['count'] === 0): ?>
            <p class="xm-callout xm-top">暂无符合条件的购买、活动领取或手动发卡邮箱。手动发卡邮箱须先完成验证。仅验证邮箱、沙箱订单和管理员实付测试不计入。</p>
        <?php elseif ($ready && $enabled): ?>
            <form method="post" action="mail.php?tab=broadcast" class="xm-top">
                <?= csrfField() ?><input type="hidden" name="action" value="enqueue"><input type="hidden" name="id" value="<?= $h($draft['id']) ?>">
                <label class="xm-check"><input type="checkbox" name="agree" value="1" required>我已核对通知内容及人数，确认将这批通知加入发信队列。</label>
                <button class="btn btn-primary xm-top">确认加入队列 · <?= (int)$draft['count'] ?> 封</button>
            </form>
        <?php endif; ?>
        <a class="xm-back" href="mail.php?tab=broadcast&amp;resume=1">返回编辑</a>
    </div>
</section>
<?php else: ?>
<div class="xm-grid xm-template">
<section class="xm-card">
    <form method="post" class="xm-block" id="xm-editor" action="<?= $h($target) ?>" data-unsaved="<?= (int)$unsaved ?>">
        <?= csrfField() ?>
        <?php if ($scope!==''): ?><input type="hidden" name="template_scope" value="<?= $h($scope) ?>"><?php endif; ?>
        <div class="xm-row xm-between">
            <h3><?= $notice ? '编写通知' : $templateName.'模板' ?></h3>
            <button class="xm-reset" type="button" id="xm-reset">恢复默认</button>
        </div>
        <input type="hidden" name="reset_confirm" value="">
        <label class="xm-top"<?= $update?' hidden':'' ?>>选择排版
            <select name="preset" id="xm-preset" class="form-control">
                <?php foreach ($presets as $key=>$layout): ?>
                <option value="<?= $h($key) ?>"<?= $key===$preset?' selected':'' ?>><?= $h($layout['label']) ?><?= !$notice && $key===$activeId?' · 使用中':'' ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <?php if ($notice): ?>
            <p>每套排版单独保存，保存不会群发。正式付款邮箱、已验证的活动领卡邮箱和已验证的手动发卡邮箱合并去重，每批每个邮箱只发一封。</p>
        <?php elseif ($update): ?>
            <p>建议保留 {{version}} 和 {{note}}。更新说明仅可用于正文，系统更新链接指向本站后台。</p>
        <?php else: ?>
            <p>仅用于<?= $templateName ?>通知和补发。请在正文中保留 {{card}}，不要放入主题。</p>
        <?php endif; ?>
        <label class="xm-top">邮件主题<input type="text" name="subject" class="form-control" value="<?= $h($subject) ?>" placeholder="输入邮件主题" maxlength="160" required></label>
        <div class="xm-row xm-between xm-top">
            <label for="xm-body">邮件正文</label>
            <div class="xm-formats" role="radiogroup" aria-label="邮件格式">
                <?php foreach (['text'=>'纯文本', 'html'=>'HTML 源码'] as $fmt=>$name): ?>
                    <label><input type="radio" name="format" value="<?= $fmt ?>"<?= $fmt === $format ? ' checked' : '' ?>><span><?= $h($name) ?></span></label>
                <?php endforeach; ?>
            </div>
        </div>
        <div id="xm-tools" class="xm-row" hidden>
            <button id="xm-brand" type="button">载入品牌模板</button>
            <button id="xm-undo" type="button" hidden>撤销载入</button>
            <button id="xm-home" type="button">首页按钮</button>
        </div>
        <textarea class="form-control" name="body" id="xm-body" rows="11" maxlength="30000" spellcheck="false" placeholder="输入邮件正文" required><?= $h($body) ?></textarea>
        <textarea hidden name="alternate" id="xm-alternate"><?= $h($alternate) ?></textarea>
        <textarea hidden disabled id="xm-source"><?= $h($source['body']) ?></textarea>
        <?php if ($notice): ?><textarea hidden disabled id="xm-wrap"><?= $h($preset==='site'?xgpMailSiteNotice(true):xgpMailLayout(true,true)) ?></textarea><?php endif; ?>
        <textarea hidden disabled id="xm-button"><?= $h($update?xgpUpdateMailButton():($scope!==''?str_replace('{{url}}','{{activate_url}}',xgpMailHomeButton()):xgpMailHomeButton($notice))) ?></textarea>
        <p id="xm-mode-hint" role="status">切换格式可保留两份草稿，仅提交当前格式。</p>
        <div class="xm-row xm-between xm-top"><b>插入动态字段</b><small id="xm-focus">插入至正文</small></div>
        <div class="xm-fields">
            <?php foreach ($fields as $token=>$name): ?>
                <button type="button" data-token="{{<?= $h($token) ?>}}" title="{{<?= $h($token) ?>}}"><?= $h($name) ?></button>
            <?php endforeach; ?>
        </div>
        <div class="xm-row xm-top">
            <button class="btn <?= $notice?'btn-secondary':'btn-primary' ?>" name="action" value="save-template"><?= $notice?'保存模板':'保存并使用' ?></button>
            <button hidden id="xm-reset-submit" type="submit" name="action" value="reset-template" formnovalidate>确认恢复</button>
            <?php if ($notice): ?>
                <button class="btn btn-primary" name="action" value="review">预览并核对人数</button>
            <?php else: ?>
                <button class="btn btn-secondary" name="action" value="preview">预览邮件</button>
            <?php endif; ?>
        </div>
    </form>
</section>
<section class="xm-card xm-preview-card">
    <div class="xm-block">
        <div class="xm-row xm-between"><h3>邮件预览</h3><span class="xm-pill" id="xm-preview-label" role="status"><?= $unsaved ? '未保存' : '示例数据' ?></span></div>
        <p>按当前内容自动预览，不发送邮件。</p>
        <p class="xm-callout xm-top" id="xm-preview-error" role="alert"<?= !$invalid?' hidden':'' ?>><?= $invalid?'已保留编辑内容，修正后请重新预览。':'' ?></p>
        <div class="xm-preview" id="xm-live"<?= $invalid?' hidden':'' ?>>
            <strong id="xm-title"><?= $h($preview['subject']??'') ?></strong>
            <iframe title="HTML 邮件预览" id="xm-html" sandbox="" referrerpolicy="no-referrer"<?= empty($preview['html'])?' hidden':' srcdoc="'.$h(xgpMailPreviewDocument($preview['html'])).'"' ?>></iframe>
            <div id="xm-plain"<?= !empty($preview['html'])?' hidden':'' ?>><?= $h($preview['body']??'') ?></div>
        </div>
    </div>
</section>
</div>
<?php endif; ?>
<?php elseif ($tab === 'queue'): ?>
<section class="xm-card" id="xm-queue">
    <div class="xm-block">
        <div class="xm-row xm-between"><h3>队列进度</h3><a href="mail.php?tab=queue">刷新记录</a></div>
        <div class="xm-counts">
            <?php foreach ($states as $key=>$label): ?>
                <div><span><?= $h($label) ?></span><strong data-count="<?= $h($key) ?>"><?= (int)$stats[$key] ?></strong></div>
            <?php endforeach; ?>
        </div>
        <progress value="<?= (int)$done ?>" max="<?= max(1,(int)$total) ?>" aria-label="已处理进度"></progress>
        <p id="xm-progress">已处理 <?= (int)$done ?> / <?= (int)$total ?> 封，含失败、待核实和跳过的邮件。</p>
    </div>
    <div class="xm-block">
        <div class="xm-row">
            <form method="post" id="xm-drain">
                <?= csrfField() ?><input type="hidden" name="action" value="drain">
                <div class="xm-row">
                    <button class="btn btn-primary"<?= !$stats['queued'] ? ' disabled' : '' ?>>投递下一批 · 最多 2 封</button>
                    <button class="btn btn-secondary" type="button" id="xm-run" hidden<?= !$stats['queued'] ? ' disabled' : '' ?>>连续投递 · 最多 20 封</button>
                    <button class="btn btn-secondary" type="button" id="xm-stop" hidden>本批后暂停</button>
                </div>
            </form>
            <form method="post" id="xm-retry">
                <?= csrfField() ?><input type="hidden" name="action" value="retry">
                <button class="btn btn-secondary"<?= !$stats['failed'] ? ' disabled' : '' ?>>失败重试 · 加入队列</button>
            </form>
        </div>
        <p class="xm-top" id="xm-run-status" role="status">重试仅处理明确失败的邮件。结果待核实的邮件不会自动重发，以免重复送达。</p>
    </div>
</section>
<section class="xm-card">
    <div class="xm-block">
        <h3>最近 30 条投递记录</h3>
        <p>已提交指发件服务器已接受，并不代表邮件一定进入收件箱。</p>
        <p>已提交、已跳过保留 7 天；失败、结果待核实保留 30 天。待投递和投递中的邮件不会清除。</p>
    </div>
    <?php if (!$records): ?>
        <div class="xm-block xm-empty">暂无投递记录</div>
    <?php else: ?>
        <div class="table-container">
            <table class="table">
                <thead><tr><th>创建时间</th><th>邮件类型</th><th>收件邮箱</th><th>状态</th><th>说明</th></tr></thead>
                <tbody>
                <?php foreach ($records as $row): ?>
                    <tr>
                        <td data-label="创建时间"><?= $h($row['created']) ?></td>
                        <td data-label="邮件类型"><?= match($row['kind']){'notice'=>'群发通知','claim'=>'领取卡密','grant'=>'手动发卡','card'=>'购买卡密',default=>'其他邮件'} ?></td>
                        <td data-label="收件邮箱"><?= $h($row['recipient']) ?></td>
                        <td data-label="状态"><span class="xm-pill <?= $row['status']==='sent' ? 'xm-good' : (in_array($row['status'],['failed','uncertain'],true) ? 'xm-warn' : '') ?>"><?= $h($states[$row['status']] ?? '未知') ?></span></td>
                        <td data-label="说明"><?= $h($row['error'] ?: '—') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
<?php endif; ?>
</div>
<script src="assets/js/mail.js?v=7"></script>
<?php renderFooter(); ?>
