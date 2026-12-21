<?php
// +----------------------------------------------------------------------
// | 每食达：A1/A2 商户 SKU 佣金池 + 角色份额（D-624）
// | 前缀：/mer/meishida/commission
// +----------------------------------------------------------------------
use app\common\middleware\AllowOriginMiddleware;
use app\common\middleware\LogMiddleware;
use app\common\middleware\MerchantAuthMiddleware;
use app\common\middleware\MerchantTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/commission', function () {
        Route::get('config', '/config')->option(['_alias' => '平台佣金约束', '_auth' => true]);
        Route::get('pool/lst', '/poolLst')->option(['_alias' => '本店佣金池', '_auth' => true]);
        Route::get('pool/detail', '/poolDetail')->option(['_alias' => '佣金池详情', '_auth' => true]);
        Route::post('pool/save', '/poolSave')->option(['_alias' => '保存佣金池', '_auth' => true]);
        Route::post('pool/toggle', '/poolToggle')->option(['_alias' => '佣金池启停', '_auth' => true]);
        Route::get('share/lst', '/shareLst')->option(['_alias' => '角色份额', '_auth' => true]);
        Route::post('share/save', '/shareSave')->option(['_alias' => '保存角色份额', '_auth' => true]);
    })->prefix('merchant.meishida.Commission');
})->middleware(AllowOriginMiddleware::class)
    ->middleware(MerchantTokenMiddleware::class, true)
    ->middleware(MerchantAuthMiddleware::class)
    ->middleware(LogMiddleware::class);
