<?php
// +----------------------------------------------------------------------
// | 每食达 P1-1：商户业务员内部分润（商户后台，商家 token）· 2026-12-27 fix wave 1（W1-H）旧规则下线
// | 前缀：/mer/meishida/staff-profit
// | 旧「业务员内部分润」（按毛利×留存提成）写接口 save/remove/simulate 一律 410 RULE_RETIRED；
// | 读接口（lst / sim-config）保留为历史只读（中间件与 _auth 原样保留）。
// | 新的自然单中间 50% 分配角色含 merchant_staff「商户业务员」，走 /m6/api/profit/assign/*。
// +----------------------------------------------------------------------
use app\common\middleware\AllowOriginMiddleware;
use app\common\middleware\LogMiddleware;
use app\common\middleware\MerchantAuthMiddleware;
use app\common\middleware\MerchantTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/staff-profit', function () {
        Route::get('lst', '/lst')->option(['_alias' => '业务员分润列表', '_auth' => false]);
        Route::get('sim-config', '/simConfig')->option(['_alias' => '业务员提成测算配置', '_auth' => false]);
        // 旧规则写接口（停用）
        Route::post('save', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); })->option(['_alias' => '设置业务员分润（已下线）', '_auth' => false]);
        Route::post('remove/:staffUid', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); })->option(['_alias' => '停用业务员分润（已下线）', '_auth' => false]);
        Route::post('simulate', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); })->option(['_alias' => '业务员提成测算（已下线）', '_auth' => false]);
    })->prefix('merchant.meishida.StaffProfit');
})->middleware(MerchantTokenMiddleware::class, true)
    ->middleware(MerchantAuthMiddleware::class)
    ->middleware(AllowOriginMiddleware::class)
    ->middleware(LogMiddleware::class);
