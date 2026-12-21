<?php
// +----------------------------------------------------------------------
// | 每食达 · 分润规则试算（B2，1.0.269）路由（平台后台，admin token）
// | 前缀：/sys/meishida/profit-sim
// | 说明：
// |   1) 独立于 /sys/meishida/profit-v2/*（不改 T2/T8 路由与权限；仅新增 2 个只读路由）；
// |   2) 全部为静态路径，无动态参数路由；
// |   3) 权限节点：msdProfitSimConfig / msdProfitSimRun（is_menu=0 + route=路由名，SQL seed 挂到
// |      「分润规则集」菜单与已授权 V2 规则集的角色）；
// |   4) 开关 msd_ai_profit_rule_sim_enabled（默认 0）：关闭时控制器返回 200 + enabled=false；
// |      不依赖 msd_profit_v2_enabled（V2 未启用也可只读试算，响应带 v2_switch_off 提示）。
// +----------------------------------------------------------------------
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/profit-sim', function () {
        Route::get('simulate-config', '/simConfig')->name('msdProfitSimConfig')
            ->option(['_alias' => '分润规则试算配置', '_auth' => true]);
        Route::post('simulate', '/simulate')->name('msdProfitSimRun')
            ->option(['_alias' => '分润规则试算', '_auth' => true]);
    })->prefix('admin.meishida.ProfitSim');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
