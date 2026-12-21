<?php
// +----------------------------------------------------------------------
// | 每食达：平台后台「编辑商户入驻资料」路由（1.0.267 新需求）
// | 前缀：/sys/meishida/beta-apply
// | 权限：节点 12300（eb_system_menu.route='meishida/beta-apply/update'）；
// |       四个接口共用同一 _form 权限键；超管自动拥有，role21 默认追加，
// |       role22/其他角色默认无（可在权限管理中勾选授权）。
// | 说明：本文件为新增独立路由文件，自动 include；不改 meishidaBetaApply.php。
// +----------------------------------------------------------------------
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/beta-apply', function () {
        // 保存编辑（部分更新 + 营业执照 OCR 一致性复核 + 写编辑日志）
        Route::post('update', '/update')->name('meishida/beta-apply/update')->option([
            '_alias' => '编辑入驻资料', '_auth' => true, '_form' => 'meishida/beta-apply/update',
        ]);
        // 重新识别营业执照（只读；不写业务表；24h 缓存）
        Route::post('re-ocr', '/reOcr')->name('meishida/beta-apply/re-ocr')->option([
            '_alias' => '重新识别营业执照', '_auth' => true, '_form' => 'meishida/beta-apply/update',
        ]);
        // 编辑记录
        Route::get('edit-log', '/editLog')->name('meishida/beta-apply/edit-log')->option([
            '_alias' => '入驻资料编辑记录', '_auth' => true, '_form' => 'meishida/beta-apply/update',
        ]);
        // 判权 + 可编辑状态 + 预填字段（附加；同节点 12300）
        Route::get('edit-meta', '/editMeta')->name('meishida/beta-apply/edit-meta')->option([
            '_alias' => '入驻资料编辑元信息', '_auth' => true, '_form' => 'meishida/beta-apply/update',
        ]);
    })->prefix('admin.meishida.BetaApplyEditController');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
