<?php
// +----------------------------------------------------------------------
// | 每食达 V4.1 合作线：商户 PC 路由（商家 token）· 2026-12-27 fix wave 1（W1-H）旧规则下线
// | 前缀：/mer/meishida/profit-line（生产 api_merchant_prefix='mer'）
// | 说明：本文件由 route/merchant.php 自动 include 到 `/mer/` 组；不要自行加 /mer 或 /merchant 前缀；
// |       `/merchant/...` 是商户 SPA 页面（非 API），不要在此注册别名。
// | 2026-12-27（fix wave 1 · W1-H）：
// |   · 读 plan → 改写为分润两线固定口径（40/50/10 + 联盟 40/50/10 自店 60；不再 20/0/80 / 合作线）
// |   · 其余旧合作线写接口（save/confirm/pending-read/appeal）与旧口径读接口（pending/receipt/change/bill/appeal）
// |     一律 HTTP 410 + code=RULE_RETIRED（鉴权中间件原样保留：未登录先 401，登录后 410）
// |   · 新的分润设置走 /m6/api/profit/assign/*（商户）与 /v6/api/profit/assign/*（平台）
// +----------------------------------------------------------------------
use app\common\middleware\AllowOriginMiddleware;
use app\common\middleware\LogMiddleware;
use app\common\middleware\MerchantAuthMiddleware;
use app\common\middleware\MerchantTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/profit-line', function () {
        // 读：两线固定方案（已改写为 40/50/10）
        Route::get('plan', '/plan')->option(['_alias' => '我的分润', '_auth' => true]);

        // 旧合作线读接口（旧口径）→ 410 RULE_RETIRED
        Route::get('pending', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); })->option(['_alias' => '待确认分润（已下线）', '_auth' => true]);
        Route::get('receipt', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); })->option(['_alias' => '确认结果（已下线）', '_auth' => true]);
        Route::get('change/lst', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); })->option(['_alias' => '变更记录（已下线）', '_auth' => true]);
        Route::get('bill/lst', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); })->option(['_alias' => '分润账单列表（已下线）', '_auth' => true]);
        Route::get('bill/summary', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); })->option(['_alias' => '分润账单汇总（已下线）', '_auth' => true]);
        Route::get('bill/detail', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); })->option(['_alias' => '分润账单单笔（已下线）', '_auth' => true]);
        Route::get('bill/export', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); })->option(['_alias' => '分润账单导出（已下线）', '_auth' => true]);
        Route::get('appeal/lst', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); })->option(['_alias' => '申诉记录（已下线）', '_auth' => true]);

        // 旧合作线写接口 → 410 RULE_RETIRED
        Route::post('pending/read', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); })->option(['_alias' => '确认卡已读（已下线）', '_auth' => true]);
        Route::post('save', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); })->option(['_alias' => '保存分销职人佣金/合作线（已下线）', '_auth' => true]);
        Route::post('confirm', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); })->option(['_alias' => '确认/拒绝/要求修改（已下线）', '_auth' => true]);
        Route::post('appeal', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); })->option(['_alias' => '提交账单申诉（已下线）', '_auth' => true]);
    })->prefix('merchant.meishida.ProfitLine');
})->middleware(MerchantTokenMiddleware::class, true)
    ->middleware(MerchantAuthMiddleware::class)
    ->middleware(AllowOriginMiddleware::class)
    ->middleware(LogMiddleware::class);
