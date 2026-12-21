<?php
// +----------------------------------------------------------------------
// | 每食达 · 小程序「本单分润明细」路由
// | 前缀：/api/meishida/order/profit-detail（omain 小程序登录 token）
// | 说明：route/api.php 自动 include 本目录全部文件；UserTokenMiddleware 显式挂载
// +----------------------------------------------------------------------
use app\common\middleware\UserTokenMiddleware;
use think\facade\Route;

Route::group('meishida/order', function () {
    Route::get('profit-detail', [app\controller\api\meishida\OrderProfitDetailController::class, 'detail']);
})->middleware(UserTokenMiddleware::class);
