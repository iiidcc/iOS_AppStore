<?php
declare(strict_types=1);

// Optional, first-party payment service. Public catalog pages read only the
// non-secret routing flag. Never accept a merchant, amount or callback from a buyer.
require_once __DIR__ . '/xgp-origin.php';
require_once __DIR__ . '/xgp-alipay.php';
require_once __DIR__ . '/xgp-orders.php';
require_once __DIR__ . '/xgp-pay-worker.php';
require_once __DIR__ . '/xgp-opcpay.php';

function xgpPayNotifyUrl(): string
{
    $host = defined('SYSTEM_URL') ? xgpSiteAuthority(SYSTEM_URL) : '';
    $request = preg_replace('~:443$~D', '', strtolower((string)($_SERVER['HTTP_HOST'] ?? '')));
    if (!xgpRequestIsHttps() || !$host || $request !== $host) return '';
    return 'https://' . $host . '/pay-notify.php';
}

function xgpPayStorageKey(): string
{
    if (!defined('API_SECRET') || strlen(API_SECRET) < 32 || !function_exists('openssl_encrypt')
        || !function_exists('openssl_decrypt') || !in_array('aes-256-gcm', openssl_get_cipher_methods(), true)) {
        throw new InvalidArgumentException('请检查 PHP OpenSSL 扩展和安装配置中的站点密钥。');
    }
    return hash_hkdf('sha256', API_SECRET, 32, 'ios-source-manager/pay/merchant-config/v1');
}

function xgpPayChannel(array $cfg): string
{
    $transfer = ($cfg['family'] ?? '') === 'transfer'
        || in_array($cfg['route'] ?? '', ['balance','bill','hybrid'],true);
    // Preserve IDs from the original face-to-face implementation.
    return substr(hash('sha256', ($transfer?'transfer:':'').implode(':', [$cfg['env'], $cfg['app_id'], $cfg['seller_id'] ?? ''])), 0, 32);
}

// Credentials are sealed before writing to admin_settings. The per-install
// secret remains outside the database. No key material goes to the browser.
function xgpPayRead($db, string $slot): array
{
    $st = $db->getPdo()->prepare('SELECT setting_value FROM ' . $db->getTable('admin_settings') .
        ' WHERE admin_id=0 AND setting_key=?');
    $st->execute(['xgp_pay_' . $slot]);
    $v = $st->fetchColumn();
    if ($v === false) return [];
    $raw = base64_decode((string)$v, true);
    if ($raw === false || strlen($raw) < 29) throw new RuntimeException('支付配置损坏');
    $json = openssl_decrypt(substr($raw,28), 'aes-256-gcm', xgpPayStorageKey(), OPENSSL_RAW_DATA,
        substr($raw,0,12), substr($raw,12,16), $slot);
    if ($json === false) throw new RuntimeException('无法读取支付配置');
    return json_decode($json, true, 8, JSON_THROW_ON_ERROR);
}

function xgpPayWrite($db, string $slot, array $value): void
{
    $iv = random_bytes(12);
    $body = openssl_encrypt(json_encode($value, JSON_THROW_ON_ERROR), 'aes-256-gcm',
        xgpPayStorageKey(), OPENSSL_RAW_DATA, $iv, $tag, $slot);
    if ($body === false) throw new RuntimeException('无法保存支付配置');
    $pdo = $db->getPdo();
    $sql = 'INSERT INTO ' . $db->getTable('admin_settings') .
        ' (admin_id,setting_key,setting_value) VALUES (0,?,?) ';
    $sql .= $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
        ? 'ON CONFLICT(admin_id,setting_key) DO UPDATE SET setting_value=excluded.setting_value'
        : 'ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)';
    $pdo->prepare($sql)->execute(['xgp_pay_' . $slot, base64_encode($iv . $tag . $body)]);
}

// Display preferences are separate from the enabled profiles and payment policies.
const XGP_PAY_DEFAULT_ORDER = ['alipay', 'transfer', 'opcpay'];

function xgpPayValidMethodOrder($keys): bool
{
    if (!is_array($keys) || count($keys) !== count(XGP_PAY_DEFAULT_ORDER)
        || $keys !== array_values($keys)) return false;
    foreach (XGP_PAY_DEFAULT_ORDER as $id) {
        if (!in_array($id, $keys, true)) return false;
    }
    return true;
}

function xgpPayMethodOrder($db): array
{
    try {
        $order = xgpPayRead($db, 'method_order');
        if (xgpPayValidMethodOrder($order)) return $order;
    } catch (Throwable $e) {
        // An unreadable preference should never disable checkout.
    }
    return XGP_PAY_DEFAULT_ORDER;
}

function xgpPaySaveMethodOrder($db, $keys): void
{
    if (!xgpPayValidMethodOrder($keys)) {
        throw new InvalidArgumentException('收款方式排序不完整或有重复，请刷新后重试。');
    }
    xgpPayWrite($db, 'method_order', $keys);
}

function xgpPaySortChoices(array $choices, array $order): array
{
    $sorted = [];
    foreach ($order as $key) {
        if (isset($choices[$key])) $sorted[$key] = $choices[$key];
    }
    return $sorted + $choices; // Preserve new providers not present in an older preference.
}

// Legacy installations have just one active route. Reading one must never
// opt them in to another method merely because a second profile is stored.
function xgpPayTransferRoute(array $track): string
{
    $route = $track['transfer_route'] ?? $track['route'] ?? '';
    return in_array($route, ['balance','bill','hybrid'], true) ? $route : 'balance';
}

function xgpPayRoutes(array $track): array
{
    $route = $track['route'] ?? 'external';
    if ($route === 'external') return [];
    if (isset($track['enabled_routes'])) return $track['enabled_routes'];
    if ($route === 'alipay') return ['alipay'=>'alipay'];
    return in_array($route, ['balance','bill','hybrid'], true) ? ['transfer'=>$route] : [];
}

// Presentation only: these strings must not change the channel, order or payment terms.
function xgpPayDisplayDefaults(string $route, ?string $distinguish=null): array
{
    return [
        'display_name'=>$route==='alipay' ? '支付宝当面付' : '支付宝免挂支付',
        'display_description'=>match ($route) {
            'alipay'=>'扫码支付 · 金额自动填入',
            'balance'=>'扫码转账 · 无需备注',
            'bill','hybrid'=>in_array($distinguish,['increment','decrement'],true)
                ? '按实付金额转账 · 无需备注' : '扫码转账 · 需填写备注码',
        },
    ];
}

function xgpPayDisplayOptions(array $input): array
{
    $out = [];
    foreach (['display_name'=>['显示名称',24], 'display_description'=>['支付说明',80]] as $key=>[$label,$limit]) {
        $text = $input[$key] ?? '';
        if (!is_string($text) || strlen($text)>4*$limit || !preg_match('/\A[^\p{Cc}\p{Zl}\p{Zp}]*\z/uD',$text)) {
            throw new InvalidArgumentException($label.'请使用不超过'.$limit.'个字的单行文本。');
        }
        $text = preg_replace('/\A[\s\p{Z}\x{200B}\x{FEFF}]+|[\s\p{Z}\x{200B}\x{FEFF}]+\z/u', '', $text);
        if (preg_match_all('/./u',$text)>$limit) {
            throw new InvalidArgumentException($label.'最多填写'.$limit.'个字。');
        }
        $out[$key] = $text;
    }
    return $out;
}

// This switch controls new purchases only. Do not modify the merchant profiles
// (including the frozen account of an order awaiting confirmation) when toggling.
function xgpPayPrivate($db, bool $lock=false): bool
{
    $pdo = $db->getPdo();
    $suffix = $lock && $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql' ? ' FOR UPDATE' : '';
    $table = $db->getTable('config');
    return xgpPaySql($db,"SELECT value FROM $table WHERE name='xgp_pay_route'".$suffix)->fetchColumn()==='private';
}

function xgpPayWriteRoute($db, string $flag): void
{
    $pdo = $db->getPdo();
    $sql = 'INSERT INTO ' . $db->getTable('config') .
        ' (name,`group`,title,type,value,content,createtime,updatetime) VALUES (?,?,?,?,?,?,?,?) ';
    $sql .= $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'
        ? 'ON CONFLICT(name) DO UPDATE SET value=excluded.value, updatetime=excluded.updatetime'
        : 'ON DUPLICATE KEY UPDATE value=VALUES(value), updatetime=VALUES(updatetime)';
    $pdo->prepare($sql)->execute(['xgp_pay_route','basic','购买入口','string',$flag,'',time(),time()]);
}

function xgpPayCheckBalancePair(array $profiles, string $mode): void
{
    if (!isset($profiles['alipay'],$profiles['transfer']) || $mode!=='balance'
        || $profiles['alipay']['env']!==$profiles['transfer']['env']) return;
    $face = $profiles['alipay']['seller_id'] ?? '';
    $transfer = $profiles['transfer']['seller_id'] ?? '';
    if ($face==='' || $transfer==='' || $face===$transfer || $profiles['alipay']['app_id']===$profiles['transfer']['app_id']) {
        throw new InvalidArgumentException('同一账户或无法区分收款账户时，请将免挂支付切到「账单」或「余额 + 账单」，再与当面付一起开放。纯余额模式只能单独开放，或使用不同应用和不同 PID。');
    }
}

function xgpPaySetVisibility($db, string $visibility): void
{
    if (!in_array($visibility,['private','public'],true)) throw new InvalidArgumentException('请选择购买状态。');
    $pdo = $db->getPdo();
    $pdo->beginTransaction();
    try {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql') {
            xgpPaySql($db,'SELECT setting_key FROM '.$db->getTable('admin_settings').
                " WHERE admin_id=0 AND setting_key='xgp_pay_active' FOR UPDATE")->closeCursor();
        }
        xgpPayPrivate($db,true);
        $flag = 'private';
        if ($visibility==='public') {
            $track = xgpPayRead($db,'active');
            $methods = xgpPayProfiles($db,$track,xgpPayRoutes($track),false);
            xgpPayCheckBalancePair($methods,xgpPayTransferRoute($track));
            if (xgpPayRoutes($track) && !$methods) {
                throw new InvalidArgumentException('没有可供买家使用的正式渠道，请先保存正式资料。');
            }
            $flag = $methods ? 'alipay' : 'external';
        }
        xgpPayWriteRoute($db,$flag);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

// $liveTest is authorized by buy.php, never by a buyer-supplied channel id.
function xgpPayAvailable($db, bool $admin, bool $liveTest=false): array
{
    $private = xgpPayPrivate($db);
    if ($liveTest ? !$admin : $private) return [];
    $track = xgpPayRead($db, 'active');
    $routes = xgpPayRoutes($track);
    if ($liveTest && ($private || !$routes)) {
        // Even after switching to external sales the two sealed, previously
        // saved production profiles can be exercised from the admin checkout.
        foreach (['alipay'=>'alipay','transfer'=>xgpPayTransferRoute($track)] as $key=>$route) {
            if (!empty($track['slots'][$key])) $routes[$key]=$route;
        }
    }
    return xgpPayProfiles($db,$track,$routes,$admin && !$liveTest);
}

function xgpPayProfiles($db, array $track, array $routes, bool $admin): array
{
    $available = [];
    foreach ($routes as $family=>$route) {
        if (!(($family==='alipay' && $route==='alipay') ||
            ($family==='transfer' && in_array($route,['balance','bill','hybrid'],true)))) {
            throw new RuntimeException('未知的收款方式。');
        }
        $slot = $track['slots'][$family] ?? ($family==='alipay' ? ($track['channel'] ?? '') : '');
        $cfg = $slot!=='' ? xgpPayRead($db,$slot) : [];
        $options = $track['profile_options'][$family] ?? [];
        if (!$cfg || ($cfg['family'] ?? 'alipay')!==$family || xgpPayChannel($cfg)!==$slot
            || ($options['env'] ?? $cfg['env'])!==$cfg['env']
            || ($options['mode'] ?? $cfg['mode'])!==$cfg['mode']) {
            throw new RuntimeException('收款资料不匹配。');
        }
        if ($cfg['env']!=='production' && !($admin && $cfg['env']==='sandbox')) continue;
        $terms = xgpPayOptions(['seller_id'=>$cfg['seller_id'] ?? '','env'=>$cfg['env']] + $options,$route);
        $display = xgpPayDisplayDefaults($route,$terms['distinguish'] ?? null);
        foreach ($display as $key=>$default) {
            if (($options[$key] ?? '')!=='') $display[$key] = $options[$key];
        }
        $available[$family] = ['route'=>$route,'family'=>$family] + $display + $terms + $cfg;
    }
    // In an administrator preview, put live methods before any sandbox options.
    $live = array_filter($available, static fn($item)=>$item['env']==='production');
    return $live + $available;
}

function xgpPaySettings(): array
{
    $db = Database::getInstance();
    $track = xgpPayRead($db, 'active');
    $cfg = empty($track['channel']) ? [] : xgpPayRead($db, $track['channel']);
    $profiles = $track['profiles'] ?? [];
    $options = $track['profile_options'] ?? [];
    if (!$profiles && $cfg) {
        $profiles['alipay'] = substr($cfg['app_id'],-4);
        $options['alipay'] = ['env'=>$cfg['env'],'mode'=>$cfg['mode'],'timeout'=>300];
    }
    $active = $track['family'] ?? 'alipay';
    return ['route'=>$track['route'] ?? 'external', 'enabled_routes'=>xgpPayRoutes($track),
        'transfer_route'=>xgpPayTransferRoute($track), 'profiles'=>$profiles,'profile_options'=>$options]
        + ($options[$active] ?? []) + $cfg + [
        'timeout'=>300,'step_cents'=>1,'max_cents'=>10,'interval'=>10,'pay_qr'=>'',
        'mode'=>'key', 'env'=>'sandbox', 'app_id'=>'', 'seller_id'=>'', 'private_key'=>'',
        'public_key'=>'', 'app_cert'=>'', 'alipay_cert'=>'', 'root_cert'=>'',
    ];
}

// Retain the single-route entry point for older forms and installation tools.
function xgpPayConfigure($db, array $post, array $files, bool $testOnly=false): void
{
    $route = $post['route'] ?? '';
    if (!in_array($route, ['external','alipay','balance','bill','hybrid'], true)) throw new InvalidArgumentException('请选择购买方式。');
    $family = $route==='alipay' ? 'alipay' : 'transfer';
    xgpPayConfigureSet($db, $route==='external' ? [] : [$family=>[$post,$files]], $testOnly);
}

function xgpPayPrepareProfile($db, array $old, string $family, array $post, array $files): array
{
    $route = $post['route'] ?? '';
    if (!(($family==='alipay' && $route==='alipay') ||
        ($family==='transfer' && in_array($route,['balance','bill','hybrid'],true)))) {
        throw new InvalidArgumentException('请选择正确的支付方式和核对模式。');
    }
    $slot = $old['slots'][$family] ?? '';
    $prior = $slot==='' ? ['env'=>'','mode'=>''] : xgpPayRead($db,$slot);
    $c = ['family'=>$family,'mode'=>$post['mode'] ?? '', 'env'=>$post['env'] ?? ''];
    if (!in_array($c['mode'], ['key','cert'], true) || !in_array($c['env'], ['sandbox','production'], true)) {
        throw new InvalidArgumentException('请选择密钥模式和支付环境。');
    }
    $reuse = $prior['env']===$c['env'] && $prior['mode']===$c['mode'];
    foreach (['app_id','seller_id','private_key','public_key'] as $field) {
        if ($field==='public_key' && $c['mode']!=='key') continue;
        $v = $post[$field] ?? '';
        if (!is_string($v) || strlen($v)>16384) throw new InvalidArgumentException('请检查支付宝配置格式。');
        // A blank PID keeps a saved binding only for the SAME application.
        // Never copy the previous merchant into a replacement app's request.
        $keep = $field==='seller_id'
            ? ($prior['env']===$c['env'] && ($prior['app_id'] ?? '')===$c['app_id'])
            : $reuse;
        $c[$field] = trim($v) !== '' ? trim($v) : ($keep ? ($prior[$field] ?? '') : '');
    }
    if ($c['mode']==='cert') {
        foreach (['app_cert','alipay_cert','root_cert'] as $field) {
            $file = $files[$field] ?? null;
            if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                $c[$field] = $reuse ? $prior[$field] : '';
                continue;
            }
            if ($file['error']!==UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name']) || $file['size']>131072) {
                throw new InvalidArgumentException('请上传不超过 128 KB 的证书文件。');
            }
            $pem = file_get_contents($file['tmp_name']);
            if (!is_string($pem) || !str_contains($pem,'BEGIN CERTIFICATE') || str_contains($pem,'PRIVATE KEY')) {
                throw new InvalidArgumentException('请检查上传的 .crt 公钥证书。');
            }
            $c[$field] = $pem;
        }
    }
    if ($reuse && $prior['app_id']!=='' && ($prior['app_id']!==$c['app_id'] || ($prior['seller_id'] ?? '')!==$c['seller_id'])) {
        $names = $c['mode']==='cert' ? ['app_cert','alipay_cert','root_cert'] : [];
        if (empty(trim($post['private_key']??'')) || (!$names && empty(trim($post['public_key']??'')))) {
            throw new InvalidArgumentException('更换应用或商户请重新填写完整密钥及证书。');
        }
        foreach ($names as $field) if (($files[$field]['error']??-1)!==UPLOAD_ERR_OK) {
            throw new InvalidArgumentException('更换应用或商户请重新上传三份证书。');
        }
    }
    $inputs = $post + ($old['profile_options'][$family] ?? []);
    if ($family==='transfer') {
        // An old form changing the route has no explicit opt-in to amount-only bills.
        if (!array_key_exists('distinguish',$post) && $route!==xgpPayTransferRoute($old)) {
            unset($inputs['distinguish']);
        }
        $inputs['seller_id']=$c['seller_id'];
        $changed = $c['seller_id']!==($prior['seller_id']??'') || $c['env']!==$prior['env']
            || $c['app_id']!==($prior['app_id']??'');
        if (($inputs['collection'] ?? 'fixed')!=='fixed') {
            // An inactive image must never follow a switch to a different account.
            $inputs['pay_qr'] = $changed ? '' : ($old['profile_options']['transfer']['pay_qr'] ?? '');
        } elseif (($changed || isset($post['collection'])) && empty($post['pay_qr'])) {
            // Never silently reactivate a dormant link on a switch of method.
            // A legacy form which did not have a method selector can still save.
            throw new InvalidArgumentException('请选择支付宝收款码图片或填写收款码链接。');
        } elseif ((array_key_exists('collection',$post) || array_key_exists('distinguish',$post))
            && !in_array($post['distinguish'] ?? '', ['increment','decrement'], true)) {
            // Enforce the editor's restriction on both save and test, not when
            // reading an existing profile or reconciling an already issued order.
            throw new InvalidArgumentException('收款码支付只支持金额递增或金额递减，请选择后再提交。');
        }
    }
    $options = ['env'=>$c['env'],'mode'=>$c['mode']] + xgpPayOptions($inputs,$route) + xgpPayDisplayOptions($inputs);
    new XgpAlipay($c); // Local validation only. Never create a charge from the settings page.
    return [$c,$options];
}

// Validate all selected profiles first, then store the new routing and sealed
// profiles in one transaction. Deselection never deletes a prior order's slot.
function xgpPayConfigureSet($db, array $entries, bool $testOnly=false, ?string $scope=null, ?bool $wasPrivate=null): void
{
    $original = $old = xgpPayRead($db, 'active');
    $channel = $old['channel'] ?? '';
    $old['transfer_route'] = xgpPayTransferRoute($old);
    // With a scope this is an individual editor. All other enabled channels
    // come from the database, never from hidden fields in another form.
    $active = [];
    if ($scope!==null) {
        if (!in_array($scope,['alipay','transfer'],true) || ($entries && array_keys($entries)!==[$scope])) {
            throw new InvalidArgumentException('请选择正确的支付方式。');
        }
        $active = xgpPayRoutes($old);
        if (!$entries && (!isset($active[$scope]) || count($active)<2)) {
            throw new InvalidArgumentException('如需停用最后一种支付方式，请在上方切换到外部发卡平台并保存。');
        }
        unset($active[$scope]);
    }
    $old['enabled_routes'] = $active;
    $route = $flag = 'external';
    $prepared = [];
    if ($entries || $scope!==null) {
        if (xgpPayNotifyUrl() === '') throw new InvalidArgumentException('请使用本站配置的 HTTPS 域名设置支付宝。');
        if (!extension_loaded('curl') || !extension_loaded('openssl')) {
            throw new InvalidArgumentException('请为本站 PHP 启用 curl 和 openssl。');
        }
        xgpPayStorageKey();
        if (empty($old['slots']) && $channel!=='') {
            $legacy = xgpPaySettings();
            $old['slots']['alipay'] = $channel;
            $old['profiles'] = $legacy['profiles'];
            $old['profile_options'] = $legacy['profile_options'];
        }
        foreach ($entries as $family=>[$input,$files]) {
            try {
                [$c,$options] = xgpPayPrepareProfile($db,$old,$family,$input,$files);
            } catch (InvalidArgumentException $e) {
                $label = $family==='alipay' ? '支付宝当面付' : '支付宝免挂支付';
                throw new InvalidArgumentException($label.'：'.$e->getMessage());
            }
            $prepared[$family] = $c;
            $old['slots'][$family] = xgpPayChannel($c);
            $old['profiles'][$family] = substr($c['app_id'],-4);
            $old['profile_options'][$family] = $options;
            $old['enabled_routes'][$family] = $input['route'];
            if ($family==='transfer') $old['transfer_route'] = $input['route'];
        }
        $all = $prepared;
        foreach ($active as $family=>$saved) {
            $slot = $old['slots'][$family] ?? '';
            $stored = $slot!=='' ? xgpPayRead($db,$slot) : [];
            if (!$stored || xgpPayChannel($stored)!==$slot || ($stored['family'] ?? 'alipay')!==$family) {
                throw new RuntimeException('已启用的支付方式读取失败。');
            }
            $all[$family] = $stored;
        }
        // Keep a stable order even if transfer was configured first.
        ksort($old['enabled_routes']);
        if (!xgpPayPrivate($db)) xgpPayCheckBalancePair($all,$old['transfer_route']);
        // Keep the public route live while another method is being tested.
        $live = array_filter($all, static fn($item)=>$item['env']==='production');
        $primary = array_key_first($live ?: $all);
        $old['family'] = $primary;
        $channel = $old['slots'][$primary];
        $route = $old['enabled_routes'][$primary];
        $flag = $all[$primary]['env']==='production' ? 'alipay' : 'external';
    }
    if ($testOnly) return;
    if ($entries) xgpPayEnsure($db);
    $pdo = $db->getPdo();
    $pdo->beginTransaction();
    try {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql') {
            $lock = $pdo->prepare('SELECT setting_key FROM '.$db->getTable('admin_settings').
                ' WHERE admin_id=0 AND setting_key=? FOR UPDATE');
            $lock->execute(['xgp_pay_active']);
            $lock->closeCursor();
        }
        if (xgpPayRead($db,'active')!==$original) {
            throw new InvalidArgumentException('收款配置刚刚发生了变化，请刷新后重试。');
        }
        // A profile save must never implicitly re-open purchases during testing.
        $private = xgpPayPrivate($db,true);
        if ($wasPrivate!==null && $wasPrivate!==$private) {
            throw new InvalidArgumentException('购买开关已在其他页面切换，请刷新后再保存。');
        }
        if ($private) $flag='private';
        elseif (!empty($all)) xgpPayCheckBalancePair($all,$old['transfer_route']);
        foreach ($prepared as $family=>$profile) xgpPayWrite($db, $old['slots'][$family], $profile);
        if ($channel!=='') xgpPayWrite($db, 'active', ['channel'=>$channel, 'route'=>$route] + $old);
        xgpPayWriteRoute($db,$flag);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function xgpPayOrderClient($db, array $order): XgpAlipay
{
    $cfg = xgpPayRead($db, $order['channel']);
    if (!$cfg || xgpPayChannel($cfg)!==$order['channel'] || (bool)$order['sandbox']!==($cfg['env']==='sandbox')) {
        throw new RuntimeException('商户配置不匹配');
    }
    return new XgpAlipay($cfg);
}

function xgpPayRefresh($db, string $number): array
{
    $order = xgpPayOrder($db, $number);
    if (!$order) throw new InvalidArgumentException('订单不存在。');
    if ($order['route']==='opcpay') return xgpOpcRefresh($db,$number);
    if ($order['status']!=='pending') return $order;
    if ($order['route']!=='alipay') {
        xgpPayMonitor($db,$order);
        return xgpPayOrder($db,$number) ?? $order;
    }
    if (!xgpPayTakePoll($db, $number)) return $order;
    $trade = xgpPayOrderClient($db, $order)->query($number, (int)$order['cents']);
    if ($trade===null) return xgpPayOrder($db, $number) ?? $order;
    return xgpPaySettle($db, $number, $trade, (int)$order['cents'], $order['channel']);
}
