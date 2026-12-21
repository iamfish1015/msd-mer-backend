<?php
// +----------------------------------------------------------------------
// | 每食达：0 元单支付二次确认路由（P0-② 0 元单保护）
// | 前缀：/sys/meishida/zero-pay
// +----------------------------------------------------------------------
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/zero-pay', function () {
        Route::get('lst', '/lst')->name('meishidaZeroPayLst')->option(['_alias' => '0元单确认列表', '_auth' => true]);
        Route::get('summary', '/summary')->name('meishidaZeroPaySummary')->option(['_alias' => '0元单状态统计', '_auth' => true]);
        Route::get('detail/:id', '/detail')->name('meishidaZeroPayDetail')->option(['_alias' => '0元单详情', '_auth' => true]);
        Route::post('confirm', '/confirm')->name('meishidaZeroPayConfirm')->option(['_alias' => '确认0元单支付', '_auth' => true]);
        Route::post('refuse', '/refuse')->name('meishidaZeroPayRefuse')->option(['_alias' => '拒绝0元单', '_auth' => true]);
    })->prefix('admin.meishida.ZeroPay');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
