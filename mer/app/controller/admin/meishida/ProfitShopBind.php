<?php
// +----------------------------------------------------------------------
// | 每食达 分润 v2 · S3 店铺码绑定（平台后台）
// | 路由前缀：/sys/meishida/profit-shop-bind
// | 能力：绑定记录列表 / 强制解绑申请（必填原因）/ 第二人复核 / 追溯审计
// | 红线：双人复核（申请人 ≠ 复核人）；解绑动作写 eb_msd_operation_log；商户端无解绑入口。
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\repositories\meishida\OperationLogRepository;
use app\common\repositories\meishida\ProfitShopBindRepository;
use crmeb\basic\BaseController;
use think\App;
use think\exception\ValidateException;

class ProfitShopBind extends BaseController
{
    protected $repository;

    public function __construct(App $app, ProfitShopBindRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    /** 绑定记录列表（含状态统计） */
    public function lst()
    {
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['state', 'keyword', 'mer_id']);
        return app('json')->success($this->repository->adminList($where, (int)$page, (int)$limit));
    }

    /** 发起强制解绑申请（只申请，不立即解绑） */
    public function applyUnbind()
    {
        $bindId = (int)$this->request->param('bind_id', 0);
        $reason = (string)$this->request->param('reason', '');
        if ($bindId <= 0) return app('json')->fail('缺少绑定记录ID');
        $res = $this->repository->applyUnbind(
            (int)$this->request->adminId(),
            (string)($this->adminAccount()),
            $bindId,
            $reason
        );
        $this->oplog('apply_unbind', $bindId, '申请强制解绑：' . mb_substr(trim($reason), 0, 120), $res);
        return app('json')->success($res, '已提交，待第二人复核');
    }

    /** 第二人复核（1=同意解绑 / 2=驳回） */
    public function reviewUnbind()
    {
        $applyId = (int)$this->request->param('apply_id', 0);
        $status = (int)$this->request->param('status', 0);
        $rejectReason = (string)$this->request->param('reject_reason', '');
        if ($applyId <= 0) return app('json')->fail('缺少解绑申请ID');
        if (!in_array($status, [1, 2], true)) return app('json')->fail('复核结果无效');
        $res = $this->repository->reviewUnbind(
            (int)$this->request->adminId(),
            (string)($this->adminAccount()),
            $applyId,
            $status,
            $rejectReason
        );
        $this->oplog($status === 1 ? 'force_unbind' : 'reject_unbind', (int)($res['bind_id'] ?? 0),
            $status === 1 ? '强制解绑通过（双人复核）' : '强制解绑被驳回：' . mb_substr(trim($rejectReason), 0, 100), $res);
        return app('json')->success($res, $status === 1 ? '已解绑' : '已驳回');
    }

    /** 解绑申请列表（待复核优先） */
    public function applyList()
    {
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['status']);
        return app('json')->success($this->repository->unbindApplyList($where, (int)$page, (int)$limit));
    }

    private function adminAccount(): string
    {
        try {
            $admin = $this->request->adminInfo();
            return (string)(is_array($admin) ? ($admin['account'] ?? '') : ($admin->account ?? ''));
        } catch (\Throwable $e) {
            return '';
        }
    }

    private function oplog(string $action, int $targetId, string $remark = '', $after = null): void
    {
        try {
            app()->make(OperationLogRepository::class)->record(
                (int)$this->request->adminId(),
                $this->adminAccount(),
                'profit_shop_bind',
                $action,
                $targetId,
                $remark,
                $after
            );
        } catch (\Throwable $e) {
        }
    }
}
