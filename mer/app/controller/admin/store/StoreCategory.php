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

namespace app\controller\admin\store;

use app\common\repositories\store\coupon\StoreCouponRepository;
use app\validate\admin\StoreCategoryValidate as validate;
use think\App;
use crmeb\basic\BaseController;
use app\common\repositories\store\StoreCategoryRepository as repository;

/**
 * 商品分类
 */
class StoreCategory extends BaseController
{

    /**
     * @var repository|ArticleCategoryRepository
     */
    protected $repository;

    /**
     * @param App $app
     * @param repository $repository
     */
    public function __construct(App $app, repository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    /**
     * 列表
     * @return mixed
     * @author Qinii
     */
    public function lst()
    {
        // W2-1（2026-12-19 分类软删）：老 /sys 分类列表不展示回收站内的分类（is_del=1），
        // 否则「删除成功」后仍出现在列表里，容易被再次点删。DB 未加列时此处直接抛错，故部署须先执行 SQL。
        $data = $this->repository->getFormatList($this->request->merId());
        try {
            $deleted = \think\facade\Db::name('store_category')->where('is_del', 1)->column('store_category_id');
            if ($deleted) {
                $data = $this->filterRecycled((array)$data, array_flip(array_map('intval', $deleted)));
            }
        } catch (\Throwable $e) {
            // 列未就绪时保持原行为（不影响列表打开）
        }
        return app('json')->success($data);
    }

    /** 递归剔除回收站节点（按 store_category_id） */
    private function filterRecycled(array $nodes, array $deletedIds): array
    {
        $out = [];
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }
            $id = (int)($node['store_category_id'] ?? 0);
            if ($id > 0 && isset($deletedIds[$id])) {
                continue;
            }
            if (!empty($node['children']) && is_array($node['children'])) {
                $node['children'] = $this->filterRecycled($node['children'], $deletedIds);
            }
            $out[] = $node;
        }
        return $out;
    }

    /**
     * 创建表单
     * @Author:Qinii
     * @Date: 2020/5/11
     * @return mixed
     */
    public function createForm()
    {
        return app('json')->success(formToData($this->repository->form($this->request->merId())));
    }

    /**
     * 修改表单
     * @Author:Qinii
     * @Date: 2020/5/11
     * @param $id
     * @return mixed
     */
    public function updateForm($id)
    {
        if (!$this->repository->merExists($this->request->merId(), $id))
            return app('json')->fail('数据不存在');
        return app('json')->success(formToData($this->repository->updateForm($this->request->merId(), $id)));
    }

    /**
     * 创建
     * @Author:Qinii
     * @Date: 2020/5/11
     * @param validate $validate
     * @return mixed
     */
    public function create(validate $validate)
    {
        $data = $this->checkParams($validate);
        $data['cate_name'] = trim($data['cate_name']);
        if ($data['cate_name'] == '') return app('json')->fail('分类名不可为空');

        if ($data['pid'] && !$this->repository->merExists($this->request->merId(), $data['pid']))
            return app('json')->fail('上级分类不存在');
        if ($data['pid'] && !$this->repository->checkLevel($data['pid'], 0, $this->request->merId()))
            return app('json')->fail('不可添加更低阶分类');
        $data['mer_id'] = $this->request->merId();
        $this->repository->create($data);
        return app('json')->success('添加成功');
    }

    /**
     * 修改
     * @Author:Qinii
     * @Date: 2020/5/11
     * @param $id
     * @param validate $validate
     * @return mixed
     */
    public function update($id, validate $validate)
    {
        $data = $this->checkParams($validate);

        if (!$this->repository->checkUpdate($id, $data['pid'])) {
            if (!$this->repository->merExists($this->request->merId(), $id))
                return app('json')->fail('数据不存在');
            if ($data['pid'] && !$this->repository->merExists($this->request->merId(), $data['pid']))
                return app('json')->fail('上级分类不存在');
            if ($data['pid'] && !$this->repository->checkLevel($data['pid'], 0, $this->request->merId()))
                return app('json')->fail('不可添加更低阶分类');
            if (!$this->repository->checkChangeToChild($id, $data['pid']))
                return app('json')->fail('无法修改到当前分类到子集，请先修改子类');
            if (!$this->repository->checkChildLevel($id, $data['pid']))
                return app('json')->fail('子类超过最低限制，请先修改子类');
        }
        $this->repository->update($id, $data);
        return app('json')->success('编辑成功');
    }

    /**
     * 修改状态
     * @param int $id
     * @return mixed
     * @author Qinii
     */
    public function switchStatus($id)
    {
        $status = $this->request->param('status', 0) == 1 ? 1 : 0;
        if (!$this->repository->merExists($this->request->merId(), $id))
            return app('json')->fail('数据不存在');
        $this->repository->switchStatus($id, $status);
        return app('json')->success('修改成功');
    }

    /**
     * 删除
     * @Author:Qinii
     * @Date: 2020/5/11
     * @param $id
     * @return mixed
     */
    public function delete($id)
    {
        if (!$this->repository->merExists($this->request->merId(), $id))
            return app('json')->fail('数据不存在');
        if ($this->repository->hasChild($id))
            return app('json')->fail('该分类存在子集，请先处理子集');

        // W2-1（2026-12-19）：老入口同步改**软删除**，避免绕过软删直接物理删导致商品 cate_id 悬空。
        // 闸门：已有商品引用 → 拒绝（原实现只校验子分类，会删出悬空 cate_id）。
        $cateId = (int)$id;
        $row = \think\facade\Db::name('store_category')->where('store_category_id', $cateId)->find();
        if (!$row) {
            return app('json')->fail('数据不存在');
        }
        if ((int)($row['is_del'] ?? 0) !== 0) {
            return app('json')->fail('该分类已删除（在回收站），不能重复删除');
        }
        $productCount = (int)\think\facade\Db::name('store_product')
            ->where('cate_id', $cateId)->where('is_del', 0)->count();
        if ($productCount > 0) {
            return app('json')->fail('该分类已被 ' . $productCount . ' 个商品引用，不能删除（请先把商品改到其它分类）');
        }

        $adminId = 0;
        $adminName = '';
        try {
            $adminId = (int)$this->request->adminId();
            $admin = (array)$this->request->adminInfo();
            $adminName = (string)($admin['account'] ?? '');
        } catch (\Throwable $e) {
        }
        $now = date('Y-m-d H:i:s');
        $affected = \think\facade\Db::name('store_category')
            ->where('store_category_id', $cateId)->where('is_del', 0)
            ->update([
                'is_del' => 1,
                'is_show' => 0,
                'delete_time' => $now,
                'delete_operator_id' => $adminId,
                'delete_operator_name' => function_exists('mb_substr') ? mb_substr($adminName, 0, 64) : substr($adminName, 0, 64),
                'delete_reason' => '老后台删除',
                // create_time 带 ON UPDATE CURRENT_TIMESTAMP：显式回写保住原始创建时间
                'create_time' => $row['create_time'],
            ]);
        if ((int)$affected !== 1) {
            return app('json')->fail('该分类状态已变化，请刷新后重试');
        }
        return app('json')->success('已移入回收站（可在新版分类管理中恢复）');
    }

    /**
     * 详情
     * @Author:Qinii
     * @Date: 2020/5/11
     * @param $id
     * @return mixed
     */
    public function detail($id)
    {
        if (!$this->repository->merExists($this->request->merId(), $id))
            return app('json')->fail('数据不存在');
        return app('json')->success($this->repository->get($id));
    }

    /**
     * 验证
     * @param WechatNewsValidate $validate
     * @param bool $isCreate
     * @return array
     * @author Qinii
     */
    public function checkParams(validate $validate)
    {
        $data = $this->request->params(['pid', 'cate_name', 'is_show', 'pic', 'sort']);
        $validate->check($data);
        return $data;
    }

    /**
     * 获取树形列表
     * @Author:Qinii
     * @Date: 2020/5/16
     * @return mixed
     */
    public function getTreeList()
    {
        $data = $this->repository->getTreeList($this->request->merId(), 1);
        $ret = [];
//        foreach ($data as $datum) {
//            if (isset($datum['children'])) {
//                $ret[] = $datum;
//            }
//        }
        return app('json')->success($data);
    }

    /**
     * 获取列表 - 必须是三级才会显示
     * @Author:Qinii
     * @Date: 2020/5/18
     * @return mixed
     */
    public function getList()
    {
        $type = $this->request->param('type', null);
        $lv = $this->request->param('lv', null);
        $mer_id = $this->request->merId();
        $platform_category = [];
        if ($mer_id) {
            $platform_category = $this->request->merchant()->platform_category ?: [];
        }
        if (!is_null($lv)) $lv = $lv + 1;
        $data = $this->repository->getList($type, $lv);
        if ($lv) {
            $ret = $data;
        } else {
            $ret = $this->filterUsableCategoryTree($data, $platform_category);
        }
        return app('json')->success($ret);
    }

    private function filterUsableCategoryTree(array $data, array $platformCategory = []): array
    {
        $allowedCategory = $platformCategory ? array_flip(array_map('intval', $platformCategory)) : [];
        $ret = [];
        foreach ($data as $value) {
            if (empty($value['children'])) {
                continue;
            }
            $level = [];
            foreach ($value['children'] as $child) {
                if (empty($child['children'])) {
                    continue;
                }
                if ($allowedCategory) {
                    $child['children'] = array_values(array_filter($child['children'], function ($item) use ($allowedCategory) {
                        return isset($allowedCategory[(int)$item['store_category_id']]);
                    }));
                }
                if (!empty($child['children'])) {
                    $level[] = $child;
                }
            }
            if ($level) {
                $value['children'] = $level;
                $ret[] = $value;
            }
        }
        return $ret;
    }

    /**
     * 品牌列表
     * @Author:Qinii
     * @Date: 2020/5/18
     * @return mixed
     */
    public function BrandList()
    {
        return app('json')->success($this->repository->getBrandList());
    }

    /**
     *  修改热门推荐
     * @param $id
     * @return \think\response\Json
     * @author Qinii
     */
    public function switchIsHot($id)
    {
        $status = $this->request->param('status', 0) == 1 ? 1 : 0;
        if (!$this->repository->merExists($this->request->merId(), $id))
            return app('json')->fail('数据不存在');

        $this->repository->updateStatus($id, ['is_hot' => $status]);
        return app('json')->success('修改成功');
    }
}
