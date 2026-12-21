<?php
// +----------------------------------------------------------------------
// | 每食达二开：平台统一审核台（D-543 / J1）
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\repositories\meishida\AdminReviewRepository;
use app\common\repositories\meishida\OperationLogRepository;
use crmeb\basic\BaseController;
use think\App;

class Review extends BaseController
{
    protected $repository;

    public function __construct(App $app, AdminReviewRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function summary()
    {
        return app('json')->success($this->repository->summary());
    }

    public function lst()
    {
        [$page, $limit] = $this->getPage();
        $type = (string)$this->request->param('type', 'apply');
        $where = $this->request->params(['status', 'keyword']);
        $where['page'] = $page;
        $where['limit'] = $limit;
        return app('json')->success($this->repository->lst($type, $where));
    }

    public function audit()
    {
        $type = (string)$this->request->param('type', '');
        $id = (int)$this->request->param('id', 0);
        $action = (string)$this->request->param('action', '');
        $failMsg = (string)$this->request->param('fail_msg', '');
        $data = $this->repository->audit(
            $type,
            $id,
            $action,
            $failMsg,
            (int)$this->request->adminId(),
            (float)$this->request->param('rate', 0)
        );
        $this->oplog($type . '_' . $action, $id, $failMsg, $data);
        return app('json')->success($data, '审核完成');
    }

    public function batch()
    {
        $ids = $this->request->param('ids', []);
        if (is_string($ids)) $ids = explode(',', $ids);
        $type = (string)$this->request->param('type', '');
        $data = $this->repository->batchApprove($type, (array)$ids, (int)$this->request->adminId());
        $this->oplog($type . '_batch', 0, 'ids=' . implode(',', (array)$ids), $data);
        return app('json')->success($data, '批量审核完成');
    }

    public function records()
    {
        [$page, $limit] = $this->getPage();
        return app('json')->success($this->repository->records(
            (string)$this->request->param('type', 'level'),
            ['page' => $page, 'limit' => $limit]
        ));
    }

    /** D-566 归属管理：已绑定买家列表 */
    public function bind()
    {
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['keyword']);
        $where['page'] = $page;
        $where['limit'] = $limit;
        return app('json')->success($this->repository->bindList($where));
    }

    /** D-566 归属管理：可改绑候选 */
    public function bindCandidates()
    {
        return app('json')->success($this->repository->bindCandidates((int)$this->request->param('mer_id', 0)));
    }

    /** D-566 归属管理：改绑（平台兜底） */
    public function bindChange()
    {
        $uid = (int)$this->request->param('uid', 0);
        $reason = (string)$this->request->param('reason', '');
        $data = $this->repository->bindChange(
            $uid,
            (int)$this->request->param('staff_uid', 0),
            (int)$this->request->param('mer_id', 0),
            (int)$this->request->adminId(),
            $reason
        );
        $this->oplog('bind_change', $uid, $reason, $data);
        return app('json')->success('改绑完成', $data);
    }

    /** D-566 归属管理：改绑流水 */
    public function bindLogs()
    {
        [$page, $limit] = $this->getPage();
        return app('json')->success($this->repository->bindLogs(['page' => $page, 'limit' => $limit]));
    }

    private function oplog(string $action, int $targetId, string $remark = '', $after = null): void
    {
        $admin = $this->request->adminInfo();
        app()->make(OperationLogRepository::class)->record(
            (int)$this->request->adminId(),
            (string)($admin['account'] ?? ''),
            'review',
            $action,
            $targetId,
            $remark,
            $after
        );
    }
}
