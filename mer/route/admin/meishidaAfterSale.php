<?php
// +----------------------------------------------------------------------
// | 每食达：平台售后审核路由（P0-① 售后退款闭环）
// | 前缀：/sys/meishida/after-sale
// +----------------------------------------------------------------------
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/after-sale', function () {
        Route::get('lst', '/lst')->name('meishidaAfterSaleLst')->option(['_alias' => '售后审核列表', '_auth' => true]);
        Route::get('summary', '/summary')->name('meishidaAfterSaleSummary')->option(['_alias' => '售后状态统计', '_auth' => true]);
        Route::get('detail/:id', '/detail')->name('meishidaAfterSaleDetail')->option(['_alias' => '售后详情', '_auth' => true]);
        Route::post('audit', '/audit')->name('meishidaAfterSaleAudit')->option(['_alias' => '售后审核（同意退款/拒绝）', '_auth' => true]);
        Route::post('retry-refund', '/retryRefund')->name('meishidaAfterSaleRetryRefund')->option(['_alias' => '退款失败重试', '_auth' => true]);
    })->prefix('admin.meishida.AfterSale');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
