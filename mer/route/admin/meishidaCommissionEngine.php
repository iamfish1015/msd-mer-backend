<?php
// +----------------------------------------------------------------------
// | 每食达：A3/A4/A5 佣金快照与区域服务费（D-627）
// | 前缀：/sys/meishida/commission-engine、/sys/meishida/region-fee
// +----------------------------------------------------------------------
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/commission-engine', function () {
        Route::get('lst', '/snapshotLst')->option(['_alias' => '佣金快照列表', '_auth' => true, '_form' => 'meishida/commission-engine/lst']);
    })->prefix('admin.meishida.CommissionEngine');
    Route::group('meishida/region-fee', function () {
        Route::get('lst', '/regionLst')->option(['_alias' => '区域服务费列表', '_auth' => true, '_form' => 'meishida/region-fee/lst']);
        Route::post('save', '/regionSave')->option(['_alias' => '保存区域服务费', '_auth' => true, '_form' => 'meishida/region-fee/save']);
        Route::post('toggle', '/regionToggle')->option(['_alias' => '区域服务费启停', '_auth' => true, '_form' => 'meishida/region-fee/toggle']);
        Route::post('delete', '/regionDelete')->option(['_alias' => '删除区域服务费', '_auth' => true, '_form' => 'meishida/region-fee/delete']);
    })->prefix('admin.meishida.CommissionEngine');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
