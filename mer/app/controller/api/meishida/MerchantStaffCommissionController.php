<?php
// +----------------------------------------------------------------------
// | 每食达：商户销售员提成 · 商户管理员（小程序商户端）
// | 路由前缀：/api/meishida/merchant/staff-commission
// | 权限：仅 role=1 商户管理员；提成率设置复用现有 staff-profit/save（已加上限/互斥校验）。
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\MerchantProductRepository;
use app\common\repositories\meishida\StaffCommissionRepository;
use app\common\repositories\meishida\StaffCustomerRepository;
use crmeb\basic\BaseController;
use think\App;
use think\exception\ValidateException;

class MerchantStaffCommissionController extends BaseController
{
    protected $commission;
    protected $customer;

    public function __construct(App $app, StaffCommissionRepository $commission, StaffCustomerRepository $customer)
    {
        parent::__construct($app);
        $this->commission = $commission;
        $this->customer = $customer;
    }

    private function admin(): array
    {
        // scope-batch（2026-12-20）：scoped 解析，多店账号不再串店
        $staff = app()->make(MerchantProductRepository::class)
            ->scopedStaffRow((int)$this->request->uid(), (int)$this->request->param('mer_id', 0), false);
        if ((int)($staff['mer_id'] ?? 0) <= 0) throw new ValidateException('您不是商户员工');
        if ((int)($staff['role'] ?? 0) !== 1) throw new ValidateException('仅商户管理员可管理销售员提成');
        return $staff;
    }

    /** 本店销售员提成总览（留存率/上限/已分配/各销售员汇总） */
    public function overview()
    {
        $staff = $this->admin();
        return app('json')->success($this->commission->merOverview((int)$staff['mer_id']));
    }

    /** 提成率上限（给设置页提示：本店留存 X%，销售员提成合计上限 Y%，已分配 Z%） */
    public function limits()
    {
        $staff = $this->admin();
        return app('json')->success($this->commission->rateLimit((int)$staff['mer_id']));
    }

    /** 本店提成台账 */
    public function ledger()
    {
        $staff = $this->admin();
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['staff_uid', 'status', 'audit_status', 'order_id', 'keyword', 'start_time', 'end_time']);
        return app('json')->success($this->commission->merList((int)$staff['mer_id'], $where, (int)$page, (int)$limit));
    }

    /** 本店客户归属列表 */
    public function customers()
    {
        $staff = $this->admin();
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['staff_uid', 'status', 'keyword']);
        return app('json')->success($this->customer->merCustomers((int)$staff['mer_id'], $where, (int)$page, (int)$limit));
    }

    /** 指派/改绑客户归属（商户管理员，写流水） */
    public function assign()
    {
        $staff = $this->admin();
        return app('json')->success('已指派', $this->customer->assignCustomer(
            (int)$staff['mer_id'],
            (int)$this->request->param('uid', 0),
            (int)$this->request->param('staff_uid', 0),
            (int)$this->request->uid(),
            (string)$this->request->param('reason', '')
        ));
    }

    /** 销售员离职处置：客户待移交 + 未生效提成停发 */
    public function releaseStaff()
    {
        $staff = $this->admin();
        $staffUid = (int)$this->request->param('staff_uid', 0);
        if ($staffUid <= 0) throw new ValidateException('请选择销售员');
        $customers = $this->customer->releaseByStaff((int)$staff['mer_id'], $staffUid, (int)$this->request->uid());
        $voided = $this->commission->voidPendingByStaff((int)$staff['mer_id'], $staffUid);
        return app('json')->success('已移交客户 ' . $customers . ' 个，停发未生效提成 ' . $voided . ' 笔');
    }
}
