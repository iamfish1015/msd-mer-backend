<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 平台端「推广码发放」路由 fragment（分润两线 · 平台定向发码 / 停码）
// ----------------------------------------------------------------------
// 载入顺序：think\Http::loadRoutes() 用 glob(route/*.php) 按文件名升序 include；
//   'v6-profit-shop-code.fragment.php' < 'v6.php'（'-' 0x2D < '.' 0x2E）⇒ 先注册，不会被 Route::miss 吃掉。
// 中间件栈照抄 route/v6-profit-alliance.fragment.php：
//   AllowOriginMiddleware → V6MaintenanceMiddleware('platform') → V6PlatformAuthMiddleware
// 权限码：读 profit.view；写 profit.rule.edit（红线码，仅超管）。
// -----------------------------------------------------------------------

use app\common\middleware\AllowOriginMiddleware;
use app\common\middleware\V6MaintenanceMiddleware;
use app\common\middleware\V6PlatformAuthMiddleware;
use think\facade\Route;

Route::group('v6/api', function () {

    // ---------------- 读：推广码列表（全量非删除商户 + keyword） ----------------
    Route::get('profit/shop-code/list', [app\controller\v6\ProfitShopCode::class, 'lst'])
        ->option(['_auth' => true, '_perm' => 'profit.view']);

    // ---------------- 写：定向发码 / 重新发放 / 停码（红线码：仅超管） ----------------
    Route::post('profit/shop-code/issue', [app\controller\v6\ProfitShopCode::class, 'issue'])
        ->option(['_auth' => true, '_perm' => 'profit.rule.edit']);
    Route::post('profit/shop-code/stop', [app\controller\v6\ProfitShopCode::class, 'stop'])
        ->option(['_auth' => true, '_perm' => 'profit.rule.edit']);

})->middleware(AllowOriginMiddleware::class)
    ->middleware(V6MaintenanceMiddleware::class, 'platform')
    ->middleware(V6PlatformAuthMiddleware::class);
