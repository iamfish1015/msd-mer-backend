<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 分润「对账单」路由 fragment
// ----------------------------------------------------------------------
// 为什么单独成文件：route/v6.php 是单文件、多人并行改动必冲突。
//   think 的 loadRoutes() 用 glob(route/*.php) 全量 include，glob 默认按文件名升序：
//     'v6-profit-statement.fragment.php' < 'v6.php'（'-' 0x2D < '.' 0x2E）
//   ⇒ 本文件先于 route/v6.php 载入、先注册，必然落在其 Route::miss 之前。
// 归属：profit-statements（对账单）｜全部只读，无 POST
// 权限码（复用 CATALOG，不新造）：profit.bill.view
// 注意：静态路径优先（无动态参数段），不遮蔽既有 profit/* 路由。
// +----------------------------------------------------------------------

use app\common\middleware\AllowOriginMiddleware;
use app\common\middleware\V6MaintenanceMiddleware;
use app\common\middleware\V6PlatformAuthMiddleware;
use think\facade\Route;

Route::group('v6/api', function () {

    // ---------------- 平台 · 联盟对账单 ----------------
    Route::get('profit/statement/alliance', [app\controller\v6\ProfitStatement::class, 'allianceStatement'])
        ->option(['_auth' => true, '_perm' => 'profit.bill.view']);
    Route::get('profit/statement/alliance/detail', [app\controller\v6\ProfitStatement::class, 'allianceDetail'])
        ->option(['_auth' => true, '_perm' => 'profit.bill.view']);
    Route::get('profit/statement/alliance/export', [app\controller\v6\ProfitStatement::class, 'allianceExport'])
        ->option(['_auth' => true, '_perm' => 'profit.bill.view']);

    // ---------------- 平台 · 对外合作对账单 ----------------
    Route::get('profit/statement/external', [app\controller\v6\ProfitStatement::class, 'externalStatement'])
        ->option(['_auth' => true, '_perm' => 'profit.bill.view']);
    Route::get('profit/statement/external/export', [app\controller\v6\ProfitStatement::class, 'externalExport'])
        ->option(['_auth' => true, '_perm' => 'profit.bill.view']);

})->middleware(AllowOriginMiddleware::class)
    ->middleware(V6MaintenanceMiddleware::class, 'platform')
    ->middleware(V6PlatformAuthMiddleware::class);
