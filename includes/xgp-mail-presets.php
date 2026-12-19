<?php
declare(strict_types=1);

require_once __DIR__.'/xgp-mail-layout.php';

// Mirror the application's header, shortcut colors and action buttons in
// self-contained email HTML. No site CSS, JavaScript or remote fonts needed.
function xgpMailSiteFrame(string $badge,string $content,string $action,string $url,bool $showRecipient=true): string
{
    $recipient=$showRecipient?' &nbsp;·&nbsp; 发送至 {{email}}':'';
    $button=$action===''?'':<<<HTML
          <table role="presentation" width="100%" border="0" cellpadding="0" cellspacing="0" style="width:100%;table-layout:fixed;">
            <tr><td align="center" bgcolor="#253c43" style="background-color:#253c43;border-radius:24px;">
              <a href="$url" style="display:block;padding:12px;color:#ffffff;text-decoration:none;font-size:15px;line-height:22px;font-weight:700;">$action &nbsp;→</a>
            </td></tr>
          </table>
HTML;
    return <<<HTML
<table role="presentation" width="100%" border="0" cellpadding="0" cellspacing="0" bgcolor="#f4f5f7" style="width:100%;table-layout:fixed;background-color:#f4f5f7;font-family:Arial,Microsoft YaHei,sans-serif;color:#1f2933;">
  <tr><td align="center" style="padding:18px 10px 20px;">
    <table role="presentation" width="100%" border="0" cellpadding="0" cellspacing="0" style="width:100%;max-width:600px;table-layout:fixed;">
      <tr>
        <td align="center" bgcolor="#c7e4e5" style="padding:22px 16px;background-color:#c7e4e5;background-image:linear-gradient(135deg,#ff6161,#7afffb);border-radius:24px;color:#1f2933;">
          <img src="{{logo}}" alt="{{site}}" width="50" height="50" style="display:block;width:50px;height:50px;border:2px solid #ffffff;border-radius:15px;background-color:#ffffff;color:#253c43;font-size:11px;">
          <p style="margin:10px 0 9px;font-size:23px;line-height:31px;font-weight:700;word-break:break-all;">{{site}}</p>
          <span style="display:inline-block;padding:4px 15px;font-size:12px;line-height:18px;letter-spacing:1px;font-weight:700;color:#253c43;background-color:#ffffff;border-radius:20px;">$badge</span>
        </td>
      </tr>
      <tr><td height="14" style="height:14px;line-height:14px;font-size:1px;">&nbsp;</td></tr>
      <tr>
        <td align="left" bgcolor="#ffffff" style="padding:22px 18px;background-color:#ffffff;border:1px solid #e7eaf0;border-radius:24px;font-size:15px;line-height:25px;color:#475362;word-break:break-word;overflow-wrap:anywhere;">
$content
$button
        </td>
      </tr>
      <tr><td align="center" style="padding:16px 10px 0;font-size:12px;line-height:19px;color:#606b7a;word-break:break-all;">© {{year}} {{site}}$recipient</td></tr>
    </table>
  </td></tr>
</table>
HTML;
}

// All three deliveries use the same visual structure. Only show facts
// corresponding to the actual source; a grant or a claim is not a payment.
function xgpMailSiteCard(string $kind): array
{
    [$badge,$subject,$heading,$intro,$facts,$guide,$lookup,$url]=match ($kind) {
        'paid'=>[
            '购买成功','【{{site}}】{{plan}} 购买成功','请查收你的激活卡密',
            '{{email_name}}，你好！你的 {{plan}} 已付款，授权从首次激活开始计算。',
            ['授权套餐'=>'{{plan}}','授权时长'=>'{{days}}','实付金额'=>'{{amount}}','付款时间'=>'{{paid_at}}','订单编号'=>'{{order_no}}'],
            '复制卡密，在首页填写要授权的设备 UDID。','我的订单 → 购买记录','{{url}}',
        ],
        'claim'=>[
            '活动领取','【{{site}}】{{type}} 领取成功','你的 {{type}} 已领取',
            '{{email_name}}，你好！请在领取时登记的设备上使用这张卡密。',
            ['领取活动'=>'{{activity}}','授权时长'=>'{{term}}','领取设备'=>'{{device}}','领取时间'=>'{{claimed_at}}'],
            '复制卡密，使用领取时填写的 UDID 激活。','我的订单 → 领取记录','{{activate_url}}',
        ],
        'grant'=>[
            '专属发卡','【{{site}}】请查收你的 {{plan}} 卡密','你的卡密已送达',
            '{{email_name}}，你好！管理员为你发放了 {{plan}}，首次激活时绑定设备并开始计时。',
            ['授权套餐'=>'{{plan}}','授权时长'=>'{{term}}','发放时间'=>'{{issued_at}}'],
            '复制卡密，在首页填写要授权的设备 UDID。','我的订单 → 领取记录','{{activate_url}}',
        ],
    };
    $rows='';
    $text="{{site}} · $badge\n$heading\n$intro\n\n激活卡密：{{card}}\n\n";
    foreach ($facts as $label=>$value) {
        $rows.=<<<HTML
            <tr>
              <td width="74" valign="top" style="padding:5px 0;color:#606b7a;">$label</td>
              <td align="right" style="padding:5px 0;color:#1f2933;font-weight:600;word-break:break-all;">$value</td>
            </tr>
HTML;
        $text.="{$label}：{$value}\n";
    }
    $help="在「{$lookup}」验证收件邮箱后，可找回或补发原卡。请勿转发此邮件。";
    $body=<<<HTML
          <h1 style="margin:0 0 6px;font-size:21px;line-height:30px;color:#1f2933;">$heading</h1>
          <p style="margin:0 0 16px;">$intro</p>
          <div style="padding:14px 8px;margin:0 0 12px;background-color:#c7e4e5;background-image:linear-gradient(135deg,#7afffb,#ff6161);border-radius:16px;text-align:center;color:#142731;">
            <p style="margin:0 0 4px;font-size:13px;line-height:20px;">激活卡密</p>
            <strong style="display:block;font-size:16px;font-family:Consolas,monospace;line-height:24px;word-break:break-all;">{{card}}</strong>
          </div>
          <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="width:100%;table-layout:fixed;font-size:14px;line-height:22px;">
$rows
          </table>
          <p style="margin:12px 0 5px;border-top:1px solid #e7eaf0;padding:13px 0 0;font-size:14px;line-height:23px;color:#253c43;">$guide 已激活则无需重复操作。</p>
          <p style="margin:0 0 17px;font-size:13px;line-height:22px;color:#606b7a;">$help</p>
HTML;
    $text.="\n$guide 已激活则无需重复操作。\n前往激活：$url\n\n$help\n收件邮箱：{{email}}";
    return ['label'=>'站点同款','subject'=>$subject,'body'=>xgpMailSiteFrame($badge,$body,'前往激活',$url),'text'=>$text];
}

function xgpMailSiteNotice(bool $wrap=false): string
{
    $title=$wrap?'__NOTICE_TITLE__':'从应用中心找到你需要的应用';
    $copy=$wrap?'__NOTICE_COPY__':'{{email_name}}，你好！在应用中心可以按名称搜索应用，打开详情查看版本和更新说明。第一次添加软件源？使用文档里有各个签名工具的订阅步骤。';
    $body=<<<HTML
          <p style="margin:0 0 8px;font-size:13px;line-height:20px;color:#606b7a;">{{date}} &nbsp;·&nbsp; {{weekday}}</p>
          <h1 style="margin:0 0 12px;font-size:21px;line-height:30px;color:#1f2933;">$title</h1>
          <p style="margin:0 0 20px;line-height:26px;">$copy</p>
          <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="width:100%;table-layout:fixed;">
            <tr>
              <td width="50%" align="center" style="padding:0 5px 14px 0;">
                <a href="{{apps_url}}" style="display:block;padding:12px 4px;border-radius:14px;background-color:#c7e4e5;background-image:linear-gradient(135deg,#7afffb,#ff6161);color:#142731;font-weight:700;font-size:14px;text-decoration:none;">应用中心 &nbsp;↗</a>
              </td>
              <td width="50%" align="center" style="padding:0 0 14px 5px;">
                <a href="{{docs_url}}" style="display:block;padding:12px 4px;border-radius:14px;background-color:#c7e4e5;background-image:linear-gradient(135deg,#7afffb,#ff6161);color:#142731;font-weight:700;font-size:14px;text-decoration:none;">使用文档 &nbsp;↗</a>
              </td>
            </tr>
          </table>
HTML;
    return xgpMailSiteFrame('站点公告',$body,'访问站点首页','{{url}}');
}

/**
 * Built-in copy only. The editor receives independent HTML and text drafts.
 * The normal mail renderer resolves {{...}} for each recipient at delivery.
 */
function xgpMailPresets(bool $notice, bool $claim = false, bool $grant = false): array
{
    $activate = !$notice && ($claim || $grant);
    $wrap = static function (string $tag, string $bg, string $ink, string $accent, string $content, bool $center = false) use ($notice,$activate): string {
        $action = $notice ? '访问站点首页' : ($activate ? '前往激活' : '去首页激活');
        $destination = $activate ? '{{activate_url}}' : '{{url}}';
        $logo = '<img src="{{logo}}" alt="{{site}}" width="38" height="38" style="display:block;width:38px;height:38px;border-radius:10px;background-color:#ffffff;color:#253350;font-size:10px;">';
        $heading = $center ? <<<HTML
          <td align="center" bgcolor="$ink" style="padding:24px 20px 20px;background-color:$ink;border-radius:16px 16px 0 0;color:#ffffff;">
            $logo
            <p style="margin:9px 0 0;font-size:17px;line-height:24px;font-weight:700;word-break:break-all;">{{site}}</p>
            <p style="margin:4px 0 0;font-size:12px;letter-spacing:2px;line-height:20px;">$tag</p>
          </td>
HTML
        : <<<HTML
          <td style="padding:20px 22px;border-top:5px solid $accent;border-bottom:1px solid $bg;border-radius:16px 16px 0 0;">
            <table role="presentation" width="100%" border="0" cellpadding="0" cellspacing="0" style="width:100%;table-layout:fixed;">
              <tr>
                <td width="48" valign="middle">$logo</td>
                <td valign="middle" align="left" style="color:$ink;font-weight:700;font-size:17px;line-height:24px;word-break:break-all;">{{site}}</td>
                <td width="70" valign="middle" align="right"><span style="display:inline-block;background-color:$bg;color:$ink;padding:4px 8px;border-radius:6px;font-size:12px;line-height:18px;">$tag</span></td>
              </tr>
            </table>
          </td>
HTML;
        $foot = $notice ? '© {{year}} {{site}} · 发送至 {{email}}' : '{{site}} · 收件邮箱 {{email}}';
        return <<<HTML
<table role="presentation" width="100%" border="0" cellpadding="0" cellspacing="0" bgcolor="$bg" style="width:100%;table-layout:fixed;background-color:$bg;font-family:Arial,Microsoft YaHei,sans-serif;">
  <tr>
    <td align="center" style="padding:22px 10px;">
      <table role="presentation" width="100%" border="0" cellpadding="0" cellspacing="0" bgcolor="#ffffff" style="width:100%;max-width:580px;table-layout:fixed;background-color:#ffffff;border-radius:16px;">
        <tr>
$heading
        </tr>
        <tr>
          <td align="left" style="padding:24px 22px;color:#334155;font-size:15px;line-height:26px;word-break:break-word;">
$content
            <table role="presentation" width="100%" border="0" cellpadding="0" cellspacing="0" style="width:100%;margin:22px 0 0;">
              <tr>
                <td align="center" bgcolor="$accent" style="border-radius:10px;background-color:$accent;">
                  <a href="$destination" style="display:block;color:#ffffff;font-size:15px;font-weight:700;line-height:22px;padding:13px 12px;text-decoration:none;">$action &nbsp;→</a>
                </td>
              </tr>
            </table>
          </td>
        </tr>
        <tr>
          <td align="center" style="border-top:1px solid $bg;padding:16px 22px;color:#64748b;word-break:break-all;font-size:12px;line-height:20px;">$foot</td>
        </tr>
      </table>
    </td>
  </tr>
</table>
HTML;
    };

    if ($grant && !$notice) {
        $details = <<<'HTML'
            <table role="presentation" width="100%" border="0" cellpadding="0" cellspacing="0" style="width:100%;table-layout:fixed;font-size:14px;line-height:22px;">
              <tr><td width="76" valign="top" style="padding:5px 0;color:#64748b;">授权套餐</td><td align="right" style="padding:5px 0;font-weight:700;word-break:break-all;">{{plan}}</td></tr>
              <tr><td valign="top" style="padding:5px 0;color:#64748b;">授权时长</td><td align="right" style="padding:5px 0;font-weight:700;">{{term}}</td></tr>
              <tr><td valign="top" style="padding:5px 0;color:#64748b;">发放时间</td><td align="right" style="padding:5px 0;">{{issued_at}}</td></tr>
            </table>
HTML;
        $guide = '复制卡密，前往激活页填写要授权的设备 UDID。授权从首次激活开始，已激活则无需重复操作。';
        $lookup = '验证收件邮箱后，可在「我的订单 → 领取记录」找回或补发卡密。请勿转发这封邮件。';
        $help = '<p style="margin:16px 0 0;padding:16px 0 0;border-top:1px solid #e2e8f0;font-size:14px;line-height:23px;">'.$guide.'</p>'
            .'<p style="margin:8px 0 0;font-size:13px;line-height:21px;color:#52637b;">'.$lookup.'</p>';
        $mist = <<<'HTML'
            <h1 style="margin:0 0 8px;font-size:23px;line-height:32px;color:#203764;">你的卡密已送达</h1>
            <p style="margin:0 0 16px;">{{email_name}}，你好！这是 {{site}} 为你发放的卡密。</p>
            <div style="margin:0 0 16px;padding:16px;border-left:4px solid #3459b7;border-radius:8px;background-color:#eef3ff;">
              <span style="font-size:13px;line-height:20px;color:#3655a0;">激活卡密</span>
              <strong style="display:block;margin-top:4px;font-size:20px;line-height:28px;font-family:Consolas,monospace;word-break:break-all;color:#173563;">{{card}}</strong>
            </div>
HTML;
        $leaf = <<<'HTML'
            <div style="margin:0 0 16px;background-color:#f1faf6;border:1px solid #cce6dc;border-radius:12px;text-align:center;">
              <h1 style="margin:0;padding:14px 10px;font-size:18px;line-height:26px;color:#105343;border-bottom:1px dashed #98c7b8;">请查收你的激活卡密</h1>
              <div style="padding:20px 14px;font-size:20px;line-height:28px;font-family:Consolas,monospace;font-weight:700;word-break:break-all;color:#075244;">{{card}}</div>
            </div>
HTML;
        $text = "\n\n卡密：{{card}}\n授权套餐：{{plan}}\n授权时长：{{term}}\n发放时间：{{issued_at}}\n\n".$guide."\n前往激活：{{activate_url}}\n\n".$lookup."\n{{site}} · 收件邮箱 {{email}}";
        return [
            'mist'=>[
                'label'=>'雾蓝信笺','subject'=>'【{{site}}】请查收你的 {{plan}} 卡密',
                'body'=>$wrap('卡密发放','#eaf0fc','#203764','#3459b7',$mist.$details.$help),
                'text'=>'{{email_name}}，你好！这是 {{site}} 为你发放的卡密。'.$text,
            ],
            'leaf'=>[
                'label'=>'松青礼卡','subject'=>'{{site}} · 你的激活卡密已送达',
                'body'=>$wrap('专属礼卡','#e9f5f0','#104c40','#08715d',$leaf.$details.$help,true),
                'text'=>'请查收你的激活卡密。'.$text,
            ],
            'site'=>xgpMailSiteCard('grant'),
        ];
    }

    if ($claim && !$notice) {
        $details = <<<'HTML'
            <table role="presentation" width="100%" border="0" cellpadding="0" cellspacing="0" style="width:100%;table-layout:fixed;font-size:14px;line-height:22px;">
              <tr><td width="76" valign="top" style="padding:5px 0;color:#64748b;">领取活动</td><td align="right" style="padding:5px 0;font-weight:700;">{{activity}}</td></tr>
              <tr><td valign="top" style="padding:5px 0;color:#64748b;">领取设备</td><td align="right" style="padding:5px 0;word-break:break-all;">{{device}}</td></tr>
              <tr><td valign="top" style="padding:5px 0;color:#64748b;">领取时间</td><td align="right" style="padding:5px 0;">{{claimed_at}}</td></tr>
            </table>
HTML;
        $help = '<p style="margin:16px 0 0;color:#52637b;font-size:13px;line-height:22px;">请使用领取时登记的设备激活。授权从首次激活时开始，已激活则无需重复操作。请勿转发卡密。</p>';
        $jade = <<<'HTML'
            <h1 style="margin:0 0 8px;font-size:23px;line-height:32px;color:#07484a;">卡密领取成功</h1>
            <p style="margin:0 0 18px;">{{email_name}}，你好！你的 {{type}} 已领取，请保存好下方卡密。</p>
            <div style="padding:16px 18px;margin:0 0 16px;border-left:4px solid #00796f;border-radius:8px;background-color:#edf9f6;">
              <span style="font-size:13px;color:#236961;">授权时长 · {{term}}</span>
              <strong style="display:block;margin-top:4px;color:#07484a;font-size:21px;line-height:30px;font-family:Consolas,monospace;word-break:break-all;">{{card}}</strong>
            </div>
HTML;
        $ticket = <<<'HTML'
            <div style="margin:0 0 18px;background-color:#eff4ff;border:1px solid #d1def6;border-radius:14px;text-align:center;">
              <div style="padding:17px 12px;border-bottom:2px dashed #b6cbee;">
                <span style="letter-spacing:2px;color:#44679e;font-size:13px;">领取成功</span>
                <h1 style="margin:4px 0 0;color:#182f60;font-size:21px;line-height:30px;">{{type}} · {{term}}</h1>
              </div>
              <div style="padding:18px 14px;">
                <strong style="font-family:Consolas,monospace;color:#234989;word-break:break-all;font-size:21px;line-height:30px;">{{card}}</strong>
              </div>
            </div>
HTML;
        $brief = <<<'HTML'
            <h1 style="margin:0 0 15px;font-size:21px;line-height:30px;color:#603016;">已领取 {{type}}</h1>
            <p style="margin:0 0 6px;color:#895023;">激活卡密 · {{term}}</p>
            <p style="margin:0 0 14px;padding:0 0 16px;border-bottom:1px solid #f2dcc3;font-family:Consolas,monospace;color:#603016;font-weight:700;word-break:break-all;font-size:19px;line-height:28px;">{{card}}</p>
HTML;
        $text = "\n\n卡密：{{card}}\n授权时长：{{term}}\n领取活动：{{activity}}\n领取设备：{{device}}\n领取时间：{{claimed_at}}\n\n请使用领取时登记的设备激活。授权从首次激活时开始，已激活则无需重复操作。请勿转发卡密。\n前往激活：{{activate_url}}\n{{site}} · 收件邮箱 {{email}}";
        return [
            'jade'=>[
                'label'=>'青瓷礼卡','subject'=>'【{{site}}】{{type}} 领取成功',
                'body'=>$wrap('活动领卡','#e5f5f1','#07484a','#00796f',$jade.$details.$help),
                'text'=>"{{email_name}}，你好！你的 {{type}} 已领取。".$text,
            ],
            'ticket'=>[
                'label'=>'深蓝票券','subject'=>'{{site}} · 请查收你的 {{type}} 领取凭证',
                'body'=>$wrap('领取凭证','#edf2fc','#182f60','#285ab6',$ticket.$details.$help,true),
                'text'=>'{{site}} · {{type}} 领取凭证'.$text,
            ],
            'brief'=>[
                'label'=>'琥珀简报','subject'=>'【{{site}}】已领取 {{type}} · 激活信息',
                'body'=>$wrap('领取详情','#fff4e7','#603016','#99500d',$brief.$details.$help),
                'text'=>'已领取 {{type}}，请核对以下信息。'.$text,
            ],
            'site'=>xgpMailSiteCard('claim'),
        ];
    }

    if (!$notice) {
        $simple = <<<'HTML'
            <h1 style="margin:0 0 8px;color:#103e37;font-size:23px;line-height:32px;">这是你的激活卡密</h1>
            <p style="margin:0 0 18px;">{{plan}} 已付款，授权时长为 <strong>{{days}}</strong>。</p>
            <div style="padding:17px 16px;border-left:4px solid #087663;background-color:#ebf8f4;border-radius:6px;color:#075847;font-family:Consolas,monospace;font-size:20px;font-weight:700;line-height:30px;word-break:break-all;">{{card}}</div>
            <p style="margin:14px 0 20px;font-size:14px;">复制卡密，前往首页填写设备 UDID 并激活。请勿转发此邮件。</p>
            <div style="padding:16px 0 0;border-top:1px solid #dee9e6;font-size:13px;line-height:24px;color:#546b66;">
              实付金额　<strong style="color:#103e37;">{{amount}}</strong><br>
              付款时间　{{paid_at}}<br>
              订单编号　<span style="word-break:break-all;">{{order_no}}</span>
            </div>
HTML;
        $modern = <<<'HTML'
            <div style="background-color:#f2efff;border-radius:14px;text-align:center;">
              <div style="padding:20px 16px 17px;border-bottom:2px dashed #cdc2f4;">
                <h1 style="margin:0 0 6px;color:#352a69;font-size:23px;line-height:31px;">{{plan}}</h1>
                <span style="color:#584492;font-size:14px;">已付款　·　授权 {{days}}</span>
              </div>
              <div style="padding:18px 16px 21px;">
                <p style="margin:0 0 5px;color:#6856a3;letter-spacing:2px;font-size:13px;">激活卡密</p>
                <strong style="display:block;color:#4626a1;font-size:22px;line-height:31px;font-family:Consolas,monospace;word-break:break-all;">{{card}}</strong>
              </div>
            </div>
            <p style="margin:12px 0 20px;color:#645f7e;text-align:center;font-size:13px;line-height:22px;">仅供本人使用，请勿分享卡密。</p>
            <table role="presentation" width="100%" border="0" cellpadding="0" cellspacing="0" style="width:100%;table-layout:fixed;font-size:14px;line-height:22px;">
              <tr><td width="72" valign="top" style="padding:6px 0;color:#716995;">实付金额</td><td align="right" style="padding:6px 0;color:#352a69;font-size:18px;font-weight:700;">{{amount}}</td></tr>
              <tr><td valign="top" style="padding:6px 0;color:#716995;">支付时间</td><td align="right" style="padding:6px 0;">{{paid_at}}</td></tr>
              <tr><td valign="top" style="padding:6px 0;color:#716995;">订单编号</td><td align="right" style="padding:6px 0;word-break:break-all;">{{order_no}}</td></tr>
            </table>
HTML;
        return [
            'brand' => [
                'label'=>'品牌经典',
                'subject'=>'【{{site}}】{{plan}} 购买成功',
                'body'=>xgpMailLayout(false),
                'text'=>"你好，{{email}}：\n\n你的 {{plan}} 已付款，卡密如下：\n{{card}}\n\n授权时长：{{days}}\n订单号：{{order_no}}\n实付：{{amount}}\n付款确认：{{paid_at}}\n\n请妥善保存卡密，不要转发此邮件。\n{{site}}\n前往首页激活：{{url}}",
            ],
            'simple' => [
                'label'=>'清新简约',
                'subject'=>'{{site}} · 你的 {{plan}} 激活信息',
                'body'=>$wrap('激活信息','#e6f4ef','#103e37','#087663',$simple),
                'text'=>"{{site}} · {{plan}} 已付款\n\n激活卡密：{{card}}\n授权时长：{{days}}\n首页激活：{{url}}\n\n实付金额：{{amount}}\n付款时间：{{paid_at}}\n订单编号：{{order_no}}\n\n请妥善保管，不要转发此邮件。\n收件邮箱：{{email}}",
            ],
            'modern' => [
                'label'=>'紫罗兰票券',
                'subject'=>'【{{site}}】{{plan}} 已支付 · 请查收激活凭证',
                'body'=>$wrap('激活凭证','#eeeafd','#352a69','#5b3dc9',$modern,true),
                'text'=>"{{site}} · 激活凭证\n{{plan}} / {{days}}\n\n{{card}}\n\n仅供本人使用，请勿分享卡密。\n实付金额：{{amount}}\n支付时间：{{paid_at}}\n订单编号：{{order_no}}\n收件邮箱：{{email}}\n\n去首页激活：{{url}}",
            ],
            'site'=>xgpMailSiteCard('paid'),
        ];
    }

    $news = <<<'HTML'
            <p style="margin:0 0 8px;color:#536b9b;font-size:13px;line-height:20px;">{{date}}　·　{{weekday}}</p>
            <h1 style="margin:0 0 16px;font-size:24px;line-height:33px;color:#193667;">来自 {{site}} 的一封信</h1>
            <p style="margin:0 0 14px;">{{email_name}}，你好！感谢你使用 {{site}}。</p>
            <p style="margin:0 0 20px;">这封信为你整理了两个常用入口。想找一款应用，或是第一次添加软件源时，可以从这里开始。</p>
            <div style="padding:16px 18px;border-left:4px solid #285ab6;background-color:#eef4ff;border-radius:6px;">
              <a href="{{apps_url}}" style="font-weight:700;color:#214c9b;text-decoration:none;">应用中心 →</a>
              <p style="margin:3px 0 14px;font-size:14px;">浏览应用，查看版本和介绍。</p>
              <a href="{{docs_url}}" style="font-weight:700;color:#214c9b;text-decoration:none;">使用文档 →</a>
              <p style="margin:3px 0 0;font-size:14px;">了解订阅方式和常见问题。</p>
            </div>
HTML;
    $update = <<<'HTML'
            <h1 style="margin:0 0 8px;color:#074a4e;font-size:23px;line-height:32px;">查看近期更新的应用</h1>
            <p style="margin:0 0 18px;">{{email_name}}，你好！打开应用中心，看看常用的应用有没有新版本。</p>
            <table role="presentation" width="100%" border="0" cellpadding="0" cellspacing="0" style="width:100%;table-layout:fixed;background-color:#edf9f8;border-radius:12px;">
              <tr>
                <td width="54" align="center" valign="top" style="padding:18px 0 0;color:#006960;font-size:24px;font-weight:700;">↑</td>
                <td style="padding:18px 16px 18px 0;">
                  <h2 style="margin:0 0 4px;font-size:17px;color:#074a4e;">应用中心</h2>
                  <p style="margin:0 0 9px;color:#386563;font-size:14px;line-height:23px;">搜索应用名称，核对版本号与更新说明，再决定是否更新。</p>
                  <a href="{{apps_url}}" style="color:#006960;font-weight:700;">查看应用列表 →</a>
                </td>
              </tr>
            </table>
            <p style="margin:17px 0 0;font-size:13px;color:#4c6e6c;">更新前请先备份重要数据，并确认设备系统版本符合要求。</p>
HTML;
    $maintenance = <<<'HTML'
            <h1 style="margin:0 0 8px;font-size:23px;line-height:32px;color:#663516;">站点维护提醒</h1>
            <p style="margin:0 0 18px;">{{email_name}}，你好！维护期间，如果页面暂时无法打开或订阅未能刷新，请稍后再试。</p>
            <div style="padding:16px 18px;background-color:#fff6e7;border:1px solid #f1d5a7;border-radius:10px;">
              <h2 style="margin:0 0 8px;font-size:16px;color:#834009;">维护期间怎么做？</h2>
              <p style="margin:0 0 8px;">保留当前订阅，不必反复移除或添加软件源。</p>
              <p style="margin:0;">访问恢复后，重新打开客户端并刷新应用列表。</p>
            </div>
            <p style="margin:16px 0 0;font-size:14px;">如需核对设置，请查看 <a href="{{docs_url}}" style="color:#934607;font-weight:700;">使用文档</a>。</p>
            <small style="display:block;margin:12px 0 0;font-size:13px;color:#786553;">发信时间：{{date}} {{time}}</small>
HTML;
    $event = <<<'HTML'
            <div style="text-align:center;background-color:#fff1f4;border:1px solid #f4cfda;border-radius:14px;">
              <div style="padding:21px 16px;border-bottom:2px dashed #e8b7c8;">
                <span style="color:#a72f57;font-size:13px;letter-spacing:2px;">用户邀请函</span>
                <h1 style="margin:7px 0 0;color:#76203e;font-size:23px;line-height:32px;">来看看站内活动</h1>
              </div>
              <div style="padding:19px 16px 22px;">
                <p style="margin:0 0 12px;color:#72364c;">{{email_name}}，欢迎到活动页查看当前可参与的活动。</p>
                <a href="{{claim_url}}" style="font-weight:700;color:#a12552;text-decoration:underline;">查看活动与参与条件 →</a>
              </div>
            </div>
            <p style="margin:16px 0 0;font-size:13px;line-height:22px;color:#785668;text-align:center;">开放时间、名额及参与规则以活动页显示为准。</p>
HTML;
    $tips = <<<'HTML'
            <h1 style="margin:0 0 8px;color:#123d61;font-size:23px;line-height:32px;">三步添加软件源</h1>
            <p style="margin:0 0 18px;">{{email_name}}，你好！准备好常用的签名工具，跟着下面三步完成订阅。</p>
            <div style="border-top:1px solid #d2e5f1;padding:14px 0;">
              <strong style="color:#04618e;">01　打开站点首页</strong>
              <p style="margin:4px 0 0;font-size:14px;">在手机浏览器中打开首页，找到「添加软件源」。</p>
            </div>
            <div style="border-top:1px solid #d2e5f1;padding:14px 0;">
              <strong style="color:#04618e;">02　选择签名工具</strong>
              <p style="margin:4px 0 0;font-size:14px;">选择已安装的工具，按客户端提示确认添加。</p>
            </div>
            <div style="border-top:1px solid #d2e5f1;padding:14px 0;">
              <strong style="color:#04618e;">03　刷新订阅</strong>
              <p style="margin:4px 0 0;font-size:14px;">在工具的订阅列表中查看软件源，刷新后浏览应用。</p>
            </div>
            <p style="margin:4px 0 0;font-size:14px;">还有疑问？<a href="{{docs_url}}" style="color:#04618e;font-weight:700;">查看使用文档 →</a></p>
HTML;
    return [
        'news' => [
            'label'=>'站点公告',
            'subject'=>'【{{site}}】站点公告 · {{date}}',
            'body'=>$wrap('站点公告','#eaf1fc','#193667','#285ab6',$news),
            'text'=>"{{email_name}}，你好！\n感谢你使用 {{site}}。以下是两个常用入口：\n\n应用中心：{{apps_url}}\n使用文档：{{docs_url}}\n\n访问站点首页：{{url}}\n{{date}} · {{weekday}}",
        ],
        'update' => [
            'label'=>'应用更新',
            'subject'=>'【{{site}}】查看近期应用更新',
            'body'=>$wrap('应用更新','#e4f5f3','#064b4b','#007367',$update,true),
            'text'=>"{{email_name}}，你好！\n前往 {{site}} 的应用中心，查看常用应用的版本与更新说明。\n\n应用中心：{{apps_url}}\n更新前请先备份重要数据，并确认设备系统版本符合要求。\n\n站点首页：{{url}}",
        ],
        'maintenance' => [
            'label'=>'维护通知',
            'subject'=>'【{{site}}】站点维护提醒',
            'body'=>$wrap('维护通知','#fff1d9','#663516','#99500d',$maintenance),
            'text'=>"{{email_name}}，你好！\n维护期间，如果站点暂时无法访问或订阅无法刷新，请稍后再试。保留当前订阅，访问恢复后再刷新应用列表。\n\n使用文档：{{docs_url}}\n站点首页：{{url}}\n{{site}} · {{date}} {{time}}",
        ],
        'event' => [
            'label'=>'活动通知',
            'subject'=>'【{{site}}】邀请你了解站内活动',
            'body'=>$wrap('活动通知','#fbeaf0','#752244','#ad305e',$event,true),
            'text'=>"{{email_name}}，你好！\n欢迎前往 {{site}} 活动页查看当前可参与的活动。\n活动入口：{{claim_url}}\n\n开放时间、名额及参与规则以活动页显示为准。\n访问站点首页：{{url}}",
        ],
        'tips' => [
            'label'=>'使用指南',
            'subject'=>'【{{site}}】使用指南 · 三步添加软件源',
            'body'=>$wrap('使用指南','#e5f3fc','#123d61','#096b9b',$tips),
            'text'=>"{{email_name}}，你好！\n1. 在手机浏览器中打开 {{site}} 首页，找到「添加软件源」。\n2. 选择已安装的签名工具，按提示确认添加。\n3. 在工具里刷新订阅列表，浏览应用。\n\n站点首页：{{url}}\n使用文档：{{docs_url}}",
        ],
        'site'=>[
            'label'=>'站点同款',
            'subject'=>'【{{site}}】应用中心与订阅指南',
            'body'=>xgpMailSiteNotice(),
            'text'=>"{{site}} · 站点公告\n{{date}} · {{weekday}}\n\n{{email_name}}，你好！\n在应用中心可以按名称搜索应用，打开详情查看版本和更新说明。第一次添加软件源？使用文档里有各个签名工具的订阅步骤。\n\n应用中心：{{apps_url}}\n使用文档：{{docs_url}}\n站点首页：{{url}}",
        ],
    ];
}
