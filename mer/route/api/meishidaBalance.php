<?php
// +----------------------------------------------------------------------
// | 每食达二开：预存 A 线 C 端路由（route/api.php 自动 include 本目录全部文件）
// | 前缀：/api/meishida/balance
// | 鉴权：全部登录态（UserTokenMiddleware）；未登录 401。
// | 说明：充值下单只做「建单 + 返回支付参数」，回调入账走原生 /api/pay/:type（A-P0-01 已幂等）。
// +----------------------------------------------------------------------
use app\common\middleware\UserTokenMiddleware;
use think\facade\Route;

Route::group('meishida/balance', function () {
    // 只读
    Route::get('info', [app\controller\api\meishida\BalanceController::class, 'info']);
    Route::get('packages', [app\controller\api\meishida\BalanceController::class, 'packages']);
    Route::get('agreement', [app\controller\api\meishida\BalanceController::class, 'agreement']);
    // 流水：静态段先于 :id 注册，避免 complete_match 下被参数路由吃掉
    Route::get('log/list', [app\controller\api\meishida\BalanceController::class, 'logList']);
    Route::get('log/:id', [app\controller\api\meishida\BalanceController::class, 'logDetail']);
    // 充值：建单（POST）+ 结果轮询（GET）
    Route::post('recharge/create', [app\controller\api\meishida\BalanceController::class, 'rechargeOrder']);
    Route::get('recharge/:sn', [app\controller\api\meishida\BalanceController::class, 'rechargeResult']);
    // 老板/施工单简写别名：/api/meishida/balance/log（A-P0-06 任务书写法）= log/list
    Route::get('log', [app\controller\api\meishida\BalanceController::class, 'logList']);
})->middleware(UserTokenMiddleware::class);

// 施工单击简写别名：/api/meishida/recharge/create、/api/meishida/recharge/:sn
// （41 号文 A-API-03/04 的规范路径是 /api/meishida/balance/recharge/*，两套同时可用，前端只认一套）
Route::group('meishida/recharge', function () {
    Route::post('create', [app\controller\api\meishida\BalanceController::class, 'rechargeOrder']);
    Route::get(':sn', [app\controller\api\meishida\BalanceController::class, 'rechargeResult']);
})->middleware(UserTokenMiddleware::class);
