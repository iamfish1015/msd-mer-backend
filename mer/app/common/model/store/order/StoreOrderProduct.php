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


namespace app\common\model\store\order;


use app\common\model\BaseModel;
use app\common\model\store\product\Product;
use app\common\model\store\product\Spu;
use app\common\model\user\User;
use app\common\services\meishida\OrderSkuSnapshotService;

class StoreOrderProduct extends BaseModel
{
    /** 买家/商户订单详情每个商品行追加：规格级售卖单位 / 包装规格 */
    protected $append = ['unit', 'box_spec'];

    /** @var array|null 本模型实例的 unit/box_spec 解析缓存 */
    private $skuUnitResolved = null;

    public static function tablePk(): ?string
    {
        return 'order_product_id';
    }

    public static function tableName(): string
    {
        return 'store_order_product';
    }

    public function getCartInfoAttr($value, $data = [])
    {
        $cartInfo = is_array($value) ? $value : (json_decode((string)$value, true) ?: []);

        //水印缩略图（历史订单 cart_info 可能缺 productAttr，缺省时跳过，避免整列订单列表 500/空响应）
        if (!empty($cartInfo['productAttr']) && is_array($cartInfo['productAttr'])) {
            // 历史订单快照没有 unit / box_spec：读取时补回退值（仅响应内，不写库）
            $needUnit = !isset($cartInfo['productAttr']['unit']) || trim((string)$cartInfo['productAttr']['unit']) === '';
            $needBox = !isset($cartInfo['productAttr']['box_spec']) || trim((string)$cartInfo['productAttr']['box_spec']) === '';
            if ($needUnit || $needBox) {
                $resolved = $this->resolveSkuUnit($cartInfo, $data);
                if ($needUnit) $cartInfo['productAttr']['unit'] = $resolved['unit'];
                if ($needBox) $cartInfo['productAttr']['box_spec'] = $resolved['box_spec'];
            }
            $cartInfo['productAttr'] = getThumbWaterImage([$cartInfo['productAttr']], ['image'], 'small')[0];
        }
        return $cartInfo;
    }

    /** 追加属性：该订单行 SKU 级售卖单位（快照 → 当前 SKU → 商品级） */
    public function getUnitAttr($value, $data = [])
    {
        if ($value !== null && trim((string)$value) !== '') return (string)$value;
        return $this->resolveSkuUnit(null, $data)['unit'];
    }

    /** 追加属性：该订单行 SKU 级包装规格（快照 → 当前 SKU → 商品级） */
    public function getBoxSpecAttr($value, $data = [])
    {
        if ($value !== null && trim((string)$value) !== '') return (string)$value;
        return $this->resolveSkuUnit(null, $data)['box_spec'];
    }

    private function resolveSkuUnit(?array $cartInfo = null, array $data = []): array
    {
        if ($this->skuUnitResolved !== null) return $this->skuUnitResolved;
        if (!$data) $data = $this->getData();
        if ($cartInfo === null) {
            $raw = $data['cart_info'] ?? '';
            $cartInfo = is_array($raw) ? $raw : (json_decode((string)$raw, true) ?: []);
        }
        return $this->skuUnitResolved = OrderSkuSnapshotService::resolve(
            is_array($cartInfo) ? $cartInfo : [],
            (int)($data['product_id'] ?? 0),
            (string)($data['product_sku'] ?? '')
        );
    }

    public function orderInfo()
    {
        return $this->hasOne(StoreOrder::class, 'order_id', 'order_id');
    }

    public function user()
    {
        return $this->hasOne(User::class,'uid','uid');
    }

    public function product()
    {
        return $this->hasOne(Product::class,'product_id','product_id');
    }

    public function spu()
    {
        return $this->hasOne(Spu::class,'product_id','product_id');
    }

    public function searchUidAttr($query ,$value)
    {
        $query->where('uid',$value);
    }
    public function searchActivitIidAttr($query,$value)
    {
        $query->where('activity_id',$value);
    }
    public function searchProductTypeAttr($query,$value)
    {
        $query->where('product_type',$value);
    }
    public function searchOrderIdAttr($query,$value)
    {
        $query->where('order_id',$value);
    }
    public function searchProductIdAttr($query,$value)
    {
        $query->where('product_id',$value);
    }
    public function searchRefundSwitchAttr($query,$value)
    {
        $query->where('refund_switch',$value);
    }
    public function searchRefundNumAttr($query,$value)
    {
        $query->where('refund_num', '>' ,$value);
    }
    public function searchActivityIdAttr($query,$value)
    {
        $query->where('activity_id', $value);
    }

}
