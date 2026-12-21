<?php
// +----------------------------------------------------------------------
// | 每食达：后台「维护 → 隐藏菜单」路由（2026-12-10）
// | 前缀：/sys/meishida/hidden-menu
// +----------------------------------------------------------------------
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/hidden-menu', function () {
        Route::get('lst', '/lst')->option(['_alias' => '隐藏菜单列表', '_auth' => true, '_form' => 'meishida/hidden-menu/lst']);
        Route::post('show', '/show')->option(['_alias' => '恢复隐藏菜单', '_auth' => true, '_form' => 'meishida/hidden-menu/show']);
    })->prefix('admin.meishida.HiddenMenu');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
