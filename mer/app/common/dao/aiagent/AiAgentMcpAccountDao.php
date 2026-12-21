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
use app\common\model\aiagent\AiAgentMcpAccount;

/**
 * Class AiAgentMcpAccountDao
 * @package app\common\dao\aiagent
 */
class AiAgentMcpAccountDao extends BaseDao
{

    /**
     * @return string
     */
    protected function getModel(): string
    {
        return AiAgentMcpAccount::class;
    }

    /**
     * 接入账号分页列表（关键词 + 状态筛选）。
     */
    public function pageByMer(int $merId, string $keyword, $status, int $page, int $limit): array
    {
        $query = AiAgentMcpAccount::getDB()->where('mer_id', $merId);
        if ($keyword !== '') $query->whereLike('name', '%' . $keyword . '%');
        if ($status !== '' && $status !== null) $query->where('status', (int)$status === 1 ? 1 : 0);
        $total = (clone $query)->count();
        $list = $query->page($page, $limit)->order('id desc')->select()->toArray();
        return ['count' => (int)$total, 'list' => $list];
    }

    /**
     * 按商户查找账号。
     */
    public function findMer(int $id, int $merId): ?array
    {
        $row = AiAgentMcpAccount::getDB()->where('id', $id)->where('mer_id', $merId)->find();
        return $row ? (is_array($row) ? $row : $row->toArray()) : null;
    }

    /**
     * 全部账号名称映射。
     */
    public function namesMap(int $merId): array
    {
        $map = [];
        foreach (AiAgentMcpAccount::getDB()->where('mer_id', $merId)->field('id,name')->select()->toArray() as $row) {
            $map[(int)$row['id']] = (string)$row['name'];
        }
        return $map;
    }

    /**
     * 身份绑定的账号数。
     */
    public function countByIdentity(int $merId, int $identityId): int
    {
        return (int)AiAgentMcpAccount::getDB()->where('mer_id', $merId)->where('identity_id', $identityId)->count();
    }

    /**
     * 插入账号。
     */
    public function insertData(array $data): int
    {
        return (int)AiAgentMcpAccount::getDB()->insertGetId($data);
    }

    /**
     * 更新账号。
     */
    public function updateData(int $id, array $data): void
    {
        AiAgentMcpAccount::getDB()->where('id', $id)->update($data);
    }

    /** 按独立密钥哈希定位账号；不会把密钥放入查询或日志。 */
    public function findByKeyHash(string $hash): ?array
    {
        $row = AiAgentMcpAccount::getDB()->where('key_hash', $hash)->find();
        return $row ? (is_array($row) ? $row : $row->toArray()) : null;
    }

    /** 轮换必须匹配版本，防止并发刷新覆盖刚生成的密钥。 */
    public function updateVersioned(int $id, int $merId, int $version, array $data): void
    {
        if (AiAgentMcpAccount::getDB()->where('id', $id)->where('mer_id', $merId)->where('version', $version)->update($data) !== 1) {
            throw new \RuntimeException('账号已变化，请刷新后重试');
        }
    }

}
