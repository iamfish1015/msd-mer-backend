<?php
// +----------------------------------------------------------------------
// | 每食达：会员订单 / 权益发放记录路由（方案 B · 后台可查）
// | 前缀：/sys/meishida/member-order
// +----------------------------------------------------------------------
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/member-order', function () {
        Route::get('orders', '/orders')->option(['_alias' => '会员订单列表', '_auth' => true, '_form' => 'meishida/member-order/orders']);
        Route::get('benefits', '/benefits')->option(['_alias' => '会员权益发放记录', '_auth' => true, '_form' => 'meishida/member-order/benefits']);
    })->prefix('admin.meishida.MemberOrder');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
