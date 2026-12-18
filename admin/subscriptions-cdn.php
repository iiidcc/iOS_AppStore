<?php
// Loaded only by the authenticated subscription controller. The preview endpoint
// is CSRF-protected; it reads stored data and never contacts a download host.
if (!function_exists('xgps_form_fields')) { http_response_code(404); exit; }

function xgps_cdn_examples(array $opts,string $feed):array {
    $rows=[];
    foreach([
        ['示例应用 · 大文件','https://github.com/demo/ios-apps/releases/download/v2.0/Notes.ipa',268000000],
        ['示例应用 · 小文件','https://raw.githubusercontent.com/demo/ios-apps/main/ipa/Reader.ipa',12000000],
    ] as [$name,$source,$size]){
        $rows[]=compact('name','source','size')+XgpSubscriptionEngine::cdnDecision($opts,$feed,$source,$size);
    }
    return $rows;
}

function xgps_cdn_preview($engine,bool $installed,array $view):void {
    header('Content-Type: application/json; charset=UTF-8');
    header('X-Content-Type-Options: nosniff');
    try{
        if(!$installed)throw new XgpsFormException('请先启用订阅源管理。');
        $demo=xgps_scalar($_POST,'example')==='1';
        if($demo){
            $url='https://raw.githubusercontent.com/demo/ios-apps/main/apps.json';
        }else{
            $s=xgps_check_source($engine,$view['src'],xgps_revision($_POST['expectedRevision']??null),xgps_scalar($_POST,'expectedUrlHash'));
            $url=$s['url'];
        }
        $draft=xgps_cdn_options(true);
        if(!$draft)throw new XgpsFormException('请选择 CDN 类型。');
        $draft['enabled']=1;
        $opts=XgpSubscriptionEngine::cdnOptions($draft,$url);
        if($demo){
            $rows=xgps_cdn_examples($opts,$url);
        }else{
            require_once dirname(__DIR__).'/includes/xgp-download.php';
            $rows=xgpDownloadCdnPreview(Database::getInstance(),$view['src'],$opts);
        }
        // Keep a bounded response even for large catalogs. Sample is chosen
        // before filtering; prioritize a converted Release over a raw file.
        $filter=xgps_scalar($_POST,'filter');
        $query=$view['q'];
        $total=count($rows);
        $converted=$matches=0;
        $sample=null;
        $pageSize=$view['per_page'];
        $page=$view['page'];
        $result=[];
        foreach($rows as $row){
            $ok=$row['target']!==null;
            if($ok){
                ++$converted;
                if(!$sample || ($row['type']==='release' && $sample['type']!=='release'))$sample=$row;
            }
            if(($filter==='converted'&&!$ok)||($filter==='original'&&$ok)||
                (in_array($filter,['release','raw'],true)&&$row['type']!==$filter))continue;
            if($query!==''&&stripos($row['name'],$query)===false)continue;
            if(intdiv($matches,$pageSize)+1===$page)$result[]=$row;
            ++$matches;
        }
        $sample=$sample??($rows[0]??null);
        $pages=max(1,(int)ceil($matches/$pageSize));
        echo json_encode(compact('total','converted','matches','sample','result','pages','page'),
            JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE|JSON_UNESCAPED_UNICODE);
    }catch(Throwable $e){
        $expected=$e instanceof XgpSubscriptionException||$e instanceof XgpsFormException;
        http_response_code($expected?422:500);
        if(!$expected)error_log('Subscription CDN preview failed: '.get_class($e));
        echo json_encode(['error'=>$expected?$e->getMessage():'未能读取本地目录，请刷新后重试。'],JSON_INVALID_UTF8_SUBSTITUTE);
    }
    exit;
}

function xgps_cdn_style():void { ?>
<style>
.xs-wrap .xm-cdn{min-width:0;grid-template-columns:minmax(0,1fr);gap:12px;padding:15px 16px}
.xc-setup,.xc-tools{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:12px;align-items:end}
.xc-setup.xc-dual{grid-template-columns:repeat(3,minmax(0,1fr))}
.xc-setup label{min-width:0}
.xm-cdn [data-role=description]{margin:8px 0 12px}
.xc-bar,.xc-summary,.xc-caption{display:flex;flex-wrap:wrap;align-items:center;gap:9px}
.xc-between{justify-content:space-between}
.xc-result{background:#fff;border:1px solid #dbe4f1;padding:14px 16px;border-radius:10px;margin-top:13px;font-size:14px;min-width:0}
.xc-result .xc-summary{gap:8px 18px;color:#526581;font-size:13px;margin:12px 0}
.xc-summary b{font-size:19px;line-height:1.3;color:#153457;padding-left:5px;font-variant-numeric:tabular-nums}
.xc-summary .xc-ok b{color:#007b62}
.xc-detail{border-top:1px solid #e5ecf5;padding:14px 0}
.xc-detail .xc-caption{color:#183355;font-size:14px;margin-bottom:6px;overflow-wrap:anywhere}
.xc-detail .xc-caption strong{word-break:break-word}
.xc-detail .xc-caption span:not(.xm-pill){color:#6b7e95;font-size:12px}
.xc-detail .xc-url{display:grid;grid-template-columns:60px minmax(0,1fr);gap:8px;font-size:12px;line-height:19px;padding:5px 0;color:#586c87}
.xc-detail code{color:#294465;background:#f3f6fa;border-radius:5px;font:12px/19px Consolas,monospace;word-break:break-all;white-space:normal;padding:5px 9px;user-select:all}
.xc-detail .xc-target code{color:#006d59;background:#eaf8f3}
.xc-detail .xc-url>span{padding:5px 0}
.xc-tools{grid-template-columns:minmax(0,1fr) minmax(140px,180px) auto;align-items:center;padding:12px 0}
.xc-tools input,.xc-tools select{min-width:0}
.xc-result button:disabled{opacity:.5;cursor:not-allowed}
.xc-result [data-role=details]{scroll-margin-top:82px}
.xc-result [data-role=rows]:not(:empty){margin-bottom:10px}
.xc-result .xm-link{font-size:13px}
@media(max-width:860px){.xc-setup.xc-dual,.xc-setup{grid-template-columns:minmax(0,1fr)}}
@media(max-width:560px){
 .xs-wrap .xm-cdn{padding:12px}
 .xc-result{padding:12px}
 .xc-tools{grid-template-columns:minmax(0,1fr) auto;gap:8px}
 .xc-tools input{grid-column:1/-1}
 .xc-detail .xc-url{grid-template-columns:minmax(0,1fr);gap:0}
 .xc-detail .xc-url>span{padding:1px 0}
 .xc-result .xc-summary{gap:5px;justify-content:space-between;font-size:12px}
 .xc-summary b{display:block;padding-left:0}
}
</style>
<?php }

function xgps_cdn_script():void { ?>
    document.querySelectorAll('.xm-cdn').forEach(function(root){
        const form=root.closest('form'),isNew=root.hasAttribute('data-cdn-new'),fields=form.elements;
        const node=name=>root.querySelector('[data-role="'+name+'"]');
        const flag=fields.cdn_enabled,host=fields.cdn_host,kind=fields.cdn_kind,origin=fields.cdn_origin;
        const setup=root.querySelector('.xc-setup'),editor=root.querySelector('[data-cdn-editor]');
        const result=node('result'),error=node('error'),preview=node('preview'),sample=node('sample');
        const details=node('details'),expand=node('expand'),search=node('query'),filter=node('filter');
        const builtin={jsdelivr:'cdn.jsdelivr.net',ghproxy:<?=json_encode(XgpSubscriptionEngine::CDN_PROXY,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT)?>};
        const domains={...builtin};
        let current=kind.value,requestId=0,controller=null,page=1,pages=1;
        const caption=preview.textContent;
        const descriptions={
            jsdelivr:'仅转换已知大小 ≤ 20 MB 的 GitHub 仓库 IPA。Releases 附件保持原链。',
            ghproxy:'Releases 附件不受本站 20 MB 限制。仓库 IPA 仅转换已知大小 ≤ 20 MB 的直链。域名须支持在后面拼接完整的 GitHub 地址。',
            auto:'仓库 IPA（已知大小 ≤ 20 MB）走 jsDelivr；Releases 附件走 GitHub 加速，不受本站 20 MB 限制。其他地址保留原链。'
        };
        function remember(){
            if(current==='auto')domains.ghproxy=origin.value;
            domains[current==='ghproxy'?'ghproxy':'jsdelivr']=host.value;
        }
        function reset(){
            ++requestId;
            if(controller)controller.abort();
            controller=null;
            result.hidden=error.hidden=true;
            preview.disabled=false;
            preview.textContent=caption;
            if(!isNew){
                search.value='';filter.value='all';details.hidden=true;sample.hidden=false;
                expand.setAttribute('aria-expanded','false');expand.textContent='查看转换明细 ↓';
            }
        }
        function sync(){
            reset();
            const value=isNew?fields.url.value.trim():'', can=isNew?githubFile(value):!flag.disabled;
            flag.disabled=!can;
            if(!can)flag.checked=false;
            editor.hidden=!can;
            root.querySelector('[data-cdn-note]').hidden=can;
            if(isNew){
                const tag=root.querySelector('[data-cdn-tag]');
                tag.classList.toggle('blue',can);
                tag.textContent=can?'GitHub 来源':(value?'不支持此源':'请先填写订阅地址');
            }
            current=kind.value;
            const dual=current==='auto',key=current==='ghproxy'?'ghproxy':'jsdelivr';
            host.disabled=kind.disabled=!can;
            host.value=domains[key];
            host.placeholder=builtin[key];
            origin.disabled=!can||!dual;
            origin.value=domains.ghproxy;
            origin.placeholder=builtin.ghproxy;
            node('secondary').hidden=!dual;
            setup.classList.toggle('xc-dual',dual);
            node('primary').textContent=current==='ghproxy'?'GitHub 加速域名':'jsDelivr 域名';
            node('description').textContent=descriptions[current];
        }
        function text(tag,value,cls){
            const el=document.createElement(tag);
            if(cls)el.className=cls;
            el.textContent=value;return el;
        }
        function addUrl(container,label,value,cls){
            const line=text('div','','xc-url '+(cls||''));
            line.append(text('span',label),text('code',value));
            container.append(line);
        }
        function card(row){
            const item=text('div','','xc-detail');
            const top=text('div','','xc-caption');
            top.append(text('strong',row.name));
            const type={raw:'仓库文件',release:'Releases',other:'其他来源'}[row.type];
            const size=row.size>0?Number((row.size/1000000).toFixed(2))+' MB':'大小未知';
            top.append(text('span',type+' · '+size),text('span',row.target?'可转换':'保留原链','xm-pill'+(row.target?' on':'')));
            item.append(top);
            addUrl(item,'原始地址',row.source||'未提供地址');
            if(row.target)addUrl(item,'转换后',row.target,'xc-target');
            item.append(text('p',row.reason,'xs-muted'));
            return item;
        }
        function render(data){
            const stats=node('summary');
            stats.replaceChildren();
            [[isNew?'示例':'目录应用',data.total],['可转换',data.converted],['保留原链',data.total-data.converted]].forEach(([title,n],i)=>{
                const value=text('span',title,i===1?'xc-ok':'');
                value.append(text('b',n));stats.append(value);
            });
            sample.replaceChildren();
            if(isNew) data.result.forEach(row=>sample.append(card(row)));
            else{
                if(data.sample)sample.append(card(data.sample));
                else sample.append(text('p','本地目录暂无应用。','xs-muted'));
                expand.hidden=!data.total;
                page=data.page;pages=data.pages;
                const items=node('rows');
                items.replaceChildren();
                data.result.forEach(row=>items.append(card(row)));
                if(!data.matches)items.append(text('p','没有符合条件的应用。','xs-muted'));
                node('page').textContent='共 '+data.matches+' 项 · 第 '+page+' / '+pages+' 页';
                node('prev').disabled=page<=1;
                node('next').disabled=page>=pages;
            }
            result.hidden=false;
        }
        async function loadPreview(index){
            const id=++requestId;
            if(controller)controller.abort();
            controller=new AbortController();
            preview.disabled=true;preview.textContent='正在读取…';error.hidden=true;
            const body=new URLSearchParams({action:'cdn_preview',csrf_token:fields.csrf_token.value,
                cdn_kind:kind.value,cdn_host:host.value,cdn_origin:origin.disabled?'':origin.value,
                page:String(index),per_page:fields.per_page.value,example:isNew?'1':'0'});
            if(!isNew){
                ['src','expectedRevision','expectedUrlHash'].forEach(k=>body.set(k,fields[k].value));
                body.set('filter',filter.value);body.set('q',search.value.trim());
            }
            try{
                const res=await fetch('subscriptions.php',{method:'POST',body,signal:controller.signal,
                    credentials:'same-origin',redirect:'error',cache:'no-store'});
                if(!(res.headers.get('content-type')||'').includes('application/json'))throw Error('请刷新页面后再预览。');
                const data=await res.json();
                if(id!==requestId)return;
                if(!res.ok)throw Error(data.error||'本地目录读取失败。');
                render(data);
                if(!isNew&&!details.hidden)details.scrollIntoView({block:'start'});
            }catch(e){
                if(id!==requestId)return;
                result.hidden=true;
                error.textContent=e instanceof TypeError?'连接中断，请重试。':e.message;
                error.hidden=false;
            }finally{
                if(id===requestId){
                    controller=null;preview.disabled=false;preview.textContent=caption;
                }
            }
        }
        remember();sync();
        flag.addEventListener('change',reset);
        kind.addEventListener('change',()=>{remember();sync();});
        [host,origin].forEach(el=>el.addEventListener('input',()=>{remember();reset();}));
        if(isNew)['input','change'].forEach(evt=>fields.url.addEventListener(evt,sync));
        preview.addEventListener('click',()=>loadPreview(1));
        node('close').addEventListener('click',()=>{reset();preview.focus();});
        if(!isNew){
            expand.addEventListener('click',()=>{
                details.hidden=!details.hidden;
                sample.hidden=!details.hidden;
                expand.textContent=details.hidden?'查看转换明细 ↓':'收起转换明细 ↑';
                expand.setAttribute('aria-expanded',String(!details.hidden));
            });
            node('search').addEventListener('click',()=>loadPreview(1));
            filter.addEventListener('change',()=>loadPreview(1));
            node('prev').addEventListener('click',()=>{if(page>1)loadPreview(page-1);});
            node('next').addEventListener('click',()=>{if(page<pages)loadPreview(page+1);});
        }
        // Enter in a preview control must never submit the separate source settings.
        root.addEventListener('keydown',e=>{
            if(e.key!=='Enter'||e.isComposing||e.target.tagName!=='INPUT'||e.target.type==='checkbox')return;
            e.preventDefault();if(!flag.disabled)loadPreview(1);
        });
    });
<?php }
