<?php
// +----------------------------------------------------------------------
// | 每食达二开：G6 平台佣金看板（D-519）
// | 路由：/sys/meishida/brokerage/*
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\repositories\meishida\MeishidaBrokerageRepository;
use crmeb\basic\BaseController;
use think\App;

class Brokerage extends BaseController
{
    protected $repository;

    public function __construct(App $app, MeishidaBrokerageRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function summary()
    {
        $month = trim((string)$this->request->param('month', ''));
        return app('json')->success($this->repository->dashboard(0, 0, $month));
    }

    public function records()
    {
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['mer_id', 'staff_uid', 'settle_month', 'status']);
        return app('json')->success($this->repository->records($where, $page, $limit));
    }
}
