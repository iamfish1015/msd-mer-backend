<?php
// +----------------------------------------------------------------------
// | 每食达 阶段5：小程序商户端自配送设置
// | 路由前缀：/api/meishida/delivery/*
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\MeishidaDeliveryRepository;
use app\common\repositories\meishida\MerchantProductRepository;
use crmeb\basic\BaseController;
use think\App;

class DeliveryController extends BaseController
{
    protected $repository;

    public function __construct(App $app, MeishidaDeliveryRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    private function merId(): int
    {
        $uid = (int)$this->request->uid();
        // scope-batch（2026-12-20）：后端不再兜底猜店；缺省时按唯一绑定/唯一店主店，歧义 400
        $staff = app()->make(MerchantProductRepository::class)
            ->scopedStaffRow($uid, (int)$this->request->param('mer_id', 0), 'product_write');
        return (int)$staff['mer_id'];
    }

    public function selfConfig()
    {
        return app('json')->success($this->repository->selfConfig($this->merId()));
    }

    public function saveSelfConfig()
    {
        $data = [
            'city_names' => (string)$this->request->param('city_names', ''),
            'radius_km' => (float)$this->request->param('radius_km', 0),
            'min_amount' => (float)$this->request->param('min_amount', 0),
            'time_slots' => $this->request->param('time_slots', []),
            'status' => (int)$this->request->param('status', 1),
        ];
        return app('json')->success($this->repository->saveSelfConfig(
            $this->merId(),
            $data,
            (int)$this->request->uid()
        ));
    }
}
