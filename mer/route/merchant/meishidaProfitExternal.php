<?php
// +----------------------------------------------------------------------
// | 每食达 · 商户 PC 路由 · 分润「对外合作线」
// | 前缀：/mer/meishida/profit-external（生产 api_merchant_prefix='mer'）
// | 说明：本文件由 route/merchant.php 自动 include 到 `/mer/` 组；不要自行加 /mer 前缀。
// |       `/merchant/...` 是商户 SPA 页面（非 API），不要在此注册别名。
// | 权限：主账号可写（发起/停用）；员工只读（服务端强制 403）
// +----------------------------------------------------------------------
use app\common\middleware\AllowOriginMiddleware;
use app\common\middleware\LogMiddleware;
use app\common\middleware\MerchantAuthMiddleware;
use app\common\middleware\MerchantTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/profit-external', function () {
        Route::get('list', '/lst')->option(['_alias' => '我的对外合作', '_auth' => true]);
        Route::get('candidates', '/candidates')->option(['_alias' => '搜外部职人', '_auth' => true]);
        Route::post('create', '/create')->option(['_alias' => '发起对外合作', '_auth' => true]);
        Route::post('status', '/status')->option(['_alias' => '停用/启用对外合作', '_auth' => true]);
    })->prefix('merchant.meishida.ProfitExternal');
})->middleware(MerchantTokenMiddleware::class, true)
    ->middleware(MerchantAuthMiddleware::class)
    ->middleware(AllowOriginMiddleware::class)
    ->middleware(LogMiddleware::class);
