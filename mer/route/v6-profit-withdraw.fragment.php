<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 平台端「分润提现审批」路由 fragment（分润两线 · fix wave 1 · W1-F）
// ----------------------------------------------------------------------
// 载入顺序：think\Http::loadRoutes() 用 glob(route/*.php) 按文件名升序 include；
//   'v6-profit-withdraw.fragment.php' < 'v6.php'（'-' 0x2D < '.' 0x2E）⇒ 先注册，不会被 Route::miss 吃掉。
// 中间件栈照抄 route/v6-profit-alliance.fragment.php：
//   AllowOriginMiddleware → V6MaintenanceMiddleware('platform') → V6PlatformAuthMiddleware
// 权限码（复用现网 CATALOG；_perm 支持 'a|b' 任一命中）：
//   list   ：profit.view | profit.settle.view          （分润查看 / 财务提现查看）
//   detail ：profit.settle.audit | profit.rule.edit    （红线码·仅超管；返回解密完整收款账号 + 必须写审计）
//   decide ：profit.settle.audit | profit.rule.edit    （通过 / 驳回）
//   pay    ：profit.settle.audit | profit.rule.edit    （登记已打款）
// 契约（fix-wave-1-findings §新增接口契约 · 分润提现审批）：
//   GET  profit/withdraw/list?status=&keyword=&page=&pageSize=
//   GET  profit/withdraw/detail?id=
//   POST profit/withdraw/decide {id, approve:0|1, remark}
//   POST profit/withdraw/pay    {id, remark?}
// -----------------------------------------------------------------------

use app\common\middleware\AllowOriginMiddleware;
use app\common\middleware\V6MaintenanceMiddleware;
use app\common\middleware\V6PlatformAuthMiddleware;
use think\facade\Route;

Route::group('v6/api', function () {

    // ---------------- 读：列表（仅 source=profit；掩码账号） ----------------
    Route::get('profit/withdraw/list', [app\controller\v6\ProfitWithdraw::class, 'lst'])
        ->option(['_auth' => true, '_perm' => 'profit.view|profit.settle.view']);

    // ---------------- 读：详情 + 解密收款账号（审计 profit.withdraw.view_account） ----------------
    Route::get('profit/withdraw/detail', [app\controller\v6\ProfitWithdraw::class, 'detail'])
        ->option(['_auth' => true, '_perm' => 'profit.settle.audit|profit.rule.edit']);

    // ---------------- 写：审批 / 打款（红线码） ----------------
    Route::post('profit/withdraw/decide', [app\controller\v6\ProfitWithdraw::class, 'decide'])
        ->option(['_auth' => true, '_perm' => 'profit.settle.audit|profit.rule.edit']);
    Route::post('profit/withdraw/pay', [app\controller\v6\ProfitWithdraw::class, 'pay'])
        ->option(['_auth' => true, '_perm' => 'profit.settle.audit|profit.rule.edit']);

})->middleware(AllowOriginMiddleware::class)
    ->middleware(V6MaintenanceMiddleware::class, 'platform')
    ->middleware(V6PlatformAuthMiddleware::class);
