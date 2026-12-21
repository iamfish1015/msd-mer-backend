<?php
// +----------------------------------------------------------------------
// | 每食达 商户联系方式
// | 前缀：/mer/meishida/merchant-contact
// +----------------------------------------------------------------------
use app\common\middleware\AllowOriginMiddleware;
use app\common\middleware\LogMiddleware;
use app\common\middleware\MerchantAuthMiddleware;
use app\common\middleware\MerchantTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/merchant-contact', function () {
        Route::get('detail', '/detail')->option(['_alias' => '商户联系方式', '_auth' => true]);
        Route::post('save', '/save')->option(['_alias' => '保存商户联系方式', '_auth' => true]);
    })->prefix('merchant.meishida.MerchantContact');
})->middleware(AllowOriginMiddleware::class)
    ->middleware(MerchantTokenMiddleware::class, true)
    ->middleware(MerchantAuthMiddleware::class)
    ->middleware(LogMiddleware::class);
