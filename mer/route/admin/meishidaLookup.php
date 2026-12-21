<?php
// +----------------------------------------------------------------------
// | 每食达 P0：统一对象双向检索（lookup）路由（平台后台）
// | 前缀：/sys/meishida/lookup；AdminToken + AdminAuth（_form 节点，与 SQL 内 route 逐字一致）
// | 权限节点（隐藏组，不新增侧栏菜单；SQL：_tmp/273-p0-lookup/sql/msd_lookup_20261215.sql）：
// |   12363 对象检索（公共）            隐藏组（pid=10385，is_menu=0，is_show=0）
// |   12364 权限 · 商户检索             meishida/lookup/merchants
// |   12365 权限 · 用户检索             meishida/lookup/users
// |   12366 权限 · 归属人检索           meishida/lookup/owners
// | 授权：role21 12363–12366；role22 12363–12365（不含 owners）；超管绕过；is_agent 一律拒绝。
// | 说明：route 必须 name() + _form，关闭"未登记路由默认放行"旁路；12367–12372 留给 AI 助手（6 节点），不占用/不改动。
// | 加载：route/admin.php 自动 scandir include 本目录，无需注册。
// +----------------------------------------------------------------------
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/lookup', function () {
        Route::get('merchants', '/merchants')->name('meishidaLookupMerchants')->option([
            '_alias' => '对象检索-商户', '_auth' => true, '_form' => 'meishida/lookup/merchants',
        ]);
        Route::get('users', '/users')->name('meishidaLookupUsers')->option([
            '_alias' => '对象检索-用户', '_auth' => true, '_form' => 'meishida/lookup/users',
        ]);
        Route::get('owners', '/owners')->name('meishidaLookupOwners')->option([
            '_alias' => '对象检索-归属人', '_auth' => true, '_form' => 'meishida/lookup/owners',
        ]);
    })->prefix('admin.meishida.Lookup');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
