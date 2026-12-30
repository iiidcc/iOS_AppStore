<?php
declare(strict_types=1);
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/class.database.php';
require_once __DIR__ . '/common.php';
checkAdminLogin();
header('Cache-Control: private, no-store, max-age=0');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');
require_once __DIR__ . '/../includes/xgp-payment.php';
require_once __DIR__ . '/../includes/xgp-order-actions.php';
require_once __DIR__ . '/../includes/xgp-order-purge.php';

$db = Database::getInstance();
$tabs = ['settings'=>'支付设置', 'products'=>'套餐管理', 'orders'=>'订单管理', 'stats'=>'营收统计'];
$statuses = [''=>'全部状态', 'pending'=>'待支付', 'review'=>'待核对', 'paid'=>'已支付', 'failed'=>'创建失败', 'expired'=>'已超时','cancelled'=>'已取消'];
$routes = ['external'=>'外部发卡平台', 'alipay'=>'支付宝当面付', 'balance'=>'余额模式', 'bill'=>'账单模式', 'hybrid'=>'余额 + 账单'];
$assisted = ['balance', 'bill', 'hybrid'];
$collections = ['personal'=>'个人转账','scan'=>'扫码转账','fixed'=>'收款码支付'];
$distinctions = ['increment'=>'金额递增','decrement'=>'金额递减','memo'=>'固定金额 + 备注','legacy'=>'递增 + 备注'];
$entryPoints = ['external'=>'外部发卡平台','onsite'=>'站内支付'];
$methods = [
    'alipay'=>[$routes['alipay'], 'M3 3h6v6H3zM15 3h6v6h-6zM3 15h6v6H3zM15 14v4h3v3M21 14v3m0 2v2M14 20v1'],
    'transfer'=>['支付宝免挂监控免CK','M19 9V6H5a2 2 0 0 1 0-4h12v4M3 4v14a2 2 0 0 0 2 2h14v-4M21 10h-5a3 3 0 0 0 0 6h5zM16 13h.1']
];
$value = static function (array $input, string $key): string {
    return is_string($input[$key] ?? null) ? trim($input[$key]) : '';
};
$h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$tab = $value($_GET, 'tab');
if (!isset($tabs[$tab])) $tab = 'settings';
$status = $value($_GET, 'status');
if (!isset($statuses[$status])) $status = '';
$search = $value($_GET, 'q');
if (strlen($search) > 80) $search = '';
$page = max(1, min(1000000, (int)$value($_GET, 'page')));
$archived = $value($_GET,'archived')==='1';
$ordersUrl = 'payments.php?' . http_build_query(['tab'=>'orders', 'q'=>$search, 'status'=>$status] + ($archived ? ['archived'=>1] : []));
$binUrl = $ordersUrl.'&page='.$page;
$inBin = $tab==='orders' && $archived;
$operator = [(int)($_SESSION['admin_id']??0),(string)($_SESSION['admin_username']??'')];
$purge = $_SESSION['xgp_pay_purge']??null;
if ($purge && (($purge['expires']??0)<=time() || ($purge['operator']??null)!==$operator)) {
    unset($_SESSION['xgp_pay_purge']);
    $purge=null;
}
if (!$inBin || ($purge['url']??null)!==$binUrl || $value($_GET,'purge_check')!=='1') $purge=null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $value($_POST, 'action');
    $scope = array_key_exists('scope',$_POST) ? $value($_POST,'scope') : null;
    $wasPrivate = isset($_POST['private_view']) ? $value($_POST,'private_view')==='1' : null;
    $json = in_array($action,['test','save','disable','method_order'],true) && ($_SERVER['HTTP_ACCEPT'] ?? '') === 'application/json';
    $target = 'payments.php?tab=' . $tab;
    $error = '';
    try {
        if (!validateCsrfToken($value($_POST, 'csrf_token'))) {
            throw new InvalidArgumentException('表单已失效，请刷新页面后重试。');
        }
        if ($action==='method_order') {
            if ($tab!=='settings' || xgpPayNotifyUrl()==='') throw new InvalidArgumentException('请在本站 HTTPS 支付设置中操作。');
            xgpPaySaveMethodOrder($db, $_POST['method_order'] ?? null);
            $message = '收款方式排序已保存。';
            logOperation('支付设置', $message);
        } elseif ($action==='visibility') {
            $target = 'payments.php?tab=settings';
            $visibility = $value($_POST,'visibility');
            if ($tab!=='settings' || xgpPayNotifyUrl()==='') throw new InvalidArgumentException('请在本站 HTTPS 支付设置中操作。');
            xgpPaySetVisibility($db,$visibility);
            $message = $visibility==='private' ? '已切换到仅管理员实测，买家不能新下单，原订单不受影响。' : '已恢复所选购买入口。';
            logOperation('支付设置',$message);
        } elseif ($action==='disable') {
            if (!isset($methods[$scope]) || $value($_POST,'entry')!=='onsite') {
                throw new InvalidArgumentException('请选择要停用的支付方式。');
            }
            xgpPayConfigureSet($db, [], false, $scope, $wasPrivate);
            $message = '已停用'.$methods[$scope][0].'，原有配置已保留。';
            logOperation('支付设置',$message);
        } elseif ($action === 'save' || $action === 'test') {
            $target = 'payments.php?tab=settings';
            $testing = $action==='test';
            $entry = $value($_POST,'entry');
            // Older single-channel forms can be submitted until the first dual setup.
            if (!array_key_exists('entry',$_POST)) {
                $route = $value($_POST,'route');
                if (!isset($routes[$route]) || count(xgpPayRoutes(xgpPayRead($db,'active')))>1) {
                    throw new InvalidArgumentException('支付设置已更新，请刷新页面后重新选择。');
                }
                $entry = $route==='external' ? 'external' : 'onsite';
                $chosen = $entry==='external' ? [] : [in_array($route,$assisted,true) ? 'transfer' : 'alipay'];
                $mode = $route;
                $legacy = true;
            } else {
                if (!isset($entryPoints[$entry])) throw new InvalidArgumentException('请选择购买入口。');
                $chosen = $_POST['enabled'] ?? [];
                $mode = $value($_POST,'transfer_mode');
                $legacy = false;
            }
            if ($entry==='external' && ($testing || $chosen)) {
                throw new InvalidArgumentException('外部发卡与站内支付不能同时启用。');
            }
            if ($entry==='onsite' && (!is_array($chosen) || !$chosen || $chosen!==array_values($chosen))) {
                throw new InvalidArgumentException('请至少勾选一种站内支付方式。');
            }
            if ($scope!==null && ($legacy || !isset($methods[$scope]) || $chosen!==[$scope])) {
                throw new InvalidArgumentException('请单独保存当前支付方式。');
            }
            $entries = [];
            foreach ($chosen as $family) {
                if (!is_string($family) || !isset($methods[$family]) || isset($entries[$family])) {
                    throw new InvalidArgumentException('请选择有效的站内支付方式。');
                }
                if ($family==='transfer' && !in_array($mode,$assisted,true)) {
                    throw new InvalidArgumentException('请选择免挂支付的核对模式。');
                }
                $input = $legacy ? $_POST : ($_POST[$family] ?? null);
                if (!is_array($input)) throw new InvalidArgumentException('请补全已勾选的收款资料。');
                $input['route'] = $family==='transfer' ? $mode : $family;
                if (isset($input['timeout_minutes'])) {
                    $minutes = $value($input, 'timeout_minutes');
                    if (!preg_match('/\A(?:[1-9]|[12][0-9]|30)\z/', $minutes)) {
                        throw new InvalidArgumentException('请将支付时限设为 1 至 30 分钟的整数。');
                    }
                    $input['timeout'] = (string)((int)$minutes * 60);
                }
                $files = $legacy ? $_FILES : [];
                if (!$legacy) {
                    foreach (['app_cert','alipay_cert','root_cert'] as $file) {
                        foreach (['error','tmp_name','size'] as $attr) {
                            if (isset($_FILES[$family][$attr][$file])) $files[$file][$attr] = $_FILES[$family][$attr][$file];
                        }
                    }
                }
                $entries[$family] = [$input,$files];
            }
            xgpPayConfigureSet($db, $entries, $testing, $scope, $wasPrivate);
            if ($testing) {
                $message = '本次提交的收款资料检查通过。未保存、未收款，也未验证接口权限。';
            } else {
                $names = [];
                foreach ($entries as $family=>[$input]) {
                    $names[] = $methods[$family][0].($input['env']==='sandbox' ? '（仅沙箱）' : '（正式）');
                }
                $message = !$entries ? '已选择外部发卡，原发卡地址保留。' : '已保存：'.implode('、',$names).'。';
                if (xgpPayPrivate($db)) $message .= '仍为仅管理员实测，未开放购买。';
                logOperation('支付设置', $message);
            }
        } elseif ($action === 'product') {
            $target = 'payments.php?tab=products';
            $plan = [];
            foreach (['id', 'days', 'sort'] as $key) {
                $n = $value($_POST, $key);
                if (!preg_match('/\A[0-9]{1,10}\z/', $n)) {
                    throw new InvalidArgumentException('请填写正确的套餐编号、天数和排序。');
                }
                $plan[$key] = (int)$n;
            }
            if ($plan['id']) $target .= '&edit=' . $plan['id'];
            $plan['name'] = $value($_POST, 'name');
            $plan['cents'] = xgpPayParseCents($value($_POST, 'price'));
            foreach (['featured','enabled'] as $key) $plan[$key] = (int)($value($_POST, $key) === '1');
            xgpPayEnsure($db);
            $id = xgpPaySavePlan($db, $plan);
            $target = 'payments.php?tab=products';
            $message = '套餐已保存。已生成的订单不受此次修改影响。';
            logOperation('套餐管理', '保存套餐 #' . $id);
        } elseif ($action === 'delete_product') {
            $target = 'payments.php?tab=products';
            $id = $value($_POST, 'id');
            if ($tab !== 'products' || $value($_POST, 'confirmed') !== '1' ||
                !preg_match('/\A[1-9][0-9]{0,9}\z/', $id) || (int)$id > 2147483647) {
                throw new InvalidArgumentException('请先在套餐列表中确认要删除的套餐。');
            }
            xgpPayEnsure($db);
            xgpPayDeletePlan($db, (int)$id, $value($_POST, 'revision'));
            $message = '套餐已删除，原有订单和已发卡密均已保留。';
            logOperation('套餐管理', '删除套餐 #' . $id);
        } elseif (in_array($action,['purge_preview','purge_confirm','purge_cancel'],true)) {
            $target=$binUrl;
            if (!$inBin || xgpPayNotifyUrl()==='') {
                throw new InvalidArgumentException('请在本站 HTTPS 订单回收站中操作。');
            }
            $message='';
            if ($action==='purge_preview') {
                unset($_SESSION['xgp_pay_purge']);
                $mode=$value($_POST,'purge_mode');
                $numbers=match ($mode) {
                    'all'=>null,
                    'selected'=>is_array($_POST['numbers']??null)?$_POST['numbers']:[],
                    default=>[$mode],
                };
                $preview=xgpPayPurgePreview($db,$numbers);
                $_SESSION['xgp_pay_purge']=$preview+[
                    'nonce'=>bin2hex(random_bytes(24)), 'expires'=>time()+300, 'operator'=>$operator, 'url'=>$binUrl,
                    'numbers'=>$numbers, 'scope'=>match ($mode) {
                        'all'=>'整个回收站（跨所有页，忽略当前筛选）','selected'=>'本页勾选的订单',default=>'单笔订单',
                    },
                ];
                $target.='&purge_check=1#xp-purge-check';
            } else {
                if (!$purge || !hash_equals($purge['nonce'],$value($_POST,'nonce'))) {
                    throw new InvalidArgumentException('清理预览已失效，请重新选择并核对。');
                }
                unset($_SESSION['xgp_pay_purge']);
                if ($action==='purge_confirm') {
                    if ($value($_POST,'verified')!=='1') throw new InvalidArgumentException('请核对清理范围并勾选确认。');
                    $result=xgpPayPurgeExecute($db,$purge);
                    $message=sprintf('已永久清理 %d 笔，其中已付款 %d 笔；跳过 %d 笔（含预览后发生变化的订单）。',
                        $result['deleted'],$result['paid'],$result['skipped']);
                    logOperation('订单管理',$purge['scope'].' · '.$message);
                }
            }
        } elseif (in_array($action,['opc_recheck','opc_reissue'],true)) {
            $target = $binUrl;
            if ($tab!=='orders' || $archived || xgpPayNotifyUrl()==='' || $value($_POST,'verified')!=='1') {
                throw new InvalidArgumentException('请在本站 HTTPS 订单列表核对并确认。');
            }
            $number = $value($_POST,'number');
            $stamp = $value($_POST,'stamp');
            $current = xgpPayOrder($db,$number);
            if (!$current || $current['route']!=='opcpay' || $current['sandbox'] || $current['live_test'] || $current['paid_at']) {
                throw new InvalidArgumentException('仅可处理尚未发卡的一人付正式订单。');
            }
            $archive = xgpPaySql($db,'SELECT revision,archived_at FROM '.$db->getTable('xgp_pay_archive').' WHERE order_no=?',[$number])
                ->fetch(PDO::FETCH_ASSOC);
            $current['action_revision'] = (int)($archive['revision'] ?? 0);
            if (isset($archive['archived_at']) || !hash_equals(xgpPayActionStamp($current),$stamp)) {
                throw new InvalidArgumentException('订单已变化，请刷新后重新核对。');
            }
            $info = xgpOpcRecoveryInfo($db,$current);
            $check = $action==='opc_recheck';
            if ($info['protected'] || empty($info[$check?'can_check':'can_reissue'])) {
                throw new InvalidArgumentException('当前订单不支持此操作，请查看核验记录。');
            }
            if ($check) {
                $result = xgpOpcRecheck($db,$number);
                $message = match (true) {
                    !empty($result['card_key']) => '核验完成，原订单已发卡。请勿重复补发。',
                    ($result['opc_status'] ?? '')==='REFUNDED' => '平台已确认退款，未发卡。',
                    ($result['opc_status'] ?? '')==='PAID' => '平台已确认付款，正在等待权益生效。请勿重复补发。',
                    default => '本次核验尚未确认发卡，请查看该笔订单的核验记录。'
                };
            } else {
                $cents = xgpPayParseCents($value($_POST,'paid_amount'));
                if ($cents!==$current['cents']) throw new InvalidArgumentException('实收金额与原订单不符，未补发。');
                $trade = $value($_POST,'trade_no');
                $reason = $value($_POST,'reason');
                if (!preg_match('/\A[A-Za-z0-9_-]{12,64}\z/',$trade) || strcasecmp($number,$trade)===0) {
                    throw new InvalidArgumentException('请填写一人付真实交易号，不能填写本站订单号。');
                }
                if (!preg_match('/\A[^\p{Cc}<>]{1,160}\z/u',$reason)) throw new InvalidArgumentException('请填写 1 至 160 字的补发原因。');
                xgpOpcReissue($db,$number,$stamp,$operator[1],$trade,$reason,$cents);
                $message = '已按原订单补发，买家可在「我的订单」取卡。该单已开启防重复发卡保护。';
            }
            logOperation('订单管理',$number.' · 一人付'.($check?'重新核验':'原单补发'));
        } elseif (in_array($action,['cancel','archive','restore','reissue'],true)) {
            $target = $ordersUrl . '&page=' . $page;
            if ($tab!=='orders' || xgpPayNotifyUrl()==='' || $value($_POST,'verified')!=='1') {
                throw new InvalidArgumentException('请在 HTTPS 订单管理页面核对并确认。');
            }
            $number = $value($_POST,'number');
            $cents = $action==='reissue' ? xgpPayParseCents($value($_POST,'paid_amount')) : 0;
            xgpPayAdminAction($db,$number,$action,$value($_POST,'stamp'),(string)($_SESSION['admin_username'] ?? ''),
                $value($_POST,'trade_no'),$value($_POST,'log_id'),$value($_POST,'reason'),$cents);
            $message = match ($action) {
                'cancel'=>'已取消本站订单，未发起退款。请勿继续支付原二维码。',
                'archive'=>'订单已移入回收站。买家查询和对账记录不受影响。',
                'restore'=>'订单已恢复到正常列表。',
                'reissue'=>'已按下单时的套餐补发。买家刷新「我的订单」即可领取解锁码。',
            };
            logOperation('订单管理',$number.' · '.$message);
        } elseif ($action === 'refresh' || $action === 'approve') {
            $target = $ordersUrl . '&page=' . $page;
            $number = $value($_POST, 'number');
            if (!preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $number)) {
                throw new InvalidArgumentException('订单编号无效。');
            }
            xgpPayEnsure($db);
            if ($action === 'approve') {
                $ref = $value($_POST, 'review_ref');
                $current = xgpPayOrder($db, $number);
                if ($value($_POST, 'verified') !== '1' || $ref === '' ||
                    ($current['status'] ?? '') !== 'review' || !empty($current['sandbox']) || empty($current['live_test']) ||
                    !in_array($current['route'] ?? '', $assisted, true) ||
                    !hash_equals((string)($current['review_ref'] ?? ''), $ref)) {
                    throw new InvalidArgumentException('请重新核对订单和实际到账流水，再勾选确认。');
                }
                $logId = $value($_POST, 'log_id');
                if (!preg_match('/\A[A-Za-z0-9_-]{6,256}\z/', $logId)) {
                    throw new InvalidArgumentException('请填写支付宝的真实账务流水号，不是交易号。');
                }
                $order = xgpPayApprove($db, $number, $ref, $logId);
            } else {
                $order = xgpPayRefresh($db, $number);
            }
            $message = match ($order['status']) {
                'paid' => match (true) {
                    !empty($order['live_test']) => '实付测试已确认，未发卡，不计入套餐营收。',
                    !empty($order['sandbox']) => '沙箱订单已支付，不发卡。',
                    ($order['route'] ?? '') === 'opcpay' => '一人付订单已确认付款，请查看原单发卡记录。',
                    empty($order['auto_issued']) => '已确认到账并核对发卡结果。',
                    ($order['route'] ?? '') === 'balance' => '余额净增匹配唯一待支付订单，已自动发卡。未查询账单。',
                    ($order['route'] ?? '') === 'alipay' => '当面付已确认支付，已自动发卡。',
                    default => '已匹配入账流水并自动发卡。'
                },
                'review' => '无法自动确认订单归属，未发卡。请先查验支付宝实际入账流水。',
                'expired' => '该订单已超时，未发卡。',
                default => '暂未确认到账，未发放卡密。'
            };
            if ($order['route']==='opcpay' && $order['status']!=='paid') {
                $message = '一人付订单暂未发卡，请查看核验记录。';
            }
            logOperation($action === 'approve' ? '人工核款' : '支付查单', $number . ' · ' . $order['status']);
        } else {
            throw new InvalidArgumentException('操作无效，请刷新页面后重试。');
        }
    } catch (InvalidArgumentException $e) {
        $error = $e->getMessage() ?: '请检查输入内容。';
    } catch (Throwable $e) {
        $error = match ($action) {
            'purge_preview','purge_confirm','purge_cancel'=>'未完成永久清理，请核对订单、收款凭证、卡密和邮箱关联后重新预览。',
            'opc_recheck','opc_reissue'=>'暂时无法确认处理结果，请刷新核对一人付订单和发卡记录，切勿重复补发。',
            'cancel','restore','archive','reissue'=>'订单操作未完成。请刷新核对支付、发卡及流水记录后再处理。',
            'refresh' => '暂时无法核对支付结果，请稍后再查。',
            'approve' => '核款未完成，请刷新并检查订单状态和对应流水。',
            'product' => '无法保存套餐，请检查套餐内容及数据库权限。',
            'delete_product' => '暂时无法删除套餐，请刷新列表并检查一人付关联及数据库权限。',
            'method_order' => '暂时无法保存收款方式排序，请稍后重试。',
            default => '配置处理失败，请检查密钥、证书、扩展及存储目录权限。'
        };
    }
    if ($json) {
        header('Content-Type: application/json; charset=utf-8');
        $reply = ['ok'=>$error === '', 'message'=>$error ?: $message];
        if (!$error && $scope!==null && in_array($action, ['save','disable'], true)) {
            // Only public UI state is returned, never the encrypted profiles.
            $saved = xgpPayRead($db,'active');
            $reply['enabled'] = array_keys(xgpPayRoutes($saved));
            $reply['private'] = xgpPayPrivate($db);
            $reply['live'] = count(array_filter($reply['enabled'],
                static fn($id)=>($saved['profile_options'][$id]['env'] ?? '')==='production'));
            $reply['tail'] = substr($saved['profiles'][$scope] ?? '',-4);
            if ($scope==='transfer') $reply['has_qr'] = !empty($saved['profile_options']['transfer']['pay_qr']);
        }
        echo json_encode($reply, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }
    redirectAfterPost($target, $error ?: $message, $error ? 'danger' : 'success');
}

$warning = '';
$edit = (int)$value($_GET, 'edit');
try {
    $private = xgpPayPrivate($db);
    if ($tab === 'settings') {
        $settings = xgpPaySettings();
        $route = $settings['route'] ?? 'external';
        $onsite = isset($routes[$route]) && $route !== 'external';
        $callback = xgpPayNotifyUrl();
        $methodLabels = ['alipay'=>$routes['alipay'], 'transfer'=>'支付宝免挂支付', 'opcpay'=>'一人付'];
        $methodOrder = xgpPayMethodOrder($db);
        $activeGroup = in_array($route, $assisted, true) ? 'transfer' : 'alipay';
        $enabled = $settings['enabled_routes'];
        $selectedMode = $settings['transfer_route'];
        $selectedEntry = $onsite ? 'onsite' : 'external';
        // Never serialize the full settings record. Only the two profiles' public
        // display values and order rules may cross the boundary into the form.
        $profiles = [];
        foreach (array_keys($methods) as $group) {
            $fallback = $onsite && $activeGroup === $group ? $settings : [];
            $options = $settings['profile_options'][$group] ?? $fallback;
            $tail = (string)($settings['profiles'][$group] ?? $fallback['app_id'] ?? '');
            $profiles[$group] = [
                'tail'=>$callback && $tail !== '' ? substr($tail, -4) : '',
                'mode'=>($options['mode'] ?? '') === 'cert' ? 'cert' : 'key',
                'env'=>($options['env'] ?? '') === 'production' ? 'production' : 'sandbox',
                'minutes'=>intdiv((int)($options['timeout'] ?? 300), 60),
                'display_name'=>$options['display_name'] ?? '',
                'display_description'=>$options['display_description'] ?? '',
            ];
            if ($group === 'transfer') {
                $storedQr = trim((string)($options['pay_qr'] ?? ''));
                // Only legacy profiles with a saved link default to QR collection.
                $collection = $options['collection'] ?? 'fixed';
                if ($collection==='fixed' && $storedQr==='') $collection = 'personal';
                $rule = $options['distinguish'] ?? ($selectedMode==='balance' ? 'increment' : 'legacy');
                // Do not silently turn a saved memo check into amount-only matching.
                if ($collection==='fixed' && in_array($rule,['memo','legacy'],true)) $rule = '';
                $profiles[$group] += [
                    'collection'=>isset($collections[$collection]) ? $collection : 'personal',
                    'distinguish'=>$rule,
                    'pay_qr'=>$callback ? $storedQr : '',
                    'interval'=>(int)($options['interval'] ?? 10),
                    'step_cents'=>(int)($options['step_cents'] ?? 1),
                    'max_cents'=>(int)($options['max_cents'] ?? 10),
                ];
            }
        }
        $liveCount = count(array_filter(array_keys($enabled),static fn($key)=>$profiles[$key]['env']==='production'));
        $liveEntry = $private ? '仅管理员实测' : ($liveCount ? '站内支付 · '.$liveCount.' 种' : '');
        $address = $db->fetch('SELECT value FROM ' . $db->getTable('config') . ' WHERE name=?', ['payURL']);
        $host = parse_url(xgpPurchaseUrl($address['value'] ?? ''), PHP_URL_HOST);
    } else {
        xgpPayEnsure($db);
        if ($tab === 'products') {
            $plans = xgpPayPlans($db, false);
            $plan = ['id'=>0, 'name'=>'', 'days'=>30, 'sort'=>0, 'featured'=>0, 'enabled'=>0];
            if ($edit) {
                foreach ($plans as $row) if ((int)$row['id'] === $edit) $plan = $row;
                if (!$plan['id']) redirectAfterPost('payments.php?tab=products', '找不到要编辑的套餐。', 'warning');
            }
        } elseif ($tab === 'orders') {
            $list = xgpPayList($db, $search, $status, $page, $archived);
            $pages = max(1, (int)ceil($list['total'] / 20));
            if ($page > $pages) redirectAfterPost($ordersUrl . '&page=' . $pages);
        } else {
            $stats = xgpPayTotals($db);
        }
    }
} catch (Throwable $e) {
    $warning = '支付信息暂时无法读取，请检查支付配置和数据库权限。';
}

if ($tab === 'settings') {
    renderHeader('支付管理', 'payments', 'alipay');
} else {
    renderHeader($tabs[$tab], 'pay_' . $tab);
}
?>
<style>
.xpay {color:var(--gray-800);max-width:1160px;font-size:14px;line-height:1.6}
.xpay [hidden]{display:none!important}
.xpay fieldset,.xpay label,.xpay form,.xpay .xp-row>*{min-width:0}
.xpay fieldset{border:0}
.xpay a:not(.btn){color:#1d58b5;text-decoration:none}
.xpay a:not(.btn):hover{text-decoration:underline;text-underline-offset:4px}
.xpay .xp-card{border:1px solid var(--gray-200);background:white;border-radius:14px;margin-bottom:18px;overflow:hidden}
.xpay .xp-block{padding:22px 24px}
.xpay .xp-block+.xp-block{border-top:1px solid var(--gray-200)}
.xpay h3{font-size:17px;letter-spacing:.01em}
.xpay .xp-note,.xpay small{display:block;color:var(--gray-600);font-size:13px;line-height:1.65;font-weight:400}
.xpay .xp-row{display:flex;gap:10px;align-items:center;flex-wrap:wrap}
.xpay .xp-between{justify-content:space-between}
.xpay .xp-top{margin-top:16px}
.xpay .xp-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px}
.xpay .xp-methods{display:flex;flex-wrap:wrap;gap:9px;margin-top:13px}
.xpay .xp-choice{min-height:42px;display:inline-flex;align-items:center;justify-content:center;gap:8px;padding:7px 12px;border:1px solid var(--gray-300);border-radius:8px;font-size:14px;font-weight:600;cursor:pointer;color:var(--gray-700)}
.xpay .xp-choice svg{flex:none;color:#5c7190}
.xpay .xp-choice:hover{border-color:#93b7ef;background:#f8fbff}
.xpay .xp-choice:has(:checked),.xpay .xp-choice.xp-selected{border-color:#367aeb;color:#1556be;background:#f0f6ff}
.xpay .xp-choice.xp-selected svg,.xpay .xp-choice:has(:checked) svg{color:inherit}
.xpay .xp-choice:has(:focus-visible),.xpay .xp-modes label:has(:focus-visible){outline:2px solid #1d58b5;outline-offset:2px}
.xpay .xp-mode-line{display:flex;align-items:center;flex-wrap:wrap;gap:8px 14px;margin-top:14px}
.xpay .xp-mode-line>strong{font-size:13px;color:var(--gray-600)}
.xpay .xp-modes{display:inline-flex;background:#f1f4f9;border-radius:8px;padding:3px;gap:2px;max-width:100%}
.xpay .xp-modes label{display:flex;justify-content:center;align-items:center;position:relative;cursor:pointer;min-height:32px;padding:5px 14px;color:var(--gray-600);font-size:13px;border-radius:6px;line-height:1.45}
.xpay .xp-modes label:hover{color:#1556be}
.xpay .xp-modes label.xp-selected,.xpay .xp-modes label:has(:checked){background:#fff;color:#1556be;box-shadow:0 1px 4px #1e345b26;font-weight:600}
.xpay .xp-modes input[type=radio]{position:absolute;opacity:0;inset:0;width:100%;height:100%;cursor:pointer;margin:0}
.xpay .xp-method-hint{margin-top:10px}
.xpay .xp-method-line{display:flex;gap:8px 16px;align-items:center;flex-wrap:wrap;margin-top:14px}
.xpay .xp-method-line .xp-methods{margin-top:0}
.xpay .xp-method-line>strong{font-size:13px;color:var(--gray-600)}
.xpay .xp-order{display:grid;grid-template-columns:minmax(0,1fr) minmax(285px,1fr);align-items:center;gap:12px 28px}
.xpay .xp-order-list{grid-column:2;grid-row:1 / 3;margin:0;padding:0;list-style:none;border:1px solid var(--gray-200);border-radius:10px}
.xpay .xp-order-list li{display:flex;align-items:center;gap:8px;padding:6px 10px}
.xpay .xp-order-list li+li{border-top:1px solid var(--gray-200)}
.xpay .xp-order-list strong{margin-right:auto;font-size:14px}
.xpay .xp-order-list [data-rank]{display:grid;place-items:center;flex:none;width:24px;height:24px;border-radius:7px;background:#edf4fe;color:#1d58b5;font-size:13px;font-weight:600}
.xpay .xp-order-list button{display:grid;place-items:center;flex:none;width:36px;height:34px;border-radius:7px;border:1px solid var(--gray-200);color:#1d58b5;background:#fff;cursor:pointer}
.xpay .xp-order-list button:enabled:hover{background:#edf4fe;border-color:#93b7ef}
.xpay .xp-order-list button:disabled{opacity:.35}
.xpay .xp-order-list [data-move="1"] svg{transform:rotate(180deg)}
.xpay .xp-order [role=status]{color:#1d58b5;font-size:13px}
.xpay .xp-order [role=status].xp-failed{color:#ae3029}
.xpay .xp-profile summary{cursor:pointer;display:flex;align-items:center;gap:10px;flex-wrap:wrap;font-size:15px;font-weight:600;list-style:none}
.xpay .xp-profile summary::-webkit-details-marker{display:none}
.xpay .xp-profile summary::after{content:"";width:7px;height:7px;border-right:2px solid #657b97;border-bottom:2px solid #657b97;transform:rotate(45deg);margin:0 4px 3px auto}
.xpay .xp-profile details[open]>summary::after{transform:rotate(225deg);margin-top:7px}
.xpay .xp-profile summary:focus-visible{outline:2px solid #1d58b5;outline-offset:4px}
.xpay .xp-profile .xp-order-heading{padding-top:18px;border-top:1px solid var(--gray-200)}
.xpay .xp-profile .xp-tag{font-size:12px}
.xpay .xp-profile{padding-top:18px;padding-bottom:20px}
.xpay .xp-independent{border-top:1px solid var(--gray-200)}
.xpay .xp-independent[hidden]{display:none}
.xpay .xp-independent .xp-actions{padding:16px 0 0;margin-top:18px}
.xpay .xp-independent .xp-strip[role=status]{margin:0 24px 16px}
.xpay .xp-disable{padding:14px 24px}
.xpay .xp-chooser .xp-row.xp-note{display:flex}
.xpay .xp-profile summary{scroll-margin-top:85px}
.xpay .xp-channel-name{display:flex;align-items:center;gap:9px;font-size:16px}
.xpay .xp-copy{padding:0 0 14px;border-bottom:1px solid var(--gray-200)}
.xpay .xp-copy .xp-field small{display:inline;margin-left:5px}
.xpay .xp-copy .xp-note{margin-top:6px}
@media(min-width:781px){.xpay .xp-copy .xp-grid{grid-template-columns:minmax(0,1fr) minmax(0,2fr)}}
.xpay .xp-channel-name::before{content:"";display:inline-block;height:16px;width:4px;border-radius:4px;background:#2673de}
#pay-transfer .xp-channel-name::before{background:#0d9488}
#pay-assisted{padding:12px 16px;margin:16px 0 14px;background:#f7f9fc;border-radius:10px}
#pay-assisted .xp-mode-line{margin-top:0}
#pay-assisted .xp-mode-line+.xp-mode-line{margin-top:8px}
#pay-assisted .xp-mode-line>strong{min-width:6em}
#pay-assisted .xp-modes{background:#e8eef6}
#pay-assisted .xp-match{padding-top:9px;border-top:1px solid var(--gray-200)}
.xpay .xp-profile .xp-files[hidden]{display:none}
.xpay .xp-chooser .xp-modes label{min-height:34px;font-size:14px}
.xpay .xp-chooser .xp-choice input{margin:0;width:16px;height:16px}
.xpay .xp-chooser .xp-choice{min-height:39px}
.xpay .xp-chooser .xp-methods{align-items:stretch}
.xpay .xp-chooser .xp-tag{max-width:100%;white-space:normal}
.xpay .xp-example{display:flex;align-items:center;flex-wrap:wrap;gap:8px;background:#eff8f7;color:#145e59;border-radius:8px;padding:12px 14px;font-size:13px}
.xpay .xp-example output{font-weight:600;font-variant-numeric:tabular-nums}
.xpay .xp-match{color:var(--gray-600);font-size:13px;margin-top:9px;line-height:1.65}
.xpay .xp-balance-tip{color:#965500}
.xpay .xp-rules{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:16px}
.xpay .xp-rules fieldset{display:contents}
.xpay .xp-rules .form-control{font-variant-numeric:tabular-nums}
.xpay .xp-qr-input{display:flex;align-items:stretch;gap:10px;flex-wrap:wrap}
.xpay .xp-qr-input .form-control{flex:1 1 245px;min-width:0}
.xpay .xp-qr-input button{flex:0 0 auto;min-height:42px;display:inline-flex;justify-content:center;align-items:center;gap:7px}
.xpay .xp-qr-note{margin-top:6px}
.xpay .xp-qr-feedback{display:flex;align-items:baseline;gap:10px;flex-wrap:wrap;font-size:13px}
#pay-qr-status:not(:empty){margin-top:7px;color:#1556be}
#pay-qr-status[data-state=error]{color:#a72b37}
#pay-qr-status[data-state=success]{color:#047257}
#pay-qr-undo{border:0;background:none;padding:0;color:#1556be;font-size:13px;text-decoration:underline;cursor:pointer}
@media(max-width:560px){.xpay .xp-qr-input>*{width:100%}}
.xpay .xp-blue{color:#1267d2;background:#e2efff}
.xpay input[type=radio],.xpay input[type=checkbox]{accent-color:#246bdb;width:17px;height:17px;flex:none}
.xpay .xp-choice input{width:14px;height:14px;margin:0 0 0 4px}
.xpay .xp-strip{border-radius:9px;padding:12px 16px;background:var(--gray-50);overflow-wrap:anywhere}
.xpay .xp-strip.xp-warning,.xpay .xp-pending{color:#914600;background:#fff6e5}
.xpay .xp-strip.xp-error{color:#9f2634;background:#fef2f2}
.xpay .xp-tag{display:inline-flex;gap:6px;align-items:center;border-radius:7px;font-size:12px;font-weight:600;white-space:nowrap;padding:3px 9px}
.xpay .xp-paid{color:#047257;background:#e8f7f0}
.xpay .xp-review{color:#7041a8;background:#f2edff}
.xpay .xp-expired{color:#475569;background:#f1f5f9}
.xpay .xp-failed{color:#9a3412;background:#fff1e7}
.xpay .xp-form-label{display:block;font-weight:600;margin-bottom:6px}
.xpay .form-control{display:block;width:100%;border-radius:8px;min-height:42px;font-weight:400;font-family:inherit;padding:9px 12px;border:1px solid var(--gray-300)}
.xpay .form-control:focus{border-color:#367aeb}
.xpay .xp-field{display:block;font-weight:600}
.xpay .xp-field .form-control{margin-top:6px}
.xpay .xp-field small{margin-top:4px}
.xpay textarea.form-control{resize:vertical;min-height:80px;font-family:Consolas,monospace;font-size:13px;line-height:1.6}
.xpay .xp-secret{-webkit-text-security:disc}
.xpay .xp-secret::placeholder{-webkit-text-security:none}
.xpay .xp-binary{display:grid;grid-template-columns:1fr 1fr;background:var(--gray-100);padding:4px;border-radius:9px}
.xpay .xp-binary label{display:flex;gap:8px;align-items:center;justify-content:center;padding:7px 4px;color:var(--gray-600);cursor:pointer}
.xpay .xp-binary label:has(:checked),.xpay .xp-binary label.xp-selected{color:#1d58b5;background:white;box-shadow:var(--shadow-sm);font-weight:600;border-radius:6px}
.xpay .xp-binary input{width:14px;height:14px}
.xpay .xp-files{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px;margin-top:16px}
.xpay input[type=file]{font-size:12px;max-width:100%;padding:8px}
.xpay input[type=file]::file-selector-button{border:none;border-radius:5px;color:#1d58b5;background:#e8f1ff;padding:5px 8px;cursor:pointer}
.xpay .xp-actions{padding:16px 24px;border-top:1px solid var(--gray-200);display:flex;align-items:center;flex-wrap:wrap;gap:12px}
.xpay button:disabled{opacity:.55;cursor:not-allowed;box-shadow:none;transform:none}
.xpay .xp-actions .xp-note{margin-left:auto}
.xpay .xp-table{border-collapse:collapse;text-align:left;width:100%;font-size:14px;font-variant-numeric:tabular-nums}
.xpay .xp-table th{background:var(--gray-50);color:var(--gray-600);font-size:13px}
.xpay .xp-table td,.xpay .xp-table th{padding:14px 18px;border-top:1px solid var(--gray-200);overflow-wrap:anywhere}
.xpay .xp-table td:last-child,.xpay .xp-table th:last-child{text-align:right}
.xpay .xp-table td:last-child{white-space:nowrap}
.xpay .xp-table code{font-size:13px;user-select:all}
.xpay .xp-table .xp-evidence{max-width:245px;margin-top:5px}
.xpay .xp-opc-history{max-width:320px;font-size:13px;margin-top:5px;white-space:normal}
.xpay .xp-opc-history summary{color:#1d58b5;cursor:pointer}
.xpay .xp-opc-history ol{list-style:none;margin:5px 0 0;padding:0;text-align:left;max-height:260px;overflow:auto}
.xpay .xp-opc-history li{border-left:2px solid #c4dbff;padding:0 8px;margin:9px 0}
.xpay .xp-opc-history small{font-size:12px}
.xpay .xp-table .xp-review-form{margin-top:8px;white-space:normal}
.xpay .xp-review-form summary{display:inline-block;cursor:pointer;border-radius:7px;padding:6px 12px;font-size:13px;font-weight:600;color:#1d58b5;background:#e8f1ff}
.xpay .xp-review-form summary::after{content:' ›'}
.xpay .xp-review-form[open] summary::after{content:' ‹'}
.xpay .xp-review-form form{max-width:260px;margin:10px 0 0 auto;font-size:13px;text-align:left}
.xpay .xp-review-form label{margin:10px 0}
.xpay .xp-review-form .xp-verified{display:flex;align-items:flex-start;gap:7px}
.xpay .xp-review-form input{margin-top:2px}
.xpay .xp-review-form button{width:100%}
.xpay .xp-live-tools{display:flex;align-items:center;gap:8px;flex-wrap:wrap}
.xpay .xp-live-tools form{margin:0}
.xpay .xp-operate{display:flex;gap:6px;flex-wrap:wrap;justify-content:flex-end;margin-top:7px}
.xpay .xp-op{font:inherit;font-size:12px;line-height:1.5;border:none;padding:5px 9px;cursor:pointer;border-radius:7px;background:#edf4fe;color:#1e5bbb}
.xpay .xp-op[data-op="archive"],.xpay .xp-op[data-op="cancel"]{color:#a83934;background:#fff1ef}
.xpay .xp-op[data-op="reissue"],.xpay .xp-op[data-op="opc_reissue"]{background:#ecf8f3;color:#067353}
.xpay .xp-op:hover{filter:brightness(.95)}
.xpay .xp-purge-one{font:inherit;font-size:12px;line-height:1.5;border:none;padding:5px 9px;cursor:pointer;border-radius:7px;color:#a83934;background:#fff1ef}
.xpay .xp-purge-one:hover{background:#ffe4e0}
.xpay .xp-purge-label{display:inline-flex;align-items:center;gap:7px;font-size:13px;cursor:pointer}
.xpay .xp-purge-label input{flex:none;width:16px;height:16px}
.xpay #xp-purge-check{scroll-margin-top:88px;line-height:1.7}
.xpay #xp-purge-check details{margin:8px 0}
.xpay #xp-purge-check code{display:block;overflow-wrap:anywhere}
.xpay #xp-confirm{position:fixed;inset:0;border:none;max-width:min(460px,94vw);max-height:90dvh;width:100%;padding:22px;margin:auto;border-radius:16px;box-sizing:border-box;color:inherit;overflow:auto;box-shadow:0 20px 60px #13243e35}
.xpay #xp-confirm::backdrop{background:rgba(15,30,52,.42)}
.xpay #xp-confirm .xp-field,.xpay #xp-confirm p{margin:10px 0}
.xpay #xp-confirm code{font-size:12px;overflow-wrap:anywhere}
.xpay #xp-confirm .xp-verified{display:flex;gap:8px;align-items:baseline;font-size:13px;margin:14px 0}
.xpay #xp-confirm .xp-row{justify-content:flex-end}
.xpay .xp-filter input{flex:1;min-width:200px}
.xpay .xp-filter select{width:auto}
.xpay .xp-empty{background:#fbfdff;color:var(--gray-600);text-align:center;border-top:1px solid var(--gray-200);padding:40px 16px}
.xpay .xp-stats{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:14px}
.xpay .xp-stats .xp-card{padding:20px}
.xpay .xp-stats strong{display:block;font-size:clamp(22px,2.1vw,30px);letter-spacing:-.02em;overflow-wrap:anywhere;font-variant-numeric:tabular-nums;margin-top:8px}
.xpay .xp-stats span{font-size:13px;color:var(--gray-600)}
.xpay .xp-stats .xp-first{background:#f1f7ff;border-color:#bdd7ff;color:#1d58b5}
.xpay .xp-tally{font-size:24px;font-weight:700}
@media(max-width:1120px){
.xpay .xp-stats,.xpay .xp-rules{grid-template-columns:repeat(2,minmax(0,1fr))}
.xpay .xp-table td,.xpay .xp-table th{padding:12px}
}
@media(max-width:780px){
.xpay .xp-block,.xpay .xp-actions{padding:16px}
.xpay .xp-order{grid-template-columns:minmax(0,1fr)}
.xpay .xp-order-list{grid-column:auto;grid-row:auto}
.xpay .xp-order-list li{padding:6px;gap:6px}
.xpay .xp-order-list button{width:40px;height:40px}
.xpay .xp-grid,.xpay .xp-files{grid-template-columns:minmax(0,1fr);gap:10px}
.xpay .xp-methods{gap:8px;width:100%}
.xpay .xp-chooser .xp-choice{min-height:42px;justify-content:flex-start}
.xpay .xp-chooser .xp-choice svg{margin-left:auto}
.xpay .xp-choice{flex:1 1 auto;font-size:13px;padding:7px 9px;gap:6px;min-height:44px}
.xpay .xp-choice input{margin:0}
.xpay .xp-mode-line{gap:7px;margin-top:12px}
#pay-assisted{padding:12px 10px}
#pay-assisted .xp-distinctions{display:grid;grid-template-columns:repeat(2,minmax(0,1fr))}
.xpay .xp-modes{width:100%}
.xpay .xp-modes label{flex:1 1 0;min-height:38px;padding:5px 2px;font-size:13px}
.xpay .xp-rules{gap:12px}
.xpay .xp-rules .xp-field{font-size:13px}
.xpay .xp-table,.xpay .xp-table tbody{display:block}
.xpay .xp-table thead{display:none}
.xpay .xp-table tr{display:block;padding:12px 16px;border-top:1px solid var(--gray-200)}
.xpay .xp-table td{display:block;text-align:right;position:relative;padding:5px 0 5px 76px;border:none}
.xpay .xp-table td::before{content:attr(data-label);color:var(--gray-600);position:absolute;left:0;top:6px;font-size:13px}
.xpay .xp-table .xp-evidence,.xpay .xp-opc-history{max-width:none}
.xpay .xp-review-form form{max-width:none}
.xpay .xp-filter input{flex-basis:100%}
.xpay .xp-stats{gap:10px;margin-bottom:14px}
.xpay .xp-stats .xp-card{padding:14px;margin:0}
.xpay .xp-actions .xp-note{margin-left:0}
}
</style>
<div class="xpay">
<?= getPrgMessage() ?>
<?php if (!$warning && $tab === 'settings'): ?>
<section class="xp-card">
    <div class="xp-block xp-row xp-between">
        <div><h3>实付测试 <span class="xp-tag <?= $private?'xp-pending':'xp-blue' ?>"><?= $private?'仅管理员实测 · 已暂停购买':'未暂停购买' ?></span></h3>
        <p class="xp-note"><?= $private?'可保存正式 APPID 和密钥，保存不会开放购买。原订单可继续查询和结算。':'先切换到「仅管理员实测」，再保存正式资料。进入测试页不会自动暂停购买。' ?></p></div>
        <div class="xp-live-tools">
            <form method="post" id="xp-visibility">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="visibility">
                <button name="visibility" value="<?= $private?'public':'private' ?>" class="btn <?= $private?'btn-secondary':'btn-primary' ?>" <?= $callback?'':'disabled' ?>><?= $private?'开放购买':'仅管理员实测' ?></button>
            </form>
            <script>
            document.getElementById('xp-visibility').addEventListener('submit',event=>{
                const open=event.submitter?.value==='public';
                if (!confirm(open?'将按已保存设置恢复买家购买入口。确认开放？':'暂停买家新下单，保留原订单。请先保存或记下未提交的内容。确认切换？')) event.preventDefault();
            });
            </script>
        <a class="btn btn-secondary" href="../buy.php?live_test=1" target="_blank" rel="noopener noreferrer">各渠道实付测试 →</a>
        </div>
    </div>
</section>
<?php endif; ?>
<?php if ($warning): ?>
    <?= showMessage($warning, 'danger') ?>
<?php elseif ($tab === 'settings'): ?>
<form id="pay-method-order" class="xp-card xp-block xp-order" method="post" action="payments.php?tab=settings"
      data-default="<?= $h(implode(',',XGP_PAY_DEFAULT_ORDER)) ?>" data-secure="<?= $callback ? 1 : 0 ?>" aria-labelledby="pay-order-title">
    <?= csrfField() ?>
    <input type="hidden" name="action" value="method_order">
    <div>
        <h3 id="pay-order-title">收款方式排序</h3>
        <p class="xp-note">从上到下排列购买页的收款方式。只展示当前可用的渠道，排序不会更改开关或收款资料。</p>
    </div>
    <ol class="xp-order-list" aria-label="收款方式显示顺序">
        <?php foreach ($methodOrder as $index=>$key): ?>
        <li data-method="<?= $h($key) ?>">
            <input type="hidden" name="method_order[]" value="<?= $h($key) ?>">
            <span data-rank aria-hidden="true"><?= $index+1 ?></span>
            <strong><?= $h($methodLabels[$key]) ?></strong>
            <?php foreach ([-1=>'上移',1=>'下移'] as $move=>$direction): ?>
                <button type="button" data-move="<?= $move ?>" aria-label="<?= $h($direction.$methodLabels[$key]) ?>" title="<?= $direction ?>" disabled>
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 20V4m-7 7 7-7 7 7"/></svg>
                </button>
            <?php endforeach; ?>
        </li>
        <?php endforeach; ?>
    </ol>
    <div class="xp-row">
        <button type="submit" class="btn btn-primary" disabled>保存排序</button>
        <button type="button" class="btn btn-secondary" id="pay-method-reset" disabled>恢复默认</button>
        <span role="status"><?= $callback ? '' : '请通过本站 HTTPS 地址修改排序。' ?></span>
    </div>
</form>
<script>
(() => {
    const form = document.getElementById('pay-method-order');
    if (form.dataset.secure !== '1') return;
    const list = form.querySelector('ol');
    const save = form.querySelector('[type=submit]');
    const reset = document.getElementById('pay-method-reset');
    const status = form.querySelector('[role=status]');
    const byId = new Map(Array.from(list.children, row => [row.dataset.method, row]));
    const current = () => Array.from(list.children, row => row.dataset.method).join(',');
    let saved = current(), busy = false;
    function refresh(message, failed = false) {
        const order = current();
        Array.from(list.children).forEach((row, i) => {
            row.querySelector('[data-rank]').textContent = i + 1;
            row.querySelector('[data-move="-1"]').disabled = busy || i === 0;
            row.querySelector('[data-move="1"]').disabled = busy || row === list.lastElementChild;
        });
        save.disabled = busy || order === saved;
        reset.disabled = busy || order === form.dataset.default;
        status.classList.toggle('xp-failed', failed);
        status.textContent = message ?? (order === saved ? '' : '尚未保存');
    }
    list.addEventListener('click', event => {
        const button = event.target.closest('button[data-move]');
        if (!button || button.disabled || busy) return;
        const row = button.closest('li');
        if (button.dataset.move === '-1') row.previousElementSibling.before(row);
        else row.nextElementSibling.after(row);
        refresh();
        (button.disabled ? row.querySelector('button:enabled') : button).focus({preventScroll:true});
    });
    reset.addEventListener('click', () => {
        for (const id of form.dataset.default.split(',')) list.appendChild(byId.get(id));
        refresh();
    });
    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (save.disabled || busy) return;
        busy = true;
        refresh('正在保存…');
        try {
            const res = await fetch(form.getAttribute('action'), {
                method:'POST', body:new FormData(form), headers:{Accept:'application/json'}, redirect:'error', mode:'same-origin'
            });
            const reply = await res.json();
            if (!res.ok || typeof reply.ok !== 'boolean') throw new Error();
            if (reply.ok) saved = current();
            busy = false;
            refresh(reply.message, !reply.ok);
        } catch {
            busy = false;
            refresh('未能确认保存结果，请刷新后核对。', true);
        }
    });
    refresh();
})();
</script>
<div class="xp-card" id="pay-shell">
<form method="post" id="pay-settings" data-secure="<?= $callback ? 1 : 0 ?>" data-private="<?= $private?1:0 ?>" autocomplete="off">
    <?= csrfField() ?>
    <input type="hidden" name="private_view" value="<?= $private?1:0 ?>">
    <section class="xp-block xp-chooser">
        <div class="xp-row xp-between">
            <h3 id="pay-method-title">购买入口</h3>
            <span class="xp-tag xp-blue" id="pay-live" data-fallback="<?= $host ? '外部发卡' : '未显示' ?>">当前入口 · <?= $h($liveEntry ?: ($host ? '外部发卡' : '未显示')) ?></span>
        </div>
        <div class="xp-method-line">
            <div class="xp-modes" role="radiogroup" aria-labelledby="pay-method-title">
                <?php foreach ($entryPoints as $key=>$label): ?>
                    <label>
                        <input type="radio" name="entry" value="<?= $key ?>" <?= $key===$selectedEntry ? 'checked' : '' ?>>
                        <?= $h($label) ?>
                    </label>
                <?php endforeach; ?>
            </div>
            <a id="pay-visit" href="../buy.php" target="_blank" rel="noopener noreferrer" <?= $onsite?'':'hidden' ?>>查看已保存的购买页 ↗</a>
        </div>
        <fieldset id="pay-onsite" <?= $onsite ? '' : 'hidden disabled' ?>>
            <div class="xp-method-line">
                <strong id="pay-channel-title">支付方式</strong>
                <div class="xp-methods" role="group" aria-labelledby="pay-channel-title">
                    <?php foreach ($methods as $key=>[$label,$path]): ?>
                        <label class="xp-choice">
                            <input type="checkbox" name="enabled[]" value="<?= $key ?>" <?= isset($enabled[$key])?'checked':'' ?>
                                   data-saved="<?= isset($enabled[$key])?'1':'0' ?>" aria-controls="pay-<?= $key ?>">
                            <span><?= $h($label) ?></span>
                            <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="<?= $h($path) ?>"/></svg>
                        </label>
                    <?php endforeach; ?>
                </div>
            </div>
            <div class="xp-row xp-between xp-note xp-method-hint">
                <span id="pay-help" aria-live="polite">勾选后填写并保存该方式的资料。可同时开启多种方式供买家选择。</span>
                <a href="payments.php?tab=products">管理在售套餐 →</a>
            </div>
        </fieldset>
        <div class="xp-row xp-between xp-note xp-method-hint" id="pay-external" <?= !$onsite ? '' : 'hidden' ?>>
            <span><?= $host ? '保存后，用户点击「购买卡密」会跳转到已设置的外部发卡平台。切换到站内支付不会清除发卡地址。' : '请先设置有效的发卡地址，否则保存为外部发卡后，用户将看不到「购买卡密」入口。' ?></span>
            <a href="sources.php">设置发卡地址 →</a>
        </div>
        <button type="submit" name="action" value="save" id="pay-save" class="btn btn-primary xp-top" <?= $onsite?'hidden disabled':'' ?>>保存为外部发卡</button>
    </section>
</form>
    <?php foreach ($methods as $group=>[$label]):
        $profile = $profiles[$group];
        $cert = $profile['mode']==='cert';
        $production = $profile['env']==='production';
        $isTransfer = $group==='transfer';
        $displayDefaults = xgpPayDisplayDefaults($isTransfer ? $selectedMode : 'alipay', $isTransfer ? ($profile['distinguish'] ?: 'increment') : null);
        $checked = isset($enabled[$group]);
    ?>
    <form method="post" class="xp-independent" enctype="multipart/form-data" autocomplete="off" <?= $checked?'':'hidden' ?>>
        <?= csrfField() ?>
        <input type="hidden" name="entry" value="onsite">
        <input type="hidden" name="private_view" value="<?= $private?1:0 ?>">
        <input type="hidden" name="scope" value="<?= $group ?>">
        <div class="xp-disable xp-row xp-between" data-part="disable" hidden>
            <span class="xp-note" data-part="off-hint"></span>
            <button type="submit" class="btn btn-secondary" name="action" value="disable">确认停用<?= $h($label) ?></button>
        </div>
    <fieldset class="xp-block xp-profile" id="pay-<?= $group ?>" data-channel="<?= $group ?>"
              data-tail="<?= $h($profile['tail']) ?>" data-env="<?= $profile['env'] ?>" data-mode="<?= $profile['mode'] ?>"
              <?= $checked ? '' : 'hidden disabled' ?>>
        <input type="hidden" name="enabled[]" value="<?= $group ?>">
        <details open>
            <summary>
                <span class="xp-channel-name"><?= $h($label) ?></span>
                <span data-part="saved" class="xp-tag <?= $profile['tail'] ? 'xp-paid' : 'xp-expired' ?>"><?= $profile['tail'] ? '已存 · 尾号 '.$h($profile['tail']) : '待配置' ?></span>
                <span class="xp-note" data-part="summary"></span>
            </summary>
            <?php if ($isTransfer): ?>
            <fieldset id="pay-assisted" <?= isset($enabled['transfer']) ? '' : 'hidden disabled' ?>>
                <div class="xp-mode-line">
                    <strong id="pay-collection-title">收款方式</strong>
                    <div class="xp-modes" role="radiogroup" aria-labelledby="pay-collection-title">
                        <?php foreach ($collections as $key=>$title): ?>
                            <label>
                                <input type="radio" name="transfer[collection]" data-field="collection" value="<?= $key ?>" <?= $profile['collection']===$key ? 'checked' : '' ?>>
                                <?= $h($title) ?>
                            </label>
                        <?php endforeach; ?>
                    </div>
                </div>
                <div class="xp-mode-line">
                    <strong id="pay-mode-title">查账方式</strong>
                    <div class="xp-modes" role="radiogroup" aria-labelledby="pay-mode-title">
                        <?php foreach ($assisted as $key): ?>
                            <label>
                                <input type="radio" name="transfer_mode" value="<?= $key ?>"
                                       data-hint="<?= $h(xgpPayDisplayDefaults($key)['display_description']) ?>"
                                       data-amount-hint="<?= $h(xgpPayDisplayDefaults($key,'increment')['display_description']) ?>"
                                       <?= $selectedMode===$key ? 'checked' : '' ?>>
                                <?= $h($routes[$key]) ?>
                            </label>
                        <?php endforeach; ?>
                    </div>
                </div>
                <div class="xp-mode-line">
                    <strong id="pay-rule-title">订单区分方式</strong>
                    <div class="xp-modes xp-distinctions" role="radiogroup" aria-labelledby="pay-rule-title">
                        <?php foreach ($distinctions as $key=>$title):
                            $needsLedger = in_array($key,['memo','legacy'],true);
                            $locked = $needsLedger && ($selectedMode==='balance' || $profile['collection']==='fixed');
                        ?>
                            <label <?= $locked ? 'hidden' : '' ?>>
                                <input type="radio" name="transfer[distinguish]" data-field="distinguish" value="<?= $key ?>"
                                       <?= $needsLedger?'data-ledger':'required' ?> <?= $locked?'disabled':'' ?> <?= !$locked && $profile['distinguish']===$key?'checked':'' ?>>
                                <?= $h($title) ?>
                            </label>
                        <?php endforeach; ?>
                    </div>
                </div>
                <div class="xp-strip xp-warning" data-part="choose-rule" role="status" <?= $profile['distinguish']!=='' ? 'hidden' : '' ?>>
                    原设置仍按备注核对。请选择订单区分方式并保存，新规则只对保存后的新订单生效。
                </div>
                <fieldset data-part="transfer" <?= $profile['collection']!=='fixed' ? 'hidden disabled' : (!$callback ? 'disabled' : '') ?>>
                    <label for="pay-qr-link" class="xp-form-label xp-top">支付宝收款码链接</label>
                    <div class="xp-qr-input">
                        <input type="url" id="pay-qr-link" class="form-control" name="<?= $group ?>[pay_qr]" data-field="pay_qr"
                            required spellcheck="false" autocomplete="off" aria-describedby="pay-qr-help pay-qr-status"
                            value="<?= $h($profile['pay_qr']) ?>" placeholder="手动粘贴 https://qr.alipay.com/…">
                        <?php if ($callback): ?>
                        <!-- Deliberately unnamed: the form submits only the editable link. -->
                        <input type="file" id="pay-qr-file" accept="image/png,image/jpeg,image/webp" hidden>
                        <button type="button" id="pay-qr-pick" class="btn btn-secondary" aria-describedby="pay-qr-help" hidden>
                            <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round" stroke-linecap="round" aria-hidden="true"><rect x="3" y="3" width="18" height="18" rx="3"/><circle cx="8" cy="8" r="1.5"/><path d="M3 17l5-5 3 3 5-6 5 6"/></svg>
                            选择收款码图片
                        </button>
                        <?php endif; ?>
                    </div>
                    <small class="xp-qr-note" id="pay-qr-help">请使用未设金额的收款码，确保收款账号与查账账号一致。买家只需按订单实付金额付款，无需备注。<br>可手填链接，或选择 PNG、JPG、WebP 图片（不超过 8 MB），仅在本机识别，不上传图片。</small>
                    <div class="xp-qr-feedback">
                        <span id="pay-qr-status" role="status" aria-live="polite" aria-busy="false" data-state="idle"></span>
                        <button type="button" id="pay-qr-undo" hidden>撤销回填</button>
                    </div>
                </fieldset>
                <div class="xp-match" aria-live="polite">
                    <div class="xp-row xp-between">
                        <span id="pay-permissions"></span>
                        <a href="payments.php?tab=orders&amp;status=review">待核对订单 →</a>
                    </div>
                    <div id="pay-balance-rule" class="xp-balance-tip" <?= $selectedMode==='balance' ? '' : 'hidden' ?>>
                        同一环境下与当面付同时开启时，需填写两个独立收款账户的不同 PID；否则请选择账单模式或余额 + 账单。
                    </div>
                    <div id="pay-bill-rule" <?= $selectedMode==='balance' ? 'hidden' : '' ?>></div>
                    <div id="pay-dynamic-rule" class="xp-balance-tip" hidden></div>
                </div>
            </fieldset>
            <?php endif; ?>
            <div class="xp-copy xp-top">
                <div class="xp-grid">
                    <label class="xp-field">显示名称<small>选填</small>
                        <input class="form-control" name="<?= $group ?>[display_name]" maxlength="24"
                               value="<?= $h($profile['display_name']) ?>" placeholder="<?= $h($displayDefaults['display_name']) ?>">
                    </label>
                    <label class="xp-field">支付说明<small>选填</small>
                        <input class="form-control" name="<?= $group ?>[display_description]" maxlength="80"
                               value="<?= $h($profile['display_description']) ?>" placeholder="<?= $h($displayDefaults['display_description']) ?>">
                    </label>
                </div>
                <p class="xp-note">仅在购买页展示。留空使用默认文案，清空后保存即可恢复。</p>
            </div>
            <p class="xp-note xp-method-hint" data-part="tip"></p>
            <div class="xp-grid xp-top">
                <div>
                    <span class="xp-form-label" id="<?= $group ?>-mode-label">接口加签方式</span>
                    <div class="xp-binary" role="radiogroup" aria-labelledby="<?= $group ?>-mode-label">
                        <label><input type="radio" name="<?= $group ?>[mode]" data-field="mode" value="key" <?= !$cert ? 'checked' : '' ?>>普通公钥</label>
                        <label><input type="radio" name="<?= $group ?>[mode]" data-field="mode" value="cert" <?= $cert ? 'checked' : '' ?>>公钥证书</label>
                    </div>
                </div>
                <div>
                    <span class="xp-form-label" id="<?= $group ?>-env-label">运行环境</span>
                    <div class="xp-binary" role="radiogroup" aria-labelledby="<?= $group ?>-env-label">
                        <label><input type="radio" name="<?= $group ?>[env]" data-field="env" value="sandbox" <?= !$production ? 'checked' : '' ?>>沙箱测试</label>
                        <label><input type="radio" name="<?= $group ?>[env]" data-field="env" value="production" <?= $production ? 'checked' : '' ?>><?= $private?'正式资料':'正式收款' ?></label>
                    </div>
                </div>
            </div>
            <div class="xp-strip xp-top xp-warning" data-part="sandbox">
                本渠道为沙箱。如需实付测试，请改选正式资料，并使用上方的独立实测入口。
                <?php if ($isTransfer): ?><strong data-part="sandbox-qr">沙箱不会把真实收款码变成测试码，请勿用真实账户扫码转账。</strong><?php endif; ?>
            </div>
            <?php // Only collect merchant credentials on the configured HTTPS origin. ?>
            <?php if (!$callback): ?>
                <div class="xp-strip xp-top xp-error" role="alert">请先为本站开通 HTTPS，再通过站点配置的 HTTPS 域名打开后台。当前不能输入收款资料，外部发卡仍可使用。</div>
            <?php endif; ?>
            <fieldset data-part="credentials" <?= !$callback ? 'disabled' : '' ?>>
                <div class="xp-grid xp-top">
                    <label class="xp-field">应用 APPID
                        <input class="form-control" name="<?= $group ?>[app_id]" data-field="app_id" inputmode="numeric" maxlength="32" placeholder="支付宝开放平台的应用 ID">
                    </label>
                    <label class="xp-field"><span data-part="pid-title">商户 PID（选填）</span>
                        <input class="form-control" name="<?= $group ?>[seller_id]" data-field="seller_id" inputmode="numeric" maxlength="32" pattern="[0-9]{16}" title="请留空或填写 16 位数字" placeholder="可留空，或填写 16 位商户 PID">
                        <small data-part="pid-help"><?= $isTransfer ? '留空时按应用查账，请确认收款码与查账账户一致。' : '留空时使用应用签约账户。' ?>同一应用已存的 PID 会保留。</small>
                    </label>
                </div>
                <div class="xp-grid xp-top" data-part="key-pair">
                    <label class="xp-field">应用私钥
                        <textarea name="<?= $group ?>[private_key]" data-field="private_key" rows="3" class="form-control xp-secret" spellcheck="false" autocomplete="off" placeholder="粘贴与当前应用匹配的 RSA2 私钥"></textarea>
                    </label>
                    <label class="xp-field" data-part="public">支付宝公钥
                        <textarea name="<?= $group ?>[public_key]" data-field="public_key" rows="3" class="form-control" spellcheck="false" autocomplete="off" placeholder="粘贴支付宝公钥，不是应用公钥"></textarea>
                    </label>
                </div>
                <div class="xp-row xp-top" data-part="multi" hidden>
                    <input type="file" data-part="select-files" accept=".crt,.pem" multiple hidden>
                    <button type="button" class="btn btn-secondary" data-part="pick">一次选择三份证书</button>
                    <span class="xp-note" role="status" data-part="file-info">按支付宝原文件名自动分配，也可以在下方分别选择。</span>
                </div>
                <fieldset data-part="certs" class="xp-files">
                    <?php foreach (['app_cert'=>'应用公钥证书','alipay_cert'=>'支付宝公钥证书','root_cert'=>'支付宝根证书'] as $key=>$title): ?>
                        <label class="xp-field"><?= $title ?>
                            <input name="<?= $group ?>[<?= $key ?>]" data-field="<?= $key ?>" class="form-control" type="file" accept=".crt,.pem">
                            <small>选择对应的 .crt 文件</small>
                        </label>
                    <?php endforeach; ?>
                </fieldset>
            </fieldset>
            <?php if (!$isTransfer): ?>
            <div class="xp-strip xp-top" data-part="notify">
                <div class="xp-row xp-between">
                    <strong>异步通知地址</strong>
                    <code><?= $callback ? $h($callback) : '需先配置本站 HTTPS 地址' ?></code>
                </div>
                <small>下单时自动传给支付宝。配置检测不发起支付，不能验证实际到账或公网回调。</small>
            </div>
            <?php endif; ?>
            <div class="xp-row xp-between xp-order-heading xp-top">
                <h3>订单设置</h3>
                <span class="xp-note">保存后用于新订单</span>
            </div>
            <div class="xp-rules xp-top">
                <label class="xp-field">支付时限（分钟）
                    <input class="form-control" type="number" name="<?= $group ?>[timeout_minutes]" data-field="timeout_minutes" inputmode="numeric" required min="1" max="30" step="1" value="<?= $profile['minutes'] ?>">
                    <small>1–30 分钟，默认 5 分钟</small>
                </label>
                <?php if ($isTransfer): ?>
                    <label class="xp-field">查询间隔（秒）
                        <input class="form-control" type="number" name="<?= $group ?>[interval]" data-field="interval" inputmode="numeric" required min="5" max="60" step="1" value="<?= $profile['interval'] ?>">
                        <small>5–60 秒，默认 10 秒</small>
                    </label>
                <fieldset data-part="increments" <?= $profile['distinguish']==='memo' ? 'hidden disabled' : '' ?>>
                    <label class="xp-field"><span data-part="step-title">每次调整（分）</span>
                        <input class="form-control" type="number" name="<?= $group ?>[step_cents]" data-field="step_cents" inputmode="numeric" required min="1" max="10" step="1" value="<?= $profile['step_cents'] ?>">
                        <small>1–10 分，1 分 = 0.01 元</small>
                    </label>
                    <label class="xp-field">累计上限（分）
                        <input class="form-control" type="number" name="<?= $group ?>[max_cents]" data-field="max_cents" inputmode="numeric" required min="0" max="100" step="1" value="<?= $profile['max_cents'] ?>">
                        <small>0–100 分，0 表示仅原价</small>
                    </label>
                </fieldset>
                <?php endif; ?>
            </div>
            <?php if ($isTransfer): ?>
            <div data-part="monitor">
                <div class="xp-example xp-top">
                    <span>同价订单示例</span>
                    <output data-part="preview" aria-live="polite"></output>
                </div>
                <p class="xp-note xp-top">每笔订单独立计时，超时后停止查款。没有待支付订单时不请求支付宝。</p>
                <p class="xp-note xp-top"><strong>后台查款 · </strong><?php if (xgpPayWorkerHealthy($db)): ?>
                    看护在线，买家离开页面后仍可查款。查询失败会在订单有效期内重试。
                <?php elseif (xgpPayCanWake()): ?>
                    当前未检测到看护心跳。转账下单时将尝试启动，以订单管理中显示的状态为准。
                <?php else: ?>
                    未检测到看护，请启用 CLI 看护后再使用关页查款。当前仅由付款页触发核对。
                <?php endif; ?></p>
            </div>
            <?php endif; ?>
            <div class="xp-actions">
                <button type="submit" name="action" value="save" class="btn btn-primary" <?= !$callback?'disabled':'' ?>><?= $private?'仅保存资料':($checked ? '保存配置' : '保存并开启') ?></button>
                <button type="submit" name="action" value="test" class="btn btn-secondary" <?= !$callback?'disabled':'' ?>>检测配置</button>
                <span class="xp-note">仅保存<?= $h($label) ?>的设置</span>
            </div>
        </details>
    </fieldset>
        <div class="xp-strip" data-part="result" role="status" aria-live="polite" hidden></div>
    </form>
    <?php endforeach; ?>
</div>
<script>
(() => {
    const form = document.getElementById('pay-settings');
    const privateMode = form.dataset.private==='1';
    const get = id => document.getElementById('pay-' + id);
    const secure = form.dataset.secure === '1';
    const choices = Array.from(form.querySelectorAll('input[name="enabled[]"]'));
    let busy = false;

    // Separate controls per channel: no copying credentials from one form to
    // another. A disabled fieldset is skipped by validation and by FormData.
    function prepare(choice) {
        const box = get(choice.value);
        const panel = box.form;
        const result = panel.querySelector('[data-part="result"]');
        const part = key => box.querySelector('[data-part="' + key + '"]');
        const field = name => panel.elements.namedItem(box.dataset.channel + '[' + name + ']');
        const details = box.querySelector('details');
        const transfer = box.dataset.channel === 'transfer';
        const hints = Array.from(part('credentials').querySelectorAll('[placeholder], .xp-files small')).map(el => ({
            el, original: el.placeholder || el.textContent, file: el.tagName === 'SMALL'
        }));
        const qr = transfer ? field('pay_qr') : null;
        const pidHelp = part('pid-help').textContent;
        let suspendedRule = '';
        box.addEventListener('invalid', () => { details.open = true; }, true);
        box.addEventListener('input', event => {
            result.hidden = true;
            const name = event.target.dataset.field;
            if (qr && ['app_id','seller_id'].includes(name) && qr.value === qr.defaultValue) qr.value = '';
            if (transfer && ['step_cents','max_cents'].includes(name)) preview();
            if (name==='timeout_minutes') summary();
        });
        box.addEventListener('change', event => {
            if (event.target.dataset.field==='distinguish') suspendedRule='';
            if (qr && event.target.dataset.field==='collection' && box.dataset.readingQr==='1') {
                qr.dispatchEvent(new Event('input', {bubbles:true}));
            }
            if (qr && event.target.dataset.field==='env') {
                qr.value = event.target.value === box.dataset.env && !field('app_id').value && !field('seller_id').value
                    ? qr.defaultValue : '';
            }
        });
        function summary() {
            const terms = [
                field('env').value==='production' ? (privateMode?'正式资料 · 未开放':'正式收款') : '沙箱测试',
                field('mode').value==='cert' ? '公钥证书' : '普通公钥',
                (field('timeout_minutes').value || '—') + ' 分钟'
            ];
            if (transfer) {
                const labels = box.querySelectorAll('#pay-assisted input:checked');
                terms.unshift(...Array.from(labels, input=>input.parentNode.textContent.trim()));
            }
            part('summary').textContent = terms.join(' · ');
        }
        function updateTransfer(reuse) {
            const collection = field('collection').value;
            const dynamic = collection!=='fixed';
            const mode = box.querySelector('[name="transfer_mode"]:checked');
            const balance = mode.value==='balance';
            const rule = field('distinguish');
            // Only dynamic transfers checked against a ledger can use a memo.
            const allowMemo = dynamic && !balance;
            if (!allowMemo && ['memo','legacy'].includes(rule.value)) {
                suspendedRule = rule.value;
                rule.value = 'increment';
            }
            for (const radio of box.querySelectorAll('[data-ledger]')) {
                radio.disabled = radio.parentNode.hidden = !allowMemo;
            }
            if (allowMemo && suspendedRule) {
                rule.value = suspendedRule;
                suspendedRule = '';
            }
            const amountOnly = !['memo','legacy'].includes(rule.value);
            part('choose-rule').hidden = !!rule.value;
            const sandbox = field('env').value==='sandbox';
            if (qr) {
                part('transfer').hidden = dynamic;
                part('transfer').disabled = dynamic || !secure;
            }
            part('increments').hidden = part('increments').disabled = rule.value==='memo';
            part('step-title').textContent = rule.value==='decrement' ? '每次递减（分）' : '每次递增（分）';
            const pid = field('seller_id');
            pid.required = dynamic && !reuse;
            part('pid-title').textContent = dynamic ? '收款商户 PID（必需）' : '商户 PID（选填）';
            part('pid-help').textContent = dynamic ? '请确认 16 位 PID 是本应用的收款账户。已保存的同一应用 PID 可留空沿用。' : pidHelp;
            if (dynamic) pid.placeholder = reuse ? '已存可留空，否则请填写 16 位 PID' : '请输入 16 位收款商户 PID';
            const needsProduction = dynamic && sandbox;
            const envError = '个人转账和扫码转账仅限正式环境。请在下方选择正式环境并填写对应资料。';
            box.querySelector('[data-field="env"][value="sandbox"]').setCustomValidity(needsProduction ? envError : '');
            get('dynamic-rule').hidden = !dynamic;
            get('dynamic-rule').textContent = needsProduction ? envError :
                '动态入口会尝试预填金额和备注，是否生效取决于支付宝客户端。请先用管理员实付测试核对收款人和到账情况。';
            get('permissions').textContent = {
                balance: '只查余额，不查账单。建议使用专用收款账户。',
                bill: '只查入账流水。', hybrid: '同时查余额和入账流水。'
            }[mode.value] + (!rule.value ? '' : amountOnly ? '按实付金额区分，买家无需填写备注。' : '需在付款前确认订单备注码。');
            get('balance-rule').hidden = !balance;
            get('bill-rule').hidden = balance;
            get('bill-rule').textContent = amountOnly
                ? '建议使用专用收款账户。同额入账无法唯一匹配时，由管理员核对，不会重复发卡。'
                : '请先实测收款码。支付宝账单未返回备注码且商户单号不匹配时，不凭同额入账发卡。';
            field('display_description').placeholder = amountOnly ? mode.dataset.amountHint : mode.dataset.hint;
        }
        function preview() {
            const step = field('step_cents');
            const cap = field('max_cents');
            const out = part('preview');
            const rule = field('distinguish').value;
            if (!rule) {
                out.textContent = '请选择订单区分方式';
                return;
            }
            if (rule==='memo') {
                out.textContent = '均付 ¥10.00，以每笔订单的备注码区分';
                return;
            }
            const sign = rule==='decrement' ? -1 : 1;
            if (!step.validity.valid || !cap.validity.valid) {
                out.textContent = '请先填写范围内的整数。';
                return;
            }
            const count = Math.floor(cap.valueAsNumber / step.valueAsNumber) + 1;
            const amounts = Array.from({length: Math.min(count, 3)}, (_,i) =>
                '¥' + ((1000 + sign * i * step.valueAsNumber) / 100).toFixed(2));
            out.textContent = amounts.join(' → ') + (count > 3 ? ' → …' : '') +
                (count > 1 ? ' · 最多 ' + count + ' 档' : ' · 仅原价') + (rule==='legacy' ? ' · 仍需备注码' : '');
        }
        part('pick').addEventListener('click', () => part('select-files').click());
        part('select-files').addEventListener('change', event => {
            const files = [...event.target.files], info = part('file-info');
            event.target.value = '';
            if (!files.length) return;
            const keys = {app_cert:/^appCertPublicKey/i, alipay_cert:/^alipayCertPublicKey(?:_RSA2)?\./i, root_cert:/^alipayRootCert/i};
            try {
                if (files.length!==3) throw new Error();
                const entries = Object.entries(keys).map(([key,rule]) => {
                    const matched=files.filter(f => rule.test(f.name) && /\.(crt|pem)$/i.test(f.name));
                    if (matched.length!==1 || matched[0].size>131072) throw new Error();
                    const dt=new DataTransfer();
                    dt.items.add(matched[0]);
                    return [key,dt.files];
                });
                for (const [key,list] of entries) field(key).files=list;
                info.textContent='已分配三份证书，请点击「检测配置」核对。';
                result.hidden=true;
            } catch {
                info.textContent='请选择三份使用原文件名的证书，或在下方分别选择。';
            }
        });
        const save = panel.querySelector('button[value="save"]');
        const off = panel.querySelector('[data-part="disable"]');
        const stop = off.querySelector('button');
        panel.addEventListener('submit', async event => {
            event.preventDefault();
            if (busy || !event.submitter || !secure || box.dataset.readingQr==='1') return;
            const action = event.submitter.value;
            if ((action==='disable') === choice.checked) return;
            const data = new FormData(panel);
            data.set('action',action);
            busy = true;
            result.hidden = false;
            result.className = 'xp-strip xp-pending';
            result.textContent = action==='test' ? '正在检测…' : '正在保存…';
            // Do not allow a second configuration write while this one is in flight.
            form.inert = true;
            panel.dataset.sending = '1';
            box.disabled = true;
            stop.disabled = true;
            document.querySelectorAll('.xp-independent button[type=submit]').forEach(el => el.disabled=true);
            try {
                const res = await fetch('payments.php?tab=settings', {
                    method:'POST',body:data,headers:{Accept:'application/json'},redirect:'error',mode:'same-origin'
                });
                const reply = await res.json();
                if (reply.ok && action!=='test') {
                    for (const item of choices) item.dataset.saved = reply.enabled.includes(item.value) ? '1' : '0';
                    if (action==='save') {
                        box.dataset.tail = reply.tail;
                        box.dataset.mode = field('mode').value;
                        box.dataset.env = field('env').value;
                        part('saved').className = 'xp-tag xp-paid';
                        part('saved').textContent = '已存 · 尾号 ' + reply.tail;
                        part('credentials').querySelectorAll('input,textarea').forEach(input => input.value='');
                        part('file-info').textContent = '按支付宝原文件名自动分配，也可分别选择。';
                        suspendedRule = '';
                        if (qr) {
                            // Only the selected method submits a QR. Never retain another account's link.
                            if (data.has('transfer[pay_qr]')) qr.defaultValue = qr.value;
                            else qr.value = qr.defaultValue = reply.has_qr ? qr.defaultValue : '';
                            qr.dispatchEvent(new Event('qr-saved'));
                        }
                    }
                    const live = get('live');
                    live.textContent = '当前入口 · ' + (reply.private ? '仅管理员实测' : reply.live ? '站内支付 · ' + reply.live + ' 种' : live.dataset.fallback);
                    get('visit').hidden = false;
                }
                result.textContent = reply.message;
                result.className = 'xp-strip ' + (reply.ok ? 'xp-paid' : 'xp-error');
            } catch {
                result.textContent = '未能确认操作结果，请刷新页面查看已保存状态。';
                result.className = 'xp-strip xp-error';
            } finally {
                delete panel.dataset.sending;
                form.inert = busy = false;
                document.querySelectorAll('.xp-independent button[type=submit]').forEach(el => el.disabled=!secure);
                update();
            }
        });
        return onsite => {
            const saved = choice.dataset.saved==='1';
            const enabled = onsite && choice.checked;
            const last = choices.filter(item => item.dataset.saved==='1').length===1;
            const pendingOff = onsite && saved && !choice.checked;
            panel.hidden = !onsite || (!enabled && !pendingOff && result.hidden);
            off.hidden = !pendingOff;
            stop.hidden = last;
            stop.disabled = !secure || !pendingOff || last || busy;
            off.querySelector('[data-part="off-hint"]').textContent = last
                ? '如需停用最后一种方式，请先开启其他方式，或在上方切换并保存为外部发卡。'
                : '确认停用后，保留已保存的配置和原订单。';
            save.textContent = privateMode ? '仅保存资料' : saved ? '保存配置' : '保存并开启';
            if (enabled && box.hidden) details.open = true;
            box.hidden = !enabled;
            box.disabled = !enabled || !secure || panel.dataset.sending==='1';
            if (!enabled) return;
            const cert = field('mode').value === 'cert';
            const reuse = box.dataset.tail && field('mode').value===box.dataset.mode && field('env').value===box.dataset.env;
            part('tip').textContent = reuse
                ? '密钥等资料留空即可沿用。更换应用或商户时，请重新填写完整资料。'
                : (transfer ? '请填写能查询收款账户的应用资料，三个核对模式共用一套资料。' : '请填写已开通当面付的支付宝应用资料。');
            part('credentials').querySelectorAll('[name]').forEach(input => input.required = !reuse && input.dataset.field!=='seller_id');
            for (const {el, original, file} of hints) {
                if (el.dataset.field==='seller_id') {
                    el.placeholder = reuse ? '选填 · 同一应用留空沿用原设置' : original;
                    continue;
                }
                if (file) el.textContent = reuse ? '已配置（留空沿用）' : original;
                else el.placeholder = reuse ? '已配置' + (el.dataset.field==='app_id' ? ' · 尾号 ' + box.dataset.tail : '') + '（留空沿用）' : original;
            }
            part('public').hidden = field('public_key').disabled = cert;
            part('certs').disabled = part('certs').hidden = !cert;
            part('multi').hidden = !cert || typeof DataTransfer !== 'function';
            part('key-pair').style.gridTemplateColumns = cert ? 'minmax(0,1fr)' : '';
            part('sandbox').hidden = field('env').value!=='sandbox';
            if (transfer) {
                updateTransfer(reuse);
                preview();
            }
            summary();
        };
    }
    const editors = choices.map(prepare);
    function update() {
        const onsite = form.elements.entry.value === 'onsite';
        const selected = choices.filter(el => onsite && el.checked);
        const assisted = selected.some(el => el.value==='transfer');
        get('external').hidden = onsite;
        get('onsite').disabled = get('onsite').hidden = !onsite;
        get('assisted').disabled = get('assisted').hidden = !assisted;
        get('help').textContent = privateMode ? '勾选渠道，选择正式资料并保存。仅供管理员实测，买家不能新下单。'
            : !selected.length ? '勾选后展开对应配置，保存后开启。可多选。'
            : selected.length===1 ? '各方式单独保存。开启多种方式后，买家可在付款时选择。'
            : '每种支付方式单独配置。买家可在付款时选择已开启的正式渠道。';
        editors.forEach(show => show(onsite));
        get('save').hidden = onsite;
        get('save').disabled = onsite || busy;
        document.querySelectorAll('#pay-shell input[type=radio],#pay-shell input[type=checkbox]').forEach(el => {
            el.parentNode.classList.toggle('xp-selected', el.checked);
        });
    }
    get('shell').addEventListener('change', event => {
        if (event.target.type==='checkbox') {
            get(event.target.value).form.querySelector('[data-part="result"]').hidden = true;
        }
        if (['radio','checkbox'].includes(event.target.type)) update();
    });
    window.addEventListener('pageshow', update);
    update();
})();
</script>
<?php if ($callback): ?><script defer src="assets/js/pay-qr.js?v=1"></script><?php endif; ?>
<?php elseif ($tab === 'products'): ?>
<section class="xp-card">
    <form method="post">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="product">
        <input type="hidden" name="id" value="<?= (int)$plan['id'] ?>">
        <div class="xp-block">
            <h3><?= $edit ? '编辑套餐' : '新增套餐' ?></h3>
            <p class="xp-note">有效期从卡密激活时开始。排序数字越大，套餐越靠前。</p>
            <div class="xp-grid xp-top">
                <label class="xp-field">套餐名称
                    <input class="form-control" required name="name" maxlength="60" placeholder="例如：月卡" value="<?= $h($plan['name']) ?>">
                </label>
                <label class="xp-field">价格（元）
                    <input class="form-control" required type="number" min="0.01" max="999999.99" step="0.01" inputmode="decimal" name="price" placeholder="0.00" value="<?= $edit ? $h(xgpPayMoney((int)$plan['cents'])) : '' ?>">
                </label>
                <label class="xp-field">有效天数（0 为永久）
                    <input class="form-control" required type="number" min="0" max="36500" name="days" inputmode="numeric" value="<?= (int)$plan['days'] ?>">
                </label>
                <label class="xp-field">排序权重
                    <input class="form-control" required type="number" min="0" max="999999" name="sort" inputmode="numeric" value="<?= (int)$plan['sort'] ?>">
                </label>
            </div>
            <div class="xp-row xp-top">
                <label class="xp-row"><input type="checkbox" name="enabled" value="1" <?= $plan['enabled'] ? 'checked' : '' ?>>上架销售</label>
                <label class="xp-row"><input type="checkbox" name="featured" value="1" <?= $plan['featured'] ? 'checked' : '' ?>>标记推荐</label>
            </div>
        </div>
        <div class="xp-actions">
            <button class="btn btn-primary" type="submit"><?= $edit ? '保存修改' : '添加套餐' ?></button>
            <?php if ($edit): ?><a href="payments.php?tab=products" class="btn btn-secondary">取消</a><?php endif; ?>
            <p class="xp-note">未勾选「上架销售」的套餐不会在购买页显示。</p>
        </div>
    </form>
</section>
<section class="xp-card">
    <div class="xp-block xp-row xp-between">
        <h3>套餐列表</h3>
        <span class="xp-note">已上架 <?= array_sum(array_column($plans, 'enabled')) ?> 个 · 共 <?= count($plans) ?> 个</span>
    </div>
    <?php if (!$plans): ?>
        <div class="xp-empty">还没有套餐。请先填写上方表单，添加第一个套餐。</div>
    <?php else: ?>
        <table class="xp-table">
            <thead><tr><th>套餐</th><th>授权时间</th><th>售价</th><th>排序</th><th>状态</th><th>操作</th></tr></thead>
            <tbody>
            <?php foreach ($plans as $row): ?>
                <tr>
                    <td data-label="套餐"><strong><?= $h($row['name']) ?></strong>
                        <?php if ($row['featured']): ?><span class="xp-tag xp-blue">推荐</span><?php endif; ?>
                    </td>
                    <td data-label="授权时间"><?= $row['days'] ? (int)$row['days'] . ' 天' : '永久' ?></td>
                    <td data-label="售价">¥ <?= $h(xgpPayMoney((int)$row['cents'])) ?></td>
                    <td data-label="排序"><?= (int)$row['sort'] ?></td>
                    <td data-label="状态"><span class="xp-tag <?= $row['enabled'] ? 'xp-paid' : 'xp-expired' ?>"><?= $row['enabled'] ? '在售' : '已下架' ?></span></td>
                    <td data-label="操作">
                        <a href="payments.php?tab=products&amp;edit=<?= (int)$row['id'] ?>" class="btn btn-sm btn-secondary">编辑</a>
                        <button type="button" class="btn btn-sm btn-danger" data-remove-plan="<?= (int)$row['id'] ?>"
                            data-revision="<?= $h(xgpPayPlanRevision($row)) ?>"
                            data-summary="<?= $h($row['name'].' · '.($row['days'] ? $row['days'].' 天' : '永久').' · ¥'.xgpPayMoney((int)$row['cents'])) ?>"
                            aria-haspopup="dialog">删除</button>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <dialog id="xp-confirm" aria-labelledby="xp-remove-plan-title">
            <form method="post" action="payments.php?tab=products" autocomplete="off">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="delete_product">
                <input type="hidden" name="id">
                <input type="hidden" name="revision">
                <h3 id="xp-remove-plan-title">确认删除套餐？</h3>
                <p><strong id="xp-remove-plan-name"></strong></p>
                <p class="xp-note">删除后不能恢复该套餐。已创建的订单保留原价格和授权时间，已发卡密不受影响。</p>
                <div class="xp-row xp-top">
                    <button type="button" class="btn btn-secondary" autofocus>取消</button>
                    <button type="submit" class="btn btn-danger" name="confirmed" value="1">确认删除</button>
                </div>
            </form>
        </dialog>
        <script>
        (() => {
            const dialog = document.getElementById('xp-confirm');
            const form = dialog.querySelector('form');
            const confirmButton = form.querySelector('[name=confirmed]');
            form.querySelector('[type=button]').onclick = () => dialog.close();
            for (const button of document.querySelectorAll('[data-remove-plan]')) {
                button.onclick = () => {
                    form.elements.namedItem('id').value = button.dataset.removePlan;
                    form.elements.namedItem('revision').value = button.dataset.revision;
                    document.getElementById('xp-remove-plan-name').textContent = button.dataset.summary;
                    if (typeof dialog.showModal === 'function') dialog.showModal();
                    else if (window.confirm('确认删除「' + button.dataset.summary + '」？删除后无法恢复。已创建的订单和卡密保留。')) confirmButton.click();
                };
            }
        })();
        </script>
    <?php endif; ?>
</section>
<?php elseif ($tab === 'orders'): ?>
<section class="xp-card">
    <div class="xp-block">
        <div class="xp-row xp-between"><h3><?= $archived?'订单回收站':'支付订单' ?> <span class="xp-note">共 <?= (int)$list['total'] ?> 笔</span></h3>
            <a href="payments.php?tab=orders<?= $archived?'':'&amp;archived=1' ?>"><?= $archived?'← 返回订单列表':'回收站 →' ?></a></div>
        <?php $queued=xgpPayWorkerHasWork($db); $watching=xgpPayWorkerHealthy($db,$queued); ?>
        <p class="xp-note xp-top">自动查款 · <?php if (!$queued): ?>
            暂无需要自动核对的转账或一人付订单。<?= $watching?'看护在线。':'' ?>
        <?php elseif ($watching): ?>
            看护在线，关页后继续核对。可在一人付订单的「核验记录」中查看进度。
        <?php else: ?>
            <strong>有待核对订单，但未检测到看护心跳。</strong>请检查 CLI 看护或在订单列表中手动核对。
        <?php endif; ?></p>
        <form class="xp-row xp-filter xp-top" method="get" action="payments.php">
            <input type="hidden" name="tab" value="orders">
            <?php if ($archived): ?><input type="hidden" name="archived" value="1"><?php endif; ?>
            <input type="search" class="form-control" name="q" value="<?= $h($search) ?>" maxlength="80" aria-label="订单号、数字 ID 或交易号" placeholder="订单号、数字 ID 或交易号">
            <select class="form-control" name="status" aria-label="支付状态">
                <?php foreach ($statuses as $key=>$title): ?>
                    <option value="<?= $key ?>" <?= $status === $key ? 'selected' : '' ?>><?= $title ?></option>
                <?php endforeach; ?>
            </select>
            <button class="btn btn-primary" type="submit">查询</button>
            <a class="btn btn-secondary" href="payments.php?tab=orders<?= $archived?'&amp;archived=1':'' ?>">重置</a>
        </form>
        <div class="xp-row xp-between xp-top">
            <p class="xp-note"><?= $archived?'移入回收站后买家仍可查单。永久清理后无法恢复，已发卡密和设备授权保留。':'待付款先查单。仅已收款但漏发的异常订单可核实补发，按下单时套餐发放一次。' ?></p>
            <a href="payments.php?tab=orders&amp;status=review">只看待核对 →</a>
        </div>
        <?php if ($archived): ?>
        <p class="xp-note">付款中、待核对、查款中、仍在结算保护期或发卡邮件投递结果未明的订单会保留。请先处理异常，或在保护期结束后重试。</p>
        <?php if ($purge):
            $holdLabels=['window'=>'支付或结算保护期内','busy'=>'正在查款','review'=>'待核对、待发放权益或关联异常',
                'mail'=>'邮件发送中或结果未明','changed'=>'不在回收站'];
            $count=count($purge['targets']);
        ?>
        <form class="xp-strip xp-warning xp-top" id="xp-purge-check" method="post" autocomplete="off">
            <?= csrfField() ?>
            <input type="hidden" name="nonce" value="<?= $h($purge['nonce']) ?>">
            <strong>永久清理确认 · <?= $h($purge['scope']) ?></strong>
            <p>共 <?= $count+$purge['skipped'] ?> 笔，预计清理 <strong><?= $count ?> 笔（已付款 <?= $purge['paid'] ?> 笔）</strong>，跳过 <?= $purge['skipped'] ?> 笔。</p>
            <?php if ($purge['holds']): ?>
            <p>跳过原因：<?php foreach ($purge['holds'] as $reason=>$n): ?><?= $h($holdLabels[$reason]) ?> <?= (int)$n ?> 笔。<?php endforeach; ?></p>
            <?php endif; ?>
            <?php if ($purge['numbers']!==null): ?>
                <details open><summary>已选择的订单</summary>
                <?php foreach (array_unique($purge['numbers']) as $id): ?>
                    <code><?= $h($id) ?> · <?= isset($purge['targets'][$id])?'将清理':'跳过' ?></code>
                <?php endforeach; ?>
                </details>
            <?php endif; ?>
            <?php if ($count): ?>
                <p>永久删除本站订单、该单操作历史、订单邮箱关联和发卡邮件任务（含待发、失败记录）。买家将无法再查该单、凭该单取卡或重发卡密邮件。本站营收将扣除该单原计入的金额；若邮箱没有其他符合条件的已付款订单，将从群发名单移除。</p>
                <p>不会退款，也不会删除已发卡密、撤销设备授权或删除邮箱账号。系统保留必要的收款防重摘要。预览有效期 5 分钟，只处理此次核对且状态未变化的订单。</p>
                <label class="xp-purge-label xp-top"><input type="checkbox" name="verified" value="1" required>我已核对范围和已付款笔数，确认永久清理后无法恢复。</label>
            <?php endif; ?>
            <div class="xp-row xp-top">
                <button class="btn btn-secondary" type="submit" name="action" value="purge_cancel" formnovalidate>返回回收站</button>
                <?php if ($count): ?><button class="btn btn-danger" type="submit" name="action" value="purge_confirm">确认永久清理 <?= $count ?> 笔</button><?php endif; ?>
            </div>
        </form>
        <?php else: ?>
            <?php if ($value($_GET,'purge_check')==='1'): ?><p class="xp-strip xp-warning xp-top">清理预览已失效，请重新选择并核对。</p><?php endif; ?>
            <form class="xp-row xp-top" id="xp-purge-review" method="post" action="<?= $h($binUrl) ?>" autocomplete="off">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="purge_preview">
                <?php if ($list['items']): ?>
                    <label class="xp-purge-label"><input type="checkbox" id="xp-purge-page">全选本页</label>
                    <button type="submit" class="btn btn-sm btn-secondary" name="purge_mode" value="selected">清理勾选订单</button>
                <?php endif; ?>
                <button type="submit" class="btn btn-sm btn-danger" name="purge_mode" value="all">清理全部（跨页，忽略筛选）</button>
                <span class="xp-note">先预览，确认后才会永久删除。</span>
            </form>
        <?php endif; ?>
        <?php endif; ?>
    </div>
    <?php if (!$list['items']): ?>
        <div class="xp-empty"><?= $search || $status ? '没有符合条件的订单。' : '暂无支付订单。' ?></div>
    <?php else: ?>
        <table class="xp-table">
            <thead><tr><th>订单号 / 付款方式</th><th>套餐 / 应付</th><th>下单时间</th><th>状态 / 核对信息</th><th>操作 / 发卡</th></tr></thead>
            <tbody>
            <?php foreach ($list['items'] as $row):
                $method = $row['route'] ?? 'alipay';
                $methodLabel = $method === 'opcpay' ? '一人付' : ($routes[$method] ?? '其他');
                $displayStatus = !empty($row['entry_failed']) ? 'failed' : $row['status'];
                $transfer = in_array($method, $assisted, true);
                // Use this order's frozen rule, never the current checkout settings.
                $orderRule = match (substr((string)($row['marker'] ?? ''),0,2)) {
                    'IA','CA','NA'=>'increment', 'ID','CD','ND'=>'decrement',
                    'IM','CM','NM'=>'memo', 'IS','CS','NS'=>'legacy', default=>null,
                };
                $review = $row['status'] === 'review';
                $canApprove = !$archived && $review && $transfer && !empty($row['live_test']) && !empty($row['review_ref']);
                $operations = xgpPayActionChoices($row,$archived);
                $due = xgpPayMoney((int)$row['cents']);
                $opc = null;
                if ($method==='opcpay') {
                    try {
                        $opc = xgpOpcRecoveryInfo($db,$row);
                    } catch (Throwable $e) {
                        // A missing historical record must not hide unrelated orders.
                    }
                    if ($opc && !$archived && !$row['live_test'] && !$row['sandbox'] && !$row['paid_at'] && !$opc['protected']) {
                        if ($opc['until_at']>time()) unset($operations['archive']);
                        $extra = [];
                        if ($opc['can_check']) $extra['opc_recheck']='重新核验';
                        if ($opc['can_reissue']) $extra['opc_reissue']='原单补发';
                        $operations = $extra + $operations;
                    }
                }
            ?>
                <tr>
                    <td data-label="订单号">
                        <?php if ($archived && !$purge): ?>
                        <label class="xp-purge-label"><input type="checkbox" form="xp-purge-review" name="numbers[]" value="<?= $h($row['number']) ?>" aria-label="选择订单 <?= $h($row['number']) ?>"><code><?= $h($row['number']) ?></code></label>
                        <?php else: ?>
                        <code><?= $h($row['number']) ?></code>
                        <?php endif; ?>
                        <?php if (isset($row['payment_id'])): ?><small>转账备注 · 订单 ID <code><?= $h($row['payment_id']) ?></code></small><?php endif; ?>
                        <small><?= $transfer ? '免挂支付 · ' : '' ?><?= $h($methodLabel) ?></small>
                        <?php if (!$transfer && $row['trade_no']): ?><small>交易号 <code><?= $h($row['trade_no']) ?></code></small><?php endif; ?>
                        <?php if ($method==='balance'): ?>
                            <small>按金额区分 · 免填备注</small>
                        <?php elseif ($transfer && $orderRule): ?>
                            <small><?= $h($distinctions[$orderRule]) ?>
                                <?php if (in_array($orderRule,['memo','legacy'],true)): ?>
                                <?= isset($row['payment_id']) ? ' · 需核对订单 ID' : ' · 备注码 <code>'.$h(xgpPayMemo($row['marker'],$row['number'])).'</code>' ?>
                                <?php else: ?> · 免填备注<?php endif; ?>
                            </small>
                        <?php endif; ?>
                    </td>
                    <td data-label="套餐"><strong><?= $h($row['name']) ?></strong>
                        <div>¥ <?= $h($due) ?></div>
                        <?php if ($transfer && isset($row['base_cents']) && (int)$row['base_cents'] !== (int)$row['cents']): ?>
                            <small>原价 ¥ <?= $h(xgpPayMoney((int)$row['base_cents'])) ?></small>
                        <?php endif; ?>
                    </td>
                    <td data-label="下单时间">
                        <?= date('Y-m-d H:i', (int)$row['created_at']) ?>
                        <?php if ($row['paid_at']): ?><small>确认 <?= date('m-d H:i', (int)$row['paid_at']) ?></small>
                        <?php elseif ($displayStatus!=='failed' && !empty($row['expires_at'])): ?><small>截止 <?= date('m-d H:i:s', (int)$row['expires_at']) ?></small><?php endif; ?>
                    </td>
                    <td data-label="支付状态">
                        <span class="xp-tag xp-<?= $h($displayStatus) ?>"><?= $h($statuses[$displayStatus]) ?></span>
                        <?php if (!empty($row['sandbox'])): ?><span class="xp-tag xp-blue">沙箱</span><?php endif; ?>
                        <?php if (!empty($row['live_test'])): ?><span class="xp-tag xp-blue">实付测试 · 不发卡</span><?php endif; ?>
                        <?php if ($opc): ?>
                            <small class="xp-evidence"><?= $h($opc['status']) ?></small>
                            <?php if (!$opc['protected'] && !$row['paid_at'] && $opc['next_at']>time() && $opc['next_at']<=$opc['until_at']): ?>
                                <small>下次核验 <?= date('m-d H:i:s',(int)$opc['next_at']) ?></small>
                            <?php endif; ?>
                            <details class="xp-opc-history">
                                <summary>核验记录<?= $opc['history']?'（'.count($opc['history']).'）':'' ?></summary>
                                <?php if (!empty($row['evidence']) && $row['evidence']!==$opc['status']): ?>
                                    <small><?= $h($row['evidence']) ?></small>
                                <?php endif; ?>
                                <?php if (!$opc['protected'] && !$row['paid_at'] && $opc['until_at']>0): ?>
                                    <small>自动核验截止 <?= date('Y-m-d H:i:s',(int)$opc['until_at']) ?></small>
                                <?php endif; ?>
                                <?php if ($opc['history']): ?>
                                <ol>
                                    <?php foreach ($opc['history'] as $event): ?>
                                    <li>
                                        <small><?= date('Y-m-d H:i:s',(int)$event['at']) ?> · <?= $h($event['source']) ?></small>
                                        <strong><?= $h($event['stage']) ?></strong>
                                        <?php if (($event['count']??1)>1): ?><small>连续 <?= (int)$event['count'] ?> 次，首次 <?= date('m-d H:i:s',(int)$event['first_at']) ?></small><?php endif; ?>
                                        <div><?= $h($event['detail']) ?></div>
                                        <?php if ($event['retry_at']>0): ?><small>计划重试 <?= date('m-d H:i:s',(int)$event['retry_at']) ?></small><?php endif; ?>
                                    </li>
                                    <?php endforeach; ?>
                                </ol>
                                <?php else: ?><small>暂无核验记录。</small><?php endif; ?>
                            </details>
                        <?php elseif ($method==='opcpay'): ?>
                            <small class="xp-evidence">暂时无法读取核验记录，请刷新后重试。</small>
                            <?php if (!empty($row['evidence'])): ?><small class="xp-evidence"><?= $h($row['evidence']) ?></small><?php endif; ?>
                        <?php elseif ($transfer && !empty($row['evidence'])): ?>
                            <small class="xp-evidence"><?= $h($row['evidence']) ?></small>
                        <?php endif; ?>
                        <?php if ($review && empty($row['review_ref'])): ?>
                            <small class="xp-evidence">请核实支付宝实际入账，再同步核对。暂无可确认的记录，不能发卡。</small>
                        <?php endif; ?>
                    </td>
                    <td data-label="操作 / 发卡">
                        <?php if (!empty($opc['protected'])): ?>
                            <span class="xp-tag xp-blue">已手动补发 · 防重保护</span>
                            <?php if ($row['card_key']!==''): ?><small>尾号 <?= $h(substr($row['card_key'], -4)) ?></small><?php endif; ?>
                        <?php elseif ($archived): ?>
                            <small>已移入回收站</small>
                        <?php elseif (isset($operations['opc_recheck']) || isset($operations['opc_reissue'])): ?>
                            <small><?= isset($operations['opc_recheck'])?'核验通过将按原单发卡':'请先核实实际到账' ?></small>
                        <?php elseif ($method==='opcpay' && $row['status']==='cancelled' && (int)$row['expires_at']+180>time()): ?>
                            <small>核对延迟到账中</small>
                        <?php elseif (!empty($opc['next_at'])): ?>
                            <small>核验中，请稍后刷新</small>
                        <?php elseif (in_array($row['status'],['expired','cancelled'],true)): ?>
                            <small>已停止查询</small>
                        <?php elseif ($row['status'] !== 'paid'): ?>
                            <?php if (!$review || empty($row['review_ref'])): ?>
                                <form method="post">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="refresh">
                                    <input type="hidden" name="number" value="<?= $h($row['number']) ?>">
                                    <button type="submit" class="btn btn-sm btn-secondary"><?= $transfer ? '同步核对' : '核对支付' ?></button>
                                </form>
                            <?php elseif (!empty($row['sandbox'])): ?>
                                <small>沙箱不发卡</small>
                            <?php endif; ?>
                            <?php if ($canApprove): ?>
                                <details class="xp-review-form">
                                    <summary>人工核款</summary>
                                    <form method="post" class="xp-strip xp-warning" autocomplete="off">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="approve">
                                        <input type="hidden" name="number" value="<?= $h($row['number']) ?>">
                                        <input type="hidden" name="review_ref" value="<?= $h($row['review_ref']) ?>">
                                        <strong>核对 ¥ <?= $h($due) ?> 实际入账</strong>
                                        <div>请在支付宝对照入账时间、金额和付款人，确认该笔入账确实属于此订单。</div>
                                        <label class="xp-field">支付宝账务流水号
                                            <input class="form-control" name="log_id" type="text" minlength="6" maxlength="256" required autocomplete="off" spellcheck="false" placeholder="不是交易号">
                                        </label>
                                        <label class="xp-verified"><input type="checkbox" name="verified" value="1" required><span>我已核实该笔入账属于本订单，且未用于其他订单。</span></label>
                                        <button type="submit" class="btn btn-sm btn-primary">确认测试到账（不发卡）</button>
                                    </form>
                                </details>
                            <?php endif; ?>
                        <?php elseif (!empty($row['live_test'])): ?>
                            <small>已确认 · 不发卡</small>
                        <?php elseif ($row['sandbox']): ?>
                            <small>模拟支付</small>
                        <?php elseif ($row['card_key'] !== ''): ?>
                            <span class="xp-tag <?= !empty($row['auto_issued']) ? 'xp-paid' : 'xp-blue' ?>"><?= !empty($row['reissued_at']) ? '已核实补发' : ($row['auto_issued'] ? '自动发卡' : '人工发卡') ?></span>
                            <small>尾号 <?= $h(substr($row['card_key'], -4)) ?></small>
                        <?php else: ?>
                            <small>卡密不存在</small>
                        <?php endif; ?>
                        <?php if ($operations): ?>
                        <div class="xp-operate" data-number="<?= $h($row['number']) ?>" data-stamp="<?= xgpPayActionStamp($row) ?>"
                             data-transfer="<?= $transfer?1:0 ?>" data-description="<?= $h($row['name'].' · ¥'.$due.' · '.$methodLabel) ?>">
                            <?php foreach ($operations as $key=>$label): ?>
                            <button type="button" class="xp-op" data-op="<?= $key ?>"><?= $h($label) ?></button>
                            <?php endforeach; ?>
                            <?php if ($archived && !$purge): ?><button type="submit" class="xp-purge-one" form="xp-purge-review" name="purge_mode" value="<?= $h($row['number']) ?>">永久清理</button><?php endif; ?>
                        </div>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php if ($pages > 1): ?><div class="xp-block"><?= pagination($page, $pages, $ordersUrl) ?></div><?php endif; ?>
        <dialog id="xp-confirm" aria-labelledby="xp-operation-title">
          <form method="post" autocomplete="off">
            <?= csrfField() ?>
            <input type="hidden" name="action">
            <input type="hidden" name="number">
            <input type="hidden" name="stamp">
            <h3 id="xp-operation-title"></h3>
            <p><strong id="xp-order-info"></strong><br><code id="xp-order-ref"></code></p>
            <p class="xp-strip xp-warning" id="xp-operation-tip"></p>
            <fieldset id="xp-receipt" disabled hidden>
                <label class="xp-field"><span id="xp-trade-label">支付宝交易号</span>
                    <input class="form-control" name="trade_no" inputmode="numeric" pattern="[0-9]{12,64}" maxlength="64" placeholder="支付宝账单中的交易号，非本站订单号" required>
                </label>
                <label class="xp-field" id="xp-book-entry">支付宝账务流水号
                    <input class="form-control" name="log_id" minlength="6" maxlength="256" pattern="[A-Za-z0-9_\-]{6,256}" placeholder="对应入账的账务流水号" required>
                </label>
                <label class="xp-field">实际到账金额（元）
                    <input class="form-control" name="paid_amount" inputmode="decimal" maxlength="9" pattern="[0-9]{1,6}(\.[0-9]{1,2})?" placeholder="对照支付宝账单填写" required>
                </label>
                <label class="xp-field">补发原因
                    <input class="form-control" name="reason" maxlength="160" placeholder="例如：已核实入账，未收到回调" required>
                </label>
            </fieldset>
            <label class="xp-verified"><input type="checkbox" name="verified" value="1" required><span id="xp-verify-copy"></span></label>
            <div class="xp-row">
                <button type="button" class="btn btn-secondary" id="xp-dismiss">返回</button>
                <button type="submit" id="xp-submit" class="btn btn-primary">确认</button>
            </div>
          </form>
        </dialog>
        <script>
        (() => {
            const $ = id => document.getElementById('xp-'+id);
            const selectPage=$('purge-page');
            if (selectPage) {
                const items=Array.from(document.querySelectorAll('input[form="xp-purge-review"]'));
                selectPage.addEventListener('change',()=>items.forEach(input=>input.checked=selectPage.checked));
                for (const input of items) input.addEventListener('change',()=>{
                    const count=items.filter(item=>item.checked).length;
                    selectPage.checked=count===items.length;
                    selectPage.indeterminate=count>0 && count<items.length;
                });
            }
            const dialog=$('confirm'), fields=dialog.querySelector('form').elements;
            const copy={
                archive:['仅移入回收站，可恢复。保留买家查询、已发解锁码、营收和流水记录。','我确认移除这笔订单。'],
                restore:['恢复到订单列表，不更改付款或发卡状态。','我确认恢复这笔订单。'],
                cancel:['停止本站等待，不会退款，也不会撤销支付宝侧已生成的付款码。迟到的有效当面付回调仍会处理。','我已确认尚未收到这笔款项。'],
                reissue:['仅用于实际收款但未发卡的订单。请核对收款账户、交易时间、金额及订单归属，系统按下单时的套餐发卡一次。','我已在支付宝核实到账，确认该交易属于本单且未用于其他订单。'],
                opc_recheck:['仅查询一人付原订单。付款和权益核验通过后，系统将按原套餐发卡。','我已核对订单，确认核验通过后自动发卡。'],
                opc_reissue:['请在一人付后台核实到账和订单归属。补发会按原套餐发卡，计入营收，符合条件的订单将计佣。请勿在原因中填写敏感信息。','我已核实款项到账且未退款，交易仅属于此单，买家未收到其他补发卡密。']
            };
            for (const button of document.querySelectorAll('.xp-op')) button.addEventListener('click',()=>{
                const op=button.dataset.op, row=button.parentElement.dataset;
                dialog.querySelector('form').reset();
                fields.namedItem('action').value=op;
                fields.namedItem('number').value=row.number;
                fields.namedItem('stamp').value=row.stamp;
                $('operation-title').textContent=button.textContent;
                $('order-info').textContent=row.description;
                $('order-ref').textContent=row.number;
                $('operation-tip').textContent=copy[op][0];
                $('verify-copy').textContent=copy[op][1];
                const opc=op==='opc_reissue', issue=opc || op==='reissue';
                $('receipt').hidden=$('receipt').disabled=!issue;
                $('book-entry').hidden=fields.namedItem('log_id').disabled=opc || row.transfer!=='1';
                const trade=fields.namedItem('trade_no');
                $('trade-label').textContent=opc?'一人付交易号':'支付宝交易号';
                trade.inputMode=opc?'text':'numeric';
                trade.pattern=opc?'[A-Za-z0-9_\\-]{12,64}':'[0-9]{12,64}';
                trade.placeholder=opc?'真实交易号，12–64 位，不能填本站订单号':'支付宝账单中的交易号，非本站订单号';
                fields.namedItem('paid_amount').placeholder=opc?'按一人付实收金额填写，须与原单一致':'对照支付宝账单填写';
                fields.namedItem('reason').placeholder=opc?'填写核验依据，限 160 字，不含敏感信息':'例如：已核实入账，未收到回调';
                $('submit').disabled=false;
                $('submit').textContent=issue?'确认到账并补发':'确认'+button.textContent;
                dialog.showModal();
            });
            $('dismiss').addEventListener('click',()=>dialog.close());
            dialog.querySelector('form').addEventListener('submit',()=>{$('submit').disabled=true;});
        })();
        </script>
    <?php endif; ?>
</section>
<?php elseif ($tab === 'stats'): ?>
<div class="xp-stats">
    <?php foreach (['today'=>'今日收款','yesterday'=>'昨日收款','month'=>'本月收款','all'=>'累计收款'] as $key=>$title): ?>
        <div class="xp-card <?= $key==='today' ? 'xp-first' : '' ?>">
            <span><?= $title ?></span>
            <strong>¥ <?= $h(xgpPayMoney((int)$stats[$key])) ?></strong>
        </div>
    <?php endforeach; ?>
</div>
<section class="xp-card">
    <div class="xp-block">
        <div class="xp-row xp-between">
            <h3>正式订单</h3>
            <a href="payments.php?tab=orders">查看订单 →</a>
        </div>
        <div class="xp-grid xp-top">
            <div class="xp-strip">
                <span class="xp-note">今日已支付</span>
                <strong class="xp-tally"><?= (int)$stats['today_count'] ?></strong> 笔
            </div>
            <div class="xp-strip">
                <span class="xp-note">当前待支付</span>
                <strong class="xp-tally"><?= (int)$stats['pending'] ?></strong> 笔
            </div>
        </div>
        <p class="xp-note xp-top">按本站确认到账的时间统计订单金额，不含实付测试、沙箱及外部发卡平台交易。实际结算以各支付渠道账单为准。</p>
    </div>
</section>
<?php endif; ?>
</div>
<?php renderFooter(); ?>
