<?php
// +----------------------------------------------------------------------
// | 每食达：平台广告位路由（D-546 / J3）
// | 前缀：/sys/meishida/ad
// +----------------------------------------------------------------------
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/ad', function () {
        Route::get('lst', '/lst')->option(['_alias' => '广告列表', '_auth' => true, '_form' => 'meishida/ad/lst']);
        Route::post('save', '/save')->option(['_alias' => '保存广告', '_auth' => true, '_form' => 'meishida/ad/save']);
        Route::post('toggle', '/toggle')->option(['_alias' => '广告上下架', '_auth' => true, '_form' => 'meishida/ad/toggle']);
        Route::post('delete', '/remove')->option(['_alias' => '删除广告', '_auth' => true, '_form' => 'meishida/ad/delete']);
    })->prefix('admin.meishida.Ad');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
