<?php
// +----------------------------------------------------------------------
// | 每食达 V5.1 · 小程序商户端「我是谁 / 权限目录 / 员工权限 / 自定义角色」路由
// | 前缀：/api/meishida/merchant/{me,perm/*,staff/{update,status,roles,perm-lst},role/*}
// | 说明：全部挂 UserTokenMiddleware（买家 token）；mer_id 由员工绑定反查，不接受越权参数。
// |       既有 /staff/lst|add|remove|groups|group|code|codes|code-image|bind 仍在 route/api/meishida.php，保持不动。
// | 2026-12-20（mer-perm-custom）：角色 CRUD 全量接入 MerchantRoleController（严格红线/未知码校验），
// |   perm/catalog 切到同一服务的权限树（多返回每码 red_line 标记，字段向下兼容）。
// +----------------------------------------------------------------------
use app\common\middleware\UserTokenMiddleware;
use think\facade\Route;

// 当前登录人 + 权限码集合（PC 与小程序共用同一结构）
Route::get('meishida/merchant/me', [app\controller\api\meishida\MerchantPermController::class, 'me'])
    ->middleware(UserTokenMiddleware::class);

// 权限码目录（9 域 45+ 码；每码带 red_line / grantable 标记，权限树直接渲染）
Route::get('meishida/merchant/perm/catalog', [app\controller\api\meishida\MerchantRoleController::class, 'catalog'])
    ->middleware(UserTokenMiddleware::class);

// 角色模板列表（5 个预置 + 商户自建；旧结构，保留向下兼容）
Route::get('meishida/merchant/staff/roles', [app\controller\api\meishida\MerchantPermController::class, 'staffRoles'])
    ->middleware(UserTokenMiddleware::class);

// 员工列表（带权限码集；staff.view）
Route::get('meishida/merchant/staff/perm-lst', [app\controller\api\meishida\MerchantPermController::class, 'staffLst'])
    ->middleware(UserTokenMiddleware::class);

// 员工权限写（红线 staff.perm.edit → 仅店主）
Route::post('meishida/merchant/staff/update', [app\controller\api\meishida\MerchantPermController::class, 'staffUpdate'])
    ->middleware(UserTokenMiddleware::class);
Route::post('meishida/merchant/staff/status', [app\controller\api\meishida\MerchantPermController::class, 'staffStatus'])
    ->middleware(UserTokenMiddleware::class);

// 自定义角色：列表（平台模板可复制 + 本店自定义可编辑/删除）
Route::get('meishida/merchant/role/lst', [app\controller\api\meishida\MerchantRoleController::class, 'lst'])
    ->middleware(UserTokenMiddleware::class);
// 自定义角色：保存（新增/编辑；红线 6 码 → 400 整单拒绝）
Route::post('meishida/merchant/role/save', [app\controller\api\meishida\MerchantRoleController::class, 'save'])
    ->middleware(UserTokenMiddleware::class);
// 自定义角色：删除（有员工占用 → 400 ROLE_IN_USE）
Route::post('meishida/merchant/role/delete', [app\controller\api\meishida\MerchantRoleController::class, 'delete'])
    ->middleware(UserTokenMiddleware::class);
// 自定义角色：复制平台模板 → 本店自定义
Route::post('meishida/merchant/role/copy-template', [app\controller\api\meishida\MerchantRoleController::class, 'copyTemplate'])
    ->middleware(UserTokenMiddleware::class);
