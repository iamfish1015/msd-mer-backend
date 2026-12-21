<?php
// +----------------------------------------------------------------------
// | 每食达二开：区域合伙人 PC 管理（D-788）
// | 2026-12-12 角色8修复：账单含逐单明细（单笔封顶/承担方）；新增帮录商户复核
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\repositories\meishida\OperationLogRepository;
use app\common\repositories\meishida\RegionPartnerRepository;
use crmeb\basic\BaseController;
use think\App;

class RegionPartner extends BaseController
{
    protected $repository;

    public function __construct(App $app, RegionPartnerRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function lst()
    {
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['level', 'keyword']);
        $where['page'] = $page;
        $where['limit'] = $limit;
        return app('json')->success($this->repository->lst($where));
    }

    public function team()
    {
        $partnerId = (int)$this->request->param('partnerId', 0);
        return app('json')->success($this->repository->team($partnerId));
    }

    public function save()
    {
        $data = $this->request->params(['uid', 'phone', 'level', 'region_name', 'city_names', 'rate']);
        $result = $this->repository->assign($data, (int)$this->request->adminId());
        $this->oplog('save', (int)$result['partner_id'], (string)($data['region_name'] ?? ''), $data);
        return app('json')->success($result, '合伙人已保存');
    }

    public function remove()
    {
        $partnerId = (int)$this->request->param('partner_id', 0);
        $this->repository->remove($partnerId, (int)$this->request->adminId());
        $this->oplog('remove', $partnerId, '停用合伙人');
        return app('json')->success('已停用');
    }

    public function bills()
    {
        $partnerId = (int)$this->request->param('partner_id', 0);
        // 后台返回完整逐单明细（C 端只回预览）
        return app('json')->success($this->repository->bills($partnerId, true));
    }

    /** 平台：区域合伙人帮录商户列表（初审已提交，待平台复核） */
    public function merchantApplies()
    {
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['status', 'level', 'keyword']);
        return app('json')->success($this->repository->merchantApplyAdminList($where, (int)$page, (int)$limit));
    }

    /** 平台：复核帮录商户（2 通过 / 3 驳回，驳回原因必填） */
    public function merchantApplyAudit()
    {
        $id = (int)$this->request->param('id', 0);
        $status = (int)$this->request->param('status', 0);
        $remark = (string)$this->request->param('remark', '');
        $result = $this->repository->merchantApplyAudit($id, $status, (int)$this->request->adminId(), $remark);
        $this->oplog('merchant_apply_audit', $id, ($status === 2 ? '通过' : '驳回') . '帮录商户 ' . $remark, ['status' => $status]);
        return app('json')->success($result, '已处理');
    }

    public function payouts()
    {
        $partnerId = (int)$this->request->param('partner_id', 0);
        return app('json')->success($this->repository->payouts($partnerId));
    }

    public function billGenerate()
    {
        $partnerId = (int)$this->request->param('partner_id', 0);
        $month = (string)$this->request->param('month', '');
        $result = $this->repository->generateBill($partnerId, $month, 0, true);
        $this->oplog('bill_generate', $partnerId, '生成账单 ' . $month);
        return app('json')->success($result, '对账单已生成');
    }

    /**
     * 批量生成某月全部生效合伙人的对账单（角色8 P1-4：替代停用的 msd:region-bill cron）
     * POST /sys/meishida/region-partner/bill/generate-batch  { month? }  空=上月
     */
    public function billGenerateBatch()
    {
        $month = trim((string)$this->request->param('month', ''));
        $result = $this->repository->generateBillsForMonth($month);
        $this->oplog('bill_generate_batch', 0,
            '批量生成账单 ' . $result['month'] . '（生成' . $result['generated'] . '/跳过' . $result['skipped'] . '/失败' . $result['failed'] . '）',
            $result);
        $msg = '批量生成完成：生成 ' . $result['generated'] . ' 条，跳过 ' . $result['skipped']
            . ' 条，失败 ' . $result['failed'] . ' 条';
        return app('json')->success($result, $msg);
    }

    public function billPay()
    {
        $billId = (int)$this->request->param('bill_id', 0);
        $data = $this->request->params(['channel', 'transaction_no', 'remark']);
        $result = $this->repository->payBill($billId, $data, (int)$this->request->adminId());
        $this->oplog('bill_pay', $billId, '登记打款 ' . ($data['channel'] ?? ''), $data);
        return app('json')->success($result, '已登记打款');
    }

    private function oplog(string $action, int $targetId, string $remark = '', $after = null): void
    {
        $admin = $this->request->adminInfo();
        app()->make(OperationLogRepository::class)->record(
            (int)$this->request->adminId(),
            (string)($admin['account'] ?? ''),
            'region_partner',
            $action,
            $targetId,
            $remark,
            $after
        );
    }
}
