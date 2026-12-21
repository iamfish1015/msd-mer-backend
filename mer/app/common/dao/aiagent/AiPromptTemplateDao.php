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
use app\common\model\aiagent\AiPromptTemplate;

/**
 * Class AiPromptTemplateDao
 * @package app\common\dao\aiagent
 */
class AiPromptTemplateDao extends BaseDao
{

    /**
     * @return string
     */
    protected function getModel(): string
    {
        return AiPromptTemplate::class;
    }

    /**
     * 商户端可见的提示词模板。
     */
    public function listVisible(): array
    {
        return AiPromptTemplate::getDB()->where('status', 1)->whereIn('visible_roles', ['all', 'store'])
            ->field('id,title,content,category,icon,sort')->order('sort desc')->order('id asc')->select()->toArray();
    }

    /**
     * 累计模板使用次数。
     */
    public function incUse(int $id): void
    {
        AiPromptTemplate::getDB()->where('id', $id)->where('status', 1)
            ->whereIn('visible_roles', ['all', 'store'])->inc('use_count')->update();
    }

    /**
     * 后台分页列表：支持标题关键字、分类与状态筛选。
     */
    public function getAdminList(array $where, int $page, int $limit): array
    {
        return $this->buildAdminQuery($where)
            ->order('sort', 'desc')->order('id', 'desc')
            ->page(max(1, $page), max(1, $limit))->select()->toArray();
    }

    /**
     * 后台列表总数。
     */
    public function getAdminCount(array $where): int
    {
        return (int)$this->buildAdminQuery($where)->count();
    }

    /**
     * 按主键读取模板。
     */
    public function getById(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $row = AiPromptTemplate::getDB()->where('id', $id)->find();
        return $row ? (is_array($row) ? $row : $row->toArray()) : null;
    }

    /**
     * 新增模板，返回自增 ID。
     */
    public function insertData(array $data): int
    {
        return (int)AiPromptTemplate::getDB()->insertGetId($data);
    }

    /**
     * 按主键更新模板，返回影响行数。
     */
    public function updateById(int $id, array $data): int
    {
        return (int)AiPromptTemplate::getDB()->where('id', $id)->update($data);
    }

    /**
     * 按主键删除模板，返回影响行数。
     */
    public function deleteById(int $id): int
    {
        return (int)AiPromptTemplate::getDB()->where('id', $id)->delete();
    }

    /**
     * 构造后台列表查询条件。
     */
    private function buildAdminQuery(array $where)
    {
        $query = AiPromptTemplate::getDB();
        $keyword = trim((string)($where['keyword'] ?? ''));
        if ($keyword !== '') {
            $query->where('title', 'LIKE', '%' . $keyword . '%');
        }
        $category = (string)($where['category'] ?? '');
        if ($category !== '') {
            $query->where('category', $category);
        }
        $status = $where['status'] ?? '';
        if ($status !== '' && $status !== null) {
            $query->where('status', (int)$status);
        }
        return $query;
    }

}
