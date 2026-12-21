<?php
// +----------------------------------------------------------------------
// | 每食达：后台操作日志路由（D-581 P2-A）
// | 前缀：/sys/meishida/oplog
// +----------------------------------------------------------------------
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/oplog', function () {
        Route::get('lst', '/lst')->option(['_alias' => '操作日志', '_auth' => true, '_form' => 'meishida/oplog/lst']);
    })->prefix('admin.meishida.OperationLog');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
