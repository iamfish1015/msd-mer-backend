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

namespace app\common\repositories\system\merchant;

use app\common\dao\system\merchant\MerchantQualificationDao as Dao;
use app\common\model\system\merchant\MerchantQualification;
use app\common\model\store\StoreCategory;
use app\common\repositories\BaseRepository;
use think\exception\ValidateException;

class MerchantQualificationRepository extends BaseRepository
{
    public function __construct(Dao $dao)
    {
        $this->dao = $dao;
    }

    public function getList(array $where, int $page, int $limit): array
    {
        $query = $this->dao->search($where);
        $count = $query->count();
        $list = $query->page($page, $limit)->select()->toArray();
        $categoryNames = $this->getCategoryNames();

        foreach ($list as &$item) {
            $item['example_images'] = $this->decodeArray($item['example_images']);
            $item['category_ids'] = array_map('intval', $this->decodeArray($item['category_ids']));
            $item['category_names'] = array_values(array_filter(array_map(function ($id) use ($categoryNames) {
                return $categoryNames[(int)$id] ?? null;
            }, $item['category_ids'])));
        }
        unset($item);

        return compact('count', 'list');
    }

    /**
     * 获取入驻申请可用的资质字段。
     */
    public function getApplyList(array $categoryIds = [], bool $filterCategory = false): array
    {
        $query = MerchantQualification::getDB()
            ->where('status', 1)
            ->order('sort DESC,qualification_id DESC');

        if ($filterCategory) {
            if (!$categoryIds) return [];

            $query->where(function ($query) use ($categoryIds) {
                foreach ($categoryIds as $index => $categoryId) {
                    $method = $index === 0 ? 'whereRaw' : 'whereOrRaw';
                    $query->{$method}("JSON_CONTAINS(category_ids, '" . (int)$categoryId . "')");
                }
            });
        }

        $list = $query->field('qualification_id,qualification_name,example_images')->select()->toArray();
        foreach ($list as &$item) {
            $item['example_images'] = $this->decodeArray($item['example_images']);
        }
        unset($item);

        return $list;
    }

    /**
     * 店铺分类可关联上级平台分类，资质则始终关联三级分类。
     */
    public function getApplicableCategoryIds(int $merchantCategoryId, array $selectedCategoryIds = []): array
    {
        $category = app()->make(MerchantCategoryRepository::class)->get($merchantCategoryId);
        $associatedIds = $category ? $this->decodeArray($category['platform_category'] ?? null) : [];
        $sourceIds = $selectedCategoryIds ?: $associatedIds;
        $sourceIds = array_values(array_unique(array_filter(array_map('intval', $sourceIds))));
        if (!$sourceIds) return [];

        $leaves = StoreCategory::getDB()
            ->where('mer_id', 0)
            ->where('level', 2)
            ->field('store_category_id,path')
            ->select()
            ->toArray();
        $source = array_fill_keys($sourceIds, true);
        $ids = [];
        foreach ($leaves as $leaf) {
            $ancestors = array_map('intval', array_filter(explode('/', $leaf['path'])));
            $pathIds = array_merge($ancestors, [(int)$leaf['store_category_id']]);
            if (array_intersect_key(array_fill_keys($pathIds, true), $source)) {
                $ids[] = (int)$leaf['store_category_id'];
            }
        }
        return $ids;
    }

    /**
     * 按申请选择的平台分类校验全部必需的资质图片；未选择时使用店铺分类关联的平台分类。
     */
    public function validateApplicationImages(int $merchantCategoryId, array $selectedCategoryIds, array $values): void
    {
        $categoryIds = $this->getApplicableCategoryIds($merchantCategoryId, $selectedCategoryIds);
        $required = $this->getApplyList($categoryIds, true);
        $submitted = [];
        foreach ($values as $item) {
            if (!is_array($item) || empty($item['qualification_id'])) continue;
            $images = $item['images'] ?? [];
            if (!is_array($images) || count($images) > 10) {
                throw new ValidateException('每项资质最多可上传10张图片');
            }
            $submitted[(int)$item['qualification_id']] = array_values(array_filter($images, function ($image) {
                return is_string($image) && trim($image) !== '';
            }));
        }
        foreach ($required as $item) {
            if (empty($submitted[(int)$item['qualification_id']])) {
                throw new ValidateException('请上传' . $item['qualification_name']);
            }
        }
    }

    public function normalizeCategoryIds(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (!$ids) return [];

        $validIds = StoreCategory::getDB()
            ->whereIn('store_category_id', $ids)
            ->where('mer_id', 0)
            ->where('level', 2)
            ->column('store_category_id');
        $validIds = array_map('intval', $validIds);
        sort($validIds);
        $expected = $ids;
        sort($expected);
        if ($validIds !== $expected) {
            throw new \think\exception\ValidateException('只能选择三级平台商品分类');
        }
        return $ids;
    }

    private function decodeArray($value): array
    {
        if (is_array($value)) return $value;
        if (!$value) return [];
        $data = json_decode($value, true);
        return is_array($data) ? $data : [];
    }

    private function getCategoryNames(): array
    {
        $categories = StoreCategory::getDB()
            ->where('mer_id', 0)
            ->field('store_category_id,pid,cate_name,path')
            ->select()
            ->toArray();
        $byId = [];
        foreach ($categories as $category) {
            $byId[(int)$category['store_category_id']] = $category;
        }

        $names = [];
        foreach ($categories as $category) {
            $parts = [];
            foreach (array_filter(explode('/', trim($category['path'], '/'))) as $id) {
                if (isset($byId[(int)$id])) $parts[] = $byId[(int)$id]['cate_name'];
            }
            $parts[] = $category['cate_name'];
            $names[(int)$category['store_category_id']] = implode(' / ', array_unique($parts));
        }
        return $names;
    }
}
