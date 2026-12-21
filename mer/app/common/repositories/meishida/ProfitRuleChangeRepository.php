<?php
// +----------------------------------------------------------------------
// | 每食达 P1：分润 v2 规则变更审计（T2）
// | 口径（施工单 T2 实施要点⑤ / V-B4）：
// |   每次角色类型/规则集/规则/阶梯/渠道绑定变更都写 eb_meishida_profit_rule_change，
// |   before/after 完整 JSON 可 diff；同时双写后台操作日志 eb_msd_operation_log（1:1）。
// |   审计行写失败必须让业务失败（合规要求）；操作日志写失败不阻断（沿用 OperationLogRepository 既有口径）。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\facade\Db;

class ProfitRuleChangeRepository
{
    const TABLE = 'meishida_profit_rule_change';
    const LOG_MODULE = 'meishida_profit_v2';

    /**
     * 记录一次变更（审计主表 + 双写操作日志）
     * @param string $targetType rule_set/rule/tier/channel/role_type
     * @param string $action create/update/disable/publish/archive/submit_audit
     * @param mixed $before 变更前完整行（数组，null=无）
     * @param mixed $after 变更后完整行（数组，null=无）
     * @param string $reason 变更原因（必填口径，空则使用 action 描述）
     * @param string $ip 操作 IP（空则取当前请求 IP）
     */
    public function record(string $targetType, int $targetId, string $action, $before, $after,
                           int $operatorId, string $operatorName = '', string $reason = '', string $ip = ''): int
    {
        $now = date('Y-m-d H:i:s');
        if ($reason === '') $reason = $targetType . '.' . $action;
        if ($ip === '') {
            try {
                $ip = (string)app('request')->ip();
            } catch (\Throwable $e) {
                $ip = '';
            }
        }
        $changeId = (int)Db::name(self::TABLE)->insertGetId([
            'target_type' => $targetType,
            'target_id' => $targetId,
            'action' => $action,
            'before_json' => $before === null ? null : json_encode($before, JSON_UNESCAPED_UNICODE),
            'after_json' => $after === null ? null : json_encode($after, JSON_UNESCAPED_UNICODE),
            'effective_from' => is_array($after) ? ($after['effective_from'] ?? null) : null,
            'operator_id' => $operatorId,
            'operator_name' => mb_substr($operatorName, 0, 64),
            'reason' => mb_substr($reason, 0, 255),
            'ip' => mb_substr($ip, 0, 64),
            'create_time' => $now,
        ]);

        // 双写后台操作日志（V-B4 要求两者行数 1:1；写失败不阻断业务）
        try {
            app()->make(OperationLogRepository::class)->record(
                $operatorId,
                $operatorName,
                self::LOG_MODULE,
                $action,
                $targetId,
                $reason,
                $after
            );
        } catch (\Throwable $e) {
            // OperationLogRepository 内部已 try/catch；此处兜底防止异常中断主流程
        }

        return $changeId;
    }

    /** 变更审计列表（后台只读页） */
    public function lst(array $where = [], int $page = 1, int $limit = 20): array
    {
        $page = max(1, $page);
        $limit = min(100, max(1, $limit));
        $query = Db::name(self::TABLE);
        if (!empty($where['target_type'])) $query->where('target_type', (string)$where['target_type']);
        if (!empty($where['target_id'])) $query->where('target_id', (int)$where['target_id']);
        if (!empty($where['action'])) $query->where('action', (string)$where['action']);
        if (!empty($where['operator_id'])) $query->where('operator_id', (int)$where['operator_id']);
        if (!empty($where['start_time'])) $query->where('create_time', '>=', (string)$where['start_time']);
        if (!empty($where['end_time'])) $query->where('create_time', '<=', (string)$where['end_time']);
        if (!empty($where['keyword'])) {
            $kw = (string)$where['keyword'];
            $query->where(function ($q) use ($kw) {
                $q->whereLike('reason', '%' . $kw . '%')->whereOr('operator_name', 'like', '%' . $kw . '%');
            });
        }
        $count = (int)(clone $query)->count();
        $list = $query->order('change_id desc')->page($page, $limit)->select()->toArray();
        foreach ($list as &$row) {
            $row['before'] = $this->decodeJson($row['before_json'] ?? null);
            $row['after'] = $this->decodeJson($row['after_json'] ?? null);
            unset($row['before_json'], $row['after_json']);
        }
        unset($row);
        return ['count' => $count, 'list' => $list];
    }

    private function decodeJson($value)
    {
        if ($value === null || $value === '') return null;
        $decoded = json_decode((string)$value, true);
        return $decoded === null ? (string)$value : $decoded;
    }
}
