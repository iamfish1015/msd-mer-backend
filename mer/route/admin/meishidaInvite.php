<?php
// +----------------------------------------------------------------------
// | 每食达：G6 平台邀请码管理路由（D-517）
// | 前缀：/sys/meishida/invite
// +----------------------------------------------------------------------
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/invite', function () {
        Route::get('lst', '/lst')->option(['_alias' => '邀请码列表', '_auth' => true, '_form' => 'meishida/invite/lst']);
        Route::post('save', '/save')->option(['_alias' => '邀请码创建', '_auth' => true, '_form' => 'meishida/invite/save']);
        Route::post('toggle', '/toggle')->option(['_alias' => '邀请码停用启用', '_auth' => true, '_form' => 'meishida/invite/toggle']);
        Route::get('records', '/records')->option(['_alias' => '邀请绑定记录', '_auth' => true, '_form' => 'meishida/invite/records']);
    })->prefix('admin.meishida.Invite');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
