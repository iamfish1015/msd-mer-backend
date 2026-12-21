<?php
// +----------------------------------------------------------------------
// | 每食达：买家采购资质认证（平台后台）路由
// | 前缀：/sys/meishida/buyer-auth
// +----------------------------------------------------------------------

use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/buyer-auth', function () {
        Route::get('lst', '/lst')->option(['_alias' => '买家认证列表', '_auth' => true, '_form' => 'meishida/buyer-auth/lst']);
        Route::post('audit', '/audit')->option(['_alias' => '买家认证审核', '_auth' => true, '_form' => 'meishida/buyer-auth/audit']);
        Route::post('batch-audit', '/batchAudit')->option(['_alias' => '买家认证批量审核', '_auth' => true, '_form' => 'meishida/buyer-auth/batch-audit']);
        Route::post('set-type', '/setType')->option(['_alias' => '买家人工定档', '_auth' => true, '_form' => 'meishida/buyer-auth/set-type']);
    })->prefix('admin.meishida.BuyerAuth');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
