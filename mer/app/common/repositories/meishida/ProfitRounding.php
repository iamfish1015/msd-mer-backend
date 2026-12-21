<?php
// +----------------------------------------------------------------------
// | 每食达 分润 P0 · T2：取整与尾差（决策#4：各方四舍五入到分，尾差归平台）
// |
// | 为什么要单独一层：比例是百分数、金额落到「分」，三方各自 round() 之后
// | 合计不一定等于毛利池（例：G=0.01 元、33.33/33.33/33.34 → 0+0+0=0，差 1 分）。
// | 旧口径（ProfitLineRules::calcFees）把残差给"商户"（merchant = G − p − d），
// | P0 老板拍板改为**尾差归平台**：平台方承担全部取整残差。
// | 为了不改变存量链路（V4.1 旧规则/实时账单），本类不修改 calcFees，
// | 只被 P0 结算路径（ProfitP0OrderSettle）与账单雏形使用。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

class ProfitRounding
{
    /**
     * 三比例 → 整数分，残差归平台
     *
     * @param int   $grossCents 毛利池（分，可为负）
     * @param float $platformRate 平台%
     * @param float $lineRate     合作线（职人/业务员）%
     * @param float $merchantRate 商户%
     * @return array{
     *   gross_cents:int, platform_cents:int, line_cents:int, merchant_cents:int,
     *   rounding_cents:int, is_rounding:int, rates_sum:float, rate_sum_ok:bool, degraded:string[]
     * }
     */
    public static function split(int $grossCents, float $platformRate, float $lineRate, float $merchantRate): array
    {
        $degraded = [];
        $sum = round($platformRate + $lineRate + $merchantRate, 2);
        $rateSumOk = abs($sum - 100) <= ProfitRateVersionRepository::RATE_SUM_TOLERANCE;
        if (!$rateSumOk) {
            // 比例和异常：不静默吞，标记降级；商户按残差法兜底（保证闭合）
            $degraded[] = 'rate_sum_invalid';
        }

        if ($grossCents <= 0) {
            // 负毛利/零毛利：角色不分成，商户承担（沿用旧引擎保护），尾差 0
            return [
                'gross_cents' => $grossCents,
                'platform_cents' => 0,
                'line_cents' => 0,
                'merchant_cents' => $grossCents,
                'rounding_cents' => 0,
                'is_rounding' => 0,
                'rates_sum' => $sum,
                'rate_sum_ok' => $rateSumOk,
                'degraded' => $degraded,
            ];
        }

        $pCents = (int)round($grossCents * $platformRate / 100);
        $lCents = (int)round($grossCents * $lineRate / 100);
        if ($rateSumOk) {
            $mCents = (int)round($grossCents * $merchantRate / 100);
        } else {
            // 比例和≠100：商户用残差，避免凭空多/少钱
            $mCents = $grossCents - $pCents - $lCents;
        }

        $residual = $grossCents - $pCents - $lCents - $mCents;
        // 尾差归平台（决策#4）
        $platformFinal = $pCents + $residual;

        return [
            'gross_cents' => $grossCents,
            'platform_cents' => $platformFinal,
            'line_cents' => $lCents,
            'merchant_cents' => $mCents,
            'rounding_cents' => $residual,
            'is_rounding' => $residual === 0 ? 0 : 1,
            'rates_sum' => $sum,
            'rate_sum_ok' => $rateSumOk,
            'degraded' => $degraded,
        ];
    }

    /**
     * 只算某方「未取整前」的金额（分，带小数），供展示/对账解释尾差来源
     */
    public static function rawCents(int $grossCents, float $rate): float
    {
        return round($grossCents * $rate / 100, 6);
    }

    /** 尾差归属说明（账单/明细透出用，供 T3 出参） */
    public static function explain(array $split): string
    {
        if ((int)($split['is_rounding'] ?? 0) === 0) {
            return '';
        }
        $r = (int)($split['rounding_cents'] ?? 0);
        return '各方按比例四舍五入到分后尾差 ' . ProfitLineRules::moneyText(ProfitLineRules::fromCents($r))
            . ' 元归平台（决策#4）';
    }
}
