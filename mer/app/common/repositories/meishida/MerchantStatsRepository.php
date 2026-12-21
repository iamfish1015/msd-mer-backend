<?php
// +----------------------------------------------------------------------
// | 每食达二开：商家经营指标（阶段 4 / B2）
// | 口径：成交只统计已支付、未删除订单；金额取 pay_price
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\facade\Db;

class MerchantStatsRepository
{
    public function stats(int $merId): array
    {
        if ($merId <= 0) return [];

        $build = function (string $type) use ($merId) {
            $query = Db::name('store_order')
                ->where('mer_id', $merId)
                ->where('paid', 1)
                ->where('is_del', 0)
                ->where('is_system_del', 0);
            if ($type === 'today') {
                $query->whereRaw('DATE(COALESCE(pay_time, create_time)) = CURDATE()');
            } elseif ($type === 'week') {
                $query->whereRaw('COALESCE(pay_time, create_time) >= ?', [date('Y-m-d 00:00:00', strtotime('-6 days'))]);
            } elseif ($type === 'month') {
                $query->whereRaw('COALESCE(pay_time, create_time) >= ?', [date('Y-m-d 00:00:00', strtotime('-29 days'))]);
            }
            return $query;
        };
        $period = function (string $type) use ($build) {
            return [
                'amount' => round((float)$build($type)->sum('pay_price'), 2),
                'orders' => (int)$build($type)->count(),
            ];
        };

        $pendingPrice = (int)Db::name('store_order')
            ->where('mer_id', $merId)
            ->where('paid', 0)
            ->where('is_del', 0)
            ->where('is_system_del', 0)
            ->where('status', 0)
            ->where('msd_quoted', 0)
            ->where('msd_trade_stage', 1)
            ->count();
        $pendingShip = (int)Db::name('store_order')
            ->where('mer_id', $merId)
            ->where('paid', 1)
            ->where('status', 0)
            ->where('is_del', 0)
            ->where('is_system_del', 0)
            ->count();
        $pendingAfterSale = (int)Db::name('meishida_after_sale')
            ->where('mer_id', $merId)
            ->where('status', 1)
            ->where('is_del', 0)
            ->count();

        return [
            'mer_id' => $merId,
            'today' => $period('today'),
            'week' => $period('week'),
            'month' => $period('month'),
            'total' => $period('all'),
            'products' => [
                'total' => (int)Db::name('store_product')->where('mer_id', $merId)->where('is_del', 0)->count(),
                'on_sale' => (int)Db::name('store_product')->where('mer_id', $merId)->where('is_del', 0)
                    ->where('is_show', 1)->where('status', 1)->count(),
            ],
            'pending' => [
                'seller_price' => $pendingPrice,
                'ship' => $pendingShip,
                'after_sale' => $pendingAfterSale,
            ],
        ];
    }
}
