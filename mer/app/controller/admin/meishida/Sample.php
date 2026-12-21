<?php
// +----------------------------------------------------------------------
// | 每食达：0 元拿样平台审核（G4 / D-510）
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\repositories\meishida\MeishidaSampleRepository;
use app\common\repositories\meishida\OperationLogRepository;
use crmeb\basic\BaseController;
use think\App;

class Sample extends BaseController
{
    protected $repository;

    public function __construct(App $app, MeishidaSampleRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function lst()
    {
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['mer_id', 'status', 'audit_status']);
        return app('json')->success($this->repository->adminList($where, $page, $limit));
    }

    public function detail($id)
    {
        return app('json')->success($this->repository->activityDetail((int)$id));
    }

    public function audit()
    {
        $id = (int)$this->request->param('sample_activity_id');
        $status = (int)$this->request->param('status');
        $remark = trim((string)$this->request->param('remark', ''));
        if ($status === -1 && $remark === '') {
            return app('json')->fail('拒绝时必须填写原因');
        }
        $this->repository->audit($id, $status, $remark, (int)$this->request->adminId());
        $this->oplog('audit', $id, ($status === 1 ? '通过' : '拒绝') . ($remark !== '' ? '：' . $remark : ''), ['status' => $status]);
        return app('json')->success('审核完成');
    }

    public function toggle()
    {
        $id = (int)$this->request->param('sample_activity_id');
        $status = (int)$this->request->param('status');
        $this->repository->toggle($id, $status, 0, (int)$this->request->adminId());
        $this->oplog('toggle', $id, $status === 1 ? '上架' : '下架', ['status' => $status]);
        return app('json')->success('操作成功');
    }

    public function records()
    {
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['mer_id', 'activity_id', 'uid', 'abuse_status']);
        return app('json')->success($this->repository->records($where, $page, $limit));
    }

    public function abuse()
    {
        $recordId = (int)$this->request->param('sample_record_id');
        $remark = trim((string)$this->request->param('remark', ''));
        if ($remark === '') return app('json')->fail('请填写异常原因');
        $data = $this->repository->abuse($recordId, $remark, (int)$this->request->adminId());
        $this->oplog('abuse', $recordId, $remark, $data);
        return app('json')->success($data, '已标记异常并触发等级评审');
    }

    private function oplog(string $action, int $targetId, string $remark = '', $after = null): void
    {
        $admin = $this->request->adminInfo();
        app()->make(OperationLogRepository::class)->record(
            (int)$this->request->adminId(),
            (string)($admin['account'] ?? ''),
            'sample',
            $action,
            $targetId,
            $remark,
            $after
        );
    }
}
