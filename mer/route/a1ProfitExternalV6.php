<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 平台端 BFF 路由 · 分润「对外合作线」（/v6/api/profit/external/*）
// |
// | 文件：route/a1ProfitExternalV6.php（字母序先于 route/v6.php 载入，避免被 Route::miss 吃掉）
// | 权限码：查看 profit.view；写 profit.rule.edit
// | 2026-12-27 分润两线（Task 8 + fix wave 1 W1-H）：对外合作线整条下线——
// |   写接口（approve / config/save / backfill）与旧口径读接口（lines / list / config / judge）
// |   统一 HTTP 410 + code=RULE_RETIRED（鉴权/权限中间件原样保留，先 401/403 再 410）。
// |   历史快照只读走既有分润账单接口（/v6/api/profit/bill/list 等）。
// +----------------------------------------------------------------------

use app\common\middleware\AllowOriginMiddleware;
use app\common\middleware\V6MaintenanceMiddleware;
use app\common\middleware\V6PlatformAuthMiddleware;
use think\facade\Route;

Route::group('v6/api', function () {
    Route::get('profit/external/lines', function () {
        return \app\common\services\v6\V6RuleRetired::resp('platform');
    })->option([
        '_auth' => true,
        '_perm' => 'profit.view',
        '_alias' => '两条线对照（已下线）',
    ]);

    Route::get('profit/external/list', function () {
        return \app\common\services\v6\V6RuleRetired::resp('platform');
    })->option([
        '_auth' => true,
        '_perm' => 'profit.view',
        '_alias' => '对外合作列表（已下线）',
    ]);

    Route::post('profit/external/approve', function () {
        return \app\common\services\v6\V6RuleRetired::resp('platform');
    })->option([
        '_auth' => true,
        '_perm' => 'profit.rule.edit',
        '_alias' => '对外合作审核（已下线）',
    ]);

    Route::get('profit/external/config', function () {
        return \app\common\services\v6\V6RuleRetired::resp('platform');
    })->option([
        '_auth' => true,
        '_perm' => 'profit.view',
        '_alias' => '对外合作区间配置（已下线）',
    ]);

    Route::post('profit/external/config/save', function () {
        return \app\common\services\v6\V6RuleRetired::resp('platform');
    })->option([
        '_auth' => true,
        '_perm' => 'profit.rule.edit',
        '_alias' => '保存对外合作区间配置（已下线）',
    ]);

    Route::get('profit/external/judge', function () {
        return \app\common\services\v6\V6RuleRetired::resp('platform');
    })->option([
        '_auth' => true,
        '_perm' => 'profit.view',
        '_alias' => '订单判线排障（已下线）',
    ]);

    Route::post('profit/external/backfill', function () {
        return \app\common\services\v6\V6RuleRetired::resp('platform');
    })->option([
        '_auth' => true,
        '_perm' => 'profit.rule.edit',
        '_alias' => '历史快照补分润线（已下线）',
    ]);
})->middleware(AllowOriginMiddleware::class)
    ->middleware(V6MaintenanceMiddleware::class, 'platform')
    ->middleware(V6PlatformAuthMiddleware::class);
