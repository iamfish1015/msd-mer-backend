<?php
// +----------------------------------------------------------------------
// | 每食达：后台「删除入驻申请」路由（2026-12-15）
// | 前缀：/sys/meishida/beta-apply/delete
// | 权限：节点 meishida/beta-apply/delete（超管自动拥有；role21 默认追加；
// |       role22/其他角色默认无，可在权限管理中勾选授权）
// | 说明：软删除（is_del=1 + del_uid/del_time/del_reason），记录保留可恢复；
// |       不改状态，不动商户/用户/商品；已开通商户唯一有效申请禁止删除。
// +----------------------------------------------------------------------
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/beta-apply', function () {
        Route::post('delete', '/delete')->name('meishida/beta-apply/delete')->option([
            '_alias' => '删除入驻申请', '_auth' => true, '_form' => 'meishida/beta-apply/delete',
        ]);
    })->prefix('admin.meishida.BetaApply');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
