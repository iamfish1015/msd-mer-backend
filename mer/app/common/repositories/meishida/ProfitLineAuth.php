<?php
// +----------------------------------------------------------------------
// | 每食达 V4.1 合作线：权限判定（平台超管/运营 role21/只读 role22/代理；商户主账号/员工）
// | 口径：02-API契约.md §0.3；服务端二次校验，不信任前端；按钮显隐用 can 映射
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use app\common\services\meishida\MerchantPermService;

class ProfitLineAuth
{
    public const ROLE_SUPER = 'super';
    public const ROLE_OPS = 'ops';
    public const ROLE_VIEWER = 'viewer';
    public const ROLE_AGENT = 'agent';
    public const ROLE_NONE = 'none';

    /** 动作 → 所需能力：view/write/audit/export/pending/appeal */
    public const ACTION_CAP = [
        'table' => 'view', 'overview' => 'view', 'plan' => 'view',
        'changeLst' => 'view', 'changeDetail' => 'view', 'logs' => 'view', 'legacy' => 'view',
        'billLst' => 'view', 'billSummary' => 'view', 'billDetail' => 'view',
        'distributors' => 'write', 'precheck' => 'write', 'save' => 'write',
        'withdraw' => 'write', 'remind' => 'write', 'rollback' => 'write',
        'changePrefill' => 'write', 'changeScript' => 'write',
        'audit' => 'audit',
        'billExport' => 'export',
        'pendingLst' => 'pending', 'pendingHandle' => 'pending',
        'appealLst' => 'appeal', 'appealHandle' => 'appeal',
    ];

    /**
     * V5.1 P0：商户动作 → 权限码（02 §六：ProfitLineAuth::merchantCanMap 改为读码）
     * 红线码 profit.confirm / profit.line.edit 只有店主（role=1）能通过（MerchantPermService 红线双闸）。
     * profit.export 缺省不授予（P2 才开）。
     */
    public const MERCHANT_CAP_CODE = [
        'view' => 'profit.view',
        'bill_view' => 'profit.bill.view',
        'export' => 'profit.export',
        'write' => 'profit.line.edit',
        'edit' => 'profit.line.edit',
        'confirm' => 'profit.confirm',
        'add_line' => 'profit.line.edit',
        'delete_line' => 'profit.line.edit',
        'pending' => 'profit.confirm',
        'appeal' => 'profit.confirm',
        'audit' => 'profit.line.edit',
    ];

    /**
     * 归一化平台后台操作者（来源：AdminTokenMiddleware 注入的 adminInfo + Request::adminId）
     * @param array|object $admin
     */
    public static function normalizeAdmin($admin): array
    {
        $a = is_object($admin) ? get_object_vars($admin) : (array)$admin;
        if ($admin instanceof \ArrayAccess) {
            $a = [];
            foreach (['admin_id', 'account', 'level', 'roles', 'is_agent'] as $k) {
                $a[$k] = $admin[$k] ?? null;
            }
        }
        $rolesRaw = $a['roles'] ?? [];
        if (is_string($rolesRaw)) {
            $roles = array_values(array_filter(array_map('intval', explode(',', $rolesRaw))));
        } elseif (is_array($rolesRaw)) {
            $roles = array_values(array_map('intval', $rolesRaw));
        } else {
            $roles = [];
        }
        return [
            'admin_id' => (int)($a['admin_id'] ?? $a['id'] ?? 0),
            'account' => (string)($a['account'] ?? $a['username'] ?? ''),
            'level' => (int)($a['level'] ?? 1),
            'roles' => $roles,
            'is_agent' => (int)($a['is_agent'] ?? 0),
        ];
    }

    public static function adminRole(array $admin): string
    {
        if (!empty($admin['is_agent'])) {
            return self::ROLE_AGENT;
        }
        if ((int)($admin['level'] ?? 1) === 0) {
            return self::ROLE_SUPER;
        }
        $roles = $admin['roles'] ?? [];
        if (in_array(21, $roles, true)) {
            return self::ROLE_OPS;
        }
        if (in_array(22, $roles, true)) {
            return self::ROLE_VIEWER;
        }
        return self::ROLE_NONE;
    }

    public static function roleLabel(string $role): string
    {
        $map = [
            self::ROLE_SUPER => '超管',
            self::ROLE_OPS => '平台运营',
            self::ROLE_VIEWER => '只读账号',
            self::ROLE_AGENT => '区域/代理',
            self::ROLE_NONE => '无权限',
        ];
        return $map[$role] ?? $role;
    }

    public static function adminCan(array $admin, string $cap): bool
    {
        $role = self::adminRole($admin);
        if ($role === self::ROLE_SUPER) {
            return true;
        }
        if ($role === self::ROLE_OPS) {
            return in_array($cap, ['view', 'write', 'export', 'pending', 'appeal'], true);
        }
        if ($role === self::ROLE_VIEWER) {
            $cfg = ProfitLineRules::cfgAll();
            if (($cfg['role22_mode'] ?? 'readonly') === 'promotion_only') {
                return false;
            }
            return $cap === 'view';
        }
        return false;
    }

    /** 平台侧动作校验；失败抛 403（error_code 区分超管/只读/代理/无权限） */
    public static function assertAdmin(array $admin, string $action): void
    {
        $cap = self::ACTION_CAP[$action] ?? 'view';
        if (self::adminCan($admin, $cap)) {
            return;
        }
        $role = self::adminRole($admin);
        if ($role === self::ROLE_AGENT) {
            throw ProfitLineException::fail('V4_FORBIDDEN_AGENT', '区域/代理账号不可访问平台分润', 403);
        }
        if ($role === self::ROLE_NONE) {
            throw ProfitLineException::fail('V4_FORBIDDEN', '没有权限访问', 403);
        }
        if ($role === self::ROLE_VIEWER) {
            throw ProfitLineException::fail('V4_FORBIDDEN_VIEWER', '只读账号不可执行该操作', 403);
        }
        if ($role === self::ROLE_OPS && $cap === 'audit') {
            throw ProfitLineException::fail('V4_FORBIDDEN_SUPER_ONLY', '仅超管可审核/确认回退', 403);
        }
        throw ProfitLineException::fail('V4_FORBIDDEN', '没有权限访问', 403);
    }

    /** overview.data.can 映射（FE 按钮显隐） */
    public static function adminCanMap(array $admin): array
    {
        return [
            'view' => self::adminCan($admin, 'view'),
            'write' => self::adminCan($admin, 'write'),
            'audit' => self::adminCan($admin, 'audit'),
            'withdraw' => self::adminCan($admin, 'write'),
            'remind' => self::adminCan($admin, 'write'),
            'rollback' => self::adminCan($admin, 'write'),
            'export' => self::adminCan($admin, 'export'),
            'pending' => self::adminCan($admin, 'pending'),
            'appeal' => self::adminCan($admin, 'appeal'),
            'precheck' => self::adminCan($admin, 'write'),
            'distributors' => self::adminCan($admin, 'write'),
        ];
    }

    /** 归一化商户身份（PC：merchant_admin；小程序：merchant_staff.role=1 管理员） */
    public static function normalizeMerchant(array $ctx): array
    {
        return [
            'mer_id' => (int)($ctx['mer_id'] ?? 0),
            // V5.1 P0：小程序员工 uid（P0 判权用；PC 主账号为 0）
            'uid' => (int)($ctx['uid'] ?? 0),
            'admin_id' => (int)($ctx['admin_id'] ?? 0),
            'account' => (string)($ctx['account'] ?? ''),
            'name' => (string)($ctx['name'] ?? ''),
            'level' => (int)($ctx['level'] ?? 1),
            'source' => (string)($ctx['source'] ?? 'pc'),
        ];
    }

    public static function merchantIsOwner(array $merchant): bool
    {
        return (int)($merchant['level'] ?? 1) === 0;
    }

    /**
     * V5.1 P0：商户能力判定（读码）
     * 店主（level=0 / role=1）→ 全权（与现状逐字一致）；
     * 小程序员工 → MerchantPermService::can(uid, 码, mer_id)（fail-closed）；
     * PC 子账号（level>0）→ P0 未启用 → false。
     */
    public static function merchantCan(array $merchant, string $cap): bool
    {
        if (self::merchantIsOwner($merchant)) return true;
        $code = self::MERCHANT_CAP_CODE[$cap] ?? '';
        if ($code === '') return false;
        $uid = (int)($merchant['uid'] ?? 0);
        if ($uid > 0 && (string)($merchant['source'] ?? '') === 'miniapp') {
            try {
                return app()->make(MerchantPermService::class)->can($uid, $code, (int)$merchant['mer_id']);
            } catch (\Throwable $e) {
                return false;
            }
        }
        return false;
    }

    /** 商户动作：view / edit（保存/确认/已读）/ export / appeal */
    public static function assertMerchant(array $merchant, string $action): void
    {
        if ((int)($merchant['mer_id'] ?? 0) <= 0) {
            throw ProfitLineException::fail('V4_NOT_FOUND', '未绑定商户', 404);
        }
        $cap = self::ACTION_CAP[$action] ?? $action;
        if (self::merchantCan($merchant, $cap)) return;
        $code = self::MERCHANT_CAP_CODE[$cap] ?? '';
        $name = $code !== '' && isset(MerchantPermService::CATALOG[$code])
            ? MerchantPermService::CATALOG[$code]['name'] : '分润';
        // 文案保留「无此权限」关键词（前端只读降级/客服排障靠它）
        throw ProfitLineException::fail(
            'MERCHANT_PERM_DENIED',
            '无此权限：「' . $name . '」。请让店主在『员工与权限』里勾选后重试。',
            403,
            ['missing' => $code]
        );
    }

    public static function merchantCanMap(array $merchant): array
    {
        return [
            'view' => self::merchantCan($merchant, 'view'),
            'bill_view' => self::merchantCan($merchant, 'bill_view'),
            'edit' => self::merchantCan($merchant, 'edit'),
            'confirm' => self::merchantCan($merchant, 'confirm'),
            'add_line' => self::merchantCan($merchant, 'add_line'),
            'delete_line' => self::merchantCan($merchant, 'delete_line'),
            'export' => self::merchantCan($merchant, 'export'),
            'appeal' => self::merchantCan($merchant, 'appeal'),
        ];
    }
}
