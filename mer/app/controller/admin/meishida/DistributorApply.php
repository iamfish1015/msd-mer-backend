<?php
// +----------------------------------------------------------------------
// | 每食达：分销员双通道申请后台
// | 前缀：/admin/meishida/distributor-apply
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\repositories\meishida\DistributorApplyRepository;
use app\common\repositories\meishida\OperationLogRepository;
use crmeb\basic\BaseController;
use think\App;

class DistributorApply extends BaseController
{
    protected $repository;

    public function __construct(App $app, DistributorApplyRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function lst()
    {
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['apply_type', 'status']);
        return app('json')->success($this->repository->adminList($where, (int)$page, (int)$limit));
    }

    public function audit()
    {
        $id = (int)$this->request->param('id', 0);
        $status = (int)$this->request->param('status', 0);
        $failMsg = (string)$this->request->param('fail_msg', '');
        if ($id <= 0) return app('json')->fail('缺少申请ID');
        $this->repository->adminAudit((int)$this->request->adminId(), $id, $status, $failMsg);
        $this->oplog('audit', $id, $status === 1 ? '分销员申请通过' : '分销员申请驳回', ['status' => $status, 'fail_msg' => $failMsg]);
        return app('json')->success('审核完成');
    }

    private function oplog(string $action, int $targetId, string $remark = '', $after = null): void
    {
        try {
            $admin = $this->request->adminInfo();
            app()->make(OperationLogRepository::class)->record(
                (int)$this->request->adminId(),
                (string)($admin['account'] ?? ''),
                'distributor_apply',
                $action,
                $targetId,
                $remark,
                $after
            );
        } catch (\Throwable $e) {
        }
    }
}
