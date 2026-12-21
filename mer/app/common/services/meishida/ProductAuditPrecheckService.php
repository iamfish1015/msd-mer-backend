<?php
// +----------------------------------------------------------------------
// | 每食达：商品审核「可过 / 不可过 / 需确认」预检（P0-3）
// | 用途：待审队列行标签、顶部可过/不可过计数、批量通过前预检、工作台待审拆分。
// | 规则真源：与 ProductAuditGuardService::assertApprovable / ProductPublishGuardService::assertSaleable
// |   及 ProductPublishGuardService::negativeProfitIssues 同源（同一组 public 基础方法），
// |   本服务只做「只读汇总」，不写库、不放行、不替代审核。
// |
// | 口径（与审核通过闸门逐项对应）：
// |   阻断（不可过）：
// |     status 非待审 / 售价≤0 / 主图为空或格式异常（JSON 串等） / 无可见规格(SKU)
// |     / 非议价商品 1 件档未覆盖全部可见规格 / 缺成本（可见规格成本≤0，无规格回退商品级）
// |   需确认（可过但不可批量）：无阻断且负毛利（售价或任一启用档位价低于成本）→ 需逐件「已知晓负毛利」确认
// |   可过：无阻断且非负毛利 → 可逐件通过，也可参与批量通过
// | 批量通过（auditBatch）不支持 confirm_below_cost 参数，故仅「可过」可批量；「需确认」一律逐件。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

class ProductAuditPrecheckService
{
    /**
     * 单个商品预检（只读）。
     * @param int   $productId
     * @param array $product eb_store_product 行（需含 price/image/cost/is_price_negotiable 等）
     * @param array $ext     eb_meishida_product_ext 行（可空数组；空=无审核记录→非待审）
     * @return array{
     *   blockers: array<int, array{key:string,label:string,message:string,detail:string}>,
     *   blocked: bool, negative: bool, below_cost_approved: bool, confirm: bool,
     *   approvable: bool, batch_approvable: bool, approve_state: string, missing_cost: array
     * }
     */
    public static function check(int $productId, array $product, array $ext = []): array
    {
        $blockers = [];

        // 0) 状态：只有待审(audit_status=1) 可通过；页面/批量预检兜底
        $auditStatus = (int)($ext['audit_status'] ?? -1);
        if ($auditStatus !== 1) {
            $text = $auditStatus === 2 ? '已驳回' : ($auditStatus === 3 ? '已通过' : '草稿/无审核记录');
            $blockers[] = [
                'key' => 'status',
                'label' => '非待审',
                'message' => '商品当前不是待审核状态（' . $text . '），不能通过审核',
                'detail' => '仅待审核商品可通过；请刷新队列',
            ];
        }

        // 1) 售价
        if ((float)($product['price'] ?? 0) <= 0) {
            $blockers[] = [
                'key' => 'price',
                'label' => '售价≤0',
                'message' => ProductPublishGuardService::SALEABLE_MESSAGES[ProductPublishGuardService::SCENE_APPROVE]['price'],
                'detail' => '对外批发价当前为 ' . number_format((float)($product['price'] ?? 0), 2, '.', ''),
            ];
        }

        // 2) 主图（空 / JSON 数组串等非单张地址）
        $imgIssue = ProductPublishGuardService::primaryImageIssue($product);
        if ($imgIssue !== null) {
            $blockers[] = [
                'key' => 'image',
                'label' => $imgIssue['label'],
                'message' => $imgIssue['kind'] === 'invalid'
                    ? ProductPublishGuardService::SALEABLE_MESSAGES[ProductPublishGuardService::SCENE_APPROVE]['image_invalid']
                    : ProductPublishGuardService::SALEABLE_MESSAGES[ProductPublishGuardService::SCENE_APPROVE]['image'],
                'detail' => (string)$imgIssue['detail'],
            ];
        }

        // 3) 可售规格 + 4) 1 件档覆盖 + 5) 成本（缺成本）
        $uniques = ProductPublishGuardService::visibleSkuUniques($productId);
        if (!$uniques) {
            $blockers[] = [
                'key' => 'sku',
                'label' => '无可见规格',
                // 队列/批量预检弹窗直接展示；用业务话术（不露技术缩写），规则与审核通过闸门同源
                'message' => '商品未配置可售规格，不能通过审核；请驳回并让商户在小程序补全后重新提交',
                'detail' => '当前没有可售规格明细',
            ];
        } else {
            if (ProductPublishGuardService::isTierRequired($product)) {
                $tierSet = ProductPublishGuardService::tierUniqueSet($productId);
                $missingTier = [];
                foreach ($uniques as $u) {
                    if (!isset($tierSet[$u])) {
                        $missingTier[] = ((string)$u !== '' ? (string)$u : '默认规格');
                    }
                }
                if ($missingTier) {
                    $blockers[] = [
                        'key' => 'tier',
                        'label' => '缺1件档',
                        'message' => ProductPublishGuardService::SALEABLE_MESSAGES[ProductPublishGuardService::SCENE_APPROVE]['tier'],
                        'detail' => '1 件档未覆盖规格：' . implode('、', array_slice($missingTier, 0, 5)),
                    ];
                }
            }
            $costIssues = ProductPublishGuardService::costIssues($productId, $product);
            if (!empty($costIssues['missing'])) {
                $blockers[] = [
                    'key' => 'cost',
                    'label' => '缺成本',
                    'message' => '商品成本价（供货价）不通过：未填成本价：' . implode('、', $costIssues['missing'])
                        . '；不能通过审核，请让商户补全/核对后再提交',
                    'detail' => '未填成本（成本价需 > 0）：' . implode('、', $costIssues['missing']),
                ];
            }
        }
        // 无可见规格时成本按商品级兜底（与 costIssues 一致；上面 sku 分支未执行时补判）
        if (!$uniques) {
            $costIssues = ProductPublishGuardService::costIssues($productId, $product);
            if (!empty($costIssues['missing'])) {
                $blockers[] = [
                    'key' => 'cost',
                    'label' => '缺成本',
                    'message' => '商品成本价（供货价）不通过：未填成本价：' . implode('、', $costIssues['missing'])
                        . '；不能通过审核，请让商户补全/核对后再提交',
                    'detail' => '未填成本（成本价需 > 0）：' . implode('、', $costIssues['missing']),
                ];
            }
        }

        // 6) 负毛利：不阻断，但需逐件人工确认（不进批量通过）
        $neg = ProductPublishGuardService::negativeProfitIssues($productId, $product);
        $negative = !empty($neg['negative']);
        $approved = $negative ? ProductPublishGuardService::hasBelowCostApproval($productId, $neg) : true;

        $blocked = !empty($blockers);
        $confirm = !$blocked && $negative;
        $approvable = !$blocked && !$negative;

        return [
            'blockers' => $blockers,
            'blocked' => $blocked,
            'negative' => $negative,
            'below_cost_approved' => $approved,
            'confirm' => $confirm,
            'approvable' => $approvable,
            'batch_approvable' => $approvable,
            'approve_state' => $blocked ? 'blocked' : ($confirm ? 'confirm' : 'approvable'),
            'missing_cost' => $neg['missing_cost'] ?? [],
        ];
    }

    /**
     * 汇总（待审队列顶部/工作台）：可过 / 不可过 / 需确认。
     * @param array<int, array> $checks check() 结果列表（或含 approve_state 字段的行）
     * @return array{total:int,approvable:int,blocked:int,confirm:int,batch_approvable:int}
     */
    public static function summarize(array $checks): array
    {
        $out = ['total' => 0, 'approvable' => 0, 'blocked' => 0, 'confirm' => 0, 'batch_approvable' => 0];
        foreach ($checks as $c) {
            $state = (string)($c['approve_state'] ?? '');
            if ($state === '') {
                $state = !empty($c['blocked']) ? 'blocked' : (!empty($c['confirm']) ? 'confirm' : 'approvable');
            }
            $out['total']++;
            if ($state === 'blocked') {
                $out['blocked']++;
            } elseif ($state === 'confirm') {
                $out['confirm']++;
            } else {
                $out['approvable']++;
                if (!empty($c['batch_approvable']) || $state === 'approvable') {
                    $out['batch_approvable']++;
                }
            }
        }
        return $out;
    }

    /**
     * 行标签文案：不可过「阻断项简称」/ 需确认「负毛利」/ 可过。
     * 供 auditLst 与前端兜底共用，避免多处拼接不一致。
     * @param array $check check() 结果
     * @return array{state:string, state_text:string, blocker_text:string}
     */
    public static function stateText(array $check): array
    {
        $labels = [];
        foreach ((array)($check['blockers'] ?? []) as $b) {
            $lb = trim((string)($b['label'] ?? ''));
            if ($lb !== '' && !in_array($lb, $labels, true)) {
                $labels[] = $lb;
            }
        }
        $state = (string)($check['approve_state'] ?? 'approvable');
        if ($state === 'blocked') {
            $text = '不可过';
            $detail = implode('、', $labels);
        } elseif ($state === 'confirm') {
            $text = '需确认';
            $detail = '负毛利';
        } else {
            $text = '可过';
            $detail = '';
        }
        return ['state' => $state, 'state_text' => $text, 'blocker_text' => $detail];
    }
}
