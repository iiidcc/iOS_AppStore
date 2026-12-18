<?php
declare(strict_types=1);

// Only these four fields may use inline formatting. Old, literal examples
// of markup stay literal, including when another section or contact is saved.
const XGP_NOTICE_BODIES = ['activationText', 'orderText', 'extraText', 'footer'];

// The visual draft is independent of the original, manually authored HTML.
function xgpNoticeDefaults(): array {
    $off = ['enabled' => false, 'value' => ''];
    return [
        'greeting' => '欢迎使用',
        'title' => '',
        'activationEnabled' => true,
        'activationTitle' => '首次激活',
        'activationText' => '请在要使用的设备上获取 UDID，核对卡密后点击「立即激活」。每张卡密仅绑定一台设备。',
        'orderEnabled' => true,
        'orderTitle' => '付款后找不到卡密？',
        'orderText' => "站内购买：在「我的订单」验证下单邮箱。\n站外购买：回原购买平台查看订单。",
        'extraEnabled' => false,
        'extraTitle' => '',
        'extraText' => '',
        'footerEnabled' => true,
        'footer' => '',
        'formatted' => [],
        'contacts' => [
            'wx' => ['enabled' => true, 'value' => ''],
            'qq' => $off + ['chat' => true],
            'group' => $off + ['link' => ''],
            'dm' => $off,
            'chat' => $off,
            'channel' => $off,
        ],
    ];
}

function xgpNoticeLimits(): array {
    return [
        'greeting' => 40, 'title' => 80,
        'activationTitle' => 60, 'activationText' => 1200,
        'orderTitle' => 60, 'orderText' => 1200,
        'extraTitle' => 60, 'extraText' => 1200, 'footer' => 240,
    ];
}

function xgpNoticeMode(array $settings): string {
    $mode = $settings['announcement_mode'] ?? null;
    if (in_array($mode, ['visual', 'html'], true)) return $mode;
    $html = $settings['announcement'] ?? null;
    return is_string($html) && trim($html) !== '' ? 'html' : 'visual';
}

function xgpNoticeLoad(array $settings): array {
    $raw = $settings['announcement_visual'] ?? null;
    $draft = is_string($raw) ? json_decode($raw, true, 12) : null;
    return is_array($draft) ? xgpNoticeNormalize($draft) : xgpNoticeDefaults();
}

function xgpNoticeText($input, string $fallback = ''): string {
    if (!is_string($input) || !preg_match('//u', $input)) return $fallback;
    return trim(str_replace(["\r\n", "\r"], "\n", $input));
}

function xgpNoticeEdited(array $previous, array $submitted): array {
    // Do not promote legacy text to HTML just because the new editor opened.
    $next = xgpNoticeNormalize($submitted + $previous);
    $next['formatted'] = [];
    foreach (XGP_NOTICE_BODIES as $key) {
        if (str_contains($next[$key], '<') && ($next[$key] !== $previous[$key]
                || in_array($key, $previous['formatted'], true))) {
            $next['formatted'][] = $key;
        }
    }
    return $next;
}

// Whitelist the exact fields, including those of disabled rows. Never use the
// whole stored draft as the guest payload, even for a temporarily hidden tab.
function xgpNoticeNormalize(array $input): array {
    $out = xgpNoticeDefaults();
    foreach (xgpNoticeLimits() as $key => $limit) {
        $out[$key] = xgpNoticeText($input[$key] ?? null, $out[$key]);
    }
    if (is_array($input['formatted'] ?? null)) {
        foreach (XGP_NOTICE_BODIES as $key) {
            if (in_array($key, $input['formatted'], true)) $out['formatted'][] = $key;
        }
    }
    // A draft saved before the section switches existed must render as before.
    foreach (['activationEnabled', 'orderEnabled', 'extraEnabled', 'footerEnabled'] as $key) {
        if (array_key_exists($key, $input)) {
            $out[$key] = in_array($input[$key], [true, 1, '1'], true);
        }
    }
    $rows = $input['contacts'] ?? null;
    if (!is_array($rows)) return $out;
    foreach ($out['contacts'] as $key => $defaults) {
        $row = $rows[$key] ?? null;
        if (!is_array($row)) continue;
        foreach ($defaults as $field => $default) {
            if (!array_key_exists($field, $row)) continue;
            $out['contacts'][$key][$field] = is_bool($default)
                ? in_array($row[$field], [true, 1, '1'], true)
                : xgpNoticeText($row[$field]);
        }
    }
    return $out;
}

// Compare the literal origin before the first path slash. This excludes
// userinfo, alternate ports and look-alike subdomains without following URLs.
function xgpNoticeLinkValid(string $url, bool $qq): bool {
    if (strlen($url) > 1024 || preg_match('~[^\x21-\x7e]|[<>"\\\\]|%(?![a-fA-F0-9]{2})~', $url)) return false;
    $host = $qq ? '(?:qm|qun)\.qq\.com' : 't\.me';
    return preg_match('~\Ahttps://'.$host.'/[^/?#][^?#]*(?:[?#].*)?\z~i', $url) === 1;
}

function xgpNoticeErrors(array $v): array {
    $v = xgpNoticeNormalize($v);
    $errors = [];
    foreach (xgpNoticeLimits() as $field => $limit) {
        // Count Unicode characters (including line breaks) without mbstring.
        if (!preg_match('/\A.{0,'.$limit.'}\z/su', $v[$field])) {
            $errors[$field] = '请控制在'.$limit.'个字符以内。';
        }
    }
    foreach ($v['contacts'] as $key => $row) {
        if (!$row['enabled']) continue;
        $path = 'contacts.'.$key.'.value';
        $value = $row['value'];
        if ($key === 'wx') {
            if (!preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $value)) {
                $errors[$path] = $value === '' ? '请填写微信号，或关闭客服微信。' : '微信号限 64 位字母、数字、下划线或短横线。';
            }
        } elseif ($key === 'qq' || $key === 'group') {
            $link = $row['link'] ?? '';
            if ($key === 'group' && $value === '' && $link === '') {
                $errors[$path] = '群号和邀请链接请至少填写一项。';
            } elseif (($key === 'qq' || $value !== '') && !preg_match('/\A[1-9][0-9]{4,11}\z/', $value)) {
                $errors[$path] = '请输入5至12位数字，首位不能为零。';
            }
            if ($link !== '' && !xgpNoticeLinkValid($link, true)) {
                $errors['contacts.group.link'] = '请填写官方的加群邀请链接。';
            }
        } elseif (!preg_match('/\A@[a-zA-Z][a-zA-Z0-9_]{4,31}\z/', $value) && !xgpNoticeLinkValid($value, false)) {
            $errors[$path] = '请填写官方链接或以 @ 开头的用户名。';
        }
    }
    return $errors;
}

function xgpNoticePublic(array $v, string $siteTitle): array {
    $v = xgpNoticeNormalize($v);
    $errors = xgpNoticeErrors($v);
    if ($v['title'] === '') {
        $v['title'] = xgpNoticeText($siteTitle);
        if ($v['title'] === '') $v['title'] = '本站软件源';
    }
    // Strip hidden copy from both the public JSON and the no-script fallback.
    foreach (['activation', 'order', 'extra'] as $key) {
        if (!$v[$key.'Enabled']) {
            $v[$key.'Title'] = $v[$key.'Text'] = '';
        }
    }
    if (!$v['footerEnabled']) $v['footer'] = '';
    $v['formatted'] = array_values(array_filter($v['formatted'], static fn($key) => $v[$key] !== ''));
    foreach ($v['contacts'] as $key => $row) {
        if (!$row['enabled'] || isset($errors["contacts.$key.value"]) || isset($errors["contacts.$key.link"])) {
            unset($v['contacts'][$key]);
        } elseif (str_starts_with($row['value'], '@')) {
            $v['contacts'][$key]['value'] = 'https://t.me/'.substr($row['value'], 1);
        }
    }
    return $v;
}
