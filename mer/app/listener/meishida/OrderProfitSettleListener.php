<?php
// +----------------------------------------------------------------------
// | 每食达：角色链路点火——支付成功即落分润快照
// | 监听 order.paySuccess（StoreOrderRepository::paySuccess 末尾统一触发，
// | 覆盖 微信回调 / 余额支付 / 内部模拟支付 msd:test-pay 三条支付入口）
// | 幂等：biz_key=o:订单ID；异常内吞，绝不影响支付主链路
// | P1 T4（2026-12-14）：先看开关 msd_profit_v2_enabled——
// |   =1 → 走 v2 三段引擎（MeishidaProfitV2CalcRepository，快照落 order_profit + profit_snapshot_item）
// |   =0/无配置行（默认）→ 原样走旧链路 ProfitCalcRepository，行为与改造前 100% 一致
// +----------------------------------------------------------------------

namespace app\listener\meishida;

use app\common\repositories\meishida\MeishidaProfitV2CalcRepository;
use app\common\repositories\meishida\ProfitCalcRepository;
use think\facade\Log;

class OrderProfitSettleListener
{
    public function handle($event): void
    {
        try {
            $groupOrder = $event['groupOrder'] ?? null;
            $groupId = (int)($groupOrder->group_order_id ?? 0);
            if ($groupId <= 0) return;

            // V4.1 两线（2026-12-16 / fix wave 1 W1-A）：profit.v4_enabled=1 时只走两线引擎；
            // 白名单 out_of_scope / 异常一律记警告待人工核对，绝不回落旧引擎（避免静默按旧比例落快照）。
            if (\app\common\repositories\meishida\ProfitLineRules::cfg('v4_enabled', false)) {
                try {
                    $v4 = app()->make(\app\common\repositories\meishida\ProfitLineOrderSettle::class);
                    $r = $v4->settleGroupOrder($groupId);
                    if (!empty($r['out_of_scope_order_ids'])) {
                        Log::warning('msd profit-line v4 out_of_scope (no legacy fallback): ' . json_encode($r['out_of_scope_order_ids']));
                    }
                    if (!empty($r['errors'])) {
                        Log::warning('msd profit-line v4 settle partial fail: ' . json_encode($r, JSON_UNESCAPED_UNICODE));
                    }
                } catch (\Throwable $e) {
                    Log::warning('msd profit-line v4 settle fail (no legacy fallback): ' . $e->getMessage());
                }
                return;
            }

            // P1 开关：默认关闭 → 旧链路（行为不变）；开启 → v2 三段引擎
            $v2Enabled = false;
            try {
                $v2Enabled = app()->make(MeishidaProfitV2CalcRepository::class)->enabled();
            } catch (\Throwable $e) {
                $v2Enabled = false;
            }
            if ($v2Enabled) {
                $result = app()->make(MeishidaProfitV2CalcRepository::class)->settleGroupOrder($groupId);
                // P1 T9 灰度门闸：不在白名单的商户订单继续走旧链路（旧快照/收益口径不变）
                $outOfScope = (array)($result['out_of_scope_order_ids'] ?? []);
                if ($outOfScope) {
                    $legacy = app()->make(ProfitCalcRepository::class);
                    foreach ($outOfScope as $orderId) {
                        try {
                            $legacy->settleOne((int)$orderId, false);
                        } catch (\Throwable $e) {
                            Log::warning('msd profit legacy settle for out_of_scope fail: order=' . $orderId
                                . ' err=' . $e->getMessage());
                        }
                    }
                }
                if (!empty($result['errors'])) {
                    Log::warning('msd profit v2 settle on pay partial fail: ' . json_encode($result, JSON_UNESCAPED_UNICODE));
                }
                return;
            }

            $result = app()->make(ProfitCalcRepository::class)->settleGroupOrder($groupId);
            if (!empty($result['errors'])) {
                Log::warning('msd profit settle on pay partial fail: ' . json_encode($result, JSON_UNESCAPED_UNICODE));
            }
        } catch (\Throwable $e) {
            Log::warning('msd profit settle on pay fail: ' . $e->getMessage());
        }
    }
}
