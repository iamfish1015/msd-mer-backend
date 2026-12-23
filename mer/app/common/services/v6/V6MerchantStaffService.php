<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · P0-5 商户端「员工与权限」写能力（服务层，2026-12-18）
// +----------------------------------------------------------------------
// | 背景：员工与权限页此前只读（lst/roles/catalog），店主无法给店员分权。
// | 本服务提供 5 个写/回填能力的业务实现（控制器只做取参 + 信封）：
// |   save    新增 / 编辑员工（姓名 + 手机号 + 角色模板 + 权限码集合）
// |   perms   只改权限码集合（逐码校验可授）
// |   toggle  启用 / 停用
// |   remove  移除（软删 is_del=1）
// |   detail  编辑回填
// +----------------------------------------------------------------------
// | 铁律（与 02-权限模型与红线.md 一一对应）：
// |   1) mer_id 只来自 token 上下文（V6MerchantContextService::resolve），
// |      请求参数里的 mer_id 一律忽略；目标员工不属本店 → 403 CROSS_MERCHANT；
// |   2) 只有店主（ctx.is_owner：admin.level=0 或 staff.is_owner=1）能写，
// |      否则 403 OWNER_ONLY（服务层再校验一次，不依赖路由中间件）；
// |   3) 红线码（MerchantPermService::RED_LINE_CODES）与不可授予码
// |      一律 403 PERM_NOT_ALLOWED（绝不静默丢弃后照样成功）；
// |   4) is_owner 不允许通过任何接口修改（本服务从不读取请求里的 is_owner/is_owner 字段）；
// |      店主行（is_owner=1 或 role=1）不可改权限 / 不可停用 / 不可移除 → 409 OWNER_ROW_IMMUTABLE；
// |   5) 手机号是员工身份：同一手机号在本店不可重复（409 DUPLICATE_MOBILE），
// |      已加入其它商户的账号不可再拉（409 USER_BOUND_OTHER_STORE），编辑时不可换手机号（409 MOBILE_IMMUTABLE）；
// |   6) 写操作必写统一审计 eb_msd_operation_log（before/after 含权限 diff，must=true → 审计失败回滚）；
// |   7) 不打印任何凭据 / 手机号 / token；返回手机号一律脱敏。
// +----------------------------------------------------------------------

namespace app\common\services\v6;

use app\common\repositories\meishida\MerchantStaffPermRepository;
use app\common\services\meishida\MerchantPermService;
use app\common\services\meishida\MerchantRoleService;
use app\common\services\v6write\V6WriteException;
use app\common\services\v6write\V6WriteSupport;
use think\facade\Db;

class V6MerchantStaffService
{
    const STAFF = 'meishida_merchant_staff';
    const ROLE = 'meishida_merchant_role';

    /** 幂等动作码（V6WriteSupport::run 的 action；落 eb_meishida_v6_write_log） */
    const ACT_SAVE = 'staff.save';
    const ACT_PERMS = 'staff.perms';
    const ACT_TOGGLE = 'staff.toggle';
    const ACT_REMOVE = 'staff.remove';

    /** 审计操作码（已在 AuditCodes 登记，不新增码） */
    const AUDIT_CREATE = 'staff.create';       // AuditCodes::STAFF_CREATE
    const AUDIT_PERM = 'staff.perm.update';    // AuditCodes::STAFF_PERM_UPDATE
    const AUDIT_DISABLE = 'staff.disable';     // AuditCodes::STAFF_DISABLE

    /** 可授予的 5 模板里除店主外的 4 个（role_key 白名单） */
    const ASSIGNABLE_ROLES = ['operator', 'service', 'warehouse', 'viewer'];

    /** 姓名长度上限（与 eb_meishida_merchant_staff.staff_name varchar(32) 对齐，按中文 16 字） */
    const NAME_MAX = 16;

    /** staff_name 列是否已加（DDL 未执行时优雅降级：读回落昵称、写拒绝并提示运维） */
    private ?bool $staffNameReady = null;

    // ==================================================================
    // 依赖
    // ==================================================================

    private function perm(): MerchantPermService
    {
        return app()->make(MerchantPermService::class);
    }

    private function repo(): MerchantStaffPermRepository
    {
        return app()->make(MerchantStaffPermRepository::class);
    }

    // ==================================================================
    // 读：编辑回填
    // ==================================================================

    /**
     * 员工详情（编辑回填）
     * @param array $ctx V6MerchantContextService::resolve() 结果
     * @param array $p   ['id'=>int] 或 ['uid'=>int]
     */
    public function detail(array $ctx, array $p): array
    {
        $merId = (int)($ctx['mer_id'] ?? 0);
        if ($merId <= 0) throw new V6WriteException(401, 'MERCHANT_CONTEXT_UNAVAILABLE', '登录状态已失效，请重新登录');
        // 回填是「编辑」的前置步骤：同样只给店主（PC 子账号 P2 再按 staff.view 放宽）
        $this->assertOwner($ctx);
        $row = $this->findStaff($merId, $p, false);
        return $this->snapshot($row, true);
    }

    // ==================================================================
    // 写：新增 / 编辑员工
    // ==================================================================

    public function save(array $ctx, array $p): array
    {
        $this->assertOwner($ctx);
        $merId = (int)$ctx['mer_id'];
        $operatorId = (int)($ctx['admin']['merchant_admin_id'] ?? 0);

        $id = (int)($p['id'] ?? 0);
        $name = $this->normalizeName($p['name'] ?? '');
        // 编辑时手机号可不传（手机号=员工身份，本来就不能改）；新增必填
        $mobile = trim((string)($p['mobile'] ?? '')) === '' ? '' : $this->normalizeMobile($p['mobile'] ?? '');
        $roleKey = strtolower(trim((string)($p['role_key'] ?? '')));
        $hasPerms = array_key_exists('perms', $p) && $p['perms'] !== null;
        $isDelParam = array_key_exists('is_del', $p) && $p['is_del'] !== null ? ((int)$p['is_del'] === 1 ? 1 : 0) : null;

        if (!$this->staffNameReady()) {
            throw new V6WriteException(503, 'SCHEMA_NOT_READY', '员工资料升级未完成，请联系平台运维处理后重试');
        }

        $permsGiven = $hasPerms ? $this->normalizePerms($p['perms']) : null;
        $now = date('Y-m-d H:i:s');
        $opts = $this->auditOpts($ctx);

        if ($id > 0) {
            // ---------------- 编辑 ----------------
            $row = $this->findStaff($merId, ['id' => $id], true);
            $this->assertEditableRow($row);
            $uid = (int)$row['uid'];
            if ($mobile !== '') {
                // 传了手机号：必须仍是同一个账号（换人请先移除再新增）
                $user = Db::name('user')->where('phone', $mobile)->field('uid')->find();
                if (!$user) {
                    throw new V6WriteException(404, 'USER_NOT_FOUND', '这个手机号没有对应的账号，请核对后再试', ['field' => 'mobile']);
                }
                if ((int)$user['uid'] !== $uid) {
                    throw new V6WriteException(409, 'MOBILE_IMMUTABLE', '手机号是员工身份，不能修改；如需换人请先移除该员工再重新添加', [
                        'field' => 'mobile',
                    ]);
                }
            }
            if ($isDelParam === 1 && (int)$row['uid'] === (int)($ctx['uid'] ?? 0)) {
                throw new V6WriteException(409, 'SELF_OPERATION', '不能停用自己');
            }
            $roleKey = $this->resolveRoleKey($roleKey, $row);
            $beforePerms = $this->permsOfRow($row);
            $perms = $permsGiven === null ? $beforePerms : $permsGiven;
            $beforeStatus = (int)($row['is_del'] ?? 0) === 1 ? 0 : 1;
            $afterStatus = $isDelParam === null ? $beforeStatus : ($isDelParam === 1 ? 0 : 1);
            $staffId = (int)$row['id'];

            Db::transaction(function () use ($row, $staffId, $name, $roleKey, $perms, $permsGiven, $isDelParam, $now, $operatorId, $merId, $uid, $opts, $beforePerms, $beforeStatus, $afterStatus) {
                $update = [
                    'staff_name' => $name,
                    'role_key' => $roleKey,
                    'perm_update_time' => $now,
                    'perm_operator' => $operatorId,
                ];
                if ($permsGiven !== null) {
                    $update['perms_json'] = json_encode($perms, JSON_UNESCAPED_UNICODE);
                    $update['perm_version'] = Db::raw('perm_version + 1');
                }
                if ($isDelParam !== null) {
                    $update['is_del'] = $isDelParam;
                }
                Db::name(self::STAFF)->where('id', $staffId)->update($update);

                V6WriteSupport::audit(self::AUDIT_PERM, [
                    'target' => ['type' => 'staff', 'id' => $staffId, 'sn' => (string)$uid],
                    'merchant_id' => $merId,
                    'before' => ['roles' => $beforePerms, 'status' => $beforeStatus],
                    'after' => ['roles' => $perms, 'status' => $afterStatus],
                    'remark' => '编辑员工：' . $name . ' · 角色 ' . $roleKey . ' · 权限 ' . count($perms) . ' 项',
                ], $opts, [], true);
            }, true);

            $this->tryLog($merId, $uid, 'perm', $operatorId, '店主改权限 · ' . $roleKey . ' · ' . count($perms) . ' 项');
            $fresh = $this->findStaff($merId, ['id' => $staffId], true);
            $this->perm()->forgetMemo();
        return ['staff' => $this->snapshot($fresh, true), 'replayed' => 0];
        }

        // ---------------- 新增 ----------------
        if ($mobile === '') {
            throw new V6WriteException(400, 'MOBILE_INVALID', '请填写 11 位手机号', ['field' => 'mobile']);
        }
        $user = Db::name('user')->where('phone', $mobile)->field('uid,nickname,phone')->find();
        if (!$user) {
            throw new V6WriteException(404, 'USER_NOT_FOUND', '这个手机号还没有注册小程序账号，请让员工先用该手机号登录小程序，再来添加', [
                'field' => 'mobile',
            ]);
        }
        $uid = (int)$user['uid'];
        if ($uid === (int)($ctx['uid'] ?? 0)) {
            throw new V6WriteException(409, 'SELF_OPERATION', '不能把自己添加为员工');
        }
        $exists = Db::name(self::STAFF)->where('mer_id', $merId)->where('uid', $uid)->find();
        if ($exists && (int)$exists['is_del'] === 0) {
            throw new V6WriteException(409, 'DUPLICATE_MOBILE', '这个手机号已经是本品牌员工了，请在列表里直接编辑', [
                'field' => 'mobile',
                'uid' => $uid,
            ]);
        }
        $other = Db::name(self::STAFF)->where('uid', $uid)->where('is_del', 0)->where('mer_id', '<>', $merId)->find();
        if ($other) {
            throw new V6WriteException(409, 'USER_BOUND_OTHER_STORE', '这个手机号已经加入其它品牌，一个账号只能属于一家店', [
                'field' => 'mobile',
            ]);
        }
        if ($roleKey === '') $roleKey = 'viewer';
        $roleKey = $this->assertAssignableRole($roleKey, $merId);
        $perms = $permsGiven === null ? $this->templatePerms($merId, $roleKey) : $permsGiven;
        $perms = $this->normalizePerms($perms);
        $permsJson = json_encode($perms, JSON_UNESCAPED_UNICODE);

        $staffId = Db::transaction(function () use ($exists, $merId, $uid, $name, $roleKey, $permsJson, $perms, $now, $operatorId, $opts) {
            $data = [
                'mer_id' => $merId,
                'uid' => $uid,
                'role' => 2,
                'group_type' => 'general',
                'role_key' => $roleKey,
                'is_owner' => 0,
                'perms_json' => $permsJson,
                'perm_version' => 1,
                'perm_update_time' => $now,
                'perm_operator' => $operatorId,
                'is_del' => 0,
                'create_time' => time(),
                'staff_name' => $name,
            ];
            if ($exists) {
                // 曾停用过的同账号：恢复该行（uk_mer_uid 唯一，不能重复插入）
                $staffId = (int)$exists['id'];
                Db::name(self::STAFF)->where('id', $staffId)->update([
                    'role' => 2,
                    'group_type' => 'general',
                    'role_key' => $roleKey,
                    'is_owner' => 0,
                    'perms_json' => $permsJson,
                    'perm_version' => Db::raw('perm_version + 1'),
                    'perm_update_time' => $now,
                    'perm_operator' => $operatorId,
                    'is_del' => 0,
                    'staff_name' => $name,
                ]);
            } else {
                $staffId = (int)Db::name(self::STAFF)->insertGetId($data);
            }
            V6WriteSupport::audit(self::AUDIT_CREATE, [
                'target' => ['type' => 'staff', 'id' => $staffId, 'sn' => (string)$uid],
                'merchant_id' => $merId,
                'before' => [],
                'after' => ['real_name' => $name, 'phone' => (string)$uid, 'status' => 1, 'account' => (string)$uid],
                'remark' => '新增员工：' . $name,
            ], $opts, [], true);
            V6WriteSupport::audit(self::AUDIT_PERM, [
                'target' => ['type' => 'staff', 'id' => $staffId, 'sn' => (string)$uid],
                'merchant_id' => $merId,
                'before' => [],
                'after' => ['roles' => $perms, 'status' => 1],
                'remark' => '新增员工初始权限 · 角色 ' . $roleKey . ' · ' . count($perms) . ' 项',
            ], $opts, [], true);
            return $staffId;
        }, true);

        $this->tryLog($merId, $uid, 'add', $operatorId, '新增员工 · ' . $roleKey . ' · ' . count($perms) . ' 项');
        $fresh = $this->findStaff($merId, ['id' => $staffId], true);
        $this->perm()->forgetMemo();
        return ['staff' => $this->snapshot($fresh, true), 'replayed' => 0];
    }

    // ==================================================================
    // 写：只改权限码集合
    // ==================================================================

    public function perms(array $ctx, array $p): array
    {
        $this->assertOwner($ctx);
        $merId = (int)$ctx['mer_id'];
        $operatorId = (int)($ctx['admin']['merchant_admin_id'] ?? 0);
        if (!array_key_exists('perms', $p) || !is_array($p['perms'])) {
            throw new V6WriteException(400, 'PARAM_INVALID', '请提交权限清单（可为空数组表示全部取消）', ['field' => 'perms']);
        }
        $row = $this->findStaff($merId, $p, false);
        $this->assertEditableRow($row);
        $staffId = (int)$row['id'];
        $uid = (int)$row['uid'];

        $beforePerms = $this->permsOfRow($row);
        $afterPerms = $this->normalizePerms($p['perms']);
        $roleKey = $this->resolveRoleKey(strtolower(trim((string)($p['role_key'] ?? ''))), $row);
        $now = date('Y-m-d H:i:s');
        $opts = $this->auditOpts($ctx);

        Db::transaction(function () use ($staffId, $uid, $merId, $beforePerms, $afterPerms, $roleKey, $now, $operatorId, $opts) {
            Db::name(self::STAFF)->where('id', $staffId)->update([
                'role_key' => $roleKey,
                'perms_json' => json_encode($afterPerms, JSON_UNESCAPED_UNICODE),
                'perm_version' => Db::raw('perm_version + 1'),
                'perm_update_time' => $now,
                'perm_operator' => $operatorId,
            ]);
            V6WriteSupport::audit(self::AUDIT_PERM, [
                'target' => ['type' => 'staff', 'id' => $staffId, 'sn' => (string)$uid],
                'merchant_id' => $merId,
                'before' => ['roles' => $beforePerms, 'status' => 1],
                'after' => ['roles' => $afterPerms, 'status' => 1],
                'remark' => '改员工权限 · 角色 ' . $roleKey . ' · ' . count($beforePerms) . ' → ' . count($afterPerms) . ' 项',
            ], $opts, [], true);
        }, true);

        $this->tryLog($merId, $uid, 'perm', $operatorId, '改权限 · ' . count($beforePerms) . ' → ' . count($afterPerms) . ' 项');
        $fresh = $this->findStaff($merId, ['id' => $staffId], true);
        return [
            'staff' => $this->snapshot($fresh, true),
            'added' => array_values(array_diff($afterPerms, $beforePerms)),
            'removed' => array_values(array_diff($beforePerms, $afterPerms)),
        ];
    }

    // ==================================================================
    // 写：启用 / 停用
    // ==================================================================

    public function toggle(array $ctx, array $p): array
    {
        $this->assertOwner($ctx);
        $merId = (int)$ctx['mer_id'];
        $operatorId = (int)($ctx['admin']['merchant_admin_id'] ?? 0);
        $row = $this->findStaff($merId, $p, true);
        $this->assertEditableRow($row);
        $staffId = (int)$row['id'];
        $uid = (int)$row['uid'];

        $wanted = array_key_exists('status', $p) ? ((int)$p['status'] === 1 ? 1 : 0)
            : ((int)$row['is_del'] === 1 ? 1 : 0);
        $current = (int)$row['is_del'] === 1 ? 0 : 1;
        if ($wanted === $current) {
            throw new V6WriteException(409, 'ALREADY_IN_STATE', $wanted === 1 ? '该员工已经是启用状态' : '该员工已经是停用状态', [
                'status' => $current,
            ]);
        }
        if ($wanted === 0 && $uid === (int)($ctx['uid'] ?? 0)) {
            throw new V6WriteException(409, 'SELF_OPERATION', '不能停用自己');
        }
        $now = date('Y-m-d H:i:s');
        $opts = $this->auditOpts($ctx);

        Db::transaction(function () use ($staffId, $uid, $merId, $wanted, $current, $now, $operatorId, $opts, $row) {
            Db::name(self::STAFF)->where('id', $staffId)->update([
                'is_del' => $wanted === 1 ? 0 : 1,
                'perm_update_time' => $now,
                'perm_operator' => $operatorId,
            ]);
            V6WriteSupport::audit(self::AUDIT_DISABLE, [
                'target' => ['type' => 'staff', 'id' => $staffId, 'sn' => (string)$uid],
                'merchant_id' => $merId,
                'before' => ['status' => $current, 'is_del' => $current === 1 ? 0 : 1],
                'after' => ['status' => $wanted, 'is_del' => $wanted === 1 ? 0 : 1],
                'remark' => ($wanted === 1 ? '启用员工：' : '停用员工：') . (string)($row['staff_name'] ?? ''),
            ], $opts, [], true);
        }, true);

        $this->tryLog($merId, $uid, $wanted === 1 ? 'enable' : 'disable', $operatorId, $wanted === 1 ? '恢复启用' : '停用');
        $fresh = $this->findStaff($merId, ['id' => $staffId], true);
        $this->perm()->forgetMemo();
        return ['staff' => $this->snapshot($fresh, true)];
    }

    // ==================================================================
    // 写：移除（软删）
    // ==================================================================

    public function remove(array $ctx, array $p): array
    {
        $this->assertOwner($ctx);
        $merId = (int)$ctx['mer_id'];
        $operatorId = (int)($ctx['admin']['merchant_admin_id'] ?? 0);
        $row = $this->findStaff($merId, $p, true);
        $this->assertEditableRow($row);
        $staffId = (int)$row['id'];
        $uid = (int)$row['uid'];
        if ((int)$row['is_del'] === 1) {
            throw new V6WriteException(409, 'ALREADY_REMOVED', '该员工已经不在员工列表里了');
        }
        if ($uid === (int)($ctx['uid'] ?? 0)) {
            throw new V6WriteException(409, 'SELF_OPERATION', '不能移除自己');
        }
        $now = date('Y-m-d H:i:s');
        $opts = $this->auditOpts($ctx);

        Db::transaction(function () use ($staffId, $uid, $merId, $now, $operatorId, $opts, $row) {
            Db::name(self::STAFF)->where('id', $staffId)->update([
                'is_del' => 1,
                'perm_update_time' => $now,
                'perm_operator' => $operatorId,
            ]);
            V6WriteSupport::audit(self::AUDIT_DISABLE, [
                'target' => ['type' => 'staff', 'id' => $staffId, 'sn' => (string)$uid],
                'merchant_id' => $merId,
                'before' => ['status' => 1, 'is_del' => 0],
                'after' => ['status' => 0, 'is_del' => 1],
                'remark' => '移除员工：' . (string)($row['staff_name'] ?? ''),
            ], $opts, [], true);
        }, true);

        $this->tryLog($merId, $uid, 'remove', $operatorId, '移除员工');
        $fresh = $this->findStaff($merId, ['id' => $staffId], true);
        $this->perm()->forgetMemo();
        return ['staff' => $this->snapshot($fresh, true)];
    }

    // ==================================================================
    // 校验 / 归一
    // ==================================================================

    /** 只有店主能写（fail-closed；服务层独立校验，不依赖路由中间件） */
    private function assertOwner(array $ctx): void
    {
        if (!empty($ctx['is_owner'])) return;
        throw new V6WriteException(403, 'OWNER_ONLY', '只有店主可以增删员工和修改权限', ['missing' => 'staff.perm.edit']);
    }

    /** 店主行（is_owner=1 / role=1）不可改权、不可停用、不可移除 */
    private function assertEditableRow(array $row): void
    {
        if ((int)($row['is_owner'] ?? 0) === 1 || (int)($row['role'] ?? 0) === 1) {
            throw new V6WriteException(409, 'OWNER_ROW_IMMUTABLE', '店主账号的权限不能被修改或移除', ['is_owner' => 1]);
        }
    }

    /**
     * 取本店员工行；不存在 404，跨店 403（不按 mer_id 过滤查，才能明确区分两种情形）
     */
    private function findStaff(int $merId, array $p, bool $withDeleted): array
    {
        $id = (int)($p['id'] ?? 0);
        $uid = (int)($p['uid'] ?? 0);
        if ($id <= 0 && $uid <= 0) {
            throw new V6WriteException(400, 'PARAM_INVALID', '请指定要操作的员工', ['field' => 'id']);
        }
        $q = Db::name(self::STAFF);
        if ($id > 0) $q->where('id', $id); else $q->where('uid', $uid);
        $row = $q->find();
        if (!$row) {
            throw new V6WriteException(404, 'STAFF_NOT_FOUND', '该员工不存在或已被移除');
        }
        if ((int)$row['mer_id'] !== $merId) {
            throw new V6WriteException(403, 'CROSS_MERCHANT', '无权操作其它品牌的员工', ['missing' => 'mer.scope']);
        }
        if (!$withDeleted && (int)$row['is_del'] === 1) {
            throw new V6WriteException(404, 'STAFF_NOT_FOUND', '该员工已停用，如需恢复请在「已停用」中启用');
        }
        return $row;
    }

    private function normalizeName($raw): string
    {
        $name = trim((string)$raw);
        if ($name === '') {
            throw new V6WriteException(400, 'PARAM_INVALID', '请填写员工姓名', ['field' => 'name']);
        }
        if (mb_strlen($name, 'UTF-8') > self::NAME_MAX) {
            throw new V6WriteException(400, 'PARAM_INVALID', '员工姓名最多 ' . self::NAME_MAX . ' 个字', ['field' => 'name']);
        }
        return $name;
    }

    private function normalizeMobile($raw): string
    {
        $mobile = preg_replace('/\s+/', '', trim((string)$raw));
        if (!preg_match('/^1[3-9]\d{9}$/', (string)$mobile)) {
            throw new V6WriteException(400, 'MOBILE_INVALID', '请填写 11 位手机号', ['field' => 'mobile']);
        }
        return (string)$mobile;
    }

    /**
     * 逐码校验是否可授：红线码 / 不可授予码 → 403 PERM_NOT_ALLOWED；
     * 未知码 → 400 PERM_UNKNOWN；合法则返回去重后的码集（可空数组=全部取消）。
     */
    private function normalizePerms($raw): array
    {
        $list = is_string($raw) ? (json_decode($raw, true) ?: []) : (is_array($raw) ? $raw : []);
        $ok = [];
        $red = [];
        $unknown = [];
        foreach ($list as $c) {
            $c = is_string($c) ? trim($c) : '';
            if ($c === '') continue;
            if ($c === MerchantPermService::ALL || !isset(MerchantPermService::CATALOG[$c])) {
                if ($c === MerchantPermService::ALL) $red[] = $c; else $unknown[] = $c;
                continue;
            }
            $grantable = !empty(MerchantPermService::CATALOG[$c]['grantable']);
            if (MerchantPermService::isRedLine($c) || !$grantable) {
                $red[] = $c;
                continue;
            }
            if (!in_array($c, $ok, true)) $ok[] = $c;
        }
        if ($red) {
            throw new V6WriteException(403, 'PERM_NOT_ALLOWED', '这些权限只有店主能持有，不能授予员工', [
                'codes' => array_values(array_unique($red)),
                'reason' => 'red_line',
            ]);
        }
        if ($unknown) {
            throw new V6WriteException(400, 'PERM_UNKNOWN', '有不认识的权限码，请刷新页面后重试', [
                'codes' => array_values(array_unique($unknown)),
            ]);
        }
        return $ok;
    }

    /**
     * role_key 校验：4 个平台模板 / 本店自定义角色（c_ 前缀）可分配；owner 不可授予。
     * 2026-12-20（mer-perm-custom）：放开自定义角色 c_<mer>_<seq>；
     *   必须是「本店、未删除、启用」的自定义角色，否则 400 ROLE_INVALID（不泄漏别家店是否存在）。
     */
    private function assertAssignableRole(string $roleKey, int $merId = 0): string
    {
        $roleKey = strtolower(trim($roleKey));
        if ($roleKey === 'owner') {
            throw new V6WriteException(403, 'ROLE_NOT_ALLOWED', '店主角色不能授予员工', ['role_key' => 'owner']);
        }
        if (in_array($roleKey, self::ASSIGNABLE_ROLES, true)) return $roleKey;
        if (strpos($roleKey, MerchantRoleService::CUSTOM_PREFIX) === 0) {
            $role = $merId > 0 ? app()->make(MerchantRoleService::class)->findByKey($merId, $roleKey) : null;
            if ($role && (int)($role['is_template'] ?? 0) === 0 && (int)($role['mer_id'] ?? 0) === $merId) {
                if ((int)($role['status'] ?? 1) === 0) {
                    throw new V6WriteException(400, 'ROLE_DISABLED', '这个自定义角色已停用，请先在角色管理里启用', [
                        'role_key' => $roleKey,
                    ]);
                }
                return $roleKey;
            }
            throw new V6WriteException(400, 'ROLE_INVALID', '这个自定义角色不存在或已删除，请刷新页面后重新选择', [
                'role_key' => $roleKey,
            ]);
        }
        throw new V6WriteException(400, 'ROLE_INVALID', '角色不存在，请刷新页面后重新选择', ['role_key' => $roleKey]);
    }

    /** 编辑时未传 role_key → 沿用原值（空则按权限反猜，保证回填稳定） */
    private function resolveRoleKey(string $roleKey, array $row): string
    {
        $roleKey = strtolower(trim($roleKey));
        if ($roleKey === '') {
            $roleKey = strtolower(trim((string)($row['role_key'] ?? '')));
        }
        if ($roleKey === '') {
            $roleKey = $this->repo()->guessRoleKey($this->permsOfRow($row), (int)$row['mer_id']);
        }
        return $this->assertAssignableRole($roleKey, (int)($row['mer_id'] ?? 0));
    }

    /** 模板预填权限（取 DB 模板，缺行回落代码常量；过滤红线与不可授予码） */
    private function templatePerms(int $merId, string $roleKey): array
    {
        $perms = [];
        foreach ($this->repo()->roles($merId) as $tpl) {
            if ((string)$tpl['role_key'] === $roleKey) {
                $perms = (array)$tpl['perms'];
                break;
            }
        }
        if (!$perms && isset(MerchantPermService::PRESET_ROLES[$roleKey])) {
            $preset = MerchantPermService::PRESET_ROLES[$roleKey]['perms'];
            if (in_array(MerchantPermService::ALL, $preset, true)) $preset = $this->perm()->grantableCodes();
            $perms = (array)$preset;
        }
        $out = [];
        foreach ($perms as $c) {
            if (!is_string($c) || !isset(MerchantPermService::CATALOG[$c])) continue;
            if (MerchantPermService::isRedLine($c) || empty(MerchantPermService::CATALOG[$c]['grantable'])) continue;
            if (!in_array($c, $out, true)) $out[] = $c;
        }
        return $out;
    }

    /** 员工当前权限码（回填/对比用；店主行的 __ALL__ 展开为可授予码，避免把红线带进前端） */
    private function permsOfRow(array $row): array
    {
        $perms = $this->perm()->decodePerms($row['perms_json'] ?? '');
        if (in_array(MerchantPermService::ALL, $perms, true)) {
            $perms = $this->perm()->grantableCodes();
        }
        $out = [];
        foreach ($perms as $c) {
            if (!is_string($c) || !isset(MerchantPermService::CATALOG[$c])) continue;
            if (MerchantPermService::isRedLine($c) || empty(MerchantPermService::CATALOG[$c]['grantable'])) continue;
            if (!in_array($c, $out, true)) $out[] = $c;
        }
        return $out;
    }

    // ==================================================================
    // 快照 / 审计 / 小工具
    // ==================================================================

    /** 返回给前端的员工快照（手机号脱敏；不含任何凭据） */
    private function snapshot(array $row, bool $withMobile): array
    {
        $uid = (int)($row['uid'] ?? 0);
        $user = $uid > 0 ? Db::name('user')->where('uid', $uid)->field('nickname,phone')->find() : null;
        $nickname = (string)($user['nickname'] ?? '');
        $phone = (string)($user['phone'] ?? '');
        $name = trim((string)($row['staff_name'] ?? ''));
        if ($name === '') $name = $nickname;
        $isOwner = (int)($row['is_owner'] ?? 0) === 1 || (int)($row['role'] ?? 0) === 1;
        $perms = $this->permsOfRow($row);
        $roleKey = (string)($row['role_key'] ?? '');
        if ($roleKey === '' && $isOwner) $roleKey = 'owner';
        $isDel = (int)($row['is_del'] ?? 0) === 1 ? 1 : 0;
        return [
            'id' => (int)($row['id'] ?? 0),
            'uid' => $uid,
            'name' => $name,
            'mobile' => $withMobile ? $this->maskPhone($phone) : '',
            'role_key' => $roleKey,
            'role_name' => $this->repo()->roleName($roleKey, (int)($row['role'] ?? 0), (int)($row['mer_id'] ?? 0)),
            'perms' => $perms,
            'perm_count' => count($perms),
            'is_owner' => $isOwner ? 1 : 0,
            'editable' => $isOwner ? 0 : 1,
            'status' => $isDel === 1 ? 0 : 1,
            'is_del' => $isDel,
            'perm_version' => (int)($row['perm_version'] ?? 1),
            'perm_update_time' => (string)($row['perm_update_time'] ?? ''),
            'group_type' => (string)($row['group_type'] ?? ''),
        ];
    }

    /** 审计上下文（操作人/来源/IP/UA/request_id；操作人快照来自 token 上下文） */
    private function auditOpts(array $ctx): array
    {
        $rm = V6WriteSupport::requestMeta();
        return [
            'operator' => V6WriteSupport::merchantOperator($ctx),
            'source' => 'merchant',
            'ip' => (string)($rm['ip'] ?? ''),
            'ua' => (string)($rm['ua'] ?? ''),
            'request_id' => (string)($rm['request_id'] ?? ''),
            'result' => 1,
        ];
    }

    /** 员工变更流水（best-effort；失败不影响主流程） */
    private function tryLog(int $merId, int $uid, string $action, int $operatorUid, string $reason): void
    {
        try {
            $this->perm()->tryLog($merId, $uid, $action, $operatorUid, $reason);
        } catch (\Throwable $e) {
            // 流水非主链路，吞掉
        }
    }

    private function maskPhone(string $phone): string
    {
        if (preg_match('/^(\d{3})\d{4}(\d{4})$/', $phone, $m)) return $m[1] . '****' . $m[2];
        return $phone === '' ? '' : '****';
    }

    /** staff_name 列是否已加（未执行 DDL 时读回落昵称、写明确报错，避免静默丢字段） */
    private function staffNameReady(): bool
    {
        if ($this->staffNameReady !== null) return $this->staffNameReady;
        try {
            $rows = Db::query(
                "SELECT COUNT(*) AS c FROM information_schema.columns WHERE table_schema = DATABASE() "
                . "AND table_name = 'eb_" . self::STAFF . "' AND column_name = 'staff_name'"
            );
            $this->staffNameReady = (int)($rows[0]['c'] ?? 0) > 0;
        } catch (\Throwable $e) {
            $this->staffNameReady = false;
        }
        return $this->staffNameReady;
    }
}
