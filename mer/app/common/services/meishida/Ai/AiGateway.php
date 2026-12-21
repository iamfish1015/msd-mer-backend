<?php
// +----------------------------------------------------------------------
// | 每食达 · AiGateway（W6 · 统一 AI 网关骨架）
// | 入口：run(task, input, ctx) → {ok, data, meta, degraded, error, gateway_version}
// |
// | 统一能力：
// |   开关（新任务总闸 msd_ai_gateway_enabled + 分任务开关；P0 join.review 走既有开关且不要求总闸）
// |   限流/配额/日预算（¥ 上限可配 + 按 tokens 成本估算）→ 缓存 → 模型（复用 P0 AiAssistModelClient）
// |   → JSON 解析/校验 → 出参脱敏 → 统一降级（规则+模板 fallback）→ 统一审计（eb_meishida_ai_task_log）
// |   → 统一信封与错误码；PII 出站闸门；缓存按脱敏输入哈希。
// |
// | 边界：AI 只建议/草拟，不自动提交/发送/审批；不写业务表；不存明文 PII/密钥；失败可降级不阻断。
// | 依赖注入（$deps）：config(callable)、cache(对象 get/set/delete/incr)、audit(对象 write/…)、
// |   clock(callable)、model_factory(callable)、join_runner(callable|null)。生产默认由 AiGatewayRuntime 提供。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\Ai;

use app\common\services\meishida\AiJargonSanitizer;

class AiGateway
{
    const VERSION = 'gateway-1.0';
    const ENVELOPE_VERSION = 'gw-v1';
    const MAX_AUDIT_RESULT_BYTES = 16000;

    const CACHE_PREFIX = 'msd_ai_gw_cache_';
    const RL_PREFIX = 'msd_ai_gw_rl_';
    const CALLS_PREFIX = 'msd_ai_gw_calls_';
    const BUDGET_PREFIX = 'msd_ai_gw_budget_';

    /** @var array<string,array> */
    private $tasks = [];
    /** @var array */
    private $deps;

    /**
     * @param array|null $deps 依赖注入；null 时使用 AiGatewayRuntime::defaultDeps()（生产/集成）
     * @param array $tasks 额外/覆盖任务定义（task=>def）
     */
    public function __construct(?array $deps = null, array $tasks = [])
    {
        $this->deps = $deps !== null ? $deps : AiGatewayRuntime::defaultDeps();
        $this->tasks = AiTaskRegistry::builtin();
        foreach ($tasks as $task => $def) {
            $this->registerTask((string)$task, (array)$def);
        }
    }

    // ================================================================ 注册/查询

    public function registerTask(string $task, array $def): void
    {
        $this->tasks[$task] = AiTaskRegistry::normalize($task, $def);
    }

    /** @return array<string,array> */
    public function tasks(): array
    {
        return $this->tasks;
    }

    public function task(string $task): ?array
    {
        return $this->tasks[$task] ?? null;
    }

    /** 运维只读：各任务开关状态（不调用模型） */
    public function switchState(): array
    {
        $out = [];
        $global = $this->cfg(AiTaskRegistry::GLOBAL_SWITCH);
        foreach ($this->tasks as $task => $def) {
            $tv = $this->cfg($def['switch_key']);
            $enabled = $tv === '1' && (!empty($def['global_switch']) ? $global === '1' : true);
            $out[$task] = [
                'switch_key' => $def['switch_key'],
                'global_switch' => (bool)$def['global_switch'],
                'global_value' => $global,
                'task_value' => $tv,
                'enabled' => $enabled,
                'status' => $def['status'],
                'delegate' => $def['delegate'] ?? null,
            ];
        }
        return $out;
    }

    /** 运维只读：预算/调用量快照（不消耗配额） */
    public function budgetState(): array
    {
        $day = date('Ymd', $this->now());
        return [
            'day' => $day,
            'budget_limit_cny' => $this->budgetLimit(),
            'budget_spent_cny' => round($this->budgetSpent($day), 6),
            'daily_cap' => $this->dailyCap(),
            'calls_today' => (int)$this->cacheGet(self::CALLS_PREFIX . $day, 0),
            'price_in_per_m' => $this->priceIn(),
            'price_out_per_m' => $this->priceOut(),
            'gateway_enabled' => $this->cfg(AiTaskRegistry::GLOBAL_SWITCH),
        ];
    }

    // ================================================================ 主入口

    /**
     * 执行一个 AI 任务（统一出口）。
     * 任何异常/降级均返回结构化信封，不抛异常（除非参数/依赖严重损坏）。
     *
     * @param string $task 任务键（如 join.review / join.guide / product.copy）
     * @param array $input 任务入参（业务白名单字段；敏感明文由各任务 builder 避免/网关脱敏）
     * @param array $ctx 上下文：subject_type/subject_id/role/principal_key/principal_account/biz_type/biz_id/request_id/force_refresh
     * @return array{ok:bool,data:mixed,meta:array,degraded:bool,error:?array,gateway_version:string}
     */
    public function run(string $task, array $input = [], array $ctx = []): array
    {
        $t0 = microtime(true);
        $now = $this->now();
        $day = date('Ymd', $now);
        $traceId = $this->newTraceId($now);

        $def = $this->tasks[$task] ?? null;
        if ($def === null) {
            try {
                $def = AiTaskRegistry::normalize($task, ['status' => 'planned', 'switch_key' => AiTaskRegistry::switchKey($task)]);
            } catch (\Throwable $e) {
                // 任务名过长等导致 switch_key 非法：仍返回统一信封并审计（不抛异常）
                $def = ['key' => $task, 'scene' => 'general', 'biz_type' => '', 'prompt_version' => '', 'rule_version' => '', 'template_version' => ''];
            }
            return $this->finish($task, $def, $input, $ctx, $traceId, $day, $t0, [
                'ok' => false, 'data' => null, 'degraded' => true, 'status' => 'error', 'reason' => 'unknown_task',
                'error' => $this->err('unknown_task', '任务未注册', false),
                'audit_result' => ['error' => 'unknown_task'],
            ]);
        }

        try {
            return $this->dispatch($task, $def, $input, $ctx, $traceId, $day, $t0);
        } catch (\Throwable $e) {
            // 最外层兜底：任何未预期异常都转为统一错误信封（不泄露内部细节）
            return $this->finish($task, $def, $input, $ctx, $traceId, $day, $t0, [
                'ok' => false, 'data' => null, 'degraded' => true, 'status' => 'error', 'reason' => 'internal_error',
                'error' => $this->err('internal_error', 'AI 网关内部异常，请稍后重试或按规则人工处理', true),
                'audit_result' => ['error' => 'internal_error'],
            ]);
        }
    }

    private function dispatch(string $task, array $def, array $input, array $ctx, string $traceId, string $day, float $t0): array
    {
        // ---------- 1) 开关检查（fail-safe：未配置/非 '1' = 关）
        if (!$this->switchOn($def)) {
            return $this->finish($task, $def, $input, $ctx, $traceId, $day, $t0, [
                'ok' => false, 'data' => null, 'degraded' => false, 'status' => 'disabled', 'reason' => 'switch_off',
                'error' => $this->err('switch_off', 'AI 助手未启用（' . $def['switch_key'] . '）', false),
                'audit_result' => ['error' => 'switch_off'],
            ]);
        }

        // ---------- 2) 角色白名单（可选二道防线；P0 join.review 由权限节点控制）
        $role = (string)($ctx['role'] ?? '');
        if (!empty($def['roles']) && !in_array($role, $def['roles'], true) && $role !== 'superadmin') {
            return $this->finish($task, $def, $input, $ctx, $traceId, $day, $t0, [
                'ok' => false, 'data' => null, 'degraded' => false, 'status' => 'blocked', 'reason' => 'role_not_allowed',
                'error' => $this->err('role_not_allowed', '当前角色不在该任务白名单内', false),
                'audit_result' => ['error' => 'role_not_allowed'],
            ]);
        }

        // ---------- 3) 委托型任务（join.review → P0）
        if (($def['delegate'] ?? null) === 'p0_assist') {
            return $this->dispatchDelegate($task, $def, $input, $ctx, $traceId, $day, $t0);
        }

        // ---------- 4) 原生任务（注册表 + prompt_builder + validator + degrade）
        return $this->dispatchNative($task, $def, $input, $ctx, $traceId, $day, $t0);
    }

    // ================================================================ 委托型：join.review → P0

    private function dispatchDelegate(string $task, array $def, array $input, array $ctx, string $traceId, string $day, float $t0): array
    {
        // 输入校验（apply_id 必填；其余由 P0 校验）
        $applyId = (int)($input['apply_id'] ?? 0);
        if ($applyId <= 0) {
            return $this->finish($task, $def, $input, $ctx, $traceId, $day, $t0, [
                'ok' => false, 'data' => null, 'degraded' => false, 'status' => 'bad_input', 'reason' => 'bad_input',
                'error' => $this->err('bad_input', '缺少 apply_id', false),
                'audit_result' => ['error' => 'bad_input'],
            ]);
        }

        // 统一日预算总闸（新任务与 P0 共享同一日预算；P0 内部限流仍生效）
        $budget = $this->budgetCheck($day);
        if (!$budget['allowed']) {
            return $this->finish($task, $def, $input, $ctx, $traceId, $day, $t0, [
                'ok' => false, 'data' => null, 'degraded' => true, 'status' => 'budget_exceeded', 'reason' => 'budget_exceeded',
                'error' => $this->err('budget_exceeded', '今日 AI 预算已达上限（¥' . $budget['limit'] . '），请明日再试或按规则人工处理', false),
                'audit_result' => ['error' => 'budget_exceeded', 'budget_limit_cny' => $budget['limit'], 'budget_spent_cny' => $budget['spent']],
                'budget_spent' => $budget['spent'],
            ]);
        }

        $runner = $this->deps['join_runner'] ?? null;
        $adapter = new JoinReviewTask(is_callable($runner) ? $runner : null);
        $res = $adapter->run($input, $ctx);
        $metaIn = is_array($res['meta'] ?? null) ? $res['meta'] : [];

        // P0 响应异常（不存在/处理器异常/关开关）
        if (empty($res['ok'])) {
            $code = (string)($res['error']['code'] ?? 'handler_error');
            $status = $this->statusForCode($code);
            $degraded = !in_array($code, ['switch_off', 'bad_input'], true);
            return $this->finish($task, $def, $input, $ctx, $traceId, $day, $t0, [
                'ok' => false, 'data' => null, 'degraded' => $degraded, 'status' => $status, 'reason' => $code,
                'error' => $res['error'] ?: $this->err($code, 'AI 处理失败', true),
                'adapter' => 'p0_assist',
                'audit_result' => ['error' => $code],
            ]);
        }

        $p0 = $res['data'];
        $tokensIn = (int)($metaIn['tokens_in'] ?? 0);
        $tokensOut = (int)($metaIn['tokens_out'] ?? 0);
        $cost = $this->estimateCost($tokensIn, $tokensOut);
        $modelCalled = !empty($metaIn['model_called']);
        $cached = !empty($metaIn['cached']);
        $spentAfter = $this->budgetSpent($day);
        if ($modelCalled) {
            // 统计/预算：P0 已实际调用模型 → 计入网关日预算与调用计数
            $spentAfter = $this->addBudget($day, $cost);
            $this->cacheIncr(self::CALLS_PREFIX . $day, $this->ttlDay());
        }
        $degraded = !empty($res['degraded']);
        $fallback = (string)($metaIn['fallback_reason'] ?? '');
        $error = $degraded
            ? ($res['error'] ?: $this->err($fallback !== '' ? $fallback : 'degraded', 'AI 暂不可用，已展示规则清单与模板话术', true))
            : null;

        return $this->finish($task, $def, $input, $ctx, $traceId, $day, $t0, [
            'ok' => true,
            'data' => $p0,
            'degraded' => $degraded,
            'status' => $degraded ? 'degraded' : 'ok',
            'reason' => $degraded ? ($fallback !== '' ? $fallback : 'degraded') : '',
            'error' => $error,
            'adapter' => 'p0_assist',
            'provider' => (string)($metaIn['provider'] ?? ''),
            'model' => (string)($metaIn['model'] ?? ''),
            'tokens_in' => $tokensIn,
            'tokens_out' => $tokensOut,
            'latency_ms' => (int)($metaIn['latency_ms'] ?? 0),
            'cached' => $cached,
            'model_called' => $modelCalled,
            'cost_cny' => $cost,
            'external_ref' => (string)($metaIn['assist_id'] ?? ($p0['assist_id'] ?? '')),
            'budget_spent' => $spentAfter,
            'audit_result' => $this->joinSummary($p0),
        ]);
    }

    /** join.review 的 task log 紧凑摘要（完整结果仍在 eb_meishida_ai_assist_log；不重复存大 JSON、不含 PII） */
    private function joinSummary(array $p0): array
    {
        $metaIn = is_array($p0['meta'] ?? null) ? $p0['meta'] : [];
        $scripts = is_array($p0['scripts'] ?? null) ? $p0['scripts'] : [];
        return [
            'adapter' => 'p0_assist',
            'assist_id' => (string)($p0['assist_id'] ?? ''),
            'verdict' => (string)($p0['verdict'] ?? ''),
            'verdict_text' => (string)($p0['verdict_text'] ?? ''),
            'verdict_reason' => AiPiiGuard::safeText((string)($p0['verdict_reason'] ?? ''), 160),
            'confidence' => (float)($p0['confidence'] ?? 0),
            'confidence_label' => (string)($p0['confidence_label'] ?? ''),
            'manual_review' => !empty($p0['manual_review']),
            'degraded' => !empty($p0['degraded']),
            'fallback_reason' => (string)($p0['fallback_reason'] ?? ''),
            'checklist_count' => is_array($p0['checklist'] ?? null) ? count($p0['checklist']) : 0,
            'risk_count' => is_array($p0['risks'] ?? null) ? count($p0['risks']) : 0,
            'return_items' => array_values(array_map('strval', is_array($p0['return_items'] ?? null) ? $p0['return_items'] : [])),
            'return_template' => (string)($scripts['return']['template_id'] ?? ''),
            'reject_template' => (string)($scripts['reject']['template_id'] ?? ''),
            'cached' => !empty($metaIn['cached']) || !empty($p0['cached']),
            'model' => (string)($metaIn['model'] ?? ($p0['model'] ?? '')),
            'provider' => (string)($metaIn['provider'] ?? ''),
            'tokens_in' => (int)($metaIn['tokens_in'] ?? 0),
            'tokens_out' => (int)($metaIn['tokens_out'] ?? 0),
            'latency_ms' => (int)($metaIn['latency_ms'] ?? 0),
            'prompt_version' => (string)($metaIn['prompt_version'] ?? ''),
            'rule_version' => (string)($metaIn['rule_version'] ?? ''),
            'template_version' => (string)($metaIn['template_version'] ?? ''),
        ];
    }

    // ================================================================ 原生任务：统一管线

    private function dispatchNative(string $task, array $def, array $input, array $ctx, string $traceId, string $day, float $t0): array
    {
        // 任务级 handler 类（如 guide.explain → GuideExplainHandler）：注入 prompt_builder/validator/degrade/input_validator
        $def = $this->withHandler($def);
        $promptBuilder = $def['prompt_builder'] ?? null;
        if (!is_callable($promptBuilder)) {
            // planned 任务尚未接入 handler：不调模型、不降级伪造结果
            return $this->finish($task, $def, $input, $ctx, $traceId, $day, $t0, [
                'ok' => false, 'data' => null, 'degraded' => true, 'status' => 'error', 'reason' => 'task_not_implemented',
                'error' => $this->err('task_not_implemented', '任务尚未接入网关（planned）；请按 ADAPTER.md 注册 prompt_builder/validator/degrade', false),
                'audit_result' => ['error' => 'task_not_implemented'],
            ]);
        }

        // 任务级输入校验（可选）
        if (isset($def['input_validator']) && is_callable($def['input_validator'])) {
            try {
                $def['input_validator']($input, $ctx);
            } catch (\Throwable $e) {
                return $this->finish($task, $def, $input, $ctx, $traceId, $day, $t0, [
                    'ok' => false, 'data' => null, 'degraded' => false, 'status' => 'bad_input', 'reason' => 'bad_input',
                    'error' => $this->err('bad_input', AiPiiGuard::safeText($e->getMessage(), 160), false),
                    'audit_result' => ['error' => 'bad_input'],
                ]);
            }
        }

        // ---------- 脱敏入参副本（PII 不出站；builder 只能看到脱敏后的 input）
        $safeInput = AiPiiGuard::redactDeep($input);
        $cacheKey = $this->cacheKey($task, $def, $safeInput);
        $force = !empty($ctx['force_refresh']) || !empty($input['force_refresh']);
        $cacheTtl = (int)($def['cache_ttl'] ?? 0);

        // ---------- 缓存命中（非强制刷新）：不调模型、不计配额/预算；仍写审计（is_cached=1）
        if (!$force && $cacheTtl > 0) {
            $cached = $this->cacheGet($cacheKey);
            if (is_array($cached) && array_key_exists('data', $cached)) {
                return $this->cachedOutcome($task, $def, $input, $ctx, $traceId, $day, $t0, $cached, false, 'ok', '');
            }
        }

        // ---------- 构建 Prompt（可能抛异常 → 视为 bad_input/degrade）；并做 PII 出站闸门
        try {
            $rawMessages = $promptBuilder($safeInput, $ctx, $def);
            $messages = $this->normalizeMessages($rawMessages);
            $messages = $this->hardenJargon($messages);
            if (empty($messages)) throw new \InvalidArgumentException('prompt_builder 返回空消息');
        } catch (\Throwable $e) {
            return $this->fallbackOutcome($task, $def, $input, $ctx, $traceId, $day, $t0, 'internal_error', '提示词构建失败：' . AiPiiGuard::safeText($e->getMessage(), 120), true);
        }
        $pii = AiPiiGuard::scanPii((string)json_encode($messages, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        if ($pii) {
            return $this->fallbackOutcome($task, $def, $input, $ctx, $traceId, $day, $t0, 'pii_guard', '出站内容命中 PII 保护（' . implode(',', $pii) . '），已阻止调用模型', true);
        }

        // ---------- 限流/配额/预算检查（仅模型路径；缓存命中已在上面返回）
        $principal = $this->principalKey($ctx);
        $limitCode = $this->checkLimits($task, $def, $principal, $day);
        if ($limitCode !== '') {
            $cached = $cacheTtl > 0 ? $this->cacheGet($cacheKey) : null;
            if (is_array($cached) && array_key_exists('data', $cached)) {
                // 有缓存：返回缓存结果（不调模型）；记录限流状态，不计降级
                return $this->cachedOutcome($task, $def, $input, $ctx, $traceId, $day, $t0, $cached, true, $this->statusForCode($limitCode), $limitCode);
            }
            return $this->fallbackOutcome($task, $def, $input, $ctx, $traceId, $day, $t0, $limitCode, $this->limitMessage($limitCode), true);
        }
        // 预占配额/调用计数（与 P0 一致：尝试模型即计数；no_key/超时也计一次请求，防刷）
        $this->reserveCounters($task, $def, $principal, $day);

        // ---------- 调用模型（复用 P0 AiAssistModelClient，不重复实现 key/HTTP）
        $modelCalled = false;
        $provider = '';
        $model = '';
        $tokensIn = 0;
        $tokensOut = 0;
        $latency = 0;
        try {
            $factory = $this->deps['model_factory'] ?? null;
            if (!is_callable($factory)) throw new \RuntimeException('model_factory 未配置');
            $client = $factory([
                'max_tokens' => (int)($def['max_tokens'] ?? 2000),
                'temperature' => (float)($def['temperature'] ?? 0.1),
                'timeout' => (int)($def['timeout'] ?? 20),
                'connect_timeout' => min(3, max(1, (int)($def['timeout'] ?? 20))),
            ]);
            $provider = method_exists($client, 'provider') ? (string)$client->provider() : '';
            $model = method_exists($client, 'model') ? (string)$client->model() : '';
            $call = $client->chat($messages);
        } catch (\Throwable $e) {
            return $this->fallbackOutcome($task, $def, $input, $ctx, $traceId, $day, $t0, 'internal_error', '模型客户端异常：' . AiPiiGuard::safeText($e->getMessage(), 120), true);
        }
        $latency = (int)($call['latency_ms'] ?? 0);
        $tokensIn = (int)($call['tokens_in'] ?? 0);
        $tokensOut = (int)($call['tokens_out'] ?? 0);
        $reason = (string)($call['fallback_reason'] ?? '');
        $modelCalled = !empty($call['ok']) || $reason !== 'no_key';
        $cost = 0.0;
        $spentAfter = $this->budgetSpent($day);
        if ($tokensIn > 0 || $tokensOut > 0) {
            $cost = $this->estimateCost($tokensIn, $tokensOut);
            $spentAfter = $this->addBudget($day, $cost);
        }
        if (empty($call['ok'])) {
            return $this->fallbackOutcome($task, $def, $input, $ctx, $traceId, $day, $t0, ($reason !== '' ? $reason : 'model_error'), '模型不可用：' . ($reason !== '' ? $reason : 'unknown'), true, [
                'provider' => $provider, 'model' => $model, 'tokens_in' => $tokensIn, 'tokens_out' => $tokensOut,
                'latency_ms' => $latency, 'model_called' => $modelCalled, 'cost_cny' => $cost, 'budget_spent' => $spentAfter,
            ]);
        }

        // ---------- 解析/校验/脱敏
        $content = (string)($call['content'] ?? '');
        $baseOpts = [
            'provider' => $provider, 'model' => $model, 'tokens_in' => $tokensIn, 'tokens_out' => $tokensOut,
            'latency_ms' => ($latency > 0 ? $latency : (int)round((microtime(true) - $t0) * 1000)),
            'model_called' => true, 'cost_cny' => $cost, 'budget_spent' => $spentAfter,
        ];
        if (($def['json'] ?? true) === false) {
            $data = AiPiiGuard::redactDeep($content);
        } else {
            $decoded = $this->decodeModelJson($content);
            if ($decoded === null) {
                return $this->fallbackOutcome($task, $def, $input, $ctx, $traceId, $day, $t0, 'bad_json', '模型返回非合法 JSON，已降级', true, $baseOpts);
            }
            if (isset($def['validator']) && is_callable($def['validator'])) {
                try {
                    $data = $def['validator']($decoded, $safeInput, $ctx);
                    if ($data === null) throw new \RuntimeException('validator 返回空');
                } catch (\Throwable $e) {
                    return $this->fallbackOutcome($task, $def, $input, $ctx, $traceId, $day, $t0, 'invalid_output', '模型输出校验失败：' . AiPiiGuard::safeText($e->getMessage(), 120), true, $baseOpts);
                }
            } else {
                $data = $decoded;
            }
            $data = AiPiiGuard::redactDeep($data);
        }

        // ---------- 写缓存（仅成功）+ 审计 + 信封
        if ($cacheTtl > 0 && $this->cacheSet($cacheKey, [
            'data' => $data, 'provider' => $provider, 'model' => $model,
            'prompt_version' => (string)($def['prompt_version'] ?? ''), 'generated_at' => date('Y-m-d H:i:s', $this->now()),
        ], $cacheTtl)) {
            // 写入成功与否不影响本次返回
        }
        return $this->finish($task, $def, $input, $ctx, $traceId, $day, $t0, array_merge($baseOpts, [
            'ok' => true, 'data' => $data, 'degraded' => false, 'status' => 'ok', 'reason' => '', 'error' => null,
            'cached' => false, 'budget_spent' => $spentAfter,
        ]));
    }

    // ================================================================ 结果收口：缓存 / 降级 / 统一 finish

    /** 缓存命中（或限流时回缓存）收口 */
    private function cachedOutcome(string $task, array $def, array $input, array $ctx, string $traceId, string $day, float $t0, array $cached, bool $rateLimited, string $status, string $reason): array
    {
        $data = AiPiiGuard::redactDeep($cached['data']);
        return $this->finish($task, $def, $input, $ctx, $traceId, $day, $t0, [
            'ok' => true,
            'data' => $data,
            'degraded' => false,
            'status' => $status,
            'reason' => $reason,
            'error' => null,
            'provider' => (string)($cached['provider'] ?? ''),
            'model' => (string)($cached['model'] ?? ''),
            'tokens_in' => 0,
            'tokens_out' => 0,
            'latency_ms' => null,
            'cached' => true,
            'model_called' => false,
            'cost_cny' => 0.0,
            'rate_limited' => $rateLimited,
            'audit_result' => $this->auditResultFor($data),
        ]);
    }

    /**
     * 统一降级出口：尝试规则+模板 fallback；有 fallback → ok=true/degraded=true；否则 ok=false/degraded=true。
     * @param array $opts 覆盖项（provider/model/tokens/latency/model_called/cost/budget_spent 等）
     */
    private function fallbackOutcome(string $task, array $def, array $input, array $ctx, string $traceId, string $day, float $t0, string $code, string $message, bool $degraded, array $opts = []): array
    {
        $status = $this->statusForCode($code);
        $fb = $this->resolveFallback($def, AiPiiGuard::redactDeep($input), $ctx, $code);
        $error = $this->err($code, $message, $this->isRetryable($code));
        $isLimit = in_array($code, ['rate_limited', 'quota_exceeded', 'global_cap_exceeded', 'budget_exceeded'], true);
        if ($fb['available']) {
            $data = AiPiiGuard::redactDeep($fb['data']);
            return $this->finish($task, $def, $input, $ctx, $traceId, $day, $t0, array_merge([
                'ok' => true,
                'data' => $data,
                'degraded' => $degraded,
                'status' => $status,
                'reason' => $code,
                'error' => $error,
                'rate_limited' => $isLimit,
                'audit_result' => ['fallback' => true, 'degrade_reason' => $code, 'data' => $data],
            ], $opts));
        }
        return $this->finish($task, $def, $input, $ctx, $traceId, $day, $t0, array_merge([
            'ok' => false,
            'data' => null,
            'degraded' => $degraded,
            'status' => $status,
            'reason' => $code,
            'error' => $error,
            'rate_limited' => $isLimit,
            'audit_result' => ['fallback' => false, 'degrade_reason' => $code, 'error' => ['code' => $code, 'message' => $message]],
        ], $opts));
    }

    /**
     * 统一收口：构建 meta → 写审计（失败不阻断）→ 返回信封。
     */
    private function finish(string $task, array $def, array $input, array $ctx, string $traceId, string $day, float $t0, array $o): array
    {
        // 统一出口兜底清洗：模型/降级文本里的内部字段名、配置键、开发说明统一转业务中文
        if (array_key_exists('data', $o) && $o['data'] !== null) {
            $o['data'] = AiJargonSanitizer::cleanOutcome($o['data']);
        }
        if (isset($o['error']) && is_array($o['error']) && isset($o['error']['message'])) {
            $o['error']['message'] = AiJargonSanitizer::cleanError((string)$o['error']['message']);
        }
        $now = $this->now();
        $latency = (array_key_exists('latency_ms', $o) && $o['latency_ms'] !== null)
            ? (int)$o['latency_ms']
            : (int)round((microtime(true) - $t0) * 1000);
        $meta = [
            'trace_id' => $traceId,
            'task' => $task,
            'envelope_version' => self::ENVELOPE_VERSION,
            'gateway_version' => self::VERSION,
            'status' => (string)($o['status'] ?? 'ok'),
            'provider' => (string)($o['provider'] ?? ''),
            'model' => (string)($o['model'] ?? ''),
            'prompt_version' => (string)($def['prompt_version'] ?? ''),
            'rule_version' => (string)($def['rule_version'] ?? ''),
            'template_version' => (string)($def['template_version'] ?? ''),
            'tokens_in' => (int)($o['tokens_in'] ?? 0),
            'tokens_out' => (int)($o['tokens_out'] ?? 0),
            'latency_ms' => max(0, $latency),
            'cached' => !empty($o['cached']),
            'is_cached' => !empty($o['cached']),
            'degraded' => !empty($o['degraded']),
            'degrade_reason' => (string)($o['reason'] ?? ''),
            'rate_limited' => !empty($o['rate_limited']),
            'cost_cny' => round((float)($o['cost_cny'] ?? 0.0), 6),
            'budget_day' => $day,
            'budget_limit_cny' => $this->budgetLimit(),
            'budget_spent_cny' => round((float)($o['budget_spent'] ?? $this->budgetSpent($day)), 6),
            'model_called' => !empty($o['model_called']),
            'adapter' => (string)($o['adapter'] ?? ''),
            'external_ref' => (string)($o['external_ref'] ?? ''),
            'audit_id' => 0,
            'task_log_id' => 0,
            'generated_at' => date('Y-m-d H:i:s', $now),
        ];
        $auditId = $this->writeAudit($task, $def, $input, $ctx, $traceId, $meta, $o);
        $meta['audit_id'] = $auditId;
        $meta['task_log_id'] = $auditId;
        return [
            'ok' => (bool)($o['ok'] ?? false),
            'data' => $o['data'] ?? null,
            'meta' => $meta,
            'degraded' => !empty($o['degraded']),
            'error' => $o['error'] ?? null,
            'gateway_version' => self::VERSION,
        ];
    }

    private function writeAudit(string $task, array $def, array $input, array $ctx, string $traceId, array $meta, array $o): int
    {
        try {
            $audit = $this->deps['audit'] ?? null;
            if (!$audit || !method_exists($audit, 'write')) return 0;
            $result = $o['audit_result'] ?? null;
            if ($result === null) {
                $result = $o['data'] ?? null;
                if ($result !== null && !is_array($result)) $result = ['value' => $result];
                if (is_array($result)) $result = $this->auditResultFor($result);
            }
            $bizType = (string)($ctx['biz_type'] ?? ($def['biz_type'] ?? ''));
            $bizId = (int)($ctx['biz_id'] ?? (($task === 'join.review') ? (int)($input['apply_id'] ?? 0) : 0));
            $subjectType = (string)($ctx['subject_type'] ?? 'system');
            $subjectId = (string)($ctx['subject_id'] ?? '0');
            $row = [
                'trace_id' => $traceId,
                'task' => $task,
                'scene' => (string)($def['scene'] ?? ''),
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
                'role' => (string)($ctx['role'] ?? ''),
                'biz_type' => $bizType,
                'biz_id' => $bizId,
                'provider' => $meta['provider'],
                'model' => $meta['model'],
                'prompt_version' => $meta['prompt_version'],
                'rule_version' => $meta['rule_version'],
                'template_version' => $meta['template_version'],
                'status' => $meta['status'],
                'degraded' => $meta['degraded'] ? 1 : 0,
                'degrade_reason' => $meta['degrade_reason'],
                'is_cached' => $meta['is_cached'] ? 1 : 0,
                'model_called' => $meta['model_called'] ? 1 : 0,
                'latency_ms' => $meta['latency_ms'],
                'tokens_in' => $meta['tokens_in'],
                'tokens_out' => $meta['tokens_out'],
                'cost_cny' => $meta['cost_cny'],
                'budget_day' => $meta['budget_day'],
                'input_digest' => substr(hash('sha256', AiPiiGuard::canonicalJson($input)), 0, 32),
                'input_preview' => AiPiiGuard::preview($input, 400),
                'result_json' => $result,
                'external_ref' => $meta['external_ref'],
                'adopted' => -1,
                'adopt_action' => '',
                'adopted_at' => null,
                'feedback_score' => 0,
                'feedback_note' => '',
                'feedback_at' => null,
                'create_time' => date('Y-m-d H:i:s', $this->now()),
            ];
            $ret = $audit->write($row);
            if (is_array($ret)) return (int)($ret['id'] ?? 0);
            return (int)$ret;
        } catch (\Throwable $e) {
            // 审计失败不阻断业务（只读日志之外不落明文）
            return 0;
        }
    }

    /** 审计 result_json 压缩（>16KB 时仅存摘要；不含明文 PII） */
    private function auditResultFor($data): array
    {
        if (!is_array($data)) return ['value' => is_scalar($data) ? AiPiiGuard::redactText((string)$data) : null];
        $safe = AiPiiGuard::redactDeep($data);
        $json = json_encode($safe, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false || strlen((string)$json) > self::MAX_AUDIT_RESULT_BYTES) {
            return [
                'truncated' => true,
                'digest' => substr(hash('sha256', (string)$json), 0, 32),
                'bytes' => strlen((string)$json),
                'keys' => array_slice(array_map('strval', array_keys($safe)), 0, 20),
            ];
        }
        return $safe;
    }

    // ================================================================ 反馈 / 采纳回填（预留）

    public function feedback(string $traceId, int $score, string $note = ''): array
    {
        try {
            $audit = $this->deps['audit'] ?? null;
            if (!$audit || !method_exists($audit, 'feedback')) return ['updated' => false, 'reason' => 'audit_unsupported'];
            return $audit->feedback($traceId, $score, AiPiiGuard::safeText($note, 200));
        } catch (\Throwable $e) {
            return ['updated' => false, 'reason' => 'exception'];
        }
    }

    public function feedbackByExternalRef(string $task, string $externalRef, int $score, string $note = ''): array
    {
        try {
            $audit = $this->deps['audit'] ?? null;
            if ($audit && method_exists($audit, 'feedbackByExternalRef')) {
                return $audit->feedbackByExternalRef($task, $externalRef, $score, AiPiiGuard::safeText($note, 200));
            }
            return ['updated' => false, 'reason' => 'audit_unsupported'];
        } catch (\Throwable $e) {
            return ['updated' => false, 'reason' => 'exception'];
        }
    }

    public function markAdopted(string $traceId, int $adopted, string $action = '', string $externalRef = ''): array
    {
        try {
            $audit = $this->deps['audit'] ?? null;
            if (!$audit || !method_exists($audit, 'markAdopted')) return ['updated' => false, 'reason' => 'audit_unsupported'];
            return $audit->markAdopted($traceId, $adopted, $action, $externalRef);
        } catch (\Throwable $e) {
            return ['updated' => false, 'reason' => 'exception'];
        }
    }

    /**
     * 按 external_ref（P0 assist_id）回填采纳：1.0.268 P0 recordDecision 一行挂接用。
     */
    public function markAdoptedByExternalRef(string $task, string $externalRef, int $adopted, string $action = ''): array
    {
        try {
            $audit = $this->deps['audit'] ?? null;
            if (!$audit || !method_exists($audit, 'markAdoptedByExternalRef')) return ['updated' => false, 'reason' => 'audit_unsupported'];
            return $audit->markAdoptedByExternalRef($task, $externalRef, $adopted, $action);
        } catch (\Throwable $e) {
            return ['updated' => false, 'reason' => 'exception'];
        }
    }

    // ================================================================ 开关 / 配额 / 预算 / 缓存

    private function switchOn(array $def): bool
    {
        $taskVal = $this->cfg((string)$def['switch_key']);
        if ($taskVal !== '1') return false;
        if (!empty($def['global_switch'])) {
            return $this->cfg(AiTaskRegistry::GLOBAL_SWITCH) === '1';
        }
        return true;
    }

    public function budgetLimit(): float
    {
        $raw = $this->cfg(AiTaskRegistry::BUDGET_KEY);
        if ($raw === '') return AiTaskRegistry::DEFAULT_DAILY_BUDGET_CNY;
        if (!is_numeric($raw)) return AiTaskRegistry::DEFAULT_DAILY_BUDGET_CNY;
        $v = (float)$raw;
        return $v > 0 ? $v : 0.0; // <=0 表示不限额
    }

    public function dailyCap(): int
    {
        $raw = $this->cfg(AiTaskRegistry::DAILY_CAP_KEY);
        if ($raw === '' || !is_numeric($raw)) return AiTaskRegistry::DEFAULT_DAILY_CAP;
        $v = (int)$raw;
        return $v > 0 ? $v : 0; // <=0 表示不限
    }

    public function priceIn(): float
    {
        $raw = $this->cfg(AiTaskRegistry::PRICE_IN_KEY);
        return is_numeric($raw) && (float)$raw >= 0 ? (float)$raw : AiTaskRegistry::DEFAULT_PRICE_IN_PER_M;
    }

    public function priceOut(): float
    {
        $raw = $this->cfg(AiTaskRegistry::PRICE_OUT_KEY);
        return is_numeric($raw) && (float)$raw >= 0 ? (float)$raw : AiTaskRegistry::DEFAULT_PRICE_OUT_PER_M;
    }

    /** 按 tokens 估算成本（CNY；默认 2 元/百万 in、8 元/百万 out；可配） */
    public function estimateCost(int $tokensIn, int $tokensOut): float
    {
        $cost = ($tokensIn / 1000000.0) * $this->priceIn() + ($tokensOut / 1000000.0) * $this->priceOut();
        return round(max(0.0, $cost), 6);
    }

    private function budgetSpent(string $day): float
    {
        $v = $this->cacheGet(self::BUDGET_PREFIX . $day, 0.0);
        return is_numeric($v) ? round((float)$v, 6) : 0.0;
    }

    private function addBudget(string $day, float $cost): float
    {
        if ($cost <= 0) return $this->budgetSpent($day);
        $key = self::BUDGET_PREFIX . $day;
        $spent = $this->budgetSpent($day) + $cost;
        $this->cacheSet($key, round($spent, 6), $this->ttlDay());
        return round($spent, 6);
    }

    /** @return array{allowed:bool,code:string,limit:float,spent:float} */
    private function budgetCheck(string $day): array
    {
        $limit = $this->budgetLimit();
        $spent = $this->budgetSpent($day);
        $allowed = $limit <= 0 || $spent < $limit;
        return ['allowed' => $allowed, 'code' => $allowed ? '' : 'budget_exceeded', 'limit' => $limit, 'spent' => $spent];
    }

    /** 原生任务限流/配额/预算检查（不预占）；返回错误码或 '' */
    private function checkLimits(string $task, array $def, string $principal, string $day): string
    {
        // 预算
        $b = $this->budgetCheck($day);
        if (!$b['allowed']) return 'budget_exceeded';
        // 全局日调用上限（config）
        $cap = $this->dailyCap();
        if ($cap > 0) {
            $calls = (int)$this->cacheGet(self::CALLS_PREFIX . $day, 0);
            if ($calls >= $cap) return 'global_cap_exceeded';
        }
        if (empty($def['quota']['enforced'])) return '';
        $q = $def['quota'];
        if ((int)($q['per_user_min'] ?? 0) > 0 && (int)$this->cacheGet(self::RL_PREFIX . 'user_min_' . $this->safeKey($task) . '_' . $principal, 0) >= (int)$q['per_user_min']) {
            return 'rate_limited';
        }
        if ((int)($q['per_user_day'] ?? 0) > 0 && (int)$this->cacheGet(self::RL_PREFIX . 'user_day_' . $this->safeKey($task) . '_' . $principal . '_' . $day, 0) >= (int)$q['per_user_day']) {
            return 'quota_exceeded';
        }
        if ((int)($q['per_task_day'] ?? 0) > 0 && (int)$this->cacheGet(self::RL_PREFIX . 'task_day_' . $this->safeKey($task) . '_' . $day, 0) >= (int)$q['per_task_day']) {
            return 'quota_exceeded';
        }
        if ((int)($q['global_day'] ?? 0) > 0 && (int)$this->cacheGet(self::RL_PREFIX . 'global_day_' . $day, 0) >= (int)$q['global_day']) {
            return 'global_cap_exceeded';
        }
        return '';
    }

    /** 预占限流/配额/全局调用计数（仅在即将调用模型时） */
    private function reserveCounters(string $task, array $def, string $principal, string $day): void
    {
        $ttlDay = $this->ttlDay();
        $this->cacheIncr(self::CALLS_PREFIX . $day, $ttlDay);
        if (empty($def['quota']['enforced'])) return;
        $q = $def['quota'];
        $t = $this->safeKey($task);
        if ((int)($q['per_user_min'] ?? 0) > 0) $this->cacheIncr(self::RL_PREFIX . 'user_min_' . $t . '_' . $principal, 60);
        if ((int)($q['per_user_day'] ?? 0) > 0) $this->cacheIncr(self::RL_PREFIX . 'user_day_' . $t . '_' . $principal . '_' . $day, $ttlDay);
        if ((int)($q['per_task_day'] ?? 0) > 0) $this->cacheIncr(self::RL_PREFIX . 'task_day_' . $t . '_' . $day, $ttlDay);
        if ((int)($q['global_day'] ?? 0) > 0) $this->cacheIncr(self::RL_PREFIX . 'global_day_' . $day, $ttlDay);
    }

    private function limitMessage(string $code): string
    {
        switch ($code) {
            case 'budget_exceeded': return '今日 AI 预算已达上限，已降级；请明日再试或按规则人工处理';
            case 'global_cap_exceeded': return '今日 AI 调用量已达上限，已降级；请明日再试或按规则人工处理';
            case 'quota_exceeded': return '今日该场景 AI 配额已用完，已降级；请明日再试或按规则人工处理';
            case 'rate_limited': return '操作过于频繁，已限流降级；请稍后再试或按规则人工处理';
            default: return 'AI 暂不可用，已降级';
        }
    }

    private function principalKey(array $ctx): string
    {
        if (!empty($ctx['principal_key'])) {
            $raw = (string)$ctx['principal_key'];
        } else {
            $raw = (string)($ctx['subject_type'] ?? 'system') . ':' . (string)($ctx['subject_id'] ?? '0');
        }
        $raw = preg_replace('/[^A-Za-z0-9_.:-]/', '_', $raw);
        return mb_substr((string)$raw, 0, 64) ?: 'system:0';
    }

    private function safeKey(string $s): string
    {
        return preg_replace('/[^A-Za-z0-9_.]/', '_', $s);
    }

    private function ttlDay(): int
    {
        $now = $this->now();
        $tomorrow = strtotime('tomorrow', $now);
        return max(60, (int)$tomorrow - $now);
    }

    private function cacheKey(string $task, array $def, array $safeInput): string
    {
        return self::CACHE_PREFIX . $this->safeKey($task) . '_' . md5(
            AiPiiGuard::canonicalJson($safeInput) . '|' . ($def['prompt_version'] ?? '') . '|' . ($def['rule_version'] ?? '') . '|' . ($def['template_version'] ?? '')
        );
    }

    // ================================================================ 降级 / 解析 / 工具

    /** @return array{available:bool,data:mixed} */
    private function resolveFallback(array $def, array $safeInput, array $ctx, string $code): array
    {
        $d = $def['degrade'] ?? null;
        try {
            if (is_callable($d)) {
                return ['available' => true, 'data' => $d($safeInput, $ctx, $code)];
            }
            if (is_array($d)) {
                if (isset($d['builder']) && is_callable($d['builder'])) {
                    return ['available' => true, 'data' => $d['builder']($safeInput, $ctx, $code)];
                }
                if (array_key_exists('data', $d)) {
                    return ['available' => true, 'data' => $d['data']];
                }
            }
        } catch (\Throwable $e) {
            return ['available' => false, 'data' => null];
        }
        return ['available' => false, 'data' => null];
    }

    /** 解析模型 JSON（容忍 ``` 围栏与前后说明文字；仅接受对象/数组） */
    private function decodeModelJson(string $raw)
    {
        $text = trim($raw);
        if ($text === '') return null;
        $text = preg_replace('/^```(?:json)?\s*/i', '', $text);
        $text = preg_replace('/\s*```$/', '', (string)$text);
        $text = trim((string)$text);
        $direct = json_decode($text, true);
        if (is_array($direct)) return $direct;
        $objStart = strpos($text, '{');
        $arrStart = strpos($text, '[');
        $start = false;
        $open = '';
        $close = '';
        if ($objStart !== false && ($arrStart === false || $objStart < $arrStart)) {
            $start = $objStart; $open = '{'; $close = '}';
        } elseif ($arrStart !== false) {
            $start = $arrStart; $open = '['; $close = ']';
        }
        if ($start === false) return null;
        $end = strrpos($text, $close);
        if ($end === false || $end <= $start) return null;
        $candidate = substr($text, $start, $end - $start + 1);
        $decoded = json_decode($candidate, true);
        return is_array($decoded) ? $decoded : null;
    }

    /** 消息归一化：支持 [['role'=>...,'content'=>...]] 或 ['system'=>..., 'user'=>...] */
    private function normalizeMessages($raw): array
    {
        if (!is_array($raw)) return [];
        $messages = [];
        if (isset($raw['system']) || isset($raw['user'])) {
            if (isset($raw['system']) && trim((string)$raw['system']) !== '') {
                $messages[] = ['role' => 'system', 'content' => (string)$raw['system']];
            }
            if (isset($raw['user']) && trim((string)$raw['user']) !== '') {
                $messages[] = ['role' => 'user', 'content' => (string)$raw['user']];
            }
            return $messages;
        }
        foreach ($raw as $m) {
            if (!is_array($m)) continue;
            $role = (string)($m['role'] ?? 'user');
            if (!in_array($role, ['system', 'user', 'assistant'], true)) $role = 'user';
            $content = $m['content'] ?? '';
            if (is_array($content)) $content = json_encode($content, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (trim((string)$content) === '') continue;
            $messages[] = ['role' => $role, 'content' => (string)$content];
        }
        return $messages;
    }

    /**
     * 给模型消息追加“只输出业务中文 / 禁止字段名与代码词 / 列表不带序号”的硬规范；
     * 作为各任务 prompt 的统一补充，避免遗漏。
     */
    private function hardenJargon(array $messages): array
    {
        if (empty($messages)) return $messages;
        $rule = AiJargonSanitizer::promptRule();
        $appended = false;
        foreach ($messages as $i => $m) {
            if (($m['role'] ?? '') === 'system') {
                $messages[$i]['content'] = (string)$m['content'] . "\n" . $rule;
                $appended = true;
                break;
            }
        }
        if (!$appended) {
            array_unshift($messages, ['role' => 'system', 'content' => $rule]);
        }
        return $messages;
    }

    /**
     * 解析任务定义里的 handler_class（可选）：为未显式提供的钩子注入 handler 方法。
     * 显式提供的 callable prompt_builder/validator/input_validator/degrade 优先（degrade 的静态数组配置不算 callable，会被 handler 覆盖）。
     */
    private function withHandler(array $def): array
    {
        $cls = $def['handler_class'] ?? null;
        if (!is_string($cls) || $cls === '') return $def;
        try {
            if (!class_exists($cls)) return $def;
            $handler = new $cls();
        } catch (\Throwable $e) {
            return $def;
        }
        $map = [
            'input_validator' => 'inputValidator',
            'prompt_builder' => 'promptBuilder',
            'validator' => 'validator',
            'degrade' => 'degrade',
        ];
        foreach ($map as $key => $method) {
            if (!method_exists($handler, $method)) continue;
            if ($key === 'degrade') {
                if (!is_callable($def[$key] ?? null)) $def[$key] = [$handler, $method];
            } elseif (empty($def[$key])) {
                $def[$key] = [$handler, $method];
            }
        }
        return $def;
    }

    private function statusForCode(string $code): string
    {
        switch ($code) {
            case 'budget_exceeded': return 'budget_exceeded';
            case 'quota_exceeded': return 'quota_exceeded';
            case 'rate_limited':
            case 'global_cap_exceeded': return 'rate_limited';
            case 'pii_guard':
            case 'role_not_allowed': return 'blocked';
            case 'bad_input': return 'bad_input';
            case 'not_found':
            case 'handler_error':
            case 'task_not_implemented':
            case 'unknown_task':
            case 'internal_error': return 'error';
            case 'switch_off': return 'disabled';
            default: return 'degraded';
        }
    }

    private function isRetryable(string $code): bool
    {
        return in_array($code, [
            'model_timeout', 'model_network_error', 'model_http_5xx', 'model_http_4xx', 'model_auth_error',
            'model_rate_limited', 'model_bad_response', 'model_empty', 'bad_json', 'invalid_output',
            'rate_limited', 'quota_exceeded', 'global_cap_exceeded', 'budget_exceeded', 'internal_error',
        ], true);
    }

    private function err(string $code, string $message, bool $retryable): array
    {
        return ['code' => $code, 'message' => AiPiiGuard::safeText($message, 200), 'retryable' => $retryable];
    }

    private function newTraceId(int $now): string
    {
        try {
            $rand = bin2hex(random_bytes(6));
        } catch (\Throwable $e) {
            $rand = substr(md5((string)$now . microtime(true) . random_int(1, 999999)), 0, 12);
        }
        return 'aigw_' . date('Ymd', $now) . '_' . $rand;
    }

    private function now(): int
    {
        try {
            $clock = $this->deps['clock'] ?? null;
            if (is_callable($clock)) return (int)$clock();
        } catch (\Throwable $e) {
        }
        return time();
    }

    private function cfg(string $key): string
    {
        try {
            $fn = $this->deps['config'] ?? null;
            if (!is_callable($fn)) return '';
            $v = $fn($key);
            return is_scalar($v) ? trim((string)$v) : '';
        } catch (\Throwable $e) {
            return '';
        }
    }

    private function cacheGet(string $key, $default = null)
    {
        try {
            $c = $this->deps['cache'] ?? null;
            if (!$c || !method_exists($c, 'get')) return $default;
            $v = $c->get($key);
            return $v === null ? $default : $v;
        } catch (\Throwable $e) {
            return $default;
        }
    }

    private function cacheSet(string $key, $value, int $ttl): bool
    {
        try {
            $c = $this->deps['cache'] ?? null;
            if (!$c || !method_exists($c, 'set')) return false;
            return (bool)$c->set($key, $value, $ttl);
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function cacheIncr(string $key, int $ttl): int
    {
        try {
            $c = $this->deps['cache'] ?? null;
            if (!$c) return 0;
            if (method_exists($c, 'incr')) return (int)$c->incr($key, $ttl);
            if (method_exists($c, 'get') && method_exists($c, 'set')) {
                $v = (int)$c->get($key) + 1;
                $c->set($key, $v, $ttl);
                return $v;
            }
            return 0;
        } catch (\Throwable $e) {
            return 0;
        }
    }
}
