<?php
// +----------------------------------------------------------------------
// | 每食达 M6 · 商户端「分润设置」路由 fragment
// ----------------------------------------------------------------------
// 载入顺序：think\Http::loadRoutes() 用 glob(route/*.php) 按文件名升序 include；
//   '-' (0x2D) < '.' (0x2E) ⇒ 'm6-profit-assign.fragment.php' 先于 'm6.php' 注册。
// 中间件栈照抄 route/m6-profit-alliance.fragment.php：
//   AllowOriginMiddleware → V6MaintenanceMiddleware('merchant') → V6MerchantAuthMiddleware
// 权限码：读 profit.view；写 profit.line.edit（红线码，仅店主）。
// mer_id 只取会话（V6MerchantAuthMiddleware 注入），前端传参忽略。
// -----------------------------------------------------------------------

use app\common\middleware\AllowOriginMiddleware;
use app\common\middleware\V6MaintenanceMiddleware;
use app\common\middleware\V6MerchantAuthMiddleware;
use think\facade\Route;

Route::group('m6/api', function () {

    // ---------------- 读：列表 / 角色 / 候选 ----------------
    Route::get('profit/assign/list', [app\controller\m6\ProfitAssign::class, 'lst'])
        ->option(['_auth' => true, '_perm' => 'profit.view']);
    Route::get('profit/assign/roles', [app\controller\m6\ProfitAssign::class, 'roles'])
        ->option(['_auth' => true, '_perm' => 'profit.view']);
    Route::get('profit/assign/candidates', [app\controller\m6\ProfitAssign::class, 'candidates'])
        ->option(['_auth' => true, '_perm' => 'profit.view']);

    // ---------------- 写：新建 / 改比例 / 停用（红线码：仅店主） ----------------
    Route::post('profit/assign/create', [app\controller\m6\ProfitAssign::class, 'create'])
        ->option(['_auth' => true, '_perm' => 'profit.line.edit']);
    Route::post('profit/assign/update', [app\controller\m6\ProfitAssign::class, 'update'])
        ->option(['_auth' => true, '_perm' => 'profit.line.edit']);
    Route::post('profit/assign/stop', [app\controller\m6\ProfitAssign::class, 'stop'])
        ->option(['_auth' => true, '_perm' => 'profit.line.edit']);

})->middleware(AllowOriginMiddleware::class)
    ->middleware(V6MaintenanceMiddleware::class, 'merchant')
    ->middleware(V6MerchantAuthMiddleware::class);
