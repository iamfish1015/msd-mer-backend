<?php
// +----------------------------------------------------------------------
// | 每食达 V5.1 P0：商户小程序发货路由
// | 新增文件，不改既有。route/api.php 用 scandir 逐个 include → 放入即生效。
// | 前缀：/api/meishida/merchant/order/*
// | 鉴权：UserTokenMiddleware（买家 token；商户=员工绑定 eb_meishida_merchant_staff）
// | 与既有路由无冲突：既有的是 meishida/order/*、meishida/merchant/message、meishida/merchant/kefu。
// +----------------------------------------------------------------------
use app\common\middleware\UserTokenMiddleware;
use think\facade\Route;

Route::group('meishida/merchant/order', function () {
    Route::get('ship/flags', [app\controller\api\meishida\MerchantShipController::class, 'flags'])
        ->option(['_alias' => '商户发货判定批量查询']);
    Route::get('ship/prep', [app\controller\api\meishida\MerchantShipController::class, 'prep'])
        ->option(['_alias' => '商户发货前详情']);
    Route::post('ship', [app\controller\api\meishida\MerchantShipController::class, 'ship'])
        ->option(['_alias' => '商户发货']);
    Route::get('express', [app\controller\api\meishida\MerchantShipController::class, 'express'])
        ->option(['_alias' => '快递公司搜索']);
})->middleware(UserTokenMiddleware::class);
