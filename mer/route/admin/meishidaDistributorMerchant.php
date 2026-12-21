<?php
// +----------------------------------------------------------------------
// | 每食达 P0-3：分销员↔商户绑定路由（平台后台）
// | 前缀：/sys/meishida/distributor-merchant
// +----------------------------------------------------------------------

use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/distributor-merchant', function () {
        Route::get('lst', '/lst')->option(['_alias' => '分销绑定列表', '_auth' => true, '_form' => 'meishida/distributor-merchant/lst']);
        Route::post('save', '/save')->option(['_alias' => '保存分销绑定', '_auth' => true, '_form' => 'meishida/distributor-merchant/save']);
        Route::post('confirm/:id', '/confirm')->option(['_alias' => '商户确认分销绑定', '_auth' => true, '_form' => 'meishida/distributor-merchant/confirm']);
        Route::post('remove/:id', '/remove')->option(['_alias' => '解绑分销关系', '_auth' => true, '_form' => 'meishida/distributor-merchant/remove']);
    })->prefix('admin.meishida.DistributorMerchant');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
