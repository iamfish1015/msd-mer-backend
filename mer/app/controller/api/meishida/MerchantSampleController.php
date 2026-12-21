<?php
// +----------------------------------------------------------------------
// | 每食达：0 元拿样商家端（小程序买家 token + 商家员工绑定）
// | 路由：/api/meishida/merchant/sample/*
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\MeishidaSampleRepository;
use app\common\repositories\meishida\MerchantProductRepository;
use crmeb\basic\BaseController;
use think\App;
use think\facade\Db;

class MerchantSampleController extends BaseController
{
    protected $repository;

    public function __construct(App $app, MeishidaSampleRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    private function merId(): int
    {
        // scope-batch（2026-12-20）：scoped 解析（写/读同一口径），不再按 id 最小行猜店
        $staff = app()->make(MerchantProductRepository::class)
            ->scopedStaffRow((int)$this->request->uid(), (int)$this->request->param('mer_id', 0), true);
        return (int)$staff['mer_id'];
    }

    public function lst()
    {
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['status', 'audit_status']);
        return app('json')->success($this->repository->merchantList($this->merId(), $where, $page, $limit));
    }

    public function detail($id)
    {
        return app('json')->success($this->repository->activityDetail((int)$id, $this->merId()));
    }

    public function save()
    {
        $merId = $this->merId();
        $data = $this->request->params([
            'sample_activity_id', 'product_id', 'sample_price', 'stock', 'monthly_limit',
            'quota_per_user', 'free_shipping', 'start_time', 'end_time', 'sort',
        ]);
        $id = $this->repository->saveActivity($merId, $data, false);
        Db::name('meishida_sample_audit')->insert([
            'activity_id' => $id,
            'action' => 'submit',
            'status' => 0,
            'remark' => '商家提交审核',
            'admin_id' => 0,
            'create_time' => date('Y-m-d H:i:s'),
        ]);
        return app('json')->success(['sample_activity_id' => $id, 'audit_status' => 0], '已提交审核');
    }

    public function toggle()
    {
        $id = (int)$this->request->param('sample_activity_id');
        $status = (int)$this->request->param('status');
        $this->repository->toggle($id, $status, $this->merId(), 0);
        return app('json')->success('操作成功');
    }

    public function records()
    {
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['activity_id', 'uid', 'abuse_status']);
        $where['mer_id'] = $this->merId();
        return app('json')->success($this->repository->records($where, $page, $limit));
    }
}
