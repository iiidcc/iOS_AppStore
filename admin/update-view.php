<?php
// Rendered only from the signed-in update controller.
if (empty($_SESSION['admin_logged_in']) || !isset($state, $csrf) || !is_array($state)) {
    http_response_code(404);
    exit;
}
?>
<link rel="stylesheet" href="assets/css/updates.css?v=1">
<div class="xu" id="xu" data-token="<?= htmlspecialchars($csrf, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
    <script type="application/json" id="xu-state"><?= json_encode($state, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) ?></script>
    <noscript>当前版本 <?= htmlspecialchars((string)($state['current'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>。请启用 JavaScript 后使用系统更新。</noscript>
    <div id="xu-start" hidden>系统更新暂时不可用，请刷新页面重试。</div>
    <div id="xu-main" hidden>
        <section class="xu-card xu-head" aria-labelledby="xu-title">
            <div class="xu-row">
                <div class="xu-brand">
                    <span class="xu-icon" aria-hidden="true">
                        <svg viewBox="0 0 24 24" width="30" height="30" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 16V3m-5 5 5-5 5 5M4 13v5a3 3 0 0 0 3 3h10a3 3 0 0 0 3-3v-5"/></svg>
                    </span>
                    <div>
                        <h3 id="xu-title"></h3>
                        <p class="xu-meta"><span id="xu-current"></span><span id="xu-checked"></span></p>
                    </div>
                </div>
                <div class="xu-buttons">
                    <button type="button" class="xu-btn" id="xu-check">
                        <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 4v6h-6M3 20v-6h6M21 10a9.2 9.2 0 0 0-16.7-3M3 14a9.2 9.2 0 0 0 16.7 3"/></svg>检查更新
                    </button>
                    <button type="button" class="xu-btn xu-primary" id="xu-next" hidden></button>
                </div>
            </div>
            <p id="xu-warning" class="xu-note" hidden></p>
            <div role="status" aria-live="polite" aria-atomic="true">
                <div id="xu-progress" hidden><progress aria-label="正在处理"></progress><span></span></div>
                <p id="xu-status" class="xu-note" hidden></p>
            </div>
        </section>
        <div class="xu-grid">
            <div class="xu-column">
                <section class="xu-card" id="xu-release" aria-labelledby="xu-release-title" hidden>
                    <div class="xu-row">
                        <h3 id="xu-release-title">版本说明</h3>
                        <span class="xu-tag xu-ok">
                            <svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m12 2 8 3v6c0 5-4 9-8 11-4-2-8-6-8-11V5zM8 11l3 3 5-5"/></svg>清单签名已验证
                        </span>
                    </div>
                    <p id="xu-release-meta" class="xu-meta"></p>
                    <div id="xu-notes" tabindex="0" role="region" aria-label="版本说明全文"></div>
                    <div class="xu-row xu-foot">
                        <a id="xu-link" target="_blank" rel="noopener noreferrer" hidden>在 GitHub 查看发布 ↗</a>
                        <button type="button" class="xu-text" id="xu-ignore"></button>
                    </div>
                </section>
                <section class="xu-card" id="xu-plan" aria-labelledby="xu-plan-title" hidden>
                    <div class="xu-row"><h3 id="xu-plan-title">文件变更预览</h3><span class="xu-tag xu-ok">更新包已校验</span></div>
                    <p id="xu-plan-tip"></p>
                    <div id="xu-files"></div>
                </section>
                <section class="xu-card" aria-labelledby="xu-check-title">
                    <div class="xu-row"><h3 id="xu-check-title">运行环境</h3><span class="xu-tag" id="xu-score"></span></div>
                    <ul class="xu-list" id="xu-checks"></ul>
                </section>
                <section class="xu-card" aria-labelledby="xu-history-title">
                    <h3 id="xu-history-title">更新记录</h3>
                    <ul class="xu-list" id="xu-history"></ul>
                </section>
            </div>
            <div class="xu-column">
                <section id="xu-backup" class="xu-card" aria-labelledby="xu-backup-title" hidden>
                    <div class="xu-row"><h3 id="xu-backup-title">回退备份</h3><button type="button" class="xu-text" id="xu-rollback">回退版本</button></div>
                    <p id="xu-backup-info"></p>
                </section>
                <form id="xu-settings" class="xu-card" method="post" action="updates.php" aria-labelledby="xu-settings-title">
                    <h3 id="xu-settings-title">更新设置</h3>
                    <label class="xu-toggle"><span>自动检查更新<small>访问后台时检查，每 24 小时最多一次。不会自动安装。</small></span>
                        <input type="checkbox" role="switch" name="auto">
                    </label>
                    <label class="xu-toggle"><span>新版本邮件提醒<small>发送邮件前请在邮件中心启用 SMTP。</small></span>
                        <input type="checkbox" role="switch" name="notify">
                    </label>
                    <div class="xu-field" id="xu-mail">
                        <label for="xu-inbox">管理员收件方式</label>
                        <select id="xu-inbox" name="mail_mode">
                            <option value="default">全站默认邮箱</option>
                            <option value="custom">专用邮箱</option>
                        </select>
                        <div class="xu-field" id="xu-dedicated">
                            <label for="xu-email">专用邮箱</label>
                            <input id="xu-email" name="email" type="email" maxlength="254" autocomplete="off" spellcheck="false" placeholder="仅用于新版本提醒">
                        </div>
                        <small id="xu-inbox-missing">默认邮箱未设置，暂不发送提醒。</small>
                        <a href="mail.php?tab=settings#admin-inbox">全站默认邮箱 →</a> 
                        <a href="mail.php?tab=update">设置提醒模板 →</a>
                    </div>
                    <div class="xu-field">
                        <label for="xu-route">更新包下载方式</label>
                        <select id="xu-route" name="route">
                            <option value="auto">自动选择</option>
                            <option value="direct">GitHub 直连</option>
                            <option value="proxy">内置加速</option>
                            <option value="custom">自定义加速域名</option>
                        </select>
                        <small id="xu-route-help"></small>
                    </div>
                    <div class="xu-field" id="xu-custom">
                        <label for="xu-proxy">加速域名</label>
                        <input id="xu-proxy" name="proxy" type="text" maxlength="253" autocomplete="off" spellcheck="false" autocapitalize="off" placeholder="proxy.example.com">
                        <small>只填写可信域名，不带协议或路径。</small>
                    </div>
                    <div class="xu-row xu-foot">
                        <button type="submit" id="xu-save" class="xu-btn">保存设置</button>
                        <span id="xu-dirty" role="status"></span>
                    </div>
                    <p id="xu-settings-status" class="xu-note" role="status" hidden></p>
                </form>
            </div>
        </div>
    </div>
    <dialog id="xu-confirm" aria-labelledby="xu-question" aria-describedby="xu-impact">
        <h3 id="xu-question"></h3>
        <p id="xu-impact"></p>
        <label class="xu-ack"><input type="checkbox" id="xu-accept"><span id="xu-understand"></span></label>
        <div class="xu-buttons">
            <button type="button" class="xu-btn" id="xu-cancel" autofocus>取消</button>
            <button type="button" class="xu-btn xu-primary" id="xu-confirm-action" disabled></button>
        </div>
    </dialog>
</div>
<script src="assets/js/updates.js?v=2" defer></script>
