<?php
// +----------------------------------------------------------------------
// | 每食达：支付对账（平台后台）路由
// | 前缀：/sys/meishida/pay-recon
// | 数据由 CLI msd:pay-recon 落表；本组只提供只读查询（批次/差异）
// +----------------------------------------------------------------------
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/pay-recon', function () {
        Route::get('batches', '/batches')->option(['_alias' => '对账批次列表', '_auth' => true, '_form' => 'meishida/pay-recon/batches']);
        Route::get('diffs', '/diffs')->option(['_alias' => '对账差异列表', '_auth' => true, '_form' => 'meishida/pay-recon/diffs']);
    })->prefix('admin.meishida.PayRecon');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
