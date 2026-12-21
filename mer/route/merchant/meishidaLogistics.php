<?php
// +----------------------------------------------------------------------
// | 每食达 B3：PC 商家后台履约路由（自动加载：route/merchant/*.php）
// | OWNER: b3-be-core（注册）| 业务：flow-a（orders/print）、flow-b（trace）
// | 前缀：/mer/meishida/logistics/*
// | 鉴权：MerchantTokenMiddleware（merId 仅从 token 取）+ MerchantAuthMiddleware
// +----------------------------------------------------------------------

use app\common\middleware\AllowOriginMiddleware;
use app\common\middleware\LogMiddleware;
use app\common\middleware\MerchantAuthMiddleware;
use app\common\middleware\MerchantTokenMiddleware;
use think\facade\Route;
use app\controller\merchant\meishida\LogisticsController;

Route::group(function () {
    Route::group('meishida/logistics', function () {
        Route::get('orders', [LogisticsController::class, 'orders'])->option(['_alias' => '同城订单列表（商户）', '_auth' => true]);
        Route::post('print', [LogisticsController::class, 'print'])->option(['_alias' => '商户打单/补打', '_auth' => true]);
        Route::get('trace', [LogisticsController::class, 'trace'])->option(['_alias' => '同城订单轨迹（商户）', '_auth' => true]);
    });
})->middleware(MerchantTokenMiddleware::class, true)
    ->middleware(MerchantAuthMiddleware::class)
    ->middleware(AllowOriginMiddleware::class)
    ->middleware(LogMiddleware::class);
