<?php
// +----------------------------------------------------------------------
// | 每食达：G6 商家邀请码管理路由（D-517）
// | 前缀：/merchant/meishida/invite
// +----------------------------------------------------------------------
use app\common\middleware\AllowOriginMiddleware;
use app\common\middleware\LogMiddleware;
use app\common\middleware\MerchantAuthMiddleware;
use app\common\middleware\MerchantCheckBaseInfoMiddleware;
use app\common\middleware\MerchantTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/invite', function () {
        Route::get('lst', '/lst')->option(['_alias' => '邀请码列表', '_auth' => true]);
        Route::post('save', '/save')->option(['_alias' => '邀请码创建', '_auth' => true]);
        Route::post('toggle', '/toggle')->option(['_alias' => '邀请码停用启用', '_auth' => true]);
        Route::get('records', '/records')->option(['_alias' => '邀请绑定记录', '_auth' => true]);
    })->prefix('merchant.meishida.Invite');
})->middleware(AllowOriginMiddleware::class)
    ->middleware(MerchantTokenMiddleware::class, true)
    ->middleware(MerchantAuthMiddleware::class)
    ->middleware(MerchantCheckBaseInfoMiddleware::class)
    ->middleware(LogMiddleware::class);
