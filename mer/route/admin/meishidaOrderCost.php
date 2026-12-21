<?php
// +----------------------------------------------------------------------
// | 每食达 P0-6：订单成本/费用明细路由（平台后台）
// | 前缀：/sys/meishida/order-cost
// | P1 T6（2026-12-14）新增：state/caliber/proxy/adjust/lock（全部静态路径，super admin 可用；
// |   开关关闭时每个新接口返回「未启用」类明确错误，不写任何数据）
// +----------------------------------------------------------------------
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/order-cost', function () {
        Route::get('lst', '/lst')->option(['_alias' => '订单费用明细', '_auth' => true, '_form' => 'meishida/order-cost/lst']);
        Route::get('summary', '/summary')->option(['_alias' => '订单费用汇总', '_auth' => true, '_form' => 'meishida/order-cost/summary']);
        Route::post('save', '/save')->option(['_alias' => '保存订单费用明细', '_auth' => true, '_form' => 'meishida/order-cost/save']);
        // P1 T6：成本接线
        Route::get('state', '/state')->option(['_alias' => '订单成本锁定状态', '_auth' => true, '_form' => 'meishida/order-cost/state']);
        Route::get('caliber', '/caliber')->option(['_alias' => '订单成本口径', '_auth' => true, '_form' => 'meishida/order-cost/caliber']);
        Route::post('proxy', '/proxy')->option(['_alias' => '平台代录订单成本', '_auth' => true, '_form' => 'meishida/order-cost/proxy']);
        Route::post('adjust', '/adjust')->option(['_alias' => '平台调账订单成本', '_auth' => true, '_form' => 'meishida/order-cost/adjust']);
        Route::post('lock', '/lock')->option(['_alias' => '锁毛利', '_auth' => true, '_form' => 'meishida/order-cost/lock']);
    })->prefix('admin.meishida.OrderCostDetail');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
