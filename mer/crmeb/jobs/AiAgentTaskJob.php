<?php
// +----------------------------------------------------------------------
// | CRMEB [ CRMEB赋能开发者，助力企业发展 ]
// | Copyright (c) 2016-2026 https://www.crmeb.com All rights reserved.
// +----------------------------------------------------------------------

namespace crmeb\jobs;

use crmeb\interfaces\JobInterface;
use app\common\repositories\aiagent\AiAgentTaskRepository;

class AiAgentTaskJob implements JobInterface
{
    public $timeout = 900;

    public function fire($job, $data)
    {
        try {
            $failure = null;
            $execute = static function () use ($data, &$failure) {
                try { app()->make(AiAgentTaskRepository::class)->executeRun((int)($data['run_id'] ?? 0)); }
                catch (\Throwable $e) { $failure = $e; }
            };
            if (\Swoole\Coroutine::getCid() < 0) {
                \Swoole\Coroutine\run($execute);
            } else {
                $execute();
            }
            if ($failure) throw $failure;
        } catch (\Throwable $e) {
            \think\facade\Log::error('AI task worker failed: ' . (int)($data['run_id'] ?? 0) . ' ' . $e->getMessage());
            throw $e;
        }
        $job->delete();
    }

    public function failed($data)
    {
        app()->make(AiAgentTaskRepository::class)->finish((int)($data['run_id'] ?? 0), 'failed', '', '任务工作进程中断，请重新运行');
    }
}
