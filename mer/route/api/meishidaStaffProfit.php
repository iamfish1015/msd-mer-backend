<?php
// +----------------------------------------------------------------------
// | 每食达 P1-1：商户业务员内部分润路由（小程序）
// | 前缀：/api/meishida/merchant/staff-profit
// +----------------------------------------------------------------------

use app\common\middleware\UserTokenMiddleware;
use think\facade\Route;

Route::group('meishida/merchant/staff-profit', function () {
    Route::get('lst', [app\controller\api\meishida\MerchantStaffProfitController::class, 'lst']);
    Route::post('save', [app\controller\api\meishida\MerchantStaffProfitController::class, 'save']);
    Route::post('remove', [app\controller\api\meishida\MerchantStaffProfitController::class, 'remove']);
    Route::get('my', [app\controller\api\meishida\MerchantStaffProfitController::class, 'my']);
    // 1.0.269 · 分润测算（小程序商户端，同口径；只读试算；开关 msd_ai_staff_profit_sim_enabled 默认 0）
    Route::get('sim-config', [app\controller\api\meishida\MerchantStaffProfitController::class, 'simConfig']);
    Route::post('simulate', [app\controller\api\meishida\MerchantStaffProfitController::class, 'simulate']);
})->middleware(UserTokenMiddleware::class);
