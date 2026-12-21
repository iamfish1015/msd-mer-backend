<?php
// +----------------------------------------------------------------------
// | 每食达：平台「待办中心」只读路由（1.0.269 · 待办 Lite）
// | 前缀：/sys/meishida/todo；仅 GET 只读（无任何写接口）
// | 权限：_form 与 eb_system_menu.route 一一对应（按钮级节点；菜单/节点见
// |       backend/install/msd_todo_lite_20261215.sql 或本包 sql/01-seed.sql：
// |       - 菜单 待办中心 route=/meishida/todo（挂 10385 每食达，sort=0）
// |       - 节点 meishida/todo/summary（权限 · 待办汇总）
// |       - 节点 meishida/todo/lst    （权限 · 待办列表）
// |       另带 route name：meishidaTodoSummary / meishidaTodoLst（便于 route_list 命名与排查）
// +----------------------------------------------------------------------
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/todo', function () {
        Route::get('summary', '/summary')->name('meishidaTodoSummary')->option([
            '_alias' => '平台待办汇总',
            '_auth' => true,
            '_form' => 'meishida/todo/summary',
        ]);
        Route::get('lst', '/lst')->name('meishidaTodoLst')->option([
            '_alias' => '平台待办列表',
            '_auth' => true,
            '_form' => 'meishida/todo/lst',
        ]);
    })->prefix('admin.meishida.Todo');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
