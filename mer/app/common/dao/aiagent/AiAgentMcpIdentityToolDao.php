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
use app\common\model\aiagent\AiAgentMcpIdentityTool;

/**
 * Class AiAgentMcpIdentityToolDao
 * @package app\common\dao\aiagent
 */
class AiAgentMcpIdentityToolDao extends BaseDao
{

    /**
     * @return string
     */
    protected function getModel(): string
    {
        return AiAgentMcpIdentityTool::class;
    }

    /**
     * 批量取身份授权的工具清单。
     */
    public function toolMap(int $merId, array $identityIds): array
    {
        $map = [];
        if (!$identityIds) return $map;
        $rows = AiAgentMcpIdentityTool::getDB()->where('mer_id', $merId)->whereIn('identity_id', $identityIds)
            ->order('id asc')->select()->toArray();
        foreach ($rows as $row) {
            $map[(int)$row['identity_id']][] = (string)$row['tool_name'];
        }
        return $map;
    }

    /**
     * 重写身份的工具授权。
     */
    public function replaceTools(int $merId, int $identityId, array $tools, int $now): void
    {
        AiAgentMcpIdentityTool::getDB()->where('mer_id', $merId)->where('identity_id', $identityId)->delete();
        foreach ($tools as $name) {
            AiAgentMcpIdentityTool::getDB()->insert([
                'mer_id' => $merId, 'identity_id' => $identityId, 'tool_name' => (string)$name, 'create_time' => $now,
            ]);
        }
    }

}
