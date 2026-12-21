<?php
// +----------------------------------------------------------------------
// | 每食达 P1-3：服务商管理路由（平台后台）
// | 前缀：/sys/meishida/service-provider
// +----------------------------------------------------------------------
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/service-provider', function () {
        Route::get('lst', '/lst')->option(['_alias' => '服务商列表', '_auth' => true, '_form' => 'meishida/service-provider/lst']);
        Route::get('detail/:uid', '/detail')->option(['_alias' => '服务商详情', '_auth' => true, '_form' => 'meishida/service-provider/detail']);
    })->prefix('admin.meishida.ServiceProvider');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
