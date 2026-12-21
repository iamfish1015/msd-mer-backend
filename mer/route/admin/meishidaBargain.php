<?php
// +----------------------------------------------------------------------
// | 每食达：天天砍价后台路由（D-794）
// | 前缀：/sys/meishida/bargain
// +----------------------------------------------------------------------
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/bargain', function () {
        Route::get('activity/lst', '/activityList')->option(['_alias' => '天天砍价活动列表', '_auth' => true, '_form' => 'meishida/bargain/activity/lst']);
        Route::get('product', '/product')->option(['_alias' => '天天砍价商品查询', '_auth' => true, '_form' => 'meishida/bargain/product']);
        Route::post('activity/save', '/save')->option(['_alias' => '天天砍价活动保存', '_auth' => true, '_form' => 'meishida/bargain/activity/save']);
        Route::post('activity/toggle', '/toggle')->option(['_alias' => '天天砍价活动上下架', '_auth' => true, '_form' => 'meishida/bargain/activity/toggle']);
        Route::get('records', '/records')->option(['_alias' => '天天砍价记录', '_auth' => true, '_form' => 'meishida/bargain/records']);
        Route::get('stats', '/stats')->option(['_alias' => '天天砍价统计', '_auth' => true, '_form' => 'meishida/bargain/stats']);
        Route::post('refund', '/refund')->option(['_alias' => '天天砍价退款冲回', '_auth' => true, '_form' => 'meishida/bargain/refund']);
    })->prefix('admin.meishida.Bargain');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
