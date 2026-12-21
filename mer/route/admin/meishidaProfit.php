<?php
// +----------------------------------------------------------------------
// | 每食达 阶段2 分润路由（平台后台，admin token）
// | 前缀：/sys/meishida/profit
// +----------------------------------------------------------------------
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/profit', function () {
        Route::get('rules', '/rules')->option(['_alias' => '分润规则列表', '_auth' => true, '_form' => 'meishida/profit/rules']);
        Route::get('rule/limits', '/ruleLimits')->option(['_alias' => '分润比例区间配置', '_auth' => true, '_form' => 'meishida/profit/rule/limits']);
        Route::post('rule/save', '/saveRule')->option(['_alias' => '保存分润规则', '_auth' => true, '_form' => 'meishida/profit/rule/save']);
        Route::post('rule/disable/:ruleId', '/disableRule')->option(['_alias' => '停用分润规则', '_auth' => true, '_form' => 'meishida/profit/rule/disable']);
        Route::post('rule/audit', '/auditRule')->option(['_alias' => '审核分润规则', '_auth' => true, '_form' => 'meishida/profit/rule/audit']);
        Route::get('override/lst', '/overrides')->option(['_alias' => '上级自定义比例列表', '_auth' => true, '_form' => 'meishida/profit/override/lst']);
        Route::post('override/save', '/saveOverride')->option(['_alias' => '保存上级自定义比例', '_auth' => true, '_form' => 'meishida/profit/override/save']);
        Route::post('override/delete/:overrideId', '/deleteOverride')->option(['_alias' => '停用上级自定义比例', '_auth' => true, '_form' => 'meishida/profit/override/delete']);
        Route::get('summary', '/summary')->option(['_alias' => '商户利润汇总', '_auth' => true, '_form' => 'meishida/profit/summary']);
        Route::get('batches', '/batches')->option(['_alias' => '分润周结批次', '_auth' => true, '_form' => 'meishida/profit/batches']);
        Route::get('batch/:batchId', '/batchDetail')->option(['_alias' => '分润批次详情', '_auth' => true, '_form' => 'meishida/profit/batch']);
        Route::post('batch/run', '/runBatch')->option(['_alias' => '执行分润周结', '_auth' => true, '_form' => 'meishida/profit/batch/run']);
        Route::post('batch/confirm/:batchId', '/confirmBatch')->option(['_alias' => '确认分润批次', '_auth' => true, '_form' => 'meishida/profit/batch/confirm']);
        Route::get('report/summary', '/reportSummary')->option(['_alias' => '现行分润报表汇总', '_auth' => true, '_form' => 'meishida/profit/report/summary']);
        Route::get('report/breakdown', '/reportBreakdown')->option(['_alias' => '现行分润报表明细', '_auth' => true, '_form' => 'meishida/profit/report/breakdown']);
        Route::get('role-applies', '/roleApplies')->option(['_alias' => '角色入驻申请', '_auth' => true, '_form' => 'meishida/profit/role-applies']);
        Route::post('role-apply/audit', '/auditRoleApply')->option(['_alias' => '角色入驻审核', '_auth' => true, '_form' => 'meishida/profit/role-apply/audit']);
        Route::get('bindings', '/bindings')->option(['_alias' => '角色收益绑定列表', '_auth' => true, '_form' => 'meishida/profit/bindings']);
        Route::post('binding/save', '/saveBinding')->option(['_alias' => '保存角色收益绑定', '_auth' => true, '_form' => 'meishida/profit/binding/save']);
        Route::post('binding/delete/:id', '/deleteBinding')->option(['_alias' => '删除角色收益绑定', '_auth' => true, '_form' => 'meishida/profit/binding/delete']);
        Route::get('incomes', '/incomes')->option(['_alias' => '角色收益流水', '_auth' => true, '_form' => 'meishida/profit/incomes']);
        Route::post('income/credit-all', '/creditBatch')->option(['_alias' => '角色收益补入账', '_auth' => true, '_form' => 'meishida/profit/income/credit-all']);
        // 2026-12-12 B 方案：兼身份单笔禁双拿冲突日志（后台可查「为什么这单没发」）
        Route::get('conflict/logs', '/conflictLogs')->option(['_alias' => '兼身份收益冲突日志', '_auth' => true, '_form' => 'meishida/profit/conflict/logs']);
        Route::get('conflict/summary', '/conflictSummary')->option(['_alias' => '兼身份收益冲突汇总', '_auth' => true, '_form' => 'meishida/profit/conflict/summary']);
    })->prefix('admin.meishida.Profit');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
