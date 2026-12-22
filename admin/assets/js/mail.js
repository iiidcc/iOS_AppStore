'use strict';
(() => {
    const $ = id => document.getElementById('xm-' + id);
    const settings = $('settings'), editor = $('editor'), queue = $('queue');
    if (settings) {
        const fields = settings.elements;
        const test = $('test').querySelector('button');
        const configured = !test.disabled;
        const first = Object.fromEntries(new FormData(settings));
        function changed() {
            const now = Object.fromEntries(new FormData(settings));
            const dirty = JSON.stringify(first) !== JSON.stringify(now);
            $('dirty').hidden = !dirty;
            test.disabled = !configured || dirty;
            const needsPassword = !configured || ['host','port','mode','username','sender'].some(k => first[k] !== now[k]);
            fields.password.required = needsPassword;
            fields.password.placeholder = needsPassword ? '请填写 SMTP 授权码' : '连接信息不变时留空沿用';
        }
        fields.mode.addEventListener('change', () => {
            fields.port.value = fields.mode.value === 'ssl' ? '465' : '587';
            changed();
        });
        fields.username.addEventListener('blur', () => {
            if (!fields.sender.value && fields.username.value.includes('@')) {
                fields.sender.value = fields.username.value.trim();
                changed();
            }
        });
        settings.addEventListener('input',changed);
        window.addEventListener('pagehide', () => { fields.password.value = ''; });
        window.addEventListener('pageshow', changed);
    }
    if (editor) {
        const body = editor.elements.body, subject = editor.elements.subject;
        const tokenButtons = [...editor.querySelectorAll('[data-token]')];
        const format = editor.elements.format, alternative = $('alternate');
        let target = body, current = format.value, beforeLoad = null;
        const preset = $('preset'), initial = preset.value;
        const editorUrl = new URL(editor.getAttribute('action'),document.baseURI);
        let dirty = editor.dataset.unsaved === '1', timer, active, seq = 0;
        const autoForm = $('claim-settings'), auto = autoForm?.elements.enabled;
        const scope = editor.elements.template_scope?.value;
        const partner = scope?.startsWith('aff_');
        const setupLabel = {aff_new:'设置登录密码',aff_reset:'重新设置密码',aff_invite:'注册推广账号'}[scope];
        const center = setupLabel || (scope?.startsWith('aff_adm_') ? '推广管理' : '推广员中心');
        const grant = scope === 'grant', update = scope === 'update', digest = scope === 'digest';
        const home = $('home');
        const activation = grant || !!autoForm;
        const switchDirty = () => auto && auto.checked !== auto.defaultChecked;
        const discard = () => window.confirm('还有未保存的修改，确定放弃并继续？');
        for (const link of document.querySelectorAll('.xmail a[href]')) {
            link.addEventListener('click', e => {
                if ((dirty || switchDirty()) && !discard()) e.preventDefault();
            });
        }
        autoForm?.addEventListener('submit', e => {
            if (dirty && !window.confirm('只保存自动通知开关，未保存的模板修改会丢失。确定继续？')) e.preventDefault();
        });
        preset.addEventListener('change', () => {
            if ((dirty || switchDirty()) && !discard()) {
                preset.value = initial;
                return;
            }
            const dest = new URL(editorUrl.href);
            dest.searchParams.set('preset',preset.value);
            preset.value = initial;
            location.assign(dest.href);
        });
        $('reset').onclick = () => {
            const item = preset.selectedOptions[0].textContent.split(' · 使用中')[0];
            const note = $('wrap') ? '不会群发通知。' : '恢复后会立即用于' + editor.dataset.templateName + '邮件。';
            if (!window.confirm('恢复「' + item + '」的默认主题和正文？这会覆盖这套排版的修改。' + note)) return;
            editor.elements.reset_confirm.value = '1';
            editor.requestSubmit($('reset-submit'));
        };
        function schedulePreview() {
            const request = ++seq;
            dirty = true;
            clearTimeout(timer);
            if (active) active.abort();
            $('preview-label').textContent = '更新中…';
            timer = setTimeout(async () => {
                const data = new FormData(editor);
                data.set('action','render');
                data.delete('alternate');
                active = new AbortController();
                try {
                    const res = await fetch(editorUrl, {method:'POST', body:data, signal:active.signal,
                        credentials:'same-origin', headers:{Accept:'application/json'}});
                    const result = await res.json();
                    if (seq !== request) return;
                    if (!res.ok || !result.ok) throw new Error(result.message || '预览失败');
                    $('title').textContent = result.subject;
                    $('plain').textContent = result.body;
                    $('html').srcdoc = result.html || '';
                    $('html').hidden = !result.html;
                    $('plain').hidden = !!result.html;
                    $('preview-label').textContent = '未保存';
                    $('preview-error').hidden = true;
                    $('live').hidden = false;
                } catch (error) {
                    if (seq !== request || error.name === 'AbortError') return;
                    $('preview-label').textContent = '预览暂停';
                    $('live').hidden = true;
                    $('preview-error').textContent = error instanceof SyntaxError || error instanceof TypeError ?
                        '未获取到预览，请检查登录状态和网络。' : error.message;
                    $('preview-error').hidden = false;
                }
            },550);
        }
        editor.addEventListener('submit', e => {
            if (switchDirty() && !window.confirm('自动通知开关尚未保存，本次只提交模板。确定继续？')) {
                editor.elements.reset_confirm.value = '';
                e.preventDefault();
                return;
            }
            clearTimeout(timer);
            if (active) active.abort();
        });
        $('tools').hidden = false;
        function refreshFormat() {
            const html = current === 'html';
            body.classList.toggle('xm-source', html);
            body.placeholder = html ? '输入 HTML 源码，或载入品牌模板后编辑' : '输入纯文本内容';
            $('mode-hint').textContent = html ?
                '编辑 HTML 源码。缺少站点入口时，系统会在末尾补上首页按钮。' :
                '纯文本用链接访问首页。两种格式分别保留草稿，只使用当前版本。';
            if (!home) {
                $('mode-hint').textContent = '验证码仅供收件人验证邮箱，有效期 5 分钟。纯文本和 HTML 可分别编辑，保存时只使用当前格式。';
            } else if (activation) {
                $('mode-hint').textContent = html ? '编辑 HTML 源码。缺少站点入口时会自动补上激活按钮。' :
                    '纯文本用链接前往激活。两种格式分别保留草稿，只使用当前版本。';
                home.textContent = html ? '插入激活按钮' : '插入激活链接';
            } else if (update) {
                $('mode-hint').textContent = '如未插入系统更新入口，邮件末尾会自动补上本站后台的更新链接。';
                home.textContent = html ? '插入更新按钮' : '插入更新链接';
            } else if (partner) {
                $('mode-hint').textContent = setupLabel ? '使用 {{url}} 插入'+setupLabel+'入口。仅正式投递时生成一次性链接。' : '使用 {{url}} 插入' + center + '入口。预览使用模拟账号和变动说明。';
                home.textContent = '插入' + center + (html ? '按钮' : '链接');
            } else if (digest) {
                $('mode-hint').textContent = '链接仅可指向本站订阅源管理页。未插入入口时会自动补上。';
                home.textContent = html ? '插入订阅源按钮' : '插入订阅源链接';
            } else {
                home.textContent = html ? '插入首页按钮' : '插入首页链接';
            }
            $('brand').textContent = !html && $('wrap') ? '套用品牌排版' : '载入本套原版正文';
            if (!html && $('wrap')) $('mode-hint').textContent = '写好通知后点「套用品牌排版」，自动加上站点 Logo 和首页按钮。';
        }
        function switchTo(next) {
            if (current === next) return;
            const old = body.value;
            body.value = alternative.value;
            alternative.value = old;
            current = format.value = next;
            target = body;
            body.setSelectionRange(body.value.length, body.value.length);
            body.dispatchEvent(new Event('input'));
            refreshFormat();
            setTarget(body);
        }
        function setTarget(input) {
            target = input;
            $('focus').textContent = input === body ? '插入至正文' : '插入至主题';
            for (const el of tokenButtons) {
                el.disabled = input === subject && ['{{card}}','{{note}}','{{code}}'].includes(el.dataset.token);
            }
        }
        editor.querySelectorAll('[name=format]').forEach(r => {
            r.addEventListener('change', () => switchTo(r.value));
        });
        refreshFormat();
        $('brand').onclick = () => {
            let source = $('source').value;
            if ($('wrap') && current === 'text' && body.value.trim()) {
                // Wrap the current copy, never treat the author's plain text as markup.
                const escape = value => value.replaceAll('&', '&amp;').replaceAll('<', '&lt;').replaceAll('>', '&gt;');
                const fields = {__NOTICE_TITLE__: escape(subject.value.trim() || '站点公告'),
                    __NOTICE_COPY__: escape(body.value.trim()).replaceAll('\n', '<br>\n')};
                source = $('wrap').value.replace(/__NOTICE_(TITLE|COPY)__/g, key => fields[key]);
            }
            if (current !== 'html' || body.value !== source) {
                beforeLoad = {mode:current, body:body.value, alternate:alternative.value};
                $('undo').hidden = false;
            }
            switchTo('html');
            body.value = source;
            body.dispatchEvent(new Event('input'));
            body.focus();
            body.setSelectionRange(0,0);
            body.scrollTop = 0;
            refreshFormat();
            $('mode-hint').textContent = '已载入排版，可编辑源码或撤销载入。';
        };
        $('undo').onclick = () => {
            if (!beforeLoad) return;
            switchTo(beforeLoad.mode);
            body.value = beforeLoad.body;
            alternative.value = beforeLoad.alternate;
            beforeLoad = null;
            $('undo').hidden = true;
            body.dispatchEvent(new Event('input'));
            refreshFormat();
            body.focus();
        };
        for (const input of [subject,body]) {
            input.addEventListener('focus', () => setTarget(input));
            input.addEventListener('input', () => {
                schedulePreview();
                input.setCustomValidity('');
            });
        }
        function insert(token) {
            target.focus();
            if (target.value.length + token.length - (target.selectionEnd - target.selectionStart) > target.maxLength) {
                target.setCustomValidity('插入后超过长度上限，请先删减内容。');
                target.reportValidity();
                target.setCustomValidity('');
                return;
            }
            target.setRangeText(token, target.selectionStart,target.selectionEnd,'end');
            target.dispatchEvent(new Event('input'));
        }
        for (const el of tokenButtons) el.addEventListener('click', () => insert(el.dataset.token));
        home?.addEventListener('click', () => {
            target = body;
            const link = partner ? center + '：{{url}}' : update ? '查看系统更新：{{update_url}}' : digest ? '查看订阅源：{{subscriptions_url}}' :
                activation ? '前往激活：{{activate_url}}' : '站点首页：{{url}}';
            insert(current === 'html' ? $('button').value : link);
        });
    }
    if (!queue) return;

    // The server processes at most two recipients per request; never auto-retry
    // an ambiguous transport failure. Pausing only prevents subsequent batches.
    const run = $('run'), stop = $('stop'), drain = $('drain');
    const one = drain.querySelector('.btn-primary'), retry = $('retry').querySelector('button');
    const status = $('run-status');
    const counters = [...queue.querySelectorAll('[data-count]')];
    let stopped = false, active = false;
    run.hidden = false;
    stop.onclick = () => {
        stopped = true;
        stop.disabled = true;
        status.textContent = '暂停请求已收到，当前批次结束后停止。';
    };
    window.addEventListener('pagehide', () => { stopped = true; });
    run.onclick = async () => {
        if (active) return;
        active = true;
        stopped = false;
        run.disabled = one.disabled = retry.disabled = true;
        stop.disabled = stop.hidden = false;
        let processed = 0, last = null;
        try {
            for (let batch = 1; batch <= 10 && !stopped; batch++) {
                status.textContent = '正在投递第 ' + batch + ' 批，已处理 ' + processed + ' 封。';
                const res = await fetch('mail.php?tab=queue', {
                    method:'POST', credentials:'same-origin', redirect:'error', cache:'no-store',
                    headers:{'Accept':'application/json'}, body:new FormData(drain)
                });
                const data = await res.json();
                if (!res.ok || !data.ok) throw new Error();
                processed += data.processed;
                last = data.stats;
                let total = 0;
                for (const el of counters) {
                    const n = Number(last[el.dataset.count]);
                    total += n;
                    el.textContent = n;
                }
                const done = total - last.queued - last.sending;
                const progress = queue.querySelector('progress');
                progress.max = Math.max(1,total);
                progress.value = done;
                $('progress').textContent = '已处理 ' + done + ' / ' + total + ' 封，含失败、待核实和跳过的邮件。';
                if (!last.queued || !data.processed) break;
                if (batch < 10) await new Promise(resolve => setTimeout(resolve,900));
            }
            status.textContent = (stopped ? '已暂停。' : '本轮结束。') + '共处理 ' + processed + ' 封，点「刷新记录」查看最新明细。';
            run.disabled = one.disabled = !last?.queued;
            retry.disabled = !last?.failed;
        } catch {
            status.textContent = '本轮已停止。请刷新并核对队列状态，不要重复投递。';
        } finally {
            stop.hidden = true;
            active = false;
        }
    };
})();
