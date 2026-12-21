<?php
// +----------------------------------------------------------------------
// | 每食达 阶段1 价格模块路由（商户后台，商家 token）
// | 前缀：/merchant/meishida/product-pricing
// +----------------------------------------------------------------------
use app\common\middleware\AllowOriginMiddleware;
use app\common\middleware\LogMiddleware;
use app\common\middleware\MerchantAuthMiddleware;
use app\common\middleware\MerchantTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/product-pricing', function () {
        Route::get('detail/:productId', '/detail')->option(['_alias' => '商品价格模块详情', '_auth' => true]);
        Route::post('tiers', '/saveTiers')->option(['_alias' => '保存最低售价与档位', '_auth' => true]);
        Route::post('preview', '/preview')->option(['_alias' => '档位价格预览', '_auth' => true]);
        Route::post('customer-prices', '/saveCustomerPrices')->option(['_alias' => '保存大客户专属价', '_auth' => true]);
        Route::get('below-cost/check/:productId', '/belowCostCheck')->option(['_alias' => '低于成本检查', '_auth' => true]);
        Route::post('below-cost/confirm', '/belowCostConfirm')->option(['_alias' => '低于成本逐项确认', '_auth' => true]);
        Route::get('below-cost/logs/:productId', '/belowCostLogs')->option(['_alias' => '低于成本审计日志', '_auth' => true]);
        Route::get('groups', '/groups')->option(['_alias' => '买家分组列表', '_auth' => true]);
        Route::post('group/save', '/saveGroup')->option(['_alias' => '保存买家分组', '_auth' => true]);
        Route::get('group/members/:groupId', '/groupMembers')->option(['_alias' => '分组成员', '_auth' => true]);
        Route::post('group/members', '/setGroupMembers')->option(['_alias' => '设置分组成员', '_auth' => true]);
        Route::get('delivery-rule', '/deliveryRule')->option(['_alias' => '平台统一配送规则', '_auth' => true]);
        Route::post('delivery-rule/ack', '/ackDeliveryRule')->option(['_alias' => '商户确认配送规则', '_auth' => true]);
    })->prefix('merchant.meishida.ProductPricing');
})->middleware(MerchantTokenMiddleware::class, true)
    ->middleware(MerchantAuthMiddleware::class)
    ->middleware(AllowOriginMiddleware::class)
    ->middleware(LogMiddleware::class);
