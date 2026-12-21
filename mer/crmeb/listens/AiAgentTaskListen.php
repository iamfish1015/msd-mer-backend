<?php
// +----------------------------------------------------------------------
// | CRMEB [ CRMEB赋能开发者，助力企业发展 ]
// | Copyright (c) 2016-2026 https://www.crmeb.com All rights reserved.
// +----------------------------------------------------------------------

namespace crmeb\listens;

use crmeb\interfaces\ListenerInterface;
use crmeb\services\TimerService;
use app\common\repositories\aiagent\AiAgentTaskRepository;

class AiAgentTaskListen extends TimerService implements ListenerInterface
{
    public function handle($event): void
    {
        $this->tick(60000, function () {
            request()->clearCache();
            try { app()->make(\app\common\repositories\aiagent\AiAgentNotificationRepository::class)->tick(); }
            catch (\Throwable $e) { \think\facade\Log::error('AI notification scheduling failed'); }
            try { app()->make(AiAgentTaskRepository::class)->tick(); }
            catch (\Throwable $e) { \think\facade\Cache::store('redis')->set('ai_task_scheduler_error', '调度扫描失败，请检查数据库连接和任务队列服务', 180); throw $e; }
        });
        $this->tick(3600000, function () {
            $cache = \think\facade\Cache::store('redis');
            $merchants = \app\common\model\system\config\SystemConfigValue::getDB()->where('config_key', 'merchant_ai_security_settings')->column('mer_id');
            foreach (array_unique($merchants) as $merId) {
                $key = 'ai_retention_' . (int)$merId . '_' . date('Ymd');
                if ($cache->get($key)) continue;
                $result = app()->make(\app\common\repositories\aiagent\AiAgentSettingsRepository::class)->cleanup((int)$merId);
                if (max($result ?: [0]) < 500) $cache->set($key, 1, 86400);
            }
        });
    }
}
