<?php
// +----------------------------------------------------------------------
// | 每食达：平台后台公告发布路由（D-591）
// | 前缀：/sys/meishida/notice
// +----------------------------------------------------------------------
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/notice', function () {
        Route::get('lst', '/lst')->option(['_alias' => '每食达公告列表', '_auth' => true, '_form' => 'meishida/notice/lst']);
        Route::post('create', '/create')->option(['_alias' => '每食达公告发布', '_auth' => true, '_form' => 'meishida/notice/create']);
        // P0-b 平台待办（v2 通道 platform 落库可查；红点+列表+已读）
        Route::get('todoLst', '/todoLst')->option(['_alias' => '平台待办列表', '_auth' => true, '_form' => 'meishida/notice/todoLst']);
        Route::get('todoCount', '/todoCount')->option(['_alias' => '平台待办未读数', '_auth' => true, '_form' => 'meishida/notice/todoCount']);
        Route::post('todoRead', '/todoRead')->option(['_alias' => '平台待办标记已读', '_auth' => true, '_form' => 'meishida/notice/todoRead']);
    })->prefix('admin.meishida.Notice');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
