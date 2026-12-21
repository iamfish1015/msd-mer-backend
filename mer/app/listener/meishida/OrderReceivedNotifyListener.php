<?php
// +----------------------------------------------------------------------
// | 每食达二开：订单确认收货 → 通知事件 order.received（P0 · 1.0.267）
// | 挂载：app/event.php 的 'order.take' 监听（+1 行），不侵入 StoreOrderRepository::takeOrder。
// | 行为：仅当 msd_notify_v2_enabled=1 时写站内信（买家回执）；=0 时完全 no-op。
// | 任何异常内吞，绝不影响确认收货主流程。
// +----------------------------------------------------------------------

namespace app\listener\meishida;

use app\common\services\meishida\NoticeDispatchService;
use crmeb\interfaces\ListenerInterface;

class OrderReceivedNotifyListener implements ListenerInterface
{
    public function handle($event): void
    {
        try {
            $order = is_array($event) ? ($event['order'] ?? null) : ($event->order ?? null);
            if (!$order) return;
            $get = static function ($key, $default = null) use ($order) {
                if (is_array($order)) return $order[$key] ?? $default;
                if (is_object($order)) {
                    try {
                        return $order->{$key} ?? $default;
                    } catch (\Throwable $e) {
                        return $default;
                    }
                }
                return $default;
            };
            $orderId = (int)$get('order_id', 0);
            $uid = (int)$get('uid', 0);
            if ($orderId <= 0 || $uid <= 0) return;
            NoticeDispatchService::fire('order.received', [
                'order_id' => $orderId,
                'order_sn' => (string)$get('order_sn', ''),
                'uid' => $uid,
                'mer_id' => (int)$get('mer_id', 0),
                'order_mer_id' => (int)$get('mer_id', 0),
                'receipt_time' => (string)($get('verify_time', '') ?: date('Y-m-d H:i:s')),
                'actor_uid' => $uid,
                'allow_self' => true,
            ]);
        } catch (\Throwable $e) {
            try {
                \think\facade\Log::warning('[notify-v2] order.received listener fail: ' . $e->getMessage());
            } catch (\Throwable $ignore) {
            }
        }
    }
}
