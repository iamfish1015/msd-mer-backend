<?php
// +----------------------------------------------------------------------
// | 每食达 V5 · 关键操作审计
// | AuditLogJob：异步落库任务（MSD_AUDIT_ASYNC=1 时由 AuditService 投递）
// | 设计：任务里再兜一层 try/catch —— 消费失败只写日志，不重试风暴、不影响业务
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use app\common\repositories\meishida\AuditLogRepository;
use think\facade\Log;

class AuditLogJob
{
    /**
     * ThinkPHP 队列入口
     * @param mixed $job 队列 job 句柄（可为 null）
     * @param array $data ['row' => 已脱敏的审计行]
     * @return void
     */
    public function fire($job, $data)
    {
        try {
            $row = is_array($data) && isset($data['row']) && is_array($data['row']) ? $data['row'] : [];
            if (!$row) {
                return;
            }
            /** @var AuditLogRepository $repo */
            $repo = app()->make(AuditLogRepository::class);
            $id = $repo->insert($row);
            if ($id <= 0) {
                Log::error('[audit] 异步落库失败（丢弃，不重试）op_code=' . (string)($row['op_code'] ?? ''));
            }
        } catch (\Throwable $e) {
            try {
                Log::error('[audit] 异步任务异常（丢弃，不重试）：' . $e->getMessage());
            } catch (\Throwable $ignore) {
            }
        }
    }
}
