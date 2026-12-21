<?php
// +----------------------------------------------------------------------
// | 每食达 V5：商户 PC 消息中心路由（消息汇总 + 站内通知）
// | 前缀：/mer/meishida/message/summary、/mer/meishida/notice/*
// | 说明：由 route/merchant.php 自动 include 到 `/mer/` 组；不要加 /mer 或 /merchant 前缀。
// | V5.1 P0（2026-12-18，商户员工权限）：补 _perm=msg.view（MerchantPermMiddleware 统一判权，
// |   失败 HTTP 403 + 「无此权限」）。店主天然通过，行为不变；无码员工看不到消息入口也调不通。
// +----------------------------------------------------------------------
use app\common\middleware\AllowOriginMiddleware;
use app\common\middleware\LogMiddleware;
use app\common\middleware\MerchantAuthMiddleware;
use app\common\middleware\MerchantPermMiddleware;
use app\common\middleware\MerchantTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/message', function () {
        Route::get('summary', '/summary')->option(['_alias' => '商户消息汇总', '_auth' => false, '_perm' => 'msg.view']);
    })->prefix('merchant.meishida.Message');

    Route::group('meishida/notice', function () {
        Route::get('lst', '/lst')->option(['_alias' => '商户通知列表', '_auth' => false, '_perm' => 'msg.view']);
        Route::post('read/:id', '/read')->option(['_alias' => '通知标记已读', '_auth' => false, '_perm' => 'msg.view']);
        Route::post('read-all', '/readAll')->option(['_alias' => '通知全部已读', '_auth' => false, '_perm' => 'msg.view']);
    })->prefix('merchant.meishida.Notice');
})->middleware(AllowOriginMiddleware::class)
    ->middleware(MerchantTokenMiddleware::class, true)
    ->middleware(MerchantAuthMiddleware::class)
    ->middleware(MerchantPermMiddleware::class)
    ->middleware(LogMiddleware::class);
