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

namespace app\common\dao\aiagent;


use app\common\dao\BaseDao;
use app\common\model\aiagent\AiAgentTaskRun;

/**
 * Class AiAgentTaskRunDao
 * @package app\common\dao\aiagent
 */
class AiAgentTaskRunDao extends BaseDao
{

    /**
     * @return string
     */
    protected function getModel(): string
    {
        return AiAgentTaskRun::class;
    }

    /**
     * 某任务的运行记录。
     */
    public function listByTask(int $merId, int $adminId, int $taskId): array
    {
        return AiAgentTaskRun::getDB()->where('mer_id', $merId)->where('admin_id', $adminId)
            ->where('task_id', $taskId)->order('id desc')->select()->toArray();
    }

    /**
     * 运行记录列表（附带任务名）。
     */
    public function listAllWithTask(int $merId, int $adminId): array
    {
        return AiAgentTaskRun::getDB()->alias('r')->leftJoin('ai_agent_task t', 't.id = r.task_id')
            ->where('r.mer_id', $merId)->where('r.admin_id', $adminId)
            ->field('r.*,t.name task_name')->order('r.id desc')->select()->toArray();
    }

    /**
     * 当前管理员的运行记录分页（附带任务名）。
     *
     * @return array{list: array, count: int}
     */
    public function pageAllWithTask(int $merId, int $adminId, int $page, int $limit, int $taskId = 0, bool $chatOnly = false, string $taskName = ''): array
    {
        $query = AiAgentTaskRun::getDB()->alias('r')->leftJoin('ai_agent_task t', 't.id = r.task_id')
            ->where('r.mer_id', $merId)->where('r.admin_id', $adminId);
        if ($taskId > 0) $query->where('r.task_id', $taskId);
        if ($chatOnly) $query->whereNotNull('r.dispatch_key');
        if (trim($taskName) !== '') $query->whereLike('t.name', '%' . trim($taskName) . '%');
        $count = (int)(clone $query)->count();
        $fields = $chatOnly ? 'r.id,r.task_id,r.status,r.trigger_time,r.started_at,r.finished_at,r.create_time,r.read_at,r.update_time,t.name task_name' : 'r.*,t.name task_name';
        $list = $query->field($fields)->order('r.id desc')
            ->page(max(1, $page), max(1, min(50, $limit)))->select()->toArray();
        return ['count' => $count, 'list' => $list];
    }

    /**
     * 查找运行记录。
     */
    public function findOwned(int $id, int $merId, int $adminId): ?array
    {
        $row = AiAgentTaskRun::getDB()->where('id', $id)->where('mer_id', $merId)->where('admin_id', $adminId)->find();
        return $row ? (is_array($row) ? $row : $row->toArray()) : null;
    }

    /**
     * 查找运行记录并附任务名。
     */
    public function findOwnedWithTask(int $id, int $merId, int $adminId): ?array
    {
        $row = AiAgentTaskRun::getDB()->alias('r')->leftJoin('ai_agent_task t', 't.id = r.task_id')
            ->where('r.id', $id)->where('r.mer_id', $merId)->where('r.admin_id', $adminId)
            ->field('r.*,t.name task_name')->find();
        return $row ? (is_array($row) ? $row : $row->toArray()) : null;
    }

    /**
     * 插入运行记录。
     */
    public function insertData(array $data): int
    {
        return (int)AiAgentTaskRun::getDB()->insertGetId($data);
    }

}
