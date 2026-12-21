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


namespace crmeb\jobs;


use app\common\repositories\store\order\StoreOrderRepository;
use app\common\repositories\store\order\StoreOrderStatusRepository;
use app\common\repositories\store\product\ProductReplyRepository;
use crmeb\interfaces\JobInterface;
use think\facade\Db;
use think\facade\Log;
use think\facade\Queue;
use app\common\repositories\circle\CircleFinancialRecordRepository;
use app\common\services\meishida\RatingVisibilityService;

class OrderReplyJob implements JobInterface
{

    public function fire($job, $orderId)
    {
        $storeOrderRepository = app()->make(StoreOrderRepository::class);
        $productReplyRepository = app()->make(ProductReplyRepository::class);
        $order = $storeOrderRepository->getWhere(['order_id' => $orderId, 'status' => 2]);
        if ($order) {
            // 2026-12-14：评分展示关闭期（msd_merchant_rating_enabled != '1'）只推进订单完成，不写默认五星评价；
            // 开关=1 时恢复原逻辑（写"系统默认好评" + 回写评分 + 入队聚合）。
            $ratingVisible = RatingVisibilityService::enabled();
            $data = ['comment' => '系统默认好评', 'product_score' => 5, 'service_score' => 5, 'postage_score' => 5, 'rate' => 5, 'sort' =>0];
            $data['uid'] = $order->uid;
            $data['nickname'] = $order->user ? $order->user['nickname'] : '****';
            $data['avatar'] = $order->user ? $order->user['avatar'] : '';
            $data['mer_id'] = $order->mer_id;
            $data['pics'] = '';
            $ids = [];
            //订单记录
            $storeOrderStatusRepository = app()->make(StoreOrderStatusRepository::class);
            $orderStatus = [
                'order_id' => $order->order_id,
                'order_sn' => $order->order_sn,
                'type' => $storeOrderStatusRepository::TYPE_ORDER,
                'change_message' => '交易完成',
                'change_type' => $storeOrderStatusRepository::ORDER_STATUS_AUTO_OVER,
            ];
            try {
                Db::transaction(function () use ($productReplyRepository, $order, &$ids, $data,$storeOrderStatusRepository,$orderStatus,$ratingVisible) {
                    foreach ($order->orderProduct as $orderProduct) {
                        if ($orderProduct->is_reply) continue;
                        if ($ratingVisible) {
                            $data['order_product_id'] = $orderProduct['order_product_id'];
                            $data['product_type'] = $orderProduct['cart_info']['product']['product_type']??0;
                            $ids[] = $data['product_id'] = $orderProduct['product_id'];
                            $data['unique'] = $orderProduct['cart_info']['productAttr']['unique'];
                            $productReplyRepository->create($data);
                        }
                        // 隐藏期：不写默认五星评价，仅标记订单商品已处理，避免"未评价"残留；订单仍正常完成
                        $orderProduct->is_reply = 1;
                        $orderProduct->save();
                    }
                    $order->status = 3;
                    $order->save();
                    //TODO 交易完成
                    app()->make(CircleFinancialRecordRepository::class)->defrost($order);
                    $storeOrderStatusRepository->createSysLog($orderStatus);
                });
                if ($ratingVisible) {
                    foreach ($ids as $id) {
                        Queue::push(UpdateProductReplyJob::class, $id);
                    }
                }
            } catch (\Exception $e) {
                Log::error($orderId . '自动评价商品失败' . $e->getMessage());
            }
        }
        $job->delete();
    }

    public function failed($data)
    {
        // TODO: Implement failed() method.
    }
}
