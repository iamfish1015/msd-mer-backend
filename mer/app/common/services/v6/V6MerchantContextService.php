<?php
// +----------------------------------------------------------------------
// | 每食达 M6 · 商户端身份/权限解析（复用 eb_merchant_admin + uid + staff + role 模板）
// +----------------------------------------------------------------------
// | 真源链（与 MerchantIdentityService 完全一致，不另造会话）：
// |   token(CoreAuthTokenService, guard=merchant) → jti[0]=merchant_admin_id
// |   → eb_merchant_admin(level, uid, mer_id) → eb_merchant(mer_name, status)
// |   → eb_meishida_merchant_staff(uid+mer_id: role_key/perms_json/is_owner)
// |   → eb_meishida_merchant_role(5 模板，缺行时用 MerchantPermService::PRESET_ROLES 兜底)
// | 判权：店主(level=0 或 staff.is_owner=1) → 全量可授予码；员工 → perms_json（解析失败 fail-closed）
// | 注意：不复用 MerchantPermService::canPc()——它按 P0 假设「PC 只有 level=0」，会把新员工账号一律拒；
// |       这里按 V6 真实身份链判定（演练已用 mer40 只读员工实号验证）。
// +----------------------------------------------------------------------

namespace app\common\services\v6;

use app\common\services\meishida\MerchantPermService;
use think\facade\Db;

class V6MerchantContextService
{
    /**
     * 解析商户上下文（不再二次校验 token；调用方已由 V6MerchantAuthMiddleware 校验）
     * @return array{ok:bool,error?:string,admin?:array,merchant?:array,staff?:array,uid:int,mer_id:int,is_owner:bool,role_key:string,role_name:string,perms:array}
     */
    public function resolve(int $merchantAdminId): array
    {
        $fail = ['ok' => false, 'error' => 'merchant_context_unavailable', 'perms' => [], 'is_owner' => false, 'role_key' => '', 'role_name' => '', 'uid' => 0, 'mer_id' => 0];
        try {
            $admin = Db::name('merchant_admin')->where('merchant_admin_id', $merchantAdminId)->find();
        } catch (\Throwable $e) {
            return $fail;
        }
        if (!$admin) {
            return array_merge($fail, ['error' => 'merchant_admin_not_found']);
        }
        $merId = (int)$admin['mer_id'];
        $uid = (int)($admin['uid'] ?? 0);

        $merchant = null;
        try {
            $merchant = Db::name('merchant')->where('mer_id', $merId)->find();
        } catch (\Throwable $e) {
            $merchant = null;
        }
        if (!$merchant) {
            return array_merge($fail, ['error' => 'merchant_not_found', 'mer_id' => $merId]);
        }

        /** @var MerchantPermService $permSvc */
        $permSvc = app()->make(MerchantPermService::class);

        $staff = null;
        if ($uid > 0) {
            try {
                $staff = $permSvc->staffRow($uid, $merId);
            } catch (\Throwable $e) {
                $staff = null;
            }
        }

        // 店主判定：admin.level=0（历史主账号）或 staff.is_owner=1（新身份链）
        $isOwner = ((int)$admin['level'] === 0) || ((int)($staff['is_owner'] ?? 0) === 1);

        $roleKey = (string)($staff['role_key'] ?? '');
        if ($roleKey === '') {
            $roleKey = $isOwner ? 'owner' : '';
        }

        // 码集
        if ($isOwner) {
            $perms = $permSvc->grantableCodes();
        } elseif ($staff) {
            $rawPerms = $staff['perms_json'] ?? null;
            $perms = $permSvc->decodePerms($rawPerms);
            // 快照优先：perms_json 是合法 JSON（含 '[]'）就以此为准；只有 NULL/空串（历史未迁移）才用角色模板兜底。
            // 这样「员工被店主取消全部权限」= '[]' = 空码集 fail-closed，不会被模板悄悄放回来。
            $hasSnapshot = is_string($rawPerms) && trim($rawPerms) !== '';
            // 兼容店主全权标记 "__ALL__"（MerchantPermService::ALL）：
            // 生产存在「role_key=owner + perms_json=["__ALL__"] + is_owner=0」的历史员工行，
            // 旧 MerchantPermService::canWithRow 对 ALL 是放行的；V6 必须同语义（否则会把店主类账号误判成空码集）。
            if (in_array(MerchantPermService::ALL, $perms, true)) {
                $perms = $permSvc->grantableCodes();
                $hasSnapshot = true;
            }
            if (!$hasSnapshot && $roleKey !== '') {
                $perms = $this->templatePerms($roleKey);
            }
            $perms = array_values(array_intersect($perms, $permSvc->grantableCodes()));
        } else {
            $perms = [];
        }

        $roleName = $this->roleName($roleKey, $isOwner);
        if ($roleName === '' && $roleKey !== '') {
            try {
                $roleName = (string)(Db::name('meishida_merchant_role')
                    ->where('mer_id', $merId)->where('role_key', $roleKey)->value('name') ?? '');
            } catch (\Throwable $e) {
                $roleName = '';
            }
        }

        return [
            'ok' => true,
            'admin' => $admin,
            'merchant' => $merchant,
            'staff' => $staff,
            'uid' => $uid,
            'mer_id' => $merId,
            'is_owner' => $isOwner,
            'role_key' => $roleKey,
            'role_name' => $roleName,
            'perms' => array_values(array_unique($perms)),
            'perm_mode' => $permSvc->mode(),
            'perm_enforce' => $permSvc->enforce() ? 1 : 0,
        ];
    }

    /** 模板兜底（DB 缺行时）；PERM 目录里的 owner 占位符要换成全量 */
    private function templatePerms(string $roleKey): array
    {
        $preset = MerchantPermService::PRESET_ROLES[$roleKey] ?? null;
        if (!$preset) return [];
        $perms = (array)($preset['perms'] ?? []);
        if (in_array(MerchantPermService::ALL, $perms, true)) {
            return app()->make(MerchantPermService::class)->grantableCodes();
        }
        return array_values(array_filter($perms, 'is_string'));
    }

    private function roleName(string $roleKey, bool $isOwner): string
    {
        if ($roleKey !== '' && isset(MerchantPermService::PRESET_ROLES[$roleKey])) {
            return (string)MerchantPermService::PRESET_ROLES[$roleKey]['name'];
        }
        return $isOwner ? '店主' : '';
    }

    /** 判权（fail-closed；红线码只对店主放行） */
    public function can(array $ctx, string $code): bool
    {
        try {
            $code = trim($code);
            if ($code === '') return false;
            $catalog = MerchantPermService::CATALOG;
            if (!isset($catalog[$code])) return false;
            if (empty($ctx['ok'])) return false;
            if (!empty($ctx['is_owner'])) return true;
            if (MerchantPermService::isRedLine($code)) return false;
            return in_array($code, (array)($ctx['perms'] ?? []), true);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * 商户端菜单（真源缺失：商户端没有菜单表，首版用「码→页面」静态映射，无码不出现）
     * 返回 [{code, path, name}]；degraded 由调用方在出空时声明。
     */
    public const MENU_MAP = [
        'workbench.view' => ['/merchant/home', '工作台'],
        'order.view' => ['/merchant/order/list', '订单管理'],
        'order.ship' => ['/merchant/order/list?status=0', '待发货'],
        'product.view' => ['/merchant/product/list', '商品管理'],
        'product.edit' => ['/merchant/product/edit', '商品编辑'],
        'product.price.edit' => ['/merchant/product/pricing', '价格与档位'],
        'after_sale.view' => ['/merchant/after-sale', '售后管理'],
        'delivery.view' => ['/merchant/logistics', '履约配送'],
        'delivery.print' => ['/merchant/print', '打单中心'],
        'kefu.view' => ['/merchant/kefu', '消息客服'],
        'profit.view' => ['/merchant/profit', '我的分润'],
        'profit.bill.view' => ['/merchant/profit/bill', '分润账单'],
        'staff.view' => ['/merchant/staff', '员工管理'],
        'shop.view' => ['/merchant/shop', '店铺设置'],
        'customer.view' => ['/merchant/customer', '客户管理'],
        'msg.view' => ['/merchant/notice', '站内通知'],
    ];

    public function menus(array $ctx): array
    {
        $perms = (array)($ctx['perms'] ?? []);
        if (!empty($ctx['is_owner'])) {
            $perms = app()->make(MerchantPermService::class)->grantableCodes();
            // 店主天然可见工作台
            $perms[] = 'workbench.view';
        }
        $out = [];
        foreach (self::MENU_MAP as $code => $item) {
            if (in_array($code, $perms, true)) {
                $out[] = ['code' => $code, 'path' => $item[0], 'name' => $item[1]];
            }
        }
        return $out;
    }
}
