<?php
// +----------------------------------------------------------------------
// | 每食达 V4.1 合作线：平台后台路由（admin token）
// | 前缀：/sys/meishida/profit-line；路由名与 03c 权限节点 12510–12533 一一对应
// | 说明：AdminAuthMiddleware  fail-closed：所有路由必须登记节点（03c-菜单与权限节点.sql）
// +----------------------------------------------------------------------
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/profit-line', function () {
        // 首页 / 费率表 / 合作线详情 / 职人候选
        Route::get('overview', '/overview')->name('msdProfitLineOverview')->option(['_alias' => '分润首页/今天要处理', '_auth' => true]);
        Route::get('table', '/table')->name('msdProfitLineTable')->option(['_alias' => '合作线费率表', '_auth' => true]);
        Route::get('plan', '/plan')->name('msdProfitLinePlan')->option(['_alias' => '商户合作线详情', '_auth' => true]);
        Route::get('distributors', '/distributors')->name('msdProfitLineDistributors')->option(['_alias' => '本店职人候选', '_auth' => true]);
        // 预检 / 提交 / 审核 / 撤回 / 催办 / 回退
        Route::post('precheck', '/precheck')->name('msdProfitLinePrecheck')->option(['_alias' => '合作线保存预检', '_auth' => true]);
        Route::post('save', '/save')->name('msdProfitLineSave')->option(['_alias' => '合作线保存(提交/代录/批量/自然单%)', '_auth' => true]);
        Route::post('audit', '/audit')->name('msdProfitLineAudit')->option(['_alias' => '合作线审核(超管含回退确认)', '_auth' => true]);
        Route::post('withdraw', '/withdraw')->name('msdProfitLineWithdraw')->option(['_alias' => '变更单撤回', '_auth' => true]);
        Route::post('remind', '/remind')->name('msdProfitLineRemind')->option(['_alias' => '变更单催办/话术', '_auth' => true]);
        Route::post('rollback', '/rollback')->name('msdProfitLineRollback')->option(['_alias' => '回退旧规则发起', '_auth' => true]);
        // 变更记录 / 详情 / 按线重提 / 话术
        Route::get('change/lst', '/changeLst')->name('msdProfitLineChangeLst')->option(['_alias' => '变更记录列表', '_auth' => true]);
        Route::get('change/detail', '/changeDetail')->name('msdProfitLineChangeDetail')->option(['_alias' => '变更详情', '_auth' => true]);
        Route::get('change/prefill', '/changePrefill')->name('msdProfitLineChangePrefill')->option(['_alias' => '按线重提带出', '_auth' => true]);
        Route::get('change/script', '/changeScript')->name('msdProfitLineChangeScript')->option(['_alias' => '发送话术/确认链接', '_auth' => true]);
        // 账单与对账
        Route::get('bill/lst', '/billLst')->name('msdProfitLineBillLst')->option(['_alias' => '分润账单列表', '_auth' => true]);
        Route::get('bill/summary', '/billSummary')->name('msdProfitLineBillSummary')->option(['_alias' => '分润账单汇总', '_auth' => true]);
        Route::get('bill/detail', '/billDetail')->name('msdProfitLineBillDetail')->option(['_alias' => '分润账单单笔', '_auth' => true]);
        Route::get('bill/export', '/billExport')->name('msdProfitLineBillExport')->option(['_alias' => '分润账单导出', '_auth' => true]);
        // 待核对 / 申诉 / 操作记录 / 旧规则
        Route::get('pending/lst', '/pendingLst')->name('msdProfitLinePendingLst')->option(['_alias' => '待核对列表', '_auth' => true]);
        Route::post('pending/handle', '/pendingHandle')->name('msdProfitLinePendingHandle')->option(['_alias' => '待核对处理', '_auth' => true]);
        Route::get('appeal/lst', '/appealLst')->name('msdProfitLineAppealLst')->option(['_alias' => '分润申诉列表', '_auth' => true]);
        Route::post('appeal/handle', '/appealHandle')->name('msdProfitLineAppealHandle')->option(['_alias' => '分润申诉处理', '_auth' => true]);
        Route::get('logs', '/logs')->name('msdProfitLineLogs')->option(['_alias' => '合作线操作记录', '_auth' => true]);
        Route::get('legacy', '/legacy')->name('msdProfitLineLegacy')->option(['_alias' => '旧规则只读对照', '_auth' => true]);
    })->prefix('admin.meishida.ProfitLine');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
