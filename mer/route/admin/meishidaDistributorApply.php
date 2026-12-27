<?php
// +----------------------------------------------------------------------
// | 每食达：分销员双通道申请后台路由 · 2026-12-27 fix wave 1（W1-H）
// | 前缀：/sys/meishida/distributorApply
// | 2026-12-27：旧分销员申请审核写接口 audit → 410 RULE_RETIRED；读接口 lst 保留为历史只读。
// +----------------------------------------------------------------------

use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/distributorApply', function () {
        Route::get('lst', '/lst')->option(['_alias' => '分销员申请列表', '_auth' => true, '_form' => 'meishida/distributorApply/lst']);
        Route::post('audit', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->option(['_alias' => '分销员申请审核（已下线）', '_auth' => true, '_form' => 'meishida/distributorApply/audit']);
    })->prefix('admin.meishida.DistributorApply');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
