<?php
// +----------------------------------------------------------------------
// | 每食达 V5.16 · 平台端全局搜索路由
// | 前缀：/sys/meishida/search
// | 说明：放到 backend/route/admin/ 目录即自动加载（route/admin.php 会 scandir）。
// +----------------------------------------------------------------------
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida', function () {
        Route::get('search', '/index')->option(['_alias' => '全局搜索', '_auth' => true]);
    })->prefix('admin.meishida.Search');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
