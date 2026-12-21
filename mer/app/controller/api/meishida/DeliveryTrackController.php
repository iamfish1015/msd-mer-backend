<?php
// +----------------------------------------------------------------------
// | 每食达 阶段5 切片5.2：配送轨迹（商户接单/取货/送达 + 照片）
// | 路由前缀：/api/meishida/delivery/track/*
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\MeishidaDeliveryTrackRepository;
use app\common\repositories\meishida\MerchantProductRepository;
use crmeb\basic\BaseController;
use think\App;
use think\facade\Db;

class DeliveryTrackController extends BaseController
{
    protected $repository;

    public function __construct(App $app, MeishidaDeliveryTrackRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    private function staffMerId(): int
    {
        $uid = (int)$this->request->uid();
        // scope-batch（2026-12-20）：scoped 解析，多店账号不再串店
        $staff = app()->make(MerchantProductRepository::class)
            ->scopedStaffRow($uid, (int)$this->request->param('mer_id', 0), 'order_write');
        return (int)$staff['mer_id'];
    }

    /** 商户配送单列表 */
    public function lst()
    {
        $page = max(1, (int)$this->request->param('page', 1));
        $limit = min(50, max(1, (int)$this->request->param('limit', 20)));
        $tab = (string)$this->request->param('tab', 'all');
        return app('json')->success($this->repository->merchantList($this->staffMerId(), $page, $limit, $tab));
    }

    /** 写节点：accept / pickup / delivered / exception */
    public function node()
    {
        $merId = $this->staffMerId();
        $orderId = (int)$this->request->param('order_id', 0);
        $node = (string)$this->request->param('node', '');
        $images = (array)$this->request->param('images', []);
        $remark = (string)$this->request->param('remark', '');
        $lat = (string)$this->request->param('lat', '');
        $lng = (string)$this->request->param('lng', '');
        if ($orderId <= 0) {
            return app('json')->fail('缺少订单号');
        }
        // scope-batch：写目标必须属于解析出的 mer_id；不存在/跨店同一 404 报文（不泄露存在性，且在写库前拒绝）
        $orderMerId = (int)(Db::name('store_order')->where('order_id', $orderId)->value('mer_id') ?? 0);
        if ($orderMerId !== $merId) {
            return app('json')->make(404, '订单不存在');
        }
        $data = $this->repository->addNode((int)$this->request->uid(), $orderId, $node, $images, $remark, $lat, $lng, 1, $merId);
        return app('json')->success($data);
    }

    /** 轨迹详情：商家员工或下单买家本人 */
    public function detail(int $orderId)
    {
        $uid = (int)$this->request->uid();
        $order = Db::name('store_order')->where('order_id', $orderId)->field('uid,mer_id')->find();
        if (!$order) {
            return app('json')->fail('订单不存在');
        }
        if ((int)$order['uid'] !== $uid) {
            app()->make(MerchantProductRepository::class)->staff($uid, (int)$order['mer_id'], 'order_view');
        }
        return app('json')->success($this->repository->detail($orderId));
    }
}
