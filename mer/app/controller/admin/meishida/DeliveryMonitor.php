<?php
// +----------------------------------------------------------------------
// | 每食达 5.2：平台配送监控看板
// | 路由：/sys/meishida/delivery-monitor/*
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\repositories\meishida\DeliveryMonitorRepository;
use app\common\repositories\meishida\MeishidaDeliveryTrackRepository;
use crmeb\basic\BaseController;
use think\App;

class DeliveryMonitor extends BaseController
{
    protected $repository;

    public function __construct(App $app, DeliveryMonitorRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function lst()
    {
        [$page, $limit] = $this->getPage();
        return app('json')->success($this->repository->adminList(
            $this->request->params(['start_date', 'end_date', 'tab', 'keyword']),
            $page,
            $limit
        ));
    }

    public function detail($orderId)
    {
        return app('json')->success(app()->make(MeishidaDeliveryTrackRepository::class)->detail((int)$orderId));
    }
}
