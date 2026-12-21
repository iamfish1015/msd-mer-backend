<?php
// +----------------------------------------------------------------------
// | 每食达：买家权益阶段二（1.0.269）· 拿样资格/额度/原因判定纯规则
// | 口径（2026-12-15 老板原则批准；默认建议口径，lead 确认）：
// |   1) 开关 msd_buyer_sample_enabled 默认 0（0=拿样权益未开放：C 端接口 200+enabled=false，不写库）；
// |   2) 资格：完成采购商认证（eb_user.customer_type ∈ 四类）→ 至少 L1；L0/未认证不享拿样；
// |   3) 月额度 = 等级规则（eb_meishida_member_level.benefits 的 sample_quota：L1=1/L2=2/L3=3）
// |      + 积分兑换拿样额度（sample_priority，+1/条有效，仅 L1+ 计入）
// |      + 采购会员拿样加成（仅 msd_member_enabled=1 且 L1+ 计入；当前会员关闭=0）；
// |   4) 同商品每月限拿（活动 monthly_limit，默认 1）；活动库存；待关联订单 30 分钟锁定；
// |      活动级 quota_per_user>0 时作为每人每月该活动上限；
// |   5) 红线：等级/拿样只给服务权益，不参与任何价格计算；本规则不读写价格/成本字段。
// | 纯函数：无框架/DB/网络依赖，可直接单元测试；仓库层只做取数 + 调本规则。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

class BuyerRightsRules
{
    /** 拿样权益总开关（eb_system_config_value，mer_id=0；仅 '1' 视为开，fail-safe） */
    const SWITCH_KEY = 'msd_buyer_sample_enabled';

    /** 采购会员开关（仅用于：会员拿样加成是否计入；当前生产=0） */
    const MEMBER_SWITCH_KEY = 'msd_member_enabled';

    /** 等级权益里的拿样额度 code */
    const CODE_SAMPLE_QUOTA = 'sample_quota';

    /** 等级上限（现有产品口径 L1–L3；L0=新客） */
    const MAX_LEVEL = 3;

    /** 等级月额度兜底（规则表空/异常时使用；与历史常量一致） */
    const LEVEL_QUOTA_FALLBACK = [0 => 0, 1 => 1, 2 => 2, 3 => 3];

    /** 判定码 */
    const R_OK = '';
    const R_SWITCH_OFF = 'switch_off';
    const R_NOT_CERTIFIED = 'not_certified';
    const R_NO_LEVEL_QUOTA = 'no_level_quota';
    const R_QUOTA_EXHAUSTED = 'quota_exhausted';
    const R_ACTIVITY_QUOTA = 'activity_quota_exhausted';
    const R_PRODUCT_MONTHLY = 'product_monthly_limit';
    const R_PENDING = 'pending_order';
    const R_STOCK = 'stock_empty';

    /** 开关：仅字符串 '1' / 整数 1 视为开（缺省/异常/布尔 true 等一律关，fail-safe） */
    public static function switchOn($raw): bool
    {
        return $raw === '1' || $raw === 1;
    }

    /** 采购会员开关：仅字符串 '1' / 整数 1 视为开 */
    public static function memberOn($raw): bool
    {
        return $raw === '1' || $raw === 1;
    }

    /**
     * 等级月额度（配置驱动）：
     *  - 规则存在：取启用中的 sample_quota 值（显式 0 即 0；未配置/停用=0），不回落常量；
     *  - 规则不存在（规则表空/该级未启用）：回落 LEVEL_QUOTA_FALLBACK。
     */
    public static function levelQuotaFromBenefits(array $benefits, int $level, bool $ruleExists): int
    {
        $level = max(0, $level);
        if (!$ruleExists) return max(0, (int)(self::LEVEL_QUOTA_FALLBACK[$level] ?? 0));
        foreach ($benefits as $b) {
            if (!is_array($b)) continue;
            if ((string)($b['code'] ?? '') !== self::CODE_SAMPLE_QUOTA) continue;
            if ((int)($b['status'] ?? 1) === 0) continue;
            return max(0, (int)($b['value'] ?? 0));
        }
        return 0;
    }

    /** 资格：已认证且 L1+（L0/未认证不可拿样；积分/会员加成同样只在合资格时计入） */
    public static function eligible(int $level, bool $certified): bool
    {
        return $certified && $level >= 1;
    }

    /** 月额度合成：等级额度 + 积分加成 + 会员加成（不合资格一律 0） */
    public static function effectiveQuota(bool $eligible, int $levelQuota, int $bonus, int $memberBonus): array
    {
        $lv = max(0, $levelQuota);
        if (!$eligible) {
            return ['quota' => 0, 'level_quota' => $lv, 'bonus' => 0, 'member_bonus' => 0];
        }
        $b = max(0, $bonus);
        $m = max(0, $memberBonus);
        return ['quota' => $lv + $b + $m, 'level_quota' => $lv, 'bonus' => $b, 'member_bonus' => $m];
    }

    /** 活动级每人每月上限（0=不额外限制，按等级额度） */
    public static function activityQuotaCap(array $activity): int
    {
        return max(0, (int)($activity['quota_per_user'] ?? 0));
    }

    /**
     * 拿样资格/原因判定（顺序固定；返回 ['code'=>..,'message'=>..]，code='' 表示可拿样）
     *
     * $c 键：enabled, eligible, level, level_name, level_quota, quota, remaining,
     *       activity_quota, activity_used, monthly_limit, product_used, pending, stock_left
     */
    public static function checkReason(array $c): array
    {
        $enabled = !empty($c['enabled']);
        $eligible = !empty($c['eligible']);
        $level = (int)($c['level'] ?? 0);
        $levelQuota = (int)($c['level_quota'] ?? 0);
        $quota = (int)($c['quota'] ?? 0);
        $remaining = (int)($c['remaining'] ?? 0);
        $actQuota = max(0, (int)($c['activity_quota'] ?? 0));
        $actUsed = max(0, (int)($c['activity_used'] ?? 0));
        $monthlyLimit = max(0, (int)($c['monthly_limit'] ?? 0));
        $productUsed = max(0, (int)($c['product_used'] ?? 0));
        $pending = max(0, (int)($c['pending'] ?? 0));
        $stockLeft = (int)($c['stock_left'] ?? 0);

        if (!$enabled) {
            return ['code' => self::R_SWITCH_OFF, 'message' => '0 元拿样权益暂未开放'];
        }
        if (!$eligible || $level < 1) {
            return ['code' => self::R_NOT_CERTIFIED, 'message' => '完成采购商认证并达到 L1 后可享拿样额度'];
        }
        if ($levelQuota <= 0) {
            return ['code' => self::R_NO_LEVEL_QUOTA, 'message' => '当前等级暂无拿样额度'];
        }
        if ($remaining <= 0) {
            return ['code' => self::R_QUOTA_EXHAUSTED, 'message' => '本月拿样额度已用完（本月共 ' . $quota . ' 次，下月 1 日重置）'];
        }
        if ($actQuota > 0 && $actUsed >= $actQuota) {
            return ['code' => self::R_ACTIVITY_QUOTA, 'message' => '本月该活动拿样次数已用完（每人每月 ' . $actQuota . ' 次）'];
        }
        if ($monthlyLimit > 0 && $productUsed >= $monthlyLimit) {
            return ['code' => self::R_PRODUCT_MONTHLY, 'message' => '该商品本月已拿过样，下月再来'];
        }
        if ($pending > 0) {
            return ['code' => self::R_PENDING, 'message' => '有未完成的拿样订单，请先完成或等待 30 分钟后自动释放'];
        }
        if ($stockLeft <= 0) {
            return ['code' => self::R_STOCK, 'message' => '拿样库存不足'];
        }
        return ['code' => self::R_OK, 'message' => ''];
    }

    public static function canSample(array $c): bool
    {
        return self::checkReason($c)['code'] === self::R_OK;
    }

    /**
     * 规则说明（前端/报告共用同一口径；只写真实可兑现项，不承诺未实现权益）
     */
    public static function ruleLines(): array
    {
        return [
            '完成采购商认证后，按采购商等级享每月拿样额度：L1 认证买家 1 次 / L2 活跃买家 2 次 / L3 核心买家 3 次（以等级规则配置为准）。',
            '未认证或 L0 新客暂无拿样额度；积分兑换的拿样额度在 L1 及以上计入。',
            '免费拿样商品 0 元：可到商户门店/仓库自提（免运费）；或与同一商户的其他商品一起下单，随单配送、不单独收运费、不单独发运。',
            '仅拿样商品下单时请选择「到店/仓库自提」；含普通商品可随单配送或自提，普通商品运费按现行规则（1 件 ¥3.5、满 2 件免）。',
            '每次拿样额度限拿 1 件；同一商品每月限拿次数按活动配置（默认 1 次）；活动库存有限，先到先得；未下单的拿样记录 30 分钟后自动释放额度。',
            '拿样只作用于活动商品副本，不影响基础商品价格；等级与拿样权益不参与任何价格计算。',
        ];
    }
}
