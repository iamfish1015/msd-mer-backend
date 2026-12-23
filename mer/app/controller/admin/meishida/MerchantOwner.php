<?php
// +----------------------------------------------------------------------
// | 每食达 P0-2：商户归属（平台后台）
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use think\App;
use crmeb\basic\BaseController;
use app\common\repositories\meishida\MerchantOwnerRepository;
use app\common\repositories\meishida\ServiceProviderRepository;
use app\common\repositories\meishida\OperationLogRepository;
use app\common\services\meishida\OwnershipAdminService;

class MerchantOwner extends BaseController
{
    protected $repository;

    public function __construct(App $app, MerchantOwnerRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    /** 当前管理员最小上下文（仅 admin_id/account/is_agent；不取手机号等 PII） */
    private function adminContext(): array
    {
        $adminId = (int)$this->request->adminId();
        $account = '';
        try {
            $info = $this->request->adminInfo();
            if (is_object($info)) {
                $account = (string)($info->account ?? '');
            } elseif (is_array($info)) {
                $account = (string)($info['account'] ?? '');
            }
        } catch (\Throwable $e) {
        }
        return ['admin_id' => $adminId, 'account' => $account];
    }

    public function lst()
    {
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['mer_id', 'owner_type', 'owner_uid', 'status']);
        return app('json')->success($this->repository->lst($where, (int)$page, (int)$limit));
    }

    public function detail($merId)
    {
        return app('json')->success($this->repository->detail((int)$merId));
    }

    public function save()
    {
        $data = $this->request->params([
            'mer_id', 'owner_type', 'owner_uid', 'acquired_by_promoter_uid',
            'source', 'effective_from', 'remark', 'transfer_reason'
        ]);
        // P0：保存校验统一走 OwnershipAdminService（OwnerQualificationService + 转移原因 + 留痕）。
        // source 由服务端判定（新增=管理员写入；替换生效归属=归属转移），忽略前端传值。
        $res = app()->make(OwnershipAdminService::class)->saveMerchantOwner($data, $this->adminContext());
        if (!empty($res['transferred'])) {
            $msg = '归属已转移';
        } elseif (!empty($res['updated'])) {
            $msg = '归属已更新';
        } else {
            $msg = '归属已保存';
        }
        return app('json')->success($msg, $res);
    }

    public function remove($id)
    {
        $reason = (string)$this->request->param('reason', '');
        $res = app()->make(OwnershipAdminService::class)->removeMerchantOwner((int)$id, $this->adminContext(), $reason);
        return app('json')->success(!empty($res['already_stopped']) ? '该归属已停用' : '已停用归属', $res);
    }

    /**
     * 角色9 P1-2：服务商拓展商户申请列表（后台「商户归属」页）
     * GET /sys/meishida/merchant-owner/provider-applies?status=0|2|3|-1&keyword=
     */
    public function providerApplies()
    {
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['status', 'keyword']);
        $repo = app()->make(ServiceProviderRepository::class);
        return app('json')->success($repo->merchantApplyAdminList($where, (int)$page, (int)$limit));
    }

    /** 角色9 P1-2：审核服务商拓展申请（2 通过→写归属 / 3 驳回，驳回原因必填） */
    public function providerApplyAudit()
    {
        $applyId = (int)$this->request->param('apply_id', 0);
        $status = (int)$this->request->param('status', 0);
        $remark = (string)$this->request->param('remark', '');
        $repo = app()->make(ServiceProviderRepository::class);
        $result = $repo->merchantApplyAudit($applyId, $status, (int)$this->request->adminId(), $remark);
        $admin = $this->request->adminInfo();
        app()->make(OperationLogRepository::class)->record(
            (int)$this->request->adminId(),
            (string)($admin['account'] ?? ''),
            'merchant_owner',
            'service_provider_apply_audit',
            $applyId,
            ($status === 2 ? '通过' : '驳回') . '服务商拓展申请 ' . $remark,
            $result
        );
        return app('json')->success($result, $status === 2 ? '已通过并写入品牌归属' : '已驳回');
    }
}
