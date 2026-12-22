(() => {
    'use strict';
    const setup = document.getElementById('setup-form');
    if (setup) {
        // The fragment never enters the GET URL. Keep it only in this page's closure.
        // A fresh link pasted into an already open form changes only the fragment.
        window.addEventListener('hashchange', () => {
            if (/^#[0-9a-f]{32}\.[0-9a-f]{64}$/.test(location.hash)) location.reload();
        });
        const ticket = location.hash.slice(1);
        history.replaceState(null, '', location.pathname + location.search);
        const status = document.getElementById('setup-status');
        const error = document.getElementById('setup-error');
        const submit = setup.querySelector('[type=submit]');
        const signup = setup.elements.action.value === 'register';
        async function send(action) {
            const fields = new FormData();
            fields.set('csrf', setup.elements.csrf.value);
            fields.set('action', action);
            fields.set('ticket', ticket);
            if (signup && !setup.elements.email.disabled && ['invite_code','register'].includes(action)) {
                fields.set('email',setup.elements.email.value);
                if(action==='register') fields.set('pin',setup.elements.pin.value);
            }
            if(action==='register') {
                for(const key of ['label','login','code']) fields.set(key,setup.elements[key].value);
            }
            if (action === 'finish_setup' || action==='register') {
                fields.set('new_password', setup.elements.new_password.value);
                fields.set('confirm_password', setup.elements.confirm_password.value);
            }
            const response = await fetch(setup.getAttribute('action'), {
                method:'POST', body:fields, mode:'same-origin', credentials:'same-origin',
                redirect:'error', cache:'no-store', referrerPolicy:'no-referrer'
            });
            if (!response.ok) throw new Error('setup failed');
            return response.json();
        }
        if (!/^[0-9a-f]{32}\.[0-9a-f]{64}$/.test(ticket)) {
            status.textContent = signup?'请打开完整的邀请链接，预览和试发不能注册。':'请从最近一封正式邮件中打开完整链接，预览和试发不能用于设置密码。';
            return;
        }
        send(signup?'inspect_invite':'inspect_setup').then(result => {
            if (signup && result.invited) {
                status.textContent=(result.bound?'将使用收到邀请的邮箱，无需再次验证。':'请先验证邮箱。')+'邀请有效至 '+result.until+'。';
                const verify = document.getElementById('invite-verification');
                if (!result.bound) {
                    verify.hidden=false;
                    setup.elements.email.disabled=setup.elements.pin.disabled=false;
                    const pinButton=document.getElementById('send-pin');
                    const pinStatus=document.getElementById('pin-status');
                    pinButton.addEventListener('click',async()=>{
                        if(!setup.elements.email.reportValidity() || pinButton.disabled)return;
                        pinButton.disabled=true;
                        pinStatus.textContent='正在发送…';
                        try{
                            const response=await send('invite_code');
                            if(!response.sent){
                                pinStatus.textContent=response.error || '请稍后重试。';
                                pinButton.disabled=false;
                                return;
                            }
                            pinStatus.textContent='已发送，验证码 5 分钟内有效。';
                            let remaining=60;
                            pinButton.textContent=remaining+' 秒后重发';
                            const timer=setInterval(()=>{
                                if(--remaining>0){pinButton.textContent=remaining+' 秒后重发';return;}
                                clearInterval(timer);pinButton.textContent='重新发送';pinButton.disabled=false;
                            },1000);
                        }catch{pinStatus.textContent='无法发送验证码，请重试。';pinButton.disabled=false;}
                    });
                }
                setup.hidden=false;
                return;
            }
            if (!result.login) {
                status.textContent = result.error || '链接无效，请联系管理员重新发送。';
                return;
            }
            setup.elements.login.value = result.login;
            document.getElementById('setup-title').textContent = result.first ? '首次设置登录密码' : '重新设置登录密码';
            status.textContent = result.first ? '请核对登录账号，设置成功后即可使用新密码登录。' : '设置成功后，所有设备都需要重新登录。';
            setup.hidden = false;
        }).catch(() => { status.textContent = '暂时无法核对，请重新打开原链接。'; });
        setup.addEventListener('submit', async event => {
            event.preventDefault();
            if (submit.disabled) return;
            error.hidden = true;
            submit.disabled = true;
            try {
                const result = await send(signup?'register':'finish_setup');
                if (result.done) {
                    setup.reset();
                    location.replace('partners.php');
                    return;
                }
                error.textContent = result.error || '未能保存，请核对后重试。';
            } catch {
                error.textContent = '未收到处理结果，请先尝试使用新密码登录。';
            }
            error.hidden = false;
            submit.disabled = false;
        });
        return;
    }
    const invite=document.querySelector('.invite-form');
    if(invite){
        const toggle=()=>{
            const addressed=invite.elements.mode.value==='email';
            invite.querySelector('[data-invite-email]').hidden=!addressed;
            invite.querySelector('[data-invite-note]').hidden=addressed;
            invite.elements.email.disabled=!addressed;
            invite.querySelector('button').textContent=addressed?'发送邀请邮件':'生成邀请链接';
        };
        invite.elements.mode.addEventListener('change',toggle);
        toggle();
    }
    const copy = document.querySelector('[data-aff-copy]');
    let copyTimer;
    copy?.addEventListener('click', async () => {
        const input = copy.previousElementSibling;
        clearTimeout(copyTimer);
        try {
            await navigator.clipboard.writeText(input.value);
            copy.textContent = '已复制';
        } catch {
            input.focus();
            input.select();
            copy.textContent = '请手动复制';
        }
        copyTimer = setTimeout(() => { copy.textContent = '复制链接'; }, 2400);
    });
    // Hide secondary controls on phones. Existing filter values are never cleared.
    const compact = window.matchMedia?.('(max-width: 768px)');
    function disclosure(container, id, fields, open) {
        if (!compact || !fields.length) return;
        const trigger = document.createElement('button');
        trigger.type = 'button';
        trigger.className = 'compact-disclosure';
        fields.forEach((field, i) => { field.id ||= id + '-' + i; });
        trigger.setAttribute('aria-controls', fields.map(field => field.id).join(' '));
        function refresh() {
            const visible = !compact.matches || open;
            for (const field of fields) field.hidden = !visible;
            trigger.hidden = !compact.matches;
            trigger.setAttribute('aria-expanded', String(visible));
            const active = id !== 'create' && fields.some(field => field.querySelector('select,input').value);
            trigger.textContent = id === 'create' ? (open ? '收起表单' : '展开表单') :
                open ? '收起筛选' : active ? '已筛选' : '更多筛选';
        }
        trigger.addEventListener('click', () => { open = !open; refresh(); });
        compact.addEventListener('change', refresh);
        container.append(trigger);
        refresh();
    }
    const create = document.querySelector('.agent-create-section');
    if (create) disclosure(create.querySelector('h2'), 'create',
        [...create.querySelectorAll('p,form')], !!document.querySelector('.admin-affiliate .alert'));
    for (const form of document.querySelectorAll('.affiliate-search')) {
        const fields = [...form.querySelectorAll(':scope > label:not(.search-keyword), :scope > .agent-choice')];
        disclosure(form.querySelector('.search-actions'), 'filter-' + form.dataset.searchScope, fields,
            fields.some(field => field.querySelector('select,input').value !== ''));
    }
    // Use a full-width editor below the row and keep the toggle in place.
    for (const detail of document.querySelectorAll('.agent-account-actions[data-account-panel]')) {
        const editor = detail.querySelector('form');
        editor.className = 'agent-editor';
        const row = detail.closest('.agent-record');
        const panelId = detail.dataset.accountPanel + '-' + row.querySelector('[data-agent-support]').dataset.agentSupport;
        editor.setAttribute('id', panelId);
        editor.dataset.editor = detail.dataset.accountPanel;
        detail.querySelector('summary').setAttribute('aria-controls', panelId);
        row.querySelector('.agent-actions').after(editor);
        editor.hidden = !detail.open;
        detail.addEventListener('toggle', () => {
            editor.hidden = !detail.open;
            if (detail.open) {
                for (const other of row.querySelectorAll('[data-account-panel][open]')) {
                    if (other !== detail) other.open = false;
                }
            } else {
                for (const input of editor.querySelectorAll('[name=confirm_code]')) input.value = '';
            }
        });
    }
    for (const scroll of document.querySelectorAll('.table-scroll')) {
        scroll.tabIndex = 0;
        scroll.setAttribute('role','region');
        scroll.setAttribute('aria-label','数据列表，可左右滚动');
    }
    for (const field of document.querySelectorAll('[data-for-change]')) {
        const select = field.closest('form').querySelector('select[name=change]');
        const input = field.querySelector('input');
        const refresh = () => {
            const active = select.value === field.dataset.forChange;
            field.hidden = !active;
            if (input) {
                input.disabled = !active;
                input.required = active && input.type !== 'checkbox';
            }
        };
        select.addEventListener('change', refresh);
        refresh();
    }
    const policy = document.querySelector('#mail-policy form');
    if (policy) {
        const select = policy.elements.namedItem('recipient');
        const email = policy.elements.namedItem('address');
        const refresh = () => {
            email.disabled = select.value !== 'custom';
            email.closest('label').hidden = email.disabled;
            email.required = !email.disabled && email.dataset.saved !== '1';
        };
        select.addEventListener('change', refresh);
        refresh();
    }
    const settings = document.querySelector('.aff-settings-form');
    if (settings) {
        const field = name => settings.elements.namedItem(name);
        const note = document.querySelector('.settings-note');
        const amount = field('minimum');
        const render = () => {
            settings.querySelector('.minimum-hint').textContent = amount.value && amount.validity.valid ?
                ' = ¥' + (Number(amount.value)/100).toFixed(2) : '';
            const hints = [];
            if (!field('enabled').checked && field('codes').checked) hints.push('手填推广码的选择将保留，重新开启推广后生效。');
            if (field('withdraw').checked && !field('payout_alipay').checked && !field('payout_wechat').checked) hints.push('未选择提现渠道，推广员无法提交新申请。');
            note.hidden = !hints.length;
            note.textContent = hints.join(' ');
        };
        settings.addEventListener('input', render);
        render();
    }
    const scope = document.querySelector('.commission-scope');
    const grid = document.querySelector('.commission-grid');
    if (grid) {
        const personal = grid.dataset.personal === '1';
        const save = grid.querySelector('[type=submit]');
        const reset = grid.querySelector('[type=reset]');
        const notice = grid.querySelector('[role=status]');
        const rows = [...grid.querySelectorAll('.commission-item')].map(el => {
            const select = el.querySelector('select'), input = el.querySelector('input');
            const initial = [...select.options].find(o => o.defaultSelected).value;
            return {el, select, input, initial, current:initial, values:{[initial]:input.defaultValue},
                site:JSON.parse(el.dataset.site), cents:Number(el.dataset.cents)};
        });
        const money = n => '¥' + (n / 100).toFixed(2);
        const describe = r => r?.invalid ? '请检查数值' : !r?.enabled ? '不返佣' :
            r.mode === 'fixed' ? money(r.value) + '/张' : r.value / 100 + '%';
        const isEditable = mode => mode === 'percent' || mode === 'fixed';
        let changed = 0;
        function draw() {
            // Resolve the default first, then each plan in the same order as xgpAffRule.
            let defaults = null;
            changed = 0;
            for (const [i, row] of rows.entries()) {
                const {el, select, input, site, cents} = row;
                const mode = select.value, editable = isEditable(mode);
                if (row.current !== mode) {
                    row.values[row.current] = input.value;
                    input.value = row.values[mode] ?? '';
                    row.current = mode;
                }
                input.hidden = input.disabled = !editable;
                input.required = editable;
                const pct = mode === 'percent';
                input.placeholder = pct ? '0–100' : '输入金额';
                const unit = el.querySelector('.commission-amount span');
                unit.hidden = !editable;
                unit.textContent = pct ? '%' : '元';
                let own = null;
                input.setCustomValidity('');
                if (editable) {
                    const m = /^(\d{1,6})(?:\.(\d{1,2}))?$/.exec(input.value.trim());
                    const value = m ? Number(m[1])*100 + Number((m[2] || '').padEnd(2,'0')) : 0;
                    const invalid = !m || (pct && value > 10000);
                    if (invalid) input.setCustomValidity(pct ? '请填写 0 到 100 的比例，最多两位小数' : '请填写 0 到 999999.99 元，最多两位小数');
                    own = {enabled:1, mode, value, invalid};
                } else if (mode === 'off') own = {enabled:0};
                if (!i) defaults = own;
                const effective = own || defaults || site;
                const source = own && i ? '单独设置' : defaults ? (personal ? '推广员默认' : '全站默认') : el.dataset.siteLabel;
                el.querySelector('.commission-source').textContent = source;
                const output = el.querySelector('output');
                output.hidden = editable;
                output.textContent = describe(effective);
                const estimate = el.querySelector('.commission-estimate');
                const earned = !effective?.enabled ? 0 : effective.mode === 'fixed' ?
                    effective.value : Math.floor((cents * effective.value + 5000) / 10000);
                estimate.querySelector('strong').textContent = !i ? describe(effective) :
                    effective?.invalid ? '—' : money(Math.min(earned, cents));
                estimate.querySelector('small').textContent = i && earned > cents ? '按实收封顶' : '';
                row.dirty = mode !== row.initial || (editable && input.value.trim() !== input.defaultValue);
                el.classList.toggle('is-edited', row.dirty);
                if (row.dirty) changed++;
            }
            notice.textContent = changed ? '已修改 ' + changed + ' 条' : '';
            reset.hidden = !changed;
            save.disabled = !changed;
        }
        grid.addEventListener('input', draw);
        grid.addEventListener('change', draw);
        grid.addEventListener('reset', () => setTimeout(draw, 0));
        // Avoid PHP input-variable truncation when the catalog is large.
        grid.addEventListener('formdata', e => {
            for (const r of rows) if (!r.dirty) {
                e.formData.delete(r.select.name);
                e.formData.delete(r.input.name);
            }
        });
        const warn = e => {
            if (changed) { e.preventDefault(); e.returnValue = ''; }
        };
        window.addEventListener('beforeunload', warn);
        grid.addEventListener('submit', () => window.removeEventListener('beforeunload',warn));
        const picker = scope.querySelector('select');
        scope.querySelector('[type=submit]').hidden = true;
        picker.addEventListener('change', () => {
            if (changed && !window.confirm('切换适用范围将放弃未保存的修改，继续吗？')) {
                picker.value = grid.elements.agent_id.value;
                return;
            }
            window.removeEventListener('beforeunload',warn);
            scope.submit();
        });
        window.addEventListener('pageshow', () => { picker.value = grid.elements.agent_id.value; draw(); });
        draw();
    }
    // Filters, the commission scope and adjustment rows use the same searchable control.
    // Keep the original select as the only named form field, including in no-script mode.
    const template = document.getElementById('agent-picker-template');
    const normalize = text => text.normalize('NFKC').trim().toLowerCase();
    const indexOption = option => ({
        option, key: normalize(option.text + ' ' + (option.dataset.login || ''))
    });
    let activeAgents = [];
    function enhanceAgentPicker(native) {
        const form = native.form;
        const isScope = native.dataset.agentPicker === 'scope';
        const isAssign = native.dataset.agentPicker === 'assign';
        const prefix = isScope ? 'scope' : native.id;
        const box = template.content.firstElementChild.cloneNode(true);
        const toggle = box.querySelector('button');
        const menu = box.querySelector('.scope-menu');
        const search = menu.querySelector('input');
        const list = menu.querySelector('[role=listbox]');
        const status = menu.querySelector('[role=status]');
        toggle.id = prefix + '-trigger';
        menu.id = prefix + '-menu';
        list.id = prefix + '-results';
        toggle.setAttribute('aria-controls', menu.id);
        search.setAttribute('aria-controls', list.id);
        list.setAttribute('aria-label', isScope ? '选择适用范围' : '选择推广员');
        const choices = isAssign ? [indexOption(native.options[0]), ...activeAgents] :
            Array.from(native.options, indexOption);
        if (native.dataset.agentPicker === 'filter' && form.dataset.searchScope === 'customers') {
            activeAgents = choices.filter(c => c.option.dataset.state === 'active');
        }
        native.after(box);
        let results = [], active = -1;
        function close(refocus = false) {
            toggle.firstElementChild.textContent = toggle.title = native.selectedOptions[0]?.text || native.options[0].text;
            toggle.setAttribute('aria-expanded', 'false');
            search.setAttribute('aria-expanded', 'false');
            search.removeAttribute('aria-activedescendant');
            menu.hidden = true;
            if (refocus) toggle.focus({preventScroll:true});
        }
        function appendPage() {
            const end = Math.min(results.length, list.children.length + 50);
            const fragment = document.createDocumentFragment();
            for (let i = list.children.length; i < end; i++) {
                const {option} = results[i];
                const item = document.createElement('div');
                item.id = prefix + '-result-' + i;
                item.dataset.index = i;
                item.setAttribute('role', 'option');
                item.setAttribute('aria-selected', String(option.value === native.value));
                item.textContent = option.text;
                if (option.dataset.login) {
                    const login = document.createElement('small');
                    login.textContent = '账号：' + option.dataset.login;
                    item.append(login);
                }
                fragment.append(item);
            }
            list.append(fragment);
        }
        function highlight(index) {
            list.children[active]?.classList.remove('is-focused');
            active = index;
            if (active < 0) {
                search.removeAttribute('aria-activedescendant');
                return;
            }
            if (index >= list.children.length) appendPage();
            const item = list.children[index];
            item.classList.add('is-focused');
            search.setAttribute('aria-activedescendant', item.id);
            item.scrollIntoView({block:'nearest'});
        }
        function filter() {
            const query = normalize(search.value);
            results = query ? choices.filter(c => c.key.includes(query)) : choices;
            list.replaceChildren();
            appendPage();
            list.scrollTop = 0;
            status.textContent = !results.length ? '未找到匹配的推广员' :
                query ? '找到 ' + results.length + ' 个匹配项' : '共 ' + (choices.length - 1) + ' 位推广员';
            highlight(query && results.length ? 0 : -1);
        }
        function positionMenu() {
            if (menu.hidden || isScope) return;
            const panel = native.closest('.admin-affiliate').getBoundingClientRect();
            const x = box.getBoundingClientRect().left;
            // A narrow filter column must not constrain the popup or push it off screen.
            const left = Math.max(panel.left + 8, Math.min(x, panel.right - 8 - menu.offsetWidth));
            menu.style.left = (left - x) + 'px';
        }
        function open() {
            menu.hidden = false;
            toggle.setAttribute('aria-expanded', 'true');
            search.setAttribute('aria-expanded', 'true');
            search.value = '';
            positionMenu();
            filter();
            search.focus();
        }
        function choose(index) {
            const choice = results[index];
            if (!choice) return;
            close(true);
            if (native.value === choice.option.value) return;
            if (isAssign && choice.option.value && !Array.from(native.options).some(o => o.value === choice.option.value)) {
                native.add(new Option(choice.option.text, choice.option.value));
            }
            native.value = choice.option.value;
            native.dispatchEvent(new Event('change', {bubbles:true}));
            close(); // The unsaved-changes guard may have restored the original scope.
        }
        if (isScope) {
            if (!grid) native.addEventListener('change', () => form.submit());
            form.addEventListener('submit', e => e.preventDefault());
            form.querySelector('[type=submit]').hidden = true;
        }
        // Never let Enter in a search box submit the parent (especially an assignment).
        form.addEventListener('submit', e => {
            if (!menu.hidden && document.activeElement === search) {
                e.preventDefault();
                e.stopImmediatePropagation();
            }
        });
        toggle.addEventListener('click', () => menu.hidden ? open() : close(true));
        toggle.addEventListener('keydown', e => {
            if (e.key === 'ArrowDown') { e.preventDefault(); open(); }
        });
        search.addEventListener('input', filter);
        search.addEventListener('keydown', e => {
            if (e.isComposing || e.keyCode === 229) return;
            if (e.key === 'Enter') { e.preventDefault(); choose(active); }
            if (e.key === 'Escape') { e.preventDefault(); close(true); }
            if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                e.preventDefault();
                if (results.length) highlight(Math.max(0, Math.min(results.length - 1,
                    active + (e.key === 'ArrowDown' ? 1 : -1))));
            }
        });
        list.addEventListener('scroll', () => {
            if (list.scrollHeight - list.scrollTop - list.clientHeight < 100 && list.children.length < results.length) appendPage();
        });
        list.addEventListener('click', e => {
            const item = e.target.closest('[role=option]');
            if (item) choose(Number(item.dataset.index));
        });
        function dismiss(e) {
            if (!menu.hidden && !box.contains(e.target)) close();
        }
        document.addEventListener('pointerdown', dismiss);
        document.addEventListener('focusin', dismiss);
        window.addEventListener('resize', positionMenu);
        window.addEventListener('pageshow', () => close());
        close();
        native.hidden = true;
        native.parentElement.querySelector('label').htmlFor = toggle.id;
        box.hidden = false;
        if (isAssign && form.hidden) {
            form.hidden = false;
            form.previousElementSibling.hidden = true;
        }
    }
    if (template) {
        for (const field of document.querySelectorAll('.admin-affiliate select[data-agent-picker]')) {
            enhanceAgentPicker(field);
        }
    }
    for (const form of document.querySelectorAll('.admin-affiliate form[method=post],.withdraw-history form')) {
        form.addEventListener('submit', event => {
            const action = form.querySelector('[name=action]')?.value;
            const change = form.querySelector('select[name=change]')?.value;
            const prompt = {
                remove_rule:'确认删除此规则？后续订单将按其他适用规则计佣。',
                adjust:'确认调整客户归属？更改仅对后续订单生效。',
                refund:'确认已向买家实际退款？这里只登记退款并冲减佣金。',
                cancel:'撤销本次提现申请并释放冻结金额？',
                revoke_invite:'确认撤销这份邀请？链接将立即失效。',
                change_agent_email:'确认更换推广员邮箱？后续通知和自购返佣判断将使用新邮箱。',
                purge_agent:'确认彻底删除该推广员并释放登录账号和推广码？此操作无法撤销。'
            }[action] || (change === 'deleted' ? '确认归档？该推广员将不能登录或恢复，账号与推广码仍会保留。如需临时暂停，请选择停用。' :
                change === 'reset' ? '确认向登记邮箱发送一次性设置密码链接？之前的链接将立即失效，原密码在设置成功前保持有效。' :
                change === 'pay' ? '确认已经实际打款，且流水号和金额无误？' : '');
            if (prompt && !window.confirm(prompt)) event.preventDefault();
        });
    }
    const recordToggles=new Map();
    for(const button of document.querySelectorAll('[data-record-toggle]')){
        const panel=document.getElementById(button.dataset.recordToggle);
        const row=button.closest('tr');
        if(!panel||!row)continue;
        const detailRow=document.createElement('tr');
        detailRow.className='record-detail-row';detailRow.hidden=true;
        const cell=document.createElement('td');cell.colSpan=row.cells.length;
        panel.hidden=false;cell.append(panel);detailRow.append(cell);row.after(detailRow);
        const scroll=button.closest('.table-scroll');
        let previousLeft=0;
        if (scroll && window.ResizeObserver) {
            const resize = new ResizeObserver(() => {
                if (!detailRow.hidden) panel.style.width = Math.max(0,scroll.clientWidth-2)+'px';
            });
            resize.observe(scroll);
        }
        const setOpen=open=>{
            detailRow.hidden=!open;
            button.setAttribute('aria-expanded',String(open));button.textContent=open?'收起':'展开';
            if(scroll){if(open){previousLeft=scroll.scrollLeft;panel.style.width=Math.max(0,scroll.clientWidth-2)+'px';scroll.scrollLeft=0;}else scroll.scrollLeft=previousLeft;}
        };
        button.addEventListener('click',()=>setOpen(detailRow.hidden));
        const close=document.createElement('button');close.type='button';close.className='record-close';close.textContent='收起详情';
        close.addEventListener('click',()=>{setOpen(false);button.focus({preventScroll:true});});panel.prepend(close);
        recordToggles.set(panel.id,()=>setOpen(true));
        for(const form of panel.querySelectorAll('form'))form.addEventListener('submit',()=>{
            try {sessionStorage.setItem('xgp-aff-record-position',JSON.stringify({panel:panel.id,y:window.scrollY,tab:new URLSearchParams(location.search).get('tab')}));}catch{}
        });
    }
    if(recordToggles.size)try {
        const saved=JSON.parse(sessionStorage.getItem('xgp-aff-record-position')||'null');
        sessionStorage.removeItem('xgp-aff-record-position');
        if(saved&&saved.tab===new URLSearchParams(location.search).get('tab'))requestAnimationFrame(()=>{
            recordToggles.get(saved.panel)?.();
            if(Number.isFinite(saved.y))window.scrollTo(0,Math.max(0,saved.y));
        });
    }catch{}
    for(const form of document.querySelectorAll('[data-agent-support]')){
        const button=form.querySelector('button');
        const panel=document.getElementById('agent-support-'+form.dataset.agentSupport);
        if(!button||!panel)continue;
        button.setAttribute?.('aria-controls', panel.id);
        button.setAttribute?.('aria-expanded', String(!panel.hidden));
        let originalY=window.scrollY,requestVersion=0,controller;
        const close=()=>{
            requestVersion++;controller?.abort();panel.hidden=true;
            button.setAttribute?.('aria-expanded','false');
            button.disabled=false;button.textContent='查看售后明细';
            window.scrollTo(0,originalY);button.focus({preventScroll:true});
        };
        const load=async page=>{
            const version=++requestVersion;controller?.abort();const requestController=new AbortController();controller=requestController;
            button.setAttribute?.('aria-expanded','true');
            button.disabled=true;button.textContent='正在读取…';panel.hidden=false;
            panel.innerHTML='<div class="support-heading"><h3>售后订单明细</h3><button type="button" class="support-close" data-support-close>收起并返回</button></div><p>正在读取售后明细…</p>';
            const timeout=setTimeout(()=>requestController.abort(),15000);
            try {
                const body=new URLSearchParams(new FormData(form));body.set('format','json');body.set('details_page',String(page));
                const response=await fetch(new URL(form.getAttribute('action')||location.href,location.href),{method:'POST',body,credentials:'same-origin',cache:'no-store',redirect:'error',headers:{Accept:'application/json'},signal:requestController.signal});
                const result=await response.json();
                if(!response.ok||result.error||typeof result.html!=='string')throw new Error(result.error||'明细读取失败，请刷新后台重试。');
                if(version===requestVersion&&!panel.hidden)panel.innerHTML=result.html;
            }catch(error){
                if(version!==requestVersion||panel.hidden)return;
                const message=document.createElement('p');message.className='support-error';
                message.textContent=error.name==='AbortError'?'读取超时，请重试。':error instanceof TypeError||error instanceof SyntaxError?'连接中断或登录已失效，请刷新后台重试。':error.message;
                const retry=document.createElement('button');retry.type='button';retry.dataset.supportPage=String(page);retry.textContent='重试读取';
                panel.replaceChildren();
                const back=document.createElement('button');back.type='button';back.dataset.supportClose='';back.className='support-close';back.textContent='收起并返回';
                panel.append(back,message,retry);
            }finally {
                clearTimeout(timeout);
                if(version===requestVersion){button.disabled=false;button.textContent=panel.hidden?'查看售后明细':'收起售后明细';}
            }
        };
        form.addEventListener('submit',event=>{
            event.preventDefault();
            if(!panel.hidden){close();return;}
            originalY=window.scrollY;load(1);
        });
        panel.addEventListener('click',event=>{
            const closeButton=event.target.closest('[data-support-close]');
            if(closeButton){close();return;}
            const pager=event.target.closest('[data-support-page]');
            if(pager&&!pager.disabled)load(Math.max(1,Number(pager.dataset.supportPage)||1));
        });
    }
    const channel=document.getElementById('payout-channel');
    const receipt=document.getElementById('payout-receipt');
    const preview=document.getElementById('receipt-preview');
    const feedback=document.getElementById('receipt-feedback');
    let receiptUrl='';
    const clearPreview=()=>{
        if(receiptUrl)URL.revokeObjectURL(receiptUrl);
        receiptUrl='';
        if(preview){preview.hidden=true;preview.removeAttribute('src');}
        if(feedback)feedback.textContent='';
        receipt?.setCustomValidity('');
    };
    const syncChannel=()=>{
        for(const block of document.querySelectorAll('[data-payout-channel]')){
            const active=block.dataset.payoutChannel===channel.value;
            block.hidden=!active;
            for(const input of block.querySelectorAll('input'))input.disabled=channel.disabled||!active;
        }
        if(channel.value!=='wechat'){
            if(receipt)receipt.value='';
            clearPreview();
        }
    };
    if(channel){channel.addEventListener('change',syncChannel);syncChannel();}
    receipt?.addEventListener('change',()=>{
        clearPreview();
        const file=receipt.files?.[0];
        if(!file)return;
        if(!['image/png','image/jpeg'].includes(file.type)||file.size>2097152){
            receipt.value='';
            if(feedback)feedback.textContent='请上传小于 2 MB 的 PNG 或 JPEG 收款码图片。';
            return;
        }
        receiptUrl=URL.createObjectURL(file);
        preview.src=receiptUrl;preview.hidden=false;
        if(feedback)feedback.textContent='已选择收款码。提交时还会校验实际格式与尺寸，并重新编码。';
    });
    window.addEventListener('pagehide',clearPreview);
})();
