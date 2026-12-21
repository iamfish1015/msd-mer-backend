<?php
// +----------------------------------------------------------------------
// | 每食达：推广奖励风控台（D-578）
// | 路由：/sys/meishida/promoter-review/*
// | 鉴权：后台管理员（AdminToken + AdminAuth），不走 C 端 reviewer 白名单
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\repositories\meishida\OperationLogRepository;
use app\common\repositories\meishida\PromoterReviewRepository;
use crmeb\basic\BaseController;
use think\App;

class PromoterReview extends BaseController
{
    protected $repository;

    public function __construct(App $app, PromoterReviewRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    /** 奖励队列：status=-1 全部，0 待结算，2 冻结 */
    public function lst()
    {
        [$page, $limit] = $this->getPage();
        $params = $this->request->params(['status', 'keyword']);
        $params['page'] = $page;
        $params['limit'] = $limit;
        return app('json')->success($this->repository->rewards(0, $params, false));
    }

    /** 审核：pass 待结算→可用 / freeze 冻结 / restore 解冻 */
    public function audit()
    {
        $id = (int)$this->request->param('id', 0);
        $action = (string)$this->request->param('action', '');
        $reason = (string)$this->request->param('reason', '');
        $data = $this->repository->audit(0, $id, $action, $reason, false);
        $this->oplog('audit', $id, $action . ($reason !== '' ? '：' . $reason : ''), ['status' => $data['status'] ?? null]);
        return app('json')->success($data, '审核完成');
    }

    /** 拉黑推广员：同时冻结其待结算/可用奖励 */
    public function blacklistAdd()
    {
        $uid = (string)$this->request->param('uid', '');
        $reason = (string)$this->request->param('reason', '');
        $data = $this->repository->blacklistAdd(0, 1, $uid, $reason, false);
        $this->oplog('blacklist', (int)$uid, $reason, $data);
        return app('json')->success($data, '已拉黑');
    }

    /** 推广员列表（A3）：status=-1 全部 / 0 已停用 / 1 正常 */
    public function promoters()
    {
        [$page, $limit] = $this->getPage();
        $params = $this->request->params(['status', 'keyword']);
        $params['page'] = $page;
        $params['limit'] = $limit;
        return app('json')->success($this->repository->promoters($params));
    }

    /** 停用 / 启用推广员（A3）：status 0 停用（必填原因） / 1 启用 */
    public function setStatus()
    {
        $uid = (int)$this->request->param('uid', 0);
        // P1 修复：不得缺省为「启用」，必须显式传 0/1（防止漏参静默复活）
        $raw = $this->request->param('status', null);
        if ($raw === null || $raw === '') throw new \think\exception\ValidateException('缺少状态参数');
        $status = (int)$raw;
        $reason = (string)$this->request->param('reason', '');
        $data = $this->repository->setPromoterStatus($uid, $status, $reason);
        $this->oplog($status === 1 ? 'promoter_enable' : 'promoter_disable', $uid, $reason, $data);
        return app('json')->success($data, $status === 1 ? '已启用' : '已停用');
    }

    /**
     * 统一处置（Q9）：disable / enable / blacklist / unblacklist
     * disable 可选 freeze=1 同时冻结奖励；unblacklist 可选 restore=1 同时批量解冻（角色5 P1-3 资金闭环）
     */
    public function dispose()
    {
        $uid = (int)$this->request->param('uid', 0);
        $action = (string)$this->request->param('action', '');
        $reason = (string)$this->request->param('reason', '');
        $freeze = (int)$this->request->param('freeze', 0) === 1;
        $restore = (int)$this->request->param('restore', 0) === 1;
        $data = $this->repository->dispose($uid, $action, $reason, $freeze, $restore);
        $this->oplog('promoter_dispose_' . $action, $uid, $reason, $data);
        return app('json')->success($data, '处置完成');
    }

    /**
     * 一键解冻某推广员全部冻结奖励（角色5 P1-3：解除拉黑后资金闭环）
     * POST /sys/meishida/promoter-review/restore  { uid, reason }
     */
    public function restoreFrozen()
    {
        $uid = (int)$this->request->param('uid', 0);
        $reason = (string)$this->request->param('reason', '');
        $data = $this->repository->restoreFrozen($uid, $reason);
        $this->oplog('promoter_restore_frozen', $uid, $reason, $data);
        return app('json')->success($data, '已批量解冻 ' . (int)$data['restored'] . ' 笔');
    }

    /** 推广员申请列表：audit_status=-1 全部 / 0 待审核 / 1 已通过 / 2 已驳回 */
    public function applyLst()
    {
        [$page, $limit] = $this->getPage();
        $params = $this->request->params(['audit_status', 'keyword']);
        $params['page'] = $page;
        $params['limit'] = $limit;
        return app('json')->success($this->repository->applies($params));
    }

    /** 推广员申请审核：pass 通过并开通 / reject 驳回（必填原因） */
    public function applyAudit()
    {
        $uid = (int)$this->request->param('uid', 0);
        $action = (string)$this->request->param('action', '');
        $reason = (string)$this->request->param('reason', '');
        $data = $this->repository->auditApply($uid, $action, $reason, (int)$this->request->adminId());
        $this->oplog('promoter_apply_' . $action, $uid, $reason, $data);
        return app('json')->success($data, $action === 'pass' ? '已通过，推广资格已开通' : '已驳回');
    }

    private function oplog(string $action, int $targetId, string $remark = '', $after = null): void
    {
        $admin = $this->request->adminInfo();
        app()->make(OperationLogRepository::class)->record(
            (int)$this->request->adminId(),
            (string)($admin['account'] ?? ''),
            'promoter',
            $action,
            $targetId,
            $remark,
            $after
        );
    }
}
