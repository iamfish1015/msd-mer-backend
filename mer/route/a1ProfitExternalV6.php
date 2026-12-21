<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 平台端 BFF 路由 · 分润「对外合作线」（/v6/api/profit/external/*）
// |
// | 文件：route/a1ProfitExternalV6.php
// | 为什么叫 a1 开头：think\Http::loadRoutes() 按**文件名字母序** glob 载入 route/*.php，
// |   而 route/v6.php 组内结尾有 Route::miss()（兜底 404）。若本文件排在 v6.php 之后载入，
// |   请求会先命中外层的 miss → 新接口永远 404。用 a1 前缀保证**排在 m6.php / v6.php 之前**载入。
// |   （不改 route/v6.php 一行：老板施工单要求「既有路由文件不动」。）
// |
// | 权限码：
// |   查看  profit.view（与分润总览同码）
// |   写    profit.rule.edit（红线：仅超管可授；审核/改区间都走这个码）
// +----------------------------------------------------------------------

use app\common\middleware\AllowOriginMiddleware;
use app\common\middleware\V6MaintenanceMiddleware;
use app\common\middleware\V6PlatformAuthMiddleware;
use think\facade\Route;

Route::group('v6/api', function () {
    // 两条线对照表（页面「一眼分清哪条线」的真源；任何登录账号可看）
    Route::get('profit/external/lines', 'v6.ProfitExternal/lines')->option([
        '_auth' => true,
        '_perm' => 'profit.view',
        '_alias' => '两条线对照（品牌联盟/对外合作）',
    ]);

    // 对外合作列表（待审 / 生效 / 驳回 + 汇总 + 区间配置）
    Route::get('profit/external/list', 'v6.ProfitExternal/lst')->option([
        '_auth' => true,
        '_perm' => 'profit.view',
        '_alias' => '对外合作列表',
    ]);

    // 平台审核（1=通过 2=驳回；驳回必填原因）
    Route::post('profit/external/approve', 'v6.ProfitExternal/approve')->option([
        '_auth' => true,
        '_perm' => 'profit.rule.edit',
        '_alias' => '对外合作审核',
    ]);

    // 全局区间配置（职人5–30 / 平台10–20，可改）
    Route::get('profit/external/config', 'v6.ProfitExternal/config')->option([
        '_auth' => true,
        '_perm' => 'profit.view',
        '_alias' => '对外合作区间配置',
    ]);
    Route::post('profit/external/config/save', 'v6.ProfitExternal/configSave')->option([
        '_auth' => true,
        '_perm' => 'profit.rule.edit',
        '_alias' => '保存对外合作区间配置',
    ]);

    // 单笔订单判线（只读排障：这单为什么走这条线）
    Route::get('profit/external/judge', 'v6.ProfitExternal/judge')->option([
        '_auth' => true,
        '_perm' => 'profit.view',
        '_alias' => '订单判线排障',
    ]);

    // 历史快照补 line_type（默认 dry_run=1，只算不写）
    Route::post('profit/external/backfill', 'v6.ProfitExternal/backfill')->option([
        '_auth' => true,
        '_perm' => 'profit.rule.edit',
        '_alias' => '历史快照补分润线',
    ]);
})->middleware(AllowOriginMiddleware::class)
    ->middleware(V6MaintenanceMiddleware::class, 'platform')
    ->middleware(V6PlatformAuthMiddleware::class);
