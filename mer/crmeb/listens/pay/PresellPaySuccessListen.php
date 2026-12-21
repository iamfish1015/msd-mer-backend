<?php

// +----------------------------------------------------------------------
// | CRMEB [ CRMEB赋能开发者，助力企业发展 ]
// +----------------------------------------------------------------------
// | Copyright (c) 2016-2026 https://www.crmeb.com All rights reserved.
// +----------------------------------------------------------------------
// | Licensed CRMEB并不是自由软件，未经许可不能去掉CRMEB相关版权
// +----------------------------------------------------------------------
// | Author: CRMEB Team <admin@crmeb.com>
// +----------------------------------------------------------------------


namespace crmeb\listens\pay;


use app\common\repositories\store\order\PresellOrderRepository;
use crmeb\interfaces\ListenerInterface;

class PresellPaySuccessListen implements ListenerInterface
{

    public function handle($data): void
    {
        $orderSn = $data['order_sn'];
        $is_combine = $data['is_combine'] ?? 0;
        $order = app()->make(PresellOrderRepository::class)->getWhere(['presell_order_sn' => $orderSn]);
        // 事务外预判仅作快速失败（非权威幂等）；权威幂等在 PresellOrderRepository::paySuccess() 事务内：
        // 先按 presell_order_id 加行锁 → 锁内复查 paid=0 → 条件更新 WHERE paid=0，重复/并发回调只入账一次。
        if (!$order || $order->paid == 1) return;
        $orders = [];
        if ((int)$is_combine === 1) {
            foreach ($data['data']['sub_orders'] as $_order) {
                $orders[$_order['out_trade_no']] = $_order;
            }
        }
        app()->make(PresellOrderRepository::class)->paySuccess($order, $is_combine, $orders);
    }
}
