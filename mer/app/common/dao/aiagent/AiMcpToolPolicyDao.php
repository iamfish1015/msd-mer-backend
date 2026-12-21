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
use app\common\model\aiagent\AiMcpToolPolicy;
use think\facade\Db;

/**
 * Class AiMcpToolPolicyDao
 * @package app\common\dao\aiagent
 */
class AiMcpToolPolicyDao extends BaseDao
{

    /**
     * @return string
     */
    protected function getModel(): string
    {
        return AiMcpToolPolicy::class;
    }

    /**
     * 某服务的逐工具策略。
     */
    public function listByServer(int $merId, int $serverId, bool $lock = false): array
    {
        return AiMcpToolPolicy::getDB()->where('mer_id', $merId)->where('server_id', $serverId)->lock($lock)->select()->toArray();
    }

    /**
     * 商户全部工具策略。
     */
    public function listMer(int $merId): array
    {
        return AiMcpToolPolicy::getDB()->where('mer_id', $merId)->select()->toArray();
    }

    /**
     * 查找服务的单个工具策略。
     */
    public function findByName(int $merId, int $serverId, string $toolName): ?array
    {
        $row = AiMcpToolPolicy::getDB()->where('mer_id', $merId)->where('server_id', $serverId)->where('tool_name', $toolName)->find();
        return $row ? (is_array($row) ? $row : $row->toArray()) : null;
    }

    /**
     * 插入工具策略。
     */
    public function insertData(array $data): int
    {
        return (int)AiMcpToolPolicy::getDB()->insertGetId($data);
    }

    /** 同步事务内批量补齐新工具，避免逐工具往返数据库。 */
    public function insertBatch(array $rows): void
    {
        if ($rows) AiMcpToolPolicy::getDB()->insertAll($rows, 200);
    }

    /** 已锁定策略行的结构变更批量撤销授权，版本在数据库中递增。 */
    public function resetSchemas(int $merId, int $serverId, array $changes, int $now): void
    {
        foreach (array_chunk($changes, 200, true) as $chunk) {
            $cases = []; $bind = [];
            foreach ($chunk as $id => $hash) {
                $key = 'schema_' . (int)$id;
                $cases[] = 'WHEN ' . (int)$id . ' THEN :' . $key;
                $bind[$key] = $hash;
            }
            AiMcpToolPolicy::getDB()->where('mer_id', $merId)->where('server_id', $serverId)
                ->whereIn('id', array_keys($chunk))->update([
                    'schema_hash' => Db::raw('CASE id ' . implode(' ', $cases) . ' ELSE schema_hash END', $bind),
                    'policy_status' => 'pending_review', 'risk_level' => 'unclassified',
                    'allow_interactive' => 0, 'allow_unattended' => 0,
                    'policy_version' => Db::raw('policy_version + 1'), 'update_time' => $now,
                ]);
        }
    }

    /** 人工审核使用页面读取的版本及结构，防止覆盖同步产生的待审核状态。 */
    public function updateReviewed(int $merId, int $serverId, string $toolName, string $hash, int $version, array $data): void
    {
        $data['policy_version'] = Db::raw('policy_version + 1');
        $updated = AiMcpToolPolicy::getDB()->where('mer_id', $merId)->where('server_id', $serverId)
            ->where('tool_name', $toolName)->where('schema_hash', $hash)->where('policy_version', $version)->update($data);
        if ($updated !== 1) throw new \RuntimeException('工具结构或策略已变化，请重新打开工具策略后审核');
    }

    /**
     * 更新单个工具策略。
     */
    public function updateByName(int $merId, int $serverId, string $toolName, array $data): void
    {
        AiMcpToolPolicy::getDB()->where('mer_id', $merId)->where('server_id', $serverId)->where('tool_name', $toolName)->update($data);
    }

    /**
     * 可授权工具目录（带所属服务信息与工具描述）。
     */
    public function catalog(int $merId): array
    {
        return AiMcpToolPolicy::getDB()->alias('p')->join('ai_mcp_server s', 's.id = p.server_id')
            ->where('p.mer_id', $merId)->where('s.mer_id', $merId)->where('s.is_del', 0)
            ->field('p.tool_name, p.policy_status, p.risk_level, s.server_key, s.name AS server_name, s.tools AS server_tools')
            ->select()->toArray();
    }

}
