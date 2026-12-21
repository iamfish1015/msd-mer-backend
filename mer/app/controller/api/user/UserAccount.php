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


namespace app\controller\api\user;

use think\App;
use crmeb\basic\BaseController;
use app\validate\api\UserAccountValidate as validate;
use app\common\repositories\user\UserAccountRepository as repository;
use think\facade\Db;

class UserAccount extends BaseController
{
    /**
     * @var repository
     */
    protected $repository;

    /**
     * UserAccount constructor.
     * @param App $app
     * @param repository $repository
     */
    public function __construct(App $app, repository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    /**
     * 账户列表
     * @return \think\response\Json
     */
    public function lst()
    {
        [$page, $limit] = $this->getPage();
        return app('json')->success($this->repository->getList($this->request->uid(), $page, $limit));
    }

    /**
     * 账户详情
     * @param $id
     * @return \think\response\Json
     */
    public function detail($id)
    {
        $uid = $this->request->uid();
        if (!$this->repository->fieldExists($id, $uid)) {
            return app('json')->fail('账户不存在');
        }
        return app('json')->success($this->repository->get($id, $uid));
    }

    /**
     * 新增/编辑账户
     * @param validate $validate
     * @return \think\response\Json
     */
    public function create(validate $validate)
    {
        $uid = $this->request->uid();
        $data = $this->checkParams($validate);
        if ($data['account_id']) {
            if (!$this->repository->fieldExists($data['account_id'], $uid))
                return app('json')->fail('账户不存在');
            $current = $this->repository->get($data['account_id'], $uid);
            if ($current['is_default']) $data['is_default'] = 1;
        }
        if (!$this->repository->defaultExists($uid)) $data['is_default'] = 1;
        if ($data['account_id']) {
            Db::transaction(function () use ($uid, $data) {
                if ($data['is_default']) $this->repository->changeDefault($uid);
                $this->repository->update($data['account_id'], $data);
            });
            return app('json')->success('编辑成功');
        }
        $data['uid'] = $uid;
        $account = Db::transaction(function () use ($uid, $data) {
            if ($data['is_default']) $this->repository->changeDefault($uid);
            return $this->repository->create($data);
        });
        return app('json')->success('添加成功', $account->toArray());
    }

    /**
     * 设置默认账户
     * @param $id
     * @return \think\response\Json
     */
    public function setDefault($id)
    {
        $uid = $this->request->uid();
        if (!$this->repository->fieldExists($id, $uid))
            return app('json')->fail('账户不存在');
        Db::transaction(function () use ($uid, $id) {
            $this->repository->changeDefault($uid);
            $this->repository->update($id, ['is_default' => 1]);
        });
        return app('json')->success('设置成功');
    }

    /**
     * 删除账户
     * @param $id
     * @return \think\response\Json
     */
    public function delete($id)
    {
        $uid = $this->request->uid();
        if (!$this->repository->fieldExists($id, $uid))
            return app('json')->fail('账户不存在');
        $this->repository->deleteAccount($id, $uid);
        return app('json')->success('删除成功');
    }

    /**
     * 验证参数，并按账户类型清理无关字段
     * @param validate $validate
     * @return array
     */
    public function checkParams(validate $validate)
    {
        $data = $this->request->params(['account_id', 'type', 'holder', 'card_no', 'bank_name', 'account', 'qr_code', 'is_default']);
        $data['holder'] = trim((string)$data['holder']);
        $validate->check($data);
        if ((int)$data['type'] === 1) {
            $data['account'] = '';
            $data['qr_code'] = '';
        } else {
            $data['card_no'] = '';
            $data['bank_name'] = '';
        }
        $data['is_default'] = $data['is_default'] ? 1 : 0;
        $data['update_time'] = date('Y-m-d H:i:s');
        return $data;
    }
}
