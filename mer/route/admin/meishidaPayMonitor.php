<?php
// +----------------------------------------------------------------------
// | 每食达：支付监控看板路由（平台后台）
// | 前缀：/sys/meishida/pay-monitor
// +----------------------------------------------------------------------
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/pay-monitor', function () {
        Route::get('overview', '/overview')->option(['_alias' => '支付监控总览', '_auth' => true, '_form' => 'meishida/pay-monitor/overview']);
        Route::get('lst', '/lst')->option(['_alias' => '支付告警列表', '_auth' => true, '_form' => 'meishida/pay-monitor/lst']);
        Route::get('detail/:id', '/detail')->option(['_alias' => '支付告警详情', '_auth' => true, '_form' => 'meishida/pay-monitor/detail']);
        Route::post('handle/:id', '/handle')->option(['_alias' => '支付告警处理', '_auth' => true, '_form' => 'meishida/pay-monitor/handle']);
        Route::post('requery/:id', '/requery')->option(['_alias' => '支付告警重查补单', '_auth' => true, '_form' => 'meishida/pay-monitor/requery']);
    })->prefix('admin.meishida.PayMonitor');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
