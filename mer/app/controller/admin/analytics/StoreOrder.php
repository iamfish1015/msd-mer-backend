<?php
// +----------------------------------------------------------------------
// | CRMEB [ CRMEB赋能开发者，助力企业发展 ]
// +----------------------------------------------------------------------
// | Copyright (c) 2016-2026 https://www.crmeb.com All rights reserved.
// +----------------------------------------------------------------------
// | Licensed CRMEB并不是自由软件，未经许可不能去掉CRMEB相关版权
// +----------------------------------------------------------------------
// | Author: CRMEB Team <admin@crmeb.com>
// +----------------------------------------------------------------------

namespace app\controller\admin\analytics;

use think\App;
use crmeb\basic\BaseController;
use app\common\repositories\analytics\OrderAnalyticsRepository;

class  StoreOrder extends BaseController
{
    #StoreOrderRepository
    public $repository;
    public function __construct(App $app, OrderAnalyticsRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    /**
     * 平台统计允许按请求参数筛选商户，商户统计只能使用当前登录商户。
     */
    protected function analyticsMerId(): int
    {
        $route = $this->request->rule();
        $routeName = $route ? (string)$route->getName() : '';
        if (str_starts_with($routeName, 'merchantAnalytics')) {
            return $this->request->merId();
        }

        return $this->request->param('mer_id/d', 0);
    }


    /**
     * 订单实付金额
     * 用券金额
     * 退款金额
     * 支付订单数
     * 退款订单数
     */
    public function top()
    {
        $date = $this->request->param('date','today');
        $date = $date ?: 'today';
        $data = $this->repository->top($date, $this->analyticsMerId());
        return app('json')->success($data);
    }

    public function lineChart()
    {
        $date = $this->request->param('date','week');
        $date = $date ?: 'week';
        $data = $this->repository->lineChart($date, $this->analyticsMerId());
        return app('json')->success($data);
    }

    public function typePieCahrt($type)
    {
        $date = $this->request->param('date','week');
        $date = $date ?: 'week';
        if ($type) {
            $data = $this->repository->typePieCahrt($date, $this->analyticsMerId());
        } else {
            $data = $this->repository->delivePieCahrt($date, $this->analyticsMerId());
        }

        return app('json')->success($data);
    }
}
