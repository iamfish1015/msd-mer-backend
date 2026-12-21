<?php
// +----------------------------------------------------------------------
// | 每食达 · AiGateway（W6）· P0 审核助手适配器（task = join.review）
// | 原则：**不改 P0 现有行为/接口/表/响应**。
// |   - 调用 P0 `AiAssistService::assistJoin()`（P0 内部开关/缓存/限流/模型/降级/`ai_assist_log` 全部保持）；
// |   - P0 返回的 data 原样透传（不裁剪、不改字段、不改写 assist_id）；
// |   - 仅做信封映射（ok/degraded/error/meta）；任务审计由网关双写 `eb_meishida_ai_task_log`（external_ref=assist_id）；
// |   - 可由测试注入 $runner（签名 fn(int $applyId, array $input, array $ctx, bool $force): array）返回 P0 形状 data。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\Ai;

class JoinReviewTask
{
    const TASK = 'join.review';

    /** @var callable|null */
    private $runner;

    public function __construct(?callable $runner = null)
    {
        $this->runner = $runner;
    }

    /**
     * @return array{ok:bool,data:?array,degraded:bool,error:?array,meta:array}
     */
    public function run(array $input, array $ctx): array
    {
        $applyId = (int)($input['apply_id'] ?? 0);
        if ($applyId <= 0) {
            return [
                'ok' => false, 'data' => null, 'degraded' => false,
                'error' => ['code' => 'bad_input', 'message' => '缺少 apply_id'],
                'meta' => [],
            ];
        }
        $force = !empty($input['force_refresh']);
        try {
            if ($this->runner !== null) {
                $p0 = ($this->runner)($applyId, $input, $ctx, $force);
            } else {
                $p0 = $this->runP0($applyId, $ctx, $force);
            }
        } catch (\Throwable $e) {
            $msg = (string)$e->getMessage();
            $class = get_class($e);
            $code = (strpos($class, 'ValidateException') !== false || mb_strpos($msg, '不存在') !== false) ? 'not_found' : 'handler_error';
            return [
                'ok' => false, 'data' => null, 'degraded' => true,
                'error' => ['code' => $code, 'message' => AiPiiGuard::safeText($msg, 160)],
                'meta' => [],
            ];
        }
        if (!is_array($p0)) {
            return [
                'ok' => false, 'data' => null, 'degraded' => true,
                'error' => ['code' => 'handler_error', 'message' => 'P0 返回结构异常'],
                'meta' => [],
            ];
        }
        // P0 开关在网关检查后仍可能被并发关闭（P0 返回 enabled=false）
        if (array_key_exists('enabled', $p0) && $p0['enabled'] === false) {
            return [
                'ok' => false, 'data' => null, 'degraded' => false,
                'error' => ['code' => 'switch_off', 'message' => 'AI 审核助手未启用'],
                'meta' => [],
            ];
        }

        $metaIn = is_array($p0['meta'] ?? null) ? $p0['meta'] : [];
        $degraded = !empty($p0['degraded']);
        $fallback = (string)($p0['fallback_reason'] ?? ($metaIn['fallback_reason'] ?? ''));
        $error = null;
        if ($degraded) {
            $error = [
                'code' => $fallback !== '' ? $fallback : 'degraded',
                'message' => AiPiiGuard::safeText((string)($p0['verdict_reason'] ?? 'AI 暂不可用，已展示规则清单与模板话术，可照常审核'), 160),
            ];
        }
        $cached = !empty($metaIn['cached']) || !empty($p0['cached']);
        $tokensIn = (int)($metaIn['tokens_in'] ?? 0);
        $tokensOut = (int)($metaIn['tokens_out'] ?? 0);
        $latency = (int)($metaIn['latency_ms'] ?? ($p0['latency'] ?? 0));
        $transportReasons = [
            'model_timeout', 'model_network_error', 'model_http_5xx', 'model_http_4xx',
            'model_auth_error', 'model_rate_limited', 'model_bad_response', 'model_empty', 'model_bad_json',
        ];
        $modelCalled = !$cached && ($tokensIn > 0 || $tokensOut > 0 || in_array($fallback, $transportReasons, true));

        return [
            'ok' => true,
            'data' => $p0, // 原样透传
            'degraded' => $degraded,
            'error' => $error,
            'meta' => [
                'assist_id' => (string)($p0['assist_id'] ?? ''),
                'provider' => (string)($metaIn['provider'] ?? 'aiokk'),
                'model' => (string)($metaIn['model'] ?? ($p0['model'] ?? '')),
                'prompt_version' => (string)($metaIn['prompt_version'] ?? 'assist-join-v1'),
                'rule_version' => (string)($metaIn['rule_version'] ?? '1.0'),
                'template_version' => (string)($metaIn['template_version'] ?? 'tpl-20261214-v1'),
                'tokens_in' => $tokensIn,
                'tokens_out' => $tokensOut,
                'latency_ms' => $latency,
                'cached' => $cached,
                'model_called' => $modelCalled,
                'degraded' => $degraded,
                'fallback_reason' => $fallback,
                'verdict' => (string)($p0['verdict'] ?? ''),
                'confidence' => (float)($p0['confidence'] ?? 0),
            ],
        ];
    }

    /** 默认执行器：直接调用 P0 现有服务（保持 P0 全部内部逻辑） */
    private function runP0(int $applyId, array $ctx, bool $force): array
    {
        $class = '\app\common\services\meishida\AiAssistService';
        if (!class_exists($class)) {
            throw new \RuntimeException('P0 AiAssistService 未部署（join.review 依赖 P0 审核助手类）');
        }
        /** @var \app\common\services\meishida\AiAssistService $svc */
        $svc = new $class();
        $adminId = (int)($ctx['subject_id'] ?? 0);
        $account = (string)($ctx['principal_account'] ?? ('admin#' . $adminId));
        return $svc->assistJoin($applyId, $adminId, $account, $force);
    }
}
