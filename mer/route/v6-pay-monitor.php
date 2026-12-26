<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 支付监控路由（独立文件，不改 route/v6.php）
// +----------------------------------------------------------------------
// | 前缀：/v6/api（平台端 BFF）
// | 鉴权：V6PlatformAuthMiddleware（平台 token + 权限码 fail-closed）
// | 权限码：读 pay.monitor.view；写 pay.monitor.handle
// +----------------------------------------------------------------------

use app\common\middleware\AllowOriginMiddleware;
use app\common\middleware\V6MaintenanceMiddleware;
use app\common\middleware\V6PlatformAuthMiddleware;
use think\facade\Route;

Route::group('v6/api', function () {
    Route::get('pay-monitor/overview', 'v6.PayMonitor/overview')->option([
        '_auth' => true,
        '_perm' => 'pay.monitor.view',
    ]);
    Route::get('pay-monitor/alerts', 'v6.PayMonitor/lst')->option([
        '_auth' => true,
        '_perm' => 'pay.monitor.view',
    ]);
    Route::get('pay-monitor/alerts/:id', 'v6.PayMonitor/detail')->option([
        '_auth' => true,
        '_perm' => 'pay.monitor.view',
    ]);
    Route::post('pay-monitor/alerts/:id/handle', 'v6.PayMonitor/handle')->option([
        '_auth' => true,
        '_perm' => 'pay.monitor.handle',
    ]);
    Route::post('pay-monitor/alerts/:id/requery', 'v6.PayMonitor/requery')->option([
        '_auth' => true,
        '_perm' => 'pay.monitor.handle',
    ]);
})->middleware(AllowOriginMiddleware::class)
    ->middleware(V6MaintenanceMiddleware::class, 'platform')
    ->middleware(V6PlatformAuthMiddleware::class);
