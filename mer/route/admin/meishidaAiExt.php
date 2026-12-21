<?php
// +----------------------------------------------------------------------
// | 每食达：平台后台「AI 扩展助手（Wave 2）」路由
// | 前缀：/sys/meishida/ai/admin/ext
// | 权限（SQL 12373-12377；挂 base AI 组 12367 下；role21 授；role22 无；超管绕过；无侧栏菜单）：
// |   GET  status          仅登录（_auth=false，无 _form）：各角色可查；服务层按角色/开关/节点返回 can_use；
// |   POST review-assist   _form=meishida/ai-admin/ext/review  （12373）
// |   POST profit-assist   _form=meishida/ai-admin/ext/profit  （12374）
// |   POST import-assist   _form=meishida/ai-admin/ext/import  （12375）
// |   POST diag-assist     _form=meishida/ai-admin/ext/diag    （12376）
// |   POST help            _form=meishida/ai-admin/ext/help    （12377）
// |   POST feedback        _form=meishida/ai-admin/ext/help    （12377；服务内再按 trace 所属任务节点二次校验）
// | 加载：route/admin.php 自动 scandir include 本目录，无需注册。
// | 说明：不新增侧栏菜单（is_menu=0）；入口由前端按 status 的 tasks.*.can_use 显示。
// |       只读/建议/草稿：不自动审核/提现/改价/补单/发通知/写归属/改规则/执行导入。
// +----------------------------------------------------------------------
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/ai/admin/ext', function () {
        // 状态：登录即可查（入口显隐/灰度判断）；不调模型、不写库
        Route::get('status', '/status')->name('meishidaAiExtStatus')->option([
            '_alias' => '后台 AI 扩展助手状态', '_auth' => false,
        ]);
        // 审核扩展（售后/提现/买家认证/推广员）：只读建议/依据/风险/话术/驳回模板
        Route::post('review-assist', '/reviewAssist')->name('meishidaAiExtReview')->option([
            '_alias' => '后台 AI 扩展·审核助手（只读建议/草稿）', '_auth' => true,
            '_form' => 'meishida/ai-admin/ext/review',
        ]);
        // 分润规则/规则集：确定性校验 + 试算 + AI 解释
        Route::post('profit-assist', '/profitAssist')->name('meishidaAiExtProfit')->option([
            '_alias' => '后台 AI 扩展·分润规则/规则集校验与试算', '_auth' => true,
            '_form' => 'meishida/ai-admin/ext/profit',
        ]);
        // 商品批量导入失败行纠错（只读；不写商品/不执行导入）
        Route::post('import-assist', '/importAssist')->name('meishidaAiExtImport')->option([
            '_alias' => '后台 AI 扩展·商品批量导入纠错', '_auth' => true,
            '_form' => 'meishida/ai-admin/ext/import',
        ]);
        // 支付/对账/分润异常只读诊断
        Route::post('diag-assist', '/diagAssist')->name('meishidaAiExtDiag')->option([
            '_alias' => '后台 AI 扩展·支付/对账/分润异常诊断', '_auth' => true,
            '_form' => 'meishida/ai-admin/ext/diag',
        ]);
        // 页面帮助/全局运营助手问答
        Route::post('help', '/help')->name('meishidaAiExtHelp')->option([
            '_alias' => '后台 AI 扩展·页面帮助/全局助手', '_auth' => true,
            '_form' => 'meishida/ai-admin/ext/help',
        ]);
        // 采纳/反馈回填（仅写 AI 审计表；不写业务表）
        Route::post('feedback', '/feedback')->name('meishidaAiExtFeedback')->option([
            '_alias' => '后台 AI 扩展助手采纳反馈', '_auth' => true,
            '_form' => 'meishida/ai-admin/ext/help',
        ]);
    })->prefix('admin.meishida.AiExtController');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
