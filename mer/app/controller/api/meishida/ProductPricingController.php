<?php
// +----------------------------------------------------------------------
// | 每食达 阶段1 价格模块（小程序商户端，UserTokenMiddleware）
// | 路由前缀：/api/meishida/product-pricing/*
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\MerchantProductRepository;
use app\common\repositories\meishida\ProductPricingRepository;
use crmeb\basic\BaseController;
use think\App;

class ProductPricingController extends BaseController
{
    protected $repository;

    public function __construct(App $app, ProductPricingRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    /**
     * 当前商户ID（uid -> staff 绑定）
     * V5.1 P0：价格写操作必须 product.price.edit（默认员工只有 product.view+product.edit，不含改价）
     *
     * F-2（2026-12-20）：
     *  - 有 product_id 的入口：按「商品自身归属店」判权（商品行是唯一权威租户），多店账号改自家商品不再被判到别家店；
     *  - 无商品上下文（分组/配送规则等）：显式 mer_id > 唯一绑定 > 唯一店主店 > 400 MERCHANT_AMBIGUOUS，禁止猜店。
     */
    private function merId(string $cap = 'product.price.edit', int $productId = 0): int
    {
        $uid = (int)$this->request->uid();
        $repo = app()->make(MerchantProductRepository::class);
        if ($productId > 0) {
            return (int)$repo->productScopedStaff($uid, $productId, $cap)['mer_id'];
        }
        return (int)$repo->scopedStaffRow($uid, (int)$this->request->param('mer_id', 0), $cap)['mer_id'];
    }

    public function detail($productId)
    {
        // 价格详情只读 → product.view（改价动作另判 product.price.edit）
        return app('json')->success($this->repository->get((int)$productId, $this->merId('product.view', (int)$productId)));
    }

    /** 保存最低销售价 + 档位（返回低于成本预警清单） */
    public function saveTiers()
    {
        $productId = (int)$this->request->param('product_id', 0);
        $merId = $this->merId('product.price.edit', $productId);
        $data = [
            'min_price' => (float)$this->request->param('min_price', 0),
            'cost' => $this->request->param('cost', null),
            'sku_costs' => $this->request->param('sku_costs', []),
            'sku_min_price' => $this->request->param('sku_min_price', []),
            'tiers' => $this->request->param('tiers', []),
        ];
        if (is_string($data['sku_costs'])) $data['sku_costs'] = json_decode($data['sku_costs'], true) ?: [];
        if (is_string($data['sku_min_price'])) $data['sku_min_price'] = json_decode($data['sku_min_price'], true) ?: [];
        if (is_string($data['tiers'])) $data['tiers'] = json_decode($data['tiers'], true) ?: [];
        return app('json')->success($this->repository->saveTiers($productId, $merId, $data, (int)$this->request->uid()));
    }

    /** 档位价格预览（不落库） */
    public function preview()
    {
        $minPrice = (float)$this->request->param('min_price', 0);
        $tiers = $this->request->param('tiers', []);
        if (is_string($tiers)) $tiers = json_decode($tiers, true) ?: [];
        return app('json')->success($this->repository->previewTiers($minPrice, $tiers));
    }

    /** 保存大客户专属价 */
    public function saveCustomerPrices()
    {
        $productId = (int)$this->request->param('product_id', 0);
        $rows = $this->request->param('rows', []);
        if (is_string($rows)) $rows = json_decode($rows, true) ?: [];
        return app('json')->success($this->repository->saveCustomerPrices($productId, $this->merId('product.price.edit', $productId), $rows, (int)$this->request->uid()));
    }

    /** 低于成本检查 */
    public function belowCostCheck($productId)
    {
        return app('json')->success(['items' => $this->repository->checkBelowCost((int)$productId, $this->merId('product.price.edit', (int)$productId))]);
    }

    /** 商户逐项确认（action=1） */
    public function belowCostConfirm()
    {
        $productId = (int)$this->request->param('product_id', 0);
        $items = $this->request->param('items', []);
        if (is_string($items)) $items = json_decode($items, true) ?: [];
        $reason = (string)$this->request->param('reason', '');
        return app('json')->success($this->repository->auditBelowCost(
            $productId, $items, $reason, (int)$this->request->uid(), 'merchant', 1
        ));
    }

    /** 买家分组 */
    public function groups()
    {
        return app('json')->success($this->repository->groups($this->merId()));
    }

    public function saveGroup()
    {
        $data = [
            'group_id' => (int)$this->request->param('group_id', 0),
            'group_name' => (string)$this->request->param('group_name', ''),
            'level' => (int)$this->request->param('level', 1),
            'remark' => (string)$this->request->param('remark', ''),
        ];
        return app('json')->success($this->repository->saveGroup($this->merId(), $data, (int)$this->request->uid()));
    }

    public function groupMembers($groupId)
    {
        return app('json')->success($this->repository->groupMembers($this->merId(), (int)$groupId));
    }

    public function setGroupMembers()
    {
        $groupId = (int)$this->request->param('group_id', 0);
        $uids = $this->request->param('uids', []);
        if (is_string($uids)) $uids = json_decode($uids, true) ?: [];
        return app('json')->success($this->repository->setGroupMembers($this->merId(), $groupId, $uids));
    }

    /** 平台统一配送规则（展示 + 确认状态） */
    public function deliveryRule()
    {
        return app('json')->success($this->repository->deliveryRule($this->merId()));
    }

    /** 商户确认配送规则（留痕） */
    public function ackDeliveryRule()
    {
        return app('json')->success($this->repository->ackDeliveryRule(
            $this->merId(),
            (int)$this->request->uid()
        ));
    }
}
