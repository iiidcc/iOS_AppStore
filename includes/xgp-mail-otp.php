<?php
declare(strict_types=1);
require_once __DIR__.'/xgp-mail-html.php';

// Verification is not a card delivery. There is deliberately no order link,
// activation button, or one-time code in the subject or preview text.
function xgpMailOtp(array $brand, #[\SensitiveParameter] string $pin): array
{
    if (!preg_match('/\A[0-9]{6}\z/', $pin)) throw new InvalidArgumentException('验证码必须为六位数字。');
    $site = trim((string)preg_replace('/[\p{Cc}\x{2028}\x{2029}]+/u', ' ', (string)($brand['site'] ?? '')));
    $site = preg_match('/\A.{1,60}/us', $site, $matched) ? trim($matched[0]) : '软件源';
    $subject = $site . ' · 邮箱验证码';
    $body = "本次验证码：" . $pin . "\n\n请在 5 分钟内返回刚才的页面输入验证码。"
        . "\n此验证码仅用于在「" . $site . "」购买卡密、领取卡密或查询订单时验证邮箱。"
        . "\n\n请勿向他人透露验证码。如果不是你本人操作，请忽略此邮件。";

    $title = xgpMailEscape($site);
    $logoCell = '';
    if (is_string($brand['logo'] ?? null) && $brand['logo'] !== '') {
        try {
            $logo = xgpMailEscape(xgpMailLink('{{logo}}', '{{logo}}', ['{{logo}}'=>$brand['logo']]));
            $logoCell = '<td width="52" valign="middle"><img src="' . $logo . '" width="40" height="40" alt="" '
                . 'style="display:block;border:0;width:40px;height:40px;border-radius:11px;background-color:#ffffff;"></td>';
        } catch (InvalidArgumentException $e) {
            // An unavailable site icon must not prevent ownership verification.
        }
    }
    // Trusted fixed layout, with dynamic values escaped above. Keep the digits
    // together as one text node so selection and phone autofill still work.
    $panel = xgpMailOtpPanel($title,$logoCell,$pin,'5');
    $html = <<<HTML
<!doctype html>
<html lang="zh-CN">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>
<body style="margin:0;padding:0;background-color:#f2f5fc;color:#263958;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI','PingFang SC','Microsoft YaHei',Arial,sans-serif;">
<div style="display:none;max-height:0;overflow:hidden;opacity:0;color:transparent;mso-hide:all;">请返回刚才的页面完成邮箱验证，验证码 5 分钟内有效。</div>
{$panel}
</body>
</html>
HTML;
    return compact('subject', 'body', 'html');
}

// The editor gets the original panel with placeholders, never a rendered OTP.
function xgpMailOtpPanel(string $title, string $logoCell, #[\SensitiveParameter] string $pin, string $minutes): string
{
    return <<<HTML
<table role="presentation" width="100%" border="0" cellpadding="0" cellspacing="0" bgcolor="#f2f5fc">
  <tr><td align="center" style="padding:24px 12px;">
    <table role="presentation" width="100%" border="0" cellpadding="0" cellspacing="0" bgcolor="#ffffff" style="width:100%;max-width:548px;table-layout:fixed;background-color:#ffffff;border:1px solid #e2e8f5;border-radius:18px;">
      <tr><td bgcolor="#1e2d63" style="padding:19px 22px;background-color:#1e2d63;border-radius:17px 17px 0 0;">
        <table role="presentation" width="100%" border="0" cellpadding="0" cellspacing="0" style="table-layout:fixed;">
          <tr>
            {$logoCell}
            <td align="left" valign="middle" style="font-size:17px;line-height:24px;font-weight:700;color:#ffffff;word-break:break-all;">{$title}</td>
            <td align="right" valign="middle" width="70" style="font-size:13px;line-height:20px;color:#d6deff;">邮箱验证</td>
          </tr>
        </table>
      </td></tr>
      <tr><td align="left" style="padding:26px 22px 24px;">
        <h1 style="margin:0 0 10px;color:#182850;font-size:22px;line-height:32px;">确认你的邮箱</h1>
        <p style="margin:0 0 20px;color:#465673;font-size:15px;line-height:25px;">请返回刚才的页面，输入下方 6 位验证码。</p>
        <table role="presentation" width="100%" border="0" cellpadding="0" cellspacing="0" bgcolor="#eef2ff" style="table-layout:fixed;background-color:#eef2ff;border:1px solid #dce4ff;border-radius:12px;">
          <tr><td align="center" style="padding:20px 4px 4px;">
            <strong dir="ltr" style="display:block;color:#3244be;font-family:Menlo,Consolas,'Courier New',monospace;font-size:34px;line-height:44px;letter-spacing:5px;padding-left:5px;white-space:nowrap;">{$pin}</strong>
          </td></tr>
          <tr><td align="center" style="padding:0 8px 18px;color:#43568c;font-size:14px;line-height:22px;">验证码 <strong>{$minutes} 分钟</strong>内有效</td></tr>
        </table>
        <p style="margin:18px 0 0;color:#465673;font-size:14px;line-height:24px;">仅用于购买卡密、领取卡密或查询订单时验证邮箱。<strong>请勿向他人透露验证码。</strong></p>
      </td></tr>
      <tr><td align="center" style="padding:15px 22px 18px;border-top:1px solid #e8edf6;color:#63718c;font-size:13px;line-height:21px;">如果不是你本人操作，请忽略此邮件。</td></tr>
    </table>
  </td></tr>
</table>
HTML;
}
