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


use app\common\dao\system\merchant\MerchantCategoryDao;
use app\common\repositories\store\StoreCategoryRepository;
use app\common\repositories\BaseRepository;
use FormBuilder\Exception\FormBuilderException;
use FormBuilder\Factory\Elm;
use FormBuilder\Form;
use think\db\exception\DataNotFoundException;
use think\db\exception\DbException;
use think\db\exception\ModelNotFoundException;
use think\facade\Route;

/**
 * 商户分类
 */
class MerchantCategoryRepository extends BaseRepository
{
    private const PRODUCT_TYPES = [
        0 => '普通商品',
        1 => '虚拟商品',
        2 => '云盘商品',
        3 => '卡密商品',
        4 => '预约商品',
        5 => '年/次卡商品',
    ];
    /**
     * @var MerchantCategoryDao
     */
    protected $dao;

    /**
     * MerchantCategoryRepository constructor.
     * @param MerchantCategoryDao $dao
     */
    public function __construct(MerchantCategoryDao $dao)
    {
        $this->dao = $dao;
    }

    /**
     * 获取列表数据，支持根据条件查询和分页
     *
     * @param array $where 查询条件数组
     * @param int $page 当前页码
     * @param int $limit 每页数据条数
     * @return array 返回包含总数和列表数据的数组
     */
    public function getList(array $where, $page, $limit)
    {
        // 根据条件进行查询
        $query = $this->search($where);

        // 计算满足条件的数据总条数
        $count = $query->count($this->dao->getPk());

        // 获取当前页码的数据列表
        $list = $query->order('sort DESC,merchant_category_id DESC')->page($page, $limit)->select()->toArray();

        // 对列表中的每一项，计算并转换佣金比例为百分比形式
        foreach ($list as $k => $v) {
            $list[$k]['commission_rate'] = ($v['commission_rate'] > 0 ? bcmul($v['commission_rate'], 100, 2) : 0) . '%';
            $platformCategory = $this->decodeArray($v['platform_category'] ?? null);
            $productTypes = $this->decodeArray($v['mer_product_type'] ?? null);
            $list[$k]['platform_category_count'] = count(array_unique($platformCategory));
            $list[$k]['platform_category_text'] = $platformCategory ? $list[$k]['platform_category_count'] . '个' : '全部分类';
            $list[$k]['mer_product_type_text'] = $productTypes
                ? implode('、', array_map(function ($type) {
                    return self::PRODUCT_TYPES[(int)$type] ?? '未知类型';
                }, $productTypes))
                : '全部类型';
        }

        // 返回包含总数和列表的数组
        return compact('count', 'list');
    }

    /**
     * 创建或编辑商户分类表单
     *
     * 本函数用于生成一个商户分类的创建或编辑表单。根据传入的$id$参数决定是创建新分类还是编辑已有的分类。
     * 表单包含分类名称和手续费率两个字段，都为必填字段。手续费率字段是一个数值字段，限制在0到100之间，精度为2位小数。
     *
     * @param int|null $id 商户分类的ID，如果为null则表示创建新分类，否则表示编辑已有的分类。
     * @param array $formData 表单的初始数据，用于填充表单字段的值。
     * @return \EasyWeChat\Kernel\Messages\Form|Form
     */
    public function form(?int $id = null, array $formData = [])
    {
        // 根据$id$的值决定构建创建还是更新分类的URL
        $action = Route::buildUrl(is_null($id) ? 'systemMerchantCategoryCreate' : 'systemMerchantCategoryUpdate', is_null($id) ? [] : compact('id'))->build();

        // 创建表单，包含分类名称和手续费率两个字段
        $form = Elm::createForm($action, [
            Elm::input('category_name', '分类名称：')->placeholder('请输入分类名称')->required('请输入分类名称'),
            Elm::input('category_icon', '分类图标：')->placeholder('请选择分类图标'),
            Elm::number('commission_rate', '手续费(%)：', 0)->required('请输入手续费')->max(100)->precision(2),
            Elm::number('sort', '排序：', 0)->min(0)->max(99999)->precision(0),
            Elm::cascader('platform_category', '商品分类：')->options(function () {
                return $this->thirdLevelCategories(app()->make(StoreCategoryRepository::class)->getTreeList(0, 1));
            })->placeholder('请选择平台商品分类')->props(['props' => [
                'checkStrictly' => false,
                'multiple' => true,
                'emitPath' => false,
            ]])->filterable(true)->collapseTags(true),
            Elm::checkbox('mer_product_type', '商品类型：', [])->setOptions(array_map(function ($label, $value) {
                return ['value' => $value, 'label' => $label];
            }, self::PRODUCT_TYPES, array_keys(self::PRODUCT_TYPES)))->size('small')
        ]);

        // 设置表单数据和标题，根据$id$的值决定是添加还是编辑分类
        return $form->formData($formData)->setTitle(is_null($id) ? '添加店铺分类' : '编辑店铺分类');
    }

    /**
     * 更新表单数据。
     * 此方法用于根据给定的ID获取表单数据，并对其进行更新，特别是将佣金率转换为百分比格式。
     *
     * @param int $id 数据库中记录的ID，用于定位特定的表单数据。
     * @return array|\EasyWeChat\Kernel\Messages\Form|Form
     */
    public function updateForm($id)
    {
        // 通过ID获取数据库中的记录，并转换为数组格式。
        $res = $this->dao->get($id)->toArray();

        $res['platform_category'] = $this->decodeArray($res['platform_category'] ?? null);
        $res['mer_product_type'] = $this->decodeArray($res['mer_product_type'] ?? null);

        // 如果佣金率大于0，则将其转换为百分比格式，保留两位小数；否则设置为0。
        $res['commission_rate'] = $res['commission_rate'] > 0 ? bcmul($res['commission_rate'], 100, 2) : 0;

        // 调用form方法，传入ID和更新后的数据，返回准备好的表单数据。
        return $this->form($id, $res);
    }


    /**
     * 筛选分类
     * @Author:Qinii
     * @Date: 2020/9/15
     * @return array
     */
    public function getSelect()
    {
        $query = $this->search([])->field('merchant_category_id,category_name,category_icon,platform_category,mer_product_type')
            ->order('sort DESC,merchant_category_id DESC');
        $list = $query->select()->toArray();
        $categories = app()->make(StoreCategoryRepository::class)->getTreeList(0, null);
        $names = [];
        foreach ($categories as $root) {
            $this->mapCategoryNames($root, $root['label'], $names);
        }
        foreach ($list as &$item) {
            $ids = array_map('intval', $this->decodeArray($item['platform_category'] ?? null));
            $item['platform_category'] = $ids;
            $item['platform_category_names'] = array_values(array_unique(array_filter(array_map(
                function ($id) use ($names) { return $names[(int)$id] ?? null; }, $ids
            ))));
            if (!$ids) {
                $item['platform_category_names'] = array_values(array_unique(array_column($categories, 'label')));
            }
            $item['mer_product_type'] = array_map('intval', $this->decodeArray($item['mer_product_type'] ?? null));
        }
        unset($item);
        return $list;
    }

    private function mapCategoryNames(array $category, string $rootName, array &$names): void
    {
        $names[(int)$category['value']] = $rootName;
        foreach ($category['children'] ?? [] as $child) {
            $this->mapCategoryNames($child, $rootName, $names);
        }
    }

    private function decodeArray($value): array
    {
        if (is_array($value)) return $value;
        if (!is_string($value) || $value === '') return [];
        $decoded = json_decode($value, true);
        return is_array($decoded) ? $decoded : [];
    }

    private function thirdLevelCategories(array $categories, int $level = 1): array
    {
        $result = [];
        foreach ($categories as $category) {
            if ($level < 3) {
                $category['children'] = $this->thirdLevelCategories($category['children'] ?? [], $level + 1);
                if (!$category['children']) continue;
            }
            $result[] = $category;
        }
        return $result;
    }
}
