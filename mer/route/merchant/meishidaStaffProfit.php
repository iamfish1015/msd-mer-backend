<?php
// +----------------------------------------------------------------------
// | 每食达 P1-1：商户业务员内部分润（商户后台，商家 token）
// | 前缀：/merchant/meishida/staff-profit
// +----------------------------------------------------------------------
use app\common\middleware\AllowOriginMiddleware;
use app\common\middleware\LogMiddleware;
use app\common\middleware\MerchantAuthMiddleware;
use app\common\middleware\MerchantTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/staff-profit', function () {
        Route::get('lst', '/lst')->option(['_alias' => '业务员分润列表', '_auth' => false]);
        Route::post('save', '/save')->option(['_alias' => '设置业务员分润', '_auth' => false]);
        Route::post('remove/:staffUid', '/remove')->option(['_alias' => '停用业务员分润', '_auth' => false]);
        // 1.0.269 · 分润测算（只读试算；开关 msd_ai_staff_profit_sim_enabled 默认 0；不写库/不改配置）
        Route::get('sim-config', '/simConfig')->option(['_alias' => '业务员提成测算配置', '_auth' => false]);
        Route::post('simulate', '/simulate')->option(['_alias' => '业务员提成测算', '_auth' => false]);
    })->prefix('merchant.meishida.StaffProfit');
})->middleware(MerchantTokenMiddleware::class, true)
    ->middleware(MerchantAuthMiddleware::class)
    ->middleware(AllowOriginMiddleware::class)
    ->middleware(LogMiddleware::class);
