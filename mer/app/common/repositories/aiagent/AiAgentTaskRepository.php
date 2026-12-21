<?php

// +----------------------------------------------------------------------
// | CRMEB [ CRMEB赋能开发者，助力企业发展 ]
// +----------------------------------------------------------------------
// | Copyright (c) 2016-2026 https://www.crmeb.com All rights reserved.
// +----------------------------------------------------------------------
// | Licensed CRMEB并不是自由软件，未经许可不能去掉CRMEB相关版权
// +----------------------------------------------------------------------
// | Author: CRMEB Team <admin@crmeb.com>
// +----------------------------------------------------------------------


namespace app\common\repositories\aiagent;


use app\common\dao\aiagent\AiAgentTaskDao;
use app\common\dao\aiagent\AiAgentTaskRunDao;
use app\common\repositories\BaseRepository;
use Throwable;
use think\facade\Db;
use think\facade\Queue;
use think\facade\Cache;
use think\facade\Log;
use app\common\model\aiagent\AiAgentTask;
use app\common\model\aiagent\AiAgentTaskRun;
use app\common\model\aiagent\AiAgentConversation;
use app\common\model\aiagent\AiAgentMessage;

/**
 * 商户 AI 自动化任务与运行记录
 *
 * Class AiAgentTaskRepository
 * @package app\common\repositories\aiagent
 */
class AiAgentTaskRepository extends BaseRepository
{

    public function __construct(AiAgentTaskDao $dao, AiAgentTaskRunDao $runDao)
    {
        $this->dao = $dao;
        $this->runDao = $runDao;
    }

    /**
     * @var AiAgentTaskRunDao
     */
    protected $runDao;

    /**
     * 任务列表。
     */
    public function list(int $merId, int $adminId): array
    {
        return $this->dao->listByAdmin($merId, $adminId);
    }

    /**
     * 任务详情。
     */
    public function task(int $id, int $merId, int $adminId): ?array
    {
        return $this->dao->findOwned($id, $merId, $adminId);
    }

    /** 将自然语言转换为有限、可验证的业务计划；预览不会执行任何业务工具。 */
    public function previewPlan(int $merId, int $adminId, array $data): array
    {
        $instruction = trim((string)($data['instruction'] ?? ''));
        if ($instruction === '' || mb_strlen($instruction) > 4000) throw new \RuntimeException('请输入 1 至 4000 字的任务指令');
        $tools = app()->make(AiBusinessToolRepository::class)->catalog($merId, $adminId, (int)($data['autonomy'] ?? 1) === 1);
        $selected = $this->toolNames($data);
        if ($selected) $tools = array_values(array_filter($tools, static function ($tool) use ($selected) { return in_array($tool['name'], $selected, true); }));
        $names = array_column($tools, 'name');
        // 明确的单日经营日报采用固定口径，避免模型自行猜测金额和退款定义。
        $daily = preg_match('/销售额|业绩|实付金额|经营日报/u', $instruction) && preg_match('/昨日|昨天|今天|今日/u', $instruction)
            && !preg_match('/商品|分类|排名|排行|客户|会员|同比|环比|每周|每月|本月|上月|利润|不含运费|不包含运费|不包括运费/u', $instruction);
        if ($daily) {
            if (!in_array('sales_daily_report', $names, true)) throw new \RuntimeException('经营日报需要支付统计和售后统计权限，并开放经营日报汇总工具');
            if (preg_match('/昨日|昨天/u', $instruction) && preg_match('/今天|今日/u', $instruction)) throw new \RuntimeException('请明确日报统计昨日还是今日');
            $plan = ['kind' => 'sales_daily_report', 'objective' => $instruction, 'time_scope' => preg_match('/昨日|昨天/u', $instruction) ? 'yesterday' : 'today',
                'metrics' => ['实付金额', '扣退款业绩', '成功退款金额', '支付订单数', '退款订单数'], 'tools' => ['sales_daily_report'],
                'output_requirements' => '先列数据表，再说明统计日期、金额与退款口径；不编造利润或经营原因。', 'missing_information' => []];
        } else {
            $model = $this->executionModel($merId, (int)($data['model_id'] ?? 0));
            $plan = app()->make(AiAgentChatRepository::class)->parseTaskInstruction($merId, $instruction, $tools, $model);
            $plan['kind'] = 'general';
            if (!in_array($plan['time_scope'] ?? '', ['today', 'yesterday', 'week', 'month', 'unspecified'], true)) throw new \RuntimeException('任务时间范围无法识别，请明确描述');
            foreach (['metrics', 'tools', 'missing_information'] as $key) {
                if (!isset($plan[$key]) || !is_array($plan[$key]) || count($plan[$key]) > 12) throw new \RuntimeException('任务解析格式错误，请重试');
                foreach ($plan[$key] as $value) if (!is_string($value) || mb_strlen($value) > 300) throw new \RuntimeException('任务解析内容不合法');
            }
            if (array_diff($plan['tools'], $names)) throw new \RuntimeException('任务需要未开放或无权使用的工具，请调整描述');
            foreach (['objective', 'output_requirements'] as $key) if (!is_string($plan[$key] ?? null) || mb_strlen($plan[$key]) > 4000) throw new \RuntimeException('任务解析内容不合法');
        }
        $plan['timezone'] = 'Asia/Shanghai';
        $plan['source_hash'] = $this->planSource($merId, $adminId, $data);
        $plan['parsed_at'] = time();
        return ['plan' => $plan, 'signature' => $this->planSignature($plan)];
    }

    private function toolNames(array $data): array
    {
        $value = $data['tool_allowlist'] ?? [];
        return array_values(is_array($value) ? $value : (json_decode((string)$value, true) ?: []));
    }

    private function planSource(int $merId, int $adminId, array $data): string
    {
        return hash('sha256', json_encode([$merId, $adminId, trim((string)($data['instruction'] ?? '')), (int)($data['model_id'] ?? 0), (int)($data['autonomy'] ?? 1), $this->toolNames($data)], JSON_UNESCAPED_UNICODE));
    }

    private function planSignature(array $plan): string
    {
        $key = (string)env('app_key');
        if ($key === '') throw new \RuntimeException('APP_KEY 未配置，无法验证执行计划');
        return hash_hmac('sha256', json_encode($plan, JSON_UNESCAPED_UNICODE), $key);
    }

    private function executionModel(int $merId, int $id): array
    {
        $repo = app()->make(AiAgentModelRepository::class);
        $model = $id ? $repo->find($id, $merId) : null;
        if (!$id) foreach ($repo->merList($merId) as $candidate) if (!empty($candidate['supports_tools'])) { $model = $candidate; break; }
        if (!$model || (int)$model['status'] !== 1 || empty($model['supports_tools'])) throw new \RuntimeException('自动化任务需要已启用且支持业务工具的模型');
        return $model;
    }

    /** 执行日期锚定计划时刻；恢复旧运行也不会错误查询恢复当天。 */
    public function reportDate(array $plan, int $scheduledAt): string
    {
        $base = (new \DateTimeImmutable('@' . $scheduledAt))->setTimezone(new \DateTimeZone('Asia/Shanghai'));
        if ($plan['time_scope'] === 'yesterday') $base = $base->modify('-1 day');
        return $base->format('Y-m-d');
    }

    /** 固定字段的日报正文，金额完全来自权限内的真实接口，模型不负责计算。 */
    public function reportContent(array $report): string
    {
        return '### ' . $report['date'] . " 经营日报\n\n| 指标 | 数值 |\n| --- | ---: |\n"
            . '| 实付金额 | ' . $report['paid_amount'] . " 元 |\n| 扣退款业绩 | " . $report['net_amount'] . " 元 |\n| 成功退款金额 | " . $report['refund_amount']
            . " 元 |\n| 支付订单数 | " . $report['order_count'] . " 笔 |\n| 退款订单数 | " . $report['refund_order_count'] . " 笔 |\n\n统计范围：" . $report['range_start'] . ' 至 ' . $report['range_end_exclusive']
            . "（结束时间不含，Asia/Shanghai）。\n\n口径：" . $report['basis'] . "\n\n数据查询时间：" . $report['queried_at'];
    }

    /**
     * 保存任务（id 为 0 时新建）。
     * @return int 任务 ID
     * @throws Throwable
     */
    public function save(int $merId, int $adminId, int $id, array $data): int
    {
        $name = trim((string)($data['name'] ?? ''));
        $instruction = trim((string)($data['instruction'] ?? ''));
        if (!preg_match('/[^\s\x{FEFF}]/u', $name) || mb_strlen($name) > 100) throw new \RuntimeException('请输入 1 至 100 字的任务名称');
        if (!preg_match('/[^\s\x{FEFF}]/u', $instruction) || mb_strlen($instruction) > 4000) throw new \RuntimeException('请输入 1 至 4000 字的任务指令');
        foreach (['max_steps' => [3, 12, 10], 'timeout' => [30, 600, 300]] as $field => $range) {
            $value = $data[$field] ?? $range[2];
            if ((array_key_exists($field, $data) && $data[$field] === null) || filter_var($value, FILTER_VALIDATE_INT) === false || (int)$value < $range[0] || (int)$value > $range[1]) throw new \RuntimeException($field === 'max_steps' ? '工具轮数上限应为 3 至 12 的整数' : '软超时应为 30 至 600 秒的整数');
        }
        $row = ['name' => $name, 'instruction' => $instruction, 'model_id' => (int)($data['model_id'] ?? 0), 'server_ids' => json_encode(array_values((array)($data['server_ids'] ?? [])), JSON_UNESCAPED_UNICODE), 'skill_keys' => json_encode(array_values((array)($data['skill_keys'] ?? [])), JSON_UNESCAPED_UNICODE), 'tool_allowlist' => json_encode($this->toolNames($data), JSON_UNESCAPED_UNICODE), 'schedule_type' => (int)($data['schedule_type'] ?? 2), 'schedule_value' => trim((string)($data['schedule_value'] ?? '')), 'max_steps' => max(1, (int)($data['max_steps'] ?? 10)), 'timeout' => max(30, (int)($data['timeout'] ?? 300)), 'notify_channels' => json_encode(array_values((array)($data['notify_channels'] ?? [])), JSON_UNESCAPED_UNICODE), 'notify_email' => trim((string)($data['notify_email'] ?? '')), 'status' => (int)($data['status'] ?? 1) === 1 ? 1 : 0, 'update_time' => time()];
        $row = array_replace($row, app()->make(AiAgentNotificationRepository::class)->validateTask($data, $merId));
        $row['autonomy'] = (int)($data['autonomy'] ?? 1) === 1 ? 1 : 2;
        $row['timeout'] = min(600, $row['timeout']);
        $row['max_steps'] = min(12, $row['max_steps']);
        $plan = (array)($data['execution_plan'] ?? []);
        if ($id && !empty($data['reuse_saved_plan']) && !$plan && empty($data['plan_signature'])) {
            // 仅复用当前账号已保存的计划；不信任客户端回传内容，也不受预览签名 15 分钟期限影响。
            $saved = $this->task($id, $merId, $adminId);
            if (!$saved) throw new \RuntimeException('任务不存在');
            $plan = json_decode((string)($saved['execution_plan'] ?? ''), true) ?: [];
            $source = $this->planSource($merId, $adminId, $data);
            if (!$plan || ($plan['source_hash'] ?? '') !== $source || $source !== $this->planSource($merId, $adminId, $saved)) throw new \RuntimeException('任务指令、模型或工具范围已变化，请重新解析任务描述');
        } elseif (!$plan || !hash_equals($this->planSignature($plan), (string)($data['plan_signature'] ?? '')) || ($plan['source_hash'] ?? '') !== $this->planSource($merId, $adminId, $data) || (int)($plan['parsed_at'] ?? 0) < time() - 900) throw new \RuntimeException('请先解析任务描述并确认执行计划');
        if (!empty($plan['missing_information'])) throw new \RuntimeException('请补充任务描述：' . implode('；', $plan['missing_information']));
        $this->executionModel($merId, $row['model_id']);
        $row['execution_plan'] = json_encode($plan, JSON_UNESCAPED_UNICODE);
        $next = $this->nextTime($row['schedule_type'], $row['schedule_value'], time());
        $row['next_run_time'] = $row['status'] ? $next : 0;
        $tools = app()->make(AiBusinessToolRepository::class)->catalog($merId, $adminId, $row['autonomy'] === 1);
        $selected = array_values(array_unique(array_map('strval', (array)($data['tool_allowlist'] ?? []))));
        if (array_diff($selected, array_column($tools, 'name'))) throw new \RuntimeException('任务包含当前角色无权使用的工具');
        $row['tool_allowlist'] = json_encode($selected, JSON_UNESCAPED_UNICODE);
        if ($row['model_id'] > 0) {
            $model = app()->make(AiAgentModelRepository::class)->find($row['model_id'], $merId);
            if (!$model || (int)$model['status'] !== 1) throw new \RuntimeException('任务模型不存在或未启用');
        }
        if ($id) {
            if (!$this->task($id, $merId, $adminId)) throw new \RuntimeException('任务不存在');
            $this->dao->updateData($id, $row);
            return $id;
        }
        $row += ['mer_id' => $merId, 'admin_id' => $adminId, 'is_del' => 0, 'create_time' => time(), 'last_run_time' => 0, 'next_run_time' => $row['next_run_time']];
        return $this->dao->insertData($row);
    }

    /**
     * 软删除任务。
     */
    public function delete(int $id, int $merId, int $adminId): void
    {
        if (!$this->task($id, $merId, $adminId)) throw new \RuntimeException('任务不存在');
        $this->dao->updateData($id, ['is_del' => 1, 'update_time' => time()]);
    }

    /**
     * 启停任务。
     */
    public function status(int $id, int $merId, int $adminId, int $status): void
    {
        $task = $this->task($id, $merId, $adminId);
        if (!$task) throw new \RuntimeException('任务不存在');
        $this->dao->updateData($id, ['status' => $status === 1 ? 1 : 0, 'next_run_time' => $status === 1 ? $this->nextTime((int)$task['schedule_type'], $task['schedule_value'], time()) : 0, 'update_time' => time()]);
    }

    /**
     * 手动触发一次任务运行。
     * @return int 运行记录 ID
     */
    public function trigger(int $id, int $merId, int $adminId): int
    {
        $task = $this->task($id, $merId, $adminId);
        if (!$task) throw new \RuntimeException('任务不存在');
        if (!(int)$task['status']) throw new \RuntimeException('请先启用任务');
        $runId = $this->enqueue($id, time(), 2);
        if (!$runId) throw new \RuntimeException('此任务已有执行或待处理结果，请先完成处理');
        $this->dispatch($runId);
        return $runId;
    }

    /**
     * 某任务的运行记录。
     */
    public function runs(int $id, int $merId, int $adminId): array
    {
        if (!$this->task($id, $merId, $adminId)) throw new \RuntimeException('任务不存在');
        return $this->runDao->listByTask($merId, $adminId, $id);
    }

    /**
     * 运行记录列表（附带任务名）。
     */
    public function runList(int $merId, int $adminId, int $page, int $limit, int $taskId = 0, bool $chatOnly = false, string $taskName = ''): array
    {
        return $this->runDao->pageAllWithTask($merId, $adminId, $page, $limit, $taskId, $chatOnly, $taskName);
    }

    /**
     * 运行记录详情。
     */
    public function runRead(int $id, int $merId, int $adminId): array
    {
        $row = $this->runDao->findOwnedWithTask($id, $merId, $adminId);
        if (!$row) throw new \RuntimeException('运行记录不存在');
        $startedAt = (int)($row['started_at'] ?? 0);
        $finishedAt = (int)($row['finished_at'] ?? 0);
        $row['duration'] = $startedAt > 0 && $finishedAt >= $startedAt ? $finishedAt - $startedAt : null;
        $conversation = AiAgentConversation::getDB()->where('task_run_id', $id)->where('mer_id', $merId)->where('admin_id', $adminId)->find();
        $row['conversation_id'] = $conversation ? (int)$conversation['id'] : 0;
        $row['messages'] = $conversation ? app()->make(AiAgentChatRepository::class)->messages((int)$conversation['id']) : [];
        return $row;
    }

    /** 精确时间规则；所有日期固定使用上海时区。 */
    public function nextTime(int $type, string $value, int $after): int
    {
        $base = (new \DateTimeImmutable('@' . $after))->setTimezone(new \DateTimeZone('Asia/Shanghai'));
        if ($type === 1) {
            if (!ctype_digit($value) || (int)$value < 1 || (int)$value > 43200) throw new \RuntimeException('间隔应为 1 至 43200 分钟');
            return $after + (int)$value * 60;
        }
        $parts = explode('|', $value);
        $clock = $type === 2 ? $value : ($parts[1] ?? '');
        if (!preg_match('/^(\d{2}):(\d{2})$/', $clock, $m) || (int)$m[1] > 23 || (int)$m[2] > 59) throw new \RuntimeException('执行时间格式应为 HH:mm');
        $candidate = $base->setTime((int)$m[1], (int)$m[2], 0);
        if ($type === 2) { if ($candidate->getTimestamp() <= $after) $candidate = $candidate->modify('+1 day'); }
        elseif ($type === 3) {
            if (count($parts) !== 2 || !ctype_digit($parts[0]) || (int)$parts[0] < 1 || (int)$parts[0] > 7) throw new \RuntimeException('请选择正确的星期');
            $candidate = $candidate->modify('+' . (((int)$parts[0] - (int)$base->format('N') + 7) % 7) . ' days');
            if ($candidate->getTimestamp() <= $after) $candidate = $candidate->modify('+7 days');
        } elseif ($type === 4) {
            if (count($parts) !== 2 || !ctype_digit($parts[0]) || (int)$parts[0] < 1 || (int)$parts[0] > 28) throw new \RuntimeException('每月执行日期应为 1 至 28 日');
            $candidate = $candidate->setDate((int)$base->format('Y'), (int)$base->format('m'), (int)$parts[0]);
            if ($candidate->getTimestamp() <= $after) $candidate = $candidate->modify('+1 month');
        } else throw new \RuntimeException('不支持的定时规则');
        return $candidate->getTimestamp();
    }

    /** 单事务锁定任务，并以计划时刻唯一键防止重复生成。历史 queued 不参与执行。 */
    public function enqueue(int $taskId, int $scheduledAt, int $triggerType): int
    {
        return Db::transaction(function () use ($taskId, $scheduledAt, $triggerType) {
            $task = AiAgentTask::getDB()->where('id', $taskId)->where('is_del', 0)->lock(true)->find();
            if (!$task || ($triggerType === 1 && (!(int)$task['status'] || (int)$task['next_run_time'] !== $scheduledAt))) return 0;
            $key = $triggerType === 1 ? 'scheduled:' . $taskId . ':' . $scheduledAt : 'manual:' . bin2hex(random_bytes(16));
            if (AiAgentTaskRun::getDB()->where('dispatch_key', $key)->count()) { if ($triggerType === 1) $this->dao->updateData($taskId, ['next_run_time' => $this->nextTime((int)$task['schedule_type'], $task['schedule_value'], time())]); return 0; }
            if (AiAgentTaskRun::getDB()->where('task_id', $taskId)->whereNotNull('dispatch_key')->whereIn('status', ['queued', 'running', 'waiting_confirmation', 'waiting_input'])->count()) return 0;
            $id = $this->runDao->insertData(['task_id' => $taskId, 'mer_id' => $task['mer_id'], 'admin_id' => $task['admin_id'], 'status' => 'queued', 'trigger_type' => $triggerType, 'trigger_time' => $scheduledAt, 'dispatch_key' => $key, 'create_time' => time(), 'update_time' => time(), 'diagnostic' => '等待投递至任务队列', 'notification_created' => 0]);
            if ($triggerType === 1) $this->dao->updateData($taskId, ['next_run_time' => $this->nextTime((int)$task['schedule_type'], $task['schedule_value'], time()), 'update_time' => time()]);
            return $id;
        });
    }

    public function dispatch(int $runId): void
    {
        $claimed = AiAgentTaskRun::getDB()->where('id', $runId)->where('status', 'queued')->whereNotNull('dispatch_key')
            ->where('attempts', '<', 3)->where('last_attempt_at', '<=', time() - 120)
            ->update(['dispatched_at' => time(), 'last_attempt_at' => time(), 'attempts' => Db::raw('attempts+1'), 'diagnostic' => '已投递，等待消费者领取']);
        if (!$claimed) return;
        try {
            if (!Queue::connection('ai_tasks')->push(\crmeb\jobs\AiAgentTaskJob::class, ['run_id' => $runId], 'ai_agent_tasks')) throw new \RuntimeException('任务队列暂时不可用');
        } catch (Throwable $e) {
            AiAgentTaskRun::getDB()->where('id', $runId)->where('status', 'queued')->update(['diagnostic' => '投递失败，120 秒后重试：' . mb_substr($e->getMessage(), 0, 300)]);
            Log::error('AI task dispatch failed: ' . $runId . ' ' . $e->getMessage());
        }
    }

    /** 先恢复/终结阻塞记录，再调度；停机只补一条最近错过的计划，避免报告风暴。 */
    public function tick(): void
    {
        foreach (AiAgentTaskRun::getDB()->whereNotNull('dispatch_key')->whereIn('status', ['running', 'waiting_confirmation', 'waiting_input'])->where('update_time', '<', time() - 900)->limit(50)->select() as $run) {
            $this->finish((int)$run['id'], 'failed', '', '执行或等待用户处理已超时，请重新运行');
        }
        foreach (AiAgentTaskRun::getDB()->whereNotNull('dispatch_key')->where('status', 'queued')->where('last_attempt_at', '<=', time() - 120)->limit(50)->select() as $run) {
            try {
                if ((int)$run['attempts'] >= 3) $this->finish((int)$run['id'], 'failed', '', '已投递 3 次仍未开始执行，请检查队列消费者和数据库连接');
                else $this->dispatch((int)$run['id']);
            } catch (Throwable $e) { Log::error('AI task queue recovery failed: ' . $run['id'] . ' ' . $e->getMessage()); }
        }
        foreach (AiAgentTask::getDB()->where('is_del', 0)->where('status', 1)->where('next_run_time', 0)->limit(50)->select() as $task) {
            try { AiAgentTask::getDB()->where('id', $task['id'])->where('next_run_time', 0)->update(['next_run_time' => $this->nextTime((int)$task['schedule_type'], $task['schedule_value'], time())]); }
            catch (Throwable $e) { Log::error('AI task invalid schedule: ' . $task['id'] . ' ' . $e->getMessage()); }
        }
        foreach (AiAgentTask::getDB()->where('is_del', 0)->where('status', 1)->where('next_run_time', '>', 0)->where('next_run_time', '<=', time())->limit(50)->select() as $task) {
            try {
                if (!app()->make(AiAgentWorkbenchRepository::class)->isEnabled((int)$task['mer_id'], 'task')) continue;
                $scheduled = $this->latestDueTime((int)$task['schedule_type'], $task['schedule_value'], (int)$task['next_run_time'], time());
                if ($scheduled !== (int)$task['next_run_time']) AiAgentTask::getDB()->where('id', $task['id'])->where('next_run_time', $task['next_run_time'])->update(['next_run_time' => $scheduled]);
                $id = $this->enqueue((int)$task['id'], $scheduled, 1);
                if ($id) $this->dispatch($id);
            } catch (Throwable $e) { Log::error('AI task scheduling failed: ' . $task['id'] . ' ' . $e->getMessage()); }
        }
        Cache::store('redis')->set('ai_task_scheduler_heartbeat', time(), 180);
        Cache::store('redis')->delete('ai_task_scheduler_error');
    }

    public function latestDueTime(int $type, string $value, int $scheduled, int $now): int
    {
        if ($type === 1) return $scheduled + (int)floor(max(0, $now - $scheduled) / ((int)$value * 60)) * (int)$value * 60;
        $base = (new \DateTimeImmutable('@' . $now))->setTimezone(new \DateTimeZone('Asia/Shanghai'));
        $lookback = $type === 2 ? '-1 day' : ($type === 3 ? '-7 days' : '-1 month');
        $candidate = $this->nextTime($type, $value, $base->modify($lookback)->getTimestamp() - 1);
        return $candidate <= $now ? max($scheduled, $candidate) : $scheduled;
    }

    /** 只显示当前运行环境的心跳，不声称已探测远程服务器。 */
    public function diagnostics(): array
    {
        $scheduler = (int)Cache::store('redis')->get('ai_task_scheduler_heartbeat', 0);
        $worker = (int)Cache::store('redis')->get('ai_task_worker_heartbeat', 0);
        return ['scheduler_last_seen' => $scheduler, 'scheduler_healthy' => $scheduler >= time() - 180 && !Cache::store('redis')->get('ai_task_scheduler_error'), 'scheduler_error' => (string)Cache::store('redis')->get('ai_task_scheduler_error', ''),
            'worker_last_seen' => $worker, 'queue_size' => (int)Queue::connection('ai_tasks')->size('ai_agent_tasks'),
            'message' => '调度每分钟扫描；同一运行最多投递 3 次、间隔 120 秒。停机仅补最近一期；超过期限失败会解除阻塞。'];
    }

    /** 队列消费只传运行编号；凭证在执行内存中创建，退出时撤销。 */
    public function executeRun(int $runId): void
    {
        Cache::store('redis')->set('ai_task_worker_heartbeat', time(), 86400);
        $run = AiAgentTaskRun::getDB()->where('id', $runId)->whereNotNull('dispatch_key')->find();
        if (!$run || $run['status'] !== 'queued') return;
        $task = $this->task((int)$run['task_id'], (int)$run['mer_id'], (int)$run['admin_id']);
        if (!$task || !(int)$task['status'] || !app()->make(AiAgentWorkbenchRepository::class)->isEnabled((int)$run['mer_id'], 'task')) { $this->finish($runId, 'failed', '', '任务已删除、停用或自动化服务已关闭'); return; }
        if (!AiAgentTaskRun::getDB()->where('id', $runId)->where('status', 'queued')->update(['status' => 'running', 'started_at' => time(), 'update_time' => time(), 'diagnostic' => '消费者已领取，正在执行'])) return;
        $token = '';
        try {
            [$admin] = app()->make(AiBusinessToolRepository::class)->actor((int)$run['mer_id'], (int)$run['admin_id']);
            $issued = app()->make(\crmeb\services\security\CoreAuthTokenService::class)->createMerchantToken($admin);
            $token = (string)$issued['token'];
            $context = ['mer_id' => (int)$run['mer_id'], 'admin_id' => (int)$run['admin_id'], 'token' => $token];
            foreach ($this->streamRun($run->toArray(), $task, '', $context) as $event) { /* 非浏览器执行：事件持久化到结果会话。 */ }
        } catch (Throwable $e) { $this->finish($runId, 'failed', '', mb_substr($e->getMessage(), 0, 500)); }
        finally { if ($token !== '') app()->make(\crmeb\services\security\CoreAuthTokenService::class)->clearToken($token); }
    }

    public function streamRun(array $run, array $task, string $message = '', ?array $context = null): \Generator
    {
        $model = (int)$task['model_id'] ? app()->make(AiAgentModelRepository::class)->find((int)$task['model_id'], (int)$task['mer_id']) : null;
        if (!(int)$task['model_id']) {
            $models = app()->make(AiAgentModelRepository::class)->merList((int)$task['mer_id']);
            foreach ($models as $candidate) if (!empty($candidate['supports_tools'])) { $model = $candidate; break; }
        }
        if ((int)$task['model_id'] && (!$model || (int)$model['status'] !== 1)) throw new \RuntimeException('任务模型不存在或已停用');
        $conversation = AiAgentConversation::getDB()->where('task_run_id', $run['id'])->where('mer_id', $task['mer_id'])->where('admin_id', $task['admin_id'])->find();
        $task['run_id'] = (int)$run['id'];
        $plan = json_decode($task['execution_plan'] ?? '', true) ?: $this->previewPlan((int)$task['mer_id'], (int)$task['admin_id'], $task)['plan'];
        if (!empty($plan['missing_information'])) throw new \RuntimeException('任务描述需要补充：' . implode('；', $plan['missing_information']));
        $task['execution_plan'] = $plan;
        $task['scheduled_at'] = (int)($run['trigger_time'] ?: time());
        $task['report_date'] = $this->reportDate($plan, (int)($run['trigger_time'] ?: time()));
        $task['execution_context'] = $context;
        $content = ''; $status = 'failed'; $error = '';
        foreach (app()->make(AiAgentChatRepository::class)->chat((int)$task['mer_id'], (int)$task['admin_id'], $conversation ? (int)$conversation['id'] : 0, $message !== '' ? $message : $task['instruction'], $model, '', json_decode($task['skill_keys'], true) ?: [], $task) as $event) {
            if ($event['event'] === 'answer_reset') $content = '';
            if ($event['event'] === 'delta') $content .= $event['text'];
            if ($event['event'] === 'error') $error = $event['msg'] ?? 'AI 执行失败';
            if ($event['event'] === 'done') $status = $event['status'] === 'completed' ? 'success' : $event['status'];
            if ($event['event'] === 'done' || $event['event'] === 'error') $this->finish((int)$run['id'], $status, $content, $error);
            yield $event;
        }
    }

    public function finish(int $runId, string $status, string $content, string $error = ''): void
    {
        $changed = AiAgentTaskRun::getDB()->where('id', $runId)->whereNotNull('dispatch_key')->whereIn('status', ['queued', 'running', 'waiting_confirmation', 'waiting_input'])->update(['status' => $status, 'summary' => $content, 'error' => $error, 'diagnostic' => $error !== '' ? mb_substr($error, 0, 500) : ($status === 'success' ? '已生成结果会话' : '等待用户处理'), 'finished_at' => in_array($status, ['waiting_confirmation', 'waiting_input'], true) ? 0 : time(), 'read_at' => 0, 'update_time' => time()]);
        if (!$changed) return;
        $run = AiAgentTaskRun::getDB()->where('id', $runId)->find();
        if ($run) $this->dao->updateData((int)$run['task_id'], ['last_run_time' => time(), 'update_time' => time()]);
        try { app()->make(AiAgentNotificationRepository::class)->enqueue($runId); }
        catch (Throwable $e) { Log::error('AI notification outbox creation failed: run=' . $runId); }
    }

    public function markRead(int $id, int $merId, int $adminId): void
    {
        AiAgentTaskRun::getDB()->where('id', $id)->where('mer_id', $merId)->where('admin_id', $adminId)->whereNotIn('status', ['queued', 'running'])->update(['read_at' => time()]);
    }

    public function updates(int $merId, int $adminId): array
    {
        return AiAgentTaskRun::getDB()->where('mer_id', $merId)->where('admin_id', $adminId)->whereNotNull('dispatch_key')->field('task_id,MAX(id) latest_id,MAX(update_time) changed_at,SUM(IF(read_at=0 AND status NOT IN ("queued","running"),1,0)) unread_count')->group('task_id')->select()->toArray();
    }

}
