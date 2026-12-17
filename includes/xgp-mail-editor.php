<?php
declare(strict_types=1);
require_once __DIR__.'/xgp-mail-presets.php';

// Only the admin editor uses this small, bounded library. Workers keep using
// the active card template and the immutable snapshot of each confirmed mailing.
function xgpMailEditorEnsure($db):void {
    $opts=xgpMailSqlite($db)?'':' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
    $db->getPdo()->exec('CREATE TABLE IF NOT EXISTS '.xgpMailTable($db,'templates').
        ' (template_id VARCHAR(36) PRIMARY KEY, content TEXT NOT NULL)'.$opts);
}

function xgpMailEditorRead($db,string $key):?array {
    $value=xgpMailSql($db,'SELECT content FROM '.xgpMailTable($db,'templates').' WHERE template_id=?',[$key])->fetchColumn();
    return $value===false ? null : json_decode(xgpMailOpen('template:'.$key,$value),true,8,JSON_THROW_ON_ERROR);
}

function xgpMailEditorWrite($db,string $key,array $value):void {
    $sealed=xgpMailSeal('template:'.$key,json_encode($value,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
    if (strlen($sealed)>64000) throw new InvalidArgumentException('模板过长，请精简后保存。');
    $sql='INSERT INTO '.xgpMailTable($db,'templates').' (template_id,content) VALUES (?,?) '.
        (xgpMailSqlite($db)?'ON CONFLICT(template_id) DO UPDATE SET content=excluded.content':'ON DUPLICATE KEY UPDATE content=VALUES(content)');
    xgpMailSql($db,$sql,[$key,$sealed]);
}

function xgpMailEditorDefaults(array $preset):array {
    $html=class_exists('DOMDocument');
    return ['subject'=>$preset['subject'],'body'=>$html?$preset['body']:$preset['text'],'format'=>$html?'html':'text'];
}

function xgpMailEditorLoad($db,bool $notice,string $id,array $cfg,array $preset):array {
    if (!$notice && $id===$cfg['template_id']) return array_intersect_key($cfg,['subject'=>1,'body'=>1,'format'=>1]);
    return xgpMailEditorRead($db,($notice?'notice-':'card-').$id)??xgpMailEditorDefaults($preset);
}

function xgpMailEditorSave($db,bool $notice,string $id,array $copy):void {
    if (!isset(xgpMailPresets($notice)[$id])) throw new InvalidArgumentException('请选择有效模板。');
    $copy=array_intersect_key($copy,['subject'=>1,'body'=>1,'format'=>1]);
    xgpMailPreview($copy['subject'],$copy['body'],$notice,$copy['format'],$db);
    $p=$db->getPdo();
    $p->beginTransaction();
    try {
        if ($notice) {
            xgpMailEditorWrite($db,'notice-'.$id,$copy);
            xgpMailEditorWrite($db,'notice-current',['id'=>$id]);
        } else {
            // Keep a previously customized legacy card when switching styles.
            if (!xgpMailSqlite($db)) xgpMailSql($db,'SELECT id FROM '.xgpMailTable($db,'settings').' WHERE id=1 FOR UPDATE');
            $current=xgpMailConfig($db);
            $old=$current['template_id'];
            if ($old!==$id && isset(xgpMailPresets(false)[$old])) {
                xgpMailEditorWrite($db,'card-'.$old,array_intersect_key($current,$copy));
            }
            xgpMailEditorWrite($db,'card-'.$id,$copy);
            xgpMailSave($db,$copy+['template_id'=>$id,'password'=>'']);
        }
        $p->commit();
    } catch (Throwable $e) {
        if ($p->inTransaction()) $p->rollBack();
        throw $e;
    }
}
