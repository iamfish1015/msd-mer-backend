<?php
// +----------------------------------------------------------------------
// | 每食达：商户销售员提成路由（小程序 C 端 + 商户端）
// | 前缀：/api/meishida/staff-commission（销售员本人）
// |       /api/meishida/merchant/staff-commission（商户管理员）
// +----------------------------------------------------------------------

use app\common\middleware\UserTokenMiddleware;
use think\facade\Route;

// 销售员本人：我的客户 / 我的提成 / 客户码 / 客户扫码绑定
Route::group('meishida/staff-commission', function () {
    Route::get('dashboard', [app\controller\api\meishida\StaffCommissionController::class, 'dashboard']);
    Route::get('customers', [app\controller\api\meishida\StaffCommissionController::class, 'customers']);
    Route::get('commissions', [app\controller\api\meishida\StaffCommissionController::class, 'commissions']);
    Route::get('wallet', [app\controller\api\meishida\StaffCommissionController::class, 'wallet']);
    Route::get('rate', [app\controller\api\meishida\StaffCommissionController::class, 'myRate']);
    Route::post('code', [app\controller\api\meishida\StaffCommissionController::class, 'createCode']);
    Route::get('codes', [app\controller\api\meishida\StaffCommissionController::class, 'codes']);
    Route::post('code/toggle', [app\controller\api\meishida\StaffCommissionController::class, 'toggleCode']);
    Route::post('bind', [app\controller\api\meishida\StaffCommissionController::class, 'bind']);
})->middleware(UserTokenMiddleware::class);

// 商户管理员：本店销售员提成总览 / 上限 / 台账 / 客户归属 / 指派 / 离职处置
Route::group('meishida/merchant/staff-commission', function () {
    Route::get('overview', [app\controller\api\meishida\MerchantStaffCommissionController::class, 'overview']);
    Route::get('limits', [app\controller\api\meishida\MerchantStaffCommissionController::class, 'limits']);
    Route::get('ledger', [app\controller\api\meishida\MerchantStaffCommissionController::class, 'ledger']);
    Route::get('customers', [app\controller\api\meishida\MerchantStaffCommissionController::class, 'customers']);
    Route::post('assign', [app\controller\api\meishida\MerchantStaffCommissionController::class, 'assign']);
    Route::post('release-staff', [app\controller\api\meishida\MerchantStaffCommissionController::class, 'releaseStaff']);
})->middleware(UserTokenMiddleware::class);
