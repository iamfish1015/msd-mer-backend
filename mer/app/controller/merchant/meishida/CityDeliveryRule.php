<?php

// +----------------------------------------------------------------------
// | 每食达：商户端同城配送规则（只读）
// | 路由前缀：/mer/meishida/city-delivery/*
// +----------------------------------------------------------------------

namespace app\controller\merchant\meishida;

use app\common\repositories\meishida\CityDeliveryRuleRepository;
use crmeb\basic\BaseController;
use think\App;

class CityDeliveryRule extends BaseController
{
    protected $repository;

    public function __construct(App $app, CityDeliveryRuleRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function rule()
    {
        return app('json')->success($this->repository->get());
    }
}
