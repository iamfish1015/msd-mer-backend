<?php

namespace app\controller\merchant\aiagent;

use app\common\repositories\aiagent\AiAgentChatRepository;
use app\common\repositories\aiagent\AiAgentModelRepository;
use app\common\repositories\aiagent\AiAgentSkillRepository;
use app\common\repositories\aiagent\AiAgentTaskRepository;
use app\common\repositories\aiagent\AiAgentWorkbenchRepository;
use app\common\repositories\aiagent\AiAgentSettingsRepository;
use app\common\repositories\aiagent\AiMcpAccessRepository;
use app\common\repositories\aiagent\AiMcpServerRepository;
use crmeb\basic\BaseController;
use crmeb\services\ai\SseResponse;
use think\App;
use Throwable;
use app\common\repositories\aiagent\AiBusinessToolRepository;

/** 商户 AI 工作台。会话始终按商户管理员及商户双重隔离；业务逻辑在 repositories/aiagent 层。 */
class AiAgent extends BaseController
{
    protected int $merchantId = 0;
    protected int $merchantAdminId = 0;

    protected AiAgentWorkbenchRepository $workbenchRepository;
    protected AiAgentModelRepository $modelRepository;
    protected AiAgentChatRepository $chatRepository;
    protected AiAgentTaskRepository $taskRepository;
    protected AiAgentSkillRepository $skillRepository;
    protected AiMcpServerRepository $serverRepository;
    protected AiMcpAccessRepository $accessRepository;
    protected AiAgentSettingsRepository $settingsRepository;

    public function __construct(App $app)
    {
        parent::__construct($app);
        $this->merchantId = (int)$this->request->merId();
        $this->merchantAdminId = (int)$this->request->merAdminId();
        $this->workbenchRepository = app()->make(AiAgentWorkbenchRepository::class);
        $this->modelRepository = app()->make(AiAgentModelRepository::class);
        $this->chatRepository = app()->make(AiAgentChatRepository::class);
        $this->taskRepository = app()->make(AiAgentTaskRepository::class);
        $this->skillRepository = app()->make(AiAgentSkillRepository::class);
        $this->serverRepository = app()->make(AiMcpServerRepository::class);
        $this->accessRepository = app()->make(AiMcpAccessRepository::class);
        $this->settingsRepository = app()->make(AiAgentSettingsRepository::class);
    }

    public function salesDailyReport()
    {
        try {
            $date = trim((string)$this->request->param('date', ''));
            $tools = app()->make(AiBusinessToolRepository::class);
            $definition = $tools->definition('sales_daily_report');
            foreach ($definition['permissions'] as $permission) if (!$tools->allowed($permission, ['date' => $date], $this->merchantId, $this->merchantAdminId)) throw new \RuntimeException('无权查询支付或售后统计');
            return app('json')->success(app()->make(\app\common\repositories\store\order\StoreOrderRepository::class)->salesDailyReport($this->merchantId, $date));
        } catch (Throwable $e) { return app('json')->fail($e->getMessage()); }
    }

    public function taskPlan()
    {
        if (!$this->workbenchRepository->isEnabled($this->merchantId, 'task')) return app('json')->fail('AI 自动化任务已关闭');
        try {
            return app('json')->success($this->taskRepository->previewPlan($this->merchantId, $this->merchantAdminId, (array)$this->request->post()));
        } catch (Throwable $e) { return app('json')->fail($e->getMessage()); }
    }

    /** 工作台选项：模型、提示词、能力诊断。 */
    public function options()
    {
        return app('json')->success($this->workbenchRepository->options($this->merchantId, $this->request->param('scene', '') === 'chat', $this->merchantAdminId));
    }

    public function securitySettings()
    {
        return app('json')->success($this->settingsRepository->security($this->merchantId));
    }

    public function saveSecuritySettings()
    {
        try {
            return app('json')->success('保存成功', $this->settingsRepository->saveSecurity($this->merchantId, (array)$this->request->post(), $this->merchantAdminId));
        } catch (Throwable $e) {
            return app('json')->fail($e->getMessage());
        }
    }

    public function securityAudit()
    {
        [$page, $limit] = $this->getPage();
        return app('json')->success($this->settingsRepository->securityAudit($this->merchantId, $page, $limit));
    }

    public function notificationLogs()
    {
        [$page, $limit] = $this->getPage();
        return app('json')->success(app()->make(\app\common\repositories\aiagent\AiAgentNotificationRepository::class)->listing($this->merchantId, $this->merchantAdminId, $page, $limit, (int)$this->request->param('run_id/d', 0)));
    }

    public function retryNotification(int $id)
    {
        try {
            app()->make(\app\common\repositories\aiagent\AiAgentNotificationRepository::class)->retry($id, $this->merchantId, $this->merchantAdminId);
            return app('json')->success('已加入重发队列');
        } catch (Throwable $e) { return app('json')->fail($e->getMessage()); }
    }

    public function notificationChannels()
    {
        return app('json')->success($this->settingsRepository->notificationChannels($this->merchantId));
    }

    public function saveNotificationChannel(int $id = 0)
    {
        try { return app('json')->success($this->settingsRepository->saveChannel($this->merchantId, $id, (array)$this->request->post())); }
        catch (Throwable $e) { return app('json')->fail($e->getMessage()); }
    }

    public function statusNotificationChannel(int $id)
    {
        try { $this->settingsRepository->statusChannel($this->merchantId, $id, (int)$this->request->param('status/d', 0)); return app('json')->success('状态已更新'); }
        catch (Throwable $e) { return app('json')->fail($e->getMessage()); }
    }

    public function deleteNotificationChannel(int $id)
    {
        try { $this->settingsRepository->deleteChannel($this->merchantId, $id); return app('json')->success('删除成功'); }
        catch (Throwable $e) { return app('json')->fail($e->getMessage()); }
    }

    public function testNotificationChannel(int $id)
    {
        try { return app('json')->success($this->settingsRepository->testChannel($this->merchantId, $id, (string)$this->request->post('recipient/s', ''))); }
        catch (Throwable $e) { return app('json')->fail($e->getMessage()); }
    }

    public function notificationSettings()
    {
        return app('json')->success($this->settingsRepository->notification($this->merchantId));
    }

    public function saveNotificationSettings()
    {
        try {
            return app('json')->success('保存成功', $this->settingsRepository->saveNotification($this->merchantId, (array)$this->request->post()));
        } catch (Throwable $e) {
            return app('json')->fail($e->getMessage());
        }
    }

    public function testNotificationSettings()
    {
        try {
            return app('json')->success($this->settingsRepository->testNotification($this->merchantId, (string)$this->request->post('channel/s', 'webhook'), (string)$this->request->post('recipient/s', '')));
        } catch (Throwable $e) {
            return app('json')->fail($e->getMessage());
        }
    }

    /** 保存商户自建模型配置。 */
    public function modelList()
    {
        return app('json')->success($this->modelRepository->list($this->merchantId));
    }

    public function fetchModels()
    {
        try {
            return app('json')->success($this->modelRepository->fetchModels($this->merchantId, (array)$this->request->post()));
        } catch (Throwable $e) {
            return app('json')->fail($e->getMessage());
        }
    }

    public function saveModel()
    {
        try {
            $id = $this->modelRepository->save($this->merchantId, (array)$this->request->post());
            return app('json')->success(['id' => $id]);
        } catch (Throwable $e) {
            return app('json')->fail($e->getMessage());
        }
    }

    public function updateModel(int $id)
    {
        try {
            $this->modelRepository->update($id, $this->merchantId, (array)$this->request->post());
            return app('json')->success('保存成功');
        } catch (Throwable $e) {
            return app('json')->fail($e->getMessage());
        }
    }

    public function deleteModel(int $id)
    {
        try {
            $this->modelRepository->delete($id, $this->merchantId);
            return app('json')->success('删除成功');
        } catch (Throwable $e) {
            return app('json')->fail($e->getMessage());
        }
    }

    /** MCP 服务列表（密钥不回显）。 */
    public function mcpList()
    {
        if (!$this->workbenchRepository->isEnabled($this->merchantId, 'mcp')) return app('json')->fail('MCP 服务已在 AI 安全设置中关闭');
        $rows = $this->serverRepository->list($this->merchantId);
        foreach ($rows as &$row) { $row['api_key'] = ''; }
        return app('json')->success($rows);
    }

    /** MCP 服务详情（密钥掩码处理）。 */
    public function mcpRead(int $id)
    {
        if (!$this->workbenchRepository->isEnabled($this->merchantId, 'mcp')) return app('json')->fail('MCP 服务已在 AI 安全设置中关闭');
        $row = $this->serverRepository->server($id, $this->merchantId);
        $row['api_key'] = empty($row['api_key']) ? '' : '__KEEP__';
        $row['headers'] = json_decode((string)$row['headers'], true) ?: [];
        return app('json')->success($row);
    }

    /** 新增 MCP 服务。 */
    public function mcpSave()
    {
        return $this->saveMcp(0);
    }

    /** 编辑 MCP 服务。 */
    public function mcpUpdate(int $id)
    {
        return $this->saveMcp($id);
    }

    private function saveMcp(int $id)
    {
        if (!$this->workbenchRepository->isEnabled($this->merchantId, 'mcp')) return app('json')->fail('MCP 服务已在 AI 安全设置中关闭');
        try {
            $savedId = $this->serverRepository->saveFromConfig($this->merchantId, $id, (string)$this->request->param('config', ''));
            return app('json')->success(['id' => $savedId]);
        } catch (Throwable $e) {
            return app('json')->fail($e->getMessage());
        }
    }

    /** 删除 MCP 服务。 */
    public function mcpDelete(int $id)
    {
        if (!$this->workbenchRepository->isEnabled($this->merchantId, 'mcp')) return app('json')->fail('MCP 服务已在 AI 安全设置中关闭');
        try {
            $this->serverRepository->delete($id, $this->merchantId);
            return app('json')->success('删除成功');
        } catch (Throwable $e) {
            return app('json')->fail($e->getMessage());
        }
    }

    /** 启停 MCP 服务。 */
    public function mcpStatus(int $id)
    {
        if (!$this->workbenchRepository->isEnabled($this->merchantId, 'mcp')) return app('json')->fail('MCP 服务已在 AI 安全设置中关闭');
        try {
            $status = (int)$this->request->param('status/d', 0) === 1 ? 1 : 0;
            $this->serverRepository->status($id, $this->merchantId, $status);
            return app('json')->success('状态已更新');
        } catch (Throwable $e) {
            return app('json')->fail($e->getMessage());
        }
    }

    /** MCP 服务连通性测试。 */
    public function mcpTest(int $id)
    {
        if (!$this->workbenchRepository->isEnabled($this->merchantId, 'mcp')) return app('json')->fail('MCP 服务已在 AI 安全设置中关闭');
        return app('json')->success($this->serverRepository->test($id, $this->merchantId));
    }

    /** 同步 MCP 服务工具。 */
    public function mcpSync(int $id)
    {
        if (!$this->workbenchRepository->isEnabled($this->merchantId, 'mcp')) return app('json')->fail('MCP 服务已在 AI 安全设置中关闭');
        try {
            return app('json')->success($this->serverRepository->sync($id, $this->merchantId));
        } catch (Throwable $e) {
            return app('json')->fail($e->getMessage());
        }
    }

    /** 服务的逐工具策略。 */
    public function mcpToolPolicies(int $id)
    {
        if (!$this->workbenchRepository->isEnabled($this->merchantId, 'mcp')) return app('json')->fail('MCP 服务已在 AI 安全设置中关闭');
        return app('json')->success($this->serverRepository->toolPolicies($id, $this->merchantId));
    }

    /** 保存逐工具策略。 */
    public function mcpSaveToolPolicies(int $id)
    {
        if (!$this->workbenchRepository->isEnabled($this->merchantId, 'mcp')) return app('json')->fail('MCP 服务已在 AI 安全设置中关闭');
        $this->serverRepository->saveToolPolicies($id, $this->merchantId, (array)$this->request->param('policies', []));
        return app('json')->success('保存成功');
    }

    // ==================== MCP 对外服务：网关配置 / 接入账号 / 身份 ====================

    /** 网关配置。 */
    public function mcpGatewayConfig()
    {
        $state = $this->accessRepository->gatewayState($this->merchantId);
        $state['security_enabled'] = $this->workbenchRepository->isEnabled($this->merchantId, 'mcp');
        return app('json')->success($state);
    }

    /** 保存网关总开关。 */
    public function mcpGatewaySave()
    {
        if (!$this->workbenchRepository->isEnabled($this->merchantId, 'mcp')) return app('json')->fail('MCP 服务已在 AI 安全设置中关闭');
        try {
            $enabled = (int)$this->request->param('mcp_enabled/d', 0) === 1 ? 1 : 0;
            return app('json')->success('保存成功', $this->accessRepository->saveGateway($this->merchantId, $this->merchantAdminId, $enabled));
        } catch (Throwable $e) {
            return app('json')->fail($e->getMessage());
        }
    }

    /** MCP 身份列表。 */
    public function mcpIdentityList()
    {
        if (!$this->workbenchRepository->isEnabled($this->merchantId, 'mcp')) return app('json')->fail('MCP 服务已在 AI 安全设置中关闭');
        return app('json')->success($this->accessRepository->identityList($this->merchantId));
    }

    /** 新增 MCP 身份。 */
    public function mcpIdentitySave()
    {
        if (!$this->workbenchRepository->isEnabled($this->merchantId, 'mcp')) return app('json')->fail('MCP 服务已在 AI 安全设置中关闭');
        try {
            $name = trim((string)$this->request->param('name', ''));
            $remark = mb_substr(trim((string)$this->request->param('remark', '')), 0, 500);
            if ($name === '' || mb_strlen($name) > 100) return app('json')->fail('身份名称请输入 1 到 100 个字符');
            $tools = $this->accessRepository->normalizeTools($this->merchantId, $this->merchantAdminId, (array)$this->request->param('tools', []));
            return app('json')->success(['id' => $this->accessRepository->createIdentity($this->merchantId, $this->merchantAdminId, $name, $remark, $tools)]);
        } catch (Throwable $e) {
            return app('json')->fail($e->getMessage());
        }
    }

    /** 编辑 MCP 身份。 */
    public function mcpIdentityUpdate(int $id)
    {
        if (!$this->workbenchRepository->isEnabled($this->merchantId, 'mcp')) return app('json')->fail('MCP 服务已在 AI 安全设置中关闭');
        try {
            $name = trim((string)$this->request->param('name', ''));
            $remark = mb_substr(trim((string)$this->request->param('remark', '')), 0, 500);
            if ($name === '' || mb_strlen($name) > 100) return app('json')->fail('身份名称请输入 1 到 100 个字符');
            $tools = $this->accessRepository->normalizeTools($this->merchantId, $this->merchantAdminId, (array)$this->request->param('tools', []));
            $this->accessRepository->updateIdentity($this->merchantId, $this->merchantAdminId, $id, $name, $remark, $tools);
            return app('json')->success('保存成功');
        } catch (Throwable $e) {
            return app('json')->fail($e->getMessage());
        }
    }

    /** 启停 MCP 身份。 */
    public function mcpIdentityStatus(int $id)
    {
        if (!$this->workbenchRepository->isEnabled($this->merchantId, 'mcp')) return app('json')->fail('MCP 服务已在 AI 安全设置中关闭');
        try {
            $status = (int)$this->request->param('status/d', 0) === 1 ? 1 : 0;
            $this->accessRepository->identityStatus($this->merchantId, $this->merchantAdminId, $id, $status);
            return app('json')->success('状态已更新');
        } catch (Throwable $e) {
            return app('json')->fail($e->getMessage());
        }
    }

    /** 可绑定身份与可授权工具目录。 */
    public function mcpAccessOptions()
    {
        if (!$this->workbenchRepository->isEnabled($this->merchantId, 'mcp')) return app('json')->fail('MCP 服务已在 AI 安全设置中关闭');
        return app('json')->success($this->accessRepository->accessOptions($this->merchantId, $this->merchantAdminId));
    }

    /** 接入账号分页列表。 */
    public function mcpAccessList()
    {
        if (!$this->workbenchRepository->isEnabled($this->merchantId, 'mcp')) return app('json')->fail('MCP 服务已在 AI 安全设置中关闭');
        [$page, $limit] = $this->getPage();
        return app('json')->success($this->accessRepository->accountList($this->merchantId, trim((string)$this->request->param('keyword', '')), $this->request->param('status', ''), $page, $limit));
    }

    /** MCP 接入说明及完整配置，仅当前店铺有权管理的账号可读取。 */
    public function mcpAccessConnection(int $id)
    {
        try {
            return app('json')->success($this->accessRepository->connectionConfig($this->merchantId, $this->merchantAdminId, $id))->header(['Cache-Control' => 'no-store']);
        } catch (Throwable $e) { return app('json')->fail($e->getMessage()); }
    }

    /** 创建接入账号：默认停用，连接配置通过独立接口读取。 */
    public function mcpAccessCreate()
    {
        if (!$this->workbenchRepository->isEnabled($this->merchantId, 'mcp')) return app('json')->fail('MCP 服务已在 AI 安全设置中关闭');
        try {
            $name = trim((string)$this->request->param('name', ''));
            if ($name === '' || mb_strlen($name) > 100 || preg_match('/[\x00-\x1f\x7f]/u', $name)) return app('json')->fail('账号名称请输入 1 到 100 个字符，不能包含控制字符');
            return app('json')->success('账号已创建，请复制接入配置', $this->accessRepository->createAccount($this->merchantId, $this->merchantAdminId, $name, (int)$this->request->param('identity_id/d', 0)));
        } catch (Throwable $e) {
            return app('json')->fail($e->getMessage());
        }
    }

    /** 编辑接入账号。 */
    public function mcpAccessUpdate(int $id)
    {
        if (!$this->workbenchRepository->isEnabled($this->merchantId, 'mcp')) return app('json')->fail('MCP 服务已在 AI 安全设置中关闭');
        try {
            $data = $this->request->params([['name', ''], ['identity_id', 0], ['rate_limit', 0], ['concurrency_limit', 0], ['version', 0]]);
            return app('json')->success('账号已更新', $this->accessRepository->updateAccount($this->merchantId, $this->merchantAdminId, $id, $data));
        } catch (Throwable $e) {
            return app('json')->fail($e->getMessage());
        }
    }

    /** 启停接入账号。 */
    public function mcpAccessStatus(int $id)
    {
        if (!$this->workbenchRepository->isEnabled($this->merchantId, 'mcp')) return app('json')->fail('MCP 服务已在 AI 安全设置中关闭');
        try {
            $status = (int)$this->request->param('status/d', 0) === 1 ? 1 : 0;
            return app('json')->success('账号状态已更新', $this->accessRepository->accountStatus($this->merchantId, $this->merchantAdminId, $id, $status, (int)$this->request->param('version/d', 0)));
        } catch (Throwable $e) {
            return app('json')->fail($e->getMessage());
        }
    }

    /** 轮换接入账号密钥。 */
    public function mcpAccessRotate(int $id)
    {
        if (!$this->workbenchRepository->isEnabled($this->merchantId, 'mcp')) return app('json')->fail('MCP 服务已在 AI 安全设置中关闭');
        try {
            return app('json')->success('密钥已轮换，请更新客户端配置', $this->accessRepository->rotateKey($this->merchantId, $this->merchantAdminId, $id, (int)$this->request->param('version/d', 0)));
        } catch (Throwable $e) {
            return app('json')->fail($e->getMessage());
        }
    }

    /** 调用审计分页：网关上线前保持为空。 */
    public function mcpCallLogs()
    {
        [$page, $limit] = $this->getPage();
        $filters = ['account_id' => (int)$this->request->param('account_id/d', 0), 'source' => trim((string)$this->request->param('source', '')), 'status' => trim((string)$this->request->param('status', ''))];
        return app('json')->success($this->accessRepository->callLogs($this->merchantId, $filters, $page, $limit));
    }

    /** 管理动作审计分页。 */
    public function mcpManageLogs()
    {
        [$page, $limit] = $this->getPage();
        $filters = ['account_id' => (int)$this->request->param('account_id/d', 0), 'action' => trim((string)$this->request->param('action', '')), 'status' => trim((string)$this->request->param('status', ''))];
        return app('json')->success($this->accessRepository->manageLogs($this->merchantId, $filters, $page, $limit));
    }

    /** 管理动作审计详情。 */
    public function mcpManageLogDetail(int $id)
    {
        try {
            return app('json')->success($this->accessRepository->manageLogDetail($this->merchantId, $id));
        } catch (Throwable $e) {
            return app('json')->fail($e->getMessage());
        }
    }

    // ==================== Skill ====================

    /** Skill 列表。 */
    public function skillList()
    {
        return app('json')->success($this->skillRepository->list($this->merchantId));
    }

    /** 新增 Skill。 */
    public function skillSave()
    {
        return $this->saveSkill('');
    }

    /** 编辑 Skill。 */
    public function skillUpdate(string $key)
    {
        return $this->saveSkill($key);
    }

    private function saveSkill(string $oldKey)
    {
        try {
            $this->skillRepository->save($this->merchantId, (array)$this->request->param(), $oldKey);
            return app('json')->success(true);
        } catch (Throwable $e) {
            return app('json')->fail($e->getMessage());
        }
    }

    /** 删除 Skill。 */
    public function skillDelete(string $key)
    {
        try {
            $this->skillRepository->delete($this->merchantId, $key);
            return app('json')->success('删除成功');
        } catch (Throwable $e) {
            return app('json')->fail($e->getMessage());
        }
    }

    /** 启停 Skill。 */
    public function skillStatus(string $key)
    {
        try {
            $status = (int)$this->request->param('status/d', 0) === 1 ? 1 : 0;
            $this->skillRepository->status($this->merchantId, $key, $status);
            return app('json')->success('状态已更新');
        } catch (Throwable $e) {
            return app('json')->fail($e->getMessage());
        }
    }

    // ==================== 自动化任务 ====================

    /** 任务选项：可选模型、MCP 服务、Skill 与工具目录。 */
    public function taskOptions()
    {
        if (!$this->workbenchRepository->isEnabled($this->merchantId, 'task')) return app('json')->fail('AI 自动化任务已在安全设置中关闭');
        $taskModels = $this->modelRepository->taskModels($this->merchantId);
        array_unshift($taskModels, ['id' => 0, 'name' => '系统默认（优先使用业务模型）', 'model' => '系统默认', 'virtual' => true]);
        return app('json')->success([
            'models' => $taskModels,
            'mcp_servers' => [],
            'notification_channels' => array_map(static function ($row) { return array_intersect_key($row, array_flip(['id', 'value', 'name', 'type', 'status', 'legacy_key'])); }, $this->settingsRepository->notificationChannels($this->merchantId)),
            'skills' => $this->skillRepository->listEnabled($this->merchantId),
            'diagnostics' => $this->taskRepository->diagnostics(),
            'tools' => array_map(static function ($tool) { $tool['tool_name'] = $tool['name']; return $tool; }, app()->make(\app\common\repositories\aiagent\AiBusinessToolRepository::class)->catalog($this->merchantId, $this->merchantAdminId)),
        ]);
    }

    /** 任务列表。 */
    public function taskList()
    {
        return app('json')->success($this->taskRepository->list($this->merchantId, $this->merchantAdminId));
    }

    /** 任务详情。 */
    public function taskRead(int $id)
    {
        return app('json')->success($this->taskRepository->task($id, $this->merchantId, $this->merchantAdminId));
    }

    /** 新增任务。 */
    public function taskSave()
    {
        return $this->saveTask(0);
    }

    /** 编辑任务。 */
    public function taskUpdate(int $id)
    {
        return $this->saveTask($id);
    }

    private function saveTask(int $id)
    {
        if (!$this->workbenchRepository->isEnabled($this->merchantId, 'task')) return app('json')->fail('AI 自动化任务已在安全设置中关闭');
        try {
            $taskId = $this->taskRepository->save($this->merchantId, $this->merchantAdminId, $id, (array)$this->request->post());
            return app('json')->success(['id' => $taskId]);
        } catch (Throwable $e) {
            return app('json')->fail($e->getMessage());
        }
    }

    /** 删除任务。 */
    public function taskDelete(int $id)
    {
        try {
            $this->taskRepository->delete($id, $this->merchantId, $this->merchantAdminId);
            return app('json')->success('删除成功');
        } catch (Throwable $e) {
            return app('json')->fail($e->getMessage());
        }
    }

    /** 启停任务。 */
    public function taskStatus(int $id)
    {
        if (!$this->workbenchRepository->isEnabled($this->merchantId, 'task')) return app('json')->fail('AI 自动化任务已在安全设置中关闭');
        try {
            $status = (int)$this->request->param('status/d', 0) === 1 ? 1 : 0;
            $this->taskRepository->status($id, $this->merchantId, $this->merchantAdminId, $status);
            return app('json')->success(true);
        } catch (Throwable $e) {
            return app('json')->fail($e->getMessage());
        }
    }

    /** 手动触发任务。 */
    public function taskTrigger(int $id)
    {
        if (!$this->workbenchRepository->isEnabled($this->merchantId, 'task')) return app('json')->fail('AI 自动化任务已在安全设置中关闭');
        try {
            return app('json')->success(['run_id' => $this->taskRepository->trigger($id, $this->merchantId, $this->merchantAdminId)]);
        } catch (Throwable $e) {
            return app('json')->fail($e->getMessage());
        }
    }

    /** 轻量站内更新，仅包含当前商户管理员的任务结果版本和未读数。 */
    public function taskUpdates()
    {
        return app('json')->success($this->taskRepository->updates($this->merchantId, $this->merchantAdminId));
    }

    public function taskRunReadMark(int $id)
    {
        $this->taskRepository->markRead($id, $this->merchantId, $this->merchantAdminId);
        return app('json')->success(true);
    }

    /** 在所属任务结果会话继续对话；执行时再次检查当前权限。 */
    public function taskRunContinue(int $id)
    {
        try {
            $run = $this->taskRepository->runRead($id, $this->merchantId, $this->merchantAdminId);
            $task = $this->taskRepository->task((int)$run['task_id'], $this->merchantId, $this->merchantAdminId);
            $message = trim((string)$this->request->param('message', ''));
            if (!$task || !(int)$task['status'] || ! $this->workbenchRepository->isEnabled($this->merchantId, 'task')) throw new \RuntimeException('任务已停用或不可用');
            if ($message === '' || mb_strlen($message) > 10000) throw new \RuntimeException('补充信息不能为空且不能超过10000字');
            if (!\app\common\model\aiagent\AiAgentTaskRun::getDB()->where('id', $id)->whereIn('status', ['success', 'completed', 'waiting_input'])->whereNotNull('dispatch_key')->update(['status' => 'running', 'update_time' => time()])) throw new \RuntimeException('当前结果无法继续对话或已被处理');
            $task['is_followup'] = true;
            $repository = $this->taskRepository;
            return SseResponse::from(function () use ($repository, $run, $task, $message) {
                try { yield from $repository->streamRun($run, $task, $message); }
                catch (Throwable $e) { $repository->finish((int)$run['id'], 'failed', '', mb_substr($e->getMessage(), 0, 500)); yield ['event' => 'error', 'msg' => $e->getMessage()]; }
            }, null, null, null, false, ['Access-Control-Allow-Origin' => (string)$this->request->header('origin', '*'), 'Access-Control-Allow-Credentials' => 'true']);
        } catch (Throwable $e) { return app('json')->fail($e->getMessage()); }
    }

    /** 任务的运行记录。 */
    public function taskRuns(int $id)
    {
        try {
            return app('json')->success($this->taskRepository->runs($id, $this->merchantId, $this->merchantAdminId));
        } catch (Throwable $e) {
            return app('json')->fail($e->getMessage());
        }
    }

    /** 运行记录列表。 */
    public function taskRunList()
    {
        [$page, $limit] = $this->getPage();
        return app('json')->success($this->taskRepository->runList($this->merchantId, $this->merchantAdminId, $page, $limit, (int)$this->request->param('task_id/d', 0), $this->request->param('scene', '') === 'chat', trim((string)$this->request->param('task_name/s', ''))));
    }

    /** 运行记录详情。 */
    public function taskRunRead(int $id)
    {
        try {
            return app('json')->success($this->taskRepository->runRead($id, $this->merchantId, $this->merchantAdminId));
        } catch (Throwable $e) {
            return app('json')->fail($e->getMessage());
        }
    }

    // ==================== 会话与对话 ====================

    /** 会话列表。 */
    public function conversations()
    {
        return app('json')->success($this->chatRepository->conversations($this->merchantId, $this->merchantAdminId));
    }

    /** 会话消息。 */
    public function messages(int $id)
    {
        if (!$this->chatRepository->conversation($id, $this->merchantId, $this->merchantAdminId)) return app('json')->fail('会话不存在或无权访问');
        return app('json')->success($this->chatRepository->messages($id));
    }

    /** 删除会话。 */
    public function deleteConversation(int $id)
    {
        try {
            if (!$this->chatRepository->conversation($id, $this->merchantId, $this->merchantAdminId)) return app('json')->fail('会话不存在或无权访问');
            $this->chatRepository->deleteConversation($id, $this->merchantId);
            return app('json')->success('删除成功');
        } catch (Throwable $e) {
            return app('json')->fail($e->getMessage());
        }
    }

    /** 更新会话标题/置顶。 */
    public function updateConversation(int $id)
    {
        try {
            if (!$this->chatRepository->conversation($id, $this->merchantId, $this->merchantAdminId)) return app('json')->fail('会话不存在或无权访问');
            $data = [];
            $title = trim((string)$this->request->param('title', ''));
            if ($this->request->param('title') !== null) $data['title'] = $title;
            $pin = $this->request->param('is_pin');
            if ($pin !== null && in_array((int)$pin, [0, 1], true)) $data['is_pin'] = (int)$pin;
            if (!$data) return app('json')->fail('没有可更新的内容');
            $data['update_time'] = time();
            $this->chatRepository->updateConversation($id, $this->merchantId, $this->merchantAdminId, $data);
            return app('json')->success('更新成功');
        } catch (Throwable $e) {
            return app('json')->fail($e->getMessage());
        }
    }

    /** 回答评价。 */
    public function feedback(int $id)
    {
        try {
            $rating = (int)$this->request->param('rating/d', 0);
            if (!in_array($rating, [-1, 0, 1], true)) return app('json')->fail('反馈评分无效');
            return app('json')->success($this->chatRepository->feedback($id, $this->merchantId, $this->merchantAdminId, $rating, trim((string)$this->request->param('reason_code', '')), trim((string)$this->request->param('reason_text', ''))));
        } catch (Throwable $e) {
            return app('json')->fail($e->getMessage());
        }
    }

    /** 提示词模板使用上报。 */
    public function promptUsed(int $id)
    {
        $this->workbenchRepository->promptUsed($id);
        return app('json')->success(true);
    }

    // ==================== 提示词模板管理 ====================

    /** 提示词模板分页列表。 */
    public function promptTemplateList()
    {
        [$page, $limit] = $this->getPage();
        $where = $this->request->params([['keyword', ''], ['category', ''], ['status', '']]);
        return app('json')->success($this->workbenchRepository->promptTemplateList($where, $page, $limit));
    }

    /** 提示词模板详情。 */
    public function promptTemplateRead(int $id)
    {
        try {
            return app('json')->success($this->workbenchRepository->promptTemplateDetail($id));
        } catch (Throwable $e) {
            return app('json')->fail($e->getMessage());
        }
    }

    /** 新增提示词模板。 */
    public function promptTemplateSave()
    {
        return $this->savePromptTemplate(0);
    }

    /** 编辑提示词模板。 */
    public function promptTemplateUpdate(int $id)
    {
        return $this->savePromptTemplate($id);
    }

    private function savePromptTemplate(int $id)
    {
        try {
            $data = (array)$this->request->param();
            $savedId = $this->workbenchRepository->promptTemplateSave($data, $id, $this->merchantAdminId);
            return app('json')->success(['id' => $savedId]);
        } catch (Throwable $e) {
            return app('json')->fail($e->getMessage());
        }
    }

    /** 删除提示词模板。 */
    public function promptTemplateDelete(int $id)
    {
        try {
            $this->workbenchRepository->promptTemplateDelete($id);
            return app('json')->success('删除成功');
        } catch (Throwable $e) {
            return app('json')->fail($e->getMessage());
        }
    }

    /** 启停提示词模板。 */
    public function promptTemplateStatus(int $id)
    {
        try {
            $status = (int)$this->request->param('status/d', 0) === 1 ? 1 : 0;
            $this->workbenchRepository->promptTemplateStatus($id, $status);
            return app('json')->success('修改成功');
        } catch (Throwable $e) {
            return app('json')->fail($e->getMessage());
        }
    }

    /** 当前用户可用业务工具目录。 */
    public function businessTools()
    {
        $tools = app()->make(\app\common\repositories\aiagent\AiBusinessToolRepository::class)->catalog($this->merchantId, $this->merchantAdminId);
        return app('json')->success(array_merge($tools, $this->serverRepository->interactiveTools($this->merchantId, $this->merchantAdminId)));
    }

    /** 用户确认或拒绝固定业务操作，SSE 返回执行及后续查询结果。 */
    public function confirmAction($id)
    {
        $approved = $this->request->param('approved');
        if (!is_bool($approved)) return app('json')->fail('请明确确认或取消');
        $repository = $this->chatRepository; $merId = $this->merchantId; $adminId = $this->merchantAdminId;
        return SseResponse::from(function () use ($repository, $id, $approved, $merId, $adminId) { yield from $repository->confirm((int)$id, $approved, $merId, $adminId); }, null, null, null, false, ['Access-Control-Allow-Origin' => (string)$this->request->header('origin', '*'), 'Access-Control-Allow-Credentials' => 'true']);
    }

    /** 停止本人回答生成。 */
    public function cancelChat($id)
    {
        try { $this->chatRepository->cancel((int)$id, $this->merchantId, $this->merchantAdminId); return app('json')->success('已停止'); }
        catch (Throwable $e) { return app('json')->fail($e->getMessage()); }
    }

    /** AI 对话（流式）。 */
    public function chatStream()
    {
        if (!$this->workbenchRepository->isEnabled($this->merchantId)) return app('json')->fail('AI 服务已在安全设置中关闭');
        $conversationId = (int)$this->request->param('conversation_id/d', 0);
        $message = trim((string)$this->request->param('message', ''));
        $modelId = (int)$this->request->param('model_id/d', 0);
        $requestId = trim((string)$this->request->param('request_id', ''));
        if ($message === '' || mb_strlen($message) > 10000) return app('json')->fail('消息不能为空且不能超过10000字');
        if ($requestId !== '' && !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $requestId)) {
            return app('json')->fail('request_id 格式无效');
        }
        $conversation = $conversationId ? $this->chatRepository->conversation($conversationId, $this->merchantId, $this->merchantAdminId) : null;
        if ($conversationId && !$conversation) return app('json')->fail('会话不存在或无权访问');
        // 与 crmeb_pro 一致：商户在「模型管理」维护 openai_compatible 模型记录（base_url + api_key + model），
        // 选中模型走 OpenAI 兼容网关；未选择（model_id=0）保持平台一号通 AI 通道。
        $model = null;
        if ($modelId > 0) {
            $model = $this->modelRepository->find($modelId, $this->merchantId);
            if (!$model || (int)$model['status'] !== 1) return app('json')->fail('AI 模型不存在或未启用');
        }

        $merchantId = $this->merchantId;
        $adminId = $this->merchantAdminId;
        $chatRepository = $this->chatRepository;
        $skillKeys = array_slice((array)$this->request->param('skill_keys', []), 0, 3);
        return SseResponse::from(function () use ($chatRepository, $merchantId, $adminId, $conversationId, $message, $model, $requestId, $skillKeys): iterable {
            yield from $chatRepository->chat($merchantId, $adminId, $conversationId, $message, $model, $requestId, $skillKeys);
        }, null, null, null, true, ['Access-Control-Allow-Origin' => (string)$this->request->header('origin', '*'), 'Access-Control-Allow-Credentials' => 'true']);
    }
}
