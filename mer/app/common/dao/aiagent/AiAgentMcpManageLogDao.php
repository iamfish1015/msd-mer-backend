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
use app\common\model\aiagent\AiAgentMcpManageLog;

/**
 * Class AiAgentMcpManageLogDao
 * @package app\common\dao\aiagent
 */
class AiAgentMcpManageLogDao extends BaseDao
{

    /**
     * @return string
     */
    protected function getModel(): string
    {
        return AiAgentMcpManageLog::class;
    }

    /**
     * 管理动作审计分页（动作/结果筛选）。
     */
    public function pageByMer(int $merId, array $filters, int $page, int $limit): array
    {
        $query = AiAgentMcpManageLog::getDB()->where('mer_id', $merId);
        if (!empty($filters['account_id'])) $query->where('account_id', (int)$filters['account_id']);
        if (!empty($filters['action'])) $query->where('action', (string)$filters['action']);
        if (!empty($filters['status'])) $query->where('status', (string)$filters['status']);
        $total = (clone $query)->count();
        $list = $query->page($page, $limit)->order('id desc')->select()->toArray();
        return ['count' => (int)$total, 'list' => $list];
    }

    /**
     * 查找审计记录。
     */
    public function findMer(int $id, int $merId): ?array
    {
        $row = AiAgentMcpManageLog::getDB()->where('id', $id)->where('mer_id', $merId)->find();
        return $row ? (is_array($row) ? $row : $row->toArray()) : null;
    }

    /**
     * 预写一条进行中的管理审计。
     */
    public function begin(int $merId, int $adminId, int $accountId, int $identityId, string $action): int
    {
        $now = time();
        return (int)AiAgentMcpManageLog::getDB()->insertGetId([
            'mer_id' => $merId, 'request_id' => md5(uniqid('mgt_' . $adminId . '_', true)),
            'operator_id' => $adminId, 'account_id' => $accountId, 'identity_id' => $identityId,
            'action' => $action, 'status' => 'pending', 'error_code' => '', 'summary' => '{}',
            'create_time' => $now, 'update_time' => $now,
        ]);
    }

    /**
     * 回写审计结果。
     */
    public function finish(int $logId, string $status, string $errorCode, $summary): void
    {
        AiAgentMcpManageLog::getDB()->where('id', $logId)->update([
            'status' => $status, 'error_code' => $errorCode,
            'summary' => json_encode($summary ?? new \stdClass(), JSON_UNESCAPED_UNICODE), 'update_time' => time(),
        ]);
    }

}
