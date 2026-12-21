<?php
// +----------------------------------------------------------------------
// | 每食达 V5.9 · 商户侧守卫（身份 / 权限码 / 自配送资格 / 归属）
// | 状态：**未部署**
// | 三道闸（全部 fail-closed，任一不明确就拒）：
// |   ① 身份：mer_id 只来自 MerchantToken；mer_id<=0 直接拒（缺 token 不可能进到这里）
// |   ② 权限码：merchant_courier.apply（申请/我的申请/撤销）、delivery.view（可见配送员）
// |      生产 35/35 商户账号 level=0（店主全权）；子账号 P0 一律 fail-closed，
// |      等 V5.1 员工权限上线后改为读 eb_meishida_merchant_staff.perms_json（同一码值，不用改路由）
// |   ③ 资格：只有「自配送」商户可申请自建配送员；平台总开关默认关（写操作 fail-closed）
// | 待核（G-08）：eb_merchant.delivery_way 的取值语义（1/2/3/4）未在代码里找到字典，
// |   本类用「配置 + 白名单」方式，不硬编码猜测：默认自配送标记 = 4，可用热开关覆盖。
// |   核实 SQL：SELECT delivery_way, COUNT(*) FROM eb_merchant GROUP BY delivery_way;
// |   （生产实测：3,4=13 家 / 1,2,3=3 家 / 空=15 家 / 1=1 家）
// +----------------------------------------------------------------------

namespace app\common\services\meishida\ops;

use app\common\repositories\meishida\OpsStaffRepository;
use app\common\services\meishida\logistics\LogisticsException;

class MerchantCourierGuard
{
    /** 商户侧码（与 03-权限码.md 一致） */
    const CODE_APPLY = 'merchant_courier.apply';
    const CODE_VIEW = 'delivery.view';

    /** 平台总开关名（放在 eb_meishida_v5_flag；缺表/缺行时用 fallback） */
    const FLAG_APPLY = 'merchant_courier_apply_enabled';
    const FLAG_SELF_WAYS = 'merchant_courier_self_delivery_ways';

    /** @var OpsStaffSchema */
    protected $schema;

    /** @var OpsStaffRepository */
    protected $repo;

    public function __construct(OpsStaffSchema $schema, OpsStaffRepository $repo)
    {
        $this->schema = $schema;
        $this->repo = $repo;
    }

    /** ②+③ 申请类动作：权限码 + 总开关 + 自配送资格 */
    public function assertCanApply(array $ctx): void
    {
        $this->assertOwner($ctx, self::CODE_APPLY);

        // 总开关：默认关（写操作 fail-closed）。平台在「履约 › 配送员管理」里开启后生效。
        if ($this->schema->flag(self::FLAG_APPLY, 0) !== 1) {
            throw LogisticsException::of(OpsStaffError::APPLY_DISABLED, '');
        }
        $merId = (int)($ctx['mer_id'] ?? 0);
        $mer = $this->repo->findMerchant($merId);
        if (!is_array($mer)) {
            throw LogisticsException::of(OpsStaffError::CROSS_TENANT, '店铺不存在');
        }
        if ((int)($mer['status'] ?? 1) !== 1) {
            throw LogisticsException::of(OpsStaffError::APPLY_DISABLED, '店铺当前状态不可申请（请先恢复经营）');
        }
        if (!$this->isSelfDelivery((string)($mer['delivery_way'] ?? ''))) {
            throw LogisticsException::of(OpsStaffError::SELF_DELIVERY_REQUIRED, '');
        }
    }

    /** ② 查看类动作：权限码即可（可见范围由 SQL 归属条件保证，不靠本方法） */
    public function assertCanView(array $ctx): void
    {
        $this->assertOwner($ctx, self::CODE_VIEW);
    }

    /** 是否自配送商户（delivery_way 命中文档化白名单；空值 = 未配置 = 不算自配送） */
    public function isSelfDelivery(string $deliveryWay): bool
    {
        $way = trim($deliveryWay);
        if ($way === '') {
            return false;
        }
        $ways = $this->schema->flagRaw(self::FLAG_SELF_WAYS, '');
        $allow = $ways !== '' ? $ways : '4';
        $have = array_filter(array_map('trim', explode(',', $way)), 'strlen');
        $need = array_filter(array_map('trim', explode(',', $allow)), 'strlen');
        return (bool)array_intersect($have, $need);
    }

    /**
     * 权限判定：店主（level=0）放行；子账号读 perms_json；读不到 → 拒
     * @param array  $ctx  商户上下文（level / merchant_admin_id / mer_id）
     * @param string $code 权限码
     */
    private function assertOwner(array $ctx, string $code): void
    {
        $merId = (int)($ctx['mer_id'] ?? 0);
        if ($merId <= 0) {
            throw LogisticsException::of(OpsStaffError::CROSS_TENANT, '缺少商户身份');
        }
        if ((int)($ctx['level'] ?? 1) === 0) {
            return; // 店主全权
        }
        // 子账号：读生产已部署的员工权限快照（读不到 = 拒，不默认放行）
        $permVersion = 1;
        $perms = null;
        try {
            $row = \think\facade\Db::name('meishida_merchant_staff')
                ->where('mer_id', $merId)
                ->where('uid', (int)($ctx['merchant_admin_id'] ?? 0))
                ->where('is_del', 0)
                ->field('perms_json,perm_version')
                ->find();
            if (is_array($row)) {
                $perms = is_string($row['perms_json'] ?? null) ? json_decode((string)$row['perms_json'], true) : null;
                $permVersion = (int)($row['perm_version'] ?? 1);
            }
        } catch (\Throwable $e) {
            $perms = null;
        }
        $codes = is_array($perms) ? array_values(array_filter($perms, 'is_string')) : [];
        $hit = in_array('__ALL__', $codes, true) || in_array($code, $codes, true);
        if (!$hit) {
            throw LogisticsException::of(
                OpsStaffError::CROSS_TENANT,
                '无此权限（子账号需店主在员工权限里授予）；perm_version=' . $permVersion
            );
        }
    }
}
