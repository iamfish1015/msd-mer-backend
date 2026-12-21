<?php
// +----------------------------------------------------------------------
// | 每食达 P0-2：商户归属路由（平台后台）
// | 前缀：/sys/meishida/merchant-owner
// +----------------------------------------------------------------------

use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/merchant-owner', function () {
        Route::get('lst', '/lst')->option(['_alias' => '商户归属列表', '_auth' => true, '_form' => 'meishida/merchant-owner/lst']);
        Route::get('detail/:merId', '/detail')->option(['_alias' => '商户归属详情', '_auth' => true, '_form' => 'meishida/merchant-owner/detail']);
        Route::post('save', '/save')->option(['_alias' => '保存商户归属', '_auth' => true, '_form' => 'meishida/merchant-owner/save']);
        Route::post('remove/:id', '/remove')->option(['_alias' => '停用商户归属', '_auth' => true, '_form' => 'meishida/merchant-owner/remove']);
        // 角色9 P1-2：服务商拓展商户申请审核（通过后写商户归属）
        Route::get('provider-applies', '/providerApplies')->option(['_alias' => '服务商拓展申请列表', '_auth' => true, '_form' => 'meishida/merchant-owner/provider-applies']);
        Route::post('provider-apply/audit', '/providerApplyAudit')->option(['_alias' => '服务商拓展申请审核', '_auth' => true, '_form' => 'meishida/merchant-owner/provider-apply/audit']);
    })->prefix('admin.meishida.MerchantOwner');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
