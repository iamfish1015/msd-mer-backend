<?php
// +----------------------------------------------------------------------
// | 每食达 V5：小程序消息汇总路由（买家 / 商户）+ 商户客服显式已读
// | 前缀：/api/meishida/message/summary、/api/meishida/merchant/message/summary、
// |       POST /api/meishida/merchant/kefu/read
// | 说明：由 route/api.php 自动 include 到 `/api/` 组；UserTokenMiddleware（买家 token；商户=员工绑定）。
// |       现有 /api/meishida/kefu/*、/api/meishida/merchant/kefu/{sessions,history,reply,phrases} 不动。
// +----------------------------------------------------------------------
use app\common\middleware\UserTokenMiddleware;
use think\facade\Route;

Route::group('meishida/message', function () {
    Route::get('summary', [app\controller\api\meishida\MessageController::class, 'summary']);
})->middleware(UserTokenMiddleware::class);

Route::group('meishida/merchant/message', function () {
    Route::get('summary', [app\controller\api\meishida\MessageController::class, 'merchantSummary']);
})->middleware(UserTokenMiddleware::class);

Route::group('meishida/merchant/kefu', function () {
    Route::post('read', [app\controller\api\meishida\MerchantKefuController::class, 'read']);
})->middleware(UserTokenMiddleware::class);
