<?php
// Modified from XooUooX/iOS_AppStore (Ning.Si): label checkout cards with a custom term.
/**
 * 卡密管理类
 */
class CardKey {
    private $db;
    
    // 卡密类型
    const TYPE_MONTH = 1;    // 月卡
    const TYPE_SEASON = 2; // 季卡
    const TYPE_YEAR = 3;   // 年卡
    const TYPE_FOREVER = 4; // 永久
    const TYPE_CUSTOM = 5;  // 保留旧卡和手动选择的自定义类型
    const TYPE_DAY = 6;
    const TYPE_WEEK = 7;

    public static function typeOptions(): array {
        return [
            self::TYPE_DAY => '天卡', self::TYPE_WEEK => '周卡',
            self::TYPE_MONTH => '月卡', self::TYPE_SEASON => '季卡',
            self::TYPE_YEAR => '年卡', self::TYPE_FOREVER => '永久',
            self::TYPE_CUSTOM => '自定义',
        ];
    }

    // 仅在按套餐新发卡时推断类型，读取历史卡密时始终以入库的类型为准。
    public static function typeForPlanDays(int $days): int {
        return match ($days) {
            0 => self::TYPE_FOREVER, 7 => self::TYPE_WEEK, 30 => self::TYPE_MONTH,
            90 => self::TYPE_SEASON, 365 => self::TYPE_YEAR,
            default => self::TYPE_DAY,
        };
    }

    // 库存生成、编辑与领取活动共用。不能依靠前端只读属性保证周卡时长。
    public static function term($type, $days): array {
        if ((!is_int($type) && !is_string($type)) || !isset(self::typeOptions()[$type])) {
            throw new InvalidArgumentException('请选择有效的卡密类型。');
        }
        $type = (int)$type;
        if ($type === self::TYPE_WEEK) {
            $days = 7;
        } elseif ($type === self::TYPE_FOREVER) {
            $days = 36500;
        } elseif ((!is_int($days) && !is_string($days)) ||
            !preg_match('/\A[1-9][0-9]{0,4}\z/', (string)$days) || (int)$days > 36500) {
            throw new InvalidArgumentException('有效期须为 1–36500 的整数。');
        }
        return ['card_type'=>$type, 'expire_days'=>(int)$days];
    }
    
    // 卡密状态
    const STATUS_UNUSED = 0;   // 未使用
    const STATUS_USED = 1;     // 已使用
    const STATUS_DISABLED = 2; // 已禁用
    
    public function __construct() {
        $this->db = Database::getInstance();
    }
    
    /**
     * 生成随机卡密
     */
    public function generateKey($length = null, $prefix = '') {
        $length = $length ?: (defined('CARD_KEY_LENGTH') ? CARD_KEY_LENGTH : 16);
        $chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
        $key = '';
        for ($i = 0; $i < $length; $i++) {
            $key .= $chars[mt_rand(0, strlen($chars) - 1)];
        }
        // 优先使用传入的前缀，否则使用默认前缀
        $finalPrefix = !empty($prefix) ? $prefix : (defined('CARD_KEY_PREFIX') ? CARD_KEY_PREFIX : '');
        return $finalPrefix . $key;
    }
    
    /**
     * 批量生成卡密
     */
    public function batchGenerate($count, $type = 1, $expireDays = 30, $remark = '', $prefix = '', int $groupId = 0) {
        $keys = [];
        $success = 0;
        $failed = 0;
        
        // 强制前缀为大写
        $prefix = strtoupper($prefix);
        
        $term = self::term($type, $expireDays);
        
        $this->db->beginTransaction();
        
        try {
            for ($i = 0; $i < $count; $i++) {
                $cardKey = $this->generateKey(defined('CARD_KEY_LENGTH') ? CARD_KEY_LENGTH : 16, $prefix);
                
                // 确保卡密唯一
                while ($this->exists($cardKey)) {
                    $cardKey = $this->generateKey(defined('CARD_KEY_LENGTH') ? CARD_KEY_LENGTH : 16, $prefix);
                }
                
                $data = [
                    'card_key' => $cardKey,
                    'card_type' => $term['card_type'],
                    'expire_days' => $term['expire_days'],
                    'status' => self::STATUS_UNUSED,
                    'remark' => $remark,
                    'create_time' => date('Y-m-d H:i:s')
                ];
                
                try {
                    $this->db->insert('card_keys', $data);
                    $keys[] = $cardKey;
                    $success++;
                } catch (Exception $e) {
                    $failed++;
                }
            }
            
            if ($groupId !== 0) {
                require_once __DIR__ . '/xgp-card-meta.php';
                xgpCardAssignGenerated($this->db, $groupId, $keys);
            }
            $this->db->commit();
            
            return [
                'success' => true,
                'generated' => $success,
                'failed' => $failed,
                'keys' => $keys
            ];
        } catch (Throwable $e) {
            if ($this->db->getPdo()->inTransaction()) $this->db->rollback();
            return [
                'success' => false,
                'message' => $e->getMessage()
            ];
        }
    }
    
    /**
     * 检查卡密是否存在
     */
    public function exists($cardKey) {
        $result = $this->db->fetch(
            "SELECT id FROM " . $this->db->getTable('card_keys') . " WHERE card_key = ?",
            [$cardKey]
        );
        return !empty($result);
    }
    
    /**
     * 获取卡密信息
     */
    public function get($cardKey) {
        return $this->db->fetch(
            "SELECT * FROM " . $this->db->getTable('card_keys') . " WHERE card_key = ?",
            [$cardKey]
        );
    }
    
    /**
     * 获取卡密列表
     */
    public function getList($page = 1, $limit = 20, $status = null, $keyword = '') {
        $where = "WHERE 1=1";
        $params = [];
        
        if ($status !== null && $status !== '') {
            $where .= " AND status = ?";
            $params[] = $status;
        }
        
        if (!empty($keyword)) {
            $where .= " AND (card_key LIKE ? OR remark LIKE ? OR bind_device_id LIKE ?)";
            $params[] = "%{$keyword}%";
            $params[] = "%{$keyword}%";
            $params[] = "%{$keyword}%";
        }
        
        // 获取总数
        $countResult = $this->db->fetch(
            "SELECT COUNT(*) as total FROM " . $this->db->getTable('card_keys') . " {$where}",
            $params
        );
        $total = $countResult['total'];
        
        // 获取列表
        $offset = ($page - 1) * $limit;
        $sql = "SELECT * FROM " . $this->db->getTable('card_keys') . " {$where} ORDER BY create_time DESC LIMIT ?, ?";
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
    
    /**
     * 激活卡密
     */
    public function activate($cardKey, $deviceId, ?string $reportedUdid = null) {
        require_once __DIR__ . '/xgp-monitor.php';
        require_once __DIR__ . '/xgp-card-meta.php';
        $observed = $reportedUdid ?: $deviceId;
        if (xgpMonitorBlocked($this->db, $observed)) {
            return ['success'=>false, 'code'=>403, 'message'=>'设备暂不可用，请联系站长'];
        }
        $pdo = $this->db->getPdo();
        if ($pdo->inTransaction()) return ['success'=>false, 'code'=>500, 'message'=>'请稍后重试'];
        try {
            $pdo->beginTransaction();
            $result = $this->activateCard($cardKey, $deviceId, $reportedUdid);
            if ($result['success']) $pdo->commit();
            else $pdo->rollBack();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            return ['success'=>false, 'code'=>500, 'message'=>'激活失败，请稍后重试'];
        }
        // Monitoring has its own transaction. Only record the result after releasing the card.
        if (!$result['success'] && in_array($result['code'] ?? 0, [400,403,404], true)) {
            xgpMonitorEvent($this->db, $observed, '激活失败');
        }
        return $result;
    }

    private function activateCard($cardKey, $deviceId, ?string $reportedUdid) {
        $sqlite = xgpCardMetaSqlite($this->db);
        $lock = $sqlite ? '' : ' FOR UPDATE';
        $cards = $this->db->getTable('card_keys');
        $card = $this->db->fetch("SELECT * FROM $cards WHERE card_key=?$lock", [$cardKey]);
        
        if (!$card) {
            return ['success' => false, 'code' => 404, 'message' => '卡密不存在'];
        }
        
        $status = (int)$card['status'];
        if (!in_array($status, [self::STATUS_UNUSED, self::STATUS_USED], true)) {
            return ['success' => false, 'code' => 403, 'message' => '卡密已被禁用'];
        }

        // The same card lock serializes activation, assignment and claim. Never create tables here.
        $cardKey = $card['card_key'];
        if (xgpCardMetaTableExists($this->db, 'card_key_batch_items')) {
            $items = $this->db->getTable('card_key_batch_items');
            if ($this->db->fetch("SELECT 1 FROM $items WHERE card_key=? AND status=0 LIMIT 1$lock", [$cardKey])) {
                return ['success'=>false, 'code'=>403, 'message'=>'请先在活动页面领取卡密'];
            }
        }
        $bound = (string)($card['bind_device_id'] ?? '');
        $reserved = $status === self::STATUS_UNUSED ? $bound : '';
        if (xgpCardMetaTableExists($this->db, 'xgp_card_claims')) {
            $claims = $this->db->getTable('xgp_card_claims');
            $claim = $this->db->fetch("SELECT card_hash,buyer,device_id FROM $claims WHERE card_id=?$lock", [$card['id']]);
            // Numeric IDs can be reused. Legacy, unverified collection logs are not reservations.
            if (isset($claim['buyer']) && hash_equals((string)$claim['card_hash'], hash('sha256', $cardKey))) {
                $claimed = (string)$claim['device_id'];
                if ($claimed === '' || ($reserved !== '' && strcasecmp($claimed, $reserved) !== 0)) {
                    return ['success'=>false, 'code'=>403, 'message'=>'请核对领取卡密时使用的 UDID'];
                }
                $reserved = $claimed;
            }
        }
        // A manual delivery identifies an owner, not a pre-bound device. Match
        // the live key as well as the row ID; never expose the delivery address.
        $grant=null;
        if (xgpCardMetaTableExists($this->db, 'xgp_card_grants')) {
            $grants=$this->db->getTable('xgp_card_grants');
            $grant=$this->db->fetch("SELECT plan_name FROM $grants WHERE card_id=? AND card_hash=?$lock",
                [$card['id'],hash('sha256',$cardKey)]);
        }
        // Some feed clients send an opaque device_id in addition to the actual UDID.
        // For a reserved card every supplied UDID must agree; bind to the UDID, not an alias.
        if (xgpMonitorValidUdid($reportedUdid) && !xgpMonitorValidUdid($deviceId)
            && ($grant || $reserved !== '' || ($status === self::STATUS_USED && xgpMonitorValidUdid($bound)))) {
            $deviceId = $reportedUdid;
        }
        if ($grant && (!xgpMonitorValidUdid($deviceId) ||
            (xgpMonitorValidUdid($reportedUdid) && strcasecmp($reportedUdid,$deviceId)!==0))) {
            return ['success'=>false, 'code'=>403, 'message'=>'请核对当前设备的 UDID'];
        }
        if ($reserved !== '') {
            if (strcasecmp($reserved, $deviceId) !== 0 ||
                (xgpMonitorValidUdid($reportedUdid) && strcasecmp($reserved, $reportedUdid) !== 0)) {
                return ['success'=>false, 'code'=>403, 'message'=>'请使用领取或预留卡密时的 UDID'];
            }
        }
        if ($status === self::STATUS_USED && ($bound === '' || strcasecmp($bound, $deviceId) !== 0)) {
            return ['success' => false, 'code' => 400, 'message' => '卡密已被其他设备使用'];
        }

        $devices = $this->db->getTable('devices');
        $collation = $sqlite ? ' COLLATE NOCASE' : '';
        $device = $this->db->fetch("SELECT * FROM $devices WHERE device_id=?$collation LIMIT 1$lock", [$deviceId]);
        if ($device) $deviceId = $device['device_id'];
        if ($status === self::STATUS_USED) {
            $result=$this->reactivateDevice($card, $device);
            if ($grant && $result['success']) $result['data']['grant_name']=$grant['plan_name'];
            return $result;
        }

        // 计算到期时间 - 永久卡设为2099-12-31
        $now = time();
        $stamp = date('Y-m-d H:i:s', $now);
        if ($card['card_type'] == self::TYPE_FOREVER) {
            $expireTime = '2099-12-31 23:59:59';
        } else {
            $days = (int)$card['expire_days'];
            $expireTime = date('Y-m-d H:i:s', strtotime('+' . ($days > 0 ? $days : 30) . ' days', $now));
        }
        $activation = ['status'=>self::STATUS_USED, 'use_time'=>$stamp, 'bind_device_id'=>$deviceId];
        if (array_key_exists('expire_time', $card)) $activation['expire_time'] = $expireTime;
        if ($this->db->update('card_keys', $activation, 'id=? AND status=0', [$card['id']]) !== 1) {
            return ['success'=>false, 'code'=>409, 'message'=>'卡密状态已变化，请重试'];
        }
        $data = [
            'card_key'=>$cardKey, 'bind_time'=>$stamp, 'expire_time'=>$expireTime, 'status'=>1,
            'last_active_time'=>$stamp, 'active_count'=>1, 'ip_address'=>$this->getClientIp()
        ];
        if ($device) $this->db->update('devices', $data, 'device_id=?', [$deviceId]);
        else $this->db->insert('devices', ['device_id'=>$deviceId] + $data);

        return [
            'success'=>true, 'code'=>200, 'message'=>'激活成功',
            'data'=>['expire_time'=>$expireTime, 'expire_days'=>$card['expire_days'], 'device_id'=>$deviceId]
                + ($grant ? ['grant_name'=>$grant['plan_name']] : [])
        ];
    }
    
    /**
     * 重新激活同一设备
     */
    private function reactivateDevice($card, $deviceInfo) {
        if (!$deviceInfo) {
            return ['success' => false, 'code' => 404, 'message' => '设备信息不存在'];
        }
        $deviceId = $deviceInfo['device_id'];
        if (strcasecmp((string)$deviceInfo['card_key'], $card['card_key']) !== 0) {
            return ['success'=>false, 'code'=>403, 'message'=>'此卡密已不是当前设备绑定的卡密'];
        }
        if ((int)$deviceInfo['status'] === 0) {
            return ['success'=>false, 'code'=>403, 'message'=>'设备已被禁用'];
        }
        // Older web activations stored the effective expiry only on this device.
        if ((int)$deviceInfo['status'] !== 1 || strtotime((string)$deviceInfo['expire_time']) <= time()) {
            return ['success' => false, 'code' => 403, 'message' => '卡密已过期，请重新购买'];
        }
        
        // 更新设备信息
        $this->db->update('devices', [
            'last_active_time' => date('Y-m-d H:i:s'),
            'active_count' => $deviceInfo['active_count'] + 1,
            'ip_address' => $this->getClientIp()
        ], 'device_id=? AND card_key=?', [$deviceId, $deviceInfo['card_key']]);
        
        return [
            'success' => true,
            'code' => 200,
            'message' => '重新激活成功',
            'data' => [
                'expire_time' => $deviceInfo['expire_time'],
                'expire_days' => $card['expire_days'],
                'device_id' => $deviceId
            ]
        ];
    }
    
    /**
     * 禁用卡密
     */
    public function disable($cardKey) {
        return $this->db->update('card_keys', [
            'status' => self::STATUS_DISABLED
        ], "card_key = ?", [$cardKey]);
    }
    
    /**
     * 删除卡密
     */
    public function delete($cardKey) {
        return $this->db->delete('card_keys', "card_key = ?", [$cardKey]);
    }
    
    /**
     * 获取卡密类型名称
     */
    public static function getTypeName($type) {
        return self::typeOptions()[$type] ?? '未知';
    }
    
    /**
     * 获取卡密状态名称
     */
    public static function getStatusName($status) {
        $statuses = [
            self::STATUS_UNUSED => '未使用',
            self::STATUS_USED => '已使用',
            self::STATUS_DISABLED => '已禁用'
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
