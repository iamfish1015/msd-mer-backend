<?php
// +----------------------------------------------------------------------
// | 每食达：达人广场 · 后台（招募审核 + 成交结算）
// | 前缀：/sys/meishida/star-recruit
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\repositories\meishida\MeishidaStarRecruitRepository;
use app\common\repositories\meishida\OperationLogRepository;
use crmeb\basic\BaseController;
use think\App;

class StarRecruit extends BaseController
{
    protected $repository;

    public function __construct(App $app, MeishidaStarRecruitRepository $repository)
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
        if ($id <= 0) return app('json')->fail('缺少招募ID');
        $data = $this->repository->audit($id, $status, $remark);
        $this->oplog('audit', $id, ($status === 1 ? '招募审核通过' : '招募关闭/驳回') . ($remark !== '' ? '：' . $remark : ''), $data);
        return app('json')->success($data, '审核完成');
    }

    public function dealLst()
    {
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['status']);
        return app('json')->success($this->repository->adminDeals($where, (int)$page, (int)$limit));
    }

    public function dealConfirm()
    {
        $id = (int)$this->request->param('id', 0);
        if ($id <= 0) return app('json')->fail('缺少成交ID');
        $data = $this->repository->confirmDeal($id, (int)$this->request->adminId());
        $this->oplog('deal_confirm', $id, '达人成交确认入账', $data);
        return app('json')->success($data, '已确认入账');
    }

    public function dealReverse()
    {
        $id = (int)$this->request->param('id', 0);
        $remark = (string)$this->request->param('remark', '');
        if ($id <= 0) return app('json')->fail('缺少成交ID');
        if ($remark === '') return app('json')->fail('冲回必须填写原因');
        $data = $this->repository->reverseDeal($id, (int)$this->request->adminId(), $remark);
        $this->oplog('deal_reverse', $id, '达人成交冲回：' . $remark, $data);
        return app('json')->success($data, '已冲回');
    }

    private function oplog(string $action, int $targetId, string $remark = '', $after = null): void
    {
        $admin = $this->request->adminInfo();
        app()->make(OperationLogRepository::class)->record(
            (int)$this->request->adminId(),
            (string)($admin['account'] ?? ''),
            'star_recruit',
            $action,
            $targetId,
            $remark,
            $after
        );
    }
}
