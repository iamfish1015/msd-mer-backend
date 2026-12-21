<?php
// +----------------------------------------------------------------------
// | 每食达 V5.14 · G-07：商户账户概览路由（商户后台，商家 token）
// | 前缀：/mer/meishida/account/*
// | 说明：只读聚合接口，不新增菜单权限码（_auth=false），mer_id 仅从 token 取。
// |       如需按员工角色收紧，后续在 eb_system_menu 增权限码后再改 _auth=true。
// +----------------------------------------------------------------------
use app\common\middleware\AllowOriginMiddleware;
use app\common\middleware\LogMiddleware;
use app\common\middleware\MerchantAuthMiddleware;
use app\common\middleware\MerchantTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/account', function () {
        Route::get('summary', '/summary')->option(['_alias' => '商户账户概览（余额/待结算/本月收支）', '_auth' => false]);
    })->prefix('merchant.meishida.Account');
})->middleware(MerchantTokenMiddleware::class, true)
    ->middleware(MerchantAuthMiddleware::class)
    ->middleware(AllowOriginMiddleware::class)
    ->middleware(LogMiddleware::class);
