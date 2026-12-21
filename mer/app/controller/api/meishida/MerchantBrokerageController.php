<?php
// +----------------------------------------------------------------------
// | 每食达二开：G6 商家佣金看板（D-519）
// | 路由：/api/meishida/merchant/brokerage/*
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\MeishidaBrokerageRepository;
use app\common\repositories\meishida\MerchantProductRepository;
use crmeb\basic\BaseController;
use think\App;

class MerchantBrokerageController extends BaseController
{
    protected $repository;

    public function __construct(App $app, MeishidaBrokerageRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    private function merId(): int
    {
        // D-784 佣金/结算数据仅财务分组与管理员可看
        // scope-batch（2026-12-20）：旧链多店账号不再「猜第一行绑定」，统一 fail-closed 解析
        return (int)app()->make(MerchantProductRepository::class)
            ->scopedStaffRow((int)$this->request->uid(), (int)$this->request->param('mer_id', 0), 'finance_view')['mer_id'];
    }

    public function summary()
    {
        $month = trim((string)$this->request->param('month', ''));
        return app('json')->success($this->repository->dashboard(0, $this->merId(), $month));
    }

    public function records()
    {
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['settle_month', 'status']);
        $where['mer_id'] = $this->merId();
        return app('json')->success($this->repository->records($where, $page, $limit));
    }
}
