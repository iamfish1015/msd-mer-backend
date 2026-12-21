<?php
// +----------------------------------------------------------------------
// | 每食达 分润 P0 · T3：商品维度口径服务（03 §6，供 fe-price-profit-display）
// +----------------------------------------------------------------------
// | 铁律（03 §6.3）：
// |   ① 毛利 G 只在服务端算，前端只展示 *_cents；
// |   ② 成本取订单快照列，不用商品当前成本覆盖历史；
// |   ③ degraded 非空必须显性提示，不静默补 0；
// |   ④ 缺 profit.bill.view → 分润/毛利字段返回 null + degraded（不 403），保证商品页可用。
// | 一致性：本文件同时提供「商品口径 ↔ 账单」对齐校验（06 测试矩阵「跨页一致」用例）。
// +----------------------------------------------------------------------

namespace app\common\services\v6\finance;

use app\common\repositories\meishida\ProfitP0QueryRepository;

class V6ProfitP0ProductService
{
    /** @var ProfitP0QueryRepository */
    private $repo;

    public function __construct(ProfitP0QueryRepository $repo)
    {
        $this->repo = $repo;
    }

    /**
     * GET /m6/api/product/profit-summary
     * @param array $in   product_id?, sku_unique?, period, date_from, date_to
     * @param bool  $hasProfitPerm 有无 profit.bill.view（无 → 分润/毛利 null + degraded）
     */
    public function summary(array $in, int $merId, bool $hasProfitPerm): array
    {
        $f = [
            'period' => ProfitP0Caliber::assertPeriod((string)($in['period'] ?? '')),
            'date_from' => (string)($in['date_from'] ?? ''),
            'date_to' => (string)($in['date_to'] ?? ''),
            'product_id' => (string)($in['product_id'] ?? ''),
            'mer_id' => $merId,
        ];
        if ($f['period'] === '') $f['period'] = date('Y-m');
        $res = $this->repo->productSummary($f);

        $productId = (int)($in['product_id'] ?? 0);
        $products = (array)$res['products'];
        $degraded = (array)$res['degraded'];

        // 单商品视图：只回该商品（未命中 → NOT_FOUND，不返回全量误导前端）
        if ($productId > 0) {
            $hit = null;
            foreach ($products as $p) if ((int)$p['product_id'] === $productId) { $hit = $p; break; }
            if ($hit === null) {
                throw ProfitP0Caliber::err('NOT_FOUND', '该商品在本账期无分润数据', 404, 'product_id', [
                    'product_id' => $productId, 'period' => $f['period'],
                ]);
            }
            $products = [$hit];
        }

        $totals = (array)$res['totals'];
        $sales = [
            'order_count' => (int)$totals['order_count'],
            'qty' => (int)$totals['qty'],
            'pay_amount_cents' => (int)$totals['pay_cents'],
            'settle_amount_cents' => (int)$totals['settle_cents'],
        ];
        $cost = [
            'supply_cents' => (int)$totals['supply_cents'],
            'delivery_cents' => (int)$totals['delivery_cents'],
            'packing_cents' => (int)$totals['packing_cents'],
            'total_cents' => (int)$totals['cost_total_cents'],
        ];
        $profit = [
            'gross_cents' => (int)$totals['gross_cents'],
            'platform_cents' => (int)$totals['platform_cents'],
            'distributor_cents' => (int)$totals['distributor_cents'],
            'staff_cents' => (int)$totals['staff_cents'],
            'merchant_net_cents' => (int)$totals['merchant_net_cents'],
            'rounding_cents' => (int)$totals['rounding_cents'],
            'zero_profit_count' => (int)$totals['zero_profit_count'],
        ];
        $degraded = array_values(array_unique($degraded));

        if (!$hasProfitPerm) {
            // 03 §6.2：不报 403，分润/毛利置 null + degraded
            $cost = null;
            $profit = null;
            $res['rate'] = ['natural' => null, 'lines' => []];
            $degraded[] = 'profit_perm_denied';
        }
        // 成本缺失 → 显性提示（首月必现，见 stage-t2/06 §7 残留风险 1）
        foreach ($degraded as $d) {
            if ($d === 'delivery_cost_missing' || $d === 'packing_cost_missing') {
                $cost['degraded_hint'] = '成本明细未配置/未确认，毛利偏高（不补 0）';
                break;
            }
        }

        return $this->ok([
            'period' => (string)$res['period'],
            'range' => $res['range'],
            'mer_id' => $merId,
            'product_id' => $productId > 0 ? $productId : null,
            'sales' => $sales,
            'cost' => $cost,
            'profit' => $profit,
            'rate' => $res['rate'],
            'products' => $products,
            'totals' => $totals,
            'profit_perm' => $hasProfitPerm,
            'export_hint' => '本页所有数字与账单同源同口径（order_profit + snapshot_item + order_cost_detail）',
            'caliber' => ProfitP0Caliber::block(),
        ], $degraded);
    }

    /**
     * GET /v6/api/profit/p0/consistency —— 商品口径 ↔ 账单 对齐（≥3 条断言的数据源）
     * 口径：同一 period 下，商品维度求和的 毛利/平台佣金/商户毛利 必须等于商户主体账单头。
     */
    public function billConsistency(array $in): array
    {
        $period = ProfitP0Caliber::assertPeriod((string)($in['period'] ?? ''));
        if ($period === '') $period = date('Y-m');
        $merId = (int)($in['mer_id'] ?? 0);
        if ($merId <= 0) {
            throw ProfitP0Caliber::err('PARAM_INVALID', '缺少 mer_id（商品口径按商户隔离）', 400, 'mer_id');
        }
        $ps = $this->repo->productSummary(['period' => $period, 'mer_id' => $merId]);
        $totals = (array)$ps['totals'];

        $merchantBill = null;
        $platformBill = null;
        foreach ($this->repo->billsOfPeriod($period, ['mer_id' => $merId]) as $b) {
            if ((string)$b['subject_type'] === 'merchant') $merchantBill = $b;
        }
        foreach ($this->repo->billsOfPeriod($period) as $b) {
            if ((string)$b['subject_type'] === 'platform') $platformBill = $b;
        }
        $degraded = (array)$ps['degraded'];
        if (!$merchantBill) $degraded[] = 'bill_missing';

        $billCents = static function ($bill, string $col): ?int {
            return $bill ? ProfitP0Caliber::cents($bill[$col] ?? 0) : null;
        };
        $checks = [];
        $push = static function (string $key, string $label, ?int $productCents, ?int $billCents, array $extra = []) use (&$checks) {
            $pass = ($productCents !== null && $billCents !== null && $productCents === $billCents);
            $checks[] = array_merge([
                'key' => $key,
                'label' => $label,
                'product_cents' => $productCents,
                'bill_cents' => $billCents,
                'diff_cents' => ($productCents === null || $billCents === null) ? null : ($productCents - $billCents),
                'pass' => $pass,
            ], $extra);
            return $pass;
        };
        $push('gross', 'Σ商品毛利 = 商户账单 gross_amount', (int)$totals['gross_cents'], $billCents($merchantBill, 'gross_amount'));
        $push('platform', 'Σ商品平台分润 = 商户账单 platform_fee_amount', (int)$totals['platform_cents'], $billCents($merchantBill, 'platform_fee_amount'));
        $push('merchant_net', 'Σ商品商户毛利 = 商户账单 merchant_net_amount', (int)$totals['merchant_net_cents'], $billCents($merchantBill, 'merchant_net_amount'));
        $push('rounding', 'Σ商品尾差 = 商户账单 rounding_amount', (int)$totals['rounding_cents'], $billCents($merchantBill, 'rounding_amount'));
        $push('settle', 'Σ商品成交额 = 商户账单 gmv_amount', (int)$totals['settle_cents'], $billCents($merchantBill, 'gmv_amount'));
        $push('order_count', '商品订单数 = 商户账单 order_count',
            (int)$totals['order_count'], $merchantBill ? (int)$merchantBill['order_count'] : null);

        $allPass = true;
        foreach ($checks as $c) if (!$c['pass']) $allPass = false;
        return $this->ok([
            'period' => $period,
            'mer_id' => $merId,
            'checks' => $checks,
            'balanced' => $allPass,
            'pass_count' => count(array_filter(array_column($checks, 'pass'))),
            'total_count' => count($checks),
            'product_summary' => $totals,
            'bill' => $merchantBill ? [
                'bill_id' => (int)$merchantBill['bill_id'],
                'bill_no' => (string)$merchantBill['bill_no'],
                'version_hash' => (string)$merchantBill['version_hash'],
                'gross_cents' => $billCents($merchantBill, 'gross_amount'),
                'platform_fee_cents' => $billCents($merchantBill, 'platform_fee_amount'),
                'merchant_net_cents' => $billCents($merchantBill, 'merchant_net_amount'),
            ] : null,
            'platform_bill_id' => $platformBill ? (int)$platformBill['bill_id'] : 0,
            'caliber' => ProfitP0Caliber::block(),
        ], $degraded);
    }

    // ==================================================================

    private function ok(array $data, array $degraded = []): array
    {
        return ['ok' => true, 'data' => $data, 'degraded' => array_values(array_unique($degraded)), 'degraded_detail' => []];
    }
}
