<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 平台端「本单分润明细 + 月度结算单」路由 fragment
// | 载入方式：think\Http::loadRoutes() 全量 glob route/*.php，无需改既有 route/v6.php
// | 中间件顺序与既有 fragment 一致：AllowOrigin → Maintenance(platform) → PlatformAuth
// +----------------------------------------------------------------------

use app\common\middleware\AllowOriginMiddleware;
use app\common\middleware\V6MaintenanceMiddleware;
use app\common\middleware\V6PlatformAuthMiddleware;
use think\facade\Route;

Route::group('v6/api', function () {
    // ---------------- 本单分润明细（订单详情页卡片） ----------------
    Route::get('order/profit-detail', [app\controller\v6\OrderProfitDetail::class, 'detail'])
        ->option(['_auth' => true, '_perm' => 'order.view', '_alias' => '订单分润明细（平台）']);

    // ---------------- 月度结算单（商户 × 月 × 线） ----------------
    Route::get('profit/settle-bill/list', [app\controller\v6\SettleBill::class, 'lst'])
        ->option(['_auth' => true, '_perm' => 'profit.settle.view', '_alias' => '结算单列表']);
    Route::get('profit/settle-bill/detail', [app\controller\v6\SettleBill::class, 'detail'])
        ->option(['_auth' => true, '_perm' => 'profit.settle.view', '_alias' => '结算单详情']);
    Route::get('profit/settle-bill/recon', [app\controller\v6\SettleBill::class, 'recon'])
        ->option(['_auth' => true, '_perm' => 'profit.settle.view', '_alias' => '结算单对账']);
    Route::post('profit/settle-bill/generate', [app\controller\v6\SettleBill::class, 'generate'])
        ->option(['_auth' => true, '_perm' => 'profit.settle.view', '_alias' => '生成月度结算单']);
    Route::post('profit/settle-bill/confirm', [app\controller\v6\SettleBill::class, 'confirm'])
        ->option(['_auth' => true, '_perm' => 'profit.settle.view', '_alias' => '确认结算单']);
    // 结算单 → 资金批次（确认时自动入批；这两个是补入批 / 打款登记）
    Route::post('profit/settle-bill/batch/ensure', [app\controller\v6\SettleBill::class, 'ensureBatch'])
        ->option(['_auth' => true, '_perm' => 'profit.settle.view', '_alias' => '结算单补入资金批次']);
    Route::post('profit/settle-bill/batch/pay', [app\controller\v6\SettleBill::class, 'payBatch'])
        ->option(['_auth' => true, '_perm' => 'profit.settle.audit', '_alias' => '结算单资金批次打款登记（红线）']);
    Route::post('profit/settle-bill/mark-paid', [app\controller\v6\SettleBill::class, 'markPaid'])
        ->option(['_auth' => true, '_perm' => 'profit.settle.audit', '_alias' => '结算单打款登记（红线）']);
    Route::post('profit/settle-bill/close', [app\controller\v6\SettleBill::class, 'close'])
        ->option(['_auth' => true, '_perm' => 'profit.settle.audit', '_alias' => '关闭结算单（红线）']);
})->middleware(AllowOriginMiddleware::class)
    ->middleware(V6MaintenanceMiddleware::class, 'platform')
    ->middleware(V6PlatformAuthMiddleware::class);
