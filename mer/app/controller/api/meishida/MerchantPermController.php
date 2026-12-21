<?php
// +----------------------------------------------------------------------
// | 每食达 V5.1 · 小程序商户端「我是谁 + 我的权限 + 权限目录 + 员工权限写」（P0）
// | 路由前缀：/api/meishida/merchant/me、/api/meishida/merchant/perm/*、/api/meishida/merchant/staff/{update,status,roles}
// | 说明：uid 由小程序 token 反查；mer_id 一律由员工绑定反查，不接受可越权 mer_id 参数。
// |   - GET me：返回 {uid,mer_id,mer_name,role_key,is_owner,perms,caps,perm_version}（PC/MP 同结构）
// |   - 写接口：staff.perm.edit 是红线码 → 只有店主（role=1）能过
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\MeishidaInviteRepository;
use app\common\repositories\meishida\MerchantProductRepository;
use app\common\repositories\meishida\MerchantStaffPermRepository;
use app\common\services\meishida\MerchantPermService;
use crmeb\basic\BaseController;
use think\App;
use think\exception\ValidateException;
use think\facade\Db;

class MerchantPermController extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    private function permRepo(): MerchantStaffPermRepository
    {
        return app()->make(MerchantStaffPermRepository::class);
    }

    /** 当前登录员工的权限快照（两端共用；无绑定 → 空码集，不抛异常） */
    public function me()
    {
        $uid = (int)$this->request->uid();
        $merId = (int)$this->request->param('mer_id', 0);
        $svc = app()->make(MerchantPermService::class);
        $snap = $svc->permsOf($uid, $merId);
        $merName = '';
        if ($snap['mer_id'] > 0) {
            try {
                // eb_merchant 主键是 mer_id
                $merName = (string)(Db::name('merchant')->where('mer_id', $snap['mer_id'])->value('mer_name') ?? '');
            } catch (\Throwable $e) {
                $merName = '';
            }
        }
        $snap['mer_name'] = $merName;
        $snap['perm_mode'] = $svc->mode();
        $snap['perm_enforce'] = $svc->enforce() ? 1 : 0;
        $snap['red_line'] = MerchantPermService::RED_LINE_CODES;
        return app('json')->success($snap);
    }

    /** 权限码目录（9 域 45 码） */
    public function catalog()
    {
        $svc = app()->make(MerchantPermService::class);
        return app('json')->success([
            'domains' => $svc->domains(),
            'total' => count(MerchantPermService::CATALOG),
            'default_staff_perms' => MerchantPermService::DEFAULT_STAFF_PERMS,
            'red_line' => MerchantPermService::RED_LINE_CODES,
        ]);
    }

    /** 5 个预置模板（+ 商户自建角色） */
    public function staffRoles()
    {
        $staff = $this->staffRow('staff.view');
        return app('json')->success($this->permRepo()->roles((int)$staff['mer_id']));
    }

    /** 读取当前员工行（含店主判定） */
    private function staffRow(string $needCode): array
    {
        $uid = (int)$this->request->uid();
        // scope-batch（2026-12-20）：scoped 解析，多店账号不再串店
        $row = app()->make(MerchantProductRepository::class)
            ->scopedStaffRow($uid, (int)$this->request->param('mer_id', 0), false);
        $svc = app()->make(MerchantPermService::class);
        if (!$svc->canWithRow($row, $needCode)) {
            $payload = $svc->denyPayload($needCode);
            throw new ValidateException((string)$payload['msg']);
        }
        return $row;
    }

    /** 店主闸门：staff.perm.edit 红线 → 只有 role=1 */
    private function ownerStaff(): array
    {
        $uid = (int)$this->request->uid();
        // scope-batch（2026-12-20）：红线写权限一律先按 scoped 店解析，再判 staff.perm.edit
        $row = app()->make(MerchantProductRepository::class)
            ->scopedStaffRow($uid, (int)$this->request->param('mer_id', 0), false);
        $svc = app()->make(MerchantPermService::class);
        // canWithRow 对红线码在非店主时恒 false（红线双闸第 2 道）
        if (!$svc->canWithRow($row, 'staff.perm.edit')) {
            $payload = $svc->denyPayload('staff.perm.edit');
            throw new ValidateException((string)$payload['msg']);
        }
        return $row;
    }

    /** POST 编辑员工权限（预置模板预填 + 勾选微调；红线码写入会被净化丢弃） */
    public function staffUpdate()
    {
        $owner = $this->ownerStaff();
        $merId = (int)$owner['mer_id'];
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
            (int)$this->request->uid(),
            (string)$this->request->param('reason', '')
        );
        // 保存后立即回读快照（验"改完立即生效"，不依赖缓存）
        $snap = app()->make(MerchantPermService::class)->permsOf($uid, $merId);
        return app('json')->success('权限已保存，立即生效', [
            'saved' => $saved,
            'current' => $snap,
        ]);
    }

    /** POST 启用/停用员工（停用=软删 is_del=1；店主行拒绝） */
    public function staffStatus()
    {
        $owner = $this->ownerStaff();
        $uid = (int)$this->request->param('uid', 0);
        $status = (int)$this->request->param('status', 0);
        if ($uid <= 0) throw new ValidateException('请选择员工');
        $row = $this->permRepo()->staffOf((int)$owner['mer_id'], $uid, true);
        if (!$row) throw new ValidateException('该员工不存在');
        $this->permRepo()->setStaffStatus($row, $status, (int)$this->request->uid());
        return app('json')->success($status ? '已启用' : '已停用');
    }

    /** POST 自定义角色保存（P0 接口就绪；UI 入口 P1） */
    public function roleSave()
    {
        $owner = $this->ownerStaff();
        $perms = $this->request->param('perms', []);
        $ret = $this->permRepo()->saveRole((int)$owner['mer_id'], [
            'role_key' => (string)$this->request->param('role_key', ''),
            'name' => (string)$this->request->param('name', ''),
            'intro' => (string)$this->request->param('intro', ''),
            'perms' => is_array($perms) ? $perms : [],
        ], (int)$this->request->uid());
        return app('json')->success('角色已保存', $ret);
    }

    /** POST 删除自定义角色 */
    public function roleDelete()
    {
        $owner = $this->ownerStaff();
        $roleKey = (string)$this->request->param('role_key', '');
        if ($roleKey === '') throw new ValidateException('请选择角色');
        $this->permRepo()->deleteRole((int)$owner['mer_id'], $roleKey);
        return app('json')->success('角色已删除');
    }

    /** GET 员工列表（带权限码集，供小程序员工管理页展示/编辑） */
    public function staffLst()
    {
        $staff = $this->staffRow('staff.view');
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['role', 'keyword']);
        $base = app()->make(MeishidaInviteRepository::class)->listStaff((int)$staff['mer_id'], $where, $page, $limit);
        $data = $this->permRepo()->enrichStaffList(is_array($base) ? $base : ['count' => 0, 'list' => []], (int)$staff['mer_id']);
        $data['page'] = $page;
        $data['limit'] = $limit;
        return app('json')->success($data);
    }
}
