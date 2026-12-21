<?php
// +----------------------------------------------------------------------
// | 每食达 · 买家端「AI 自动回复」路由（投诉）
// +----------------------------------------------------------------------
// | 文件：route/api/meishidaKefuAiAutoReply.php（route/api.php 会 scandir 自动载入）
// | 路由：POST /api/meishida/kefu/complaint（UserTokenMiddleware，与既有 /api/meishida/kefu/* 同族）
// | 说明：与 route/api/meishida.php 里的 meishida/kefu 组不冲突（ThinkPHP 按注册顺序匹配，路径不重复）。
// +----------------------------------------------------------------------

use app\common\middleware\UserTokenMiddleware;
use think\facade\Route;

Route::group('meishida/kefu', function () {
    Route::post('complaint', [app\controller\api\meishida\KefuAutoReplyController::class, 'complaint']);
})->middleware(UserTokenMiddleware::class);
