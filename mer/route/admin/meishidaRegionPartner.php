<?php
// +----------------------------------------------------------------------
// | 每食达：区域合伙人管理路由（D-788）· 2026-12-27 fix wave 1（W1-H）
// | 前缀：/sys/meishida/region-partner
// | 2026-12-27：旧区域合伙人体系写接口（保存/停用/服务费账单生成/登记打款/帮录商户复核）→ 410 RULE_RETIRED；
// |   读接口（列表/团队/账单/流水/帮录商户）保留为历史只读。
// +----------------------------------------------------------------------
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/region-partner', function () {
        Route::get('lst', '/lst')->option(['_alias' => '区域合伙人列表', '_auth' => true, '_form' => 'meishida/region-partner/lst']);
        Route::get('team/:partnerId', '/team')->option(['_alias' => '辖区团队', '_auth' => true, '_form' => 'meishida/region-partner/team']);
        Route::post('save', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->option(['_alias' => '保存区域合伙人（已下线）', '_auth' => true, '_form' => 'meishida/region-partner/save']);
        Route::post('remove', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->option(['_alias' => '停用区域合伙人（已下线）', '_auth' => true, '_form' => 'meishida/region-partner/remove']);
        Route::get('bills', '/bills')->option(['_alias' => '服务费账单', '_auth' => true, '_form' => 'meishida/region-partner/bills']);
        Route::get('payouts', '/payouts')->option(['_alias' => '结算打款流水', '_auth' => true, '_form' => 'meishida/region-partner/payouts']);
        Route::post('bill/generate', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->option(['_alias' => '生成服务费账单（已下线）', '_auth' => true, '_form' => 'meishida/region-partner/bill/generate']);
        Route::post('bill/generate-batch', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->option(['_alias' => '批量生成服务费账单（已下线）', '_auth' => true, '_form' => 'meishida/region-partner/bill/generate-batch']);
        Route::post('bill/pay', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->option(['_alias' => '登记结算打款（已下线）', '_auth' => true, '_form' => 'meishida/region-partner/bill/pay']);
        Route::get('merchant-applies', '/merchantApplies')->option(['_alias' => '帮录商户列表', '_auth' => true, '_form' => 'meishida/region-partner/merchant-applies']);
        Route::post('merchant-apply/audit', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->option(['_alias' => '帮录商户复核（已下线）', '_auth' => true, '_form' => 'meishida/region-partner/merchant-apply/audit']);
    })->prefix('admin.meishida.RegionPartner');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
