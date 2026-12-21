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


namespace app\common\dao\user;


use app\common\dao\BaseDao;
use app\common\model\user\UserAccount as model;

class UserAccountDao extends BaseDao
{
    /**
     * @return string
     */
    protected function getModel(): string
    {
        return model::class;
    }

    /**
     * 检查用户的指定字段是否存在对应值
     *
     * @param string $field
     * @param mixed $value
     * @param int $uid
     * @return bool
     */
    public function userFieldExists($field, $value, $uid): bool
    {
        return (($this->getModel()::getDB())->where('uid', $uid)->where($field, $value)->count()) > 0;
    }

    /**
     * 取消用户下所有账户的默认状态
     *
     * @param int $uid
     * @return int
     */
    public function changeDefault(int $uid)
    {
        return ($this->getModel()::getDB())->where('uid', $uid)->update(['is_default' => 0]);
    }

    /**
     * 获取用户所有账户
     *
     * @param int $uid
     * @return \think\db\Query
     */
    public function getAll(int $uid)
    {
        return ($this->getModel()::getDB())->where('uid', $uid);
    }
}
