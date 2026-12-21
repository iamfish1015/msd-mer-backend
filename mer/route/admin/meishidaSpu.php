<?php
// +----------------------------------------------------------------------
// | 每食达：SPU 索引维护路由（平台后台）
// | 前缀：/sys/meishida/spu
// +----------------------------------------------------------------------

use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/spu', function () {
        Route::get('stat', '/stat')->option(['_alias' => 'SPU索引健康度', '_auth' => true, '_form' => 'meishida/spu/stat']);
        Route::post('rebuild', '/rebuild')->option(['_alias' => '重建SPU索引', '_auth' => true, '_form' => 'meishida/spu/rebuild']);
    })->prefix('admin.meishida.Spu');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
