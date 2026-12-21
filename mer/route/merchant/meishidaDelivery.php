<?php
// +----------------------------------------------------------------------
// | 每食达 阶段5 自配送设置路由（商户后台）
// | 前缀：/merchant/meishida/delivery
// +----------------------------------------------------------------------
use app\common\middleware\AllowOriginMiddleware;
use app\common\middleware\LogMiddleware;
use app\common\middleware\MerchantAuthMiddleware;
use app\common\middleware\MerchantTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/delivery', function () {
        Route::get('self-config', '/selfConfig')->option(['_alias' => '自配送设置', '_auth' => true]);
        Route::post('self-config', '/saveSelfConfig')->option(['_alias' => '保存自配送设置', '_auth' => true]);
    })->prefix('merchant.meishida.Delivery');
})->middleware(MerchantTokenMiddleware::class, true)
    ->middleware(MerchantAuthMiddleware::class)
    ->middleware(AllowOriginMiddleware::class)
    ->middleware(LogMiddleware::class);
