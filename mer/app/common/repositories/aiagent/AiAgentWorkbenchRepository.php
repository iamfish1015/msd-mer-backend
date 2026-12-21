<?php

// +----------------------------------------------------------------------
// | CRMEB [ CRMEB赋能开发者，助力企业发展 ]
// +----------------------------------------------------------------------
// | Copyright (c) 2016-2026 https://www.crmeb.com All rights reserved.
// +----------------------------------------------------------------------
// | Licensed CRMEB并不是自由软件，未经许可不能去掉CRMEB相关版权
// +----------------------------------------------------------------------
// | Author: CRMEB Team <admin@crmeb.com>
// +----------------------------------------------------------------------


namespace app\common\repositories\aiagent;


use app\common\dao\aiagent\AiAgentTaskDao;
use app\common\dao\aiagent\AiMcpServerDao;
use app\common\dao\aiagent\AiModelDao;
use app\common\dao\aiagent\AiPromptTemplateDao;
use app\common\dao\aiagent\AiSkillDao;
use app\common\repositories\BaseRepository;
use Throwable;

/**
 * 商户 AI 工作台选项与能力诊断（跨模块聚合）
 *
 * Class AiAgentWorkbenchRepository
 * @package app\common\repositories\aiagent
 */
class AiAgentWorkbenchRepository extends BaseRepository
{
    /** 模板正文长度上限；与前端输入框上限保持一致口径。 */
    private const CONTENT_MAX_LENGTH = 4000;
    /** 标题长度上限。 */
    private const TITLE_MAX_LENGTH = 60;
    /** 分类白名单：提问、分析、写作、运维。 */
    private const CATEGORIES = ['ask', 'analysis', 'write', 'ops'];


    public function __construct(
        AiModelDao $modelDao,
        AiPromptTemplateDao $promptTemplateDao,
        AiMcpServerDao $serverDao,
        AiSkillDao $skillDao,
        AiAgentTaskDao $taskDao
    ) {
        $this->dao = $promptTemplateDao;
        $this->modelDao = $modelDao;
        $this->serverDao = $serverDao;
        $this->skillDao = $skillDao;
        $this->taskDao = $taskDao;
    }

    /**
     * @var AiModelDao
     */
    protected $modelDao;

    /**
     * @var AiMcpServerDao
     */
    protected $serverDao;

    /**
     * @var AiSkillDao
     */
    protected $skillDao;

    /**
     * @var AiAgentTaskDao
     */
    protected $taskDao;

    /**
     * 工作台选项：模型、提示词模板、能力诊断与权限摘要。
     * AI 是商户端能力，不受平台端 aiagent_enabled 开关控制。
     */
    public function options(int $merId, bool $chatOnly = false, int $adminId = 0): array
    {
        $settings = $chatOnly ? [] : app()->make(AiAgentSettingsRepository::class)->security($merId);
        $enabled = true;
        $loadErrors = [];
        $prompts = [];
        try {
            $prompts = $this->promptTemplates($merId);
        } catch (Throwable $e) {
            $loadErrors[] = 'prompts';
            \think\facade\Log::warning('Merchant AI schema is unavailable: ' . $e->getMessage());
        }
        $models = [];
        try {
            $models = $this->modelDao->merList($merId);
        } catch (Throwable $e) { $loadErrors[] = 'models'; }
        $skills = [];
        try { $skills = $this->skillDao->listEnabled($merId); } catch (Throwable $e) { $loadErrors[] = 'skills'; }
        $diagnosis = $chatOnly ? [] : $this->capabilityDiagnosis($merId, $enabled, $models, $prompts, $adminId, $loadErrors, $skills);
        // 对话选项只提供选择模型所需信息，密钥不下发给普通对话用户。
        foreach ($models as &$model) unset($model['api_key']);
        unset($model);
        array_unshift($models, ['id' => 0, 'name' => '一号通AI', 'model' => '由一号通平台决定', 'protocol' => 'yihaotong', 'protocol_name' => '一号通 AI', 'supports_tools' => 0, 'supports_vision' => 0, 'is_default' => empty($models), 'status' => 1, 'virtual' => true]);
        return [
            'aiagent_enabled' => $enabled ? 1 : 0,
            'models' => $models,
            'prompt_templates' => $prompts,
            'capability_diagnosis' => $diagnosis,
            'capabilities' => ['chat' => $enabled, 'model_manage' => true, 'mcp' => true, 'skill_manage' => true, 'task_manage' => ($settings['task_enabled'] ?? 1) === 1],
            'security_settings' => $settings,
            'skills' => $skills,
        ];
    }

    public function isEnabled(int $merId, string $capability = 'ai'): bool
    {
        $settings = app()->make(AiAgentSettingsRepository::class)->security($merId);
        return $capability !== 'task' || (int)($settings['task_enabled'] ?? 1) === 1;
    }

    /**
     * 商户端可见的提示词模板。
     */
    public function promptTemplates(int $merId): array
    {
        return $this->dao->listVisible();
    }

    /**
     * 累计模板使用次数；失败不影响填入正文。
     */
    public function promptUsed(int $id): void
    {
        $this->dao->incUse($id);
    }

    /**
     * 商户后台提示词模板分页列表。
     */
    public function promptTemplateList(array $where, int $page, int $limit): array
    {
        $filter = [
            'keyword' => trim((string)($where['keyword'] ?? '')),
            'category' => (string)($where['category'] ?? ''),
            'status' => $where['status'] ?? '',
        ];
        $count = $this->dao->getAdminCount($filter);
        $list = $this->dao->getAdminList($filter, max(1, $page), max(1, min(50, $limit)));
        foreach ($list as &$item) {
            $item['content_length'] = mb_strlen((string)($item['content'] ?? ''));
        }
        unset($item);
        return ['count' => $count, 'list' => $list];
    }

    /**
     * 读取单条模板详情；不存在抛出异常。
     * @throws Throwable
     */
    public function promptTemplateDetail(int $id): array
    {
        $template = $this->dao->getById($id);
        if (!$template) {
            throw new \RuntimeException('提示词模板不存在');
        }
        return $template;
    }

    /**
     * 新增或编辑模板（id>0 为编辑），返回模板 ID。
     * @throws Throwable
     */
    public function promptTemplateSave(array $data, int $id, int $adminId): int
    {
        $payload = $this->normalizePromptPayload($data);
        if ($id > 0) {
            // 先确认存在，避免更新 0 行被误判为成功
            $this->promptTemplateDetail($id);
            $payload['admin_id'] = $adminId;
            $this->dao->updateById($id, $payload);
            return $id;
        }
        $payload['admin_id'] = $adminId;
        // 使用次数只由前台点击累加，新增时固定归零
        $payload['use_count'] = 0;
        $payload['create_time'] = time();
        $payload['update_time'] = time();
        return $this->dao->insertData($payload);
    }

    /**
     * 删除模板。
     * @throws Throwable
     */
    public function promptTemplateDelete(int $id): void
    {
        $this->promptTemplateDetail($id);
        $this->dao->deleteById($id);
    }

    /**
     * 启停模板。
     * @throws Throwable
     */
    public function promptTemplateStatus(int $id, int $status): void
    {
        $this->promptTemplateDetail($id);
        $this->dao->updateById($id, ['status' => $status === 1 ? 1 : 0, 'update_time' => time()]);
    }

    /**
     * 校验并归一化模板表单。
     * @throws Throwable
     */
    private function normalizePromptPayload(array $data): array
    {
        $title = trim((string)($data['title'] ?? ''));
        if (!preg_match('/[^\s\x{FEFF}]/u', $title)) {
            throw new \RuntimeException('请输入模板标题');
        }
        if (mb_strlen($title) > self::TITLE_MAX_LENGTH) {
            throw new \RuntimeException('模板标题不能超过' . self::TITLE_MAX_LENGTH . '个字');
        }
        $content = trim((string)($data['content'] ?? ''));
        if (!preg_match('/[^\s\x{FEFF}]/u', $content)) {
            throw new \RuntimeException('请输入模板正文');
        }
        if (mb_strlen($content) > self::CONTENT_MAX_LENGTH) {
            throw new \RuntimeException('模板正文不能超过' . self::CONTENT_MAX_LENGTH . '个字');
        }
        $category = (string)($data['category'] ?? 'ask');
        if (!in_array($category, self::CATEGORIES, true)) {
            throw new \RuntimeException('模板分类不在允许范围内');
        }
        $icon = trim((string)($data['icon'] ?? ''));
        if (mb_strlen($icon) > 1024) {
            throw new \RuntimeException('图标图片地址不能超过1024个字符');
        }
        return [
            'title' => $title,
            'content' => $content,
            'category' => $category,
            'icon' => $icon,
            // 数据库旧版本仍保留该列；商户端模板统一写入 all，保证工作台可见。
            'visible_roles' => 'all',
            'sort' => max(0, min(9999, (int)($data['sort'] ?? 0))),
            'status' => (int)($data['status'] ?? 1) === 1 ? 1 : 0,
            'update_time' => time(),
        ];
    }

    /** 配置、当前角色权限和当前环境运行记录分别检查；刷新不调用模型或业务工具。 */
    public function capabilityDiagnosis(int $merId, bool $enabled, array $models, array $prompts, int $adminId = 0, array $loadErrors = [], ?array $skills = null): array
    {
        $items = [];
        $item = static function ($key, $label, $status, $message, $count, $unit, $target, $kind = 'configuration', $required = true) {
            return ['key' => $key, 'label' => $label, 'status' => $status, 'code' => strtoupper($key . '_' . $status), 'message' => $message, 'count' => $count, 'unit' => $unit, 'manage_target' => $target, 'kind' => $kind, 'required' => $required];
        };
        $items[] = $item('ai', 'AI 对话', $enabled ? 'ready' : 'disabled', $enabled ? '商户 AI 对话入口已开放' : 'AI 对话入口已关闭', null, '', 'chat');
        $validModels = array_values(array_filter($models, static function ($model) {
            return (int)($model['status'] ?? 0) === 1 && empty($model['is_del']) && trim((string)($model['model'] ?? '')) !== ''
                && trim((string)($model['api_key'] ?? '')) !== '' && filter_var($model['base_url'] ?? '', FILTER_VALIDATE_URL)
                && in_array(strtolower(parse_url($model['base_url'], PHP_URL_SCHEME)), ['http', 'https'], true);
        }));
        $modelCount = count($validModels);
        $toolModels = count(array_filter($validModels, static function ($model) { return !empty($model['supports_tools']); }));
        $items[] = $item('models', '模型配置', $modelCount ? 'ready' : 'unconfigured', $modelCount ? "完整启用配置 {$modelCount} 个，其中 {$toolModels} 个声明支持工具调用；模型连接和响应以实际对话结果为准" : '尚无完整启用的本店模型；平台文字通道状态未在此验证', $modelCount, '个模型', 'model');
        $readCount = $writeCount = 0;
        try {
            if ($adminId <= 0) throw new \RuntimeException('缺少当前账号上下文');
            $tools = app()->make(AiBusinessToolRepository::class)->catalog($merId, $adminId);
            foreach ($tools as $tool) { if ($tool['action'] === 'read') $readCount++; else $writeCount++; }
            $items[] = $item('business_tools', '角色业务工具', $tools ? 'ready' : 'no_permission', $tools ? "当前账号可查询 {$readCount} 个工具、操作 {$writeCount} 个工具；修改仍需确认及服务端权限校验" : '当前账号未分配可用业务工具，仍可使用文字问答', count($tools), '个工具', $tools ? 'chat' : '', 'permission', (bool)$tools);
            $items[] = $item('business_query', '业务查询模型', $readCount ? ($toolModels ? 'ready' : 'unconfigured') : 'no_permission', $readCount ? ($toolModels ? '模型配置与角色查询权限已具备，实际查询结果以执行记录为准' : '业务查询需要选择完整配置且支持工具调用的模型') : '当前角色没有业务查询工具权限', $toolModels, '个模型', $readCount ? 'model' : '', 'configuration', $readCount > 0);
        } catch (Throwable $e) {
            $items[] = $item('business_tools', '角色业务工具', 'unknown', '暂时无法读取当前账号工具权限，请刷新重试', null, '', '', 'permission');
            $items[] = $item('business_query', '业务查询模型', 'unknown', '角色权限尚未确认', null, '', 'model');
        }
        $items[] = $item('prompts', '常用问题', $prompts ? 'ready' : 'unconfigured', $prompts ? '已启用对话常用问题模板' : '尚未配置常用问题，不影响普通对话', count($prompts), '个模板', 'prompt', 'configuration', false);
        try {
            if ($skills === null) $skills = $this->skillDao->listEnabled($merId);
            $items[] = $item('skills', '技能指引', $skills ? 'ready' : 'unconfigured', $skills ? '已启用技能指引，可在输入框加号中选择' : '尚未启用技能指引，不影响普通对话', count($skills), '个技能', 'skill', 'configuration', false);
        } catch (Throwable $e) { $items[] = $item('skills', '技能指引', 'unknown', '技能配置读取失败，请刷新重试', null, '', 'skill', 'configuration', false); }
        try {
            $settings = app()->make(AiAgentSettingsRepository::class)->security($merId);
            $taskEnabled = (int)$settings['task_enabled'] === 1;
            if ($adminId <= 0) throw new \RuntimeException('缺少任务所属账号');
            $tasks = \app\common\model\aiagent\AiAgentTask::getDB()->where('mer_id', $merId)->where('admin_id', $adminId)->where('is_del', 0)->field('id,status')->select()->toArray();
            $taskCount = count($tasks);
            $activeCount = count(array_filter($tasks, static function ($task) { return (int)$task['status'] === 1; }));
            $items[] = $item('automation', '自动化任务', $taskEnabled ? ($toolModels ? 'ready' : 'degraded') : 'disabled', $taskEnabled ? "服务已开启；本账号 {$taskCount} 个任务，{$activeCount} 个启用" . (!$toolModels ? '；执行任务需要完整配置的工具模型' : '；业务查询仍受当前角色权限约束') : '自动化任务已在安全设置中关闭，不影响普通对话', $taskCount, '个任务', 'task', 'configuration', $taskEnabled);
            if ($taskEnabled) {
                $runtime = app()->make(AiAgentTaskRepository::class)->diagnostics();
                $items[] = $item('scheduler', '任务调度环境', $runtime['scheduler_healthy'] ? 'ready' : 'degraded', $runtime['scheduler_healthy'] ? '当前服务环境近期完成调度扫描；队列等待 ' . $runtime['queue_size'] . ' 条' : ($runtime['scheduler_error'] ?: '当前环境未发现近期成功调度心跳，请检查常驻后台服务'), (int)$runtime['queue_size'], '条等待', 'task_runs', 'runtime', $activeCount > 0);
                $rows = $tasks ? \app\common\model\aiagent\AiAgentTaskRun::getDB()->where('mer_id', $merId)->where('admin_id', $adminId)->whereIn('task_id', array_column($tasks, 'id'))->whereNotNull('dispatch_key')->field('task_id,status,finished_at')->order('id desc')->limit(100)->select()->toArray() : [];
                $latest = [];
                foreach ($rows as $row) if (!isset($latest[$row['task_id']])) $latest[$row['task_id']] = $row;
                $failed = count(array_filter($latest, static function ($row) { return in_array($row['status'], ['failed', 'stopped'], true); }));
                $running = count(array_filter($latest, static function ($row) { return in_array($row['status'], ['queued', 'running'], true); }));
                $waiting = count(array_filter($latest, static function ($row) { return in_array($row['status'], ['waiting_input', 'waiting_confirmation'], true); }));
                $success = count(array_filter($latest, static function ($row) { return $row['status'] === 'success'; }));
                $items[] = $item('task_results', '近期任务结果', !$rows ? 'unknown' : ($failed || $waiting ? 'degraded' : 'ready'), !$rows ? '暂无本账号运行记录，尚未验证自动执行结果' : "最近 100 条记录中，各任务最新状态：{$success} 个成功、{$failed} 个失败或停止、{$running} 个排队或执行中、{$waiting} 个待补充或确认；历史失败已恢复时不持续判为异常", count($rows), '条记录', 'task_runs', 'runtime', $activeCount > 0 && (bool)$rows);
            } else {
                $items[] = $item('scheduler', '任务调度环境', 'disabled', '自动化任务关闭，无需检查调度', null, '', 'security', 'runtime', false);
                $items[] = $item('task_results', '近期任务结果', 'disabled', '自动化任务关闭，可在运行记录查看历史结果', null, '', 'task_runs', 'runtime', false);
            }
        } catch (Throwable $e) {
            // 保留已读取的开关项；无法读取运行状态绝不显示为正常。
            if (!array_filter($items, static function ($row) { return $row['key'] === 'automation'; })) $items[] = $item('automation', '自动化任务', 'unknown', '暂时无法读取本账号任务配置，请刷新重试', null, '', 'task');
            if (!array_filter($items, static function ($row) { return $row['key'] === 'scheduler'; })) $items[] = $item('scheduler', '任务调度环境', 'unknown', '暂时无法读取调度状态，请检查后台服务', null, '', 'task_runs', 'runtime');
            $items[] = $item('task_results', '近期任务结果', 'unknown', '运行记录读取失败，请刷新重试', null, '', 'task_runs', 'runtime');
        }
        foreach ($items as &$entry) {
            if (in_array($entry['key'], $loadErrors, true) || (in_array($entry['key'], ['business_query', 'automation'], true) && $entry['status'] !== 'disabled' && in_array('models', $loadErrors, true))) {
                $entry['status'] = 'unknown'; $entry['code'] = strtoupper($entry['key'] . '_READ_FAILED'); $entry['count'] = null; $entry['message'] = '配置读取失败，请刷新重试';
            }
        }
        unset($entry);
        $core = array_values(array_filter($items, static function ($row) { return $row['required']; }));
        $readyCount = count(array_filter($core, static function ($row) { return $row['status'] === 'ready'; }));
        return ['overall' => !$enabled ? 'disabled' : ($readyCount === count($core) ? 'ready' : 'partial'), 'ready_count' => $readyCount, 'total_count' => count($core),
            'checked_at' => time(), 'check_scope' => '配置项依据有效配置和当前账号权限；运行项依据当前服务环境心跳及本账号已有任务记录。', 'items' => $items];
    }
}
