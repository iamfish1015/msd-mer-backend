<?php
// +----------------------------------------------------------------------
// | 每食达 API · 小程序商户端「联盟信息卡片」路由 fragment（S2）
// ----------------------------------------------------------------------
// route/api.php 会 scandir('route/api') 全量 include，本文件注册在 'api/' 分组内，
// 最终路径 = /api/meishida/profit/alliance（只读卡片）。
// 鉴权：UserTokenMiddleware（用户 token），mer_id 由商户身份链解析。
// +----------------------------------------------------------------------

use app\common\middleware\UserTokenMiddleware;
use think\facade\Route;

Route::group('meishida/profit/alliance', function () {
    Route::get('', [app\controller\api\meishida\ProfitAllianceController::class, 'card']);
})->middleware(UserTokenMiddleware::class);
