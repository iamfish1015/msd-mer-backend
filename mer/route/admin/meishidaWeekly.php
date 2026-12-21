<?php
// +----------------------------------------------------------------------
// | 每食达：行情周报配置路由（D-792）
// | 前缀：/sys/meishida/weekly
// +----------------------------------------------------------------------

use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/weekly', function () {
        Route::get('lst', '/lst')->option(['_alias' => '行情周报列表', '_auth' => true, '_form' => 'meishida/weekly/lst']);
        Route::get('detail', '/detail')->option(['_alias' => '行情周报详情', '_auth' => true, '_form' => 'meishida/weekly/detail']);
        Route::post('save', '/save')->option(['_alias' => '行情周报保存', '_auth' => true, '_form' => 'meishida/weekly/save']);
        Route::post('publish', '/publish')->option(['_alias' => '行情周报发布', '_auth' => true, '_form' => 'meishida/weekly/publish']);
        Route::post('remove', '/remove')->option(['_alias' => '行情周报删除', '_auth' => true, '_form' => 'meishida/weekly/remove']);
    })->prefix('admin.meishida.Weekly');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
