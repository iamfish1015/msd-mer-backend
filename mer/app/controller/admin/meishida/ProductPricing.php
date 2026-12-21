<?php
// +----------------------------------------------------------------------
// | 每食达 阶段1 价格模块（平台后台，admin token）
// | 路由前缀：/sys/meishida/product-pricing/*
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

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

    /** 平台查看（mer_id 可选传，不传=商品归属校验放行，仅平台） */
    public function detail($productId)
    {
        $merId = (int)$this->request->param('mer_id', 0);
        return app('json')->success($this->repository->get((int)$productId, $merId));
    }

    public function saveTiers()
    {
        $productId = (int)$this->request->param('product_id', 0);
        $merId = (int)$this->request->param('mer_id', 0);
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
        return app('json')->success($this->repository->saveTiers($productId, $merId, $data, (int)$this->request->adminId()));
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
        $merId = (int)$this->request->param('mer_id', 0);
        $rows = $this->request->param('rows', []);
        if (is_string($rows)) $rows = json_decode($rows, true) ?: [];
        return app('json')->success($this->repository->saveCustomerPrices($productId, $merId, $rows, (int)$this->request->adminId()));
    }

    public function belowCostCheck($productId)
    {
        $merId = (int)$this->request->param('mer_id', 0);
        return app('json')->success(['items' => $this->repository->checkBelowCost((int)$productId, $merId)]);
    }

    /** 平台审批：action=2 通过 / 3 驳回（留痕） */
    public function belowCostAudit()
    {
        $productId = (int)$this->request->param('product_id', 0);
        $items = $this->request->param('items', []);
        if (is_string($items)) $items = json_decode($items, true) ?: [];
        $action = (int)$this->request->param('action', 2);
        $reason = (string)$this->request->param('reason', '');
        return app('json')->success($this->repository->auditBelowCost(
            $productId, $items, $reason, (int)$this->request->adminId(), 'platform', $action === 3 ? 3 : 2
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
        $merId = (int)$this->request->param('mer_id', 0);
        if ($merId <= 0) return app('json')->fail('mer_id 必传');
        return app('json')->success($this->repository->groups($merId));
    }
}
