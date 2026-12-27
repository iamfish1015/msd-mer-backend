<?php
// +----------------------------------------------------------------------
// | 每食达 M6 · 分润 P0 路由 fragment（T3）
// +----------------------------------------------------------------------
// | 载入顺序同 v6：glob 升序 ⇒ 'm6-profit-p0.fragment.php' < 'm6.php'，
// | 本文件先载入、先注册，位于 route/m6.php 的 Route::miss 之前。
// |
// | 权限码（复用现网商户端 CATALOG，不新造）：
// |   我的分润方案/变更卡/账单/争议查看 → profit.view / profit.bill.view
// |   申请比例变更、确认平台变更（仅店主）→ profit.line.edit
// |   商品维度口径 → product.view（缺 profit.bill.view 时服务端降级 null，不 403）
// +----------------------------------------------------------------------

use app\common\middleware\AllowOriginMiddleware;
use app\common\middleware\V6MaintenanceMiddleware;
use app\common\middleware\V6MerchantAuthMiddleware;
use think\facade\Route;

Route::group('m6/api', function () {

    // ---------------- 我的分润方案（只读） ----------------
    // 2026-12-27 分润两线（Task 8）：旧「申请比例变更」写接口下线（HTTP 410 + code=RULE_RETIRED），
    // 商户设置分润对象改走 /m6/api/profit/assign/*；读接口保留。
    Route::get('profit/plan', [app\controller\m6\ProfitP0::class, 'plan'])
        ->option(['_auth' => true, '_perm' => 'profit.view']);
    Route::post('profit/plan/apply', function () {
        return \app\common\services\v6\V6RuleRetired::resp('merchant');
    })
        ->option(['_auth' => true, '_perm' => 'profit.line.edit']);

    // ---------------- 平台变更确认（读保留；确认写接口下线） ----------------
    Route::get('profit/change/pending', [app\controller\m6\ProfitP0::class, 'changePending'])
        ->option(['_auth' => true, '_perm' => 'profit.view']);
    Route::post('profit/change/confirm', function () {
        return \app\common\services\v6\V6RuleRetired::resp('merchant');
    })
        ->option(['_auth' => true, '_perm' => 'profit.line.edit']);

    // ---------------- 月账单（本店） ----------------
    Route::get('profit/bill/list', [app\controller\m6\ProfitP0::class, 'billList'])
        ->option(['_auth' => true, '_perm' => 'profit.bill.view']);
    Route::get('profit/bill/detail', [app\controller\m6\ProfitP0::class, 'billDetail'])
        ->option(['_auth' => true, '_perm' => 'profit.bill.view']);

    // ---------------- 争议 ----------------
    Route::post('profit/bill/dispute/create', [app\controller\m6\ProfitP0::class, 'disputeCreate'])
        ->option(['_auth' => true, '_perm' => 'profit.view']);
    Route::get('profit/bill/dispute/list', [app\controller\m6\ProfitP0::class, 'disputeList'])
        ->option(['_auth' => true, '_perm' => 'profit.view']);

    // ---------------- 商品维度口径（03 §6） ----------------
    Route::get('product/profit-summary', [app\controller\m6\ProfitP0::class, 'productProfitSummary'])
        ->option(['_auth' => true, '_perm' => 'product.view']);

})->middleware(AllowOriginMiddleware::class)
    ->middleware(V6MaintenanceMiddleware::class, 'merchant')
    ->middleware(V6MerchantAuthMiddleware::class);
