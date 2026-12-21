<?php
// +----------------------------------------------------------------------
// | 每食达 分润 P1 · T2/T3 规则配置 v2 路由（平台后台，admin token）
// | 前缀：/sys/meishida/profit-v2
// | 说明：
// |   1) 与旧路由 meishidaProfit.php 完全隔离（旧规则/旧周结接口保持可用）；
// |   2) 全部为静态路径，无动态参数路由，满足 route-guard「静态优先」；
// |   3) 权限节点：is_menu=0 + route=路由名，挂在 T1 种子的 5 个菜单下（脚本 _tools/profit-p1/t2/t2-01-permission-switch.sql）；
// |   4) 开关 msd_profit_v2_enabled 默认 0：关闭时除 boot 外全部返回「未启用」（控制器内 assertEnabled）。
// +----------------------------------------------------------------------
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/profit-v2', function () {
        // ---------- GET（静态路径，按资源聚合） ----------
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
        // T8：分润明细 / 快照查看（只读；数据由 T4/T5 落库，页面 P1-⑤）
        Route::get('snapshots', '/snapshots')->name('msdProfitV2Snapshots')
            ->option(['_alias' => '分润快照列表', '_auth' => true]);
        Route::get('snapshot/detail', '/snapshotDetail')->name('msdProfitV2SnapshotDetail')
            ->option(['_alias' => '分润快照详情', '_auth' => true]);
        // T10：业务监控（只读；开关关闭也返回 enabled=false，不写库）
        Route::get('health', '/health')->name('msdProfitV2Health')
            ->option(['_alias' => '分润v2健康监控', '_auth' => true, '_form' => 'meishida/profit-v2/health']);
        Route::get('channel-tree', '/channelTree')->name('msdProfitV2ChannelTree')
            ->option(['_alias' => '渠道组织树列表', '_auth' => true]);

        // ---------- POST ----------
        Route::post('role-type/save', '/saveRoleType')->name('msdProfitV2RoleTypeSave')
            ->option(['_alias' => '保存分润角色类型', '_auth' => true]);
        Route::post('role-type/status', '/roleTypeStatus')->name('msdProfitV2RoleTypeStatus')
            ->option(['_alias' => '启用/停用分润角色类型', '_auth' => true]);
        Route::post('rule-set/save', '/saveRuleSet')->name('msdProfitV2RuleSetSave')
            ->option(['_alias' => '保存分润规则集', '_auth' => true]);
        Route::post('rule-set/publish', '/publishRuleSet')->name('msdProfitV2RuleSetPublish')
            ->option(['_alias' => '发布分润规则集', '_auth' => true]);
        Route::post('rule-set/archive', '/archiveRuleSet')->name('msdProfitV2RuleSetArchive')
            ->option(['_alias' => '归档分润规则集', '_auth' => true]);
        Route::post('rule-set/audit', '/auditRuleSet')->name('msdProfitV2RuleSetAudit')
            ->option(['_alias' => '审核分润规则集', '_auth' => true]);
        Route::post('rule/save', '/saveRule')->name('msdProfitV2RuleSave')
            ->option(['_alias' => '保存分润规则', '_auth' => true]);
        Route::post('channel/save', '/saveChannel')->name('msdProfitV2ChannelSave')
            ->option(['_alias' => '保存渠道绑定', '_auth' => true]);
        Route::post('channel/disable', '/disableChannel')->name('msdProfitV2ChannelDisable')
            ->option(['_alias' => '停用渠道绑定', '_auth' => true]);
    })->prefix('admin.meishida.ProfitV2');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
