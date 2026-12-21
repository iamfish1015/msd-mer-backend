<?php
// +----------------------------------------------------------------------
// | 每食达 V5 · 关键操作审计 路由
// | 前缀：/sys/meishida/audit
// | 说明：注册到 route/admin/ 目录即生效（本项目 route/admin/*.php 自动加载）；
// |       若只允许超管可见，把节点挂在「系统 › 操作日志」菜单下并给超管角色授权。
// +----------------------------------------------------------------------
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/audit', function () {
        Route::get('lst', '/lst')->option(['_alias' => '关键操作审计-列表', '_auth' => true]);
        Route::get('options', '/options')->option(['_alias' => '关键操作审计-筛选项', '_auth' => true]);
        Route::get('detail/:id', '/detail')->option(['_alias' => '关键操作审计-详情', '_auth' => true]);
        Route::get('export', '/export')->option(['_alias' => '关键操作审计-导出', '_auth' => true]);
    })->prefix('admin.meishida.AuditLog');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
