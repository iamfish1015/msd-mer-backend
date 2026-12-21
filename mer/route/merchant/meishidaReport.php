<?php
// +----------------------------------------------------------------------
// | 每食达：A6 商户分佣报表（D-628）
// | 前缀：/mer/meishida/report
// +----------------------------------------------------------------------
use app\common\middleware\AllowOriginMiddleware;
use app\common\middleware\LogMiddleware;
use app\common\middleware\MerchantAuthMiddleware;
use app\common\middleware\MerchantTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/report', function () {
        Route::get('summary', '/summary')->option(['_alias' => '本店分佣汇总', '_auth' => true]);
        Route::get('breakdown', '/breakdown')->option(['_alias' => '本店分佣明细', '_auth' => true]);
    })->prefix('merchant.meishida.Report');
})->middleware(AllowOriginMiddleware::class)
    ->middleware(MerchantTokenMiddleware::class, true)
    ->middleware(MerchantAuthMiddleware::class)
    ->middleware(LogMiddleware::class);
