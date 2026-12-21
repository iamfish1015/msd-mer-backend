<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 履约域（D 域）公共辅助（W2-be-fulfill · 2026-12-18）
// +----------------------------------------------------------------------
// | 为什么单独一个文件：10 个接口共用同一批口径（状态文案/班次文案/剩余时长文案/
// | 降级声明/int-or-null），集中一处避免 10 份复制漂移。
// | 纪律（与 V6Support 一致）：
// |   1) 缺数据一律 null + degraded[]，禁止 0 兜底（0 只能是真实统计值）；
// |   2) 时区 Asia/Shanghai，剩余时长复用 LogisticsSupport（已上线唯一口径），不另算；
// |   3) PII（手机号/姓名）只走 V6Support 的脱敏口径。
// +----------------------------------------------------------------------

namespace app\common\services\v6;

class V6FulfillHelper
{
    const TZ = 'Asia/Shanghai';

    /** 订单履约状态（eb_store_order.logistics_status）→ 中文 */
    const ORDER_STATUS_TEXT = [
        'wait_print' => '待打单',
        'printed' => '已打单',
        'received' => '冷库已收货',
        'sorted' => '已分拣',
        'handed' => '已交配送',
        'delivering' => '配送中',
        'delivered' => '已送达',
        'signed' => '已签收',
        'completed' => '已完成',
        'exception' => '异常',
        '' => '未进入履约',
    ];

    /** 配送批次状态（eb_msd_logistics_batch.status）→ 中文 */
    const BATCH_STATUS_TEXT = [
        'draft' => '待集货',
        'sorting' => '分拣中',
        'assembled' => '已集货（待交接）',
        'handed' => '已交接（已发车）',
        'delivering' => '配送中',
        'delivered' => '已送达',
        'done' => '已完成',
        'exception' => '异常',
        'void' => '已作废',
    ];

    const SESSION_TEXT = ['morning' => '早班', 'noon' => '午班'];

    /** 配送员/操作员状态（eb_msd_logistics_operator.status）→ 中文 */
    const COURIER_STATUS_TEXT = [1 => '在岗', 0 => '停用'];

    /** 履约角色 → 中文（eb_msd_logistics_operator.role） */
    const OPERATOR_ROLE_TEXT = ['warehouse' => '仓管', 'courier' => '配送员', 'platform' => '平台'];

    /** 区域类型（eb_delivery_station.range_type）→ 中文 */
    const RANGE_TYPE_TEXT = [1 => '圆形半径', 2 => '多边形围栏', 3 => '多区域'];

    /** 区域运费计费方式（eb_meishida_region_fee.fee_type）→ 中文 */
    const FEE_TYPE_TEXT = ['ratio' => '按比例', 'fixed_piece' => '按件固定', 'fixed_order' => '按单固定'];

    /** 运费承担方 → 中文 */
    const BEARER_TEXT = ['platform' => '平台承担', 'merchant' => '商户承担'];

    /**
     * 订单列表 Tab 口径（老板任务书 6 个 Tab）
     * 说明：exception 不按 logistics_status 过滤，而是「未结案异常单涉及的订单」
     *       （与已上线 LogisticsOrderService 的 status=exception 口径一致）。
     */
    const TABS = [
        'all' => ['label' => '全部', 'status' => []],
        'pending_accept' => ['label' => '待接单', 'status' => ['wait_print']],
        'accepted' => ['label' => '已接单', 'status' => ['printed']],
        'wait_outbound' => ['label' => '待出库', 'status' => ['received', 'sorted']],
        'delivering' => ['label' => '配送中', 'status' => ['handed', 'delivering']],
        'delivered' => ['label' => '已送达', 'status' => ['delivered', 'signed', 'completed']],
        'exception' => ['label' => '异常', 'status' => []],
    ];

    /** 剩余时长分布桶（左闭右开；overdue = left_seconds < 0） */
    const REMAINING_BUCKETS = [
        ['key' => 'overdue', 'label' => '已超时', 'min' => null, 'max' => 0],
        ['key' => '0_1h', 'label' => '0–1 小时', 'min' => 0, 'max' => 3600],
        ['key' => '1_3h', 'label' => '1–3 小时', 'min' => 3600, 'max' => 10800],
        ['key' => '3_6h', 'label' => '3–6 小时', 'min' => 10800, 'max' => 21600],
        ['key' => 'over_6h', 'label' => '6 小时以上', 'min' => 21600, 'max' => null],
    ];

    // ==================================================================
    // 文案
    // ==================================================================

    public static function orderStatusText(string $status): string
    {
        return self::ORDER_STATUS_TEXT[$status] ?? $status;
    }

    public static function batchStatusText(string $status): string
    {
        return self::BATCH_STATUS_TEXT[$status] ?? $status;
    }

    public static function sessionText(string $session): string
    {
        return self::SESSION_TEXT[$session] ?? $session;
    }

    public static function courierStatusText(int $status): string
    {
        return self::COURIER_STATUS_TEXT[$status ? 1 : 0] ?? '未知';
    }

    /** 剩余秒 → 人话（null 透传：「数据未就绪」由前端渲染） */
    public static function leftText($leftSeconds): ?string
    {
        if ($leftSeconds === null || $leftSeconds === '') {
            return null;
        }
        $left = (int)$leftSeconds;
        if ($left < 0) {
            $m = (int)ceil(-$left / 60);
            if ($m < 60) {
                return '已超时 ' . $m . ' 分钟';
            }
            $h = intdiv($m, 60);
            $mm = $m % 60;
            return '已超时 ' . $h . ' 小时' . ($mm > 0 ? ' ' . $mm . ' 分' : '');
        }
        if ($left < 3600) {
            return '剩余 ' . max(1, (int)floor($left / 60)) . ' 分钟';
        }
        $h = intdiv($left, 3600);
        $m = intdiv($left % 3600, 60);
        return '剩余 ' . $h . ' 小时' . ($m > 0 ? ' ' . $m . ' 分' : '');
    }

    /** 剩余秒 → 分布桶 key（null 返回 null，不落任何桶） */
    public static function remainingBucket($leftSeconds): ?string
    {
        if ($leftSeconds === null || $leftSeconds === '') {
            return null;
        }
        $left = (int)$leftSeconds;
        foreach (self::REMAINING_BUCKETS as $b) {
            $min = $b['min'];
            $max = $b['max'];
            if ($min === null && $left < (int)$max) {
                return $b['key'];
            }
            if ($max === null && $left >= (int)$min) {
                return $b['key'];
            }
            if ($min !== null && $max !== null && $left >= (int)$min && $left < (int)$max) {
                return $b['key'];
            }
        }
        return null;
    }

    // ==================================================================
    // 降级声明（统一 key 命名：fulfill.<块>.<原因>）
    // ==================================================================

    /**
     * @param array $degraded 引用：degraded 列表
     * @param array $detail   引用：degraded_detail 明细
     */
    public static function degrade(array &$degraded, array &$detail, string $key, string $message): void
    {
        $degraded[$key] = true;
        $detail[$key] = $message;
    }

    public static function degradedList(array $degraded): array
    {
        $out = array_keys($degraded);
        sort($out);
        return $out;
    }

    // ==================================================================
    // 值处理
    // ==================================================================

    /** 空字符串/空白 → null（不把 '' 当 0/有效值） */
    public static function str($v): ?string
    {
        if ($v === null) {
            return null;
        }
        $s = trim((string)$v);
        return $s === '' ? null : $s;
    }

    public static function intOrNull($v): ?int
    {
        if ($v === null || $v === '') {
            return null;
        }
        return (int)$v;
    }

    public static function floatOrNull($v): ?float
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (!is_numeric($v)) {
            return null;
        }
        return round((float)$v, 2);
    }

    public static function float2($v): float
    {
        return round((float)$v, 2);
    }

    /** 秒 → 分钟（1 位小数；null 透传） */
    public static function secondsToMinutes($v): ?float
    {
        if ($v === null || $v === '') {
            return null;
        }
        return round(((int)$v) / 60, 1);
    }

    /** 手机号脱敏（复用 V6Support 口径） */
    public static function maskPhone($phone): ?string
    {
        $s = self::str($phone);
        if ($s === null) {
            return null;
        }
        return V6Support::maskPhone($s);
    }

    /** 姓名脱敏（首字 + ***） */
    public static function maskName($name): ?string
    {
        $s = self::str($name);
        if ($s === null) {
            return null;
        }
        return V6Support::maskName($s);
    }

    /** 班级/地区数组化（自配送城市名 "a,b" 或 JSON） */
    public static function listOf($raw): array
    {
        return V6Support::toArray($raw);
    }

    /** 校验 YYYY-MM-DD；非法返回 false */
    public static function isDate(string $date): bool
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return false;
        }
        return strtotime($date) !== false;
    }

    /** 键值映射去空（column() 返回的 id=>value） */
    public static function intMap($map): array
    {
        $out = [];
        foreach ((array)$map as $k => $v) {
            $out[(int)$k] = $v;
        }
        return $out;
    }
}
