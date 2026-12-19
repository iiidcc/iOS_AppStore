<?php
declare(strict_types=1);
require_once __DIR__.'/xgp-mail-html.php';

function xgpMailDigestDestination(string $base,bool $issues): string
{
    $authority = xgpSiteAuthority($base);
    if (!str_starts_with($base,'https://') || $authority === '' || !filter_var($base,FILTER_VALIDATE_URL)) return '';
    return 'https://'.$authority.'/admin/subscriptions.php'.($issues?'?tab=issues':'');
}

function xgpMailDigestButton(string $href,string $action): string
{
    return <<<HTML
        <table role="presentation" border="0" width="100%" cellspacing="0" cellpadding="0" style="width:100%;margin:20px 0 0;">
          <tr><td align="center" bgcolor="#414dca" style="background-color:#414dca;border-radius:10px;">
            <a href="{$href}" style="display:block;padding:13px 12px;color:#ffffff;text-decoration:none;font-weight:bold;font-size:15px;line-height:22px;">{$action} &nbsp;→</a>
          </td></tr>
        </table>
HTML;
}

/** Administrator-only summary. No feed names, addresses or diagnostic payloads. */
function xgpMailDigest(array $brand, array $stats): array
{
    // Existing schedulers (including customized installations) call this two-argument entry point.
    // Keep the standalone formatter usable without the application or a database.
    if (class_exists('Database', false) && function_exists('xgpSystemMailDigest')) {
        try {
            return xgpSystemMailDigest(Database::getInstance(), $stats);
        } catch (Throwable $e) {
            // A missing template must not suppress the alert. No SMTP call has occurred yet.
        }
    }
    return xgpDefaultMailDigest($brand, $stats);
}

function xgpDefaultMailDigest(array $brand, array $stats): array
{
    $name = trim((string)preg_replace('/[\p{Cc}\x{2028}\x{2029}]+/u', ' ', (string)($brand['site'] ?? '')));
    $site = preg_match('/\A.{1,60}/us', $name, $m) ? trim($m[0]) : '软件源';
    $title = '订阅源同步异常简报';
    $subject = $site . ' · ' . $title;
    $stamp = date('Y-m-d H:i');
    $failed = max(0, (int)($stats['failed'] ?? 0));
    $alerts = max(0, (int)($stats['alerts'] ?? 0));
    $hidden = max(0, (int)($stats['hidden'] ?? 0));
    $brandName = xgpMailEscape($site);
    $logoCell = '';
    $icon = (string)($brand['logo'] ?? '');
    if (str_starts_with($icon,'https://') && xgpBrandIconUrl($icon) === $icon) {
        $src = xgpMailEscape($icon);
        $logoCell = '<td width="48" valign="middle"><img src="'.$src.'" height="36" width="36" alt="" style="display:block;width:36px;height:36px;border-radius:9px;background-color:#ffffff;"></td>';
    }

    // Build the link solely from the configured site root, never from a feed or a request.
    $action = $alerts || $hidden ? '查看异常应用' : '查看订阅源';
    $destination = xgpMailDigestDestination((string)($brand['url'] ?? ''),$alerts || $hidden);
    $button = $destination === '' ? '' : xgpMailDigestButton(xgpMailEscape($destination),$action);
    $tips = [];
    if ($failed) $tips[] = '先在「订阅源列表」查看最近同步提示，核对上游地址和同步结果。';
    if ($alerts) $tips[] = '在「异常应用」查看具体原因，核对当前来源和可用的备用来源。';
    if ($hidden) $tips[] = '检查自动下架的应用，确认下载地址恢复可用后再上架。';
    if (!$tips) $tips[] = '本次同步未发现需要处理的异常。';
    $guide = '';
    foreach ($tips as $tip) {
        $guide .= '<tr><td width="16" valign="top" style="padding:4px 0;font-size:16px;line-height:23px;color:#5966d6;">•</td>'
            .'<td valign="top" style="padding:4px 0;color:#455674;font-size:14px;line-height:23px;">'.$tip.'</td></tr>';
    }
    $footer = '仅在同步出现异常时通知管理员，24 小时内最多发送一封。';
    $body = "{$subject}\n同步时间：{$stamp}\n\n同步异常源：{$failed} 个\n需关注应用：{$alerts} 个\n自动下架：{$hidden} 个\n\n"
        . "建议处理\n" . implode("\n", $tips) . "\n\n"
        . ($destination !== '' ? "{$action}：{$destination}" : '请登录后台，进入「订阅源管理」查看详情。')
        . "\n\n" . $footer;
    $preheader = "同步异常源 {$failed} 个，需关注应用 {$alerts} 个，自动下架 {$hidden} 个。";
    $help = $button === '' ? '<p style="margin:16px 0 0;color:#4455b7;font-size:14px;line-height:23px;">请登录后台，进入「订阅源管理」查看详情。</p>' : $button;
    $panel = xgpMailDigestPanel($brandName,$logoCell,$stamp,[$failed,$alerts,$hidden],$guide,$help,$footer);
    $html = <<<HTML
<!doctype html>
<html lang="zh-CN"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>{$title}</title></head>
<body style="margin:0;padding:0;background-color:#f2f5fb;">
<div style="display:none;max-height:0;overflow:hidden;mso-hide:all;">{$preheader}</div>
{$panel}
</body></html>
HTML;
    return compact('subject','body','html');
}

// Shared by the original fixed digest and the editable classic preset.
function xgpMailDigestPanel(string $brandName,string $logoCell,string $stamp,array $counts,string $guide,string $help,string $footer): string
{
    [$failed,$alerts,$hidden]=$counts;
    $title='订阅源同步异常简报';
    $metrics = '';
    foreach ([['同步异常源',$failed,'#ae4d0b'],['需关注应用',$alerts,'#3544b3'],['自动下架',$hidden,'#b23847']] as $i => [$label,$n,$color]) {
        if (!$n) $color = '#65728a';
        $font = is_int($n) && strlen((string)$n) > 5 ? 16 : 25;
        $line = $i ? 'border-left:1px solid #dde4f2;' : '';
        $metrics .= <<<HTML
          <td width="33%" valign="top" align="center" style="padding:0 2px;{$line}">
            <div style="color:{$color};font-size:{$font}px;line-height:32px;font-weight:700;word-break:break-all;">{$n}</div>
            <div style="margin-top:4px;color:#475b7b;font-size:12px;line-height:19px;">{$label}</div>
          </td>
HTML;
    }
    return <<<HTML
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" bgcolor="#f2f5fb" style="width:100%;table-layout:fixed;background-color:#f2f5fb;font-family:Arial,'PingFang SC','Microsoft YaHei',sans-serif;">
<tr><td align="center" style="padding:22px 10px;">
  <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" bgcolor="#ffffff" style="width:100%;max-width:580px;table-layout:fixed;background-color:#ffffff;border-radius:16px;">
    <tr><td bgcolor="#1c2b61" style="padding:17px 20px;background-color:#1c2b61;border-radius:16px 16px 0 0;">
      <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="width:100%;table-layout:fixed;">
        <tr>{$logoCell}
          <td valign="middle" style="color:#ffffff;font-weight:700;font-size:17px;line-height:24px;word-break:break-all;">{$brandName}</td>
          <td width="74" align="right" valign="middle" style="font-size:13px;line-height:20px;color:#d6deff;">管理员通知</td>
        </tr>
      </table>
    </td></tr>
    <tr><td align="left" style="padding:22px 20px 24px;">
      <h1 style="margin:0;color:#162451;font-size:21px;line-height:30px;">{$title}</h1>
      <p style="margin:5px 0 18px;font-size:13px;line-height:20px;color:#65728a;">同步时间 &nbsp; {$stamp}</p>
      <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" bgcolor="#f4f6fe" style="width:100%;table-layout:fixed;background-color:#f4f6fe;border:1px solid #e5eafa;border-radius:12px;">
        <tr><td style="padding:16px 0;">
          <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="width:100%;table-layout:fixed;"><tr>{$metrics}</tr></table>
        </td></tr>
      </table>
      <h2 style="margin:21px 0 5px;font-size:16px;line-height:24px;color:#1c2b61;">建议处理</h2>
      <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="width:100%;table-layout:fixed;">{$guide}</table>
      {$help}
    </td></tr>
    <tr><td align="center" style="padding:15px 20px;border-top:1px solid #e8edf6;color:#65728a;font-size:12px;line-height:20px;">{$footer}</td></tr>
  </table>
</td></tr>
</table>
HTML;
}
