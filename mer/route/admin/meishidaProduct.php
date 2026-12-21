<?php
// +----------------------------------------------------------------------
// | 每食达：mer 后台「商品审核」（P0；join SP 商品审核台迁移，2026-12-15）
// | 前缀：/sys/meishida/product/audit；AdminToken + AdminAuth（_form 节点）
// | 菜单/节点（SQL：msd_product_audit_20261215.sql）：
// |   12320 商品审核  route=/meishida/product-audit（pid=10604 审核与风控）
// |   12321 权限 · 商品审核列表       meishida/product/audit/lst
// |   12322 权限 · 商品审核详情       meishida/product/audit/detail
// |   12323 权限 · 商品AI初审         meishida/product/audit/ai-review
// |   12324 权限 · 商品审核通过驳回   meishida/product/audit/decide
// |   12325 权限 · 商品审核批量通过   meishida/product/audit/batch
// |   12326 权限 · 商品审核开关       meishida/product/audit/switch
// +----------------------------------------------------------------------
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/product/audit', function () {
        Route::get('lst', '/auditLst')->name('meishidaProductAuditLst')->option([
            '_alias' => '商品审核列表', '_auth' => true, '_form' => 'meishida/product/audit/lst',
        ]);
        Route::get('detail', '/auditDetail')->name('meishidaProductAuditDetail')->option([
            '_alias' => '商品审核详情', '_auth' => true, '_form' => 'meishida/product/audit/detail',
        ]);
        Route::post('ai-review', '/auditAiReview')->name('meishidaProductAuditAiReview')->option([
            '_alias' => '商品AI初审', '_auth' => true, '_form' => 'meishida/product/audit/ai-review',
        ]);
        Route::post('decide', '/auditDecide')->name('meishidaProductAuditDecide')->option([
            '_alias' => '商品审核通过驳回', '_auth' => true, '_form' => 'meishida/product/audit/decide',
        ]);
        Route::post('batch', '/auditBatch')->name('meishidaProductAuditBatch')->option([
            '_alias' => '商品审核批量通过', '_auth' => true, '_form' => 'meishida/product/audit/batch',
        ]);
        Route::post('switch', '/auditSwitch')->name('meishidaProductAuditSwitch')->option([
            '_alias' => '商品审核开关', '_auth' => true, '_form' => 'meishida/product/audit/switch',
        ]);
    })->prefix('admin.meishida.Product');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
