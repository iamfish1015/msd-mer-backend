<?php
// +----------------------------------------------------------------------
// | 每食达 · 后台 AI 扩展助手（Wave 2）· 服务编排
// | 路由：route/admin/meishidaAiExt.php（前缀 /sys/meishida/ai/admin/ext）
// |   GET  /status          登录可查（返回各任务开关/权限/预算/角色）
// |   POST /review-assist   _form=meishida/ai-admin/ext/review  （12373）
// |   POST /profit-assist   _form=meishida/ai-admin/ext/profit  （12374）
// |   POST /import-assist   _form=meishida/ai-admin/ext/import  （12375）
// |   POST /diag-assist     _form=meishida/ai-admin/ext/diag    （12376）
// |   POST /help            _form=meishida/ai-admin/ext/help    （12377）
// |   POST /feedback        _form=meishida/ai-admin/ext/help    （12377；服务内按 trace 任务节点二次校验）
// |
// | 边界（红线）：
// |   - 只读/建议/草稿：不写业务表、不自动审核/提现/改价/补单/发通知/写归属/改规则/执行导入；
// |   - 角色白名单：超管 + msd_ai_admin_roles（默认 21；role22 默认无）；代理账号不可用；
// |   - 权限节点：meishida/ai-admin/ext/{review,profit,import,diag,help}；超管绕过；
// |   - 开关：msd_ai_gateway_enabled 总闸 + msd_ai_admin_<review|profit|import|diag|help>_enabled（默认 0）；
// |     关闭 → 403 明确中文错误（不调模型、不读业务数据）；
// |   - 模型失败/超时/坏 JSON/校验不过/超预算/限流 → 规则模板降级（HTTP 200 + degraded=true + degraded_reason）；
// |   - 审计：复用 AiGateway → eb_meishida_ai_task_log（task=admin.review|admin.profit|admin.import|admin.diag|admin.help）；
// |     不新增业务表；关闭/权限拒绝不调模型、不写业务表；PII 由事实白名单 + 网关三层防护。
// |   - 任务注册：new AiGateway(null, AiExtTaskRegistry::tasks())（不改 base 的 AiTaskRegistry）。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use app\common\services\meishida\Ai\AdminExtAssistHandler;
use app\common\services\meishida\Ai\AdminExtDiagRules;
use app\common\services\meishida\Ai\AdminExtHelp;
use app\common\services\meishida\Ai\AdminExtImportRules;
use app\common\services\meishida\Ai\AdminExtProfitRules;
use app\common\services\meishida\Ai\AdminExtRules;
use app\common\services\meishida\Ai\AiExtException;
use app\common\services\meishida\Ai\AiGateway;
use app\common\services\meishida\Ai\AiPiiGuard;
use app\common\services\meishida\Ai\AiTaskLogRepository;

class AiExtAssistService
{
    const MAX_BODY_BYTES = 65536;
    const MAX_QUESTION = 200;
    const GATEWAY_SWITCH = 'msd_ai_gateway_enabled';
    const ROLES_KEY = 'msd_ai_admin_roles';
    const DEFAULT_ROLE_IDS = [21];

    const TASKS = ['admin.review', 'admin.profit', 'admin.import', 'admin.diag', 'admin.help'];

    const TASK_MODES = [
        'admin.review' => ['explain', 'suggest', 'draft'],
        'admin.profit' => ['explain', 'check', 'sim'],
        'admin.import' => ['draft'],
        'admin.diag' => ['explain', 'suggest'],
        'admin.help' => ['explain', 'suggest'],
    ];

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
     * @param callable|null $canUse fn(string $node): bool
     */
    public function status(array $params, array $admin, ?callable $canUse = null): array
    {
        $gatewayOn = $this->cfg(self::GATEWAY_SWITCH) === '1';
        $role = $this->resolveRole($admin);
        $roleAllowed = (bool)$role['allowed'];
        $isSuper = (bool)$role['is_super'];

        $page = '';
        $task = '';
        $pageRaw = (string)($params['page'] ?? '');
        if (trim($pageRaw) !== '') {
            $page = AiExtTaskRegistry::normalizePage($pageRaw);
            if ($page === '') throw new AiExtException('page 不合法', 400, 'bad_input');
        }
        if (trim((string)($params['task'] ?? '')) !== '') {
            $task = AiExtTaskRegistry::normalizeTask((string)$params['task']);
            if ($task === '') throw new AiExtException('task 不合法（需为 review/profit/import/diag/help 或 admin.*）', 400, 'bad_input');
        }
        if ($page !== '') {
            $pageTask = AiExtTaskRegistry::PAGE_TASK[$page] ?? null;
            if ($task === '') {
                $task = $pageTask ?: 'admin.help';
            } elseif ($pageTask !== null && $task !== $pageTask && $task !== 'admin.help') {
                throw new AiExtException('page 与 task 不匹配', 400, 'bad_input');
            } elseif ($task === 'admin.help' && $pageTask === null) {
                $task = 'admin.help';
            }
        }
        if ($task !== '' && $page === '') {
            $page = AiExtTaskRegistry::TASK_DEFAULT_PAGE[$task] ?? 'help';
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
        foreach (self::TASKS as $t) {
            $short = AiExtTaskRegistry::TASK_SHORT[$t];
            $switchOn = $this->cfg(AiExtTaskRegistry::TASK_SWITCH[$t]) === '1';
            $enabled = $gatewayOn && $switchOn;
            $permission = $can(AiExtTaskRegistry::TASK_NODE[$t]);
            $canUseTask = $enabled && $roleAllowed && $permission;
            $reason = '';
            if (!$gatewayOn) $reason = 'gateway_off';
            elseif (!$switchOn) $reason = 'task_off';
            elseif (!$roleAllowed) $reason = 'role_not_allowed';
            elseif (!$permission) $reason = 'no_permission';
            $tasks[$short] = [
                'task' => $t,
                'enabled' => $enabled,
                'can_use' => $canUseTask,
                'permission' => $permission,
                'switch_on' => $switchOn,
                'reason' => $reason,
                'node' => AiExtTaskRegistry::TASK_NODE[$t],
                'menu_id' => AiExtTaskRegistry::TASK_MENU_ID[$t] ?? 0,
                'pages' => AiExtTaskRegistry::TASK_PAGES[$t] ?? [],
                'modes' => self::TASK_MODES[$t] ?? ['explain'],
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
            'page_map' => AiExtTaskRegistry::PAGE_TASK,
            'budget' => $budget,
            'disclaimer' => AdminExtAssistHandler::DISCLAIMER,
        ];
        if ($task !== '') {
            $short = AiExtTaskRegistry::TASK_SHORT[$task];
            $out['current'] = [
                'page' => $page,
                'task' => $task,
                'domain' => $this->domainForPage($task, $page),
                'enabled' => $tasks[$short]['enabled'],
                'can_use' => $tasks[$short]['can_use'],
                'reason' => $tasks[$short]['reason'],
            ];
        }
        return $out;
    }

    // ================================================================ review-assist

    /**
     * 审核扩展：domain=after_sale|withdraw|buyer_auth|promoter；只读加载单据与规则事实 → AI 建议/依据/风险/话术/驳回模板。
     * @throws AiExtException
     */
    public function reviewAssist(array $raw, array $admin, ?callable $canUse = null): array
    {
        $ctx = $this->contextArray($raw, 'review');
        $domain = strtolower(AdminExtRules::s($raw['domain'] ?? ($ctx['domain'] ?? ''), 24));
        if (!in_array($domain, AiExtTaskRegistry::REVIEW_DOMAINS, true)) {
            throw new AiExtException('domain 不合法（需为 after_sale/withdraw/buyer_auth/promoter）', 400, 'bad_input');
        }
        $id = $this->pickInt($raw, $ctx, 'id');
        if ($id <= 0) throw new AiExtException('缺少业务单据 id', 400, 'bad_input');
        $scene = strtolower(AdminExtRules::s($raw['scene'] ?? ($ctx['scene'] ?? ''), 12));
        if ($domain !== 'promoter') $scene = '';
        $mode = $this->normalizeMode($raw, $ctx, 'suggest', ['explain', 'suggest', 'draft'], 'mode 不合法（仅支持 explain/suggest/draft）');
        $question = $this->questionOf($raw, $ctx);
        $force = $this->forceOf($raw, $ctx);
        $role = $this->guard('admin.review', $admin, $canUse);

        $fctx = [];
        if (isset($ctx['plan']) && is_scalar($ctx['plan'])) $fctx['plan'] = (string)$ctx['plan'];
        if (array_key_exists('approved_amount', $ctx)) $fctx['approved_amount'] = $ctx['approved_amount'];
        if (array_key_exists('approved_amount', $raw)) $fctx['approved_amount'] = $raw['approved_amount'];

        $facts = $this->buildReviewFacts($domain, $id, $scene !== '' ? $scene : 'apply', $fctx);
        return $this->runTask('admin.review', (string)$facts['page'], $mode, $domain, $facts, $question, $force, $admin, $role, $id);
    }

    // ================================================================ profit-assist

    /**
     * 分润规则/规则集：domain=rule|rule_set；mode=explain|check|sim；确定性校验 + 试算 + AI 解释。
     * @throws AiExtException
     */
    public function profitAssist(array $raw, array $admin, ?callable $canUse = null): array
    {
        $ctx = $this->contextArray($raw, 'profit');
        $domain = strtolower(AdminExtRules::s($raw['domain'] ?? ($ctx['domain'] ?? ''), 16));
        if (!in_array($domain, ['rule', 'rule_set'], true)) {
            throw new AiExtException('domain 不合法（需为 rule/rule_set）', 400, 'bad_input');
        }
        $mode = $this->normalizeMode($raw, $ctx, 'check', ['explain', 'check', 'sim'], 'mode 不合法（仅支持 explain/check/sim）');
        $id = $this->pickInt($raw, $ctx, 'id');
        $question = $this->questionOf($raw, $ctx);
        $force = $this->forceOf($raw, $ctx);
        $role = $this->guard('admin.profit', $admin, $canUse);

        $fctx = [];
        foreach (['rule', 'rule_set'] as $k) {
            if (isset($ctx[$k]) && is_array($ctx[$k])) $fctx[$k] = $ctx[$k];
        }
        foreach (['sim', 'mer_id', 'order_amount', 'cost_amount', 'cost_module_amount', 'order_cost_amount', 'monthly_orders',
                     'staff_uid', 'staff_ratio_override', 'segment_overrides', 'channel_role_overrides', 'subjects'] as $k) {
            if (array_key_exists($k, $ctx)) $fctx[$k] = $ctx[$k];
        }
        if (isset($fctx['rule_set']['rules']) && is_array($fctx['rule_set']['rules']) && count($fctx['rule_set']['rules']) > 100) {
            $fctx['rule_set']['rules'] = array_slice(array_values($fctx['rule_set']['rules']), 0, 100);
        }
        if (isset($fctx['rule']['items']) && is_array($fctx['rule']['items'])) {
            $fctx['rule']['items'] = array_slice(array_values($fctx['rule']['items']), 0, 30);
        }
        $facts = $this->buildProfitFacts($domain, $mode, $id, $fctx);
        return $this->runTask('admin.profit', (string)$facts['page'], $mode, $domain, $facts, $question, $force, $admin, $role, $id);
    }

    // ================================================================ import-assist

    /**
     * 商品批量导入失败行纠错：rows（原始行或预校验结果行）→ 逐行中文原因+修正建议+可下载修正示例 CSV。
     * @throws AiExtException
     */
    public function importAssist(array $raw, array $admin, ?callable $canUse = null): array
    {
        $ctx = $this->contextArray($raw, 'import');
        $rows = $raw['rows'] ?? ($ctx['rows'] ?? null);
        if (is_string($rows) && trim($rows) !== '') {
            $decoded = json_decode($rows, true);
            $rows = is_array($decoded) ? $decoded : null;
        }
        if (!is_array($rows) || !$rows) {
            throw new AiExtException('请提供待分析的导入行（rows）', 400, 'bad_input');
        }
        $question = $this->questionOf($raw, $ctx);
        $force = $this->forceOf($raw, $ctx);
        $role = $this->guard('admin.import', $admin, $canUse);

        $facts = $this->buildImportFacts(['rows' => $rows]);
        return $this->runTask('admin.import', (string)$facts['page'], 'draft', 'import', $facts, $question, $force, $admin, $role, 0);
    }

    // ================================================================ diag-assist

    /**
     * 支付/对账/分润异常只读诊断：domain=pay|recon|profit。
     * @throws AiExtException
     */
    public function diagAssist(array $raw, array $admin, ?callable $canUse = null): array
    {
        $ctx = $this->contextArray($raw, 'diag');
        $domain = strtolower(AdminExtRules::s($raw['domain'] ?? ($ctx['domain'] ?? ''), 16));
        if (!in_array($domain, AiExtTaskRegistry::DIAG_DOMAINS, true)) {
            throw new AiExtException('domain 不合法（需为 pay/recon/profit）', 400, 'bad_input');
        }
        $mode = $this->normalizeMode($raw, $ctx, 'explain', ['explain', 'suggest'], 'mode 不合法（仅支持 explain/suggest）');
        $question = $this->questionOf($raw, $ctx);
        $force = $this->forceOf($raw, $ctx);
        $role = $this->guard('admin.diag', $admin, $canUse);

        $white = ['alert_id', 'batch_id', 'bill_date', 'status', 'alert_type', 'diff_type', 'keyword', 'start_date', 'end_date', 'limit'];
        $fctx = [];
        foreach ($white as $k) {
            if (array_key_exists($k, $ctx)) $fctx[$k] = $ctx[$k];
            elseif (array_key_exists($k, $raw)) $fctx[$k] = $raw[$k];
        }
        $facts = $this->buildDiagFacts($domain, $fctx);
        $bizId = $domain === 'pay' ? (int)($fctx['alert_id'] ?? 0) : ($domain === 'recon' ? (int)($fctx['batch_id'] ?? 0) : 0);
        return $this->runTask('admin.diag', (string)$facts['page'], $mode, $domain, $facts, $question, $force, $admin, $role, $bizId);
    }

    // ================================================================ help

    /**
     * 页面帮助/全局运营助手：page/route/question/context 白名单 → 操作步骤/去哪找/字段解释/教程深链；静态降级。
     * @throws AiExtException
     */
    public function help(array $raw, array $admin, ?callable $canUse = null): array
    {
        $ctx = $this->contextArray($raw, 'help');
        $pageRaw = AdminExtRules::s($raw['page'] ?? ($ctx['page'] ?? ''), 80);
        $routeRaw = AdminExtRules::s($raw['route'] ?? ($ctx['route'] ?? ''), 160);
        if ($routeRaw !== '' && !preg_match('#^/?[A-Za-z0-9_\-/\.]{1,160}$#', $routeRaw)) {
            throw new AiExtException('route 不合法', 400, 'bad_input');
        }
        $question = $this->questionOf($raw, $ctx);
        $error = AdminExtRules::s($raw['error'] ?? ($ctx['error'] ?? ''), 120);
        $mode = $this->normalizeMode($raw, $ctx, 'explain', ['explain', 'suggest'], 'mode 不合法（仅支持 explain/suggest）');
        $force = $this->forceOf($raw, $ctx);
        $role = $this->guard('admin.help', $admin, $canUse);

        $facts = $this->buildHelpFacts(['page' => $pageRaw, 'route' => $routeRaw, 'question' => $question, 'error' => $error]);
        return $this->runTask('admin.help', (string)$facts['page'], $mode, 'help', $facts, $question, $force, $admin, $role, 0);
    }

    // ================================================================ feedback

    /**
     * 采纳/反馈回填（仅回填 AI 审计表 eb_meishida_ai_task_log；不写业务表）。
     * body: {trace_id, event: adopted|override|copy|useless, reason?}
     * @throws AiExtException
     */
    public function feedback(array $raw, array $admin, ?callable $canUse = null): array
    {
        $traceId = trim((string)($raw['trace_id'] ?? ''));
        if (!preg_match('/^aigw_\d{8}_[a-f0-9]{12}$/', $traceId)) {
            throw new AiExtException('trace_id 不合法', 400, 'bad_input');
        }
        $event = strtolower(trim((string)($raw['event'] ?? '')));
        if (!isset(self::FEEDBACK_EVENTS[$event])) {
            throw new AiExtException('event 不合法（adopted/override/copy/useless）', 400, 'bad_input');
        }
        $reason = AiPiiGuard::safeText(trim((string)($raw['reason'] ?? '')), 200);

        $role = $this->resolveRole($admin);
        if (empty($role['allowed'])) {
            throw new AiExtException('当前账号不在后台 AI 助手灰度范围', 403, 'role_not_allowed', ['enabled' => false, 'reason' => 'role_not_allowed']);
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
        if (!$can(AiExtTaskRegistry::TASK_NODE['admin.help'])) {
            throw new AiExtException('当前账号没有该 AI 扩展助手权限', 403, 'no_permission', ['enabled' => false, 'reason' => 'no_permission']);
        }

        try {
            if (is_callable($this->traceLookup)) {
                $row = ($this->traceLookup)($traceId);
            } else {
                $row = (new AiTaskLogRepository())->findByTraceId($traceId);
            }
        } catch (\Throwable $e) {
            throw new AiExtException('审计记录读取异常，请稍后重试', 500, 'audit_error');
        }
        if (!is_array($row)) {
            throw new AiExtException('未找到对应的 AI 调用记录（trace_id）', 404, 'not_found');
        }
        $rowTask = (string)($row['task'] ?? '');
        if (!in_array($rowTask, self::TASKS, true)) {
            throw new AiExtException('该记录不属于 AI 扩展助手任务，不能回填', 400, 'bad_input');
        }
        if (!$can(AiExtTaskRegistry::TASK_NODE[$rowTask])) {
            throw new AiExtException('当前账号没有该任务权限，不能回填该记录', 403, 'no_permission', ['enabled' => false, 'reason' => 'no_permission', 'task' => $rowTask]);
        }

        [$adopted, $action, $score] = self::FEEDBACK_EVENTS[$event];
        try {
            $gw = $this->makeGateway();
            $r1 = $gw->markAdopted($traceId, $adopted, $action);
            $r2 = $gw->feedback($traceId, $score, $reason);
        } catch (\Throwable $e) {
            throw new AiExtException('反馈记录失败，请稍后重试', 500, 'audit_error');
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

    // ================================================================ 内部：鉴权/入参/网关

    /**
     * @return array role info ['allowed'=>bool,'is_super'=>bool,'is_agent'=>bool,'roles'=>array,'label'=>string,'audit_role'=>string]
     * @throws AiExtException
     */
    private function guard(string $task, array $admin, ?callable $canUse): array
    {
        $role = $this->resolveRole($admin);
        if (empty($role['allowed'])) {
            throw new AiExtException('当前账号不在后台 AI 助手灰度范围（仅超管与每食达运营）', 403, 'role_not_allowed', [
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
        if (!$can(AiExtTaskRegistry::TASK_NODE[$task])) {
            throw new AiExtException('当前账号没有该 AI 扩展助手权限', 403, 'no_permission', [
                'enabled' => false, 'reason' => 'no_permission', 'task' => $task,
            ]);
        }
        if ($this->cfg(self::GATEWAY_SWITCH) !== '1') {
            throw new AiExtException('AI 助手总开关未启用，请联系平台管理员', 403, 'switch_off', [
                'enabled' => false, 'reason' => 'gateway_off', 'task' => $task,
            ]);
        }
        if ($this->cfg(AiExtTaskRegistry::TASK_SWITCH[$task]) !== '1') {
            throw new AiExtException('该 AI 扩展助手未启用，请联系平台管理员', 403, 'switch_off', [
                'enabled' => false, 'reason' => 'task_off', 'task' => $task,
            ]);
        }
        return $role;
    }

    /**
     * 统一任务执行：网关（开关/限流/预算/缓存/脱敏/审计/降级）→ compose。
     * @throws AiExtException
     */
    private function runTask(string $task, string $page, string $mode, string $domain, array $facts, string $question, bool $force, array $admin, array $role, int $bizId): array
    {
        $adminId = (int)($admin['admin_id'] ?? 0);
        $auditRole = $this->auditRole($role);
        // 以本次请求为准（factsBuilder 注入/缓存事实可能带默认 mode/page）
        $facts['mode'] = $mode;
        $facts['page'] = $page;
        if (!isset($facts['domain']) || $facts['domain'] === '') $facts['domain'] = $domain;
        $input = [
            'task' => $task,
            'page' => $page,
            'mode' => $mode,
            'domain' => $domain,
            'context' => $facts,
            'question' => $question,
            'force_refresh' => $force,
        ];
        $ctx = [
            'subject_type' => 'admin',
            'subject_id' => (string)$adminId,
            'principal_key' => 'admin:' . $adminId,
            'role' => $auditRole,
            'biz_type' => str_replace('.', '_', $task),
            'biz_id' => max(0, $bizId),
            'force_refresh' => $force,
        ];

        try {
            $handler = new AdminExtAssistHandler();
        } catch (\Throwable $e) {
            $handler = null;
        }
        try {
            $gw = $this->makeGateway();
        } catch (\Throwable $e) {
            $data = $this->fallbackData($task, $facts, $mode);
            return $this->composeSafe($task, $facts, $data, ['trace_id' => '', 'degraded' => true, 'cached' => false, 'degraded_reason' => 'internal_error']);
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
                throw new AiExtException('AI 扩展助手未启用，请联系平台管理员', 403, 'switch_off', ['enabled' => false, 'reason' => 'switch_off', 'task' => $task]);
            }
            if ($code === 'role_not_allowed') {
                throw new AiExtException('当前账号不在后台 AI 助手灰度范围', 403, 'role_not_allowed', ['enabled' => false, 'reason' => 'role_not_allowed', 'task' => $task]);
            }
            if ($code === 'bad_input') {
                throw new AiExtException('请求参数不合法，请检查后重试', 400, 'bad_input', ['task' => $task]);
            }
            // 其余硬失败（超预算无降级/未预期异常等）→ 规则模板降级，仍 200 可用
            $data = $this->fallbackData($task, $facts, $mode);
            $degraded = true;
            $reason = $code !== '' ? $code : 'error';
        }

        return $this->composeSafe($task, $facts, $data, [
            'trace_id' => $traceId,
            'degraded' => $degraded,
            'cached' => $cached,
            'degraded_reason' => $reason,
        ]);
    }

    private function composeSafe(string $task, array $facts, $data, array $meta): array
    {
        try {
            return AdminExtAssistHandler::compose($task, $facts, is_array($data) ? $data : [], $meta);
        } catch (\Throwable $e) {
            $fallback = $this->fallbackData($task, $facts, (string)($facts['mode'] ?? 'suggest'));
            try {
                return AdminExtAssistHandler::compose($task, $facts, $fallback, [
                    'trace_id' => (string)($meta['trace_id'] ?? ''),
                    'degraded' => true,
                    'cached' => false,
                    'degraded_reason' => 'internal_error',
                ]);
            } catch (\Throwable $e2) {
                return [
                    'task' => $task, 'domain' => (string)($facts['domain'] ?? ''), 'page' => (string)($facts['page'] ?? ''),
                    'mode' => (string)($facts['mode'] ?? 'suggest'),
                    'summary' => 'AI 暂不可用，请人工核对当前页面信息（可稍后重试）。',
                    'explain' => 'AI 暂不可用，请人工核对当前页面信息（可稍后重试）。',
                    'items' => [], 'risks' => [], 'warnings' => [], 'draft' => null,
                    'degraded' => true, 'cached' => false, 'degraded_reason' => 'internal_error',
                    'trace_id' => (string)($meta['trace_id'] ?? ''), 'disclaimer' => AdminExtAssistHandler::DISCLAIMER,
                ];
            }
        }
    }

    private function fallbackData(string $task, array $facts, string $mode): array
    {
        try {
            return AdminExtRules::fallbackFor($task, $facts, $mode);
        } catch (\Throwable $e) {
            return [
                'summary' => 'AI 暂不可用，请人工核对当前页面信息（可稍后重试）。',
                'items' => [['title' => 'AI 暂不可用', 'detail' => '模型或规则服务暂不可用，未生成建议；请人工核对页面事实。', 'suggestion' => '请稍后重试或人工处理。', 'confidence' => null]],
                'risks' => [], 'draft' => null,
            ];
        }
    }

    // ---------------------------------------------------------------- facts 构建（可注入，便于单测）

    private function buildReviewFacts(string $domain, int $id, string $scene, array $ctx): array
    {
        if (is_callable($this->factsBuilder)) {
            return (array)($this->factsBuilder)('review', $domain, $id, $scene, $ctx);
        }
        return AdminExtRules::reviewFacts($domain, $id, $scene, $ctx);
    }

    private function buildProfitFacts(string $domain, string $mode, int $id, array $ctx): array
    {
        if (is_callable($this->factsBuilder)) {
            return (array)($this->factsBuilder)('profit', $domain, $mode, $id, $ctx);
        }
        return AdminExtProfitRules::profitFacts($domain, $mode, $id, $ctx);
    }

    private function buildImportFacts(array $ctx): array
    {
        if (is_callable($this->factsBuilder)) {
            return (array)($this->factsBuilder)('import', $ctx);
        }
        return AdminExtImportRules::importFacts($ctx);
    }

    private function buildDiagFacts(string $domain, array $ctx): array
    {
        if (is_callable($this->factsBuilder)) {
            return (array)($this->factsBuilder)('diag', $domain, $ctx);
        }
        return AdminExtDiagRules::diagFacts($domain, $ctx);
    }

    private function buildHelpFacts(array $ctx): array
    {
        if (is_callable($this->factsBuilder)) {
            return (array)($this->factsBuilder)('help', $ctx);
        }
        return AdminExtHelp::helpFacts($ctx);
    }

    // ---------------------------------------------------------------- 入参归一

    /** 上下文白名单容器：仅接受数组/JSON 对象，限 64KB；去掉 question/force_refresh/domain/id（走专用字段） */
    private function contextArray(array $raw, string $endpoint): array
    {
        $ctx = $raw['context'] ?? [];
        if (is_string($ctx) && trim($ctx) !== '') {
            $decoded = json_decode($ctx, true);
            $ctx = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($ctx)) $ctx = [];
        $json = json_encode($ctx, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json !== false && strlen($json) > self::MAX_BODY_BYTES) {
            throw new AiExtException('请求上下文过大，请缩小分析范围后重试', 400, 'bad_input');
        }
        return $ctx;
    }

    private function normalizeMode(array $raw, array $ctx, string $default, array $allow, string $error): string
    {
        $mode = strtolower(trim((string)($raw['mode'] ?? ($ctx['mode'] ?? ''))));
        if ($mode === '') return $default;
        if (!in_array($mode, $allow, true)) throw new AiExtException($error, 400, 'bad_input');
        return $mode;
    }

    private function questionOf(array $raw, array $ctx): string
    {
        $qRaw = $raw['question'] ?? ($ctx['question'] ?? '');
        if ($qRaw === null || $qRaw === '') return '';
        if (!is_scalar($qRaw)) throw new AiExtException('问题格式不正确', 400, 'bad_input');
        $q = trim((string)preg_replace('/\s+/u', ' ', (string)$qRaw));
        if ($q === '') return '';
        if (mb_strlen($q) > self::MAX_QUESTION) {
            throw new AiExtException('问题最多 ' . self::MAX_QUESTION . ' 字', 400, 'bad_input');
        }
        if (AiPiiGuard::scanPii($q)) {
            throw new AiExtException('问题中请勿包含手机号、证件号、链接、微信号等敏感信息', 400, 'bad_input');
        }
        return $q;
    }

    private function forceOf(array $raw, array $ctx): bool
    {
        return !empty($raw['force_refresh']) || !empty($ctx['force_refresh']);
    }

    private function pickInt(array $raw, array $ctx, string $key): int
    {
        $v = $raw[$key] ?? ($ctx[$key] ?? 0);
        if ($v === null || $v === '') return 0;
        if (!is_numeric($v)) throw new AiExtException($key . ' 必须为数字', 400, 'bad_input');
        return max(0, (int)$v);
    }

    private function domainForPage(string $task, string $page): string
    {
        if ($task === 'admin.review') return AiExtTaskRegistry::PAGE_REVIEW_DOMAIN[$page] ?? 'after_sale';
        if ($task === 'admin.profit') return AiExtTaskRegistry::PAGE_PROFIT_DOMAIN[$page] ?? 'rule';
        if ($task === 'admin.diag') return AiExtTaskRegistry::PAGE_DIAG_DOMAIN[$page] ?? 'pay';
        if ($task === 'admin.import') return 'import';
        return 'help';
    }

    // ---------------------------------------------------------------- 角色/预算/网关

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
        return new AiGateway(null, AiExtTaskRegistry::tasks());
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
}
