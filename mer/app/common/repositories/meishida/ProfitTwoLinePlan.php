<?php
// +----------------------------------------------------------------------
// | 每食达 · 分润两线（自然单 / 联盟内单）固定方案口径（唯一来源）
// ----------------------------------------------------------------------
// | 消费方（商户端，Task 7）：
// |   GET /m6/api/profit/line/list  → V6ProfitChangeService::lineList()
// |   GET /m6/api/profit/plan       → V6ProfitP0MerchantService::plan()
// |
// | 老板 2026-12-27 拍板（不得改）：
// |   · 自然单：平台 40% / 中间 50%（按商户已生效的「分润设置」分给对象；
// |             未设置或未分完归平台 → 平台最高 90%）/ 商户 10%
// |   · 联盟内单：平台 40% / 绑定商户 50% / 成交商户 10%（自店 = 50% + 10% = 60%）
// |   · 旧「职人合作线 / 对外合作线 / 自然单 20-80 / 可改联盟比例 / legacy」不再下发：
// |     lines 恒为 []，pending_change 恒为 null，limits 只保留分润设置合计上限（50%）。
// |
// | 比例单位：百分数数值（40 = 40%），整数出参。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\facade\Db;

class ProfitTwoLinePlan
{
    /** 分润设置表（Task 1 新建；状态 2 = 生效） */
    public const T_ASSIGN = 'meishida_profit_assign';
    public const ST_EFFECTIVE = 2;

    public const MODE = 'two_line';
    public const MODE_TEXT = '分润两线';

    /** 本店是否有「生效」的分润设置（自然单中间池 50% 是否已分给对象） */
    public static function hasAssign(int $merId): bool
    {
        if ($merId <= 0) {
            return false;
        }
        try {
            return Db::name(self::T_ASSIGN)
                ->where('mer_id', $merId)
                ->where('status', self::ST_EFFECTIVE)
                ->count() > 0;
        } catch (\Throwable $e) {
            // 表不可用按「未设置」处理（中间 50% 归平台），不让方案接口整体失败
            return false;
        }
    }

    /**
     * 自然单固定口径（plan.natural）：
     *   {platform_rate: 40, mid_rate: 50, merchant_rate: 10, has_assign: bool}
     */
    public static function natural(int $merId): array
    {
        return [
            'platform_rate' => (int) ProfitAssignRules::PLATFORM_RATE,
            'mid_rate' => (int) ProfitAssignRules::MID_POOL_RATE,
            'merchant_rate' => (int) ProfitAssignRules::MERCHANT_RATE,
            'has_assign' => self::hasAssign($merId),
        ];
    }

    /**
     * 联盟内单固定口径（plan.alliance）：
     *   {platform_rate: 40, bind_merchant_rate: 50, deal_merchant_rate: 10, self_store_rate: 60}
     */
    public static function alliance(): array
    {
        return [
            'platform_rate' => (int) ProfitAssignRules::PLATFORM_RATE,
            'bind_merchant_rate' => (int) ProfitAssignRules::ALLIANCE_BIND_RATE,
            'deal_merchant_rate' => (int) ProfitAssignRules::ALLIANCE_DEAL_RATE,
            'self_store_rate' => (int) (ProfitAssignRules::ALLIANCE_BIND_RATE + ProfitAssignRules::ALLIANCE_DEAL_RATE),
        ];
    }

    /** 新口径 limits：只保留分润设置合计上限 50%（旧 20/60/20/80 不再下发） */
    public static function limits(): array
    {
        return [
            'assign_rate_max' => (float) ProfitAssignRules::MAX_ASSIGN_RATE,
        ];
    }

    /** 新口径说明（替代旧 profitCaliber：不再出现职人 / 合作线 / legacy） */
    public static function caliber(): array
    {
        return [
            'version' => 'two_line.20261227',
            'timezone' => 'Asia/Shanghai',
            'amount_unit' => '出参 *_cents 为整数分；比例为百分数数值（40 = 40%）',
            'base' => '分润基数 = 商品实付 − 供货价快照（不扣运费、不扣打包成本）',
            'natural' => '自然单：平台 40% / 中间 50%（分给已生效的分润设置对象；未设置或未分完归平台，平台最高 90%）/ 商户 10%',
            'alliance' => '联盟内单：平台 40% / 绑定商户 50% / 成交商户 10%（自店 60%）',
            'rounding' => '非平台段向下取整到分，平台段吃尾差',
            'terms' => '平台分润佣金 / 商户毛利 / 可分配利润',
            'missing' => 'null + degraded[]，禁止 0 兜底',
        ];
    }
}
