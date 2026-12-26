<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 平台订单删除路由（独立文件，不改 route/v6.php）
// +----------------------------------------------------------------------
// | 前缀：/v6/api（平台端 BFF）
// | 鉴权：V6PlatformAuthMiddleware（平台 token + 权限码 fail-closed）
// | 权限码：order.delete
// +----------------------------------------------------------------------

use app\common\middleware\AllowOriginMiddleware;
use app\common\middleware\V6MaintenanceMiddleware;
use app\common\middleware\V6PlatformAuthMiddleware;
use think\facade\Route;

Route::group('v6/api', function () {
    Route::post('order/delete', 'v6.OrderDelete/del')->option([
        '_auth' => true,
        '_perm' => 'order.delete',
    ]);
    Route::post('order/delete/batch', 'v6.OrderDelete/batch')->option([
        '_auth' => true,
        '_perm' => 'order.delete',
    ]);
})->middleware(AllowOriginMiddleware::class)
    ->middleware(V6MaintenanceMiddleware::class, 'platform')
    ->middleware(V6PlatformAuthMiddleware::class);
