// Keep email/OTP requests independent from the UDID download and claim forms.
(() => {
    'use strict';
    const byId = id => document.getElementById(id);
    const form = byId('claim-mail'), claim = byId('claim-form');
    if (!form || !claim) return;
    const {email, code} = form.elements;
    const {buyer, csrf} = claim.elements;
    const send = byId('claim-send'), change = byId('claim-switch'), submit = byId('claim-submit');
    const status = form.querySelector('.mail-status'), intro = status.textContent;
    let busy = false, requested = '', cooldown = 0, timer;
    function feedback(text, bad = false) {
        status.textContent = text;
        status.classList.toggle('bad',bad);
    }
    function refresh() {
        const wait = Math.ceil((cooldown-Date.now())/1000);
        for (const control of form.elements) control.disabled = busy;
        send.disabled = busy || wait > 0;
        send.textContent = wait > 0 ? wait+' 秒后重发' : '发送验证码';
        submit.disabled = busy || !buyer.value;
        if (wait <= 0) clearInterval(timer);
    }
    async function request(action, fields = {}) {
        if (busy) return;
        busy = true;
        refresh();
        feedback(action==='mail_send' ? '正在发送验证码…' : action==='mail_verify' ? '正在验证…' : '正在切换邮箱…');
        try {
            const response = await fetch(form.action,{
                method:'POST', cache:'no-store', credentials:'same-origin', redirect:'error',
                body:new URLSearchParams({action,csrf:csrf.value,buyer:buyer.value,...fields})
            });
            const data = await response.json();
            if (!response.ok || data.error) {
                feedback(data.error || '请求未完成，请刷新后重试。',true);
                return;
            }
            if (action==='mail_send') {
                requested = fields.email;
                cooldown = Date.now()+60000;
                clearInterval(timer);
                timer = setInterval(refresh,1000);
                byId('claim-code').hidden = false;
                feedback('验证码已发送，5 分钟内有效。');
            } else {
                requested = email.value = '';
                cooldown = 0;
                buyer.value = data.email || '';
                byId('claim-confirmed').querySelector('strong').textContent = buyer.value;
                byId('claim-confirmed').hidden = !buyer.value;
                byId('claim-mail-inputs').hidden = !!buyer.value;
                byId('claim-code').hidden = true;
                feedback(intro);
            }
            code.value = '';
            queueMicrotask(()=> (buyer.value ? byId('batchSelect') : requested ? code : email).focus());
        } catch {
            feedback('连接中断，请刷新后再试。',true);
        } finally {
            busy = false;
            refresh();
        }
    }
    send.addEventListener('click',()=>{
        if (email.reportValidity()) request('mail_send',{email:email.value.trim()});
    });
    email.addEventListener('input',()=>{
        if (requested && requested!==email.value.trim()) {
            code.value = '';
            feedback('邮箱已修改，请向新邮箱发送验证码。');
        }
    });
    form.addEventListener('submit',event=>{
        event.preventDefault();
        if (busy || buyer.value) return;
        if (!requested || requested!==email.value.trim()) return send.click();
        if (!/^[0-9]{6}$/.test(code.value)) {
            feedback('请输入 6 位邮箱验证码。',true);
            code.focus();
            return;
        }
        const value = code.value;
        code.value = '';
        request('mail_verify',{email:requested,code:value});
    });
    change.addEventListener('click',()=>request('mail_logout'));
    claim.addEventListener('submit',event=>{
        if (busy || !buyer.value) event.preventDefault();
        else submit.disabled = true;
    });
    window.addEventListener('pageshow',refresh);
    refresh();
})();
