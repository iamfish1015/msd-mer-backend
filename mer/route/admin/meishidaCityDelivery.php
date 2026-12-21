<?php
// +----------------------------------------------------------------------
// | 每食达 同城配送规则（平台后台，admin token）
// | 前缀：/sys/meishida/city-delivery
// +----------------------------------------------------------------------
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/city-delivery', function () {
        Route::get('rule', '/detail')->option(['_alias' => '同城配送规则', '_auth' => true, '_form' => 'meishida/city-delivery/rule']);
        Route::post('rule/save', '/save')->option(['_alias' => '保存同城配送规则', '_auth' => true, '_form' => 'meishida/city-delivery/rule/save']);
    })->prefix('admin.meishida.CityDeliveryRule');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
