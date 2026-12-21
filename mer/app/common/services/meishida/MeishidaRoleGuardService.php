<?php
// +----------------------------------------------------------------------
// | 每食达：角色工作台守卫（O-59）
// | 说明：仅校验角色，不做数据读写；非角色返回 ROLE_REQUIRED + 申请引导
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use think\facade\Db;

class MeishidaRoleGuardService
{
    public function deny(int $uid, string $role, string $label): ?array
    {
        if ($this->has($uid, $role)) {
            return null;
        }
        return [
            'code' => 'ROLE_REQUIRED',
            'role' => $role,
            'label' => $label,
            // O-62：role-apply 仅支持服务商/团长；推广员/分销员改跳推广中心（可开通推广员）
            'apply_url' => $this->applyUrl($role),
        ];
    }

    private function applyUrl(string $role): string
    {
        if ($role === 'promoter' || $role === 'distributor') {
            return '/pages/meishida-distribution/promoter';
        }
        return '/pages/meishida-distribution/role-apply?role=' . $role;
    }

    public function has(int $uid, string $role): bool
    {
        if ($uid <= 0) {
            return false;
        }
        switch ($role) {
            case 'leader':
                return Db::name('meishida_leader_profile')
                        ->where('uid', $uid)->where('status', 1)->where('is_del', 0)->count() > 0
                    || Db::name('meishida_role_apply')
                        ->where('uid', $uid)->where('role_key', 'leader')->where('status', 1)->count() > 0;
            case 'service_provider':
                return Db::name('meishida_role_binding')
                        ->where('uid', $uid)->where('role_key', 'service_provider')
                        ->where('status', 1)->where('is_del', 0)->count() > 0
                    || Db::name('meishida_merchant_owner')
                        ->where('owner_uid', $uid)->where('owner_type', 'service_provider')
                        ->where('status', 1)->where('is_del', 0)->count() > 0;
            case 'promoter':
                return Db::name('meishida_promoter')
                        ->where('uid', $uid)->where('status', 1)->count() > 0
                    || Db::name('meishida_role_apply')
                        ->where('uid', $uid)->where('role_key', 'promoter')->where('status', 1)->count() > 0;
            case 'distributor':
                return Db::name('meishida_role_binding')
                    ->where('uid', $uid)->where('role_key', 'salesman')
                    ->where('status', 1)->where('is_del', 0)->count() > 0;
        }
        return false;
    }
}

