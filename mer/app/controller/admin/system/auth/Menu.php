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
// | 每食达二开（2026-12-15 权限安全 P0）：
// |  - 菜单/权限节点维护接口仅平台超管(level=0)可调（中间件 superadmin_only + 控制器兜底，非超管 HTTP 403）；
// |  - 菜单新增/编辑/删除写 eb_msd_operation_log（module=perm，before/after）；
// |  - 菜单读取/侧栏接口（menus / getMenusList）保持原行为，供所有登录账号使用（白名单）。
// +----------------------------------------------------------------------


namespace app\controller\admin\system\auth;

use app\common\repositories\system\config\ConfigClassifyRepository;
use app\common\repositories\system\config\ConfigRepository;
use app\common\services\meishida\PermAuditService;
use crmeb\basic\BaseController;
use app\common\repositories\system\auth\MenuRepository;
use app\validate\admin\MenuValidate;
use FormBuilder\Exception\FormBuilderException;
use think\App;
use think\db\exception\DataNotFoundException;
use think\db\exception\DbException;
use think\db\exception\ModelNotFoundException;
use think\exception\HttpResponseException;
use think\exception\ValidateException;
use think\Response;
use crmeb\traits\SpecialConfig;

/**
 * 菜单
 */
class Menu extends BaseController
{
    use SpecialConfig;
    /**
     * @var int
     */
    protected $merchant;

    /**
     * @var MenuRepository
     */
    protected $repository;

    /**
     * Menu constructor.
     * @param App $app
     * @param MenuRepository $repository
     */
    public function __construct(App $app, MenuRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
        $this->merchant = $this->request->param('merchant', 0);
    }

    /**
     * 菜单维护接口仅平台超管可调（中间件已做，控制器再兜底；非超管 HTTP 403）。
     */
    private function denyIfNotSuperAdmin(): void
    {
        $admin = $this->request->adminInfo();
        if (!$admin || (int)$admin->level !== 0) {
            throw new HttpResponseException(Response::create([
                'status' => 403,
                'message' => '仅超级管理员可操作',
                'data' => ['code' => 'superadmin_only'],
            ], 'json', 403));
        }
    }

    private function audit(string $action, int $targetId, string $remark, array $before = [], array $after = []): void
    {
        app()->make(PermAuditService::class)->record($action, $targetId, $remark, $before, $after);
    }

    private function menuSnapshot($menu): array
    {
        if (!$menu) return [];
        return [
            'menu_id' => (int)$menu['menu_id'],
            'pid' => (int)$menu['pid'],
            'menu_name' => (string)$menu['menu_name'],
            'route' => (string)$menu['route'],
            'is_menu' => (int)$menu['is_menu'],
            'is_show' => (int)$menu['is_show'],
            'is_mer' => (int)$menu['is_mer'],
            'is_agent' => (int)$menu['is_agent'],
            'sort' => (int)$menu['sort'],
            'params' => (string)$menu['params'],
        ];
    }

    /**
     * 列表
     * @return mixed
     * @throws DataNotFoundException
     * @throws DbException
     * @throws ModelNotFoundException
     * @author xaboy
     * @day 2020-04-08
     */
    public function getList()
    {
        $this->denyIfNotSuperAdmin();
        $where = $this->request->params([['is_agent', 0]]);

        $data = $this->repository->getList($where, $this->merchant);
        $data['list'] = formatCategory($data['list'], 'menu_id');
        return app('json')->success($data);
    }

    /**
     * 创建
     * @param MenuValidate $validate
     * @return mixed
     * @author 张先生
     * @date 2020-03-30
     */
    public function create(MenuValidate $validate)
    {
        $this->denyIfNotSuperAdmin();
        $data = $this->checkParam($validate);
        if (!$data['pid']) $data['pid'] = 0;
        if ($data['pid'] && !$this->repository->merExists($data['pid'], $this->merchant))
            return app('json')->fail('父级分类不存在');
        $data['is_mer'] = $this->merchant;
        $model = $this->repository->create($data);
        $newId = (int)($model->menu_id ?? 0);
        $this->audit('menu_create', $newId, '新增菜单/权限: ' . (string)$data['menu_name'], [], [
            'pid' => (int)$data['pid'],
            'menu_name' => (string)$data['menu_name'],
            'route' => (string)$data['route'],
            'is_menu' => (int)$data['is_menu'],
            'is_show' => (int)$data['is_show'],
            'is_mer' => (int)$data['is_mer'],
            'is_agent' => (int)$data['is_agent'],
        ]);
        return app('json')->success('添加成功');
    }

    /**
     * 更新
     * @param int $id id
     * @param MenuValidate $validate
     * @return mixed
     * @throws DbException
     * @author 张先生
     * @date 2020-03-30
     */
    public function update($id, MenuValidate $validate)
    {
        $this->denyIfNotSuperAdmin();
        $data = $this->checkParam($validate);
        if (!$data['pid']) $data['pid'] = 0;
        if (!$this->repository->merExists($id, $this->merchant))
            return app('json')->fail('数据不存在');
        if ($data['pid'] && !$this->repository->merExists($data['pid'], $this->merchant))
            return app('json')->fail('父级分类不存在');
        $before = $this->menuSnapshot($this->repository->get($id));
        $data['is_mer'] = $this->merchant;
        $this->repository->update($id, $data);
        $after = $this->menuSnapshot($this->repository->get($id));
        $this->audit('menu_update', (int)$id, '编辑菜单/权限: ' . ($before['menu_name'] ?? ''), $before, $after);
        return app('json')->success('编辑成功');
    }

    /**
     * 创建表单
     * @return mixed
     * @throws FormBuilderException
     * @author xaboy
     * @day 2020-04-08
     */
    public function createForm()
    {
        $this->denyIfNotSuperAdmin();
        $data = $this->request->params([['is_agent', 0]]);
        return app('json')->success(formToData($this->repository->menuForm($this->merchant, null, [], $data)));
    }

    /**
     * 编辑表单
     * @param int $id
     * @return mixed
     * @throws DataNotFoundException
     * @throws DbException
     * @throws ModelNotFoundException
     * @throws FormBuilderException
     * @author xaboy
     * @day 2020-04-08
     */
    public function updateForm($id)
    {
        $this->denyIfNotSuperAdmin();
        $data = $this->request->params([['is_agent', 0]]);
        if (!$this->repository->merExists($id, $this->merchant))
            return app('json')->fail('数据不存在');
        return app('json')->success(formToData($this->repository->updateMenuForm($id, $this->merchant, $data)));
    }

    /**
     *  验证字段
     * @param MenuValidate $validate 验证规则
     * @return mixed
     * @author 张先生
     * @date 2020-03-30
     */
    private function checkParam(MenuValidate $validate)
    {
        $data = $this->request->params([['pid', 0], 'icon', 'menu_name', 'route', ['params', '[]'], 'sort', ['is_show', 0], ['is_menu', 0], ['is_agent', 0]]);
        if ($data['is_menu'] != 1) $validate->isAuth();
        $validate->check($data);
        return $data;
    }

    /**
     * 删除
     * @param int $id
     * @return mixed
     * @throws DbException
     * @author xaboy
     * @day 2020-04-08
     */
    public function delete($id)
    {
        $this->denyIfNotSuperAdmin();
        if ($this->repository->pidExists($id))
            return app('json')->fail('存在下级,无法删除');
        $before = [];
        if ($this->repository->merExists($id, $this->merchant)) {
            $before = $this->menuSnapshot($this->repository->get($id));
        }
        $this->repository->delete($id, $this->merchant);
        if ($before) {
            $this->audit('menu_delete', (int)$id, '删除菜单/权限: ' . ($before['menu_name'] ?? ''), $before, []);
        }

        return app('json')->success('删除成功');
    }

    /**
     * 获取菜单
     * @return mixed
     * @author xaboy
     * @day 2020-04-10
     */
    public function menus()
    {
        $pre = '/' . config('admin.' . ($this->merchant ? 'merchant' : 'admin') . '_prefix');
        $menus = [];

        if($this->request->adminInfo()->level) {
            if($this->request->isAgent()) {
                $circleId = $this->request->param('circle_id');
                if (!$circleId) {
                    $circleId = $this->request->adminInfo()->region_ids[0] ?? 0;
                }
                $adminRule = $this->request->adminRule();
                $menus = $this->repository->ruleByMenuList($adminRule[$circleId], 0, $this->request->isAgent());
            } else {
                $menus = $this->repository->ruleByMenuList($this->request->adminRule(), $this->merchant, 0); // 后台子管理员权限
            }
        } else {
            // 超级管理员权限
            $menus = $this->repository->getValidMenuList($this->merchant);
        }
        foreach ($menus as $k => $menu) {
            $menu['path'] = $pre . $menu['path'];
            $menus[$k] = $menu;
        }
        return app('json')->success(array_values(array_filter(formatCategory($menus, 'id'), function ($v) {
            return 0 == $v['pid'];
        })));
    }

    /**
     * 商户菜单
     * @return mixed
     * @author xaboy
     * @day 2020-04-10
     */
    public function merchantMenus()
    {
        $pre = '/' . config('admin.merchant_prefix');
        $merchant = $this->request->merchant();
        if ($this->request->adminInfo()->level) {
            $menus = $this->repository->ruleByMenuList($this->request->adminRule(), $this->merchant, 0);
        } else {
            $menus = $merchant->type_id ? $this->repository->typesByValidMenuList($merchant->type_id) : $this->repository->getValidMenuList($this->merchant);
        }
        foreach ($menus as $k => $menu) {
            $menu['path'] = $pre . $menu['path'];
            $menus[$k] = $menu;
        }
        return app('json')->success(array_values(array_filter(formatCategory($menus, 'id'), function ($v) {
            return 0 == $v['pid'];
        })));
    }

    /**
     * 搜索获取菜单列表
     * @return void
     * @throws DataNotFoundException
     * @throws DbException
     * @throws ModelNotFoundException
     */
    public function getMenusList()
    {
        $is_mer = $this->request->param('is_mer',0);
        $keyword = $this->request->param('keyword');
        $isAgent = $is_mer ? 0 : $this->request->isAgent();
        $menusList = $this->repository->getMenusList($is_mer, $keyword, $isAgent);
        return app('json')->success($menusList);
    }

}
