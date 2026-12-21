<?php
// +----------------------------------------------------------------------
// | 每食达 P2-1：团长管理路由（平台后台）
// | 前缀：/sys/meishida/leader
// +----------------------------------------------------------------------
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/leader', function () {
        Route::get('lst', '/lst')->option(['_alias' => '团长列表', '_auth' => true, '_form' => 'meishida/leader/lst']);
        Route::get('detail/:uid', '/detail')->option(['_alias' => '团长详情', '_auth' => true, '_form' => 'meishida/leader/detail']);
        Route::post('sub-audit', '/auditSub')->option(['_alias' => '二级团长备案审核', '_auth' => true, '_form' => 'meishida/leader/sub-audit']);
        // L-5 结算周期（T+6 默认 / T+3 特批）
        Route::post('settle-cycle', '/settleCycle')->option(['_alias' => '团长结算周期设置', '_auth' => true, '_form' => 'meishida/leader/settle-cycle']);
    })->prefix('admin.meishida.Leader');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
