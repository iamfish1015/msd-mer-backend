<?php
// +----------------------------------------------------------------------
// | 每食达：0 元拿样平台审核路由（D-510）
// | 前缀：/sys/meishida/sample
// +----------------------------------------------------------------------
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/sample', function () {
        Route::get('activity/lst', '/lst')->option(['_alias' => '拿样活动列表', '_auth' => true, '_form' => 'meishida/sample/activity/lst']);
        Route::get('activity/detail/:id', '/detail')->option(['_alias' => '拿样活动详情', '_auth' => true, '_form' => 'meishida/sample/activity/detail']);
        Route::post('activity/audit', '/audit')->option(['_alias' => '拿样活动审核', '_auth' => true, '_form' => 'meishida/sample/activity/audit']);
        Route::post('activity/toggle', '/toggle')->option(['_alias' => '拿样活动上下架', '_auth' => true, '_form' => 'meishida/sample/activity/toggle']);
        Route::get('records', '/records')->option(['_alias' => '拿样记录', '_auth' => true, '_form' => 'meishida/sample/records']);
        Route::post('abuse', '/abuse')->option(['_alias' => '刷样异常降级', '_auth' => true, '_form' => 'meishida/sample/abuse']);
    })->prefix('admin.meishida.Sample');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
