<?php
// +----------------------------------------------------------------------
// | 每食达：G9 限购平台配置路由（D-532）
// | 前缀：/sys/meishida/limit
// +----------------------------------------------------------------------
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/limit', function () {
        Route::get('lst', '/lst')->option(['_alias' => '限购规则列表', '_auth' => true, '_form' => 'meishida/limit/lst']);
        Route::post('save', '/save')->option(['_alias' => '限购规则保存', '_auth' => true, '_form' => 'meishida/limit/save']);
        Route::post('toggle', '/toggle')->option(['_alias' => '限购规则上下线', '_auth' => true, '_form' => 'meishida/limit/toggle']);
    })->prefix('admin.meishida.PurchaseLimit');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
