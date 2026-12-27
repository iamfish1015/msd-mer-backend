<?php
// +----------------------------------------------------------------------
// | 每食达 分润 P1 · T2/T3 规则配置 v2 路由（平台后台，admin token）· 2026-12-27 fix wave 1（W1-H）
// | 前缀：/sys/meishida/profit-v2
// | 2026-12-27：旧 v2 规则配置全部写接口（角色类型/规则集/规则/渠道）→ HTTP 410 + code=RULE_RETIRED；
// |   GET 只读接口保留（旧后台保留菜单「分润快照查询」= snapshots / snapshot/detail，历史只读；
// |   开关 msd_profit_v2_enabled 默认 0，读接口控制器内自带 assertEnabled）。
// |   旧后台「分润 / 规则集 / 角色类型 / 渠道树 / 规则变更审核」菜单已隐藏（is_show=0）。
// +----------------------------------------------------------------------
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/profit-v2', function () {
        // ---------- GET（静态路径，按资源聚合；历史只读，保留） ----------
        Route::get('boot', '/boot')->name('msdProfitV2Boot')
            ->option(['_alias' => '分润v2开关与身份', '_auth' => true]);
        Route::get('role-types', '/roleTypes')->name('msdProfitV2RoleTypes')
            ->option(['_alias' => '分润角色类型列表', '_auth' => true]);
        Route::get('rule-sets', '/ruleSets')->name('msdProfitV2RuleSets')
            ->option(['_alias' => '分润规则集列表', '_auth' => true]);
        Route::get('rule-set/detail', '/ruleSetDetail')->name('msdProfitV2RuleSetDetail')
            ->option(['_alias' => '分润规则集详情', '_auth' => true]);
        Route::get('rules', '/rules')->name('msdProfitV2Rules')
            ->option(['_alias' => '分润规则列表', '_auth' => true]);
        Route::get('rule-changes', '/ruleChanges')->name('msdProfitV2RuleChanges')
            ->option(['_alias' => '分润规则变更审计', '_auth' => true]);
        // T8：分润明细 / 快照查看（只读；数据由 T4/T5 落库，页面 P1-⑤；旧后台「分润快照查询」保留）
        Route::get('snapshots', '/snapshots')->name('msdProfitV2Snapshots')
            ->option(['_alias' => '分润快照列表', '_auth' => true]);
        Route::get('snapshot/detail', '/snapshotDetail')->name('msdProfitV2SnapshotDetail')
            ->option(['_alias' => '分润快照详情', '_auth' => true]);
        // T10：业务监控（只读；开关关闭也返回 enabled=false，不写库）
        Route::get('health', '/health')->name('msdProfitV2Health')
            ->option(['_alias' => '分润v2健康监控', '_auth' => true, '_form' => 'meishida/profit-v2/health']);
        Route::get('channel-tree', '/channelTree')->name('msdProfitV2ChannelTree')
            ->option(['_alias' => '渠道组织树列表', '_auth' => true]);

        // ---------- POST：旧 v2 规则写接口全部下线（410 RULE_RETIRED） ----------
        Route::post('role-type/save', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->name('msdProfitV2RoleTypeSave')
            ->option(['_alias' => '保存分润角色类型（已下线）', '_auth' => true]);
        Route::post('role-type/status', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->name('msdProfitV2RoleTypeStatus')
            ->option(['_alias' => '启用/停用分润角色类型（已下线）', '_auth' => true]);
        Route::post('rule-set/save', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->name('msdProfitV2RuleSetSave')
            ->option(['_alias' => '保存分润规则集（已下线）', '_auth' => true]);
        Route::post('rule-set/publish', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->name('msdProfitV2RuleSetPublish')
            ->option(['_alias' => '发布分润规则集（已下线）', '_auth' => true]);
        Route::post('rule-set/archive', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->name('msdProfitV2RuleSetArchive')
            ->option(['_alias' => '归档分润规则集（已下线）', '_auth' => true]);
        Route::post('rule-set/audit', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->name('msdProfitV2RuleSetAudit')
            ->option(['_alias' => '审核分润规则集（已下线）', '_auth' => true]);
        Route::post('rule/save', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->name('msdProfitV2RuleSave')
            ->option(['_alias' => '保存分润规则（已下线）', '_auth' => true]);
        Route::post('channel/save', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->name('msdProfitV2ChannelSave')
            ->option(['_alias' => '保存渠道绑定（已下线）', '_auth' => true]);
        Route::post('channel/disable', function () { return \app\common\services\v6\V6RuleRetired::resp('platform'); })->name('msdProfitV2ChannelDisable')
            ->option(['_alias' => '停用渠道绑定（已下线）', '_auth' => true]);
    })->prefix('admin.meishida.ProfitV2');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
