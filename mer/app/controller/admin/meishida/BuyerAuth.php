<?php
// +----------------------------------------------------------------------
// | 每食达：买家采购资质认证审核（平台后台）
// | 前缀：/sys/meishida/buyer-auth
// | 能力：列表 / 单条审核（通过写 eb_user.customer_type）/ 批量审核 / 人工定档
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\repositories\meishida\BuyerAuthRepository;
use app\common\repositories\meishida\OperationLogRepository;
use crmeb\basic\BaseController;
use think\App;

class BuyerAuth extends BaseController
{
    protected $repository;

    public function __construct(App $app, BuyerAuthRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function lst()
    {
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['status', 'customer_type', 'keyword']);
        return app('json')->success($this->repository->adminList($where, (int)$page, (int)$limit));
    }

    public function audit()
    {
        $id = (int)$this->request->param('id', 0);
        $status = (int)$this->request->param('status', 0);
        $failMsg = (string)$this->request->param('fail_msg', '');
        // W2-2：驳回原因枚举码（不传 → other，兼容老前端自由文本）
        $failCode = (string)$this->request->param('fail_code', '');
        $customerType = (string)$this->request->param('customer_type', '');
        if ($id <= 0) return app('json')->fail('缺少申请ID');
        $res = $this->repository->adminAudit((int)$this->request->adminId(), $id, $status, $failMsg, $customerType, $failCode);
        $this->oplog('audit', $id, $status === 1 ? '买家认证通过' : '买家认证驳回', $res);
        return app('json')->success('审核完成', $res);
    }

    public function batchAudit()
    {
        $ids = $this->request->param('ids', []);
        if (!is_array($ids)) $ids = explode(',', (string)$ids);
        $status = (int)$this->request->param('status', 0);
        $failMsg = (string)$this->request->param('fail_msg', '');
        $failCode = (string)$this->request->param('fail_code', '');
        $res = $this->repository->adminBatchAudit((int)$this->request->adminId(), $ids, $status, $failMsg, $failCode);
        $this->oplog('batch_audit', 0, $status === 1 ? '买家认证批量通过' : '买家认证批量驳回', $res);
        return app('json')->success('批量审核完成', $res);
    }

    public function setType()
    {
        $uid = (int)$this->request->param('uid', 0);
        $customerType = (string)$this->request->param('customer_type', '');
        $res = $this->repository->setCustomerType((int)$this->request->adminId(), $uid, $customerType);
        $this->oplog('set_type', $uid, '人工定档客户类型', $res);
        return app('json')->success('已定档', $res);
    }

    private function oplog(string $action, int $targetId, string $remark = '', $after = null): void
    {
        try {
            $admin = $this->request->adminInfo();
            app()->make(OperationLogRepository::class)->record(
                (int)$this->request->adminId(),
                (string)($admin['account'] ?? ''),
                'buyer_auth',
                $action,
                $targetId,
                $remark,
                $after
            );
        } catch (\Throwable $e) {
        }
    }
}
