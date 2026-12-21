<?php

namespace crmeb\jobs;

use app\common\repositories\store\order\StoreRefundOrderRepository;
use crmeb\interfaces\JobInterface;
use think\facade\Log;

/** 补偿查询微信退款处理中订单。 */
class RefundStatusJob implements JobInterface
{
    public function fire($job, $id)
    {
        try {
            app()->make(StoreRefundOrderRepository::class)->queryProcessingRefund((int)$id);
        } catch (\Throwable $e) {
            Log::warning('自动查询退款状态失败：' . $e->getMessage());
        }
        $job->delete();
    }

    public function failed($data)
    {
    }
}
