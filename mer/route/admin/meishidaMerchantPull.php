<?php
// +----------------------------------------------------------------------
// | 每食达：入驻拉取路由（O-58）
// | 前缀：/sys/meishida/merchant-apply
// +----------------------------------------------------------------------

use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/merchant-apply', function () {
        Route::post('pull', '/pull')->option(['_alias' => '拉取入驻信息', '_auth' => true, '_form' => 'meishida/merchant-apply/pull']);
    })->prefix('admin.meishida.MerchantApplyPull');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);

