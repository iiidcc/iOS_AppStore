<?php
// Modified from XooUooX/iOS_AppStore (Ning.Si): keep an empty normal-status list empty.
// Upstream attribution and license notices are retained; see the distribution LICENSE.

/**
 * 应用管理类：通过已配置的表前缀访问应用目录。
 */
class App {
    private $db;
    
    public function __construct() {
        $this->db = Database::getInstance();
    }
    
    /**
     * 创建应用
     */
    public function create($data) {
        // 将标准字段映射到 category 字段
        $categoryData = $this->mapToCategoryFields($data);
        $categoryData['createtime'] = time();
        $categoryData['updatetime'] = time();
        return $this->db->insert('category', $categoryData);
    }
    
    /**
     * 获取应用
     */
    public function get($id) {
        return $this->db->fetch(
            "SELECT * FROM " . $this->db->getTable('category') . " WHERE id = ?",
            [$id]
        );
    }
    
    /**
     * 更新应用
     */
    public function update($id, $data) {
        $categoryData = $this->mapToCategoryFields($data);
        // 如果 $data 中已经包含 updatetime，则使用它；否则使用当前时间戳
        if (!isset($categoryData['updatetime'])) {
            $categoryData['updatetime'] = time();
        }
        if (array_key_exists('status', $categoryData)) {
            return $this->writeManualState($id, $categoryData);
        }
        return $this->db->update('category', $categoryData, "id = ?", [$id]);
    }
    
    /**
     * 删除应用
     */
    public function delete($id) {
        return $this->writeManualState($id, null);
    }
    
    /**
     * 获取应用列表
     */
    public function getList($page = 1, $limit = 20, $type = null, $status = null, $keyword = '') {
        $where = "WHERE 1=1";
        $params = [];
        
        if ($type !== null && $type !== '') {
            $where .= " AND type = ?";
            $params[] = $type;
        }
        
        if ($status !== null && $status !== '') {
            $where .= " AND status = ?";
            $params[] = $status;
        }
        
        if (!empty($keyword)) {
            $where .= " AND (name LIKE ? OR nickname LIKE ?)";
            $params[] = "%{$keyword}%";
            $params[] = "%{$keyword}%";
        }
        
        // 获取总数
        $countResult = $this->db->fetch(
            "SELECT COUNT(*) as total FROM " . $this->db->getTable('category') . " {$where}",
            $params
        );
        $total = $countResult['total'];
        
        // 获取列表
        $offset = ($page - 1) * $limit;
        $sql = "SELECT * FROM " . $this->db->getTable('category') . " {$where} ORDER BY weigh DESC, id DESC LIMIT ?, ?";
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
     * 获取所有启用的应用（用于AppStore API）
     */
    public function getAllActive() {
        // 首先尝试获取状态为 normal 的应用
        $result = $this->db->fetchAll(
            "SELECT * FROM " . $this->db->getTable('category') . " WHERE status = 'normal' ORDER BY weigh DESC, id DESC"
        );
        
        return $result;
    }
    
    /**
     * 获取应用统计
     */
    public function getStatistics() {
        $stats = [];
        
        // 总应用数
        $result = $this->db->fetch("SELECT COUNT(*) as total FROM " . $this->db->getTable('category') . "");
        $stats['total'] = $result['total'];
        
        // 启用应用
        $result = $this->db->fetch("SELECT COUNT(*) as active FROM " . $this->db->getTable('category') . " WHERE status = 'normal'");
        $stats['active'] = $result['active'];
        
        // 禁用应用
        $result = $this->db->fetch("SELECT COUNT(*) as disabled FROM " . $this->db->getTable('category') . " WHERE status = 'hidden'");
        $stats['disabled'] = $result['disabled'];
        
        return $stats;
    }
    
    /**
     * 启用应用
     */
    public function enable($id) {
        return $this->writeManualState($id, ['status' => 'normal']);
    }
    
    /**
     * 禁用应用
     */
    public function disable($id) {
        return $this->writeManualState($id, ['status' => 'hidden']);
    }

    // Even a no-op hide of an already auto-hidden row records an explicit choice.
    private function writeManualState($id, ?array $data) {
        $pdo = $this->db->getPdo();
        $own = !$pdo->inTransaction();
        if ($own) $pdo->beginTransaction();
        try {
            $changed = $data === null
                ? $this->db->delete('category', 'id = ?', [$id])
                : $this->db->update('category', $data, 'id = ?', [$id]);
            self::clearAutoHidden($pdo, $this->db->getTable(''), [$id]);
            if ($own) $pdo->commit();
            return $changed;
        } catch (Throwable $e) {
            if ($own && $pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    /** Called after locking the catalog rows; never install or enable aggregation here. */
    public static function clearAutoHidden(PDO $pdo, string $prefix, array $ids): void {
        if (!$pdo->inTransaction() || !$ids || !preg_match('/\A[a-zA-Z0-9_]*\z/', $prefix)) {
            throw new LogicException('Invalid application state change');
        }
        $table = $prefix . 'xgp_multi_apps';
        $exists = $pdo->prepare($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            ? 'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?'
            : "SELECT 1 FROM sqlite_master WHERE type='table' AND name=?");
        $exists->execute([$table]);
        if (!$exists->fetchColumn()) return;
        $in = implode(',', array_fill(0, count($ids), '?'));
        // Retain the last approved hash so sync can detect a manually replaced URL.
        $pdo->prepare("UPDATE `$table` SET auto_hidden=0 WHERE auto_hidden=1 AND app_id IN ($in)")
            ->execute(array_values($ids));
    }
    
    /**
     * 将标准字段映射到 category 字段
     */
    private function mapToCategoryFields($data) {
        $mapping = [
            'name' => 'name',
            'nickname' => 'nickname',
            'type' => 'type',
            'image' => 'image',
            'keywords' => 'keywords',
            'description' => 'description',
            'bt1a' => 'bt1a',
            'bt1b' => 'bt1b',
            'bt2a' => 'bt2a',
            'bt2b' => 'bt2b',
            'flag' => 'flag',
            'weigh' => 'weigh',
            'status' => 'status',
            'pid' => 'pid',
            'beizhu' => 'beizhu',
            'updatetime' => 'updatetime'
        ];
        
        $result = [];
        foreach ($data as $key => $value) {
            if (isset($mapping[$key])) {
                // bt1a 字段为 TEXT 类型，无需截断
                $result[$mapping[$key]] = $value;
            }
        }
        
        return $result;
    }
    
    /**
     * 将应用转换为API格式
     */
    public static function formatForApi($app) {
        // 处理文件大小
        $size = 0;
        if (!empty($app['bt2a'])) {
            $size = is_numeric($app['bt2a']) ? intval($app['bt2a']) : 0;
        }
        
        // 处理版本日期
        $versionDate = '';
        if (!empty($app['updatetime'])) {
            $versionDate = date('Y-m-d\TH:i:sP', $app['updatetime']);
        }
        
        return [
            'name' => $app['name'] ?? '',
            'type' => $app['type'] ?? 'default',
            'version' => $app['nickname'] ?? '',
            'versionDate' => $versionDate,
            'versionDescription' => $app['keywords'] ?? '',
            'lock' => strval($app['bt2b'] ?? '0'),
            'downloadURL' => $app['bt1a'] ?? '',
            'isLanZouCloud' => strval($app['flag'] ?? '0'),
            'iconURL' => $app['image'] ?? '',
            'tintColor' => $app['bt1b'] ?? '018084',
            'size' => strval($size)
        ];
    }
}
