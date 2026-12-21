<?php
// +----------------------------------------------------------------------
// | 每食达 V3 Phase1 · B1 工作台只读路由（Workbench BFF）
// | 前缀：/sys/meishida/workbench；仅 GET 只读（无任何写接口）
// | 权限：_form 与 eb_system_menu.route 一一对应（节点见 sql/01-menu-ia.sql）：
// |       - 菜单/节点：12391 权限 · 工作台汇总（meishida/workbench/summary）
// |       - 菜单/节点：12392 权限 · 工作台列表（meishida/workbench/lst）
// |       挂 12303 工作台；旧 /sys/meishida/todo/*（12304/12305）保留不动。
// |       route name：meishidaWorkbenchSummary / meishidaWorkbenchLst（便于排查）
// +----------------------------------------------------------------------
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/workbench', function () {
        Route::get('summary', '/summary')->name('meishidaWorkbenchSummary')->option([
            '_alias' => '工作台汇总',
            '_auth' => true,
            '_form' => 'meishida/workbench/summary',
        ]);
        Route::get('lst', '/lst')->name('meishidaWorkbenchLst')->option([
            '_alias' => '工作台任务列表',
            '_auth' => true,
            '_form' => 'meishida/workbench/lst',
        ]);
    })->prefix('admin.meishida.Workbench');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
