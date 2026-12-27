<?php
// +----------------------------------------------------------------------
// | 每食达 V4.1 合作线：小程序 API 路由（用户 token）· 2026-12-27 fix wave 1（W1-H）旧规则下线
// | 前缀：/api/meishida/profit-line（商户端与职人端同前缀；职人端 distributor/*）
// | 说明：route/api.php 自动 include 本目录全部文件；UserTokenMiddleware 显式挂载
// | 2026-12-27：
// |   · plan → 改写为分润两线固定口径（40/50/10 + 联盟 40/50/10 自店 60；不再 20/0/80 / 合作线）
// |   · 其余旧合作线写接口（save/confirm/pending-read/appeal）与旧口径读接口
// |     （pending/receipt/change/bill/appeal/distributor）一律 HTTP 410 + code=RULE_RETIRED。
// |   · 新口径读：GET /m6/api/profit/line/list（两线固定方案）；分润设置 /m6/api/profit/assign/*。
// +----------------------------------------------------------------------
use think\facade\Route;
use app\common\middleware\UserTokenMiddleware;

Route::group('meishida/profit-line', function () {
    // 商户端（小程序；主账号可写，员工只读）—— plan 读接口改写为两线口径，其余旧接口下线
    Route::get('plan', [app\controller\api\meishida\ProfitLineController::class, 'plan']);
    Route::get('pending', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); });
    Route::post('pending/read', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); });
    Route::post('save', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); });
    Route::post('confirm', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); });
    Route::get('receipt', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); });
    Route::get('change/lst', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); });
    Route::get('bill/lst', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); });
    Route::get('bill/summary', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); });
    Route::get('bill/detail', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); });
    Route::get('bill/export', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); });
    Route::post('appeal', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); });
    Route::get('appeal/lst', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); });
    // 职人端（旧合作线职人收益只读）→ 下线
    Route::get('distributor/merchants', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); });
    Route::get('distributor/income', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); });
    Route::get('distributor/summary', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); });
})->middleware(UserTokenMiddleware::class);
