<?php
// +----------------------------------------------------------------------
// | 每食达 · 后台 AI 生图 · 审计适配（复用 eb_meishida_ai_task_log，不新增表）
// | - write：创建任务时写一行（trace_id=本地 task_id=aiimg_...）；复用 AiTaskLogRepository（统一脱敏/长度/字段校验）；
// | - update：仅按 trace_id 更新白名单审计列（status/degraded/degrade_reason/latency_ms/result_json/cost_cny 等）；
// |   不写业务表、不改其它任务行。异常由调用方吞掉（审计失败不阻断生图）。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\Ai;

use think\facade\Db;

class AiAdminImageAudit
{
    const TABLE = 'meishida_ai_task_log';

    /** @param array $row 见 AiTaskLogRepository::write */
    public function write(array $row): array
    {
        return (new AiTaskLogRepository())->write($row);
    }

    /** 仅更新白名单列；返回是否更新成功（审计失败不抛） */
    public function update(string $traceId, array $fields): bool
    {
        if ($traceId === '' || !$fields) return false;
        $allow = ['status', 'degraded', 'degrade_reason', 'latency_ms', 'cost_cny', 'result_json', 'external_ref', 'model_called', 'tokens_in', 'tokens_out'];
        $upd = [];
        foreach ($allow as $k) {
            if (!array_key_exists($k, $fields)) continue;
            $v = $fields[$k];
            if ($k === 'result_json') {
                if (is_array($v)) {
                    $v = json_encode(AiPiiGuard::redactDeep($v), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                }
                if (!is_string($v) || $v === '') continue;
                $upd[$k] = $v;
            } elseif ($k === 'status') {
                $upd[$k] = mb_substr((string)$v, 0, 24);
            } elseif ($k === 'degrade_reason') {
                $upd[$k] = mb_substr((string)$v, 0, 64);
            } elseif ($k === 'external_ref') {
                $upd[$k] = mb_substr((string)$v, 0, 64);
            } elseif ($k === 'degraded' || $k === 'model_called') {
                $upd[$k] = (int)$v ? 1 : 0;
            } elseif ($k === 'latency_ms' || $k === 'tokens_in' || $k === 'tokens_out') {
                $upd[$k] = max(0, (int)$v);
            } elseif ($k === 'cost_cny') {
                $upd[$k] = round(max(0.0, (float)$v), 6);
            }
        }
        if (!$upd) return false;
        try {
            $n = Db::name(self::TABLE)->where('trace_id', $traceId)->update($upd);
            return $n > 0;
        } catch (\Throwable $e) {
            return false;
        }
    }
}
