<?php
// +----------------------------------------------------------------------
// | 每食达：达人招募闭环后台（招募审核 + 成交结算）
// | 前缀：/sys/meishida/star-recruit
// +----------------------------------------------------------------------

use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/star-recruit', function () {
        Route::get('lst', '/lst')->option(['_alias' => '招募列表', '_auth' => true, '_form' => 'meishida/star-recruit/lst']);
        Route::post('audit', '/audit')->option(['_alias' => '招募审核', '_auth' => true, '_form' => 'meishida/star-recruit/audit']);
        Route::get('deal-lst', '/dealLst')->option(['_alias' => '达人成交列表', '_auth' => true, '_form' => 'meishida/star-recruit/deal-lst']);
        Route::post('deal-confirm', '/dealConfirm')->option(['_alias' => '达人成交确认入账', '_auth' => true, '_form' => 'meishida/star-recruit/deal-confirm']);
        Route::post('deal-reverse', '/dealReverse')->option(['_alias' => '达人成交冲回', '_auth' => true, '_form' => 'meishida/star-recruit/deal-reverse']);
    })->prefix('admin.meishida.StarRecruit');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
