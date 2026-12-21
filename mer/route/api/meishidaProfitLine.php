<?php
// +----------------------------------------------------------------------
// | 每食达 V4.1 合作线：小程序 API 路由（用户 token）
// | 前缀：/api/meishida/profit-line（商户端与职人端同前缀；职人端 distributor/*）
// | 说明：route/api.php 自动 include 本目录全部文件；UserTokenMiddleware 显式挂载
// +----------------------------------------------------------------------
use think\facade\Route;
use app\common\middleware\UserTokenMiddleware;

Route::group('meishida/profit-line', function () {
    // 商户端（小程序；主账号可写，员工只读）
    Route::get('plan', [app\controller\api\meishida\ProfitLineController::class, 'plan']);
    Route::get('pending', [app\controller\api\meishida\ProfitLineController::class, 'pending']);
    Route::post('pending/read', [app\controller\api\meishida\ProfitLineController::class, 'pendingRead']);
    Route::post('save', [app\controller\api\meishida\ProfitLineController::class, 'save']);
    Route::post('confirm', [app\controller\api\meishida\ProfitLineController::class, 'confirm']);
    Route::get('receipt', [app\controller\api\meishida\ProfitLineController::class, 'receipt']);
    Route::get('change/lst', [app\controller\api\meishida\ProfitLineController::class, 'changeLst']);
    Route::get('bill/lst', [app\controller\api\meishida\ProfitLineController::class, 'billLst']);
    Route::get('bill/summary', [app\controller\api\meishida\ProfitLineController::class, 'billSummary']);
    Route::get('bill/detail', [app\controller\api\meishida\ProfitLineController::class, 'billDetail']);
    Route::get('bill/export', [app\controller\api\meishida\ProfitLineController::class, 'billExport']);
    Route::post('appeal', [app\controller\api\meishida\ProfitLineController::class, 'appeal']);
    Route::get('appeal/lst', [app\controller\api\meishida\ProfitLineController::class, 'appealLst']);
    // 职人端（只读本人；不要求商户身份）
    Route::get('distributor/merchants', [app\controller\api\meishida\ProfitLineController::class, 'distributorMerchants']);
    Route::get('distributor/income', [app\controller\api\meishida\ProfitLineController::class, 'distributorIncome']);
    Route::get('distributor/summary', [app\controller\api\meishida\ProfitLineController::class, 'distributorSummary']);
})->middleware(UserTokenMiddleware::class);
