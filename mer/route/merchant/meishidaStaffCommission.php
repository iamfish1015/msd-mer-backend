<?php
// +----------------------------------------------------------------------
// | 每食达：商户销售员提成路由（商户 PC 后台，商家 token）
// | 前缀：/merchant/meishida/staff-commission
// +----------------------------------------------------------------------
use app\common\middleware\AllowOriginMiddleware;
use app\common\middleware\LogMiddleware;
use app\common\middleware\MerchantAuthMiddleware;
use app\common\middleware\MerchantTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/staff-commission', function () {
        Route::get('overview', '/overview')->option(['_alias' => '销售员提成总览', '_auth' => true]);
        Route::get('limits', '/limits')->option(['_alias' => '提成率上限', '_auth' => true]);
        Route::get('ledger', '/ledger')->option(['_alias' => '销售员提成台账', '_auth' => true]);
        Route::get('customers', '/customers')->option(['_alias' => '客户归属列表', '_auth' => true]);
        Route::post('assign', '/assign')->option(['_alias' => '指派客户归属', '_auth' => true]);
        Route::post('release-staff', '/releaseStaff')->option(['_alias' => '销售员离职处置', '_auth' => true]);
    })->prefix('merchant.meishida.StaffCommission');
})->middleware(MerchantTokenMiddleware::class, true)
    ->middleware(MerchantAuthMiddleware::class)
    ->middleware(AllowOriginMiddleware::class)
    ->middleware(LogMiddleware::class);
