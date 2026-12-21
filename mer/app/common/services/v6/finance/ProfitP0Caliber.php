<?php
// +----------------------------------------------------------------------
// | 每食达 分润 P0 · T3：口径块 / 枚举文案 / 金额与比例拼装（HTTP 层专用）
// +----------------------------------------------------------------------
// | 范围（lead 2026-12-20 派工 T3：接口 / 路由 / 权限 / 页面）：
// |   只做「出参口径」与「展示串拼装」，**不写 profit_bill/profit_bill_item**（T2 独占写入）；
// |   比例上限/状态枚举以 03-接口契约 §0.4/§0.6、04-状态机 §1–§8 为准。
// |
// | 为什么常量在本类再写一份而不 make(ProfitRateVersionRepository)：
// |   T2 的 5 个新仓储文件与 T3 的 HTTP 层分批上线（T2 先、T3 后），
// |   读路径不能因为 T2 类未加载就 500（演练会逐个 class_exists 断言）。
// |   金额一律整数分计算（禁止 floatval 参与分账，同 07 §4 T2 验收）。
// +----------------------------------------------------------------------

namespace app\common\services\v6\finance;

class ProfitP0Caliber
{
    /** 契约 §0.4 口径版本（所有 P0 读接口必须回，缺 → 前端/CI 判失败） */
    public const VERSION = 'v6p0.20261220';

    public const TZ = 'Asia/Shanghai';

    /** 比例上限（03 §0.6 RATE_CAP_EXCEEDED / 04 §1 红线；与 T2 仓储常量同值） */
    public const PLATFORM_MAX = 20.0;
    public const LINE_MAX = 60.0;
    public const MERCHANT_MIN = 20.0;
    public const SUM_MAX = 80.0;

    /** 账单状态（04 §3） */
    public const BILL_STATUS_TEXT = [
        0 => '草稿', 1 => '待确认', 2 => '有争议', 3 => '已确认',
        4 => '打款中', 5 => '已打款', 6 => '已关账', 9 => '已作废',
    ];

    /** 扎账锁状态（04 §6） */
    public const LOCK_STATUS_TEXT = [
        0 => '待锁', 1 => '已锁', 2 => '解锁中', 3 => '已解锁', 4 => '已封账',
    ];

    /** 争议单状态（04 §5） */
    public const DISPUTE_STATUS_TEXT = [
        0 => '待受理', 1 => '处理中', 2 => '已裁定', 3 => '已驳回', 4 => '已撤回', 5 => '已超期关闭',
    ];

    /** 调整项状态（04 §8） */
    public const ADJUST_STATUS_TEXT = [0 => '待审', 1 => '已生效', 2 => '已驳回', 3 => '已冲销'];

    /** 主体（账单 subject_type） */
    public const SUBJECT_TEXT = [
        'platform' => '平台',
        'merchant' => '商户',
        'distributor' => '分销职人',
        'staff' => '内部业务员',
    ];

    /** 争议类型（03 §2.5） */
    public const DISPUTE_TYPE_TEXT = [
        'amount' => '金额有误', 'rate' => '比例有误', 'cost' => '成本有误',
        'missing' => '漏单', 'other' => '其他',
    ];

    /** 调整类型（03 §1.9） */
    public const ADJUST_TYPE_TEXT = [
        'blue' => '蓝字补差', 'red' => '红字冲销', 'carry_in' => '结转转入',
        'carry_out' => '结转转出', 'manual' => '人工调账',
    ];

    /** 比例主体展示名（03 §7 rate_display） */
    public const RATE_LABEL = [
        'platform' => '平台', 'merchant' => '商户',
        'distributor' => '职人', 'staff' => '业务员',
    ];

    // ==================================================================
    // 口径块（03 §0.4）
    // ==================================================================

    public static function block(): array
    {
        return [
            'version' => self::VERSION,
            'timezone' => self::TZ,
            'amount_unit' => '出参 *_cents 为整数分；不带 _cents 的为两位小数字符串（仅展示）',
            'amount_rule' => '含运费不含税；金额一律两位小数；千分位由前端处理',
            'profit_source' => '以 eb_meishida_order_profit 分润快照为真源',
            'detail_source' => 'eb_meishida_profit_snapshot_item（明细行，含比例快照 rate_version）',
            'period_field' => 'order_profit.create_time（快照生成时间）',
            'test_orders' => '排除：profit.test_order_ids + 测试商户(13/46) + is_test=1',
            'terms' => '平台分润佣金 / 分销职人佣金 / 业务员提成 / 商户毛利（禁用抽成/服务费/毛利池/留存）',
            'rounding' => '尾差归平台（决策#4）',
            'gross_formula' => 'G = 实付 − 供货价快照 − 运费成本 − 打包成本 − 退款冲销',
            'missing' => 'null + degraded[]，禁止 0 兜底',
            'rate_limits' => [
                'platform_rate_max' => self::rate(self::PLATFORM_MAX),
                'line_rate_max' => self::rate(self::LINE_MAX),
                'merchant_rate_min' => self::rate(self::MERCHANT_MIN),
                'total_rate_max' => self::rate(self::SUM_MAX),
            ],
        ];
    }

    // ==================================================================
    // 金额 / 比例
    // ==================================================================

    /** 分 → 两位小数字符串（null 保留 null，禁止 0 兜底） */
    public static function money($v): ?string
    {
        if ($v === null || $v === '') return null;
        return number_format((float)$v, 2, '.', '');
    }

    /** 金额转整数分（四舍五入到分；只用于展示口径，分账走 T2 仓储） */
    public static function cents($v): int
    {
        if ($v === null || $v === '') return 0;
        return (int)round((float)$v * 100);
    }

    /** 比例数值 → 两位小数字符串（20.00 = 20%） */
    public static function rate($v): string
    {
        return number_format((float)$v, 2, '.', '');
    }

    public static function rateNum($v): float
    {
        return round((float)$v, 2);
    }

    // ==================================================================
    // rate_display 拼装（03 §7；服务端拼，前端零拼接）
    // ==================================================================

    /**
     * @param string      $subjectType platform|merchant|distributor|staff
     * @param string      $lineType    natural|distributor|sales
     * @param float       $rate        本行实际比例
     * @param float|null  $prevRate    同 scope 上一版本比例（无则 null）
     * @param string|null $effectiveAt 本行所用版本生效时刻（秒）
     * @param float|null  $nextRate    同 scope 下一版本比例（本行用的是旧版本时给）
     * @param string|null $nextAt      下一版本生效时刻
     */
    public static function rateDisplay(
        string $subjectType,
        string $lineType,
        float $rate,
        ?float $prevRate = null,
        ?string $effectiveAt = null,
        ?float $nextRate = null,
        ?string $nextAt = null
    ): string {
        $label = self::RATE_LABEL[$subjectType] ?? '平台';
        $pct = self::pct($rate);

        // 自然单：只出「平台 20%」，不出现「职人 0%」噪音（03 §7）
        if ($subjectType === 'platform' && $prevRate === null && $nextRate === null) {
            return $label . ' ' . $pct;
        }

        if ($nextRate !== null && $nextAt !== null && $nextAt !== '') {
            // 本行用的是旧版本：<时刻> 起改为 X%
            return sprintf('%s %s（%s 起改为 %s）', $label, $pct, $nextAt, self::pct($nextRate));
        }
        if ($prevRate !== null && $effectiveAt !== null && $effectiveAt !== '') {
            // 本行用的是新版本：原 X%，<时刻> 生效
            return sprintf('%s %s（原 %s，%s 生效）', $label, $pct, self::pct($prevRate), $effectiveAt);
        }
        if ($subjectType === 'staff') {
            return $label . ' ' . $pct . '（平台代发）';
        }
        return $label . ' ' . $pct;
    }

    /** 20 → 20%；20.5 → 20.5%（去掉无意义的小数 0） */
    public static function pct(float $v): string
    {
        $s = number_format($v, 2, '.', '');
        $s = rtrim(rtrim($s, '0'), '.');
        return ($s === '' ? '0' : $s) . '%';
    }

    // ==================================================================
    // 枚举文案 / 账期
    // ==================================================================

    public static function text(array $map, $v, string $default = ''): string
    {
        $k = is_numeric($v) ? (int)$v : (string)$v;
        return $map[$k] ?? $default;
    }

    /** 账期格式校验（YYYY-MM） */
    public static function assertPeriod(string $period): string
    {
        $p = trim($period);
        if ($p === '') return '';
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $p)) {
            throw self::err('PARAM_INVALID', '账期格式必须是 YYYY-MM', 400, 'period');
        }
        return $p;
    }

    /** 账期 → [period_start, period_end]（date 字面值） */
    public static function periodRange(string $period): array
    {
        $start = $period . '-01';
        $ts = strtotime($start . ' 00:00:00');
        return [$start, date('Y-m-t', $ts)];
    }

    /** 账期 → 扎账时刻（次月 5 日 00:00:00，04 §0） */
    public static function lockAtOf(string $period): string
    {
        $ts = strtotime($period . '-01 00:00:00');
        return date('Y-m-05 00:00:00', strtotime('+1 month', $ts));
    }

    /** 契约错误（复用 ProfitLineException，控制器统一转信封） */
    public static function err(string $code, string $msg, int $http = 400, string $field = '', array $data = []): \Throwable
    {
        return \app\common\repositories\meishida\ProfitLineException::fail($code, $msg, $http, $data, $field);
    }
}
