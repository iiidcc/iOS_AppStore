<?php
declare(strict_types=1);

function xgpMailHomeButton(bool $notice=false): string
{
    $label=$notice?'访问站点首页':'去首页激活';
    return <<<HTML
<table role="presentation" width="100%" border="0" cellpadding="0" cellspacing="0" style="width:100%;max-width:580px;margin:16px auto 0;">
  <tr>
    <td bgcolor="#414dca" align="center" style="background-color:#414dca;border-radius:9px;">
      <a href="{{url}}" style="display:block;padding:13px 16px;color:#ffffff;font-size:15px;line-height:22px;font-weight:700;text-decoration:none;">$label &nbsp;→</a>
    </td>
  </tr>
</table>
HTML;
}

function xgpMailLayout(bool $notice = false,bool $wrapNotice = false): string
{
    $content = $notice ? <<<'HTML'
          <h1 style="margin:0 0 16px;color:#162451;font-size:23px;line-height:32px;">站点公告</h1>
          <p style="margin:0 0 12px;">你好，感谢你订阅 {{site}} 的通知。</p>
          <p style="margin:0 0 22px;">这次想和你分享一条使用建议：购买后请保留下单邮箱和订单号，方便需要时查询订单。</p>
          <div style="background-color:#f0f4ff;border-left:4px solid #4654ce;padding:15px 18px;border-radius:6px;">
            <h2 style="margin:0 0 6px;font-size:16px;line-height:24px;color:#243575;">保护你的卡密</h2>
            <p style="margin:0;font-size:14px;line-height:24px;">发送截图前，请遮住邮箱地址、验证码和完整卡密。需要激活时，请从站点首页进入。</p>
          </div>
HTML
    : <<<'HTML'
          <h1 style="margin:0 0 10px;color:#162451;font-size:23px;line-height:32px;">支付成功，卡密已生成</h1>
          <p style="margin:0 0 20px;">你的 <strong>{{plan}}</strong> 已付款。复制下方卡密，在首页填写卡密和设备 UDID 即可激活。</p>
          <table role="presentation" width="100%" border="0" cellpadding="0" cellspacing="0" bgcolor="#eef2ff" style="width:100%;table-layout:fixed;background-color:#eef2ff;border:1px solid #d6defb;border-radius:12px;">
            <tr>
              <td align="center" style="padding:18px 14px;">
                <p style="margin:0 0 7px;color:#485895;font-size:13px;line-height:20px;">激活卡密</p>
                <div style="font-family:Consolas,monospace;font-size:21px;font-weight:700;line-height:30px;color:#2837a2;word-break:break-all;">{{card}}</div>
                <p style="margin:9px 0 0;color:#50608e;font-size:13px;line-height:21px;">授权时长：{{days}}</p>
              </td>
            </tr>
          </table>
__CARD_BUTTON__
          <p style="margin:10px 0 22px;color:#65718b;font-size:13px;line-height:21px;text-align:center;">请妥善保管卡密，不要将本邮件转发给他人。</p>
          <h2 style="margin:0 0 8px;font-size:16px;line-height:24px;color:#162451;">订单详情</h2>
          <table role="presentation" width="100%" border="0" cellpadding="0" cellspacing="0" style="width:100%;table-layout:fixed;color:#22304c;font-size:14px;line-height:22px;">
            <tr>
              <td width="80" valign="top" style="padding:10px 0;color:#65718b;border-top:1px solid #e7ebf4;">实付金额</td>
              <td align="right" style="padding:10px 0;border-top:1px solid #e7ebf4;font-size:16px;font-weight:700;">{{amount}}</td>
            </tr>
            <tr>
              <td valign="top" style="padding:10px 0;color:#65718b;border-top:1px solid #e7ebf4;">订单编号</td>
              <td align="right" style="padding:10px 0;border-top:1px solid #e7ebf4;word-break:break-all;">{{order_no}}</td>
            </tr>
            <tr>
              <td valign="top" style="padding:10px 0;color:#65718b;border-top:1px solid #e7ebf4;">支付时间</td>
              <td align="right" style="padding:10px 0;border-top:1px solid #e7ebf4;">{{paid_at}}</td>
            </tr>
          </table>
HTML;

    if ($notice && $wrapNotice) {
        $content = <<<'HTML'
          <h1 style="margin:0 0 16px;color:#162451;font-size:23px;line-height:32px;">__NOTICE_TITLE__</h1>
          <p style="margin:0 0 20px;">__NOTICE_COPY__</p>
HTML;
    }

    $layout = <<<'HTML'
<table role="presentation" width="100%" border="0" cellpadding="0" cellspacing="0" bgcolor="#f2f5fb" style="width:100%;table-layout:fixed;background-color:#f2f5fb;font-family:Arial,Microsoft YaHei,sans-serif;">
  <tr>
    <td align="center" style="padding:24px 10px;">
      <table role="presentation" width="100%" border="0" cellpadding="0" cellspacing="0" bgcolor="#ffffff" style="width:100%;max-width:580px;table-layout:fixed;background-color:#ffffff;border-radius:16px;">
        <tr>
          <td bgcolor="#1c2b61" style="padding:20px 22px;background-color:#1c2b61;border-radius:16px 16px 0 0;">
            <table role="presentation" width="100%" border="0" cellpadding="0" cellspacing="0" style="width:100%;table-layout:fixed;">
              <tr>
                <td width="52" valign="middle">
                  <img src="{{logo}}" alt="{{site}}" width="40" height="40" style="display:block;width:40px;height:40px;border-radius:10px;background-color:#ffffff;color:#1c2b61;font-size:10px;">
                </td>
                <td align="left" valign="middle" style="color:#ffffff;font-size:18px;line-height:25px;font-weight:700;word-break:break-all;">{{site}}</td>
                <td width="70" align="right" valign="middle" style="color:#d1dbff;font-size:13px;line-height:20px;">__KIND__</td>
              </tr>
            </table>
          </td>
        </tr>
        <tr>
          <td align="left" style="padding:25px 22px 24px;color:#354460;font-size:15px;line-height:26px;word-break:break-word;">
__CONTENT__
          </td>
        </tr>
        <tr>
          <td align="center" style="padding:16px 22px 18px;border-top:1px solid #e7ebf4;color:#65718b;font-size:12px;line-height:20px;word-break:break-all;">
            本邮件由 {{site}} 发送至 {{email}}
          </td>
        </tr>
      </table>
    </td>
  </tr>
</table>
HTML;
    $button=xgpMailHomeButton($notice);
    return strtr($layout, [
        '__KIND__' => $notice ? '订阅通知' : '购买通知',
        '__CONTENT__' => $notice ? $content."\n".$button : str_replace('__CARD_BUTTON__',$button,$content),
    ]);
}
