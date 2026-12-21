<?php
// +----------------------------------------------------------------------
// | 每食达：G7 开屏/弹窗/专题平台配置路由（D-523）
// | 前缀：/sys/meishida/promo
// +----------------------------------------------------------------------
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/promo', function () {
        Route::get('popup/lst', '/popupLst')->option(['_alias' => '开屏弹窗列表', '_auth' => true, '_form' => 'meishida/promo/popup/lst']);
        Route::post('popup/save', '/popupSave')->option(['_alias' => '开屏弹窗保存', '_auth' => true, '_form' => 'meishida/promo/popup/save']);
        Route::post('popup/toggle', '/popupToggle')->option(['_alias' => '开屏弹窗上下线', '_auth' => true, '_form' => 'meishida/promo/popup/toggle']);
        Route::get('topic/lst', '/topicLst')->option(['_alias' => '专题列表', '_auth' => true, '_form' => 'meishida/promo/topic/lst']);
        Route::post('topic/save', '/topicSave')->option(['_alias' => '专题保存', '_auth' => true, '_form' => 'meishida/promo/topic/save']);
        Route::post('topic/toggle', '/topicToggle')->option(['_alias' => '专题上下线', '_auth' => true, '_form' => 'meishida/promo/topic/toggle']);
    })->prefix('admin.meishida.Promo');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
