<?php
// +----------------------------------------------------------------------
// | 每食达：B2b 退款后台入口路由（平台后台）
// | 前缀：/sys/meishida/order/b2b-refund
// +----------------------------------------------------------------------
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/order', function () {
        Route::get('b2b-refund/form/:id', '/form')->option(['_alias' => 'B2b退款表单', '_auth' => true, '_form' => 'meishida/order/b2b-refund/form']);
        Route::get('b2b-refund/state/:id', '/state')->option(['_alias' => 'B2b退款进度', '_auth' => true, '_form' => 'meishida/order/b2b-refund/state']);
        Route::post('b2b-refund', '/refund')->option(['_alias' => 'B2b退款发起', '_auth' => true, '_form' => 'meishida/order/b2b-refund']);
    })->prefix('admin.meishida.B2bRefund');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
