<?php
declare(strict_types=1);

// Additive card metadata. Activity claims never create a purchase or modify the
// activation timestamp. Match both the row ID and the key digest on every join.
function xgpCardMetaSqlite($db): bool
{
    return $db->getPdo()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
}

function xgpCardMetaTableExists($db, string $suffix): bool
{
    if (!preg_match('/\A[a-z0-9_]+\z/', $suffix)) throw new InvalidArgumentException('表名不正确。');
    try {
        $db->getPdo()->query('SELECT 1 FROM '.$db->getTable($suffix).' WHERE 1=0');
        return true;
    } catch (PDOException $e) {
        if ($e->getCode()==='42S02' || (xgpCardMetaSqlite($db) && str_contains($e->getMessage(),'no such table'))) return false;
        throw $e;
    }
}

function xgpCardMetaEnsure($db): void
{
    $pdo=$db->getPdo();
    $sqlite=xgpCardMetaSqlite($db);
    $auto=$sqlite?'INTEGER PRIMARY KEY AUTOINCREMENT':'INT UNSIGNED AUTO_INCREMENT PRIMARY KEY';
    $suffix=$sqlite?'':' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $ascii=$sqlite?'':' CHARACTER SET ascii COLLATE ascii_bin';
    $index=$sqlite?'':', INDEX card_group (group_id)';
    $buyerIndex=$sqlite?'':', INDEX card_buyer (buyer)';
    $schema=[
        'xgp_card_claims'=>"card_id INT UNSIGNED PRIMARY KEY, card_hash CHAR(64)$ascii NOT NULL,
            buyer CHAR(64)$ascii NULL, device_id VARCHAR(64) NULL, claimed_at DATETIME NULL $buyerIndex",
        'xgp_card_grants'=>"card_id INT UNSIGNED PRIMARY KEY, card_hash CHAR(64)$ascii NOT NULL,
            buyer CHAR(64)$ascii NOT NULL, plan_id INT UNSIGNED NOT NULL, plan_name VARCHAR(60) NOT NULL,
            issued_at DATETIME NOT NULL, request_id CHAR(32)$ascii NOT NULL UNIQUE $buyerIndex",
        'xgp_card_sales'=>"card_id INT UNSIGNED PRIMARY KEY, card_hash CHAR(64)$ascii NOT NULL,
            buyer CHAR(64)$ascii NULL $buyerIndex",
        'xgp_card_groups'=>"id $auto, name VARCHAR(40) NOT NULL UNIQUE",
        'xgp_card_meta'=>"card_id INT UNSIGNED PRIMARY KEY, card_hash CHAR(64)$ascii NOT NULL,
            group_id INT UNSIGNED NOT NULL DEFAULT 0, note VARCHAR(255) NULL, disabled_from TINYINT NULL $index",
    ];
    foreach ($schema as $table=>$columns) {
        if (!xgpCardMetaTableExists($db,$table)) {
            if ($pdo->inTransaction()) throw new LogicException('请在事务开始前初始化卡密管理。');
            $pdo->exec('CREATE TABLE IF NOT EXISTS '.$db->getTable($table)." ($columns)$suffix");
        }
    }
}

// An issued card outlives its receipt. Retain its independent assignment and
// verified owner, never the order number, trade details, price or order proof.
function xgpCardDetachPayment($db, array $order): void
{
    $id=(int)($order['card_id']??0);
    if (!$id) return;
    if (!$db->getPdo()->inTransaction()) throw new LogicException('需要事务保护。');
    $lock=xgpCardMetaSqlite($db)?'':' FOR UPDATE';
    $cards=$db->getTable('card_keys');
    $read=static function ($sql,$args) use ($db) {
        $s=$db->getPdo()->prepare($sql);
        $s->execute($args);
        return $s->fetch(PDO::FETCH_ASSOC);
    };
    $card=$read("SELECT card_key,remark FROM $cards WHERE id=?".$lock,[$id]);
    if (!$card) return;
    $hash=hash('sha256',$card['card_key']);
    if (!hash_equals((string)($order['card_hash']??''),$hash)) {
        if (empty($order['card_hash'])) throw new RuntimeException('卡密归属待核对。');
        return; // Reused numeric ID, not the issued card.
    }
    $no=$order['order_no'];
    $buyer=null;
    if (xgpCardMetaTableExists($db,'xgp_mail_orders')) {
        require_once __DIR__.'/xgp-mail.php';
        $owners=$db->getTable('xgp_mail_orders');
        $orders=$db->getTable('xgp_pay_orders');
        $row=$read("SELECT m.buyer,m.proof,o.token_hash FROM $owners m JOIN $orders o ON o.order_no=m.order_no
            WHERE m.order_no=? AND o.card_id=? AND o.paid_at IS NOT NULL AND o.sandbox=0 AND o.plan_id>0".$lock,[$no,$id]);
        if ($row) {
            $token=xgpMailOpen('proof:'.$no.':'.$row['buyer'],$row['proof']);
            if (!hash_equals($row['token_hash'],hash('sha256',$token))) throw new RuntimeException('邮箱归属待核对。');
            $buyer=$row['buyer'];
        }
    }
    $sales=$db->getTable('xgp_card_sales');
    $db->getPdo()->prepare("INSERT INTO $sales (card_id,card_hash,buyer) VALUES (?,?,?)")->execute([$id,$hash,$buyer]);
    if (in_array($card['remark'],['支付宝订单 '.$no,'一人付订单 '.$no],true)) {
        $db->getPdo()->prepare("UPDATE $cards SET remark='' WHERE id=?")->execute([$id]);
    }
}

function xgpCardLockGroup($db, int $group): void
{
    $suffix=xgpCardMetaSqlite($db)?'':' FOR UPDATE';
    if ($group<=0 || !$db->fetch('SELECT id FROM '.$db->getTable('xgp_card_groups').' WHERE id=?'.$suffix,[$group])) {
        throw new InvalidArgumentException('分组不存在，请刷新重试。');
    }
}

function xgpCardAssignGenerated($db, int $groupId, array $keys): void
{
    if (!$db->getPdo()->inTransaction()) throw new LogicException('生成与分组须在同一个事务内。');
    xgpCardLockGroup($db,$groupId);
    $cards=$db->getTable('card_keys');
    $meta=$db->getTable('xgp_card_meta');
    $stmt=$db->getPdo()->prepare("INSERT INTO $meta (card_id,card_hash,group_id) VALUES (?,?,?)");
    foreach (array_chunk($keys,200) as $chunk) {
        $marks=implode(',',array_fill(0,count($chunk),'?'));
        $rows=$db->fetchAll("SELECT id,card_key FROM $cards WHERE card_key IN ($marks)",$chunk);
        if (count($rows)!==count($chunk)) throw new RuntimeException('分组失败。');
        foreach ($rows as $row) $stmt->execute([$row['id'],hash('sha256',$row['card_key']),$groupId]);
    }
}
