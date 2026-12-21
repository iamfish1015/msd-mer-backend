<?php

use app\common\middleware\AllowOriginMiddleware;
use app\common\middleware\MerchantTokenMiddleware;
use think\facade\Route;

Route::group(function () {

    //AI 工作台
    Route::group('aiagent', function () {
        Route::get('sales_daily_report', [app\controller\merchant\aiagent\AiAgent::class, 'salesDailyReport'])->name('merchantAiSalesDailyReport')->option(['_auth' => false, '_alias' => 'AI 经营日报汇总']);
        Route::post('task_plan', [app\controller\merchant\aiagent\AiAgent::class, 'taskPlan'])->name('merchantAiTaskPlan')->option(['_auth' => false, '_alias' => '解析 AI 任务描述']);
        Route::get('business_tools', [app\controller\merchant\aiagent\AiAgent::class, 'businessTools'])->option(['_auth' => false]);
        Route::post('message/:id/cancel', [app\controller\merchant\aiagent\AiAgent::class, 'cancelChat'])->option(['_auth' => false]);
        //选项
        Route::get('options', [app\controller\merchant\aiagent\AiAgent::class, 'options'])->name('merchantAiAgentOptions')->option([
            '_alias' => 'AI 工作台选项',
        ]);
        Route::get('security_audit', [app\controller\merchant\aiagent\AiAgent::class, 'securityAudit'])->name('merchantAiSecurityAudit')->option(['_alias' => 'AI 安全配置记录', '_form' => 'merchantAiAgentSecuritySettings']);
        Route::get('notification_logs', [app\controller\merchant\aiagent\AiAgent::class, 'notificationLogs'])->name('merchantAiNotificationLogs')->option(['_alias' => 'AI 通知记录', '_form' => 'merchantAiAgentNotificationSettings']);
        Route::post('notification/:id/retry', [app\controller\merchant\aiagent\AiAgent::class, 'retryNotification'])->name('merchantAiNotificationRetry')->option(['_alias' => '重发 AI 通知', '_form' => 'merchantAiAgentNotificationSettingsTest']);
        Route::get('security_settings', [app\controller\merchant\aiagent\AiAgent::class, 'securitySettings'])->name('merchantAiAgentSecuritySettings')->option(['_alias' => 'AI 安全设置']);
        Route::put('security_settings', [app\controller\merchant\aiagent\AiAgent::class, 'saveSecuritySettings'])->name('merchantAiAgentSecuritySettingsSave')->option(['_alias' => '保存 AI 安全设置']);
        Route::get('notification_channels', [app\controller\merchant\aiagent\AiAgent::class, 'notificationChannels'])->name('merchantAiNotificationChannels')->option(['_alias' => '通知渠道列表', '_form' => 'merchantAiAgentNotificationSettings', '_form_val' => []]);
        Route::post('notification_channel', [app\controller\merchant\aiagent\AiAgent::class, 'saveNotificationChannel'])->name('merchantAiNotificationChannelSave')->option(['_alias' => '新增通知渠道', '_form' => 'merchantAiAgentNotificationSettingsSave', '_form_val' => []]);
        Route::put('notification_channel/:id/status', [app\controller\merchant\aiagent\AiAgent::class, 'statusNotificationChannel'])->name('merchantAiNotificationChannelStatus')->option(['_alias' => '通知渠道状态', '_form' => 'merchantAiAgentNotificationSettingsSave', '_form_val' => []]);
        Route::put('notification_channel/:id', [app\controller\merchant\aiagent\AiAgent::class, 'saveNotificationChannel'])->name('merchantAiNotificationChannelUpdate')->option(['_alias' => '编辑通知渠道', '_form' => 'merchantAiAgentNotificationSettingsSave', '_form_val' => []]);
        Route::delete('notification_channel/:id', [app\controller\merchant\aiagent\AiAgent::class, 'deleteNotificationChannel'])->name('merchantAiNotificationChannelDelete')->option(['_alias' => '删除通知渠道', '_form' => 'merchantAiAgentNotificationSettingsSave', '_form_val' => []]);
        Route::post('notification_channel/:id/test', [app\controller\merchant\aiagent\AiAgent::class, 'testNotificationChannel'])->name('merchantAiNotificationChannelTest')->option(['_alias' => '测试通知渠道', '_form' => 'merchantAiAgentNotificationSettingsTest', '_form_val' => []]);
        Route::get('notification_settings', [app\controller\merchant\aiagent\AiAgent::class, 'notificationSettings'])->name('merchantAiAgentNotificationSettings')->option(['_alias' => 'AI 通知渠道']);
        Route::put('notification_settings', [app\controller\merchant\aiagent\AiAgent::class, 'saveNotificationSettings'])->name('merchantAiAgentNotificationSettingsSave')->option(['_alias' => '保存 AI 通知渠道']);
        Route::post('notification_settings/test', [app\controller\merchant\aiagent\AiAgent::class, 'testNotificationSettings'])->name('merchantAiAgentNotificationSettingsTest')->option(['_alias' => '测试 AI 通知渠道']);
        //会话列表
        Route::get('conversations', [app\controller\merchant\aiagent\AiAgent::class, 'conversations'])->name('merchantAiAgentConversations')->option([
            '_alias' => 'AI 会话列表',
        ]);
        //会话消息
        Route::get('messages/:id', [app\controller\merchant\aiagent\AiAgent::class, 'messages'])->name('merchantAiAgentMessages')->option([
            '_alias' => 'AI 会话消息',
        ]);
        //删除会话
        Route::delete('conversation/:id', [app\controller\merchant\aiagent\AiAgent::class, 'deleteConversation'])->name('merchantAiAgentConversationDelete')->option([
            '_alias' => '删除 AI 会话',
        ]);
        //更新会话
        Route::put('conversation/:id', [app\controller\merchant\aiagent\AiAgent::class, 'updateConversation'])->name('merchantAiAgentConversationUpdate')->option([
            '_alias' => '更新 AI 会话',
        ]);
        //回答反馈
        Route::put('message/:id/feedback', [app\controller\merchant\aiagent\AiAgent::class, 'feedback'])->name('merchantAiAgentMessageFeedback')->option([
            '_alias' => 'AI 回答反馈',
        ]);
        Route::post('model_fetch', [app\controller\merchant\aiagent\AiAgent::class, 'fetchModels'])->name('merchantAiAgentModelFetch')->option(['_alias' => '获取可用 AI 模型', '_form' => 'merchantAiAgentModelSave', '_form_val' => []]);
        Route::get('models', [app\controller\merchant\aiagent\AiAgent::class, 'modelList'])->name('merchantAiAgentModelList')->option(['_alias' => '模型配置列表']);
        Route::put('model/:id', [app\controller\merchant\aiagent\AiAgent::class, 'updateModel'])->name('merchantAiAgentModelUpdate')->option(['_alias' => '编辑模型配置']);
        Route::delete('model/:id', [app\controller\merchant\aiagent\AiAgent::class, 'deleteModel'])->name('merchantAiAgentModelDelete')->option(['_alias' => '删除模型配置']);
        //模型配置保存
        Route::post('model', [app\controller\merchant\aiagent\AiAgent::class, 'saveModel'])->name('merchantAiAgentModelSave')->option([
            '_alias' => '模型配置保存',
        ]);
        //MCP 服务列表
        Route::get('mcp_servers', [app\controller\merchant\aiagent\AiAgent::class, 'mcpList'])->name('merchantAiMcpServerList')->option([
            '_alias' => 'MCP 服务列表',
        ]);
        //添加 MCP 服务
        Route::post('mcp_server', [app\controller\merchant\aiagent\AiAgent::class, 'mcpSave'])->name('merchantAiMcpServerSave')->option([
            '_alias' => '添加 MCP 服务',
        ]);
        //MCP 服务详情
        Route::get('mcp_server/:id', [app\controller\merchant\aiagent\AiAgent::class, 'mcpRead'])->name('merchantAiMcpServerRead')->option([
            '_alias' => 'MCP 服务详情',
        ]);
        //编辑 MCP 服务
        Route::put('mcp_server/:id', [app\controller\merchant\aiagent\AiAgent::class, 'mcpUpdate'])->name('merchantAiMcpServerUpdate')->option([
            '_alias' => '编辑 MCP 服务',
        ]);
        //删除 MCP 服务
        Route::delete('mcp_server/:id', [app\controller\merchant\aiagent\AiAgent::class, 'mcpDelete'])->name('merchantAiMcpServerDelete')->option([
            '_alias' => '删除 MCP 服务',
        ]);
        //修改 MCP 服务状态
        Route::put('mcp_server/:id/status', [app\controller\merchant\aiagent\AiAgent::class, 'mcpStatus'])->name('merchantAiMcpServerStatus')->option([
            '_alias' => '修改 MCP 服务状态',
        ]);
        //MCP 服务连通性测试
        Route::post('mcp_server/:id/test', [app\controller\merchant\aiagent\AiAgent::class, 'mcpTest'])->name('merchantAiMcpServerTest')->option([
            '_alias' => 'MCP 服务连通性测试',
        ]);
        //同步 MCP 服务工具
        Route::post('mcp_server/:id/sync', [app\controller\merchant\aiagent\AiAgent::class, 'mcpSync'])->name('merchantAiMcpServerSync')->option([
            '_alias' => '同步 MCP 服务工具',
        ]);
        //MCP 工具策略列表
        Route::get('mcp_server/:id/tool_policies', [app\controller\merchant\aiagent\AiAgent::class, 'mcpToolPolicies'])->name('merchantAiMcpToolPolicies')->option([
            '_alias' => 'MCP 工具策略列表',
        ]);
        //保存 MCP 工具策略
        Route::put('mcp_server/:id/tool_policies', [app\controller\merchant\aiagent\AiAgent::class, 'mcpSaveToolPolicies'])->name('merchantAiMcpToolPoliciesSave')->option([
            '_alias' => '保存 MCP 工具策略',
        ]);
        Route::get('skills', [app\controller\merchant\aiagent\AiAgent::class, 'skillList'])->name('merchantAiSkillList')->option(['_alias' => 'Skill鍒楄〃']);
        Route::post('skill', [app\controller\merchant\aiagent\AiAgent::class, 'skillSave'])->name('merchantAiSkillSave')->option(['_alias' => '鏂板Skill']);
        Route::put('skill/:key', [app\controller\merchant\aiagent\AiAgent::class, 'skillUpdate'])->name('merchantAiSkillUpdate')->option(['_alias' => '缂栬緫Skill']);
        Route::delete('skill/:key', [app\controller\merchant\aiagent\AiAgent::class, 'skillDelete'])->name('merchantAiSkillDelete')->option(['_alias' => '鍒犻櫎Skill']);
        Route::put('skill/:key/status', [app\controller\merchant\aiagent\AiAgent::class, 'skillStatus'])->name('merchantAiSkillStatus')->option(['_alias' => 'Skill鐘舵€']);
        Route::get('task_options', [app\controller\merchant\aiagent\AiAgent::class, 'taskOptions']);
        Route::get('task_updates', [app\controller\merchant\aiagent\AiAgent::class, 'taskUpdates'])->option(['_auth' => false]);
        Route::put('task_run/:id/read', [app\controller\merchant\aiagent\AiAgent::class, 'taskRunReadMark'])->option(['_auth' => false]);
        Route::get('tasks', [app\controller\merchant\aiagent\AiAgent::class, 'taskList']);
        Route::post('task', [app\controller\merchant\aiagent\AiAgent::class, 'taskSave']);
        Route::get('task_runs', [app\controller\merchant\aiagent\AiAgent::class, 'taskRunList']);
        Route::get('task_run/:id', [app\controller\merchant\aiagent\AiAgent::class, 'taskRunRead']);
        Route::get('task/:id/runs', [app\controller\merchant\aiagent\AiAgent::class, 'taskRuns']);
        Route::post('task/:id/run', [app\controller\merchant\aiagent\AiAgent::class, 'taskTrigger']);
        Route::get('task/:id', [app\controller\merchant\aiagent\AiAgent::class, 'taskRead']);
        Route::put('task/:id', [app\controller\merchant\aiagent\AiAgent::class, 'taskUpdate']);
        Route::delete('task/:id', [app\controller\merchant\aiagent\AiAgent::class, 'taskDelete']);
        Route::put('task/:id/status', [app\controller\merchant\aiagent\AiAgent::class, 'taskStatus']);
        //MCP 身份列表
        Route::get('mcp_identity', [app\controller\merchant\aiagent\AiAgent::class, 'mcpIdentityList'])->name('merchantAiMcpIdentityList')->option(['_alias' => 'MCP 身份列表']);
        //新增 MCP 身份
        Route::post('mcp_identity', [app\controller\merchant\aiagent\AiAgent::class, 'mcpIdentitySave'])->name('merchantAiMcpIdentitySave')->option(['_alias' => '新增 MCP 身份']);
        //编辑 MCP 身份
        Route::put('mcp_identity/:id', [app\controller\merchant\aiagent\AiAgent::class, 'mcpIdentityUpdate'])->name('merchantAiMcpIdentityUpdate')->option(['_alias' => '编辑 MCP 身份']);
        //启停 MCP 身份
        Route::put('mcp_identity/:id/status', [app\controller\merchant\aiagent\AiAgent::class, 'mcpIdentityStatus'])->name('merchantAiMcpIdentityStatus')->option(['_alias' => '启停 MCP 身份']);
        //MCP 接入账号选项
        Route::get('mcp_access/options', [app\controller\merchant\aiagent\AiAgent::class, 'mcpAccessOptions'])->name('merchantAiMcpAccessOptions')->option(['_alias' => 'MCP 接入账号选项']);
        //MCP 接入账号列表
        Route::get('mcp_access', [app\controller\merchant\aiagent\AiAgent::class, 'mcpAccessList'])->name('merchantAiMcpAccessList')->option(['_alias' => 'MCP 接入账号列表']);
        //完整连接配置复用轮换密钥的权限节点，防止列表只读角色获得密钥。
        Route::get('mcp_access/:id/connection', [app\controller\merchant\aiagent\AiAgent::class, 'mcpAccessConnection'])->name('merchantAiMcpAccessConnection')->option(['_alias' => '复制 MCP 接入配置', '_form' => 'merchantAiMcpAccessRotate', '_form_val' => []]);
        //创建 MCP 接入账号
        Route::post('mcp_access', [app\controller\merchant\aiagent\AiAgent::class, 'mcpAccessCreate'])->name('merchantAiMcpAccessCreate')->option(['_alias' => '创建 MCP 接入账号']);
        //编辑 MCP 接入账号
        Route::put('mcp_access/:id', [app\controller\merchant\aiagent\AiAgent::class, 'mcpAccessUpdate'])->name('merchantAiMcpAccessUpdate')->option(['_alias' => '编辑 MCP 接入账号']);
        //启停 MCP 接入账号
        Route::put('mcp_access/:id/status', [app\controller\merchant\aiagent\AiAgent::class, 'mcpAccessStatus'])->name('merchantAiMcpAccessStatus')->option(['_alias' => '启停 MCP 接入账号']);
        //轮换 MCP 接入账号密钥
        Route::post('mcp_access/:id/rotate', [app\controller\merchant\aiagent\AiAgent::class, 'mcpAccessRotate'])->name('merchantAiMcpAccessRotate')->option(['_alias' => '轮换 MCP 接入账号密钥']);
        //MCP 网关配置
        Route::get('mcp_gateway/config', [app\controller\merchant\aiagent\AiAgent::class, 'mcpGatewayConfig'])->name('merchantAiMcpGatewayConfig')->option(['_alias' => 'MCP 网关配置']);
        //保存 MCP 网关配置
        Route::put('mcp_gateway/config', [app\controller\merchant\aiagent\AiAgent::class, 'mcpGatewaySave'])->name('merchantAiMcpGatewaySave')->option(['_alias' => '保存 MCP 网关配置']);
        //MCP 调用日志
        Route::get('mcp_call_logs', [app\controller\merchant\aiagent\AiAgent::class, 'mcpCallLogs'])->name('merchantAiMcpCallLogs')->option(['_alias' => 'MCP 调用日志']);
        //MCP 管理日志
        Route::get('mcp_manage_logs', [app\controller\merchant\aiagent\AiAgent::class, 'mcpManageLogs'])->name('merchantAiMcpManageLogs')->option(['_alias' => 'MCP 管理日志']);
        //MCP 管理日志详情
        Route::get('mcp_manage_logs/:id', [app\controller\merchant\aiagent\AiAgent::class, 'mcpManageLogDetail'])->name('merchantAiMcpManageLogDetail')->option(['_alias' => 'MCP 管理日志详情']);

        //提示词模板列表
        Route::get('prompt_templates', [app\controller\merchant\aiagent\AiAgent::class, 'promptTemplateList'])->name('merchantAiPromptTemplateList')->option(['_alias' => '提示词模板列表']);
        //新增提示词模板
        Route::post('prompt_template', [app\controller\merchant\aiagent\AiAgent::class, 'promptTemplateSave'])->name('merchantAiPromptTemplateSave')->option(['_alias' => '新增提示词模板']);
        //提示词模板详情
        Route::get('prompt_template/:id', [app\controller\merchant\aiagent\AiAgent::class, 'promptTemplateRead'])->name('merchantAiPromptTemplateRead')->option(['_alias' => '提示词模板详情']);
        //启停提示词模板
        Route::put('prompt_template/:id/status', [app\controller\merchant\aiagent\AiAgent::class, 'promptTemplateStatus'])->name('merchantAiPromptTemplateStatus')->option(['_alias' => '启停提示词模板']);
        //编辑提示词模板
        Route::put('prompt_template/:id', [app\controller\merchant\aiagent\AiAgent::class, 'promptTemplateUpdate'])->name('merchantAiPromptTemplateUpdate')->option(['_alias' => '编辑提示词模板']);
        //删除提示词模板
        Route::delete('prompt_template/:id', [app\controller\merchant\aiagent\AiAgent::class, 'promptTemplateDelete'])->name('merchantAiPromptTemplateDelete')->option(['_alias' => '删除提示词模板']);
    })->option([
        '_path' => '/aiagent/index',
        '_auth' => false,
    ]);
})->middleware(AllowOriginMiddleware::class)
    ->middleware(MerchantTokenMiddleware::class, true);

// 流式响应由 iterator 持续写出，不进入普通后台操作日志。
Route::group('aiagent', function () {
    Route::post('task_run/:id/continue', [app\controller\merchant\aiagent\AiAgent::class, 'taskRunContinue'])->option(['_auth' => false]);
    Route::post('confirmation/:id', [app\controller\merchant\aiagent\AiAgent::class, 'confirmAction'])->option(['_auth' => false]);
    //AI 对话（流式）
    Route::post('chat_stream', [app\controller\merchant\aiagent\AiAgent::class, 'chatStream'])->name('merchantAiAgentChatStream')->option([
        '_alias' => 'AI 对话',
        '_auth'  => false,
    ]);
})
    ->middleware(AllowOriginMiddleware::class)
    ->middleware(MerchantTokenMiddleware::class, true);

//提示词模板使用上报
Route::group('aiagent', function () {
    Route::post('prompt_template/:id/used', [app\controller\merchant\aiagent\AiAgent::class, 'promptUsed'])->name('merchantAiAgentPromptUsed')->option([
        '_alias' => '提示词模板使用上报',
        '_auth'  => false,
    ]);
})
    ->middleware(AllowOriginMiddleware::class)
    ->middleware(MerchantTokenMiddleware::class, true);
