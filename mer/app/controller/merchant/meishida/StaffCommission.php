<?php
// +----------------------------------------------------------------------
// | 每食达：商户销售员提成 · 商户 PC 后台
// | 路由前缀：/merchant/meishida/staff-commission
// | 权限：仅商户主账号（level=0）；子账号只读由前端控制，写接口在此拦截。
// +----------------------------------------------------------------------

namespace app\controller\merchant\meishida;

use app\common\repositories\meishida\StaffCommissionRepository;
use app\common\repositories\meishida\StaffCustomerRepository;
use crmeb\basic\BaseController;
use think\App;
use think\exception\ValidateException;

class StaffCommission extends BaseController
{
    protected $commission;
    protected $customer;

    public function __construct(App $app, StaffCommissionRepository $commission, StaffCustomerRepository $customer)
    {
        parent::__construct($app);
        $this->commission = $commission;
        $this->customer = $customer;
    }

    private function admin(): void
    {
        $admin = $this->request->adminInfo();
        if ((int)($admin['level'] ?? 0) !== 0) {
            throw new ValidateException('仅商户管理员可管理销售员提成');
        }
    }

    public function overview()
    {
        return app('json')->success($this->commission->merOverview((int)$this->request->merId()));
    }

    public function limits()
    {
        return app('json')->success($this->commission->rateLimit((int)$this->request->merId()));
    }

    public function ledger()
    {
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['staff_uid', 'status', 'audit_status', 'order_id', 'keyword', 'start_time', 'end_time']);
        return app('json')->success($this->commission->merList(
            (int)$this->request->merId(), $where, (int)$page, (int)$limit
        ));
    }

    public function customers()
    {
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['staff_uid', 'status', 'keyword']);
        return app('json')->success($this->customer->merCustomers(
            (int)$this->request->merId(), $where, (int)$page, (int)$limit
        ));
    }

    public function assign()
    {
        $this->admin();
        return app('json')->success('已指派', $this->customer->assignCustomer(
            (int)$this->request->merId(),
            (int)$this->request->param('uid', 0),
            (int)$this->request->param('staff_uid', 0),
            (int)$this->request->adminId(),
            (string)$this->request->param('reason', '')
        ));
    }

    public function releaseStaff()
    {
        $this->admin();
        $staffUid = (int)$this->request->param('staff_uid', 0);
        if ($staffUid <= 0) throw new ValidateException('请选择销售员');
        $customers = $this->customer->releaseByStaff((int)$this->request->merId(), $staffUid, (int)$this->request->adminId());
        $voided = $this->commission->voidPendingByStaff((int)$this->request->merId(), $staffUid);
        return app('json')->success('已移交客户 ' . $customers . ' 个，停发未生效提成 ' . $voided . ' 笔');
    }
}
