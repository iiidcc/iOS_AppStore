<?php
declare(strict_types=1);

require_once __DIR__.'/xgp-mail.php';
require_once __DIR__.'/xgp-mail-editor.php';

// A single administrator-only template. No buyer, campaign, or card records.
function xgpUpdateMailPreset(): array
{
    $content = <<<'HTML'
          <p style="margin:0 0 6px;color:#607080;font-size:13px;">{{date}} &nbsp;·&nbsp; 本站当前版本 {{current_version}}</p>
          <h1 style="margin:0 0 15px;font-size:24px;line-height:34px;color:#162c38;">发现新版本 {{version}}</h1>
          <div style="margin:0 0 18px;padding:16px;background-color:#eef8f7;border-radius:14px;">
            <strong style="color:#0c686a;">更新说明</strong>
            <p style="margin:6px 0 0;white-space:pre-line;">{{note}}</p>
          </div>
          <p style="margin:0 0 18px;">本邮件仅作提醒。请登录本站后台核对版本和更新内容，更新前先备份网站文件和数据库。</p>
HTML;
    return [
        'label'=>'站点同款',
        'subject'=>'【{{site}}】发现新版本 {{version}}',
        'body'=>xgpMailSiteFrame('站长通知', $content, '查看系统更新', '{{update_url}}'),
        'text'=>"{{site}} 发现新版本 {{version}}\n当前版本：{{current_version}}\n\n更新说明\n{{note}}\n\n"
            ."本邮件仅作提醒。更新前请先备份网站文件和数据库。\n查看系统更新：{{update_url}}",
    ];
}

function xgpUpdateMailLoad($db): array
{
    // The template table may not exist yet. Never create it from an update check.
    try {
        $saved = xgpMailEditorRead($db, 'system-update');
    } catch (PDOException $e) {
        if ($e->getCode() !== '42S02' && !(xgpMailSqlite($db) && str_contains($e->getMessage(), 'no such table'))) throw $e;
        $saved = null;
    }
    return $saved ?? xgpMailEditorDefaults(xgpUpdateMailPreset());
}

function xgpUpdateMailFields(): array
{
    return [
        'version'=>'新版本', 'current_version'=>'当前版本', 'note'=>'更新说明', 'update_url'=>'系统更新页',
        'site'=>'站点名称', 'email'=>'站长邮箱', 'url'=>'站点网址', 'logo'=>'Logo 地址',
        'date'=>'当前日期', 'time'=>'当前时间', 'year'=>'年份',
    ];
}

function xgpUpdateMailRender($db, array $copy, string $version, string $note, string $email): array
{
    $brand = xgpMailBrand($db);
    if (xgpSiteAuthority($brand['url']) === '') throw new InvalidArgumentException('请先配置有效的站点网址。');
    if (!preg_match('/\Av?((?:0|[1-9]\d{0,4})(?:\.(?:0|[1-9]\d{0,4})){2})\z/', $version, $match)) {
        throw new InvalidArgumentException('更新版本号无效。');
    }
    $path = dirname(__DIR__).'/version.txt';
    $current = is_readable($path) ? trim((string)file_get_contents($path, false, null, 0, 64)) : '';
    if (strlen($note) > 4096 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F-\x9F]/u', $note) !== 0) {
        throw new InvalidArgumentException('更新说明过长或格式无效。');
    }
    $note = trim(str_replace(["\r\n","\r"], "\n", $note));
    $now = time();
    $values = $brand + [
        'email'=>xgpSmtpNormalizeEmail($email),
        'version'=>'v'.$match[1],
        'current_version'=>preg_match('/\Av?\d+\.\d+\.\d+\z/', $current) ? 'v'.ltrim($current,'v') : '未知',
        'note'=>$note !== '' ? $note : '请登录后台查看版本详情。',
        // Never derive the admin destination from update metadata or request headers.
        'update_url'=>$brand['url'].'admin/updates.php',
        'date'=>date('Y-m-d',$now), 'time'=>date('H:i',$now), 'year'=>date('Y',$now),
    ];
    $vars = [];
    foreach (xgpUpdateMailFields() as $key=>$_) $vars['{{'.$key.'}}'] = $values[$key];
    $subject = trim($copy['subject']);
    $body = trim(str_replace(["\r\n","\r"], "\n", $copy['body']));
    if ($subject === '' || strlen($subject) > 480 || $body === '' || strlen($body) > 30000
        || preg_match('/[\x00-\x08\x0B-\x1F\x7F]/u', $body) !== 0
        || !in_array($copy['format'], ['text','html'], true)) {
        throw new InvalidArgumentException('请填写有效的更新邮件主题和正文，并选择纯文本或 HTML 格式。');
    }
    $unknown = str_replace(array_keys($vars), '', $subject."\n".$body);
    if (str_contains($unknown, '{{') || str_contains($unknown, '}}')) {
        throw new InvalidArgumentException('请使用更新通知中的动态字段，不支持卡密或订单资料。');
    }
    if (str_contains($subject, '{{note}}')) throw new InvalidArgumentException('更新说明只能插入正文。');
    $subject = strtr($subject, $vars);
    if (strlen($subject) > 2048 || preg_match('/[\p{Cc}\x{2028}\x{2029}]/u', $subject) !== 0) {
        throw new InvalidArgumentException('主题过长或含换行，请调整后重试。');
    }
    if ($copy['format'] === 'html') {
        // Text variables are escaped by the shared HTML renderer after parsing.
        ['body'=>$body, 'html'=>$html] = xgpMailHtml($body, $vars, true);
    } else {
        if (!str_contains($body,'{{update_url}}')) $body .= "\n\n查看系统更新：{{update_url}}";
        $body = strtr($body, $vars);
        if (strlen($body) > 245760) throw new InvalidArgumentException('替换变量后邮件过长。');
        $html = null;
    }
    return compact('subject','body','html');
}

function xgpUpdateMailPreview($db, string $subject, string $body, string $format): array
{
    return xgpUpdateMailRender($db, compact('subject','body','format'), '9.9.9',
        '这是邮件预览示例。正式通知将显示对应版本的更新说明。', 'admin@example.com');
}

function xgpUpdateMailSave($db, array $copy): void
{
    $copy = array_intersect_key($copy, ['subject'=>1,'body'=>1,'format'=>1]);
    xgpUpdateMailPreview($db, $copy['subject'], $copy['body'], $copy['format']);
    if ($db->getPdo()->inTransaction()) throw new LogicException('请在事务外保存更新通知模板。');
    xgpMailEditorEnsure($db);
    xgpMailEditorWrite($db, 'system-update', $copy);
}

// Called only after the updater verifies a newer release and reserves this
// notification. Do not retry an ambiguous SMTP result or enter the buyer queue.
function xgpUpdateNotify($db, string $version, string $note, string $email): void
{
    if ($db->getPdo()->inTransaction()) throw new LogicException('请在事务外发送更新通知。');
    $to = xgpSmtpNormalizeEmail($email);
    $cfg = xgpMailSettings($db);
    if (empty($cfg['enabled']) || empty($cfg['password']) || !xgpMailEnabled($db)) {
        throw new RuntimeException('请先在邮件中心配置并开启发件服务。');
    }
    $message = xgpUpdateMailRender($db, xgpUpdateMailLoad($db), $version, $note, $to);
    xgpSmtpSend($cfg, $to, $message['subject'], $message['body'], $message['html']);
}
