(() => {
    'use strict';
    const $ = id => document.getElementById(id);
    const liveTest = document.body.dataset.liveTest==='1';
    const routeLabel = {alipay:'当面付',balance:'免挂 · 余额',bill:'免挂 · 账单',hybrid:'免挂 · 余额 + 账单',opcpay:'一人付'};
    const checkout = $('checkout'), lookup = $('lookup'), create = $('create');
    const liveNote = liveTest && $('live-price-note');
    const choice = () => document.querySelector('input[name="plan"]:checked');
    const methods = [...document.querySelectorAll('input[name=pay_method]')];
    const opcMethod = methods.find(input=>input.value==='opcpay');
    const supportsPlan = input => liveTest || !input.dataset.planIds || input.dataset.planIds.split(',').includes(choice()?.value);
    const catalogMode = method => liveTest && method?.dataset.liveKind==='catalog';
    const catalogs = [...document.querySelectorAll('[data-live-catalog]')];
    const payment = () => methods.find(input=>supportsPlan(input) && (input.checked || input.type==='hidden'));
    let lastBaseMethod;
    const udid = () => $('xgp-device-id')?.value.trim() || '';
    let current, until, clock, timer, wakeCheck, revision = 0, busy = false, draft;
    $('affiliate-code')?.addEventListener('input',()=>{draft=null;});
    const isTransfer = order => ['balance','bill','hybrid'].includes(order.route);
    const isOpc = order => order?.route==='opcpay';
    function opcUrl(raw) {
        if (typeof raw!=='string' || raw.length>8100 || /[^\x21-\x7e]|\\/.test(raw)) return '';
        // Match xgpOpcLink; never decode or rebuild the signed page parameters.
        if (/^alipays:\/\/platformapi\/startapp\?appId=[0-9]{8,32}(?:&[A-Za-z0-9_-]+=[^&#]*)*$/.test(raw)
            && !/%(?![a-f0-9]{2})|%(?:00|0a|0d|5c)|&appId=/i.test(raw)) return raw;
        if (!/^https:\/\//i.test(raw)) return '';
        try {
            const url=new URL(raw);
            if (url.protocol!=='https:' || url.port || url.username || url.password) return '';
            const domains=['ai6666.com','alipay.com','alipay.cn','alipayplus.com'];
            return domains.some(host=>url.hostname===host || url.hostname.endsWith('.'+host)) ? raw : '';
        } catch { return ''; }
    }
    const opcReady = order => isOpc(order) && order.status==='pending' && order.ready &&
        (!order.opc_status || order.opc_status==='WAITING') && order.remaining>0;
    const opcCode = order => opcReady(order) ? opcUrl(order.qr) || opcUrl(order.purchase_url) : '';
    const opcImage = url => /^https:\/\/mobilecodec\.alipay\.com(?::443)?\/show\.htm\?[^#]+$/i.test(url);
    const opcPage = order => opcReady(order) && !opcImage(order.purchase_url) ? opcUrl(order.purchase_url) : '';
    const needsMarker = order => (order.route==='bill' || order.route==='hybrid') && order.needs_marker!==false;
    const numericOrderId = memo => typeof memo==='string' && /^[1-9][0-9]{7,9}$/.test(memo);
    const canDisplayQr = order => isOpc(order) ? !!opcCode(order) : order.status==='pending' && typeof order.qr==='string' && !!order.qr &&
        (!isTransfer(order) || (order.ready && (!needsMarker(order) || !!order.marker)));
    const stateLabels = {paid:'已支付',expired:'已超时',failed:'创建失败',pending:'待付款',review:'待核对',cancelled:'已取消'};
    const validUdid = s => !s || /^(?:[\da-f]{8}-[\da-f]{16}|[\da-f]{40})$/i.test(s);
    const call = async (action, fields={}) => {
        const response = await fetch(liveTest ? 'buy.php?live_test=1' : 'buy.php', {
            method:'POST',cache:'no-store',credentials:'same-origin',redirect:'error',
            body:new URLSearchParams({...(identity?.buyer ? {buyer:identity.buyer} : {}),...fields,action,csrf:document.body.dataset.csrf})
        });
        const body = await response.json();
        if (!response.ok || body.error) {
            if (body.reset_email && identity) {
                if (checkout.open) checkout.close();
                identity.reset();
            }
            const err = new Error(body.error || '请求未完成，请稍后重试。');
            err.reprice = liveTest && response.status===409 && body.reprice===true;
            err.opcActive = !liveTest && response.status===409 && body.opc_active===true;
            throw err;
        }
        return body;
    };
    const explain = err => err instanceof TypeError || err instanceof SyntaxError ? '连接中断，请先查询订单再决定是否重试。' : err.message;
    const identity = !liveTest && window.xgpBuyMail ? window.xgpBuyMail({
        call,explain,isBusy:()=>busy,
        onChange:()=>{
            draft=null;
            rememberOpen(null);
            resetHistory();
            if (lookup.open) loadHistory();
        }
    }) : null;
    // A pending order number is a navigation hint, never proof of ownership.
    // The server verifies the mailbox or the administrator's test session.
    function rememberOpen(number) {
        try {
            const state={...history.state};
            if (number) state.xgpCheckout=number;
            else delete state.xgpCheckout;
            history.replaceState(state,'');
        } catch { /* The server-side order list is always available. */ }
    }
    function syncPlan(event) {
        const pick = choice();
        if (!pick) return;
        $('amount').textContent = pick.dataset.price;
        $('chosen-name').textContent = pick.dataset.name;
        $('chosen-term').textContent = pick.dataset.term;
        $('error').textContent = '';
        draft = null;
        if (event && (liveTest || opcMethod)) syncMethod();
        if (!liveTest) try { sessionStorage.setItem('xgp.plan', pick.value); } catch {}
    }
    for (const input of document.querySelectorAll('input[name=plan]')) {
        input.addEventListener('change', syncPlan);
        if (!liveTest) try { if (input.value===sessionStorage.getItem('xgp.plan')) input.checked = true; } catch {}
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
        if (catalogMode(payment())) { showCatalog(payment()); return; }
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
    function showCatalog(method) {
        stopPreview();
        offerExpiry=0;
        const group=catalogs.find(el=>el.dataset.liveCatalog===method.value);
        const pick=group?.querySelector('input:checked') || group?.querySelector('input');
        create.disabled=true;
        if (!pick || !pick.dataset.cents || !pick.dataset.quote) {
            liveNote.textContent='请重新读取平台套餐。';
            return;
        }
        pick.checked=true;
        $('chosen-name').textContent=pick.dataset.name;
        $('chosen-term').textContent=pick.dataset.term;
        $('amount').textContent=pick.dataset.price;
        method.dataset.button=$('create-label').textContent='确认实测 ¥'+pick.dataset.price;
        liveNote.textContent='平台原价 · 付款后核验交易和权益';
        create.disabled=false;
    }
    function syncMethod(event) {
        if (opcMethod && !liveTest) {
            const eligible=supportsPlan(opcMethod);
            opcMethod.closest('.pay-option').hidden=!eligible;
            if (!eligible && opcMethod.checked) {
                opcMethod.checked=false;
                const fallback=lastBaseMethod || methods.find(input=>input!==opcMethod);
                if (fallback) fallback.checked=true;
            }
            if ($('methods-title')) $('methods-title').hidden=methods.filter(supportsPlan).length<2;
            create.disabled=!payment();
            if (create.disabled) {
                $('create-label').textContent='此套餐暂无可用支付方式';
                $('pay-assure').textContent='请选择其他套餐';
                for (const rules of $('pay-rules').children) rules.hidden=true;
                return;
            }
        }
        const pick = payment();
        if (!pick) return;
        if (pick!==opcMethod) lastBaseMethod=pick;
        identity?.route(pick);
        $('amount-label').textContent = pick.dataset.label;
        $('create-label').textContent = pick.dataset.button;
        $('pay-assure').textContent = pick.dataset.assure;
        for (const rules of $('pay-rules').children) rules.hidden = rules.dataset.rules!==pick.value;
        $('error').textContent = '';
        draft = null;
        if (liveNote) {
            for (const el of catalogs) el.hidden=el.dataset.liveCatalog!==pick.value;
            $('live-slot-guide').hidden=catalogMode(pick);
            if (catalogMode(pick)) { showCatalog(pick); return; }
            const slot=document.querySelector('input[name=plan][value="0"]');
            slot.checked=true;
            $('chosen-name').textContent=slot.dataset.name;
            $('chosen-term').textContent=slot.dataset.term;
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
    $('open-opcpay').addEventListener('click',event=>{
        const link=checkout.open && opcPage(current);
        if (!link || link!==event.currentTarget.getAttribute('href') || Date.now()>=until) event.preventDefault();
        if (link && Date.now()>=until) count();
    });
    function clearQr() {
        $('pay-code').hidden = true;
        const original=$('opc-original');
        if (original?.parentNode) {
            original.onerror=null;
            original.remove();
            $('qr').hidden=false;
        }
        $('open-opcpay').hidden=true;
        $('open-opcpay').removeAttribute('href');
        $('qrbox').hidden=$('save').hidden=false;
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
    const devicePanel = !liveTest && $('device-lookup');
    const sandboxSwitch = !liveTest && $('sandbox-history');
    let deviceView=false, deviceRevision=0;
    function resetDevice() {
        if (!devicePanel) return;
        ++deviceRevision;
        $('device-submit').disabled=false;
        $('device-results').replaceChildren();
        $('device-message').textContent='';
        $('device-message').removeAttribute('data-error');
    }
    function deviceResult({device,cards}) {
        const root=$('device-results');
        const el=(tag,text='')=>{
            const n=document.createElement(tag);
            n.textContent=text;
            return n;
        };
        const labels={active:'授权有效',disabled:'已禁用',expired:'已过期',blocked:'已停用',
            unknown:'待核对',current:'当前绑定',previous:'历史绑定'};
        function record(title,status,rows,summary=false) {
            const block=el(summary?'section':'article'), header=el('h3',title);
            if (summary) block.className='device-summary';
            const badge=el('span',labels[status] || '待核对');
            badge.dataset.state=status;
            header.append(badge);
            const list=el('dl');
            for (const [key,value] of rows) {
                const row=el('div');
                row.append(el('dt',key),el('dd',value || '未记录'));
                list.append(row);
            }
            block.append(header,list);
            root.append(block);
            return block;
        }
        if (!device && !cards.length) {
            $('device-message').textContent='未找到绑定记录。请核对 UDID；仅购买、尚未激活的卡密无法通过设备查询。';
            return;
        }
        if (device) record('设备授权',device.status,[['绑定时间',device.bound_at],['授权截止',device.expires]],true);
        if (cards.length) root.append(el('h3','激活记录 · '+cards.length+' 张'));
        for (const c of cards) {
            const details=[['卡密',c.card || (c.tail?'•••• '+c.tail:'已隐藏')],['激活时间',c.used_at],['到期时间',c.expires]];
            if (c.order && c.order_no) details.push(['订单号',c.order_no],['套餐',c.order.plan],
                ['实付','¥'+c.order.amount],['下单时间',c.order.created_at],['付款时间',c.order.paid_at]);
            const block=record(c.label,c.status,details);
            if (c.order_no && identity?.verified && devicePanel.dataset.view==='buyer') {
                const link=el('button','查看订单与激活 →');
                link.type='button';
                link.addEventListener('click',()=>lookupOrder(c.order_no));
                block.append(link);
            }
        }
        const tip=el('p','仅展示最近 20 条留存记录。站外订单的付款信息请在原购买平台查询。');
        tip.className='device-foot';
        root.append(tip);
    }
    if (devicePanel) {
        $('device-mode').addEventListener('click',()=>{if (!busy && !deviceView) openHistory(false,true);});
        $('order-mode').addEventListener('click',()=>{if (!busy && (deviceView || claimView || sandboxHistory)) openHistory();});
        $('claim-mode')?.addEventListener('click',()=>{if (!busy && !claimView) openHistory(false,false,true);});
        $('device-query').addEventListener('input',resetDevice);
        $('device-form').addEventListener('submit',async event=>{
            event.preventDefault();
            if (!lookup.open || !deviceView || busy || $('device-submit').disabled) return;
            resetDevice();
            const id=$('device-query').value.trim(), msg=$('device-message');
            if (!id || !validUdid(id)) {
                msg.textContent='请填写 8 位-16 位或旧设备的 40 位 UDID。';
                msg.dataset.error='1';
                return;
            }
            const rev=deviceRevision;
            $('device-submit').disabled=true;
            msg.textContent='正在查询设备授权…';
            try {
                const result=await call('device_cards',{udid:id});
                if (rev!==deviceRevision || !deviceView || !lookup.open) return;
                msg.textContent='';
                deviceResult(result);
            } catch (err) {
                if (rev!==deviceRevision) return;
                msg.textContent=err instanceof TypeError || err instanceof SyntaxError ? '查询失败，请稍后重试。' : err.message;
                msg.dataset.error='1';
            } finally {
                if (rev===deviceRevision) $('device-submit').disabled=false;
            }
        });
    }
    let listVersion=0, listTimer, listSnapshot='', sandboxHistory=false;
    const claims=!liveTest && $('claim-records');
    let claimView=false, claimPage=1;
    function claimNode(tag,text,style) {
        const node=document.createElement(tag);
        if (text) node.textContent=text;
        if (style) node.className=style;
        if (tag==='button') node.type='button';
        return node;
    }
    function claimRow(item,pending) {
        const row=claimNode('article');
        const title=claimNode('h3',item.name || '活动领卡');
        title.append(claimNode('span',item.status));
        const note=claimNode('p',[item.type,item.term,item.time].filter(Boolean).join(' · '));
        row.append(title,note);
        if (item.card) row.append(claimNode('code',item.card));
        const actions=claimNode('div','','claim-actions');
        actions.append(claimNode('small',item.device?'设备 '+item.device:(item.origin==='grant'?'首次激活时绑定设备':'')));
        const msg=claimNode('p','','claim-feedback');
        msg.setAttribute('role','status');
        const currentRow=()=>lookup.open && pending===listVersion && row.isConnected;
        if (item.card) {
            const copyButton=claimNode('button','复制卡密','claim-copy');
            copyButton.onclick=async()=>{
                if (!currentRow()) return;
                try {
                    await navigator.clipboard.writeText(item.card);
                    if (currentRow()) msg.textContent='卡密已复制。';
                } catch {
                    if (currentRow()) msg.textContent='请长按或选中上方卡密复制。';
                }
            };
            actions.append(copyButton);
        }
        if (item.card && item.resend) {
            const send=claimNode('button','补发邮件','claim-resend');
            send.onclick=async()=>{
                if (send.disabled || !currentRow() || !identity?.verified) return;
                send.disabled=true;
                msg.textContent='正在申请补发…';
                try {
                    await call('mail_claim_resend',{ref:item.ref});
                    if (currentRow()) msg.textContent='已提交补发请求，请稍后查收邮件。';
                } catch(err) {
                    if (currentRow()) {
                        msg.textContent=err instanceof TypeError || err instanceof SyntaxError
                            ? '连接中断，请先查看收件箱，稍后再试。' : err.message;
                        send.disabled=false;
                    }
                }
            };
            actions.append(send);
        }
        row.append(actions,msg);
        return row;
    }
    function renderClaims({items,page,pages,total},pending) {
        claimPage=page;
        $('history-info').textContent=items.length?'':'此邮箱暂无领取或手动发卡记录。未绑定邮箱的旧卡请联系站长核对。';
        claims.replaceChildren(...items.map(item=>claimRow(item,pending)));
        if (pages<2) return;
        const pager=claimNode('div','','claim-pager');
        const button=(text,next)=>{
            const node=claimNode('button',text);
            node.disabled=next<1 || next>pages;
            node.onclick=()=>{
                if (pending!==listVersion || !lookup.open) return;
                claimPage=next;
                lookup.scrollTop=0;
                loadHistory();
            };
            return node;
        };
        pager.append(button('上一页',page-1),claimNode('span',page+' / '+pages+' · 共 '+total+' 张'),button('下一页',page+1));
        claims.append(pager);
    }
    function stopHistory() {
        ++listVersion;
        clearTimeout(listTimer);
        // Never leave old codes on screen during a mailbox change or a reload.
        if (claims) claims.replaceChildren();
    }
    function resetHistory() {
        stopHistory();
        resetDevice();
        listSnapshot='';
        claimPage=1;
        $('history').replaceChildren();
        $('history-info').textContent=$('recover-error').textContent='';
        $('history-refresh').disabled=false;
    }
    async function loadHistory() {
        if (!lookup.open || document.hidden || deviceView) return;
        stopHistory();
        const needsEmail=!liveTest && !sandboxHistory && !identity?.verified;
        lookup.querySelector('.history-tools').hidden=needsEmail;
        if (needsEmail) {
            if (!identity) $('history-info').textContent='邮箱验证未加载，请刷新页面。';
            return;
        }
        const pending=listVersion;
        $('history-refresh').disabled=true;
        if (!listSnapshot) $('history-info').textContent='正在查询…';
        try {
            if (claimView) {
                const result=await call('mail_claim_history',{page:claimPage});
                if (pending===listVersion && lookup.open) renderClaims(result,pending);
                return;
            }
            const {items}=await call('history',liveTest?{}:{scope:sandboxHistory?'sandbox':'email'});
            if (pending!==listVersion || !lookup.open) return;
            const snapshot=JSON.stringify(items);
            if (listSnapshot!==snapshot) {
                $('history').replaceChildren(...items.map(historyRow));
                listSnapshot=snapshot;
            }
            $('history-info').textContent=items.length?'':liveTest?'本次会话暂无测试订单。':
                sandboxHistory?'本次会话暂无沙箱订单。':'该邮箱暂无订单。';
            // List refresh reads local status only, never calls the gateway.
            if (items.some(item=>item.status==='pending')) listTimer=setTimeout(loadHistory,4000);
        } catch(err) {
            if (pending===listVersion) $('history-info').textContent=explain(err);
        } finally {
            if (pending===listVersion) $('history-refresh').disabled=false;
        }
    }
    function openHistory(sandbox=false,device=false,claimed=false) {
        resetHistory();
        deviceView=!!devicePanel && device;
        claimView=!!claims && !deviceView && claimed;
        sandboxHistory=!!sandboxSwitch && !deviceView && !claimView && !!sandbox;
        if (devicePanel) {
            devicePanel.hidden=!deviceView;
            $('device-mode').setAttribute('aria-pressed',String(deviceView));
            $('order-mode').setAttribute('aria-pressed',String(!deviceView && !claimView));
            if (claims) {
                $('claim-mode').setAttribute('aria-pressed',String(claimView));
                $('mail-lookup-label').textContent=claimView?'验证收卡邮箱':'验证下单邮箱';
                $('mail-tip').hidden=claimView;
                $('claim-tip').hidden=!claimView;
            }
            $('mail-lookup').hidden=deviceView || sandboxHistory;
            lookup.querySelector('.history-tools').hidden=deviceView;
            if (deviceView && !$('device-query').value) {
                let value=udid();
                if (!value) {
                    try { value=localStorage.getItem('xgp.udid.v1') || ''; } catch { /* Manual input still works. */ }
                }
                if (value && validUdid(value)) $('device-query').value=value;
            }
        }
        if (sandboxSwitch) {
            sandboxSwitch.hidden=deviceView || claimView;
            sandboxSwitch.textContent=sandboxHistory?'返回邮箱订单':'查看会话沙箱订单';
        }
        if (!lookup.open) lookup.showModal();
        lookup.scrollTop=0;
        loadHistory();
    }
    if (sandboxSwitch) sandboxSwitch.addEventListener('click',()=>{
        if (!busy) openHistory(!sandboxHistory);
    });
    $('history-refresh').addEventListener('click',loadHistory);
    lookup.addEventListener('close',()=>{
        resetHistory();
        if (devicePanel) $('device-query').value='';
        if (liveNote) preview();
    });
    function paymentNote(order) {
        if (isOpc(order)) {
            if (order.status==='cancelling' || order.status==='unknown') return '';
            if (order.status==='cancelled') return '本站订单已取消，请勿使用原付款码。已付款请查询本单，系统仍会核对延迟到账。';
            if (order.live_test && order.status==='paid') {
                return order.opc_valid_until ? '平台权益到期：'+new Date(order.opc_valid_until*1000).toLocaleString('zh-CN',{timeZone:'Asia/Shanghai',hour12:false})+'（北京时间）' : '已确认平台权益，不发本站卡密。';
            }
            if (order.status==='paid' && order.card) return '';
            if (order.opc_status==='REFUNDED') return '平台已确认退款。如有疑问，请凭订单编号联系站长。';
            if (order.opc_status==='FAILED') return order.notice || '付款入口创建失败。如已扣款，请保留付款记录并联系站长。';
            if (order.status==='review' || order.opc_status==='REVIEW') return '订单信息需要核对，请勿重复付款。请凭订单编号联系站长。';
            if (order.opc_status==='PAID') return '已确认付款，正在核实本次时长包权益。请勿重复付款。';
            if (order.status==='expired') return '付款时间已结束。已付款请查询原订单，不要再次付款。';
            if (order.status==='pending' && !canDisplayQr(order)) return '等待平台确认原订单，请勿重复下单或付款。';
            return order.live_test?'支付后将自动核验交易及权益，请在「测试订单」查看结果。':'付款后需等待平台核验。请在「我的订单」查看进度。';
        }
        if (order.live_test && ['cancelled','review','expired'].includes(order.status)) {
            return '请勿继续付款。如已支付，请到后台「订单管理」核对结果。';
        }
        if (order.status==='cancelled') return '本单已停止自动核对，请勿再转账。如已付款，请凭订单编号联系站长。';
        const contact='请凭订单编号联系站长。';
        if (order.status==='review') return '这笔转账未能自动确认，需要站长核对。请勿重复付款，'+contact;
        if (order.status==='expired') return '付款时间已结束，请勿再扫码或转账。已付款但未收到卡密？'+contact;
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
    function renderOpc(order) {
        const link=opcPage(order), code=opcCode(order);
        if (!code) return;
        $('transfer-info').hidden=true;
        $('instructions').classList.remove('exact-payment');
        const button=$('open-opcpay');
        if (link) {
            const native=link.startsWith('alipays://');
            button.setAttribute('href',link);
            if (native) button.removeAttribute('target');
            else button.setAttribute('target','_blank');
            $('opc-open-label').textContent=native?'打开支付宝付款':'打开官方付款页';
            button.hidden=false;
        }
        function draw(payload) {
            $('qr').hidden=$('save').hidden=false;
            if (payload && !opcImage(payload)) {
                try {
                    renderQr(payload,false);
                    $('instructions').textContent='请核对套餐与金额。可用支付宝扫码，或保存二维码后在支付宝相册中识别。';
                    return;
                } catch { /* The direct purchase button is independent of QR rendering. */ }
            }
            $('qrbox').hidden=$('save').hidden=true;
            $('instructions').textContent=link?'二维码暂不可用，请点击下方按钮付款。':'未能加载官方二维码，请从订单列表重新打开本单。';
        }
        if (opcImage(code)) {
            // purchase_qr_code is an image, not the text to encode in a QR.
            const original=new Image();
            original.id='opc-original';
            original.alt='一人付官方付款二维码';
            original.referrerPolicy='no-referrer';
            original.onerror=()=>{
                if (!checkout.open || current!==order || !original.isConnected || Date.now()>=until) return;
                original.remove();
                draw(link);
            };
            $('qr').hidden=$('save').hidden=true;
            $('qrbox').style.width='';
            $('qrbox').append(original);
            $('instructions').textContent='请核对套餐与金额。可用支付宝扫码，或长按保存原图后在支付宝相册中识别。';
            original.src=code;
        } else {
            draw(code);
        }
        $('pay-code').hidden=false;
    }
    function renderPayment(order) {
        if (isOpc(order)) return renderOpc(order);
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
        const opc=isOpc(order);
        const interval = opc ? Math.max(15,Number(order.interval)||15)*1000 :
            transfer ? Math.max(1,Number(order.interval)||10)*1000 : 16000;
        const rev = revision;
        let nextRefresh = Date.now()+interval, running = false;
        const fallback = () => (!transfer && !opc) || !order.background;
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
            const refresh = fallback() && ((immediate && !opc) || Date.now()>=nextRefresh);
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
        const opc=isOpc(order);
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
        if (opc && !ok) {
            if (order.opc_status==='REFUNDED') $('pay-title').textContent='已退款';
            else if (order.opc_status==='FAILED') $('pay-title').textContent='未能创建付款入口';
            else if (order.opc_status==='PAID' && order.status!=='review') $('pay-title').textContent='已付款，核对权益中';
            else if (pending) $('pay-title').textContent=canPay?'一人付 · 确认付款':'一人付 · 等待确认';
        }
        $('detail').textContent=(order.live_test ? (routeLabel[order.route] || '实付测试')+(opc?' · '+order.name:'') : order.name)+(transfer && canPay?'':' · ¥'+order.amount)+(order.sandbox?' · 沙箱':'');
        $('pay-now').hidden=!pending || (opc && !canPay);
        $('success').hidden=!paid;
        $('feedback').textContent=opc && order.opc_status==='FAILED' ? '' : order.notice || '';
        $('payment-note').textContent=paymentNote(order);
        $('payment-note').hidden=!$('payment-note').textContent;
        $('refresh').hidden=paid || order.status==='cancelling' || (opc && order.status==='failed');
        if ($('cancel-order')) $('cancel-order').hidden=!(pending && transfer);
        if ($('opc-cancel')) $('opc-cancel').hidden=!(opcReady(order) && canPay);
        $('refresh').textContent=pending ? '查询付款结果' : '查询订单状态';
        $('copy-card').hidden = $('activate').hidden = !ok;
        if (identity) {
            $('mail-help').hidden=!order.mail;
            $('mail-resend').hidden=!(order.mail && ok);
        }
        $('card-label').hidden=!ok;
        $('card').textContent=paid ? (order.live_test ? '已记录结果，不发卡' : order.sandbox ? '沙箱模拟卡（不可激活）' : order.card || '卡密记录已移除，请联系站长。') : '';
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
        $('number').textContent=$('detail').textContent=$('feedback').textContent=$('payment-note').textContent='';
        $('forward').elements.claim_prefill.value='';
        clearQr();
        if (liveNote) preview();
    });
    $('find').addEventListener('click',()=>openHistory());
    $('history-back').addEventListener('click',()=>{
        const sandbox=current?.sandbox;
        checkout.close();
        openHistory(sandbox);
    });
    $('mail-resend')?.addEventListener('click',async event=>{
        if (busy || !current?.mail || !current.card || current.status!=='paid') return;
        const button=event.currentTarget,rev=revision;
        button.disabled=true;
        $('feedback').textContent='正在申请重发…';
        try {
            await call('mail_resend',{number:current.number});
            if (rev===revision) $('feedback').textContent='已申请重发同一卡密至原邮箱，请查收。';
        } catch(err) {
            if (rev===revision) $('feedback').textContent=explain(err);
        } finally { button.disabled=false; }
    });
    async function cancelOrder() {
        const order=current;
        if (busy || order?.status!=='pending') return;
        const opc=isOpc(order);
        if (opc ? !opcReady(order) || !canDisplayQr(order) : !isTransfer(order)) return;
        const prompt=opc
            ? '确认还未付款，取消这笔一人付订单？\n\n仅关闭本站付款入口，不会撤销平台交易或退款。请勿再用原付款码，核对期结束前不能重复下单。'
            : '已付款或转账处理中，请勿取消！取消后将停止自动核对，不会撤回转账或退款。确认本人尚未付款并取消本单？';
        if (!window.confirm(prompt)) return;
        if (Date.now()>=until) { count();return; }
        busy=true;
        // Invalidate any in-flight refresh and stop both timers. Do not show
        // the payment code again unless the server still reports pending.
        show({...order,status:'cancelling',qr:'',purchase_url:'',ready:false,marker:'',notice:''});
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
    }
    $('cancel-order')?.addEventListener('click',cancelOrder);
    $('opc-cancel')?.addEventListener('click',cancelOrder);
    async function lookupOrder(number,restore=false) {
        if (busy) return;
        busy=true;
        try {
            const o=await call('lookup',{number});
            if (restore || lookup.open) {
                show(o);
                wakeCheck?.();
            }
        } catch(err){
            if (restore && !lookup.open) { rememberOpen(null);openHistory(); }
            $('recover-error').textContent=explain(err);
        }
        finally { busy=false; }
    }
    $('history').addEventListener('click',e=>{
        const button=e.target.closest('[data-number]');
        if (button) lookupOrder(button.dataset.number);
    });
    create?.addEventListener('click',async()=>{
        if (busy) return;
        const pick = choice(), method = payment();
        if (!pick || !validUdid(udid())) { $('error').textContent='请核对设备 UDID，或留空购买。';return; }
        if (!method) { $('error').textContent='请选择支付方式。';return; }
        if (method.dataset.verify==='1' && !identity?.allow()) {
            $('error').textContent=identity?'请先完成收件邮箱验证。':'邮箱验证未加载，请刷新页面。';
            return;
        }
        if (liveNote) {
            if (create.disabled || checkout.open || lookup.open) return;
            if (offerExpiry && Date.now()>=offerExpiry) { preview();return; }
            if (catalogMode(method)) {
                if (pick.closest('[data-live-catalog]')?.dataset.liveCatalog!==method.value || !pick.dataset.cents) return;
                const name=method.closest('.pay-option').querySelector('.method-copy').firstChild.textContent.trim();
                if (!window.confirm(name+' · '+pick.dataset.name+'\n按平台原价实付 ¥'+pick.dataset.price+'，不是一分钱测试。\n付款后将产生真实平台权益，本站不发卡、不自动退款。\n\n确认创建实测订单？')) return;
            }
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
                ...($('affiliate-code') ? {affiliate_code:$('affiliate-code').value.trim()} : {}),
                ...(catalogMode(method) ? {confirm_price:pick.dataset.cents} : {}),
                pay_method:method.value,policy:method.dataset.policy
            });
            draft=null;
            show(result);
        } catch(err) {
            $('error').textContent=explain(err);
            if (err.opcActive && method===opcMethod) {
                const actions=document.createElement('div');
                actions.className='opc-actions';
                const add=(label,onClick)=>{
                    const btn=document.createElement('button');
                    btn.className='soft';
                    btn.type='button';
                    btn.textContent=label;
                    btn.addEventListener('click',onClick);
                    actions.append(btn);
                };
                add('查看我的订单',()=>openHistory());
                const other=methods.find(input=>input!==opcMethod && supportsPlan(input));
                if (other) add('选择其他方式',()=>{
                    other.closest('.pay-option').scrollIntoView({block:'center'});
                    other.focus({preventScroll:true});
                });
                $('error').append(actions);
            }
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
                result.purchase_url!==current.purchase_url || result.opc_status!==current.opc_status ||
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
        const reconcile=current?.status==='pending' || (isOpc(current) && current.status==='cancelled');
        query(reconcile?'refresh':'poll',true);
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
    window.addEventListener('pageshow',e=>{
        if (!e.persisted) return;
        // Re-read server-side identity on back/forward navigation. A different
        // tab may have switched accounts while this page was suspended.
        if (identity) location.reload();
        else resume();
    });
    window.addEventListener('online',resume);
    $('copy-amount').addEventListener('click',()=>copy(current.amount,'已复制实付金额。'));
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
    if (claims && window.location?.hash==='#claims') {
        history.replaceState(history.state,'',location.pathname+location.search);
        openHistory(false,false,true);
    } else if (devicePanel && window.location?.hash==='#device') {
        history.replaceState(history.state,'',location.pathname+location.search);
        openHistory(false,true);
    } else if ((liveTest ? /^T[0-9A-F]{31}$/ : /^[0-9A-F]{32}$/).test(openNumber)) {
        lookupOrder(openNumber,true);
    }
})();
