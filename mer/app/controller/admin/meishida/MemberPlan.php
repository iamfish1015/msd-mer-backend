<?php
// +----------------------------------------------------------------------
// | 每食达二开：采购会员方案管理（方案 B · 后台配置）
// | 路由前缀：/sys/meishida/member-plan
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\repositories\meishida\MemberPlanRepository;
use app\common\repositories\meishida\OperationLogRepository;
use crmeb\basic\BaseController;
use think\App;

class MemberPlan extends BaseController
{
    protected $repository;

    public function __construct(App $app, MemberPlanRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    /** 方案列表（含停用；筛选：type/status/keyword） */
    public function lst()
    {
        $where = $this->request->params(['type', 'status', 'keyword']);
        $page = (int)$this->request->param('page', 1);
        $limit = (int)$this->request->param('limit', 20);
        return app('json')->success($this->repository->adminList($where, $page, $limit));
    }

    /** 权益勾选目录（buyer/merchant） */
    public function catalog()
    {
        $group = (string)$this->request->param('group', '');
        return app('json')->success($this->repository->benefitCatalog($group !== '' ? $group : null));
    }

    public function save()
    {
        $params = $this->request->params([
            'plan_id', 'plan_code', 'type', 'name', 'price', 'duration_days', 'sort', 'status', 'remark',
        ]);
        $params['benefits'] = $this->request->param('benefits', []);
        $data = $this->repository->save($params);
        $this->oplog('save', (int)$data['plan_id'], (string)$data['name'], $params);
        return app('json')->success($data);
    }

    public function toggle()
    {
        $planId = (int)$this->request->param('plan_id', 0);
        $status = (int)$this->request->param('status', 0);
        $data = $this->repository->toggle($planId, $status);
        $this->oplog('toggle', $planId, $status === 1 ? '上架' : '下架', ['status' => $status]);
        return app('json')->success($data);
    }

    public function remove()
    {
        $planId = (int)$this->request->param('plan_id', 0);
        $data = $this->repository->delete($planId);
        $this->oplog('remove', $planId, '删除会员方案');
        return app('json')->success($data);
    }

    private function oplog(string $action, int $targetId, string $remark = '', $after = null): void
    {
        $admin = $this->request->adminInfo();
        app()->make(OperationLogRepository::class)->record(
            (int)$this->request->adminId(),
            (string)($admin['account'] ?? ''),
            'member_plan',
            $action,
            $targetId,
            $remark,
            $after
        );
    }
}
