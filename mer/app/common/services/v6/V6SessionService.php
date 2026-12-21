<?php
// +----------------------------------------------------------------------
// | 每食达 V6/M6 · 会话聚合（复用现有 token，不新建会话表）
// +----------------------------------------------------------------------
// | 平台：eb_system_admin(level=0 超管 / level>=1 角色) + eb_system_role.rules → perms/menus
// | 商户：eb_merchant_admin(+uid) + eb_meishida_merchant_staff(role_key/perms_json/is_owner)
// |       + eb_meishida_merchant_role(5 模板) → perms/menus
// | 缺数据一律 null/[] + degraded 声明（禁止 0/假值兜底）；时区 Asia/Shanghai。
// +----------------------------------------------------------------------

namespace app\common\services\v6;

class V6SessionService
{
    /** 平台端会话 */
    public function platform(array $admin, array $payload = []): array
    {
        /** @var V6PlatformPermService $permSvc */
        $permSvc = app()->make(V6PlatformPermService::class);
        $degraded = [];

        $adminId = (int)($admin['admin_id'] ?? 0);
        $isSuper = (int)($admin['level'] ?? 1) === 0;
        $isAgent = (int)($admin['is_agent'] ?? 0) === 1;

        $perms = $permSvc->codesForAdmin($admin);
        $menuInfo = $permSvc->menusForAdmin($admin);
        $menus = (array)($menuInfo['list'] ?? []);
        if (!$menus) {
            $degraded[] = 'menus';
        }
        // 头像真源缺失（eb_system_admin 无 avatar/head_pic 列）→ null + degraded
        $degraded[] = 'avatar';

        $name = trim((string)($admin['real_name'] ?? ''));
        if ($name === '') {
            $name = (string)($admin['account'] ?? '');
        }

        return [
            'scope' => 'platform',
            'id' => $adminId,
            'admin_id' => $adminId,
            'account' => (string)($admin['account'] ?? ''),
            'name' => $name,
            'avatar' => null,
            'is_super' => $isSuper,
            'is_agent' => $isAgent,
            'level' => (int)($admin['level'] ?? 1),
            'roles' => V6Support::toArray($admin['roles'] ?? ''),
            'perms' => $perms,
            'perms_count' => count($perms),
            'menus' => $menus,
            'menus_total' => (int)($menuInfo['total'] ?? count($menus)),
            'menus_truncated' => (bool)($menuInfo['truncated'] ?? false),
            'perm_mode' => 'route_to_code_v1',
            'perm_version' => 1,
            'red_line' => V6PlatformPermService::RED_LINE_CODES,
            'exp' => (int)($payload['exp'] ?? 0),
            'server_time' => V6Support::nowString(),
            'timezone' => V6Support::TZ,
            'degraded' => array_values(array_unique($degraded)),
            'degraded_detail' => $this->detailOf(['avatar' => 'eb_system_admin 无头像字段（真源缺失），前端显示默认头像', 'menus' => '当前角色未命中任何可用菜单节点'], $degraded),
        ];
    }

    /** 商户端会话 */
    public function merchant(array $ctx, array $payload = []): array
    {
        /** @var V6MerchantContextService $ctxSvc */
        $ctxSvc = app()->make(V6MerchantContextService::class);
        $degraded = [];

        $admin = (array)($ctx['admin'] ?? []);
        $merchant = (array)($ctx['merchant'] ?? []);
        $staff = (array)($ctx['staff'] ?? []);
        $adminId = (int)($admin['merchant_admin_id'] ?? 0);
        $merId = (int)($ctx['mer_id'] ?? 0);
        $isOwner = !empty($ctx['is_owner']);

        $perms = (array)($ctx['perms'] ?? []);
        $menus = $ctxSvc->menus($ctx);
        if (!$menus) {
            $degraded[] = 'menus';
        }
        $degraded[] = 'avatar';

        $name = trim((string)($admin['real_name'] ?? ''));
        if ($name === '') {
            $name = (string)($admin['account'] ?? '');
        }

        // 店铺信息（金额口径：含运费不含税）
        $merName = (string)($merchant['mer_name'] ?? '');

        // 员工身份真源缺失的边界：有 uid 但 staff 行不存在 → 退化为 level 判定并声明
        if ((int)($ctx['uid'] ?? 0) > 0 && empty($staff)) {
            $degraded[] = 'staff_row';
        }
        if ((int)($admin['uid'] ?? 0) <= 0 && !$isOwner) {
            $degraded[] = 'uid_unbound';
        }

        return [
            'scope' => 'merchant',
            'id' => $adminId,
            'merchant_admin_id' => $adminId,
            'mer_id' => $merId,
            'mer_name' => $merName,
            'uid' => (int)($ctx['uid'] ?? 0),
            'account' => (string)($admin['account'] ?? ''),
            'name' => $name,
            'avatar' => null,
            'is_owner' => $isOwner,
            'role_key' => (string)($ctx['role_key'] ?? ''),
            'role_name' => (string)($ctx['role_name'] ?? ''),
            'level' => (int)($admin['level'] ?? 1),
            'perms' => $perms,
            'perms_count' => count($perms),
            'menus' => $menus,
            'perm_mode' => (string)($ctx['perm_mode'] ?? 'v2'),
            'perm_enforce' => (int)($ctx['perm_enforce'] ?? 1),
            'exp' => (int)($payload['exp'] ?? 0),
            'server_time' => V6Support::nowString(),
            'timezone' => V6Support::TZ,
            'degraded' => array_values(array_unique($degraded)),
            'degraded_detail' => $this->detailOf([
                'avatar' => 'eb_merchant_admin 无头像字段（真源缺失），前端显示默认头像',
                'menus' => '当前权限码未命中任何商户端页面映射',
                'staff_row' => '账号有 uid 但 eb_meishida_merchant_staff 无对应行，权限按主账号等级判定',
                'uid_unbound' => 'eb_merchant_admin.uid 未回填，无法按员工权限码判定（fail-closed 空码集）',
            ], $degraded),
        ];
    }

    /** 只保留实际命中 degraded 的说明，避免前端把所有解释都当降级 */
    private function detailOf(array $all, array $degraded): array
    {
        $out = [];
        foreach ($degraded as $key) {
            if (isset($all[$key])) {
                $out[$key] = $all[$key];
            }
        }
        return $out;
    }
}
