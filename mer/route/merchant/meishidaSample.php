<?php
// +----------------------------------------------------------------------
// | 每食达：0 元拿样商家路由（D-510）
// | 前缀：/merchant/meishida/sample
// +----------------------------------------------------------------------
use app\common\middleware\AllowOriginMiddleware;
use app\common\middleware\LogMiddleware;
use app\common\middleware\MerchantAuthMiddleware;
use app\common\middleware\MerchantCheckBaseInfoMiddleware;
use app\common\middleware\MerchantTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/sample', function () {
        Route::get('activity/lst', '/lst')->option(['_alias' => '拿样活动列表', '_auth' => true]);
        Route::get('activity/detail/:id', '/detail')->option(['_alias' => '拿样活动详情', '_auth' => true]);
        Route::post('activity/save', '/save')->option(['_alias' => '拿样活动保存', '_auth' => true]);
        Route::post('activity/toggle', '/toggle')->option(['_alias' => '拿样活动上下架', '_auth' => true]);
        Route::get('records', '/records')->option(['_alias' => '拿样记录', '_auth' => true]);
    })->prefix('merchant.meishida.Sample');
})->middleware(AllowOriginMiddleware::class)
    ->middleware(MerchantTokenMiddleware::class, true)
    ->middleware(MerchantAuthMiddleware::class)
    ->middleware(MerchantCheckBaseInfoMiddleware::class)
    ->middleware(LogMiddleware::class);
