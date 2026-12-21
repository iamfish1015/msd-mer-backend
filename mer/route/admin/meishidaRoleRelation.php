<?php
// +----------------------------------------------------------------------
// | 每食达 P0-1：角色关系路由（平台后台）
// | 前缀：/sys/meishida/role-relation
// +----------------------------------------------------------------------

use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/role-relation', function () {
        Route::get('lst', '/lst')->option(['_alias' => '角色关系列表', '_auth' => true, '_form' => 'meishida/role-relation/lst']);
        Route::get('tree', '/tree')->option(['_alias' => '角色关系树', '_auth' => true, '_form' => 'meishida/role-relation/tree']);
        Route::post('save', '/save')->option(['_alias' => '保存角色关系', '_auth' => true, '_form' => 'meishida/role-relation/save']);
        Route::post('delete/:id', '/delete')->option(['_alias' => '停用角色关系', '_auth' => true, '_form' => 'meishida/role-relation/delete']);
    })->prefix('admin.meishida.RoleRelation');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
