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
use app\common\model\aiagent\AiAgentMcpIdentity;

/**
 * Class AiAgentMcpIdentityDao
 * @package app\common\dao\aiagent
 */
class AiAgentMcpIdentityDao extends BaseDao
{

    /**
     * @return string
     */
    protected function getModel(): string
    {
        return AiAgentMcpIdentity::class;
    }

    /**
     * 商户 MCP 身份列表。
     */
    public function listMer(int $merId): array
    {
        return AiAgentMcpIdentity::getDB()->where('mer_id', $merId)->order('id desc')->select()->toArray();
    }

    /**
     * 按商户查找身份。
     */
    public function findMer(int $id, int $merId): ?array
    {
        $row = AiAgentMcpIdentity::getDB()->where('id', $id)->where('mer_id', $merId)->find();
        return $row ? (is_array($row) ? $row : $row->toArray()) : null;
    }

    /**
     * 启用身份的选项列表。
     */
    public function listEnabled(int $merId): array
    {
        return AiAgentMcpIdentity::getDB()->where('mer_id', $merId)->where('status', 1)
            ->field('id,name')->order('id desc')->select()->toArray();
    }

    /**
     * 身份名称映射。
     */
    public function namesMap(int $merId): array
    {
        $map = [];
        foreach (AiAgentMcpIdentity::getDB()->where('mer_id', $merId)->field('id,name,status')->select()->toArray() as $row) {
            $map[(int)$row['id']] = (array)$row;
        }
        return $map;
    }

    /**
     * 插入身份。
     */
    public function insertData(array $data): int
    {
        return (int)AiAgentMcpIdentity::getDB()->insertGetId($data);
    }

    /**
     * 更新身份。
     */
    public function updateData(int $id, int $merId, array $data): void
    {
        AiAgentMcpIdentity::getDB()->where('id', $id)->where('mer_id', $merId)->update($data);
    }

}
