<?php
// +----------------------------------------------------------------------
// | 每食达 · 分润两线「角色收款信息」API 路由（买家端 / 小程序）
// ----------------------------------------------------------------------
// route/api.php 会自动 include route/api/ 目录下全部文件（在 'api/' 分组内），
// 最终路径 = /api/meishida/role-payout/account。
// 鉴权：UserTokenMiddleware（用户 token）+ 控制器内角色门禁（无生效分润角色 → 403）。
//   GET  meishida/role-payout/account   我的角色收款账户（掩码 + 后四位）
//   POST meishida/role-payout/account   保存/修改收款账户（密文落库）
// -----------------------------------------------------------------------

use app\common\middleware\UserTokenMiddleware;
use think\facade\Route;

Route::get('meishida/role-payout/account', [app\controller\api\meishida\RolePayoutController::class, 'account'])
    ->middleware(UserTokenMiddleware::class);

Route::post('meishida/role-payout/account', [app\controller\api\meishida\RolePayoutController::class, 'save'])
    ->middleware(UserTokenMiddleware::class);
