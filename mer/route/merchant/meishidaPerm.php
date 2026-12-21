<?php
// +----------------------------------------------------------------------
// | 每食达 V5.1 · PC 商户端「我是谁 / 员工与权限」路由（P0）
// | 前缀：/mer/me、/mer/meishida/perm/*、/mer/meishida/staff-perm/*
// | 说明：由 route/merchant.php 自动 include 到 `/mer/` 组；不要加 /mer 前缀。
// |   - _perm 选项由 MerchantPermMiddleware 统一读取（判权失败 HTTP 403 + 无此权限文案）
// |   - 未标 _perm 的路由保持现状（不判），零误伤
// +----------------------------------------------------------------------
use app\common\middleware\AllowOriginMiddleware;
use app\common\middleware\LogMiddleware;
use app\common\middleware\MerchantAuthMiddleware;
use app\common\middleware\MerchantPermMiddleware;
use app\common\middleware\MerchantTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    // 当前 PC 账号 + 权限码集合（前端 store / 路由守卫 / 菜单裁剪的数据源）
    Route::get('me', [app\controller\merchant\meishida\Me::class, 'index'])
        ->option(['_alias' => '商户当前账号权限', '_auth' => false]);

    // 权限码目录（9 域 45 码；红线 grantable=false）
    Route::get('meishida/perm/catalog', [app\controller\merchant\meishida\StaffPerm::class, 'catalog'])
        ->option(['_alias' => '权限码目录', '_auth' => false, '_perm' => 'staff.view']);

    // 员工与权限
    Route::group('meishida/staff-perm', function () {
        Route::get('lst', '/lst')->option(['_alias' => '员工列表', '_auth' => false, '_perm' => 'staff.view']);
        Route::get('roles', '/roles')->option(['_alias' => '角色模板列表', '_auth' => false, '_perm' => 'staff.view']);
        Route::post('add', '/add')->option(['_alias' => '新增员工', '_auth' => false, '_perm' => 'staff.perm.edit']);
        Route::post('update', '/update')->option(['_alias' => '编辑员工权限', '_auth' => false, '_perm' => 'staff.perm.edit']);
        Route::post('status', '/status')->option(['_alias' => '启用停用员工', '_auth' => false, '_perm' => 'staff.perm.edit']);
        // P0：自定义角色 CRUD 接口就绪（UI 入口 P1 打开；预置 5 模板不可改/不可删）
        Route::post('role-save', '/roleSave')->option(['_alias' => '保存自定义角色', '_auth' => false, '_perm' => 'staff.perm.edit']);
        Route::post('role-delete', '/roleDelete')->option(['_alias' => '删除自定义角色', '_auth' => false, '_perm' => 'staff.perm.edit']);
    })->prefix('merchant.meishida.StaffPerm');
})->middleware(AllowOriginMiddleware::class)
    ->middleware(MerchantTokenMiddleware::class, true)
    ->middleware(MerchantAuthMiddleware::class)
    ->middleware(MerchantPermMiddleware::class)
    ->middleware(LogMiddleware::class);
