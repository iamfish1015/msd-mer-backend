<?php
// +----------------------------------------------------------------------
// | 每食达 · AiGateway（W6）· 统一任务审计仓库（eb_meishida_ai_task_log）
// | 只写任务审计表；不写业务表、不发通知。写失败由网关捕获，不阻断业务。
// | 不存敏感明文：input_preview / result_json / feedback_note 入库前统一脱敏。
// | 采纳/反馈预留：adopted(-1/0/1/2)、adopt_action、adopted_at、feedback_score(-1/0/1)、feedback_note、feedback_at。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\Ai;

use think\facade\Db;

class AiTaskLogRepository
{
    const TABLE = 'meishida_ai_task_log';

    /**
     * 写入一条任务审计；返回自增 id（失败抛异常，由网关 catch）。
     * @param array $row 见 AiGateway::buildAuditRow()
     */
    public function write(array $row): array
    {
        $result = $row['result_json'] ?? null;
        if (is_array($result)) {
            $result = AiPiiGuard::redactDeep($result);
            $result = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } elseif (is_string($result) && $result !== '') {
            $result = AiPiiGuard::redactText($result);
        } else {
            $result = null;
        }
        $preview = (string)($row['input_preview'] ?? '');
        $preview = AiPiiGuard::safeText($preview, 500);
        $note = (string)($row['feedback_note'] ?? '');
        if ($note !== '') $note = AiPiiGuard::safeText($note, 200);

        $adopted = (int)($row['adopted'] ?? -1);
        if (!in_array($adopted, [-1, 0, 1, 2], true)) $adopted = -1;
        $feedback = (int)($row['feedback_score'] ?? 0);
        if (!in_array($feedback, [-1, 0, 1], true)) $feedback = 0;

        $data = [
            'trace_id' => mb_substr((string)($row['trace_id'] ?? ''), 0, 40),
            'task' => mb_substr((string)($row['task'] ?? ''), 0, 48),
            'scene' => mb_substr((string)($row['scene'] ?? ''), 0, 24),
            'subject_type' => mb_substr((string)($row['subject_type'] ?? ''), 0, 16),
            'subject_id' => mb_substr((string)($row['subject_id'] ?? ''), 0, 64),
            'role' => mb_substr((string)($row['role'] ?? ''), 0, 32),
            'biz_type' => mb_substr((string)($row['biz_type'] ?? ''), 0, 24),
            'biz_id' => (int)($row['biz_id'] ?? 0),
            'provider' => mb_substr((string)($row['provider'] ?? ''), 0, 24),
            'model' => mb_substr((string)($row['model'] ?? ''), 0, 48),
            'prompt_version' => mb_substr((string)($row['prompt_version'] ?? ''), 0, 32),
            'rule_version' => mb_substr((string)($row['rule_version'] ?? ''), 0, 24),
            'template_version' => mb_substr((string)($row['template_version'] ?? ''), 0, 32),
            'status' => mb_substr((string)($row['status'] ?? 'error'), 0, 24),
            'degraded' => (int)($row['degraded'] ?? 0) ? 1 : 0,
            'degrade_reason' => mb_substr((string)($row['degrade_reason'] ?? ''), 0, 64),
            'is_cached' => (int)($row['is_cached'] ?? 0) ? 1 : 0,
            'model_called' => (int)($row['model_called'] ?? 0) ? 1 : 0,
            'latency_ms' => max(0, (int)($row['latency_ms'] ?? 0)),
            'tokens_in' => max(0, (int)($row['tokens_in'] ?? 0)),
            'tokens_out' => max(0, (int)($row['tokens_out'] ?? 0)),
            'cost_cny' => round(max(0.0, (float)($row['cost_cny'] ?? 0)), 6),
            'budget_day' => mb_substr((string)($row['budget_day'] ?? ''), 0, 8),
            'input_digest' => mb_substr((string)($row['input_digest'] ?? ''), 0, 32),
            'input_preview' => $preview,
            'result_json' => $result === null || $result === '' ? null : (string)$result,
            'external_ref' => mb_substr((string)($row['external_ref'] ?? ''), 0, 64),
            'adopted' => $adopted,
            'adopt_action' => mb_substr((string)($row['adopt_action'] ?? ''), 0, 32),
            'adopted_at' => $row['adopted_at'] ?? null,
            'feedback_score' => $feedback,
            'feedback_note' => $note,
            'feedback_at' => $row['feedback_at'] ?? null,
            'create_time' => (string)($row['create_time'] ?? date('Y-m-d H:i:s')),
        ];
        $id = (int)Db::name(self::TABLE)->insertGetId($data);
        return ['id' => $id, 'trace_id' => $data['trace_id']];
    }

    public function findByTraceId(string $traceId): ?array
    {
        if ($traceId === '') return null;
        $row = Db::name(self::TABLE)->where('trace_id', $traceId)->find();
        return $row ?: null;
    }

    public function recentByTask(string $task, int $limit = 20): array
    {
        return Db::name(self::TABLE)->where('task', $task)->order('id desc')->limit(max(1, $limit))->select()->toArray();
    }

    /**
     * 按 trace_id 回填采纳（1.0.268 P0 迁移：P0 recordDecision 可传 trace_id 或 external_ref）。
     * adopted: -1 未决 / 0 未采纳 / 1 采纳 / 2 人工复核参考。
     */
    public function markAdopted(string $traceId, int $adopted, string $action = '', string $externalRef = ''): array
    {
        if ($traceId === '') return ['updated' => false, 'reason' => 'empty_trace_id'];
        if (!in_array($adopted, [0, 1, 2], true)) return ['updated' => false, 'reason' => 'invalid_adopted'];
        $upd = [
            'adopted' => $adopted,
            'adopt_action' => mb_substr($action, 0, 32),
            'adopted_at' => date('Y-m-d H:i:s'),
        ];
        if ($externalRef !== '') $upd['external_ref'] = mb_substr($externalRef, 0, 64);
        $n = Db::name(self::TABLE)->where('trace_id', $traceId)->update($upd);
        return ['updated' => $n > 0, 'affected' => (int)$n];
    }

    /**
     * 按 external_ref（P0 的 assist_id）回填采纳：供 P0 现有 recordDecision 一行挂接（不改 P0 表/接口）。
     * 同一 assist_id 可能有多条 task 行（如 P0 缓存命中复用 assist_id）；采纳语义针对「该建议」，
     * 因此回填该 task+external_ref 的**全部**行（返回 affected 数；trace_id 取最新一行）。
     */
    public function markAdoptedByExternalRef(string $task, string $externalRef, int $adopted, string $action = ''): array
    {
        if ($task === '' || $externalRef === '') return ['updated' => false, 'reason' => 'empty_ref'];
        if (!in_array($adopted, [0, 1, 2], true)) return ['updated' => false, 'reason' => 'invalid_adopted'];
        $latest = Db::name(self::TABLE)->where('task', $task)->where('external_ref', $externalRef)->order('id desc')->find();
        if (!$latest) return ['updated' => false, 'reason' => 'not_found'];
        $n = Db::name(self::TABLE)->where('task', $task)->where('external_ref', $externalRef)->update([
            'adopted' => $adopted,
            'adopt_action' => mb_substr($action, 0, 32),
            'adopted_at' => date('Y-m-d H:i:s'),
        ]);
        return ['updated' => $n > 0, 'affected' => (int)$n, 'trace_id' => (string)$latest['trace_id']];
    }

    /** 反馈：score=-1 无用 / 0 清空 / 1 有用；note ≤200 字（脱敏） */
    public function feedback(string $traceId, int $score, string $note = ''): array
    {
        if ($traceId === '') return ['updated' => false, 'reason' => 'empty_trace_id'];
        if (!in_array($score, [-1, 0, 1], true)) return ['updated' => false, 'reason' => 'invalid_score'];
        $n = Db::name(self::TABLE)->where('trace_id', $traceId)->update([
            'feedback_score' => $score,
            'feedback_note' => $note === '' ? '' : AiPiiGuard::safeText($note, 200),
            'feedback_at' => date('Y-m-d H:i:s'),
        ]);
        return ['updated' => $n > 0, 'affected' => (int)$n];
    }

    public function feedbackByExternalRef(string $task, string $externalRef, int $score, string $note = ''): array
    {
        if ($task === '' || $externalRef === '') return ['updated' => false, 'reason' => 'empty_ref'];
        if (!in_array($score, [-1, 0, 1], true)) return ['updated' => false, 'reason' => 'invalid_score'];
        $latest = Db::name(self::TABLE)->where('task', $task)->where('external_ref', $externalRef)->order('id desc')->find();
        if (!$latest) return ['updated' => false, 'reason' => 'not_found'];
        $n = Db::name(self::TABLE)->where('task', $task)->where('external_ref', $externalRef)->update([
            'feedback_score' => $score,
            'feedback_note' => $note === '' ? '' : AiPiiGuard::safeText($note, 200),
            'feedback_at' => date('Y-m-d H:i:s'),
        ]);
        return ['updated' => $n > 0, 'affected' => (int)$n, 'trace_id' => (string)$latest['trace_id']];
    }
}
