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
use app\common\model\aiagent\AiSkill;

/**
 * Class AiSkillDao
 * @package app\common\dao\aiagent
 */
class AiSkillDao extends BaseDao
{

    /**
     * @return string
     */
    protected function getModel(): string
    {
        return AiSkill::class;
    }

    /**
     * 商户 Skill 列表。
     */
    public function listMer(int $merId): array
    {
        return AiSkill::getDB()->where('mer_id', $merId)->where('is_del', 0)->order('id desc')->select()->toArray();
    }

    /**
     * 商户启用的 Skill（任务选项）。
     */
    public function listEnabled(int $merId): array
    {
        return AiSkill::getDB()->where('mer_id', $merId)->where('is_del', 0)->where('status', 1)
            ->field('key,name')->select()->toArray();
    }

    /**
     * 按标识查找 Skill。
     */
    public function findKey(int $merId, string $key): ?array
    {
        $row = AiSkill::getDB()->where('mer_id', $merId)->where('key', $key)->where('is_del', 0)->find();
        return $row ? (is_array($row) ? $row : $row->toArray()) : null;
    }

    /**
     * 插入 Skill。
     */
    public function insertData(array $data): int
    {
        return (int)AiSkill::getDB()->insertGetId($data);
    }

    /**
     * 按标识更新 Skill。
     */
    public function updateByKey(int $merId, string $key, array $data): int
    {
        return (int)AiSkill::getDB()->where('mer_id', $merId)->where('key', $key)->where('is_del', 0)->update($data);
    }

}
