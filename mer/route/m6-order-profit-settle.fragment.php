<?php
// +----------------------------------------------------------------------
// | 每食达 M6 · 商户端「本单分润明细 + 我的结算单 + 结算单提现」路由 fragment
// | 载入方式：think\Http::loadRoutes() 全量 glob route/*.php，无需改既有 route/m6.php
// | 中间件顺序与既有 fragment 一致：AllowOrigin → Maintenance(merchant) → MerchantAuth
// +----------------------------------------------------------------------

use app\common\middleware\AllowOriginMiddleware;
use app\common\middleware\V6MaintenanceMiddleware;
use app\common\middleware\V6MerchantAuthMiddleware;
use think\facade\Route;

Route::group('m6/api', function () {
    // ---------------- 本单分润明细（订单列表抽屉） ----------------
    Route::get('order/profit-detail', [app\controller\m6\OrderProfitDetail::class, 'detail'])
        ->option(['_auth' => true, '_perm' => 'profit.bill.view', '_alias' => '订单分润明细（商户）']);
    Route::get('order/profit-detail/badge', [app\controller\m6\OrderProfitDetail::class, 'badge'])
        ->option(['_auth' => true, '_perm' => 'profit.bill.view', '_alias' => '订单是否有本店分润']);

    // ---------------- 我的结算单（两个 Tab：品牌联盟线 / 对外合作线） ----------------
    Route::get('profit/settle-bill/list', [app\controller\m6\SettleBill::class, 'lst'])
        ->option(['_auth' => true, '_perm' => 'profit.bill.view', '_alias' => '我的结算单']);
    Route::get('profit/settle-bill/detail', [app\controller\m6\SettleBill::class, 'detail'])
        ->option(['_auth' => true, '_perm' => 'profit.bill.view', '_alias' => '我的结算单详情']);

    // ---------------- 结算单 → 提现（复用既有提现链路） ----------------
    Route::get('profit/settle-bill/withdrawable', [app\controller\m6\SettleBill::class, 'withdrawable'])
        ->option(['_auth' => true, '_perm' => 'withdraw.view', '_alias' => '结算单可提现额度']);
    Route::post('profit/settle-bill/withdraw-apply', [app\controller\m6\SettleBill::class, 'withdrawApply'])
        ->option(['_auth' => true, '_perm' => 'withdraw.view', '_alias' => '从结算单金额申请提现']);
})->middleware(AllowOriginMiddleware::class)
    ->middleware(V6MaintenanceMiddleware::class, 'merchant')
    ->middleware(V6MerchantAuthMiddleware::class);
