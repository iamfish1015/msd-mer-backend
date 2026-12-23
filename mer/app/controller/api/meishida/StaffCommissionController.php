<?php
// +----------------------------------------------------------------------
// | 每食达：商户销售员提成 · C 端（小程序销售员本人）
// | 路由前缀：/api/meishida/staff-commission
// | 权限：销售员只读自己的客户与提成（不可看他人的、不可改提成率）；
// |       商户管理员复用商户端接口（/merchant/staff-commission/*）。
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\MerchantProductRepository;
use app\common\repositories\meishida\MeishidaWithdrawRepository;
use app\common\repositories\meishida\StaffCommissionRepository;
use app\common\repositories\meishida\StaffCustomerRepository;
use app\common\repositories\meishida\StaffWalletRepository;
use crmeb\basic\BaseController;
use think\App;
use think\exception\ValidateException;

class StaffCommissionController extends BaseController
{
    protected $commission;
    protected $customer;
    protected $wallet;

    public function __construct(App $app, StaffCommissionRepository $commission,
                                StaffCustomerRepository $customer, StaffWalletRepository $wallet)
    {
        parent::__construct($app);
        $this->commission = $commission;
        $this->customer = $customer;
        $this->wallet = $wallet;
    }

    /** 当前用户的商户员工身份（0=非员工） */
    private function staff(): array
    {
        // scope-batch（2026-12-20）：scoped 解析替代「猜第一行绑定」。
        // 契约：非商户员工仍返回空身份（看板/钱包按 0 店返回空数据，不触达任何租户数据）；
        //      但真歧义（多店且无法唯一判定）必须原样抛 400 MERCHANT_AMBIGUOUS，绝不静默挑一家。
        $uid = (int)$this->request->uid();
        $merIdHint = (int)$this->request->param('mer_id', 0);
        try {
            return app()->make(MerchantProductRepository::class)->scopedStaffRow($uid, $merIdHint, false);
        } catch (ValidateException $e) {
            if (mb_strpos($e->getMessage(), 'MERCHANT_AMBIGUOUS') !== false) {
                throw $e;
            }
            // 非商户员工（普通买家）访问看板时给空身份，由各接口自行判断是否销售员
            return ['mer_id' => 0, 'role' => 0];
        }
    }

    /** 要求是「本店有有效提成率」的销售员 */
    private function salesman(): array
    {
        $staff = $this->staff();
        $merId = (int)($staff['mer_id'] ?? 0);
        $uid = (int)$this->request->uid();
        if ($merId <= 0) throw new ValidateException('您还不是品牌员工');
        if (!$this->commission->isSalesman($merId, $uid)) {
            throw new ValidateException('您还不是本品牌销售员，请联系品牌管理员设置提成率');
        }
        return ['mer_id' => $merId, 'uid' => $uid] + $staff;
    }

    /** 我的看板：待生效/可提现/已提现/本月/客户数/钱包/提现规则 */
    public function dashboard()
    {
        $staff = $this->staff();
        $merId = (int)($staff['mer_id'] ?? 0);
        $uid = (int)$this->request->uid();
        $data = $this->commission->myDashboard($uid, $merId);
        $data['withdraw'] = app()->make(MeishidaWithdrawRepository::class)->configForUser($uid);
        $data['config'] = [
            'settle_delay_days' => $this->commission->config()['settle_delay_days'],
            'protect_days' => $this->commission->config()['protect_days'],
        ];
        return app('json')->success($data);
    }

    /** 我的客户 */
    public function customers()
    {
        $staff = $this->salesman();
        [$page, $limit] = $this->getPage();
        return app('json')->success($this->customer->myCustomers(
            (int)$staff['mer_id'], (int)$staff['uid'], (int)$page, (int)$limit,
            (string)$this->request->param('keyword', '')
        ));
    }

    /** 我的提成明细（type=pending|available|withdrawn|reversed|all） */
    public function commissions()
    {
        $staff = $this->salesman();
        [$page, $limit] = $this->getPage();
        return app('json')->success($this->commission->myList(
            (int)$staff['uid'], (int)$staff['mer_id'],
            (string)$this->request->param('type', 'all'), (int)$page, (int)$limit
        ));
    }

    /** 我的钱包（独立提成钱包，与平台角色分润/推广奖励分开） */
    public function wallet()
    {
        $staff = $this->staff();
        $uid = (int)$this->request->uid();
        $data = $this->wallet->overview($uid);
        $data['withdraw'] = app()->make(MeishidaWithdrawRepository::class)->configForUser($uid);
        $data['is_salesman'] = (int)($staff['mer_id'] ?? 0) > 0
            && $this->commission->isSalesman((int)$staff['mer_id'], $uid);
        return app('json')->success($data);
    }

    /** 生成我的客户码（扫码把客户归因给我；不影响平台分销归因） */
    public function createCode()
    {
        $staff = $this->salesman();
        $data = $this->request->params(['max_uses', 'start_time', 'end_time']);
        return app('json')->success('客户码已生成', $this->customer->createCode(
            (int)$staff['mer_id'], (int)$staff['uid'], is_array($data) ? $data : []
        ));
    }

    /** 我的客户码列表 */
    public function codes()
    {
        $staff = $this->salesman();
        return app('json')->success($this->customer->listCodes((int)$staff['mer_id'], (int)$staff['uid']));
    }

    /** 停用/启用我的客户码 */
    public function toggleCode()
    {
        $staff = $this->salesman();
        $this->customer->toggleCode(
            (int)$staff['mer_id'],
            (int)$this->request->param('code_id', 0),
            (int)$this->request->param('status', 0),
            (int)$staff['uid']
        );
        return app('json')->success('已更新');
    }

    /** 客户扫码绑定归属（首次归因 + 保护期） */
    public function bind()
    {
        return app('json')->success('绑定成功', $this->customer->bindCustomer(
            (int)$this->request->uid(),
            (string)$this->request->param('code', '')
        ));
    }

    /** 我的提成率（只读；修改只能由商户管理员） */
    public function myRate()
    {
        $staff = $this->staff();
        $merId = (int)($staff['mer_id'] ?? 0);
        $uid = (int)$this->request->uid();
        $rate = $merId > 0 ? $this->commission->rateRow($merId, $uid) : [];
        return app('json')->success([
            'mer_id' => $merId,
            'is_salesman' => $merId > 0 && $this->commission->isSalesman($merId, $uid),
            'ratio' => round((float)($rate['ratio'] ?? 0), 2),
            'status' => (int)($rate['status'] ?? 0),
            'limit' => $merId > 0 ? $this->commission->rateLimit($merId) : [],
        ]);
    }
}
