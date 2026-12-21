<?php
// +----------------------------------------------------------------------
// | 每食达 · 商品一键包装露出信息（P0 · 1.0.267）· 审计日志仓库
// | 表：eb_meishida_ai_product_pack_log（只增；只写本表，绝不写商品/业务表）
// | 不存明文商品/商户 PII：不存输入原文/答案/OCR 文本/联系方式/商户名/联系人/证件；
// | payload_hash 为 sha256 前 32 位（不可逆）；result_json 仅结构摘要（脱敏+扫描后写入）。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\facade\Db;

class AiProductPackLogRepository
{
    const TABLE = 'meishida_ai_product_pack_log';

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
            'uid' => max(0, (int)($row['uid'] ?? 0)),
            'mer_id' => max(0, (int)($row['mer_id'] ?? 0)),
            'task' => mb_substr((string)($row['task'] ?? ''), 0, 16),
            'status' => mb_substr((string)($row['status'] ?? 'ok'), 0, 16),
            'degraded_reason' => mb_substr((string)($row['degraded_reason'] ?? ''), 0, 64),
            'model' => mb_substr((string)($row['model'] ?? ''), 0, 48),
            'tokens' => max(0, (int)($row['tokens'] ?? 0)),
            'cost_cny' => round(max(0.0, (float)($row['cost_cny'] ?? 0)), 4),
            'elapsed_ms' => max(0, (int)($row['elapsed_ms'] ?? 0)),
            'warnings_count' => max(0, (int)($row['warnings_count'] ?? 0)),
            'payload_hash' => mb_substr((string)($row['payload_hash'] ?? ''), 0, 32),
            'variant' => max(0, min(2, (int)($row['variant'] ?? 0))),
            'result_json' => $encode($row['result_json'] ?? null),
            'create_time' => (string)($row['create_time'] ?? date('Y-m-d H:i:s')),
        ];
        return (int)Db::name(self::TABLE)->insertGetId($data);
    }

    /** 当日模型预估成本合计（用于日预算熔断） */
    public function todayCostCny(string $dayStart): float
    {
        try {
            $sum = Db::name(self::TABLE)->where('create_time', '>=', $dayStart)->sum('cost_cny');
            return round(max(0.0, (float)$sum), 4);
        } catch (\Throwable $e) {
            return 0.0;
        }
    }

    /** 当日调用次数（含规则/缓存/降级；用于观测） */
    public function todayCalls(string $dayStart): int
    {
        try {
            return (int)Db::name(self::TABLE)->where('create_time', '>=', $dayStart)->count();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /** 当日模型调用次数（tokens>0 视为调用过模型） */
    public function todayModelCalls(string $dayStart): int
    {
        try {
            return (int)Db::name(self::TABLE)->where('create_time', '>=', $dayStart)->where('tokens', '>', 0)->count();
        } catch (\Throwable $e) {
            return 0;
        }
    }
}
