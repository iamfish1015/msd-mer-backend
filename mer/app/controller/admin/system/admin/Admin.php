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
// |  - 管理员管理接口仅平台超管(level=0)可调（中间件 superadmin_only + 控制器兜底，非超管 HTTP 403）；
// |  - 防自提权/防锁死：管理员管理不允许改自己（roles/status 等）；admin(1) 不可删除/停用/改角色/改账号；
// |  - 新增/编辑/改密/状态/删除写 eb_msd_operation_log（module=perm，before/after，不记口令）。
// +----------------------------------------------------------------------


namespace app\controller\admin\system\admin;


use app\common\repositories\system\auth\RoleRepository;
use app\common\repositories\system\admin\AdminRepository;
use app\common\services\meishida\PermAuditService;
use app\validate\admin\AdminEditValidate;
use app\validate\admin\AdminValidate;
use crmeb\basic\BaseController;
use Exception;
use FormBuilder\Exception\FormBuilderException;
use think\App;
use think\db\exception\DataNotFoundException;
use think\db\exception\DbException;
use think\db\exception\ModelNotFoundException;
use think\exception\HttpResponseException;
use think\response\Json;
use think\Response;

/**
 * 后台管理员
 */
class Admin extends BaseController
{
    protected $repository;

    public function __construct(App $app, AdminRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    /**
     * 管理员管理接口仅平台超管可调（中间件已做，控制器再兜底；非超管 HTTP 403）。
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

    /**
     * 管理员安全快照（不含 pwd/令牌等敏感字段）。
     */
    private function adminSnapshot($target): array
    {
        if (!$target) return [];
        $roles = array_values(array_map('intval', (array)$target->roles));
        sort($roles);
        return [
            'account' => (string)$target->account,
            'real_name' => (string)$target->real_name,
            'phone' => (string)$target->phone,
            'roles' => $roles,
            'status' => (int)$target->status,
            'is_agent' => (int)$target->is_agent,
            'level' => (int)$target->level,
        ];
    }

    /**
     * 列表
     * @return mixed
     * @throws DataNotFoundException
     * @throws DbException
     * @throws ModelNotFoundException
     * @author xaboy
     * @day 2020-04-09
     */
    public function getList()
    {
        $this->denyIfNotSuperAdmin();
        $where = $this->request->params(['keyword', 'date', 'status','region_ids']);
        [$page, $limit] = $this->getPage();

        $where['is_agent'] = $this->request->isAgent();
        $regionIds = $this->request->param('region_ids');
        if ($regionIds) {
            $where['region_id'] = $regionIds;
        }

        return app('json')->success($this->repository->getList($where, $page, $limit));
    }

    /**
     * 修改状态
     * @param int $id
     * @return mixed
     * @throws DbException
     * @author xaboy
     * @day 2020-04-09
     */
    public function switchStatus($id)
    {
        $this->denyIfNotSuperAdmin();
        $id = (int)$id;
        $status = (int)$this->request->param('status') === 1 ? 1 : 0;
        if (!$this->repository->exists($id))
            return app('json')->fail('数据不存在');
        // 防锁死：不允许停用自己 / 内置超管 admin(1)
        if ($id === (int)$this->request->adminId()) {
            return app('json')->fail('不能停用自己的账号');
        }
        if ($id === 1 && $status === 0) {
            return app('json')->fail('内置超级管理员 admin(1) 不可停用');
        }
        $before = $this->adminSnapshot($this->repository->get($id));
        $this->repository->update($id, ['status' => $status]);
        $this->audit('admin_status', $id, '管理员状态变更: ' . ($before['account'] ?? ''), $before, ['status' => $status]);
        return app('json')->success('编辑成功');
    }

    /**
     * 添加表单
     * @return mixed
     * @throws FormBuilderException
     * @author xaboy
     * @day 2020-04-09
     */
    public function createForm()
    {
        $this->denyIfNotSuperAdmin();
        $data = $this->request->params([['is_agent', 0], ['region_ids', '']]);

        return app('json')->success(formToData($this->repository->form(null, [], $data)));
    }

    /**
     * 修改表单
     * @param $id
     * @return Json
     * @author Qinii
     */
    public function updateForm($id)
    {
        $this->denyIfNotSuperAdmin();
        $data = $this->request->params([['is_agent', 0], ['region_ids', '']]);

        if (!$this->repository->exists($id))
            return app('json')->fail('数据不存在');
        return app('json')->success(formToData($this->repository->updateForm($id, $data)));
    }

    /**
     * 修改密码表单
     * @param $id
     * @return Json
     * @author Qinii
     */
    public function passwordForm($id)
    {
        $this->denyIfNotSuperAdmin();
        if (!$this->repository->exists($id))
            return app('json')->fail('数据不存在');
        return app('json')->success(formToData($this->repository->passwordForm($id)));
    }

    /**
     * 添加
     * @param AdminValidate $validate
     * @return Json
     * @author Qinii
     */
    public function create(AdminValidate $validate)
    {
        $this->denyIfNotSuperAdmin();
        $data = $this->request->params(['account', 'pwd', 'phone', 'againPassword', 'real_name', ['roles', []], ['status', 0], ['is_agent', 0]]);
        $region_ids = $this->request->param('region_ids',[]);
        $data['region_ids'] =  '';
        if (is_array($region_ids)) {
            $data['region_ids'] = ','.implode(',', $region_ids).',';
        } else {
            $data['region_ids'] = $region_ids;
        }
        $validate->check($data);
        if ($data['pwd'] !== $data['againPassword'])
            return app('json')->fail('两次密码输入不一致');
        unset($data['againPassword']);
        if ($this->repository->fieldExists('account', $data['account']))
            return app('json')->fail('账号已存在');
        $data['pwd'] = $this->repository->passwordEncode($data['pwd']);

        $check = app()->make(RoleRepository::class)->checkRole($data['roles'], 0);
        if (!$check) {
            return app('json')->fail('未开启或者不存在的身份不能添加');
        }

        $model = $this->repository->create($data);
        $newId = (int)($model->admin_id ?? 0);
        $this->audit('admin_create', $newId, '新增管理员: ' . (string)$data['account'], [], [
            'account' => (string)$data['account'],
            'real_name' => (string)($data['real_name'] ?? ''),
            'phone' => (string)($data['phone'] ?? ''),
            'roles' => array_values(array_map('intval', (array)$data['roles'])),
            'status' => (int)($data['status'] ?? 0),
            'is_agent' => (int)($data['is_agent'] ?? 0),
        ]);

        return app('json')->success('添加成功');
    }

    /**
     *  编辑
     * @param $id
     * @param AdminValidate $validate
     * @return Json
     * @author Qinii
     */
    public function update($id, AdminValidate $validate)
    {
        $this->denyIfNotSuperAdmin();
        $id = (int)$id;
        $currentId = (int)$this->request->adminId();
        $data = $this->request->params(['account', 'real_name', 'phone', ['roles', []], ['status', 0], ['is_agent', 0]]);
        $region_ids = $this->request->param('region_ids',[]);
        $data['region_ids'] =  '';
        if (is_array($region_ids)) {
            $data['region_ids'] = ','.implode(',', $region_ids).',';
        } else {
            $data['region_ids'] = $region_ids;
        }
        $validate->isUpdate()->check($data);
        if ($this->repository->fieldExists('account', $data['account'], $id))
            return app('json')->fail('账号已存在');

        // 防自提权：管理员管理不允许修改自己的身份/状态/账号（个人资料请走 /system/admin/edit）
        if ($id === $currentId) {
            return app('json')->fail('管理员管理不允许修改自己的账号/身份/状态，请使用个人资料');
        }
        if (!$this->repository->exists($id))
            return app('json')->fail('数据不存在');
        $target = $this->repository->get($id);
        $before = $this->adminSnapshot($target);

        // 内置超管 admin(1) 保护：不可改账号/身份/状态/组织类型（仅允许改姓名/电话）
        if ($id === 1) {
            $newRoles = array_values(array_map('intval', (array)$data['roles']));
            sort($newRoles);
            $changed = ($newRoles !== ($before['roles'] ?? []))
                || ((int)$data['status'] !== (int)$target->status)
                || ((string)$data['account'] !== (string)$target->account)
                || ((int)$data['is_agent'] !== (int)$target->is_agent);
            if ($changed) {
                return app('json')->fail('内置超级管理员 admin(1) 保护：不可修改账号/身份/状态');
            }
        }

        $check = app()->make(RoleRepository::class)->checkRole($data['roles'], 0);
        if (!$check) {
            return app('json')->fail('未开启或者不存在的身份不能添加');
        }
        $this->repository->update($id, $data);
        $after = $this->adminSnapshot($this->repository->get($id));
        $this->audit('admin_update', $id, '编辑管理员: ' . ($before['account'] ?? ''), $before, $after);

        return app('json')->success('编辑成功');
    }

    /**
     * 修改密码
     * @param $id
     * @param AdminValidate $validate
     * @return Json
     * @author Qinii
     */
    public function password($id, AdminValidate $validate)
    {
        $this->denyIfNotSuperAdmin();
        $id = (int)$id;
        $data = $this->request->params(['pwd', 'againPassword']);
        $validate->isPassword()->check($data);

        if ($data['pwd'] !== $data['againPassword'])
            return app('json')->fail('两次密码输入不一致');
        if (!$this->repository->exists($id))
            return app('json')->fail('管理员不存在');
        $data['pwd'] = $this->repository->passwordEncode($data['pwd']);
        unset($data['againPassword']);
        $target = $this->repository->get($id);
        $before = $this->adminSnapshot($target);
        $this->repository->update($id, $data);
        $this->audit('admin_password', $id, '重置管理员密码: ' . ($before['account'] ?? ''), $before, ['password' => '***']);

        return app('json')->success('修改密码成功');
    }

    /**
     * 删除
     * @param int $id
     * @return Json
     * @throws Exception
     * @author 张先生
     * @date 2020-03-30
     */
    public function delete($id)
    {
        $this->denyIfNotSuperAdmin();
        $id = (int)$id;
        if (!$this->repository->exists($id))
            return app('json')->fail('数据不存在');
        // 防锁死：不可删除自己 / 内置超管 admin(1)
        if ($id === (int)$this->request->adminId()) {
            return app('json')->fail('不能删除自己的账号');
        }
        if ($id === 1) {
            return app('json')->fail('内置超级管理员 admin(1) 不可删除');
        }
        $before = $this->adminSnapshot($this->repository->get($id));
        $this->repository->delete($id);
        $this->audit('admin_delete', $id, '删除管理员: ' . ($before['account'] ?? ''), $before, []);
        return app('json')->success('删除成功');
    }

    /**
     * 修改信息（本人；登录态即可，走白名单）
     * @param AdminEditValidate $validate
     * @return mixed
     * @throws DbException
     * @author xaboy
     * @day 2020-04-20
     */
    public function edit(AdminEditValidate $validate)
    {
        $data = $this->request->params(['real_name', 'phone']);
        $validate->check($data);
        $adminId = (int)$this->request->adminId();
        $before = [];
        try {
            $target = $this->repository->get($adminId);
            $before = ['real_name' => (string)$target->real_name, 'phone' => (string)$target->phone];
        } catch (\Throwable $e) {
        }
        $this->repository->update($adminId, $data);
        $this->audit('admin_profile_update', $adminId, '本人修改资料', $before, [
            'real_name' => (string)($data['real_name'] ?? ''),
            'phone' => (string)($data['phone'] ?? ''),
        ]);
        return app('json')->success('修改成功');
    }

    /**
     * 修改表单
     * @return mixed
     * @throws FormBuilderException
     * @author xaboy
     * @day 2020-04-20
     */
    public function editForm()
    {
        $adminInfo = $this->request->adminInfo();
        return app('json')->success(formToData($this->repository->editForm(['real_name' => $adminInfo->real_name, 'phone' => $adminInfo->phone, 'admin_id' => $adminInfo->admin_id])));
    }

    /**
     * 修改自己的密码（本人；登录态即可，走白名单）
     * @param AdminValidate $validate
     * @return mixed
     * @throws DbException
     * @author xaboy
     * @day 2020-04-20
     */
    public function editPassword(AdminValidate $validate)
    {
        $data = $this->request->params(['pwd', 'againPassword']);
        $validate->isPassword()->check($data);

        if ($data['pwd'] !== $data['againPassword'])
            return app('json')->fail('两次密码输入不一致');
        $data['pwd'] = $this->repository->passwordEncode($data['pwd']);
        unset($data['againPassword']);
        $adminId = (int)$this->request->adminId();
        $this->repository->update($adminId, $data);
        $this->audit('admin_self_password', $adminId, '本人修改密码', [], ['password' => '***']);

        return app('json')->success('修改密码成功');
    }

    /**
     * 修改自己的密码表单
     * @return mixed
     * @throws FormBuilderException
     * @author xaboy
     * @day 2020-04-20
     */
    public function editPasswordForm()
    {
        return app('json')->success(formToData($this->repository->passwordForm($this->request->adminId(), true)));
    }

}
