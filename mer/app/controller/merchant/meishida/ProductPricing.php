<?php
// +----------------------------------------------------------------------
// | 每食达 阶段1 价格模块（商户后台 mer 前端，商家 token）
// | 路由前缀：/merchant/meishida/product-pricing/*
// +----------------------------------------------------------------------

namespace app\controller\merchant\meishida;

use app\common\repositories\meishida\ProductPricingRepository;
use crmeb\basic\BaseController;
use think\App;

class ProductPricing extends BaseController
{
    protected $repository;

    public function __construct(App $app, ProductPricingRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function detail($productId)
    {
        return app('json')->success($this->repository->get((int)$productId, (int)$this->request->merId()));
    }

    public function saveTiers()
    {
        $productId = (int)$this->request->param('product_id', 0);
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
        return app('json')->success($this->repository->saveTiers($productId, (int)$this->request->merId(), $data, (int)$this->request->adminId()));
    }

    public function preview()
    {
        $minPrice = (float)$this->request->param('min_price', 0);
        $tiers = $this->request->param('tiers', []);
        if (is_string($tiers)) $tiers = json_decode($tiers, true) ?: [];
        return app('json')->success($this->repository->previewTiers($minPrice, $tiers));
    }

    public function saveCustomerPrices()
    {
        $productId = (int)$this->request->param('product_id', 0);
        $rows = $this->request->param('rows', []);
        if (is_string($rows)) $rows = json_decode($rows, true) ?: [];
        return app('json')->success($this->repository->saveCustomerPrices($productId, (int)$this->request->merId(), $rows, (int)$this->request->adminId()));
    }

    public function belowCostCheck($productId)
    {
        return app('json')->success(['items' => $this->repository->checkBelowCost((int)$productId, (int)$this->request->merId())]);
    }

    public function belowCostConfirm()
    {
        $productId = (int)$this->request->param('product_id', 0);
        $items = $this->request->param('items', []);
        if (is_string($items)) $items = json_decode($items, true) ?: [];
        $reason = (string)$this->request->param('reason', '');
        return app('json')->success($this->repository->auditBelowCost(
            $productId, $items, $reason, (int)$this->request->adminId(), 'merchant', 1
        ));
    }

    public function belowCostLogs($productId)
    {
        return app('json')->success($this->repository->logs(
            (int)$productId, (int)$this->request->param('page', 1), (int)$this->request->param('limit', 20)
        ));
    }

    public function groups()
    {
        return app('json')->success($this->repository->groups((int)$this->request->merId()));
    }

    public function saveGroup()
    {
        $data = [
            'group_id' => (int)$this->request->param('group_id', 0),
            'group_name' => (string)$this->request->param('group_name', ''),
            'level' => (int)$this->request->param('level', 1),
            'remark' => (string)$this->request->param('remark', ''),
        ];
        return app('json')->success($this->repository->saveGroup((int)$this->request->merId(), $data, (int)$this->request->adminId()));
    }

    public function groupMembers($groupId)
    {
        return app('json')->success($this->repository->groupMembers((int)$this->request->merId(), (int)$groupId));
    }

    public function setGroupMembers()
    {
        $groupId = (int)$this->request->param('group_id', 0);
        $uids = $this->request->param('uids', []);
        if (is_string($uids)) $uids = json_decode($uids, true) ?: [];
        return app('json')->success($this->repository->setGroupMembers((int)$this->request->merId(), $groupId, $uids));
    }

    /** 平台统一配送规则（展示 + 确认状态） */
    public function deliveryRule()
    {
        return app('json')->success($this->repository->deliveryRule((int)$this->request->merId()));
    }

    /** 商户确认配送规则（留痕） */
    public function ackDeliveryRule()
    {
        return app('json')->success($this->repository->ackDeliveryRule(
            (int)$this->request->merId(),
            (int)$this->request->adminId()
        ));
    }
}
