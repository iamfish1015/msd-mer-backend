<?php
// +----------------------------------------------------------------------
// | 每食达：天天砍价后台（D-794 / 基准卡 82）
// | 前缀：/admin/meishida/bargain
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\repositories\meishida\MeishidaBargainRepository;
use app\common\repositories\meishida\OperationLogRepository;
use crmeb\basic\BaseController;
use think\App;

class Bargain extends BaseController
{
    protected $repository;

    public function __construct(App $app, MeishidaBargainRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function activityList()
    {
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['keyword', 'status']);
        return app('json')->success($this->repository->adminActivities($where, $page, $limit));
    }

    public function product()
    {
        $id = (int)$this->request->param('product_id', 0);
        if ($id <= 0) return app('json')->fail('请输入商品ID');
        return app('json')->success($this->repository->adminProduct($id));
    }

    public function save()
    {
        $data = $this->request->params([
            'activity_id', 'product_id', 'subsidy_min', 'subsidy_max',
            'quota_total', 'quota_daily', 'budget_total', 'budget_daily',
            'start_time', 'end_time', 'status', 'sort'
        ]);
        $res = $this->repository->adminSave($data);
        $this->oplog('save', (int)$res['activity_id'], '保存天天砍价活动', $data);
        return app('json')->success($res, '保存成功');
    }

    public function toggle()
    {
        $id = (int)$this->request->param('activity_id', 0);
        $status = (int)$this->request->param('status', 0);
        if ($id <= 0) return app('json')->fail('缺少活动ID');
        $this->repository->adminToggle($id, $status);
        $this->oplog('toggle', $id, $status ? '上架' : '下架', ['status' => $status]);
        return app('json')->success('操作成功');
    }

    public function records()
    {
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['status', 'keyword', 'activity_id']);
        return app('json')->success($this->repository->adminRecords($where, $page, $limit));
    }

    public function stats()
    {
        $where = $this->request->params(['activity_id']);
        return app('json')->success($this->repository->adminStats($where));
    }

    public function refund()
    {
        $id = (int)$this->request->param('bargain_id', 0);
        if ($id <= 0) return app('json')->fail('缺少砍价ID');
        $this->repository->adminRefund($id);
        $this->oplog('refund', $id, '砍价单标记退款', []);
        return app('json')->success('已标记退款');
    }

    private function oplog(string $action, int $targetId, string $remark = '', $after = null): void
    {
        try {
            $admin = $this->request->adminInfo();
            app()->make(OperationLogRepository::class)->record(
                (int)$this->request->adminId(),
                (string)($admin['account'] ?? ''),
                'bargain',
                $action,
                $targetId,
                $remark,
                $after
            );
        } catch (\Throwable $e) {
        }
    }
}
