<?php
// +----------------------------------------------------------------------
// | 每食达 P0-3：测试单 / 测试商户 / 测试入驻申请 隔离（只排除、不改订单数据）
// |
// | 背景：2026-12-12/13 平台用真实商户（mer40 驷马冻品直供）下过 2 笔 0.01/0.02 元测试单
// |       （#547 / #990927，买家 uid=2），已写入 eb_meishida_order_profit；
// |       若不隔离，会出现在商户端账单/汇总/导出与平台分润报表、经营汇总里，商户会误认平台乱扣。
// |
// | 口径（沿用 V4 设计，V4 上线后同一配置继续生效）：
// |   - 测试单：配置 eb_meishida_commission_config.config_key='profit.test_order_ids'（JSON 数组）；
// |     缺省回落默认 [547, 990927]（与 V4 DDL 种子一致）。V4 给 order_profit 加 is_test 列后，
// |     本服务同时按 order_id 列表 + is_test=0 双重过滤（列不存在时自动跳过）。
// |   - 测试商户：config_key='test.merchant_ids'（默认 [13, 46]：每食达公测测试店B / 每食达验收测试商户，均已 is_del=1）。
// |   - 测试入驻申请：config_key='test.join_apply_ids'（默认 [26, 29]：测试766 / 测电话测试）——只从入驻待办/队列排除。
// | 纪律：本服务只读配置、只给查询加排除条件；不 UPDATE/DELETE 任何订单/商户/申请数据。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use think\facade\Db;
use think\facade\Log;

class TestDataIsolationService
{
    const CONFIG_TABLE = 'meishida_commission_config';
    const KEY_ORDER_IDS = 'profit.test_order_ids';
    const KEY_MERCHANT_IDS = 'test.merchant_ids';
    const KEY_JOIN_IDS = 'test.join_apply_ids';

    /** 与 V4 DDL 种子一致：2 笔测试单（0.01 / 0.02 元） */
    const DEFAULT_ORDER_IDS = [547, 990927];
    /** 测试商户（均 is_del=1，正常查询已排除；报表/兜底再排除一次） */
    const DEFAULT_MERCHANT_IDS = [13, 46];
    /** 测试入驻申请（测试766 / 测电话测试） */
    const DEFAULT_JOIN_IDS = [26, 29];

    private static $cache = [];

    /** 测试单订单 ID 列表（正整数、去重） */
    public static function testOrderIds(): array
    {
        if (!isset(self::$cache['orders'])) {
            self::$cache['orders'] = self::readIds(self::KEY_ORDER_IDS, self::DEFAULT_ORDER_IDS);
        }
        return self::$cache['orders'];
    }

    /** 测试商户 ID 列表 */
    public static function testMerchantIds(): array
    {
        if (!isset(self::$cache['merchants'])) {
            self::$cache['merchants'] = self::readIds(self::KEY_MERCHANT_IDS, self::DEFAULT_MERCHANT_IDS);
        }
        return self::$cache['merchants'];
    }

    /** 测试入驻申请 ID 列表 */
    public static function testJoinIds(): array
    {
        if (!isset(self::$cache['joins'])) {
            self::$cache['joins'] = self::readIds(self::KEY_JOIN_IDS, self::DEFAULT_JOIN_IDS);
        }
        return self::$cache['joins'];
    }

    public static function isTestOrderId(int $orderId): bool
    {
        return $orderId > 0 && in_array($orderId, self::testOrderIds(), true);
    }

    /**
     * 给查询加「排除测试单」条件（order_id 列表；order_profit 表额外叠加 is_test=1 排除）。
     * @param mixed  $query    ThinkPHP Query（Db::name(...) 链）
     * @param string $orderCol 订单号列名（含别名，如 'o.order_id'）
     * @param string $table    仅 order_profit 相关表传入表名以启用 is_test 列判断（可空）
     */
    public static function excludeTestOrders($query, string $orderCol = 'order_id', string $table = ''): void
    {
        $ids = self::testOrderIds();
        if ($ids) {
            $query->whereNotIn($orderCol, $ids);
        }
        if ($table !== '' && self::hasColumn($table, 'is_test')) {
            $alias = '';
            $pos = strpos($orderCol, '.');
            if ($pos !== false) {
                $alias = substr($orderCol, 0, $pos + 1);
            }
            $query->where($alias . 'is_test', 0);
        }
    }

    /** 给查询加「排除测试商户」条件 */
    public static function excludeTestMerchants($query, string $merCol = 'mer_id'): void
    {
        $ids = self::testMerchantIds();
        if ($ids) {
            $query->whereNotIn($merCol, $ids);
        }
    }

    /** 给查询加「排除测试入驻申请」条件（id 列） */
    public static function excludeTestJoinApplies($query, string $idCol = 'id'): void
    {
        $ids = self::testJoinIds();
        if ($ids) {
            $query->whereNotIn($idCol, $ids);
        }
    }

    /**
     * 读配置（JSON 数组/逗号串）；表/键不存在或值非法 → 用默认值；不抛异常、不影响主流程。
     * @param array<int> $default
     * @return array<int>
     */
    private static function readIds(string $key, array $default): array
    {
        $raw = null;
        try {
            $raw = Db::name(self::CONFIG_TABLE)->where('config_key', $key)->value('value');
        } catch (\Throwable $e) {
            $raw = null;
        }
        if ($raw === null || $raw === '') {
            return $default;
        }
        $raw = trim((string)$raw);
        $decoded = null;
        if ($raw !== '' && $raw[0] === '[') {
            $decoded = json_decode($raw, true);
        }
        if (!is_array($decoded)) {
            $decoded = preg_split('/[\s,，]+/u', trim($raw, '[]'));
        }
        $out = [];
        foreach ((array)$decoded as $v) {
            $n = (int)$v;
            if ($n > 0 && !in_array($n, $out, true)) {
                $out[] = $n;
            }
        }
        return $out ?: $default;
    }

    /** 表是否存在某列（信息模式，静态缓存；失败返回 false，不阻塞业务） */
    private static function hasColumn(string $table, string $column): bool
    {
        $k = 'col:' . $table . '.' . $column;
        if (isset(self::$cache[$k])) {
            return (bool)self::$cache[$k];
        }
        $ok = false;
        try {
            $rows = Db::query("SHOW COLUMNS FROM `eb_" . str_replace('`', '', $table) . "` LIKE '" . str_replace("'", '', $column) . "'");
            $ok = !empty($rows);
        } catch (\Throwable $e) {
            $ok = false;
        }
        self::$cache[$k] = $ok;
        return $ok;
    }

    /** 清空进程内缓存（仅测试/长驻进程用） */
    public static function resetCache(): void
    {
        self::$cache = [];
    }
}
