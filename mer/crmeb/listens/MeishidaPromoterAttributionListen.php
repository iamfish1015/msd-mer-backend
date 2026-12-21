<?php
// +----------------------------------------------------------------------
// | 每食达二开：M1-B 建单归因（D-574）
// | 监听订单创建事件，把 30 天分享缓存写入订单获客字段
// | 异常内吞，绝不影响下单主链路
// +----------------------------------------------------------------------

namespace crmeb\listens;

use app\common\repositories\meishida\PromoterRepository;
use crmeb\interfaces\ListenerInterface;
use think\facade\Log;

class MeishidaPromoterAttributionListen implements ListenerInterface
{
    public function handle($data): void
    {
        try {
            $groupOrder = $data['groupOrder'] ?? null;
            if (!$groupOrder) return;
            $uid = (int)($groupOrder->uid ?? 0);
            $groupId = (int)($groupOrder->group_order_id ?? 0);
            if ($uid <= 0 || $groupId <= 0) return;
            app()->make(PromoterRepository::class)->attributeOrder($uid, $groupId);
        } catch (\Throwable $e) {
            Log::warning('D574 order attribution fail: ' . $e->getMessage());
        }
    }
}
