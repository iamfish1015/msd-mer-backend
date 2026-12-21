<?php
// +----------------------------------------------------------------------
// | 每食达 P1 T6：发货/确认收货 → 锁毛利（成本口径定稿）
// | 监听 order.delivery（商家发货/同城配送送达）与 order.verify（核销/确认收货）：
// |   - 开关 msd_profit_v2_enabled=0（默认）→ 立即返回，不写任何数据（生产零影响）；
// |   - 开关 profit.lock_on_delivery=0 → 跳过（运维可关自动锁，改走 msd:profit-lock 人工批量）；
// |   - 成本缺失 → 引擎拒绝锁毛利并写 profit_alert(cost_missing)，不阻断发货主链路（P1 不碰履约）；
// |   - 异常内吞仅记日志（与 OrderProfitSettleListener 同口径）。
// +----------------------------------------------------------------------

namespace app\listener\meishida;

use app\common\repositories\meishida\MeishidaCommissionConfigRepository;
use app\common\repositories\meishida\MeishidaProfitV2CalcRepository;
use think\facade\Log;

class OrderProfitLockListener
{
    public function handle($event): void
    {
        try {
            $order = $event['order'] ?? null;
            if (is_object($order)) {
                $orderId = (int)($order->order_id ?? 0);
            } elseif (is_array($order)) {
                $orderId = (int)($order['order_id'] ?? 0);
            } else {
                $orderId = 0;
            }
            if ($orderId <= 0) return;

            $engine = app()->make(MeishidaProfitV2CalcRepository::class);
            if (!$engine->enabled()) return;
            try {
                $cfg = app()->make(MeishidaCommissionConfigRepository::class);
                if (!$cfg->getBool('profit.lock_on_delivery', true)) return;
            } catch (\Throwable $e) {
                // 配置读取异常按默认开启处理（开关关闭时前面已返回）
            }
            $result = $engine->settleOrder($orderId, 'lock');
            $status = (string)($result['status'] ?? '');
            if (!in_array($status, ['locked', 'skipped', 'out_of_scope'], true)) {
                Log::warning('msd profit lock on delivery skipped/unknown: order=' . $orderId
                    . ' status=' . $status);
            }
        } catch (\Throwable $e) {
            // 成本缺失/已退款冲正等拒绝原因：告警已在引擎内写表，这里仅留日志，不阻断发货
            Log::warning('msd profit lock on delivery fail: ' . $e->getMessage());
        }
    }
}
