<?php
// +----------------------------------------------------------------------
// | 每食达：平台客服工作台路由（D-547 / J5）
// | 前缀：/sys/meishida/kefu
// | V5（2026-12-17，v5-be）：新增 merchant/lst（商户下拉，权限节点 12540，见 sql/01-v5-platform-menu.sql）
// +----------------------------------------------------------------------
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/kefu', function () {
        Route::get('overview', '/overview')->option(['_alias' => '客服概览', '_auth' => true, '_form' => 'meishida/kefu/overview']);
        Route::get('service/lst', '/serviceLst')->option(['_alias' => '客服账号列表', '_auth' => true, '_form' => 'meishida/kefu/service/lst']);
        Route::post('service/enable', '/serviceEnable')->option(['_alias' => '开通客服账号', '_auth' => true, '_form' => 'meishida/kefu/service/enable']);
        Route::post('service/toggle', '/serviceToggle')->option(['_alias' => '客服账号启停', '_auth' => true, '_form' => 'meishida/kefu/service/toggle']);
        Route::get('session/lst', '/sessionLst')->option(['_alias' => '会话列表', '_auth' => true, '_form' => 'meishida/kefu/session/lst']);
        Route::get('session/history', '/sessionHistory')->option(['_alias' => '会话历史', '_auth' => true, '_form' => 'meishida/kefu/session/history']);
        Route::post('session/reply', '/sessionReply')->option(['_alias' => '客服回复', '_auth' => true, '_form' => 'meishida/kefu/session/reply']);
        // V5：商户下拉（有客服会话的商户 + 未读/超时会话数）；权限节点 12540，role21/22 需 V5 SQL 授权
        Route::get('merchant/lst', '/merchantLst')->option(['_alias' => '客服商户列表', '_auth' => true, '_form' => 'meishida/kefu/merchant/lst']);
        Route::get('phrase/lst', '/phraseLst')->option(['_alias' => '常用语列表', '_auth' => true, '_form' => 'meishida/kefu/phrase/lst']);
        Route::post('phrase/save', '/phraseSave')->option(['_alias' => '保存常用语', '_auth' => true, '_form' => 'meishida/kefu/phrase/save']);
        Route::post('phrase/remove', '/phraseRemove')->option(['_alias' => '删除常用语', '_auth' => true, '_form' => 'meishida/kefu/phrase/remove']);
        Route::get('workload', '/workload')->option(['_alias' => '客服工作量', '_auth' => true, '_form' => 'meishida/kefu/workload']);
    })->prefix('admin.meishida.Kefu');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
