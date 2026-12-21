<?php
// +----------------------------------------------------------------------
// | 每食达 M6 · 商户端「我的对账单」路由 fragment
// ----------------------------------------------------------------------
// 为什么单独成文件：route/m6.php 是单文件、多人并行改动必冲突。
//   glob 升序：'m6-profit-statement.fragment.php' < 'm6.php' ⇒ 先注册，落在其 Route::miss 之前。
// 归属：profit-statements（对账单）｜只读
// 权限码：profit.bill.view（商户端红线页：只有店主能看，与前端 ownerOnly 同口径）
// 注意：与 m6 既有 `profit/statement/settle` 之类**不冲突**（本文件路径全为 profit/statement 与其子路径）。
// +----------------------------------------------------------------------

use app\common\middleware\AllowOriginMiddleware;
use app\common\middleware\V6MaintenanceMiddleware;
use app\common\middleware\V6MerchantAuthMiddleware;
use think\facade\Route;

Route::group('m6/api', function () {

    Route::get('profit/statement', [app\controller\m6\ProfitStatement::class, 'mine'])
        ->option(['_auth' => true, '_perm' => 'profit.bill.view']);
    Route::get('profit/statement/export', [app\controller\m6\ProfitStatement::class, 'export'])
        ->option(['_auth' => true, '_perm' => 'profit.bill.view']);

})->middleware(AllowOriginMiddleware::class)
    ->middleware(V6MaintenanceMiddleware::class, 'merchant')
    ->middleware(V6MerchantAuthMiddleware::class);
