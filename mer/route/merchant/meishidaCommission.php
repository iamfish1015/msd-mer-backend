<?php
// +----------------------------------------------------------------------
// | 每食达：A1/A2 商户 SKU 佣金池 + 角色份额（D-624）· 2026-12-27 fix wave 1（W1-H）旧规则下线
// | 前缀：/mer/meishida/commission
// | 旧「SKU 佣金池 / 角色份额」写接口 pool/save、pool/toggle、share/save → 410 RULE_RETIRED；
// | 读接口保留为历史只读。
// +----------------------------------------------------------------------
use app\common\middleware\AllowOriginMiddleware;
use app\common\middleware\LogMiddleware;
use app\common\middleware\MerchantAuthMiddleware;
use app\common\middleware\MerchantTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/commission', function () {
        Route::get('config', '/config')->option(['_alias' => '平台佣金约束', '_auth' => true]);
        Route::get('pool/lst', '/poolLst')->option(['_alias' => '本店佣金池', '_auth' => true]);
        Route::get('pool/detail', '/poolDetail')->option(['_alias' => '佣金池详情', '_auth' => true]);
        Route::post('pool/save', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); })->option(['_alias' => '保存佣金池（已下线）', '_auth' => true]);
        Route::post('pool/toggle', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); })->option(['_alias' => '佣金池启停（已下线）', '_auth' => true]);
        Route::get('share/lst', '/shareLst')->option(['_alias' => '角色份额', '_auth' => true]);
        Route::post('share/save', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); })->option(['_alias' => '保存角色份额（已下线）', '_auth' => true]);
    })->prefix('merchant.meishida.Commission');
})->middleware(AllowOriginMiddleware::class)
    ->middleware(MerchantTokenMiddleware::class, true)
    ->middleware(MerchantAuthMiddleware::class)
    ->middleware(LogMiddleware::class);
