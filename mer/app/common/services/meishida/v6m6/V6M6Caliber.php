<?php
// +----------------------------------------------------------------------
// | 每食达 V6/M6 · 商户端客户与账单只读接口 · 口径常量层
// +----------------------------------------------------------------------
// | 批次：W1-be-read（2026-12-18）｜基础：c01 交付的 V6M6Caliber（复用，不再另起一套）
// |
// | 应收 / 已收 / 逾期 —— **口径已由老板拍板确认（2026-12-18 18:05 原样通过）**：
// |   应收 = 「已发货但未结算」的订单实付金额（pay_price，含运费不含税）合计。
// |   已收 = 「已结算 / 已打款」的金额合计。
// |   逾期 = 应收中「超过约定账期 18 天仍未结」的部分。
// |
// | 落库真源与起算点（本文件是唯一口径声明处，禁止在 SQL 里各写一份）：
// |   1) 「已发货」判定：eb_store_order.paid=1 AND status IN (1,2,3)
// |      （CRMEB status：1 待收货 / 2 待评价 / 3 已完成 = 已发货及之后；0 待发货不算）。
// |   2) 「结算凭证」判定：eb_meishida_order_profit.status = 2（已结算）。
// |      **没有**独立的「商户应收/打款」表：已核对 eb_meishida_settle_batch 无订单维度映射、
// |      eb_meishida_group_settlement 仅同城团购链路；故以分润快照 status=2 作为唯一可用结算凭证，
// |      无快照的订单按「未结算」计入应收（同时 degraded 告知覆盖缺口）。
// |   3) 逾期的**起算时间点 = 订单完成时间 eb_store_order.verify_time（确认收货）**。
// |      为什么不是「发货时间」：已核生产 schema，eb_store_order 无 ship_time/delivery_time 字段，
// |      物流节点表 eb_msd_logistics_node 当前为空且仅覆盖同城配送链路 → 「发货时间」无真源。
// |      老板口径允许「若老链路用订单完成时间则对齐老口径并注明」，故此处对齐「订单完成」。
// |      未确认收货（verify_time IS NULL）的订单不计入逾期天数，并在 degraded 里报数量。
// |   4) 退款单：status=-1（已退款）不在统计范围；退款/售后流程中的订单按当前实付计（不冲减），
// |      售后冲减属于账单页（分润）口径，不在客户页重复扣减。
// |   5) 测试单 / 测试商户：复用生产 TestDataIsolationService（配置 profit.test_order_ids
// |      + test.merchant_ids，默认商户 13/46），一律排除。
// |   6) 金额：**不做浮点运算**。SQL 侧 ROUND(pay_price*100) 取整分后 SUM，PHP 侧只做整数到
// |      「两位小数字符串」的格式化（见 centsToAmount），出参同时给 *_cents(int) 与金额字符串。
// |   7) 缺数据：null + degraded，禁止 0 兜底。
// |   8) 时区：Asia/Shanghai；时间比较用 PHP 本地字面值，不用 SQL NOW()/UNIX_TIMESTAMP()
// |      （DB 会话为 UTC，timestamp 列是「北京字面值写入→读出同值」的 round-trip）。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\v6m6;

use app\common\services\meishida\SearchMasker;
use app\common\services\meishida\TestDataIsolationService;
use think\facade\Db;
use think\facade\Log;

final class V6M6Caliber
{
    /** 口径版本（出参 caliber.version 原样带上，便于前端/对账定位） */
    public const CALIBER_VERSION = 'v6w1.20261218';

    /** 时区（仅用于说明与 date() 断言；PHP 全局已是 Asia/Shanghai） */
    public const TZ = 'Asia/Shanghai';

    /** 金额小数位（对外展示固定 2 位） */
    public const MONEY_SCALE = 2;

    /** 约定账期：**18 天**（老板 2026-12-18 拍板；可由配置覆盖，见 CREDIT_DAYS_CONFIG_KEY） */
    public const CREDIT_DAYS_DEFAULT = 18;
    /** 账期配置键：eb_meishida_commission_config.config_key（缺行/非法 → 回落 18） */
    public const CREDIT_DAYS_CONFIG_KEY = 'm6.customer.credit_days';
    /** 账期合理上限（防配置写错导致全量逾期/全量不逾期） */
    public const CREDIT_DAYS_MAX = 90;

    /** 分页：默认 20，最大 100 */
    public const PAGE_SIZE_DEFAULT = 20;
    public const PAGE_SIZE_MAX = 100;

    /** 「已发货及之后」的订单状态（CRMEB：1 待收货 / 2 待评价 / 3 已完成） */
    public const SHIPPED_STATUS = [1, 2, 3];

    /**
     * 结算凭证：eb_meishida_order_profit.status = 2（已结算）。
     * 1 待结算 / 3 已冲正 都不算「已收」。
     */
    public const PROFIT_STATUS_SETTLED = 2;

    /** 业务表（不带 eb_ 前缀，统一在此声明） */
    public const ORDER_TABLE = 'store_order';
    public const PROFIT_TABLE = 'meishida_order_profit';
    public const SNAPSHOT_ITEM_TABLE = 'meishida_profit_snapshot_item';
    public const USER_TABLE = 'user';
    public const MERCHANT_TABLE = 'merchant';

    /** 敏感字段访问留痕（运行日志，一行/请求；读接口不写审计表） */
    public const SENSITIVE_TRACE_ENABLED = true;

    /** 单次 keyword 解析最多取多少个候选 uid（防大结果集拖慢聚合） */
    public const KEYWORD_UID_CAP = 2000;

    /** @var int|null 账期进程内缓存 */
    private static $creditDays = null;

    // ==================================================================
    // 账期 / 时间
    // ==================================================================

    /**
     * 约定账期（天）。读 eb_meishida_commission_config.config_key='m6.customer.credit_days'；
     * 缺行 / 非法 / 读库异常 → CREDIT_DAYS_DEFAULT（18 天）。
     */
    public static function creditDays(): int
    {
        if (self::$creditDays !== null) {
            return self::$creditDays;
        }
        $days = self::CREDIT_DAYS_DEFAULT;
        try {
            $raw = Db::name('meishida_commission_config')
                ->where('config_key', self::CREDIT_DAYS_CONFIG_KEY)
                ->value('value');
            if ($raw !== null && $raw !== '' && preg_match('/^\d{1,3}$/', trim((string)$raw))) {
                $days = (int)trim((string)$raw);
            }
        } catch (\Throwable $e) {
            $days = self::CREDIT_DAYS_DEFAULT;
        }
        if ($days < 0 || $days > self::CREDIT_DAYS_MAX) {
            $days = self::CREDIT_DAYS_DEFAULT;
        }
        return self::$creditDays = $days;
    }

    /** 清进程内缓存（演练/长驻进程用） */
    public static function resetCache(): void
    {
        self::$creditDays = null;
    }

    /** 当前时间（Asia/Shanghai 本地字符串） */
    public static function now(): string
    {
        return date('Y-m-d H:i:s');
    }

    /** 逾期判定分界：verify_time < cutoff 视为「已过账期」 */
    public static function dueCutoff(?int $creditDays = null): string
    {
        $days = $creditDays === null ? self::creditDays() : max(0, min(self::CREDIT_DAYS_MAX, $creditDays));
        return date('Y-m-d H:i:s', strtotime('-' . $days . ' days'));
    }

    // ==================================================================
    // 金额（整数分，禁用浮点）
    // ==================================================================

    /** 元 → 整分（字符串/数值入参；null/'' → null，不兜底 0） */
    public static function toCents($v): ?int
    {
        if ($v === null || $v === '') {
            return null;
        }
        // 先转字符串再取整：避免 (int)(0.1*100)=9 这类浮点误差
        $s = trim((string)$v);
        if (!preg_match('/^-?\d+(\.\d+)?$/', $s)) {
            return null;
        }
        $neg = $s[0] === '-';
        if ($neg) {
            $s = substr($s, 1);
        }
        $parts = explode('.', $s, 2);
        $yuan = (int)$parts[0];
        $frac = isset($parts[1]) ? str_pad(substr($parts[1], 0, 2), 2, '0') : '00';
        $cents = $yuan * 100 + (int)$frac;
        return $neg ? -$cents : $cents;
    }

    /** 整分 → 两位小数字符串（null 保留 null） */
    public static function centsToAmount($cents): ?string
    {
        if ($cents === null || $cents === '') {
            return null;
        }
        $c = (int)$cents;
        $neg = $c < 0;
        if ($neg) {
            $c = -$c;
        }
        $out = intdiv($c, 100) . '.' . str_pad((string)($c % 100), 2, '0', STR_PAD_LEFT);
        return $neg ? '-' . $out : $out;
    }

    /** 保留给不需要「分」精度的链路（兼容 c01 旧签名；新代码一律用 cents） */
    public static function money($v): ?float
    {
        if ($v === null || $v === '') {
            return null;
        }
        return round((float)$v, self::MONEY_SCALE);
    }

    // ==================================================================
    // 分页 / 参数
    // ==================================================================

    public static function pageSize($v): int
    {
        $n = (int)$v;
        if ($n < 1) {
            return self::PAGE_SIZE_DEFAULT;
        }
        return min(self::PAGE_SIZE_MAX, $n);
    }

    public static function page($v): int
    {
        $n = (int)$v;
        return $n < 1 ? 1 : min($n, 100000);
    }

    // ==================================================================
    // 测试单 / 测试商户
    // ==================================================================

    /** 测试单订单 ID（配置 profit.test_order_ids，缺省 [547,990927]；复用生产隔离服务） */
    public static function testOrderIds(): array
    {
        try {
            return TestDataIsolationService::testOrderIds();
        } catch (\Throwable $e) {
            return [];
        }
    }

    public static function isTestOrderId(int $orderId): bool
    {
        return $orderId > 0 && in_array($orderId, self::testOrderIds(), true);
    }

    /** 测试商户 ID（默认 13/46，均已 is_del=1） */
    public static function testMerchantIds(): array
    {
        try {
            return TestDataIsolationService::testMerchantIds();
        } catch (\Throwable $e) {
            return [];
        }
    }

    // ==================================================================
    // 脱敏（复用 V5.16 全站脱敏器，保持全站一致）
    // ==================================================================

    public static function maskPhone($v): ?string
    {
        if ($v === null) {
            return null;
        }
        $s = SearchMasker::maskPhone($v);
        return $s === '' ? null : $s;
    }

    public static function maskName($v): ?string
    {
        if ($v === null) {
            return null;
        }
        $s = SearchMasker::maskName($v);
        return $s === '' ? null : $s;
    }

    /** 手机号尾号（仅 4 位，用于客户列表展示；无号返回 null） */
    public static function phoneTail($v): ?string
    {
        $s = trim((string)$v);
        if (strlen($s) < 4) {
            return null;
        }
        return substr($s, -4);
    }

    // ==================================================================
    // 敏感字段访问留痕（读接口不写审计；只落一行运行日志，不含明文）
    // ==================================================================

    /**
     * @param string $api     接口标识，如 m6/customer/list
     * @param int    $merId   商户（会话反查，不来自前端）
     * @param int    $adminId 商户 PC 账号
     * @param array  $ctx     仅放"有没有/类型"，绝不放 keyword 原文、手机号、姓名
     */
    public static function trace(string $api, int $merId, int $adminId, array $ctx = []): void
    {
        if (!self::SENSITIVE_TRACE_ENABLED) {
            return;
        }
        try {
            Log::info('[v6w1.sensitive] ' . $api, array_merge([
                'mer_id' => $merId,
                'admin_id' => $adminId,
                'at' => self::now(),
            ], $ctx));
        } catch (\Throwable $e) {
            // 留痕失败不影响主流程
        }
    }
}
