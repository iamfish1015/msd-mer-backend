<?php
// +----------------------------------------------------------------------
// | 每食达 分润 v2 · S3 店铺码绑定路由（平台后台）
// | 前缀：/sys/meishida/profit-shop-bind
// | 能力：绑定记录 / 强制解绑申请 / 第二人复核 / 申请列表
// +----------------------------------------------------------------------

use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/profit-shop-bind', function () {
        Route::get('lst', '/lst')->option([
            '_alias' => '店铺码绑定记录列表', '_auth' => true, '_form' => 'meishida/profit-shop-bind/lst',
        ]);
        Route::post('apply-unbind', '/applyUnbind')->option([
            '_alias' => '申请强制解绑', '_auth' => true, '_form' => 'meishida/profit-shop-bind/apply-unbind',
        ]);
        Route::post('review-unbind', '/reviewUnbind')->option([
            '_alias' => '强制解绑第二人复核', '_auth' => true, '_form' => 'meishida/profit-shop-bind/review-unbind',
        ]);
        Route::get('apply-list', '/applyList')->option([
            '_alias' => '解绑申请列表', '_auth' => true, '_form' => 'meishida/profit-shop-bind/apply-list',
        ]);
    })->prefix('admin.meishida.ProfitShopBind');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
