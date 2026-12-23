<?php
// +----------------------------------------------------------------------
// | 每食达：商品审核通过/驳回前置闸门（P0 热修 2026-12-15）
// | 目的：防止「无主图 / 无 SKU / 无档位价 / 售价<=0 / 非待审」的骨架商品被误放行上架。
// | 口径：
// |  - 通过：必须处于待审(audit_status=1) + 售价>0 + 主图 + 至少 1 个可见 SKU
// |          + 非议价商品每个可见 SKU 均被至少 1 条启用档位价(status=1)覆盖。
// |  - 驳回：必须处于待审；原因必填由调用方校验。
// | 同时供 P0 后台（admin/Product.php）与双跑期 SP 审核台（PortalProductController）复用。
// |
// | P1a（2026-12-15）最小抽取：可售条件（售价/主图/SKU/档位价）改由
// | ProductPublishGuardService::assertSaleable(..., 'approve') 统一实现，
// | 与 P1a 上架闸门（场景 shelf）共用同一口径；本类对外方法签名/文案/行为不变。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use think\exception\ValidateException;

class ProductAuditGuardService
{
    const AUDIT_PENDING = 1;

    /**
     * 通过审核前置校验；不满足即抛 ValidateException（业务 400，带可读原因）。
     * @param int $productId
     * @param array $product eb_store_product 行
     * @param array $ext eb_meishida_product_ext 行
     */
    public static function assertApprovable(int $productId, array $product, array $ext, bool $confirmBelowCost = false, int $adminId = 0): void
    {
        self::assertPending($ext, '通过');
        // 可售条件：售价>0 + 主图 + ≥1 可见 SKU + 非议价每可见 SKU 档位价覆盖（P1a 起与上架闸门共用）
        // 2026-12-20 P0 供货价审核：商品存在「待审的新供货价」时，成本/可售判断一律按新值（$costOverride），
        // 否则 ①历史缺供货价商品补录会被旧值 0 拦死；②把供货价改高到售价之上（负毛利）会被漏放行。
        $costOverride = ProductMaterialPendingService::costOverride($productId);
        $hasCostOverride = ($costOverride['product'] !== null || !empty($costOverride['sku']));
        ProductPublishGuardService::assertSaleable(
            $productId,
            $product,
            ProductPublishGuardService::SCENE_APPROVE,
            $hasCostOverride ? $costOverride : null
        );
        // 2026-12-16 老板口径：负毛利（售价/档位价 < 成本）不直接拒绝，改为报警 + 平台人工审核确认。
        $neg = ProductPublishGuardService::negativeProfitIssues(
            $productId,
            $product,
            $hasCostOverride ? $costOverride : null
        );
        if ($neg['negative']) {
            if (!$confirmBelowCost) {
                throw new ValidateException('商品存在负毛利（售价或档位价低于成本价），需平台人工审核确认；请核对成本与价格后勾选「已知晓负毛利」再通过，或驳回让品牌调价');
            }
            ProductPublishGuardService::approveNegativeProfit($productId, $product, $adminId, '负毛利平台人工审核通过（商品审核）');
        }
    }

    /** 驳回审核前置校验 */
    public static function assertRejectable(array $ext): void
    {
        self::assertPending($ext, '驳回');
    }

    private static function assertPending(array $ext, string $action): void
    {
        if (!$ext || (int)($ext['audit_status'] ?? -1) !== self::AUDIT_PENDING) {
            throw new ValidateException('商品当前不是待审核状态，不能' . $action . '审核');
        }
    }
}
