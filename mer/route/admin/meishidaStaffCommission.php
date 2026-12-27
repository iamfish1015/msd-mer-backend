<?php
// +----------------------------------------------------------------------
// | 每食达：商户销售员提成路由（平台后台，admin token）· 2026-12-27 fix wave 1（W1-H）
// | 前缀：/sys/meishida/staff-commission
// | 2026-12-27：旧销售员提成写接口（提成审核 / 保存提成全局参数）→ 410 RULE_RETIRED；
// |   读接口 summary / ledger / config 保留为历史只读。
// +----------------------------------------------------------------------
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/staff-commission', function () {
        Route::get('summary', '/summary')->option(['_alias' => '销售员提成汇总', '_auth' => true, '_form' => 'meishida/staff-commission/summary']);
        Route::get('ledger', '/ledger')->option(['_alias' => '全平台提成台账', '_auth' => true, '_form' => 'meishida/staff-commission/ledger']);
        Route::post('audit', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->option(['_alias' => '提成审核（已下线）', '_auth' => true, '_form' => 'meishida/staff-commission/audit']);
        Route::get('config', '/config')->option(['_alias' => '提成全局参数', '_auth' => true, '_form' => 'meishida/staff-commission/config']);
        Route::post('config/save', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->option(['_alias' => '保存提成全局参数（已下线）', '_auth' => true, '_form' => 'meishida/staff-commission/config/save']);
    })->prefix('admin.meishida.StaffCommission');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
