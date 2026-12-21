<?php
// +----------------------------------------------------------------------
// | 每食达 阶段1 价格模块路由（平台后台，admin token）
// | 前缀：/sys/meishida/product-pricing
// +----------------------------------------------------------------------
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/product-pricing', function () {
        Route::get('detail/:productId', '/detail')->option(['_alias' => '商品价格模块详情', '_auth' => true, '_form' => 'meishida/product-pricing/detail']);
        Route::post('tiers', '/saveTiers')->option(['_alias' => '保存最低售价与档位', '_auth' => true, '_form' => 'meishida/product-pricing/tiers']);
        Route::post('preview', '/preview')->option(['_alias' => '档位价格预览', '_auth' => true, '_form' => 'meishida/product-pricing/preview']);
        Route::post('customer-prices', '/saveCustomerPrices')->option(['_alias' => '保存大客户专属价', '_auth' => true, '_form' => 'meishida/product-pricing/customer-prices']);
        Route::get('below-cost/check/:productId', '/belowCostCheck')->option(['_alias' => '低于成本检查', '_auth' => true, '_form' => 'meishida/product-pricing/below-cost/check']);
        Route::post('below-cost/audit', '/belowCostAudit')->option(['_alias' => '低于成本审批', '_auth' => true, '_form' => 'meishida/product-pricing/below-cost/audit']);
        Route::get('below-cost/logs/:productId', '/belowCostLogs')->option(['_alias' => '低于成本审计日志', '_auth' => true, '_form' => 'meishida/product-pricing/below-cost/logs']);
        Route::get('groups', '/groups')->option(['_alias' => '买家分组列表', '_auth' => true, '_form' => 'meishida/product-pricing/groups']);
    })->prefix('admin.meishida.ProductPricing');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
