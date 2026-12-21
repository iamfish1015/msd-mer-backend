<?php
// +----------------------------------------------------------------------
// | 每食达 · 小程序 API 路由 · 分润「对外合作线」（职人端）
// | 前缀：/api/meishida/profit/external
// | 说明：route/api.php 自动 include 本目录全部文件；UserTokenMiddleware 显式挂载
// | 只有一条读接口 + 一条详情；职人只能看本人（服务端按 token uid 过滤）
// +----------------------------------------------------------------------
use think\facade\Route;
use app\common\middleware\UserTokenMiddleware;

Route::group('meishida/profit/external', function () {
    // 我的对外合作（小程序职人卡片：橙 🔗；与蓝色 🤝「我的联盟」并列）
    Route::get('', [app\controller\api\meishida\ProfitExternalController::class, 'index']);
    Route::get('detail', [app\controller\api\meishida\ProfitExternalController::class, 'detail']);
})->middleware(UserTokenMiddleware::class);
