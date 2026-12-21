<?php
// +----------------------------------------------------------------------
// | 每食达 M6 · 商户端「角色与权限」路由（2026-12-20）
// +----------------------------------------------------------------------
// | 独立路由文件（不改 route/m6.php 既有行）：
// |   · 文件名 m6-perm.php 在目录里排在 m6.php 之前（`-` < `.`），
// |     保证本文件的规则先于 route/m6.php 内的 Route::miss 注册，不会被 404 兜底吃掉。
// |   · 组前缀 /m6/api，与 route/m6.php 认证组同构中间件（AllowOrigin + 维护态 + 商户 token）。
// |   · _perm：读=staff.view；写=staff.perm.edit（红线码 → 实际只有店主能过）。
// |     V6MerchantAuthMiddleware 按 eb_meishida_merchant_staff.perms_json 判权（perms_json = 生效真源）。
// +----------------------------------------------------------------------

use app\common\middleware\AllowOriginMiddleware;
use app\common\middleware\V6MaintenanceMiddleware;
use app\common\middleware\V6MerchantAuthMiddleware;
use think\facade\Route;

Route::group('m6/api', function () {
    // ---------------- 角色：平台模板（可复制）+ 本店自定义 ----------------
    Route::get('merchant/role/list', 'm6.Role/lst')->option([
        '_auth' => true,
        '_perm' => 'staff.view',
    ]);
    // 新增/编辑自定义角色（perms 逐码严格校验：红线/未知码 → 400 整单拒绝）
    Route::post('merchant/role/save', 'm6.Role/save')->option([
        '_auth' => true,
        '_perm' => 'staff.perm.edit',
    ]);
    // 删除自定义角色（仍有员工占用 → 400 ROLE_IN_USE）
    Route::post('merchant/role/delete', 'm6.Role/delete')->option([
        '_auth' => true,
        '_perm' => 'staff.perm.edit',
    ]);
    // 复制平台模板 → 本店自定义角色
    Route::post('merchant/role/copy-template', 'm6.Role/copyTemplate')->option([
        '_auth' => true,
        '_perm' => 'staff.perm.edit',
    ]);

    // ---------------- 权限目录（9 域权限树，红线 grantable=false） ----------------
    Route::get('merchant/perm/catalog', 'm6.Role/permCatalog')->option([
        '_auth' => true,
        '_perm' => 'staff.view',
    ]);
})->middleware(AllowOriginMiddleware::class)
    ->middleware(V6MaintenanceMiddleware::class, 'merchant')
    ->middleware(V6MerchantAuthMiddleware::class);
