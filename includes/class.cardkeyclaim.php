<?php
// Modified from XooUooX/iOS_AppStore (Ning.Si): exclude purchased cards from claim batches.
require_once __DIR__.'/xgp-card-meta.php';
require_once __DIR__.'/class.cardkey.php';
/**
 * 卡密领取管理类
 */
class CardKeyClaim {
    private $db;
    
    // 状态常量
    const STATUS_UNUSED = 0;   // 未领取
    const STATUS_USED = 1;     // 已领取
    const STATUS_DISABLED = 2; // 已禁用
    
    public function __construct() {
        $this->db = Database::getInstance();
    }
    
    /**
     * 创建领取批次
     */
    public function createBatch($data) {
        $term = CardKey::term($data['batch_type'] ?? null, $data['expire_days'] ?? null);
        $batchData = [
            'batch_name' => $data['batch_name'],
            'batch_type' => $term['card_type'],
            'expire_days' => $term['expire_days'],
            'total_count' => 0,
            'used_count' => 0,
            'status' => intval($data['status'] ?? 1),
            'password' => $data['password'] ?? '',
            'remark' => $data['remark'] ?? '',
            // 领取限制配置
            'id_limit_type' => intval($data['id_limit_type'] ?? 0),
            'id_limit_count' => intval($data['id_limit_count'] ?? 1),
            'ip_limit_type' => intval($data['ip_limit_type'] ?? 0),
            'ip_limit_count' => intval($data['ip_limit_count'] ?? 1),
            'create_time' => date('Y-m-d H:i:s'),
            'update_time' => date('Y-m-d H:i:s')
        ];
        
        return $this->db->insert('card_key_batches', $batchData);
    }
    
    /**
     * 更新批次
     */
    public function updateBatch($batchId, $data) {
        $term = CardKey::term($data['batch_type'] ?? null, $data['expire_days'] ?? null);
        $updateData = [
            'batch_name' => $data['batch_name'],
            'batch_type' => $term['card_type'],
            'expire_days' => $term['expire_days'],
            'status' => intval($data['status']),
            'password' => $data['password'] ?? '',
            'remark' => $data['remark'] ?? '',
            // 领取限制配置
            'id_limit_type' => intval($data['id_limit_type'] ?? 0),
            'id_limit_count' => intval($data['id_limit_count'] ?? 1),
            'ip_limit_type' => intval($data['ip_limit_type'] ?? 0),
            'ip_limit_count' => intval($data['ip_limit_count'] ?? 1),
            'update_time' => date('Y-m-d H:i:s')
        ];
        
        $db = $this->db;
        $db->beginTransaction();
        try {
            $this->lockedBatch($batchId);
            $items = $db->getTable('card_key_batch_items');
            $cards = $db->getTable('card_keys');
            $matches = $this->termCondition($updateData);
            if ($db->fetch("SELECT i.id FROM $items i JOIN $cards c ON c.card_key=i.card_key
                WHERE i.batch_id=? AND NOT ($matches) LIMIT 1".$this->lock(), [$batchId])) {
                throw new InvalidArgumentException('该活动已有不匹配的卡密，请保留原有期限或另建领取活动。');
            }
            $result = $db->update('card_key_batches', $updateData, 'id = ?', [$batchId]);
            $db->commit();
            return $result;
        } catch (Throwable $e) {
            if ($db->getPdo()->inTransaction()) $db->rollback();
            throw $e;
        }
    }
    
    /**
     * 删除批次
     */
    public function deleteBatch($batchId) {
        $db = $this->db;
        try {
            xgpCardMetaEnsure($db);
            $db->beginTransaction();
            $this->lockedBatch($batchId);
            // Keep the original recipient of past claims even after deleting
            // the event. Never infer a buyer from the currently logged-in user.
            $items = $db->getTable('card_key_batch_items');
            $cards = $db->getTable('card_keys');
            $claims = $db->getTable('xgp_card_claims');
            $issued = $db->fetchAll("SELECT i.*,c.id AS card_id,c.card_key AS exact_key
                FROM $items i JOIN $cards c ON c.card_key=i.card_key
                LEFT JOIN $claims h ON h.card_id=c.id
                WHERE i.batch_id=? AND i.status=1 AND h.card_id IS NULL".$this->lock(), [$batchId]);
            foreach ($issued as $row) {
                $db->insert('xgp_card_claims', [
                    'card_id'=>$row['card_id'], 'card_hash'=>hash('sha256',$row['exact_key']), 'buyer'=>null,
                    'device_id'=>($row['device_id'] ?? '') ?: (($row['device_uuid'] ?? '') ?: null),
                    'claimed_at'=>($row['claim_time'] ?? '') ?: null,
                ]);
            }
            $db->delete('card_key_batch_items', "batch_id = ?", [$batchId]);
            $db->delete('card_key_batches', "id = ?", [$batchId]);
            $db->commit();
            return true;
        } catch (Throwable $e) {
            if ($db->getPdo()->inTransaction()) $db->rollback();
            return false;
        }
    }

    private function lock(): string {
        return xgpCardMetaSqlite($this->db) ? '' : ' FOR UPDATE';
    }

    private function lockedBatch($batchId): array {
        $batch = $this->db->fetch("SELECT * FROM ".$this->db->getTable('card_key_batches').
            " WHERE id=?".$this->lock(), [$batchId]);
        if (!$batch) throw new InvalidArgumentException('领取活动不存在。');
        return $batch;
    }
    /**
     * 获取批次信息
     */
    public function getBatch($batchId) {
        return $this->db->fetch(
            "SELECT * FROM " . $this->db->getTable('card_key_batches') . " WHERE id = ?",
            [$batchId]
        );
    }
    
    /**
     * 获取批次列表
     */
    public function getBatchList($page = 1, $limit = 20, $status = null) {
        $where = "WHERE 1=1";
        $params = [];
        
        if ($status !== null && $status !== '') {
            $where .= " AND status = ?";
            $params[] = $status;
        }
        
        // 获取总数
        $countResult = $this->db->fetch(
            "SELECT COUNT(*) as total FROM " . $this->db->getTable('card_key_batches') . " {$where}",
            $params
        );
        $total = $countResult['total'];
        
        // 获取列表
        $offset = ($page - 1) * $limit;
        $sql = "SELECT * FROM " . $this->db->getTable('card_key_batches') . " {$where} ORDER BY create_time DESC LIMIT ?, ?";
        $params[] = (int)$offset;
        $params[] = (int)$limit;
        $list = $this->db->fetchAll($sql, $params);
        
        return [
            'total' => $total,
            'page' => $page,
            'limit' => $limit,
            'pages' => ceil($total / $limit),
            'list' => $list
        ];
    }
    
    // Identical eligibility checks for the admin picker, inventory counts and
    // the locked allocation. Optional payment tables may not exist on old sites.
    private function inventory(bool $picker): string {
        $db = $this->db;
        $items = $db->getTable('card_key_batch_items');
        $claims = $db->getTable('xgp_card_claims');
        $sales = $db->getTable('xgp_card_sales');
        $devices = $db->getTable('devices');
        $used = $picker ? '' : ' AND b.status=1';
        $where = "c.status=0 AND c.use_time IS NULL AND COALESCE(c.bind_device_id,'')=''
            AND NOT EXISTS (SELECT 1 FROM $items b WHERE b.card_key=c.card_key$used)
            AND NOT EXISTS (SELECT 1 FROM $claims h WHERE h.card_id=c.id)
            AND NOT EXISTS (SELECT 1 FROM $sales s WHERE s.card_id=c.id)
            AND NOT EXISTS (SELECT 1 FROM $devices d WHERE d.card_key=c.card_key)";
        // Recognize the exact marker as a second safeguard when the optional
        // order table is absent. A reused order card id alone is not proof.
        $hash = 'SHA2(c.card_key,256)';
        if (xgpCardMetaSqlite($db)) {
            $cols=$db->getPdo()->query("PRAGMA table_info(".$db->getTable('card_keys').")")->fetchAll(PDO::FETCH_ASSOC);
            if (in_array('expire_time',array_column($cols,'name'),true)) $where .= ' AND c.expire_time IS NULL';
            $db->getPdo()->sqliteCreateFunction('claim_hash', static fn($key)=>hash('sha256',$key), 1);
            $db->getPdo()->sqliteCreateFunction('claim_sold', static fn($key,$note)=>
                (int)(preg_match('/\AIOS[0-9A-F]{28}\z/', $key)
                    && preg_match('/\A(?:支付宝|一人付)订单 [0-9A-F]{32}\z/u', (string)$note)), 2);
            $hash = 'claim_hash(c.card_key)';
            $where .= ' AND NOT claim_sold(c.card_key,c.remark)';
        } else {
            $where .= " AND c.expire_time IS NULL AND NOT (c.card_key REGEXP '^IOS[0-9A-F]{28}$'
                AND COALESCE(c.remark,'') REGEXP '^(支付宝|一人付)订单 [0-9A-F]{32}$')";
        }
        $grants = $db->getTable('xgp_card_grants');
        $where .= " AND NOT EXISTS (SELECT 1 FROM $grants g WHERE g.card_id=c.id AND g.card_hash=$hash)";
        if (xgpCardMetaTableExists($db, 'xgp_pay_orders')) {
            $orders = $db->getTable('xgp_pay_orders');
            $where .= " AND NOT EXISTS (SELECT 1 FROM $orders o WHERE o.card_id=c.id
                AND (o.card_hash IS NULL OR o.card_hash=$hash))";
        }
        return $where;
    }

    // 旧活动继续兼容原库存。天卡/周卡按类型和期限匹配，选卡、计数、领取使用同一规则。
    private function termCondition(?array $batch): string {
        $type = $batch === null ? 'b.batch_type' : (int)$batch['batch_type'];
        $days = $batch === null ? 'b.expire_days' : (int)$batch['expire_days'];
        $strict = CardKey::TYPE_DAY.','.CardKey::TYPE_WEEK;
        return "((c.card_type NOT IN ($strict) AND $type NOT IN ($strict))
            OR (c.card_type=$type AND c.expire_days=$days))";
    }

    public function availableBatchCards(?array $keys = null, ?array $batch = null): array {
        $db = $this->db;
        $inTx = $db->getPdo()->inTransaction();
        if (!$inTx) xgpCardMetaEnsure($db);
        $cards = $db->getTable('card_keys');
        $params = [];
        $where = $this->inventory(true);
        if ($batch !== null) $where .= ' AND '.$this->termCondition($batch);
        if ($keys !== null) {
            foreach ($keys as $key) {
                if (is_string($key) && $key !== '' && strlen($key) <= 128) $params[] = $key;
            }
            if (!$params) return [];
            if (count($params) > 1000) throw new InvalidArgumentException('单次最多选择 1000 张卡密。');
            $where .= ' AND c.card_key IN (' . implode(',', array_fill(0, count($params), '?')) . ')';
        }
        return $db->fetchAll("SELECT c.* FROM $cards c WHERE $where
            ORDER BY c.create_time DESC,c.id DESC LIMIT 1000".($inTx ? $this->lock() : ''), $params);
    }
    /**
     * 添加卡密到批次
     */
    public function addCardsToBatch($batchId, $cardKeys) {
        if (!is_array($cardKeys)) return ['success'=>false, 'message'=>'请选择要添加的卡密'];
        try {
            xgpCardMetaEnsure($this->db);
            $this->db->beginTransaction();
            $batch = $this->lockedBatch($batchId);
            $added = 0;
            foreach ($this->availableBatchCards($cardKeys, $batch) as $card) {
                $this->db->insert('card_key_batch_items', [
                    'batch_id' => $batchId,
                    'card_key' => $card['card_key'],
                    'status' => self::STATUS_UNUSED,
                    'create_time' => date('Y-m-d H:i:s')
                ]);
                $added++;
            }
            
            // 更新批次数量
            $this->updateBatchCount($batchId);
            
            $this->db->commit();
            return ['success' => true, 'added' => $added];
        } catch (Throwable $e) {
            if ($this->db->getPdo()->inTransaction()) $this->db->rollback();
            return ['success' => false, 'message' => $e instanceof InvalidArgumentException ? $e->getMessage() : '添加失败，请检查库存。'];
        }
    }
    
    /**
     * 从批次移除卡密
     */
    public function removeCardFromBatch($itemId) {
        $item = $this->db->fetch(
            "SELECT * FROM " . $this->db->getTable('card_key_batch_items') . " WHERE id = ?",
            [$itemId]
        );
        
        if (!$item || $item['status'] == self::STATUS_USED) {
            return false; // 已领取的卡密不能移除
        }
        
        $result = $this->db->delete('card_key_batch_items', "id = ? AND status <> 1", [$itemId]);
        
        if ($result) {
            $this->updateBatchCount($item['batch_id']);
        }
        
        return $result;
    }
    
    /**
     * 更新批次数量统计
     */
    private function updateBatchCount($batchId) {
        $result = $this->db->fetch(
            "SELECT 
                COUNT(*) as total,
                SUM(CASE WHEN status = 1 THEN 1 ELSE 0 END) as used
            FROM " . $this->db->getTable('card_key_batch_items') . " 
            WHERE batch_id = ?",
            [$batchId]
        );
        
        $this->db->update('card_key_batches', [
            'total_count' => intval($result['total']),
            'used_count' => intval($result['used']),
            'update_time' => date('Y-m-d H:i:s')
        ], "id = ?", [$batchId]);
    }
    
    /**
     * 获取批次中的卡密列表
     */
    public function getBatchItems($batchId, $page = 1, $limit = 20, $status = null) {
        $where = "WHERE batch_id = ?";
        $params = [$batchId];
        
        if ($status !== null && $status !== '') {
            $where .= " AND status = ?";
            $params[] = $status;
        }
        
        $offset = ($page - 1) * $limit;
        $sql = "SELECT * FROM " . $this->db->getTable('card_key_batch_items') . " {$where} ORDER BY create_time DESC LIMIT ?, ?";
        $params[] = (int)$offset;
        $params[] = (int)$limit;
        
        return $this->db->fetchAll($sql, $params);
    }
    
    /**
     * 获取批次中卡密总数
     */
    public function getBatchItemCount($batchId, $status = null) {
        $where = "WHERE batch_id = ?";
        $params = [$batchId];
        
        if ($status !== null && $status !== '') {
            $where .= " AND status = ?";
            $params[] = $status;
        }
        
        $result = $this->db->fetch("SELECT COUNT(*) as total FROM " . $this->db->getTable('card_key_batch_items') . " {$where}", $params);
        return intval($result['total']);
    }
    
    // A submitted address is only a stale-tab guard, never the proof itself.
    public function claimCard($batchId, $deviceId, $deviceName = '', string $email = '', string $password = '') {
        require_once __DIR__.'/xgp-mail.php';
        $db = $this->db;
        if ($email === '' || !hash_equals(xgpMailVerified(),$email)) {
            return ['success'=>false,'message'=>'请重新验证领取邮箱。'];
        }
        if (!is_string($deviceId) || !preg_match('/\A(?:[a-f0-9]{8}-[a-f0-9]{16}|[a-f0-9]{40})\z/i',$deviceId)
            || !is_string($deviceName) || !preg_match('/\A.{0,100}\z/us',$deviceName)) {
            return ['success'=>false,'message'=>'请核对设备 UDID 和设备名称。'];
        }
        try {
            xgpCardMetaEnsure($db);
            $where = $this->inventory(false);
            $items = $db->getTable('card_key_batch_items');
            $cards = $db->getTable('card_keys');
            $db->beginTransaction();
            // Lock before reading limits: two requests for the same event must
            // see each other's committed issue, even on different PHP workers.
            $batch = $this->lockedBatch($batchId);
            $where .= ' AND '.$this->termCondition($batch);
            $switch = $db->fetch("SELECT value FROM ".$db->getTable('config').
                " WHERE name='card_claim_enabled'".$this->lock());
            if (($switch['value'] ?? '1') !== '1' || (int)$batch['status'] !== 1) {
                throw new InvalidArgumentException('领取活动已结束或暂停。');
            }
            if (!xgpMailCheckoutReady($db,true)) throw new InvalidArgumentException('邮箱验证暂不可用，领取已暂停。');
            $buyer = xgpMailBuyer();
            if (!$db->fetch('SELECT buyer FROM '.xgpMailTable($db,'buyers').' WHERE buyer=? AND verified_at>0'.$this->lock(),[$buyer])) {
                throw new InvalidArgumentException('请重新验证领取邮箱。');
            }
            $secret = (string)($batch['password'] ?? '');
            if ($secret !== '' && !hash_equals($secret,$password)) {
                throw new InvalidArgumentException('口令错误，请重新输入。');
            }
            $ipAddress = $this->getClientIp();
            if ($this->isBlacklisted($batchId, $deviceId, $ipAddress)) {
                throw new InvalidArgumentException('您的设备或 IP 已被限制领取。');
            }
            $limit = $this->checkClaimLimit($batchId, $deviceId, $ipAddress, $batch);
            if (!$limit['success']) throw new InvalidArgumentException($limit['message']);
            $card = $db->fetch("SELECT i.id AS item_id,c.id,c.card_key FROM $items i
                JOIN $cards c ON c.card_key=i.card_key WHERE i.batch_id=? AND i.status=0 AND $where
                ORDER BY i.id LIMIT 1".$this->lock(), [$batchId]);
            if (!$card) throw new InvalidArgumentException('卡密已被领取完毕。');
            $now = date('Y-m-d H:i:s');
            if ($db->update('card_key_batch_items', [
                'status'=>self::STATUS_USED, 'device_id'=>$deviceId, 'device_uuid'=>$deviceId,
                'device_name'=>$deviceName, 'ip_address'=>$ipAddress, 'claim_time'=>$now
            ], 'id=? AND batch_id=? AND status=0', [$card['item_id'],$batchId]) !== 1) {
                throw new RuntimeException('Claim inventory changed');
            }
            // Allocation is not activation: do not alter use_time or bind_device_id.
            $db->insert('xgp_card_claims', [
                'card_id'=>$card['id'], 'card_hash'=>hash('sha256',$card['card_key']),
                'buyer'=>$buyer, 'device_id'=>$deviceId, 'claimed_at'=>$now,
            ]);
            $this->updateBatchCount($batchId);
            $job='';
            try {
                if (xgpClaimTemplateEnabled($db)) {
                    $ref=xgpClaimMailRef((int)$card['id'],hash('sha256',$card['card_key']),$buyer,$now);
                    $job=xgpClaimMailEnqueue($db,$ref,$buyer);
                }
            } catch (Throwable $e) {
                if (!$db->getPdo()->inTransaction()) throw $e;
                error_log('Claim mail unavailable. The verified recipient can request a resend.');
            }
            $db->commit();
            if ($job!=='') {
                try { xgpMailSchedule($db,$job); }
                catch (Throwable $e) { error_log('Delivery deferred to the mail queue.'); }
            }
            return ['success'=>true,'card_key'=>$card['card_key'],'message'=>'领取成功','mail_queued'=>$job!==''];
        } catch (Throwable $e) {
            if ($db->getPdo()->inTransaction()) $db->rollback();
            return ['success'=>false,'message'=>$e instanceof InvalidArgumentException
                ? $e->getMessage() : '领取失败，请稍后重试或联系管理员。'];
        }
    }
    /**
     * 检查是否在黑名单中
     */
    private function isBlacklisted($batchId, $deviceId, $ipAddress) {
        // 先检查设备ID黑名单
        $sql1 = "SELECT id FROM " . $this->db->getTable('blacklist') . " 
                WHERE (batch_id = ? OR batch_id IS NULL) 
                AND (expire_time IS NULL OR expire_time > NOW())
                AND type = 1 AND UPPER(value) = UPPER(?)";
        
        $result1 = $this->db->fetch($sql1, [$batchId, $deviceId]);
        if (!empty($result1)) {
            return true;
        }
        
        // 再检查IP黑名单
        $sql2 = "SELECT id FROM " . $this->db->getTable('blacklist') . " 
                WHERE (batch_id = ? OR batch_id IS NULL) 
                AND (expire_time IS NULL OR expire_time > NOW())
                AND type = 2 AND value = ?";
        
        $result2 = $this->db->fetch($sql2, [$batchId, $ipAddress]);
        if (!empty($result2)) {
            return true;
        }
        
        return false;
    }
    
    /**
     * 检查领取限制
     */
    private function checkClaimLimit($batchId, $deviceId, $ipAddress, $batch) {
        // ID限制检查（设备ID限制）
        if (!empty($batch['id_limit_type']) && $batch['id_limit_type'] == 1) {
            $count = $this->db->fetch(
                "SELECT COUNT(*) as cnt FROM " . $this->db->getTable('card_key_batch_items') . " 
                WHERE batch_id = ? AND UPPER(device_id) = UPPER(?) AND status = 1",
                [$batchId, $deviceId]
            );
            if ($count['cnt'] >= $batch['id_limit_count']) {
                return ['success' => false, 'message' => '该设备已达到领取次数限制'];
            }
        }
        
        // IP限制检查
        if (!empty($batch['ip_limit_type']) && $batch['ip_limit_type'] >= 1) {
            $ipWhere = "batch_id = ? AND ip_address = ? AND status = 1";
            $params = [$batchId, $ipAddress];
            
            // IP段限制（简化实现：匹配前3段）
            if ($batch['ip_limit_type'] == 2) {
                $ipParts = explode('.', $ipAddress);
                if (count($ipParts) == 4) {
                    $ipPrefix = $ipParts[0] . '.' . $ipParts[1] . '.' . $ipParts[2] . '.%';
                    $ipWhere = "batch_id = ? AND ip_address LIKE ? AND status = 1";
                    $params = [$batchId, $ipPrefix];
                }
            }
            
            $count = $this->db->fetch(
                "SELECT COUNT(*) as cnt FROM " . $this->db->getTable('card_key_batch_items') . " WHERE {$ipWhere}",
                $params
            );
            if ($count['cnt'] >= $batch['ip_limit_count']) {
                return ['success' => false, 'message' => '该IP已达到领取次数限制'];
            }
        }
        
        return ['success' => true];
    }
    
    /**
     * 添加到黑名单
     */
    public function addToBlacklist($batchId, $type, $value, $reason = '', $expireTime = null) {
        $data = [
            'batch_id' => $batchId,
            'type' => $type,
            'value' => $value,
            'reason' => $reason,
            'expire_time' => $expireTime,
            'create_time' => date('Y-m-d H:i:s')
        ];
        return $this->db->insert('blacklist', $data);
    }
    
    /**
     * 从黑名单移除
     */
    public function removeFromBlacklist($id) {
        return $this->db->delete('blacklist', "id = ?", [$id]);
    }
    
    /**
     * 获取黑名单列表
     */
    public function getBlacklist($batchId = null, $page = 1, $limit = 20) {
        $where = "WHERE 1=1";
        $params = [];
        
        if ($batchId !== null) {
            $where .= " AND (batch_id = ? OR batch_id IS NULL)";
            $params[] = $batchId;
        }
        
        $offset = ($page - 1) * $limit;
        $sql = "SELECT * FROM " . $this->db->getTable('blacklist') . " {$where} ORDER BY create_time DESC LIMIT ?, ?";
        $params[] = (int)$offset;
        $params[] = (int)$limit;
        
        $list = $this->db->fetchAll($sql, $params);
        
        // 获取总数
        $countResult = $this->db->fetch("SELECT COUNT(*) as total FROM " . $this->db->getTable('blacklist') . " {$where}", array_slice($params, 0, -2));
        
        return [
            'list' => $list,
            'total' => $countResult['total'],
            'page' => $page,
            'pages' => ceil($countResult['total'] / $limit)
        ];
    }
    
    /**
     * 获取可用的领取批次（前台）
     */
    public function getActiveBatches() {
        $db = $this->db;
        xgpCardMetaEnsure($db);
        $batches = $db->getTable('card_key_batches');
        $items = $db->getTable('card_key_batch_items');
        $cards = $db->getTable('card_keys');
        $where = $this->inventory(false).' AND '.$this->termCondition(null);
        return $db->fetchAll("SELECT a.*,stock.available FROM $batches a JOIN (
            SELECT i.batch_id,COUNT(*) AS available FROM $items i JOIN $cards c ON c.card_key=i.card_key
            JOIN $batches b ON b.id=i.batch_id
            WHERE i.status=0 AND $where GROUP BY i.batch_id
        ) stock ON stock.batch_id=a.id WHERE a.status=1 ORDER BY a.create_time DESC");
    }
    /**
     * UDID脱敏显示
     */
    public static function maskUdid($udid) {
        if (empty($udid) || strlen($udid) < 8) {
            return '-';
        }
        
        // 保留前4位和后5位，中间用****替换
        $len = strlen($udid);
        $prefix = substr($udid, 0, 4);
        $suffix = substr($udid, -5);
        
        // 中间部分分段显示****
        $middleLen = $len - 9; // 减去前缀4位和后缀5位
        $middle = '';
        for ($i = 0; $i < $middleLen; $i++) {
            if ($i > 0 && $i % 4 == 0) {
                $middle .= '-';
            }
            $middle .= '*';
        }
        
        return $prefix . '****' . ($middle ? '-' . $middle : '') . '-' . $suffix;
    }
    
    /**
     * 获取卡密类型名称
     */
    public static function getTypeName($type) {
        return CardKey::getTypeName($type);
    }
    
    /**
     * 获取状态名称
     */
    public static function getStatusName($status) {
        $statuses = [
            0 => '未领取',
            1 => '已领取',
            2 => '已禁用'
        ];
        return $statuses[$status] ?? '未知';
    }
    
    /**
     * 获取客户端IP
     */
    private function getClientIp() {
        $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
        return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '0.0.0.0';
    }
}
