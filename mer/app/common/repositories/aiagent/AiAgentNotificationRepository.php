<?php
// +----------------------------------------------------------------------
// | CRMEB [ CRMEB赋能开发者，助力企业发展 ]
// | Copyright (c) 2016-2026 https://www.crmeb.com All rights reserved.
// +----------------------------------------------------------------------
namespace app\common\repositories\aiagent;

use app\common\model\aiagent\AiAgentNotification;
use app\common\model\aiagent\AiAgentTask;
use app\common\model\aiagent\AiAgentTaskRun;
use app\common\model\aiagent\AiAgentConversation;
use app\common\repositories\BaseRepository;
use think\facade\Db;
use think\facade\Queue;

/** 持久通知发件箱；业务完成、投递、外部发送分别提交，通知失败不改变任务状态。 */
class AiAgentNotificationRepository extends BaseRepository
{
    public function validateTask(array $data, int $merId = 0): array
    {
        $raw = $data['notify_channels'] ?? [];
        if (is_string($raw)) $raw = json_decode($raw, true);
        if (!is_array($raw) || array_filter($raw, static function ($channel) { return !is_string($channel); })) throw new \RuntimeException('通知渠道格式无效');
        $channels = array_values(array_unique($raw));
        if (count($channels) > 50) throw new \RuntimeException('单个任务最多选择 50 个通知渠道');
        foreach ($channels as $channel) if (!in_array($channel, ['email', 'webhook'], true) && !preg_match('/^channel:[1-9][0-9]*$/', $channel)) throw new \RuntimeException('通知渠道无效');
        $condition = (string)($data['notify_condition'] ?? 'all');
        if (!in_array($condition, ['all', 'failed'], true)) throw new \RuntimeException('通知条件无效');
        $email = trim((string)($data['notify_email'] ?? ''));
        if (in_array('email', $channels, true) && (!$email || strlen($email) > 200 || !filter_var($email, FILTER_VALIDATE_EMAIL))) throw new \RuntimeException('请选择邮件渠道的有效收件邮箱');
        if ($merId && $channels) $this->resolveChannels($merId, $channels, $email, true);
        return ['notify_channels' => json_encode($channels), 'notify_condition' => $condition, 'notify_email' => $email];
    }

    /** 任务选择保存稳定引用；旧 email/webhook 引用继续对应默认渠道。 */
    public function resolveChannels(int $merId, array $references, string $email = '', bool $checkEnabled = false): array
    {
        if (!$references) return [];
        $catalog = array_column(app()->make(AiAgentSettingsRepository::class)->notificationChannels($merId), null, 'value');
        $result = [];
        foreach (array_unique($references) as $reference) {
            $channel = $catalog[$reference] ?? null;
            if (!$channel) {
                // 未配置的历史通知保留失败记录，而非阻断整个任务出箱。
                if (!$checkEnabled && in_array($reference, ['email', 'webhook'], true)) $channel = ['id' => 0, 'type' => $reference, 'name' => $reference === 'email' ? '默认邮件通知' : '默认 Webhook 通知'];
                else throw new \RuntimeException('所选通知渠道不存在，请刷新后重新选择');
            }
            if ($checkEnabled && empty($channel['status'])) throw new \RuntimeException('所选通知渠道已停用，请调整渠道选择');
            $channel['recipient'] = $reference === 'email' ? $email : ($channel['recipient'] ?? '');
            $result[] = $channel;
        }
        return $result;
    }

    public function enqueue(int $runId): void
    {
        Db::transaction(function () use ($runId) {
            $run = AiAgentTaskRun::getDB()->where('id', $runId)->lock(true)->find();
            if (!$run || (int)$run['notification_created'] || !in_array($run['status'], ['success', 'completed', 'failed', 'timeout', 'cancelled'], true)) return;
            $task = AiAgentTask::getDB()->where('id', $run['task_id'])->where('mer_id', $run['mer_id'])->where('admin_id', $run['admin_id'])->find();
            if ($task) {
                $raw = $task['notify_channels'];
                if (is_string($raw)) $raw = json_decode($raw, true);
                $channels = is_array($raw) ? array_values(array_unique(array_filter($raw, 'is_string'))) : [];
                $condition = (string)($task['notify_condition'] ?? 'all');
                if (!in_array($condition, ['all', 'failed'], true)) $condition = 'all';
                if ($condition === 'failed' && in_array($run['status'], ['success', 'completed'], true)) $channels = [];
                $email = trim((string)($task['notify_email'] ?? ''));
                $conversationId = (int)AiAgentConversation::getDB()->where('task_run_id', $runId)->where('mer_id', $run['mer_id'])->where('admin_id', $run['admin_id'])->value('id');
                $payload = ['event' => 'ai.task.finished', 'run_id' => $runId, 'task_id' => (int)$task['id'], 'task_name' => $task['name'], 'merchant_id' => (int)$run['mer_id'], 'status' => $run['status'], 'finished_at' => (int)$run['finished_at'], 'summary' => mb_substr((string)$run['summary'], 0, 4000), 'error' => mb_substr((string)$run['error'], 0, 500), 'conversation_id' => $conversationId];
                $base = rtrim((string)systemConfig('site_url'), '/');
                $payload['view_url'] = $base . '/merchant/aiagent/chat?run_id=' . $runId;
                $now = time();
                foreach ($channels as $reference) {
                    $recognized = in_array($reference, ['email', 'webhook'], true) || preg_match('/^channel:[1-9][0-9]*$/', $reference);
                    $targets = [];
                    if ($recognized) {
                        try { $targets = $this->resolveChannels((int)$run['mer_id'], [$reference], $email); }
                        catch (\Throwable $e) { $targets = []; }
                    }
                    if (!$targets) {
                        $channelKey = preg_match('/^[A-Za-z0-9_:-]{1,16}$/', $reference) ? $reference : ('legacy:' . substr(md5($reference), 0, 9));
                        AiAgentNotification::getDB()->insert(['channel_id' => 0, 'channel_name' => mb_substr($reference, 0, 100), 'mer_id' => $run['mer_id'], 'admin_id' => $run['admin_id'], 'task_id' => $run['task_id'], 'run_id' => $runId, 'channel' => $channelKey, 'recipient' => '', 'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE), 'status' => 'failed', 'attempts' => 3, 'error' => '通知渠道无效或已不存在', 'next_attempt_at' => 0, 'create_time' => $now, 'update_time' => $now]);
                        continue;
                    }
                    foreach ($targets as $target) {
                        AiAgentNotification::getDB()->insert(['channel_id' => (int)$target['id'], 'channel_name' => $target['name'], 'mer_id' => $run['mer_id'], 'admin_id' => $run['admin_id'], 'task_id' => $run['task_id'], 'run_id' => $runId, 'channel' => $target['type'], 'recipient' => $target['recipient'], 'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE), 'status' => 'queued', 'next_attempt_at' => $now, 'create_time' => $now, 'update_time' => $now]);
                    }
                }
            }
            AiAgentTaskRun::getDB()->where('id', $runId)->update(['notification_created' => 1]);
        });
    }

    /** 由原有每分钟调度扫描恢复漏投、发送超时和待重试通知。 */
    public function tick(): void
    {
        foreach (AiAgentTaskRun::getDB()->where('notification_created', 0)->whereIn('status', ['success', 'completed', 'failed', 'timeout', 'cancelled'])->limit(50)->column('id') as $id) {
            try { $this->enqueue((int)$id); } catch (\Throwable $e) {
                $message = $e instanceof \RuntimeException ? $e->getMessage() : '通知出箱失败';
                if (preg_match('/SQLSTATE|password|secret|api[_-]?key|https?:\/\//i', $message)) $message = '通知出箱失败';
                \think\facade\Log::error('AI notification outbox recovery failed: run=' . (int)$id . ' ' . $message);
            }
        }
        foreach (AiAgentNotification::getDB()->where('status', 'sending')->where('locked_at', '<', time() - 120)->limit(50)->select() as $row) {
            AiAgentNotification::getDB()->where('id', $row['id'])->where('lock_token', $row['lock_token'])->where('status', 'sending')->update(['status' => (int)$row['attempts'] >= 3 ? 'failed' : 'retry', 'next_attempt_at' => time() + 60, 'error' => '发送进程中断或超时；接收方可按事件编号去重', 'lock_token' => '', 'update_time' => time()]);
        }
        foreach (AiAgentNotification::getDB()->whereIn('status', ['queued', 'retry'])->where('next_attempt_at', '<=', time())->where('dispatched_at', '<=', time() - 120)->limit(50)->column('id') as $id) {
            if (!AiAgentNotification::getDB()->where('id', $id)->whereIn('status', ['queued', 'retry'])->where('dispatched_at', '<=', time() - 120)->update(['dispatched_at' => time()])) continue;
            try { Queue::connection('ai_tasks')->push(\crmeb\jobs\AiAgentNotificationJob::class, ['notification_id' => (int)$id], 'ai_agent_notifications'); }
            catch (\Throwable $e) { AiAgentNotification::getDB()->where('id', $id)->update(['dispatched_at' => 0, 'error' => '队列投递失败，下一次调度重试']); }
        }
    }

    public function deliver(int $id): void
    {
        $token = bin2hex(random_bytes(16));
        $claimed = AiAgentNotification::getDB()->where('id', $id)->whereIn('status', ['queued', 'retry'])->where('next_attempt_at', '<=', time())->update(['status' => 'sending', 'lock_token' => $token, 'locked_at' => time(), 'attempts' => Db::raw('attempts+1'), 'update_time' => time()]);
        if (!$claimed) return;
        $row = AiAgentNotification::getDB()->where('id', $id)->find()->toArray();
        try {
            // 通知数据也不能绕过当前账号停用/所属商户校验。
            app()->make(AiBusinessToolRepository::class)->actor((int)$row['mer_id'], (int)$row['admin_id']);
            $payload = json_decode($row['payload'], true) ?: [];
            $payload['event_id'] = 'ai-task-' . $row['run_id'] . '-' . $row['channel'] . (!empty($row['channel_id']) ? '-' . $row['channel_id'] : '');
            if (!empty($row['channel_id'])) app()->make(AiAgentSettingsRepository::class)->sendChannel((int)$row['mer_id'], (int)$row['channel_id'], $row['recipient'], $payload);
            else app()->make(AiAgentSettingsRepository::class)->sendNotification((int)$row['mer_id'], $row['channel'], $row['recipient'], $payload);
            $change = ['status' => 'sent', 'sent_at' => time(), 'error' => ''];
        } catch (\Throwable $e) {
            // 不把 URL、SMTP 凭证或外部响应正文写入运行记录/日志。
            $message = $e instanceof \RuntimeException ? $e->getMessage() : '通知发送异常，请检查渠道配置和网络';
            if (preg_match('/SQLSTATE|password|secret|api[_-]?key|https?:\/\//i', $message)) $message = '通知发送失败，请检查渠道配置和网络';
            $change = ['status' => (int)$row['attempts'] >= 3 ? 'failed' : 'retry', 'error' => mb_substr($message, 0, 500), 'next_attempt_at' => time() + ((int)$row['attempts'] === 1 ? 60 : 300), 'dispatched_at' => 0];
        }
        AiAgentNotification::getDB()->where('id', $id)->where('status', 'sending')->where('lock_token', $token)->update($change + ['lock_token' => '', 'update_time' => time()]);
    }

    public function listing(int $merId, int $adminId, int $page, int $limit, int $runId = 0): array
    {
        $query = AiAgentNotification::getDB()->where('mer_id', $merId)->where('admin_id', $adminId);
        if ($runId > 0) $query->where('run_id', $runId);
        return ['count' => (int)(clone $query)->count(), 'list' => $query->field('id,run_id,task_id,channel,channel_id,channel_name,status,attempts,error,sent_at,next_attempt_at,create_time,update_time')->order('id desc')->page(max(1, $page), max(1, min(50, $limit)))->select()->toArray()];
    }

    public function retry(int $id, int $merId, int $adminId): void
    {
        if (!AiAgentNotification::getDB()->where('id', $id)->where('mer_id', $merId)->where('admin_id', $adminId)->where('status', 'failed')->update(['status' => 'queued', 'attempts' => 0, 'next_attempt_at' => time(), 'dispatched_at' => 0, 'error' => '', 'update_time' => time()])) throw new \RuntimeException('仅支持重发本人已失败的通知');
    }
}
