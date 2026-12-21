<?php
// +----------------------------------------------------------------------
// | 每食达：mer 后台「商品管理 / 商品编辑与代录」路由（P1a + P1b-2a，2026-12-15）
// | 前缀：/sys/meishida/product/manage；AdminToken + AdminAuth（_form 节点）
// | 菜单/节点（SQL：_tmp/272-product-proxy/sql/msd_product_manage_P1b2a_20261215.sql）：
// |   12330 商品管理  route=/meishida/product-manage
// |   12331 权限 · 商品管理列表       meishida/product/manage/lst
// |   12332 权限 · 商品管理详情       meishida/product/manage/detail
// |   12333 权限 · 商品上下架         meishida/product/manage/shelf
// |   12334 权限 · 商品批量上下架     meishida/product/manage/batch
// |   12335 权限 · 商品提交审核       meishida/product/manage/submit
// |   12336 权限 · 商品导出           meishida/product/manage/export
// |   12337 权限 · 商品质量分重算     meishida/product/manage/quality-recalc
// |   12338 权限 · 商品代录新建       meishida/product/manage/create      POST create
// |   12339 权限 · 商品编辑           meishida/product/manage/update      POST update（full/restricted）
// |   12341 权限 · 商品图片上传       meishida/product/manage/upload      POST upload
// |   12342 权限 · 商品表单配置       meishida/product/manage/schema      GET  schema
// | 1.0.273 追加：
// |   12378 权限 · 商品删除           meishida/product/manage/delete      POST delete（仅已通过且已下架；软删除）
// | 预留（P1b-2b，不在本路由）：12343 ai、12344 batch-price、12345/12346 import v2
// | 加载：backend/route/admin.php 自动 scandir include 本目录，无需注册
// +----------------------------------------------------------------------
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/product/manage', function () {
        Route::get('lst', '/lst')->name('meishidaProductManageLst')->option([
            '_alias' => '商品管理列表', '_auth' => true, '_form' => 'meishida/product/manage/lst',
        ]);
        Route::get('detail', '/detail')->name('meishidaProductManageDetail')->option([
            '_alias' => '商品管理详情', '_auth' => true, '_form' => 'meishida/product/manage/detail',
        ]);
        Route::post('shelf', '/shelf')->name('meishidaProductManageShelf')->option([
            '_alias' => '商品上下架', '_auth' => true, '_form' => 'meishida/product/manage/shelf',
        ]);
        Route::post('batch', '/batch')->name('meishidaProductManageBatch')->option([
            '_alias' => '商品批量上下架', '_auth' => true, '_form' => 'meishida/product/manage/batch',
        ]);
        Route::post('submit', '/submit')->name('meishidaProductManageSubmit')->option([
            '_alias' => '商品提交审核', '_auth' => true, '_form' => 'meishida/product/manage/submit',
        ]);
        // 1.0.273 追加：删除已通过且已下架商品（节点 12378；单条 {product_id,reason?} / 批量 {ids:[],reason?}，≤100）
        Route::post('delete', '/delete')->name('meishidaProductManageDelete')->option([
            '_alias' => '商品删除', '_auth' => true, '_form' => 'meishida/product/manage/delete',
        ]);
        Route::get('export', '/export')->name('meishidaProductManageExport')->option([
            '_alias' => '商品导出', '_auth' => true, '_form' => 'meishida/product/manage/export',
        ]);
        Route::post('quality-recalc', '/qualityRecalc')->name('meishidaProductManageQualityRecalc')->option([
            '_alias' => '商品质量分重算', '_auth' => true, '_form' => 'meishida/product/manage/quality-recalc',
        ]);
        // ---------------- P1b-2a：代录 / 编辑 / 上传 / schema ----------------
        Route::get('schema', '/schema')->name('meishidaProductManageSchema')->option([
            '_alias' => '商品表单配置', '_auth' => true, '_form' => 'meishida/product/manage/schema',
        ]);
        Route::post('create', '/create')->name('meishidaProductManageCreate')->option([
            '_alias' => '商品代录新建', '_auth' => true, '_form' => 'meishida/product/manage/create',
        ]);
        Route::post('update', '/update')->name('meishidaProductManageUpdate')->option([
            '_alias' => '商品编辑', '_auth' => true, '_form' => 'meishida/product/manage/update',
        ]);
        Route::post('upload', '/upload')->name('meishidaProductManageUpload')->option([
            '_alias' => '商品图片上传', '_auth' => true, '_form' => 'meishida/product/manage/upload',
        ]);
    })->prefix('admin.meishida.ProductManage');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
