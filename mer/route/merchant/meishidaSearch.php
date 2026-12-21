<?php
// +----------------------------------------------------------------------
// | 每食达 V5.16 · 商户端全局搜索路由
// | 前缀：/mer/meishida/search
// | 说明：放到 backend/route/merchant/ 目录即自动加载；MerchantTokenMiddleware(true)
// |       表示强制商户登录态，mer_id 由中间件注入，控制器只读不传。
// +----------------------------------------------------------------------
use app\common\middleware\AllowOriginMiddleware;
use app\common\middleware\LogMiddleware;
use app\common\middleware\MerchantAuthMiddleware;
use app\common\middleware\MerchantTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida', function () {
        Route::get('search', '/index')->option(['_alias' => '全局搜索（商户）', '_auth' => false]);
    })->prefix('merchant.meishida.Search');
})->middleware(AllowOriginMiddleware::class)
    ->middleware(MerchantTokenMiddleware::class, true)
    ->middleware(MerchantAuthMiddleware::class)
    ->middleware(LogMiddleware::class);
