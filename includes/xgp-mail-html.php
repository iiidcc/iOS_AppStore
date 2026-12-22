<?php
declare(strict_types=1);

require_once __DIR__.'/xgp-brand.php';
require_once __DIR__.'/xgp-origin.php';
require_once __DIR__.'/xgp-mail-layout.php';

// The same configured public root is used by the web request and the CLI worker.
// Never use the buyer's Host header, referring page or a per-order link.
function xgpMailBrand($db=null): array {
    $settings=[];
    if ($db) {
        try {
            $settings=xgpMailSql($db,'SELECT name,value FROM '.$db->getTable('config').
                " WHERE name IN ('site_title','frontend_title','name','sourceicon')")->fetchAll(PDO::FETCH_KEY_PAIR);
        } catch (Throwable $e) { /* fall back to the built-in site identity */ }
    }
    $site=xgpBrandSetting($settings,['site_title','frontend_title','name'],$db?'软件源':'示例软件源');
    $site=trim(preg_replace('/[\x00-\x1F\x7F]/',' ',$site));
    $base=defined('SYSTEM_URL')?strtolower(rtrim(trim(SYSTEM_URL),'/')):($db?'':'https://example.org');
    $url=xgpSiteAuthority($base)!==''?$base.'/':'';
    $logo=xgpBrandIconUrl($settings['sourceicon']??'');
    if (str_starts_with($logo,'/')) $logo=$url.ltrim($logo,'/');
    return compact('site','url','logo');
}

function xgpMailEscape(string $value):string {
    return htmlspecialchars($value,ENT_QUOTES|ENT_SUBSTITUTE|ENT_HTML5,'UTF-8');
}

function xgpMailStyle(string $input):string {
    $safe=[];
    foreach (explode(';',$input) as $pair) {
        if (trim($pair)==='') continue;
        [$key,$value]=array_map('trim',explode(':',strtolower($pair),2)+[1=>'']);
        // Match the two site gradients only. No general CSS functions, URLs
        // or image sources; the adjacent solid color is the email fallback.
        if ($key==='background-image' &&
            preg_match('/\Alinear-gradient\(135deg, *(#ff6161|#7afffb), *(#ff6161|#7afffb)\)\z/',$value,$stops)
            && $stops[1]!==$stops[2]) {
            $safe[]=$key.':'.$value;
            continue;
        }
        if (!preg_match('/\A(?:background-color|color|font-(?:family|weight|size|style)|letter-spacing|line-height|text-(?:align|decoration)|vertical-align|word-break|overflow-wrap|white-space|table-layout|display|(?:max-|min-)?(?:height|width)|border(?:-(?:radius|collapse|spacing|color|width|style))?|(?:margin|padding|border)(?:-(?:top|right|bottom|left))?)\z/',$key)
            || !preg_match('/\A[ a-zA-Z0-9_.,%#\x22\x27\p{Han}-]{1,160}\z/u',$value)
            || ($key==='display'&&!in_array($value,['inline','block','inline-block','table','table-cell'],true))) {
            throw new InvalidArgumentException('请使用简单的邮件内联样式，例如 background-color、color、padding；不支持外部样式或脚本。');
        }
        $safe[]=$key.':'.$value;
    }
    return implode(';',$safe);
}

function xgpUpdateMailButton(): string {
    return str_replace(['{{url}}','访问站点首页'], ['{{update_url}}','查看系统更新'], xgpMailHomeButton(true));
}

function xgpMailLink(string $src,string $token,array $vars):string {
    if ($token==='{{url}}' && in_array($src,['{{apps_url}}','{{buy_url}}','{{claim_url}}','{{docs_url}}','{{activate_url}}','{{update_url}}','{{subscriptions_url}}'],true)
        && isset($vars[$src])) $token=$src;
    $dynamic=$src===$token;
    $url=$dynamic?$vars[$token]:$src;
    $parts=parse_url($url);
    if (!is_array($parts)||empty($parts['host'])||isset($parts['user'])||isset($parts['pass'])
        || !in_array(strtolower($parts['scheme']??''),$dynamic?['https','http']:['https'],true)
        || preg_match('/[\x00-\x20\x7F<>"{}]/',$url)||str_contains($url,chr(92))) {
        throw new InvalidArgumentException('请检查站点地址、Logo 和链接。首页用 {{url}}，站点图标用 {{logo}}，其他链接请用完整 HTTPS 地址。');
    }
    return $url;
}

// Parse the editor fragment once. Rebuild from a small email vocabulary, not
// raw HTML. Text substitutions never become links, CSS, or markup.
function xgpMailHtml(string $source,array $vars,bool $notice):array {
    if (!class_exists('DOMDocument')) throw new InvalidArgumentException('HTML 模板需要 PHP DOM 扩展，也可以选择纯文本。');
    if (!preg_match('//u',$source) || preg_match('~<\s*(?:[!?]|/?(?:html|head|body|meta|title|style|script|link|base|iframe|object|embed|svg|math|form)\b)~i',$source))
        throw new InvalidArgumentException('只需填写正文 HTML，使用内联样式，不要插入文档头、脚本或表单。');
    $dom=new DOMDocument();
    $ok=$dom->loadHTML('<!doctype html><html><head><meta charset="utf-8"></head><body>'.$source.'</body></html>',
        LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING);
    $root=$dom->getElementsByTagName('body')->item(0);
    if (!$ok||!$root) throw new InvalidArgumentException('无法解析 HTML 正文。');
    $otp=isset($vars['{{code}}']);
    $digest=isset($vars['{{subscriptions_url}}']);
    $plain=''; $nodes=0; $home=false; $hasCard=false;
    $walk=static function(DOMNode $node,int $depth) use (&$walk,&$plain,&$nodes,&$home,&$hasCard,$vars,$otp,$digest):string {
        if (++$nodes>1500||$depth>32) throw new InvalidArgumentException('模板过于复杂，请减少标签或嵌套。');
        if ($node->nodeType===XML_TEXT_NODE) {
            $text=$node->nodeValue;
            if (str_contains($text,'{{card}}')) $hasCard=true;
            $text=strtr($text,$vars);
            $plain.=preg_replace('/[\s\x{00a0}]+/u',' ',$text);
            return xgpMailEscape($text);
        }
        $tag=$node->nodeName;
        $allowed=['table','thead','tbody','tfoot','tr','th','td','p','br','img','a','div','h1','h2','h3','span',
            'strong','small','b','i','em','u','hr','ol','ul','li','blockquote','code','pre','center'];
        if (!($node instanceof DOMElement)||!in_array($tag,$allowed,true))
            throw new InvalidArgumentException('邮件不支持此 HTML 标签：'.$tag);
        if ($otp && $tag==='a') throw new InvalidArgumentException('验证码邮件不支持链接。');
        if (($otp || $digest) && $tag==='img' && $node->getAttribute('src')!=='{{logo}}')
            throw new InvalidArgumentException('请使用 {{logo}} 显示站点图标。');
        if ($digest && $tag==='a' && $node->getAttribute('href')!=='{{subscriptions_url}}')
            throw new InvalidArgumentException('异常简报只允许链接到 {{subscriptions_url}}。');
        $out='<'.$tag;
        $link='';
        foreach ($node->attributes as $attr) {
            $key=$attr->name;
            $v=trim($attr->value);
            if ($otp && str_contains($v,'{{code}}')) throw new InvalidArgumentException('验证码只能用于正文文字。');
            if ($key==='style') $v=xgpMailStyle($v);
            elseif ($key==='href' && $tag==='a') {
                if ($digest && $vars['{{subscriptions_url}}']==='') continue;
                $link=$v=xgpMailLink($v,'{{url}}',$vars);
                $destination = isset($vars['{{update_url}}']) ? $link===$vars['{{update_url}}']
                    : ($digest || $link===$vars['{{url}}'] || $link===($vars['{{activate_url}}']??null));
                if ($destination && trim($node->textContent)!=='') $home=true;
            } elseif ($key==='src' && $tag==='img') {
                if (($otp || $digest) && $vars['{{logo}}']==='') continue;
                $v=xgpMailLink($v,'{{logo}}',$vars);
            }
            elseif ($key==='alt' && $tag==='img' && !str_contains(str_replace('{{site}}','',$v),'{{'))
                $v=str_replace('{{site}}',$vars['{{site}}'],$v);
            elseif (!match ($key) {
                'width','height'=>(bool)preg_match('/^\d{1,4}%?$/D',$v),
                'cellpadding','cellspacing','border','colspan','rowspan'=>(bool)preg_match('/^\d{1,3}$/D',$v),
                'role'=>$v==='presentation',
                'dir'=>$otp && $tag==='strong' && $v==='ltr',
                'bgcolor'=>(bool)preg_match('/^#(?:[a-f0-9]{3}|[a-f0-9]{6})$/iD',$v),
                'align'=>in_array($v,['left','center','right'],true),
                'valign'=>in_array($v,['top','middle','bottom'],true),
                default=>false,
            }) throw new InvalidArgumentException('邮件不支持此属性或属性值：'.$key);
            $out.=' '.$key.'="'.xgpMailEscape($v).'"';
        }
        if (($otp || $digest) && $tag==='img' && $vars['{{logo}}']==='') return '';
        if ($tag==='a') {
            if ($digest && $vars['{{subscriptions_url}}']==='') return '';
            if ($link==='') throw new InvalidArgumentException('请为链接填写 href，例如 href="{{url}}"。');
            $out.=' target="_blank" rel="noopener noreferrer"';
        }
        $out.='>';
        $block=in_array($tag,['div','p','h1','h2','h3','tr','li','br','hr','pre','blockquote','table','center'],true);
        if ($block) $plain.="\n";
        if (in_array($tag,['br','img','hr'],true)) return $out;
        foreach ($node->childNodes as $child) $out.=$walk($child,$depth+1);
        if ($link!=='') $plain.=' '.$link;
        if ($tag==='td'||$tag==='th') $plain.=' ';
        if ($block) $plain.="\n";
        return $out.'</'.$tag.'>';
    };
    $fragment='';
    foreach ($root->childNodes as $child) $fragment.=$walk($child,1);
    if (!$notice&&!$hasCard) throw new InvalidArgumentException('请在正文的可见文字中保留 {{card}}。');
    if (trim($plain)==='') throw new InvalidArgumentException('请填写邮件正文。');
    if ($digest && !$home && $vars['{{subscriptions_url}}']==='') {
        $txt='请登录后台，进入「订阅源管理」查看详情。';
        $fragment.='<p>'.$txt.'</p>';
        $plain.="\n".$txt;
    } elseif (!$home && !$otp) {
        $extra=new DOMDocument();
        $button=xgpMailHomeButton($notice);
        if (isset($vars['{{event}}'],$vars['{{login}}'])) {
            $button=str_replace('访问站点首页',str_contains($vars['{{url}}'],'admin/affiliates.php')?'进入推广管理':'进入推广员中心',$button);
        }
        if ($digest) $button=xgpMailDigestButton('{{subscriptions_url}}','查看订阅源');
        if (isset($vars['{{activate_url}}'])) $button=str_replace('{{url}}','{{activate_url}}',$button);
        if (isset($vars['{{update_url}}'])) $button=xgpUpdateMailButton();
        $extra->loadHTML('<html><head><meta charset="utf-8"></head><body>'.$button.'</body></html>',LIBXML_NONET);
        $fragment.=$walk($extra->getElementsByTagName('table')->item(0),1);
    }
    $body=trim(preg_replace('/ *\n[ \n]*/',"\n",$plain));
    $html='<!doctype html><html lang="zh-CN"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>'
        .'<body style="margin:0;font-family:Arial,sans-serif;overflow-wrap:anywhere">'.$fragment.'</body></html>';
    if (max(strlen($body),strlen($html))>245760) throw new InvalidArgumentException('替换变量后邮件过长。');
    return compact('html','body');
}

// Only for an isolated preview. A custom template must not trigger third-party
// image requests in an administrator's browser or navigate the parent window.
function xgpMailPreviewDocument(string $html):string {
    // Embed only the bundled fallback mark, never fetch remote template images.
    $path=__DIR__.'/../assets/site-overlay/source-mark.svg';
    if (is_file($path) && is_readable($path) && filesize($path)<16384 && str_contains($html,'/assets/site-overlay/source-mark.svg')) {
        $mark=base64_encode((string)file_get_contents($path));
        $html=preg_replace('~(<img\b[^>]*\bsrc=")https?://[^/"]+/assets/site-overlay/source-mark\.svg"~i',
            '$1data:image/svg+xml;base64,'.$mark.'"',$html);
    }
    $guard=<<<'HTML'
<meta name="referrer" content="no-referrer"><meta http-equiv="Content-Security-Policy" content="default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'">
<style>a{pointer-events:none}</style>
HTML;
    return str_replace('<head>','<head>'.$guard,$html);
}
