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
use app\common\model\aiagent\AiAgentTask;

/**
 * Class AiAgentTaskDao
 * @package app\common\dao\aiagent
 */
class AiAgentTaskDao extends BaseDao
{

    /**
     * @return string
     */
    protected function getModel(): string
    {
        return AiAgentTask::class;
    }

    /**
     * 商户管理员的任务列表。
     */
    public function listByAdmin(int $merId, int $adminId): array
    {
        return AiAgentTask::getDB()->where('mer_id', $merId)->where('admin_id', $adminId)
            ->where('is_del', 0)->order('id desc')->select()->toArray();
    }

    /**
     * 查找归属当前管理员的任务。
     */
    public function findOwned(int $id, int $merId, int $adminId): ?array
    {
        if ($id <= 0) return null;
        $row = AiAgentTask::getDB()->where('id', $id)->where('mer_id', $merId)
            ->where('admin_id', $adminId)->where('is_del', 0)->find();
        return $row ? (is_array($row) ? $row : $row->toArray()) : null;
    }

    /**
     * 插入任务。
     */
    public function insertData(array $data): int
    {
        return (int)AiAgentTask::getDB()->insertGetId($data);
    }

    /**
     * 更新任务。
     */
    public function updateData(int $id, array $data): void
    {
        AiAgentTask::getDB()->where('id', $id)->update($data);
    }

    /**
     * 商户全部任务数（能力诊断用）。
     */
    public function countByMer(int $merId): int
    {
        return (int)AiAgentTask::getDB()->where('mer_id', $merId)->where('is_del', 0)->count();
    }

}
