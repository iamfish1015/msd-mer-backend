<?php
// +----------------------------------------------------------------------
// | 每食达：平台统一审核台路由（D-543 / J1）
// | 前缀：/sys/meishida/review
// +----------------------------------------------------------------------
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/review', function () {
        Route::get('summary', '/summary')->option(['_alias' => '审核汇总', '_auth' => true, '_form' => 'meishida/review/summary']);
        Route::get('lst', '/lst')->option(['_alias' => '审核列表', '_auth' => true, '_form' => 'meishida/review/lst']);
        Route::post('audit', '/audit')->option(['_alias' => '单条审核', '_auth' => true, '_form' => 'meishida/review/audit']);
        Route::post('batch', '/batch')->option(['_alias' => '批量通过', '_auth' => true, '_form' => 'meishida/review/batch']);
        Route::get('records', '/records')->option(['_alias' => '变更记录', '_auth' => true, '_form' => 'meishida/review/records']);
        // D-566 归属管理（平台改绑）
        Route::get('bind', '/bind')->option(['_alias' => '归属列表', '_auth' => true, '_form' => 'meishida/review/bind']);
        Route::get('bind/candidates', '/bindCandidates')->option(['_alias' => '改绑候选', '_auth' => true, '_form' => 'meishida/review/bind/candidates']);
        Route::post('bind/change', '/bindChange')->option(['_alias' => '改绑归属', '_auth' => true, '_form' => 'meishida/review/bind/change']);
        Route::get('bind/logs', '/bindLogs')->option(['_alias' => '改绑流水', '_auth' => true, '_form' => 'meishida/review/bind/logs']);
    })->prefix('admin.meishida.Review');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
