<?php
// +----------------------------------------------------------------------
// | 每食达 P1-1：商户业务员内部分润路由（小程序）· 2026-12-27 fix wave 1（W1-H）
// | 前缀：/api/meishida/merchant/staff-profit
// | 2026-12-27：旧「业务员内部分润」写接口 save/remove/simulate → HTTP 410 + code=RULE_RETIRED；
// |   读接口 lst / my / sim-config 保留为历史只读。
// +----------------------------------------------------------------------

use app\common\middleware\UserTokenMiddleware;
use think\facade\Route;

Route::group('meishida/merchant/staff-profit', function () {
    Route::get('lst', [app\controller\api\meishida\MerchantStaffProfitController::class, 'lst']);
    Route::post('save', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); });
    Route::post('remove', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); });
    Route::get('my', [app\controller\api\meishida\MerchantStaffProfitController::class, 'my']);
    // 1.0.269 · 分润测算（旧规则试算；POST simulate 下线，读配置保留）
    Route::get('sim-config', [app\controller\api\meishida\MerchantStaffProfitController::class, 'simConfig']);
    Route::post('simulate', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); });
})->middleware(UserTokenMiddleware::class);
