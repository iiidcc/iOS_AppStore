<?php
declare(strict_types=1);
// CLI consumer only. Authentication/configuration never travels in arguments.
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
if(count($argv)>2 || !in_array($argv[1]??'', ['','--watch','--drain','--once'],true))exit(2);
define('ALT_STATELESS_LIBRARY_ONLY',true);
require_once __DIR__.'/sync.php';
ini_set('display_errors','0');ini_set('log_errors','1');
try{
    $config=require __DIR__.'/sync-config.php';
    $db=alt_nh_connect($config);
    $engine=new XgpSubscriptionEngine($db,defined('DB_PREFIX')?(string)DB_PREFIX:'');
    if(!$engine->installed())exit;
    if(in_array('--watch',$argv,true))$engine->watchMultiTasks(0);
    elseif(($argv[1]??'')==='--drain')$engine->watchMultiTasks(3600,true);
    else $engine->workMultiTask(isset($argv[1])?0:45);
}catch(Throwable $e){error_log('Subscription worker stopped: '.get_class($e));exit(1);}
