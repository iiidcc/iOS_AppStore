<?php
declare(strict_types=1);

// A UDID identifies an activation, not the purchaser. This reader must not
// activate/validate a device, update last_active_time, or create mail tables.
if (!defined('IN_SYSTEM')) { http_response_code(404); exit; }
require_once __DIR__.'/xgp-monitor.php';

function xgpDeviceCardDate($value): string
{
    return is_string($value) && preg_match('/\A[1-9]\d{3}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $value)
        && strtotime($value)!==false ? $value : '';
}

function xgpDeviceCards($db, string $udid, bool $verifiedBuyer=false): array
{
    if (!xgpMonitorValidUdid($udid)) throw new InvalidArgumentException('请检查 UDID 格式。');
    $devices=$db->getTable('devices');
    $keys=$db->getTable('card_keys');
    $now=time();
    $d=$db->fetch("SELECT status,bind_time,expire_time FROM $devices WHERE device_id=? LIMIT 1",[$udid]);
    $device=null;
    if ($d) {
        $end=xgpDeviceCardDate($d['expire_time']);
        $status=match (true) {
            xgpMonitorBlocked($db,$udid) => 'blocked',
            (int)$d['status']===0 => 'disabled',
            (int)$d['status']===2 || ($end!=='' && strtotime($end)<=$now) => 'expired',
            (int)$d['status']===1 && $end!=='' => 'active',
            default => 'unknown'
        };
        $device=['status'=>$status,'expires'=>$end,'bound_at'=>xgpDeviceCardDate($d['bind_time'])];
    }
    // Use the device's current binding, never the newest issue or a matching
    // suffix. Older web activations only stored expiry on the device row.
    $admin=!empty($_SESSION['admin_logged_in']);
    $adminColumn=$admin ? 'c.card_key AS admin_key,' : '';
    $rows=$db->fetchAll("SELECT $adminColumn c.id,c.card_type,c.expire_days,c.status,c.use_time,c.expire_time,
        CASE WHEN LENGTH(c.card_key)>=12 THEN SUBSTR(c.card_key,-4) ELSE '' END AS tail,
        CASE WHEN d.id IS NULL THEN 0 ELSE 1 END AS current_binding
        FROM $keys c LEFT JOIN $devices d ON d.device_id=c.bind_device_id AND d.card_key=c.card_key
        WHERE c.bind_device_id=? AND (c.status=1 OR (c.status=2 AND c.use_time IS NOT NULL))
        ORDER BY current_binding DESC,c.use_time DESC,c.id DESC LIMIT 20",[$udid]);
    $details=[];
    if (($admin || $verifiedBuyer) && $rows) {
        // No payment-table dependency for a shop that only distributes cards
        // elsewhere. The admin session is the same one required by card_keys.php.
        // A buyer must independently pass mailbox, order proof and card checks.
        $orders=$db->getTable('xgp_pay_orders');
        $owners=xgpMailTable($db,'orders');
        $ids=array_column($rows,'id');
        $marks=implode(',',array_fill(0,count($ids),'?'));
        $buyer=$admin ? '' : xgpMailBuyer();
        $join=$admin ? '' : "JOIN $owners m ON m.order_no=o.order_no AND m.buyer=?";
        $proof=$admin ? '' : 'm.proof,o.token_hash,';
        $sql="SELECT $proof o.card_id,o.order_no,o.card_hash,o.name,o.cents,o.created_at,o.paid_at,c.card_key
              FROM $orders o JOIN $keys c ON c.id=o.card_id $join
              WHERE o.sandbox=0 AND o.plan_id>0 AND o.paid_at IS NOT NULL
              AND c.bind_device_id=? AND c.id IN ($marks)";
        try {
            $params=$admin ? [$udid,...$ids] : [$buyer,$udid,...$ids];
            $matches=xgpMailSql($db,$sql,$params)->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            if ($e->getCode()!=='42S02' && !(xgpMailSqlite($db) && str_contains($e->getMessage(),'no such table'))) throw $e;
            $matches=[];
        }
        foreach ($matches as $r) {
            $number=$r['order_no'];
            if (!preg_match('/\A[0-9A-F]{32}\z/',$number)
                || !hash_equals((string)$r['card_hash'],hash('sha256',$r['card_key']))) continue;
            if (!$admin) {
                try { $token=xgpMailOpen('proof:'.$number.':'.$buyer,$r['proof']); }
                catch (RuntimeException $e) { continue; }
                if (!hash_equals($r['token_hash'],hash('sha256',$token))) continue;
            }
            $details[$r['card_id']]=['card'=>$r['card_key'],'order_no'=>$number,'order'=>[
                'plan'=>$r['name'],'amount'=>xgpPayMoney((int)$r['cents']),
                'created_at'=>date('Y-m-d H:i:s',(int)$r['created_at']),
                'paid_at'=>date('Y-m-d H:i:s',(int)$r['paid_at'])]];
        }
    }
    $cards=[];
    foreach ($rows as $row) {
        $current=!empty($row['current_binding']) && $device!==null;
        $end=$current ? $device['expires'] : xgpDeviceCardDate($row['expire_time']);
        $status=match(true) {
            (int)$row['status']===2 => 'disabled',
            ($current && $device['status']==='expired') || ($end!=='' && strtotime($end)<=$now) => 'expired',
            $current => 'current',
            default => 'previous'
        };
        $label=match((int)$row['card_type']) {
            1=>'月卡',2=>'季卡',3=>'年卡',4=>'永久卡',7=>'周卡',
            default=>(int)$row['expire_days']>0 ? (int)$row['expire_days'].' 天卡' : '自定义卡'
        };
        $item=['tail'=>preg_match('/\A[A-Za-z0-9]{4}\z/',$row['tail']) ? $row['tail'] : '',
            'label'=>$label,'status'=>$status,'used_at'=>xgpDeviceCardDate($row['use_time']),'expires'=>$end];
        if ($admin) $item['card']=$row['admin_key'];
        if (isset($details[$row['id']])) $item+=$details[$row['id']];
        $cards[]=$item;
    }
    return ['device'=>$device,'cards'=>$cards];
}
