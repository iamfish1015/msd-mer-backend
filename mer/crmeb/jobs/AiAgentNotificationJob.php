<?php
// +----------------------------------------------------------------------
// | CRMEB [ CRMEB赋能开发者，助力企业发展 ]
// | Copyright (c) 2016-2026 https://www.crmeb.com All rights reserved.
// +----------------------------------------------------------------------
namespace crmeb\jobs;
use crmeb\interfaces\JobInterface;
use app\common\repositories\aiagent\AiAgentNotificationRepository;
class AiAgentNotificationJob implements JobInterface
{
    public $timeout = 60;
    public function fire($job, $data)
    {
        $failure = null;
        $run = static function () use ($data, &$failure) {
            try { app()->make(AiAgentNotificationRepository::class)->deliver((int)($data['notification_id'] ?? 0)); }
            catch (\Throwable $e) { $failure = $e; }
        };
        if (\Swoole\Coroutine::getCid() < 0) \Swoole\Coroutine\run($run); else $run();
        if ($failure) throw $failure;
        $job->delete();
    }
    public function failed($data) { /* 发件箱扫描负责恢复超时状态，不把任务标成失败。 */ }
}
