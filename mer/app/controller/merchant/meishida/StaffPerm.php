<?php
// +----------------------------------------------------------------------
// | 每食达 V5.1 · PC 商户端「员工与权限」页（P0）
// | 路由前缀：/mer/meishida/staff-perm/*
// | 权限：读=staff.view；写=staff.perm.edit（红线 → 实际只有店主 level=0 能过）
// | 说明：PC 店主管理的是「小程序员工」（meishida_merchant_staff.uid），与 MP 同一份数据。
// +----------------------------------------------------------------------

namespace app\controller\merchant\meishida;

use app\common\repositories\meishida\MeishidaInviteRepository;
use app\common\repositories\meishida\MerchantStaffPermRepository;
use app\common\services\meishida\MerchantPermService;
use crmeb\basic\BaseController;
use think\App;
use think\exception\ValidateException;
use think\facade\Db;

class StaffPerm extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    private function merId(): int
    {
        $merId = (int)$this->request->merId();
        if ($merId <= 0) throw new ValidateException('品牌参数错误');
        return $merId;
    }

    /** PC 账号级别：0=主账号（店主全权），>0=子账号 */
    private function level(): int
    {
        $raw = $this->request->adminInfo();
        $a = is_array($raw) ? $raw : (is_object($raw) ? get_object_vars($raw) : []);
        if (array_key_exists('level', $a)) return (int)$a['level'];
        return (int)(Db::name('merchant_admin')->where('merchant_admin_id', (int)$this->request->adminId())->value('level') ?? 1);
    }

    /** 写操作闸门：staff.perm.edit 是红线码 → 只有店主（level=0）能过 */
    private function assertOwner(string $code = 'staff.perm.edit'): void
    {
        $svc = app()->make(MerchantPermService::class);
        if ($svc->canPc(['level' => $this->level(), 'mer_id' => $this->merId()], $code)) return;
        throw new ValidateException($svc->denyMessage($code));
    }

    /** 读操作闸门：staff.view（店主天然通过） */
    private function assertCanView(): void
    {
        $svc = app()->make(MerchantPermService::class);
        if ($svc->canPc(['level' => $this->level(), 'mer_id' => $this->merId()], 'staff.view')) return;
        throw new ValidateException($svc->denyMessage('staff.view'));
    }

    private function permRepo(): MerchantStaffPermRepository
    {
        return app()->make(MerchantStaffPermRepository::class);
    }

    /** GET 员工列表（含权限码集 / 模板名 / 是否可编辑） */
    public function lst()
    {
        $this->assertCanView();
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['role', 'keyword']);
        $merId = $this->merId();
        $base = app()->make(MeishidaInviteRepository::class)->listStaff($merId, $where, $page, $limit);
        $data = $this->permRepo()->enrichStaffList(is_array($base) ? $base : ['count' => 0, 'list' => []], $merId);
        $data['page'] = $page;
        $data['limit'] = $limit;
        return app('json')->success($data);
    }

    /** GET 5 个预置模板（+ 商户自建角色） */
    public function roles()
    {
        $this->assertCanView();
        return app('json')->success($this->permRepo()->roles($this->merId()));
    }

    /** GET 权限码目录（9 域 45 码；红线 grantable=false，前端不渲染勾选框） */
    public function catalog()
    {
        $this->assertCanView();
        $svc = app()->make(MerchantPermService::class);
        return app('json')->success([
            'domains' => $svc->domains(),
            'total' => count(MerchantPermService::CATALOG),
            'default_staff_perms' => MerchantPermService::DEFAULT_STAFF_PERMS,
            'red_line' => MerchantPermService::RED_LINE_CODES,
        ]);
    }

    /** POST 新增员工：手机号 + 可选模板/码集；不传 perms → 默认 product.view+product.edit */
    public function add()
    {
        $this->assertOwner();
        $merId = $this->merId();
        $phone = trim((string)$this->request->param('phone', ''));
        $roleKey = (string)$this->request->param('role_key', '');
        $perms = $this->request->param('perms', null);
        // 兼容旧端 group_type：保留落库，不参与判权
        $group = (string)$this->request->param('group_type', 'general');

        $ret = app()->make(MeishidaInviteRepository::class)
            ->addStaffByPhone($merId, $phone, (int)$this->request->adminId(), $group);

        $uid = (int)($ret['uid'] ?? 0);
        if ($uid <= 0) {
            $row = Db::name('user')->where('phone', $phone)->field('uid')->find();
            $uid = (int)($row['uid'] ?? 0);
        }
        if ($uid > 0) {
            $initPerms = is_array($perms) ? $perms : ($roleKey !== '' ? [] : MerchantPermService::DEFAULT_STAFF_PERMS);
            $saved = $this->permRepo()->initNewStaffPerms($merId, $uid, (int)$this->request->adminId(), $initPerms, $roleKey);
            $ret['uid'] = $uid;
            $ret['role_key'] = $saved['role_key'];
            $ret['perms'] = $saved['perms'];
        }
        return app('json')->success('已添加为员工，默认权限：查看商品 + 编辑商品（可随时调整）', $ret);
    }

    /** POST 编辑员工权限（预置模板预填 + 勾选微调） */
    public function update()
    {
        $this->assertOwner();
        $merId = $this->merId();
        $uid = (int)$this->request->param('uid', 0);
        if ($uid <= 0) throw new ValidateException('请选择员工');
        $row = $this->permRepo()->staffOf($merId, $uid);
        if (!$row) throw new ValidateException('该员工不存在或已停用');
        $perms = $this->request->param('perms', []);
        $roleKey = (string)$this->request->param('role_key', '');
        $saved = $this->permRepo()->saveStaffPerms(
            $row,
            is_array($perms) ? $perms : [],
            $roleKey,
            (int)$this->request->adminId(),
            (string)$this->request->param('reason', '')
        );
        return app('json')->success('权限已保存，立即生效', $saved);
    }

    /** POST 启用/停用员工 */
    public function status()
    {
        $this->assertOwner();
        $merId = $this->merId();
        $uid = (int)$this->request->param('uid', 0);
        $status = (int)$this->request->param('status', 0);
        if ($uid <= 0) throw new ValidateException('请选择员工');
        $row = $this->permRepo()->staffOf($merId, $uid, true);
        if (!$row) throw new ValidateException('该员工不存在');
        $this->permRepo()->setStaffStatus($row, $status, (int)$this->request->adminId());
        return app('json')->success($status ? '已启用' : '已停用');
    }

    /** POST 自定义角色保存（P0 接口就绪，UI 入口 P1；预设 5 模板不可改） */
    public function roleSave()
    {
        $this->assertOwner();
        $data = [
            'role_key' => (string)$this->request->param('role_key', ''),
            'name' => (string)$this->request->param('name', ''),
            'intro' => (string)$this->request->param('intro', ''),
            'perms' => $this->request->param('perms', []),
        ];
        if (!is_array($data['perms'])) $data['perms'] = [];
        $ret = $this->permRepo()->saveRole($this->merId(), $data, (int)$this->request->adminId());
        return app('json')->success('角色已保存', $ret);
    }

    /** POST 删除自定义角色（预置模板不可删；有员工在用则拒绝） */
    public function roleDelete()
    {
        $this->assertOwner();
        $roleKey = (string)$this->request->param('role_key', '');
        if ($roleKey === '') throw new ValidateException('请选择角色');
        $this->permRepo()->deleteRole($this->merId(), $roleKey);
        return app('json')->success('角色已删除');
    }
}
