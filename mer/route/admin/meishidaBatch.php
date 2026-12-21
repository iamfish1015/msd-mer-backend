<?php
// +----------------------------------------------------------------------
// | V5.15 · 平台批量路由（本批「安全附加式」变体）
// | 变更说明（相对交付包）：
// |   1) 交付包把 audit/batch、manage/batch 直接挂到与现网**同 URL** 的路径上，
// |      会顶掉已上线 PC 正在用的老控制器（老审核批量支持 dry_run=1 预检）。
// |      本批改为新路径 `.../batch-v5`，老路由/老控制器一字不动（零回归）。
// |   2) 新增平台待办 V5 新契约路径：/sys/meishida/todo/v5/summary（旧 /summary 不动）。
// +----------------------------------------------------------------------
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/product', function () {
        Route::post('audit/batch-v5', [\app\controller\admin\meishida\ProductBatch::class, 'auditBatch'])
            ->name('meishidaProductAuditBatchV5')
            ->option(['_alias' => '商品审核批量通过（V5 执行记录版）', '_auth' => true, '_form' => 'meishida/product/audit/batch']);
        Route::post('manage/batch-v5', [\app\controller\admin\meishida\ProductBatch::class, 'manageBatch'])
            ->name('meishidaProductManageBatchV5')
            ->option(['_alias' => '商品批量上下架（V5 执行记录版）', '_auth' => true, '_form' => 'meishida/product/manage/batch']);
    });

    Route::group('meishida/batch/job', function () {
        Route::get('lst', [\app\controller\admin\meishida\BatchJob::class, 'lst'])
            ->name('meishidaBatchJobLst')
            ->option(['_alias' => '批量执行记录', '_auth' => true, '_form' => 'meishida/batch/job/lst']);
        Route::get('detail', [\app\controller\admin\meishida\BatchJob::class, 'detail'])
            ->name('meishidaBatchJobDetail')
            ->option(['_alias' => '批量执行详情', '_auth' => true, '_form' => 'meishida/batch/job/lst']);
        Route::get('download', [\app\controller\admin\meishida\BatchJob::class, 'download'])
            ->name('meishidaBatchJobDownload')
            ->option(['_alias' => '失败行下载', '_auth' => true, '_form' => 'meishida/batch/job/lst']);
    });

    Route::group('meishida/todo', function () {
        Route::get('v5/summary', [\app\controller\admin\meishida\TodoV5::class, 'summary'])
            ->name('meishidaTodoV5Summary')
            ->option(['_alias' => '平台待办汇总（V5 新契约）', '_auth' => true, '_form' => 'meishida/todo/summary']);
    });
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
