<?php
// +----------------------------------------------------------------------
// | 每食达：商户后台店铺图集路由（D-583 P2-B）
// | 前缀：/mer/meishida/gallery
// +----------------------------------------------------------------------
use app\common\middleware\MerchantAuthMiddleware;
use app\common\middleware\MerchantTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/gallery', function () {
        Route::get('lst', '/lst')->option(['_alias' => '店铺图集列表', '_auth' => true]);
        Route::post('save', '/save')->option(['_alias' => '保存图集', '_auth' => true]);
        Route::post('remove', '/remove')->option(['_alias' => '删除图集', '_auth' => true]);
    })->prefix('merchant.meishida.Gallery');
})->middleware(MerchantTokenMiddleware::class, true)
    ->middleware(MerchantAuthMiddleware::class);
