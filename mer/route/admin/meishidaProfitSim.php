<?php
// +----------------------------------------------------------------------
// | 每食达 · 分润规则试算（B2，1.0.269）路由（平台后台，admin token）· 2026-12-27 fix wave 1（W1-H）
// | 前缀：/sys/meishida/profit-sim
// | 2026-12-27：旧 v2 规则试算写接口 POST simulate → HTTP 410 + code=RULE_RETIRED；
// |   GET simulate-config 保留为历史只读（开关 msd_ai_profit_rule_sim_enabled 默认 0）。
// +----------------------------------------------------------------------
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/profit-sim', function () {
        Route::get('simulate-config', '/simConfig')->name('msdProfitSimConfig')
            ->option(['_alias' => '分润规则试算配置', '_auth' => true]);
        Route::post('simulate', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->name('msdProfitSimRun')
            ->option(['_alias' => '分润规则试算（已下线）', '_auth' => true]);
    })->prefix('admin.meishida.ProfitSim');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
