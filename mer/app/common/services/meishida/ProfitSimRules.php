<?php
// +----------------------------------------------------------------------
// | 每食达 · 分润/提成测算（1.0.269）· 纯规则 / 模板 / 校验
// | 范围：
// |   B1 业务员提成测算：入参归一 + 规则试算（公式与结算同源：见 StaffCommissionRepository::buildOne
// |      与 ProfitSimRules::staffAmountFor；不读库、不写库）+ 规则模板 + AI 输出校验；
// |   B2 分润规则试算：入参归一 + 规则模板 + AI payload + AI 输出校验（金额由 V2 引擎计算，本类不参与分配）；
// | 本类无框架 / DB / 网络依赖，供单测直接 require。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

class ProfitSimRules
{
    const RULE_VERSION = '1.0.269';
    const PROMPT_VERSION = 'profit-sim-v1';
    const TEMPLATE_VERSION = 'profit-sim-tpl-v1';

    const AI_MAX_CHARS_STAFF = 220;
    const AI_MAX_CHARS_RULE = 340;
    const TEMPLATE_MAX_STAFF = 260;
    const TEMPLATE_MAX_RULE = 300;

    const MAX_AMOUNT = 1000000.0;
    const MAX_MONTHLY_ORDERS = 1000000;
    const MAX_COMPARE = 5;
    const STAFF_COMPARE_DEFAULT = [5.0, 10.0];
    const MAX_SUBJECTS = 10;

    /** 业务员比例输入范围（0–100；保存上限以后端 limit 为准；越界只告警、不静默放行） */
    const RATIO_MIN = 0.0;
    const RATIO_MAX = 100.0;

    // ==================================================================
    // 通用：格式化 / 清洗 / JSON / 脱敏
    // ==================================================================

    public static function fmtMoney($v): string
    {
        return number_format((float)$v, 2, '.', '');
    }

    /** 百分比/数字展示：去掉多余的 0（10.00 → 10；10.50 → 10.5） */
    public static function fmtNum($v): string
    {
        $f = round((float)$v, 2);
        $s = number_format($f, 2, '.', '');
        $s = rtrim(rtrim($s, '0'), '.');
        return $s === '' ? '0' : $s;
    }

    private static function num($v): ?float
    {
        if (is_int($v) || is_float($v)) {
            $f = (float)$v;
            return is_finite($f) ? $f : null;
        }
        if (is_string($v)) {
            $s = trim($v);
            if ($s === '') return null;
            $s = str_replace([',', '，', '¥', '￥', '%', ' '], '', $s);
            if (!is_numeric($s)) return null;
            $f = (float)$s;
            return is_finite($f) ? $f : null;
        }
        return null;
    }

    private static function intOf($v, int $default = 0): int
    {
        $f = self::num($v);
        if ($f === null) return $default;
        return (int)round($f);
    }

    public static function cleanText(string $t): string
    {
        $t = str_replace(['**', '__', '`', "\r", "\n", "\t"], ['', '', '', ' ', ' ', ' '], $t);
        $t = preg_replace('/\s+/u', ' ', $t);
        $t = (string)$t;
        $t = preg_replace('/^[\s"\'“”‘’]+|[\s"\'“”‘’]+$/u', '', $t);
        return trim((string)$t);
    }

    /** 宽松 JSON 解析（去代码块/首尾杂质） */
    public static function parseJsonLoose(string $content): ?array
    {
        $text = trim($content);
        $text = preg_replace('/^```(?:json)?\s*/i', '', $text);
        $text = preg_replace('/\s*```$/', '', (string)$text);
        $text = trim((string)$text);
        $start = strpos($text, '{');
        $end = strrpos($text, '}');
        if ($start === false || $end === false || $end <= $start) return null;
        $j = json_decode(substr($text, $start, $end - $start + 1), true);
        return is_array($j) ? $j : null;
    }

    /** PII / 联系方式扫描（AI 入参 + 输出；命中即拒绝） */
    public static function scanPii(string $text): array
    {
        $hits = [];
        if (preg_match('/(?:^|\D)1[3-9]\d{9}(?!\d)/', $text)) $hits[] = 'phone';
        if (preg_match('/https?:\/\/[^\s，。；、）)】\]"\'<>]+/i', $text)) $hits[] = 'url';
        if (preg_match('/[\w.+-]+@[\w-]+\.[\w.]+/', $text)) $hits[] = 'email';
        if (preg_match('/(?:微信号?|wechat|wx)\s*[:：]?\s*[A-Za-z][A-Za-z0-9_-]{4,}/i', $text)) $hits[] = 'wechat';
        if (preg_match('/(?:^|\D)\d{17}[\dXx](?!\d)/', $text)) $hits[] = 'idcard';
        return $hits;
    }

    /** 禁词：收益承诺 / 绝对化 / 竞品行情（不拦「不构成承诺」类否定表述，故不把「承诺」「保证」单字入列） */
    private static function hasBannedClaim(string $text): bool
    {
        $patterns = [
            '/稳赚|必赚|躺赚|包赚|零风险|闭眼|保证收益|收益保证|保证月入|保底收益|收益保底|躺赚不赔/u',
            '/月入|月赚|净利润翻倍|翻倍收益|稳赚不赔/u',
            '/一定能|肯定能|必然能|绝对能|绝对稳|绝对安全/u',
            '/竞品|竞争对手|对手价|同行价|同行情报|竞对/u',
        ];
        foreach ($patterns as $p) {
            if (preg_match($p, $text)) return true;
        }
        return false;
    }

    /** 递归收集数值叶子（用于 AI 数字白名单） */
    public static function collectNumbers($data, array &$out): void
    {
        if (is_array($data)) {
            foreach ($data as $v) self::collectNumbers($v, $out);
            return;
        }
        if (is_int($data) || is_float($data)) {
            $f = (float)$data;
            if (is_finite($f)) $out[] = $f;
            return;
        }
        if (is_string($data)) {
            if (preg_match('/^-?\d+(?:\.\d+)?$/', trim($data))) {
                $f = (float)trim($data);
                if (is_finite($f)) $out[] = $f;
            }
        }
    }

    /** 归一化数字 token（去逗号、去尾零） */
    public static function normNumberToken(string $tok): string
    {
        $tok = str_replace(',', '', trim($tok));
        if ($tok === '' || !is_numeric($tok)) return '';
        $f = round((float)$tok, 4);
        $s = number_format($f, 4, '.', '');
        $s = rtrim(rtrim($s, '0'), '.');
        if ($s === '-0') $s = '0';
        return $s === '' ? '0' : $s;
    }

    /**
     * 数字白名单校验：AI 文案中出现的每个数字都必须能在给定 payload 中找到（含 100/0 与「保留 2 位」等价形式）。
     * @param array $payload 传给模型的事实/结果（不含 uid/PII）
     */
    private static function numbersAllowed(string $full, array $payload): bool
    {
        $allowed = [];
        $nums = [];
        self::collectNumbers($payload, $nums);
        $nums[] = 100.0;
        $nums[] = 0.0;
        $nums[] = 1.0;
        $nums[] = 2.0;
        foreach ($nums as $n) {
            $allowed[self::normNumberToken((string)$n)] = true;
            // 百分比/金额常见等价写法：整数部分、两位小数
            $allowed[self::normNumberToken(number_format((float)$n, 2, '.', ''))] = true;
            $allowed[self::normNumberToken(number_format((float)$n, 1, '.', ''))] = true;
            $allowed[self::normNumberToken(number_format((float)$n, 0, '.', ''))] = true;
        }
        if (preg_match_all('/\d+(?:\.\d+)?/', $full, $m)) {
            foreach ($m[0] as $tok) {
                $norm = self::normNumberToken($tok);
                if ($norm !== '' && !isset($allowed[$norm])) return false;
            }
        }
        return true;
    }

    // ==================================================================
    // B1 · 业务员提成：纯金额函数（与结算同源）
    // ==================================================================

    /**
     * 提成金额纯函数（唯一公式实现；结算 buildOne 与试算共用）：
     *   ① rate 硬上限钳制：rate > max_rate_per_staff(默认 30) → 取 30；
     *   ② 金额 = round(G × rate / 100, 2)（可选退款比例折减，结算用）；
     *   ③ 订单级上限 = round(max(0, 商户留存) × max_ratio_of_retention(默认 0.5), 2)；
     *   ④ 金额 ≤ 上限；<0 归 0。
     * @return array{rate:float,rate_capped:bool,cap_amount:float,amount:float,cap_hit:bool}
     */
    public static function staffAmountFor(float $profit, float $retention, float $ratio, array $cfg, float $refundRatio = 0.0): array
    {
        $rateValue = round($ratio, 2);
        $rateCapped = false;
        $maxRatePerStaff = (float)($cfg['max_rate_per_staff'] ?? 30);
        if ($rateValue > $maxRatePerStaff) {
            $rateValue = round($maxRatePerStaff, 2);
            $rateCapped = true;
        }
        $capBase = max(0.0, $retention);
        $capAmount = round($capBase * (float)($cfg['max_ratio_of_retention'] ?? 0.5), 2);
        $amount = round($profit * $rateValue / 100, 2);
        if ($refundRatio > 0) $amount = round($amount * (1 - $refundRatio), 2);
        $capHit = false;
        if ($amount > $capAmount) {
            $amount = $capAmount;
            $capHit = true;
        }
        if ($amount < 0) $amount = 0.0;
        return [
            'rate' => $rateValue,
            'rate_capped' => $rateCapped,
            'cap_amount' => $capAmount,
            'amount' => $amount,
            'cap_hit' => $capHit,
        ];
    }

    // ==================================================================
    // B1 · 入参归一
    // ==================================================================

    /**
     * @return array{ok:bool,error:string,facts:array}
     */
    public static function normalizeStaffRequest(array $raw): array
    {
        $orderAmount = self::num($raw['order_amount'] ?? null);
        if ($orderAmount === null) return ['ok' => false, 'error' => '请输入有效的订单金额/客单价（元）', 'facts' => []];
        if ($orderAmount < 0.01 || $orderAmount > self::MAX_AMOUNT) {
            return ['ok' => false, 'error' => '订单金额需在 0.01–1000000 元之间', 'facts' => []];
        }
        $costAmount = self::num($raw['cost_amount'] ?? null);
        if ($costAmount === null) return ['ok' => false, 'error' => '请输入有效的成本金额（元）', 'facts' => []];
        if ($costAmount < 0 || $costAmount > self::MAX_AMOUNT) {
            return ['ok' => false, 'error' => '成本金额需在 0–1000000 元之间', 'facts' => []];
        }
        $costModule = self::num($raw['cost_module_amount'] ?? 0);
        if ($costModule === null || $costModule < 0 || $costModule > self::MAX_AMOUNT) {
            return ['ok' => false, 'error' => '成本模块需在 0–1000000 元之间', 'facts' => []];
        }
        $ratio = self::num($raw['ratio'] ?? null);
        if ($ratio === null) return ['ok' => false, 'error' => '请输入业务员比例（0–100%）', 'facts' => []];
        if ($ratio < self::RATIO_MIN || $ratio > self::RATIO_MAX) {
            return ['ok' => false, 'error' => '业务员比例需在 0–100% 之间', 'facts' => []];
        }
        $monthly = self::num($raw['monthly_orders'] ?? 0);
        if ($monthly === null || $monthly < 0 || $monthly > self::MAX_MONTHLY_ORDERS) {
            return ['ok' => false, 'error' => '月订单量需在 0–1000000 之间', 'facts' => []];
        }
        $staffUid = max(0, self::intOf($raw['staff_uid'] ?? 0));

        $compare = self::STAFF_COMPARE_DEFAULT;
        if (array_key_exists('compare_ratios', $raw) && is_array($raw['compare_ratios'])) {
            $compare = [];
            foreach ($raw['compare_ratios'] as $r) {
                $f = self::num($r);
                if ($f === null) continue;
                if ($f < 0 || $f > 100) continue;
                $f = round($f, 2);
                if (!in_array($f, $compare, true)) $compare[] = $f;
                if (count($compare) >= self::MAX_COMPARE) break;
            }
        }

        return ['ok' => true, 'error' => '', 'facts' => [
            'order_amount' => round($orderAmount, 2),
            'cost_amount' => round($costAmount, 2),
            'cost_module_amount' => round($costModule, 2),
            'ratio' => round($ratio, 2),
            'monthly_orders' => (int)round($monthly),
            'compare_ratios' => $compare,
            'staff_uid' => $staffUid,
        ]];
    }

    // ==================================================================
    // B1 · 试算（纯函数；limit 来自 StaffCommissionRepository::rateLimit，cfg 来自 config）
    // ==================================================================

    /**
     * @param array $facts  normalizeStaffRequest()['facts']
     * @param array $limit  StaffCommissionRepository::rateLimit() 返回
     * @param array $cfg    StaffCommissionRepository::config() 返回
     * @return array calc
     */
    public static function staffCalc(array $facts, array $limit, array $cfg): array
    {
        $orderAmount = round((float)$facts['order_amount'], 2);
        $costAmount = round((float)$facts['cost_amount'], 2);
        $costModule = round((float)($facts['cost_module_amount'] ?? 0), 2);
        $gross = round($orderAmount - $costAmount - $costModule, 2);
        $ratioInput = round((float)$facts['ratio'], 2);
        $orders = max(0, (int)($facts['monthly_orders'] ?? 0));

        $retentionRate = round((float)($limit['retention_rate'] ?? 0), 2);
        $roleRateTotal = round(max(0.0, 100.0 - $retentionRate), 2);
        $maxRatioOfRetention = (float)($cfg['max_ratio_of_retention'] ?? 0.5);
        $maxRatePerStaff = (float)($cfg['max_rate_per_staff'] ?? 30);
        $capRate = round((float)($limit['cap_rate'] ?? 0), 4);
        $maxRate = round((float)($limit['max_rate'] ?? 0), 4);
        $allocated = round((float)($limit['allocated'] ?? 0), 2);
        $allocatedTotal = round((float)($limit['allocated_total'] ?? $allocated), 2);
        $remaining = round(max(0.0, $capRate - $allocated), 2);
        $ratioMaxAllowed = round(max(0.0, min($maxRate, $remaining)), 2);

        $warnings = [];
        $checks = [];

        // 越界判定（按输入值）：保存校验 = ratio ≤ max_rate 且 allocated+ratio ≤ cap_rate
        $overPerStaff = $ratioInput > $maxRate + 0.0001;
        $overStoreCap = ($allocated + $ratioInput) > $capRate + 0.0001;

        $effective = $ratioInput;
        if ($overPerStaff) $effective = $maxRate;
        if ($overStoreCap) $effective = min($effective, $remaining);
        $effective = round(max(0.0, $effective), 2);
        $ratioCapped = abs($effective - $ratioInput) > 0.0001;
        $capReason = '';
        if ($overPerStaff && $overStoreCap) $capReason = 'per_staff_max+store_cap';
        elseif ($overPerStaff) $capReason = 'per_staff_max';
        elseif ($overStoreCap) $capReason = 'store_cap';

        if ($overPerStaff) {
            $warnings[] = ['code' => 'ratio_over_per_staff_max', 'level' => 'warn',
                'message' => '单销售员提成率上限 ' . self::fmtNum($maxRate) . '%（硬上限 ' . self::fmtNum($maxRatePerStaff)
                    . '%，留存率 ' . self::fmtNum($retentionRate) . '% × ' . self::fmtNum($maxRatioOfRetention * 100)
                    . '%），当前 ' . self::fmtNum($ratioInput) . '% 保存会被后端拒绝；试算按 ' . self::fmtNum($effective) . '% 计'];
        }
        if ($overStoreCap) {
            $warnings[] = ['code' => 'ratio_over_store_cap', 'level' => 'warn',
                'message' => '本品牌业务员提成合计上限 ' . self::fmtNum($capRate) . '%（留存率 ' . self::fmtNum($retentionRate)
                    . '% × ' . self::fmtNum($maxRatioOfRetention * 100) . '%），其他业务员已分配 ' . self::fmtNum($allocated)
                    . '%，本次最多 ' . self::fmtNum($remaining) . '%；当前 ' . self::fmtNum($ratioInput)
                    . '% 保存会被后端拒绝，试算按 ' . self::fmtNum($effective) . '% 计'];
        }
        if ($ratioInput > 0 && $effective <= 0.0001) {
            $warnings[] = ['code' => 'no_remaining_cap', 'level' => 'warn',
                'message' => '本品牌已分配比例已达上限，剩余可分配为 0%，本次试算业务员所得按 ¥0 计'];
        }

        // 金额（与结算同源：ProfitSimRules::staffAmountFor）
        $roleShare = 0.0;
        $retentionBefore = 0.0;
        $staffAmount = 0.0;
        $merchantRetain = 0.0;
        $orderCapAmount = 0.0;
        $orderCapHit = false;
        $wantAmount = 0.0;
        $isNegative = $gross <= 0;

        if (!$isNegative) {
            $retentionBefore = round($gross * $retentionRate / 100, 2);
            $roleShare = round($gross - $retentionBefore, 2);
            $wantAmount = round($gross * $effective / 100, 2);
            $computed = self::staffAmountFor($gross, $retentionBefore, $effective, $cfg);
            $staffAmount = round($computed['amount'], 2);
            $orderCapAmount = round($computed['cap_amount'], 2);
            $orderCapHit = (bool)$computed['cap_hit'] || (bool)$computed['rate_capped'];
            $merchantRetain = round($retentionBefore - $staffAmount, 2);
            if ($computed['cap_hit']) {
                $warnings[] = ['code' => 'order_cap_capped', 'level' => 'warn',
                    'message' => '订单级上限 = 品牌留存 ¥' . self::fmtMoney($retentionBefore) . ' × '
                        . self::fmtNum($maxRatioOfRetention * 100) . '% = ¥' . self::fmtMoney($orderCapAmount)
                        . '，应发 ¥' . self::fmtMoney($wantAmount) . ' → 实发 ¥' . self::fmtMoney($staffAmount)];
            }
            if ($computed['rate_capped']) {
                $warnings[] = ['code' => 'rate_hard_capped', 'level' => 'warn',
                    'message' => '提成率超过硬上限 ' . self::fmtNum($maxRatePerStaff) . '%，已按上限计'];
            }
        } else {
            $retentionBefore = $gross;
            $roleShare = 0.0;
            $merchantRetain = $gross;
            $staffAmount = 0.0;
            $orderCapAmount = 0.0;
            $warnings[] = ['code' => 'negative_profit', 'level' => 'warn',
                'message' => '订单毛利 G = ¥' . self::fmtMoney($gross) . '（≤0），业务员提成按 ¥0 计，负毛利由商户承担（与结算口径一致）'];
        }

        $totalRatio = round($roleRateTotal + $effective, 2);
        $inputTotalRatio = round($roleRateTotal + $ratioInput, 2);
        $over100 = $inputTotalRatio > 100.0001;
        if ($over100) {
            $warnings[] = ['code' => 'total_over_100', 'level' => 'warn',
                'message' => '角色分润 ' . self::fmtNum($roleRateTotal) . '% + 业务员 ' . self::fmtNum($ratioInput)
                    . '% = ' . self::fmtNum($inputTotalRatio) . '% 超过 100%（无法保存）'];
        }

        // 对比方案（与主方案同一公式/同一上限，不读库）
        $compare = [];
        $compareRatios = (array)($facts['compare_ratios'] ?? self::STAFF_COMPARE_DEFAULT);
        foreach ($compareRatios as $r) {
            $r = round((float)$r, 2);
            $eff = $r;
            $over1 = $r > $maxRate + 0.0001;
            $over2 = ($allocated + $r) > $capRate + 0.0001;
            if ($over1) $eff = $maxRate;
            if ($over2) $eff = min($eff, $remaining);
            $eff = round(max(0.0, $eff), 2);
            if ($isNegative) {
                $amt = 0.0;
                $capHit = false;
                $capAmt = 0.0;
                $mRetain = $gross;
            } else {
                $c = self::staffAmountFor($gross, $retentionBefore, $eff, $cfg);
                $amt = round($c['amount'], 2);
                $capHit = (bool)$c['cap_hit'] || (bool)$c['rate_capped'];
                $capAmt = round($c['cap_amount'], 2);
                $mRetain = round($retentionBefore - $amt, 2);
            }
            $compare[] = [
                'ratio' => $r,
                'effective_ratio' => $eff,
                'capped' => abs($eff - $r) > 0.0001,
                'staff_amount' => $amt,
                'staff_monthly' => $orders > 0 ? round($amt * $orders, 2) : null,
                'merchant_retain' => $mRetain,
                'merchant_monthly' => $orders > 0 ? round($mRetain * $orders, 2) : null,
                'order_cap_amount' => $capAmt,
                'order_cap_hit' => $capHit,
            ];
        }

        // 月度（orders=0 → 不估算，返回 null）
        $monthly = [
            'orders' => $orders,
            'gross' => $orders > 0 ? round($gross * $orders, 2) : null,
            'role_share' => $orders > 0 ? round($roleShare * $orders, 2) : null,
            'staff' => $orders > 0 ? round($staffAmount * $orders, 2) : null,
            'merchant_retain' => $orders > 0 ? round($merchantRetain * $orders, 2) : null,
        ];

        // 校验清单（页面逐项展示；均按输入值判断是否可保存）
        $checks[] = ['code' => 'gross_positive', 'label' => '毛利为正', 'ok' => !$isNegative,
            'message' => '毛利池 G = 客单价 ¥' . self::fmtMoney($orderAmount) . ' − 成本 ¥' . self::fmtMoney($costAmount)
                . ' − 成本模块 ¥' . self::fmtMoney($costModule) . ' = ¥' . self::fmtMoney($gross)];
        $checks[] = ['code' => 'per_staff_max', 'label' => '单销售员上限', 'ok' => !$overPerStaff,
            'message' => '单销售员上限 ' . self::fmtNum($maxRate) . '%（硬上限 ' . self::fmtNum($maxRatePerStaff)
                . '%，留存率 ' . self::fmtNum($retentionRate) . '% × ' . self::fmtNum($maxRatioOfRetention * 100)
                . '%）；输入 ' . self::fmtNum($ratioInput) . '%' . ($overPerStaff ? ' → 超出，保存会被拒绝' : ' → 符合')];
        $checks[] = ['code' => 'store_cap', 'label' => '本品牌合计上限', 'ok' => !$overStoreCap,
            'message' => '本品牌合计上限 ' . self::fmtNum($capRate) . '%，其他业务员已分配 ' . self::fmtNum($allocated)
                . '%，剩余 ' . self::fmtNum($remaining) . '%；本次 ' . self::fmtNum($ratioInput) . '%'
                . ($overStoreCap ? ' → 超出，保存会被拒绝' : ' → 符合')];
        $checks[] = ['code' => 'total_le_100', 'label' => '合计比例 ≤ 100%', 'ok' => !$over100,
            'message' => '角色分润 ' . self::fmtNum($roleRateTotal) . '% + 业务员 ' . self::fmtNum($ratioInput)
                . '%（输入）= ' . self::fmtNum($inputTotalRatio) . '%' . ($over100 ? ' → 超过 100%' : ' → 符合')
                . '；按生效比例 ' . self::fmtNum($effective) . '% 合计 ' . self::fmtNum($totalRatio) . '%'];
        $checks[] = ['code' => 'order_cap', 'label' => '订单级上限', 'ok' => !$orderCapHit,
            'message' => $isNegative ? '毛利 ≤ 0，提成按 ¥0 计'
                : '订单级上限 = 留存 ¥' . self::fmtMoney($retentionBefore) . ' × ' . self::fmtNum($maxRatioOfRetention * 100)
                    . '% = ¥' . self::fmtMoney($orderCapAmount) . '；应发 ¥' . self::fmtMoney($wantAmount)
                    . '，实发 ¥' . self::fmtMoney($staffAmount) . ($orderCapHit ? ' → 已封顶' : ' → 未触发')];

        return [
            'base' => [
                'order_amount' => $orderAmount,
                'cost_amount' => $costAmount,
                'cost_module_amount' => $costModule,
                'gross_profit' => $gross,
            ],
            'rule' => [
                'rule_id' => (int)($limit['rule_id'] ?? 0),
                'rule_name' => (string)($limit['rule_name'] ?? ''),
                'retention_rate' => $retentionRate,
                'role_rate_total' => $roleRateTotal,
                'rate_base' => 'order_profit',
                'rate_base_text' => '按订单毛利',
            ],
            'ratio' => [
                'input' => $ratioInput,
                'effective' => $effective,
                'capped' => $ratioCapped,
                'cap_reason' => $capReason,
            ],
            'staff' => [
                'ratio' => $effective,
                'amount' => $staffAmount,
                'monthly' => $monthly['staff'],
                'order_cap_amount' => $orderCapAmount,
                'order_cap_hit' => $orderCapHit,
            ],
            'merchant' => [
                'role_share' => $roleShare,
                'retention_before_staff' => $retentionBefore,
                'retention_after_staff' => $merchantRetain,
                'monthly' => $monthly['merchant_retain'],
            ],
            'total' => [
                'role_rate_total' => $roleRateTotal,
                'staff_ratio' => $effective,
                'total_ratio' => $totalRatio,
                'merchant_ratio' => round(max(0.0, $retentionRate - $effective), 2),
                'input_total_ratio' => $inputTotalRatio,
                'input_over_100' => $over100,
                'over_100' => ($roleRateTotal + $effective) > 100.0001,
            ],
            'limits' => [
                'retention_rate' => $retentionRate,
                'cap_rate' => $capRate,
                'max_rate' => $maxRate,
                'max_rate_per_staff' => $maxRatePerStaff,
                'max_ratio_of_retention' => $maxRatioOfRetention,
                'allocated' => $allocated,
                'allocated_total' => $allocatedTotal,
                'remaining' => $remaining,
                'ratio_max_allowed' => $ratioMaxAllowed,
            ],
            'compare' => $compare,
            'monthly' => $monthly,
            'checks' => $checks,
            'warnings' => $warnings,
        ];
    }

    // ==================================================================
    // B1 · 规则模板 / AI prompt / AI 校验
    // ==================================================================

    public static function staffTemplate(array $calc, array $facts): string
    {
        $g = (float)$calc['base']['gross_profit'];
        $ratioIn = (float)$calc['ratio']['input'];
        $eff = (float)$calc['ratio']['effective'];
        $capped = !empty($calc['ratio']['capped']);
        $orders = (int)($facts['monthly_orders'] ?? 0);

        if ($g <= 0) {
            $text = '按客单价 ¥' . self::fmtMoney($calc['base']['order_amount']) . '、成本 ¥' . self::fmtMoney($calc['base']['cost_amount'])
                . '（含成本模块 ¥' . self::fmtMoney($calc['base']['cost_module_amount']) . '），毛利池 G = ¥' . self::fmtMoney($g)
                . '（≤0），业务员提成按 ¥0 计，负毛利由商户承担。';
            $note = '建议先核对成本或客单价，不要在负毛利订单上设置提成；试算仅参考，实际以结算结果为准';
        } else {
            $staffTxt = '业务员比例 ' . self::fmtNum($ratioIn) . '%'
                . ($capped ? '（超出本店可设上限，试算按 ' . self::fmtNum($eff) . '% 计，按原值保存会被后端拒绝）' : '')
                . '：每单业务员约 ¥' . self::fmtMoney($calc['staff']['amount'])
                . '，商户留存约 ¥' . self::fmtMoney($calc['merchant']['retention_after_staff'])
                . '，角色分润约 ¥' . self::fmtMoney($calc['merchant']['role_share']) . '。';
            $monthlyTxt = '';
            if ($orders > 0) {
                $monthlyTxt = '月订单 ' . $orders . ' 单时：业务员约 ¥' . self::fmtMoney($calc['monthly']['staff'])
                    . '，商户留存约 ¥' . self::fmtMoney($calc['monthly']['merchant_retain']) . '。';
            }
            $text = '按客单价 ¥' . self::fmtMoney($calc['base']['order_amount']) . '、成本 ¥' . self::fmtMoney($calc['base']['cost_amount'])
                . '（含成本模块 ¥' . self::fmtMoney($calc['base']['cost_module_amount']) . '），毛利池 G = ¥' . self::fmtMoney($g) . '。'
                . $staffTxt . $monthlyTxt;
            $note = '提成按订单毛利的比例计提、从商户留存支出；试算未计退款/自购/同人禁双算/月度上限等边界，仅参考、实际以结算引擎为准';
        }
        $full = $text . ' 注意：' . $note . '。';
        if (mb_strlen($full) > self::TEMPLATE_MAX_STAFF) {
            $full = mb_substr($full, 0, self::TEMPLATE_MAX_STAFF - 1) . '。';
        }
        return $full;
    }

    public static function staffSystemPrompt(): string
    {
        return '你是每食达「业务员提成测算」解释助手。只能解释给定的测算结果，不得自行重算、不得编造数字；'
            . '不得承诺收益/月入/保证效果；不得出现手机号、微信、人名、商家名。'
            . '输出严格 JSON：{"text":"结论（≤2 句，含关键金额/比例）","note":"注意（1 句，说明口径或风险）"}，总字数≤180。';
    }

    /** 传给模型的业务事实（不含 uid/商家名/联系人） */
    public static function buildStaffAiPayload(array $facts, array $calc): array
    {
        return [
            'scene' => 'staff_profit_sim',
            'facts' => [
                'order_amount' => (float)$facts['order_amount'],
                'cost_amount' => (float)$facts['cost_amount'],
                'cost_module_amount' => (float)$facts['cost_module_amount'],
                'ratio_input' => (float)$facts['ratio'],
                'monthly_orders' => (int)$facts['monthly_orders'],
                'compare_ratios' => array_values((array)($facts['compare_ratios'] ?? [])),
            ],
            'result' => [
                'gross_profit' => (float)$calc['base']['gross_profit'],
                'total_cost' => round((float)$facts['cost_amount'] + (float)$facts['cost_module_amount'], 2),
                'role_rate_total' => (float)$calc['total']['role_rate_total'],
                'retention_rate' => (float)$calc['rule']['retention_rate'],
                'ratio_effective' => (float)$calc['ratio']['effective'],
                'ratio_capped' => (bool)$calc['ratio']['capped'],
                'cap_rate' => (float)$calc['limits']['cap_rate'],
                'max_rate' => (float)$calc['limits']['max_rate'],
                'allocated_ratio' => (float)$calc['limits']['allocated'],
                'remaining_ratio' => (float)$calc['limits']['remaining'],
                'role_share' => (float)$calc['merchant']['role_share'],
                'retention_before_staff' => (float)$calc['merchant']['retention_before_staff'],
                'staff_amount' => (float)$calc['staff']['amount'],
                'merchant_retain' => (float)$calc['merchant']['retention_after_staff'],
                'order_cap_amount' => (float)$calc['staff']['order_cap_amount'],
                'order_cap_hit' => (bool)$calc['staff']['order_cap_hit'],
                'total_ratio' => (float)$calc['total']['total_ratio'],
                'monthly' => [
                    'orders' => (int)$calc['monthly']['orders'],
                    'staff' => $calc['monthly']['staff'] === null ? null : (float)$calc['monthly']['staff'],
                    'merchant_retain' => $calc['monthly']['merchant_retain'] === null ? null : (float)$calc['monthly']['merchant_retain'],
                ],
                'compare' => array_map(function ($c) {
                    return [
                        'ratio' => (float)$c['ratio'],
                        'effective_ratio' => (float)$c['effective_ratio'],
                        'staff_amount' => (float)$c['staff_amount'],
                        'staff_monthly' => $c['staff_monthly'] === null ? null : (float)$c['staff_monthly'],
                        'merchant_retain' => (float)$c['merchant_retain'],
                    ];
                }, (array)$calc['compare']),
                'checks' => array_map(function ($c) {
                    return ['code' => (string)$c['code'], 'ok' => (bool)$c['ok']];
                }, (array)$calc['checks']),
                'warnings' => array_values(array_map(function ($w) {
                    return ['code' => (string)$w['code'], 'message' => (string)$w['message']];
                }, (array)$calc['warnings'])),
            ],
        ];
    }

    /**
     * 校验 AI 输出（2 句 + 1 注意；数字必须来自 payload；无 PII/禁词）。
     * @return array{ok:bool,text:string,reason:string}
     */
    public static function validateStaffAiOutput(string $content, array $payload): array
    {
        return self::validateAiOutput($content, $payload, self::AI_MAX_CHARS_STAFF);
    }

    // ==================================================================
    // B2 · 入参归一
    // ==================================================================

    /**
     * @return array{ok:bool,error:string,facts:array}
     */
    public static function normalizeRuleRequest(array $raw): array
    {
        $merId = max(0, self::intOf($raw['mer_id'] ?? 0));
        $orderAmount = self::num($raw['order_amount'] ?? null);
        if ($orderAmount === null || $orderAmount < 0.01 || $orderAmount > self::MAX_AMOUNT) {
            return ['ok' => false, 'error' => '结算价/客单价需在 0.01–1000000 元之间', 'facts' => []];
        }
        $costAmount = self::num($raw['cost_amount'] ?? null);
        if ($costAmount === null || $costAmount < 0 || $costAmount > self::MAX_AMOUNT) {
            return ['ok' => false, 'error' => '成本需在 0–1000000 元之间', 'facts' => []];
        }
        $costModule = self::num($raw['cost_module_amount'] ?? 0);
        if ($costModule === null || $costModule < 0 || $costModule > self::MAX_AMOUNT) {
            return ['ok' => false, 'error' => '成本模块需在 0–1000000 元之间', 'facts' => []];
        }
        $orderCost = self::num($raw['order_cost_amount'] ?? 0);
        if ($orderCost === null || $orderCost < 0 || $orderCost > self::MAX_AMOUNT) {
            return ['ok' => false, 'error' => '订单级成本需在 0–1000000 元之间', 'facts' => []];
        }
        $monthly = self::num($raw['monthly_orders'] ?? 0);
        if ($monthly === null || $monthly < 0 || $monthly > self::MAX_MONTHLY_ORDERS) {
            return ['ok' => false, 'error' => '月订单量需在 0–1000000 之间', 'facts' => []];
        }
        $staffUid = max(0, self::intOf($raw['staff_uid'] ?? 0));

        $staffRatioOverride = null;
        if (array_key_exists('staff_ratio_override', $raw) && $raw['staff_ratio_override'] !== null && $raw['staff_ratio_override'] !== '') {
            $f = self::num($raw['staff_ratio_override']);
            if ($f === null || $f < 0 || $f > 100) {
                return ['ok' => false, 'error' => '业务员试算比例需在 0–100% 之间', 'facts' => []];
            }
            $staffRatioOverride = round($f, 2);
        }

        $segmentOverrides = [];
        if (array_key_exists('segment_overrides', $raw) && is_array($raw['segment_overrides'])) {
            foreach (['platform', 'channel'] as $seg) {
                if (!array_key_exists($seg, $raw['segment_overrides'])) continue;
                $v = $raw['segment_overrides'][$seg];
                if ($v === null || $v === '') continue;
                $f = self::num($v);
                if ($f === null || $f < 0 || $f > 100) {
                    return ['ok' => false, 'error' => ($seg === 'platform' ? '平台段' : '渠道段') . '试算比例需在 0–100% 之间', 'facts' => []];
                }
                $segmentOverrides[$seg] = round($f, 2);
            }
        }

        $channelRoleOverrides = [];
        if (array_key_exists('channel_role_overrides', $raw) && is_array($raw['channel_role_overrides'])) {
            foreach ($raw['channel_role_overrides'] as $rk => $v) {
                $rk = (string)$rk;
                if (!preg_match('/^[a-z][a-z0-9_]{1,31}$/', $rk)) continue;
                if ($v === null || $v === '') continue;
                $f = self::num($v);
                if ($f === null || $f < 0 || $f > 100) {
                    return ['ok' => false, 'error' => '渠道角色试算比例需在 0–100% 之间', 'facts' => []];
                }
                $channelRoleOverrides[$rk] = round($f, 2);
                if (count($channelRoleOverrides) >= 10) break;
            }
        }

        $subjects = [];
        if (array_key_exists('subjects', $raw) && is_array($raw['subjects'])) {
            foreach ($raw['subjects'] as $s) {
                if (!is_array($s)) continue;
                $uid = max(0, self::intOf($s['uid'] ?? ($s['subject_id'] ?? 0)));
                $rk = (string)($s['role_key'] ?? '');
                if ($uid <= 0 || !preg_match('/^[a-z][a-z0-9_]{1,31}$/', $rk)) continue;
                $subjects[] = [
                    'uid' => $uid,
                    'role_key' => $rk,
                    'role_name' => isset($s['role_name']) ? (string)$s['role_name'] : '',
                ];
                if (count($subjects) >= self::MAX_SUBJECTS) break;
            }
        }

        return ['ok' => true, 'error' => '', 'facts' => [
            'mer_id' => $merId,
            'order_amount' => round($orderAmount, 2),
            'cost_amount' => round($costAmount, 2),
            'cost_module_amount' => round($costModule, 2),
            'order_cost_amount' => round($orderCost, 2),
            'monthly_orders' => (int)round($monthly),
            'staff_uid' => $staffUid,
            'staff_ratio_override' => $staffRatioOverride,
            'segment_overrides' => $segmentOverrides,
            'channel_role_overrides' => $channelRoleOverrides,
            'subjects' => $subjects,
        ]];
    }

    // ==================================================================
    // B2 · 规则模板 / AI prompt / AI 校验
    // ==================================================================

    public static function ruleTemplate(array $calc, array $facts): string
    {
        $g = (float)$calc['base']['gross_profit'];
        $set = (array)($calc['rule_set'] ?? []);
        $setName = (string)($set['set_name'] ?? '内置兜底');
        $setVer = (int)($set['version'] ?? 0);
        $seg = (array)($calc['segments'] ?? []);
        $tot = (array)($calc['totals'] ?? []);
        $orders = (int)($facts['monthly_orders'] ?? 0);
        $warnCount = 0;
        foreach ((array)($calc['warnings'] ?? []) as $w) {
            if ((string)($w['level'] ?? 'warn') !== 'info') $warnCount++;
        }

        $verSuffix = ($setVer > 0 && !preg_match('/v' . $setVer . '$/i', $setName)) ? ' v' . $setVer : '';
        $head = '按规则集「' . $setName . $verSuffix . '」（平台段 ' . self::fmtNum($seg['platform_ratio'] ?? 0)
            . '%、渠道段 ' . self::fmtNum($seg['channel_ratio'] ?? 0) . '%）：结算价 ¥' . self::fmtMoney($calc['base']['order_amount'])
            . '、成本 ¥' . self::fmtMoney($calc['base']['cost_amount']) . '（含成本模块 ¥' . self::fmtMoney($calc['base']['cost_module_amount'])
            . '、订单级成本 ¥' . self::fmtMoney($calc['base']['order_cost_amount'] ?? 0) . '），毛利池 G = ¥' . self::fmtMoney($g) . '。';
        if ($g > 0) {
            $body = '平台段 ¥' . self::fmtMoney($tot['platform'] ?? 0) . '、渠道段实发 ¥' . self::fmtMoney($tot['channel'] ?? 0)
                . '、商户业务员 ¥' . self::fmtMoney($tot['staff'] ?? 0) . '、商户留存 ¥' . self::fmtMoney($tot['merchant_retain'] ?? 0)
                . '，合计 ¥' . self::fmtMoney($tot['sum'] ?? 0) . ($tot['closed'] ?? false ? '（与 G 闭合）' : '（未闭合，异常）') . '。';
        } else {
            $body = '毛利池 ≤ 0：角色分润与业务员提成均记 ¥0，负毛利由商户承担。';
        }
        $monthly = '';
        if ($orders > 0 && $g > 0 && !empty($calc['monthly'])) {
            $m = $calc['monthly'];
            $monthly = '月订单 ' . $orders . ' 单时：平台段约 ¥' . self::fmtMoney($m['platform'] ?? 0) . '、渠道段约 ¥' . self::fmtMoney($m['channel'] ?? 0)
                . '、业务员约 ¥' . self::fmtMoney($m['staff'] ?? 0) . '、商户留存约 ¥' . self::fmtMoney($m['merchant_retain'] ?? 0) . '。';
        }
        $warnTxt = $warnCount > 0 ? '本次触发 ' . $warnCount . ' 条告警（钳制/保底/归因等），请逐条核对。' : '';
        $text = $head . $body . $monthly . $warnTxt;
        $note = '试算仅参考、不构成结算依据；未计退款冲回/毛利锁定/成本缺失等边界，实际以引擎快照为准';
        if (empty($calc['engine']['v2_enabled'])) {
            $note = '当前 V2 引擎未启用，本次为规则集预演，不代表现行结算；' . $note;
        }
        $full = $text . ' 注意：' . $note . '。';
        if (mb_strlen($full) > self::TEMPLATE_MAX_RULE) {
            $full = mb_substr($full, 0, self::TEMPLATE_MAX_RULE - 1) . '。';
        }
        return $full;
    }

    public static function ruleSystemPrompt(): string
    {
        return '你是每食达「分润规则试算」解释助手。金额由后端分润引擎计算，你只能解释给定结果，不得自行重算、不得编造数字、不得参与分配；'
            . '不得承诺收益/月入/保证效果；不得出现手机号、微信、人名、商家名。'
            . '输出严格 JSON：{"text":"结论（≤2 句，含关键金额/比例）","note":"注意（1 句，说明口径或风险）"}，总字数≤280。';
    }

    /** 传给模型的业务事实（不含 uid / 主体 id / 商家名） */
    public static function buildRuleAiPayload(array $facts, array $calc): array
    {
        $items = [];
        foreach ((array)($calc['items'] ?? []) as $it) {
            $items[] = [
                'segment' => (string)$it['segment'],
                'role_key' => (string)$it['role_key'],
                'role_name' => (string)$it['role_name'],
                'ratio' => (float)$it['ratio'],
                'base_amount' => (float)$it['base_amount'],
                'amount' => (float)$it['amount'],
                'is_capped' => (int)$it['is_capped'],
            ];
        }
        $warnings = [];
        foreach ((array)($calc['warnings'] ?? []) as $w) {
            $warnings[] = ['code' => (string)($w['code'] ?? $w['type'] ?? ''), 'message' => (string)($w['message'] ?? '')];
        }
        return [
            'scene' => 'profit_rule_sim',
            'facts' => [
                'mer_id' => (int)($facts['mer_id'] ?? 0),
                'order_amount' => (float)$facts['order_amount'],
                'cost_amount' => (float)$facts['cost_amount'],
                'cost_module_amount' => (float)$facts['cost_module_amount'],
                'order_cost_amount' => (float)$facts['order_cost_amount'],
                'monthly_orders' => (int)$facts['monthly_orders'],
                'segment_overrides' => (array)($facts['segment_overrides'] ?? []),
                'channel_role_overrides' => (array)($facts['channel_role_overrides'] ?? []),
                'staff_ratio_override' => $facts['staff_ratio_override'] === null ? null : (float)$facts['staff_ratio_override'],
                'has_subjects_override' => !empty($facts['subjects']),
            ],
            'result' => [
                'gross_profit' => (float)$calc['base']['gross_profit'],
                'rule_set' => [
                    'set_name' => (string)($calc['rule_set']['set_name'] ?? ''),
                    'version' => (int)($calc['rule_set']['version'] ?? 0),
                    'source' => (string)($calc['rule_set']['source'] ?? ''),
                ],
                'segment_ratios' => [
                    'platform' => (float)($calc['segments']['platform_ratio'] ?? 0),
                    'channel' => (float)($calc['segments']['channel_ratio'] ?? 0),
                ],
                'items' => $items,
                'platform_amount' => (float)($calc['totals']['platform'] ?? 0),
                'channel_amount' => (float)($calc['totals']['channel'] ?? 0),
                'staff_amount' => (float)($calc['totals']['staff'] ?? 0),
                'merchant_retain' => (float)($calc['totals']['merchant_retain'] ?? 0),
                'sum' => (float)($calc['totals']['sum'] ?? 0),
                'closed' => (bool)($calc['totals']['closed'] ?? false),
                'monthly' => $calc['monthly'] ?? null,
                'warnings' => $warnings,
                'v2_enabled' => (bool)($calc['engine']['v2_enabled'] ?? false),
            ],
        ];
    }

    public static function validateRuleAiOutput(string $content, array $payload): array
    {
        return self::validateAiOutput($content, $payload, self::AI_MAX_CHARS_RULE);
    }

    // ==================================================================
    // AI 输出通用校验
    // ==================================================================

    /**
     * @return array{ok:bool,text:string,reason:string}
     */
    private static function validateAiOutput(string $content, array $payload, int $maxChars): array
    {
        $raw = trim($content);
        if ($raw === '') return ['ok' => false, 'text' => '', 'reason' => 'model_empty'];
        $raw = preg_replace('/^```(?:json)?\s*/i', '', $raw);
        $raw = preg_replace('/\s*```$/', '', (string)$raw);
        $raw = trim((string)$raw);
        if ($raw === '') return ['ok' => false, 'text' => '', 'reason' => 'model_empty'];

        $text = '';
        $note = '';
        if (mb_substr($raw, 0, 1) === '{') {
            $parsed = self::parseJsonLoose($raw);
            if (!is_array($parsed)) return ['ok' => false, 'text' => '', 'reason' => 'model_bad_json'];
            if (!isset($parsed['text']) && isset($parsed['data']) && is_array($parsed['data'])) $parsed = $parsed['data'];
            $text = is_scalar($parsed['text'] ?? null) ? trim((string)$parsed['text']) : '';
            $r = $parsed['note'] ?? ($parsed['notes'] ?? ($parsed['risk'] ?? ($parsed['risks'] ?? '')));
            if (is_array($r)) {
                foreach ($r as $item) {
                    if (is_scalar($item) && trim((string)$item) !== '') {
                        $note = trim((string)$item);
                        break;
                    }
                }
            } elseif (is_scalar($r)) {
                $note = trim((string)$r);
            }
            if ($text === '') return ['ok' => false, 'text' => '', 'reason' => 'model_invalid_output'];
            if ($note === '') return ['ok' => false, 'text' => '', 'reason' => 'model_missing_note'];
        } else {
            if (preg_match('/注意\s*[:：]\s*/u', $raw, $m, PREG_OFFSET_CAPTURE)) {
                $off = (int)$m[0][1];
                $mlen = strlen((string)$m[0][0]);
                $text = trim(substr($raw, 0, $off));
                $note = trim(substr($raw, $off + $mlen));
            } else {
                $text = $raw;
                $note = '请结合自身情况确认后采用。';
            }
            if ($text === '') return ['ok' => false, 'text' => '', 'reason' => 'model_invalid_output'];
            if ($note === '') return ['ok' => false, 'text' => '', 'reason' => 'model_missing_note'];
        }

        $text = self::cleanText($text);
        $note = self::cleanText($note);
        $note = preg_replace('/^注意\s*[:：]\s*/u', '', $note);
        $note = trim((string)$note);
        if ($text === '' || $note === '') return ['ok' => false, 'text' => '', 'reason' => 'model_invalid_output'];
        if (mb_strpos($text, '注意') !== false) return ['ok' => false, 'text' => '', 'reason' => 'model_invalid_output'];
        $text = preg_replace('/[。；;，,、\s]+$/u', '', $text);
        $note = preg_replace('/[。；;，,、\s]+$/u', '', $note);
        $text = trim((string)$text);
        $note = trim((string)$note);
        if ($text === '' || $note === '') return ['ok' => false, 'text' => '', 'reason' => 'model_invalid_output'];
        $text .= '。';
        $note .= '。';

        $textSent = preg_match_all('/[。！？!?]/u', $text);
        $noteSent = preg_match_all('/[。！？!?]/u', $note);
        if ($textSent > 2 || $noteSent > 1) return ['ok' => false, 'text' => '', 'reason' => 'model_invalid_output'];

        $full = $text . ' 注意：' . $note;
        if (mb_strlen($full) > $maxChars) return ['ok' => false, 'text' => '', 'reason' => 'model_too_long'];
        if (!preg_match('/\d/', $full)) return ['ok' => false, 'text' => '', 'reason' => 'model_invalid_output'];
        if (self::hasBannedClaim($full)) return ['ok' => false, 'text' => '', 'reason' => 'model_banned_claim'];
        if (self::scanPii($full)) return ['ok' => false, 'text' => '', 'reason' => 'model_pii'];
        if (!self::numbersAllowed($full, $payload)) return ['ok' => false, 'text' => '', 'reason' => 'model_unverified_numbers'];
        return ['ok' => true, 'text' => $full, 'reason' => ''];
    }
}
