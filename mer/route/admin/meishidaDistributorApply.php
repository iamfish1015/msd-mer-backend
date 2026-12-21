<?php
// +----------------------------------------------------------------------
// | 每食达：分销员双通道申请后台路由
// | 前缀：/sys/meishida/distributorApply
// +----------------------------------------------------------------------

use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/distributorApply', function () {
        Route::get('lst', '/lst')->option(['_alias' => '分销员申请列表', '_auth' => true, '_form' => 'meishida/distributorApply/lst']);
        Route::post('audit', '/audit')->option(['_alias' => '分销员申请审核', '_auth' => true, '_form' => 'meishida/distributorApply/audit']);
    })->prefix('admin.meishida.DistributorApply');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
