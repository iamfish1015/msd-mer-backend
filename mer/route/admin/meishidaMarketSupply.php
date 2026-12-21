<?php
// +----------------------------------------------------------------------
// | 每食达 P5-2：供应/大宗批发审核路由（平台后台）
// | 前缀：/sys/meishida/market-supply
// +----------------------------------------------------------------------
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/market-supply', function () {
        Route::get('lst', '/lst')->option(['_alias' => '供应审核列表', '_auth' => true, '_form' => 'meishida/market-supply/lst']);
        Route::get('detail/:supplyId', '/detail')->option(['_alias' => '供应详情', '_auth' => true, '_form' => 'meishida/market-supply/detail']);
        Route::post('audit', '/audit')->option(['_alias' => '供应审核', '_auth' => true, '_form' => 'meishida/market-supply/audit']);
    })->prefix('admin.meishida.MarketSupply');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
