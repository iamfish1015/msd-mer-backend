<?php
// +----------------------------------------------------------------------
// | 每食达：角色快捷入口配置（D-3）
// | 表：eb_meishida_quick_entry；role_key = merchant/region/service_provider/leader
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Db;

class QuickEntryRepository
{
    const TABLE = 'meishida_quick_entry';

    const ROLES = [
        'merchant' => '商户经营',
        'region' => '区域合伙人',
        'service_provider' => '服务商',
        'leader' => '团长',
    ];

    const ICONS = [
        'box', 'chart', 'sliders', 'truck', 'shield', 'store', 'qr', 'receipt',
        'refund', 'users', 'user', 'gift', 'crown', 'wallet', 'history'
    ];

    /**
     * P2-2：商户快捷入口「页面 URL / 动作」→ 权限键，与小程序 pages/meishida/user.js
     * buildRoleBlocks() 的 canProduct / canDashboard / canInvite / canCrm / staffRole 口径一致。
     * 未登记的 URL 默认拒绝：平台新增商户入口时需本表与前端白名单同步登记，避免只读账号被越权露出。
     */
    const MERCHANT_ENTRY_PERMS = [
        '/pages/meishida-merchant/merchant-products' => 'product',
        '/pages/meishida-merchant/profit-flow' => 'dashboard',
        '/pages/meishida-merchant/delivery-config' => 'dashboard',
        '/pages/meishida-merchant/delivery-orders' => 'dashboard',
        '/pages/meishida-merchant/merchant-dashboard' => 'dashboard',
        '/pages/meishida-merchant/merchant-cert' => 'all',
        '/pages/meishida-merchant/merchant-profile' => 'all',
        '/pages/meishida-merchant/merchant-invite' => 'invite',
        '/pages/meishida-order/seller-orders' => 'all',
        '/pages/meishida-merchant/merchant-customers' => 'crm',
        '/pages/meishida-merchant/merchant-staff' => 'admin',
        '/pages/meishida-merchant/merchant-staff-profit' => 'admin',
        '/pages/meishida-merchant/merchant-sample-activity' => 'write',
        '/pages/meishida-member/index?role=merchant' => 'write',
    ];

    /** P2-2：无需页面 URL、以动作标识的商户入口（店铺码） */
    const MERCHANT_ACTION_PERMS = ['storecode' => 'all'];

    /** 小程序：启用的快捷入口，按角色分组（P2-2 商户角色按登录员工权限过滤后下发） */
    public function userList(string $roleKey = '', int $uid = 0): array
    {
        $query = Db::name(self::TABLE)->where('is_del', 0)->where('status', 1);
        if ($roleKey !== '') $query->where('role_key', $roleKey);
        $rows = $query->order('role_key asc,sort asc,id asc')->select()->toArray();
        $list = array_map([$this, 'format'], $rows);
        $list = $this->filterMerchantEntries($list, $this->merchantStaffPerms($uid));
        $byRole = [];
        foreach ($list as $item) {
            $byRole[$item['role_key']][] = $item;
        }
        return ['list' => $list, 'by_role' => $byRole];
    }

    /**
     * P2-2：当前登录员工的商户权限视图；非商户员工返回 null。
     *
     * scope-batch2（2026-12-20）：原口径 = `role asc,id asc` 第一条有效绑定（注释已承认与
     * MerchantProductRepository::staff() 同源），一账号多店时（uid18）按别家店的角色裁剪菜单
     * （可能把只读员工当店主展示写入口）。现统一走
     * MerchantProductRepository::scopedStaffRow()（fail-closed）：
     *   显式 mer_id > 唯一绑定 > 唯一店主店 > 否则 400 MERCHANT_AMBIGUOUS。
     * 契约保持：非商户员工仍返回 null（不展示商户入口）；真歧义原样抛出 400。
     * 注：本方法只决定「展示哪些入口」，后端写接口仍各自鉴权（未以此放宽）。
     */
    public function merchantStaffPerms(int $uid): ?array
    {
        if ($uid <= 0) return null;
        try {
            $row = app()->make(MerchantProductRepository::class)->scopedStaffRow($uid);
        } catch (ValidateException $e) {
            if (mb_strpos($e->getMessage(), 'MERCHANT_AMBIGUOUS') !== false) {
                throw $e;
            }
            return null;
        }
        $role = (int)$row['role'];
        $group = (string)($row['group_type'] ?? '');
        $isAdmin = $role === 1;
        $readonly = $role === 2;
        return [
            'role' => $role,
            'group' => $group,
            'readonly' => $readonly,
            'product' => $isAdmin || $group === 'operation',
            'invite' => $isAdmin || $group === 'sales',
            'dashboard' => $isAdmin || in_array($group, ['operation', 'finance'], true),
            'crm' => $isAdmin || in_array($group, ['operation', 'sales', 'service'], true),
            'admin' => $isAdmin,
            'write' => !$readonly,
        ];
    }

    /** P2-2：商户角色入口按权限裁剪（非商户员工不展示商户入口；未登记页面默认拒绝） */
    private function filterMerchantEntries(array $list, ?array $perms): array
    {
        return array_values(array_filter($list, function ($item) use ($perms) {
            if ((string)$item['role_key'] !== 'merchant') return true;
            if (!$perms) return false;
            $need = self::MERCHANT_ACTION_PERMS[(string)($item['action'] ?? '')] ?? null;
            if ($need === null) $need = self::MERCHANT_ENTRY_PERMS[(string)$item['url']] ?? null;
            if ($need === null) return false;
            return $need === 'all' || !empty($perms[$need]);
        }));
    }

    /** 平台：全部配置 */
    public function adminList(array $params): array
    {
        $query = Db::name(self::TABLE)->where('is_del', 0);
        if (!empty($params['role_key'])) $query->where('role_key', (string)$params['role_key']);
        if (!empty($params['keyword'])) {
            $kw = '%' . trim((string)$params['keyword']) . '%';
            $query->where(function ($q) use ($kw) {
                $q->whereLike('title', $kw)->whereOr('url', 'like', $kw);
            });
        }
        $count = (int)(clone $query)->count();
        $page = max(1, (int)($params['page'] ?? 1));
        $limit = min(200, max(1, (int)($params['limit'] ?? 100)));
        $rows = $query->order('role_key asc,sort asc,id asc')->page($page, $limit)->select()->toArray();
        return ['count' => $count, 'list' => array_map([$this, 'format'], $rows)];
    }

    /** 平台：新增/编辑 */
    public function save(array $data, int $id = 0): array
    {
        $roleKey = trim((string)($data['role_key'] ?? ''));
        if (!isset(self::ROLES[$roleKey])) throw new ValidateException('角色不合法');
        $title = trim((string)($data['title'] ?? ''));
        if ($title === '') throw new ValidateException('请填写名称');
        $url = trim((string)($data['url'] ?? ''));
        $action = trim((string)($data['action'] ?? ''));
        if (!in_array($action, ['', 'storecode'], true)) throw new ValidateException('动作不合法');
        if ($url === '' && $action === '') throw new ValidateException('请填写跳转地址或动作');
        if ($url !== '' && !preg_match('#^(/pages/|https?://)#', $url)) throw new ValidateException('跳转地址格式不正确');
        $iconKey = trim((string)($data['icon_key'] ?? 'chart'));
        if (!in_array($iconKey, self::ICONS, true)) $iconKey = 'chart';
        $now = date('Y-m-d H:i:s');
        $payload = [
            'role_key' => $roleKey,
            'title' => mb_substr($title, 0, 32),
            'icon_key' => $iconKey,
            'url' => mb_substr($url, 0, 255),
            'action' => $action,
            'sort' => (int)($data['sort'] ?? 0),
            'status' => (int)($data['status'] ?? 1) ? 1 : 0,
            'update_time' => $now,
        ];
        if ($id > 0) {
            if (!Db::name(self::TABLE)->where('id', $id)->where('is_del', 0)->find()) {
                throw new ValidateException('配置不存在');
            }
            Db::name(self::TABLE)->where('id', $id)->update($payload);
        } else {
            $payload['is_del'] = 0;
            $payload['create_time'] = $now;
            $id = (int)Db::name(self::TABLE)->insertGetId($payload);
        }
        return ['id' => $id];
    }

    public function toggle(int $id, int $status): void
    {
        if (!Db::name(self::TABLE)->where('id', $id)->where('is_del', 0)->find()) {
            throw new ValidateException('配置不存在');
        }
        Db::name(self::TABLE)->where('id', $id)->update([
            'status' => $status ? 1 : 0,
            'update_time' => date('Y-m-d H:i:s'),
        ]);
    }

    public function remove(int $id): void
    {
        if (!Db::name(self::TABLE)->where('id', $id)->where('is_del', 0)->find()) {
            throw new ValidateException('配置不存在');
        }
        Db::name(self::TABLE)->where('id', $id)->update([
            'is_del' => 1,
            'update_time' => date('Y-m-d H:i:s'),
        ]);
    }

    private function format(array $row): array
    {
        return [
            'id' => (int)$row['id'],
            'role_key' => (string)$row['role_key'],
            'role_name' => self::ROLES[$row['role_key']] ?? $row['role_key'],
            'title' => (string)$row['title'],
            'icon_key' => (string)$row['icon_key'],
            'url' => (string)$row['url'],
            'action' => (string)($row['action'] ?? ''),
            'sort' => (int)$row['sort'],
            'status' => (int)$row['status'],
        ];
    }
}
