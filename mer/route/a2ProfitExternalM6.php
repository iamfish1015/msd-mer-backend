<?php
// +----------------------------------------------------------------------
// | 每食达 M6 · 商户端 BFF 路由 · 分润「对外合作线」（/m6/api/profit/external/*）
// |
// | 文件：route/a2ProfitExternalM6.php（字母序先于 route/m6.php 载入，避免被 Route::miss 吃掉）
// | 权限码：查看 profit.view；写 profit.line.edit
// | 2026-12-27 分润两线（Task 8 + fix wave 1 W1-H）：对外合作线整条下线——
// |   读接口（list / candidates）与写接口（create / status）统一 HTTP 410 + code=RULE_RETIRED。
// +----------------------------------------------------------------------

use app\common\middleware\AllowOriginMiddleware;
use app\common\middleware\V6MaintenanceMiddleware;
use app\common\middleware\V6MerchantAuthMiddleware;
use think\facade\Route;

Route::group('m6/api', function () {
    Route::get('profit/external/list', function () {
        return \app\common\services\v6\V6RuleRetired::resp('merchant');
    })->option([
        '_auth' => true,
        '_perm' => 'profit.view',
        '_alias' => '我的对外合作（已下线）',
    ]);

    Route::get('profit/external/candidates', function () {
        return \app\common\services\v6\V6RuleRetired::resp('merchant');
    })->option([
        '_auth' => true,
        '_perm' => 'profit.view',
        '_alias' => '搜外部职人（已下线）',
    ]);

    Route::post('profit/external/create', function () {
        return \app\common\services\v6\V6RuleRetired::resp('merchant');
    })->option([
        '_auth' => true,
        '_perm' => 'profit.line.edit',
        '_alias' => '发起对外合作（已下线）',
    ]);

    Route::post('profit/external/status', function () {
        return \app\common\services\v6\V6RuleRetired::resp('merchant');
    })->option([
        '_auth' => true,
        '_perm' => 'profit.line.edit',
        '_alias' => '停用/启用对外合作（已下线）',
    ]);
})->middleware(AllowOriginMiddleware::class)
    ->middleware(V6MaintenanceMiddleware::class, 'merchant')
    ->middleware(V6MerchantAuthMiddleware::class);
