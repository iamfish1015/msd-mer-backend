<?php
// +----------------------------------------------------------------------
// | 每食达 阶段2 分润路由（商户后台，商家 token）
// | 前缀：/merchant/meishida/profit
// +----------------------------------------------------------------------
use app\common\middleware\AllowOriginMiddleware;
use app\common\middleware\LogMiddleware;
use app\common\middleware\MerchantAuthMiddleware;
use app\common\middleware\MerchantTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/profit', function () {
        Route::get('rules', '/rules')->option(['_alias' => '分润规则列表', '_auth' => true]);
        Route::get('rule/limits', '/ruleLimits')->option(['_alias' => '分润比例区间配置', '_auth' => true]);
        Route::get('resolve', '/resolve')->option(['_alias' => '解析商品SKU生效分润', '_auth' => true]);
        Route::get('skus', '/skus')->option(['_alias' => '商品SKU分润方案列表', '_auth' => true]);
        Route::post('rule/save', '/saveRule')->option(['_alias' => '保存分润规则', '_auth' => true]);
        Route::post('rule/disable/:ruleId', '/disableRule')->option(['_alias' => '停用分润规则', '_auth' => true]);
        Route::get('cost-templates', '/templates')->option(['_alias' => '成本模板列表', '_auth' => true]);
        Route::post('cost-template/save', '/saveTemplate')->option(['_alias' => '保存成本模板', '_auth' => true]);
        Route::post('cost-template/delete/:templateId', '/removeTemplate')->option(['_alias' => '删除成本模板', '_auth' => true]);
        Route::post('cost-template/bind', '/bindTemplate')->option(['_alias' => '套用成本模板', '_auth' => true]);
        Route::post('cost-template/unbind', '/unbindTemplate')->option(['_alias' => '解绑成本模板', '_auth' => true]);
        Route::get('cost-bindings', '/bindings')->option(['_alias' => '成本模板绑定列表', '_auth' => true]);
        Route::get('cost-modules', '/costModules')->option(['_alias' => '成本模块列表', '_auth' => true]);
        Route::post('cost-module/save', '/saveCostModule')->option(['_alias' => '保存成本模块', '_auth' => true]);
        Route::post('cost-module/delete/:costId', '/deleteCostModule')->option(['_alias' => '删除成本模块', '_auth' => true]);
        Route::get('orders', '/orders')->option(['_alias' => '利润流水', '_auth' => true]);
        Route::get('summary', '/summary')->option(['_alias' => '利润汇总', '_auth' => true]);
        Route::get('batches', '/batches')->option(['_alias' => '结算单列表', '_auth' => true]);
        Route::get('batch/:batchId', '/batchDetail')->option(['_alias' => '结算单详情', '_auth' => true]);
    })->prefix('merchant.meishida.Profit');
})->middleware(MerchantTokenMiddleware::class, true)
    ->middleware(MerchantAuthMiddleware::class)
    ->middleware(AllowOriginMiddleware::class)
    ->middleware(LogMiddleware::class);
