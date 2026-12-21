<?php
// +----------------------------------------------------------------------
// | 每食达：达人广场后台控制器（刀1 认证审核）
// | 前缀：/sys/meishida/star
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\repositories\meishida\MeishidaStarRepository;
use app\common\repositories\meishida\OperationLogRepository;
use crmeb\basic\BaseController;
use think\App;

class Star extends BaseController
{
    protected $repository;

    public function __construct(App $app, MeishidaStarRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function lst()
    {
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['status', 'keyword']);
        return app('json')->success($this->repository->adminList($where, (int)$page, (int)$limit));
    }

    public function audit()
    {
        $id = (int)$this->request->param('id', 0);
        $status = (int)$this->request->param('status', 0);
        $remark = (string)$this->request->param('remark', '');
        if ($id <= 0) return app('json')->fail('缺少申请ID');
        $data = $this->repository->audit($id, $status, $remark, (int)$this->request->adminId());
        $this->oplog('audit', $id, ($status === 1 ? '达人认证通过' : ($status === 2 ? '达人认证驳回' : '达人停用')) . ($remark !== '' ? '：' . $remark : ''), $data);
        return app('json')->success($data, '审核完成');
    }

    private function oplog(string $action, int $targetId, string $remark = '', $after = null): void
    {
        $admin = $this->request->adminInfo();
        app()->make(OperationLogRepository::class)->record(
            (int)$this->request->adminId(),
            (string)($admin['account'] ?? ''),
            'star',
            $action,
            $targetId,
            $remark,
            $after
        );
    }
}
