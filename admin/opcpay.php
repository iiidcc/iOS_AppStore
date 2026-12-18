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
require_once __DIR__ . '/../includes/xgp-opcpay.php';

$db = Database::getInstance();
$h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$input = static fn(string $key): string => is_string($_POST[$key] ?? null) ? trim($_POST[$key]) : '';
$label = static function (array $offer): string {
    $period = xgpOpcDuration($offer)['label'] ?? '时长包';
    $name = trim((string)$offer['name']);
    return $period . ($name !== '' && $name !== $period ? ' · '.$name : '');
};
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
$action = $input('action');
$warning = '';
$connecting = false;
try {
    if ($isPost && !validateCsrfToken($input('csrf_token'))) {
        throw new InvalidArgumentException('表单已失效，请刷新页面后重试。');
    }
    xgpPayEnsure($db);
    xgpOpcEnsure($db);
    $cfg = xgpOpcConfig($db);
    $hasKey = !empty($cfg['has_key']);
    $enabled = !empty($cfg['enabled']);
    if ($isPost && $action === 'disable') {
        xgpOpcDisable($db);
        logOperation('一人付','停用一人付');
        redirectAfterPost('opcpay.php', '已停用一人付，未切换其他支付渠道。');
    }
    if ($isPost && $action === 'connect') {
        if (!is_string($_POST['api_key'] ?? '') || (!$hasKey && $input('api_key') === '')) {
            throw new InvalidArgumentException('请填写一人付项目 API Key。');
        }
        // No credential, fragment or remote error body enters HTML, sessions or operation logs.
        $connecting = true;
        try {
            xgpOpcConnect($db, $input('api_key'));
        } finally {
            unset($_POST['api_key']);
        }
        $connecting = false;
        logOperation('一人付', '读取平台时长包，渠道开关未变');
        redirectAfterPost('opcpay.php', '套餐读取成功，开关未变。请核对自动匹配的项目，保存后新关联才生效。');
    }
    $private = xgpPayPrivate($db);
    $onsite = !$private && (bool)xgpPayAvailable($db, false);
    $mail = xgpMailEnabled($db) && xgpMailReady($db);
    $plans = xgpPayPlans($db, false);
    $offers = [];
    foreach ($cfg['offers'] as $offer) {
        if (xgpOpcDuration($offer) && (string)$offer['sku'] !== '') $offers[$offer['sku']] = $offer;
    }
    ['choices'=>$choices,'suggestions'=>$suggestions,'hints'=>$hints] = xgpOpcCandidates($plans,$cfg);
    $stamp = hash('sha256', serialize([$private, $onsite, $mail, $plans, $cfg]));
    if ($isPost) {
        if ($action !== 'save' || !$hasKey) throw new InvalidArgumentException('请先读取一人付套餐。');
        if (!hash_equals($stamp, $input('catalog'))) throw new InvalidArgumentException('配置或套餐已有变化，请刷新并重新核对。');
        if (!in_array($input('enabled'), ['0','1'], true)) throw new InvalidArgumentException('请选择保存或启用。');
        $enable = $input('enabled') === '1';
        if ($enabled && !$enable) throw new InvalidArgumentException('请通过「停用一人付」按钮关闭渠道。');
        if ($enable && (!$mail || !$onsite)) throw new InvalidArgumentException('请先开启邮件中心并开放站内正式购买入口。');
        $mapping = [];
        $submitted = $_POST['mapping'] ?? [];
        if (!is_array($submitted)) throw new InvalidArgumentException('请选择有效的套餐关联。');
        foreach ($submitted as $id=>$sku) {
            if ($sku === '') continue;
            if (!is_int($id) || !is_string($sku) || !isset($choices[$id][$sku])) {
                throw new InvalidArgumentException('只能关联同价的时长套餐，永久卡不能使用一人付。');
            }
            if (in_array($sku, $mapping, true)) {
                throw new InvalidArgumentException('同一个一人付套餐只能关联一个本站套餐，请调整后保存。');
            }
            $mapping[$id] = $sku;
        }
        if ($enable && !$mapping) throw new InvalidArgumentException('请至少关联一个同价的时长套餐。');
        xgpOpcSave($db, $enable, $mapping, $input('name'), $input('description'), $cfg);
        logOperation('一人付', ($enable ? '启用' : '停用状态保存').'，关联 '.count($mapping).' 个套餐');
        $message = !$enable ? '关联设置已保存，一人付仍为停用。' : '一人付已启用，符合条件的套餐可使用该渠道。';
        redirectAfterPost('opcpay.php', $message);
    }
} catch (Throwable $e) {
    if ($isPost) {
        $message = $e instanceof InvalidArgumentException ? $e->getMessage()
            : ($connecting ? '未能读取套餐。原设置已保留，请核对项目配置及网络。' : '操作未完成，请刷新后核对一人付设置。');
        redirectAfterPost('opcpay.php', $message, 'danger');
    }
    $warning = '暂时无法读取一人付设置，请检查本地支付配置及数据库权限。';
}
renderHeader('支付管理', 'payments', 'opcpay');
?>
<div class="xopc">
<?= getPrgMessage() ?>
<?php if ($warning): ?>
    <?= showMessage($warning,'danger') ?>
<?php else: ?>
    <section class="oc-card">
        <div class="oc-block oc-between">
            <div>
                <div class="oc-row"><h3>一人付 · OPCPay</h3><span class="oc-tag <?= $enabled && $mail && $onsite ? 'oc-green' : '' ?>"><?= !$enabled ? '已停用' : ($mail && $onsite ? '已启用' : '已启用 · 暂不可购买') ?></span></div>
                <p>还没开通？前往 <a href="https://ai6666.com/opcpay/" target="_blank" rel="noopener noreferrer">一人付官网申请 ↗</a>，配置时长包后，使用项目的 API Key 连接本站。<a href="https://ai6666.com/opcpay/docs/" target="_blank" rel="noopener noreferrer">查看接入文档 ↗</a></p>
                <p>读取套餐后，无需开放购买即可按平台原价核验付款和权益，不发本站卡密。<a href="../buy.php?live_test=1&amp;channel=opcpay" target="_blank" rel="noopener noreferrer">管理员实付测试 →</a></p>
            </div>
            <?php if ($enabled): ?>
                <form method="post"><?= csrfField() ?><input type="hidden" name="action" value="disable">
                    <button class="btn btn-secondary">停用一人付</button>
                </form>
            <?php endif; ?>
        </div>
        <div class="oc-block">
            <div class="oc-conditions">
                <a href="mail.php"><span>邮件中心</span><b class="<?= $mail ? 'oc-ok' : 'oc-check' ?>"><?= $mail ? '已开启' : '待配置' ?></b></a>
                <a href="payments.php?tab=settings"><span>站内正式购买入口</span><b class="<?= $onsite ? 'oc-ok' : 'oc-check' ?>"><?= $onsite ? '已开放' : '未开放' ?></b></a>
                <a href="payments.php?tab=settings"><span>全局购买状态</span><b><?= $private ? '仅管理员实测' : '公开购买' ?></b></a>
            </div>
            <p>请先开启邮件中心，并在「支付宝」页开放站内正式购买入口。一人付仅用于正式购买，启停此渠道不会更改支付宝配置或全局购买开关。</p>
        </div>
    </section>

    <section class="oc-card">
        <div class="oc-block">
            <div class="oc-row"><h3>连接项目</h3><span class="oc-tag"><?= $hasKey ? '已保存密钥' : '尚未连接' ?></span></div>
            <?php if ($enabled): ?>
                <p>刷新只读取当前项目的套餐，保留已有有效关联和收款开关，不会创建订单。更换项目需先停用一人付。</p>
                <form method="post" class="oc-entry">
                    <?= csrfField() ?><input type="hidden" name="action" value="connect">
                    <button type="submit" class="btn btn-secondary">刷新套餐</button>
                </form>
            <?php else: ?>
                <p>点击「读取套餐」只查询平台信息，不创建付款订单。成功后在本站保存连接信息，不会自动开启收款。</p>
                <form method="post" autocomplete="off" class="oc-entry">
                    <?= csrfField() ?><input type="hidden" name="action" value="connect">
                    <label for="oc-key">项目 API Key</label>
                    <div class="oc-row">
                        <input class="form-control" type="password" id="oc-key" name="api_key" autocomplete="new-password"
                            spellcheck="false" autocapitalize="none" data-1p-ignore data-lpignore="true"
                            placeholder="<?= $hasKey ? '留空使用已保存的密钥，填写新密钥可切换项目' : '粘贴一人付项目 API Key' ?>"<?= $hasKey ? '' : ' required' ?>>
                        <button type="submit" class="btn btn-primary">读取套餐</button>
                    </div>
                </form>
            <?php endif; ?>
            <?php if ($offers): ?>
                <div class="oc-offers">
                    <?php foreach ($offers as $offer): ?>
                        <div><span><?= $h($label($offer)) ?></span><strong>¥<?= $h(xgpPayMoney((int)$offer['cents'])) ?></strong></div>
                    <?php endforeach; ?>
                </div>
            <?php elseif ($hasKey): ?>
                <p class="oc-note">当前没有可识别的人民币固定时长包，请重新读取套餐。</p>
            <?php endif; ?>
        </div>
    </section>
    <?php if ($hasKey): ?>
    <form method="post" class="oc-card">
        <?= csrfField() ?><input type="hidden" name="action" value="save">
        <input type="hidden" name="catalog" value="<?= $h($stamp) ?>">
        <div class="oc-block">
            <div class="oc-between"><h3>套餐关联</h3><a href="payments.php?tab=products">管理本站套餐 →</a></div>
            <p>按平台返回的价格和时长一对一匹配，不依赖套餐名称。仅唯一匹配的在售套餐会自动选中；有多个匹配项时请手动选择。保存后生效。</p>
            <?php if (!$plans): ?>
                <p class="oc-note">暂无本站套餐，请先前往套餐管理添加。</p>
            <?php else: ?>
                <div class="oc-line oc-caption"><b>本站套餐</b><b>本站售价</b><b>一人付套餐</b></div>
                <?php foreach ($plans as $plan):
                    $id = $plan['id'];
                    $available = $choices[$id] ?? [];
                    $selected = (string)($cfg['mapping'][$id] ?? $suggestions[$id] ?? '');
                    $invalid = isset($cfg['mapping'][$id]) && (!isset($available[$selected]) ||
                        ($cfg['bindings'][$id] ?? '') !== xgpPayPlanQuote($plan));
                ?>
                    <div class="oc-line">
                        <div><strong><?= $h($plan['name']) ?></strong>
                            <small><?= $plan['days'] ? $plan['days'].' 天' : '永久有效' ?><?= $plan['enabled'] ? '' : ' · 已下架' ?></small>
                        </div>
                        <b>¥<?= $h(xgpPayMoney($plan['cents'])) ?></b>
                        <div>
                            <?php if ($available): ?>
                                <select name="mapping[<?= $id ?>]" class="form-control" aria-label="<?= $h($plan['name']) ?> 关联的一人付套餐">
                                    <option value="">不关联</option>
                                    <?php foreach ($available as $sku=>$offer): ?>
                                        <option value="<?= $h($sku) ?>"<?= (string)$sku===$selected ? ' selected' : '' ?>><?= $h($label($offer)) ?> · ¥<?= $h(xgpPayMoney((int)$offer['cents'])) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            <?php endif; ?>
                            <?php if (isset($suggestions[$id])): ?>
                                <small class="oc-ok">已自动匹配 · 保存后生效</small>
                            <?php elseif (isset($hints[$id])): ?>
                                <small><?= $h($hints[$id]) ?></small>
                            <?php endif; ?>
                            <?php if ($invalid): ?><small class="oc-check">原关联已失效，请重新核对后保存。</small><?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
        <div class="oc-block">
            <h3>付款页展示</h3>
            <p>留空使用默认名称和说明。</p>
            <div class="oc-fields">
                <label>显示名称<input class="form-control" name="name" maxlength="24" value="<?= $h($cfg['name']) ?>" placeholder="一人付"></label>
                <label>支付说明<input class="form-control" name="description" maxlength="80" value="<?= $h($cfg['description']) ?>" placeholder="使用支付宝购买时长包"></label>
            </div>
        </div>
        <div class="oc-block">
            <div class="oc-row">
                <?php if (!$enabled): ?>
                    <button class="btn btn-secondary" name="enabled" value="0">保存但不启用</button>
                <?php endif; ?>
                <button class="btn btn-primary" name="enabled" value="1"<?= !$mail || !$onsite || !$choices ? ' disabled' : '' ?>><?= $enabled ? '保存修改' : '保存并启用' ?></button>
            </div>
            <?php if (!$mail || !$onsite || !$choices): ?>
                <p class="oc-check">启用还需：<?= $h(implode('、',array_filter([!$mail?'开启邮件中心':'',!$onsite?'开放站内正式购买入口':'',!$choices?'添加同价的时长套餐':'']))) ?>。</p>
            <?php elseif (!$enabled): ?>
                <p>当前全局状态为公开购买，启用后符合条件的套餐将对买家开放。</p>
            <?php endif; ?>
        </div>
    </form>
    <?php endif; ?>
<?php endif; ?>
</div>
<?php renderFooter(); ?>
