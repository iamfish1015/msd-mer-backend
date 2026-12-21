<?php
// +----------------------------------------------------------------------
// | 每食达：G6 平台佣金看板路由（D-519）
// | 前缀：/sys/meishida/brokerage
// +----------------------------------------------------------------------
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/brokerage', function () {
        Route::get('summary', '/summary')->option(['_alias' => '佣金看板汇总', '_auth' => true, '_form' => 'meishida/brokerage/summary']);
        Route::get('records', '/records')->option(['_alias' => '佣金结算明细', '_auth' => true, '_form' => 'meishida/brokerage/records']);
    })->prefix('admin.meishida.Brokerage');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
