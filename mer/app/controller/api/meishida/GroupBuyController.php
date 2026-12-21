<?php
// +----------------------------------------------------------------------
// | 每食达 P2-2：社区团购（小程序）
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\GroupBuyRepository;
use crmeb\basic\BaseController;
use think\App;

class GroupBuyController extends BaseController
{
    protected $repository;

    public function __construct(App $app, GroupBuyRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    private function uid(): int
    {
        return (int)$this->request->uid();
    }

    // 团长侧
    public function leaderOverview()
    {
        return app('json')->success($this->repository->leaderOverview($this->uid()));
    }

    public function leaderActivities()
    {
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['status']);
        return app('json')->success($this->repository->leaderActivities($this->uid(), $where, (int)$page, (int)$limit));
    }

    public function saveActivity()
    {
        $data = $this->request->params([
            'activity_id', 'product_id', 'sku_unique', 'title', 'group_price', 'pickup_price', 'origin_price',
            'min_members', 'max_members', 'start_time', 'end_time',
            'pickup_point_id', 'pickup_address', 'pickup_time', 'remark',
        ]);
        return app('json')->success($this->repository->saveActivity($this->uid(), $data), '已保存');
    }

    public function activityOrders()
    {
        $activityId = (int)$this->request->param('activity_id', 0);
        return app('json')->success($this->repository->activityOrders($this->uid(), $activityId));
    }

    public function closeActivity()
    {
        $activityId = (int)$this->request->param('activity_id', 0);
        return app('json')->success($this->repository->closeActivity($this->uid(), $activityId));
    }

    public function pickupOrder()
    {
        $orderId = (int)$this->request->param('order_id', 0);
        return app('json')->success($this->repository->pickupOrder($this->uid(), $orderId));
    }

    public function leaderSettlements()
    {
        return app('json')->success($this->repository->leaderSettlements($this->uid()));
    }

    // 提货点
    public function pointLst()
    {
        return app('json')->success($this->repository->pointLst($this->uid()));
    }

    public function pointSave()
    {
        $data = $this->request->params([
            'point_id', 'name', 'region_name', 'community_name', 'address',
            'contact_name', 'phone', 'business_hours', 'latitude', 'longitude',
        ]);
        return app('json')->success($this->repository->pointSave($this->uid(), $data), '已保存');
    }

    public function pointRemove()
    {
        $pointId = (int)$this->request->param('point_id', 0);
        return app('json')->success($this->repository->pointRemove($this->uid(), $pointId));
    }

    // 买家侧
    public function hall()
    {
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['keyword', 'region']);
        return app('json')->success($this->repository->hall($where, (int)$page, (int)$limit));
    }

    public function detail()
    {
        $activityId = (int)$this->request->param('activityId', 0);
        $data = $this->repository->detail($activityId, $this->uid());
        $data['delivery_rule'] = app()->make(\app\common\repositories\meishida\CityDeliveryRuleRepository::class)->get();
        return app('json')->success($data);
    }

    public function join()
    {
        $data = $this->request->params(['activity_id', 'num', 'contact_name', 'phone']);
        return app('json')->success($this->repository->join($this->uid(), $data), '参团成功，待支付');
    }

    public function adjustFreight()
    {
        $data = $this->request->params(['order_id', 'freight', 'reason']);
        return app('json')->success($this->repository->adjustOrderFreight(
            $this->uid(),
            (int)($data['order_id'] ?? 0),
            (float)($data['freight'] ?? 0),
            (string)($data['reason'] ?? '')
        ), '运费已更新');
    }

    /** P1-2：团订单支付（复用小程序微信支付；受限时 data.payable=false + degrade=contact） */
    public function pay()
    {
        $orderId = (int)$this->request->param('order_id', 0);
        if ($orderId <= 0) return app('json')->fail('缺少团订单');
        try {
            return app('json')->success($this->repository->pay($this->uid(), $orderId, $this->request->userInfo()));
        } catch (\think\exception\ValidateException $e) {
            return app('json')->fail($e->getMessage());
        }
    }

    /** P1-4：提货价/团价下限查询（团长开团前前端双校验；只回算价，不回成本明细） */
    public function priceFloor()
    {
        $productId = (int)$this->request->param('product_id', 0);
        if ($productId <= 0) return app('json')->fail('缺少商品ID');
        $floor = $this->repository->priceFloor($productId, (string)$this->request->param('sku_unique', ''));
        // 成本是平台/商户敏感字段：团长端只给下限与公式要素（成本不返回）
        unset($floor['cost'], $floor['cost_floor'], $floor['min_price_floor'], $floor['merchant_cost'], $floor['min_price']);
        return app('json')->success($floor);
    }
}
