<?php
// +----------------------------------------------------------------------
// | 每食达 分润 v2 · S3 店铺码（商户 PC 后台）路由
// | 前缀：/merchant/meishida/profit-shop
// | 红线：商户端仅「看码 / 重新生成 / 看已绑定买家」，没有解绑接口
// +----------------------------------------------------------------------

use app\common\middleware\AllowOriginMiddleware;
use app\common\middleware\LogMiddleware;
use app\common\middleware\MerchantAuthMiddleware;
use app\common\middleware\MerchantCheckBaseInfoMiddleware;
use app\common\middleware\MerchantTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/profit-shop', function () {
        Route::get('code', '/code')->option(['_alias' => '我的店铺码', '_auth' => true]);
        Route::post('regenerate', '/regenerate')->option(['_alias' => '重新生成店铺码', '_auth' => true]);
        Route::get('buyers', '/buyers')->option(['_alias' => '店铺码已绑定买家', '_auth' => true]);
    })->prefix('merchant.meishida.ProfitShopCode');
})->middleware(AllowOriginMiddleware::class)
    ->middleware(MerchantTokenMiddleware::class, true)
    ->middleware(MerchantAuthMiddleware::class)
    ->middleware(MerchantCheckBaseInfoMiddleware::class)
    ->middleware(LogMiddleware::class);
