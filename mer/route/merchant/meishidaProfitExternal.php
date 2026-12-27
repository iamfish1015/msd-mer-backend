<?php
// +----------------------------------------------------------------------
// | 每食达 · 商户 PC 路由 · 分润「对外合作线」· 2026-12-27 fix wave 1（W1-H）旧规则下线
// | 前缀：/mer/meishida/profit-external（生产 api_merchant_prefix='mer'）
// | 说明：本文件由 route/merchant.php 自动 include 到 `/mer/` 组；不要自行加 /mer 前缀。
// |       `/merchant/...` 是商户 SPA 页面（非 API），不要在此注册别名。
// | 2026-12-27：对外合作线整条下线（写 create/status、读 list/candidates 统一 410 RULE_RETIRED）；
// |             鉴权中间件原样保留。历史快照只读走既有分润账单接口。
// +----------------------------------------------------------------------
use app\common\middleware\AllowOriginMiddleware;
use app\common\middleware\LogMiddleware;
use app\common\middleware\MerchantAuthMiddleware;
use app\common\middleware\MerchantTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/profit-external', function () {
        Route::get('list', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); })->option(['_alias' => '我的对外合作（已下线）', '_auth' => true]);
        Route::get('candidates', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); })->option(['_alias' => '搜外部职人（已下线）', '_auth' => true]);
        Route::post('create', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); })->option(['_alias' => '发起对外合作（已下线）', '_auth' => true]);
        Route::post('status', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); })->option(['_alias' => '停用/启用对外合作（已下线）', '_auth' => true]);
    })->prefix('merchant.meishida.ProfitExternal');
})->middleware(MerchantTokenMiddleware::class, true)
    ->middleware(MerchantAuthMiddleware::class)
    ->middleware(AllowOriginMiddleware::class)
    ->middleware(LogMiddleware::class);
