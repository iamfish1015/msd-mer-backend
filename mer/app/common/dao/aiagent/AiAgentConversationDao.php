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
use app\common\model\aiagent\AiAgentConversation;

/**
 * Class AiAgentConversationDao
 * @package app\common\dao\aiagent
 */
class AiAgentConversationDao extends BaseDao
{

    /**
     * @return string
     */
    protected function getModel(): string
    {
        return AiAgentConversation::class;
    }

    /**
     * 商户管理员的交互会话列表。
     */
    public function listByAdmin(int $merId, int $adminId): array
    {
        return AiAgentConversation::getDB()->where('mer_id', $merId)->where('admin_id', $adminId)
            ->where('scene', 'interactive')->whereNull('task_run_id')
            ->field('id,title,is_pin,create_time,update_time')
            ->order('is_pin desc')->order('update_time desc')->select()->toArray();
    }

    /**
     * 查找归属当前管理员的交互会话。
     */
    public function findInteractive(int $id, int $merId, int $adminId): ?array
    {
        if ($id <= 0) return null;
        $row = AiAgentConversation::getDB()->where('id', $id)->where('admin_id', $adminId)
            ->where('mer_id', $merId)->where('scene', 'interactive')->whereNull('task_run_id')->find();
        return $row ? (is_array($row) ? $row : $row->toArray()) : null;
    }

    /**
     * 按归属查找会话（不限定场景，用于反馈校验）。
     */
    public function findOwned(int $id, int $merId, int $adminId): ?array
    {
        if ($id <= 0) return null;
        $row = AiAgentConversation::getDB()->where('id', $id)->where('admin_id', $adminId)->where('mer_id', $merId)->find();
        return $row ? (is_array($row) ? $row : $row->toArray()) : null;
    }

    /**
     * 刷新会话更新时间。
     */
    public function touch(int $id, int $merId): void
    {
        AiAgentConversation::getDB()->where('id', $id)->where('mer_id', $merId)->update(['update_time' => time()]);
    }

    /**
     * 更新会话（标题、置顶）。
     */
    public function updateOwned(int $id, int $merId, int $adminId, array $data): void
    {
        AiAgentConversation::getDB()->where('id', $id)->where('admin_id', $adminId)->where('mer_id', $merId)->update($data);
    }

    /**
     * 删除会话记录。
     */
    public function deleteOwned(int $id, int $merId): void
    {
        AiAgentConversation::getDB()->where('id', $id)->where('mer_id', $merId)->delete();
    }

    /**
     * 插入会话。
     */
    public function insertData(array $data): int
    {
        return (int)AiAgentConversation::getDB()->insertGetId($data);
    }

}
