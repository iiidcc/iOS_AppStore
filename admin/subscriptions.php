<?php
// Custom extension for the XooUooX/iOS_AppStore platform; not part of the upstream base.

// Administration only. A GET request never enables selective sync or fetches a feed.
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/class.database.php';
require_once __DIR__ . '/common.php';
checkAdminLogin();
require_once __DIR__ . '/../alt-sync/SubscriptionEngine.php';

header('Cache-Control: private, no-store');
header('Referrer-Policy: same-origin');
if (!is_string($_SESSION['csrf_token'] ?? null) || $_SESSION['csrf_token'] === '') {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
function xgps_h($s) { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function xgps_scalar(array $a, $k) { return isset($a[$k]) && is_string($a[$k]) ? trim($a[$k]) : ''; }
function xgps_id($s) {
    if (!is_string($s) && !is_int($s)) return 0;
    return filter_var($s, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]) ?: 0;
}
const XGPS_PAGE_SIZES = [20,50,100,150,200];
function xgps_view(array $input) {
    $state = xgps_scalar($input, 'state');
    $search = xgps_scalar($input, 'q');
    $size = xgps_id($input['per_page'] ?? null);
    $tab = xgps_scalar($input,'tab');
    $cause = xgps_scalar($input,'cause');
    return [
        'tab'=>in_array($tab,['aggregate','issues','history','multi','archive'],true)?$tab:'',
        'cause'=>in_array($tab,['issues','aggregate'],true) && isset(xgps_probe_filters($tab)[$cause]) ? $cause : '',
        'src'=>xgps_id($input['src'] ?? null),
        'state'=>in_array($state, ['pending','subscribed','excluded'], true) ? $state : '',
        'q'=>strlen($search) <= 400 ? $search : '',
        'page'=>max(1, min(1000000, xgps_id($input['page'] ?? null))),
        'per_page'=>in_array($size,XGPS_PAGE_SIZES,true) ? $size : XGPS_PAGE_SIZES[0],
    ];
}
function xgps_link(array $view, array $overrides = []) {
    $v = array_replace($view, $overrides);
    $params = [];
    foreach (['src','state','cause','q','page','tab','per_page'] as $k) {
        if (isset($v[$k]) && $v[$k] !== '' && !($k === 'src' && !$v[$k]) && !($k === 'page' && (int)$v[$k] === 1)) $params[$k]=$v[$k];
    }
    return 'subscriptions.php' . ($params ? '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986) : '');
}
function xgps_hidden($name, $value) {
    echo '<input type="hidden" name="',xgps_h($name),'" value="',xgps_h($value),'">';
}
function xgps_form_fields($action, array $view) {
    xgps_hidden('csrf_token', $_SESSION['csrf_token']);
    if ($action !== '') xgps_hidden('action', $action);
    foreach ($view as $key=>$value) xgps_hidden($key, $value);
}
function xgps_udid_options():?array {
    if (xgps_scalar($_POST,'udid_settings')!=='1') return null;
    $enabled=$_POST['udid_enabled']??'0';
    if (!in_array($enabled,['0','1'],true)) throw new XgpsFormException('UDID 开关无效，请刷新后重试。');
    $options=['enabled'=>$enabled];
    // Disabled inputs are not submitted. Retain the saved value in the engine.
    if ($enabled==='1') $options['udid']=xgps_scalar($_POST,'source_udid');
    return $options;
}
function xgps_udid_fields(array $options):void {
    static $number=0;
    $id='xs-udid-'.(++$number);
    $options=XgpSubscriptionEngine::udidOptions($options);
    $on=(bool)$options['enabled']; ?>
<div class="xs-udid wide" data-udid-settings>
<?php xgps_hidden('udid_settings','1'); ?>
<label class="xm-check"><input type="checkbox" name="udid_enabled" value="1" role="switch" aria-controls="<?=xgps_h($id)?>" aria-expanded="<?=$on?'true':'false'?>" <?=$on?'checked':''?>>携带 UDID 订阅</label>
<div id="<?=xgps_h($id)?>" data-udid-panel <?=$on?'':'hidden'?>>
<label class="xs-field">设备 UDID<input name="source_udid" maxlength="40" pattern="(?:[0-9A-Fa-f]{8}-[0-9A-Fa-f]{16}|[0-9A-Fa-f]{40})" value="<?=xgps_h($options['udid'])?>" placeholder="输入用于此订阅源的设备 UDID" autocomplete="off" autocapitalize="off" spellcheck="false" <?=$on?'required':'disabled'?>></label>
<p class="xs-muted">支持 40 位十六进制 UDID 或 8 位-16 位格式。保存后，首次读取、手动同步和定时同步均使用此设置。</p>
</div>
<p class="xs-muted">仅向此源的目录请求附加 udid 参数。关闭时使用原订阅地址，并保留已保存的 UDID。</p>
</div>
<?php }
function xgps_price_options(array $labels, string $selected) {
    foreach ($labels as $value=>$label) {
        echo '<option value="',xgps_h($value),'"',($selected===$value?' selected':''),'>',xgps_h($label),'</option>';
    }
}
function xgps_page_size(array $view):void { ?>
<label class="xs-size">每页<select name="per_page" aria-label="每页显示条数">
<?php foreach(XGPS_PAGE_SIZES as $size): ?>
<option value="<?=$size?>" <?=$size===$view['per_page']?'selected':''?>><?=$size?> 条</option>
<?php endforeach; ?>
</select></label>
<?php }
function xgps_selected_ids(int $limit):array {
    $raw = $_POST['ids'] ?? [];
    if (!is_array($raw) || !count($raw) || count($raw)>$limit) throw new XgpsFormException('请先勾选本页需要操作的条目。');
    $ids = array_values(array_unique(array_map('xgps_id',$raw)));
    if (in_array(0,$ids,true)) throw new XgpsFormException('条目标识无效，请刷新后重试。');
    return $ids;
}
function xgps_bulk_selection($engine,array $view,int $revision,bool $subscribing=false):array {
    $scope=xgps_scalar($_POST,'selection_scope');
    if($scope==='' || $scope==='page')return ['ids'=>xgps_selected_ids($view['per_page']),'skipped'=>0];
    if($scope!=='filtered')throw new XgpsFormException('选择范围无效，请刷新后重新选择。');
    $count=xgps_id($_POST['selection_count'] ?? null);
    if(!$count)throw new XgpsFormException('全选数量无效，请刷新后重新选择。');
    return $engine->matchingItemIds($view['src'],$view['state'],$view['q'],$revision,$count,$subscribing);
}
function xgps_finish($view, $kind, $message) {
    if (xgps_scalar($_POST,'action')==='add' && xgps_scalar($_POST,'inline_add')==='1') {
        header('Content-Type: application/json; charset=utf-8');
        if($kind==='error'){
            http_response_code(422);
            echo json_encode(['error'=>$message],JSON_INVALID_UTF8_SUBSTITUTE);
        }else{
            $_SESSION['xgp_subscription_flash']=[$kind,$message];
            echo json_encode(['added'=>true,'next'=>xgps_link($view)],JSON_INVALID_UTF8_SUBSTITUTE);
        }
        exit;
    }
    $_SESSION['xgp_subscription_flash'] = [$kind,$message];
    header('Location: '.xgps_link($view), true, 303);
    exit;
}
function xgps_summary(array $result) {
    return '处理 ' . (int)($result['applied'] ?? 0) . ' 项，跳过 ' . (int)($result['skipped'] ?? 0)
        . ' 项，冲突 ' . (int)($result['conflicts'] ?? 0) . ' 项。'
        . (!empty($result['conflicts']) ? '请查看下方条目提示。' : '');
}
class XgpsFormException extends RuntimeException {}
function xgps_revision($raw) {
    if (!is_int($raw) && !is_string($raw)) return null;
    if (!preg_match('/\A(?:0|[1-9][0-9]*)\z/D', (string)$raw)) return null;
    $n=filter_var($raw,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
    return $n === false ? null : $n;
}
function xgps_binding_fields(array $s) {
    xgps_hidden('expectedRevision',(string)$s['revision']);
    xgps_hidden('expectedUrlHash',hash('sha256',(string)$s['url']));
}
function xgps_check_source($engine, int $sid, $rev, string $hash):array {
    if ($rev===null || !preg_match('/\A[a-f0-9]{64}\z/D',$hash))
        throw new XgpsFormException('此表单已失效，请刷新订阅源设置后重试。');
    foreach ($engine->sources() as $s) {
        if ((int)$s['id']!==$sid) continue;
        if (xgps_revision($s['revision'] ?? null)!==$rev || !hash_equals(hash('sha256',(string)$s['url']),$hash))
            throw new XgpsFormException('此订阅源已发生变化，未执行操作。请检查当前设置后重新提交。');
        return $s;
    }
    throw new XgpsFormException('此订阅源已被删除，未执行操作。请从列表重新选择。');
}
function xgps_counts($engine, int $sid,int $revision):array {
    return $engine->sourceRemovalImpact($sid,$revision);
}
function xgps_take_remove_ticket(int $sid):array {
    $t=$_SESSION['xgp_sub_remove_ticket'] ?? null;
    $provided=xgps_scalar($_POST,'remove_ticket');
    if (!is_array($t) || $t['sid']!==$sid || $provided==='' || !hash_equals($t['token'],$provided))
        throw new XgpsFormException('删除确认已失效，可能已取消、已用过或被新的预览替代。请重新查看删除影响。');
    // A matching token is consumed on cancel, success, stale input AND errors.
    unset($_SESSION['xgp_sub_remove_ticket']);
    if ($t['expires']<=time()) throw new XgpsFormException('删除确认已过期，未删除订阅源。请重新查看删除影响。');
    return $t;
}

require_once __DIR__.'/subscriptions-multi.php';
require_once __DIR__.'/subscriptions-scan.php';
require_once __DIR__.'/subscriptions-archive.php';
$sourcePrices=['free'=>'免费 / 未锁定','paid'=>'付费 / 锁定','upstream'=>'跟随上游（首次未标明时免费）'];
$itemPrices=['inherit'=>'跟随订阅源','free'=>'免费 / 未锁定','paid'=>'付费 / 锁定'];
$batchPrices=['price_free'=>'free','price_paid'=>'paid','price_inherit'=>'inherit'];
$post = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
$view = xgps_view($post ? $_POST : $_GET);
$token = $post ? xgps_scalar($_POST,'csrf_token') : '';
if ($post && ($token === '' || !hash_equals($_SESSION['csrf_token'], $token))) {
    http_response_code(403);
    exit('页面验证已失效，请返回订阅源管理并刷新后重试。');
}
// Progress polling and CDN previews are POSTs too. Only the rendered page consumes notices.
$flash = $post ? null : ($_SESSION['xgp_subscription_flash'] ?? null);
if(!$post)unset($_SESSION['xgp_subscription_flash']);
$sources = []; $source = null; $items = []; $total = 0; $pageSize = $view['per_page']; $pages = 1;
$engine = null; $installed = false; $readError = ''; $removePreview=null;
try {
    $engine = new XgpSubscriptionEngine(Database::getInstance()->getPdo(), defined('DB_PREFIX') ? (string)DB_PREFIX : '');
    $installed = $engine->installed();
    if ($post) {
        $action = xgps_scalar($_POST,'action');
        if($view['tab']==='archive' || str_starts_with($action,'archive_')){
            if(!$installed)throw new XgpsFormException('请先启用订阅源管理。');
            xgps_archive_post($engine,$action,$view);
        }
        if($action==='cdn_preview')xgps_cdn_preview($engine,$installed,$view);
        if($action==='multi_scan')xgps_scan_request($engine,$installed);
        if ($action === 'enable') {
            if (xgps_scalar($_POST,'confirm_enable') !== '1') throw new XgpsFormException('请先勾选确认，再启用选择性同步。');
            if (!$installed) $engine->install();
            xgps_finish([], 'ok', '选择性同步已启用。添加订阅源后，先选择需要同步的 App。');
        }
        if (!$installed) throw new XgpsFormException('请先启用选择性同步。');
        if(strpos($action,'multi_')===0)xgps_multi_post($engine,$action,$view);
        if ($action==='settings' || $action==='price_one' || isset($batchPrices[$action]) || in_array($action,['subscribe','exclude'],true)) {
            $rev=xgps_revision($_POST['expectedRevision'] ?? null);
            xgps_check_source($engine,$view['src'],$rev,xgps_scalar($_POST,'expectedUrlHash'));
        }
        if (in_array($action, ['add','settings'], true)) {
            $name = xgps_scalar($_POST,'name');
            $policy = xgps_scalar($_POST,'policy');
            $pricing = xgps_scalar($_POST,'pricing');
            if (!isset($sourcePrices[$pricing])) throw new XgpsFormException('请选择有效的新增应用收费策略。');
            if (strlen($name)>240 || preg_match('/\A[^\p{Cc}]{1,60}\z/u',$name)!==1) throw new XgpsFormException('请填写有效的源名称（最多 60 个字符）。');
            if (!in_array($policy,['auto','pending'],true)) throw new XgpsFormException('请选择新增 App 的处理策略。');
            if ($action === 'add') {
                $url = xgps_scalar($_POST,'url');
                if (strlen($url) > 2048 || !filter_var($url,FILTER_VALIDATE_URL) || strtolower((string)parse_url($url,PHP_URL_SCHEME)) !== 'https') throw new XgpsFormException('请输入可公开访问的 HTTPS 软件源 JSON 地址。');
                $initial=array_key_exists('initial_policy',$_POST)?xgps_scalar($_POST,'initial_policy'):'pending';
                if(!in_array($initial,['pending','auto'],true))throw new XgpsFormException('请选择首次添加时的处理方式。');
                $multiOptions=xgps_multi_options();
                $id = $engine->addSource($name,$url,$policy,$pricing,$multiOptions,xgps_cdn_options(),xgps_udid_options(),$initial);
                // The source and its choices are committed. A worker wake-up failure
                // must not ask the admin to add the same source a second time.
                $message='订阅源已添加。';
                try{
                    $counts=$engine->multiCounts($id);
                    $message.='已订阅 '.number_format((int)$counts['selected']).' 项，待选择 '.number_format((int)$counts['pending']).' 项。';
                    if($initial==='auto' && $counts['selected'] && !empty($multiOptions['probe'])){
                        $cfg=$engine->multiSettings();
                        if($cfg['enabled'] && $cfg['checks']){
                            $engine->kickMultiWorker();
                            $message.='需检测的应用将在通过检测后分批入库，可在自动检测与入库中查看进度。';
                        }
                    }
                }catch(Throwable $afterAdd){
                    $message.='请在源列表核对订阅状态和检测进度，无需重复添加。';
                    error_log('Subscription post-add check failed ('.get_class($afterAdd).').');
                }
                xgps_finish(['src'=>$id,'per_page'=>$pageSize],'ok',$message);
            }
            if (!$view['src']) throw new XgpsFormException('请先选择订阅源。');
            $enabled = xgps_scalar($_POST,'enabled');
            if (!in_array($enabled,['0','1'],true)) throw new XgpsFormException('源运行状态无效。');
            $engine->updateSource($view['src'], $name, $policy, $enabled === '1', $pricing, $rev,xgps_multi_options(),xgps_cdn_options(),xgps_udid_options());
            xgps_finish($view, 'ok', '订阅源设置已保存。已有订阅和已入库应用的收费状态未改变。');
        }
        if (!$view['src']) throw new XgpsFormException('请先选择订阅源。');
        if ($action==='price_one' || isset($batchPrices[$action])) {
            if ($action==='price_one') {
                $itemId=xgps_id($_POST['item_id'] ?? null);
                $pricing=xgps_scalar($_POST,'pricing');
                if (!$itemId || !isset($itemPrices[$pricing])) throw new XgpsFormException('应用或收费设置无效，请刷新后重试。');
                $ids=[$itemId];
            } else {
                $pricing=$batchPrices[$action];
                $ids=xgps_bulk_selection($engine,$view,$rev)['ids'];
            }
            $result=$engine->setItemPricing($view['src'],$ids,$pricing,$rev);
            $linked=(int)$result['linked'];
            $presets=(int)$result['count']-$linked;
            xgps_finish($view,'ok','已保存「'.$itemPrices[$pricing].'」：本地生效 '.$linked.' 项，预设 '.$presets.' 项。订阅状态未改变。');
        }
        if (in_array($action,['change_url','remove_prepare','remove_confirm','remove_cancel'],true)) {
            $sid=$view['src'];
            if (!method_exists($engine,'changeSourceUrl') || !method_exists($engine,'removeSource'))
                throw new XgpsFormException('订阅引擎尚未更新。原有名称和同步策略设置仍可使用。');
            if ($action==='remove_cancel') {
                xgps_take_remove_ticket($sid);
                xgps_finish($view,'ok','已取消删除；此源和本地应用均未改变。');
            }
            $rev=xgps_revision($_POST['expectedRevision'] ?? null);
            $hash=xgps_scalar($_POST,'expectedUrlHash');
            if ($action==='remove_confirm') {
                $ticket=xgps_take_remove_ticket($sid);
                if ($ticket['revision']!==$rev || !hash_equals($ticket['hash'],$hash))
                    throw new XgpsFormException('删除确认与预览不符，未执行删除。请重新查看删除影响。');
            }
            $bound=xgps_check_source($engine,$sid,$rev,$hash);
            if ($action==='change_url') {
                $url=xgps_scalar($_POST,'url');
                if (strlen($url)>2048 || !filter_var($url,FILTER_VALIDATE_URL) || strtolower((string)parse_url($url,PHP_URL_SCHEME))!=='https')
                    throw new XgpsFormException('请输入可公开访问的 HTTPS 软件源 JSON 地址。');
                if ($url===(string)$bound['url']) throw new XgpsFormException('订阅地址没有变化，无需保存。');
                $result=$engine->changeSourceUrl($sid,$url,$rev);
                xgps_finish($view,'ok','「'.$bound['name'].'」已换用新地址。匹配原目录 '.(int)$result['matched'].' 项，其中 '.(int)$result['retained_subscribed'].' 项继续订阅；新发现 '.(int)$result['new_pending'].' 项待选择，旧目录中 '.(int)$result['absent'].' 项未在新地址出现。未改动本地应用。');
            }
            $counts=xgps_counts($engine,$sid,$rev);
            if ($action==='remove_prepare') {
                // Check again after counting; confirm also checks the revision in the delete transaction.
                xgps_check_source($engine,$sid,$rev,$hash);
                $_SESSION['xgp_sub_remove_ticket']=['sid'=>$sid,'revision'=>$rev,'hash'=>$hash,
                    'token'=>bin2hex(random_bytes(32)),'expires'=>time()+300,'counts'=>$counts];
                header('Location: '.xgps_link($view).'#xs-remove-preview',true,303);
                exit;
            }
            if ($ticket['counts']!==$counts) throw new XgpsFormException('目录或订阅数量已变化，未删除。请重新查看删除影响。');
            $deleteApps=$_POST['delete_subscribed_apps']??'0';
            if(!in_array($deleteApps,['0','1'],true))throw new XgpsFormException('删除应用选项无效，请重新查看删除影响。');
            $result=$engine->removeSource($sid,$rev,$deleteApps==='1',$ticket['counts']['fingerprint'],true);
            if(!empty($result['archive_id'])){
                xgps_finish(['tab'=>'archive','src'=>(int)$result['archive_id'],'per_page'=>$pageSize],'ok','已删除订阅源「'.$bound['name'].'」，保留所有本地应用。以后可在「已删除的订阅源」中查看这份清单。');
            }
            $detail=$deleteApps==='1'?'同时删除本地应用 '.(int)$result['deleted_apps'].' 项，其他应用已保留。':'未删除本地应用。';
            xgps_finish(['per_page'=>$pageSize], 'ok','已删除订阅源「'.$bound['name'].'」及 '.number_format($result['removed_items']).' 条目录记录。'.$detail);
        }
        if ($action === 'refresh') {
            $result = $engine->refresh($view['src']);
            if($engine->multiSettings()['enabled']){
                $run=$engine->runMulti([],false,false);
                $task=$engine->queueMultiSource($view['src']);
                if($task)$engine->kickMultiWorker();
                xgps_finish($view,'ok','目录已更新，新发现 '.$result['discovered'].' 项。'.xgps_summary($run).($task && in_array($task['state'],['active','paused'],true)?'请在检测进度中查看新增订阅与换址处理情况。':'已按现有检测结果完成聚合。'));
            }
            xgps_finish($view, !empty($result['conflicts']) ? 'note':'ok', '已同步。新发现 ' . (int)($result['discovered'] ?? 0) . ' 项。' . xgps_summary($result));
        }
        if (in_array($action, ['subscribe','exclude'], true)) {
            $selection=xgps_bulk_selection($engine,$view,$rev,$action==='subscribe');
            $ids=$selection['ids'];
            $removed=$selection['skipped']?'已跳过上游已移除的 '.$selection['skipped'].' 项。':'';
            if(!$ids)xgps_finish($view,'note','没有可订阅的条目。'.$removed);
            $result = $engine->setItems($view['src'], $ids, $action === 'subscribe' ? 'subscribed':'excluded',$rev);
            if($action==='subscribe' && $engine->multiSettings()['enabled']){
                $result=$engine->runMulti($ids,false,false);
                $task=$engine->enqueueMultiTask($ids);
                if($task)$engine->kickMultiWorker();
                xgps_finish($view,'ok','已提交 '.count($ids).' 项订阅。'.$removed.xgps_summary($result).($task?'已自动开始分批检测，通过后逐批聚合入库，可在上方查看进度。':'符合当前同步规则的应用已处理。'));
            }
            $label = $action === 'subscribe' ? '已提交 '.count($ids).' 项订阅。' : '已将 '.count($ids).' 项设为不订阅；已入库的本地应用不会被删除。';
            xgps_finish($view, !empty($result['conflicts'])?'note':'ok', $label . $removed . xgps_summary($result));
        }
        throw new XgpsFormException('请求的操作无效。');
    }
    if ($installed) {
        $sources = $engine->sources();
        $mc=$engine->multiSettings();
        $ms=$engine->multiSources();
        if($view['tab']==='aggregate'||$view['tab']==='issues'||$view['tab']==='multi')$catalog=$engine->multiAdminCatalog();
        if($view['tab']==='history')$history=$engine->multiHistory($view['page'],$pageSize);
        if($view['tab']==='archive')$archive=xgps_archive_data($engine,$view);
        if(!$view['tab']){
        if (!$view['src'] && $sources) $view['src']=(int)$sources[0]['id'];
        foreach ($sources as $row) if ((int)$row['id'] === $view['src']) { $source = $row; break; }
        if ($source) {
            $sourceStats=$engine->multiCounts($view['src']);
            $sourceCdn=$engine->sourceCdn($view['src']);
            $sourceUdid=$engine->sourceUdid($view['src']);
            $ticket=$_SESSION['xgp_sub_remove_ticket'] ?? null;
            if (is_array($ticket) && $ticket['sid']===$view['src']) {
                if (!isset($ticket['counts']['fingerprint']) || $ticket['expires']<=time() || xgps_revision($source['revision'] ?? null)!==$ticket['revision'] ||
                    !hash_equals($ticket['hash'],hash('sha256',(string)$source['url']))) {
                    unset($_SESSION['xgp_sub_remove_ticket']);
                    if (!$flash) $flash=['note','删除预览已过期或源已变化，未执行删除。请重新查看删除影响。'];
                } else $removePreview=$ticket;
            }
            $list=$engine->items($view['src'],$view['state'],$view['q'],$view['page'],$pageSize);
            $total=(int)$list['total']; $pages=max(1,(int)ceil($total/$pageSize));
            if ($view['page'] > $pages) {
                header('Location: '.xgps_link($view,['page'=>$pages]), true, 302);
                exit;
            }
            $items=$list['rows'];
        } elseif ($view['src']) $readError='未找到此订阅源，请从源列表重新选择。';
        }
    }
} catch (Throwable $e) {
    $known=$e instanceof XgpsFormException || $e instanceof XgpSubscriptionException;
    $message=$known ? $e->getMessage() : '操作未完成。请检查订阅模块安装、数据库连接及站点错误日志。';
    if (!$known) error_log('Subscription manager failed (' . get_class($e) . ').');
    if ($post) xgps_finish($view, 'error', $message);
    $readError=$message;
}
$stateLabels=['pending'=>'待选择','subscribed'=>'已订阅','excluded'=>'不订阅'];
renderHeader('订阅源管理', 'subscriptions');
?>
<style>
.xs-wrap{max-width:1250px;margin:auto;color:#202d40}.xs-wrap *{box-sizing:border-box}.xs-wrap h3,.xs-wrap p{margin:0}.xs-wrap h3{font-size:17px;line-height:1.45;color:#14253e}.xs-panel{background:white;border:1px solid #e1e6ed;border-radius:14px;padding:20px;margin:0 0 16px;box-shadow:0 2px 8px rgba(20,34,58,.04)}.xs-muted{font-size:13px;line-height:1.65;color:#56677e}.xs-head,.xs-row,.xs-tools,.xs-filters,.xs-pages,.xs-tags{display:flex;align-items:center;flex-wrap:wrap;gap:10px}.xs-head,.xs-pages{justify-content:space-between}.xs-head{margin-bottom:12px}.xs-tag{display:inline-block;white-space:nowrap;font-size:12px;border-radius:14px;padding:2px 9px;border:1px solid #dee5ee;background:#f4f6f9;color:#47566a}.xs-tag.live,.xs-tag.subscribed{background:#e7f5ee;color:#1c6945;border-color:#c5e4d1}.xs-tag.pending{background:#fdf4df;color:#84560d;border-color:#f0dfb2}.xs-tag.excluded{background:#f1f3f6;color:#5b6676}.xs-form{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px;margin-top:14px}.xs-form .wide{grid-column:1/-1}.xs-field{display:grid;gap:5px;font-size:13px;font-weight:600}.xs-wrap input:not([type=checkbox]):not([type=hidden]),.xs-wrap select{min-height:39px;width:100%;padding:7px 11px;color:#202d40;background:#fff;border:1px solid #cbd5e0;border-radius:7px;font:inherit}.xs-wrap .btn,.xs-wrap .xs-link{min-height:36px;display:inline-flex;align-items:center;justify-content:center;text-decoration:none;cursor:pointer}.xs-wrap .btn:disabled{opacity:.5;cursor:not-allowed}.xs-link{color:#185aa1}.xs-source-list{display:flex;gap:8px;flex-wrap:wrap;margin:10px 0}.xs-source-list a{display:inline-flex;align-items:center;gap:6px;background:#f5f7fa;border:1px solid #d7e1ed;border-radius:8px;padding:6px 10px;color:#243953;text-decoration:none;overflow-wrap:anywhere}.xs-source-list a[aria-current]{background:#eaf1ff;border-color:#799cda;color:#164989;font-weight:600}.xs-wrap details>summary{cursor:pointer;font-weight:600;color:#21466a}.xs-wrap details>summary::marker{color:#7386a0}.xs-flash{padding:12px 16px;background:#e8f5ee;color:#21573c;border-radius:9px;margin-bottom:16px;overflow-wrap:anywhere}.xs-flash.error{background:#fceceb;color:#8b2b25}.xs-flash.note{background:#fff3d7;color:#774c12}.xs-filters{margin:16px 0;align-items:flex-end}.xs-filters .xs-field:first-of-type{flex:1;min-width:180px}.xs-tools{padding:12px 0}.xs-tablebox{overflow-x:auto;border:1px solid #e5eaf0;border-radius:9px}.xs-wrap table{width:100%;border-collapse:collapse;font-size:13px}.xs-wrap th,.xs-wrap td{text-align:left;padding:10px 12px;border-bottom:1px solid #e6ebf0;vertical-align:middle}.xs-wrap th{color:#465b75;background:#f7f9fc;white-space:nowrap}.xs-appname,.xs-bundle,.xs-url,.xs-issue{overflow-wrap:anywhere}.xs-appname{font-weight:600}.xs-bundle{display:block;color:#66768c;font-size:12px}.xs-issue{display:block;font-size:12px;color:#82530a}.xs-check{width:16px;height:16px;vertical-align:middle;cursor:pointer}.xs-pages{padding-top:12px}.xs-empty{text-align:center;color:#5c7189;padding:23px}.xs-wrap .xs-enable{display:flex;gap:8px;align-items:flex-start;margin:14px 0}.xs-divider{margin:15px 0;border:0;border-top:1px solid #e6ebf0}.xs-wrap :is(a,button,summary,input,select):focus-visible{outline:2px solid #236dad;outline-offset:2px}@media(max-width:700px){.xs-panel{padding:14px}.xs-form{grid-template-columns:1fr}.xs-tools{gap:7px}.xs-wrap th,.xs-wrap td{padding:9px 7px}.xs-tablebox table{min-width:500px}.xs-head{align-items:flex-start}}
.xs-wrap .xs-size{display:inline-flex;align-items:center;gap:8px;white-space:nowrap;color:#53647b;font-size:13px;font-weight:500;margin:0}
.xs-wrap .xs-size select{width:auto;min-width:88px;cursor:pointer;flex:none}
.xs-wrap .xs-searchline{display:flex;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:14px}
.xs-wrap .xs-searchline input[type=search]{min-width:140px;flex:1}
.xs-searchline .btn{flex:none}
.xs-wrap .xm-cdn{border:1px solid #e0e8f2;background:#f8fafd;padding:10px 14px 14px;border-radius:10px;display:grid;gap:6px}
.xs-wrap .xm-cdn [hidden]{display:none!important}
.xs-wrap .xm-cdn [data-role=transport]{color:#185a77;overflow-wrap:anywhere}
.xs-wrap .xs-confirmbox .xs-confirm{white-space:normal;height:auto;max-width:100%}
.xs-wrap .xm-cdn .xm-check{font-weight:600}
.xs-wrap .xm-cdn input:disabled{opacity:.6;cursor:not-allowed}
.xs-wrap .xs-udid{border:1px solid #e0e8f2;background:#f8fafd;padding:14px 16px;border-radius:10px;display:grid;gap:9px;min-width:0}
.xs-wrap .xs-udid [hidden]{display:none!important}
.xs-wrap .xs-udid .xm-check{font-weight:600}
.xs-wrap .xs-udid [data-udid-panel]{display:grid;gap:7px;min-width:0}

@media(max-width:560px){.xs-wrap .xs-searchline input[type=search]{flex-basis:70%}.xs-wrap .xs-searchline .xs-size{margin-left:auto}}
</style>
<style>.xs-wrap .xs-danger{color:#9b2624;border:1px solid #cb8987;background:#fff}.xs-wrap .xs-confirm{color:#fff;border:1px solid #982e2b;background:#982e2b}.xs-wrap .xs-confirmbox{border:2px solid #dbc1bc;background:#fffaf9;scroll-margin-top:1em}.xs-wrap .xs-confirmbox p{margin:8px 0}.xs-wrap .xs-action-title{font-size:15px;margin:12px 0 4px}</style>
<style>
.xs-rate{display:flex;align-items:center;gap:6px;margin:0 0 4px}
.xs-source-card{--xs-inset:20px;position:relative}
.xs-source-title{display:flex;align-items:center;gap:9px;min-height:38px;flex-wrap:wrap;padding-right:130px}
.xs-source-card .xs-source-list{margin:15px 0 0}
.xs-source-card .xs-empty-source{margin-top:10px}
.xs-wrap .xs-add-source>summary{position:absolute;top:var(--xs-inset);right:var(--xs-inset);display:inline-flex;align-items:center;justify-content:center;gap:7px;min-height:38px;scroll-margin-top:80px;padding:7px 14px;border-radius:9px;border:1px solid #1460dc;background:#1460dc;color:#fff;line-height:1.4;font-size:14px;list-style:none;box-shadow:0 2px 4px #1655bd18}
.xs-add-source>summary::-webkit-details-marker{display:none}
.xs-wrap .xs-add-source>summary:hover{background:#114eb6}
.xs-wrap .xs-add-source[open]>summary{background:#f4f7fc;border-color:#d3deed;color:#245187;box-shadow:none}
.xs-add-source summary svg{flex:none}
.xs-add-source[open] summary svg{transform:rotate(45deg)}
.xs-add-source:not([open]) .xs-add-close,.xs-add-source[open] .xs-add-open{display:none}
.xs-add-body{margin-top:17px;padding:18px;border:1px solid #dce6f4;border-radius:12px;background:#f8faff}
.xs-add-body .xs-add-actions{display:flex;gap:12px;align-items:center;border-top:1px solid #dfe7f1;padding-top:15px;margin-top:2px;justify-content:flex-end}
.xs-add-body .xs-add-actions .btn-primary{background:#1460dc;color:white;border:1px solid #1460dc;box-shadow:none}
.xs-add-body .xs-add-actions .btn-primary:hover{background:#114eb6}
.xs-add-actions button[hidden]{display:none}
.xs-add-status{padding:12px 14px;color:#15468c;background:#edf5ff;border:1px solid #c9dfff;border-radius:9px;font-size:13px;line-height:1.65;overflow-wrap:anywhere}
.xs-add-status[hidden]{display:none}
.xs-add-status.error{color:#aa2727;background:#fff6f6;border-color:#ffd8d8}
.xs-add-body form[aria-busy=true] button[type=submit]{opacity:.7;cursor:wait}
.xs-add-body .xs-add-actions{flex-wrap:wrap}
.xs-add-body .xs-add-caption{display:flex;align-items:baseline;gap:5px 12px;flex-wrap:wrap}
.xs-add-body .xs-add-caption strong{font-size:15px;color:#143660}
.xs-add-body .xs-add-tips{border-left:3px solid #a5c7f7;padding:1px 0 1px 11px}
@media(max-width:700px){
 .xs-source-card{--xs-inset:14px}
 .xs-source-title{gap:6px;padding-right:110px}
 .xs-wrap .xs-source-title h3{font-size:16px}
 .xs-source-title .xs-tag{font-size:12px;padding:2px 6px}
 .xs-wrap .xs-add-source>summary{font-size:13px;gap:5px;padding:8px 10px}
 .xs-add-body{margin-top:14px;padding:14px 0 0;border:0;border-radius:0;border-top:1px solid #dfe7f1;background:transparent}
 .xs-add-actions .btn-primary{flex:1}
}
.xs-rate .btn{white-space:nowrap}
.xs-rate select{min-width:138px;min-height:36px;padding:6px 8px}
.xs-rate-cell{width:245px}
.xs-wrap .xs-rate-note{margin:0 0 10px}
.xs-wrap .xs-batch{margin-left:auto;gap:6px}
.xs-wrap .xs-selection-actions [hidden]{display:none!important}
.xs-wrap td{overflow-wrap:anywhere}
.xs-mobile{display:none}
@media(max-width:800px){
 .xs-wrap .xs-batch{width:100%}
 .xs-tools .btn{padding:7px 9px;font-size:13px}
 .xs-tablebox table,.xs-tablebox thead,.xs-tablebox tbody{display:block;min-width:0}
 .xs-tablebox th:not(:first-child){display:none}
 .xs-tablebox thead tr,.xs-tablebox th:first-child{display:block}
 .xs-tablebox tbody tr{display:grid;grid-template-columns:auto minmax(0,1fr) minmax(66px,32%);border-bottom:1px solid #e6ebf0;padding:8px 0}
 .xs-tablebox td{padding:4px 7px;border:0}
 .xs-tablebox td:nth-child(3){grid-column:2/4}
 .xs-tablebox .xs-rate-cell{grid-column:2/4;width:auto}
 .xs-tablebox td:last-child{grid-row:1;grid-column:3}
 .xs-tablebox .xs-rate select{min-width:0}
 .xs-mobile:not([hidden]){display:inline}
}
</style>
<div class="xs-wrap">
<?php if(is_array($flash) && count($flash)===2): ?><div role="status" class="xs-flash <?= xgps_h($flash[0]) ?>"><?= xgps_h($flash[1]) ?></div><?php endif; ?>
<?php if($readError!==''): ?><div role="alert" class="xs-flash error"><?= xgps_h($readError) ?></div><?php endif; ?>
<?php if(!$installed && $readError===''): ?>
<section class="xs-panel"><div class="xs-head"><h3>启用按 App 订阅</h3><span class="xs-tag">未启用</span></div>
<p>添加外部软件源，只让选中的 App 进入本地应用库，并跟随上游更新。</p>
<p class="xs-muted">启用后，新模块接管原同步脚本：旧的全量导入不再运行，已入库的应用保留。请重新添加需要跟踪的源并选择应用。仅打开此页面不会启用或写入数据。</p>
<form method="post" action="subscriptions.php"><?php xgps_form_fields('enable',[]); ?><label class="xs-enable"><input class="xs-check" type="checkbox" name="confirm_enable" value="1" required>我已了解，启用选择性同步并保留本地应用。</label><button type="submit" class="btn btn-primary">启用订阅源管理</button></form></section>
<?php elseif($installed && $readError===''): ?>
<?php xgps_multi_nav($view,$mc);
if(in_array($view['tab'],['','aggregate','issues'],true))xgps_scan_panel($view,$mc,$ms);
if($view['tab']==='archive'): xgps_archive_tab($view,$archive);
elseif($view['tab']): xgps_multi_tab($view,$mc,$catalog??[],$history??[]); else: ?>
<section class="xs-panel xs-source-card">
<div class="xs-source-title"><h3>我的订阅源</h3><span class="xs-tag"><?= count($sources) ?> 个源</span></div>
<?php if($sources): ?><nav class="xs-source-list" aria-label="选择订阅源"><?php foreach($sources as $s): ?><a href="<?=xgps_h(xgps_link(['src'=>(int)$s['id'],'per_page'=>$pageSize]))?>" <?= (int)$s['id']===$view['src']?'aria-current="page"':'' ?>><?=xgps_h($s['name'])?><?php if(!(int)$s['enabled']): ?> · 已暂停<?php endif; ?></a><?php endforeach; ?></nav><?php else: ?><p class="xs-muted xs-empty-source">还没有订阅源。添加第一个源后，可以先查看目录，再决定要订阅哪些 App。</p><?php endif; ?>
<details class="xs-add-source" id="xs-add-source" <?= !$sources?'open':'' ?>>
<summary><svg width="16" height="16" viewBox="0 0 16 16" fill="none" aria-hidden="true"><path d="M8 2v12M2 8h12" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg><span class="xs-add-open">添加订阅源</span><span class="xs-add-close">收起表单</span></summary>
<div class="xs-add-body">
<div class="xs-add-caption"><strong>添加订阅源</strong><span class="xs-muted">首次读取和后续新增可分别设置。</span></div>
<form class="xs-form" method="post" action="subscriptions.php"><?php xgps_form_fields('add',$view); ?>
<label class="xs-field">源名称<input name="name" maxlength="60" required placeholder="例如：工具精选"></label>
<label class="xs-field">订阅地址<input type="url" name="url" maxlength="2048" required placeholder="直接填写原始 HTTPS 地址，无需加速前缀" spellcheck="false"></label>
<label class="xs-field">首次添加时的应用<select name="initial_policy" required><option value="pending">待我选择（不入库）</option><option value="auto">自动全部订阅并入库</option></select></label>
<label class="xs-field">以后新增的应用<select name="policy" required><option value="pending">待我选择（不入库）</option><option value="auto">自动订阅并入库</option></select></label>
<p class="xs-muted wide" data-initial-hint aria-live="polite">首批应用先放入「待选择」。以后新增的应用按单独设置的策略处理。</p>
<label class="xs-field wide">新增应用收费策略<select name="pricing" required><?php xgps_price_options($sourcePrices,'free'); ?></select></label>
<?php xgps_multi_fields(['probe'=>0,'priority'=>50,'enabled'=>1],$mc); ?>
<?php xgps_cdn_fields(null,[]); xgps_udid_fields([]); ?>
<div class="xs-add-tips wide xs-muted">自动订阅仍遵守检测、去重和手动排除设置。后续同步遇到无法确认是否为同一应用的条目，会保留在「待选择」。</div>
<div class="wide xs-add-status" role="status" aria-live="polite" hidden></div>
<div class="xs-add-actions wide"><button type="button" class="btn btn-secondary" data-collapse-source hidden>收起</button><button type="submit" class="btn btn-primary">读取并添加源</button></div>
</form></div></details>
</section>
<?php if($source): ?>
<section class="xs-panel">
<div class="xs-head"><div><h3><?=xgps_h($source['name'])?></h3><p class="xs-muted xs-url"><?=xgps_h(parse_url((string)$source['url'],PHP_URL_HOST))?></p></div><div class="xs-tags">
<span class="xs-tag <?= (int)$source['enabled']?'live':'' ?>"><?= (int)$source['enabled']?'已启用':'已暂停' ?></span><span class="xs-tag">新增：<?= $source['policy']==='auto'?'自动订阅':'待选择' ?></span>
<span class="xs-tag">新应用：<?=xgps_h(['free'=>'免费','paid'=>'付费','upstream'=>'跟随上游'][$source['pricing']])?></span></div></div>
<div class="xs-head"><p class="xs-muted">最近同步：<?= !empty($source['last_sync'])? xgps_h(date('Y-m-d H:i:s',(int)$source['last_sync'])):'尚无记录' ?></p>
<div class="xs-row"><?php xgps_scan_source($ms[$view['src']],$mc); ?>
<form method="post" action="subscriptions.php"><?php xgps_form_fields('refresh',$view); ?><button class="btn btn-secondary" type="submit" <?= (int)$source['enabled']?'':'disabled' ?>>立即同步此源</button></form></div></div>
<?php if(!empty($source['last_error'])): ?><p class="xs-issue">最近同步提示：<?=xgps_h($source['last_error'])?></p><?php endif; ?>
<?php $mSource=$ms[$view['src']];xgps_multi_status($mSource,$mc,$sourceStats); ?>
<details id="source-settings" <?=xgps_scalar($_GET,'edit')==='1'?'open':''?>><summary>订阅源设置</summary><form class="xs-form" method="post" action="subscriptions.php"><?php xgps_form_fields('settings',$view); xgps_binding_fields($source); ?>
<label class="xs-field">源名称<input name="name" maxlength="60" required value="<?=xgps_h($source['name'])?>"></label>
<label class="xs-field">以后新出现的 App<select name="policy"><option value="pending" <?= $source['policy']==='pending'?'selected':'' ?>>待我选择（不入库）</option><option value="auto" <?= $source['policy']==='auto'?'selected':'' ?>>自动订阅并入库</option></select></label>
<label class="xs-field">运行状态<select name="enabled"><option value="1" <?= (int)$source['enabled']?'selected':'' ?>>参与定时同步</option><option value="0" <?= (int)$source['enabled']?'':'selected' ?>>暂停此源</option></select></label>
<label class="xs-field">新增应用收费策略<select name="pricing" required><?php xgps_price_options($sourcePrices,$source['pricing']); ?></select></label>
<?php xgps_multi_fields($mSource,$mc); ?>
<?php xgps_cdn_fields((string)$source['url'],$sourceCdn,!empty($mSource['probe_cdn'])); xgps_udid_fields($sourceUdid); ?>
<p class="xs-muted wide">收费策略只影响新入库且未单独设置的 App，不改已入库应用。选择跟随上游时，首次未标明收费的按免费入库，后续未标明时保留原状态。</p>
<div class="wide"><button type="submit" class="btn btn-primary">保存订阅源设置</button></div></form>
<hr class="xs-divider">
<?php if(xgps_revision($source['revision'] ?? null)!==null && method_exists($engine,'changeSourceUrl') && method_exists($engine,'removeSource')): ?>
<h4 class="xs-action-title">修改订阅地址</h4>
<p class="xs-muted">订阅源迁移或更换镜像时，可在这里修改地址。要订阅不同的源，请选择“添加订阅源”。</p>
<form class="xs-form" method="post" action="subscriptions.php"><?php xgps_form_fields('change_url',$view); xgps_binding_fields($source); ?>
<label class="xs-field wide">订阅地址（完整 HTTPS URL）<input type="url" name="url" maxlength="2048" required value="<?=xgps_h($source['url'])?>" autocomplete="off" spellcheck="false" aria-describedby="xs-url-help"></label>
<p class="xs-muted wide" id="xs-url-help">仅限同一源更换地址。按应用标识或源内编号保留已有选择。两者都没有时，名称和版本都相同才沿用。新条目进入待选择，未匹配的旧条目保留，不改动本地应用。</p>
<div class="wide"><button type="submit" class="btn btn-secondary">验证并修改此源地址</button></div></form>
<hr class="xs-divider">
<h4 class="xs-action-title">删除订阅源</h4><p class="xs-muted">删除会移除此源及其全部目录记录。下一步可预览影响，并选择是否同时清理此源独有的本地应用。</p>
<form class="xs-tools" method="post" action="subscriptions.php"><?php xgps_form_fields('remove_prepare',$view); xgps_binding_fields($source); ?>
<button class="btn xs-danger" type="submit">删除订阅源</button></form>
<?php else: ?><p class="xs-muted">请先更新订阅引擎，再修改订阅地址或删除源。</p><?php endif; ?>
</details></section>
<?php if($removePreview):
    $impact=$removePreview['counts'];
    $deleteCaption=$impact['local_apps']?'确认删除订阅源，保留本地应用':'确认删除订阅源';
    if(!$impact['local_apps'] && $impact['items'])$deleteCaption.='及 '.number_format($impact['items']).' 条目录记录';
?>
<section class="xs-panel xs-confirmbox" id="xs-remove-preview" aria-labelledby="xs-confirm-title" tabindex="-1">
<h3 id="xs-confirm-title">确认删除「<?=xgps_h($source['name'])?>」？</h3>
<p class="xs-muted xs-url">当前地址：<?=xgps_h($source['url'])?></p>
<p>将删除此源及全部 <strong><?=number_format($impact['items'])?></strong> 条目录记录。<?php if($impact['subscribed']): ?>其中 <?=number_format($impact['subscribed'])?> 项已订阅，删除后无法恢复订阅选择。<?php endif; ?></p>
<?php if(!$impact['local_apps']): ?>
<p>此源没有关联的本地应用。删除后不会生成清单，也不会影响应用中心或其他订阅源。</p>
<?php else: ?>
<p>关联的本地应用共 <?=number_format($impact['local_apps'])?> 项。<?php if(!$impact['delete_apps']): ?>没有可同时删除的独有应用。<?php endif; ?></p>
<?php if($impact['shared_apps'] || $impact['protected_apps']): ?><p class="xs-muted">保留共享应用 <?=number_format($impact['shared_apps'])?> 项，以及手动添加或关联、已修改或来源不明的应用 <?=number_format($impact['protected_apps'])?> 项。</p><?php endif; ?>
<?php if($impact['names']): ?><p class="xs-muted">可删除的本地应用：<?=xgps_h(implode('、',$impact['names']))?><?= $impact['delete_apps']>10?' 等 '.number_format($impact['delete_apps']).' 项':'' ?>。</p><?php endif; ?>
<?php endif; ?>
<p class="xs-muted">确认有效期为 5 分钟。目录、应用或共享关系变化后需重新预览。</p>
<form class="xs-form" method="post" action="subscriptions.php"><?php xgps_form_fields('',$view); xgps_binding_fields($source); xgps_hidden('remove_ticket',$removePreview['token']); ?>
<?php if($impact['delete_apps']): ?>
<label class="xs-enable wide"><input class="xs-check" type="checkbox" name="delete_subscribed_apps" value="1" data-remove-apps data-delete-count="<?=number_format($impact['delete_apps'])?>">同时删除此源可清理的独有应用（<?=number_format($impact['delete_apps'])?> 项）</label>
<p class="xs-muted wide" data-remove-warning>勾选后将永久删除上述独有应用。未勾选时保留本地应用，可在「已删除的订阅源」查看清单。</p>
<?php elseif($impact['local_apps']): ?><p class="xs-muted wide">保留的应用可在「已删除的订阅源」查看清单。</p><?php endif; ?>
<div class="xs-row wide"><button class="btn btn-secondary" type="submit" name="action" value="remove_cancel">取消，保留订阅源</button>
<button class="btn xs-confirm" type="submit" name="action" value="remove_confirm" data-remove-confirm><?=$deleteCaption?></button></div></form>
</section><?php endif; ?>
<section class="xs-panel">
<h3>选择 App</h3><p class="xs-muted">已订阅的应用会随上游更新。待选择的应用只存在于此目录；不订阅的应用不会自动加回。新应用入库时优先匹配已有同名分组，未匹配则使用默认分组。</p>
<form class="xs-filters" method="get" action="subscriptions.php"><?php xgps_hidden('src',$view['src']); ?>
<label class="xs-field">查找 App<input type="search" name="q" maxlength="100" value="<?=xgps_h($view['q'])?>" placeholder="名称或 Bundle ID"></label>
<label class="xs-field">订阅状态<select name="state"><option value="">全部状态</option><?php foreach($stateLabels as $key=>$label): ?><option value="<?=xgps_h($key)?>" <?= $view['state']===$key?'selected':'' ?>><?=xgps_h($label)?></option><?php endforeach; ?></select></label>
<button class="btn btn-secondary" type="submit">筛选</button>
<?php if($view['q']!=='' || $view['state']!==''): ?><a class="xs-link" href="<?=xgps_h(xgps_link(['src'=>$view['src'],'per_page'=>$pageSize]))?>">清除筛选</a><?php endif; ?>
<?php xgps_page_size($view); ?></form>
<?php if(!$items): ?><p class="xs-empty">当前条件下没有 App。</p><?php else: ?>
<form method="post" action="subscriptions.php" id="xs-items-form"><?php xgps_form_fields('',$view); xgps_binding_fields($source); xgps_hidden('selection_scope','page'); xgps_hidden('selection_count',$total); ?>
<div class="xs-tools"><span class="xs-muted" id="xs-selected-count" aria-live="polite">勾选本页条目后操作</span>
<button class="btn btn-primary" type="submit" name="action" value="subscribe">订阅所选</button>
<button class="btn btn-secondary" type="submit" name="action" value="exclude">不订阅所选</button>
<div class="xs-row xs-selection-actions">
<button class="btn btn-secondary btn-sm" type="button" data-select-filtered hidden <?= $total>ALT_SYNC_MAX_APPS?'disabled':'' ?>><?= $view['q']!=='' || $view['state']!==''?'全选筛选结果':'全选所有页' ?></button>
<button class="btn btn-secondary btn-sm" type="button" data-clear-selection hidden>清空选择</button>
</div>
<div class="xs-row xs-batch">
<button class="btn btn-secondary btn-sm" type="submit" name="action" value="price_free">批量设为免费</button>
<button class="btn btn-secondary btn-sm" type="submit" name="action" value="price_paid">批量设为付费</button>
<button class="btn btn-secondary btn-sm" type="submit" name="action" value="price_inherit">跟随订阅源设置</button>
</div></div></form>
<p class="xs-muted xs-rate-note">单项修改请先点该行的「保存」，再订阅。已订阅且关联本地的 App 立即生效，其他条目只保存预设。选择「跟随订阅源」并保存可重新应用当前源策略。</p>
<div class="xs-tablebox"><table><thead><tr><th scope="col"><label><input type="checkbox" id="xs-all" class="xs-check" aria-label="选择本页全部 App" title="全选本页" hidden><span class="xs-mobile" hidden> 全选本页</span></label></th><th scope="col">应用 / 标识</th><th scope="col">上游版本</th><th scope="col">收费设置</th><th scope="col">订阅状态</th></tr></thead><tbody>
<?php foreach($items as $item):
    $st=(string)$item['state'];
    $rate=$item['pricing']==='inherit' ? $source['pricing'] : $item['pricing'];
    $paid=$rate==='paid' || ($rate==='upstream' && (string)($item['upstream_lock'] ?? $item['local_lock'])==='1');
?>
<tr><td><input type="checkbox" class="xs-check xs-item" form="xs-items-form" name="ids[]" value="<?=(int)$item['id']?>" aria-label="选择 <?=xgps_h($item['name'])?>"></td>
<td><span class="xs-appname"><?=xgps_h($item['name'])?></span><span class="xs-bundle"><?php
if (strpos($item['bundle'], '@name:') === 0 || strpos($item['bundle'], '@version:') === 0) echo '按源内名称与版本匹配';
elseif (strpos($item['bundle'], '@id:') === 0) echo '按源内编号匹配';
else echo xgps_h($item['bundle']);
?></span></td>
<td><span class="xs-mobile">上游版本：</span><?=xgps_h($item['version'])?></td>
<td class="xs-rate-cell">
<form class="xs-rate" method="post" action="subscriptions.php">
<?php xgps_form_fields('price_one',$view); xgps_binding_fields($source); xgps_hidden('item_id',(int)$item['id']); ?>
<select name="pricing" required aria-label="<?=xgps_h($item['name'])?> 收费设置"><?php xgps_price_options($itemPrices,$item['pricing']); ?></select>
<button class="btn btn-sm btn-secondary" type="submit" aria-label="保存 <?=xgps_h($item['name'])?> 收费设置">保存</button>
</form>
<span class="xs-muted">
<?php if($item['local_lock']!==null): ?>本地：<?= (string)$item['local_lock']==='1'?'付费':'免费' ?><?php endif; ?>
<?php if($item['local_lock']===null || $st!=='subscribed'): ?>预计：<?= $paid?'付费':'免费' ?><?php endif; ?>
<?php if($rate==='upstream'): ?> · 上游：<?= $item['upstream_lock']===null?'未标明':((string)$item['upstream_lock']==='1'?'付费':'免费') ?><?php endif; ?>
</span>
</td>
<td><span class="xs-tag <?=xgps_h($st)?>"><?=xgps_h($stateLabels[$st] ?? '未知')?></span>
<?php if(!(int)$item['present']): ?><span class="xs-issue">上游已移除或本次未匹配</span><?php endif; ?>
<?php if(!empty($item['issue'])): ?><span class="xs-issue"><?=xgps_h($item['issue'])?></span><?php endif; ?></td></tr>
<?php endforeach; ?></tbody></table></div><p class="xs-muted">表头复选框仅全选本页；“全选所有页 / 全选筛选结果”可跨页选择当前源符合条件的全部条目（最多 <?=number_format(ALT_SYNC_MAX_APPS)?> 项）。订阅时跳过上游已移除的条目。取消订阅仅停止后续更新，不删除本地应用。</p>
<?php endif; ?>
<div class="xs-pages"><span class="xs-muted">共 <?=$total?> 项 · 第 <?=$view['page']?> / <?=$pages?> 页</span><div class="xs-row">
<?php if($view['page']>1): ?><a class="xs-link" href="<?=xgps_h(xgps_link($view,['page'=>$view['page']-1]))?>">上一页</a><?php endif; ?>
<?php if($view['page']<$pages): ?><a class="xs-link" href="<?=xgps_h(xgps_link($view,['page'=>$view['page']+1]))?>">下一页</a><?php endif; ?></div></div>
</section>
<?php endif; endif; endif; ?>
</div>
<script>
(function(){
    // Local UI hint only. Every save is validated again against the real source in PHP.
    var feedProxies=<?=json_encode(XgpSubscriptionEngine::cdnFeedProxies(),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT)?>.map(function(host){return 'https://'+host+'/';});
    function feedProxyPrefix(value){
        var lower=value.toLowerCase();
        return feedProxies.find(function(prefix){return lower.startsWith(prefix);})||'';
    }
    function directGithub(value){return /^https:\/\/(?:raw\.githubusercontent\.com|github\.com)\//i.test(value);}
    function githubFile(value){
        if(value.length>2048)return false;
        var prefix=feedProxyPrefix(value);
        if(prefix){
            value=value.slice(prefix.length);
            if(!directGithub(value))return false;
        }
        var match=/^https:\/\/(raw\.githubusercontent\.com|github\.com|cdn\.jsdelivr\.net)\/([^\s?#\\]+)$/i.exec(value);
        if(!match)return false;
        try{if(/(?:gh[pousr]_|github_pat_)/i.test(decodeURIComponent(value)))return false;}catch(e){return false;}
        var host=match[1].toLowerCase(), p=match[2].split('/'), owner,repo,ref;
        if(p.length<4)return false;
        if(host==='cdn.jsdelivr.net'){
            if(p.shift()!=='gh')return false;
            owner=p.shift();
            var spec=p.shift().split('@');
            if(spec.length!==2)return false;
            repo=spec[0];ref=spec[1];
        }else{
            owner=p.shift();repo=p.shift();
            if(host==='github.com'){
                var route=p.shift();
                if(route==='releases'){
                    if(p.length!==3||!(p[0]==='download'||(p[0]==='latest'&&p[1]==='download'))||!/^.+\.json$/i.test(p[2]))return false;
                    p.shift();
                }else if(!['raw','blob'].includes(route))return false;
            }
            ref=p.shift();
            if(route!=='releases'&&ref==='refs'){
                if(!['heads','tags'].includes(p.shift()))return false;
                ref=p.shift();
            }
        }
        if(!p.length||!/^[a-z0-9](?:[a-z0-9-]{0,37}[a-z0-9])?$/i.test(owner)||owner.includes('--')
             ||!/^[a-z0-9_.-]{1,100}$/i.test(repo)||repo==='.'||repo==='..'
             ||!/^[a-z0-9_][a-z0-9_.-]{0,254}$/i.test(ref)||ref.includes('..')||ref.endsWith('.'))return false;
        return p.every(function(part){
            try{
                var n=decodeURIComponent(part);
                return n!=='.'&&n!=='..'&&/^[\p{L}\p{M}\p{N}._~() +\[\]-]+$/u.test(n);
            }catch(e){return false;}
        });
    }
    document.querySelectorAll('[data-udid-settings]').forEach(function(root){
        var flag=root.querySelector('[name=udid_enabled]');
        var panel=root.querySelector('[data-udid-panel]');
        var field=root.querySelector('[name=source_udid]');
        function updateUdid(){
            panel.hidden=!flag.checked;
            field.disabled=!flag.checked;
            field.required=flag.checked;
            flag.setAttribute('aria-expanded',String(flag.checked));
        }
        flag.addEventListener('change',updateUdid);
        updateUdid();
    });
    <?php xgps_cdn_script(); ?>
    var addition=document.getElementById('xs-add-source');
    if(addition){
        var collapse=addition.querySelector('[data-collapse-source]');
        var addForm=addition.querySelector('form');
        var initial=addForm.elements.initial_policy, later=addForm.elements.policy;
        function describePolicy(){
            var first=initial.value==='auto'?'首批应用将全部订阅。':'首批应用将放入「待选择」。';
            var next=later.value==='auto'?'后续新发现的应用将自动订阅。':'后续新增应用将放入「待选择」。';
            addForm.querySelector('[data-initial-hint]').textContent=first+next;
        }
        initial.addEventListener('change',describePolicy);
        later.addEventListener('change',describePolicy);
        describePolicy();
        if(window.fetch && window.AbortController && window.FormData){
            var pendingAdd=false;
            addForm.addEventListener('submit',async function(ev){
                ev.preventDefault();
                if(pendingAdd)return;
                var body=new FormData(addForm);
                body.set('inline_add','1');
                var submit=addForm.querySelector('button[type=submit]');
                var feedback=addForm.querySelector('.xs-add-status');
                var controller=new AbortController(), redirecting=false;
                var started=Date.now();
                var pendingFields=Array.from(addForm.querySelectorAll('input:enabled,select:enabled,button:enabled'));
                pendingAdd=true;
                pendingFields.forEach(function(field){field.disabled=true;});
                addForm.setAttribute('aria-busy','true');
                submit.textContent='正在添加…';
                feedback.hidden=false;
                feedback.classList.remove('error');
                function showProgress(){
                    var seconds=Math.floor((Date.now()-started)/1000);
                    feedback.textContent=seconds<6?'正在读取订阅并核对应用，请勿重复提交。':
                        '已等待 '+seconds+' 秒。读取大文件、切换备用线路或等待当前检测批次结束都可能需要一些时间。';
                }
                showProgress();
                var tick=setInterval(showProgress,1000);
                var limit=setTimeout(function(){controller.abort();},110000);
                try{
                    var res=await fetch(addForm.getAttribute('action'),{
                        method:'POST',body:body,credentials:'same-origin',cache:'no-store',
                        signal:controller.signal,headers:{Accept:'application/json'}
                    });
                    if(res.status===403 || res.redirected){
                        feedback.textContent='登录或页面验证已失效，请刷新订阅源管理后重试。';
                    }else if((res.headers.get('Content-Type')||'').includes('application/json')){
                        var data=await res.json();
                        if(res.ok && data.added && typeof data.next==='string' && /^subscriptions\.php\?src=\d+(&per_page=\d+)?$/.test(data.next)){
                            feedback.textContent='添加成功，正在打开订阅源…';
                            window.location.assign(data.next);
                            redirecting=true;
                            return;
                        }
                        feedback.textContent=data.error||'未收到添加结果，请先查看源列表，避免重复添加。';
                    }else{
                        feedback.textContent='服务器没有返回添加结果（HTTP '+res.status+'）。请先查看源列表，确认未添加后再重试。';
                    }
                }catch(err){
                    feedback.textContent=(controller.signal.aborted?'等待服务器响应超时。':'网络中断或响应异常。')+'请先查看源列表，确认未添加后再重试。';
                }finally{
                    clearTimeout(limit);
                    clearInterval(tick);
                    if(!redirecting){
                        pendingAdd=false;
                        pendingFields.forEach(function(field){field.disabled=false;});
                        addForm.removeAttribute('aria-busy');
                        feedback.classList.add('error');
                        addition.open=true;
                        submit.textContent='重新读取并添加';
                        feedback.scrollIntoView({block:'nearest'});
                    }
                }
            });
        }
        collapse.hidden=false;
        collapse.addEventListener('click',function(){
            addition.open=false;
            var trigger=addition.querySelector('summary');
            trigger.focus({preventScroll:true});
            trigger.scrollIntoView({block:'nearest'});
        });
    }
    document.querySelectorAll('.xs-size-submit').forEach(function(el){el.style.display='none';});
    document.querySelectorAll('.xs-wrap select[name=per_page]').forEach(function(select){
        select.addEventListener('change',function(){
            var form=select.form;
            if(form.requestSubmit)form.requestSubmit();
            else form.querySelector('button[type=submit]').click();
        });
    });
    var removeApps=document.querySelector('[data-remove-apps]');
    if(removeApps){
        var removeButton=removeApps.form.querySelector('[data-remove-confirm]');
        var keepCaption=removeButton.textContent;
        function updateRemoval(){removeButton.textContent=removeApps.checked?'确认删除订阅源及 '+removeApps.dataset.deleteCount+' 个独有应用':keepCaption;}
        removeApps.addEventListener('change',updateRemoval);updateRemoval();
        removeApps.form.addEventListener('submit',function(event){
            if(event.submitter && event.submitter.value==='remove_confirm' && removeApps.checked && !confirm('将永久删除此订阅源及 '+removeApps.dataset.deleteCount+' 个独有应用。共享、手动添加或关联、已修改及来源不明的应用均会保留。确认继续？'))event.preventDefault();
        });
    }
    var form=document.getElementById('xs-items-form'); if(!form)return;
    var all=document.getElementById('xs-all'), boxes=Array.from(document.querySelectorAll('.xs-item')), status=document.getElementById('xs-selected-count'), buttons=form.querySelectorAll('button[type=submit]');
    var scope=form.elements.selection_scope, total=Number(form.elements.selection_count.value), selectFiltered=form.querySelector('[data-select-filtered]'), clearSelection=form.querySelector('[data-clear-selection]');
    all.hidden=false;all.nextElementSibling.hidden=false;selectFiltered.hidden=false;clearSelection.hidden=false;
    function update(){
        var count=boxes.filter(function(b){return b.checked;}).length, filtered=scope.value==='filtered';
        all.checked=boxes.length>0&&count===boxes.length;all.indeterminate=count>0&&count<boxes.length;
        status.textContent=filtered?'已选全部筛选结果 '+total.toLocaleString()+' 项（跨所有页）':'本页已选 '+count+' 项';
        buttons.forEach(function(b){b.disabled=!(filtered?total:count);});
        selectFiltered.setAttribute('aria-pressed',String(filtered));clearSelection.disabled=!(filtered||count);
    }
    all.addEventListener('change',function(){scope.value='page';boxes.forEach(function(b){b.checked=all.checked;});update();});
    boxes.forEach(function(box){box.addEventListener('change',function(){scope.value='page';update();});});
    selectFiltered.addEventListener('click',function(){scope.value='filtered';boxes.forEach(function(b){b.checked=true;});update();});
    clearSelection.addEventListener('click',function(){scope.value='page';boxes.forEach(function(b){b.checked=false;});update();});update();
    var rates=Array.from(document.querySelectorAll('.xs-wrap select[name=pricing]'));
    document.querySelector('.xs-wrap').addEventListener('submit',function(event){
        var dirty=rates.find(function(input){return input.form!==event.target && !input.options[input.selectedIndex].defaultSelected;});
        if(!dirty){
            if(event.target===form && scope.value==='filtered'){
                var action=event.submitter && event.submitter.value;
                var names={subscribe:'订阅',exclude:'设为不订阅',price_free:'设为免费',price_paid:'设为付费',price_inherit:'跟随订阅源收费设置'};
                if(!names[action] || !confirm('将对当前订阅源符合筛选条件的全部 '+total.toLocaleString()+' 项执行「'+names[action]+'」，包含其他页面的条目。'+(action==='subscribe'?'上游已移除的条目会跳过。':'')+'是否继续？'))event.preventDefault();
            }
            return;
        }
        if(event.target!==form && confirm('其他收费选择尚未保存，是否放弃这些修改并继续？'))return;
        event.preventDefault();
        var details=dirty.closest('details');if(details)details.open=true;
        dirty.focus();
        if(event.target===form)alert('收费选择尚未保存。请先保存或还原该选择，再执行批量操作。');
    });
})();
</script>
<?php renderFooter(); ?>
