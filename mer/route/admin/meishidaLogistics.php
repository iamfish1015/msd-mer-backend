<?php
// +----------------------------------------------------------------------
// | 每食达 B3：PC 平台后台履约路由（自动加载：route/admin/*.php）
// | OWNER: b3-be-core（注册）| 业务：flow-a / flow-b（见各 controller 头注释）
// | 前缀：/sys/meishida/logistics/*
// | 鉴权：AdminTokenMiddleware + AdminAuthMiddleware；route name = 权限码（与 eb_system_menu 10689–10697 对应）：
// |   meishidaLogisticsBoardLst / meishidaLogisticsBatchLst / meishidaLogisticsHandover
// |   / meishidaLogisticsPrint / meishidaLogisticsExceptionResolve
// | 注意：static 路由（batch/create、batch/status）先于动态 batch/:batchNo 注册。
// +----------------------------------------------------------------------

use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;
use app\controller\admin\meishida\LogisticsController;
use app\controller\admin\meishida\LogisticsExceptionController;

Route::group(function () {
    Route::group('meishida/logistics', function () {
        // ---- 看板 / 订单 / 轨迹（权限：看板列表）----
        Route::get('board', [LogisticsController::class, 'board'])
            ->name('meishidaLogisticsBoardLst')->option(['_alias' => '履约看板', '_auth' => true]);
        Route::get('orders', [LogisticsController::class, 'orders'])
            ->name('meishidaLogisticsBoardLst')->option(['_alias' => '平台同城订单', '_auth' => true]);
        Route::get('trace', [LogisticsController::class, 'trace'])
            ->name('meishidaLogisticsBoardLst')->option(['_alias' => '平台订单轨迹', '_auth' => true]);

        // ---- 批次（权限：批次列表）----
        Route::get('batches', [LogisticsController::class, 'batches'])
            ->name('meishidaLogisticsBatchLst')->option(['_alias' => '批次列表', '_auth' => true]);
        Route::post('batch/create', [LogisticsController::class, 'batchCreate'])
            ->name('meishidaLogisticsBatchLst')->option(['_alias' => '平台代建批次', '_auth' => true]);
        Route::get('batch/:batchNo', [LogisticsController::class, 'batchDetail'])
            ->name('meishidaLogisticsBatchLst')->option(['_alias' => '批次详情', '_auth' => true]);

        // ---- 批次状态推进 / 交邮政 / 导出（权限：交邮政/导出）----
        Route::post('batch/status', [LogisticsController::class, 'batchStatus'])
            ->name('meishidaLogisticsHandover')->option(['_alias' => '批次状态推进', '_auth' => true]);
        Route::post('handover', [LogisticsController::class, 'handover'])
            ->name('meishidaLogisticsHandover')->option(['_alias' => '平台交邮政', '_auth' => true]);
        Route::get('export', [LogisticsController::class, 'export'])
            ->name('meishidaLogisticsHandover')->option(['_alias' => '邮政导出', '_auth' => true]);

        // ---- 平台仓代打 / 回单（权限：平台代打/回单）----
        Route::post('print', [LogisticsController::class, 'print'])
            ->name('meishidaLogisticsPrint')->option(['_alias' => '平台仓代打', '_auth' => true]);
        Route::post('receipt', [LogisticsController::class, 'receipt'])
            ->name('meishidaLogisticsPrint')->option(['_alias' => '平台回单/运单回填', '_auth' => true]);

        // ---- 异常工作台（权限：异常处置）----
        Route::get('exception/lst', [LogisticsExceptionController::class, 'lst'])
            ->name('meishidaLogisticsExceptionResolve')->option(['_alias' => '异常列表', '_auth' => true]);
        Route::post('exception/resolve', [LogisticsExceptionController::class, 'resolve'])
            ->name('meishidaLogisticsExceptionResolve')->option(['_alias' => '异常处置', '_auth' => true]);
    });
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
