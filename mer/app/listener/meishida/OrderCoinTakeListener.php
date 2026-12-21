<?php
namespace app\listener\meishida;

use app\common\repositories\meishida\MeishidaOrderCoinRepository;
use think\facade\Log;

class OrderCoinTakeListener
{
    public function handle($event)
    {
        try {
            $order = $event['order'] ?? [];
            $groupId = (int)($order['group_order_id'] ?? 0);
            if ($groupId > 0) {
                app(MeishidaOrderCoinRepository::class)->onTake($groupId);
            }
        } catch (\Throwable $e) {
            Log::error('order coin take: ' . $e->getMessage());
        }
    }
}
