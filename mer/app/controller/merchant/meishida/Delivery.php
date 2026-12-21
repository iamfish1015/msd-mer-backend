<?php
// +----------------------------------------------------------------------
// | 每食达 阶段5：商户后台自配送设置
// | 路由前缀：/merchant/meishida/delivery/*
// +----------------------------------------------------------------------

namespace app\controller\merchant\meishida;

use app\common\repositories\meishida\MeishidaDeliveryRepository;
use crmeb\basic\BaseController;
use think\App;

class Delivery extends BaseController
{
    protected $repository;

    public function __construct(App $app, MeishidaDeliveryRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function selfConfig()
    {
        return app('json')->success($this->repository->selfConfig((int)$this->request->merId()));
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
            (int)$this->request->merId(),
            $data,
            (int)$this->request->adminId()
        ));
    }
}
