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
// |  - 角色管理接口仅平台超管(level=0)可调（中间件 superadmin_only + 控制器双重校验，非超管 HTTP 403）；
// |  - 角色新增/编辑/状态/删除写 eb_msd_operation_log（module=perm，before/after）。
// +----------------------------------------------------------------------


namespace app\controller\admin\system\auth;


use app\common\repositories\system\auth\RoleRepository;
use app\common\services\meishida\PermAuditService;
use app\validate\admin\RoleValidate;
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
 * 角色身份
 */
class Role extends BaseController
{
    protected $repository;

    public function __construct(App $app, RoleRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    /**
     * 权限管理接口仅平台超管可调（中间件已做，控制器再兜底；非超管 HTTP 403）。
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
     * @return mixed
     * @throws FormBuilderException
     * @author xaboy
     * @day 2020-04-09
     */
    public function createForm()
    {
        $this->denyIfNotSuperAdmin();
        $data = $this->request->params([['is_agent', 0], ['circle_id', 0]]);

        return app('json')->success(formToData($this->repository->form(0, null, [], $data)));
    }

    /**
     * 编辑表单
     * @param int $id
     * @return mixed
     * @throws DataNotFoundException
     * @throws DbException
     * @throws FormBuilderException
     * @throws ModelNotFoundException
     * @author xaboy
     * @day 2020-04-09
     */
    public function updateForm($id)
    {
        $this->denyIfNotSuperAdmin();
        $data = $this->request->params([['is_agent', 0], ['circle_id', 0]]);

        if (!$this->repository->exists($id))
            return app('json')->fail('数据不存在');
        
        return app('json')->success(formToData($this->repository->updateForm(false, $id, $data)));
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
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['role_name', ['is_agent', 0], ['circle_id', 0]]);

        return app('json')->success($this->repository->search(0, $where, $page, $limit));
    }

    /**
     * 获取单个
     * @param int $id
     * @return Json
     * @throws DataNotFoundException
     * @throws DbException
     * @throws ModelNotFoundException
     * @author 张先生
     * @date 2020-03-26
     */
    public function get($id)
    {
        $this->denyIfNotSuperAdmin();
        $data = $this->repository->get($id);
        return app('json')->success($data);
    }

    /**
     * 状态修改
     * @param int $id
     * @return mixed
     * @throws DbException
     * @author xaboy
     * @day 2020-04-09
     */
    public function switchStatus($id)
    {
        $this->denyIfNotSuperAdmin();
        $status = $this->request->param('status');
        if (!$this->repository->merExists(0, $id))
            return app('json')->fail('数据不存在');
        $before = ['status' => (int)$this->repository->get($id)->status];
        $this->repository->update($id, ['status' => $status == 1 ? 1 : 0]);
        $this->audit('role_status', (int)$id, '身份状态变更', $before, ['status' => $status == 1 ? 1 : 0]);
        return app('json')->success('编辑成功');
    }

    /**
     * 删除单个
     * @param int $id
     * @return Json
     * @throws Exception
     * @author 张先生
     * @date 2020-03-30
     */
    public function delete($id)
    {
        $this->denyIfNotSuperAdmin();
        if (!$this->repository->merExists(0, $id))
            return app('json')->fail('数据不存在');
        $old = $this->repository->get($id);
        $before = [
            'role_id' => (int)$old['role_id'],
            'role_name' => (string)$old['role_name'],
            'status' => (int)$old['status'],
            'rules' => array_values((array)$old['rules']),
        ];
        $this->repository->delete($id);
        $this->audit('role_delete', (int)$id, '删除身份: ' . $before['role_name'], $before, []);
        return app('json')->success('删除成功');
    }

    /**
     * 创建
     * @param RoleValidate $validate
     * @return mixed
     * @author 张先生
     * @date 2020-03-30
     */
    public function create(RoleValidate $validate)
    {
        $this->denyIfNotSuperAdmin();
        $data = $this->checkParam($validate);
        $data['mer_id'] = 0;
        $model = $this->repository->create($data);
        $newId = (int)($model->role_id ?? 0);
        $this->audit('role_create', $newId, '新增身份: ' . (string)$data['role_name'], [], [
            'role_name' => (string)$data['role_name'],
            'status' => (int)$data['status'],
            'rules' => array_values((array)$data['rules']),
        ]);
        return app('json')->success('添加成功');
    }

    /**
     * 更新
     * @param int $id id
     * @param RoleValidate $validate
     * @return mixed
     * @throws DbException
     * @author 张先生
     * @date 2020-03-30
     */
    public function update($id, RoleValidate $validate)
    {
        $this->denyIfNotSuperAdmin();
        $data = $this->checkParam($validate);
        if (!$this->repository->merExists(0, $id))
            return app('json')->fail('数据不存在');
        $old = $this->repository->get($id);
        $before = [
            'role_name' => (string)$old['role_name'],
            'status' => (int)$old['status'],
            'rules' => array_values((array)$old['rules']),
        ];
        $this->repository->update($id, $data);
        $this->audit('role_update', (int)$id, '编辑身份: ' . (string)$data['role_name'], $before, [
            'role_name' => (string)$data['role_name'],
            'status' => (int)$data['status'],
            'rules' => array_values((array)$data['rules']),
        ]);
        return app('json')->success('编辑成功');
    }

    /**
     * 添加和修改参数验证
     * @param RoleValidate $validate 验证规则
     * @return mixed
     * @author 张先生
     * @date 2020-03-30
     */
    private function checkParam(RoleValidate $validate)
    {
        $data = $this->request->params(['role_name', ['circle_id', 0], ['is_agent', 0], ['rules', []], ['status', 0]]);
        $validate->check($data);
        return $data;
    }
}
