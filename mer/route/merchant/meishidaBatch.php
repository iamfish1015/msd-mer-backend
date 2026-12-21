<?php
// +----------------------------------------------------------------------
// | V5.15 · 商户批量路由（演练修正版 v2：补 MerchantAuthMiddleware）
// | POST /mer/meishida/order/batch-ship
// | GET  /mer/meishida/batch/job/{lst,detail,download}
// | 修正点：交付包仅写了路由、未挂鉴权链；与其它 /mer 路由一致补齐
// |   MerchantToken + MerchantAuth + AllowOrigin + Log（店主 level=0 天然放行；
// |   子账号需下批登记权限节点，本批按“超管/店主可用”收敛）。
// +----------------------------------------------------------------------
use app\common\middleware\AllowOriginMiddleware;
use app\common\middleware\LogMiddleware;
use app\common\middleware\MerchantAuthMiddleware;
use app\common\middleware\MerchantTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida', function () {
        Route::post('order/batch-ship', [\app\controller\merchant\meishida\OrderBatch::class, 'ship'])
            ->name('merchantMeishidaOrderBatchShip')
            ->option(['_alias' => '批量发货', '_auth' => true, '_form' => 'meishida/order/batch-ship']);

        Route::group('batch/job', function () {
            Route::get('lst', [\app\controller\merchant\meishida\OrderBatch::class, 'jobLst'])
                ->name('merchantMeishidaBatchJobLst')
                ->option(['_alias' => '批量执行记录', '_auth' => true, '_form' => 'meishida/batch/job/lst']);
            Route::get('detail', [\app\controller\merchant\meishida\OrderBatch::class, 'jobDetail'])
                ->name('merchantMeishidaBatchJobDetail')
                ->option(['_alias' => '批量执行详情', '_auth' => true, '_form' => 'meishida/batch/job/lst']);
            Route::get('download', [\app\controller\merchant\meishida\OrderBatch::class, 'download'])
                ->name('merchantMeishidaBatchJobDownload')
                ->option(['_alias' => '失败行下载', '_auth' => true, '_form' => 'meishida/batch/job/lst']);
        });
    });
})->middleware(MerchantTokenMiddleware::class, true)
    ->middleware(MerchantAuthMiddleware::class)
    ->middleware(AllowOriginMiddleware::class)
    ->middleware(LogMiddleware::class);
