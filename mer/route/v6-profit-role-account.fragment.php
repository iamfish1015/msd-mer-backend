<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 平台端「分润角色账号」路由 fragment（分润两线 · fix wave 1 · W1-G）
// ----------------------------------------------------------------------
// 载入顺序：think\Http::loadRoutes() 用 glob(route/*.php) 按文件名升序 include；
//   'v6-profit-role-account.fragment.php' < 'v6.php'（'-' 0x2D < '.' 0x2E）⇒ 先注册，不会被 Route::miss 吃掉。
// 中间件栈照抄 route/v6-profit-alliance.fragment.php：
//   AllowOriginMiddleware → V6MaintenanceMiddleware('platform') → V6PlatformAuthMiddleware
// 权限码：读 profit.view；写 profit.rule.edit（红线码，仅超管）。
// 契约（fix-wave-1-findings §新增接口契约 · 角色账号）：
//   GET  profit/role-account/role-types
//   GET  profit/role-account/list?role_key=&keyword=&page=&pageSize=
//   GET  profit/role-account/candidates?keyword=
//   POST profit/role-account/save   {role_key, uid}
//   POST profit/role-account/remove {id}
// -----------------------------------------------------------------------

use app\common\middleware\AllowOriginMiddleware;
use app\common\middleware\V6MaintenanceMiddleware;
use app\common\middleware\V6PlatformAuthMiddleware;
use think\facade\Route;

Route::group('v6/api', function () {

    // ---------------- 读 ----------------
    Route::get('profit/role-account/role-types', [app\controller\v6\ProfitRoleAccount::class, 'roleTypes'])
        ->option(['_auth' => true, '_perm' => 'profit.view']);
    Route::get('profit/role-account/list', [app\controller\v6\ProfitRoleAccount::class, 'lst'])
        ->option(['_auth' => true, '_perm' => 'profit.view']);
    Route::get('profit/role-account/candidates', [app\controller\v6\ProfitRoleAccount::class, 'candidates'])
        ->option(['_auth' => true, '_perm' => 'profit.view']);

    // ---------------- 写（红线码：仅超管） ----------------
    Route::post('profit/role-account/save', [app\controller\v6\ProfitRoleAccount::class, 'save'])
        ->option(['_auth' => true, '_perm' => 'profit.rule.edit']);
    Route::post('profit/role-account/remove', [app\controller\v6\ProfitRoleAccount::class, 'remove'])
        ->option(['_auth' => true, '_perm' => 'profit.rule.edit']);

})->middleware(AllowOriginMiddleware::class)
    ->middleware(V6MaintenanceMiddleware::class, 'platform')
    ->middleware(V6PlatformAuthMiddleware::class);
