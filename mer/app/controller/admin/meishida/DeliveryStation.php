<?php
// +----------------------------------------------------------------------
// | 每食达：同城配送站点（平台后台）
// | 路由：/sys/meishida/delivery-station/*
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\repositories\meishida\DeliveryStationRepository;
use crmeb\basic\BaseController;
use think\App;

class DeliveryStation extends BaseController
{
    protected $repository;

    public function __construct(App $app, DeliveryStationRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function lst()
    {
        [$page, $limit] = $this->getPage();
        return app('json')->success($this->repository->lst(
            $this->request->params(['keyword', 'status']),
            $page,
            $limit
        ));
    }

    public function detail($id)
    {
        return app('json')->success($this->repository->detail((int)$id));
    }

    public function save()
    {
        return app('json')->success($this->repository->save($this->request->post()));
    }

    public function status($id)
    {
        return app('json')->success($this->repository->updateStatus(
            (int)$id,
            (int)$this->request->param('status', 1)
        ));
    }
}
