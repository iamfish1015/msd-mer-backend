<?php
// +----------------------------------------------------------------------
// | 每食达 · 分润两线「分润规则」纯函数计算类（无 Db / 无框架调用，唯一口径）
// |
// | 口径（老板 2026-12-27 拍板，不得改）：
// |   · 自然单：平台 40% / 中间池 50%（按商户已生效的「分润设置」分，
// |             未设置或未分完归平台）/ 商户 10%
// |   · 联盟内单：平台 40% / 绑定商户 50% / 成交商户 10%
// |             （自店 = 绑定商户 + 成交商户 = 50% + 10% = 60%，仍各出一行）
// |   · 精度：整数分；非平台段 = intdiv(base * round(ratio * 100), 10000)
// |           （向下取整到分）；平台段 = 基数 − 其余段之和（吃尾差）。
// |   · 恒等式：platform_cents + 其余各段之和 === baseCents。
// |
// | 依据：分润两线实施计划 Task 2（Interfaces Produced）
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

class ProfitAssignRules
{
    /** 平台比例（%）：自然单固定平台 40% */
    public const PLATFORM_RATE = 40.0;

    /** 自然单中间池比例（%）：由商户「分润设置」分配，未分完归平台 */
    public const MID_POOL_RATE = 50.0;

    /** 自然单商户固定比例（%） */
    public const MERCHANT_RATE = 10.0;

    /** 联盟内单：绑定商户比例（%） */
    public const ALLIANCE_BIND_RATE = 50.0;

    /** 联盟内单：成交商户比例（%） */
    public const ALLIANCE_DEAL_RATE = 10.0;

    /** 同一商户「分润设置」生效中 + 待审核合计上限（%） */
    public const MAX_ASSIGN_RATE = 50.0;

    /**
     * 自然单分账。
     *
     * @param int   $baseCents 分润基数（分）= 商品实付 − 供货价快照
     * @param array $settings  list<array{role_key:string, uid:int, name?:string, ratio:float|string}>
     * @return array{items: list<array{role_key:string, uid:int, name:string, ratio:float, cents:int}>,
     *               merchant_cents: int, platform_cents: int, total_cents: int}
     */
    public static function natural(int $baseCents, array $settings): array
    {
        $items = [];
        $assignedCents = 0;
        // 纵深防御（fix wave 1 W1-A）：按给定顺序逐条封顶，Σ 有效比例 ≤ MAX_ASSIGN_RATE（50%），
        // 超出部分截断为 0 且不再出 item；平台段 = 基数 − 商户 − Σitems，恒 ≥ 0。
        $remainCents = (int) round(self::MAX_ASSIGN_RATE * 100);

        foreach ($settings as $setting) {
            $ratio = (float) ($setting['ratio'] ?? 0);
            if (!is_finite($ratio) || $ratio <= 0) {
                continue;
            }
            $ratioCents = (int) round($ratio * 100);
            if ($ratioCents > $remainCents) {
                $ratioCents = max(0, $remainCents);
            }
            $remainCents -= $ratioCents;
            if ($ratioCents <= 0) {
                continue;
            }
            $ratio = $ratioCents / 100.0;
            // 非平台段 floor 到分：base × ratio(%) / 100 → base × round(ratio×100) / 10000
            $cents = intdiv($baseCents * $ratioCents, 10000);
            $items[] = [
                'role_key' => (string) ($setting['role_key'] ?? ''),
                'uid'      => (int) ($setting['uid'] ?? 0),
                'name'     => (string) ($setting['name'] ?? ''),
                'ratio'    => $ratio,
                'cents'    => $cents,
            ];
            $assignedCents += $cents;
        }

        // 商户固定 10%，同样 floor 到分
        $merchantCents = intdiv($baseCents * (int) round(self::MERCHANT_RATE * 100), 10000);

        // 平台段吃尾差：基数 − 商户 − Σ中间池各角色
        $platformCents = $baseCents - $merchantCents - $assignedCents;

        return [
            'items'          => $items,
            'merchant_cents' => $merchantCents,
            'platform_cents' => $platformCents,
            'total_cents'    => $baseCents,
        ];
    }

    /**
     * 联盟内单分账（平台 40 / 绑定商户 50 / 成交商户 10）。
     * 自店（bindMerId === dealMerId）时两行同 mer_id，仍各出一行。
     *
     * @param int $baseCents 分润基数（分）
     * @param int $bindMerId 绑定商户 mer_id
     * @param int $dealMerId 成交商户 mer_id
     * @return array{items: list<array{role_key:string, mer_id:int, ratio:float, cents:int}>,
     *               platform_cents: int, total_cents: int}
     */
    public static function alliance(int $baseCents, int $bindMerId, int $dealMerId): array
    {
        $bindCents = intdiv($baseCents * (int) round(self::ALLIANCE_BIND_RATE * 100), 10000);
        $dealCents = intdiv($baseCents * (int) round(self::ALLIANCE_DEAL_RATE * 100), 10000);

        return [
            'items'          => [
                [
                    'role_key' => 'bind_merchant',
                    'mer_id'   => $bindMerId,
                    'ratio'    => self::ALLIANCE_BIND_RATE,
                    'cents'    => $bindCents,
                ],
                [
                    'role_key' => 'deal_merchant',
                    'mer_id'   => $dealMerId,
                    'ratio'    => self::ALLIANCE_DEAL_RATE,
                    'cents'    => $dealCents,
                ],
            ],
            'platform_cents' => $baseCents - $bindCents - $dealCents,
            'total_cents'    => $baseCents,
        ];
    }
}
