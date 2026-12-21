<?php
// +----------------------------------------------------------------------
// | 每食达 · 发布商品 AI（W3）· 审计日志仓库（eb_meishida_ai_prod_log）
// | 只写 AI 日志表（只增），绝不写商品/业务表、不发通知。
// | 不存原始输入、不存图片 URL/证件图/联系人/手机号；仅存摘要与脱敏结果。
// | 表名：meishida_ai_prod_log（think-orm 自动加前缀 eb_）。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\facade\Db;

class AiProductLogRepository
{
    const TABLE = 'meishida_ai_prod_log';

    public function create(array $row): int
    {
        $encode = function ($value) {
            if ($value === null || $value === '') return null;
            if (is_array($value)) {
                $s = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
                return $s === false ? null : $s;
            }
            return (string)$value;
        };
        $data = [
            'task' => mb_substr((string)($row['task'] ?? ''), 0, 16),
            'uid' => max(0, (int)($row['uid'] ?? 0)),
            'mer_id' => max(0, (int)($row['mer_id'] ?? 0)),
            'provider' => mb_substr((string)($row['provider'] ?? ''), 0, 24),
            'model' => mb_substr((string)($row['model'] ?? ''), 0, 48),
            'prompt_version' => mb_substr((string)($row['prompt_version'] ?? ''), 0, 24),
            'rule_version' => mb_substr((string)($row['rule_version'] ?? ''), 0, 24),
            'source' => mb_substr((string)($row['source'] ?? 'rule'), 0, 12),
            'degraded' => (int)($row['degraded'] ?? 0) ? 1 : 0,
            'fallback_reason' => mb_substr((string)($row['fallback_reason'] ?? ''), 0, 120),
            'is_cached' => (int)($row['is_cached'] ?? 0) ? 1 : 0,
            'latency_ms' => max(0, (int)($row['latency_ms'] ?? 0)),
            'tokens_in' => max(0, (int)($row['tokens_in'] ?? 0)),
            'tokens_out' => max(0, (int)($row['tokens_out'] ?? 0)),
            'cost_est' => round(max(0.0, (float)($row['cost_est'] ?? 0)), 4),
            'input_digest' => mb_substr((string)($row['input_digest'] ?? ''), 0, 32),
            'input_meta' => $encode($row['input_meta'] ?? null),
            'result_json' => $encode($row['result_json'] ?? null),
            'warnings_count' => max(0, (int)($row['warnings_count'] ?? 0)),
            'create_time' => (string)($row['create_time'] ?? date('Y-m-d H:i:s')),
        ];
        return (int)Db::name(self::TABLE)->insertGetId($data);
    }

    /** 当日模型预估成本合计（用于日预算熔断） */
    public function todayCostEst(string $dayStart): float
    {
        try {
            $sum = Db::name(self::TABLE)->where('create_time', '>=', $dayStart)->sum('cost_est');
            return round(max(0.0, (float)$sum), 4);
        } catch (\Throwable $e) {
            return 0.0;
        }
    }

    /** 当日模型调用次数（tokens_in/tokens_out 至少一项>0 视为调用过模型） */
    public function todayModelCalls(string $dayStart): int
    {
        try {
            return (int)Db::name(self::TABLE)->where('create_time', '>=', $dayStart)
                ->where(function ($q) {
                    $q->where('tokens_in', '>', 0)->whereOr('tokens_out', '>', 0);
                })->count();
        } catch (\Throwable $e) {
            return 0;
        }
    }
}
