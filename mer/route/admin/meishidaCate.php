<?php
// +----------------------------------------------------------------------
// | 每食达：商品分类体系 v3 后台管理路由（P0-E）
// | 前缀：/sys/meishida/cate
// +----------------------------------------------------------------------
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/cate', function () {
        Route::get('lst', '/lst')->option(['_alias' => '分类树', '_auth' => true, '_form' => 'meishida/cate/lst']);
        Route::post('save', '/save')->option(['_alias' => '保存分类', '_auth' => true, '_form' => 'meishida/cate/save']);
        Route::post('status', '/status')->option(['_alias' => '启停分类', '_auth' => true, '_form' => 'meishida/cate/status']);
        Route::post('sort', '/sort')->option(['_alias' => '分类排序', '_auth' => true, '_form' => 'meishida/cate/sort']);
        Route::post('import', '/import')->option(['_alias' => '分类导入', '_auth' => true, '_form' => 'meishida/cate/import']);
    })->prefix('admin.meishida.Cate');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
