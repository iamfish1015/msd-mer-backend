<?php
// +----------------------------------------------------------------------
// | 每食达 · 入驻 AI 陪跑/补件助手：审计日志仓库（eb_meishida_ai_join_log）
// | 只写 AI 日志表；绝不写 beta_apply / 草稿 / 通知 / 任何业务表。
// | 不存明文 PII：只存脱敏后的结果摘要 + 输入摘要（SHA-256 前 32 位）+ 采纳/复制计数。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use app\common\services\meishida\AiJoinRules;
use think\facade\Db;

class AiJoinLogRepository
{
    const TABLE = 'meishida_ai_join_log';
    const TASKS = ['join.guide', 'join.fix', 'join.material_check'];
    const KINDS = ['category', 'store_name', 'service_time', 'script', 'checklist'];

    public function create(array $row): int
    {
        $result = $row['result_json'] ?? null;
        if (is_array($result)) {
            $result = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $data = [
            'log_id' => mb_substr((string)($row['log_id'] ?? ''), 0, 40),
            'task' => in_array((string)($row['task'] ?? ''), self::TASKS, true) ? (string)$row['task'] : 'join.guide',
            'uid' => max(0, (int)($row['uid'] ?? 0)),
            'step' => max(0, min(3, (int)($row['step'] ?? 0))),
            'biz_id' => max(0, (int)($row['biz_id'] ?? 0)),
            'status' => in_array((string)($row['status'] ?? ''), ['success', 'degraded'], true) ? (string)$row['status'] : 'success',
            'degraded' => !empty($row['degraded']) ? 1 : 0,
            'fallback_reason' => mb_substr((string)($row['fallback_reason'] ?? ''), 0, 64),
            'cached' => !empty($row['cached']) ? 1 : 0,
            'model_used' => !empty($row['model_used']) ? 1 : 0,
            'provider' => mb_substr((string)($row['provider'] ?? ''), 0, 24),
            'model' => mb_substr((string)($row['model'] ?? ''), 0, 48),
            'prompt_version' => mb_substr((string)($row['prompt_version'] ?? ''), 0, 24),
            'rule_version' => mb_substr((string)($row['rule_version'] ?? AiJoinRules::RULE_VERSION), 0, 24),
            'template_version' => mb_substr((string)($row['template_version'] ?? AiJoinRules::TEMPLATE_VERSION), 0, 24),
            'latency_ms' => max(0, (int)($row['latency_ms'] ?? 0)),
            'tokens_in' => max(0, (int)($row['tokens_in'] ?? 0)),
            'tokens_out' => max(0, (int)($row['tokens_out'] ?? 0)),
            'input_digest' => mb_substr((string)($row['input_digest'] ?? ''), 0, 32),
            'result_json' => $result === null || $result === '' ? null : (string)$result,
            'adopted' => 0,
            'adopt_count' => 0,
            'adopt_detail_json' => null,
            'copy_count' => 0,
            'create_time' => (string)($row['create_time'] ?? date('Y-m-d H:i:s')),
            'update_time' => (string)($row['update_time'] ?? date('Y-m-d H:i:s')),
        ];
        // 只写入表实际存在的列（兼容旧测试库缺列；生产/演练已含全部列）
        return (int)Db::name(self::TABLE)->insertGetId($data);
    }

    public function findByLogId(string $logId, int $uid = 0): ?array
    {
        if ($logId === '') return null;
        $q = Db::name(self::TABLE)->where('log_id', $logId);
        if ($uid > 0) $q->where('uid', $uid);
        $row = $q->find();
        return $row ?: null;
    }

    public function recentByUid(int $uid, int $limit = 10): array
    {
        if ($uid <= 0) return [];
        return Db::name(self::TABLE)->where('uid', $uid)->order('id desc')->limit(max(1, min(50, $limit)))->select()->toArray();
    }

    /**
     * 采纳/复制回填（只更新 AI 日志；不改业务表、不提交、不发送）。
     * @return array{updated:bool,reason?:string,log_id?:string,adopted?:int,adopt_count?:int,copy_count?:int}
     */
    public function recordFeedback(string $logId, int $uid, string $event, string $kind = '', int $step = 0): array
    {
        $row = $this->findByLogId($logId, $uid);
        if (!$row) return ['updated' => false, 'reason' => 'log_not_found'];
        $now = date('Y-m-d H:i:s');
        if (!in_array($kind, self::KINDS, true)) $kind = '';
        if ($event === 'copy') {
            Db::name(self::TABLE)->where('id', (int)$row['id'])->inc('copy_count')->update(['update_time' => $now]);
            return [
                'updated' => true,
                'event' => 'copy',
                'log_id' => $logId,
                'adopt_count' => (int)$row['adopt_count'],
                'copy_count' => (int)$row['copy_count'] + 1,
            ];
        }
        if ($event === 'adopt') {
            $detail = json_decode((string)($row['adopt_detail_json'] ?? '[]'), true);
            if (!is_array($detail)) $detail = [];
            $detail[] = ['kind' => $kind, 'step' => max(0, min(3, $step)), 'at' => $now];
            if (count($detail) > 10) $detail = array_slice($detail, -10);
            $adoptCount = (int)$row['adopt_count'] + 1;
            Db::name(self::TABLE)->where('id', (int)$row['id'])->update([
                'adopted' => 1,
                'adopt_count' => $adoptCount,
                'adopt_detail_json' => json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'update_time' => $now,
            ]);
            return [
                'updated' => true,
                'event' => 'adopt',
                'log_id' => $logId,
                'adopted' => 1,
                'adopt_count' => $adoptCount,
                'copy_count' => (int)$row['copy_count'],
            ];
        }
        return ['updated' => false, 'reason' => 'unknown_event'];
    }
}
