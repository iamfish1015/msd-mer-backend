<?php
// +----------------------------------------------------------------------
// | 每食达 P3-1：邮政到团批次路由（平台后台）
// | 前缀：/sys/meishida/group-delivery
// +----------------------------------------------------------------------
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/group-delivery', function () {
        Route::get('lst', '/lst')->option(['_alias' => '到团批次列表', '_auth' => true, '_form' => 'meishida/group-delivery/lst']);
        Route::get('detail/:batchId', '/detail')->option(['_alias' => '到团批次详情', '_auth' => true, '_form' => 'meishida/group-delivery/detail']);
        Route::post('status', '/status')->option(['_alias' => '更新批次状态', '_auth' => true, '_form' => 'meishida/group-delivery/status']);
        Route::get('receipts', '/receiptLst')->option(['_alias' => '批次回单', '_auth' => true, '_form' => 'meishida/group-delivery/receipts']);
        Route::post('statement/generate', '/statementGenerate')->option(['_alias' => '生成月度对账单', '_auth' => true, '_form' => 'meishida/group-delivery/statement/generate']);
        Route::get('statement/lst', '/statementLst')->option(['_alias' => '对账单列表', '_auth' => true, '_form' => 'meishida/group-delivery/statement/lst']);
        Route::get('statement/detail/:statementId', '/statementDetail')->option(['_alias' => '对账单详情', '_auth' => true, '_form' => 'meishida/group-delivery/statement/detail']);
        Route::post('statement/confirm', '/statementConfirm')->option(['_alias' => '确认/结算对账单', '_auth' => true, '_form' => 'meishida/group-delivery/statement/confirm']);
        Route::get('exception/lst', [app\controller\admin\meishida\GroupDeliveryException::class, 'lst'])->option(['_alias' => '异常列表', '_auth' => true, '_form' => 'meishida/group-delivery/exception/lst']);
        Route::get('exception/detail/:exceptionId', [app\controller\admin\meishida\GroupDeliveryException::class, 'detail'])->option(['_alias' => '异常详情', '_auth' => true, '_form' => 'meishida/group-delivery/exception/detail']);
        Route::post('exception/respond', [app\controller\admin\meishida\GroupDeliveryException::class, 'respond'])->option(['_alias' => '客服响应', '_auth' => true, '_form' => 'meishida/group-delivery/exception/respond']);
        Route::post('exception/conclude', [app\controller\admin\meishida\GroupDeliveryException::class, 'conclude'])->option(['_alias' => '客服结论/赔付', '_auth' => true, '_form' => 'meishida/group-delivery/exception/conclude']);
        Route::get('exception/stats', [app\controller\admin\meishida\GroupDeliveryException::class, 'stats'])->option(['_alias' => '异常统计', '_auth' => true, '_form' => 'meishida/group-delivery/exception/stats']);
    })->prefix('admin.meishida.GroupDelivery');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
