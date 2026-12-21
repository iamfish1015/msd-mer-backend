<?php

namespace crmeb\listens;

use app\common\model\store\order\StoreRefundOrder;
use app\common\repositories\store\order\StoreRefundOrderRepository;
use crmeb\interfaces\ListenerInterface;
use crmeb\jobs\RefundStatusJob;
use crmeb\services\TimerService;
use think\facade\Queue;

/** 定时补偿查询退款处理中订单。 */
class AutoRefundStatusListen extends TimerService implements ListenerInterface
{
    public function handle($event): void
    {
        $this->tick(1000 * 60 * 2, function () {
            request()->clearCache();
            $ids = StoreRefundOrder::getDB()
                ->where('status', StoreRefundOrderRepository::REFUND_STATUS_PROCESSING)
                ->where('status_time', '<=', date('Y-m-d H:i:s', time() - 60))
                ->limit(100)
                ->column('refund_order_id');
            foreach ($ids as $id) {
                Queue::push(RefundStatusJob::class, (int)$id);
            }
        });
    }
}
