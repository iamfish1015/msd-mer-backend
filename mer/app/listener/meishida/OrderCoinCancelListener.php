<?php
namespace app\listener\meishida;

use app\common\repositories\meishida\MeishidaOrderCoinRepository;
use think\facade\Log;

class OrderCoinCancelListener
{
    public function handle($event)
    {
        try {
            $group = $event['groupOrder'] ?? [];
            $groupId = (int)($group['group_order_id'] ?? 0);
            if ($groupId > 0) {
                app(MeishidaOrderCoinRepository::class)->onCancel($groupId);
            }
        } catch (\Throwable $e) {
            Log::error('order coin cancel: ' . $e->getMessage());
        }
    }
}
