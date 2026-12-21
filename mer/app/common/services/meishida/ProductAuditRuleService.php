<?php
// +----------------------------------------------------------------------
// | 每食达：商品审核「规则体检」唯一真源（P0-2，2026-12-16）
// |
// | 目的：
// |  - 审核弹窗/审核页先展示规则体检（阻断项 / 可整改项 / 通过项 + 证据 + 整改）；
// |  - 旧审核页（productAudit）与新商品中心待审（ProductAuditView）共用同一口径；
// |  - AI 初审只做「第二双眼睛 + 话术」，规则体检结论为唯一真源，AI 不得改判。
// |
// | 口径（与 ProductPublishGuardService / ProductAuditGuardService / ProductSchemaService 对齐）：
// |  - 阻断（不可通过）：售价 <= 0；缺主图；无可售规格；1 件档未覆盖全部可售规格；
// |    缺最低成本价（可见规格成本价 <= 0；无可售规格时成本待补录，与「无可见规格」合并为 1 项阻断）；
// |  - 需人工确认（不阻断但须确认）：负毛利（售价/档位价 < 成本价）；
// |  - 可整改/建议（不阻断通过）：合规必填 3 项（净含量/保质期/贮存条件）+
// |    进口单证（仅进口商品条件必填）；选填建议：产地/生产商/每件内装数（箱规）/SC/执行标准/包装图；
// |    主图不足 3 张、商品详情为空、包装图内容非图片链接（数据异常提示）；
// |  - 通过项：售价、主图、可售规格、1 件档覆盖、成本价、负毛利、合规必填。
// |
// | 安全边界：
// |  - 本类不写库、不调用模型；
// |  - 返回给 AI 的事实（ai_facts）不包含具体成本价、最低批发价/红线价、毛利金额；
// |    成本只以「已填齐 / 部分未填 / 待补录」状态 + 规则阻断结论出现。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use think\facade\Db;

class ProductAuditRuleService
{
    public const RULE_VERSION = 'audit-rule-20261220-1';

    /** 合规必填 3 项（与 ProductSchemaService::requiredComplianceFields 一致；storage 取 ext.storage_temp） */
    public const REQUIRED_FIELDS = [
        'net_content' => '净含量',
        'shelf_life' => '保质期',
        'storage' => '贮存条件',
    ];

    /** 选填/建议项（2026-12-20 3+ 口径：产地/生产商（建议填写）、箱规、SC、执行标准、包装图；包装图建议上传） */
    public const OPTIONAL_FIELDS = [
        'origin' => '产地',
        'producer' => '生产商',
        'box_spec' => '每件内装数（箱规）',
        'license_no' => '生产许可证号（SC）',
        'exec_standard' => '执行标准',
        'packaging_image' => '包装图片',
    ];

    /** 合规字段中文名（与旧页/小程序一致） */
    public const FIELD_LABELS = [
        'net_content' => '净含量',
        'shelf_life' => '保质期',
        'origin' => '产地',
        'producer' => '生产商',
        'storage' => '贮存条件',
        'storage_temp' => '贮存条件',
        'import_docs' => '进口单证',
        'box_spec' => '箱规（每件内装数）',
        'license_no' => '生产许可证号（SC）',
        'exec_standard' => '执行标准',
        'packaging_image' => '包装图片',
        'bar_code' => '商品条码',
    ];

    // ==================================================================
    // 入口：构建事实 / 评估 / 合并检查
    // ==================================================================

    /**
     * 从 DB 构建事实（控制器可传入已查好的数据，避免重复查询）。
     * @param array $opts images/skus/tiers/negative_profit/below_cost_approved/content_text
     */
    public static function buildFacts(int $productId, array $product, array $ext, array $opts = []): array
    {
        $images = $opts['images'] ?? null;
        if (!is_array($images)) {
            $images = self::parseImages((string)($product['image'] ?? ''), $product['slider_image'] ?? '');
        }
        $skus = $opts['skus'] ?? null;
        if (!is_array($skus)) {
            $skus = Db::name('store_product_attr_value')->where('product_id', $productId)
                ->field('sku,unique,price,cost,stock,is_show')->order('value_id', 'asc')->select()->toArray();
        }
        $tiers = $opts['tiers'] ?? null;
        if (!is_array($tiers)) {
            $tiers = Db::name('product_tier_price')->where('product_id', $productId)->where('status', 1)
                ->where('customer_type', 'restaurant')
                ->field('attr_unique,customer_type,min_qty,price')
                ->order('attr_unique', 'asc')->order('min_qty', 'asc')->select()->toArray();
        }
        $neg = $opts['negative_profit'] ?? null;
        if (!is_array($neg)) {
            $neg = ProductPublishGuardService::negativeProfitIssues($productId, $product);
        }
        $belowApproved = $opts['below_cost_approved'] ?? null;
        if ($belowApproved === null) {
            $belowApproved = !empty($neg['negative'])
                ? ProductPublishGuardService::hasBelowCostApproval($productId, $neg)
                : true;
        }
        $contentText = $opts['content_text'] ?? null;
        if ($contentText === null) {
            $content = (string)Db::name('store_product_content')->where('product_id', $productId)->value('content');
            $contentText = trim((string)preg_replace('/\s+/u', ' ', strip_tags(html_entity_decode($content, ENT_QUOTES, 'UTF-8'))));
        }
        // P0-3 同源：阻断项优先委托 ProductAuditPrecheckService（与 auditLst blockers / 批量预检 / 审核闸门同一套判断）
        // 若 P0-3 服务未部署（独立 P0-2 包）或异常，则回退本类同口径本地实现（见 localBlocks）。
        $precheck = $opts['precheck'] ?? null;
        if ($precheck === null && $productId > 0 && class_exists(ProductAuditPrecheckService::class)) {
            try {
                $precheck = ProductAuditPrecheckService::check($productId, $product, $ext);
            } catch (\Throwable $e) {
                $precheck = null;
            }
        }
        return [
            'product' => $product,
            'ext' => $ext,
            'images' => array_values(array_unique(array_filter(array_map('strval', $images), function ($u) {
                return trim($u) !== '';
            }))),
            'skus' => $skus,
            'tiers' => $tiers,
            'negative_profit' => $neg,
            'below_cost_approved' => (bool)$belowApproved,
            'content_text' => (string)$contentText,
            'precheck' => is_array($precheck) ? $precheck : null,
        ];
    }

    /** 一步完成：DB 构建事实 + 评估（auditDetail / auditAiReview 用） */
    public static function check(int $productId, array $product, array $ext, array $opts = []): array
    {
        return self::evaluate(self::buildFacts($productId, $product, $ext, $opts));
    }

    // ==================================================================
    // 规则评估（纯函数；单测可直接喂事实）
    // ==================================================================

    /**
     * @param array $facts buildFacts() 产出的结构（或单测手写同结构）
     * @return array{version:string,summary:array,blocks:array,confirms:array,suggestions:array,passed:array,ai_facts:array,generated_at:string}
     */
    public static function evaluate(array $facts): array
    {
        $product = $facts['product'] ?? [];
        $ext = $facts['ext'] ?? [];
        $images = isset($facts['images']) && is_array($facts['images']) ? array_values($facts['images']) : [];
        $skus = isset($facts['skus']) && is_array($facts['skus']) ? $facts['skus'] : [];
        $tiers = isset($facts['tiers']) && is_array($facts['tiers']) ? $facts['tiers'] : [];
        $neg = isset($facts['negative_profit']) && is_array($facts['negative_profit']) ? $facts['negative_profit'] : [];
        $belowApproved = !empty($facts['below_cost_approved']);
        $contentText = (string)($facts['content_text'] ?? '');
        $precheck = isset($facts['precheck']) && is_array($facts['precheck']) ? $facts['precheck'] : null;

        $price = (float)($product['price'] ?? 0);
        $mainImage = trim((string)($product['image'] ?? ''));
        $costKnown = array_key_exists('cost', $product);
        $costFilled = $costKnown && (float)($product['cost'] ?? 0) > 0;
        $imgIssue = self::primaryImageIssue($product);
        $visibleSkus = [];
        foreach ($skus as $s) {
            if (!is_array($s)) continue;
            $show = array_key_exists('is_show', $s) ? (int)$s['is_show'] : 1;
            if ($show === 1) $visibleSkus[] = $s;
        }

        // 可售规格 unique（去重保序）
        $uniques = [];
        $skuLabelByUnique = [];
        foreach ($visibleSkus as $s) {
            $u = (string)($s['unique'] ?? '');
            $label = trim((string)($s['sku'] ?? ''));
            if ($label === '') $label = $u !== '' ? $u : '默认规格';
            if (!isset($uniques[$u])) $uniques[$u] = true;
            if (!isset($skuLabelByUnique[$u])) $skuLabelByUnique[$u] = $label;
        }
        $uniqueKeys = array_keys($uniques);

        // 1 件档覆盖（status=1、customer_type=restaurant、min_qty=1；与 ProductPublishGuardService::tierUniqueSet 一致）
        $tierSet = [];
        foreach ($tiers as $t) {
            if (!is_array($t)) continue;
            if (array_key_exists('status', $t) && (int)$t['status'] !== 1) continue;
            if (array_key_exists('customer_type', $t) && (string)$t['customer_type'] !== 'restaurant') continue;
            if ((int)($t['min_qty'] ?? 0) !== 1) continue;
            $tierSet[(string)($t['attr_unique'] ?? '')] = true;
        }
        $isTierRequired = (int)($product['is_price_negotiable'] ?? 0) !== 1;
        $missingTierUniques = [];
        if ($visibleSkus && $isTierRequired) {
            foreach ($uniqueKeys as $u) {
                if (!isset($tierSet[$u])) $missingTierUniques[] = $u;
            }
        }

        // 成本：可见规格逐个 > 0（与 ProductPublishGuardService::costIssues 一致）
        // 注意：无可售规格时不再把“成本待补录”当独立阻断（商品级 cost 可能已填，如 #531 cost=133）；
        // 仅当 precheck/守卫明确判缺成本（可见规格成本≤0，或无规格且商品级成本未填）才出 cost 阻断。
        $missingCostLabels = [];
        foreach ($visibleSkus as $s) {
            if ((float)($s['cost'] ?? 0) <= 0) {
                $u = (string)($s['unique'] ?? '');
                $missingCostLabels[] = $skuLabelByUnique[$u] ?? '默认规格';
            }
        }
        $missingCostLabels = array_values(array_unique($missingCostLabels));
        // ---------------- 阻断项（与 P0-3 ProductAuditPrecheckService / auditLst blockers 同源同口径） ----------------
        // 1) 优先使用 P0-3 precheck 的 blockers（auditLst 行标签/批量预检/审核闸门同一判断）；
        // 2) 独立 P0-2（无 P0-3 服务）时，走 localBlocks 同口径兜底（规则与 precheck 一致，含主图 JSON 串异常）。
        $blocks = $precheck && isset($precheck['blockers']) && is_array($precheck['blockers'])
            ? self::mapPrecheckBlocks($precheck['blockers'], $product)
            : self::localBlocks($product, $visibleSkus, $missingTierUniques, $skuLabelByUnique, $missingCostLabels, $isTierRequired);

        // ---------------- 需人工确认（不阻断通过） ----------------
        $confirms = [];
        $negative = !empty($neg['negative']) && (!empty($neg['items']) || $neg['negative'] === true);
        if ($negative) {
            $confirms[] = [
                'key' => 'negative',
                'approved' => $belowApproved,
                'title' => $belowApproved ? '负毛利 · 已平台人工审核通过（留痕已记录）' : '负毛利 · 需平台人工审核确认',
                'evidence' => self::negativeItemsText($neg['items'] ?? []),
                'fix' => $belowApproved
                    ? '已留痕，可核对后通过/驳回；如价格/成本变化导致低价项变化，将重新触发人工确认'
                    : '通过前需确认「已知晓负毛利，确认通过并留痕」；不进入批量通过，需逐件审核',
                'who' => '平台运营',
                'tag' => $belowApproved ? '已留痕' : '需人工确认',
            ];
        }

        // ---------------- 可整改/建议（不阻断通过） ----------------
        $suggestions = [];
        $extValues = self::complianceValues($ext);
        $missingRequired = [];
        foreach (self::REQUIRED_FIELDS as $key => $label) {
            $val = $key === 'storage' ? ($extValues['storage'] ?? '') : ($extValues[$key] ?? '');
            if (self::isEmpty($val)) {
                $missingRequired[] = ['key' => $key, 'label' => $label];
            }
        }
        $imported = (int)($extValues['is_import'] ?? 0) === 1;
        if ($imported && self::isEmpty($extValues['import_docs'] ?? '')) {
            $missingRequired[] = ['key' => 'import_docs', 'label' => '进口单证'];
        }
        foreach ($missingRequired as $m) {
            $suggestions[] = [
                'key' => 'comp-' . $m['key'],
                'title' => '合规必填未填：' . $m['label'],
                'evidence' => '包装标签 / 合规资料未见「' . $m['label'] . '」',
                'fix' => '提交审核必填；通过前请核对，或驳回让商户补齐后重新提交（不阻断通过）',
                'who' => '商户 / 平台运营',
                'tag' => '合规必填',
            ];
        }
        // 包装图：非空但无法识别为图片链接（如 531 入库为城市名）→ 提示人工核对
        $packRaw = trim((string)($extValues['packaging_image'] ?? ''));
        $packMedia = self::docList($packRaw);
        $packValid = 0;
        foreach ($packMedia as $u) {
            if (self::isMediaUrl($u)) $packValid++;
        }
        $packAbnormal = ($packRaw !== '' && $packValid === 0);
        if (!$missingRequired) {
            foreach (self::OPTIONAL_FIELDS as $key => $label) {
                $raw = $key === 'packaging_image' ? $packRaw : trim((string)($extValues[$key] ?? ''));
                if ($raw !== '') continue;
                $fix = $key === 'packaging_image'
                    ? '不阻断通过；建议上传清晰包装图，审核更快'
                    : ($key === 'box_spec'
                        ? '不阻断通过；可提示商户补充，便于确认单箱数量与下单'
                        : '不阻断通过；可提示商户补充');
                $suggestions[] = [
                    'key' => 'opt-' . $key,
                    'title' => '选填未填：' . $label,
                    'evidence' => '选填 / 建议项（不阻断通过）',
                    'fix' => $fix,
                    'who' => '商户 / 平台运营',
                    'tag' => '选填建议',
                ];
            }
            if ($packAbnormal) {
                $suggestions[] = [
                    'key' => 'packaging-abnormal',
                    'title' => '包装图内容异常',
                    'evidence' => '已填内容「' . self::uCut($packRaw, 16) . '」无法识别为图片链接，请人工核对',
                    'fix' => '不阻断通过；请核对包装图是否上传正确，可提示商户补传清晰包装图',
                    'who' => '商户 / 平台运营',
                    'tag' => '建议核对',
                ];
            }
        }
        $imageCount = count($images);
        if ($imageCount >= 1 && $imageCount < 3) {
            $suggestions[] = [
                'key' => 'imgcount',
                'title' => '主图仅 ' . $imageCount . ' 张',
                'evidence' => '建议补充实物、细节、包装实拍图至 3 张，提升转化（不阻断通过）',
                'fix' => '不阻断通过；可提示商户补充',
                'who' => '商户',
                'tag' => '优化建议',
            ];
        }
        if (trim($contentText) === '') {
            $suggestions[] = [
                'key' => 'content',
                'title' => '商品详情内容为空',
                'evidence' => '未填写商品详情（不阻断通过）',
                'fix' => '不阻断通过；建议补充卖点、规格、食用/烹饪说明',
                'who' => '商户',
                'tag' => '优化建议',
            ];
        }

        // ---------------- 通过项 ----------------
        $passed = [];
        if ($price > 0) {
            $passed[] = ['key' => 'price', 'label' => '对外批发价', 'evidence' => self::money($price) . '/件（大于 0）'];
        }
        if ($imgIssue === null) {
            $passed[] = ['key' => 'image', 'label' => '主图', 'evidence' => '已上传（主图与图集共 ' . $imageCount . ' 张）'];
        }
        if ($visibleSkus) {
            $passed[] = ['key' => 'sku', 'label' => '可售规格', 'evidence' => count($visibleSkus) . ' 个可售规格'];
            if ($isTierRequired && !$missingTierUniques) {
                $passed[] = ['key' => 'tier', 'label' => '1 件档覆盖', 'evidence' => '全部可售规格已覆盖'];
            }
            if (!$missingCostLabels) {
                $passed[] = ['key' => 'cost', 'label' => '成本价', 'evidence' => '各规格最低成本价已填齐'];
                if (!$negative) {
                    $passed[] = ['key' => 'negative', 'label' => '负毛利', 'evidence' => '未发现负毛利（售价/档位价 ≥ 成本价）'];
                }
            }
        }
        if (!$missingRequired) {
            $passed[] = [
                'key' => 'compliance',
                'label' => '合规必填',
                'evidence' => '5 项已齐' . ($imported ? ' + 进口单证已上传' : '（非进口，进口单证不适用）'),
            ];
        }

        // ---------------- 汇总结论 ----------------
        $blockTitles = array_map(function ($b) { return $b['title']; }, $blocks);
        $confirmTitles = array_map(function ($c) { return $c['title']; }, $confirms);
        if ($blocks) {
            $summary = [
                'verdict' => 'blocked',
                'label' => '有阻断 · 不可通过',
                'text' => count($blocks) . ' 项阻断：' . implode('；', $blockTitles) . ' → 当前不可通过',
                'blocks' => count($blocks),
                'confirms' => count($confirms),
                'suggestions' => count($suggestions),
                'passed' => count($passed),
            ];
        } elseif ($confirms) {
            $summary = [
                'verdict' => 'confirm',
                'label' => '需人工确认',
                'text' => count($confirms) . ' 项需人工确认：' . implode('；', $confirmTitles) . '；无阻断项，确认后可人工通过',
                'blocks' => 0,
                'confirms' => count($confirms),
                'suggestions' => count($suggestions),
                'passed' => count($passed),
            ];
        } elseif ($suggestions) {
            $summary = [
                'verdict' => 'suggest',
                'label' => '可处理 · 建议核对',
                'text' => '无阻断项；' . count($suggestions) . ' 项建议/提醒（不阻断通过）',
                'blocks' => 0,
                'confirms' => 0,
                'suggestions' => count($suggestions),
                'passed' => count($passed),
            ];
        } else {
            $summary = [
                'verdict' => 'pass',
                'label' => '检查通过',
                'text' => '检查通过：可人工复核后通过上架',
                'blocks' => 0,
                'confirms' => 0,
                'suggestions' => 0,
                'passed' => count($passed),
            ];
        }

        // ---------------- 给 AI 的事实（不含具体成本/红线价/毛利金额） ----------------
        $costState = '已填齐（各规格）';
        if (!$visibleSkus) {
            if ($costFilled) {
                $costState = '商品供货价已填（无可见规格，无法核对可售规格成本）';
            } elseif ($costKnown) {
                $costState = '待补录（商品供货价未填）';
            } else {
                $costState = '待人工核对（无可见规格，无法核对可售规格成本）';
            }
        } elseif ($missingCostLabels) {
            $costState = '部分规格未填：' . implode('、', $missingCostLabels);
        }
        if ($negative) {
            $negState = '存在负毛利（需平台人工确认，不传具体金额）';
        } elseif ($visibleSkus && !$missingCostLabels) {
            $negState = '未发现负毛利';
        } elseif (!$visibleSkus && $costFilled) {
            $negState = '未发现负毛利（按商品供货价核对）';
        } else {
            $negState = '无法判定（成本待人工核对）';
        }
        $aiFacts = [
            '商品名称' => (string)($product['store_name'] ?? ''),
            '商品分类' => (string)($product['cate_name'] ?? ''),
            '对外批发价（元）' => $price,
            '库存（件）' => (int)($product['stock'] ?? 0),
            '净含量（必填）' => self::valueOrUndef($extValues['net_content'] ?? ''),
            '保质期（必填）' => self::valueOrUndef($extValues['shelf_life'] ?? ''),
            '贮存条件（必填）' => self::valueOrUndef($extValues['storage'] ?? ''),
            '产地（必填）' => self::valueOrUndef($extValues['origin'] ?? ''),
            '生产商（必填）' => self::valueOrUndef($extValues['producer'] ?? ''),
            '是否进口' => $imported ? '是' : '否',
            '每件内装数（箱规，选填）' => self::valueOrUndef($extValues['box_spec'] ?? ''),
            '生产许可证号（SC，选填）' => self::isEmpty($extValues['license_no'] ?? '') ? '未填' : '已填',
            '执行标准（选填）' => self::isEmpty($extValues['exec_standard'] ?? '') ? '未填' : '已填',
            '商品条码（选填）' => self::isEmpty($product['bar_code'] ?? '') ? '未填' : '已填',
            '包装图（选填，建议上传）' => $packValid > 0 ? '已上传 ' . $packValid . ' 张' : ($packAbnormal ? '已填内容无法识别为图片链接，请人工核对' : '未上传'),
            '进口单证（进口商品条件必填）' => !$imported
                ? '不适用（非进口）'
                : (self::isEmpty($extValues['import_docs'] ?? '') ? '未上传' : '已上传'),
            '图片数量（张，仅数量，未识别图片内容）' => $imageCount,
            '商品详情字数' => self::uLen(trim($contentText)),
            '可售规格数' => count($visibleSkus),
            '档位价档数' => count($tiers),
            '成本价情况' => $costState,
            '负毛利情况' => $negState,
            '能力边界' => '未识别图片内容；未读取证照原件、配料表/包装标签实拍；仅依据上述业务文本与规则体检结果；AI 不引用法规、不打分、不判定通过/驳回',
        ];

        return [
            'version' => self::RULE_VERSION,
            'summary' => $summary,
            'blocks' => $blocks,
            'confirms' => $confirms,
            'suggestions' => $suggestions,
            'passed' => $passed,
            'ai_facts' => $aiFacts,
            // 成本事实（布尔，不含金额）：页面/规则卡可据此区分“商品供货价已填/未填/未知”，不再误显示“待补录”
            'cost_filled' => $costKnown ? $costFilled : null,
            'generated_at' => date('Y-m-d H:i:s'),
        ];
    }

    // ==================================================================
    // 小工具
    // ==================================================================

    /** 合规值归一（5 必填 + 选填 + 条件项；storage 取 ext.storage_temp） */
    public static function complianceValues(array $ext): array
    {
        $imported = (int)($ext['is_import'] ?? 0) === 1 ? 1 : 0;
        return [
            'net_content' => $ext['net_content'] ?? '',
            'shelf_life' => $ext['shelf_life'] ?? '',
            'origin' => $ext['origin'] ?? '',
            'producer' => $ext['producer'] ?? '',
            'storage' => $ext['storage_temp'] ?? ($ext['storage'] ?? ''),
            'license_no' => $ext['license_no'] ?? '',
            'exec_standard' => $ext['exec_standard'] ?? '',
            'packaging_image' => $ext['packaging_image'] ?? '',
            'box_spec' => $ext['box_spec'] ?? '',
            'is_import' => $imported,
            'import_docs' => $ext['import_docs'] ?? '',
        ];
    }

    public static function isEmpty($v): bool
    {
        if (is_array($v)) {
            foreach ($v as $item) {
                if (trim((string)$item) !== '') return false;
            }
            return true;
        }
        return $v === null || trim((string)$v) === '';
    }

    public static function money($v): string
    {
        if ($v === null || $v === '' || !is_numeric($v)) return '—';
        return '¥' . number_format((float)$v, 2, '.', '');
    }

    public static function uCut($text, $max): string
    {
        $text = (string)$text;
        if ($max <= 0 || $text === '') return $text;
        if (function_exists('mb_substr')) return mb_substr($text, 0, $max, 'UTF-8');
        $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY);
        return $chars === false ? substr($text, 0, $max) : implode('', array_slice($chars, 0, $max));
    }

    public static function uLen($text): int
    {
        $text = (string)$text;
        if ($text === '') return 0;
        if (function_exists('mb_strlen')) return mb_strlen($text, 'UTF-8');
        $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY);
        return $chars === false ? strlen($text) : count($chars);
    }

    private static function valueOrUndef($v): string
    {
        $s = trim((string)$v);
        return $s === '' ? '未填' : $s;
    }

    /** 负毛利项摘要（规则卡/确认框口径；含成本金额，仅用于审核端规则卡，不进 AI 事实） */
    public static function negativeItemsText(array $items): string
    {
        $parts = [];
        foreach (array_slice($items, 0, 4) as $it) {
            $it = is_array($it) ? $it : [];
            $lows = [];
            if (!empty($it['price_below_cost'])) {
                $lows[] = '对外批发价 ' . self::money($it['price'] ?? 0);
            }
            foreach ((array)($it['tier_below_cost'] ?? []) as $t) {
                $t = is_array($t) ? $t : [];
                $lows[] = '起订 ' . (int)($t['min_qty'] ?? 0) . ' 件 ' . self::money($t['price'] ?? 0);
            }
            $sku = (string)($it['sku'] ?? ($it['sku_unique'] ?? '默认规格'));
            if ($sku === '') $sku = '默认规格';
            $parts[] = $sku . '：' . ($lows ? implode('、', $lows) : '低于成本') . '；成本 ' . self::money($it['cost'] ?? 0);
        }
        $out = implode('；', $parts);
        if (count($items) > 4) $out .= '；等 ' . count($items) . ' 项';
        return $out !== '' ? $out : '售价或档位价低于成本价';
    }

    // ==================================================================
    // 阻断项同源（P0-3 ProductAuditPrecheckService / auditLst blockers）与本地兜底
    // ==================================================================

    /**
     * 把 P0-3 precheck 的 blockers 映射为规则卡阻断项（key/顺序与 precheck 一致；状态类 status 不列为内容阻断）。
     * @param array $blockers ProductAuditPrecheckService::check()['blockers']
     */
    public static function mapPrecheckBlocks(array $blockers, array $product): array
    {
        $out = [];
        $costKnown = array_key_exists('cost', $product);
        $costFilled = $costKnown && (float)($product['cost'] ?? 0) > 0;
        foreach ($blockers as $pb) {
            if (!is_array($pb)) continue;
            $key = (string)($pb['key'] ?? '');
            if ($key === 'status') continue; // 非待审是操作前提，不作为规则卡内容阻断（非待审详情不展示通过操作）
            $label = (string)($pb['label'] ?? '');
            $message = (string)($pb['message'] ?? '');
            $detail = (string)($pb['detail'] ?? '');
            if ($key === 'price') {
                $out[] = [
                    'key' => 'price',
                    'title' => '对外批发价 ≤ 0',
                    'evidence' => $detail !== '' ? $detail : ('当前对外批发价 ' . self::money($product['price'] ?? 0) . '（应大于 0）'),
                    'fix' => '编辑或让商户补全对外批发价（> 0）后重新提交；售价必须大于 0 才能通过审核',
                    'who' => '商户 / 平台运营',
                    'tag' => '阻断',
                ];
                continue;
            }
            if ($key === 'image') {
                $isInvalid = ($label === '主图异常') || (strpos($message, '主图格式异常') !== false) || (strpos($detail, '主图存成了') !== false) || (strpos($detail, '不是有效的图片地址') !== false);
                if ($isInvalid) {
                    $isJson = (strpos($detail, 'JSON') !== false);
                    $out[] = [
                        'key' => 'image',
                        'title' => $isJson ? '主图异常（主图存成了多图/JSON 串）' : '主图异常（主图不是有效的图片地址）',
                        'evidence' => $detail !== '' ? $detail : '主图不是有效的单张图片地址',
                        'fix' => '驳回并让商户补传单张主图后重新提交，或由平台修正为单张图片地址；主图异常不能通过审核',
                        'who' => '商户 / 平台运营',
                        'tag' => '阻断',
                        'extra' => ['image_issue' => 'invalid'],
                    ];
                } else {
                    $out[] = [
                        'key' => 'image',
                        'title' => '缺少主图',
                        'evidence' => '商品主图为空，商城无法展示',
                        'fix' => '驳回并让商户补传主图后重新提交；无主图不能通过审核',
                        'who' => '商户',
                        'tag' => '阻断',
                        'extra' => ['image_issue' => 'empty'],
                    ];
                }
                continue;
            }
            if ($key === 'sku') {
                $ev = $detail !== '' ? $detail : '当前没有可售规格明细';
                $ev .= $costFilled
                    ? '；无可见规格，无法核对可售规格成本（商品供货价已填）'
                    : '；无可见规格，无法核对可售规格成本（请人工核对商品供货价）';
                $out[] = [
                    'key' => 'sku',
                    'title' => '暂无可售规格（无可见规格）',
                    'evidence' => $ev,
                    'fix' => '补齐可售规格与 1 件档（对外批发价），并为各规格填写最低成本价后重新提交；或由平台代录重建；不可通过',
                    'who' => '商户 / 平台运营',
                    'tag' => '阻断',
                    'extra' => ['sku_count' => 0],
                ];
                continue;
            }
            if ($key === 'tier') {
                $out[] = [
                    'key' => 'tier',
                    'title' => '1 件档未覆盖全部可售规格',
                    'evidence' => $detail !== '' ? $detail : '1 件档未覆盖全部可售规格',
                    'fix' => '补齐每个可售规格的 1 件档（对外批发价）后重新提交；缺 1 件档覆盖不能通过审核',
                    'who' => '商户 / 平台运营',
                    'tag' => '阻断',
                ];
                continue;
            }
            if ($key === 'cost') {
                $out[] = [
                    'key' => 'cost',
                    'title' => '缺最低成本价',
                    'evidence' => $detail !== '' ? $detail : '未填成本（成本价需 > 0）',
                    'fix' => '补齐每个规格的最低成本价（> 0）后重新提交；未填成本不能通过审核',
                    'who' => '商户 / 平台运营',
                    'tag' => '阻断',
                ];
                continue;
            }
            $out[] = [
                'key' => $key !== '' ? $key : 'block',
                'title' => $label !== '' ? $label : '系统校验未通过',
                'evidence' => $detail !== '' ? $detail : $message,
                'fix' => $message !== '' ? $message : '请按系统校验修正后重新提交',
                'who' => '商户 / 平台运营',
                'tag' => '阻断',
            ];
        }
        // 附 precheck 原始 label（与 auditLst 行 blockers 逐项一致；title 为规则卡展示文案）：
        // 便于 QA/对齐脚本按 key + label 逐项比对「规则卡阻断 = 列表 blockers」。
        $labelByKey = [];
        foreach ($blockers as $pb) {
            if (!is_array($pb)) continue;
            $k = (string)($pb['key'] ?? '');
            if ($k === '') continue;
            $labelByKey[$k] = (string)($pb['label'] ?? '');
        }
        foreach ($out as &$item) {
            $k = (string)($item['key'] ?? '');
            if ($k !== '' && isset($labelByKey[$k]) && $labelByKey[$k] !== '') {
                $item['label'] = $labelByKey[$k];
            }
        }
        unset($item);
        return $out;
    }

    /**
     * 本地兜底阻断（与 P0-3 ProductAuditPrecheckService 同口径；独立 P0-2/旧后端时使用）：
     * 售价≤0 / 主图空或格式异常 / 无可见规格 / 1 件档未覆盖 / 缺成本（可见规格成本≤0，无规格回退商品级）。
     */
    public static function localBlocks(array $product, array $visibleSkus, array $missingTierUniques, array $skuLabelByUnique, array $missingCostLabels, bool $isTierRequired): array
    {
        $out = [];
        $price = (float)($product['price'] ?? 0);
        $costKnown = array_key_exists('cost', $product);
        $costFilled = $costKnown && (float)($product['cost'] ?? 0) > 0;
        if (!($price > 0)) {
            $out[] = [
                'key' => 'price',
                'title' => '对外批发价 ≤ 0',
                'evidence' => '当前对外批发价 ' . self::money($price) . '（应大于 0）',
                'fix' => '编辑或让商户补全对外批发价（> 0）后重新提交；售价必须大于 0 才能通过审核',
                'who' => '商户 / 平台运营',
                'tag' => '阻断',
            ];
        }
        $imgIssue = self::primaryImageIssue($product);
        if ($imgIssue !== null) {
            if ($imgIssue['kind'] === 'invalid') {
                $isJson = strpos((string)$imgIssue['detail'], 'JSON') !== false;
                $out[] = [
                    'key' => 'image',
                    'title' => $isJson ? '主图异常（主图存成了多图/JSON 串）' : '主图异常（主图不是有效的图片地址）',
                    'evidence' => (string)$imgIssue['detail'],
                    'fix' => '驳回并让商户补传单张主图后重新提交，或由平台修正为单张图片地址；主图异常不能通过审核',
                    'who' => '商户 / 平台运营',
                    'tag' => '阻断',
                    'extra' => ['image_issue' => 'invalid'],
                ];
            } else {
                $out[] = [
                    'key' => 'image',
                    'title' => '缺少主图',
                    'evidence' => '商品主图为空，商城无法展示',
                    'fix' => '驳回并让商户补传主图后重新提交；无主图不能通过审核',
                    'who' => '商户',
                    'tag' => '阻断',
                    'extra' => ['image_issue' => 'empty'],
                ];
            }
        }
        if (!$visibleSkus) {
            $ev = '当前没有可售规格明细';
            $ev .= $costFilled
                ? '；无可见规格，无法核对可售规格成本（商品供货价已填）'
                : '；无可见规格，无法核对可售规格成本（请人工核对商品供货价）';
            $out[] = [
                'key' => 'sku',
                'title' => '暂无可售规格（无可见规格）',
                'evidence' => $ev,
                'fix' => '补齐可售规格与 1 件档（对外批发价），并为各规格填写最低成本价后重新提交；或由平台代录重建；不可通过',
                'who' => '商户 / 平台运营',
                'tag' => '阻断',
                'extra' => ['sku_count' => 0],
            ];
            // 无可见规格时成本按商品级兜底（与 ProductPublishGuardService::costIssues 一致）：仅当成本未填才出 cost 阻断
            if ($costKnown && !$costFilled) {
                $out[] = [
                    'key' => 'cost',
                    'title' => '缺最低成本价',
                    'evidence' => '未填成本（成本价需 > 0）：商品',
                    'fix' => '补齐每个规格的最低成本价（> 0）后重新提交；未填成本不能通过审核',
                    'who' => '商户 / 平台运营',
                    'tag' => '阻断',
                ];
            }
            return $out;
        }
        if ($isTierRequired && $missingTierUniques) {
            $labels = [];
            foreach ($missingTierUniques as $u) $labels[] = $skuLabelByUnique[$u] ?? ($u !== '' ? $u : '默认规格');
            $out[] = [
                'key' => 'tier',
                'title' => '1 件档未覆盖全部可售规格',
                'evidence' => '1 件档未覆盖规格：' . implode('、', array_slice($labels, 0, 5)),
                'fix' => '补齐每个可售规格的 1 件档（对外批发价）后重新提交；缺 1 件档覆盖不能通过审核',
                'who' => '商户 / 平台运营',
                'tag' => '阻断',
            ];
        }
        if ($missingCostLabels) {
            $out[] = [
                'key' => 'cost',
                'title' => '缺最低成本价',
                'evidence' => '未填成本（成本价需 > 0）：' . implode('、', $missingCostLabels),
                'fix' => '补齐每个规格的最低成本价（> 0）后重新提交；未填成本不能通过审核',
                'who' => '商户 / 平台运营',
                'tag' => '阻断',
            ];
        }
        return $out;
    }

    /** 单图列归一：取第一张有效地址（与 P0-3 ProductPublishGuardService::normalizeImageValue 同口径） */
    public static function normalizeImageValue($value): string
    {
        $list = self::parseImageList($value);
        return $list ? (string)$list[0] : '';
    }

    /** 图片列解析（数组 / JSON 数组串 / 逗号串） */
    public static function parseImageList($value): array
    {
        $out = [];
        $push = function ($u) use (&$out) {
            if (!is_string($u)) return;
            $u = trim($u, " \t\n\r\0\x0B\"'[]");
            if ($u !== '' && !in_array($u, $out, true)) $out[] = $u;
        };
        if (is_array($value)) {
            foreach ($value as $u) $push($u);
            return $out;
        }
        $raw = trim((string)$value);
        if ($raw === '' || strtolower($raw) === 'null') return $out;
        if ($raw[0] === '[') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                foreach ($decoded as $u) $push($u);
                return $out;
            }
        }
        foreach (explode(',', $raw) as $u) $push(trim($u, " \t\n\r\0\x0B\"'[]"));
        return $out;
    }

    /** 是否为「单张图片地址」（C 端可直接渲染；排除 JSON 数组串/逗号串/引号/空白）；与 P0-3 isSingleImageUrl 同口径 */
    public static function isSingleImageUrl($value): bool
    {
        $raw = trim((string)$value);
        if ($raw === '') return false;
        if (preg_match('/[\s,"\'\[\]]/', $raw)) return false;
        return (bool)preg_match('#^(https?://|/)#i', $raw);
    }

    /** 主图问题：null=正常；['kind'=>'empty'|'invalid','label','detail']；与 P0-3 primaryImageIssue 同口径 */
    public static function primaryImageIssue(array $product): ?array
    {
        $raw = trim((string)($product['image'] ?? ''));
        if ($raw === '') {
            return ['kind' => 'empty', 'label' => '无主图', 'detail' => '商品主图为空'];
        }
        if (!self::isSingleImageUrl($raw)) {
            $first = self::normalizeImageValue($raw);
            return [
                'kind' => 'invalid',
                'label' => '主图异常',
                'detail' => $first !== '' ? '主图存成了多图/JSON 串，需修正为单张图片地址' : '主图不是有效的图片地址',
            ];
        }
        return null;
    }

    /** 解析图片列表（口径同审核详情：主图优先 + slider_image 支持 JSON 数组/逗号串/混合，去重保序） */
    public static function parseImages($image, $slider): array
    {
        $out = [];
        $push = function ($u) use (&$out) {
            if (!is_string($u)) return;
            $u = trim($u);
            if ($u !== '' && !in_array($u, $out, true)) $out[] = $u;
        };
        $push($image);
        if (is_array($slider)) {
            foreach ($slider as $u) $push($u);
            return $out;
        }
        $slider = is_scalar($slider) ? trim((string)$slider) : '';
        if ($slider === '' || strtolower($slider) === 'null') return $out;
        $items = null;
        if ($slider[0] === '[') {
            $decoded = json_decode($slider, true);
            if (is_array($decoded)) $items = $decoded;
        }
        if ($items === null) {
            $items = [];
            $cleanTok = function ($b) {
                $b = trim((string)$b);
                return trim($b, "[]\"'");
            };
            $len = strlen($slider);
            $buf = '';
            $i = 0;
            while ($i < $len) {
                $ch = $slider[$i];
                if ($ch === '[') {
                    $end = strpos($slider, ']', $i);
                    if ($end !== false) {
                        $seg = substr($slider, $i, $end - $i + 1);
                        $dec = json_decode($seg, true);
                        if (is_array($dec)) {
                            $b = $cleanTok($buf);
                            if ($b !== '') { $items[] = $b; $buf = ''; }
                            foreach ($dec as $u) $items[] = $u;
                            $i = $end + 1;
                            continue;
                        }
                    }
                }
                if ($ch === ',') {
                    $b = $cleanTok($buf);
                    if ($b !== '') { $items[] = $b; $buf = ''; }
                    $i++;
                    continue;
                }
                $buf .= $ch;
                $i++;
            }
            $b = $cleanTok($buf);
            if ($b !== '') $items[] = $b;
        }
        foreach ($items as $u) $push($u);
        return $out;
    }

    /** 文档/图片字段解析（JSON 数组/逗号串/对象列表/单值） */
    public static function docList($v): array
    {
        if ($v === null || $v === '') return [];
        if (is_array($v)) {
            $out = [];
            foreach ($v as $x) {
                if (is_string($x)) $out[] = trim($x);
                elseif (is_array($x)) $out[] = trim((string)($x['url'] ?? ($x['path'] ?? ($x['file_url'] ?? ''))));
            }
            return array_values(array_filter($out, function ($s) { return $s !== ''; }));
        }
        $s = trim((string)$v);
        if ($s === '') return [];
        if ($s[0] === '[') {
            $arr = json_decode($s, true);
            if (is_array($arr)) return self::docList($arr);
        }
        return array_values(array_filter(array_map('trim', preg_split('/[，,]/u', $s) ?: []), function ($x) { return $x !== ''; }));
    }

    /** 是否可识别的图片/附件链接（排除把城市名当包装图的脏数据） */
    public static function isMediaUrl(string $u): bool
    {
        $u = trim($u);
        if ($u === '') return false;
        if (preg_match('~^https?://~i', $u)) return true;
        if (preg_match('~\.(?:png|jpe?g|webp|gif|bmp|svg|pdf)(?:\?|$)~i', $u)) return true;
        return false;
    }
}
