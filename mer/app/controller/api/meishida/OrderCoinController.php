<?php
// +----------------------------------------------------------------------
// | 每食达二开：B1 金币订单抵扣接口（D-764）
// | 路由：/api/meishida/coin/order/*
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\MeishidaOrderCoinRepository;
use crmeb\basic\BaseController;
use think\App;

class OrderCoinController extends BaseController
{
    protected $repository;

    public function __construct(App $app, MeishidaOrderCoinRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function preview()
    {
        $groupId = (int)$this->request->param('group_order_id', 0);
        return app('json')->success($this->repository->preview((int)$this->request->uid(), $groupId));
    }

    public function deduct()
    {
        $groupId = (int)$this->request->param('group_order_id', 0);
        $coins = (int)$this->request->param('amount', 0);
        return app('json')->success($this->repository->deduct((int)$this->request->uid(), $groupId, $coins));
    }

    public function status()
    {
        $groupId = (int)$this->request->param('group_order_id', 0);
        return app('json')->success($this->repository->status((int)$this->request->uid(), $groupId));
    }

    public function batch()
    {
        $ids = explode(',', (string)$this->request->param('group_ids', ''));
        return app('json')->success($this->repository->batch((int)$this->request->uid(), $ids));
    }
}
