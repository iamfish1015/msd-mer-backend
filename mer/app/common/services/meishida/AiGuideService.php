<?php
// +----------------------------------------------------------------------
// | 每食达 · 智能引导「问 AI」服务（guide.explain）
// | 路由：POST /api/meishida/ai/guide（route/api/meishidaAiGuide.php）
// | 流程：入参归一化/校验（拒绝 PII 问题）→ AiGateway::run('guide.explain')（开关/限流/预算/缓存/PII/降级/审计）
// |       → 组装 {explain, actions, tutorial, degraded, cached, degraded_reason, trace_id}。
// | 兜底：开关 0 / 模型失败 / 限流 / 预算 / 内部异常 → 始终返回内置静态解释（HTTP 200，degraded=true），
// |       不让引导依赖模型；非法入参由控制器转 400（guide-mini 自动静态降级）。
// | 边界：不读业务数据、不自动提交/发布/审批；不接收/不返回敏感信息；静态路径同额限流（10/分、50/日）。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use app\common\services\meishida\Ai\AiGateway;
use app\common\services\meishida\Ai\GuideExplainHandler;
use think\facade\Cache;

class AiGuideService
{
    /** @var callable|null */
    private $gatewayFactory;
    /** @var callable|null */
    private $cacheGet;
    /** @var callable|null */
    private $cacheSet;

    public function __construct(?callable $gatewayFactory = null, ?callable $cacheGet = null, ?callable $cacheSet = null)
    {
        $this->gatewayFactory = $gatewayFactory;
        $this->cacheGet = $cacheGet;
        $this->cacheSet = $cacheSet;
    }

    /**
     * @param array $raw 原始入参（仅读取 page/step/question/role；其余忽略）
     * @param array $ctx 由控制器注入：uid/subject_type/subject_id/principal_key（审计与限流用；不含 IP 明文）
     * @return array{explain:string,actions:array,tutorial:array,degraded:bool,cached:bool,degraded_reason:?string,trace_id:string}
     * @throws \InvalidArgumentException 非法 page/step/question（控制器转 400；不调模型、不写审计）
     */
    public function ask(array $raw, array $ctx = []): array
    {
        $norm = GuideExplainHandler::normalizeRequest($raw);

        $principal = (string)($ctx['principal_key'] ?? ('user:' . (int)($ctx['uid'] ?? 0)));
        $subjectType = (string)($ctx['subject_type'] ?? 'guest');
        $subjectId = (string)($ctx['subject_id'] ?? 'guest');

        try {
            $gw = $this->gatewayFactory ? ($this->gatewayFactory)() : new AiGateway();
        } catch (\Throwable $e) {
            return GuideExplainHandler::staticResponse($norm, 'internal_error', '');
        }

        try {
            $env = $gw->run('guide.explain', $norm, [
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
                'principal_key' => $principal,
                'role' => $norm['role'],
                'biz_type' => 'guide',
                'biz_id' => 0,
            ]);
        } catch (\Throwable $e) {
            return GuideExplainHandler::staticResponse($norm, 'internal_error', '');
        }

        $traceId = (string)($env['meta']['trace_id'] ?? '');

        // 网关成功（AI 结果 / 网关 fallback 静态 / 缓存命中）
        if (!empty($env['ok']) && is_array($env['data'] ?? null)) {
            $reason = '';
            if (!empty($env['degraded'])) {
                $reason = (string)($env['meta']['degrade_reason'] ?? 'degraded');
            }
            return GuideExplainHandler::compose(
                $env['data'],
                $norm,
                !empty($env['degraded']),
                !empty($env['meta']['cached']),
                $reason,
                $traceId
            );
        }

        // 网关硬拒绝：开关 0 / 未接入 / 其他
        $code = (string)($env['error']['code'] ?? 'degraded');
        if ($code === 'switch_off') {
            // 开关关闭时静态路径同样执行 10/分、50/日限流；超限仅改变 degraded_reason，仍返回静态（无模型、无成本）
            $limit = $this->hitStaticLimit($principal);
            return GuideExplainHandler::staticResponse($norm, $limit !== '' ? $limit : 'switch_off', $traceId);
        }
        return GuideExplainHandler::staticResponse($norm, $code, $traceId);
    }

    /** 静态路径限流（仅开关关闭时使用；AI 开启时由 gateway 配额负责） */
    private function hitStaticLimit(string $principal): string
    {
        $now = time();
        $day = date('Ymd', $now);
        $base = preg_replace('/[^A-Za-z0-9_.:-]/', '_', $principal);
        $base = mb_substr((string)$base, 0, 80);
        $minKey = 'msd_ai_guide_rl_min_' . $base;
        $dayKey = 'msd_ai_guide_rl_day_' . $base . '_' . $day;

        $get = $this->cacheGet ?: function (string $key, $default = 0) {
            try {
                $v = Cache::get($key);
                return $v === null ? $default : $v;
            } catch (\Throwable $e) {
                return $default;
            }
        };
        $set = $this->cacheSet ?: function (string $key, $value, int $ttl): void {
            try {
                Cache::set($key, $value, $ttl);
            } catch (\Throwable $e) {
            }
        };

        $min = (int)$get($minKey, 0);
        $dayCnt = (int)$get($dayKey, 0);
        if ($min >= 10) return 'rate_limited';
        if ($dayCnt >= 50) return 'quota_exceeded';
        $set($minKey, $min + 1, 60);
        $set($dayKey, $dayCnt + 1, max(60, (int)strtotime('tomorrow', $now) - $now));
        return '';
    }
}
