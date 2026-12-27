<?php
// +----------------------------------------------------------------------
// | 每食达 V4.1 合作线：平台后台路由（admin token）· 2026-12-27 fix wave 1（W1-H）旧规则下线
// | 前缀：/sys/meishida/profit-line；路由名与 03c 权限节点 12510–12533 一一对应
// | 说明：AdminAuthMiddleware fail-closed：所有路由必须登记节点（保留 ->name() 与 _auth 原样）
// | 2026-12-27：旧「合作线」后台整模块（首页/费率表/详情/预检/保存/审核/撤回/催办/回退/变更/账单/待核对/申诉/旧规则）
// |   读、写接口统一 HTTP 410 + code=RULE_RETIRED（先过 旧后台 token + 权限节点校验，再 410）。
// |   新平台分润设置审核走 /v6/api/profit/assign/*；角色账号走 /v6/api/profit/role-account/*。
// +----------------------------------------------------------------------
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/profit-line', function () {
        // 首页 / 费率表 / 合作线详情 / 职人候选
        Route::get('overview', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->name('msdProfitLineOverview')->option(['_alias' => '分润首页/今天要处理（已下线）', '_auth' => true]);
        Route::get('table', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->name('msdProfitLineTable')->option(['_alias' => '合作线费率表（已下线）', '_auth' => true]);
        Route::get('plan', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->name('msdProfitLinePlan')->option(['_alias' => '商户合作线详情（已下线）', '_auth' => true]);
        Route::get('distributors', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->name('msdProfitLineDistributors')->option(['_alias' => '本店职人候选（已下线）', '_auth' => true]);
        // 预检 / 提交 / 审核 / 撤回 / 催办 / 回退
        Route::post('precheck', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->name('msdProfitLinePrecheck')->option(['_alias' => '合作线保存预检（已下线）', '_auth' => true]);
        Route::post('save', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->name('msdProfitLineSave')->option(['_alias' => '合作线保存（已下线）', '_auth' => true]);
        Route::post('audit', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->name('msdProfitLineAudit')->option(['_alias' => '合作线审核（已下线）', '_auth' => true]);
        Route::post('withdraw', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->name('msdProfitLineWithdraw')->option(['_alias' => '变更单撤回（已下线）', '_auth' => true]);
        Route::post('remind', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->name('msdProfitLineRemind')->option(['_alias' => '变更单催办/话术（已下线）', '_auth' => true]);
        Route::post('rollback', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->name('msdProfitLineRollback')->option(['_alias' => '回退旧规则发起（已下线）', '_auth' => true]);
        // 变更记录 / 详情 / 按线重提 / 话术
        Route::get('change/lst', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->name('msdProfitLineChangeLst')->option(['_alias' => '变更记录列表（已下线）', '_auth' => true]);
        Route::get('change/detail', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->name('msdProfitLineChangeDetail')->option(['_alias' => '变更详情（已下线）', '_auth' => true]);
        Route::get('change/prefill', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->name('msdProfitLineChangePrefill')->option(['_alias' => '按线重提带出（已下线）', '_auth' => true]);
        Route::get('change/script', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->name('msdProfitLineChangeScript')->option(['_alias' => '发送话术/确认链接（已下线）', '_auth' => true]);
        // 账单与对账
        Route::get('bill/lst', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->name('msdProfitLineBillLst')->option(['_alias' => '分润账单列表（已下线）', '_auth' => true]);
        Route::get('bill/summary', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->name('msdProfitLineBillSummary')->option(['_alias' => '分润账单汇总（已下线）', '_auth' => true]);
        Route::get('bill/detail', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->name('msdProfitLineBillDetail')->option(['_alias' => '分润账单单笔（已下线）', '_auth' => true]);
        Route::get('bill/export', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->name('msdProfitLineBillExport')->option(['_alias' => '分润账单导出（已下线）', '_auth' => true]);
        // 待核对 / 申诉 / 操作记录 / 旧规则
        Route::get('pending/lst', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->name('msdProfitLinePendingLst')->option(['_alias' => '待核对列表（已下线）', '_auth' => true]);
        Route::post('pending/handle', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->name('msdProfitLinePendingHandle')->option(['_alias' => '待核对处理（已下线）', '_auth' => true]);
        Route::get('appeal/lst', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->name('msdProfitLineAppealLst')->option(['_alias' => '分润申诉列表（已下线）', '_auth' => true]);
        Route::post('appeal/handle', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->name('msdProfitLineAppealHandle')->option(['_alias' => '分润申诉处理（已下线）', '_auth' => true]);
        Route::get('logs', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->name('msdProfitLineLogs')->option(['_alias' => '合作线操作记录（已下线）', '_auth' => true]);
        Route::get('legacy', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->name('msdProfitLineLegacy')->option(['_alias' => '旧规则只读对照（已下线）', '_auth' => true]);
    })->prefix('admin.meishida.ProfitLine');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
