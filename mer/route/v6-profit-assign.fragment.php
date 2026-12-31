<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 平台端「分润设置审核」路由 fragment
// ----------------------------------------------------------------------
// 载入顺序：think\Http::loadRoutes() 用 glob(route/*.php) 按文件名升序 include；
//   'v6-profit-assign.fragment.php' < 'v6.php'（'-' 0x2D < '.' 0x2E）⇒ 先注册，不会被 Route::miss 吃掉。
// 中间件栈照抄 route/v6-profit-alliance.fragment.php：
//   AllowOriginMiddleware → V6MaintenanceMiddleware('platform') → V6PlatformAuthMiddleware
// 权限码：读 profit.view；审核（通过/驳回）profit.assign.audit（可授予）；平台新建/停用 profit.rule.edit。
// -----------------------------------------------------------------------

use app\common\middleware\AllowOriginMiddleware;
use app\common\middleware\V6MaintenanceMiddleware;
use app\common\middleware\V6PlatformAuthMiddleware;
use think\facade\Route;

Route::group('v6/api', function () {

    // ---------------- 读：列表 / 角色 / 候选 ----------------
    Route::get('profit/assign/list', [app\controller\v6\ProfitAssign::class, 'lst'])
        ->option(['_auth' => true, '_perm' => 'profit.view']);
    Route::get('profit/assign/roles', [app\controller\v6\ProfitAssign::class, 'roles'])
        ->option(['_auth' => true, '_perm' => 'profit.view']);
    Route::get('profit/assign/candidates', [app\controller\v6\ProfitAssign::class, 'candidates'])
        ->option(['_auth' => true, '_perm' => 'profit.view']);

    // ---------------- 写：审核（通过/驳回）= profit.assign.audit；平台直建 / 立即停用 = profit.rule.edit ----------------
    Route::post('profit/assign/create', [app\controller\v6\ProfitAssign::class, 'create'])
        ->option(['_auth' => true, '_perm' => 'profit.rule.edit']);
    Route::post('profit/assign/audit', [app\controller\v6\ProfitAssign::class, 'audit'])
        ->option(['_auth' => true, '_perm' => 'profit.assign.audit']);
    Route::post('profit/assign/stop', [app\controller\v6\ProfitAssign::class, 'stop'])
        ->option(['_auth' => true, '_perm' => 'profit.rule.edit']);

})->middleware(AllowOriginMiddleware::class)
    ->middleware(V6MaintenanceMiddleware::class, 'platform')
    ->middleware(V6PlatformAuthMiddleware::class);
