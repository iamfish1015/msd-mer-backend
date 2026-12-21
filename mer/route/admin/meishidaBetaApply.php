<?php
// +----------------------------------------------------------------------
// | 每食达：平台后台「商户入驻受理台」路由（B1）
// | 前缀：/sys/meishida/beta-apply
// | 权限：_form 与 eb_system_menu.route 一一对应（按钮级权限节点，
// |       见 backend/install/msd_beta_apply_accept_20261213.sql 菜单种子段）
// +----------------------------------------------------------------------
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/beta-apply', function () {
        Route::get('lst', '/lst')->option(['_alias' => '入驻申请列表', '_auth' => true, '_form' => 'meishida/beta-apply/lst']);
        Route::get('stat', '/stat')->option(['_alias' => '入驻受理统计', '_auth' => true, '_form' => 'meishida/beta-apply/stat']);
        Route::get('detail/:id', '/detail')->option(['_alias' => '入驻申请详情', '_auth' => true, '_form' => 'meishida/beta-apply/detail']);
        Route::post('approve', '/approve')->option(['_alias' => '入驻审核通过并开通商户', '_auth' => true, '_form' => 'meishida/beta-apply/approve']);
        Route::post('batch-approve', '/batchApprove')->option(['_alias' => '入驻批量通过', '_auth' => true, '_form' => 'meishida/beta-apply/approve']);
        Route::post('reject', '/reject')->option(['_alias' => '入驻审核驳回', '_auth' => true, '_form' => 'meishida/beta-apply/reject']);
        Route::post('return', '/sendBack')->option(['_alias' => '入驻退回补件', '_auth' => true, '_form' => 'meishida/beta-apply/return']);
        Route::get('export', '/export')->option(['_alias' => '入驻申请导出', '_auth' => true, '_form' => 'meishida/beta-apply/export']);
        // AI 审核助手（P0）：只建议/只草拟；命名路由 + _form 节点（meishida/beta-apply/ai-assist，默认仅超管+role21）
        Route::post('ai-assist', '/aiAssist')->name('meishida/beta-apply/ai-assist')->option([
            '_alias' => '入驻 AI 审核助手（只建议）', '_auth' => true, '_form' => 'meishida/beta-apply/ai-assist',
        ]);
        Route::post('ai-assist/feedback', '/aiAssistFeedback')->name('meishida/beta-apply/ai-assist-feedback')->option([
            '_alias' => '入驻 AI 审核助手采纳反馈', '_auth' => true, '_form' => 'meishida/beta-apply/ai-assist',
        ]);
    })->prefix('admin.meishida.BetaApply');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
