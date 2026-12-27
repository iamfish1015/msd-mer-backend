<?php
// +----------------------------------------------------------------------
// | 每食达 阶段2 分润路由（商户后台，商家 token）· 2026-12-27 fix wave 1（W1-H）旧规则下线
// | 前缀：/mer/meishida/profit
// | 旧「阶段2 分润」整模块（分润规则 / 成本模板 / 成本模块 / 利润流水 / 周结批次）整体下线：
// | 读、写接口统一 HTTP 410 + code=RULE_RETIRED（鉴权中间件原样保留）。
// | 新的分润方案读 /m6/api/profit/line/list（两线固定口径）、分润设置走 /m6/api/profit/assign/*。
// +----------------------------------------------------------------------
use app\common\middleware\AllowOriginMiddleware;
use app\common\middleware\LogMiddleware;
use app\common\middleware\MerchantAuthMiddleware;
use app\common\middleware\MerchantTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/profit', function () {
        Route::get('rules', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); })->option(['_alias' => '分润规则列表（已下线）', '_auth' => true]);
        Route::get('rule/limits', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); })->option(['_alias' => '分润比例区间配置（已下线）', '_auth' => true]);
        Route::get('resolve', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); })->option(['_alias' => '解析商品SKU生效分润（已下线）', '_auth' => true]);
        Route::get('skus', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); })->option(['_alias' => '商品SKU分润方案列表（已下线）', '_auth' => true]);
        Route::post('rule/save', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); })->option(['_alias' => '保存分润规则（已下线）', '_auth' => true]);
        Route::post('rule/disable/:ruleId', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); })->option(['_alias' => '停用分润规则（已下线）', '_auth' => true]);
        Route::get('cost-templates', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); })->option(['_alias' => '成本模板列表（已下线）', '_auth' => true]);
        Route::post('cost-template/save', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); })->option(['_alias' => '保存成本模板（已下线）', '_auth' => true]);
        Route::post('cost-template/delete/:templateId', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); })->option(['_alias' => '删除成本模板（已下线）', '_auth' => true]);
        Route::post('cost-template/bind', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); })->option(['_alias' => '套用成本模板（已下线）', '_auth' => true]);
        Route::post('cost-template/unbind', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); })->option(['_alias' => '解绑成本模板（已下线）', '_auth' => true]);
        Route::get('cost-bindings', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); })->option(['_alias' => '成本模板绑定列表（已下线）', '_auth' => true]);
        Route::get('cost-modules', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); })->option(['_alias' => '成本模块列表（已下线）', '_auth' => true]);
        Route::post('cost-module/save', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); })->option(['_alias' => '保存成本模块（已下线）', '_auth' => true]);
        Route::post('cost-module/delete/:costId', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); })->option(['_alias' => '删除成本模块（已下线）', '_auth' => true]);
        Route::get('orders', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); })->option(['_alias' => '利润流水（已下线）', '_auth' => true]);
        Route::get('summary', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); })->option(['_alias' => '利润汇总（已下线）', '_auth' => true]);
        Route::get('batches', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); })->option(['_alias' => '结算单列表（已下线）', '_auth' => true]);
        Route::get('batch/:batchId', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); })->option(['_alias' => '结算单详情（已下线）', '_auth' => true]);
    })->prefix('merchant.meishida.Profit');
})->middleware(MerchantTokenMiddleware::class, true)
    ->middleware(MerchantAuthMiddleware::class)
    ->middleware(AllowOriginMiddleware::class)
    ->middleware(LogMiddleware::class);
