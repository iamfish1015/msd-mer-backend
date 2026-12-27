<?php
// +----------------------------------------------------------------------
// | 每食达 阶段2 分润路由（平台后台，admin token）· 2026-12-27 fix wave 1（W1-H）旧规则下线
// | 前缀：/sys/meishida/profit
// | 旧「阶段2 分润」（分润规则 / 上级覆盖 / 汇总批次 / 报表 / 角色申请审核 / 角色收益绑定 / 补入账 / 冲突日志）
// |   整模块读、写接口统一 HTTP 410 + code=RULE_RETIRED（admin token + 权限节点校验原样保留）。
// |   新平台角色账号绑定走 /v6/api/profit/role-account/*；分润设置审核走 /v6/api/profit/assign/*。
// +----------------------------------------------------------------------
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/profit', function () {
        Route::get('rules', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->option(['_alias' => '分润规则列表（已下线）', '_auth' => true, '_form' => 'meishida/profit/rules']);
        Route::get('rule/limits', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->option(['_alias' => '分润比例区间配置（已下线）', '_auth' => true, '_form' => 'meishida/profit/rule/limits']);
        Route::post('rule/save', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->option(['_alias' => '保存分润规则（已下线）', '_auth' => true, '_form' => 'meishida/profit/rule/save']);
        Route::post('rule/disable/:ruleId', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->option(['_alias' => '停用分润规则（已下线）', '_auth' => true, '_form' => 'meishida/profit/rule/disable']);
        Route::post('rule/audit', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->option(['_alias' => '审核分润规则（已下线）', '_auth' => true, '_form' => 'meishida/profit/rule/audit']);
        Route::get('override/lst', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->option(['_alias' => '上级自定义比例列表（已下线）', '_auth' => true, '_form' => 'meishida/profit/override/lst']);
        Route::post('override/save', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->option(['_alias' => '保存上级自定义比例（已下线）', '_auth' => true, '_form' => 'meishida/profit/override/save']);
        Route::post('override/delete/:overrideId', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->option(['_alias' => '停用上级自定义比例（已下线）', '_auth' => true, '_form' => 'meishida/profit/override/delete']);
        Route::get('summary', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->option(['_alias' => '商户利润汇总（已下线）', '_auth' => true, '_form' => 'meishida/profit/summary']);
        Route::get('batches', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->option(['_alias' => '分润周结批次（已下线）', '_auth' => true, '_form' => 'meishida/profit/batches']);
        Route::get('batch/:batchId', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->option(['_alias' => '分润批次详情（已下线）', '_auth' => true, '_form' => 'meishida/profit/batch']);
        Route::post('batch/run', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->option(['_alias' => '执行分润周结（已下线）', '_auth' => true, '_form' => 'meishida/profit/batch/run']);
        Route::post('batch/confirm/:batchId', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->option(['_alias' => '确认分润批次（已下线）', '_auth' => true, '_form' => 'meishida/profit/batch/confirm']);
        Route::get('report/summary', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->option(['_alias' => '现行分润报表汇总（已下线）', '_auth' => true, '_form' => 'meishida/profit/report/summary']);
        Route::get('report/breakdown', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->option(['_alias' => '现行分润报表明细（已下线）', '_auth' => true, '_form' => 'meishida/profit/report/breakdown']);
        Route::get('role-applies', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->option(['_alias' => '角色入驻申请（已下线）', '_auth' => true, '_form' => 'meishida/profit/role-applies']);
        Route::post('role-apply/audit', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->option(['_alias' => '角色入驻审核（已下线）', '_auth' => true, '_form' => 'meishida/profit/role-apply/audit']);
        Route::get('bindings', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->option(['_alias' => '角色收益绑定列表（已下线）', '_auth' => true, '_form' => 'meishida/profit/bindings']);
        Route::post('binding/save', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->option(['_alias' => '保存角色收益绑定（已下线）', '_auth' => true, '_form' => 'meishida/profit/binding/save']);
        Route::post('binding/delete/:id', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->option(['_alias' => '删除角色收益绑定（已下线）', '_auth' => true, '_form' => 'meishida/profit/binding/delete']);
        Route::get('incomes', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->option(['_alias' => '角色收益流水（已下线）', '_auth' => true, '_form' => 'meishida/profit/incomes']);
        Route::post('income/credit-all', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->option(['_alias' => '角色收益补入账（已下线）', '_auth' => true, '_form' => 'meishida/profit/income/credit-all']);
        Route::get('conflict/logs', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->option(['_alias' => '兼身份收益冲突日志（已下线）', '_auth' => true, '_form' => 'meishida/profit/conflict/logs']);
        Route::get('conflict/summary', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->option(['_alias' => '兼身份收益冲突汇总（已下线）', '_auth' => true, '_form' => 'meishida/profit/conflict/summary']);
    })->prefix('admin.meishida.Profit');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
