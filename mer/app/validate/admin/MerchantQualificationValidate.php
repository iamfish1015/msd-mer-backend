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

namespace app\validate\admin;

use think\Validate;

class MerchantQualificationValidate extends Validate
{
    protected $failException = true;

    protected $rule = [
        'qualification_name|资质名称' => 'require|max:64',
        'example_images|资质示例' => 'array|max:10',
        'category_ids|关联分类' => 'array|min:1',
        'status|开启状态' => 'in:0,1',
        'sort|排序' => 'integer|between:0,99999'
    ];
}
