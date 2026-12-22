(() => {
    'use strict';
    // Both forms share the PHP session. Never place the email or OTP into
    // URLs, Web Storage, saved UDID fields or payment memos.
    window.xgpBuyMail = ({call, explain, onChange, isBusy}) => {
        const $ = id => document.getElementById(id);
        const template = $('mail-template');
        const order = $('mail-checkout'), lookup = $('mail-lookup');
        const forms = [order,lookup].filter(Boolean);
        const ready = template.dataset.ready==='1';
        let email = template.dataset.email;
        let rebind = template.dataset.rebind==='1';
        let working=false, requested='', cooldown=0, tick;
        template.removeAttribute('data-email');
        const feedback = (form, text, error=false) => {
            const node=form.querySelector('.mail-feedback');
            node.classList.toggle('bad',error);
            node.textContent=text;
        };
        const focus = form => {
            const code=form.querySelector('.mail-code');
            (code.hidden?form.elements.email:form.elements.code).focus();
        };
        function refresh() {
            const left=Math.ceil((cooldown-Date.now())/1000);
            for (const form of forms) {
                const cancel=form.querySelector('.mail-rebind-cancel');
                if(cancel){cancel.hidden=!rebind;cancel.disabled=working;}
                const send=form.querySelector('.send-code');
                send.disabled=!ready || working || left>0;
                send.textContent=left>0?left+' 秒后重发':'发送验证码';
                form.querySelector('.mail-switch').disabled=working;
                form.querySelector('[type=submit]').disabled=working || !ready;
                form.elements.email.disabled=working || !ready;
                form.elements.code.disabled=working || !ready;
            }
            if (left<=0) clearInterval(tick);
        }
        function render() {
            for (const form of forms) {
                form.querySelector('.mail-inputs').hidden=!!email || !ready;
                form.querySelector('.mail-confirmed').hidden=!email;
                form.querySelector('.mail-confirmed strong').textContent=email;
                form.querySelector('.mail-code').hidden=!requested;
                form.elements.code.value='';
                form.elements.email.value=requested;
                feedback(form,rebind?'正在改绑客户邮箱，请在 10 分钟内验证新邮箱。':!email && !ready?'暂时无法发送验证码，请联系站长。':'',!ready);
            }
            refresh();
        }
        function identify(data) {
            email=data.email || '';
            rebind=!!data.rebind;
            requested='';
            if (!email) cooldown=0;
            render();
            onChange();
            if ($('error')) $('error').textContent='';
        }
        async function request(form,action,params,wait,done) {
            if (working || isBusy()) return;
            working=true;
            refresh();
            feedback(form,wait);
            try {
                const result=await call(action,params);
                done(result);
            } catch (err) {
                feedback(form,err instanceof TypeError || err instanceof SyntaxError?'连接中断，请检查网络后重试。':explain(err),true);
            } finally {
                working=false;
                refresh();
            }
        }
        function send(form) {
            if (!form.elements.email.reportValidity()) return;
            const address=form.elements.email.value.trim();
            request(form,'mail_send',{email:address},'正在发送验证码…',()=>{
                requested=address;
                cooldown=Date.now()+60000;
                clearInterval(tick);
                tick=setInterval(refresh,1000);
                for (const view of forms) {
                    view.elements.email.value=requested;
                    view.querySelector('.mail-code').hidden=false;
                    view.elements.code.value='';
                    feedback(view,'验证码已发送，5 分钟内有效。');
                }
                queueMicrotask(()=>focus(form));
            });
        }
        for (const form of forms) {
            // Discard the retired control if this script loads in an older page.
            form.querySelector('.mail-sub')?.remove();
            form.querySelector('.mail-controls').append(template.content.cloneNode(true));
            const cancel=document.createElement('button');
            cancel.type='button';cancel.className='mail-rebind-cancel';cancel.textContent='取消客户邮箱改绑';cancel.hidden=!rebind;
            cancel.onclick=()=>request(form,'mail_logout',{},'正在取消改绑…',identify);
            form.querySelector('.mail-inputs').append(cancel);
            form.querySelector('.send-code').onclick=()=>send(form);
            form.elements.email.addEventListener('keydown',event=>{
                if (event.key==='Enter' && !event.isComposing) {
                    event.preventDefault();
                    form.querySelector('.send-code').click();
                }
            });
            form.elements.email.oninput=()=>{
                if (requested && requested!==form.elements.email.value.trim()) {
                    form.elements.code.value='';
                    feedback(form,'邮箱已修改，请向新邮箱发送验证码。');
                }
            };
            form.onsubmit=event=>{
                event.preventDefault();
                if (email || !ready) return;
                const address=form.elements.email.value.trim();
                if (!requested || requested!==address) {
                    form.querySelector('.send-code').click();
                    return;
                }
                const code=form.elements.code.value.trim();
                if (!/^[0-9]{6}$/.test(code)) {
                    feedback(form,'请输入 6 位邮箱验证码。',true);
                    focus(form);
                    return;
                }
                form.elements.code.value='';
                request(form,'mail_verify',{email:address,code},'正在验证…', identify);
            };
            form.querySelector('.mail-rebind')?.addEventListener('click',()=>{
                request(form,'affiliate_email_begin',{},'正在准备改绑…',result=>{identify(result);queueMicrotask(()=>focus(form));});
            });
            form.querySelector('.mail-switch').onclick=()=>{
                request(form,'mail_logout',{},'正在切换邮箱…',result=>{
                    identify(result);
                    queueMicrotask(()=>focus(form));
                });
            };
        }
        render();
        return {
            get verified(){return !!email;},
            get buyer(){return email;},
            route(method) { if (order) order.hidden=method.dataset.verify!=='1'; },
            reset() {
                identify({});
                for (const form of forms) feedback(form,'请重新验证邮箱。',true);
            },
            allow() {
                if (!order || order.hidden) return false;
                if (!ready || !email || working) {
                    feedback(order,working?'请等待当前操作完成。':ready?'请先验证收件邮箱。':'暂时无法发送验证码，请联系站长。',true);
                    if (ready && !working) focus(order);
                    return false;
                }
                return true;
            },
            // Cached buy.js v108 still calls this before creating an order.
            subscribe(){return '0';}
        };
    };
})();
