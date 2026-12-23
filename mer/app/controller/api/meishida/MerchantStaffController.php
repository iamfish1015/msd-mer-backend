<?php
// +----------------------------------------------------------------------
// | 每食达二开：D-566 商户员工管理（小程序买家 token + 商户员工绑定）
// | 路由：/api/meishida/merchant/staff/*
// | 权限：列表/添加/移除/员工码 仅商户管理员（role=1）；绑定员工码登录即可
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\MeishidaInviteRepository;
use app\common\repositories\meishida\MerchantProductRepository;
use app\common\repositories\meishida\MerchantStaffPermRepository;
use app\common\services\meishida\MerchantPermService;
use crmeb\basic\BaseController;
use think\App;
use think\exception\ValidateException;

class MerchantStaffController extends BaseController
{
    protected $repository;

    public function __construct(App $app, MeishidaInviteRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    /**
     * V5.1 P0：写操作闸门由「role===1」升级为权限码 staff.perm.edit（红线 → 实际仍只有店主能过）
     * 店主 role=1 → canWithRow 恒 true（行为不变）；员工 → 红线码恒 false（行为不变，更严）。
     */
    private function admin(): array
    {
        $uid = (int)$this->request->uid();
        // F-2（2026-12-20）：按 scoped 解析当前商户（显式 mer_id > 唯一绑定 > 唯一店主店 > 400 歧义），不再 staff($uid,0) 猜店
        $staff = app()->make(MerchantProductRepository::class)
            ->scopedStaffRow($uid, (int)$this->request->param('mer_id', 0));
        /** @var MerchantPermService $svc */
        $svc = app()->make(MerchantPermService::class);
        if (!$svc->canWithRow($staff, 'staff.perm.edit')) {
            throw new ValidateException('仅品牌管理员可管理员工');
        }
        return $staff;
    }

    /** V5.1 P0：读列表闸门 staff.view（店主天然通过） */
    private function viewer(): array
    {
        $uid = (int)$this->request->uid();
        // F-2：员工列表必须按当前商户读，原来多店账号会读到别家店员工行
        $staff = app()->make(MerchantProductRepository::class)
            ->scopedStaffRow($uid, (int)$this->request->param('mer_id', 0));
        /** @var MerchantPermService $svc */
        $svc = app()->make(MerchantPermService::class);
        if (!$svc->canWithRow($staff, 'staff.view')) {
            throw new ValidateException($svc->denyMessage('staff.view'));
        }
        return $staff;
    }

    /** 员工列表 */
    public function lst()
    {
        [$page, $limit] = $this->getPage();
        $staff = $this->viewer();
        $where = $this->request->params(['role', 'keyword']);
        $base = $this->repository->listStaff((int)$staff['mer_id'], $where, $page, $limit);
        // V5.1 P0：每行补 role_key / role_name / perms / is_owner / editable / perm_update_time
        $data = app()->make(MerchantStaffPermRepository::class)
            ->enrichStaffList(is_array($base) ? $base : ['count' => 0, 'list' => []], (int)$staff['mer_id']);
        return app('json')->success($data);
    }

    /**
     * 手机号添加员工
     * V5.1 P0：入参新增 role_key（模板预填）/ perms（码集微调）；
     *   不传 perms 且不传 role_key → 默认 ["product.view","product.edit"]（老板拍板）；
     *   传了 role_key → 按模板预填；红线码一律净化丢弃。
     */
    public function add()
    {
        $staff = $this->admin();
        $phone = trim((string)$this->request->param('phone', ''));
        // D-778 分组：operation/sales/service/finance/general
        $group = (string)$this->request->param('group_type', 'general');
        $roleKey = (string)$this->request->param('role_key', '');
        $perms = $this->request->param('perms', null);
        $ret = $this->repository->addStaffByPhone((int)$staff['mer_id'], $phone, (int)$this->request->uid(), $group);

        $uid = (int)($ret['uid'] ?? 0);
        if ($uid <= 0) {
            // addStaffByPhone 返回结构不含 uid 时按手机号回查
            $uid = (int)(\think\facade\Db::name('user')->where('phone', $phone)->value('uid') ?? 0);
        }
        if ($uid > 0) {
            $permRepo = app()->make(MerchantStaffPermRepository::class);
            $initPerms = is_array($perms) ? $perms : ($roleKey !== '' ? [] : MerchantPermService::DEFAULT_STAFF_PERMS);
            $saved = $permRepo->initNewStaffPerms((int)$staff['mer_id'], $uid, (int)$this->request->uid(), $initPerms, $roleKey);
            $ret['uid'] = $uid;
            $ret['role_key'] = $saved['role_key'];
            $ret['perms'] = $saved['perms'];
        }
        return app('json')->success('已添加为员工，默认权限：查看商品 + 编辑商品（可随时调整）', $ret);
    }

    /** D-778 修改员工分组 */
    public function setGroup()
    {
        $staff = $this->admin();
        $uid = (int)$this->request->param('uid', 0);
        $group = (string)$this->request->param('group_type', 'general');
        if ($uid <= 0) throw new ValidateException('请选择员工');
        return app('json')->success(
            '分组已更新',
            $this->repository->setStaffGroup((int)$staff['mer_id'], $uid, $group, (int)$this->request->uid())
        );
    }

    /** D-778 分组权限矩阵（前端展示用） */
    public function groups()
    {
        return app('json')->success([
            ['k' => 'operation', 't' => '运营', 'd' => '商品上下架、库存改价（不含成本价）、订单处理、经营概览'],
            ['k' => 'sales', 't' => '销售', 'd' => '客户 CRM、分销码、订单查看，不能改价与财务'],
            ['k' => 'service', 't' => '客服', 'd' => '售后处理、订单查看、客户沟通，不能改价与上下架'],
            ['k' => 'finance', 't' => '财务', 'd' => '订单金额、结算对账、经营概览，不能改商品与客户'],
            ['k' => 'general', 't' => '只读', 'd' => '仅查看本店订单与商品，不能做任何修改'],
        ]);
    }

    /** 移除员工 */
    public function remove()
    {
        $staff = $this->admin();
        $uid = (int)$this->request->param('uid', 0);
        if ($uid <= 0) throw new ValidateException('请选择要移除的员工');
        $this->repository->removeStaff((int)$staff['mer_id'], $uid, (int)$this->request->uid());
        return app('json')->success('已移除');
    }

    /** 生成员工邀请码（管理员代建） */
    public function code()
    {
        $staff = $this->admin();
        $data = $this->request->params(['code', 'max_uses', 'start_time', 'end_time']);
        $ret = $this->repository->createCode((int)$this->request->uid(), (int)$staff['mer_id'], $data, 'staff');
        return app('json')->success('员工邀请码已创建', $ret);
    }

    /** 员工码列表（仅 staff 类型） */
    public function codes()
    {
        [$page, $limit] = $this->getPage();
        $staff = $this->admin();
        $where = $this->request->params(['status', 'keyword']);
        $where['mer_id'] = (int)$staff['mer_id'];
        $where['create_type'] = 'staff';
        return app('json')->success($this->repository->listCodes($where, $page, $limit));
    }

    /** 员工码小程序码图（D-568：管理员可取本商户任意员工码，业务员仅自己的码） */
    public function codeImage()
    {
        $staff = app()->make(MerchantProductRepository::class)
            ->scopedStaffRow((int)$this->request->uid(), (int)$this->request->param('mer_id', 0));
        $codeId = (int)$this->request->param('code_id', 0);
        if ($codeId <= 0) throw new ValidateException('请选择员工码');
        $merId = (int)$staff['role'] === 1 ? (int)$staff['mer_id'] : 0;
        return app('json')->success($this->repository->codeImage($codeId, (int)$this->request->uid(), ['staff'], $merId));
    }

    /** 扫码绑定员工码（登录即可，成为 role=2 业务员） */
    public function bind()
    {
        $code = trim((string)$this->request->param('code', ''));
        return app('json')->success(
            '已加入品牌，成为业务员 · 只读',
            $this->repository->bindStaff((int)$this->request->uid(), $code)
        );
    }
}
