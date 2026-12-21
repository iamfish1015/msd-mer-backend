<?php
// +----------------------------------------------------------------------
// | 每食达 · PC 商品价格设置 AI 填价助手（1.0.269）· 纯规则/文案/模型输出校验（无框架、无 DB、无网络）
// | 模型：PC = 最低销售价（档位一）+ 第二档（点数/金额）+ 买家分组专属价；
// |       **不套用小程序四类客户 × 1/10/50 档 / 整件半件 / 85% 红线**；PC 红线 = 成本价。
// | 职责：
// |   1) 入参归一化（product_id/cate_code/cost/target_margin/tier2/suggestions）；
// |   2) 建议分析（低于成本 / 贴近成本 / 毛利偏薄 / 第二档让利 / 分组价；不重算价）；
// |   3) 规则模板（AI 不可用降级；≤2 句 + 1 条注意；≤180 字；只用入参数字）；
// |   4) 模型 payload / prompt / 输出校验（数字白名单、禁编造/承诺/竞品/PII、禁分润所得数字）。
// | 复用：AiPriceAssistRules（1.0.268）的参考统计/PII/JSON/格式工具；本类只做 PC 口径。
// | 版本：RULE pc-price-1.0 / PROMPT pc-price-assist-v1 / TEMPLATE pc-price-tpl-20261215-v1
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

class AiPcPriceAssistRules
{
    const RULE_VERSION = 'pc-price-1.0';
    const PROMPT_VERSION = 'pc-price-assist-v1';
    const TEMPLATE_VERSION = 'pc-price-tpl-20261215-v1';

    /** 文案上限（字符） */
    const MAX_TEXT = 180;
    /** 建议项上限 / 送入模型上限 */
    const MAX_SUGGESTIONS = 24;
    const MAX_AI_SUGGESTIONS = 12;
    /** 价格上限（防脏数据） */
    const MAX_PRICE = 1000000.0;
    /** 贴近成本阈值：毛利率 < 5% 且不低于成本 → 「贴近成本」 */
    const NEAR_COST_MARGIN_PCT = 5.0;
    /** 目标毛利：输入可 1–60%（默认 20%）；滑块 10–40% 由前端控制 */
    const TARGET_MARGIN_DEFAULT = 0.20;
    const TARGET_MARGIN_MIN = 0.01;
    const TARGET_MARGIN_MAX = 0.60;
    /** PC 第二档 mode：1=按点数（正上浮/负下调 %），2=按金额（正加价/负减价 元） */
    const TIER2_MODE_POINTS = 1;
    const TIER2_MODE_AMOUNT = 2;

    const MSG_BAD_CATE = '类目编码不正确';
    const MSG_BAD_INPUT = '参数不正确，请检查成本与建议价后重试';
    const MSG_TOO_LARGE = '请求参数过大';

    const MODE_MARGIN = 'margin';
    const MODE_REFERENCE = 'reference';

    const NOTE_REF_AVAILABLE = '站内同品类整件参考（含平台同品类挂价），非承诺';
    const NOTE_REF_UNAVAILABLE = '同品类样本不足，暂不提供参考';
    const NOTE_PROFIT_POLICY = '利润 = 结算价 − 成本 − 成本模块，剩余按规则分配；分润后所得以「利润分成」页/结算单为准。';

    // ================================================================ 入参归一化

    /**
     * @return array{ok:bool,error:string,facts:array,meta:array}
     */
    public static function normalizeRequest(array $raw): array
    {
        $productId = max(0, (int)self::num($raw['product_id'] ?? 0, 0));
        $cateCode = trim((string)($raw['cate_code'] ?? ''));
        if ($cateCode !== '' && !preg_match('/^\d{2,8}$/', $cateCode)) {
            return ['ok' => false, 'error' => self::MSG_BAD_CATE, 'facts' => [], 'meta' => []];
        }
        $modeRaw = strtolower(trim((string)($raw['mode'] ?? '')));
        $mode = $modeRaw === self::MODE_REFERENCE ? self::MODE_REFERENCE : self::MODE_MARGIN;

        $cost = self::priceNum($raw['cost'] ?? 0);
        $target = self::marginNum($raw['target_margin'] ?? self::TARGET_MARGIN_DEFAULT);
        if ($target < self::TARGET_MARGIN_MIN || $target > self::TARGET_MARGIN_MAX) {
            // 容错：夹到合法区间（不因滑杆/手输边界报错；前端也会夹）
            $target = max(self::TARGET_MARGIN_MIN, min(self::TARGET_MARGIN_MAX, $target));
        }

        $tierRaw = $raw['tier2'] ?? [];
        if (!is_array($tierRaw)) $tierRaw = [];
        $t2Mode = (int)self::num($tierRaw['mode'] ?? self::TIER2_MODE_POINTS, self::TIER2_MODE_POINTS);
        if (!in_array($t2Mode, [self::TIER2_MODE_POINTS, self::TIER2_MODE_AMOUNT], true)) $t2Mode = self::TIER2_MODE_POINTS;
        $t2Value = (float)self::num($tierRaw['value'] ?? 0, 0.0);
        if (!is_finite($t2Value)) $t2Value = 0.0;
        if ($t2Mode === self::TIER2_MODE_POINTS) {
            $t2Value = max(-100.0, min(500.0, $t2Value));
        } else {
            $t2Value = max(-self::MAX_PRICE, min(self::MAX_PRICE, $t2Value));
        }
        $t2Value = round($t2Value, 2);

        $suggRaw = $raw['suggestions'] ?? [];
        if (!is_array($suggRaw)) $suggRaw = [];
        $suggestions = [];
        foreach ($suggRaw as $s) {
            if (!is_array($s)) continue;
            $price = self::priceNum($s['price'] ?? 0);
            if ($price <= 0) continue;
            $key = trim((string)($s['key'] ?? ''));
            $label = trim((string)($s['label'] ?? ''));
            if ($key === '') $key = $label !== '' ? $label : 'item';
            if ($label === '') $label = $key;
            if (mb_strlen($key) > 24) $key = mb_substr($key, 0, 24);
            $margin = ($cost > 0 && $price > 0) ? round(($price - $cost) / $price, 4) : null;
            $suggestions[] = [
                'key' => $key,
                'label' => mb_substr($label, 0, 24),
                'price' => round($price, 2),
                'unit_cost' => round($cost, 2),
                'margin' => $margin,
                'margin_pct' => $margin === null ? null : round($margin * 100, 1),
            ];
            if (count($suggestions) >= self::MAX_SUGGESTIONS) break;
        }

        $groupCount = 0;
        $hasMinPrice = false;
        $hasTier2 = false;
        foreach ($suggestions as $s) {
            if ($s['key'] === 'min_price') $hasMinPrice = true;
            elseif ($s['key'] === 'tier2') $hasTier2 = true;
            elseif (strpos($s['key'], 'group') === 0) $groupCount++;
        }

        $facts = [
            'product_id' => $productId,
            'cate_code' => $cateCode,
            'mode' => $mode,
            'cost' => $cost,
            'target_margin' => $target,
            'tier2' => ['mode' => $t2Mode, 'value' => $t2Value],
            'suggestions' => $suggestions,
            'group_count' => $groupCount,
            'has_min_price' => $hasMinPrice,
            'has_tier2' => $hasTier2,
        ];
        $meta = [
            'input_ok' => true,
            'suggestions_count' => count($suggestions),
            'suggestions_sent' => min(count($suggestions), self::MAX_AI_SUGGESTIONS),
            'group_count' => $groupCount,
            'has_cost' => $cost > 0,
            'has_min_price' => $hasMinPrice,
            'has_tier2' => $hasTier2,
        ];
        return ['ok' => true, 'error' => '', 'facts' => $facts, 'meta' => $meta];
    }

    private static function num($v, float $default = 0.0): float
    {
        if (is_int($v) || is_float($v)) return (float)$v;
        if (is_string($v) && is_numeric(trim($v))) return (float)trim($v);
        return $default;
    }

    private static function priceNum($v): float
    {
        $n = self::num($v, 0.0);
        if (!is_finite($n) || $n <= 0) return 0.0;
        return round(min($n, self::MAX_PRICE), 2);
    }

    /**
     * 目标毛利归一：0.20 与 20 都接受，统一为小数。
     * 约定：n<1 视为小数（0.2=20%）；n>=1 视为百分数（1=1%、20=20%、60=60%）；>95 夹到 95%。
     */
    private static function marginNum($v): float
    {
        $n = self::num($v, self::TARGET_MARGIN_DEFAULT);
        if (!is_finite($n) || $n <= 0) return self::TARGET_MARGIN_DEFAULT;
        if ($n >= 1.0 && $n <= 100.0) $n = $n / 100.0;
        if ($n > 0.95) $n = 0.95;
        return round($n, 4);
    }

    // ================================================================ 建议分析（只解释/风险，不重算价）

    /**
     * @return array 分析结果（min_price/tier2/groups/floors/风险/毛利区间/低于成本项）
     */
    public static function analyze(array $facts): array
    {
        $cost = (float)($facts['cost'] ?? 0);
        $sugg = (array)($facts['suggestions'] ?? []);
        $min = null;
        $tier2 = null;
        $groups = [];
        $margins = [];
        $belowItems = [];
        $belowCost = false;
        $nearCost = false;

        foreach ($sugg as $s) {
            $price = (float)($s['price'] ?? 0);
            $key = (string)($s['key'] ?? '');
            if ($key === 'min_price' && $min === null) $min = $s;
            elseif ($key === 'tier2' && $tier2 === null) $tier2 = $s;
            elseif (strpos($key, 'group') === 0) $groups[] = $s;
            if (($s['margin_pct'] ?? null) !== null) $margins[] = (float)$s['margin_pct'];
            if ($cost > 0 && $price < $cost - 0.005) {
                $belowCost = true;
                $belowItems[] = [
                    'key' => $key,
                    'label' => (string)($s['label'] ?? $key),
                    'price' => round($price, 2),
                    'cost' => round($cost, 2),
                    'diff' => round($price - $cost, 2),
                ];
            } elseif ($cost > 0 && ($s['margin_pct'] ?? null) !== null && (float)$s['margin_pct'] < self::NEAR_COST_MARGIN_PCT) {
                $nearCost = true;
            }
        }
        if ($min === null && $sugg) {
            // 兼容：未显式给 key 时，第一项视为最低销售价
            $first = $sugg[0];
            if ((string)($first['key'] ?? '') === 'item') {
                $min = $first;
            }
        }
        $minMargin = $margins ? min($margins) : null;
        $maxMargin = $margins ? max($margins) : null;
        $thinMargin = ($minMargin !== null && $minMargin < self::NEAR_COST_MARGIN_PCT);

        $t2Rule = (array)($facts['tier2'] ?? ['mode' => self::TIER2_MODE_POINTS, 'value' => 0.0]);
        $t2Effect = null;
        if ($tier2 !== null && $min !== null && (float)$min['price'] > 0) {
            $mp = (float)$min['price'];
            $tp = (float)$tier2['price'];
            $t2Effect = [
                'mode' => (int)$t2Rule['mode'],
                'value' => (float)$t2Rule['value'],
                'diff' => round($tp - $mp, 2),
                'effect_pct' => round((1 - $tp / $mp) * 100, 1),
            ];
        }
        $groupMin = null;
        $groupMax = null;
        foreach ($groups as $g) {
            $p = (float)$g['price'];
            if ($groupMin === null || $p < $groupMin) $groupMin = $p;
            if ($groupMax === null || $p > $groupMax) $groupMax = $p;
        }

        return [
            'mode' => (string)($facts['mode'] ?? self::MODE_MARGIN),
            'cost' => round($cost, 2),
            'target_margin_pct' => round((float)($facts['target_margin'] ?? 0) * 100, 1),
            'min_price' => $min,
            'tier2' => $tier2,
            'tier2_rule' => ['mode' => (int)$t2Rule['mode'], 'value' => (float)$t2Rule['value']],
            'tier2_effect' => $t2Effect,
            'groups' => $groups,
            'group_count' => count($groups),
            'group_min_price' => $groupMin,
            'group_max_price' => $groupMax,
            'floors' => ['min_price' => round($cost, 2)],
            'redline_kind' => 'cost',
            'below_cost' => $belowCost,
            'near_cost' => $nearCost,
            'thin_margin' => $thinMargin,
            'below_cost_items' => $belowItems,
            'below_cost_count' => count($belowItems),
            'min_margin_pct' => $minMargin,
            'max_margin_pct' => $maxMargin,
            'suggestion_count' => count($sugg),
        ];
    }

    /** 风险/提示编码（日志用；不直接展示） */
    public static function warnings(array $facts, array $reference, array $analysis): array
    {
        $out = [];
        if ((float)($facts['cost'] ?? 0) <= 0) $out[] = 'cost_zero';
        if (!empty($analysis['below_cost'])) $out[] = 'below_cost';
        if (!empty($analysis['near_cost'])) $out[] = 'near_cost';
        if (!empty($analysis['thin_margin'])) $out[] = 'thin_margin';
        if (empty($analysis['min_price'])) $out[] = 'no_min_price';
        if (empty($analysis['tier2'])) $out[] = 'no_tier2';
        if (empty($analysis['group_count'])) $out[] = 'no_group';
        if (empty($reference['available'])) {
            $out[] = 'reference_unavailable';
        } elseif (($reference['level'] ?? '') === 'tier1') {
            $out[] = 'reference_tier1';
        }
        return $out;
    }

    // ================================================================ 规则模板（AI 降级）

    /**
     * 规则模板：≤2 句说明 + 1 条注意，≤180 字；只用入参已有数字；确定性输出。
     * 优先级：低于成本 > 贴近成本 > 毛利偏薄 > 参考非承诺 > 通用。
     */
    public static function template(array $facts, array $reference, array $analysis): string
    {
        $cost = (float)($facts['cost'] ?? 0);
        $sugg = (array)($facts['suggestions'] ?? []);
        $targetPct = self::fmtPct((float)($facts['target_margin'] ?? 0) * 100);
        $refAvail = !empty($reference['available']);
        $sample = (int)($reference['sample'] ?? 0);
        $p50 = $refAvail ? self::fmtNum((float)($reference['p50'] ?? 0)) : '';

        // 极端兜底：无成本且无建议价
        if ($cost <= 0 && !$sugg) {
            $s1 = '未获取到成本与建议价，暂无法按毛利反推';
            $s2 = $refAvail ? ('站内同品类参考中位 ¥' . $p50 . '（样本 ' . $sample . '）') : '同品类样本不足，暂不提供参考';
            return self::composeTemplate($s1, $s1, $s2, $s2, '请先补填成本与目标毛利后再测算。', '请补填成本后测算。');
        }
        // 无成本但有建议价：无法校验毛利
        if ($cost <= 0) {
            $first = $sugg[0];
            $s1 = '已按规则生成建议价（如' . self::labelOf($first) . ' ¥' . self::fmtNum((float)$first['price']) . '），未填成本无法校验毛利';
            $s2 = $refAvail ? ('站内同品类参考中位 ¥' . $p50 . '（样本 ' . $sample . '），可作对照') : '同品类样本不足，暂不提供参考';
            return self::composeTemplate($s1, $s1, $s2, $refAvail ? ('同品类参考中位 ¥' . $p50) : '同品类样本不足', '请补填成本后重新测算，采用前请核对。', '请核对后采用。');
        }
        // 有成本但无建议价
        $min = $analysis['min_price'] ?? null;
        if (!is_array($min)) {
            $s1 = '已按成本 ¥' . self::fmtNum($cost) . '、目标毛利 ' . $targetPct . '% 测算';
            $s2 = $refAvail ? ('站内同品类参考中位 ¥' . $p50 . '（样本 ' . $sample . '），可作对照') : '同品类样本不足，暂不提供参考';
            return self::composeTemplate($s1, $s1, $s2, $refAvail ? ('同品类参考中位 ¥' . $p50) : '同品类样本不足', '请确认参数后查看建议价表，采用前请核对。', '请核对后采用。');
        }

        // 主句：最低销售价
        $base = '最低销售价按 ' . $targetPct . '% 毛利反推 ¥' . self::fmtNum((float)$min['price']);
        // 第二档
        $t2 = $analysis['tier2'] ?? null;
        $t2Phrase = '';
        if (is_array($t2)) {
            $rule = (array)($facts['tier2'] ?? []);
            $m = (int)($rule['mode'] ?? self::TIER2_MODE_POINTS);
            $v = (float)($rule['value'] ?? 0);
            if ($m === self::TIER2_MODE_POINTS) {
                $t2Phrase = '第二档按点数 ' . ($v >= 0 ? '+' : '') . self::fmtNum($v) . '% 为 ¥' . self::fmtNum((float)$t2['price']);
            } else {
                $t2Phrase = '第二档按金额 ' . ($v >= 0 ? '+' : '') . self::fmtNum($v) . ' 元为 ¥' . self::fmtNum((float)$t2['price']);
            }
        }
        // 买家分组
        $groupPhrase = '';
        if (!empty($analysis['group_count'])) {
            $groupPhrase = '买家分组专属价 ' . (int)$analysis['group_count'] . ' 组，最低 ¥' . self::fmtNum((float)($analysis['group_min_price'] ?? 0));
        }

        $belowCost = !empty($analysis['below_cost']);
        $nearCost = !empty($analysis['near_cost']);
        $thin = !empty($analysis['thin_margin']);

        if ($belowCost) {
            $s2 = '有 ' . (int)$analysis['below_cost_count'] . ' 项低于成本，需逐项确认原因，不会自动通过';
            $s2Short = '有 ' . (int)$analysis['below_cost_count'] . ' 项低于成本，需逐项确认';
            $note = '低于成本不会自动通过，请填写原因并逐项确认。';
            $noteShort = '低于成本需逐项确认原因。';
        } elseif ($refAvail) {
            $s2 = '站内同品类参考中位 ¥' . $p50 . '（样本 ' . $sample . '），可作对照';
            $s2Short = '同品类参考中位 ¥' . $p50;
            if ($nearCost) {
                $note = '部分价格贴近成本，建议复核毛利；参考为平台同品类整件挂价（含已隐藏/未上架商品），非成交承诺。';
                $noteShort = '部分价格贴近成本；参考非成交承诺。';
            } elseif ($thin) {
                $note = '最低项毛利偏薄，建议复核；参考为平台同品类整件挂价（含已隐藏/未上架商品），非成交承诺。';
                $noteShort = '最低项毛利偏薄；参考非成交承诺。';
            } else {
                $note = '参考为平台同品类整件挂价（含已隐藏/未上架商品），非成交承诺。';
                $noteShort = '参考为平台同品类整件挂价，非成交承诺。';
            }
        } else {
            $s2 = '同品类样本不足，价格按成本与目标毛利测算';
            $s2Short = '同品类样本不足';
            if ($nearCost) {
                $note = '部分价格贴近成本，建议复核毛利；请结合自身成本与库存确认后采用。';
                $noteShort = '部分价格贴近成本，请复核。';
            } elseif ($thin) {
                $note = '最低项毛利偏薄，建议复核；请结合自身成本与库存确认后采用。';
                $noteShort = '最低项毛利偏薄，请复核。';
            } else {
                $note = '请结合自身成本与库存确认后采用。';
                $noteShort = '请核对后采用。';
            }
        }

        $full = $base . ($t2Phrase !== '' ? '；' . $t2Phrase : '') . ($groupPhrase !== '' ? '；' . $groupPhrase : '');
        $short = $base . ($t2Phrase !== '' ? '；' . $t2Phrase : '');
        $shortest = $base;
        return self::composeTemplate($full, $short, $s2, $s2Short, $note, $noteShort, $shortest);
    }

    /**
     * 组合模板并保证 ≤180 字：依次尝试 完整→短句→短注意→更短→硬截断。
     */
    private static function composeTemplate(string $s1, string $s1Short, string $s2, string $s2Short, string $note, string $noteShort, string $s1Shortest = ''): string
    {
        $cands = [
            $s1 . '。' . $s2 . '。注意：' . $note,
            $s1Short . '。' . $s2 . '。注意：' . $note,
            $s1Short . '。' . $s2Short . '。注意：' . $note,
            $s1Short . '。' . $s2Short . '。注意：' . $noteShort,
        ];
        if ($s1Shortest !== '') {
            $cands[] = $s1Shortest . '。' . $s2Short . '。注意：' . $noteShort;
        }
        foreach ($cands as $c) {
            $c = self::cleanText($c);
            if (mb_strlen($c) <= self::MAX_TEXT) return $c;
        }
        $c = self::cleanText(end($cands));
        return mb_substr($c, 0, self::MAX_TEXT - 1) . '…';
    }

    // ================================================================ prompt / payload

    /** 精简 system prompt（PC 口径；deepseek-flash 推理型，越短越稳；数字/禁词/PII 由代码兜底） */
    public static function systemPrompt(): string
    {
        return implode("\n", [
            '你是餐饮冻品B2B平台PC商家后台的定价说明助手。只依据用户JSON中的数字解释系统已算出的建议价、毛利率与站内同品类参考区间。',
            '本场景是PC两档价格：最低销售价（档位一）、第二档（按点数%或按金额元）、买家分组专属价；不要提四类客户档位、整件/半件定价、起订阶梯或85%红线（参考口径固定说明「整件挂价」除外）。',
            '规则：1) 只能用输入JSON中出现的数字（成本/目标毛利/建议价/毛利率/参考分位/样本数/组数），禁止编造价格、成本、毛利、折扣、竞品、行情、销量、成交数据；',
            '2) 禁提商家名/品牌名/商品名/联系方式，禁承诺成交/销量/最低价/保证赚钱，禁“竞品/同行/市场价/行情/批发市场”等比较；',
            '3) 只输出JSON：{"text":"1-2句说明，≤100字","risks":["1条注意，≤40字，不加‘注意：’前缀"]}，不要Markdown/代码块/多余文字，全文≤180字；',
            '4) text说明最低销售价怎么来、第二档或分组专属价与成本/毛利的关系，数字必须与输入一致；risks从低于成本/贴近成本/毛利偏薄/参考样本里选最相关一条；',
            '5) reference.available=false时不得给参考价或中位价，只按成本与目标毛利解释；参考为平台同品类整件挂价（含已隐藏/未上架商品），不得说成“在售”或成交价；',
            '6) 不得给出分润后商户所得或利润分成金额；如提到分润，只说“以利润分成页为准”；低于成本时提示需逐项确认原因，不得说可自动通过。',
            '7) ' . AiJargonSanitizer::promptRule(),
        ]);
    }

    /** 模型用户消息 payload（≤12 条建议；不含商家/商品名/联系方式/原始输入） */
    public static function buildAiPayload(array $facts, array $reference, array $analysis): array
    {
        $out = [];
        foreach (array_slice((array)($facts['suggestions'] ?? []), 0, self::MAX_AI_SUGGESTIONS) as $s) {
            $out[] = [
                'key' => (string)$s['key'],
                'label' => (string)$s['label'],
                'price' => (float)$s['price'],
                'margin_pct' => $s['margin_pct'],
            ];
        }
        $refAvail = !empty($reference['available']);
        $refOut = ['available' => $refAvail];
        if ($refAvail) {
            $refOut = array_merge($refOut, [
                'level' => (string)($reference['level'] ?? 'tier2'),
                'l1' => (string)($reference['l1'] ?? ''),
                'l2' => (string)($reference['l2'] ?? ''),
                'sample' => (int)($reference['sample'] ?? 0),
                'min' => $reference['min'] ?? null,
                'p25' => $reference['p25'] ?? null,
                'p50' => $reference['p50'] ?? null,
                'p75' => $reference['p75'] ?? null,
                'max' => $reference['max'] ?? null,
                'unit' => (string)($reference['unit'] ?? '件'),
                'note' => '站内同品类整件参考（含平台同品类挂价；餐饮门店 1 件档基准），非承诺',
            ]);
        } else {
            $refOut['sample'] = (int)($reference['sample'] ?? 0);
            $refOut['note'] = '样本不足，不提供参考价';
        }
        return [
            'channel' => 'pc_product_pricing',
            'business_model' => 'PC 两档（最低销售价 + 第二档按点数/金额）+ 买家分组专属价；非小程序四类客户×3档',
            'mode' => (string)($facts['mode'] ?? self::MODE_MARGIN),
            'category' => [
                'cate_code' => (string)($facts['cate_code'] ?? ''),
                'l1' => (string)($reference['l1'] ?? ''),
                'l2' => (string)($reference['l2'] ?? ''),
            ],
            'cost' => (float)($facts['cost'] ?? 0),
            'target_margin_pct' => round((float)($facts['target_margin'] ?? 0) * 100, 1),
            'tier2' => [
                'mode' => (int)($facts['tier2']['mode'] ?? self::TIER2_MODE_POINTS),
                'mode_label' => ((int)($facts['tier2']['mode'] ?? self::TIER2_MODE_POINTS) === self::TIER2_MODE_AMOUNT) ? '按金额（元）' : '按点数（%）',
                'value' => (float)($facts['tier2']['value'] ?? 0),
                'effect' => $analysis['tier2_effect'] ?? null,
            ],
            'redline' => [
                'kind' => 'cost',
                'min_price_floor' => (float)($analysis['floors']['min_price'] ?? 0),
            ],
            'suggestions' => $out,
            'group_count' => (int)($analysis['group_count'] ?? 0),
            'below_cost_count' => (int)($analysis['below_cost_count'] ?? 0),
            'reference' => $refOut,
            'risk_flags' => [
                'below_cost' => !empty($analysis['below_cost']),
                'near_cost' => !empty($analysis['near_cost']),
                'thin_margin' => !empty($analysis['thin_margin']),
                'cost_zero' => ((float)($facts['cost'] ?? 0) <= 0),
                'reference_available' => $refAvail,
            ],
            'profit_policy' => '不展示分润后所得数字；如需说明，仅可说以利润分成页为准',
            'low_cost_policy' => '低于成本需逐项确认原因，不可自动通过',
        ];
    }

    // ================================================================ 模型输出校验

    /**
     * 校验并合并模型输出：接受 {"text","risks":[...]} 或纯文本；统一拼成「text 注意：risk」。
     * @return array{ok:bool,text:string,reason:string}
     */
    public static function validateModelOutput(string $content, array $facts, array $reference, array $analysis): array
    {
        $raw = trim((string)$content);
        if ($raw === '') return ['ok' => false, 'text' => '', 'reason' => 'model_empty'];
        $raw = preg_replace('/^```(?:json)?\s*/i', '', $raw);
        $raw = preg_replace('/\s*```$/', '', (string)$raw);
        $raw = trim((string)$raw);
        if ($raw === '') return ['ok' => false, 'text' => '', 'reason' => 'model_empty'];

        $text = '';
        $risk = '';
        if (mb_substr($raw, 0, 1) === '{') {
            $parsed = AiPriceAssistRules::parseJsonLoose($raw);
            if (!is_array($parsed)) return ['ok' => false, 'text' => '', 'reason' => 'model_bad_json'];
            if (!isset($parsed['text']) && isset($parsed['data']) && is_array($parsed['data'])) $parsed = $parsed['data'];
            $text = is_scalar($parsed['text'] ?? null) ? trim((string)$parsed['text']) : '';
            $r = $parsed['risks'] ?? ($parsed['risk'] ?? ($parsed['note'] ?? ($parsed['notes'] ?? '')));
            if (is_array($r)) {
                foreach ($r as $item) {
                    if (is_scalar($item) && trim((string)$item) !== '') {
                        $risk = trim((string)$item);
                        break;
                    }
                }
            } elseif (is_scalar($r)) {
                $risk = trim((string)$r);
            }
            if ($text === '') return ['ok' => false, 'text' => '', 'reason' => 'model_invalid_output'];
            if ($risk === '') return ['ok' => false, 'text' => '', 'reason' => 'model_missing_note'];
        } else {
            if (preg_match('/注意\s*[:：]\s*/u', $raw, $m, PREG_OFFSET_CAPTURE)) {
                $off = (int)$m[0][1];
                $mlen = strlen((string)$m[0][0]);
                $text = trim(substr($raw, 0, $off));
                $risk = trim(substr($raw, $off + $mlen));
            } else {
                $text = $raw;
                $risk = '请结合自身成本确认后采用。';
            }
            if ($text === '') return ['ok' => false, 'text' => '', 'reason' => 'model_invalid_output'];
            if ($risk === '') return ['ok' => false, 'text' => '', 'reason' => 'model_missing_note'];
        }

        $text = self::cleanText($text);
        $risk = self::cleanText($risk);
        $text = AiJargonSanitizer::cleanText($text);
        $risk = AiJargonSanitizer::cleanText(AiJargonSanitizer::stripListPrefix($risk));
        $risk = preg_replace('/^注意\s*[:：]\s*/u', '', $risk);
        $risk = trim((string)$risk);
        if ($text === '' || $risk === '') return ['ok' => false, 'text' => '', 'reason' => 'model_invalid_output'];
        if (mb_strpos($text, '注意') !== false) return ['ok' => false, 'text' => '', 'reason' => 'model_invalid_output'];
        $text = preg_replace('/[。；;，,、\s]+$/u', '', $text);
        $risk = preg_replace('/[。；;，,、\s]+$/u', '', $risk);
        $text = trim((string)$text);
        $risk = trim((string)$risk);
        if ($text === '' || $risk === '') return ['ok' => false, 'text' => '', 'reason' => 'model_invalid_output'];
        $text .= '。';
        $risk .= '。';

        $textSent = preg_match_all('/[。！？!?]/u', $text);
        $riskSent = preg_match_all('/[。！？!?]/u', $risk);
        if ($textSent > 2 || $riskSent > 1) return ['ok' => false, 'text' => '', 'reason' => 'model_invalid_output'];

        $full = $text . ' 注意：' . $risk;
        if (mb_strlen($full) > self::MAX_TEXT) return ['ok' => false, 'text' => '', 'reason' => 'model_too_long'];
        if (!preg_match('/\d/', $full)) return ['ok' => false, 'text' => '', 'reason' => 'model_invalid_output'];
        if (self::hasBannedClaim($full)) return ['ok' => false, 'text' => '', 'reason' => 'model_banned_claim'];
        if (AiPriceAssistRules::scanPii($full)) return ['ok' => false, 'text' => '', 'reason' => 'model_pii'];
        if (!self::numbersAllowed($full, $facts, $reference, $analysis)) {
            return ['ok' => false, 'text' => '', 'reason' => 'model_unverified_numbers'];
        }
        return ['ok' => true, 'text' => $full, 'reason' => ''];
    }

    private static function cleanText(string $t): string
    {
        $t = str_replace(['**', '__', '`', "\r", "\n", "\t"], ['', '', '', ' ', ' ', ' '], $t);
        $t = preg_replace('/\s+/u', ' ', $t);
        $t = (string)$t;
        $t = preg_replace('/^[\s"\'“”‘’]+|[\s"\'“”‘’]+$/u', '', $t);
        return trim((string)$t);
    }

    /** 禁词/承诺/竞品/行情/错口径表述 */
    private static function hasBannedClaim(string $text): bool
    {
        // 1.0.269：参考口径固定说明「平台同品类整件挂价 / 站内同品类整件参考」是对参考来源的描述，
        // 不属于「套用小程序整件/半件定价」；先剥离这两个固定短语再判禁词，其余「整件/半件」表述仍拦截。
        $probe = str_replace(['整件挂价', '整件参考'], '', $text);
        $patterns = [
            '/竞品|竞争对手|对手价|同行价|同行报价|市场价|行情|行业均价|行业价|批发市场|惠农|淘宝|拼多多|京东|美团|抖音|快手|1688/u',
            '/最低价|全网最低|最便宜|绝对|保证|包赚|稳赚|一定能|肯定能|必然|零风险|闭眼|稳赚不赔/u',
            '/月销|销量|爆款|热销|排名第一|第一品牌|销售额/u',
            // PC 口径：不得套小程序模型/85% 红线/四类客户/整件半件（固定参考说明「整件挂价/整件参考」已在上方剥离）
            '/四类(?:客户|客群)|整件|半件|起订量?|85\s*%|阶梯价/u',
            // 分润后所得数字 / 净赚承诺（PC 页面不展示分润所得数字）
            '/分润后(?:商户)?(?:所得|留存|到手|净得|收益)[^。；]{0,16}[¥￥]?\s*\d/u',
            '/(?:商户)?净得|净赚|到手利润|保证.*利润|利润保证/u',
            '/无需确认|不用确认|直接保存|可自动通过/u',
        ];
        foreach ($patterns as $p) {
            if (preg_match($p, $probe)) return true;
        }
        return false;
    }

    // ---------------------------------------------------------------- 数字白名单校验

    private static function numbersAllowed(string $full, array $facts, array $reference, array $analysis): bool
    {
        $prices = [];
        $pcts = [];
        $counts = [0.0, 1.0, 2.0, (float)AiPriceAssistRules::SAMPLE_MIN];
        $addPrice = function ($v) use (&$prices) {
            $v = (float)$v;
            if (is_finite($v)) $prices[] = $v;
        };
        $addPct = function ($v) use (&$pcts) {
            $v = (float)$v;
            if (is_finite($v)) $pcts[] = $v;
        };
        $addPrice(0);
        $addPrice($facts['cost'] ?? 0);
        $addPrice($analysis['floors']['min_price'] ?? 0);
        foreach ((array)($facts['suggestions'] ?? []) as $s) {
            $addPrice($s['price'] ?? 0);
            $addPrice($s['unit_cost'] ?? 0);
            if (($s['margin_pct'] ?? null) !== null) $addPct($s['margin_pct']);
        }
        $addPct(0);
        $addPct(100);
        $addPct(round((float)($facts['target_margin'] ?? 0) * 100, 1));
        if (!empty($analysis['tier2_rule'])) {
            $v = (float)($analysis['tier2_rule']['value'] ?? 0);
            $addPct($v);
            $addPct(abs($v));
            $addPrice(abs($v));
            $addPrice($v);
        }
        if (isset($analysis['tier2_effect']['effect_pct'])) $addPct((float)$analysis['tier2_effect']['effect_pct']);
        if (isset($analysis['tier2_effect']['diff'])) {
            $addPrice((float)$analysis['tier2_effect']['diff']);
            $addPrice(abs((float)$analysis['tier2_effect']['diff']));
        }
        if (isset($analysis['min_margin_pct'])) $addPct((float)$analysis['min_margin_pct']);
        if (isset($analysis['max_margin_pct'])) $addPct((float)$analysis['max_margin_pct']);
        if (!empty($reference['available'])) {
            foreach (['min', 'p25', 'p50', 'p75', 'max'] as $k) $addPrice($reference[$k] ?? 0);
        }
        foreach (['sample', 'sample_raw', 'excluded', 'tier2_sample', 'tier1_sample'] as $k) {
            if (isset($reference[$k])) $counts[] = (float)$reference[$k];
        }
        $counts[] = (float)($analysis['group_count'] ?? 0);
        $counts[] = (float)($analysis['below_cost_count'] ?? 0);
        $counts[] = (float)($analysis['suggestion_count'] ?? 0);
        $counts[] = (float)($facts['group_count'] ?? 0);

        $inSet = function (float $v, array $set, bool $allowRound = true): bool {
            foreach ($set as $a) {
                if (abs($v - $a) <= 0.011) return true;
                if ($allowRound) {
                    if (abs($v - round($a)) <= 0.011) return true;
                    if (abs($v - round($a, 1)) <= 0.011) return true;
                    if (abs($v - floor($a)) <= 0.011) return true;
                    if (abs($v - ceil($a)) <= 0.011) return true;
                } else {
                    if (abs($v - round($a)) <= 0.011) return true;
                    if (abs($v - round($a, 1)) <= 0.011) return true;
                }
            }
            return false;
        };

        // 1) 价格：¥x、x元、¥a–b、a–b 元
        if (preg_match_all('/[¥￥]\s*(\d+(?:\.\d+)?)(?:\s*[-–~至]\s*[¥￥]?\s*(\d+(?:\.\d+)?))?/u', $full, $m, PREG_SET_ORDER)) {
            foreach ($m as $g) {
                if (!$inSet((float)$g[1], $prices)) return false;
                if (isset($g[2]) && $g[2] !== '' && !$inSet((float)$g[2], $prices)) return false;
            }
        }
        if (preg_match_all('/(\d+(?:\.\d+)?)\s*[-–~至]\s*(\d+(?:\.\d+)?)\s*元/u', $full, $m, PREG_SET_ORDER)) {
            foreach ($m as $g) {
                if (!$inSet((float)$g[1], $prices) || !$inSet((float)$g[2], $prices)) return false;
            }
        }
        if (preg_match_all('/(\d+(?:\.\d+)?)\s*元/u', $full, $m)) {
            foreach ($m[1] as $v) {
                if (!$inSet((float)$v, $prices)) return false;
            }
        }
        // 2) 百分比：x%
        if (preg_match_all('/(\d+(?:\.\d+)?)\s*%/u', $full, $m)) {
            foreach ($m[1] as $v) {
                if (!$inSet((float)$v, $pcts, false)) return false;
            }
        }
        // 3) 组/项/个/档 计数：须为输入中出现的组数/项数等
        if (preg_match_all('/(\d+(?:\.\d+)?)\s*(?:组|项|个|档)/u', $full, $m)) {
            foreach ($m[1] as $v) {
                if (!$inSet((float)$v, $counts)) return false;
            }
        }
        // 4) 样本数：样本 n / 样本 n=xx
        if (preg_match_all('/样本\s*(?:n\s*=\s*)?(\d+)/u', $full, $m)) {
            foreach ($m[1] as $v) {
                if (!$inSet((float)$v, $counts)) return false;
            }
        }
        return true;
    }

    // ================================================================ 文案格式工具

    private static function labelOf(array $s): string
    {
        $label = trim((string)($s['label'] ?? ''));
        if ($label === '' || mb_strlen($label) > 10) {
            $key = (string)($s['key'] ?? '');
            if ($key === 'min_price') return '最低销售价';
            if ($key === 'tier2') return '第二档';
            if (strpos($key, 'group') === 0) return '买家分组专属价';
            return '建议价';
        }
        return $label;
    }

    public static function fmtNum($v): string
    {
        return AiPriceAssistRules::fmtNum($v);
    }

    public static function fmtPct($v): string
    {
        return AiPriceAssistRules::fmtPct($v);
    }
}
