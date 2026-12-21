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


namespace app\validate\api;

use think\Validate;

class UserAccountValidate extends Validate
{
    protected $failException = true;

    protected $rule = [
        'type|账户类型' => 'require|in:1,2,3',
        'holder|姓名' => 'require|max:50',
        'card_no|卡号' => 'requireIf:type,1|max:64',
        'bank_name|开户银行' => 'requireIf:type,1|max:100',
        'account|账号' => 'requireIn:type,2,3|max:100',
        'qr_code|收款码' => 'requireIn:type,2,3|max:255',
    ];

    protected $message = [
        'type.require' => '请选择账户类型',
        'type.in' => '账户类型选择有误',
        'holder.require' => '请输入收款人姓名',
        'card_no.requireIf' => '请输入卡号',
        'bank_name.requireIf' => '请输入开户银行',
        'account.requireIn' => '请输入账号',
        'qr_code.requireIn' => '请上传收款码',
    ];

    /**
     * 验证字段值为指定类型时必须填写
     *
     * @param mixed $value
     * @param string $rule
     * @param array $data
     * @return bool
     */
    protected function requireIn($value, string $rule, array $data = [])
    {
        $rule = explode(',', $rule);
        if (in_array($data['type'] ?? '', array_slice($rule, 1)) && (string)$value === '') {
            return false;
        }

        return true;
    }
}
