<?php
// +----------------------------------------------------------------------
// | 每食达 商户联系方式与联系日志（平台后台）
// | 前缀：/sys/meishida/contact
// +----------------------------------------------------------------------
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/contact', function () {
        Route::get('merchant/:merId', '/detail')->option(['_alias' => '商户联系方式', '_auth' => true, '_form' => 'meishida/contact/merchant']);
        Route::get('logs', '/logs')->option(['_alias' => '联系记录', '_auth' => true, '_form' => 'meishida/contact/logs']);
    })->prefix('admin.meishida.Contact');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
