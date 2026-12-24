<?php
// +----------------------------------------------------------------------
// | 每食达 · 补齐缺失接口（2026-12-24 B1）
// | 文件名 a4 开头：route/*.php 由 think\Http::loadRoutes() 按字母序 glob 载入，
// | route/m6.php、route/v6.php 组尾有 Route::miss() 兜底，本文件必须排在其之前。
// | 包含：
// |   M6  GET   m6/api/order/detail[/:order_id]      订单详情          order.view
// |   M6  GET/POST m6/api/order/print (别名 /order/waybill) 面单打印  order.view
// |   M6  GET   m6/api/bill/export                   账单导出 CSV      profit.bill.view|finance.recon.view
// |   M6  GET/POST m6/api/customer/urge              催款（真实落库）  customer.edit
// |   M6  GET/POST m6/api/customer/reconcile         对账确认（真实落库）customer.edit
// |   M6  GET   m6/api/product/tag/list              商品标签          product.view
// |   M6  GET   m6/api/product/import/list           批量导入记录      product.import|product.view
// |   M6  GET   m6/api/product/import/template       导入模板          product.import|product.view
// |   V6  GET   v6/api/merchant/regions              商户区域字典      merchant.list.view
// |   V6  GET   v6/api/product/import/list           平台导入记录      product.import|product.manage.view
// +----------------------------------------------------------------------

use app\common\middleware\AllowOriginMiddleware;
use app\common\middleware\V6MaintenanceMiddleware;
use app\common\middleware\V6MerchantAuthMiddleware;
use app\common\middleware\V6PlatformAuthMiddleware;
use think\facade\Route;

// ------------------------- M6 商户端 -------------------------
Route::group('m6/api', function () {
    Route::get('order/detail', 'm6.OrderDetail/detail')->option(['_auth' => true, '_perm' => 'order.view']);
    Route::get('order/detail/:order_id', 'm6.OrderDetail/detail')->option(['_auth' => true, '_perm' => 'order.view']);

    Route::get('order/print', 'm6.OrderPrint/preview')->option(['_auth' => true, '_perm' => 'order.view']);
    Route::post('order/print', 'm6.OrderPrint/print')->option(['_auth' => true, '_perm' => 'order.view']);
    Route::get('order/waybill', 'm6.OrderPrint/preview')->option(['_auth' => true, '_perm' => 'order.view']);
    Route::post('order/waybill', 'm6.OrderPrint/print')->option(['_auth' => true, '_perm' => 'order.view']);

    Route::get('bill/export', 'm6.BillExport/export')->option([
        '_auth' => true,
        '_perm' => 'profit.bill.view|finance.recon.view',
    ]);

    Route::get('customer/urge', 'm6.Customer/urge')->option(['_auth' => true, '_perm' => 'customer.edit']);
    Route::post('customer/urge', 'm6.Customer/urge')->option(['_auth' => true, '_perm' => 'customer.edit']);
    Route::get('customer/reconcile', 'm6.Customer/reconcile')->option(['_auth' => true, '_perm' => 'customer.edit']);
    Route::post('customer/reconcile', 'm6.Customer/reconcile')->option(['_auth' => true, '_perm' => 'customer.edit']);

    Route::get('product/tag/list', 'm6.ProductExtras/tagList')->option(['_auth' => true, '_perm' => 'product.view']);
    Route::get('product/import/list', 'm6.ProductExtras/importList')->option(['_auth' => true, '_perm' => 'product.import|product.view']);
    Route::get('product/import/template', 'm6.ProductExtras/importTemplate')->option(['_auth' => true, '_perm' => 'product.import|product.view']);
})->middleware(AllowOriginMiddleware::class)
    ->middleware(V6MaintenanceMiddleware::class, 'merchant')
    ->middleware(V6MerchantAuthMiddleware::class);

// ------------------------- V6 平台端 -------------------------
Route::group('v6/api', function () {
    Route::get('merchant/regions', 'v6.MerchantRegions/lst')->option([
        '_auth' => true,
        '_perm' => 'merchant.list.view',
    ]);
    Route::get('product/import/list', 'v6.ProductImport/list')->option([
        '_auth' => true,
        '_perm' => 'product.import|product.manage.view',
    ]);
})->middleware(AllowOriginMiddleware::class)
    ->middleware(V6MaintenanceMiddleware::class, 'platform')
    ->middleware(V6PlatformAuthMiddleware::class);
