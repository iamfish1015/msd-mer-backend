<?php

// +----------------------------------------------------------------------
// | 每食达：平台后台同城配送规则
// | 路由前缀：/sys/meishida/city-delivery/*
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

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

    public function detail()
    {
        return app('json')->success($this->repository->get());
    }

    public function save()
    {
        $data = $this->request->params([
            'user_fee',
            'free_count',
            'postal_base_cost',
            'postal_base_count',
            'postal_step_cost',
            'cost_mode',
            'start_time',
            'end_time',
            'cutoff_time',
            'radius',
            'platform_subsidy_enabled',
            'group_user_fee_enabled',
            'group_min_pieces',
            'group_freight_adjust_max',
            'group_prompt_text',
            'merchant_freight_default_fee',
            'merchant_freight_free_count',
        ]);
        return app('json')->success($this->repository->save($data));
    }
}
