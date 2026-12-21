<?php
// +----------------------------------------------------------------------
// | 每食达 · 后台运营 AI 助手（首批 5 页）· 服务编排
// | 路由：route/admin/meishidaAiAdmin.php
// |   GET  /sys/meishida/ai/admin/status    登录可查（返回各任务开关/权限/预算/角色）
// |   POST /sys/meishida/ai/admin/assist    _form=meishida/ai-admin/use + 任务节点
// |   POST /sys/meishida/ai/admin/feedback  采纳/反馈回填（只写 AI 审计表）
// |
// | 边界（红线）：
// |   - 只读/建议/草稿：不写任何业务表/配置/归属/商品/公告；不自动保存/提交/发送；
// |   - 角色白名单：超管 + msd_ai_admin_roles（默认 21；role22 默认无）；代理账号不可用；
// |   - 权限节点：meishida/ai-admin/use + meishida/ai-admin/{config|owner|form|notify}；超管绕过；
// |   - 开关：msd_ai_gateway_enabled 总闸 + msd_ai_admin_<task>_enabled（默认 0）；关闭 → 403 明确错误；
// |   - 模型失败/超时/坏 JSON/超预算/限流 → 规则模板降级（HTTP 200 + degraded=true + degraded_reason）；
// |   - 审计：复用 AiGateway → eb_meishida_ai_task_log（task/biz/role/tokens/耗时/degraded/trace_id）；
// |     不新增业务表；关闭/权限拒绝不调模型；PII 由 AiPiiGuard 三层防护 + 本服务白名单。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use app\common\services\meishida\Ai\AdminAssistHandler;
use app\common\services\meishida\Ai\AdminAssistRules;
use app\common\services\meishida\Ai\AiAdminException;
use app\common\services\meishida\Ai\AiGateway;
use app\common\services\meishida\Ai\AiPiiGuard;
use app\common\services\meishida\Ai\AiTaskLogRepository;

class AiAdminAssistService
{
    const TASKS = ['admin.config', 'admin.owner', 'admin.form', 'admin.notify'];
    /** AI 生图任务（独立接口 /sys/meishida/ai/admin/image；仅纳入 status 与注册表） */
    const IMAGE_TASK = 'admin.image';
    const STATUS_TASKS = ['admin.config', 'admin.owner', 'admin.form', 'admin.notify', 'admin.image'];

    const TASK_SHORT = [
        'admin.config' => 'config',
        'admin.owner' => 'owner',
        'admin.form' => 'form',
        'admin.notify' => 'notify',
        'admin.image' => 'image',
    ];

    const TASK_SWITCH = [
        'admin.config' => 'msd_ai_admin_config_enabled',
        'admin.owner' => 'msd_ai_admin_owner_enabled',
        'admin.form' => 'msd_ai_admin_form_enabled',
        'admin.notify' => 'msd_ai_admin_notify_enabled',
        'admin.image' => 'msd_ai_admin_image_enabled',
    ];

    const TASK_NODE = [
        'admin.config' => 'meishida/ai-admin/config',
        'admin.owner' => 'meishida/ai-admin/owner',
        'admin.form' => 'meishida/ai-admin/form',
        'admin.notify' => 'meishida/ai-admin/notify',
        'admin.image' => 'meishida/ai-admin/image',
    ];

    const USE_NODE = 'meishida/ai-admin/use';
    const GATEWAY_SWITCH = 'msd_ai_gateway_enabled';
    const ROLES_KEY = 'msd_ai_admin_roles';
    const DEFAULT_ROLE_IDS = [21];
    const MAX_BODY_BYTES = 65536;
    const MAX_QUESTION = 200;

    const TASK_DEFAULT_PAGE = [
        'admin.config' => 'commission',
        'admin.owner' => 'merchant-owner',
        'admin.form' => 'product-form',
        'admin.notify' => 'notice',
        'admin.image' => 'product-form',
    ];

    /** 各任务可用的前端页面（image 为商品代录/编辑页内的「AI 生图」入口） */
    const TASK_PAGES = [
        'admin.config' => ['commission'],
        'admin.owner' => ['merchant-owner', 'role-binding'],
        'admin.form' => ['product-form'],
        'admin.notify' => ['notice', 'notification'],
        'admin.image' => ['product-form'],
    ];

    const PAGE_ALIASES = [
        'commission' => 'commission',
        'commission-config' => 'commission',
        'commission_config' => 'commission',
        'merchant-owner' => 'merchant-owner',
        'merchant_owner' => 'merchant-owner',
        'merchantowner' => 'merchant-owner',
        'role-binding' => 'role-binding',
        'role_binding' => 'role-binding',
        'rolebinding' => 'role-binding',
        'report' => 'role-binding',
        'commission-report' => 'role-binding',
        'product-form' => 'product-form',
        'product_form' => 'product-form',
        'product-manage' => 'product-form',
        'product-edit' => 'product-form',
        'notice' => 'notice',
        'announcement' => 'notice',
        'meishida-notice' => 'notice',
        'notification' => 'notification',
        'notice-config' => 'notification',
        'notification-config' => 'notification',
        'message-config' => 'notification',
    ];

    const PAGE_TASK = [
        'commission' => 'admin.config',
        'merchant-owner' => 'admin.owner',
        'role-binding' => 'admin.owner',
        'product-form' => 'admin.form',
        'notice' => 'admin.notify',
        'notification' => 'admin.notify',
    ];

    /** 采纳/反馈事件 → [adopted, adopt_action, feedback_score] */
    const FEEDBACK_EVENTS = [
        'adopted' => [1, 'adopted', 1],
        'adopt' => [1, 'adopted', 1],
        'override' => [2, 'override', 1],
        'copy' => [0, 'copy', 1],
        'useless' => [0, 'useless', -1],
    ];

    /** @var callable|null */
    private $gatewayFactory;
    /** @var callable|null */
    private $configReader;
    /** @var callable|null */
    private $traceLookup;
    /** @var callable|null */
    private $factsBuilder;

    public function __construct(
        ?callable $gatewayFactory = null,
        ?callable $configReader = null,
        ?callable $traceLookup = null,
        ?callable $factsBuilder = null
    ) {
        $this->gatewayFactory = $gatewayFactory;
        $this->configReader = $configReader;
        $this->traceLookup = $traceLookup;
        $this->factsBuilder = $factsBuilder;
    }

    // ================================================================ status

    /**
     * 只读状态（不调模型、不消耗配额/预算；登录可查）。
     * @param array $params page/task（可选）
     * @param array $admin ['admin_id','level','roles','is_agent']
     * @param callable|null $canUse fn(string $node): bool（控制器传 request->checkAuth）
     */
    public function status(array $params, array $admin, ?callable $canUse = null): array
    {
        $gatewayOn = $this->cfg(self::GATEWAY_SWITCH) === '1';
        $role = $this->resolveRole($admin);
        $roleAllowed = (bool)$role['allowed'];
        $isSuper = (bool)$role['is_super'];

        $page = '';
        $task = '';
        $pageRaw = strtolower(self::s($params['page'] ?? '', 32));
        $taskRaw = self::s($params['task'] ?? '', 32);
        $shortToTask = ['config' => 'admin.config', 'owner' => 'admin.owner', 'form' => 'admin.form', 'notify' => 'admin.notify', 'image' => 'admin.image'];
        if ($taskRaw !== '') {
            $task = $shortToTask[$taskRaw] ?? $taskRaw;
            if (!in_array($task, self::STATUS_TASKS, true)) {
                throw new AiAdminException('task 不合法（需为 admin.config/admin.owner/admin.form/admin.notify/admin.image）', 400, 'bad_input');
            }
        }
        if ($pageRaw !== '') {
            $page = self::PAGE_ALIASES[$pageRaw] ?? '';
            if ($page === '') throw new AiAdminException('page 不合法', 400, 'bad_input');
            $pageTask = self::PAGE_TASK[$page];
            // 商品代录/编辑页同时承载 admin.form 与 admin.image 两个任务：显式传 task=admin.image 时允许 page=product-form
            if ($task === self::IMAGE_TASK && in_array($page, self::TASK_PAGES[self::IMAGE_TASK], true)) {
                $pageTask = self::IMAGE_TASK;
            }
            if ($task !== '' && $task !== $pageTask) {
                throw new AiAdminException('page 与 task 不匹配', 400, 'bad_input');
            }
            $task = $pageTask;
        }
        if ($task !== '' && $page === '') {
            $page = self::TASK_DEFAULT_PAGE[$task];
        }

        $can = function (string $node) use ($isSuper, $canUse): bool {
            if ($isSuper) return true;
            if (!is_callable($canUse)) return false;
            try {
                return (bool)$canUse($node);
            } catch (\Throwable $e) {
                return false;
            }
        };

        $tasks = [];
        foreach (self::STATUS_TASKS as $t) {
            $short = self::TASK_SHORT[$t];
            $switchOn = $this->cfg(self::TASK_SWITCH[$t]) === '1';
            $enabled = $gatewayOn && $switchOn;
            $permission = $can(self::USE_NODE) && $can(self::TASK_NODE[$t]);
            $canUseTask = $enabled && $roleAllowed && $permission;
            $reason = '';
            if (!$gatewayOn) $reason = 'gateway_off';
            elseif (!$switchOn) $reason = 'task_off';
            elseif (!$roleAllowed) $reason = 'role_not_allowed';
            elseif (!$permission) $reason = 'no_permission';
            $tasks[$short] = [
                'enabled' => $enabled,
                'can_use' => $canUseTask,
                'permission' => $permission,
                'switch_on' => $switchOn,
                'reason' => $reason,
                'pages' => self::TASK_PAGES[$t] ?? [],
                'modes' => $t === self::IMAGE_TASK ? [] : ['explain', 'suggest', 'draft'],
            ];
        }

        $budget = $this->budgetSnapshot();

        $out = [
            'enabled' => $gatewayOn && $roleAllowed,
            'gateway_enabled' => $gatewayOn,
            'role' => [
                'admin_id' => (int)($admin['admin_id'] ?? 0),
                'is_super' => $isSuper,
                'is_agent' => (int)($admin['is_agent'] ?? 0) === 1,
                'allowed' => $roleAllowed,
                'role_ids' => array_values(array_map('intval', (array)($admin['roles'] ?? []))),
                'label' => (string)$role['label'],
            ],
            'tasks' => $tasks,
            'budget' => $budget,
            'disclaimer' => AdminAssistHandler::DISCLAIMER,
        ];
        if ($task !== '') {
            $short = self::TASK_SHORT[$task];
            $out['current'] = [
                'page' => $page,
                'task' => $task,
                'enabled' => $tasks[$short]['enabled'],
                'can_use' => $tasks[$short]['can_use'],
                'reason' => $tasks[$short]['reason'],
            ];
        }
        return $out;
    }

    // ================================================================ assist

    /**
     * 只读解释/建议/草稿。返回接口 data（含 summary/explain/items/risks/warnings/draft/degraded/cached/trace_id/task）。
     * @throws AiAdminException 400 入参/业务对象非法；403 无权限/角色/开关关闭；500 数据/内部异常（脱敏文案）
     */
    public function assist(array $raw, array $admin, ?callable $canUse = null): array
    {
        $req = $this->normalizeRequest($raw);
        $task = $req['task'];
        $page = $req['page'];
        $mode = $req['mode'];
        $question = $req['question'];
        $ctxRaw = $req['context'];
        $force = $req['force_refresh'];

        $role = $this->resolveRole($admin);
        if (empty($role['allowed'])) {
            throw new AiAdminException('当前账号不在后台 AI 助手灰度范围（仅超管与每食达运营）', 403, 'role_not_allowed', [
                'enabled' => false, 'reason' => 'role_not_allowed', 'task' => $task,
            ]);
        }
        $isSuper = !empty($role['is_super']);
        $can = function (string $node) use ($isSuper, $canUse): bool {
            if ($isSuper) return true;
            if (!is_callable($canUse)) return false;
            try {
                return (bool)$canUse($node);
            } catch (\Throwable $e) {
                return false;
            }
        };
        if (!$can(self::USE_NODE) || !$can(self::TASK_NODE[$task])) {
            throw new AiAdminException('当前账号没有该后台 AI 助手权限', 403, 'no_permission', [
                'enabled' => false, 'reason' => 'no_permission', 'task' => $task,
            ]);
        }

        // 开关总闸/分任务：关闭 → 明确拒绝（不调模型、不读业务表、不写业务表）
        if ($this->cfg(self::GATEWAY_SWITCH) !== '1') {
            throw new AiAdminException('AI 助手总开关未启用，请联系平台管理员', 403, 'switch_off', [
                'enabled' => false, 'reason' => 'gateway_off', 'task' => $task,
            ]);
        }
        if ($this->cfg(self::TASK_SWITCH[$task]) !== '1') {
            throw new AiAdminException('该 AI 助手任务未启用，请联系平台管理员', 403, 'switch_off', [
                'enabled' => false, 'reason' => 'task_off', 'task' => $task,
            ]);
        }

        // 确定性上下文/规则/lookup（只读；非法入参 → 400）
        try {
            $facts = $this->buildFacts($task, $page, $ctxRaw);
        } catch (\InvalidArgumentException $e) {
            throw new AiAdminException($e->getMessage(), 400, 'bad_input', ['task' => $task, 'page' => $page]);
        } catch (\Throwable $e) {
            throw new AiAdminException('数据读取异常，请稍后重试或人工处理', 500, 'data_error', ['task' => $task, 'page' => $page]);
        }

        $input = [
            'task' => $task,
            'page' => $page,
            'mode' => $mode,
            'question' => $question,
            'context' => $facts,
            'force_refresh' => $force,
        ];
        $adminId = (int)($admin['admin_id'] ?? 0);
        $auditRole = $this->auditRole($role);
        $bizId = 0;
        if (isset($ctxRaw['mer_id']) && is_numeric($ctxRaw['mer_id'])) $bizId = max(0, (int)$ctxRaw['mer_id']);
        elseif (isset($ctxRaw['form']['product_id']) && is_numeric($ctxRaw['form']['product_id'])) $bizId = max(0, (int)$ctxRaw['form']['product_id']);
        $ctx = [
            'subject_type' => 'admin',
            'subject_id' => (string)$adminId,
            'principal_key' => 'admin:' . $adminId,
            'role' => $auditRole,
            'biz_type' => str_replace('.', '_', $task),
            'biz_id' => $bizId,
        ];

        try {
            $gw = $this->makeGateway();
        } catch (\Throwable $e) {
            // 网关装配失败：规则模板降级（不阻断）
            $data = $this->fallbackData($task, $facts, $mode);
            return AdminAssistHandler::compose($task, $page, $mode, $facts, $data, [
                'trace_id' => '', 'degraded' => true, 'cached' => false, 'degraded_reason' => 'internal_error',
            ]);
        }

        try {
            $env = $gw->run($task, $input, $ctx);
        } catch (\Throwable $e) {
            $env = ['ok' => false, 'data' => null, 'meta' => [], 'degraded' => true, 'error' => ['code' => 'internal_error', 'message' => 'AI 网关异常']];
        }

        $traceId = (string)($env['meta']['trace_id'] ?? '');
        $degraded = !empty($env['degraded']);
        $cached = !empty($env['meta']['cached']);
        $reason = '';
        $data = null;

        if (!empty($env['ok']) && is_array($env['data'] ?? null)) {
            $data = $env['data'];
            if ($degraded) {
                $reason = (string)($env['meta']['degrade_reason'] ?? 'degraded');
                if ($reason === '') $reason = 'degraded';
            }
        } else {
            $code = (string)($env['error']['code'] ?? 'error');
            if ($code === 'switch_off') {
                throw new AiAdminException('AI 助手未启用，请联系平台管理员', 403, 'switch_off', [
                    'enabled' => false, 'reason' => 'switch_off', 'task' => $task,
                ]);
            }
            if ($code === 'role_not_allowed') {
                throw new AiAdminException('当前账号不在后台 AI 助手灰度范围', 403, 'role_not_allowed', [
                    'enabled' => false, 'reason' => 'role_not_allowed', 'task' => $task,
                ]);
            }
            if ($code === 'bad_input') {
                throw new AiAdminException('请求参数不合法，请检查后重试', 400, 'bad_input', ['task' => $task]);
            }
            // 其余硬失败（未预期异常等）→ 规则模板降级，仍 200 可用
            $data = $this->fallbackData($task, $facts, $mode);
            $degraded = true;
            $reason = $code !== '' ? $code : 'degraded';
        }

        try {
            return AdminAssistHandler::compose($task, $page, $mode, $facts, $data, [
                'trace_id' => $traceId,
                'degraded' => $degraded,
                'cached' => $cached,
                'degraded_reason' => $reason,
            ]);
        } catch (\Throwable $e) {
            // 收口兜底：降级模板 + 最简响应
            $fallback = ['summary' => 'AI 暂不可用，请人工核对当前页面信息。', 'items' => [], 'risks' => [], 'draft' => null];
            try {
                $fallback = $this->fallbackData($task, $facts, $mode);
            } catch (\Throwable $e2) {
            }
            return AdminAssistHandler::compose($task, $page, $mode, [], $fallback, [
                'trace_id' => $traceId, 'degraded' => true, 'cached' => false, 'degraded_reason' => 'internal_error',
            ]);
        }
    }

    // ================================================================ feedback

    /**
     * 采纳/反馈回填（只回填 AI 审计表 eb_meishida_ai_task_log；不写业务表）。
     * body: {trace_id, event: adopted|override|copy|useless, reason?}
     */
    public function feedback(array $raw, array $admin, ?callable $canUse = null): array
    {
        $traceId = trim((string)($raw['trace_id'] ?? ''));
        if (!preg_match('/^aigw_\d{8}_[a-f0-9]{12}$/', $traceId)) {
            throw new AiAdminException('trace_id 不合法', 400, 'bad_input');
        }
        $event = strtolower(trim((string)($raw['event'] ?? '')));
        if (!isset(self::FEEDBACK_EVENTS[$event])) {
            throw new AiAdminException('event 不合法（adopted/override/copy/useless）', 400, 'bad_input');
        }
        $reason = AiPiiGuard::safeText(trim((string)($raw['reason'] ?? '')), 200);

        $role = $this->resolveRole($admin);
        if (empty($role['allowed'])) {
            throw new AiAdminException('当前账号不在后台 AI 助手灰度范围', 403, 'role_not_allowed', ['enabled' => false, 'reason' => 'role_not_allowed']);
        }
        $isSuper = !empty($role['is_super']);
        $can = function (string $node) use ($isSuper, $canUse): bool {
            if ($isSuper) return true;
            if (!is_callable($canUse)) return false;
            try {
                return (bool)$canUse($node);
            } catch (\Throwable $e) {
                return false;
            }
        };
        if (!$can(self::USE_NODE)) {
            throw new AiAdminException('当前账号没有该后台 AI 助手权限', 403, 'no_permission', ['enabled' => false, 'reason' => 'no_permission']);
        }

        try {
            if (is_callable($this->traceLookup)) {
                $row = ($this->traceLookup)($traceId);
            } else {
                $row = (new AiTaskLogRepository())->findByTraceId($traceId);
            }
        } catch (\Throwable $e) {
            throw new AiAdminException('审计记录读取异常，请稍后重试', 500, 'audit_error');
        }
        if (!is_array($row)) {
            throw new AiAdminException('未找到对应的 AI 调用记录（trace_id）', 404, 'not_found');
        }
        $rowTask = (string)($row['task'] ?? '');
        if (!in_array($rowTask, self::TASKS, true)) {
            throw new AiAdminException('该记录不属于后台 AI 助手任务，不能回填', 400, 'bad_input');
        }

        [$adopted, $action, $score] = self::FEEDBACK_EVENTS[$event];
        try {
            $gw = $this->makeGateway();
            $r1 = $gw->markAdopted($traceId, $adopted, $action);
            $r2 = $gw->feedback($traceId, $score, $reason);
        } catch (\Throwable $e) {
            throw new AiAdminException('反馈记录失败，请稍后重试', 500, 'audit_error');
        }
        return [
            'trace_id' => $traceId,
            'task' => $rowTask,
            'event' => $event,
            'adopted' => $adopted,
            'adopt_action' => $action,
            'feedback_score' => $score,
            'updated' => !empty($r1['updated']) || !empty($r2['updated']),
        ];
    }

    // ================================================================ 内部：入参归一/角色/预算/网关

    /**
     * @throws AiAdminException 400
     */
    private function normalizeRequest(array $raw): array
    {
        $taskRaw = self::s($raw['task'] ?? '', 32);
        $shortToTask = ['config' => 'admin.config', 'owner' => 'admin.owner', 'form' => 'admin.form', 'notify' => 'admin.notify'];
        $task = $shortToTask[$taskRaw] ?? $taskRaw;
        if (!in_array($task, self::TASKS, true)) {
            throw new AiAdminException('task 不合法（需为 admin.config/admin.owner/admin.form/admin.notify）', 400, 'bad_input');
        }

        $pageRaw = strtolower(self::s($raw['page'] ?? '', 32));
        if ($pageRaw === '') {
            $page = self::TASK_DEFAULT_PAGE[$task];
        } else {
            $page = self::PAGE_ALIASES[$pageRaw] ?? '';
            if ($page === '' || !in_array($page, AdminAssistHandler::PAGES[$task], true)) {
                throw new AiAdminException('page 不合法或与 task 不匹配', 400, 'bad_input');
            }
        }

        $mode = self::s($raw['mode'] ?? '', 10);
        if ($mode === '') $mode = 'suggest';
        if (!in_array($mode, ['explain', 'suggest', 'draft'], true)) {
            throw new AiAdminException('mode 不合法（仅支持 explain/suggest/draft）', 400, 'bad_input');
        }

        $context = $raw['context'] ?? [];
        if (is_string($context) && trim($context) !== '') {
            $decoded = json_decode($context, true);
            $context = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($context)) $context = [];
        $ctxJson = json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($ctxJson !== false && strlen($ctxJson) > self::MAX_BODY_BYTES) {
            throw new AiAdminException('请求上下文过大，请缩小分析范围后重试', 400, 'bad_input');
        }

        $qRaw = $raw['question'] ?? ($context['question'] ?? '');
        $question = '';
        if (is_scalar($qRaw)) {
            $q = trim((string)preg_replace('/\s+/u', ' ', (string)$qRaw));
            if ($q !== '') {
                if (mb_strlen($q) > self::MAX_QUESTION) {
                    throw new AiAdminException('问题最多 ' . self::MAX_QUESTION . ' 字', 400, 'bad_input');
                }
                if (AiPiiGuard::scanPii($q)) {
                    throw new AiAdminException('问题中请勿包含手机号、证件号、链接、微信号等敏感信息', 400, 'bad_input');
                }
                $question = $q;
            }
        } elseif ($qRaw !== null && $qRaw !== '') {
            throw new AiAdminException('问题格式不正确', 400, 'bad_input');
        }

        $force = !empty($raw['force_refresh']) || !empty($context['force_refresh']);
        unset($context['question'], $context['force_refresh']);

        return ['task' => $task, 'page' => $page, 'mode' => $mode, 'question' => $question, 'context' => $context, 'force_refresh' => $force];
    }

    private function buildFacts(string $task, string $page, array $context): array
    {
        if (is_callable($this->factsBuilder)) {
            return (array)($this->factsBuilder)($task, $page, $context);
        }
        return AdminAssistRules::buildFacts($task, $page, $context);
    }

    private function resolveRole(array $admin): array
    {
        $level = (int)($admin['level'] ?? 1);
        $roles = array_values(array_unique(array_map('intval', (array)($admin['roles'] ?? []))));
        $isAgent = (int)($admin['is_agent'] ?? 0) === 1;
        $isSuper = ($level === 0) && !$isAgent;
        $allowedIds = $this->adminRoleIds();
        $allowed = $isSuper || (!$isAgent && count(array_intersect($roles, $allowedIds)) > 0);
        if ($isAgent) $label = '代理账号';
        elseif ($isSuper) $label = '超级管理员';
        elseif ($allowed) $label = '每食达运营';
        elseif (in_array(21, $roles, true)) $label = '每食达运营（未开通）';
        else $label = '其他角色';
        return ['allowed' => $allowed, 'is_super' => $isSuper, 'is_agent' => $isAgent, 'roles' => $roles, 'label' => $label];
    }

    /** @return int[] msd_ai_admin_roles：缺省 21；'0' 表示仅超管；逗号分隔 role_id */
    private function adminRoleIds(): array
    {
        $raw = $this->cfg(self::ROLES_KEY);
        if ($raw === '') return self::DEFAULT_ROLE_IDS;
        if ($raw === '0') return [];
        $ids = [];
        foreach (preg_split('/[\s,，]+/u', $raw) ?: [] as $p) {
            if (is_numeric($p) && (int)$p > 0) $ids[] = (int)$p;
        }
        return array_values(array_unique($ids));
    }

    private function auditRole(array $role): string
    {
        if (!empty($role['is_super'])) return 'superadmin';
        if (!empty($role['is_agent'])) return 'agent';
        if (empty($role['roles'])) return 'admin';
        $roles = (array)$role['roles'];
        if (in_array(21, $roles, true)) return 'role21';
        return 'role' . implode('_', array_slice($roles, 0, 3));
    }

    private function budgetSnapshot(): array
    {
        $limit = 100.0;
        $used = 0.0;
        $calls = 0;
        $cap = 300;
        $unit = 'CNY';
        try {
            $gw = $this->makeGateway();
            if (is_object($gw) && method_exists($gw, 'budgetState')) {
                $bs = $gw->budgetState();
                if (is_array($bs)) {
                    $limit = (float)($bs['budget_limit_cny'] ?? $limit);
                    $used = (float)($bs['budget_spent_cny'] ?? 0.0);
                    $calls = (int)($bs['calls_today'] ?? 0);
                    $cap = (int)($bs['daily_cap'] ?? $cap);
                }
            }
        } catch (\Throwable $e) {
            $rawLimit = $this->cfg('msd_ai_daily_budget_cny');
            if (is_numeric($rawLimit)) $limit = (float)$rawLimit;
            $rawCap = $this->cfg('msd_ai_daily_cap');
            if (is_numeric($rawCap)) $cap = (int)$rawCap;
        }
        $unlimited = $limit <= 0;
        return [
            'daily' => $limit,
            'used' => round($used, 6),
            'remaining' => $unlimited ? null : round(max(0.0, $limit - $used), 6),
            'unit' => $unit,
            'calls_today' => $calls,
            'daily_cap' => $cap,
            'unlimited' => $unlimited,
        ];
    }

    /** @return object AiGateway（或测试注入的等价对象） */
    private function makeGateway()
    {
        if (is_callable($this->gatewayFactory)) {
            return ($this->gatewayFactory)();
        }
        return new AiGateway();
    }

    private function fallbackData(string $task, array $facts, string $mode): array
    {
        try {
            return AdminAssistRules::fallbackData($task, $facts, $mode);
        } catch (\Throwable $e) {
            return [
                'summary' => 'AI 暂不可用，请人工核对当前页面信息（可稍后重试）。',
                'items' => [['title' => 'AI 暂不可用', 'detail' => '模型或规则服务暂不可用，未生成建议；请人工核对当前页面信息。', 'suggestion' => '请稍后重试或人工处理。', 'confidence' => null]],
                'risks' => [],
                'draft' => null,
            ];
        }
    }

    private function cfg(string $key): string
    {
        try {
            if (is_callable($this->configReader)) {
                $v = ($this->configReader)($key);
            } elseif (function_exists('systemConfigNoCache')) {
                $v = systemConfigNoCache($key);
            } else {
                return '';
            }
            return is_scalar($v) ? trim((string)$v) : '';
        } catch (\Throwable $e) {
            return '';
        }
    }

    private static function s($v, int $max = 80): string
    {
        if (!is_scalar($v)) return '';
        $s = trim((string)preg_replace('/\s+/u', ' ', (string)$v));
        return mb_strlen($s) > $max ? mb_substr($s, 0, $max) : $s;
    }
}
