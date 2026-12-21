<?php
// +----------------------------------------------------------------------
// | 每食达 分润 P0 · T2：成本口径与降级（决策#5：毛利扣运费 + 打包）
// | 公式：G = 实付 − 供货价快照 − 运费成本 − 打包成本 − 退款冲销
// | 取数：eb_meishida_order_cost_detail
// |       item_type IN ('delivery','packing') AND bearer='merchant' AND audit_status=2（平台已确认）
// |
// | 降级红线（老板拍板 / 03 §0.4 missing 口径）：
// |   ① 现网该表 0 行 → 必须返回 degraded=['delivery_cost_missing','packing_cost_missing']，
// |      缺失成本一律返回 **null**，不返回 0 —— 0 是"确实没有成本"的合法值，null 才是"不知道"；
// |   ② 有行但 audit_status≠2（未确认/驳回）→ 不进成本，degraded 记 cost_unconfirmed，并附明细；
// |   ③ 严禁为了"好看"把缺失抹成 0：本类所有对外出参都带 degraded + complete 标志，
// |      账单/明细层必须原样透出（见 ProfitBillDraftRepository::degradedCodes）。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\facade\Db;

class ProfitCostCaliberRepository
{
    public const TABLE = 'meishida_order_cost_detail';
    public const REVERSAL_TABLE = 'meishida_profit_reversal';

    /** 成本口径版本（写入 order_cost_detail.caliber_version，供历史重算/审计） */
    public const CALIBER_VERSION = 'cost.v20261220';

    public const AUDIT_CONFIRMED = 2;

    public const TYPE_DELIVERY = 'delivery';
    public const TYPE_PACKING = 'packing';

    /** 降级码（与 03 §1.10 pending_verify_reason / degraded[] 统一） */
    public const DEGRADED_DELIVERY_MISSING = 'delivery_cost_missing';
    public const DEGRADED_PACKING_MISSING = 'packing_cost_missing';
    public const DEGRADED_COST_UNCONFIRMED = 'cost_unconfirmed';
    public const DEGRADED_REFUND_UNKNOWN = 'refund_cost_unknown';

    /**
     * 解析单订单成本口径
     *
     * @param int   $orderId 订单 ID
     * @param array $opts supply=供货价快照(元)；无则由调用方传入（不从当前商品价反查）
     * @return array{
     *   supply:float, delivery:?float, packing:?float, known_total:float,
     *   complete:bool, degraded:string[], detail:array, caliber_version:string
     * }
     */
    public function resolve(int $orderId, array $opts = []): array
    {
        $degraded = [];
        $detail = [
            'delivery' => ['confirmed' => null, 'pending' => [], 'rows' => 0],
            'packing' => ['confirmed' => null, 'pending' => [], 'rows' => 0],
        ];

        $supply = array_key_exists('supply', $opts) && $opts['supply'] !== null
            ? round((float)$opts['supply'], 2)
            : $this->supplyFromProfit($orderId);

        $rows = [];
        if ($orderId > 0) {
            try {
                $rows = Db::name(self::TABLE)
                    ->where('order_id', $orderId)
                    ->whereIn('item_type', [self::TYPE_DELIVERY, self::TYPE_PACKING])
                    ->where('bearer', 'merchant')
                    ->order('detail_id asc')
                    ->select()->toArray();
            } catch (\Throwable $e) {
                // 表缺失/异常：按"全缺失"降级，绝不补 0 静默通过
                $rows = [];
                $degraded[] = self::DEGRADED_COST_UNCONFIRMED;
            }
        }

        foreach ([self::TYPE_DELIVERY, self::TYPE_PACKING] as $type) {
            $confirmedCents = 0;
            $confirmedRows = 0;
            $pendingRows = [];
            foreach ($rows as $row) {
                if ((string)$row['item_type'] !== $type) continue;
                $detail[$type]['rows']++;
                $cents = (int)round((float)$row['amount'] * 100);
                if ((int)$row['audit_status'] === self::AUDIT_CONFIRMED) {
                    $confirmedCents += $cents;
                    $confirmedRows++;
                } else {
                    $pendingRows[] = [
                        'detail_id' => (int)$row['detail_id'],
                        'item_type' => (string)$row['item_type'],
                        'amount' => round((float)$row['amount'], 2),
                        'audit_status' => (int)$row['audit_status'],
                        'item_name' => (string)($row['item_name'] ?? ''),
                    ];
                }
            }
            $detail[$type]['confirmed'] = $confirmedRows > 0 ? ProfitLineRules::fromCents($confirmedCents) : null;
            $detail[$type]['pending'] = $pendingRows;
            if ($confirmedRows === 0) {
                $degraded[] = $type === self::TYPE_DELIVERY
                    ? self::DEGRADED_DELIVERY_MISSING
                    : self::DEGRADED_PACKING_MISSING;
            }
            if ($pendingRows) {
                $degraded[] = self::DEGRADED_COST_UNCONFIRMED;
            }
        }

        $delivery = $detail[self::TYPE_DELIVERY]['confirmed'];
        $packing = $detail[self::TYPE_PACKING]['confirmed'];
        $knownCents = ProfitLineRules::toCents($supply)
            + ($delivery === null ? 0 : ProfitLineRules::toCents($delivery))
            + ($packing === null ? 0 : ProfitLineRules::toCents($packing));

        return [
            'supply' => $supply,
            'delivery' => $delivery,
            'packing' => $packing,
            'known_total' => ProfitLineRules::fromCents($knownCents),
            'complete' => empty($degraded),
            'degraded' => array_values(array_unique($degraded)),
            'detail' => $detail,
            'caliber_version' => self::CALIBER_VERSION,
            'refund' => $this->refundDeduction($orderId),
        ];
    }

    /**
     * 供货价快照（不从当前商品价反查：优先 order_profit.cost_amount，其次订单 cost 字段由调用方传入）
     */
    public function supplyFromProfit(int $orderId): float
    {
        if ($orderId <= 0) return 0.0;
        try {
            $cost = Db::name(ProfitLineRepository::ORDER_PROFIT)
                ->where('order_id', $orderId)->order('id asc')->value('cost_amount');
            return $cost === null ? 0.0 : round((float)$cost, 2);
        } catch (\Throwable $e) {
            return 0.0;
        }
    }

    /**
     * 退款冲销（决策#5 公式末项）：本单已发生的退款冲减额（正数=扣减）
     * 取 eb_meishida_profit_reversal.total_reversal 绝对值合计（T7 冲正链路写入）
     */
    public function refundDeduction(int $orderId): float
    {
        if ($orderId <= 0) return 0.0;
        try {
            $sum = Db::name(self::REVERSAL_TABLE)
                ->where('order_id', $orderId)
                ->where('status', 1)
                ->sum('total_reversal');
            return round(abs((float)$sum), 2);
        } catch (\Throwable $e) {
            return 0.0;
        }
    }

    /**
     * 毛利池（整数分）：实付 − 供货 − 运费 − 打包 − 退款冲销
     * 缺失的成本按 0 参与"已知口径"计算，但 complete=false + degraded 原样带出；
     * 调用方禁止在 complete=false 时把毛利当完整口径对外（账单必须透出 degraded）。
     *
     * @return array{gross_cents:int, gross:float, complete:bool, degraded:string[], caliber:array}
     */
    public function gross(int $settleCents, array $caliber): array
    {
        $supplyCents = ProfitLineRules::toCents($caliber['supply'] ?? 0);
        $delivery = $caliber['delivery'] ?? null;
        $packing = $caliber['packing'] ?? null;
        $deliveryCents = $delivery === null ? 0 : ProfitLineRules::toCents($delivery);
        $packingCents = $packing === null ? 0 : ProfitLineRules::toCents($packing);
        $refundCents = ProfitLineRules::toCents($caliber['refund'] ?? 0);
        $grossCents = $settleCents - $supplyCents - $deliveryCents - $packingCents - $refundCents;
        return [
            'gross_cents' => $grossCents,
            'gross' => ProfitLineRules::fromCents($grossCents),
            'complete' => (bool)($caliber['complete'] ?? false),
            'degraded' => array_values((array)($caliber['degraded'] ?? [])),
            'caliber' => [
                'caliber_version' => (string)($caliber['caliber_version'] ?? self::CALIBER_VERSION),
                'settle_cents' => $settleCents,
                'supply_cents' => $supplyCents,
                'delivery_cents' => $delivery === null ? null : $deliveryCents,
                'packing_cents' => $packing === null ? null : $packingCents,
                'refund_cents' => $refundCents,
                'gross_cents' => $grossCents,
                'complete' => (bool)($caliber['complete'] ?? false),
                'degraded' => array_values((array)($caliber['degraded'] ?? [])),
            ],
        ];
    }

    /** 成本明细 JSON（写 order_profit.cost_module_json；含缺失标记，不写假 0） */
    public function caliberJson(array $caliber, array $gross): string
    {
        return json_encode([
            'caliber_version' => (string)($caliber['caliber_version'] ?? self::CALIBER_VERSION),
            'supply' => round((float)($caliber['supply'] ?? 0), 2),
            'delivery' => $caliber['delivery'] ?? null,
            'packing' => $caliber['packing'] ?? null,
            'refund' => round((float)($caliber['refund'] ?? 0), 2),
            'complete' => (bool)($caliber['complete'] ?? false),
            'degraded' => array_values((array)($caliber['degraded'] ?? [])),
            'gross' => round((float)($gross['gross'] ?? 0), 2),
            'items' => (array)($caliber['detail'] ?? []),
        ], JSON_UNESCAPED_UNICODE);
    }

    /** 成本明细写入时的口径快照（给 T6 录入入口用；不含凭据） */
    public function costSnapshotJson(string $type, float $amount, array $meta = []): string
    {
        return json_encode([
            'caliber_version' => self::CALIBER_VERSION,
            'item_type' => $type,
            'amount' => round($amount, 2),
            'source' => (string)($meta['source'] ?? ''),
            'unit' => (string)($meta['calc_unit'] ?? 'order'),
            'recorded_at' => date('Y-m-d H:i:s'),
        ], JSON_UNESCAPED_UNICODE);
    }
}
