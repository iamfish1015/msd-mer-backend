<?php
// +----------------------------------------------------------------------
// | 每食达 V5.13 · 配送员打卡 `/api` 薄别名路由（小程序 user token）
// | 前缀：/api/meishida/logistics/node/*
// | 鉴权：UserTokenMiddleware（只认用户 token）；商户归属由控制器反查订单 + 服务层校验
// | 3 条：POST report / GET progress / GET steps（逻辑完全复用 /mer 同一 Service）
// +----------------------------------------------------------------------

use app\common\middleware\UserTokenMiddleware;
use app\controller\api\meishida\LogisticsNodeController;
use think\facade\Route;

Route::group('meishida/logistics/node', function () {
    Route::post('report', [LogisticsNodeController::class, 'report'])
        ->option(['_alias' => '配送员打卡上报（小程序）', '_auth' => true]);
    Route::get('progress', [LogisticsNodeController::class, 'progress'])
        ->option(['_alias' => '配送员打卡进度（小程序）', '_auth' => true]);
    Route::get('steps', [LogisticsNodeController::class, 'steps'])
        ->option(['_alias' => '配送员打卡节点定义（小程序）', '_auth' => true]);
})->middleware(UserTokenMiddleware::class);
