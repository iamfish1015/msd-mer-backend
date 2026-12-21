<?php
// +----------------------------------------------------------------------
// | 每食达 · AI 填价助手（1.0.268）· 纯规则/统计/文案/模型输出校验（无框架、无 DB、无网络）
// | 定位（冻结契约 §2）：
// |   - 价格数字由前端规则算，后端不重复算价；本文件只做：
// |     1) 入参归一化（白名单字段、容错、成本/毛利/建议价解析）；
// |     2) 站内参考区间统计（样本剔除异常价、分位数、众数单位；1.0.269 起按「整件参考」口径：排除半件 SKU 与 <¥1 测试/脏价）；
// |     3) 规则模板文案（AI 不可用时的降级，≤2 句 + 1 条注意、≤180 字）；
// |     4) 模型入参/prompt 与输出校验（只允许输入数字、禁止编造竞品/行情/成本、禁 PII、≤180 字）。
// |   - 不返回商家/商品名；不联网；不写任何表。
// | 版本：RULE price-1.0 / PROMPT price-assist-v1 / TEMPLATE price-tpl-20261215-v1
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

class AiPriceAssistRules
{
    const RULE_VERSION = 'price-1.0';
    const PROMPT_VERSION = 'price-assist-v1';
    const TEMPLATE_VERSION = 'price-tpl-20261215-v1';

    /** 参考样本下限（含异常价剔除后的有效样本） */
    const SAMPLE_MIN = 20;
    /** 异常价剔除：均值 ± 3σ（样本标准差，单轮） */
    const OUTLIER_SIGMA = 3.0;
    /** AI/模板文案上限（字符） */
    const MAX_TEXT = 180;
    /** 建议价最多接收条数（前端目前 12 条；超出的忽略） */
    const MAX_SUGGESTIONS = 24;
    /** 送入模型的建议价摘要条数 */
    const MAX_AI_SUGGESTIONS = 12;
    /** 价格上限（防脏数据；数据库 decimal(10,2) 最大 99999999.99，这里取更保守值） */
    const MAX_PRICE = 1000000.0;
    /** 参考价基准档位：min_qty=1 */
    const MIN_QTY_BASIS = 1;
    /**
     * 1.0.269 参考样本口径 C（整件参考）：
     *  - 排除半件 SKU 挂价（SKU 标签含半件词，如「2.5kg×2包（半件）」）；
     *  - 排除 <¥1 的支付测试/脏价（生产 1101 曾混入下架支付测试商品 508/514 的 ¥0.01 挂价，把 min 拉低到 0.01；
     *    真实批量挂价均 ≥¥80，¥1 下限只拦测试/脏价）。
     * 一键退化 B（只排半件、不排 <¥1，保留方案 A 的含隐藏与门槛 20）：
     *  1) 删除 AiPriceAssistService::sampleRows() 中 `->where('t.price', '>=', AiPriceAssistRules::MIN_SAMPLE_PRICE)` 一行；
     *  2) 本常量改 0.0（或注释掉）。其余代码/文案/门槛/隐藏口径不变；退化后 1101 预期 raw=35/sample=34/min=0.01。
     */
    const MIN_SAMPLE_PRICE = 1.0;
    /**
     * 半件 SKU 标签词。整件/半件仅由 SKU 标签区分：生产实测 product.unit_name 均为「件」、
     * `eb_store_product_sku` 为 0 行、min_qty=1 无法区分；半件标记来自 `eb_store_product_attr_value.sku`
     * （商品 2 包装属性「2.5kg×4包（整件）-!-2.5kg×2包（半件）」→ SKU 标签「2.5kg×2包（半件）」）。
     * 词表避开「半壳/半成品/半干」等非半件词；无 SKU 标签（单规格）按整件保留。
     */
    const HALF_SKU_PATTERN = '/(?:半件|半份|半箱|半包|半袋|半盒|半只|半个|半条|半片|半提|半打|半斤|半公斤|[（(]半[）)])/u';

    const CUSTOMER_TYPES = ['restaurant', 'chain', 'canteen', 'wholesale'];
    const CUSTOMER_TYPE_NAMES = [
        'restaurant' => '餐饮门店',
        'chain' => '餐饮连锁',
        'canteen' => '食堂集采',
        'wholesale' => '二批渠道',
    ];
    const CUSTOMER_TYPE_ALIASES = [
        '餐饮门店' => 'restaurant', '门店' => 'restaurant',
        '餐饮连锁' => 'chain', '连锁' => 'chain',
        '食堂集采' => 'canteen', '食堂' => 'canteen',
        '二批渠道' => 'wholesale', '二批' => 'wholesale', '批发' => 'wholesale',
    ];

    const NOTE_REF_AVAILABLE = '站内同品类整件参考（含平台同品类挂价），非承诺';
    const NOTE_REF_UNAVAILABLE = '同品类样本不足，暂不提供参考';

    const MSG_BAD_CATE = '类目编码不正确';
    const MSG_BAD_CUSTOMER_TYPE = '客户类型不正确';
    const MSG_BAD_INPUT = '参数不正确，请检查成本与建议价后重试';
    const MSG_TOO_LARGE = '请求参数过大';

    // ================================================================ 入参归一化

    /**
     * 归一化请求（只读取契约字段，其余忽略；非法数字按 0 容错；只有 customer_type 非法才报错）。
     * @return array{ok:bool,error:string,facts:array,meta:array}
     */
    public static function normalizeRequest(array $raw): array
    {
        $productId = max(0, (int)self::num($raw['product_id'] ?? 0, 0));
        $cateCode = trim((string)($raw['cate_code'] ?? ''));
        if ($cateCode !== '' && !preg_match('/^\d{2,8}$/', $cateCode)) {
            return ['ok' => false, 'error' => self::MSG_BAD_CATE, 'facts' => [], 'meta' => []];
        }
        $ctRaw = trim((string)($raw['customer_type'] ?? ''));
        $ct = self::normalizeCustomerType($ctRaw);
        if ($ct === '') {
            if ($ctRaw === '') {
                $ct = 'restaurant';
            } else {
                return ['ok' => false, 'error' => self::MSG_BAD_CUSTOMER_TYPE, 'facts' => [], 'meta' => []];
            }
        }

        $cost = self::priceNum($raw['cost'] ?? 0);
        $halfRaw = $raw['half_cost'] ?? null;
        $halfProvided = ($halfRaw !== null && $halfRaw !== '' && is_numeric($halfRaw) && (float)$halfRaw > 0);
        $halfCost = $halfProvided ? self::priceNum($halfRaw) : ($cost > 0 ? round($cost / 2, 2) : 0.0);
        $halfAssumed = !$halfProvided || ($cost > 0 && abs($halfCost - $cost / 2) <= 0.005);
        $target = self::marginNum($raw['target_margin'] ?? 0);
        $skuPrice = self::priceNum($raw['sku_price'] ?? 0);
        $halfSkuPrice = self::priceNum($raw['half_sku_price'] ?? 0);

        $suggRaw = $raw['suggestions'] ?? [];
        if (!is_array($suggRaw)) $suggRaw = [];
        $suggestions = [];
        $halfUsed = false;
        foreach ($suggRaw as $s) {
            if (!is_array($s)) continue;
            $price = self::priceNum($s['price'] ?? 0);
            if ($price <= 0) continue;
            $sku = trim((string)($s['sku'] ?? ''));
            $label = trim((string)($s['label'] ?? ''));
            $skuKey = strtolower(trim((string)($s['sku_key'] ?? '')));
            if ($sku === '' && $label === '') $sku = '整件';
            if ($label === '') $label = $sku;
            $isHalf = in_array($skuKey, ['half', 'half_sku'], true)
                || mb_strpos($sku, '半') !== false
                || mb_strpos($label, '半') !== false;
            $sct = self::normalizeCustomerType((string)($s['customer_type'] ?? ''));
            if ($sct === '') $sct = $ct;
            $minQty = max(1, min(100000, (int)self::num($s['min_qty'] ?? 1, 1)));
            $unitCost = $isHalf ? $halfCost : $cost;
            $margin = ($unitCost > 0 && $price > 0) ? round(($price - $unitCost) / $price, 4) : null;
            if ($isHalf) $halfUsed = true;
            $suggestions[] = [
                'sku' => mb_substr($sku, 0, 16),
                'label' => mb_substr($label, 0, 24),
                'sku_key' => $isHalf ? 'half' : 'whole',
                'customer_type' => $sct,
                'min_qty' => $minQty,
                'price' => round($price, 2),
                'unit_cost' => round($unitCost, 2),
                'margin' => $margin,
                'margin_pct' => $margin === null ? null : round($margin * 100, 1),
            ];
            if (count($suggestions) >= self::MAX_SUGGESTIONS) break;
        }

        $facts = [
            'product_id' => $productId,
            'cate_code' => $cateCode,
            'customer_type' => $ct,
            'customer_type_name' => self::customerTypeName($ct),
            'cost' => $cost,
            'half_cost' => $halfCost,
            'half_cost_assumed' => $halfAssumed,
            'target_margin' => $target,
            'sku_price' => $skuPrice,
            'half_sku_price' => $halfSkuPrice,
            'suggestions' => $suggestions,
            'half_used' => $halfUsed,
        ];
        $meta = [
            'input_ok' => true,
            'suggestions_count' => count($suggestions),
            'suggestions_sent' => min(count($suggestions), self::MAX_AI_SUGGESTIONS),
            'half_used' => $halfUsed,
            'half_cost_assumed' => $halfAssumed,
            'has_cost' => $cost > 0,
        ];
        return ['ok' => true, 'error' => '', 'facts' => $facts, 'meta' => $meta];
    }

    /** 客户类型归一化：key / 中文标签 / 常见别名；非法返回 '' */
    public static function normalizeCustomerType(string $v): string
    {
        $v = trim($v);
        if ($v === '') return '';
        $low = strtolower($v);
        if (in_array($low, self::CUSTOMER_TYPES, true)) return $low;
        if (isset(self::CUSTOMER_TYPE_ALIASES[$v])) return self::CUSTOMER_TYPE_ALIASES[$v];
        if (isset(self::CUSTOMER_TYPE_ALIASES[$low])) return self::CUSTOMER_TYPE_ALIASES[$low];
        return '';
    }

    public static function customerTypeName(string $key): string
    {
        return self::CUSTOMER_TYPE_NAMES[$key] ?? $key;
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

    /** 目标毛利归一：0.20 与 20 都接受，统一为 0–0.95 小数 */
    private static function marginNum($v): float
    {
        $n = self::num($v, 0.0);
        if (!is_finite($n) || $n <= 0) return 0.0;
        if ($n > 1.0 && $n <= 100.0) $n = $n / 100.0;
        if ($n > 0.95) $n = 0.95;
        return round($n, 4);
    }

    // ================================================================ 参考区间统计

    /**
     * 1.0.269 整件口径：SKU 标签是否为半件（供 AiPriceAssistService::sampleRows() 过滤）。
     * 例：「2.5kg×2包（半件）」→ true；「2.5kg×4包（整件）」/「标准装」/ 空串（单规格）→ false。
     * 说明：仅按标签词判定，不误伤「半壳/半成品/半干」等含「半」但非半件词。
     */
    public static function isHalfSku(string $sku): bool
    {
        $sku = trim($sku);
        return $sku !== '' && preg_match(self::HALF_SKU_PATTERN, $sku) === 1;
    }

    /**
     * 对原始样本（[{price, unit_name}]）做异常价剔除 + 分位数 + 众数单位。
     * 规则：SQL 已过滤 price>0；此处再做 mean±3σ（样本标准差，单轮）剔除；
     *       若剔除后 <2 条则保留原样本（不因极端小样本误删）；分位数用线性插值（R-7 / PERCENTILE.INC）。
     * @return array{raw:int,excluded:int,sample:int,min:?float,p25:?float,p50:?float,p75:?float,max:?float,unit:string,prices:array}
     */
    public static function summarizeSamples(array $rows): array
    {
        $prices = [];
        $units = [];
        foreach ($rows as $r) {
            if (!is_array($r)) continue;
            $p = (float)($r['price'] ?? 0);
            if (!is_finite($p) || $p <= 0) continue;
            $prices[] = $p;
            $units[] = trim((string)($r['unit_name'] ?? ''));
        }
        $raw = count($prices);
        $keptPrices = $prices;
        $keptUnits = $units;
        $excluded = 0;
        if ($raw >= 3) {
            $mean = array_sum($prices) / $raw;
            $var = 0.0;
            foreach ($prices as $p) {
                $var += ($p - $mean) * ($p - $mean);
            }
            $sd = sqrt($var / ($raw - 1));
            if ($sd > 0) {
                $lo = $mean - self::OUTLIER_SIGMA * $sd;
                $hi = $mean + self::OUTLIER_SIGMA * $sd;
                $kp = [];
                $ku = [];
                foreach ($prices as $i => $p) {
                    if ($p >= $lo - 1e-9 && $p <= $hi + 1e-9) {
                        $kp[] = $p;
                        $ku[] = $units[$i];
                    }
                }
                if (count($kp) >= 2 && count($kp) < $raw) {
                    $keptPrices = $kp;
                    $keptUnits = $ku;
                    $excluded = $raw - count($kp);
                }
            }
        }
        $n = count($keptPrices);
        if ($n === 0) {
            return [
                'raw' => $raw, 'excluded' => 0, 'sample' => 0,
                'min' => null, 'p25' => null, 'p50' => null, 'p75' => null, 'max' => null,
                'unit' => '件', 'prices' => [],
            ];
        }
        sort($keptPrices, SORT_NUMERIC);
        $unit = self::modeUnit($keptUnits);
        return [
            'raw' => $raw,
            'excluded' => $excluded,
            'sample' => $n,
            'min' => round($keptPrices[0], 2),
            'p25' => round(self::quantile($keptPrices, 0.25), 2),
            'p50' => round(self::quantile($keptPrices, 0.50), 2),
            'p75' => round(self::quantile($keptPrices, 0.75), 2),
            'max' => round($keptPrices[$n - 1], 2),
            'unit' => $unit,
            'prices' => $keptPrices,
        ];
    }

    /** 线性插值分位数（R-7 / Excel PERCENTILE.INC）；$sorted 为升序数值数组 */
    public static function quantile(array $sorted, float $p): float
    {
        $n = count($sorted);
        if ($n === 0) return 0.0;
        if ($n === 1) return (float)$sorted[0];
        $p = max(0.0, min(1.0, $p));
        $h = ($n - 1) * $p;
        $lo = (int)floor($h);
        $hi = (int)ceil($h);
        if ($lo === $hi) return (float)$sorted[$lo];
        return (float)$sorted[$lo] + ($h - $lo) * ((float)$sorted[$hi] - (float)$sorted[$lo]);
    }

    /** 众数单位；空/缺失按「件」；并列时优先「件」，否则取先出现者 */
    private static function modeUnit(array $units): string
    {
        $counts = [];
        foreach ($units as $u) {
            $u = trim((string)$u);
            if ($u === '') $u = '件';
            $counts[$u] = ($counts[$u] ?? 0) + 1;
        }
        if (!$counts) return '件';
        $max = max($counts);
        $cands = [];
        foreach ($counts as $u => $c) {
            if ($c === $max) $cands[] = (string)$u;
        }
        if (in_array('件', $cands, true)) return '件';
        return $cands[0];
    }

    /** 参考区间空结构（available=false；统计值为 null；sample=0） */
    public static function emptyReference(string $customerType = ''): array
    {
        return [
            'available' => false,
            'sample' => 0,
            'sample_raw' => 0,
            'excluded' => 0,
            'level' => 'none',
            'cate_code' => '',
            'l1' => '',
            'l2' => '',
            'customer_type' => $customerType,
            'min_qty' => self::MIN_QTY_BASIS,
            'min' => null,
            'p25' => null,
            'p50' => null,
            'p75' => null,
            'max' => null,
            'unit' => '件',
            'note' => self::NOTE_REF_UNAVAILABLE,
            'sample_min' => self::SAMPLE_MIN,
        ];
    }

    // ================================================================ 建议价分析（只做解释/风险，不重算价）

    /**
     * 基于前端传入的 suggestions + 成本，计算用于解释与风险提示的派生量。
     * 注意：本方法不生成/修改任何建议价；price 全部来自入参。
     */
    public static function analyze(array $facts): array
    {
        $sugg = (array)($facts['suggestions'] ?? []);
        $cost = (float)($facts['cost'] ?? 0);
        $half = (float)($facts['half_cost'] ?? 0);
        $sp = (float)($facts['sku_price'] ?? 0);
        $hsp = (float)($facts['half_sku_price'] ?? 0);

        $wholeFloor = $sp > 0 ? max($cost, round($sp * 0.85, 2)) : $cost;
        $halfFloor = $hsp > 0 ? max($half, round($hsp * 0.85, 2)) : $half;

        $baseWhole = self::findSuggestion($sugg, 'whole', (string)$facts['customer_type'], self::MIN_QTY_BASIS)
            ?: self::firstOf($sugg, 'whole');
        $baseHalf = self::findSuggestion($sugg, 'half', (string)$facts['customer_type'], self::MIN_QTY_BASIS)
            ?: self::firstOf($sugg, 'half');
        $base = $baseWhole ?: ($baseHalf ?: (count($sugg) ? $sugg[0] : null));

        // 二批渠道对照：仅当基准为餐饮门店同 SKU 时给「二批渠道起订 1 件…」；否则不写让利句
        $wholesale = null;
        if (is_array($base) && ($base['customer_type'] ?? '') === 'restaurant' && (float)$base['price'] > 0) {
            $w = self::findSuggestion($sugg, (string)$base['sku_key'], 'wholesale', self::MIN_QTY_BASIS);
            if (is_array($w)) {
                $disc = round((1 - (float)$w['price'] / (float)$base['price']) * 100, 1);
                if ($disc > 0.1 && $disc <= 50.0) {
                    $w['discount_pct'] = $disc;
                    $wholesale = $w;
                }
            }
        }

        $belowCost = false;
        $belowRedline = false;
        $nearRedline = false;
        $margins = [];
        foreach ($sugg as $s) {
            $isHalf = ($s['sku_key'] ?? 'whole') === 'half';
            $floor = $isHalf ? $halfFloor : $wholeFloor;
            $uc = (float)($s['unit_cost'] ?? 0);
            $price = (float)($s['price'] ?? 0);
            if ($uc > 0 && $price < $uc - 0.005) $belowCost = true;
            if ($floor > 0) {
                if ($price < $floor - 0.005) {
                    $belowRedline = true;
                } elseif ($price <= $floor + max(0.01, $floor * 0.01) + 1e-9) {
                    // 贴线：等于下限，或在下限上方 1% 以内
                    $nearRedline = true;
                }
            }
            if (($s['margin_pct'] ?? null) !== null) $margins[] = (float)$s['margin_pct'];
        }
        $minMargin = $margins ? min($margins) : null;
        $maxMargin = $margins ? max($margins) : null;
        $thinMargin = ($minMargin !== null && $minMargin < 5.0);

        return [
            'base' => $base,
            'wholesale' => $wholesale,
            'floors' => ['whole' => round($wholeFloor, 2), 'half' => round($halfFloor, 2)],
            'redline_pct' => 85,
            'below_cost' => $belowCost,
            'below_redline' => $belowRedline,
            'near_redline' => $nearRedline,
            'thin_margin' => $thinMargin,
            'min_margin_pct' => $minMargin,
            'max_margin_pct' => $maxMargin,
            'half_used' => !empty($facts['half_used']),
            'suggestion_count' => count($sugg),
        ];
    }

    /** 风险/提示编码（用于日志 warnings_count/result_json；不直接展示给前端） */
    public static function warnings(array $facts, array $reference, array $analysis): array
    {
        $out = [];
        if (!empty($analysis['below_cost'])) $out[] = 'below_cost';
        if (!empty($analysis['below_redline'])) $out[] = 'below_redline';
        if (!empty($analysis['near_redline'])) $out[] = 'near_redline';
        if (!empty($analysis['thin_margin'])) $out[] = 'thin_margin';
        if (!empty($facts['half_used']) && !empty($facts['half_cost_assumed'])) $out[] = 'half_cost_assumed';
        if (empty($reference['available'])) {
            $out[] = 'reference_unavailable';
        } elseif (($reference['level'] ?? '') === 'tier1') {
            $out[] = 'reference_tier1';
        }
        return $out;
    }

    private static function findSuggestion(array $sugg, string $skuKey, string $ct, int $minQty): ?array
    {
        foreach ($sugg as $s) {
            if (($s['sku_key'] ?? '') === $skuKey && ($s['customer_type'] ?? '') === $ct && (int)($s['min_qty'] ?? 0) === $minQty) {
                return $s;
            }
        }
        return null;
    }

    private static function firstOf(array $sugg, string $skuKey): ?array
    {
        foreach ($sugg as $s) {
            if (($s['sku_key'] ?? '') === $skuKey) return $s;
        }
        return null;
    }

    // ================================================================ 规则模板文案（AI 降级）
    /**
     * 规则模板：≤2 句说明 + 1 条注意，≤180 字；只使用入参已有数字；确定性输出。
     * 优先级：低于成本 > 低于红线 > 贴近红线 > 毛利偏薄 > 半件估算 > 站内参考 > 泛化提示。
     */
    public static function template(array $facts, array $reference, array $analysis): string
    {
        $cost = (float)($facts['cost'] ?? 0);
        $sugg = (array)($facts['suggestions'] ?? []);
        $targetPct = self::fmtPct(((float)($facts['target_margin'] ?? 0)) * 100);
        $refAvail = !empty($reference['available']);
        $sample = (int)($reference['sample'] ?? 0);
        $p50 = $refAvail ? self::fmtNum((float)($reference['p50'] ?? 0)) : '';
        $halfAssumed = !empty($facts['half_cost_assumed']);
        $halfUsed = !empty($facts['half_used']);

        // 极端兜底：无成本且无建议价
        if ($cost <= 0 && !$sugg) {
            $s1 = '未获取到成本与建议价，暂无法按毛利反推';
            $s2 = $refAvail ? ('站内同品类参考中位 ¥' . $p50 . '（样本 ' . $sample . '）') : '同品类样本不足，暂不提供参考';
            $note = '请先补填成本与目标毛利后再测算。';
            return self::composeTemplate($s1, $s1, $s2, $s2, $note, $note);
        }
        // 无成本但有建议价：无法校验毛利
        if ($cost <= 0) {
            $first = $sugg[0];
            $s1 = '已按规则生成建议价（如' . self::skuWord($first) . ' ¥' . self::fmtNum((float)$first['price']) . '），未填成本无法校验毛利';
            $s2 = $refAvail ? ('站内同品类参考中位 ¥' . $p50 . '（样本 ' . $sample . '），可作对照') : '同品类样本不足，暂不提供参考';
            $note = '请补填成本后重新测算，采用前请核对。';
            $s2Short = $refAvail ? ('同品类参考中位 ¥' . $p50) : '同品类样本不足';
            return self::composeTemplate($s1, $s1, $s2, $s2Short, $note, '请核对后采用。');
        }
        // 有成本但无建议价
        $base = $analysis['base'] ?? null;
        if (!is_array($base)) {
            $s1 = '已按成本 ¥' . self::fmtNum($cost) . '、目标毛利 ' . $targetPct . '% 测算';
            $s2 = $refAvail ? ('站内同品类参考中位 ¥' . $p50 . '（样本 ' . $sample . '），可作对照') : '同品类样本不足，暂不提供参考';
            $note = '请确认参数后查看建议价表，采用前请核对。';
            $s2Short = $refAvail ? ('同品类参考中位 ¥' . $p50) : '同品类样本不足';
            return self::composeTemplate($s1, $s1, $s2, $s2Short, $note, '请核对后采用。');
        }

        $word = self::skuWord($base);
        $basePrice = self::fmtNum((float)$base['price']);
        $s1 = $word . '按 ' . $targetPct . '% 毛利反推基准 ¥' . $basePrice;
        $w = $analysis['wholesale'] ?? null;
        if (is_array($w) && isset($w['discount_pct'])) {
            $s1 .= '；二批渠道起订 ' . (int)$w['min_qty'] . ' 件 ¥' . self::fmtNum((float)$w['price'])
                . '，毛利约 ' . self::fmtPct((float)($w['margin_pct'] ?? 0)) . '%';
        }

        $belowCost = !empty($analysis['below_cost']);
        $belowRedline = !empty($analysis['below_redline']);
        $nearRedline = !empty($analysis['near_redline']);
        $thin = !empty($analysis['thin_margin']);
        $minMargin = $analysis['min_margin_pct'] ?? null;

        if ($belowRedline) {
            $s2 = '部分档位低于 85% 售价红线，已按边界兜底，不建议再降';
            $s2Short = '部分档位低于 85% 红线，已兜底';
        } elseif ($nearRedline) {
            $s2 = '部分档位已贴近 85% 售价红线，不建议再降';
            $s2Short = '部分档位已贴近 85% 红线，不建议再降';
        } elseif ($refAvail) {
            $s2 = '站内同品类参考中位 ¥' . $p50 . '（样本 ' . $sample . '），可作对照';
            $s2Short = '同品类参考中位 ¥' . $p50;
        } else {
            $s2 = '同品类样本不足，价格按成本与目标毛利测算';
            $s2Short = '同品类样本不足';
        }

        if ($belowCost) {
            $note = '部分档位低于成本，请上调价格或复核成本。';
            $noteShort = '部分档位低于成本，请复核。';
        } elseif ($belowRedline) {
            $note = '低于红线的档位已按成本/85% 红线兜底，请核对。';
            $noteShort = '贴线档位已按红线兜底，请核对。';
        } elseif ($nearRedline) {
            $note = '贴线档位按 85% 红线/成本兜底，不建议再降。';
            $noteShort = '贴线档位按红线兜底，不建议再降。';
        } elseif ($thin && $minMargin !== null) {
            $note = '最低档毛利率约 ' . self::fmtPct((float)$minMargin) . '%，偏薄，建议复核。';
            $noteShort = '最低档毛利偏薄，建议复核。';
        } elseif ($halfAssumed && $halfUsed) {
            $note = '半件成本按整件/2 估算，如实际不同请改。';
            $noteShort = '半件成本按整件/2 估算，如不同请改。';
        } elseif ($refAvail) {
            $note = '参考为平台同品类整件挂价（含已隐藏/未上架商品），非成交承诺。';
            $noteShort = '参考为平台同品类整件挂价，非成交承诺。';
        } else {
            $note = '请结合自身成本与库存确认后采用。';
            $noteShort = '请核对后采用。';
        }
        return self::composeTemplate($s1, $s1, $s2, $s2Short, $note, $noteShort);
    }

    /**
     * 组合模板并保证 ≤180 字：依次尝试 完整→短句→短注意→硬截断（最后手段）。
     */
    private static function composeTemplate(string $s1, string $s1Short, string $s2, string $s2Short, string $note, string $noteShort): string
    {
        $cands = [
            $s1 . '。' . $s2 . '。注意：' . $note,
            $s1Short . '。' . $s2 . '。注意：' . $note,
            $s1Short . '。' . $s2Short . '。注意：' . $note,
            $s1Short . '。' . $s2Short . '。注意：' . $noteShort,
        ];
        foreach ($cands as $c) {
            $c = self::cleanText($c);
            if (mb_strlen($c) <= self::MAX_TEXT) return $c;
        }
        $c = self::cleanText($cands[3]);
        return mb_substr($c, 0, self::MAX_TEXT - 1) . '…';
    }

    // ================================================================ 模型 prompt / payload

    /**
     * 精简 system prompt（1.0.268 实测：deepseek-flash 为推理型模型，system 越长 reasoning 越长；
     * 精简后典型 reasoning 200–600 tokens、1.7–3.5s，配合 MAX_TOKENS=800 成功率高；数字/禁词/PII 仍由代码强校验兜底）。
     */
    public static function systemPrompt(): string
    {
        return implode("\n", [
            '你是餐饮冻品B2B平台的定价说明助手。只依据用户JSON中的数字解释系统已算出的建议价、毛利与站内同品类参考区间。',
            '规则：1) 只能用输入JSON中出现的数字（价格/成本/毛利%/参考分位/样本数/起订量/红线85%），禁止编造新的价格、成本、毛利、折扣、竞品、行情、行业均价、销量或成交数据；',
            '2) 禁提商家名/品牌名/商品名/联系方式，禁承诺成交/销量/最低价/保证赚钱，禁“竞品/同行/市场价/行情/批发市场/电商平台”等比较；',
            '3) 只输出JSON：{"text":"1-2句说明，≤100字","risks":["1条注意，≤40字，不要加‘注意：’前缀"]}，不要Markdown/代码块/多余文字，全文≤180字；',
            '4) text说明基准价怎么来、让利后毛利变化，数字必须与输入一致；risks从红线/成本/半件估算/参考样本里选最相关一条；',
            '5) reference.available=false时不得给参考价或中位价，只按成本与目标毛利解释；参考为平台同品类整件挂价（含已隐藏/未上架商品），不得说成“在售”或成交价；',
            '6) near_redline或below_redline为true时优先提示85%红线/成本兜底；否则若half_cost_assumed=true且含半件建议，可提示半件成本按整件/2估算。',
            '7) ' . AiJargonSanitizer::promptRule(),
        ]);
    }

    /** 模型用户消息 payload（≤12 条建议摘要；不含商家/商品名/联系方式/原始输入） */
    public static function buildAiPayload(array $facts, array $reference, array $analysis): array
    {
        $out = [];
        foreach (array_slice((array)($facts['suggestions'] ?? []), 0, self::MAX_AI_SUGGESTIONS) as $s) {
            $out[] = [
                'sku' => ($s['sku_key'] ?? 'whole') === 'half' ? '半件' : '整件',
                'customer_type' => (string)$s['customer_type'],
                'customer_type_name' => self::customerTypeName((string)$s['customer_type']),
                'min_qty' => (int)$s['min_qty'],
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
                'note' => '站内同品类整件参考（含平台同品类挂价），非承诺',
            ]);
        } else {
            $refOut['sample'] = (int)($reference['sample'] ?? 0);
            $refOut['note'] = '样本不足，不提供参考价';
        }
        return [
            'category' => [
                'cate_code' => (string)($facts['cate_code'] ?? ''),
                'l1' => (string)($reference['l1'] ?? ''),
                'l2' => (string)($reference['l2'] ?? ''),
            ],
            'customer_type' => (string)($facts['customer_type'] ?? ''),
            'customer_type_name' => self::customerTypeName((string)($facts['customer_type'] ?? '')),
            'cost' => (float)($facts['cost'] ?? 0),
            'half_cost' => (float)($facts['half_cost'] ?? 0),
            'half_cost_assumed' => !empty($facts['half_cost_assumed']),
            'target_margin_pct' => round((float)($facts['target_margin'] ?? 0) * 100, 1),
            'sku_price' => (float)($facts['sku_price'] ?? 0),
            'half_sku_price' => (float)($facts['half_sku_price'] ?? 0),
            'redline' => [
                'pct' => 85,
                'whole_floor' => (float)($analysis['floors']['whole'] ?? 0),
                'half_floor' => (float)($analysis['floors']['half'] ?? 0),
            ],
            'suggestions' => $out,
            'reference' => $refOut,
            'risk_flags' => [
                'below_cost' => !empty($analysis['below_cost']),
                'below_redline' => !empty($analysis['below_redline']),
                'near_redline' => !empty($analysis['near_redline']),
                'thin_margin' => !empty($analysis['thin_margin']),
                'half_cost_assumed' => !empty($facts['half_cost_assumed']),
                'reference_available' => $refAvail,
            ],
        ];
    }

    // ================================================================ 模型输出校验

    /**
     * 校验并合并模型输出：接受 {"text","risks":[...]} 或纯文本；统一拼成「text 注意：risk」。
     * 校验：≤180 字、句子数（text≤2、risk≤1）、至少含数字、价格/百分比/件数/样本数均来自输入、
     *       无编造/承诺/竞品/行情表述、无 PII。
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
            $parsed = self::parseJsonLoose($raw);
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
            // 纯文本：如有「注意」则拆出 risk；否则原文作 text + 默认注意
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

        // 规范化：去 markdown、引号、空白；risk 去掉自带「注意：」前缀
        $text = self::cleanText($text);
        $risk = self::cleanText($risk);
        $text = AiJargonSanitizer::cleanText($text);
        $risk = AiJargonSanitizer::cleanText(AiJargonSanitizer::stripListPrefix($risk));
        $risk = preg_replace('/^注意\s*[:：]\s*/u', '', $risk);
        $risk = trim((string)$risk);
        if ($text === '' || $risk === '') return ['ok' => false, 'text' => '', 'reason' => 'model_invalid_output'];
        if (mb_strpos($text, '注意') !== false) return ['ok' => false, 'text' => '', 'reason' => 'model_invalid_output'];
        // 去掉重复句号/逗号，再统一补句号（注意：不能用 rtrim 配多字节 charlist，会按字节截断 UTF-8）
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
        if (self::scanPii($full)) return ['ok' => false, 'text' => '', 'reason' => 'model_pii'];
        if (!self::numbersAllowed($full, $facts, $reference, $analysis)) {
            return ['ok' => false, 'text' => '', 'reason' => 'model_unverified_numbers'];
        }
        return ['ok' => true, 'text' => $full, 'reason' => ''];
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

    /** 文本清洗：去 markdown 标记、首尾引号、压缩空白 */
    private static function cleanText(string $t): string
    {
        $t = str_replace(['**', '__', '`', "\r", "\n", "\t"], ['', '', '', ' ', ' ', ' '], $t);
        $t = preg_replace('/\s+/u', ' ', $t);
        $t = (string)$t;
        // 首尾引号/空白用 /u 正则去除（勿用 trim 配多字节 charlist：会按字节截断 UTF-8）
        $t = preg_replace('/^[\s"\'“”‘’]+|[\s"\'“”‘’]+$/u', '', $t);
        return trim((string)$t);
    }

    /** 禁词/承诺/竞品/行情类表述 */
    private static function hasBannedClaim(string $text): bool
    {
        $patterns = [
            '/竞品|竞争对手|对手价|同行价|同行报价|市场价|行情|行业均价|行业价|批发市场|惠农|淘宝|拼多多|京东|美团|抖音|快手|1688/u',
            '/最低价|全网最低|最便宜|绝对|保证|包赚|稳赚|一定能|肯定能|必然|零风险|闭眼|稳赚不赔/u',
            '/月销|销量|爆款|热销|排名第一|第一品牌|销售额/u',
        ];
        foreach ($patterns as $p) {
            if (preg_match($p, $text)) return true;
        }
        return false;
    }

    /** PII/联系方式扫描（用于模型入参与输出；命中即降级/拒绝） */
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

    // ---------------------------------------------------------------- 数字白名单校验

    private static function numbersAllowed(string $full, array $facts, array $reference, array $analysis): bool
    {
        $prices = [];
        $pcts = [];
        $counts = [1.0, 2.0, (float)self::SAMPLE_MIN];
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
        $addPrice($facts['half_cost'] ?? 0);
        $addPrice($facts['sku_price'] ?? 0);
        $addPrice($facts['half_sku_price'] ?? 0);
        foreach ((array)($facts['suggestions'] ?? []) as $s) {
            $addPrice($s['price'] ?? 0);
            $addPrice($s['unit_cost'] ?? 0);
            $counts[] = (float)($s['min_qty'] ?? 1);
            if (($s['margin_pct'] ?? null) !== null) $addPct($s['margin_pct']);
        }
        $addPrice($analysis['floors']['whole'] ?? 0);
        $addPrice($analysis['floors']['half'] ?? 0);
        $addPct(85);
        $addPct(100);
        $addPct(0);
        $addPct(round((float)($facts['target_margin'] ?? 0) * 100, 1));
        if (!empty($analysis['base']) && (float)($analysis['base']['price'] ?? 0) > 0) {
            $bp = (float)$analysis['base']['price'];
            foreach ((array)($facts['suggestions'] ?? []) as $s) {
                if (($s['sku_key'] ?? '') !== ($analysis['base']['sku_key'] ?? '')) continue;
                $d = round((1 - (float)$s['price'] / $bp) * 100, 1);
                if ($d >= 0 && $d <= 60) $addPct($d);
            }
        }
        if (isset($analysis['wholesale']['discount_pct'])) $addPct($analysis['wholesale']['discount_pct']);
        if (isset($analysis['min_margin_pct'])) $addPct($analysis['min_margin_pct']);
        if (isset($analysis['max_margin_pct'])) $addPct($analysis['max_margin_pct']);
        if (!empty($reference['available'])) {
            foreach (['min', 'p25', 'p50', 'p75', 'max'] as $k) $addPrice($reference[$k] ?? 0);
        }
        foreach (['sample', 'sample_raw', 'excluded', 'tier2_sample', 'tier1_sample'] as $k) {
            if (isset($reference[$k])) $counts[] = (float)$reference[$k];
        }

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
        // 3) 件数：x 件（须为输入中出现的起订量/数量）
        if (preg_match_all('/(\d+(?:\.\d+)?)\s*件/u', $full, $m)) {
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

    public static function skuWord(array $s): string
    {
        return ($s['sku_key'] ?? 'whole') === 'half' ? '半件' : '整件';
    }

    /** 数值→短文本：最多 2 位小数，去尾零（125 / 117.5 / 110.5） */
    public static function fmtNum($v): string
    {
        $v = round((float)$v, 2);
        if (abs($v - round($v)) < 0.005) return (string)(int)round($v);
        $s = number_format($v, 2, '.', '');
        return rtrim(rtrim($s, '0'), '.');
    }

    /** 百分比→短文本（14.9 / 20 / 18） */
    public static function fmtPct($v): string
    {
        $v = round((float)$v, 1);
        if (abs($v - round($v)) < 0.05) return (string)(int)round($v);
        return rtrim(rtrim(number_format($v, 1, '.', ''), '0'), '.');
    }
}
