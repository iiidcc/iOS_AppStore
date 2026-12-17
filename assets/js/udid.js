// Opt-in form fill only. Never submit a claim/activation or store a card key or password.
(() => {
    'use strict';
    const get = id => document.getElementById(id);
    const input = get('xgp-device-id') || get('xgp-device-uuid');
    const form = get('udid-download');
    if (!input || !form) return;
    const batch = get('batchSelect');
    const deviceName = get('xgp-device-name');
    const isClaim = !!(batch && deviceName && form.elements.namedItem('from')?.value === 'kami');

    const key = 'xgp.udid.v1';
    const valid = value => typeof value === 'string' && /^(?:[a-f0-9]{8}-[a-f0-9]{16}|[a-f0-9]{40})$/i.test(value);
    const remember = get('udid-remember');
    const clear = get('udid-clear');
    const toggle = get('udid-get');
    const copy = get('udid-copy');
    const complete = get('udid-complete');
    const status = get('udid-status');
    const guide = get('udid-guide');
    const tip = get('udid-tip');
    const manual = get('udid-manual');
    const ios = /iPhone|iPad|iPod/.test(navigator.userAgent) ||
        (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
    const safari = /Safari\//.test(navigator.userAgent) && !/CriOS|FxiOS|EdgiOS|OPiOS|MicroMessenger/.test(navigator.userAgent);
    const canDownload = ios && safari && location.protocol === 'https:';
    let saved = '';
    let waiting = false;
    let revision = 0;

    function message(text, error = false) {
        status.textContent = text;
        status.classList.toggle('udid-error', error);
    }

    function updateTip() {
        if (tip) tip.hidden = canDownload || !guide.hidden || !!input.value.trim();
    }

    function refresh() {
        updateTip();
        const filled = valid(input.value.trim());
        toggle.textContent = filled ? '重新获取' : '获取 UDID';
        copy.hidden = !filled;
        clear.hidden = !input.value && !saved && !waiting;
        // Keep the entire identifier readable even on a narrow phone or with large type.
        complete.hidden = !filled || input.scrollWidth <= input.clientWidth + 1;
        complete.textContent = complete.hidden ? '' : input.value.trim();
    }

    function persist(value) {
        try {
            if (value) localStorage.setItem(key, value);
            else localStorage.removeItem(key);
            saved = value;
            return true;
        } catch {
            remember.checked = false;
            message(value ? '浏览器未允许保存，仍可在本次使用。' : '无法清除，请在浏览器中清理本站数据。', true);
            return false;
        }
    }

    function showGuide(visible) {
        guide.hidden = !visible;
        toggle.setAttribute('aria-expanded', String(visible));
        updateTip();
    }

    function request(action, fields = {}) {
        return fetch('udid.php?action=' + action, {
            method: 'POST', credentials: 'same-origin', cache: 'no-store',
            redirect: 'error', body: new URLSearchParams(fields)
        });
    }

    function restoreClaim(draft) {
        if (draft && !deviceName.value && typeof draft.device_name === 'string') {
            deviceName.value = draft.device_name;
        }
        if (!batch.value && draft?.batch_id) {
            const option = Array.from(batch.options).find(item => item.value === draft.batch_id);
            if (!option || option.disabled) return '原活动已不可用，请重新选择。';
            batch.value = option.value;
            batch.dispatchEvent(new Event('change', {bubbles: true}));
        }
        if (!batch.value) return '请选择领取活动。';
        const password = get('xgp-claim-password');
        return password?.required && !password.value ? '请填写领取口令后继续。' : '请核对后点击「立即领取」。';
    }

    async function redeem(result) {
        const active = ++revision;
        waiting = false;
        showGuide(false);
        message('正在填写本机 UDID…');
        get('udid-field').scrollIntoView({block: 'center'});
        try {
            if (!/^[A-Za-z0-9_-]{71,91}$/.test(result)) throw new Error();
            const response = await request('claim', {result});
            if (!response.ok) throw new Error();
            const data = await response.json();
            if (!valid(data.udid)) throw new Error();
            if (active !== revision) return;
            input.value = data.udid;
            input.scrollLeft = 0;
            remember.checked = data.remember === true;
            message('已获取设备 UDID。' + (isClaim ? restoreClaim(data.kami) : form.elements.namedItem('from')?.value === 'buy' ? '付款后可在首页回填。' : '请核对后再激活。'));
            if (remember.checked) persist(data.udid);
        } catch {
            if (active === revision) message('未能回填。请使用原来的 Safari 重新获取，或手动填写。', true);
        } finally {
            refresh();
        }
    }

    // Safari can open a new page or navigate the already-open tab to a fragment.
    function consumeReturn() {
        const prefix = '#xgp-udid=';
        if (!location.hash.startsWith(prefix)) return false;
        const result = location.hash.slice(prefix.length);
        history.replaceState(null, '', location.pathname + location.search);
        redeem(result);
        return true;
    }

    if (!canDownload) {
        get('udid-consent').hidden = true;
        if (manual) {
            get('udid-guide-title').textContent = '当前浏览器不支持自动获取';
            manual.hidden = false;
            manual.addEventListener('click', () => {
                showGuide(false);
                input.focus();
            });
        }
        get('udid-instructions').textContent = '请用 iPhone 或 iPad 的 Safari 打开本页，再点「获取 UDID」。';
    }
    toggle.addEventListener('click', () => showGuide(guide.hidden));
    form.addEventListener('submit', () => {
        if (isClaim) {
            // Only these two fields accompany the separate profile form.
            form.elements.namedItem('batch_id').value = batch.value;
            form.elements.namedItem('device_name').value = deviceName.value;
        }
        ++revision;
        waiting = true;
        message('请在设置中确认安装，完成后回到 Safari。如未回填，可重新获取或手动输入。');
        refresh();
    });
    function cancelPending() {
        if (!waiting) return;
        waiting = false;
        request('cancel').then(response => {
            if (!response.ok) throw new Error();
        }).catch(() => message('未完成的请求将在 8 分钟内失效。'));
    }
    input.addEventListener('input', () => {
        ++revision;
        cancelPending();
        if (!canDownload && !guide.hidden) showGuide(false);
        message('');
        const value = input.value.trim();
        if (remember.checked && valid(value)) persist(value);
        refresh();
    });
    remember.addEventListener('change', () => {
        ++revision;
        const previousAttempt = waiting;
        cancelPending();
        const value = input.value.trim();
        if (!remember.checked) {
            if (persist('')) message('已关闭记忆并移除本机记录。');
        } else if (valid(value)) {
            if (persist(value)) message('已在此浏览器记住 UDID。');
        } else {
            message('获取或填写完整 UDID 后，将保存在此浏览器。');
        }
        if (previousAttempt) message('记忆选项已变更，请重新下载描述文件。');
        refresh();
    });
    clear.addEventListener('click', () => {
        ++revision;
        input.value = '';
        remember.checked = false;
        cancelPending();
        showGuide(false);
        if (persist('')) message('已清除本机记录。');
        refresh();
        input.focus();
    });
    copy.addEventListener('click', async () => {
        const value = input.value.trim();
        if (!valid(value)) return;
        try {
            await navigator.clipboard.writeText(value);
            message('已复制完整 UDID。');
        } catch {
            input.focus();
            input.select();
            message('已选中 UDID，请手动复制。');
        }
    });
    window.addEventListener('resize', refresh);
    window.addEventListener('storage', event => {
        if (event.key !== key && event.key !== null) return;
        if (input.value === saved) input.value = valid(event.newValue) ? event.newValue : '';
        saved = valid(event.newValue) ? event.newValue : '';
        remember.checked = !!saved && saved === input.value;
        refresh();
    });

    window.addEventListener('hashchange', consumeReturn);
    window.addEventListener('pageshow', event => {
        if (event.persisted) consumeReturn();
    });
    try {
        const value = localStorage.getItem(key);
        if (valid(value)) saved = value;
    } catch { /* Storage is optional; manual entry and one-time fill still work. */ }
    get('udid-actions').hidden = false;
    get('udid-prefs').hidden = false;
    if (!consumeReturn() && saved && (!input.value || input.value === saved)) {
        input.value = saved;
        remember.checked = true;
    }
    refresh();
})();
