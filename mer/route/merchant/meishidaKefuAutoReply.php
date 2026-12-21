<?php
// +----------------------------------------------------------------------
// | 每食达 · 商户端「AI 自动回复」自助开关路由（/mer/meishida/kefu/ai/*）
// +----------------------------------------------------------------------
// | 文件：route/merchant/meishidaKefuAutoReply.php（route/merchant.php 会 scandir 自动载入）
// | 权限：kefu.view（看状态）/ kefu.reply（开关；商户员工权限体系既有码）
// +----------------------------------------------------------------------

use app\common\middleware\AllowOriginMiddleware;
use app\common\middleware\LogMiddleware;
use app\common\middleware\MerchantAuthMiddleware;
use app\common\middleware\MerchantPermMiddleware;
use app\common\middleware\MerchantTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/kefu/ai', function () {
        Route::get('state', '/state')->option(['_alias' => 'AI 自动回复状态', '_auth' => false, '_perm' => 'kefu.view']);
        Route::post('toggle', '/toggle')->option(['_alias' => 'AI 自动回复开关', '_perm' => 'kefu.reply']);
    })->prefix('merchant.meishida.KefuAiAutoReply');
})->middleware(AllowOriginMiddleware::class)
    ->middleware(MerchantTokenMiddleware::class, true)
    ->middleware(MerchantAuthMiddleware::class)
    ->middleware(MerchantPermMiddleware::class)
    ->middleware(LogMiddleware::class);
