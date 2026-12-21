<?php
// +----------------------------------------------------------------------
// | 每食达 V5.13：打单机与打印 - 平台后台路由（自动加载：route/admin/*.php）
// | OWNER: b2-print
// | 前缀：/sys/meishida/print/*
// | 鉴权：AdminTokenMiddleware + AdminAuthMiddleware；route name = 权限码
// |   meishidaPrintDeviceLst / meishidaPrintDeviceSave / meishidaPrintDeviceStatus
// |   meishidaPrintDeviceTest / meishidaPrintTaskLst / meishidaPrintTaskCreate
// |   meishidaPrintTaskPrint / meishidaPrintPreview
// |   另：meishidaPrintReprintOverride（仅作「第 4 次补打」权限点，不给独立路由；
// |       运营需在「菜单管理」登记该 route 后才能对子账号真拦截，超管天然通过）
// | 注意：静态路由（device/lst、task/create、template/preview）必须先于 :id 动态路由注册。
// +----------------------------------------------------------------------

use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;
use app\controller\admin\meishida\PrintDeviceController;
use app\controller\admin\meishida\PrintTaskController;

Route::group(function () {
    Route::group('meishida/print', function () {
        // ---- 1~4 打印机管理 ----
        Route::get('device/lst', [PrintDeviceController::class, 'lst'])
            ->name('meishidaPrintDeviceLst')->option(['_alias' => '打印机清单', '_auth' => true]);
        Route::get('device/options', [PrintDeviceController::class, 'options'])
            ->name('meishidaPrintDeviceLst')->option(['_alias' => '打印机表单枚举', '_auth' => true]);
        Route::post('device/save', [PrintDeviceController::class, 'save'])
            ->name('meishidaPrintDeviceSave')->option(['_alias' => '新增/编辑打印机', '_auth' => true]);
        Route::post('device/refresh', [PrintDeviceController::class, 'refresh'])
            ->name('meishidaPrintDeviceLst')->option(['_alias' => '刷新打印机在线状态', '_auth' => true]);
        Route::post('device/:id/status', [PrintDeviceController::class, 'status'])
            ->name('meishidaPrintDeviceStatus')->option(['_alias' => '打印机启停', '_auth' => true]);
        Route::post('device/:id/test', [PrintDeviceController::class, 'test'])
            ->name('meishidaPrintDeviceTest')->option(['_alias' => '打印机测试打印', '_auth' => true]);

        // ---- 5~7 打印任务 / 重投 / 补打 ----
        Route::get('task/lst', [PrintTaskController::class, 'lst'])
            ->name('meishidaPrintTaskLst')->option(['_alias' => '打印任务查询', '_auth' => true]);
        Route::get('task/detail/:id', [PrintTaskController::class, 'detail'])
            ->name('meishidaPrintTaskLst')->option(['_alias' => '打印任务详情', '_auth' => true]);
        Route::post('task/create', [PrintTaskController::class, 'create'])
            ->name('meishidaPrintTaskCreate')->option(['_alias' => '发起打印任务', '_auth' => true]);
        Route::post('task/retry-due', [PrintTaskController::class, 'retryDue'])
            ->name('meishidaPrintTaskPrint')->option(['_alias' => '到期任务批量重投', '_auth' => true]);
        Route::post('task/:id/print', [PrintTaskController::class, 'print'])
            ->name('meishidaPrintTaskPrint')->option(['_alias' => '重投/补打', '_auth' => true]);

        // ---- 8 模板预览 ----
        Route::get('template/preview', [PrintTaskController::class, 'preview'])
            ->name('meishidaPrintPreview')->option(['_alias' => '单据模板预览', '_auth' => true]);
    });
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
