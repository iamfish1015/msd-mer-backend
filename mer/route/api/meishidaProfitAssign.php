<?php
// +----------------------------------------------------------------------
// | 每食达 · 分润两线「分润设置 · 扫码绑定」API 路由（买家端 / 小程序）
// ----------------------------------------------------------------------
// route/api.php 会自动 include route/api/ 目录下全部文件（在 'api/' 分组内），
// 最终路径 = /api/meishida/profit-assign/{landing,confirm}。
// 鉴权：UserTokenMiddleware（用户 token；与 route/api/meishidaShopBind.php 同栈）。
//   GET  meishida/profit-assign/landing?code=XXXX   设置预览（商户名/角色/比例/是否可绑）
//   POST meishida/profit-assign/confirm             {code} 确认绑定
// -----------------------------------------------------------------------

use app\common\middleware\UserTokenMiddleware;
use think\facade\Route;

Route::get('meishida/profit-assign/landing', [app\controller\api\meishida\ProfitAssignController::class, 'landing'])
    ->middleware(UserTokenMiddleware::class);

Route::post('meishida/profit-assign/confirm', [app\controller\api\meishida\ProfitAssignController::class, 'confirm'])
    ->middleware(UserTokenMiddleware::class);
