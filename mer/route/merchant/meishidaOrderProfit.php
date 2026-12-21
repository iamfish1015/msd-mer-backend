<?php
// +----------------------------------------------------------------------
// | 每食达 · 商户端「本单分润明细」旧前缀路由（/mer/meishida/order/profit-detail）
// | 由 route/merchant.php 自动 include 到 /mer/ 组；不要自行加 /mer 前缀
// +----------------------------------------------------------------------
use app\common\middleware\AllowOriginMiddleware;
use app\common\middleware\LogMiddleware;
use app\common\middleware\MerchantAuthMiddleware;
use app\common\middleware\MerchantTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/order', function () {
        Route::get('profit-detail', '/detail')->option(['_alias' => '订单分润明细（商户）', '_auth' => true]);
    })->prefix('merchant.meishida.OrderProfit');
})->middleware(MerchantTokenMiddleware::class, true)
    ->middleware(MerchantAuthMiddleware::class)
    ->middleware(AllowOriginMiddleware::class)
    ->middleware(LogMiddleware::class);
