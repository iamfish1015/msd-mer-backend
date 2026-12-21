<?php
// +----------------------------------------------------------------------
// | 每食达二开：SKU×客户类型档位价（X-006，依据 D-038/D-034/D-048）
// +----------------------------------------------------------------------

namespace app\common\model\store\product;

use app\common\model\BaseModel;

class ProductTierPrice extends BaseModel
{
    public static function tablePk(): string
    {
        return 'tier_price_id';
    }

    public static function tableName(): string
    {
        return 'product_tier_price';
    }
}
