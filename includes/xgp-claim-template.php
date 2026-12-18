<?php
declare(strict_types=1);

// Independent of SMTP settings, paid card templates and broadcast drafts.
// Missing table = new installation: read defaults, including during allocation.
// Only an explicit admin save may create the table, never a worker/claim.
function xgpClaimTemplateRead($db, string $key): ?array
{
    try {
        $sql='SELECT content FROM '.xgpMailTable($db,'claim_template').' WHERE slot=?';
        $blob=xgpMailSql($db,$sql,[$key])->fetchColumn();
    } catch (PDOException $e) {
        if ($e->getCode()==='42S02' || (xgpMailSqlite($db) && str_contains($e->getMessage(),'no such table'))) return null;
        throw $e;
    }
    if ($blob===false) return null;
    return json_decode(xgpMailOpen('claim-template:'.$key,$blob),true,8,JSON_THROW_ON_ERROR);
}

function xgpClaimTemplateWrite($db, array $changes): void
{
    $pdo=$db->getPdo();
    if ($pdo->inTransaction()) throw new LogicException('请在事务外保存发卡模板。');
    $sqlite=xgpMailSqlite($db);
    $table=xgpMailTable($db,'claim_template');
    $pdo->exec("CREATE TABLE IF NOT EXISTS $table (slot VARCHAR(32) PRIMARY KEY,content TEXT NOT NULL)".
        ($sqlite?'':' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'));
    $sql="INSERT INTO $table(slot,content) VALUES (?,?) ".($sqlite
        ? 'ON CONFLICT(slot) DO UPDATE SET content=excluded.content'
        : 'ON DUPLICATE KEY UPDATE content=VALUES(content)');
    $pdo->beginTransaction();
    try {
        foreach ($changes as $key=>$value) {
            $blob=xgpMailSeal('claim-template:'.$key,json_encode($value,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE));
            if (strlen($blob)>64000) throw new InvalidArgumentException('模板过长，请精简后保存。');
            xgpMailSql($db,$sql,[$key,$blob]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function xgpClaimTemplateEnabled($db): bool
{
    return xgpClaimTemplateRead($db,'auto')['enabled']??true;
}

function xgpClaimTemplateCurrent($db): string
{
    return xgpClaimTemplateRead($db,'current')['id']??'jade';
}

function xgpClaimTemplateLoad($db, string $id, array $source): array
{
    $saved=xgpClaimTemplateRead($db,'copy-'.$id);
    if ($saved!==null) return $saved;
    $html=class_exists('DOMDocument');
    return ['subject'=>$source['subject'],'body'=>$source[$html?'body':'text'],'format'=>$html?'html':'text'];
}

function xgpClaimTemplatePreview($db, string $subject, string $body, string $format): array
{
    $brand=xgpMailBrand($db);
    return xgpMailRender($subject,$body,$brand+[
        'email'=>'demo@example.com','card'=>'TEST-示例卡密-不可激活','activity'=>'新用户体验活动',
        'type'=>'月卡','term'=>'30 天','device'=>'00008***A12B','claimed_at'=>date('Y-m-d H:i:s'),
        'activate_url'=>$brand['url'].'#activate',
    ],false,$format,true);
}

function xgpClaimTemplateSave($db, string $id, array $copy): void
{
    require_once __DIR__.'/xgp-mail-presets.php';
    if (!isset(xgpMailPresets(false,true)[$id])) throw new InvalidArgumentException('请选择有效的领取模板。');
    $copy=array_intersect_key($copy,['subject'=>1,'body'=>1,'format'=>1]);
    xgpClaimTemplatePreview($db,$copy['subject'],$copy['body'],$copy['format']);
    xgpClaimTemplateWrite($db,['copy-'.$id=>$copy,'current'=>['id'=>$id]]);
}

// Manual resends also use the active template, regardless of the auto switch.
function xgpClaimTemplateMessage($db, array $fields): array
{
    require_once __DIR__.'/xgp-mail-presets.php';
    $id=xgpClaimTemplateCurrent($db);
    $presets=xgpMailPresets(false,true);
    if (!isset($presets[$id])) throw new RuntimeException('当前领取模板不可用。');
    $copy=xgpClaimTemplateLoad($db,$id,$presets[$id]);
    return xgpMailRender($copy['subject'],$copy['body'],$fields,false,$copy['format'],true);
}

// Explicit admin issue and resends share this separate template namespace.
// Never consult or change the activity auto-mail switch or the SMTP settings.
function xgpGrantTemplateCurrent($db): string
{
    return xgpClaimTemplateRead($db,'grant-current')['id']??'mist';
}

function xgpGrantTemplateLoad($db, string $id, array $source): array
{
    return xgpClaimTemplateLoad($db,'grant-'.$id,$source);
}

function xgpGrantTemplatePreview($db, string $subject, string $body, string $format): array
{
    $brand=xgpMailBrand($db);
    return xgpMailRender($subject,$body,$brand+[
        'email'=>'demo@example.com','card'=>'TEST-示例卡密-不可激活','plan'=>'月卡',
        'term'=>'30 天','issued_at'=>date('Y-m-d H:i:s'),'activate_url'=>$brand['url'].'#activate',
    ],false,$format,false,true);
}

function xgpGrantTemplateSave($db, string $id, array $copy): void
{
    require_once __DIR__.'/xgp-mail-presets.php';
    if (!isset(xgpMailPresets(false,false,true)[$id])) throw new InvalidArgumentException('请选择有效的手动发卡模板。');
    $copy=array_intersect_key($copy,['subject'=>1,'body'=>1,'format'=>1]);
    xgpGrantTemplatePreview($db,$copy['subject'],$copy['body'],$copy['format']);
    xgpClaimTemplateWrite($db,['copy-grant-'.$id=>$copy,'grant-current'=>['id'=>$id]]);
}

function xgpGrantTemplateMessage($db, array $fields): array
{
    require_once __DIR__.'/xgp-mail-presets.php';
    $id=xgpGrantTemplateCurrent($db);
    $presets=xgpMailPresets(false,false,true);
    if (!isset($presets[$id])) throw new RuntimeException('当前手动发卡模板不可用。');
    $copy=xgpGrantTemplateLoad($db,$id,$presets[$id]);
    return xgpMailRender($copy['subject'],$copy['body'],$fields,false,$copy['format'],false,true);
}
