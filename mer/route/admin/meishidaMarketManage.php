<?php
// +----------------------------------------------------------------------
// | 每食达 P5-4：采购大厅平台管理路由
// | 前缀：/sys/meishida/market-manage
// +----------------------------------------------------------------------
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/market-manage', function () {
        Route::get('category/tree', '/categoryTree')->option(['_alias' => '采购类目树', '_auth' => true, '_form' => 'meishida/market-manage/category/tree']);
        Route::post('category/save', '/categorySave')->option(['_alias' => '保存采购类目', '_auth' => true, '_form' => 'meishida/market-manage/category/save']);
        Route::post('category/status', '/categoryStatus')->option(['_alias' => '启停采购类目', '_auth' => true, '_form' => 'meishida/market-manage/category/status']);
        Route::post('category/remove', '/categoryRemove')->option(['_alias' => '删除采购类目', '_auth' => true, '_form' => 'meishida/market-manage/category/remove']);
        Route::get('rfq/lst', '/rfqLst')->option(['_alias' => '采购审核列表', '_auth' => true, '_form' => 'meishida/market-manage/rfq/lst']);
        Route::get('rfq/detail/:rfqId', '/rfqDetail')->option(['_alias' => '采购需求详情', '_auth' => true, '_form' => 'meishida/market-manage/rfq/detail']);
        Route::post('rfq/audit', '/rfqAudit')->option(['_alias' => '采购需求审核', '_auth' => true, '_form' => 'meishida/market-manage/rfq/audit']);
        Route::get('quote/lst', '/quoteLst')->option(['_alias' => '报价监控', '_auth' => true, '_form' => 'meishida/market-manage/quote/lst']);
        // L-23 报价风控
        Route::get('quote/blacklist', '/quoteBlacklist')->option(['_alias' => '报价黑名单', '_auth' => true, '_form' => 'meishida/market-manage/quote/blacklist']);
        Route::post('quote/blacklist/save', '/quoteBlacklistSave')->option(['_alias' => '保存报价黑名单', '_auth' => true, '_form' => 'meishida/market-manage/quote/blacklist/save']);
        Route::post('quote/risk', '/quoteRisk')->option(['_alias' => '报价标记/作废', '_auth' => true, '_form' => 'meishida/market-manage/quote/risk']);
        Route::get('board', '/board')->option(['_alias' => '撮合看板', '_auth' => true, '_form' => 'meishida/market-manage/board']);
        // L-18 撮合订单台账（合同/定金/履约登记）
        Route::get('order/lst', '/orderLst')->option(['_alias' => '撮合订单台账', '_auth' => true, '_form' => 'meishida/market-manage/order/lst']);
        Route::get('order/detail/:id', '/orderDetail')->option(['_alias' => '撮合订单详情', '_auth' => true, '_form' => 'meishida/market-manage/order/detail']);
        Route::post('order/contract', '/orderContract')->option(['_alias' => '撮合合同登记', '_auth' => true, '_form' => 'meishida/market-manage/order/contract']);
        Route::post('order/perform', '/orderPerform')->option(['_alias' => '撮合履约推进', '_auth' => true, '_form' => 'meishida/market-manage/order/perform']);
        Route::post('order/pay-confirm', '/orderPayConfirm')->option(['_alias' => '撮合确认收款', '_auth' => true, '_form' => 'meishida/market-manage/order/pay-confirm']);
        // D-3 角色快捷入口配置
        Route::get('quick-entry/lst', '/quickEntryLst')->option(['_alias' => '快捷入口列表', '_auth' => true, '_form' => 'meishida/market-manage/quick-entry/lst']);
        Route::post('quick-entry/save', '/quickEntrySave')->option(['_alias' => '保存快捷入口', '_auth' => true, '_form' => 'meishida/market-manage/quick-entry/save']);
        Route::post('quick-entry/toggle', '/quickEntryToggle')->option(['_alias' => '启停快捷入口', '_auth' => true, '_form' => 'meishida/market-manage/quick-entry/toggle']);
        Route::post('quick-entry/remove', '/quickEntryRemove')->option(['_alias' => '删除快捷入口', '_auth' => true, '_form' => 'meishida/market-manage/quick-entry/remove']);
    })->prefix('admin.meishida.MarketManage');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
