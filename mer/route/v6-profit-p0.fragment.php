<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 分润 P0 路由 fragment（T3）
// +----------------------------------------------------------------------
// | 为什么单独成文件：route/v6.php 是单文件 500+ 行、多人并行改动必冲突（07 §3 仲裁规则 1）。
// |   think\Http::loadRoutes() 用 glob(route/*.php) 全量 include，glob 默认按文件名**升序**：
// |     'v6-profit-p0.fragment.php' < 'v6.php'   （'-' 0x2D < '.' 0x2E）
// |   ⇒ 本文件先于 route/v6.php 载入，其路由规则先注册，**必然在 route/v6.php 的 Route::miss 之前**
// |   （miss 只在该分组内未命中时兜底，不会吃掉先注册的 fragment 路由）。
// |
// | 权限码：**不新造码**，全部复用现网 CATALOG 里的既有码（03 §0.5 / V6PlatformPermService::CATALOG）：
// |   - 只读账单/锁/调整/争议：profit.bill.view
// |   - 账单生成：profit.settle.view
// |   - 比例版本：profit.rule.view
// |   - 扎账/解锁（红线仅超管）：profit.settle.audit
// |   - 调整项新增（红线仅超管）：profit.rule.edit
// |   - 争议裁定（红线仅超管）：profit.settle.audit
// | 注意：profit.lock.audit / profit.dispute.decide 是 03 契约里的「新增码」，但 CATALOG 未登记，
// |   V6PlatformPermService::can() 对未登记码 fail-closed → 超管也会 403。故按 lead 要求复用既有码，
// |   语义映射见 02-权限与租户.md §2。
// +----------------------------------------------------------------------

use app\common\middleware\AllowOriginMiddleware;
use app\common\middleware\V6MaintenanceMiddleware;
use app\common\middleware\V6PlatformAuthMiddleware;
use think\facade\Route;

Route::group('v6/api', function () {

    // ---------------- 账单与对账中心 ----------------
    Route::get('profit/p0/bill/list', [app\controller\v6\ProfitP0::class, 'billList'])
        ->option(['_auth' => true, '_perm' => 'profit.bill.view']);
    Route::get('profit/bill/detail', [app\controller\v6\ProfitP0::class, 'billDetail'])
        ->option(['_auth' => true, '_perm' => 'profit.bill.view']);
    Route::post('profit/bill/generate', [app\controller\v6\ProfitP0::class, 'billGenerate'])
        ->option(['_auth' => true, '_perm' => 'profit.settle.view']);
    Route::get('profit/bill/export', [app\controller\v6\ProfitP0::class, 'billExport'])
        ->option(['_auth' => true, '_perm' => 'profit.bill.view']);
    Route::get('profit/p0/consistency', [app\controller\v6\ProfitP0::class, 'consistency'])
        ->option(['_auth' => true, '_perm' => 'profit.bill.view']);

    // ---------------- 比例版本（账单页筛选/对比下拉） ----------------
    Route::post('profit/rate-version/list', [app\controller\v6\ProfitP0::class, 'rateVersionList'])
        ->option(['_auth' => true, '_perm' => 'profit.rule.view']);
    Route::get('profit/rate-version/detail', [app\controller\v6\ProfitP0::class, 'rateVersionDetail'])
        ->option(['_auth' => true, '_perm' => 'profit.rule.view']);

    // ---------------- 扎账锁（列表可看；锁定/解锁红线仅超管 + 双人复核） ----------------
    Route::get('profit/lock/list', [app\controller\v6\ProfitP0::class, 'lockList'])
        ->option(['_auth' => true, '_perm' => 'profit.bill.view']);
    Route::post('profit/lock/apply', [app\controller\v6\ProfitP0::class, 'lockApply'])
        ->option(['_auth' => true, '_perm' => 'profit.settle.audit']);
    Route::post('profit/lock/unlock', [app\controller\v6\ProfitP0::class, 'lockUnlock'])
        ->option(['_auth' => true, '_perm' => 'profit.settle.audit']);

    // ---------------- 调整项 ----------------
    Route::get('profit/adjust/list', [app\controller\v6\ProfitP0::class, 'adjustList'])
        ->option(['_auth' => true, '_perm' => 'profit.bill.view']);
    Route::post('profit/adjust/create', [app\controller\v6\ProfitP0::class, 'adjustCreate'])
        ->option(['_auth' => true, '_perm' => 'profit.rule.edit']);

    // ---------------- 争议单 ----------------
    Route::get('profit/dispute/list', [app\controller\v6\ProfitP0::class, 'disputeList'])
        ->option(['_auth' => true, '_perm' => 'profit.bill.view']);
    Route::post('profit/dispute/decide', [app\controller\v6\ProfitP0::class, 'disputeDecide'])
        ->option(['_auth' => true, '_perm' => 'profit.settle.audit']);

})->middleware(AllowOriginMiddleware::class)
    ->middleware(V6MaintenanceMiddleware::class, 'platform')
    ->middleware(V6PlatformAuthMiddleware::class);
