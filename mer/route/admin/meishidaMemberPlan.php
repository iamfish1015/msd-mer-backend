<?php
// +----------------------------------------------------------------------
// | 每食达：采购会员方案路由（方案 B · 后台配置）
// | 前缀：/sys/meishida/member-plan
// +----------------------------------------------------------------------
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/member-plan', function () {
        Route::get('lst', '/lst')->option(['_alias' => '会员方案列表', '_auth' => true, '_form' => 'meishida/member-plan/lst']);
        Route::get('catalog', '/catalog')->option(['_alias' => '会员权益目录', '_auth' => true, '_form' => 'meishida/member-plan/catalog']);
        Route::post('save', '/save')->option(['_alias' => '保存会员方案', '_auth' => true, '_form' => 'meishida/member-plan/save']);
        Route::post('toggle', '/toggle')->option(['_alias' => '会员方案上下架', '_auth' => true, '_form' => 'meishida/member-plan/toggle']);
        Route::post('delete', '/remove')->option(['_alias' => '删除会员方案', '_auth' => true, '_form' => 'meishida/member-plan/delete']);
    })->prefix('admin.meishida.MemberPlan');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
