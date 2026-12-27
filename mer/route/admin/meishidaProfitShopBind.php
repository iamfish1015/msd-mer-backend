<?php
// +----------------------------------------------------------------------
// | 每食达 分润 v2 · S3 店铺码绑定路由（平台后台）· 2026-12-27 fix wave 1（W1-H）
// | 前缀：/sys/meishida/profit-shop-bind
// | 2026-12-27：强制解绑申请/复核写接口（旧码绑定体系）→ HTTP 410 + code=RULE_RETIRED；
// |   读接口 lst / apply-list 保留为历史只读。新的推广码发放/停用走 /v6/api/profit/shop-code/*。
// +----------------------------------------------------------------------

use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/profit-shop-bind', function () {
        Route::get('lst', '/lst')->option([
            '_alias' => '店铺码绑定记录列表', '_auth' => true, '_form' => 'meishida/profit-shop-bind/lst',
        ]);
        Route::post('apply-unbind', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->option([
            '_alias' => '申请强制解绑（已下线）', '_auth' => true, '_form' => 'meishida/profit-shop-bind/apply-unbind',
        ]);
        Route::post('review-unbind', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->option([
            '_alias' => '强制解绑第二人复核（已下线）', '_auth' => true, '_form' => 'meishida/profit-shop-bind/review-unbind',
        ]);
        Route::get('apply-list', '/applyList')->option([
            '_alias' => '解绑申请列表', '_auth' => true, '_form' => 'meishida/profit-shop-bind/apply-list',
        ]);
    })->prefix('admin.meishida.ProfitShopBind');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
