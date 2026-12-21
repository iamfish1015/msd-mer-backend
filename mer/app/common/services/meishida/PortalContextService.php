<?php
// +----------------------------------------------------------------------
// | 每食达二开：商户商品录入站（sp.simadongpin.com）身份上下文
// | 判定顺序（D-802 修复后）：
// |   1) 显式绑定表 eb_meishida_portal_binding（权威，认领审核通过后写入）
// |   2) 手机号命中 eb_merchant_admin：
// |        · 唯一命中 → 商户管理员（可见本店成本价）
// |        · 多条命中 → 不猜，返回候选商户让用户选择并走认领（生产 11 个管理员共用同一手机号）
// |   3) uid 命中 eb_meishida_merchant_staff → 商户员工（仅录入权，不看成本价）
// |   4) 都没有 → 引导认领
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use app\common\model\system\merchant\Merchant;
use app\common\model\system\merchant\MerchantAdmin;
use think\facade\Db;

class PortalContextService
{
    /**
     * 组装前端渲染所需的身份上下文
     * @param array $tokenData JoinTokenService::resolve() 返回的数据
     */
    public function context(array $tokenData): array
    {
        $uid   = (int)($tokenData['uid'] ?? 0);
        $phone = (string)($tokenData['phone'] ?? '');

        // 0) 平台管理员（超管）
        if (!empty($tokenData['platform'])) {
            return [
                'uid'         => $uid,
                'phone'       => (string)($tokenData['account'] ?? $this->maskPhone($phone)),
                'account'     => (string)($tokenData['account'] ?? ''),
                'merchant'    => null,
                'platform'    => true,
                'role'        => 'platform',
                'role_name'   => '平台管理员',
                'staff_id'    => 0,
                'caps'        => $this->platformCaps(),
                'need_claim'  => false,
                'claim_state' => 0,
                'candidates'  => [],
            ];
        }

        $base = [
            'uid'         => $uid,
            'phone'       => $this->maskPhone($phone),
            'merchant'    => null,
            'platform'    => false,
            'role'        => '',
            'role_name'   => '',
            'staff_id'    => 0,
            'caps'        => $this->emptyCaps(),
            'need_claim'  => true,
            'claim_state' => 0,     // 0 未申请 1 待审 2 通过 3 驳回
            'candidates'  => [],    // 手机号命中多个商户时给前端选择
        ];

        // 0.5) 商户后台管理员（eb_merchant_admin）登录的 token：直接按记录绑店，避免同号歧义
        if (($tokenData['type'] ?? '') === 'merchant_admin' && !empty($tokenData['merchant_admin_id'])) {
            $ma = Db::name('merchant_admin')
                ->where('merchant_admin_id', (int)$tokenData['merchant_admin_id'])
                ->find();
            if ($ma && !empty($ma['mer_id'])) {
                return $this->bindMerchant($base, (int)$ma['mer_id'], 'admin', 'merchant_admin');
            }
        }

        // 1) 显式绑定（权威）
        $binding = Db::name('meishida_portal_binding')
            ->where('uid', $uid)
            ->where('status', 1)
            ->order('binding_id asc')
            ->find();
        if ($binding) {
            return $this->bindMerchant($base, (int)$binding['mer_id'], (string)$binding['role'], 'binding');
        }

        // 2) 手机号命中商户管理员：唯一才自动认
        if ($phone !== '') {
            try {
                $admins = MerchantAdmin::where('phone', $phone)
                    ->where('is_del', 0)
                    ->where('status', 1)
                    ->limit(20)
                    ->select();
            } catch (\Throwable $e) {
                // 兼容升级库旧结构（缺 is_del 列）：降级为只按状态过滤
                $admins = MerchantAdmin::where('phone', $phone)
                    ->where('status', 1)
                    ->limit(20)
                    ->select();
            }
            if ($admins && count($admins) === 1) {
                return $this->bindMerchant($base, (int)$admins[0]->mer_id, 'admin', 'phone');
            }
            if ($admins && count($admins) > 1) {
                // 多条命中：绝不猜，给候选让用户选
                $ids = [];
                foreach ($admins as $a) { $ids[] = (int)$a->mer_id; }
                $base['candidates'] = $this->merchantBrief($ids);
                $base['need_claim'] = true;
                $base['reason'] = 'phone_multi';
                $base['claim_state'] = $this->latestClaimState($uid);
                return $base;
            }
        }

        // 3) 商户员工
        try {
            $staff = Db::name('meishida_merchant_staff')
                ->where('uid', $uid)
                ->where('is_del', 0)
                ->find();
        } catch (\Throwable $e) {
            $staff = Db::name('meishida_merchant_staff')
                ->where('uid', $uid)
                ->find();
        }
        if ($staff && !empty($staff['mer_id'])) {
            return $this->bindMerchant($base, (int)$staff['mer_id'], 'staff', 'staff', (int)$staff['id'], (int)($staff['can_product'] ?? 0));
        }

        // 4) 未绑定
        $base['claim_state'] = $this->latestClaimState($uid);
        return $base;
    }

    /**
     * 商户管理员权限位
     */
    public function adminCaps(): array
    {
        return [
            'can_product' => 1, 'can_price' => 1, 'can_cost' => 1,
            'can_submit'  => 1, 'can_import' => 1, 'can_delete' => 1,
        ];
    }

    /**
     * 平台管理员权限位
     */
    public function platformCaps(): array
    {
        return $this->adminCaps();
    }

    /**
     * 商户员工权限位（2026-12-10 拍板：只给录入权，不看成本价）
     */
    public function staffCaps(int $canProduct): array
    {
        return [
            'can_product' => $canProduct ? 1 : 0,
            'can_price'   => 0,
            'can_cost'    => 0,
            'can_submit'  => $canProduct ? 1 : 0,
            'can_import'  => $canProduct ? 1 : 0,
            'can_delete'  => 0,
        ];
    }

    // ===== 内部 =====

    /**
     * 未绑定商户时的空权限位
     */
    private function emptyCaps(): array
    {
        return [
            'can_product' => 0, 'can_price' => 0, 'can_cost' => 0,
            'can_submit'  => 0, 'can_import' => 0, 'can_delete' => 0,
        ];
    }

    private function bindMerchant(array $base, int $merId, string $role, string $via, int $staffId = 0, int $canProduct = 0): array
    {
        if ($merId <= 0) {
            return $base;
        }
        $mer = Merchant::where('mer_id', $merId)->where('is_del', 0)->find();
        if (!$mer) {
            return $base;
        }
        $base['merchant'] = ['mer_id' => $merId, 'mer_name' => (string)$mer->mer_name];
        $base['need_claim'] = false;
        $base['bind_via'] = $via;
        if ($role === 'staff') {
            $base['role'] = 'staff';
            $base['role_name'] = '商户员工';
            $base['staff_id'] = $staffId;
            $base['caps'] = $this->staffCaps($canProduct);
        } else {
            $base['role'] = 'admin';
            $base['role_name'] = '商户管理员';
            $base['caps'] = $this->adminCaps();
        }
        return $base;
    }

    /**
     * @param int[] $merIds
     */
    private function merchantBrief(array $merIds): array
    {
        if (!$merIds) { return []; }
        $rows = Db::name('merchant')
            ->whereIn('mer_id', $merIds)
            ->where('is_del', 0)
            ->field('mer_id,mer_name')
            ->select()
            ->toArray();
        $out = [];
        foreach ($rows as $r) {
            $out[] = ['mer_id' => (int)$r['mer_id'], 'mer_name' => (string)$r['mer_name']];
        }
        return $out;
    }

    /**
     * 认领状态：eb_meishida_portal_claim.status 0 待审 / 1 通过 / 2 驳回
     * （D-802：认领已从 merchant_intention 迁到独立表，避免审核台误建商户）
     */
    private function latestClaimState(int $uid): int
    {
        $row = Db::name('meishida_portal_claim')
            ->where('uid', $uid)
            ->order('claim_id', 'desc')
            ->find();
        if (!$row) { return 0; }
        $status = (int)$row['status'];
        if ($status === 0) return 1;   // 待审
        if ($status === 1) return 2;   // 通过
        if ($status === 2) return 3;   // 驳回
        return 0;
    }

    private function maskPhone(string $phone): string
    {
        $len = strlen($phone);
        if ($len !== 11) return $phone;
        return substr($phone, 0, 3) . '****' . substr($phone, 7);
    }
}
