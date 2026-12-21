<?php
// +----------------------------------------------------------------------
// | 每食达二开：G6 商户邀请码管理（小程序买家 token + 商户员工绑定）
// | 路由：/api/meishida/merchant/invite/*
// | D-566：业务员（role=2）只读 + 自建码，不能代他人建码 / 不能操作他人码
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\MeishidaInviteRepository;
use app\common\repositories\meishida\MerchantProductRepository;
use crmeb\basic\BaseController;
use think\App;

class MerchantInviteController extends BaseController
{
    protected $repository;

    public function __construct(App $app, MeishidaInviteRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    private function staff($need = false): array
    {
        // scope-batch（2026-12-20）：scoped 解析（读/写同一口径），不再猜第一行绑定
        return app()->make(MerchantProductRepository::class)
            ->scopedStaffRow((int)$this->request->uid(), (int)$this->request->param('mer_id', 0), $need);
    }

    public function lst()
    {
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['staff_uid', 'status', 'keyword', 'create_type']);
        $staff = $this->staff();
        $where['mer_id'] = (int)$staff['mer_id'];
        if ((int)$staff['role'] !== 1) $where['staff_uid'] = (int)$this->request->uid();
        if (empty($where['create_type'])) $where['create_type'] = 'merchant';
        return app('json')->success($this->repository->listCodes($where, $page, $limit));
    }

    public function save()
    {
        $staff = $this->staff('invite_write');
        $data = $this->request->params(['code', 'staff_uid', 'max_uses', 'start_time', 'end_time']);
        if ((int)$staff['role'] === 1) {
            $targetUid = (int)($data['staff_uid'] ?? 0) ?: (int)$this->request->uid();
        } else {
            $targetUid = (int)$this->request->uid();
        }
        $ret = $this->repository->createCode($targetUid, (int)$staff['mer_id'], $data, 'merchant');
        return app('json')->success($ret, '邀请码已创建');
    }

    public function toggle()
    {
        $staff = $this->staff('invite_write');
        $codeId = (int)$this->request->param('code_id');
        $status = (int)$this->request->param('status');
        $scopeUid = (int)$staff['role'] === 1 ? 0 : (int)$this->request->uid();
        $this->repository->toggleCode($codeId, $status, (int)$staff['mer_id'], $scopeUid);
        return app('json')->success('操作成功');
    }

    /** 重新获取分销码二维码：启用且未过期才允许下载 */
    public function codeImage()
    {
        $staff = $this->staff();
        $codeId = (int)$this->request->param('code_id', 0);
        if ($codeId <= 0) throw new \think\exception\ValidateException('请选择邀请码');
        $merId = (int)$staff['role'] === 1 ? (int)$staff['mer_id'] : 0;
        return app('json')->success($this->repository->codeImage(
            $codeId,
            (int)$this->request->uid(),
            ['merchant'],
            $merId
        ));
    }

    public function records()
    {
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['staff_uid', 'reward_status']);
        $staff = $this->staff();
        $where['mer_id'] = (int)$staff['mer_id'];
        if ((int)$staff['role'] !== 1) $where['staff_uid'] = (int)$this->request->uid();
        return app('json')->success($this->repository->records($where, $page, $limit));
    }
}
