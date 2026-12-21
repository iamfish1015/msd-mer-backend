<?php
// +----------------------------------------------------------------------
// | 每食达：达人广场后台（刀1 认证审核）
// | 前缀：/sys/meishida/star
// +----------------------------------------------------------------------

use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/star', function () {
        Route::get('lst', '/lst')->option(['_alias' => '达人认证列表', '_auth' => true, '_form' => 'meishida/star/lst']);
        Route::post('audit', '/audit')->option(['_alias' => '达人认证审核', '_auth' => true, '_form' => 'meishida/star/audit']);
    })->prefix('admin.meishida.Star');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
