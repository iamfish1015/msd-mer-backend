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


namespace app\common\repositories\user;

use app\common\repositories\BaseRepository;
use app\common\dao\user\UserAccountDao as dao;
use think\facade\Db;

/**
 * Class UserAccountRepository
 * @package app\common\repositories\user
 * @mixin dao
 */
class UserAccountRepository extends BaseRepository
{
    /**
     * @var dao
     */
    protected $dao;

    /**
     * UserAccountRepository constructor.
     * @param dao $dao
     */
    public function __construct(dao $dao)
    {
        $this->dao = $dao;
    }

    /**
     * 检查账户是否属于当前用户
     *
     * @param int $id
     * @param int $uid
     * @return bool
     */
    public function fieldExists(int $id, int $uid)
    {
        return $this->dao->userFieldExists($this->dao->getPk(), $id, $uid);
    }

    /**
     * 用户是否已存在默认账户
     *
     * @param int $uid
     * @return bool
     */
    public function defaultExists(int $uid)
    {
        return $this->dao->userFieldExists('is_default', 1, $uid);
    }

    /**
     * 取消用户下所有账户的默认状态
     *
     * @param int $uid
     * @return int
     */
    public function changeDefault(int $uid)
    {
        return $this->dao->changeDefault($uid);
    }

    /**
     * 获取账户列表
     *
     * @param int $uid
     * @param int $page
     * @param int $limit
     * @return array
     */
    public function getList(int $uid, int $page, int $limit)
    {
        $query = $this->dao->getAll($uid);

        $count = $query->count();

        $list = $query->page($page, $limit)->order('is_default desc, account_id desc')->select();

        return compact('count', 'list');
    }

    /**
     * 获取账户详情
     *
     * @param int $id
     * @param int $uid
     * @return array|\think\Model|null
     */
    public function get($id, $uid)
    {
        return $this->dao->getWhere([$this->dao->getPk() => $id, 'uid' => $uid]);
    }

    /**
     * 删除账户，删除默认账户后自动将剩余的第一条设为默认
     *
     * @param int $id
     * @param int $uid
     * @return bool
     */
    public function deleteAccount(int $id, int $uid)
    {
        $account = $this->get($id, $uid);
        return Db::transaction(function () use ($id, $uid, $account) {
            $this->dao->delete($id);
            if ($account['is_default']) {
                $accountId = $this->dao->getAll($uid)->order('account_id asc')->value($this->dao->getPk());
                if ($accountId) {
                    $this->dao->update($accountId, ['is_default' => 1]);
                }
            }
            return true;
        });
    }
}
