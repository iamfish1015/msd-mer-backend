<?php
// +----------------------------------------------------------------------
// | 每食达 V5.1 · 员工权限数据层（P0）
// | 职责：角色模板（eb_meishida_merchant_role）/ 员工权限快照（staff.perms_json）/
// |      员工列表增强 / 变更流水（eb_meishida_staff_log）
// | 红线：只加不删；staff.role 保留兼容；店主行（role=1）拒绝任何降权写入
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use app\common\services\meishida\MerchantPermService;
use think\exception\ValidateException;
use think\facade\Db;

class MerchantStaffPermRepository
{
    public const STAFF = 'meishida_merchant_staff';
    public const ROLE = 'meishida_merchant_role';
    public const STAFF_LOG = 'meishida_staff_log';

    /** 模板表是否已建（DDL 未执行时优雅降级到代码常量） */
    private ?bool $roleTableReady = null;

    private function perm(): MerchantPermService
    {
        return app()->make(MerchantPermService::class);
    }

    private function roleTableReady(): bool
    {
        if ($this->roleTableReady !== null) return $this->roleTableReady;
        try {
            $this->roleTableReady = Db::query(
                "SELECT COUNT(*) AS c FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'eb_" . self::ROLE . "'"
            )[0]['c'] > 0;
        } catch (\Throwable $e) {
            $this->roleTableReady = false;
        }
        return $this->roleTableReady;
    }

    /** staff 新列是否已加（perm_version 存在=DDL 已执行） */
    private function permColumnReady(): bool
    {
        try {
            $c = Db::query(
                "SELECT COUNT(*) AS c FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'eb_" . self::STAFF . "' AND column_name = 'perm_version'"
            );
            return (int)($c[0]['c'] ?? 0) > 0;
        } catch (\Throwable $e) {
            return false;
        }
    }

    // ==================================================================
    // 角色模板
    // ==================================================================

    /**
     * 角色模板列表：平台模板（mer_id=0，只读可复制）+ 商户自定义角色（mer_id=$merId，可编辑/删除）
     * 2026-12-20（mer-perm-custom）：改为委托 MerchantRoleService 统一产出（含 is_template/can_copy/staff_count），
     * 旧字段 role_key/name/intro/perms/perm_count/is_preset/is_owner/mer_id/editable 全部保留向下兼容。
     * DB 未建表/未种数据时回落代码常量，保证补丁上线即可用。
     */
    public function roles(int $merId = 0): array
    {
        $out = [];
        $seen = [];
        try {
            /** @var \app\common\services\meishida\MerchantRoleService $roleSvc */
            $roleSvc = app()->make(\app\common\services\meishida\MerchantRoleService::class);
            if ($merId > 0) {
                $all = $roleSvc->listForMerchant($merId);
            } else {
                $all = ['platform_templates' => $roleSvc->templates(), 'custom_roles' => []];
            }
            foreach (array_merge((array)$all['platform_templates'], (array)$all['custom_roles']) as $r) {
                $key = (string)($r['role_key'] ?? '');
                if ($key === '' || isset($seen[$key])) continue;
                // 停用角色不在「可分配」列表里（历史员工仍按 perms_json 判权，不受影响）
                if ((int)($r['status'] ?? 1) === 0) continue;
                $seen[$key] = true;
                $out[] = [
                    'role_key' => $key,
                    'name' => (string)($r['name'] ?? $key),
                    'intro' => (string)($r['intro'] ?? ''),
                    'perms' => (array)($r['perms'] ?? []),
                    'perm_count' => (int)($r['perm_count'] ?? 0),
                    'is_preset' => (int)($r['is_preset'] ?? 0),
                    'is_owner' => (int)($r['is_owner'] ?? 0),
                    'mer_id' => (int)($r['mer_id'] ?? 0),
                    'is_template' => (int)($r['is_template'] ?? 0),
                    'can_copy' => (int)($r['can_copy'] ?? 0),
                    'can_edit' => (int)($r['can_edit'] ?? 0),
                    'can_delete' => (int)($r['can_delete'] ?? 0),
                    'staff_count' => (int)($r['staff_count'] ?? 0),
                    'editable' => (int)($r['editable'] ?? 0),
                ];
            }
        } catch (\Throwable $e) {
            $out = [];
            $seen = [];
        }
        // 兜底：DB 缺表/缺行时用代码常量补齐 5 个平台模板（保证 UI 恒有 5 个）
        foreach (MerchantPermService::PRESET_ROLES as $key => $preset) {
            if (isset($seen[$key])) continue;
            $perms = $preset['perms'] === [MerchantPermService::ALL]
                ? $this->perm()->grantableCodes()
                : $preset['perms'];
            $perms = array_values(array_filter($perms, static function ($c) {
                return isset(MerchantPermService::CATALOG[$c]) && !MerchantPermService::isRedLine($c);
            }));
            $out[] = [
                'role_key' => $key,
                'name' => $preset['name'],
                'intro' => $preset['intro'],
                'perms' => $perms,
                'perm_count' => count($perms),
                'is_preset' => 1,
                'is_owner' => (int)$preset['is_owner'],
                'mer_id' => 0,
                'is_template' => 1,
                'can_copy' => 1,
                'can_edit' => 0,
                'can_delete' => 0,
                'staff_count' => 0,
                'editable' => (int)$preset['is_owner'] === 0,
            ];
        }
        return $out;
    }

    public function roleByKey(string $roleKey, int $merId = 0): ?array
    {
        foreach ($this->roles($merId) as $r) {
            if ($r['role_key'] === $roleKey) return $r;
        }
        return null;
    }

    /**
     * 保存商户自建角色（2026-12-20：委托 MerchantRoleService，严格校验）
     * 与旧实现的差异：红线码/未知码不再「静默丢弃」，改为 400 整单拒绝并回传被拒码；
     * role_key 生成规则改为 c_<mer_id>_<seq>；同名去重；平台模板只读（403 TEMPLATE_READONLY）。
     * @return array 角色行 + synced_staff
     */
    public function saveRole(int $merId, array $data, int $operatorUid): array
    {
        if ($merId <= 0) throw new ValidateException('商户参数错误');
        if (!$this->roleTableReady()) throw new ValidateException('权限模板表尚未初始化，请联系平台');
        /** @var \app\common\services\meishida\MerchantRoleService $roleSvc */
        $roleSvc = app()->make(\app\common\services\meishida\MerchantRoleService::class);
        try {
            return $roleSvc->save($merId, [
                'role_key' => trim((string)($data['role_key'] ?? '')),
                'name' => trim((string)($data['name'] ?? '')),
                'intro' => (string)($data['intro'] ?? ''),
                'perms' => $data['perms'] ?? [],
                'status' => array_key_exists('status', $data) ? $data['status'] : 1,
            ], $operatorUid, 'merchant_admin');
        } catch (\app\common\services\v6write\V6WriteException $e) {
            // 旧 PC 路由（ValidateException 信封）兼容：把业务码拼进文案，前端能看到原因
            throw new ValidateException($e->getMessage());
        }
    }

    /** 删除商户自建角色（仍有员工引用则拒绝；平台模板不可删） */
    public function deleteRole(int $merId, string $roleKey): void
    {
        if ($merId <= 0) throw new ValidateException('商户参数错误');
        if (!$this->roleTableReady()) throw new ValidateException('权限模板表尚未初始化');
        /** @var \app\common\services\meishida\MerchantRoleService $roleSvc */
        $roleSvc = app()->make(\app\common\services\meishida\MerchantRoleService::class);
        try {
            $roleSvc->delete($merId, $roleKey, 0, 'merchant_admin');
        } catch (\app\common\services\v6write\V6WriteException $e) {
            throw new ValidateException($e->getMessage());
        }
    }

    // ==================================================================
    // 员工列表（在既有 listStaff 结果上补权限字段）
    // ==================================================================

    /**
     * @param array $base listStaff() 的返回 ['count'=>int,'list'=>array]
     */
    public function enrichStaffList(array $base, int $merId = 0): array
    {
        $list = $base['list'] ?? [];
        if (!$list) return $base;
        $uids = array_values(array_filter(array_map(static fn($r) => (int)($r['uid'] ?? 0), $list)));
        $permRows = [];
        if ($uids) {
            $cols = $this->permColumnReady()
                ? 'uid,role,role_key,perms_json,perm_version,perm_update_time,perm_operator'
                : 'uid,role';
            $q = Db::name(self::STAFF)->whereIn('uid', $uids);
            if ($merId > 0) $q->where('mer_id', $merId);
            $rows = $q->field($cols)->select()->toArray();
            foreach ($rows as $r) $permRows[(int)$r['uid']] = $r;
        }
        foreach ($list as &$row) {
            $uid = (int)($row['uid'] ?? 0);
            $pr = $permRows[$uid] ?? ['uid' => $uid, 'role' => (int)($row['role'] ?? 0)];
            $snap = $this->perm()->permsOfRow($pr);
            $row['role_key'] = $snap['role_key'];
            $row['role_name'] = $this->roleName($snap['role_key'], (int)($row['role'] ?? 0), $merId);
            $row['perms'] = $snap['perms'];
            $row['perm_count'] = count($snap['perms']);
            $row['is_owner'] = $snap['is_owner'];
            $row['editable'] = !$snap['is_owner'];
            $row['perm_version'] = $snap['perm_version'];
            $row['perm_update_time'] = (string)($pr['perm_update_time'] ?? '');
            $row['caps'] = $snap['caps'];
        }
        unset($row);
        $base['list'] = $list;
        return $base;
    }

    /**
     * role_key → 中文角色名
     * 2026-12-20：新增 $merId（缺省 0 = 只查平台模板）；自定义角色必须带 merId 才能命中名称。
     */
    public function roleName(string $roleKey, int $role = 0, int $merId = 0): string
    {
        try {
            /** @var \app\common\services\meishida\MerchantRoleService $roleSvc */
            $roleSvc = app()->make(\app\common\services\meishida\MerchantRoleService::class);
            $hit = $roleSvc->findByKey($merId, $roleKey);
            if ($hit && (string)($hit['name'] ?? '') !== '') return (string)$hit['name'];
        } catch (\Throwable $e) {
            // 回落旧口径
        }
        $tpl = $this->roleByKey($roleKey);
        if ($tpl) return $tpl['name'];
        if ($role === 1 || $roleKey === 'owner') return '店主';
        return '未配置权限';
    }

    // ==================================================================
    // 写：员工权限
    // ==================================================================

    /**
     * 保存员工权限快照
     * @param array $staffRow 目标员工行（必须属于本店）
     * @return array 保存后快照
     */
    public function saveStaffPerms(array $staffRow, array $rawPerms, string $roleKey, int $operatorUid, string $reason = ''): array
    {
        $merId = (int)($staffRow['mer_id'] ?? 0);
        $uid = (int)($staffRow['uid'] ?? 0);
        if ($merId <= 0 || $uid <= 0) throw new ValidateException('员工参数错误');
        // 店主行拒绝任何降权写入（不可剥夺）
        if ((int)($staffRow['role'] ?? 0) === 1 || (string)($staffRow['role_key'] ?? '') === 'owner') {
            throw new ValidateException('店主权限不可修改（店主天然拥有全部权限）');
        }
        $clean = $this->perm()->sanitize($rawPerms);
        // 模板只做"预填来源"：传了 role_key 且未传 perms 时按模板展开
        if (!$clean['perms'] && $roleKey !== '') {
            $tpl = $this->roleByKey($roleKey, $merId);
            if ($tpl) {
                $clean = $this->perm()->sanitize($tpl['perms']);
            }
        }
        if ($roleKey === '') {
            $roleKey = $this->guessRoleKey($clean['perms'], $merId);
        }
        if (!preg_match('/^(owner|operator|service|warehouse|viewer|c_[0-9a-zA-Z]{6,29})$/', $roleKey)) {
            $roleKey = 'viewer';
        }
        if ($roleKey === 'owner') throw new ValidateException('店主角色不可授予子账号');

        $before = $this->perm()->decodePerms($staffRow['perms_json'] ?? '');
        $payload = [
            'role_key' => $roleKey,
            'perms_json' => json_encode($clean['perms'], JSON_UNESCAPED_UNICODE),
            'perm_update_time' => date('Y-m-d H:i:s'),
            'perm_operator' => $operatorUid,
        ];
        if ($this->permColumnReady()) {
            $payload['perm_version'] = Db::raw('perm_version + 1');
            Db::name(self::STAFF)->where('id', (int)$staffRow['id'])->update($payload);
        } else {
            // DDL 未执行（理论上不会）：不写新列，避免 SQL 报错
            unset($payload['role_key'], $payload['perms_json'], $payload['perm_update_time'], $payload['perm_operator']);
        }
        // 变更流水：旧码集→新码集（reason 截断 255）
        $diff = '旧[' . implode(',', array_slice($before, 0, 60)) . ']→新[' . implode(',', array_slice($clean['perms'], 0, 60)) . ']';
        $this->perm()->tryLog($merId, $uid, 'perm', $operatorUid, $reason !== '' ? $reason : $diff);
        // 写完立刻让请求内快照失效：同一请求里紧接着回读/判权时看到的是新权限（swoole 常驻也安全）
        $this->perm()->forgetMemo();
        return [
            'uid' => $uid,
            'mer_id' => $merId,
            'role_key' => $roleKey,
            'perms' => $clean['perms'],
            'removed' => $clean['removed'],
        ];
    }

    /** 按码集反猜最接近的模板 key（用于 UI 回显/统计；不影响判权） */
    public function guessRoleKey(array $perms, int $merId = 0): string
    {
        $best = 'viewer';
        $bestScore = -1;
        foreach ($this->roles($merId) as $tpl) {
            if (!empty($tpl['is_owner'])) continue;
            $tplPerms = $tpl['perms'];
            $inter = count(array_intersect($perms, $tplPerms));
            $union = count(array_unique(array_merge($perms, $tplPerms)));
            $score = $union > 0 ? $inter / $union : 0;
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $tpl['role_key'];
            }
        }
        return $best;
    }

    /** 停用/启用员工（软删；店主行拒绝） */
    public function setStaffStatus(array $staffRow, int $status, int $operatorUid): void
    {
        if ((int)($staffRow['role'] ?? 0) === 1) throw new ValidateException('店主不可停用');
        $status = $status === 1 ? 1 : 0; // 1=启用 0=停用
        Db::name(self::STAFF)->where('id', (int)$staffRow['id'])->update([
            'is_del' => $status ? 0 : 1,
            'perm_update_time' => $this->permColumnReady() ? date('Y-m-d H:i:s') : null,
        ]);
        $this->perm()->tryLog(
            (int)$staffRow['mer_id'],
            (int)$staffRow['uid'],
            $status ? 'enable' : 'disable',
            $operatorUid,
            $status ? '恢复启用' : '停用'
        );
    }

    /** 新建员工后写入默认权限（老板拍板：product.view + product.edit） */
    public function initNewStaffPerms(int $merId, int $uid, int $operatorUid, array $perms = [], string $roleKey = ''): array
    {
        $row = Db::name(self::STAFF)->where('mer_id', $merId)->where('uid', $uid)->find();
        if (!$row) throw new ValidateException('员工不存在');
        $use = $perms ?: MerchantPermService::DEFAULT_STAFF_PERMS;
        return $this->saveStaffPerms($row, $use, $roleKey, $operatorUid, '新建员工默认权限');
    }

    /** 取本店某员工行（含已停用行用于恢复） */
    public function staffOf(int $merId, int $uid, bool $includeDeleted = false): ?array
    {
        if ($merId <= 0 || $uid <= 0) return null;
        $q = Db::name(self::STAFF)->where('mer_id', $merId)->where('uid', $uid);
        if (!$includeDeleted) $q->where('is_del', 0);
        $row = $q->find();
        return $row ?: null;
    }

    /** 员工数（按角色统计，用于"删角色前校验"） */
    public function countByRoleKey(int $merId, string $roleKey): int
    {
        try {
            return (int)Db::name(self::STAFF)->where('mer_id', $merId)->where('role_key', $roleKey)->where('is_del', 0)->count();
        } catch (\Throwable $e) {
            return 0;
        }
    }
}
