// Card tools are loaded by the shared admin footer. Keep every listener local.
(() => {
    'use strict';
    const $ = id => document.getElementById(id);
    // Card generation, inventory edits and claim batches share the same terms.
    // Only an explicit change of type should replace the saved duration.
    const defaultDays = {1: 30, 2: 90, 3: 365, 4: 36500, 5: '', 6: 1, 7: 7};
    function setTerm(type, changed = false) {
        const input = type.form.elements.expire_days;
        input.readOnly = type.value === '7' || type.value === '4';
        if (changed || type.value === '7') input.value = defaultDays[type.value];
        if (changed && type.value === '5') input.focus();
    }
    for (const type of document.querySelectorAll('select[data-ck-term]')) {
        setTerm(type);
        type.addEventListener('change', () => setTerm(type, true));
    }

    const root = $('ck-manager');
    if (!root) return;
    const list = $('ck-list');
    const picks = Array.from(list.querySelectorAll('.ck-pick'));
    const rowOf = box => box.closest('tr');
    const selected = () => picks.filter(box => box.checked).map(rowOf);
    const allowed = (row, action) => {
        const d = row.dataset;
        if (action === 'enable') return d.enable === '1';
        if (action === 'disable') return d.state !== 'disabled' && d.state !== 'reserved';
        return true;
    };
    const all = $('ck-all');
    const refresh = () => {
        const rows = selected();
        all.checked = rows.length > 0 && rows.length === picks.length;
        all.indeterminate = rows.length > 0 && rows.length < picks.length;
        $('ck-count').textContent = rows.length ? '已选 ' + rows.length + ' 张' : '本页 ' + picks.length + ' 张';
        root.querySelectorAll('.ck-tools [data-act]').forEach(btn => {
            btn.disabled = !rows.some(r => allowed(r, btn.dataset.act));
            if (btn.dataset.act === 'enable') btn.hidden = btn.disabled;
        });
        for (const item of picks) rowOf(item).classList.toggle('ck-selected', item.checked);
    };
    all.addEventListener('change', () => {
        for (const box of picks) box.checked = all.checked;
        refresh();
    });
    list.addEventListener('change', refresh);
    window.addEventListener('pageshow', refresh);
    refresh();
    $('ck-limit').addEventListener('change', e => {
        const filters = $('ck-filters');
        filters.elements.limit.value = e.target.value;
        filters.requestSubmit();
    });

    function selection(form, rows) {
        for (const item of form.querySelectorAll('[data-ck-id]')) item.remove();
        for (const row of rows) {
            const field = document.createElement('input');
            field.type = 'hidden';
            field.name = 'selection[' + row.dataset.id + ']';
            field.value = row.querySelector('.ck-pick').value;
            field.dataset.ckId = '1';
            form.appendChild(field);
        }
    }
    for (const modal of document.querySelectorAll('dialog.ck-modal')) {
        modal.querySelectorAll('[data-ck-close]').forEach(b => b.addEventListener('click', () => modal.close()));
    }
    $('ck-groups').addEventListener('click', e => {
        const btn = e.target.closest('[data-remove-group]');
        if (!btn) return;
        const f = btn.form;
        if (!confirm('移除分组「' + f.elements.original.value + '」？组内卡密将移回未分组，不会删除。')) return;
        for (const [key, value] of [['action', 'group_remove'], ['confirm', 'yes']]) {
            const hidden = document.createElement('input');
            hidden.type = 'hidden';
            hidden.name = key;
            hidden.value = value;
            f.appendChild(hidden);
        }
        f.submit();
    });

    // Hide the form only while its exact values are being reviewed. A second
    // click or Enter on the initial button cannot issue a card by accident.
    const manual = $('ck-manual');
    const issue = manual.querySelector('form');
    if (issue) {
        const {email, plan_id: plan, group_id: group, note, revision, confirmed} = issue.elements;
        const review = $('ck-manual-review');
        const submit = issue.querySelector('[type=submit]');
        const cancel = issue.querySelector('footer [data-ck-close]');
        const back = $('ck-manual-back');
        const snapshot = () => JSON.stringify([email.value, plan.value, group.value, note.value, revision.value]);
        let reviewed;
        function reviewMode(active) {
            review.hidden = back.hidden = confirmed.disabled = !active;
            $('ck-manual-fields').hidden = cancel.hidden = submit.disabled = active;
            confirmed.checked = false;
            manual.querySelector('h3').textContent = active ? '核对发卡信息' : '手动发卡';
            submit.textContent = active ? '确认发卡并发送' : '下一步：核对信息';
            manual.scrollTop = 0;
            if (manual.open) (active ? confirmed : email).focus();
        }
        manual.addEventListener('close', () => {
            issue.reset();
            reviewMode(false);
        });
        back.addEventListener('click', () => reviewMode(false));
        confirmed.addEventListener('change', () => { submit.disabled = !confirmed.checked; });
        issue.addEventListener('submit', event => {
            if (!review.hidden) {
                if (!confirmed.checked || snapshot() !== reviewed) {
                    event.preventDefault();
                    reviewMode(false);
                }
                return;
            }
            event.preventDefault();
            const option = plan.selectedOptions[0];
            revision.value = option.dataset.revision;
            $('ck-review-email').textContent = email.value;
            $('ck-review-plan').textContent = option.textContent;
            $('ck-review-group').textContent = group.selectedOptions[0].textContent;
            $('ck-review-note').textContent = note.value.trim() || '—';
            reviewed = snapshot();
            reviewMode(true);
        });
    }
    const resend = $('ck-resend');
    function showResend(row, button) {
        const form = resend.querySelector('form');
        form.elements.card_id.value = row.dataset.id;
        form.elements.version.value = row.querySelector('.ck-pick').value;
        $('ck-resend-email').textContent = row.dataset.email;
        $('ck-resend-plan').textContent = button.dataset.plan || '—';
        $('ck-resend-tail').textContent = row.querySelector('.ck-key code').textContent.slice(-6);
        resend.showModal();
        resend.querySelector('footer [data-ck-close]').focus();
    }
    for (const dialog of [manual, resend]) {
        dialog.addEventListener('submit', event => {
            if (event.defaultPrevented) return;
            if (dialog.getAttribute('aria-busy') === 'true') {
                event.preventDefault();
                return;
            }
            dialog.setAttribute('aria-busy', 'true');
            dialog.querySelectorAll('button').forEach(button => { button.disabled = true; });
            dialog.querySelector('[type=submit]').textContent = '正在提交…';
        });
        dialog.addEventListener('cancel', event => {
            if (dialog.getAttribute('aria-busy') === 'true') event.preventDefault();
        });
    }

    const edit = $('ck-edit');
    const editor = edit.querySelector('form');
    const fields = editor.elements;
    const editorState = () => {
        fields.group_id.disabled = !fields.set_group.checked;
        fields.note.disabled = !fields.set_note.checked;
        editor.querySelector('fieldset').disabled = !fields.set_term.checked;
        setTerm(fields.type);
        const changing = !fields.set_email.disabled && fields.set_email.checked;
        fields.card_email.disabled = fields.ack_email.disabled = !changing;
        $('ck-email-impact').hidden = !changing;
        fields.set_term.closest('label').hidden = changing;
        editor.querySelector('fieldset').hidden = changing;
        $('ck-edit-note').hidden = changing;
        if (!changing) fields.ack_email.checked = false;
        editor.querySelector('[type=submit]').disabled = !changing && !fields.set_group.checked && !fields.set_note.checked && !fields.set_term.checked;
    };
    editor.addEventListener('change', editorState);
    fields.card_email.addEventListener('input', () => { fields.ack_email.checked = false; });
    function showEdit(rows, single) {
        editor.reset();
        selection(editor, rows);
        const stock = rows.every(r => r.dataset.unused === '1');
        const data = rows[0].dataset;
        edit.querySelector('h3').textContent = single ? '编辑卡密' : '批量修改';
        $('ck-target').textContent = single ? [rows[0].querySelector('code').textContent, data.info].filter(Boolean).join('\n') :
            '已选 ' + rows.length + ' 张，仅修改勾选的字段。';
        fields.set_group.checked = fields.set_note.checked = single;
        fields.set_term.checked = false;
        fields.set_term.disabled = !stock;
        fields.set_email.disabled = $('ck-email-box').hidden = !single || data.canMail !== '1';
        fields.card_email.value = single ? data.email : '';
        const record = data.source === 'paid' ? '购买订单' : data.source === 'grant' ? '手动发卡记录' : '领取记录';
        $('ck-email-summary').textContent = (single && data.email ? '原邮箱：' + data.email + '。' : '') +
            '仅转移本张卡的' + record +
            '。新邮箱验证后可查单、找回和补发；原邮箱不再有该笔权限。设备授权不变，不会自动发信。';
        if (single) {
            fields.group_id.value = data.group;
            fields.note.value = data.note;
        }
        if (rows.every(row => row.dataset.type === data.type && row.dataset.days === data.days)) {
            fields.type.value = data.type;
            fields.expire_days.value = data.days;
        }
        $('ck-edit-note').textContent = stock ? '有效期从实际激活时起算。' :
            '仅未发放库存可改类型和有效期。编辑备注不会改动原订单、设备或邮箱。';
        editorState();
        edit.showModal();
    }
    const prompts = {
        delete: ['删除', '所选卡密、分组关联及绑定信息将永久删除，不进入回收站，不能再用原卡密激活。'],
        disable: ['禁用', '禁用后不能再用这些卡密激活。已生效的设备授权不会被撤销。活动待领取卡请先从活动移出。'],
        enable: ['恢复', '仅恢复在此页面禁用、且保存了原状态的卡密。不会重置有效期或解除设备绑定。']
    };
    function showConfirm(rows, action) {
        const eligible = rows.filter(row => allowed(row, action));
        if (!eligible.length) return;
        const [name, message] = prompts[action];
        const dialog = $('ck-confirm');
        const form = dialog.querySelector('form');
        form.elements.action.value = action;
        selection(form, rows);
        dialog.querySelector('h3').textContent = '确认' + name + '卡密';
        dialog.querySelector('.ck-hint').textContent = rows.length === 1 ? rows[0].querySelector('code').textContent :
            '已选 ' + rows.length + ' 张，将' + name + ' ' + eligible.length + ' 张，保留 ' + (rows.length - eligible.length) + ' 张。';
        $('ck-description').textContent = message;
        const submit = form.querySelector('[type=submit]');
        const related = action === 'delete' && rows.some(r => r.dataset.unused !== '1');
        const ack = form.elements.ack_related;
        $('ck-ack').hidden = $('ck-effects').hidden = !related;
        $('ck-effects').replaceChildren();
        ack.required = related;
        ack.checked = false;
        submit.disabled = related;
        ack.onchange = () => { submit.disabled = related && !ack.checked; };
        if (related) {
            const count = test => rows.filter(row => test(row.dataset)).length;
            const paid = count(d => d.source === 'paid');
            const event = count(d => d.source === 'claim');
            const grants = count(d => d.source === 'grant');
            const claimed = count(d => d.issued === '1');
            const devices = count(d => d.device === '1');
            const add = text => {
                const li = document.createElement('li');
                li.textContent = text;
                $('ck-effects').appendChild(li);
            };
            add('站内购买 ' + paid + ' 张：' + (paid ? '已有付款订单保留，但不能再取回或重发原卡密。' : '不影响付款订单。'));
            add('领取活动 ' + event + ' 张：' + (event ? '移除活动明细，扣减活动总数。已领取 ' + claimed + ' 张，相关领取次数将释放。' : '不影响领取活动。'));
            if (grants) add('手动发卡 ' + grants + ' 张：删除发放记录及关联发信任务，原卡无法再通过邮箱找回或补发。');
            add('当前设备关联 ' + devices + ' 张：' + (devices ? '解除卡密关联，设备现有授权及到期时间保留。' : '不撤销设备授权。'));
        }
        submit.textContent = '确认' + name + ' ' + eligible.length + ' 张';
        submit.className = 'btn ' + (action === 'delete' ? 'btn-danger' : 'btn-primary');
        dialog.showModal();
        dialog.querySelector('footer [data-ck-close]').focus();
    }
    root.addEventListener('click', e => {
        const button = e.target.closest('[data-open],[data-act]');
        if (!button) return;
        const rows = selected();
        if (button.dataset.open) {
            const modal = $(button.dataset.open);
            if (modal.id === 'ck-export') {
                const form = modal.querySelector('form');
                selection(form, rows);
                form.elements.scope.value = rows.length ? 'selected' : 'filtered';
                form.querySelector('[value=selected]').disabled = !rows.length;
            }
            modal.showModal();
            return;
        }
        const row = button.closest('tr');
        const targets = row ? [row] : rows;
        if (!targets.length) return;
        if (button.dataset.act === 'resend') showResend(row, button);
        else if (button.dataset.act === 'edit') showEdit(targets, !!row);
        else showConfirm(targets, button.dataset.act);
    });
    if ($('ck-generated')) {
        $('ck-generated').showModal();
        $('ck-copy').addEventListener('click', async () => {
            const box = $('ck-generated').querySelector('textarea');
            try {
                await navigator.clipboard.writeText(box.value);
                $('ck-copy').textContent = '复制成功';
            } catch (_) {
                box.select();
                $('ck-copy').textContent = '已选中，请手动复制';
            }
        });
    }
})();
