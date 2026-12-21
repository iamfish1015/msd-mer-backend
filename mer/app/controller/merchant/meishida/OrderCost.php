<?php
// +----------------------------------------------------------------------
// | 每食达 P1 T6：订单成本/费用明细（商户后台，发货前录入自定义成本项）
// | 路由前缀：/merchant/meishida/order-cost
// | 语义：save 录入后即锁定（locked_at），订单已发货（status>=1）或毛利已锁定 → 拒绝并返回明确错误；
// |      商户只能录入/查询自己的订单（mer_id 来自商户令牌）。
// +----------------------------------------------------------------------

namespace app\controller\merchant\meishida;

use app\common\repositories\meishida\OrderCostDetailRepository;
use crmeb\basic\BaseController;
use think\App;

class OrderCost extends BaseController
{
    protected $repository;

    public function __construct(App $app, OrderCostDetailRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function lst()
    {
        $orderId = $this->orderId();
        if ($orderId <= 0) return app('json')->fail('缺少 order_id');
        return app('json')->success(['list' => $this->repository->lst($orderId)]);
    }

    public function summary()
    {
        $orderId = $this->orderId();
        if ($orderId <= 0) return app('json')->fail('缺少 order_id');
        return app('json')->success($this->repository->summary($orderId));
    }

    public function state()
    {
        $orderId = $this->orderId();
        if ($orderId <= 0) return app('json')->fail('缺少 order_id');
        return app('json')->success($this->repository->lockState($orderId));
    }

    /** 商户发货前录入自定义成本项（打包费/装卸费/短驳费等） */
    public function save()
    {
        $orderId = $this->orderId();
        if ($orderId <= 0) return app('json')->fail('缺少 order_id');
        $items = $this->request->param('items', []);
        if (is_string($items)) $items = json_decode($items, true) ?: [];
        if (!is_array($items)) $items = [];
        $merId = (int)$this->request->merId();
        try {
            $one = $this->repository->saveByMerchant($orderId, $merId, $items, [
                'operator_id' => $merId,
                'operator_account' => 'merchant:' . $merId,
            ]);
            return app('json')->success($one);
        } catch (\Throwable $e) {
            return app('json')->fail($e->getMessage());
        }
    }

    private function orderId(): int
    {
        return (int)$this->request->param('order_id', 0);
    }
}
