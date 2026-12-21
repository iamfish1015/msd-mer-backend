<?php
// +----------------------------------------------------------------------
// | 每食达 V4.1 合作线：商户 PC 路由（商家 token）
// | 前缀：/mer/meishida/profit-line（v4.1-coop-3 修正；生产 api_merchant_prefix='mer'）
// | 说明：本文件由 route/merchant.php 自动 include 到 `/mer/` 组；不要自行加 /mer 或 /merchant 前缀；
// |       `/merchant/...` 是商户 SPA 页面（非 API），不要在此注册别名。
// | 权限：主账号可写（确认/直改/申诉/导出）；员工只读（服务端强制 403）
// +----------------------------------------------------------------------
use app\common\middleware\AllowOriginMiddleware;
use app\common\middleware\LogMiddleware;
use app\common\middleware\MerchantAuthMiddleware;
use app\common\middleware\MerchantTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/profit-line', function () {
        Route::get('plan', '/plan')->option(['_alias' => '我的分润', '_auth' => true]);
        Route::get('pending', '/pending')->option(['_alias' => '待确认分润', '_auth' => true]);
        Route::post('pending/read', '/pendingRead')->option(['_alias' => '确认卡已读', '_auth' => true]);
        Route::post('save', '/save')->option(['_alias' => '保存分销职人佣金/合作线', '_auth' => true]);
        Route::post('confirm', '/confirm')->option(['_alias' => '确认/拒绝/要求修改', '_auth' => true]);
        Route::get('receipt', '/receipt')->option(['_alias' => '确认结果', '_auth' => true]);
        Route::get('change/lst', '/changeLst')->option(['_alias' => '变更记录', '_auth' => true]);
        Route::get('bill/lst', '/billLst')->option(['_alias' => '分润账单列表', '_auth' => true]);
        Route::get('bill/summary', '/billSummary')->option(['_alias' => '分润账单汇总', '_auth' => true]);
        Route::get('bill/detail', '/billDetail')->option(['_alias' => '分润账单单笔', '_auth' => true]);
        Route::get('bill/export', '/billExport')->option(['_alias' => '分润账单导出', '_auth' => true]);
        Route::post('appeal', '/appeal')->option(['_alias' => '提交账单申诉', '_auth' => true]);
        Route::get('appeal/lst', '/appealLst')->option(['_alias' => '申诉记录', '_auth' => true]);
    })->prefix('merchant.meishida.ProfitLine');
})->middleware(MerchantTokenMiddleware::class, true)
    ->middleware(MerchantAuthMiddleware::class)
    ->middleware(AllowOriginMiddleware::class)
    ->middleware(LogMiddleware::class);
