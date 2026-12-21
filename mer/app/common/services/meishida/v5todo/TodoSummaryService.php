<?php
// +----------------------------------------------------------------------
// | V5.15 · 待办汇总服务（未部署）
// |
// | 对外：summary($scope, $merId) → [{key,title,count,path,severity,updated_at,...}]
// |       listTotal($scope, $key, $merId) → 点进去的列表接口 total
// |       parity($scope, $merId) → 逐项对照（演练/自检用，不对外暴露路由）
// |
// | 设计要点：
// |   1) 每个指标单独 try/catch：单类失败 count=null + degraded=true，其余照常返回；
// |      不把 null 渲染成 0，避免「首页 12 点进去 0」的静默错误。
// |   2) count 与 list 走注册表两条 SQL，聚合方式不同（COUNT(*) vs COUNT(DISTINCT 主键)），
// |      演练断言相等，等于用测试证明口径一致。
// |   3) 不缓存。待办是红点数据，缓存会让「处理完还亮着」；量级 < 20 条 SQL/次。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\v5todo;

class TodoSummaryService
{
    private DbExecutor $db;
    private TodoConfig $cfg;
    private TodoMetricRegistry $registry;

    public function __construct(DbExecutor $db, ?TodoConfig $cfg = null, ?TodoMetricRegistry $registry = null)
    {
        $this->db = $db;
        $this->cfg = $cfg ?: TodoConfig::defaults();
        $this->registry = $registry ?: new TodoMetricRegistry();
    }

    /**
     * 统一待办汇总（契约：data 直接是数组）
     * @return array<int,array<string,mixed>>
     */
    public function summary(string $scope, int $merId = 0): array
    {
        $items = $this->registry->items($scope, $this->cfg, $merId);
        $out = [];
        foreach ($items as $it) {
            $count = null;
            $degraded = false;
            $error = '';
            try {
                $row = $this->db->one($it['count_sql'], $it['bind']);
                $count = (int)($row['c'] ?? 0);
            } catch (\Throwable $e) {
                $degraded = true;
                $error = 'count_failed';
            }
            $updatedAt = (string)$it['updated_at'];
            if (!$degraded && $it['updated_sql'] !== '') {
                try {
                    $u = $this->db->one($it['updated_sql'], $it['bind']);
                    if (!empty($u['t'])) {
                        $updatedAt = $this->normalizeTime((string)$u['t']);
                    }
                } catch (\Throwable $e) {
                    // 时间取不到不影响计数，沿用当前时间
                }
            }
            $out[] = [
                'key' => $it['key'],
                'title' => $it['title'],
                'count' => $count,
                'path' => $it['path'],
                'severity' => $it['severity'],
                'updated_at' => $updatedAt,
                'unit' => $it['unit'],
                'list_api' => $it['list_api'],
                'count_basis' => $it['count_basis'],
                'degraded' => $degraded,
                'error' => $error,
            ];
        }
        return $out;
    }

    /**
     * 列表接口 total（与 summary 分开实现，供自检/演练对照）
     */
    public function listTotal(string $scope, string $key, int $merId = 0): int
    {
        foreach ($this->registry->items($scope, $this->cfg, $merId) as $it) {
            if ($it['key'] === $key) {
                $row = $this->db->one($it['list_sql'], $it['bind']);
                return (int)($row['c'] ?? 0);
            }
        }
        throw new \InvalidArgumentException('unknown todo key: ' . $key);
    }

    /**
     * 逐项对照：返回 [{key,title,summary,list,total_equal}]
     */
    public function parity(string $scope, int $merId = 0): array
    {
        $rows = [];
        foreach ($this->summary($scope, $merId) as $item) {
            $list = $this->listTotal($scope, $item['key'], $merId);
            $sum = $item['count'];
            $rows[] = [
                'key' => $item['key'],
                'title' => $item['title'],
                'summary' => $sum,
                'list' => $list,
                'total_equal' => is_int($sum) && $sum === $list,
            ];
        }
        return $rows;
    }

    private function normalizeTime(string $t): string
    {
        $t = trim($t);
        if ($t === '') {
            return date('Y-m-d H:i:s');
        }
        // 有些表返回 int 时间戳（售后 create_time）
        if (ctype_digit($t) && strlen($t) >= 9) {
            return date('Y-m-d H:i:s', (int)$t);
        }
        return $t;
    }
}
