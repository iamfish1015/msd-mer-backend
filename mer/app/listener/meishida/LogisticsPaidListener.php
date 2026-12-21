<?php
// +----------------------------------------------------------------------
// | 每食达 B3：支付成功钩子（B7 / flow-b）
// | 监听 order.paySuccess（StoreOrderRepository::paySuccess 末尾统一触发，
// | 覆盖 微信回调 / 余额支付 / msd:test-pay 三条支付入口）
// | 职责：仅「灰度同城 + 已支付」订单置 logistics_status=wait_print，并触发商户 order_new 通知。
// | 原则：任何异常吞掉并记日志，绝不影响支付主链路；非灰度/非平台站不写库（旧链路完全不变）。
// +----------------------------------------------------------------------

namespace app\listener\meishida;

use app\common\services\meishida\logistics\LogisticsStateService;
use think\facade\Db;
use think\facade\Log;

class LogisticsPaidListener
{
    public function handle($event): void
    {
        try {
            $groupOrder = $event['groupOrder'] ?? null;
            $groupId = (int)($groupOrder->group_order_id ?? ($groupOrder['group_order_id'] ?? 0));
            if ($groupId <= 0) return;

            $orders = Db::name('store_order')->where('group_order_id', $groupId)
                ->where('paid', 1)->where('is_del', 0)
                ->field('order_id,order_sn,uid,mer_id,paid,city_delivery_type,is_del,order_type,pay_price,pay_time,total_num,logistics_status,create_time')
                ->select()->toArray();
            if (!$orders) return;

            /** @var LogisticsStateService $state */
            $state = app()->make(LogisticsStateService::class);
            foreach ($orders as $order) {
                // 只处理同城平台配送（city_delivery_type=3）；其余保持旧链路
                if ((int)($order['city_delivery_type'] ?? 0) !== 3) continue;
                try {
                    $state->onPaid($order, ['source' => 'pay_success', 'group_order_id' => $groupId]);
                } catch (\Throwable $e) {
                    Log::warning('B3 logistics paid hook order=' . ($order['order_sn'] ?? '') . ' err=' . $e->getMessage());
                }
            }
        } catch (\Throwable $e) {
            try {
                Log::warning('B3 logistics paid hook failed: ' . $e->getMessage());
            } catch (\Throwable $ignore) {
            }
        }
    }
}
