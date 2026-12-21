<?php
// +----------------------------------------------------------------------
// | 每食达：推广奖励风控台路由（D-578）
// | 前缀：/sys/meishida/promoter-review
// +----------------------------------------------------------------------
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/promoter-review', function () {
        Route::get('lst', '/lst')->option(['_alias' => '推广奖励队列', '_auth' => true, '_form' => 'meishida/promoter-review/lst']);
        Route::post('audit', '/audit')->option(['_alias' => '推广奖励审核', '_auth' => true, '_form' => 'meishida/promoter-review/audit']);
        Route::post('blacklist/add', '/blacklistAdd')->option(['_alias' => '推广拉黑', '_auth' => true, '_form' => 'meishida/promoter-review/blacklist/add']);
        Route::get('promoters', '/promoters')->option(['_alias' => '推广员列表', '_auth' => true, '_form' => 'meishida/promoter-review/promoters']);
        Route::post('status', '/setStatus')->option(['_alias' => '推广员停用启用', '_auth' => true, '_form' => 'meishida/promoter-review/status']);
        Route::post('dispose', '/dispose')->option(['_alias' => '推广员统一处置', '_auth' => true, '_form' => 'meishida/promoter-review/dispose']);
        Route::post('restore', '/restoreFrozen')->option(['_alias' => '推广员批量解冻奖励', '_auth' => true, '_form' => 'meishida/promoter-review/restore']);
        Route::get('apply/lst', '/applyLst')->option(['_alias' => '推广员申请列表', '_auth' => true, '_form' => 'meishida/promoter-review/apply-lst']);
        Route::post('apply/audit', '/applyAudit')->option(['_alias' => '推广员申请审核', '_auth' => true, '_form' => 'meishida/promoter-review/apply-audit']);
    })->prefix('admin.meishida.PromoterReview');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
