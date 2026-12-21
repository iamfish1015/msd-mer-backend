<?php
// +----------------------------------------------------------------------
// | 每食达：采购会员等级规则路由（方案 B · 后台配置）
// | 前缀：/sys/meishida/member-level
// +----------------------------------------------------------------------
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/member-level', function () {
        Route::get('lst', '/lst')->option(['_alias' => '等级规则列表', '_auth' => true, '_form' => 'meishida/member-level/lst']);
        Route::get('catalog', '/catalog')->option(['_alias' => '等级权益目录', '_auth' => true, '_form' => 'meishida/member-level/catalog']);
        Route::post('save', '/save')->option(['_alias' => '保存等级规则', '_auth' => true, '_form' => 'meishida/member-level/save']);
        Route::post('toggle', '/toggle')->option(['_alias' => '等级规则启用/停用', '_auth' => true, '_form' => 'meishida/member-level/toggle']);
    })->prefix('admin.meishida.MemberLevel');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
