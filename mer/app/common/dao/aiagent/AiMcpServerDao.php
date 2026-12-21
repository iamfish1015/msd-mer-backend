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
use app\common\model\aiagent\AiMcpServer;

/**
 * Class AiMcpServerDao
 * @package app\common\dao\aiagent
 */
class AiMcpServerDao extends BaseDao
{

    /**
     * @return string
     */
    protected function getModel(): string
    {
        return AiMcpServer::class;
    }

    /**
     * 商户 MCP 服务列表。
     */
    public function listMer(int $merId): array
    {
        return AiMcpServer::getDB()->where('mer_id', $merId)->where('is_del', 0)->order('id desc')->select()->toArray();
    }

    /**
     * 商户启用的 MCP 服务（任务/工具目录使用）。
     */
    public function listEnabled(int $merId): array
    {
        return AiMcpServer::getDB()->where('mer_id', $merId)->where('is_del', 0)->where('status', 1)
            ->field('id,name,tools')->select()->toArray();
    }

    /**
     * 按商户查找服务。
     */
    public function findMer(int $id, int $merId): ?array
    {
        $row = AiMcpServer::getDB()->where('id', $id)->where('mer_id', $merId)->where('is_del', 0)->find();
        return $row ? (is_array($row) ? $row : $row->toArray()) : null;
    }

    /**
     * 插入服务。
     */
    public function insertData(array $data): int
    {
        return (int)AiMcpServer::getDB()->insertGetId($data);
    }

    /**
     * 更新服务。
     */
    public function updateData(int $id, int $merId, array $data): void
    {
        AiMcpServer::getDB()->where('id', $id)->where('mer_id', $merId)->update($data);
    }

}
