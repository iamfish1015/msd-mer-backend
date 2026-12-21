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
use app\common\model\aiagent\AiAgentMcpCallLog;

/**
 * Class AiAgentMcpCallLogDao
 * @package app\common\dao\aiagent
 */
class AiAgentMcpCallLogDao extends BaseDao
{

    /**
     * @return string
     */
    protected function getModel(): string
    {
        return AiAgentMcpCallLog::class;
    }

    /**
     * 调用审计分页（账号/来源/结果筛选）。
     */
    public function pageByMer(int $merId, array $filters, int $page, int $limit): array
    {
        $query = AiAgentMcpCallLog::getDB()->where('mer_id', $merId);
        if (!empty($filters['account_id'])) $query->where('account_id', (int)$filters['account_id']);
        if (!empty($filters['source'])) $query->where('source', (string)$filters['source']);
        if (!empty($filters['status'])) $query->where('status', (string)$filters['status']);
        $total = (clone $query)->count();
        $list = $query->page($page, $limit)->order('id desc')->select()->toArray();
        return ['count' => (int)$total, 'list' => $list];
    }

    /**
     * 账号最近一次调用时间映射。
     */
    public function lastCallTimes(int $merId, array $accountIds): array
    {
        $map = [];
        if (!$accountIds) return $map;
        $rows = AiAgentMcpCallLog::getDB()->where('mer_id', $merId)->whereIn('account_id', $accountIds)
            ->field('account_id, MAX(create_time) AS last_time')->group('account_id')->select()->toArray();
        foreach ($rows as $row) {
            $map[(int)$row['account_id']] = (int)$row['last_time'];
        }
        return $map;
    }

    /** 调用审计只记录稳定元数据，不记录密钥、参数或返回正文。 */
    public function append(array $data): void
    {
        AiAgentMcpCallLog::getDB()->insert($data);
    }

}
