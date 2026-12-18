<?php
// Included by the authenticated site settings page, never an independent route.
if (!isset($noticeTab, $noticeMode, $noticeErrors, $visual) || !$noticeTab) {
    http_response_code(404);
    exit;
}
$esc = static fn($s) => htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$contactFields = [
    'wx'      => ['客服微信', 'fa-brands fa-weixin', '填写微信号', 64],
    'qq'      => ['客服 QQ', 'fa-brands fa-qq', '填写 QQ 号', 12],
    'dm'      => ['TG 私信', 'fa-brands fa-telegram', '@用户名 或 https://t.me/…', 1024],
    'group'   => ['QQ 交流群', 'fa-solid fa-user-group', '群号，或填写下方邀请链接', 12],
    'chat'    => ['TG 交流群', 'fa-solid fa-comments', '@群名 或 https://t.me/…', 1024],
    'channel' => ['TG 订阅频道', 'fa-solid fa-bullhorn', '@频道名 或 https://t.me/…', 1024],
];
$textFields = [
    'greeting' => ['欢迎语', '例：欢迎使用', 1],
    'title' => ['公告标题', '跟随前台标题：' . $noticeSite, 1],
    'activationTitle' => ['第一段标题', '例：首次激活', 1],
    'activationText' => ['第一段正文', '输入激活说明，支持换行', 3],
    'orderTitle' => ['第二段标题', '例：付款后找不到卡密？', 1],
    'orderText' => ['第二段正文', '输入查单说明，支持换行', 3],
    'extraTitle' => ['第三段标题', '例：下载与更新', 1],
    'extraText' => ['第三段正文', '输入补充说明，支持换行', 3],
    'footer' => ['底部提示', '选填，例如工作时间或联系说明', 2],
];
$sections = [
    'activation' => ['第一段', 'activationTitle', 'activationText'],
    'order' => ['第二段', 'orderTitle', 'orderText'],
    'extra' => ['第三段', 'extraTitle', 'extraText'],
    'footer' => ['底部提示', 'footer', null],
];
$limits = xgpNoticeLimits();
$openText = (bool)array_intersect_key($noticeErrors, $textFields);
$showIssue = static function ($path) use ($noticeErrors, $esc) {
    if (isset($noticeErrors[$path])) {
        echo '<small class="xn-error" role="alert">' . $esc($noticeErrors[$path]) . '</small>';
    }
};
$renderTools = static function ($key) use ($textFields) { ?>
    <span class="xn-tools" role="group" aria-label="<?= $textFields[$key][0] ?>格式" data-for="xn-<?= $key ?>">
        <button type="button" data-tag="bold">加粗</button>
        <button type="button" data-tag="color" aria-expanded="false" aria-controls="xn-palette-<?= $key ?>">颜色</button>
        <button type="button" data-tag="link">链接</button>
    </span>
<?php };
$renderField = static function ($key) use ($textFields, $limits, $visual, $esc, $showIssue) {
    [, $placeholder, $rows] = $textFields[$key];
    ?>
    <?php if ($rows === 1): ?>
    <input id="xn-<?= $key ?>" data-xn-key="<?= $key ?>" class="xn-field" type="text" name="visual[<?= $key ?>]"
           value="<?= $esc($visual[$key]) ?>" placeholder="<?= $esc($placeholder) ?>" maxlength="<?= $limits[$key] ?>">
    <?php else: ?>
    <div class="xn-palette" id="xn-palette-<?= $key ?>" role="group" aria-label="<?= $textFields[$key][0] ?>颜色" hidden>
        <div class="xn-swatches" aria-label="常用颜色">
            <?php foreach (['深灰'=>'#243647', '红色'=>'#d14343', '橙色'=>'#c4600e', '绿色'=>'#198754',
                           '青色'=>'#087773', '蓝色'=>'#2365cf', '紫色'=>'#8048c5', '玫红'=>'#c13578'] as $label=>$hex): ?>
            <button type="button" data-swatch="<?= $hex ?>" style="--xn-swatch:<?= $hex ?>"
                    aria-label="<?= $label ?>" title="<?= $label ?> <?= $hex ?>"></button>
            <?php endforeach; ?>
        </div>
        <div class="xn-custom">
            <label class="xn-picker">自定义<input type="color" value="#d14343" aria-label="自定义颜色"></label>
            <input class="xn-hex" type="text" aria-label="十六进制色值" maxlength="7" autocomplete="off" spellcheck="false" placeholder="#D14343">
            <button type="button" class="xn-cancel">取消</button>
            <button type="button" class="xn-apply">应用</button>
        </div>
        <small class="xn-color-note" role="status"></small>
    </div>
    <textarea id="xn-<?= $key ?>" data-xn-key="<?= $key ?>" class="xn-field" name="visual[<?= $key ?>]" maxlength="<?= $limits[$key] ?>"
              data-formatted="<?= in_array($key, $visual['formatted'] ?? [], true) ? '1' : '0' ?>" spellcheck="false" autocapitalize="none"
              rows="<?= $rows ?>" placeholder="<?= $esc($placeholder) ?>"><?= $esc($visual[$key]) ?></textarea>
    <small class="xn-tool-error" role="status" hidden></small>
    <?php endif; ?>
    <?php $showIssue($key);
};
?>
<link rel="stylesheet" href="../assets/css/font-awesome.min.css">
<link rel="stylesheet" href="../assets/css/announcement.css?v=3">
<form id="xn-editor" class="xn" method="post" action="site_settings.php?tab=announcement"
      data-title="<?= $esc($noticeSite) ?>" autocomplete="off">
    <?= csrfField() ?>
    <input type="hidden" name="action" value="save_announcement">
    <input type="hidden" name="notice_revision" value="<?= $esc($noticeRevision) ?>">
    <div class="xn-main">
        <div class="xn-bar">
            <div class="xn-flex">
                <label for="xn-enabled" class="xn-heading">首页弹窗</label>
                <input type="hidden" name="announcement_enabled" value="0">
                <input class="xn-switch" type="checkbox" role="switch" id="xn-enabled" name="announcement_enabled" value="1" <?= $noticeOn ? 'checked' : '' ?>>
            </div>
            <div class="xn-modes" role="group" aria-label="公告模式">
                <?php foreach (['visual' => ['fa-solid fa-layer-group', '可视化'], 'html' => ['fa-solid fa-code', '手写 HTML']] as $key => [$icon, $name]): ?>
                <label>
                    <input type="radio" name="announcement_mode" value="<?= $key ?>" <?= $noticeMode === $key ? 'checked' : '' ?>>
                    <span><i class="<?= $icon ?>" aria-hidden="true"></i><?= $name ?></span>
                </label>
                <?php endforeach; ?>
            </div>
        </div>
        <?php $showIssue('form'); ?>
        <section class="xn-card" id="xn-visual" aria-label="可视化编辑">
            <div class="xn-tabs" role="group" aria-label="编辑内容">
                <button type="button" aria-controls="xn-contacts" aria-pressed="<?= $openText ? 'false' : 'true' ?>">联系方式</button>
                <button type="button" aria-controls="xn-text" aria-pressed="<?= $openText ? 'true' : 'false' ?>">公告文案</button>
                <span id="xn-count"></span>
            </div>
            <div id="xn-contacts">
                <?php foreach ($contactFields as $key => [$label, $icon, $placeholder, $max]):
                    $row = $visual['contacts'][$key];
                    $prefix = 'visual[contacts][' . $key . ']';
                    $numeric = in_array($key, ['qq', 'group'], true);
                ?>
                <div class="xn-row" data-contact="<?= $key ?>">
                    <div class="xn-identity">
                        <span class="xn-mark"><i class="<?= $icon ?>" aria-hidden="true"></i></span>
                        <label for="xn-<?= $key ?>-on"><?= $label ?></label>
                    </div>
                    <div class="xn-inputs">
                        <input class="xn-field" name="<?= $prefix ?>[value]" type="text" aria-label="<?= $label ?><?= $numeric ? '号码' : ($key === 'wx' ? '号' : '地址') ?>"
                               maxlength="<?= $max ?>" placeholder="<?= $placeholder ?>" value="<?= $esc($row['value']) ?>"
                               <?= $numeric ? 'inputmode="numeric"' : 'autocapitalize="none" spellcheck="false"' ?>>
                        <?php $showIssue('contacts.'.$key.'.value'); ?>
                        <?php if ($key === 'qq'): ?>
                        <label class="xn-check">
                            <input type="hidden" name="<?= $prefix ?>[chat]" value="0">
                            <input type="checkbox" name="<?= $prefix ?>[chat]" value="1" <?= $row['chat'] ? 'checked' : '' ?>>
                            复制号码后尝试打开 QQ 私聊
                        </label>
                        <?php elseif ($key === 'group'): ?>
                        <input class="xn-field" type="text" name="<?= $prefix ?>[link]" aria-label="QQ 群邀请链接" maxlength="1024"
                               value="<?= $esc($row['link']) ?>" placeholder="https://qm.qq.com/…（选填）" autocapitalize="none" spellcheck="false">
                        <?php $showIssue('contacts.group.link'); ?>
                        <?php endif; ?>
                    </div>
                    <span class="xn-off" hidden><?= $row['value'] !== '' || !empty($row['link']) ? '已关闭，保留原内容' : '未开启' ?></span>
                    <input type="hidden" name="<?= $prefix ?>[enabled]" value="0">
                    <input type="checkbox" role="switch" class="xn-switch" id="xn-<?= $key ?>-on"
                           name="<?= $prefix ?>[enabled]" value="1" <?= $row['enabled'] ? 'checked' : '' ?>>
                </div>
                <?php endforeach; ?>
                <p class="xn-note">微信点击复制；QQ 群可填群号、官方邀请链接，或两者都填。TG 支持 @用户名 或 t.me 链接。</p>
            </div>
            <div id="xn-text" class="xn-pad">
                <p class="xn-hint">公告标题留空时使用前台名称。关闭某段后仍保留原文。</p>
                <details class="xn-guide">
                    <summary>正文和底部提示支持基础 HTML · 查看示例</summary>
                    <p>可直接粘贴代码，或选中文字后插入格式。点「颜色」选常用色，或自定义取色后点「应用」。普通文字按回车换行，标题和欢迎语只显示纯文字。</p>
                    <code>&lt;strong&gt;首次激活&lt;/strong&gt;</code>
                    <code>&lt;span style="color:#d14343"&gt;重要提醒&lt;/span&gt;</code>
                    <code>&lt;a href="/"&gt;访问首页&lt;/a&gt;</code>
                    <p>链接可用 HTTPS 地址或以 / 开头的站内路径。也支持段落、列表、斜体、下划线、背景色和换行。预览不跳转，不加载图片或执行脚本。</p>
                </details>
                <div class="xn-fields">
                    <?php foreach (['greeting', 'title'] as $key): ?>
                    <label class="xn-<?= $key ?>"><?= $textFields[$key][0] ?>
                        <?php $renderField($key); ?>
                    </label>
                    <?php endforeach; ?>
                </div>
                <?php foreach ($sections as $part => [$name, $first, $body]): ?>
                <section class="xn-part" data-part="<?= $part ?>">
                    <div class="xn-part-head">
                        <label for="xn-<?= $first ?>"><?= $textFields[$first][0] ?></label>
                        <input type="hidden" name="visual[<?= $part ?>Enabled]" value="0">
                        <input type="checkbox" class="xn-switch" role="switch" id="xn-<?= $part ?>-on"
                               aria-label="显示<?= $name ?>" aria-controls="xn-<?= $part ?>-fields"
                               name="visual[<?= $part ?>Enabled]" value="1" <?= $visual[$part.'Enabled'] ? 'checked' : '' ?>>
                        <span class="xn-off" hidden></span>
                        <?php if ($body === null) $renderTools($first); ?>
                    </div>
                    <div id="xn-<?= $part ?>-fields" class="xn-part-fields">
                        <?php $renderField($first); ?>
                        <?php if ($body !== null): ?>
                        <div class="xn-body-head">
                            <label for="xn-<?= $body ?>"><?= $textFields[$body][0] ?></label>
                            <?php $renderTools($body); ?>
                        </div>
                        <?php $renderField($body); ?>
                        <?php endif; ?>
                    </div>
                </section>
                <?php endforeach; ?>
            </div>
        </section>
        <section class="xn-card xn-pad" id="xn-html">
            <label class="xn-heading" for="xn-code">公告 HTML 源码</label>
            <p class="xn-hint">开启首页弹窗后，只显示这份 HTML，不叠加可视化模板和联系方式。两份内容分别保留。</p>
            <textarea id="xn-code" class="xn-field" rows="19" name="announcement" spellcheck="false" autocapitalize="none"
                      placeholder="&lt;h3&gt;欢迎使用&lt;/h3&gt;&#10;&lt;p&gt;在这里填写公告内容…&lt;/p&gt;">
<?= $esc($noticeHtml) ?></textarea>
            <?php $showIssue('announcement'); ?>
            <p class="xn-caption">预览仅展示静态排版，不执行脚本或加载外部资源。</p>
        </section>
    </div>
    <aside class="xn-preview xn-card" id="xn-preview" aria-label="实时预览">
        <div class="xn-bar">
            <h3 class="xn-heading"><span class="xn-dot"></span>实时预览</h3>
            <div class="xn-devices" role="group" aria-label="预览宽度">
                <button type="button" data-size="phone" aria-pressed="true"><i class="fa-solid fa-mobile-screen-button" aria-hidden="true"></i>手机</button>
                <button type="button" data-size="wide" aria-pressed="false"><i class="fa-solid fa-display" aria-hidden="true"></i>桌面</button>
            </div>
        </div>
        <div class="xn-stage" data-size="phone">
            <div class="xn-popup">
                <div class="xn-popup-title"><i class="fa-solid fa-bullhorn" aria-hidden="true"></i>公告<span aria-hidden="true">×</span></div>
                <div class="xn-content">
                    <div id="src-news"></div>
                    <iframe sandbox="" referrerpolicy="no-referrer" title="HTML 静态预览" id="xn-frame" hidden></iframe>
                    <div id="xn-empty" hidden>填写 HTML 后在此预览。</div>
                </div>
            </div>
        </div>
        <p class="xn-preview-note" id="xn-state"></p>
    </aside>
    <div class="xn-actions">
        <span id="xn-change" role="status">保存后首页生效</span>
        <button type="button" id="xn-mobile" aria-controls="xn-preview" aria-expanded="false">查看预览</button>
        <input type="hidden" name="notice_complete" value="1">
        <button type="submit" class="xn-save">保存公告</button>
    </div>
</form>
<script src="../assets/js/announcement.js?v=3"></script>
<script src="assets/js/notice-editor.js?v=4"></script>
