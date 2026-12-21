<?php
// +----------------------------------------------------------------------
// | 每食达：分销员双通道申请（小程序）
// | 路由：/api/meishida/distributor-apply/*
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\DistributorApplyRepository;
use app\common\repositories\meishida\MerchantProductRepository;
use crmeb\basic\BaseController;
use think\App;
use think\exception\ValidateException;

class DistributorApplyController extends BaseController
{
    protected $repository;

    public function __construct(App $app, DistributorApplyRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function my()
    {
        $uid = (int)$this->request->uid();
        if ($uid <= 0) return app('json')->fail('请先登录');
        return app('json')->success($this->repository->my($uid));
    }

    public function merchants()
    {
        $uid = (int)$this->request->uid();
        if ($uid <= 0) return app('json')->fail('请先登录');
        return app('json')->success($this->repository->merchants((string)$this->request->param('keyword', '')));
    }

    public function submit()
    {
        $uid = (int)$this->request->uid();
        if ($uid <= 0) return app('json')->fail('请先登录');
        $data = $this->request->params([
            'apply_type', 'mer_id', 'region_level', 'region_name', 'real_name', 'phone', 'wechat', 'message',
        ]);
        return app('json')->success('申请已提交，等待审核', $this->repository->submit($uid, $data));
    }

    public function merchantList()
    {
        $staff = $this->staff();
        $status = $this->request->param('status', -1);
        return app('json')->success($this->repository->merchantApplyList(
            (int)$staff['mer_id'],
            $status === '' || $status === null ? -1 : (int)$status
        ));
    }

    public function merchantAudit()
    {
        $staff = $this->staff();
        $id = (int)$this->request->param('id', 0);
        $status = (int)$this->request->param('status', 0);
        $failMsg = (string)$this->request->param('fail_msg', '');
        if ($id <= 0) return app('json')->fail('缺少申请ID');
        $this->repository->merchantAudit((int)$this->request->uid(), (int)$staff['mer_id'], $id, $status, $failMsg);
        return app('json')->success('审核完成');
    }

    /** 商户侧身份：mer_id + role（role=1 管理员可审核） */
    private function staff(): array
    {
        // scope-batch（2026-12-20）：scoped 解析（写审核按解析出的店过滤，跨店 id → 同「申请不存在」）
        $staff = app()->make(MerchantProductRepository::class)
            ->scopedStaffRow((int)$this->request->uid(), (int)$this->request->param('mer_id', 0), false);
        if ((int)$staff['role'] !== 1) throw new ValidateException('仅商户管理员可审核');
        if ((int)$staff['mer_id'] <= 0) throw new ValidateException('未绑定商户');
        return $staff;
    }
}
