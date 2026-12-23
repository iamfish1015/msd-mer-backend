<?php
// +----------------------------------------------------------------------
// | 每食达 M6 · 商品写操作「店主主账号（uid 未绑定）」仓储适配器
// +----------------------------------------------------------------------
// | 背景（P0-20261219）：生产部分真实商户的 eb_merchant_admin.uid 为空（历史 PC 账号），
// |   MerchantProductRepository::staff($uid, ...) 只认 uid → 「发布商品」403 MISSING_MERCHANT_IDENTITY。
// | 修复策略：不改基类 staff()，不放开任何 uid 校验：
// |   · uid>0               → 原样委派父类（uid + eb_meishida_merchant_staff，行为与线上完全一致）；
// |   · uid<=0 且显式绑定   → 仅当调用方（V6MerchantProductPublishService）已通过 token 校验
// |                            并调用 bindOwner(merchant_admin_id, mer_id) 后才放行；
// |                            mer_id 与绑定值不一致 → 拒绝（跨店 fail-closed）；
// |   · uid<=0 未绑定       → 与父类同文案拒绝（其它调用方拿到本类也无法越权）。
// | 本类不写任何表、不创建 uid、不给任何账号赋权；权限语义仍由 V6MerchantContextService 判定
// | （level=0 即店主，拥有全量可授予权限码）。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;

class V6OwnerMerchantProductRepository extends MerchantProductRepository
{
    /** @var int 已绑定的 PC 账号（来自 token jti[0]，仅追溯用） */
    private $ownerAdminId = 0;

    /** @var int 已绑定的商户（来自 token 上下文，唯一可信 tenant） */
    private $ownerMerId = 0;

    /**
     * 绑定「已通过 token 校验的店主主账号」上下文。
     * 仅 V6MerchantProductPublishService 在 identity_source=admin 分支调用。
     */
    public function bindOwner(int $merchantAdminId, int $merId): void
    {
        if ($merchantAdminId <= 0 || $merId <= 0) {
            throw new ValidateException('品牌身份上下文无效');
        }
        $this->ownerAdminId = $merchantAdminId;
        $this->ownerMerId = $merId;
    }

    /**
     * 员工/店主解析：
     *  - uid>0：完全走父类（不绕过 uid+staff 校验）；
     *  - uid=0：必须已显式绑定店主上下文，且 mer_id 一致；否则拒绝。
     * 返回行只需 mer_id（父类各方法只用 mer_id）；role=1 表示店主全权。
     */
    public function staff(int $uid, int $merId = 0, $need = false): array
    {
        if ($uid > 0) {
            return parent::staff($uid, $merId, $need);
        }
        if ($this->ownerAdminId <= 0 || $this->ownerMerId <= 0) {
            throw new ValidateException('您不是该品牌的员工');
        }
        if ($merId > 0 && $merId !== $this->ownerMerId) {
            throw new ValidateException('跨品牌操作被拒绝：品牌身份与商品归属不一致');
        }
        return [
            'id' => 0,
            'mer_id' => $this->ownerMerId,
            'uid' => 0,
            'role' => 1,
            'role_key' => 'owner',
            'is_owner' => 1,
            'is_del' => 0,
            'admin_id' => $this->ownerAdminId,
        ];
    }
}
