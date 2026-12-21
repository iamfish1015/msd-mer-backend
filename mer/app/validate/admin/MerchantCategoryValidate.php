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

class MerchantCategoryValidate extends Validate
{
    protected $failException = true;

    protected $rule = [
        'category_name|分类名称' => 'require|max:32',
        'category_icon|分类图标' => 'max:255',
        'commission_rate|手续费' => 'require|float|>=:0|<=:100',
        'sort|排序' => 'integer|>=:0|<=:99999',
        'platform_category|商品分类' => 'array',
        'mer_product_type|商品类型' => 'array'
    ];
}
