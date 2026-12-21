<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 商品审核「可过 / 不可过 / 需确认」三态预检（P0-3 旧版口径移植）
// +----------------------------------------------------------------------
// | 来源：旧版 app/common/services/meishida/ProductAuditPrecheckService.php（口径一个字不改），
// |      搬到 V6 命名空间，并把「逐件 4 次查库」改成「批量 IN 预取 + 内存判定」（禁止 N+1）。
// |
// | 唯一目的：让审核列表每行一眼看出「能不能直接通过」。
// | 判定真源（**必须与 V6ProductWriteService::decideOne() 的通过前置校验完全同源**）：
// |   decideOne(approve) → ProductAuditGuardService::assertApprovable()
// |     ├─ assertPending：eb_meishida_product_ext.audit_status === 1
// |     ├─ ProductPublishGuardService::assertSaleable(SCENE_APPROVE, costOverride)
// |     │    ├─ price > 0
// |     │    ├─ primaryImageIssue()：主图非空且为单张图片地址
// |     │    ├─ visibleSkuUniques() 非空
// |     │    ├─ 非议价商品：每个可见 unique 都有 min_qty=1 启用档位价（customer_type=restaurant）
// |     │    └─ assertCosts()：每个可见 SKU 成本 > 0（无 SKU 回退商品级 cost）
// |     └─ negativeProfitIssues()：负毛利 → 不在本服务判「不可过」，判「需确认」
// |
// | 三态口径（与闸门逐项对应）：
// |   不可过（reject） ：非待审 / 售价≤0 / 主图为空或格式异常 / 无可见规格 / 缺1件档 / 缺成本
// |   需确认（confirm）：无阻断 + 负毛利（通过时必须带 confirm_below_cost=1 逐件确认；批量一律不带→批量不可过）
// |   可过（approvable）：无阻断 + 非负毛利 → 单条通过、批量通过都不会报 409
// |
// | 纪律：
// |   1) 本服务**只读**：不写库、不放行、不替代审核。
// |   2) blocker.message 与闸门抛出的 ValidateException 文案**逐字一致**，前端可直接展示。
// |   3) 成本判断必须带「待审的新供货价」覆盖（costOverride，2026-12-20 P0），否则会漏判负毛利/误判缺成本。
// |   4) 批量：50 件 ≤ 6 次查询（商品/扩展(含待审载荷)/SKU/档位价 各 1 次；统一 whereIn）。
// +----------------------------------------------------------------------

namespace app\common\services\v6;

use app\common\services\meishida\ProductMaterialPendingService;
use app\common\services\meishida\ProductPublishGuardService;
use think\facade\Db;

class V6ProductPrecheckService
{
    /** 三态（approve_state）取值 —— 与 V6ProductWriteService::decideOne 的通过前置校验一一对应 */
    public const STATE_APPROVABLE = 'approvable';
    public const STATE_REJECT = 'reject';
    public const STATE_CONFIRM = 'confirm';

    /** 三态文案（不许前端自己拼） */
    public const STATE_TEXT = [
        self::STATE_APPROVABLE => '可过',
        self::STATE_REJECT => '不可过',
        self::STATE_CONFIRM => '需确认',
    ];

    /**
     * 入参 state 别名（筛选参数用）：approvable / reject|blocked / confirm / '' (=不筛)。
     * blocked 是旧版取值，保留兼容。
     */
    public const STATE_ALIAS = [
        'approvable' => self::STATE_APPROVABLE,
        'pass' => self::STATE_APPROVABLE,
        'ok' => self::STATE_APPROVABLE,
        'reject' => self::STATE_REJECT,
        'blocked' => self::STATE_REJECT,
        'block' => self::STATE_REJECT,
        'confirm' => self::STATE_CONFIRM,
        'need_confirm' => self::STATE_CONFIRM,
    ];

    /** 单次 whereIn 的 id 上限（防超长 SQL；50 行列表永远只有 1 片） */
    public const CHUNK = 500;

    // ==================================================================
    // 入参归一
    // ==================================================================

    /**
     * state 筛选参数归一。空/未传 → ''（不筛）；非法 → error 400。
     * @return array{value:string,error:?array}
     */
    public static function normalizeState($raw): array
    {
        if ($raw === null) {
            return ['value' => '', 'error' => null];
        }
        $s = strtolower(trim((string)$raw));
        if ($s === '') {
            return ['value' => '', 'error' => null];
        }
        if (!isset(self::STATE_ALIAS[$s])) {
            return ['value' => '', 'error' => [
                'http' => 400,
                'code' => 'PARAM_INVALID',
                'message' => 'state 仅支持 approvable / reject / confirm（可过 / 不可过 / 需确认）',
                'data' => ['field' => 'state', 'accepted' => ['approvable', 'reject', 'confirm']],
            ]];
        }
        return ['value' => self::STATE_ALIAS[$s], 'error' => null];
    }

    /** 排序权重（sort=state 用）：可过优先 */
    public static function statePriority(string $state): int
    {
        if ($state === self::STATE_APPROVABLE) {
            return 0;
        }
        if ($state === self::STATE_CONFIRM) {
            return 1;
        }
        return 2;
    }

    // ==================================================================
    // 批量预检（唯一对外主入口）
    // ==================================================================

    /**
     * 批量计算三态（只读，无 N+1）。
     *
     * @param int[] $productIds    商品 id（列表当前页 / 待审全量 / 批量 dry_run）
     * @param array $pre           已预取数据（可选，省查询）：
     *                             ['products'=>[pid=>store_product 行], 'ext'=>[pid=>ext 行]]
     *                             行里必须含：price/image/cost/is_price_negotiable（商品）、
     *                             audit_status/pending_payload（扩展）
     * @return array<int,array>     pid => 结果（见 evaluate() 返回结构）
     */
    public static function batch(array $productIds, array $pre = []): array
    {
        $ids = self::normalizeIds($productIds);
        if (!$ids) {
            return [];
        }

        // 1) 商品主表（1 次）
        $products = isset($pre['products']) && is_array($pre['products']) ? $pre['products'] : self::loadProducts($ids);
        // 2) 扩展表（1 次；含 pending_payload 以便复刻闸门的「待审新供货价」覆盖）
        //    调用方可用两种形状传：pid=>扩展行 的 map，或 loadExt() 的返回值 {map,has_pending_payload}
        $extPre = $pre['ext'] ?? null;
        if (is_array($extPre) && isset($extPre['map']) && is_array($extPre['map'])) {
            $extLoaded = [
                'map' => $extPre['map'],
                'has_pending_payload' => (bool)($extPre['has_pending_payload'] ?? false),
            ];
        } elseif (is_array($extPre)) {
            $hasPending = false;
            foreach ($extPre as $oneRow) {
                if (is_array($oneRow) && array_key_exists('pending_payload', $oneRow)) {
                    $hasPending = true;
                    break;
                }
            }
            $extLoaded = ['map' => $extPre, 'has_pending_payload' => $hasPending];
        } else {
            $extLoaded = self::loadExt($ids);
        }
        $ext = $extLoaded['map'];
        // 3) 可见 SKU（1 次）  4) 启用档位价（1 次）
        $skus = self::loadSkuRows($ids);
        $tiers = self::loadTierRows($ids);

        $out = [];
        foreach ($ids as $pid) {
            $product = isset($products[$pid]) && is_array($products[$pid]) ? $products[$pid] : null;
            $extRow = isset($ext[$pid]) && is_array($ext[$pid]) ? $ext[$pid] : null;
            $out[$pid] = self::evaluate(
                $pid,
                $product,
                $extRow,
                $skus[$pid] ?? [],
                $tiers[$pid] ?? [],
                $extLoaded['has_pending_payload']
            );
        }
        return $out;
    }

    /**
     * 单件预检（内部走 batch 同一条代码路径，保证口径永远一致；商品/扩展行可由调用方给）。
     * @param array $product eb_store_product 行（空数组=按 id 现查）
     * @param array $ext     eb_meishida_product_ext 行（空数组=按 id 现查）
     */
    public static function check(int $productId, array $product = [], array $ext = []): array
    {
        if ($productId <= 0) {
            return self::emptyResult(0, 'product_id 非法');
        }
        $pre = [];
        if ($product) {
            $pre['products'] = [$productId => $product];
        }
        if ($ext) {
            $pre['ext'] = [$productId => $ext];
        }
        $map = self::batch([$productId], $pre);
        return $map[$productId] ?? self::emptyResult($productId, '预检失败');
    }

    /**
     * 汇总（顶部计数 / dry_run summary）。
     * @param array $checks batch() 结果 map，或含 approve_state 字段的行列表
     * @return array{total:int,approvable:int,reject:int,confirm:int,batch_approvable:int,blocked:int}
     */
    public static function summarize(array $checks): array
    {
        $out = ['total' => 0, 'approvable' => 0, 'reject' => 0, 'confirm' => 0, 'batch_approvable' => 0];
        foreach ($checks as $c) {
            if (!is_array($c)) {
                continue;
            }
            $state = (string)($c['approve_state'] ?? ($c['state'] ?? ''));
            if ($state === '') {
                $state = (string)($c['state'] ?? '');
            }
            if ($state === '') {
                $state = !empty($c['blocked']) ? self::STATE_REJECT : (!empty($c['confirm']) ? self::STATE_CONFIRM : self::STATE_APPROVABLE);
            }
            $out['total']++;
            if ($state === self::STATE_REJECT) {
                $out['reject']++;
            } elseif ($state === self::STATE_CONFIRM) {
                $out['confirm']++;
            } else {
                $out['approvable']++;
                $out['batch_approvable']++;
            }
        }
        // 旧版字段名兼容（blocked = 不可过）
        $out['blocked'] = $out['reject'];
        return $out;
    }

    /** 行标签文案：不可过=阻断项简称「、」连接 / 需确认=负毛利 / 可过='' */
    public static function stateText(array $check): array
    {
        $labels = [];
        foreach ((array)($check['blockers'] ?? []) as $b) {
            $lb = trim((string)($b['label'] ?? ''));
            if ($lb !== '' && !in_array($lb, $labels, true)) {
                $labels[] = $lb;
            }
        }
        $state = (string)($check['approve_state'] ?? ($check['state'] ?? self::STATE_APPROVABLE));
        if ($state === self::STATE_REJECT) {
            $text = '不可过';
            $detail = implode('、', $labels);
        } elseif ($state === self::STATE_CONFIRM) {
            $text = '需确认';
            $detail = '负毛利';
        } else {
            $text = '可过';
            $detail = '';
        }
        return ['state' => $state, 'state_text' => $text, 'blocker_text' => $detail];
    }

    // ==================================================================
    // 核心判定（纯内存；与 ProductAuditGuardService::assertApprovable 逐项对应）
    // ==================================================================

    /**
     * @param array|null $product     商品行（null=商品不存在/已删除）
     * @param array|null $ext         扩展行（null=无扩展行 → 非待审）
     * @param array      $skuRows     eb_store_product_attr_value（is_show=1）
     * @param array      $tierRows    eb_product_tier_price（status=1, customer_type=restaurant）
     * @param bool       $pendingCols 扩展表是否带 pending_payload 列
     */
    private static function evaluate(
        int $pid,
        ?array $product,
        ?array $ext,
        array $skuRows,
        array $tierRows,
        bool $pendingCols
    ): array {
        // ---- 商品不存在 / 已删除：decideOne 会先抛 NOT_FOUND（404），不可过 ----
        if ($product === null) {
            return self::buildResult($pid, [
                self::blocker('not_found', '商品不存在', '商品不存在或已删除', 'decideOne 在主表按 product_id + is_del=0 查不到该商品', 'not_found'),
            ], false, []);
        }

        // 「待审的新供货价」覆盖（与 decideOne 内的 costOverride 同源）
        $costOverride = $pendingCols ? self::costOverrideFromExt($ext) : ['product' => null, 'sku' => []];

        $blockers = [];

        // ===== 0) 状态：只有待审（audit_status=1）可通过（assertPending）=====
        $auditStatus = (int)($ext['audit_status'] ?? -1);
        if ($auditStatus !== 1) {
            if ($auditStatus === 2) {
                $text = '已驳回';
            } elseif ($auditStatus === 3) {
                $text = '已通过';
            } else {
                $text = '草稿/无审核记录';
            }
            $blockers[] = [
                'code' => 'status',
                'key' => 'status',
                'label' => '非待审',
                'text' => '非待审',
                'message' => '商品当前不是待审核状态，不能通过审核',
                'detail' => '商品当前不是待审核状态（' . $text . '），不能通过审核；仅待审核商品可通过，请刷新队列',
            ];
        }

        // ===== 1) 售价（assertSaleable 第 1 关）=====
        if ((float)($product['price'] ?? 0) <= 0) {
            $blockers[] = self::blocker(
                'price',
                '售价≤0',
                ProductPublishGuardService::SALEABLE_MESSAGES[ProductPublishGuardService::SCENE_APPROVE]['price'],
                '对外批发价当前为 ' . number_format((float)($product['price'] ?? 0), 2, '.', ''),
                'price'
            );
        }

        // ===== 2) 主图（assertSaleable 第 2 关）=====
        $imgIssue = ProductPublishGuardService::primaryImageIssue($product);
        if ($imgIssue !== null) {
            $msgKey = $imgIssue['kind'] === 'invalid' ? 'image_invalid' : 'image';
            $blockers[] = self::blocker(
                $imgIssue['kind'] === 'invalid' ? 'image_invalid' : 'image',
                (string)$imgIssue['label'],
                ProductPublishGuardService::SALEABLE_MESSAGES[ProductPublishGuardService::SCENE_APPROVE][$msgKey],
                (string)$imgIssue['detail'],
                'image'
            );
        }

        // ===== 3) 可见规格 / 4) 1 件档覆盖 / 5) 缺成本（assertSaleable 第 3–5 关）=====
        $uniques = [];
        foreach ($skuRows as $row) {
            $u = (string)($row['unique'] ?? '');
            if (!isset($uniques[$u])) {
                $uniques[$u] = true;
            }
        }
        $uniques = array_keys($uniques);

        $missingCost = [];
        if (!$uniques) {
            // 3-a) 无可见规格
            $blockers[] = self::blocker(
                'sku',
                '无可见规格',
                '商品未配置可售规格，不能通过审核；请驳回并让商户在小程序补全后重新提交',
                '当前没有可售规格明细',
                'sku'
            );
            // 5-a) 成本按商品级兜底（与 costIssues 一致）
            $costIssues = self::costIssuesFromRows([], $product, $costOverride);
            if (!empty($costIssues['missing'])) {
                $missingCost = $costIssues['missing'];
                $blockers[] = self::costBlocker($missingCost);
            }
        } else {
            // 4) 非议价商品：每个可见规格都必须有「起订 1 件」启用档位价（tierUniqueSet）
            if (ProductPublishGuardService::isTierRequired($product)) {
                $tierSet = self::tierUniqueSetFromRows($tierRows);
                $missingTier = [];
                foreach ($uniques as $u) {
                    if (!isset($tierSet[(string)$u])) {
                        $missingTier[] = ((string)$u !== '' ? (string)$u : '默认规格');
                    }
                }
                if ($missingTier) {
                    $blockers[] = self::blocker(
                        'tier',
                        '缺1件档',
                        ProductPublishGuardService::SALEABLE_MESSAGES[ProductPublishGuardService::SCENE_APPROVE]['tier'],
                        '1 件档未覆盖规格：' . implode('、', array_slice($missingTier, 0, 5)),
                        'tier'
                    );
                }
            }
            // 5) 缺成本（每可见 SKU 成本>0；待审新价覆盖）
            $costIssues = self::costIssuesFromRows($skuRows, $product, $costOverride);
            if (!empty($costIssues['missing'])) {
                $missingCost = $costIssues['missing'];
                $blockers[] = self::costBlocker($missingCost);
            }
        }

        // ===== 6) 负毛利：不阻断，但需逐件确认（批量不带 confirm_below_cost → 批量不可过）=====
        $neg = self::negativeProfitFromRows($skuRows, $tierRows, $product, $costOverride);
        $negative = !empty($neg['negative']);

        return self::buildResult($pid, $blockers, $negative, $missingCost, count((array)($neg['items'] ?? [])));
    }

    /** 组装结果（含旧版字段名兼容） */
    private static function buildResult(int $pid, array $blockers, bool $negative, array $missingCost, int $negativeItemCount = 0): array
    {
        $blocked = !empty($blockers);
        $state = $blocked
            ? self::STATE_REJECT
            : ($negative ? self::STATE_CONFIRM : self::STATE_APPROVABLE);
        $text = self::stateText([
            'approve_state' => $state,
            'blockers' => $blockers,
        ]);
        $approvable = !$blocked && !$negative;

        return [
            'product_id' => $pid,
            // 主字段（列表注入用）
            'state' => $state,
            'approve_state' => $state,
            'state_text' => $text['state_text'],
            'approve_state_text' => $text['state_text'],
            'blocker_text' => $text['blocker_text'],
            'blockers' => $blockers,
            // 兼容旧版字段（ProductAuditPrecheckService 返回结构）
            'blocked' => $blocked,
            'negative' => $negative,
            'confirm' => $state === self::STATE_CONFIRM,
            'approvable' => $approvable,
            'batch_approvable' => $approvable,
            // 未填成本（成本价需 >0）的规格/商品标签（缺成本阻断项的 detail 来源）
            'missing_cost' => array_values(array_unique(array_map('strval', $missingCost))),
            // 负毛利规格数（confirm 态时给前端「N 个规格低于成本」用）
            'negative_item_count' => $negativeItemCount,
        ];
    }

    private static function emptyResult(int $pid, string $message): array
    {
        return self::buildResult($pid, [self::blocker('internal', '预检失败', $message, $message, 'internal')], false, []);
    }

    /** 统一 blocker 结构：code/key(旧名)/label(旧名)/text/message/detail */
    private static function blocker(string $code, string $label, string $message, string $detail, string $key): array
    {
        return [
            'code' => $code,
            'key' => $key,
            'label' => $label,
            'text' => $label,
            'message' => $message,
            'detail' => $detail,
        ];
    }

    private static function costBlocker(array $missing): array
    {
        $missing = array_values(array_unique($missing));
        return self::blocker(
            'cost',
            '缺成本',
            '商品成本价（供货价）不通过：未填成本价：' . implode('、', $missing)
                . '；不能通过审核，请让商户补全/核对后再提交',
            '未填成本（成本价需 > 0）：' . implode('、', $missing),
            'cost'
        );
    }

    // ==================================================================
    // 与 ProductPublishGuardService 逐行同源的纯内存实现
    // ==================================================================

    /**
     * 档位价覆盖集合：status=1 + customer_type=restaurant + min_qty=1（= tierUniqueSet）。
     * 注意：单规格默认 SKU 的 unique 可能为空串，必须保留。
     */
    private static function tierUniqueSetFromRows(array $tierRows): array
    {
        $set = [];
        foreach ($tierRows as $r) {
            if ((int)($r['min_qty'] ?? 0) !== 1) {
                continue;
            }
            $set[(string)($r['attr_unique'] ?? '')] = true;
        }
        return $set;
    }

    /**
     * 成本问题（= ProductPublishGuardService::costIssues）。
     * @return array{missing:array,high:array}
     */
    private static function costIssuesFromRows(array $skuRows, array $product, array $costOverride): array
    {
        $ovSku = is_array($costOverride['sku'] ?? null) ? $costOverride['sku'] : [];
        $ovProduct = isset($costOverride['product']) && is_numeric($costOverride['product'])
            ? (float)$costOverride['product'] : null;
        $missing = [];
        $high = [];
        foreach ($skuRows as $row) {
            $sku = trim((string)($row['sku'] ?? ''));
            $label = $sku !== '' ? $sku : '默认规格';
            $cost = (float)($row['cost'] ?? 0);
            $unique = (string)($row['unique'] ?? '');
            // 待审新值按「SKU 展示串」对齐（'' = 单规格），unique 作兼容兜底
            if (isset($ovSku[(string)($row['sku'] ?? '')])) {
                $cost = (float)$ovSku[(string)($row['sku'] ?? '')];
            } elseif ($unique !== '' && isset($ovSku[$unique])) {
                $cost = (float)$ovSku[$unique];
            }
            $price = (float)($row['price'] ?? 0);
            if ($cost <= 0) {
                $missing[] = $label;
            } elseif ($price > 0 && $cost > $price) {
                $high[] = $label;
            }
        }
        if (!$skuRows) {
            $cost = $ovProduct !== null ? $ovProduct : (float)($product['cost'] ?? 0);
            if ($cost <= 0) {
                $missing[] = '商品';
            }
        }
        return ['missing' => array_values(array_unique($missing)), 'high' => array_values(array_unique($high))];
    }

    /**
     * 负毛利（= ProductPublishGuardService::negativeProfitIssues）。
     * 口径：可见 SKU 成本>0 且（对外批发价 < 成本 或 任一启用档位价 < 成本）；商品级兜底。
     * @return array{negative:bool,items:array,missing_cost:array}
     */
    private static function negativeProfitFromRows(array $skuRows, array $tierRows, array $product, array $costOverride): array
    {
        $ovSku = is_array($costOverride['sku'] ?? null) ? $costOverride['sku'] : [];
        $ovProduct = isset($costOverride['product']) && is_numeric($costOverride['product'])
            ? (float)$costOverride['product'] : null;
        $productCost = $ovProduct !== null ? $ovProduct : (float)($product['cost'] ?? 0);

        $tiersByUnique = [];
        foreach ($tierRows as $tr) {
            $tiersByUnique[(string)($tr['attr_unique'] ?? '')][] = [
                'min_qty' => (int)($tr['min_qty'] ?? 0),
                'price' => (float)($tr['price'] ?? 0),
            ];
        }

        $items = [];
        $missingCost = [];
        if ($skuRows) {
            foreach ($skuRows as $row) {
                $unique = (string)($row['unique'] ?? '');
                $skuName = trim((string)($row['sku'] ?? ''));
                $label = $skuName !== '' ? $skuName : ($unique !== '' ? $unique : '默认规格');
                $cost = (float)($row['cost'] ?? 0);
                if (isset($ovSku[$skuName])) {
                    $cost = (float)$ovSku[$skuName];
                } elseif ($unique !== '' && isset($ovSku[$unique])) {
                    $cost = (float)$ovSku[$unique];
                }
                if ($cost <= 0) {
                    $cost = $productCost;
                }
                if ($cost <= 0) {
                    $missingCost[] = $label;
                    continue;
                }
                $skuPrice = (float)($row['price'] ?? 0);
                $tiers = $tiersByUnique[$unique] ?? ($tiersByUnique[''] ?? []);
                $tierBelow = [];
                $maxPrice = $skuPrice;
                foreach ($tiers as $t) {
                    if ($t['price'] > $maxPrice) {
                        $maxPrice = $t['price'];
                    }
                    if ($t['price'] > 0 && $t['price'] < $cost - 0.0001) {
                        $tierBelow[] = $t;
                    }
                }
                $priceBelow = $skuPrice > 0 && $skuPrice < $cost - 0.0001;
                if ($priceBelow || $tierBelow) {
                    $items[] = [
                        'sku_unique' => $unique,
                        'sku' => $label,
                        'price' => $skuPrice,
                        'sale_price' => $maxPrice,
                        'cost' => $cost,
                        'price_below_cost' => $priceBelow,
                        'tier_below_cost' => $tierBelow,
                    ];
                }
            }
        } else {
            $price = (float)($product['price'] ?? 0);
            $cost = $productCost;
            if ($cost > 0 && $price > 0 && $price < $cost - 0.0001) {
                $items[] = [
                    'sku_unique' => '', 'sku' => '商品', 'price' => $price, 'sale_price' => $price,
                    'cost' => $cost, 'price_below_cost' => true, 'tier_below_cost' => [],
                ];
            }
        }
        return ['negative' => !empty($items), 'items' => $items, 'missing_cost' => array_values(array_unique($missingCost))];
    }

    /**
     * 从扩展行复刻 ProductMaterialPendingService::costOverride()（待审新供货价覆盖）。
     * 反序列化后用同一 pick() 白名单收敛，保证与 decideOne 闸门完全同口径。
     * @return array{product:?float,sku:array<string,float>}
     */
    private static function costOverrideFromExt(?array $ext): array
    {
        $out = ['product' => null, 'sku' => []];
        $raw = (string)($ext['pending_payload'] ?? '');
        if (trim($raw) === '') {
            return $out;
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return $out;
        }
        try {
            $pending = ProductMaterialPendingService::pick($data);
        } catch (\Throwable $e) {
            return $out;
        }
        if (isset($pending[ProductMaterialPendingService::COST_KEY]) && is_numeric($pending[ProductMaterialPendingService::COST_KEY])) {
            $out['product'] = round((float)$pending[ProductMaterialPendingService::COST_KEY], 2);
        }
        if (isset($pending[ProductMaterialPendingService::SKU_COST_KEY]) && is_array($pending[ProductMaterialPendingService::SKU_COST_KEY])) {
            foreach ($pending[ProductMaterialPendingService::SKU_COST_KEY] as $k => $v) {
                if (is_numeric($v)) {
                    $out['sku'][(string)$k] = round((float)$v, 2);
                }
            }
        }
        return $out;
    }

    // ==================================================================
    // 批量取数（各 1 次查询，绝不做逐件查询）
    // ==================================================================

    private static function normalizeIds(array $ids): array
    {
        $out = [];
        foreach ($ids as $v) {
            $v = (int)$v;
            if ($v > 0 && !isset($out[$v])) {
                $out[$v] = true;
            }
        }
        return array_keys($out);
    }

    /** @return array<int,array> pid => store_product 行（只取判定需要的列） */
    private static function loadProducts(array $ids): array
    {
        $map = [];
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $rows = Db::name('store_product')->whereIn('product_id', $chunk)
                ->where('is_del', 0)
                ->field('product_id,mer_id,price,min_price,cost,image,is_price_negotiable')
                ->select()->toArray();
            foreach ($rows as $r) {
                $map[(int)$r['product_id']] = $r;
            }
        }
        return $map;
    }

    /**
     * 扩展表批量取（含待审载荷；列不存在时自动降级为无 pending 覆盖）。
     * @return array{map:array<int,array>,has_pending_payload:bool}
     */
    private static function loadExt(array $ids): array
    {
        $map = [];
        $hasPending = true;
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            try {
                $rows = Db::name('meishida_product_ext')->whereIn('product_id', $chunk)
                    ->field('product_id,audit_status,pending_payload')
                    ->select()->toArray();
            } catch (\Throwable $e) {
                // 老库没有 pending_payload 列 → 只取状态，不做覆盖
                $hasPending = false;
                try {
                    $rows = Db::name('meishida_product_ext')->whereIn('product_id', $chunk)
                        ->field('product_id,audit_status')
                        ->select()->toArray();
                } catch (\Throwable $e2) {
                    $rows = [];
                }
            }
            foreach ($rows as $r) {
                $map[(int)$r['product_id']] = $r;
            }
        }
        return ['map' => $map, 'has_pending_payload' => $hasPending];
    }

    /**
     * 可见 SKU 行（is_show=1）批量取。
     * @return array<int,array> pid => rows[]
     */
    private static function loadSkuRows(array $ids): array
    {
        $map = [];
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $rows = Db::name('store_product_attr_value')->whereIn('product_id', $chunk)
                ->where('is_show', 1)
                ->field('product_id,sku,unique,price,cost')
                ->select()->toArray();
            foreach ($rows as $r) {
                $map[(int)$r['product_id']][] = $r;
            }
        }
        return $map;
    }

    /**
     * 启用档位价（status=1 + customer_type=restaurant）批量取。
     * 一次查询同时服务「1 件档覆盖」与「负毛利档位价」两处判定（口径同 tierUniqueSet / negativeProfitIssues）。
     * @return array<int,array> pid => rows[]
     */
    private static function loadTierRows(array $ids): array
    {
        $map = [];
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $rows = Db::name('product_tier_price')->whereIn('product_id', $chunk)
                ->where('status', 1)
                ->where('customer_type', 'restaurant')
                ->field('product_id,attr_unique,min_qty,price')
                ->select()->toArray();
            foreach ($rows as $r) {
                $map[(int)$r['product_id']][] = $r;
            }
        }
        return $map;
    }
}
