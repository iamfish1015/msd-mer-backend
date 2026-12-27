<?php
// +----------------------------------------------------------------------
// | 每食达 V4.1 合作线模型：纯规则层（无副作用，唯一口径）
// |   · 红线校验（按线独立）/ 自然单 / 比例与金额精度（分位整数）
// |   · 真实 diff（旧规则→新 / 新→新 / 回退）与确认卡结构
// |   · 文案/来源/错误码；配置读取（eb_meishida_commission_config）
// | 依据：02-API契约.md §1/§3.3/§6；V4.1-反馈修订 §7–§9
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\facade\Db;

class ProfitLineRules
{
    public const STATUS_PENDING_AUDIT = 0;
    public const STATUS_PENDING_CONFIRM = 1;
    public const STATUS_EFFECTIVE = 2;
    public const STATUS_PENDING_REVISE = 3;
    public const STATUS_REJECTED = 4;
    public const STATUS_WITHDRAWN = 5;
    public const STATUS_EXPIRED = 6;
    public const STATUS_ARCHIVED = 7;

    public const STATUS_TEXT = [
        self::STATUS_PENDING_AUDIT => '待审核',
        self::STATUS_PENDING_CONFIRM => '待商户确认',
        self::STATUS_EFFECTIVE => '已生效',
        self::STATUS_PENDING_REVISE => '待修改',
        self::STATUS_REJECTED => '已拒绝',
        self::STATUS_WITHDRAWN => '已撤回',
        self::STATUS_EXPIRED => '已过期',
        self::STATUS_ARCHIVED => '已归档',
    ];

    public const TYPE_PLATFORM = 'platform';
    public const TYPE_PROXY = 'distributor_proxy';
    public const TYPE_MERCHANT = 'distributor_merchant';
    public const TYPE_ROLLBACK = 'rollback_legacy';

    public const TYPE_TEXT = [
        self::TYPE_PLATFORM => '平台分润佣金/合作线变更',
        self::TYPE_PROXY => '平台代录分销职人佣金',
        self::TYPE_MERCHANT => '商户调整分销职人佣金',
        self::TYPE_ROLLBACK => '回退旧规则',
    ];

    /** 商户端文案（不出现 方案/版本/审核/超管/回执/留痕/服务期/合同） */
    public const TYPE_TEXT_MERCHANT = [
        self::TYPE_PLATFORM => '平台分润佣金/合作线调整',
        self::TYPE_PROXY => '分销职人佣金调整',
        self::TYPE_MERCHANT => '分销职人佣金/合作线调整',
        self::TYPE_ROLLBACK => '恢复旧规则',
    ];

    /** 商户端状态文案（不出现“审核”） */
    public const STATUS_TEXT_MERCHANT = [
        self::STATUS_PENDING_AUDIT => '平台处理中',
        self::STATUS_PENDING_CONFIRM => '待确认',
        self::STATUS_EFFECTIVE => '已生效',
        self::STATUS_PENDING_REVISE => '待修改',
        self::STATUS_REJECTED => '已拒绝',
        self::STATUS_WITHDRAWN => '已撤回',
        self::STATUS_EXPIRED => '已过期',
        self::STATUS_ARCHIVED => '已归档',
    ];

    public const LINE_STATUS_MATCHED = 'matched';
    public const LINE_STATUS_NATURAL = 'natural';
    public const LINE_STATUS_ALLIANCE = 'alliance'; // 两线：联盟内单（profit_line=alliance）
    public const LINE_STATUS_LINE_MISSING = 'line_missing';
    public const LINE_STATUS_NOT_BOUND = 'distributor_not_bound';
    public const LINE_STATUS_LEGACY_SALESMAN = 'legacy_salesman';
    public const LINE_STATUS_LEGACY_NATURAL = 'legacy_natural';

    public const LINE_STATUS_TEXT = [
        self::LINE_STATUS_MATCHED => '按合作线',
        self::LINE_STATUS_NATURAL => '自然单',
        self::LINE_STATUS_ALLIANCE => '联盟内单',
        self::LINE_STATUS_LINE_MISSING => '未设合作线·待核对',
        self::LINE_STATUS_NOT_BOUND => '非本店职人·待核对',
        self::LINE_STATUS_LEGACY_SALESMAN => '旧规则-分销员',
        self::LINE_STATUS_LEGACY_NATURAL => '旧规则-自然单',
    ];

    public const PENDING_REASON_TEXT = [
        'line_missing' => '已绑定职人未设合作线，按自然单结算',
        'distributor_not_bound' => '带货职人非本店职人，按自然单结算',
        'negative_profit' => '每单毛利为负，需核对成本',
    ];

    /** @var array|null 配置缓存（测试可 resetConfig） */
    private static $cfgCache = null;

    // ==================================================================
    // 配置 / 时间 / 精度
    // ==================================================================

    public static function resetConfig(): void
    {
        self::$cfgCache = null;
    }

    public static function cfgAll(): array
    {
        if (self::$cfgCache !== null) {
            return self::$cfgCache;
        }
        $defaults = [
            'v4_enabled' => false,
            'platform_min' => 0.0,
            'platform_max' => 20.0,
            'distributor_min' => 0.0,
            'distributor_max' => 60.0,
            'sum_max' => 80.0,
            'merchant_floor' => 20.0,
            'platform_default' => 20.0,
            'distributor_default' => 30.0,
            'expire_days' => 7,
            'legacy_platform_default' => 10.0,
            'legacy_salesman_default' => 30.0,
            'legacy_no_rule_platform' => 10.0,
            'test_order_ids' => [547, 990927],
            'role22_mode' => 'readonly',
            'merchant_whitelist' => [],
        ];
        $keys = [
            'profit.v4_enabled', 'profit.line_platform_default', 'profit.line_platform_max',
            'profit.line_distributor_default', 'profit.line_distributor_max', 'profit.line_merchant_floor',
            'profit.line_change_expire_days', 'profit.test_order_ids', 'profit.legacy_platform_default',
            'profit.legacy_salesman_default', 'profit.legacy_no_rule_platform', 'profit.role22_mode',
            'profit.v4_merchant_whitelist',
        ];
        $rows = [];
        try {
            $rows = Db::name('meishida_commission_config')->whereIn('config_key', $keys)->column('value', 'config_key');
        } catch (\Throwable $e) {
            $rows = [];
        }
        $num = function (string $k, float $def) use ($rows) {
            if (!array_key_exists($k, $rows) || $rows[$k] === null || $rows[$k] === '') {
                return $def;
            }
            return (float)$rows[$k];
        };
        $cfg = $defaults;
        $cfg['v4_enabled'] = isset($rows['profit.v4_enabled']) && (string)$rows['profit.v4_enabled'] === '1';
        $cfg['platform_max'] = $num('profit.line_platform_max', $defaults['platform_max']);
        $cfg['platform_default'] = $num('profit.line_platform_default', $defaults['platform_default']);
        $cfg['distributor_max'] = $num('profit.line_distributor_max', $defaults['distributor_max']);
        $cfg['distributor_default'] = $num('profit.line_distributor_default', $defaults['distributor_default']);
        $cfg['merchant_floor'] = $num('profit.line_merchant_floor', $defaults['merchant_floor']);
        $cfg['sum_max'] = (float)max(0, 100 - $cfg['merchant_floor']);
        $cfg['expire_days'] = (int)$num('profit.line_change_expire_days', $defaults['expire_days']);
        $cfg['legacy_platform_default'] = $num('profit.legacy_platform_default', $defaults['legacy_platform_default']);
        $cfg['legacy_salesman_default'] = $num('profit.legacy_salesman_default', $defaults['legacy_salesman_default']);
        $cfg['legacy_no_rule_platform'] = $num('profit.legacy_no_rule_platform', $defaults['legacy_no_rule_platform']);
        if (isset($rows['profit.role22_mode']) && $rows['profit.role22_mode'] !== '') {
            $cfg['role22_mode'] = (string)$rows['profit.role22_mode'];
        }
        if (isset($rows['profit.test_order_ids']) && $rows['profit.test_order_ids'] !== '') {
            $raw = trim((string)$rows['profit.test_order_ids']);
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $cfg['test_order_ids'] = array_values(array_map('intval', $decoded));
            } else {
                $cfg['test_order_ids'] = array_values(array_filter(array_map('intval', explode(',', $raw))));
            }
        }
        if (isset($rows['profit.v4_merchant_whitelist']) && trim((string)$rows['profit.v4_merchant_whitelist']) !== '') {
            $wl = json_decode((string)$rows['profit.v4_merchant_whitelist'], true);
            if (is_array($wl)) {
                $cfg['merchant_whitelist'] = array_values(array_map('intval', $wl));
            }
        }
        self::$cfgCache = $cfg;
        return $cfg;
    }

    public static function cfg(string $key, $default = null)
    {
        $all = self::cfgAll();
        return $all[$key] ?? $default;
    }

    public static function now(): string
    {
        return date('Y-m-d H:i:s');
    }

    public static function today(): string
    {
        return date('Y-m-d');
    }

    /** 金额（元）→ 分（整数） */
    public static function toCents($amount): int
    {
        return (int)round(((float)$amount) * 100);
    }

    /** 分 → 元（float，2 位） */
    public static function fromCents(int $cents): float
    {
        return round($cents / 100, 2);
    }

    public static function money($v): float
    {
        return round((float)$v, 2);
    }

    public static function rateNum($v): float
    {
        return round((float)$v, 2);
    }

    /** 比例展示（30.00 → "30"；15.50 → "15.5"；15.25 → "15.25"） */
    public static function rateText($v): string
    {
        $s = number_format(round((float)$v, 2), 2, '.', '');
        $s = rtrim(rtrim($s, '0'), '.');
        return $s === '' ? '0' : $s;
    }

    public static function moneyText($v): string
    {
        return number_format(round((float)$v, 2), 2, '.', '');
    }

    // ==================================================================
    // 红线校验（按线独立；不跨线相加）
    // ==================================================================

    /**
     * 解析并校验单个比例值（0–100、最多 2 位小数）
     * @throws ProfitLineException V4_PARAM_INVALID / V4_RATE_PRECISION / V4_REDLINE_*
     */
    public static function parseRate($value, string $field, float $min, float $max, string $rangeCode, array $ctx = []): float
    {
        if ($value === null || $value === '' || !is_numeric($value)) {
            throw ProfitLineException::fail('V4_PARAM_INVALID', '比例必须为数字', 400, $ctx, $field);
        }
        $v = (float)$value;
        if (is_nan($v) || is_infinite($v)) {
            throw ProfitLineException::fail('V4_PARAM_INVALID', '比例必须为有效数字', 400, $ctx, $field);
        }
        if (abs($v * 100 - round($v * 100)) > 1e-6) {
            throw ProfitLineException::fail('V4_RATE_PRECISION', '比例最多保留 2 位小数', 400, $ctx, $field);
        }
        $v = round($v, 2);
        if ($v < $min || $v > $max) {
            $label = $rangeCode === 'V4_REDLINE_PLATFORM_RANGE'
                ? '平台分润佣金须在 0–' . self::rateText($max) . '%'
                : ($rangeCode === 'V4_REDLINE_DISTRIBUTOR_RANGE'
                    ? '分销职人佣金须在 0–' . self::rateText($max) . '%'
                    : '比例超出允许范围');
            throw ProfitLineException::fail($rangeCode, $label . '（当前 ' . self::rateText($v) . '%）', 400,
                array_merge(['value' => $v, 'min' => $min, 'max' => $max], $ctx), $field);
        }
        return $v;
    }

    /**
     * 合作线红线：平台 0–20；职人 0–60；平台+职人 ≤ 80；商户毛利 ≥ 20（逐线独立）
     * @return array{platform_rate:float,distributor_rate:float,merchant_rate:float,merchant_gross_per_100:float}
     */
    public static function lineRates($platform, $distributor, array $ctx = []): array
    {
        $cfg = self::cfgAll();
        $p = self::parseRate($platform, 'platform_rate', $cfg['platform_min'], $cfg['platform_max'], 'V4_REDLINE_PLATFORM_RANGE', $ctx);
        try {
            $d = self::parseRate($distributor, 'distributor_rate', $cfg['distributor_min'], $cfg['distributor_max'], 'V4_REDLINE_DISTRIBUTOR_RANGE', $ctx);
        } catch (ProfitLineException $e) {
            // 职人佣金超范围（如 70%）时也带出对应商户毛利，便于前端红字提示“商户毛利 10% 不允许”
            if (is_numeric($distributor)) {
                $e->data['platform_rate'] = $p;
                $e->data['distributor_rate'] = round((float)$distributor, 2);
                $e->data['merchant_rate'] = round(100 - $p - (float)$distributor, 2);
                $e->data['distributor_uid'] = $ctx['distributor_uid'] ?? null;
                $e->data['distributor_name'] = $ctx['distributor_name'] ?? null;
            }
            throw $e;
        }
        $sum = round($p + $d, 2);
        $merchant = round(100 - $sum, 2);
        if ($sum > $cfg['sum_max'] + 1e-9 || $merchant < $cfg['merchant_floor'] - 1e-9) {
            $errCtx = array_merge($ctx, [
                'platform_rate' => $p,
                'distributor_rate' => $d,
                'merchant_rate' => $merchant,
            ]);
            throw ProfitLineException::fail(
                'V4_REDLINE_SUM_OVER_80',
                '平台分润佣金 ' . self::rateText($p) . '% + 分销职人佣金 ' . self::rateText($d)
                    . '% = ' . self::rateText($sum) . '%，对应商户毛利 ' . self::rateText($merchant)
                    . '% 低于 ' . self::rateText($cfg['merchant_floor']) . '%（平台+职人须 ≤ ' . self::rateText($cfg['sum_max']) . '%）',
                400,
                $errCtx,
                'distributor_rate'
            );
        }
        $fees = self::calcFees(100, $p, $d);
        return [
            'platform_rate' => $p,
            'distributor_rate' => $d,
            'merchant_rate' => $merchant,
            'merchant_gross_per_100' => $fees['merchant_gross'],
        ];
    }

    /** 自然单：基础平台分润佣金 0–20；商户毛利 = 100 − 基础平台（≥80） */
    public static function naturalRates($basePlatform): array
    {
        $cfg = self::cfgAll();
        $p = self::parseRate($basePlatform, 'base_platform_rate', $cfg['platform_min'], $cfg['platform_max'], 'V4_REDLINE_PLATFORM_RANGE', ['line' => 'natural']);
        $merchant = round(100 - $p, 2);
        if ($merchant < $cfg['merchant_floor'] - 1e-9) {
            throw ProfitLineException::fail('V4_REDLINE_MERCHANT_FLOOR', '自然单商户毛利低于下限', 400, [
                'platform_rate' => $p, 'merchant_rate' => $merchant,
            ], 'base_platform_rate');
        }
        return [
            'platform_rate' => $p,
            'distributor_rate' => 0.0,
            'merchant_rate' => $merchant,
            'merchant_gross_per_100' => $merchant,
        ];
    }

    /**
     * 金额计算（分位整数，四舍五入到分；商户毛利=池−平台−职人 残差法）
     * @return array{platform_fee:float,distributor_fee:float,merchant_gross:float,platform_cents:int,distributor_cents:int,merchant_cents:int,gross_cents:int}
     */
    public static function calcFees($grossProfit, $platformRate, $distributorRate): array
    {
        $grossCents = self::toCents($grossProfit);
        $pRate = (float)$platformRate;
        $dRate = (float)$distributorRate;
        $pCents = (int)round($grossCents * $pRate / 100);
        $dCents = (int)round($grossCents * $dRate / 100);
        $mCents = $grossCents - $pCents - $dCents;
        return [
            'gross_cents' => $grossCents,
            'platform_cents' => $pCents,
            'distributor_cents' => $dCents,
            'merchant_cents' => $mCents,
            'platform_fee' => self::fromCents($pCents),
            'distributor_fee' => self::fromCents($dCents),
            'merchant_gross' => self::fromCents($mCents),
        ];
    }

    // ==================================================================
    // 变更类型 / 真实 diff / 确认卡
    // ==================================================================

    /**
     * 由 baseline→proposed 判定变更类型；返回 null 表示无变化
     * 平台相关变化（模式/自然单%/线增删/线内平台%）→ platform；仅已有线职人% → distributor_proxy
     */
    public static function changeType(array $baseline, array $proposed): ?string
    {
        if (($proposed['mode'] ?? 'new') === 'legacy') {
            return ($baseline['mode'] ?? 'legacy') === 'new' ? self::TYPE_ROLLBACK : null;
        }
        if (($baseline['mode'] ?? 'legacy') !== 'new') {
            return self::TYPE_PLATFORM;
        }
        if (abs((float)$baseline['base_platform_rate'] - (float)$proposed['base_platform_rate']) > 1e-9) {
            return self::TYPE_PLATFORM;
        }
        $baseLines = [];
        foreach (($baseline['lines'] ?? []) as $l) {
            $baseLines[(int)$l['distributor_uid']] = $l;
        }
        $propLines = [];
        foreach (($proposed['lines'] ?? []) as $l) {
            $propLines[(int)$l['distributor_uid']] = $l;
        }
        if (count($baseLines) !== count($propLines)) {
            return self::TYPE_PLATFORM;
        }
        $onlyDistributorChanged = false;
        foreach ($propLines as $uid => $l) {
            if (!isset($baseLines[$uid])) {
                return self::TYPE_PLATFORM;
            }
            if (abs((float)$baseLines[$uid]['platform_rate'] - (float)$l['platform_rate']) > 1e-9) {
                return self::TYPE_PLATFORM;
            }
            if (abs((float)$baseLines[$uid]['distributor_rate'] - (float)$l['distributor_rate']) > 1e-9) {
                $onlyDistributorChanged = true;
            }
        }
        return $onlyDistributorChanged ? self::TYPE_PROXY : null;
    }

    /** 旧规则值 → 自然单/某职人（用于“现”基线） */
    public static function legacyNatural(array $legacy): array
    {
        $p = round((float)($legacy['platform_rate'] ?? 10), 2);
        return ['platform_rate' => $p, 'distributor_rate' => 0.0, 'merchant_rate' => round(100 - $p, 2)];
    }

    public static function legacyForDistributor(array $legacy, int $uid): array
    {
        // 旧规则：同一商户所有分销员同一比例；若 override 由 resolver 给出单职人比例（本期内核从 legacy.overrides[uid] 取）
        $ov = $legacy['overrides'][$uid] ?? null;
        $p = round((float)($legacy['platform_rate'] ?? 10), 2);
        $d = round((float)($ov ?? ($legacy['distributor_rate'] ?? 30)), 2);
        return ['platform_rate' => $p, 'distributor_rate' => $d, 'merchant_rate' => round(100 - $p - $d, 2)];
    }

    /** 把合作线（或自然单）转成 card 的 from/to 值 */
    private static function newLineView(array $line): array
    {
        $p = round((float)$line['platform_rate'], 2);
        $d = round((float)$line['distributor_rate'], 2);
        $m = round(100 - $p - $d, 2);
        return [
            'platform_rate' => $p,
            'distributor_rate' => $d,
            'merchant_rate' => $m,
            'merchant_gross_per_100' => self::calcFees(100, $p, $d)['merchant_gross'],
        ];
    }

    private static function naturalView($base): array
    {
        $p = round((float)$base, 2);
        $m = round(100 - $p, 2);
        return ['platform_rate' => $p, 'distributor_rate' => 0.0, 'merchant_rate' => $m, 'merchant_gross_per_100' => $m];
    }

    /**
     * 构建真实 diff / 确认卡（按线完整三段 + 自然单 + 卖100元毛利）
     * @param array $baseline 变更前生效态：{mode, base_platform_rate, lines[], legacy:{platform_rate,distributor_rate,merchant_rate,natural,...}}
     * @param array $proposed 目标生效态：{mode, base_platform_rate, lines[]}
     * @param string $changeType 可选：platform/distributor_proxy/rollback_legacy/distributor_merchant
     */
    public static function buildDiff(array $baseline, array $proposed, string $changeType = ''): array
    {
        $bMode = $baseline['mode'] ?? 'legacy';
        $pMode = $proposed['mode'] ?? 'new';
        $legacy = $baseline['legacy'] ?? [];
        $baseLines = [];
        foreach (($baseline['lines'] ?? []) as $l) {
            $baseLines[(int)$l['distributor_uid']] = $l;
        }
        $propLines = [];
        foreach (($proposed['lines'] ?? []) as $l) {
            $propLines[(int)$l['distributor_uid']] = $l;
        }
        $type = $changeType !== '' ? $changeType : (self::changeType($baseline, $proposed) ?? self::TYPE_MERCHANT);

        // ---- 回退旧规则 ----
        if ($pMode === 'legacy') {
            $fromNatural = $bMode === 'new' ? self::naturalView($baseline['base_platform_rate'] ?? 20) : self::naturalView(self::legacyNatural($legacy)['platform_rate']);
            $toNatural = self::naturalView(self::legacyNatural($legacy)['platform_rate']);
            $legacyAttr = self::legacyForDistributor($legacy, 0);
            $hn = '恢复旧规则：平台分润佣金 ' . self::rateText($legacyAttr['platform_rate']) . '% · 分销职人佣金 '
                . self::rateText($legacyAttr['distributor_rate']) . '% · 商户毛利 ' . self::rateText($legacyAttr['merchant_rate'])
                . '%；自然单 平台分润佣金 ' . self::rateText($toNatural['platform_rate']) . '% · 商户毛利 '
                . self::rateText($toNatural['merchant_rate']) . '%';
            return [
                'mode' => ['from' => $bMode, 'to' => 'legacy', 'changed' => $bMode !== 'legacy'],
                'base_platform_rate' => ['from' => round((float)($baseline['base_platform_rate'] ?? 20), 2), 'to' => round((float)($proposed['base_platform_rate'] ?? 20), 2)],
                'natural' => self::edge($fromNatural, $toNatural),
                'lines' => [],
                'legacy_after' => [
                    'platform_rate' => $legacyAttr['platform_rate'],
                    'distributor_rate' => $legacyAttr['distributor_rate'],
                    'merchant_rate' => $legacyAttr['merchant_rate'],
                    'natural' => ['platform_rate' => $toNatural['platform_rate'], 'distributor_rate' => 0.0, 'merchant_rate' => $toNatural['merchant_rate']],
                ],
                'summary' => [
                    'headline' => $hn,
                    'merchant_gross_per_100' => [
                        ['label' => '自然单', 'from' => $fromNatural['merchant_gross_per_100'], 'to' => $toNatural['merchant_gross_per_100']],
                    ],
                ],
                'human' => [$hn, '确认后新订单按旧规则生效 · 历史订单不变'],
                'effective_note' => '确认后新订单按旧规则生效 · 历史订单不变',
            ];
        }

        // ---- 目标为合作线 ----
        $fromNatural = $bMode === 'new'
            ? self::naturalView($baseline['base_platform_rate'] ?? 20)
            : self::naturalView($legacy['natural']['platform_rate'] ?? $legacyNatural($legacy)['platform_rate']);
        $toNatural = self::naturalView($proposed['base_platform_rate'] ?? 20);

        $lines = [];
        $human = [];
        $mg100 = [];
        $orderedUids = array_keys($propLines);
        foreach (($proposed['lines'] ?? []) as $l) {
            $uid = (int)$l['distributor_uid'];
            $to = self::newLineView($l);
            if ($bMode === 'legacy') {
                $fromAttr = self::legacyForDistributor($legacy, $uid);
                $from = [
                    'platform_rate' => $fromAttr['platform_rate'],
                    'distributor_rate' => $fromAttr['distributor_rate'],
                    'merchant_rate' => $fromAttr['merchant_rate'],
                    'merchant_gross_per_100' => self::calcFees(100, $fromAttr['platform_rate'], $fromAttr['distributor_rate'])['merchant_gross'],
                ];
                $action = isset($baseLines[$uid]) ? 'update' : 'add';
                $changed = true; // 模式变化：旧→新，全部线按“现=旧规则”展示
            } else {
                if (isset($baseLines[$uid])) {
                    $from = self::newLineView($baseLines[$uid]);
                    $changed = abs($from['platform_rate'] - $to['platform_rate']) > 1e-9
                        || abs($from['distributor_rate'] - $to['distributor_rate']) > 1e-9;
                    $action = $changed ? 'update' : 'unchanged';
                } else {
                    $from = ['platform_rate' => null, 'distributor_rate' => null, 'merchant_rate' => null, 'merchant_gross_per_100' => null];
                    $changed = true;
                    $action = 'add';
                }
            }
            $name = (string)($l['distributor_name'] ?? ('职人' . $uid));
            $entry = array_merge(
                ['distributor_uid' => $uid, 'distributor_name' => $name, 'action' => $action],
                self::edge($from, $to)
            );
            $lines[] = $entry;
            $mg100[] = ['label' => $name . '线', 'from' => $from['merchant_gross_per_100'], 'to' => $to['merchant_gross_per_100']];

            if ($action === 'add') {
                if ($bMode === 'legacy') {
                    $human[] = $name . '线 新增：平台分润佣金 ' . self::rateText($to['platform_rate']) . '% / 分销职人佣金 '
                        . self::rateText($to['distributor_rate']) . '% / 商户毛利 ' . self::rateText($to['merchant_rate']) . '%'
                        . '（现按旧规则：平台 ' . self::rateText($from['platform_rate']) . '% / 分销职人 '
                        . self::rateText($from['distributor_rate']) . '% / 商户毛利 ' . self::rateText($from['merchant_rate']) . '%）';
                } else {
                    $human[] = $name . '线 新增：平台分润佣金 ' . self::rateText($to['platform_rate']) . '% / 分销职人佣金 '
                        . self::rateText($to['distributor_rate']) . '% / 商户毛利 ' . self::rateText($to['merchant_rate']) . '%';
                }
            } elseif ($action === 'update') {
                $parts = [];
                $pChanged = abs((float)$from['platform_rate'] - (float)$to['platform_rate']) > 1e-9;
                $dChanged = abs((float)$from['distributor_rate'] - (float)$to['distributor_rate']) > 1e-9;
                $mChanged = abs((float)$from['merchant_rate'] - (float)$to['merchant_rate']) > 1e-9;
                if ($pChanged) {
                    $parts[] = '平台分润佣金 ' . self::rateText($from['platform_rate']) . '% → ' . self::rateText($to['platform_rate']) . '%';
                }
                if ($dChanged) {
                    $parts[] = '分销职人佣金 ' . self::rateText($from['distributor_rate']) . '% → ' . self::rateText($to['distributor_rate']) . '%';
                }
                if (!$parts) {
                    $parts[] = '平台分润佣金 ' . self::rateText($to['platform_rate']) . '%';
                    $parts[] = '分销职人佣金 ' . self::rateText($to['distributor_rate']) . '%';
                    $parts[] = '商户毛利 ' . self::rateText($from['merchant_rate']) . '% → ' . self::rateText($to['merchant_rate']) . '%';
                } elseif ($mChanged) {
                    $parts[] = '商户毛利 ' . self::rateText($from['merchant_rate']) . '% → ' . self::rateText($to['merchant_rate']) . '%';
                } else {
                    $parts[] = '商户毛利 ' . self::rateText($to['merchant_rate']) . '% 不变';
                }
                $human[] = $name . '线 ' . implode('，', $parts);
            }
        }
        // 删除线（仅新→新；旧规则基线无“生效线”）
        if ($bMode === 'new') {
            foreach ($baseLines as $uid => $bl) {
                if (isset($propLines[$uid])) {
                    continue;
                }
                $from = self::newLineView($bl);
                $name = (string)($bl['distributor_name'] ?? ('职人' . $uid));
                $lines[] = array_merge(
                    ['distributor_uid' => $uid, 'distributor_name' => $name, 'action' => 'remove'],
                    self::edge($from, ['platform_rate' => null, 'distributor_rate' => null, 'merchant_rate' => null, 'merchant_gross_per_100' => null])
                );
                $human[] = $name . '线 删除（原 平台分润佣金 ' . self::rateText($from['platform_rate']) . '% / 分销职人佣金 '
                    . self::rateText($from['distributor_rate']) . '% / 商户毛利 ' . self::rateText($from['merchant_rate']) . '%）';
            }
        }
        $mg100[] = ['label' => '自然单', 'from' => $fromNatural['merchant_gross_per_100'], 'to' => $toNatural['merchant_gross_per_100']];

        // 摘要文案
        $humanHead = [];
        if ($bMode === 'legacy') {
            $humanHead[] = '旧规则 → 合作线';
        }
        if (abs($fromNatural['platform_rate'] - $toNatural['platform_rate']) > 1e-9) {
            $humanHead[] = '自然单 平台分润佣金 ' . self::rateText($fromNatural['platform_rate']) . '% → '
                . self::rateText($toNatural['platform_rate']) . '%，商户毛利 ' . self::rateText($fromNatural['merchant_rate']) . '% → '
                . self::rateText($toNatural['merchant_rate']) . '%';
        }
        if ($humanHead) {
            $human = array_merge($humanHead, $human);
        }
        $propNames = [];
        $propDist = [];
        $propMer = [];
        foreach (($proposed['lines'] ?? []) as $l) {
            $v = self::newLineView($l);
            $n = (string)($l['distributor_name'] ?? ('职人' . (int)$l['distributor_uid']));
            $propNames[] = $n . self::rateText($v['distributor_rate']) . '%';
            $propDist[] = $n . self::rateText($v['platform_rate']) . '%';
            $propMer[] = $n . self::rateText($v['merchant_rate']) . '%';
        }
        $headline = '平台分润佣金 ' . self::rateText($toNatural['platform_rate']) . '%（自然单）';
        if ($propDist) {
            $headline .= '；线内平台分润佣金 ' . implode(' · ', $propDist);
        }
        $headline .= '；分销职人佣金 ' . ($propNames ? implode(' · ', $propNames) : '无') . '；商户毛利 ' . ($propMer ? implode(' · ', $propMer) . ' · ' : '') . '自然单 ' . self::rateText($toNatural['merchant_rate']) . '%';

        return [
            'mode' => ['from' => $bMode, 'to' => 'new', 'changed' => $bMode !== 'new'],
            'base_platform_rate' => [
                'from' => round((float)($baseline['base_platform_rate'] ?? 20), 2),
                'to' => round((float)($proposed['base_platform_rate'] ?? 20), 2),
                'changed' => abs((float)($baseline['base_platform_rate'] ?? 20) - (float)($proposed['base_platform_rate'] ?? 20)) > 1e-9,
            ],
            'natural' => self::edge($fromNatural, $toNatural),
            'lines' => $lines,
            'summary' => [
                'headline' => $headline,
                'merchant_gross_per_100' => $mg100,
            ],
            'human' => $human,
            'effective_note' => $type === self::TYPE_ROLLBACK ? '确认后新订单按旧规则生效 · 历史订单不变' : '确认后新订单生效 · 历史订单不变',
        ];
    }

    private static function edge(array $from, array $to): array
    {
        $out = [];
        foreach (['platform_rate', 'distributor_rate', 'merchant_rate', 'merchant_gross_per_100'] as $k) {
            $out[$k] = ['from' => $from[$k] ?? null, 'to' => $to[$k] ?? null];
        }
        return $out;
    }

    // ==================================================================
    // 来源 / 文案
    // ==================================================================

    /**
     * 快照来源类型与展示文案（账单“分销职人佣金/来源”列）
     * @return array{type:string,text:string}
     */
    public static function sourceInfo(array $row): array
    {
        $profitLine = (string)($row['profit_line'] ?? '');
        // 两线口径（fix wave 2 · E1）：profit_line=alliance → 联盟内单；natural → 自然单；
        // 旧快照 profit_line=''（含历史 20/80 / V4 / legacy）统一定为「历史快照」（不再出现旧线别词）。
        if ($profitLine === 'alliance') {
            return ['type' => 'alliance', 'text' => '联盟内单'];
        }
        if ($profitLine === 'natural') {
            return ['type' => 'natural', 'text' => '自然单'];
        }
        return ['type' => 'legacy', 'text' => '历史快照'];
    }

    /**
     * 统一读取快照 distribute_json 的分配行（兼容两种结构）：
     *   - 两线新结构 {calc_version, profit_line, items:[...], platform:{rate,cents,amount}, merchant:{...}, ...}
     *     → platform 行 + items 行 + merchant 行（联盟单 items 已含 deal_merchant=成交商户段，不再重复计 merchant）；
     *   - 旧结构（行列表 / {lines:[...]}）→ 原样逐行读取。
     * @return array<int,array{role_key:string,role_name:string,amount:float,cents:int}>
     */
    public static function distributeLegs($dist): array
    {
        if (!is_array($dist)) {
            return [];
        }
        $names = [
            'platform' => '平台', 'merchant' => '商户',
            'bind_merchant' => '绑定商户', 'deal_merchant' => '成交商户',
        ];
        $isLines = !array_is_list($dist) && array_key_exists('items', $dist) && is_array($dist['items']);
        if ($isLines) {
            $legs = [];
            if (isset($dist['platform']) && is_array($dist['platform'])) {
                $cents = isset($dist['platform']['cents'])
                    ? (int)$dist['platform']['cents'] : self::toCents($dist['platform']['amount'] ?? 0);
                $legs[] = ['role_key' => 'platform', 'role_name' => '平台', 'amount' => self::fromCents($cents), 'cents' => $cents];
            }
            $dealCovered = false;
            foreach ($dist['items'] as $it) {
                if (!is_array($it)) continue;
                $rk = (string)($it['role_key'] ?? '');
                if ($rk === '') continue;
                $cents = isset($it['cents']) ? (int)$it['cents'] : self::toCents($it['amount'] ?? 0);
                if ($rk === 'deal_merchant') {
                    $dealCovered = true;
                }
                $legs[] = [
                    'role_key' => $rk,
                    'role_name' => $names[$rk] ?? (ProfitRuleRepository::ROLE_NAMES[$rk] ?? $rk),
                    'amount' => self::fromCents($cents),
                    'cents' => $cents,
                ];
            }
            if (!$dealCovered && isset($dist['merchant']) && is_array($dist['merchant'])) {
                $cents = isset($dist['merchant']['cents'])
                    ? (int)$dist['merchant']['cents'] : self::toCents($dist['merchant']['amount'] ?? 0);
                $legs[] = ['role_key' => 'merchant', 'role_name' => '商户', 'amount' => self::fromCents($cents), 'cents' => $cents];
            }
            return $legs;
        }
        // 旧结构：行列表（或 {lines:[...]}）
        $list = isset($dist['lines']) && is_array($dist['lines']) ? $dist['lines'] : $dist;
        $legs = [];
        foreach ((array)$list as $row) {
            if (!is_array($row)) continue;
            $rk = (string)($row['role_key'] ?? $row['key'] ?? '');
            if ($rk === '') continue;
            $cents = (isset($row['cents']) && is_numeric($row['cents']))
                ? (int)round((float)$row['cents']) : self::toCents($row['amount'] ?? 0);
            $legs[] = [
                'role_key' => $rk,
                'role_name' => (string)($row['role_name'] ?? $rk),
                'amount' => self::fromCents($cents),
                'cents' => $cents,
            ];
        }
        return $legs;
    }

    /** 结算/单笔公式中文 */
    public static function settleHuman(string $sourceText, float $gross, float $pRate, float $pFee, float $dRate, float $dFee, float $merchant): string
    {
        return $sourceText . '：每单毛利 ' . self::moneyText($gross) . '；平台分润佣金 ' . self::rateText($pRate) . '% = '
            . self::moneyText($pFee) . '；分销职人佣金 ' . self::rateText($dRate) . '% = ' . self::moneyText($dFee)
            . '；商户毛利 ' . self::moneyText($merchant);
    }

    /** 平台发送/催办话术（商户端禁用词 0：不出现 方案/版本/服务期/审核/超管/留痕/回执） */
    public static function changeScript(array $change, array $diff, string $confirmUrl = ''): string
    {
        $mer = (string)($change['mer_name'] ?? '');
        $lines = [];
        foreach (($diff['human'] ?? []) as $h) {
            if (mb_strpos($h, '确认后') !== false || mb_strpos($h, '旧规则 → 合作线') !== false) {
                continue;
            }
            $lines[] = $h;
        }
        $mg = $diff['summary']['merchant_gross_per_100'] ?? [];
        $mgText = [];
        foreach ($mg as $m) {
            $to = $m['to'] === null ? '—' : '¥' . self::moneyText($m['to']);
            $from = $m['from'] === null ? '—' : '¥' . self::moneyText($m['from']);
            $mgText[] = $m['label'] . ' ' . $to . '（现 ' . $from . '）';
        }
        $text = '【每食达】' . $mer . ' 分润调整待您确认：' . implode('；', $lines);
        if ($mgText) {
            $text .= '。卖100元毛利，商户毛利：' . implode('、', $mgText);
        }
        $text .= '。确认后新订单生效，历史订单不变。';
        if ($confirmUrl !== '') {
            $text .= ' 确认入口：' . $confirmUrl;
        }
        return $text;
    }

    public static function isDuplicateKey(\Throwable $e): bool
    {
        $msg = $e->getMessage();
        if (strpos($msg, 'Duplicate entry') !== false || stripos($msg, 'UNIQUE constraint failed') !== false) {
            return true;
        }
        if ($e instanceof \PDOException) {
            $code = (string)$e->getCode();
            if ($code === '23000' || $code === '23505') {
                return true;
            }
            $info = $e->errorInfo ?? [];
            if (($info[1] ?? 0) === 1062) {
                return true;
            }
        }
        return false;
    }
}
