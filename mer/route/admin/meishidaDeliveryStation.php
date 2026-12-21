<?php
// +----------------------------------------------------------------------
// | 每食达：同城配送站点路由（平台后台）
// | 前缀：/sys/meishida/delivery-station
// +----------------------------------------------------------------------
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/delivery-station', function () {
        Route::get('lst', '/lst')->option(['_alias' => '配送站点列表', '_auth' => true, '_form' => 'meishida/delivery-station/lst']);
        Route::get('detail/:id', '/detail')->option(['_alias' => '配送站点详情', '_auth' => true, '_form' => 'meishida/delivery-station/detail']);
        Route::post('save', '/save')->option(['_alias' => '保存配送站点', '_auth' => true, '_form' => 'meishida/delivery-station/save']);
        Route::post(':id/status', '/status')->option(['_alias' => '配送站点启停', '_auth' => true, '_form' => 'meishida/delivery-station/status']);
    })->prefix('admin.meishida.DeliveryStation');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
