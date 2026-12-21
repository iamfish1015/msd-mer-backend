<?php
// +----------------------------------------------------------------------
// | 每食达 · 商品驳回修正助手（W4）· 审计日志仓库（eb_meishida_ai_product_log）
// | 只写 AI 日志表（只增 / 回填采纳），绝不写商品表、不重提审核、不发通知。
// | 不存原始 prompt/response 全文；不存明文 PII（服务层写入前已脱敏 + 兜底 scanPii）。
// | adopted：-1 未决 / 1 已采纳（点「去修改」）；copy_count：复制修改要点次数。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\facade\Db;

class AiProductFixLogRepository
{
    const TABLE = 'meishida_ai_product_log';

    public const TASKS = ['product.fix'];

    public function create(array $row): int
    {
        $result = $row['result_json'] ?? null;
        if (is_array($result)) {
            $result = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $data = [
            'log_id' => mb_substr((string)($row['log_id'] ?? ''), 0, 36),
            'task' => mb_substr((string)($row['task'] ?? 'product.fix'), 0, 24),
            'mer_id' => max(0, (int)($row['mer_id'] ?? 0)),
            'product_id' => max(0, (int)($row['product_id'] ?? 0)),
            'uid' => max(0, (int)($row['uid'] ?? 0)),
            'status' => mb_substr((string)($row['status'] ?? 'ok'), 0, 16),
            'degraded' => (int)($row['degraded'] ?? 0) ? 1 : 0,
            'fallback_reason' => mb_substr((string)($row['fallback_reason'] ?? ''), 0, 120),
            'is_cached' => (int)($row['is_cached'] ?? 0) ? 1 : 0,
            'latency_ms' => max(0, (int)($row['latency_ms'] ?? 0)),
            'tokens_in' => max(0, (int)($row['tokens_in'] ?? 0)),
            'tokens_out' => max(0, (int)($row['tokens_out'] ?? 0)),
            'provider' => mb_substr((string)($row['provider'] ?? ''), 0, 24),
            'model' => mb_substr((string)($row['model'] ?? ''), 0, 48),
            'prompt_version' => mb_substr((string)($row['prompt_version'] ?? ''), 0, 24),
            'rule_version' => mb_substr((string)($row['rule_version'] ?? ''), 0, 24),
            'template_version' => mb_substr((string)($row['template_version'] ?? ''), 0, 24),
            'cause_key' => mb_substr((string)($row['cause_key'] ?? ''), 0, 32),
            'cause_count' => max(0, (int)($row['cause_count'] ?? 0)),
            'advice_count' => max(0, (int)($row['advice_count'] ?? 0)),
            'same_cause_count' => max(0, (int)($row['same_cause_count'] ?? 0)),
            'input_digest' => mb_substr((string)($row['input_digest'] ?? ''), 0, 32),
            'result_json' => ($result === null || $result === '') ? null : (string)$result,
            'adopted' => -1,
            'adopted_at' => null,
            'copy_count' => 0,
            'last_event' => '',
            'create_time' => (string)($row['create_time'] ?? date('Y-m-d H:i:s')),
        ];
        return (int)Db::name(self::TABLE)->insertGetId($data);
    }

    public function findByLogId(string $logId, int $merId = 0, int $productId = 0): ?array
    {
        if ($logId === '') return null;
        $q = Db::name(self::TABLE)->where('log_id', $logId)->where('task', 'product.fix');
        if ($merId > 0) $q->where('mer_id', $merId);
        if ($productId > 0) $q->where('product_id', $productId);
        $row = $q->find();
        return $row ?: null;
    }

    public function recentByProduct(int $productId, int $merId = 0, int $limit = 10): array
    {
        if ($productId <= 0) return [];
        $q = Db::name(self::TABLE)->where('task', 'product.fix')->where('product_id', $productId);
        if ($merId > 0) $q->where('mer_id', $merId);
        return $q->order('id desc')->limit(max(1, $limit))->select()->toArray();
    }

    /**
     * 前端反馈回填（只回填 AI 日志，不写业务表）：
     *   event=edit  → 点「去修改」= 采纳（adopted=1 + adopted_at）
     *   event=copy  → 复制修改要点（copy_count+1）
     * @return array{updated:bool,reason?:string,event?:string,log_id?:string}
     */
    public function recordFeedback(string $logId, int $merId, int $productId, string $event): array
    {
        $event = strtolower(trim($event));
        if (!in_array($event, ['edit', 'copy', 'adopt'], true)) {
            return ['updated' => false, 'reason' => 'unknown_event'];
        }
        if ($event === 'adopt') $event = 'edit';
        $row = $this->findByLogId($logId, $merId, $productId);
        if (!$row) return ['updated' => false, 'reason' => 'not_found'];
        $now = date('Y-m-d H:i:s');
        if ($event === 'edit') {
            $upd = ['adopted' => 1, 'last_event' => 'edit'];
            if (empty($row['adopted_at'])) $upd['adopted_at'] = $now;
            Db::name(self::TABLE)->where('id', (int)$row['id'])->update($upd);
            return ['updated' => true, 'event' => 'edit', 'log_id' => $logId];
        }
        Db::name(self::TABLE)->where('id', (int)$row['id'])->inc('copy_count')->update(['last_event' => 'copy']);
        return ['updated' => true, 'event' => 'copy', 'log_id' => $logId];
    }
}
