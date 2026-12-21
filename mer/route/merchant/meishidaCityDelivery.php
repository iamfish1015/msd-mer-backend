<?php
// +----------------------------------------------------------------------
// | 每食达 同城配送规则（商户端只读）
// | 前缀：/mer/meishida/city-delivery
// +----------------------------------------------------------------------
use app\common\middleware\AllowOriginMiddleware;
use app\common\middleware\LogMiddleware;
use app\common\middleware\MerchantAuthMiddleware;
use app\common\middleware\MerchantTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/city-delivery', function () {
        Route::get('rule', '/rule')->option(['_alias' => '同城配送规则（只读）', '_auth' => true]);
    })->prefix('merchant.meishida.CityDeliveryRule');
})->middleware(AllowOriginMiddleware::class)
    ->middleware(MerchantTokenMiddleware::class, true)
    ->middleware(MerchantAuthMiddleware::class)
    ->middleware(LogMiddleware::class);
