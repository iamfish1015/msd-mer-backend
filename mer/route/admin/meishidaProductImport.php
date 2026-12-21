<?php
// +----------------------------------------------------------------------
// | 每食达：商品批量导入后台路由（H · 模板 + 预校验 + 逐行报告）
// | 前缀：/sys/meishida/product-import
// | 加载：backend/route/admin.php 会自动 scandir include 本目录，无需注册
// +----------------------------------------------------------------------
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/product-import', function () {
        Route::post('validate', '/validateCsv')->option(['_alias' => '商品批量导入预校验', '_auth' => true, '_form' => 'meishida/product-import/validate']);
        Route::post('commit', '/commit')->option(['_alias' => '商品批量导入确认', '_auth' => true, '_form' => 'meishida/product-import/commit']);
    })->prefix('admin.meishida.ProductImport');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
