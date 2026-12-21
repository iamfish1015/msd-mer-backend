<?php
// +----------------------------------------------------------------------
// | 每食达 P0-4：推广员上级/升级分销员路由（平台后台）
// | 前缀：/sys/meishida/promoter-upgrade
// +----------------------------------------------------------------------

use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/promoter-upgrade', function () {
        Route::get('lst', '/lst')->option(['_alias' => '推广员升级列表', '_auth' => true, '_form' => 'meishida/promoter-upgrade/lst']);
        Route::post('parent', '/parent')->option(['_alias' => '设置推广员上级', '_auth' => true, '_form' => 'meishida/promoter-upgrade/parent']);
        Route::post('upgrade', '/upgrade')->option(['_alias' => '升级为分销员', '_auth' => true, '_form' => 'meishida/promoter-upgrade/upgrade']);
    })->prefix('admin.meishida.PromoterUpgrade');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
