<?php
declare(strict_types=1);
require_once __DIR__.'/../config.php';
require_once __DIR__.'/../includes/class.database.php';
require_once __DIR__.'/common.php';

checkAdminLogin();
header('Cache-Control: private, no-store, max-age=0');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
require_once __DIR__.'/../includes/xgp-updates.php';

$method=$_SERVER['REQUEST_METHOD']??'GET';
if (!in_array($method,['GET','POST'],true)) {
    http_response_code(405);
    header('Allow: GET, POST');
    exit;
}
$post=$method==='POST';
if ($post) header('Content-Type: application/json; charset=utf-8');
$reply=static function(bool $ok,string $message,array $data=[],int $code=200): void {
    http_response_code($code);
    echo json_encode(['ok'=>$ok,'message'=>$message]+$data,JSON_INVALID_UTF8_SUBSTITUTE|JSON_UNESCAPED_UNICODE);
    exit;
};
$fields=array_filter($_POST,'is_string');
$action=$fields['action']??'';
if ($post && (!validateCsrfToken($fields['csrf_token']??'') || count($fields)!==count($_POST))) {
    $reply(false,'页面已过期，请刷新后重试。',[],403);
}
if ($post && !in_array($action,['auto','check','settings','ignore','prepare','apply','rollback'],true)) {
    $reply(false,'操作无效。',[],400);
}
$manager=null;
try {
    $db=Database::getInstance();
    if (!is_file(__DIR__.'/../install.lock') || empty($_SESSION['admin_id'])
        || !$db->fetch('SELECT id FROM '.$db->getTable('admins').' WHERE id=? AND status=1',[(int)$_SESSION['admin_id']])) {
        if ($post) $reply(false,'请以有效管理员身份重新登录。',[],403);
        http_response_code(403);
        exit('请以有效管理员身份重新登录。');
    }
    $notify=static function($db,$version,$note,$email): void {
        require_once __DIR__.'/../includes/xgp-payment.php';
        require_once __DIR__.'/../includes/xgp-update-mail.php';
        xgpUpdateNotify($db,$version,$note,$email);
    };
    $manager=new XgpUpdates(dirname(__DIR__),$db,new XgpUpdateFeed(),$notify);
    if ($post) {
        if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
        if ($action==='apply' || $action==='rollback') ignore_user_abort(true);
        $message=$manager->run($action,$fields);
        if ($action==='auto') $reply(true,$message,['badge'=>$manager->badge()]);
        if (in_array($action,['settings','apply','rollback','ignore'],true)) logOperation('系统更新',$message);
        $reply(true,$message,['state'=>$manager->state()]);
    }
    $state=$manager->state();
} catch (Throwable $e) {
    $message=get_class($e)===RuntimeException::class && preg_match('/^\p{Han}/u',$e->getMessage())
        ? $e->getMessage() : '更新服务暂不可用，请检查站点和工作目录。';
    if ($post) {
        $data=[];
        if ($manager && $action!=='auto') {
            try { $data=['state'=>$manager->state()]; } catch (Throwable $ignore) {}
        }
        $reply(false,$message,$data,409);
    }
    $problem=$message;
}
require_once __DIR__.'/header.php';
$csrf=generateCsrfToken();
renderHeader('系统更新','updates');
if (isset($state)) require __DIR__.'/update-view.php';
else echo showMessage($problem,'danger');
renderFooter();
