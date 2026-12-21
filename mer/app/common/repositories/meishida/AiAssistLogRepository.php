<?php
// +----------------------------------------------------------------------
// | 每食达 · AI 审核助手：建议/采纳审计日志仓库（eb_meishida_ai_assist_log）
// | 只写 AI 日志表（只增/回填），绝不写业务表、不发通知。
// | 采纳判定（adopted）：-1 未决 / 0 未采纳(override) / 1 采纳(与 AI 建议一致) / 2 人工复核参考(AI=manual)。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use app\common\services\meishida\AiAssistFactsBuilder;
use think\facade\Db;

class AiAssistLogRepository
{
    const TABLE = 'meishida_ai_assist_log';
    const SCENE = 'join_apply';

    public const FINAL_ACTION_MAP = [
        'approve' => 'pass',
        'return' => 'return',
        'reject' => 'reject',
    ];

    public function create(array $row): int
    {
        $result = $row['result_json'] ?? null;
        if (is_array($result)) {
            $result = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $diff = $row['diff_json'] ?? null;
        if (is_array($diff)) {
            $diff = json_encode($diff, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $data = [
            'assist_id' => (string)($row['assist_id'] ?? ''),
            'scene' => (string)($row['scene'] ?? self::SCENE),
            'biz_id' => (int)($row['biz_id'] ?? 0),
            'admin_id' => (int)($row['admin_id'] ?? 0),
            'admin_account' => mb_substr((string)($row['admin_account'] ?? ''), 0, 32),
            'provider' => mb_substr((string)($row['provider'] ?? ''), 0, 24),
            'model' => mb_substr((string)($row['model'] ?? ''), 0, 48),
            'prompt_version' => mb_substr((string)($row['prompt_version'] ?? ''), 0, 24),
            'rule_version' => mb_substr((string)($row['rule_version'] ?? ''), 0, 24),
            'template_version' => mb_substr((string)($row['template_version'] ?? ''), 0, 24),
            'verdict' => mb_substr((string)($row['verdict'] ?? ''), 0, 12),
            'confidence' => round((float)($row['confidence'] ?? 0), 2),
            'degraded' => (int)($row['degraded'] ?? 0) ? 1 : 0,
            'fallback_reason' => mb_substr((string)($row['fallback_reason'] ?? ''), 0, 120),
            'is_cached' => (int)($row['is_cached'] ?? 0) ? 1 : 0,
            'latency_ms' => max(0, (int)($row['latency_ms'] ?? 0)),
            'tokens_in' => max(0, (int)($row['tokens_in'] ?? 0)),
            'tokens_out' => max(0, (int)($row['tokens_out'] ?? 0)),
            'input_digest' => mb_substr((string)($row['input_digest'] ?? ''), 0, 32),
            'result_json' => $result === null || $result === '' ? null : (string)$result,
            'final_action' => '',
            'adopted' => -1,
            'script_used' => '',
            'script_edited' => 0,
            'diff_json' => $diff === null || $diff === '' ? null : (string)$diff,
            'decided_by' => 0,
            'decided_at' => null,
            'adopt_clicked' => 0,
            'adopt_clicked_at' => null,
            'adopt_script' => '',
            'copy_count' => 0,
            'last_copy_script' => '',
            'override_reason' => '',
            'create_time' => (string)($row['create_time'] ?? date('Y-m-d H:i:s')),
        ];
        return (int)Db::name(self::TABLE)->insertGetId($data);
    }

    public function findByAssistId(string $assistId, int $applyId = 0): ?array
    {
        if ($assistId === '') return null;
        $q = Db::name(self::TABLE)->where('assist_id', $assistId)->where('scene', self::SCENE);
        if ($applyId > 0) $q->where('biz_id', $applyId);
        $row = $q->find();
        return $row ?: null;
    }

    public function findById(int $id): ?array
    {
        $row = Db::name(self::TABLE)->where('id', $id)->find();
        return $row ?: null;
    }

    public function recentByApply(int $applyId, int $limit = 10): array
    {
        return Db::name(self::TABLE)->where('scene', self::SCENE)->where('biz_id', $applyId)
            ->order('id desc')->limit(max(1, $limit))->select()->toArray();
    }

    /**
     * 采纳记录：前端「采纳」/「复制」事件回传（只回填 AI 日志，不影响业务表）。
     * @return array{updated:bool,reason?:string,row?:array}
     */
    public function recordFeedback(string $assistId, int $applyId, string $event, string $scriptUsed, int $scriptEdited): array
    {
        $row = $this->findByAssistId($assistId, $applyId);
        if (!$row) return ['updated' => false, 'reason' => 'assist_id_not_found'];
        $script = in_array($scriptUsed, ['pass', 'return', 'reject'], true) ? $scriptUsed : '';
        $now = date('Y-m-d H:i:s');
        if ($event === 'copy') {
            Db::name(self::TABLE)->where('id', (int)$row['id'])->inc('copy_count')->update([
                'last_copy_script' => $script,
            ]);
            return ['updated' => true, 'event' => 'copy', 'assist_id' => $assistId, 'script_used' => $script];
        }
        if ($event === 'adopt') {
            $upd = [
                'adopt_clicked' => 1,
                'adopt_clicked_at' => $now,
                'adopt_script' => $script,
            ];
            if ($script !== '') $upd['script_used'] = $script;
            if ($scriptEdited !== 0) $upd['script_edited'] = 1;
            Db::name(self::TABLE)->where('id', (int)$row['id'])->update($upd);
            return ['updated' => true, 'event' => 'adopt', 'assist_id' => $assistId, 'script_used' => $script];
        }
        return ['updated' => false, 'reason' => 'unknown_event'];
    }

    /**
     * 最终动作回填：运营点通过/驳回/退回并成功后调用。
     * - 传 ai_assist_id：校验属于该申请且未决；
     * - 不传：取该申请最近 30 分钟内最近一条未决记录（同 admin 优先）。
     * @param array $params ['ai_assist_id','script_used','script_edited','override_reason']
     * @return array{updated:bool,reason?:string,assist_id?:string,adopted?:int,final_action?:string,ai_verdict?:string}
     */
    public function recordDecision(int $applyId, int $adminId, string $adminAccount, string $finalAction, array $params = []): array
    {
        $finalAction = strtolower(trim($finalAction));
        if ($finalAction === 'sendback' || $finalAction === 'send_back') $finalAction = 'return';
        if (!isset(self::FINAL_ACTION_MAP[$finalAction])) {
            return ['updated' => false, 'reason' => 'invalid_final_action'];
        }
        $assistId = trim((string)($params['ai_assist_id'] ?? ''));
        $row = null;
        if ($assistId !== '') {
            $row = $this->findByAssistId($assistId, $applyId);
            if (!$row) return ['updated' => false, 'reason' => 'assist_id_not_found'];
            if ((string)$row['final_action'] !== '' || (int)$row['adopted'] !== -1) {
                return ['updated' => false, 'reason' => 'assist_already_decided', 'assist_id' => $assistId];
            }
        } else {
            // 自动关联：最近 30 分钟未决记录，同 admin 优先
            try {
                $since = date('Y-m-d H:i:s', time() - 1800);
                $rows = Db::name(self::TABLE)->where('scene', self::SCENE)->where('biz_id', $applyId)
                    ->where('final_action', '')->where('adopted', -1)
                    ->where('create_time', '>=', $since)
                    ->order('id desc')->limit(10)->select()->toArray();
                foreach ($rows as $r) {
                    if ((int)$r['admin_id'] === $adminId) {
                        $row = $r;
                        break;
                    }
                }
                if (!$row && $rows) $row = $rows[0];
            } catch (\Throwable $e) {
                $row = null;
            }
            if (!$row) return ['updated' => false, 'reason' => 'no_pending_assist'];
        }

        $aiVerdict = (string)$row['verdict'];
        $mapped = self::FINAL_ACTION_MAP[$finalAction];
        if ($aiVerdict === 'manual') {
            $adopted = 2;
        } elseif ($aiVerdict === $mapped) {
            $adopted = 1;
        } else {
            $adopted = 0;
        }
        $scriptUsed = (string)($params['script_used'] ?? '');
        if (!in_array($scriptUsed, ['pass', 'return', 'reject'], true)) $scriptUsed = '';
        $scriptEdited = (int)($params['script_edited'] ?? 0) ? 1 : 0;
        $override = AiAssistFactsBuilder::redactText(trim((string)($params['override_reason'] ?? '')));
        $override = mb_substr($override, 0, 200);

        $result = json_decode((string)($row['result_json'] ?? ''), true) ?: [];
        $aiMissing = [];
        if (isset($result['return_items']) && is_array($result['return_items'])) {
            $aiMissing = array_values(array_map('strval', $result['return_items']));
        } elseif (isset($result['scripts']['return']['text'])) {
            $aiMissing = [];
        }
        $diff = [
            'ai_verdict' => $aiVerdict,
            'final_action' => $finalAction,
            'adopted' => $adopted,
            'ai_missing' => array_slice($aiMissing, 0, 12),
            'actual_items' => [],
            'script_used' => $scriptUsed,
            'script_edited' => $scriptEdited,
            'override_reason' => $override,
            'ai_confidence' => (float)$row['confidence'],
            'ai_degraded' => (int)$row['degraded'] === 1,
        ];
        $now = date('Y-m-d H:i:s');
        Db::name(self::TABLE)->where('id', (int)$row['id'])->update([
            'final_action' => $finalAction,
            'adopted' => $adopted,
            'script_used' => $scriptUsed,
            'script_edited' => $scriptEdited,
            'diff_json' => json_encode($diff, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'decided_by' => $adminId,
            'decided_at' => $now,
            'override_reason' => $override,
        ]);
        return [
            'updated' => true,
            'assist_id' => (string)$row['assist_id'],
            'adopted' => $adopted,
            'final_action' => $finalAction,
            'ai_verdict' => $aiVerdict,
            'script_used' => $scriptUsed,
            'script_edited' => $scriptEdited,
        ];
    }
}
