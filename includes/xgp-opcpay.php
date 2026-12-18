<?php
declare(strict_types=1);
require_once __DIR__.'/xgp-opc-client.php';
require_once __DIR__.'/xgp-opc-orders.php';

// Independent encrypted slots. Nothing here writes the Alipay profiles,
// global purchase switch, source settings, or the site's SMTP settings.
function xgpOpcEnsure($db):void {
    $t=$db->getTable('xgp_opc_orders');
    $sqlite=xgpMailSqlite($db);
    $end=$sqlite?'':', INDEX opc_due(phase,next_at), INDEX opc_user(uid,phase) ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
    $db->getPdo()->exec("CREATE TABLE IF NOT EXISTS $t (
        order_no CHAR(32) PRIMARY KEY, uid CHAR(48) NOT NULL, channel CHAR(32) NOT NULL,
        request_hash CHAR(64) NOT NULL UNIQUE, sku TEXT NOT NULL, baseline BIGINT NOT NULL,
        phase VARCHAR(12) NOT NULL, deadline BIGINT NOT NULL, next_at BIGINT NOT NULL,
        lease CHAR(32) NOT NULL DEFAULT '', lease_until BIGINT NOT NULL DEFAULT 0,
        entry_locked TINYINT NOT NULL DEFAULT 0, links TEXT NOT NULL,
        trade_ref CHAR(64) NULL UNIQUE, valid_until BIGINT NULL".($sqlite?')':$end));
    if ($sqlite) $db->getPdo()->exec("CREATE INDEX IF NOT EXISTS opc_due ON $t(phase,next_at)");
}

function xgpOpcConfig($db):array {
    $c=xgpPayRead($db,'opc');
    return ['has_key'=>!empty($c['channel'])]+$c+['enabled'=>false,'name'=>'一人付','description'=>'购买时长包，权益确认后自动发卡',
        'offers'=>[],'mapping'=>[],'bindings'=>[],'channel'=>''];
}

function xgpOpcSecret($db,string $channel):string {
    $slot=xgpPayRead($db,'opc_key');
    if ($channel===''||!hash_equals($channel,$slot['channel']??'')) throw new InvalidArgumentException('需重新核对一人付项目。');
    return xgpOpcKey($slot['key']??'');
}

function xgpOpcChange($db,callable $write):void {
    $pdo=$db->getPdo();
    $pdo->beginTransaction();
    try {
        xgpPayEnsureWatch($db,'opc:config');
        $write(xgpOpcConfig($db));
        $pdo->commit();
    } catch (Throwable $e) {if ($pdo->inTransaction()) $pdo->rollBack(); throw $e;}
}

// Evaluate a refreshed catalogue before committing it. Keep the existing project,
// active mappings and bindings intact, even when the provider reorders its SKUs.
function xgpOpcRefreshed(array $cfg,array $offers):array {
    if (!$offers) throw new InvalidArgumentException('平台没有可用的时长包，原设置已保留。');
    if ($cfg['enabled']) {
        foreach ($cfg['mapping'] as $sku) {
            $old=$cfg['offers'][$sku]??null;
            $new=$offers[$sku]??null;
            if (!$old || !$new || $old['cents']!==$new['cents'] ||
                $old['period']!==$new['period'] || xgpOpcDuration($old)!==xgpOpcDuration($new)) {
                throw new InvalidArgumentException('已关联的套餐被移除、变价或变更周期，原设置已保留。请先核对关联再刷新。');
            }
        }
    }
    $cfg['offers']=$offers;
    unset($cfg['has_key']);
    return $cfg;
}

function xgpOpcConnect($db,#[\SensitiveParameter] string $key):void {
    $prev=xgpOpcConfig($db);
    if ($prev['enabled'] && $key!=='') throw new InvalidArgumentException('更换项目之前请先停用一人付。');
    $key=$key===''?xgpOpcSecret($db,$prev['channel']):xgpOpcKey($key);
    $channel=substr(hash_hmac('sha256','opcpay:'.$key,xgpPayStorageKey()),0,32);
    $offers=xgpOpcOffers($key);
    xgpOpcChange($db,static function($c)use($db,$prev,$key,$channel,$offers) {
        if ($c!==$prev) throw new InvalidArgumentException('一人付设置已变化，请刷新后重试。');
        if ($c['channel']===$channel) {
            xgpPayWrite($db,'opc',xgpOpcRefreshed($c,$offers));
            return;
        }
        if ($c['enabled']) throw new InvalidArgumentException('请先停用一人付再切换项目。');
        $t=$db->getTable('xgp_opc_orders');
        if (xgpPaySql($db,"SELECT 1 FROM $t WHERE phase IN ('UNKNOWN','WAITING','PAID') AND deadline>? LIMIT 1",[time()-180])->fetchColumn())
            throw new InvalidArgumentException('还有一人付订单等待核验，暂不能更换项目。');
        xgpPayWrite($db,'opc_key',['channel'=>$channel,'key'=>$key]);
        xgpPayWrite($db,'opc',['channel'=>$channel,'enabled'=>false,'name'=>$c['name'],'description'=>$c['description'],
            'offers'=>$offers,'mapping'=>[],'bindings'=>[]]);
    });
}

function xgpOpcDisable($db):void {
    xgpOpcChange($db,static function($c)use($db) {
        $c['enabled']=false;
        unset($c['has_key']);
        xgpPayWrite($db,'opc',$c);
    });
}

function xgpOpcMatches(array $plan,?array $offer):bool {
    if (!$offer || !isset($offer['cents']) || $plan['cents']!==$offer['cents']) return false;
    $term=xgpOpcDuration($offer);
    return $term && $plan['days']>=$term['min'] && $plan['days']<=$term['max'];
}

// Propose only unambiguous, two-way matches. An explicit opt-out survives a refresh.
// This function is pure: merely viewing the page must never publish a new payment option.
function xgpOpcCandidates(array $plans,array $cfg):array {
    $choices=$suggestions=$hints=$claims=[];
    $assigned=array_flip($cfg['mapping']);
    foreach ($plans as $plan) {
        $id=$plan['id'];
        if (!$plan['days']) { $hints[$id]='永久卡不支持'; continue; }
        $prices=[];
        foreach ($cfg['offers'] as $offer) {
            $term=xgpOpcDuration($offer);
            if (!$term || $plan['days']<$term['min'] || $plan['days']>$term['max']) continue;
            $sku=$offer['sku'];
            $prices[$offer['cents']]='¥'.xgpPayMoney($offer['cents']);
            if (!xgpOpcMatches($plan,$offer)) continue;
            $choices[$id][$sku]=$offer;
            if ($plan['enabled']) $claims[$sku][]=$id;
        }
        if (empty($choices[$id])) {
            $hints[$id]=$prices ? '同周期价格不同：平台 '.implode('、',array_slice($prices,0,3))
                : '未读取到匹配 '.$plan['days'].' 天的时长包，请刷新套餐';
        }
    }
    foreach ($plans as $plan) {
        $id=$plan['id'];
        if (empty($choices[$id]) || isset($cfg['mapping'][$id])) continue;
        $options=$choices[$id];
        $sku=(string)array_key_first($options);
        if (!$plan['enabled']) $hints[$id]='已下架，不自动关联';
        elseif (($cfg['unlinked'][$id]??'')===xgpPayPlanQuote($plan)) $hints[$id]='已选择不关联，可手动修改';
        elseif (count($options)>1) $hints[$id]='有多个匹配项，请手动选择';
        elseif (isset($assigned[$sku])) $hints[$id]='该时长包已关联其他本站套餐';
        elseif (count($claims[$sku])>1) $hints[$id]='多个本站套餐可匹配，请手动选择';
        else $suggestions[$id]=$sku;
    }
    return compact('choices','suggestions','hints');
}

function xgpOpcSave($db,bool $enabled,array $mapping,string $name,string $description,?array $expected=null):void {
    $name=trim($name)?:'一人付';
    $description=trim($description)?:'购买时长包，权益确认后自动发卡';
    if (!preg_match('/\A[^\p{Cc}<>]{1,24}\z/u',$name)||!preg_match('/\A[^\p{Cc}<>]{1,80}\z/u',$description))
        throw new InvalidArgumentException('名称最多 24 字，说明最多 80 字。');
    xgpOpcChange($db,static function($c)use($db,$enabled,$mapping,$name,$description,$expected) {
        if ($expected!==null && $expected!==$c) throw new InvalidArgumentException('一人付设置已有变化，请刷新并重新核对。');
        if (!$c['has_key']) throw new InvalidArgumentException('请先读取一人付套餐。');
        if ($enabled && (!$mapping||!xgpMailEnabled($db)||!xgpMailReady($db)||!xgpPayAvailable($db,false)))
            throw new InvalidArgumentException('请先开启邮件中心、开放站内正式购买并关联时长套餐。');
        $plans=array_column(xgpPayPlans($db,false),null,'id');
        $bindings=[]; $used=[];
        foreach ($mapping as $id=>$sku) {
            $plan=$plans[$id]??null;
            if (!is_int($id)||!is_string($sku)||isset($used[$sku])||!$plan||
                !xgpOpcMatches($plan,$c['offers'][$sku]??null))
                throw new InvalidArgumentException('只能关联同价、同周期且不重复的时长套餐，永久卡不可用。');
            $bindings[$id]=xgpPayPlanQuote($plan);
            $used[$sku]=true;
        }
        $unlinked=[];
        $choices=xgpOpcCandidates($plans,$c)['choices'];
        foreach ($plans as $id=>$plan) {
            if (!isset($mapping[$id]) && (isset($c['mapping'][$id]) || isset($choices[$id]) || isset($c['unlinked'][$id]))) {
                $unlinked[$id]=xgpPayPlanQuote($plan);
            }
        }
        xgpPayWrite($db,'opc',compact('enabled','mapping','bindings','name','description','unlinked')+array_intersect_key($c,['offers'=>1,'channel'=>1]));
    });
}

// Do not expose SKU, pricing versions, channel ids or keys in public HTML.
function xgpOpcMethod($db):?array {
    $cfg=xgpOpcConfig($db);
    if (!$cfg['enabled']||!$cfg['has_key']||!xgpMailEnabled($db)||!xgpMailReady($db)||!xgpPayAvailable($db,false)) return null;
    $ids=[];
    foreach (xgpPayPlans($db) as $p) {
        $id=$p['id'];
        $sku=$cfg['mapping'][$id]??'';
        if (xgpOpcMatches($p,$cfg['offers'][$sku]??null)
            && ($cfg['bindings'][$id]??'')===xgpPayPlanQuote($p)) $ids[]=$id;
    }
    if (!$ids) return null;
    return ['route'=>'opcpay','family'=>'opcpay','env'=>'production','timeout'=>15,
        'display_name'=>$cfg['name'],'display_description'=>$cfg['description'],'plan_ids'=>$ids,
        'policy'=>hash('sha256',json_encode([$cfg,$ids],JSON_THROW_ON_ERROR))];
}

// The test catalogue is a projection of the last verified provider listing,
// NOT a set of local plans. A quote binds the displayed slot to the exact
// project/SKU/version; never accept a price, SKU or duration from the browser.
function xgpOpcLiveMethod($db):?array {
    if (empty($_SESSION['admin_logged_in'])) return null;
    $cfg=xgpOpcConfig($db);
    if (!$cfg['has_key'] || !$cfg['offers']) return null;
    $plans=[];
    foreach (array_values($cfg['offers']) as $offset=>$sku) {
        $days=xgpOpcDuration($sku)['days']??0;
        $cents=$sku['cents']??null;
        if (!$days || !is_int($cents) || $cents<1 || $cents>99999999 ||
            !xgpOpcIdentifier($sku['sku']??null) || !is_string($sku['name']??null) ||
            !preg_match('/\A.{1,60}/us',$sku['name'],$label)) continue;
        $name=$label[0];
        $id=$offset+1;
        $quote=hash('sha256',json_encode(['opc-live-v1',$cfg['channel'],$id,$sku],JSON_THROW_ON_ERROR));
        $plans[]=compact('id','name','days','cents','quote');
    }
    if (!$plans) return null;
    return ['route'=>'opcpay','family'=>'opcpay','env'=>'production','timeout'=>15,
        'display_name'=>$cfg['name'],'display_description'=>'按一人付时长包原价实付，仅验证交易和权益，不发卡、不发邮件。',
        'plans'=>$plans,'plan_ids'=>array_column($plans,'id'),
        'policy'=>hash('sha256',json_encode(array_column($plans,'quote'),JSON_THROW_ON_ERROR))];
}
