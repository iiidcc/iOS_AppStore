(() => {
    'use strict';
    const $ = id => document.getElementById('xu-' + id);
    const root = document.getElementById('xu');
    if (!root) return;
    const form = $('settings'), fields = form.elements, confirm = $('confirm');
    let state, busy = false, choices = new Map(), question = null;
    const status = (el, text, tone) => {
        el.textContent = text || '';
        el.hidden = !text;
        el.dataset.tone = tone || '';
    };
    const make = (tag, text, cls) => {
        const el = document.createElement(tag);
        if (text != null) el.textContent = text;
        if (cls) el.className = cls;
        return el;
    };
    const version = value => value ? 'v' + String(value).replace(/^v/i, '') : '未知版本';
    const saved = () => state.settings;
    const read = () => ({
        auto: fields.auto.checked, notify: fields.notify.checked, route: fields.route.value,
        mail_mode: fields.mail_mode.value, proxy: fields.proxy.value.trim(),
        email: fields.notify.checked && fields.mail_mode.value === 'custom' ? fields.email.value.trim() : saved().email
    });
    const changed = () => Object.entries(read()).some(([key, value]) => value !== saved()[key]);
    const ignored = () => state.latest && state.ignored === state.latest.version;
    const conflicts = () => state.plan ? state.plan.conflict : [];
    const healthy = () => state.checks.length > 0 && state.checks.every(c => c.ok);
    const ready = () => !!(state.latest?.id && !state.pending && healthy() && !changed());
    const resolved = () => conflicts().every(file => {
        const info = state.plan.comparisons?.[file];
        return info && (choices.get(file) === 'replace' || (info.keep && choices.get(file) === 'keep'));
    });

    function buttons() {
        const dirty = changed(), loaded = !!state.plan;
        $('save').disabled = busy || !dirty || state.pending;
        $('dirty').textContent = dirty ? '尚未保存' : '';
        $('check').disabled = busy || state.pending;
        $('ignore').disabled = busy || state.pending;
        $('rollback').disabled = busy || dirty;
        $('next').hidden = !state.pending && !state.latest;
        $('next').disabled = busy || (state.pending ? dirty : (!ready() || loaded && !resolved()));
        $('next').textContent = state.pending ? '恢复更新' : loaded ? '确认更新' : '下载并校验';
        if (loaded) {
            const count = conflicts().length;
            const tip = $('plan-tip');
            tip.classList.toggle('xu-note', Boolean(count));
            tip.textContent = count
                ? '发现 ' + count + ' 个冲突，已选择 ' + choices.size + ' 个。请逐个决定如何处理，或暂停更新，手动合并后重新检查。'
                : '安装包已就绪。请核对变更清单，确认更新前不会替换站点文件。';
        }
    }
    function settings(reset) {
        if (reset) {
            const s = saved();
            fields.auto.checked = s.auto;
            fields.notify.checked = s.notify;
            fields.route.value = s.route;
            fields.proxy.value = s.proxy;
            fields.email.value = s.email;
            fields.mail_mode.value = s.mail_mode;
        }
        const custom = fields.route.value === 'custom';
        $('mail').hidden = !fields.notify.checked;
        const dedicated = fields.mail_mode.value === 'custom';
        fields.mail_mode.options[0].textContent = '全站默认邮箱 · ' + (state.inbox || '未设置');
        $('inbox-missing').hidden = dedicated || Boolean(state.inbox);
        $('dedicated').hidden = !dedicated;
        fields.email.disabled = !fields.notify.checked || !dedicated;
        fields.email.required = !fields.email.disabled;
        $('custom').hidden = !custom;
        fields.proxy.required = custom;
        $('route-help').textContent = {
            auto: '优先直连 GitHub，连接失败时尝试 gh-proxy.com。', direct: '直接从 GitHub 下载更新包。',
            proxy: '使用 gh-proxy.com 加速下载。', custom: '仅用于系统更新，不更改应用下载设置。'
        }[fields.route.value] || '';
        for (const input of form.querySelectorAll('input, select')) {
            input.disabled = busy || state.pending || input.closest('[hidden]') !== null;
        }
        buttons();
    }
    function fileChoice(file, parent) {
        const info = state.plan.comparisons?.[file];
        parent.className = 'xu-diff';
        parent.append(make('strong', file));
        if (!info) {
            parent.append(make('p', '缺少比对信息，请重新检查。'));
            return;
        }
        const values = make('dl');
        for (const [label, key] of [['本地', 'current'], ['基准', 'old'], ['新版', 'target']]) {
            const cell = make('div');
            cell.append(make('dt', label), make('dd', info[key]));
            values.append(cell);
        }
        const select = make('select');
        select.setAttribute('aria-label', file + ' 的处理方式');
        select.add(new Option('暂停，手动合并', ''));
        select.add(new Option('备份后用官方版', 'replace'));
        if (info.keep) select.add(new Option('保留本地样式', 'keep'));
        select.addEventListener('change', () => {
            if (select.value) choices.set(file, select.value);
            else choices.delete(file);
            buttons();
        });
        parent.append(values, select);
    }
    function renderPlan() {
        const plan = state.plan;
        choices.clear();
        $('files').replaceChildren();
        $('plan').hidden = !plan || state.pending || !state.latest;
        if ($('plan').hidden) return;
        $('plan').classList.add('xu-plan-first');
        for (const [key, label] of [['conflict', '需处理的冲突'], ['change', '修改'], ['add', '新增'], ['remove', '移除']]) {
            const paths = plan[key];
            if (!paths.length) continue;
            const conflict = key === 'conflict';
            const block = make('details'), files = make('ul');
            block.open = conflict;
            if (conflict) block.className = 'xu-conflict';
            block.append(make('summary', label + ' · ' + paths.length + ' 个文件'));
            for (const path of paths) {
                const row = make('li');
                if (conflict) fileChoice(path, row);
                else row.textContent = path;
                files.append(row);
            }
            block.append(files);
            $('files').append(block);
        }
        if (!$('files').childElementCount) $('files').append(make('p', '未发现需要替换的文件。'));
        const schema = state.latest.schema || [];
        if (schema.length) {
            const section = make('details'), list = make('ul');
            section.append(make('summary', '新增可空字段 · ' + schema.length + ' 项'), list);
            for (const field of schema) list.append(make('li', field));
            $('files').append(section, make('p', '回退只恢复程序文件，新增的数据库字段会保留。'));
        } else {
            $('files').append(make('p', '此版本不更改数据库结构。'));
        }
    }
    function renderLists() {
        const checks = state.checks;
        $('score').textContent = checks.length ? checks.filter(c => c.ok).length + ' / ' + checks.length + ' 通过' : '未检查';
        $('score').className = 'xu-tag ' + (!checks.length ? '' : healthy() ? 'xu-ok' : 'xu-bad');
        for (const [id, data] of [['checks', checks], ['history', state.history]]) {
            const list = $(id), logs = id === 'history';
            list.replaceChildren();
            for (const item of data) {
                const row = make('li'), title = make('div', null, 'xu-row');
                title.append(make('strong', logs ? version(item.from) + ' → ' + version(item.to) : item.name));
                if (logs) title.append(make('span', item.time));
                title.append(make('span', logs ? (item.ok ? '成功' : '失败') : (item.ok ? '通过' : '未通过'),
                    'xu-tag ' + (item.ok ? 'xu-ok' : 'xu-bad')));
                row.append(title);
                const detail = logs ? item.message : item.detail;
                if (detail) row.append(make('p', detail));
                list.append(row);
            }
            if (!data.length) list.append(make('li', logs ? '暂无更新记录。' : '暂无环境检查结果。', 'xu-empty'));
        }
    }
    function release() {
        const {latest, current, pending, checked, warning, rollback} = state;
        $('current').textContent = '当前版本 ' + version(current);
        $('checked').textContent = checked ? '上次检查 ' + checked : '尚未检查';
        $('release').hidden = !latest || pending;
        $('backup').hidden = !rollback || pending;
        if (rollback) {
            const created = new Date(rollback.at * 1000);
            $('backup-info').textContent = '可恢复到 ' + version(rollback.from)
                + (Number.isFinite(created.getTime()) ? ' · ' + created.toLocaleString('zh-CN', {hour12:false}) : '');
        }
        $('title').textContent = pending ? '上次更新未完成' : latest
            ? (ignored() ? '已忽略 ' : '发现新版本 ') + version(latest.version)
            : !healthy() ? '请先检查运行环境' : warning ? '请核对更新状态' : checked ? '暂无可用更新' : '检查系统更新';
        $('title').closest('section').dataset.tone = pending || warning || !healthy() ? 'warn' : !latest && checked ? 'ok' : '';
        const tips = [];
        if (pending) tips.push('请先恢复到更新前的状态，完成后再检查新版本。');
        if (warning) tips.push(warning);
        if (!healthy() && !pending) tips.push('请先处理下方未通过的环境检查项，再刷新页面。');
        status($('warning'), tips.join('\n'));
        $('check').classList.toggle('xu-primary', !latest && !pending);
        for (const dot of document.querySelectorAll('[data-update-dot]')) dot.hidden = !latest || ignored();
        if ($('release').hidden) return;
        $('release-meta').textContent = [version(latest.version), latest.date,
            latest.delta ? '增量包' : '完整程序包',
            latest.size >= 1048576 ? (latest.size / 1048576).toFixed(2) + ' MB' :
                Math.ceil(latest.size / 1024) + ' KB'].filter(Boolean).join(' · ');
        $('notes').textContent = latest.note || '此版本未提供更新说明。';
        $('ignore').textContent = ignored() ? '恢复版本提醒' : '忽略此版本';
        const link = $('link');
        link.hidden = true;
        link.removeAttribute('href');
        try {
            const url = new URL(latest.url);
            if (url.origin === 'https://github.com' && !url.username && !url.password &&
                /^\/[^/]+\/[^/]+\/releases(?:\/|$)/.test(url.pathname)) {
                link.href = url.href;
                link.hidden = false;
            }
        } catch { /* A missing release link must not break the rest of the page. */ }
    }
    function render(reset) {
        renderPlan();
        renderLists();
        release();
        settings(reset);
    }
    function ask(action) {
        if (busy || changed() || confirm.open) return;
        const restore = action === 'rollback';
        if (restore ? !state.rollback && !state.pending : !ready() || !state.plan || !resolved()) return;
        const data = {confirm:'1'};
        let description;
        if (restore) {
            data.current = state.current;
            description = '仅恢复备份中的程序文件，不回退数据库。请先备份更新后所做的本地修改。';
        } else {
            data.id = state.latest.id;
            const plan = state.plan;
            description = '当前版本 ' + version(state.current) + '。将先备份再写入，请在操作完成前保持页面打开。\n'
                + '新增 ' + plan.add.length + '，修改 ' + plan.change.length + '，移除 ' + plan.remove.length + '。';
            if (state.latest.schema?.length) {
                description += '\n新增 ' + state.latest.schema.length + ' 个可空字段，文件回退不会移除这些字段。';
            }
            if (choices.size) {
                data.resolutions = JSON.stringify(Object.fromEntries(choices));
                const count = [...choices.values()].filter(v => v === 'replace').length;
                description += '\n冲突处理：采用官方版 ' + count + '，保留本地样式 ' + (choices.size-count) + '。';
            }
        }
        question = {action, data};
        $('question').textContent = restore
            ? (state.pending ? '恢复未完成的更新？' : '回退至 ' + version(state.rollback.from) + '？')
            : '更新至 ' + version(state.latest.version) + '？';
        $('impact').textContent = description;
        $('understand').textContent = restore ? '我已核对备份，确认恢复站点文件。' : '我已核对变更清单，并已备份重要数据。';
        $('confirm-action').textContent = restore ? '确认恢复' : '开始更新';
        $('confirm-action').disabled = true;
        $('accept').checked = false;
        confirm.showModal();
    }
    const steps = {
        check:'正在检查新版本并核验清单签名…', ignore:'正在更新版本提醒…', settings:'正在保存设置…',
        prepare:'正在下载安装包、核验签名并比对本地文件…', apply:'正在备份和写入站点文件，请勿关闭页面…',
        rollback:'正在恢复备份并核对站点文件，请勿关闭页面…'
    };
    async function post(action, data = {}) {
        if (busy || (state.pending && action !== 'rollback')) return;
        const feedback = action === 'settings' ? $('settings-status') : $('status');
        const changesFiles = action === 'apply' || action === 'rollback';
        busy = true;
        for (const el of [$('status'), $('settings-status')]) status(el, '');
        $('progress').hidden = false;
        $('progress').querySelector('span').textContent = steps[action];
        if (action === 'settings') status(feedback, steps[action]);
        for (const select of $('files').querySelectorAll('select')) select.disabled = true;
        settings(false);
        const body = new FormData();
        body.set('action', action);
        body.set('csrf_token', root.dataset.token);
        for (const [name, value] of Object.entries(data)) body.set(name, value);
        let reload = false;
        try {
            const response = await fetch('updates.php', {
                method:'POST', credentials:'same-origin', mode:'same-origin', cache:'no-store', redirect:'error',
                headers:{Accept:'application/json'}, body
            });
            const result = await response.json();
            if (typeof result.ok !== 'boolean') throw new Error();
            const ok = response.ok && result.ok;
            if (result.state) {
                state = result.state;
                render(action === 'settings' && ok);
            } else if (ok && !changesFiles) throw new Error();
            status(feedback, result.message || (ok ? '操作完成。' : '操作未完成，请刷新后重试。'), ok ? 'ok' : 'error');
            if (ok && changesFiles) {
                reload = true;
                location.reload();
            }
        } catch {
            status(feedback, '未能确认操作结果，请刷新页面核对后再操作。', 'error');
            if (changesFiles) {
                // Never repeat a write when the connection was interrupted.
                reload = true;
                $('status').append(' ', Object.assign(make('a', '刷新页面'), {href:'updates.php'}));
            }
        } finally {
            $('progress').hidden = true;
            if (!reload) {
                busy = false;
                for (const select of $('files').querySelectorAll('select')) select.disabled = false;
                settings(false);
            }
        }
    }

    try {
        state = JSON.parse($('state').textContent);
        $('main').hidden = false;
        render(true);
        form.addEventListener('input', () => {status($('settings-status'), ''); settings(false);});
        form.addEventListener('change', () => settings(false));
        form.addEventListener('submit', event => {
            event.preventDefault();
            if (busy || !changed() || !form.reportValidity()) return;
            const values = read();
            post('settings', {...values, auto:values.auto?'1':'0', notify:values.notify?'1':'0'});
        });
        $('check').onclick = () => post('check');
        $('ignore').onclick = () => post('ignore', {id:state.latest.id});
        $('next').onclick = () => {
            if (state.pending) ask('rollback');
            else if (state.plan) ask('apply');
            else if (ready()) post('prepare', {id:state.latest.id});
        };
        $('rollback').onclick = () => ask('rollback');
        $('accept').onchange = () => { $('confirm-action').disabled = !$('accept').checked; };
        $('cancel').onclick = () => confirm.close();
        confirm.onclose = () => { question = null; };
        $('confirm-action').onclick = () => {
            if (busy || !question || !$('accept').checked || !confirm.open) return;
            const {action, data} = question;
            question = null;
            confirm.close();
            post(action, data);
        };
        if (location.hash === '#check') {
            history.replaceState(null, '', location.pathname + location.search);
            if (!state.pending) post('check');
        }
    } catch {
        $('main').hidden = true;
        $('start').hidden = false;
    }
})();
