<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 分润「联盟管理」路由 fragment（S2）
// ----------------------------------------------------------------------
// 为什么单独成文件：route/v6.php 是单文件、多人并行改动必冲突。
//   think 的 loadRoutes() 用 glob(route/*.php) 全量 include，glob 默认按文件名升序：
//     'v6-profit-alliance.fragment.php' < 'v6.php'（'-' 0x2D < '.' 0x2E）
//   ⇒ 本文件先于 route/v6.php 载入、先注册，必然落在其 Route::miss 之前。
// 权限码（复用 CATALOG，不新造）：
//   profit.view        查看联盟/成员/比例
//   profit.rule.edit   建/改/停用/成员/比例（红线码，仅超管）
// +----------------------------------------------------------------------

use app\common\middleware\AllowOriginMiddleware;
use app\common\middleware\V6MaintenanceMiddleware;
use app\common\middleware\V6PlatformAuthMiddleware;
use think\facade\Route;

Route::group('v6/api', function () {

    // ---------------- 读：联盟列表 / 详情 / 候选 / 比例 ----------------
    Route::get('profit/alliance/list', [app\controller\v6\ProfitAlliance::class, 'listAlliances'])
        ->option(['_auth' => true, '_perm' => 'profit.view']);
    Route::get('profit/alliance/detail', [app\controller\v6\ProfitAlliance::class, 'detail'])
        ->option(['_auth' => true, '_perm' => 'profit.view']);
    Route::get('profit/alliance/candidates', [app\controller\v6\ProfitAlliance::class, 'candidates'])
        ->option(['_auth' => true, '_perm' => 'profit.view']);
    Route::get('profit/alliance/rate', [app\controller\v6\ProfitAlliance::class, 'rate'])
        ->option(['_auth' => true, '_perm' => 'profit.view']);

    // ---------------- 写：成员维护（红线码）；联盟圈建/改/停用已下线（fix wave 2 · E1） ----------------
    // 2026-12-27 分润两线：结算只认买家店铺绑定，联盟圈配置不再参与金额 → create/update/status 统一
    // HTTP 410 + code=RULE_RETIRED；成员维护（member/add|remove）保留（设计稿 §5.6）。
    Route::post('profit/alliance/create', function () {
        return \app\common\services\v6\V6RuleRetired::resp('platform');
    })->option(['_auth' => true, '_perm' => 'profit.rule.edit']);
    Route::post('profit/alliance/update', function () {
        return \app\common\services\v6\V6RuleRetired::resp('platform');
    })->option(['_auth' => true, '_perm' => 'profit.rule.edit']);
    Route::post('profit/alliance/status', function () {
        return \app\common\services\v6\V6RuleRetired::resp('platform');
    })->option(['_auth' => true, '_perm' => 'profit.rule.edit']);
    Route::post('profit/alliance/member/add', [app\controller\v6\ProfitAlliance::class, 'memberAdd'])
        ->option(['_auth' => true, '_perm' => 'profit.rule.edit']);
    Route::post('profit/alliance/member/remove', [app\controller\v6\ProfitAlliance::class, 'memberRemove'])
        ->option(['_auth' => true, '_perm' => 'profit.rule.edit']);
    // 2026-12-27 分润两线（Task 8）：联盟比例固定 平台 40 / 绑定商户 50 / 成交商户 10（自店 60），
    // 不可再改 → 旧「保存联盟比例」写接口下线（HTTP 410 + code=RULE_RETIRED）。
    // 成员维护保留（设计稿 §5.6）；联盟圈 create/update/status 已下线（见上）。
    Route::post('profit/alliance/rate/save', function () {
        return \app\common\services\v6\V6RuleRetired::resp('platform');
    })->option(['_auth' => true, '_perm' => 'profit.rule.edit']);

})->middleware(AllowOriginMiddleware::class)
    ->middleware(V6MaintenanceMiddleware::class, 'platform')
    ->middleware(V6PlatformAuthMiddleware::class);
