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
use app\common\model\aiagent\AiModel;

/**
 * Class AiModelDao
 * @package app\common\dao\aiagent
 */
class AiModelDao extends BaseDao
{

    /**
     * @return string
     */
    protected function getModel(): string
    {
        return AiModel::class;
    }

    /**
     * 商户可用模型列表（默认模型在前）。
     */
    public function merList(int $merId): array
    {
        return AiModel::getDB()->where('mer_id', $merId)->where('is_del', 0)->where('status', 1)
            ->order('is_default desc')->order('sort desc')->select()->toArray();
    }

    public function allMerList(int $merId): array
    {
        return AiModel::getDB()->where('mer_id', $merId)->where('is_del', 0)
            ->order('is_default desc')->order('sort desc')->order('id desc')->select()->toArray();
    }

    public function updateMer(int $id, int $merId, array $data): int
    {
        return (int)AiModel::getDB()->where('id', $id)->where('mer_id', $merId)->where('is_del', 0)->update($data);
    }

    /**
     * 任务可选模型（精简字段）。
     */
    public function taskModels(int $merId): array
    {
        return AiModel::getDB()->where('mer_id', $merId)->where('is_del', 0)->where('status', 1)
            ->field('id,name,model')->select()->toArray();
    }

    /**
     * 清除商户其它默认模型标记。
     */
    public function clearDefault(int $merId): void
    {
        AiModel::getDB()->where('mer_id', $merId)->where('is_default', 1)
            ->update(['is_default' => 0, 'update_time' => time()]);
    }

    /**
     * 按商户查找未删除模型。
     */
    public function findMer(int $id, int $merId): ?array
    {
        $row = AiModel::getDB()->where('id', $id)->where('mer_id', $merId)->where('is_del', 0)->find();
        return $row ? (is_array($row) ? $row : $row->toArray()) : null;
    }

    /**
     * 插入模型记录。
     */
    public function insertData(array $data): int
    {
        return (int)AiModel::getDB()->insertGetId($data);
    }

}
