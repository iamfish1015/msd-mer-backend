<?php
// +----------------------------------------------------------------------
// | 每食达 · AI 客服自动回复 · 队列任务
// +----------------------------------------------------------------------
// | 触发点：KefuRepository::buyerSend() 落库买家消息后投递（只投递、不等结果）。
// | 任务里做：开关 → 白名单意图 → 生成 → 三道闸 → 发送/转人工 → 流水 → 费用告警。
// | 任何异常内吞并 delete 任务：AI 失败绝不能卡住队列，也不影响买家消息与人工回复。
// +----------------------------------------------------------------------

namespace crmeb\jobs;

use app\common\services\v6\V6KefuAutoReplyService;
use crmeb\interfaces\JobInterface;
use think\facade\Log;

class KefuAutoReplyJob implements JobInterface
{
    public function fire($job, $data)
    {
        try {
            $p = is_array($data) ? $data : [];
            app()->make(V6KefuAutoReplyService::class)->handleBuyerMessage([
                'mer_id' => (int)($p['mer_id'] ?? 0),
                'uid' => (int)($p['uid'] ?? 0),
                'buyer_log_id' => (int)($p['buyer_log_id'] ?? 0),
                'content' => (string)($p['content'] ?? ''),
            ]);
        } catch (\Throwable $e) {
            try {
                Log::error('[kefu.autoreply.job] ' . $e->getMessage());
            } catch (\Throwable $ignore) {
            }
        }
        // 单次任务：无论成功失败都结束，不做重试（重试可能重复回复买家）
        try {
            $job->delete();
        } catch (\Throwable $e) {
        }
    }

    /**
     * 2026-12-22 补：JobInterface 要求实现 failed()，缺它会导致类未实现抽象方法
     *   （16:01/16:02 生产报错「KefuAutoReplyJob contains 1 abstract method」）。
     * 队列任务最终失败时回调：只记录，不重试（重试可能重复回复买家）。
     */
    public function failed($data)
    {
        try {
            Log::error('[kefu.autoreply.job.failed] ' . json_encode($data, JSON_UNESCAPED_UNICODE));
        } catch (\Throwable $ignore) {
        }
    }
}
