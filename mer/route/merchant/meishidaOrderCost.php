<?php
// +----------------------------------------------------------------------
// | 每食达 P1 T6：订单成本/费用明细路由（商户后台，商家 token）
// | 前缀：/merchant/meishida/order-cost
// | 开关 msd_profit_v2_enabled=0 时 save 返回「未启用」（新能力）；lst/summary 保持只读可用。
// +----------------------------------------------------------------------
use app\common\middleware\AllowOriginMiddleware;
use app\common\middleware\LogMiddleware;
use app\common\middleware\MerchantAuthMiddleware;
use app\common\middleware\MerchantTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/order-cost', function () {
        Route::get('lst', '/lst')->option(['_alias' => '订单费用明细', '_auth' => true]);
        Route::get('summary', '/summary')->option(['_alias' => '订单费用汇总', '_auth' => true]);
        Route::get('state', '/state')->option(['_alias' => '订单成本锁定状态', '_auth' => true]);
        Route::post('save', '/save')->option(['_alias' => '商户录入订单成本', '_auth' => true]);
    })->prefix('merchant.meishida.OrderCost');
})->middleware(MerchantTokenMiddleware::class, true)
    ->middleware(MerchantAuthMiddleware::class)
    ->middleware(AllowOriginMiddleware::class)
    ->middleware(LogMiddleware::class);
