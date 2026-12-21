<?php
// +----------------------------------------------------------------------
// | 每食达：配送监控看板路由（平台后台）
// | 前缀：/sys/meishida/delivery-monitor
// +----------------------------------------------------------------------
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/delivery-monitor', function () {
        Route::get('lst', '/lst')->option(['_alias' => '配送监控列表', '_auth' => true, '_form' => 'meishida/delivery-monitor/lst']);
        Route::get('detail/:orderId', '/detail')->option(['_alias' => '配送监控详情', '_auth' => true, '_form' => 'meishida/delivery-monitor/detail']);
    })->prefix('admin.meishida.DeliveryMonitor');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
