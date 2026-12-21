<?php
// +----------------------------------------------------------------------
// | 每食达 V5.16 · 全局搜索 · 查询仓库
// | 设计：每个类型 = 若干「分支 SQL」，每条 SQL 都能单独 EXPLAIN、单独走索引；
// |       分支按优先级顺序执行，按主键去重，命中 limit 即停。
// |       任何一条分支异常只丢这一条，搜索接口不 500。
// | 安全：全部使用绑定参数；LIKE 已转义 % _ \；mer_id 作用域由调用方显式传入。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\facade\Db;

class SearchRepository
{
    /** @var string 表前缀（生产 eb_） */
    protected $prefix;

    /** @var array information_schema 列探测缓存 */
    protected static $colCache = [];

    public function __construct($prefix = null)
    {
        if ($prefix === null) {
            $prefix = function_exists('config') ? (string)config('database.connections.mysql.prefix', 'eb_') : 'eb_';
        }
        $this->prefix = $prefix === '' ? '' : rtrim((string)$prefix, '_') . '_';
    }

    public function table(string $name): string
    {
        return $this->prefix . $name;
    }

    /**
     * 某类型的全部分支 SQL。
     *
     * @param array $f SearchRecognizer::filters() 的产物
     * @return array<int,array{label:string,sql:string,bind:array}>
     */
    public function branches(string $type, array $f): array
    {
        $limit = (int)$f['limit'];
        switch ($type) {
            case 'orders':
                return $this->orderBranches($f, $limit);
            case 'products':
                return $this->productBranches($f, $limit);
            case 'merchants':
                return $this->merchantBranches($f, $limit);
            case 'buyers':
                return $this->buyerBranches($f, $limit);
            case 'batches':
                return $this->batchBranches($f, $limit);
            case 'applies':
                return $this->applyBranches($f, $limit);
        }
        return [];
    }

    /** 执行某类型：多分支合并 + 主键去重 + 截断 */
    public function searchType(string $type, array $f): array
    {
        $idKey = $this->idKey($type);
        $out = [];
        $seen = [];
        foreach ($this->branches($type, $f) as $branch) {
            foreach ($this->fetch($branch['sql'], $branch['bind']) as $row) {
                $id = $row[$idKey] ?? null;
                if ($id === null || isset($seen[(string)$id])) {
                    continue;
                }
                $seen[(string)$id] = true;
                $out[] = $row;
                if (count($out) >= (int)$f['limit']) {
                    return $out;
                }
            }
        }
        return $out;
    }

    /** 单条 SQL 执行；失败返回空数组（不抛出，搜索降级为少一条） */
    public function fetch(string $sql, array $bind = []): array
    {
        try {
            $rows = Db::query($sql, $bind);
            return is_array($rows) ? $rows : [];
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** 主键字段名（去重用） */
    public function idKey(string $type): string
    {
        $map = [
            'orders'    => 'order_id',
            'products'  => 'product_id',
            'merchants' => 'mer_id',
            'buyers'    => 'uid',
            'batches'   => 'batch_id',
            'applies'   => 'id',
        ];
        return $map[$type] ?? 'id';
    }

    /**
     * 把绑定参数内联进 SQL，仅用于人工/演练跑 EXPLAIN。
     * 生产代码不要用它执行查询（会绕过绑定参数）。
     */
    public function toExplainSql(string $sql, array $bind = []): string
    {
        $i = 0;
        $out = preg_replace_callback('/\?/', function () use (&$i, $bind) {
            $v = $bind[$i] ?? null;
            $i++;
            if (is_int($v) || is_float($v)) {
                return (string)$v;
            }
            if ($v === null) {
                return 'NULL';
            }
            return "'" . str_replace(['\\', "'"], ['\\\\', "\\'"], (string)$v) . "'";
        }, $sql);
        return $out === null ? $sql : $out;
    }

    // ------------------------------------------------------------------
    // 各类型分支
    // ------------------------------------------------------------------

    protected function orderBranches(array $f, int $limit): array
    {
        $t = $this->table('store_order');
        $cols = 'order_id, order_sn, pay_price, status, paid, mer_id, create_time';
        $scope = $f['mer_id'] > 0 ? ' AND mer_id = ?' : '';
        $sb = $f['mer_id'] > 0 ? [(int)$f['mer_id']] : [];
        $b = [];

        // 纯数字：ID 精确（订单 id 是 int unsigned，10 位以内才可能是本表主键）
        if ($f['digits'] && $f['len'] <= 10) {
            $b[] = $this->branch('orders.order_id', $cols, $t, 'order_id = ?' . $scope,
                array_merge([(int)$f['q']], $sb), 'create_time DESC', $limit);
        }
        // 单号：精确 + 前缀（前缀走 idx_search_order_sn）
        if (in_array($f['mode'], ['id_or_sn', 'sn'], true)) {
            $b[] = $this->branch('orders.order_sn_eq', $cols, $t, 'order_sn = ?' . $scope,
                array_merge([$f['q']], $sb), 'create_time DESC', $limit);
            $b[] = $this->branch('orders.order_sn_prefix', $cols, $t, 'order_sn LIKE ?' . $scope,
                array_merge([$f['like']], $sb), 'create_time DESC', $limit);
        }
        // 名称类：订单表没有名称可搜 -> 0 条（契约 §3 已声明）
        return $b;
    }

    protected function productBranches(array $f, int $limit): array
    {
        $t = $this->table('store_product');
        $cols = 'product_id, store_name, price, status, is_show, mer_id, bar_code';
        $base = 'is_del = 0';
        $scope = $f['mer_id'] > 0 ? ' AND mer_id = ?' : '';
        $sb = $f['mer_id'] > 0 ? [(int)$f['mer_id']] : [];
        $b = [];

        if ($f['digits'] && $f['len'] <= 10) {
            $b[] = $this->branch('products.product_id', $cols, $t, $base . ' AND product_id = ?' . $scope,
                array_merge([(int)$f['q']], $sb), 'create_time DESC', $limit);
        }
        if ($f['digits']) {
            $b[] = $this->branch('products.bar_code_eq', $cols, $t, $base . ' AND bar_code = ?' . $scope,
                array_merge([$f['q']], $sb), 'create_time DESC', $limit);
            $b[] = $this->branch('products.bar_code_prefix', $cols, $t, $base . ' AND bar_code LIKE ?' . $scope,
                array_merge([$f['like']], $sb), 'create_time DESC', $limit);
        }
        if ($f['mode'] === 'name') {
            $b[] = $this->branch('products.store_name_prefix', $cols, $t, $base . ' AND store_name LIKE ?' . $scope,
                array_merge([$f['like']], $sb), 'create_time DESC', $limit);
            if ($f['midword']) {
                $b[] = $this->branch('products.store_name_midword', $cols, $t, $base . ' AND store_name LIKE ?' . $scope,
                    array_merge([$this->midLike($f)], $sb), 'create_time DESC', $limit);
            }
        }
        return $b;
    }

    protected function merchantBranches(array $f, int $limit): array
    {
        $t = $this->table('merchant');
        $cols = 'mer_id, mer_name, status, create_time, mer_phone';
        $base = 'is_del = 0';
        $b = [];

        if ($f['digits'] && $f['len'] <= 10) {
            $b[] = $this->branch('merchants.mer_id', $cols, $t, $base . ' AND mer_id = ?',
                [(int)$f['q']], 'mer_id DESC', $limit);
        }
        if ($f['tail_ok'] && $f['len'] === 4) {
            $b[] = $this->tailBranch('merchants.mer_phone_tail', $cols, $t, 'merchant', 'mer_phone',
                $base, $f['q'], $limit);
        }
        if ($f['mode'] === 'name') {
            $b[] = $this->branch('merchants.mer_name_prefix', $cols, $t, $base . ' AND mer_name LIKE ?',
                [$f['like']], 'mer_id DESC', $limit);
        }
        return $b;
    }

    protected function buyerBranches(array $f, int $limit): array
    {
        $t = $this->table('user');
        $cols = 'uid, nickname, phone, create_time, status';
        $b = [];

        if ($f['digits'] && $f['len'] <= 10) {
            $b[] = $this->branch('buyers.uid', $cols, $t, 'uid = ?',
                [(int)$f['q']], 'uid DESC', $limit);
        }
        // 4 位尾号：只有调用方显式点了「买家」才允许（契约 §3 硬规则）
        if ($f['tail_ok'] && $f['len'] === 4) {
            $b[] = $this->tailBranch('buyers.phone_tail', $cols, $t, 'user', 'phone',
                '1 = 1', $f['q'], $limit);
        }
        if ($f['mode'] === 'name') {
            $b[] = $this->branch('buyers.nickname_prefix', $cols, $t, 'nickname LIKE ?',
                [$f['like']], 'uid DESC', $limit);
        }
        return $b;
    }

    protected function batchBranches(array $f, int $limit): array
    {
        $t = $this->table('msd_logistics_batch');
        $cols = 'batch_id, batch_no, delivery_date, session, station_name, status, order_count';
        $b = [];

        if ($f['digits'] && $f['len'] <= 19) {
            $b[] = $this->branch('batches.batch_id', $cols, $t, 'batch_id = ?',
                [(int)$f['q']], 'batch_id DESC', $limit);
        }
        if (in_array($f['mode'], ['id_or_sn', 'sn'], true)) {
            $b[] = $this->branch('batches.batch_no_eq', $cols, $t, 'batch_no = ?',
                [$f['q']], 'batch_id DESC', $limit);
            $b[] = $this->branch('batches.batch_no_prefix', $cols, $t, 'batch_no LIKE ?',
                [$f['like']], 'batch_id DESC', $limit);
        }
        if ($f['mode'] === 'name') {
            $b[] = $this->branch('batches.station_name_prefix', $cols, $t, 'station_name LIKE ?',
                [$f['like']], 'batch_id DESC', $limit);
        }
        return $b;
    }

    protected function applyBranches(array $f, int $limit): array
    {
        $t = $this->table('meishida_beta_apply');
        $cols = 'id, mer_name, contact_name, phone, status, apply_stage, create_time';
        $base = 'is_del = 0';
        $b = [];

        if ($f['digits'] && $f['len'] <= 10) {
            $b[] = $this->branch('applies.id', $cols, $t, $base . ' AND id = ?',
                [(int)$f['q']], 'id DESC', $limit);
        }
        if ($f['mode'] === 'name') {
            $b[] = $this->branch('applies.mer_name_prefix', $cols, $t, $base . ' AND mer_name LIKE ?',
                [$f['like']], 'id DESC', $limit);
        }
        return $b;
    }

    // ------------------------------------------------------------------
    // 内部工具
    // ------------------------------------------------------------------

    /**
     * 手机尾号分支：优先用生成列 + 索引；DDL 未上线时降级 RIGHT()（会全表扫，仅过渡期）。
     */
    protected function tailBranch(string $label, string $cols, string $table, string $plainTable, string $phoneColumn, string $where, string $q, int $limit): array
    {
        $tailColumn = $phoneColumn . '_tail';
        if ($this->hasColumn($plainTable, $tailColumn)) {
            return $this->branch($label, $cols, $table, $where . ' AND ' . $tailColumn . ' = ?',
                [$q], 'create_time DESC', $limit);
        }
        // 过渡期降级：等值匹配尾号但无法走索引（EXPLAIN type=ALL），DDL 上线后自动切换
        return $this->branch($label . '_fallback', $cols, $table, $where . ' AND RIGHT(' . $phoneColumn . ', 4) = ?',
            [$q], 'create_time DESC', $limit);
    }

    protected function branch(string $label, string $cols, string $table, string $where, array $bind, string $orderBy, int $limit): array
    {
        $sql = 'SELECT ' . $cols . ' FROM `' . $table . '` WHERE ' . $where;
        if ($orderBy !== '') {
            $sql .= ' ORDER BY ' . $orderBy;
        }
        $sql .= ' LIMIT ' . max(1, $limit);
        return ['label' => $label, 'sql' => $sql, 'bind' => $bind];
    }

    /** %q% 参数（仅在 MSD_SEARCH_MIDWORD=1 时使用；无法走索引） */
    protected function midLike(array $f): string
    {
        $escaped = substr((string)$f['like'], 0, -1);
        return '%' . $escaped . '%';
    }

    /** 探测生成列是否存在（information_schema；进程内缓存） */
    protected function hasColumn(string $plainTable, string $column): bool
    {
        $key = $plainTable . '.' . $column;
        if (array_key_exists($key, self::$colCache)) {
            return self::$colCache[$key];
        }
        try {
            $rows = Db::query(
                'SELECT 1 AS ok FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1',
                [$this->table($plainTable), $column]
            );
            return self::$colCache[$key] = !empty($rows);
        } catch (\Throwable $e) {
            return self::$colCache[$key] = false;
        }
    }
}
