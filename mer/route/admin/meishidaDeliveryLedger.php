<?php
// +----------------------------------------------------------------------
// | 每食达：同城配送台账路由（平台后台）
// | 前缀：/sys/meishida/delivery-ledger
// +----------------------------------------------------------------------
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/delivery-ledger', function () {
        Route::get('batches', '/batches')->option(['_alias' => '配送批次列表', '_auth' => true, '_form' => 'meishida/delivery-ledger/batches']);
        Route::get('batch/:batchId', '/batchDetail')->option(['_alias' => '配送批次详情', '_auth' => true, '_form' => 'meishida/delivery-ledger/batch']);
        Route::post('generate', '/generate')->option(['_alias' => '生成配送批次', '_auth' => true, '_form' => 'meishida/delivery-ledger/generate']);
        Route::post('batch/:batchId/status', '/batchStatus')->option(['_alias' => '推进配送批次状态', '_auth' => true, '_form' => 'meishida/delivery-ledger/batch/status']);
        Route::post('batch/order/:id', '/updateBatchOrder')->option(['_alias' => '更新配送逐单', '_auth' => true, '_form' => 'meishida/delivery-ledger/batch/order']);
        Route::post('batch/order/:id/receipt', '/uploadReceipt')->option(['_alias' => '上传配送回单', '_auth' => true, '_form' => 'meishida/delivery-ledger/batch/order/receipt']);
        Route::delete('batch/receipt/:receiptId', '/deleteReceipt')->option(['_alias' => '删除配送回单', '_auth' => true, '_form' => 'meishida/delivery-ledger/batch/receipt']);
        Route::get('statements', '/statements')->option(['_alias' => '邮政对账单列表', '_auth' => true, '_form' => 'meishida/delivery-ledger/statements']);
        Route::get('statement/:statId', '/statementDetail')->option(['_alias' => '邮政对账单详情', '_auth' => true, '_form' => 'meishida/delivery-ledger/statement']);
        Route::post('statement/generate', '/generateStatements')->option(['_alias' => '生成邮政对账单', '_auth' => true, '_form' => 'meishida/delivery-ledger/statement/generate']);
        Route::post('statement/adjust/:statId', '/adjustStatement')->option(['_alias' => '调整对账单金额', '_auth' => true, '_form' => 'meishida/delivery-ledger/statement/adjust']);
        Route::post('statement/confirm/:statId', '/confirmStatement')->option(['_alias' => '确认对账单', '_auth' => true, '_form' => 'meishida/delivery-ledger/statement/confirm']);
    })->prefix('admin.meishida.DeliveryLedger');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
