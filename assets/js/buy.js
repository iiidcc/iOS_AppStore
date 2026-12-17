(() => {
    'use strict';
    const $ = id => document.getElementById(id);
    const liveTest = document.body.dataset.liveTest==='1';
    const routeLabel = {alipay:'当面付',balance:'免挂 · 余额',bill:'免挂 · 账单',hybrid:'免挂 · 余额 + 账单'};
    const checkout = $('checkout'), lookup = $('lookup'), create = $('create');
    const liveNote = liveTest && $('live-price-note');
    const choice = () => document.querySelector('input[name="plan"]:checked');
    const methods = [...document.querySelectorAll('input[name=pay_method]')];
    const payment = () => methods.find(input=>input.checked || input.type==='hidden');
    const udid = () => $('xgp-device-id')?.value.trim() || '';
    let current, until, clock, timer, wakeCheck, revision = 0, busy = false, draft;
    const isTransfer = order => ['balance','bill','hybrid'].includes(order.route);
    const needsMarker = order => (order.route==='bill' || order.route==='hybrid') && order.needs_marker!==false;
    const numericOrderId = memo => typeof memo==='string' && /^[1-9][0-9]{7,9}$/.test(memo);
    const canDisplayQr = order => order.status==='pending' && typeof order.qr==='string' && !!order.qr &&
        (!isTransfer(order) || (order.ready && (!needsMarker(order) || !!order.marker)));
    const stateLabels = {paid:'已支付',expired:'已超时',pending:'待付款',review:'待核对',cancelled:'已取消'};
    const validUdid = s => !s || /^(?:[\da-f]{8}-[\da-f]{16}|[\da-f]{40})$/i.test(s);
    const call = async (action, fields={}) => {
        const response = await fetch(liveTest ? 'buy.php?live_test=1' : 'buy.php', {
            method:'POST',cache:'no-store',credentials:'same-origin',redirect:'error',
            body:new URLSearchParams({...fields, action, csrf:document.body.dataset.csrf})
        });
        const body = await response.json();
        if (!response.ok || body.error) {
            const err = new Error(body.error || '请求未完成，请稍后重试。');
            err.reprice = liveTest && response.status===409 && body.reprice===true;
            throw err;
        }
        return body;
    };
    const explain = err => err instanceof TypeError || err instanceof SyntaxError ? '连接中断，请先查询订单再决定是否重试。' : err.message;
    // Only the public number belongs in the history entry. Reopening still
    // requires a valid server session or the protected browser cookie.
    function rememberOpen(number) {
        try {
            const state={...history.state};
            if (number) state.xgpCheckout=number;
            else delete state.xgpCheckout;
            history.replaceState(state,'');
        } catch { /* The server-side order list is always available. */ }
    }
    function syncPlan() {
        const pick = choice();
        if (!pick) return;
        $('amount').textContent = pick.dataset.price;
        $('chosen-name').textContent = pick.dataset.name;
        $('chosen-term').textContent = pick.dataset.term;
        $('error').textContent = '';
        draft = null;
        if (!liveTest) try { sessionStorage.setItem('xgp.plan', pick.value); } catch {}
    }
    for (const input of document.querySelectorAll('input[name=plan]')) {
        input.addEventListener('change', syncPlan);
        try { if (input.value===sessionStorage.getItem('xgp.plan')) input.checked = true; } catch {}
    }
    syncPlan();
    // A preview never reserves an amount or creates an order. Only the click
    // handler submits the quote which was actually shown to the administrator.
    let offerTimer, offerExpiry=0, offerVersion=0;
    function stopPreview() {
        clearTimeout(offerTimer);
        offerVersion++;
    }
    function showOffer({amount,quote,wait}) {
        stopPreview();
        const plan=choice();
        const ready=/^0\.(?:0[1-9]|10)$/.test(amount) && !!quote;
        plan.dataset.price=ready ? amount : '';
        plan.dataset.quote=ready ? quote : '';
        $('amount').textContent=ready ? amount : '—';
        create.disabled=!ready;
        payment().dataset.button=$('create-label').textContent=ready ? '生成 ¥'+amount+' 付款码' : '暂无可用金额';
        offerExpiry=wait>0 ? Date.now()+wait*1000 : 0;
        const tick=()=>{
            const seconds=Math.ceil((offerExpiry-Date.now())/1000);
            if (offerExpiry && seconds<=0) { preview();return; }
            liveNote.textContent=ready ? '请确认本次实付 ¥'+amount+'，再生成付款码。' :
                '该收款账户的测试金额均已占用。'+(offerExpiry ? seconds+' 秒后自动刷新。' : '请稍后刷新页面。');
            if (offerExpiry) offerTimer=setTimeout(tick,ready ? seconds*1000 : 1000);
        };
        tick();
    }
    async function preview() {
        if (!liveNote || checkout.open || lookup.open || document.hidden || payment().disabled) return;
        stopPreview();
        const version=offerVersion;
        create.disabled=true;
        $('amount').textContent='—';
        $('create-label').textContent='正在更新金额…';
        liveNote.textContent='';
        try {
            const {offers}=await call('preview');
            if (version!==offerVersion) return;
            if (!offers || Object.keys(offers).length!==methods.length ||
                methods.some(input=>offers[input.value]?.policy!==input.dataset.policy)) {
                throw new Error('支付设置已变更，请刷新页面后再试。');
            }
            showOffer(offers[payment().value]);
        } catch (err) {
            if (version!==offerVersion) return;
            $('create-label').textContent='暂时无法生成付款码';
            liveNote.textContent=err instanceof TypeError || err instanceof SyntaxError ?
                '暂时无法获取测试金额，请检查网络后刷新页面。' : err.message;
        }
    }
    function syncMethod(event) {
        const pick = payment();
        if (!pick) return;
        $('amount-label').textContent = pick.dataset.label;
        $('create-label').textContent = pick.dataset.button;
        $('pay-assure').textContent = pick.dataset.assure;
        for (const rules of $('pay-rules').children) rules.hidden = rules.dataset.rules!==pick.value;
        $('error').textContent = '';
        draft = null;
        if (liveNote) {
            if (event) preview();
            else showOffer({amount:pick.dataset.liveAmount,quote:pick.dataset.liveQuote,wait:pick.dataset.liveWait});
        }
    }
    for (const input of methods) input.addEventListener('change',syncMethod);
    syncMethod();
    async function copy(text, msg) {
        const rev=revision;
        try { await navigator.clipboard.writeText(text); if (rev===revision) $('feedback').textContent = msg; }
        catch { if (rev===revision) window.prompt('长按或全选复制',text); }
    }
    function renderQr(text, prefilled) {
        const qr = qrcode(0, 'M');
        qr.addData(text);
        qr.make();
        const canvas = $('qr'), unit = 9, n = qr.getModuleCount();
        canvas.width = canvas.height = (n+8)*unit;
        // Encoded Chinese makes these links longer. Avoid fractional modules
        // when the mobile layout scales the high-resolution download canvas.
        const side=(n+8)*3;
        canvas.style.width=prefilled ? 'min('+side+'px,100%)' : '';
        $('qrbox').style.width=prefilled ? 'min('+(side+12)+'px,100%)' : '';
        const ctx = canvas.getContext('2d');
        ctx.fillStyle = 'white';
        ctx.fillRect(0,0,canvas.width,canvas.height);
        ctx.fillStyle = '#081f2f';
        for (let y=0;y<n;y++) for (let x=0;x<n;x++)
            if (qr.isDark(y,x)) ctx.fillRect((x+4)*unit,(y+4)*unit,unit,unit);
        $('save').href = canvas.toDataURL('image/png');
    }
    // New orders contain the direct scan destination. Unwrap only our two
    // previously generated forms for in-flight orders, without rewriting them.
    function transferLink(order) {
        const prefix='alipays://platformapi/startapp?appId=20000067&url=';
        if (!isTransfer(order) || order.sandbox || !canDisplayQr(order)) return '';
        try {
            const legacy=order.qr.startsWith(prefix);
            let target=legacy ? decodeURIComponent(order.qr.slice(prefix.length)) : order.qr;
            if (legacy && prefix+encodeURIComponent(target)!==order.qr) return '';
            if (/[\r\n]/.test(target)) return '';
            // Validate the frozen memo even when reconciliation uses only the amount.
            // Keep the original QR bytes: personal uses RFC 3986; scan uses PHP JSON.
            const prefill=order.prefill_memo ?? '';
            if (prefill!=='') {
                if (legacy || typeof prefill!=='string' || typeof order.live_test!=='boolean') return '';
                const oldMemo = order.live_test ? /^实付测试\d{12}$/ : /^软件源授权\d{12}$/;
                if (!numericOrderId(prefill) && !oldMemo.test(prefill)) return '';
            }
            const personal=/^https:\/\/ds\.alipay\.com\/\?from=pc&appId=20000116&actionType=toAccount&goBack=NO&amount=(\d{1,6}\.\d{2})&userId=\d{16}&memo=([A-Z0-9%]+)$/.exec(target);
            let amount, encoded, expected;
            if (personal) {
                [,amount,encoded]=personal;
                expected=encodeURIComponent(prefill);
            } else {
                const scanBase='https://ds.alipay.com/?from=pc&appId=20000123&actionType=scan&biz_data=';
                if (!target.startsWith(scanBase)) return '';
                const raw=target.slice(scanBase.length);
                const json=legacy ? decodeURIComponent(raw) : raw;
                if (legacy && encodeURIComponent(json)!==raw) return '';
                const scan=/^\{"s":"money","u":"\d{16}","a":"(\d{1,6}\.\d{2})","m":"([a-zA-Z0-9\\]+)"\}$/.exec(json);
                if (!scan) return '';
                [,amount,encoded]=scan;
                expected=prefill.replace(/[\u4e00-\u9fff]/g,c=>'\\u'+c.charCodeAt(0).toString(16));
                target=scanBase+json;
            }
            if (prefill ? encoded!==expected : !/^I[ASMD][A-F0-9]{10}$/.test(encoded)) return '';
            const memo=prefill || encoded;
            return amount===order.amount && (!needsMarker(order) || memo===order.marker) ? target : '';
        } catch { return ''; }
    }
    $('open-alipay').addEventListener('click',event=>{
        // Let a real user tap follow the HTTPS link. Never launch from a poll.
        const link=checkout.open && current && transferLink(current);
        if (!link || link!==event.currentTarget.getAttribute('href')) event.preventDefault();
        if (link && Date.now()>=until) { event.preventDefault();count(); }
    });
    function clearQr() {
        $('pay-code').hidden = true;
        $('open-alipay').hidden=true;
        $('open-alipay').removeAttribute('href');
        $('qr').width = 1;
        $('save').removeAttribute('href');
        $('marker-row').hidden=true;
        $('marker-row').replaceChildren();
        $('instructions').textContent = $('exact').textContent = '';
    }
    function count() {
        const t = Math.max(0,Math.ceil((until-Date.now())/1000));
        if (!t) {
            show({...current,status:'expired',remaining:0,qr:'',marker:'',notice:''});
            // The server might have issued a card while this page was hidden.
            // Read only the result; never extend the deadline or reopen the QR.
            query('poll',false);
            return;
        }
        $('time').textContent = '付款剩余 '+[Math.floor(t/60),t%60].map(n=>String(n).padStart(2,'0')).join(':');
    }
    function historyRow(order) {
        const button = document.createElement('button');
        button.type = 'button';
        button.dataset.number = order.number;
        button.dataset.status = order.status;
        const name = document.createElement('span'), extra = document.createElement('small'), state = document.createElement('span');
        const action = document.createElement('small');
        name.textContent = (order.live_test ? routeLabel[order.route] : order.name)+' · ¥'+order.amount+(order.sandbox?' · 沙箱':'');
        extra.textContent = order.created+' · 尾号 '+order.number.slice(-6);
        name.append(extra);
        state.textContent = stateLabels[order.status] || '待查询';
        action.textContent = (order.status==='paid' && !order.sandbox && !order.live_test ? '查看卡密' :
            order.status==='pending' ? '继续付款' : '查看详情')+' →';
        state.append(action);
        button.append(name,state);
        return button;
    }
    let listVersion=0, listTimer, listSnapshot='';
    function stopHistory() {
        ++listVersion;
        clearTimeout(listTimer);
    }
    async function loadHistory() {
        if (!lookup.open || document.hidden) return;
        stopHistory();
        const pending=listVersion;
        $('history-refresh').disabled=true;
        if (!listSnapshot) $('history-info').textContent='正在查询…';
        try {
            const {items}=await call('history');
            if (pending!==listVersion || !lookup.open) return;
            const snapshot=JSON.stringify(items);
            if (listSnapshot!==snapshot) {
                $('history').replaceChildren(...items.map(historyRow));
                listSnapshot=snapshot;
            }
            $('history-info').textContent=items.length?'':'此浏览器暂无订单。';
            $('history-clear').hidden=!items.length;
            // List refresh reads local status only, never calls the gateway.
            if (items.some(item=>item.status==='pending')) listTimer=setTimeout(loadHistory,4000);
        } catch(err) {
            if (pending===listVersion) $('history-info').textContent=explain(err);
        } finally {
            if (pending===listVersion) $('history-refresh').disabled=false;
        }
    }
    function openHistory() {
        $('recover-error').textContent='';
        lookup.showModal();
        lookup.scrollTop=0;
        loadHistory();
    }
    $('history-refresh').addEventListener('click',loadHistory);
    $('history-clear').addEventListener('click',async()=>{
        if (busy || !window.confirm(liveTest ? '清除本次会话的测试记录？后台订单仍会保留。' :
            '清除本机订单记录？不会取消订单或删除卡密。清除后需使用完整查询凭证找回，请确认已保存。')) return;
        busy=true;
        stopHistory();
        $('history-clear').disabled=$('history-refresh').disabled=true;
        try {
            await call('forget');
            rememberOpen(null);
            $('history').replaceChildren();
            $('history-clear').hidden=true;
            $('receipt').value='';
            $('recover-error').textContent='';
            $('history-info').textContent='本机记录已清除，订单仍可凭证找回。';
            listSnapshot='';
        } catch(err) { $('history-info').textContent=explain(err); }
        finally {
            busy=false;
            $('history-clear').disabled=$('history-refresh').disabled=false;
        }
    });
    lookup.addEventListener('close',()=>{
        stopHistory();
        $('history').replaceChildren();
        $('receipt').value='';
        $('history-clear').hidden=true;
        listSnapshot='';
        if (liveNote) preview();
    });
    function paymentNote(order) {
        if (order.live_test && ['cancelled','review','expired'].includes(order.status)) {
            return '请勿继续付款。如已支付，请到后台「订单管理」核对结果。';
        }
        if (order.status==='cancelled') return '本单已停止自动核对，请勿再转账。如已付款，请凭订单编号联系站长。';
        if (order.status==='review') return '这笔转账未能自动确认，需要站长核对。请勿重复付款，请保存查询凭证，凭订单编号联系站长。';
        if (order.status==='expired') return '付款时间已结束，请勿再扫码或转账。已付款但未收到卡密？请保存查询凭证，凭订单编号联系站长。';
        if (order.status!=='pending') return '';
        if (isTransfer(order) && !canDisplayQr(order)) return '正在准备收款信息，请先不要付款。系统会自动重试。';
        if (!order.qr) return '暂未获得付款码。如已付款，请先查单，不要重复支付。';
        if (!isTransfer(order)) return '';
        if (order.live_test) return order.background ? '关闭页面后仍会核对，可在后台查看结果。' : '请保留此页并在付款后查询结果。';
        const rule = needsMarker(order) ? '金额和备注码匹配后自动发卡。' : '到账金额唯一匹配后自动发卡。';
        return order.background
            ? rule+'关页后仍会核对，可从「我的订单」查看卡密。请勿重复付款。'
            : rule+'暂未确认后台监控在线，付款后请返回此页查询。请勿重复付款。';
    }
    // A recovered order can use a different route from the current storefront.
    // Only the frozen order determines whether buyers have to enter a memo.
    function renderMarker(order) {
        const info=document.createElement('div'), title=document.createElement('span');
        const badge=document.createElement('em'), code=document.createElement('code');
        badge.textContent='必填';
        const label=numericOrderId(order.prefill_memo) ? '转账备注（订单 ID）' : order.prefill_memo ? '转账备注 ' : '转账备注码 ';
        title.append(label,badge);
        code.id='marker';
        code.textContent=order.marker;
        info.append(title,code);
        const button=document.createElement('button');
        button.type='button';
        button.id='copy-marker';
        button.className='soft';
        button.textContent='复制备注';
        button.addEventListener('click',()=>copy(order.marker,'已复制完整转账备注。'));
        $('marker-row').replaceChildren(info,button);
        $('marker-row').hidden=false;
    }
    function renderPayment(order) {
        const transfer = isTransfer(order);
        const link = transferLink(order);
        const fixed=transfer && !order.prefill_memo && /^https:\/\/qr\.alipay\.com\/[A-Za-z0-9_-]{5,256}\/?$/.test(order.qr);
        if (transfer ? !link && !fixed : !order.qr.startsWith('https://')) {
            $('feedback').textContent='无法核对付款链接，请勿转账。请联系站长确认收款信息。';
            return;
        }
        $('transfer-info').hidden = !transfer;
        if (transfer) {
            $('exact').textContent = order.amount;
            $('adjustment').textContent = order.live_test ? '本次实付测试 · 不发卡' :
                order.discount && order.discount!=='0.00' ? '原价 ¥'+order.base+' − 同额减价 ¥'+order.discount :
                order.extra==='0.00' ? '本单按套餐原价支付' : '原价 ¥'+order.base+' ＋ 同额加价 ¥'+order.extra;
            if (needsMarker(order)) renderMarker(order);
        }
        if (link) $('open-alipay').setAttribute('href',link);
        $('open-alipay').hidden=!link;
        $('instructions').classList.toggle('exact-payment',transfer && !needsMarker(order));
        if (fixed) {
            $('pay-title').textContent='支付宝收款码支付';
            $('instructions').textContent='用支付宝扫码，核对收款人后手动输入 ¥'+order.amount+'，一次付清。' +
                (needsMarker(order) ? '备注只填上方备注码。' : '无需填写备注，请勿凑整或分笔。');
        } else if (link) {
            const memoTip=numericOrderId(order.prefill_memo) ? '请核对转账备注，必须与上方的纯数字订单 ID 完全一致。' :
                order.prefill_memo ? '请核对完整备注，包括中文和后面的 12 位数字。' : '请确认金额和备注码均与上方一致。';
            $('instructions').textContent='请核对收款人和实付金额。部分版本不支持预填，' +
                (needsMarker(order) ? memoTip : '请按上方金额一次付清，无需手填备注。');
        } else {
            $('instructions').textContent='使用支付宝扫一扫，或保存二维码后在相册中识别。';
        }
        try {
            renderQr(link || order.qr,order.prefill_memo);
            $('pay-code').hidden = false;
        } catch {
            clearQr();
            $('feedback').textContent='无法显示付款码，请重新打开订单。';
        }
    }
    function stopWatching() {
        revision++;
        clearInterval(clock);
        clearTimeout(timer);
        wakeCheck=undefined;
    }
    function monitor(order) {
        const transfer = isTransfer(order);
        // Poll the site's order record independently of gateway checks. Keep
        // the original F2F fallback (5 x 3.2s) and frozen transfer interval.
        const interval = transfer ? Math.max(1,Number(order.interval)||10)*1000 : 16000;
        const rev = revision;
        let nextRefresh = Date.now()+interval, running = false;
        const fallback = () => !transfer || !order.background;
        const schedule = (delay=2000) => {
            if (rev!==revision || !checkout.open || document.hidden || Date.now()>=until) return;
            clearTimeout(timer);
            // If the worker stopped, don't wait another full interval.
            if (fallback()) delay=Math.min(delay,Math.max(0,nextRefresh-Date.now()));
            timer=setTimeout(poll,delay);
        };
        const poll = async (immediate=false) => {
            if (running || rev!==revision || !checkout.open || document.hidden) return;
            clearTimeout(timer);
            if (Date.now()>=until) { count(); return; }
            // A foreground return reads immediately. When the worker is
            // healthy it owns reconciliation; no extra gateway trip is needed.
            const refresh = fallback() && (immediate || Date.now()>=nextRefresh);
            if (refresh) nextRefresh=Date.now()+interval;
            running=true;
            try { await query(refresh?'refresh':'poll',false); }
            finally { running=false; schedule(); }
        };
        wakeCheck=()=>poll(true);
        schedule(transfer && !order.background ? 1200 : 2000);
    }
    function show(order) {
        stopWatching();
        clearQr();
        current=order;
        const paid = order.status==='paid', pending = order.status==='pending';
        const ok = paid && order.card && !order.sandbox && !order.live_test;
        const transfer = isTransfer(order);
        const canPay = canDisplayQr(order);
        rememberOpen(pending ? order.number : null);
        checkout.classList.toggle('transfer',!!(transfer && canPay));
        $('number').textContent=order.number;
        $('pay-title').textContent=({
            paid:order.live_test?'实付测试已确认':order.sandbox?'沙箱支付成功':ok?'支付成功，已发卡':'支付成功',
            expired:'订单已超时',
            cancelled:'订单已取消',
            cancelling:'正在取消订单…',
            unknown:'请重新查询订单状态',
            pending:transfer?'支付宝扫码转账':'支付宝扫码付款',
            review:'需要人工核对'
        })[order.status] || '订单详情';
        $('detail').textContent=(order.live_test ? routeLabel[order.route] : order.name)+(transfer && canPay?'':' · ¥'+order.amount)+(order.sandbox?' · 沙箱':'');
        $('pay-now').hidden=!pending;
        $('success').hidden=!paid;
        $('feedback').textContent=order.notice || '';
        $('payment-note').textContent=paymentNote(order);
        $('payment-note').hidden=!$('payment-note').textContent;
        $('refresh').hidden=paid || order.status==='cancelling';
        if ($('cancel-order')) $('cancel-order').hidden=!(pending && transfer);
        $('refresh').textContent=pending ? '查询付款结果' : '查询订单状态';
        $('copy-card').hidden = $('activate').hidden = !ok;
        $('card-label').hidden=!ok;
        $('card').textContent=paid ? (order.live_test ? '已记录结果，不发卡' : order.card || '卡密记录已移除，请联系站长。') : '';
        if (lookup.open) lookup.close();
        if (!checkout.open) checkout.showModal();
        checkout.scrollTop=0;
        if (pending) {
            if (canPay) renderPayment(order);
            until=Date.now()+order.remaining*1000;
            clock=setInterval(count,1000);
            monitor(order);
            count();
        }
    }
    for (const dialog of [checkout,lookup]) {
        dialog.querySelector('.close').addEventListener('click',()=>dialog.close());
    }
    checkout.addEventListener('close',()=>{
        stopWatching();
        rememberOpen(null);
        current=undefined;
        $('card').textContent='';
        clearQr();
        if (liveNote) preview();
    });
    $('find').addEventListener('click',openHistory);
    $('history-back').addEventListener('click',()=>{ checkout.close();openHistory(); });
    $('cancel-order')?.addEventListener('click',async()=>{
        const order=current;
        if (busy || order?.status!=='pending' || !isTransfer(order)) return;
        if (!window.confirm('已付款或转账处理中，请勿取消！取消后将停止自动核对，不会撤回转账或退款。确认本人尚未付款并取消本单？')) return;
        if (Date.now()>=until) { count();return; }
        busy=true;
        // Invalidate any in-flight refresh and stop both timers. Do not show
        // the payment code again unless the server still reports pending.
        show({...order,status:'cancelling',qr:'',marker:'',notice:''});
        const rev=revision;
        const stillOpen=()=>rev===revision && checkout.open && current?.number===order.number;
        try {
            const result=await call('cancel',{number:order.number,unpaid:'1'});
            if (stillOpen()) show(result);
        } catch(err) {
            if (!stillOpen()) return;
            try {
                const latest=await call('poll',{number:order.number});
                if (stillOpen()) show(latest.status==='pending' ? {...latest,notice:explain(err)} : latest);
            } catch {
                if (stillOpen()) show({...current,status:'unknown',notice:'暂时无法确认取消结果，请先查单，不要重复付款。'});
            }
        } finally { busy=false; }
    });
    async function lookupOrder(fields,restore=false) {
        if (busy) return;
        busy=true;
        try {
            const o=await call('lookup',fields);
            if (restore || lookup.open) {
                $('receipt').value='';
                show(o);
                wakeCheck?.();
            }
        } catch(err){
            if (restore && !lookup.open) { rememberOpen(null);openHistory(); }
            $('recover-error').textContent=explain(err);
        }
        finally { busy=false; }
    }
    $('recover').addEventListener('submit',e=>{e.preventDefault();lookupOrder({receipt:$('receipt').value.trim()});});
    $('history').addEventListener('click',e=>{
        const button=e.target.closest('[data-number]');
        if (button) lookupOrder({number:button.dataset.number});
    });
    create?.addEventListener('click',async()=>{
        if (busy) return;
        const pick = choice(), method = payment();
        if (!pick || !validUdid(udid())) { $('error').textContent='请核对设备 UDID，或留空购买。';return; }
        if (!method) { $('error').textContent='请选择支付方式。';return; }
        if (liveNote) {
            if (create.disabled || checkout.open || lookup.open) return;
            if (offerExpiry && Date.now()>=offerExpiry) { preview();return; }
            stopPreview();
        }
        $('error').textContent='';
        busy=true;
        const controls=[create,...methods,...document.querySelectorAll('input[name=plan]')];
        for (const input of controls) input.disabled=true;
        $('create-label').textContent='正在创建订单…';
        try {
            if (!draft) draft=Array.from(crypto.getRandomValues(new Uint8Array(16)),x=>x.toString(16).padStart(2,'0')).join('');
            const result=await call('create',{
                attempt:draft,plan:pick.value,quote:pick.dataset.quote,
                pay_method:method.value,policy:method.dataset.policy
            });
            draft=null;
            show(result);
        } catch(err) {
            $('error').textContent=explain(err);
            if (liveNote && err.reprice) {
                draft=null;
                $('error').textContent+=' 请确认更新后的金额，再点击生成付款码。';
            }
        }
        finally {
            for (const input of controls) input.disabled=false;
            $('create-label').textContent=method.dataset.button;
            busy=false;
            if (liveNote && !checkout.open) preview();
        }
    });
    async function query(action,manual) {
        if (!current || $('refresh').disabled) return;
        const rev=revision;
        $('refresh').disabled=true;
        try {
            const result=await call(action,{number:current.number});
            if (!checkout.open || current?.number!==result.number) return;
            if (rev!==revision && !(current.status==='expired' && ['paid','review'].includes(result.status))) return;
            if (current.status==='expired' && result.status==='pending') return;
            if (result.status!==current.status || result.qr!==current.qr || result.ready!==current.ready || result.marker!==current.marker ||
                result.prefill_memo!==current.prefill_memo || result.needs_marker!==current.needs_marker) {
                show(result); return;
            }
            if (result.status==='pending') {
                current.background=result.background;
                $('payment-note').textContent=paymentNote(result);
                until=Math.min(until,Date.now()+result.remaining*1000);
                count();
            }
            if (rev!==revision) return;
            if (result.notice) $('feedback').textContent=result.notice;
            else if (manual) $('feedback').textContent=result.status==='pending'?'暂未确认付款，请勿重复支付。':'订单状态暂未变化。';
        }catch(err){ if (rev===revision) $('feedback').textContent=explain(err); }
        finally { $('refresh').disabled=false; }
    }
    $('refresh').addEventListener('click',()=>{
        if (current?.status==='pending' && Date.now()>=until) count();
        query(current?.status==='pending'?'refresh':'poll',true);
    });
    function resume() {
        if (document.hidden) { clearTimeout(timer);stopHistory();if (liveNote) stopPreview();return; }
        if (lookup.open) { loadHistory();return; }
        if (liveNote && !checkout.open) { preview();return; }
        if (current?.status!=='pending' || !checkout.open) return;
        count();
        wakeCheck?.();
    }
    document.addEventListener('visibilitychange',resume);
    window.addEventListener('pageshow',e=>{ if (e.persisted) resume(); });
    window.addEventListener('online',resume);
    $('copy-amount').addEventListener('click',()=>copy(current.amount,'已复制实付金额。'));
    $('copy-receipt').addEventListener('click',()=>copy(current.receipt,'已复制查询凭证，请妥善保存。'));
    $('copy-card').addEventListener('click',()=>copy(current.card,'已复制卡密。'));
    $('activate').addEventListener('click',async()=>{
        const rev=revision;
        $('activate').disabled=true;
        try {
            const reply=await call('activate',{number:current.number,udid:udid()});
            if (rev===revision && checkout.open) {
                $('forward').elements.claim_prefill.value=reply.ref;
                $('forward').submit();
            }
        } catch(err) { $('feedback').textContent=explain(err); }
        finally { $('activate').disabled=false; }
    });
    const openNumber=history.state?.xgpCheckout;
    if ((liveTest ? /^T[0-9A-F]{31}$/ : /^[0-9A-F]{32}$/).test(openNumber)) {
        lookupOrder({number:openNumber},true);
    }
})();
