<?php
declare(strict_types=1);

// This key is independent of API_SECRET. last_at is the NEXT eligible time,
// so the rate limiter's ordinary "older than a day" purge won't wake this up.
function xgpMailRetentionGate($db): ?int
{
    $rate=xgpMailTable($db,'rate');
    try {
        $next=xgpMailSql($db,"SELECT last_at FROM $rate WHERE bucket=?",
            [hash('sha256','ios-source-manager/mail/retention/v1')])->fetchColumn();
        return $next===false ? 0 : (int)$next;
    } catch (PDOException $e) {
        if ($e->getCode()==='42S02' || (xgpMailSqlite($db) && str_contains($e->getMessage(),'no such table'))) return null;
        throw $e;
    }
}

// Call only after the mail tables have been created. Presence of the gate row
// records completed setup. Do not run DDL on the payment connection in a tx.
function xgpMailRetentionEnsure($db): void
{
    $pdo=$db->getPdo();
    if ($pdo->inTransaction() || xgpMailRetentionGate($db)!==0) return;
    $sqlite=xgpMailSqlite($db);
    $jobs=xgpMailTable($db,'jobs');
    $campaigns=xgpMailTable($db,'campaigns');
    $rate=xgpMailTable($db,'rate');
    if ($sqlite) {
        // SQLite index names are database-wide (several site prefixes may coexist).
        $prefix='mail_gc_'.substr(hash('sha256',$jobs),0,12);
        $pdo->exec("CREATE INDEX IF NOT EXISTS {$prefix}_age ON $jobs(status,touched)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS {$prefix}_ref ON $jobs(kind,ref)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS {$prefix}_notice ON $campaigns(created_at) WHERE subject<>''");
    } else {
        // Index only a prefix of the TEXT field, so empty tombstones can be skipped.
        $indexes=[$jobs=>['mail_gc_age'=>'status,touched','mail_gc_ref'=>'kind,ref'],
                  $campaigns=>['mail_gc_notice'=>'subject(1),created_at']];
        foreach ($indexes as $table=>$needed) {
            foreach (xgpMailSql($db,"SHOW INDEX FROM $table") as $index) unset($needed[$index['Key_name']]);
            foreach ($needed as $name=>$keys) {
                try {
                    $pdo->exec("CREATE INDEX $name ON $table ($keys)");
                } catch (PDOException $e) {
                    // A second initializer may just have created the same index.
                    if ((int)($e->errorInfo[1]??0)!==1061) throw $e;
                }
            }
        }
    }
    $add=$sqlite?'INSERT OR IGNORE':'INSERT IGNORE';
    xgpMailSql($db,"$add INTO $rate (bucket,last_at,hits) VALUES (?,?,0)",
        [hash('sha256','ios-source-manager/mail/retention/v1'),time()]);
}

// Returns the number of delivery log rows deleted + orphan message bodies
// cleared. The cap applies to both combined, even for a manual run.
function xgpMailCleanup($db,bool $force=false):int
{
    $pdo=$db->getPdo();
    if ($pdo->inTransaction()) return 0;
    $next=xgpMailRetentionGate($db);
    if ($next===null || (!$force && $next>time())) return 0;
    if ($next===0) xgpMailRetentionEnsure($db);

    $jobs=xgpMailTable($db,'jobs');
    $campaigns=xgpMailTable($db,'campaigns');
    $rate=xgpMailTable($db,'rate');
    $id=hash('sha256','ios-source-manager/mail/retention/v1');
    $now=time();
    $cap=200;
    $count=0;
    $pdo->beginTransaction();
    try {
        // Atomic claim serializes workers. Flip hits so a forced run in the
        // same second still changes a row with MySQL changed-rows semantics.
        $claim="UPDATE $rate SET last_at=?, hits=1-hits WHERE bucket=?";
        $params=[$now+86400,$id];
        if (!$force) {
            $claim.=' AND last_at<=?';
            $params[]=$now;
        }
        if (!xgpMailSql($db,$claim,$params)->rowCount()) {
            $pdo->rollBack();
            return 0;
        }
        foreach (['sent'=>7,'skipped'=>7,'failed'=>30,'uncertain'=>30] as $state=>$days) {
            $left=$cap-$count;
            if (!$left) break;
            $cut=$now-$days*86400;
            $ids=xgpMailSql($db,"SELECT job FROM $jobs WHERE status=? AND touched<=?
                ORDER BY touched LIMIT $left",[$state,$cut])->fetchAll(PDO::FETCH_COLUMN);
            if (!$ids) continue;
            $marks=implode(',',array_fill(0,count($ids),'?'));
            // Recheck the state and timestamp in the write itself: an explicit
            // resend/retry may have re-queued a row since the indexed read.
            $count+=xgpMailSql($db,"DELETE FROM $jobs WHERE job IN ($marks) AND status=? AND touched<=?",
                [...$ids,$state,$cut])->rowCount();
        }
        $left=$cap-$count;
        if ($left) {
            // Keep the unique campaign key and creation time permanently, so
            // replaying the original submission cannot queue the batch again.
            $orphan="subject<>'' AND created_at<? AND NOT EXISTS
                (SELECT 1 FROM $jobs j WHERE j.kind='notice' AND j.ref=$campaigns.campaign)";
            $cut=$now-7*86400;
            $ids=xgpMailSql($db,"SELECT campaign FROM $campaigns WHERE $orphan LIMIT $left",[$cut])
                ->fetchAll(PDO::FETCH_COLUMN);
            if ($ids) {
                $marks=implode(',',array_fill(0,count($ids),'?'));
                $count+=xgpMailSql($db,"UPDATE $campaigns SET subject='',body=''
                    WHERE campaign IN ($marks) AND $orphan",[...$ids,$cut])->rowCount();
            }
        }
        if ($count===$cap) {
            xgpMailSql($db,"UPDATE $rate SET last_at=? WHERE bucket=?",[$now+3600,$id]);
        }
        $pdo->commit();
        return $count;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}
