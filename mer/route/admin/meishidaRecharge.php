<?php
// +----------------------------------------------------------------------
// | 每食达二开：预存 A 线平台后台路由（route/admin.php 自动 include 本目录全部文件）
// | 前缀：/sys/meishida/recharge
// | 权限：平台后台 token + 菜单权限点（_auth=true）
// +----------------------------------------------------------------------
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/recharge', function () {
        // 充值套餐（A-API-26~29）
        Route::get('package/list', '/packageList')->option(['_alias' => '充值套餐列表', '_auth' => true, '_form' => 'meishida/recharge/package/list']);
        Route::post('package/save', '/packageSave')->option(['_alias' => '保存充值套餐', '_auth' => true, '_form' => 'meishida/recharge/package/save']);
        Route::post('package/toggle', '/packageToggle')->option(['_alias' => '充值套餐上下架', '_auth' => true, '_form' => 'meishida/recharge/package/toggle']);
        // 限额/阈值配置（A-API-47 P0 部分）
        Route::get('finance/config', '/config')->option(['_alias' => '充值限额配置', '_auth' => true, '_form' => 'meishida/recharge/finance/config']);
        Route::post('finance/config/save', '/configSave')->option(['_alias' => '保存充值限额配置', '_auth' => true, '_form' => 'meishida/recharge/finance/config/save']);
    })->prefix('admin.meishida.Recharge');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
