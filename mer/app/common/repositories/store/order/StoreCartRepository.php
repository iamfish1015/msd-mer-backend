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


namespace app\common\repositories\store\order;


use app\common\dao\store\order\StoreCartDao;
use app\common\dao\store\order\StoreCartPriceDao;
use app\common\model\merchant\MerchantMemberProductPrice;
use app\common\model\store\product\Product;
use app\common\repositories\BaseRepository;
use app\common\repositories\merchant\MerchantMemberRepository;
use app\common\repositories\store\coupon\StoreCouponProductRepository;
use app\common\repositories\store\coupon\StoreCouponRepository;
use app\common\repositories\store\product\ProductAttrValueRepository;
use app\common\repositories\store\product\ProductRepository;
use app\common\repositories\store\product\ProductTierPriceRepository;
use app\common\repositories\system\merchant\MerchantRepository;
use app\common\repositories\user\MemberinterestsRepository;
use think\exception\ValidateException;
use think\facade\Db;

/**
 * Class StoreCartRepository
 * @package app\common\repositories\store\order
 * @author xaboy
 * @day 2020/5/30
 * @mixin StoreCartDao
 */
class StoreCartRepository extends BaseRepository
{
    //购物车最大条数
    const CART_LIMIT_COUNT = 99;

    /**
     * StoreCartRepository constructor.
     * @param StoreCartDao $dao
     */
    public function __construct(StoreCartDao $dao)
    {
        $this->dao = $dao;
    }

    /**
     * @param $uid
     * @return array
     * @author Qinii
     */
    /**
     * 获取用户的购物车列表
     *
     * 本函数旨在为指定用户获取其购物车中的所有商品列表。它首先通过用户的UID查询购物车数据，
     * 然后对查询结果进行额外的处理和补充，以确保返回的购物车列表是完整且最新的。
     *
     * @param object $user 用户对象，包含用户的UID等信息。
     * @return mixed 返回经过检查的购物车列表。具体的返回类型取决于checkCartList函数的实现。
     */
    public function getList($user)
    {
        // 通过DAO层获取用户购物车的所有商品，同时附加一些额外的信息如支付次数、激活SKU等。
        $res = $this->dao->getAll($user->uid)->append(['checkCartProduct', 'UserPayCount', 'ActiveSku','spu']);

        // 对获取到的购物车列表进行检查和处理，确保数据的完整性和准确性，并返回处理后的列表。
        return $this->checkCartList($res, $user, 1);
    }

    /**
     * 2026-12-25 购物车角标口径统一（老板实测 UID2：角标 2 但采购单页为空）
     * 原 getCartCount 只按 is_del/is_new/is_pay 过滤 SUM(cart_num)，已下架(is_show=0)等失效商品仍被计入；
     * 采购单页 getList() 走 checkCartProduct 把这些行放进 fail 不展示 → 角标与页面不一致。
     * 现口径与采购单页同源：只统计 checkCartProduct 通过的有效商品件数合计（京东/淘宝/拼多多口径：有效商品总件数）。
     * @param mixed $user
     * @return array [['count' => int]]
     */
    public function getValidCartCount($user)
    {
        $n = 0;
        if (!$user) return [['count' => 0]];
        $res = $this->dao->getAll((int)$user->uid)->append(['checkCartProduct']);
        foreach ($res as $item) {
            if ($item['checkCartProduct']) {
                $n += (int)$item['cart_num'];
            }
        }
        return [['count' => $n]];
    }

    /**
     * 检查购物车列表
     * 该方法用于验证购物车中的商品信息，包括商品状态、库存、优惠券等的合法性。
     * 同时，它还会处理与商家配置、优惠券可用性等相关的信息。
     *
     * @param Collection $res 购物车中的商品项集合
     * @param User $user 当前用户对象
     * @param int $hasCoupon 是否有优惠券，默认为0表示没有
     * @return array 返回包含合法商品列表和不合法商品列表的数组
     * @throws ValidateException 如果购物车中存在已支付的商品，则抛出异常
     */
    public function checkCartList($res, $user, $hasCoupon = 0)
    {
        $configFiled = ['mer_integral_status', 'mer_integral_rate', 'mer_store_stock', 'mer_take_status', 'mer_take_name', 'mer_take_phone', 'mer_take_address', 'mer_take_location', 'mer_take_day','svip_coupon_merge','mer_take_time'];
        $uid = $user->uid;
        $arr = $fail = [];
      
        $productRepository = app()->make(ProductRepository::class);

        $storeCouponProductRepository = app()->make(StoreCouponProductRepository::class);
           
        //付费会员状态验证
        $svip_status = (systemConfig('svip_switch_status') && $user && $user->is_svip > 0) ? true : false;
        // 购物车所有商户的信息
       
        $merchantRepository = app()->make(MerchantRepository::class);
        $merIds = array_unique(array_column($res->toArray(),'mer_id'));
        // D-787 购物车展示各商户生效的免邮件数（无自定义配置时用平台默认 2 件）
        $freightPlans = app()->make(\app\common\repositories\meishida\MerchantFreightRepository::class)->plansOf($merIds);
        $merchantInfoData = $merchantRepository->getSearch([])->whereIn('mer_id',$merIds)
            ->with([
                'config' => function($query) use($configFiled) {
                    $query->whereIn('config_key', $configFiled);
                },
                'coupon' => function ($query) use ($uid) {
                    $query->where('uid', $uid);
                },
                'merchantCategory'
            ])
            ->field('mer_id,category_id,mer_name,mer_state,mer_avatar,is_trader,type_id,delivery_way,commission_rate,commission_switch')->select()
            ->append(['openReceipt'])->toArray();
        $keyArray = array_column($merchantInfoData,'mer_id');
        $merchantInfoData = array_combine($keyArray,$merchantInfoData);
        $productNumber = 0;
        $memberLevelCache = [];
        $memberPriceCache = [];
        $memberRepository = app()->make(MerchantMemberRepository::class);
        
        foreach ($res as $item) {
            if ($item['is_pay']) throw new ValidateException('存在以支付购物车信息');
            if (!$item['checkCartProduct']) {
                $item['product'] = $productRepository->getFailProduct($item['product_id']);
                $fail[] = $item;
            } else {
                $productNumber ++;
                if ($item['product']['product_type'] != 0) $svip_status = false;
                $coupon_make = app()->make(StoreCouponRepository::class);
                if (!isset($arr[$item['mer_id']])) {
                    //商户信息
                    $merchantData = $merchantInfoData[$item['mer_id']] ?? ['mer_id' => 0];
                    $merchantData['free_min_qty'] = (int)($freightPlans[$item['mer_id']]['free_min_qty']
                        ?? \app\common\repositories\meishida\MerchantFreightRepository::DEFAULTS['free_min_qty']);
//                    $merchantData = $item['merchant'] ? $item['merchant']->toarray(): ['mer_id' => 0];
                    if ($hasCoupon)
                        $merchantData['hasCoupon'] = $coupon_make->validMerCouponExists($item['mer_id'], $hasCoupon);
                    $arr[$item['mer_id']] = $merchantData;
                }
                if ($hasCoupon && !$arr[$item['mer_id']]['hasCoupon']) {
                    $couponIds = $storeCouponProductRepository->productByCouponId([$item['product']['product_id']]);
                    $arr[$item['mer_id']]['hasCoupon'] = count($couponIds) ? $coupon_make->validProductCouponExists([$item['product']['product_id']], $hasCoupon) : 0;
                }
                $showMerchantMemberPrice = false;
                $priceSetting = (int)($item['product']['member_price_setting'] ?? 0);
                $priceType = (int)($item['product']['svip_price_type'] ?? 0);
                if (
                    !$item['product']['product_type']
                    && $priceSetting === 2
                    && $priceType > 0
                ) {
                    $merId = (int)$item['mer_id'];
                    if (!array_key_exists($merId, $memberLevelCache)) {
                        $memberLevelCache[$merId] = $memberRepository->memberDiscount((int)$uid, $merId);
                    }
                    $memberLevel = $memberLevelCache[$merId];
                    if ($memberLevel) {
                        $originalPrice = (string)$item['productAttr']['price'];
                        $fixedPrice = null;
                        if ($priceType === 2) {
                            $cacheKey = implode(':', [
                                $merId,
                                (int)$item['product']['product_id'],
                                (int)$memberLevel['level'],
                            ]);
                            if (!array_key_exists($cacheKey, $memberPriceCache)) {
                                $memberPriceCache[$cacheKey] = MerchantMemberProductPrice::getDB()
                                    ->where('mer_id', $merId)
                                    ->where('product_id', (int)$item['product']['product_id'])
                                    ->where('level', (int)$memberLevel['level'])
                                    ->column('price', 'value_id');
                            }
                            $fixedPrice = $memberPriceCache[$cacheKey][(int)$item['productAttr']['value_id']] ?? null;
                        }
                        $memberPrice = $memberRepository->calculateProductMemberPrice(
                            $originalPrice,
                            $priceType,
                            $memberLevel,
                            $fixedPrice === null ? null : (string)$fixedPrice
                        );
                        if (bccomp($memberPrice, $originalPrice, 2) < 0) {
                            $showMerchantMemberPrice = true;
                            $item['productAttr']['show_merchant_member_price'] = true;
                            $item['productAttr']['merchant_member_price'] = $memberPrice;
                            $item['productAttr']['org_price'] = $originalPrice;
                            $item['productAttr']['price'] = $memberPrice;
                        }
                    }
                }
                if (
                    !$showMerchantMemberPrice
                    && $priceSetting === 1
                    && $svip_status
                    && !$item['product']['product_type']
                    && $item['product']['show_svip_price']
                ) {
                    $item['productAttr']['show_svip_price'] = true;
                    $item['productAttr']['org_price'] = $item['productAttr']['price'];
                    $item['productAttr']['price'] = $item['productAttr']['svip_price'];
                } else {
                    $item['productAttr']['show_svip_price'] = false;
                }
                if (!$showMerchantMemberPrice) {
                    $item['productAttr']['show_merchant_member_price'] = false;
                }
                // 2026-12-23 取消多档位价：单价一律取该 SKU 售价（缺价回落商品价），不再按 min_qty 匹配档位。
                // 未认证/无可售价格 → price=0（前端按 price_visible 区分文案）；同时剥离 cost（D-006）
                // D-509：拿样商品副本使用拿样价，不参与该取价
                if ($item['product']['product_type'] == 0 && !$this->isSampleProduct((int)$item['product']['product_id'])) {
                    app()->make(ProductTierPriceRepository::class)->applySkuPrice($item, $user);
                }
                if (isset($item['productAttr']['cost'])) unset($item['productAttr']['cost']);
                if (isset($item['product']['cost'])) unset($item['product']['cost']); // D-006
                // D-006：attr_value 带出的嵌套 product 与活动 SKU 明细同样含 cost，一并剥离
                if (isset($item['productAttr']['product']['cost'])) unset($item['productAttr']['product']['cost']);
                if (isset($item['ActiveSku']['cost'])) unset($item['ActiveSku']['cost']);
                $arr[$item['mer_id']]['list'][] = $item;
            }
        }
        $list = array_values($arr);
        // G9 D-533：购物车行下发限购文案（按 SKU；未配置回落原生 pay_limit）
        $limitRepository = app()->make(\app\common\repositories\meishida\MeishidaPurchaseLimitRepository::class);
        foreach ($list as &$merchant) {
            if (empty($merchant['list'])) continue;
            foreach ($merchant['list'] as &$cartItem) {
                $cartItem['limit_text'] = $limitRepository->textForProduct(
                    $cartItem['product'] ?? [],
                    (string)($cartItem['product_attr_unique'] ?? '')
                );
            }
            unset($cartItem);
        }
        unset($merchant);
        // 返回购物车列表、失败列表和商品数量
        return compact('list', 'fail', 'productNumber');
    }

    /**
     * 获取单条购物车信息
     * @Author:Qinii
     * @Date: 2020/5/30
     * @param int $id
     * @return mixed
     */
    public function getOne(int $id,int $uid)
    {
        $where = [$this->dao->getPk() => $id,'is_del'=>0,'is_fail'=>0,'is_new'=>0,'is_pay'=>0,'uid' => $uid];
        return ($this->dao->getWhere($where));
    }

    /**
     *  查看相同商品的sku是存在
     * @param $sku
     * @param $uid
     * @author Qinii
     */
    public function getCartByProductSku($sku,$uid, $touristUniqueKey = '', $excludeId = 0)
    {
        $where = ['is_del'=>0,'is_fail'=>0,'is_new'=>0,'is_pay'=>0,'uid' => $uid,'product_type' => 0,'product_attr_unique' => $sku];
        if($touristUniqueKey != '') {
            $where['tourist_unique_key'] = $touristUniqueKey;
        }
        if($excludeId) {
            $where[] = ['cart_id', '<>', $excludeId];
        }

        return ($this->dao->getWhere($where));
    }


    /**
     * 根据产品ID获取产品的数量
     * 此方法用于查询数据库中特定产品ID的产品数量，该产品未被删除、标记为新、且未支付
     *
     * @param int $productId 产品ID，用于查询特定产品
     * @return int 返回符合条件的产品数量
     */
    public function getProductById($productId)
    {
        // 定义查询条件，筛选未删除、未标记为新、未支付的产品
        $where = [
            'is_del' =>0,
            'is_new'=>0,
            'is_pay'=>0,
            'product_id'=>$productId
        ];
        // 调用DAO层方法，根据条件查询并返回产品数量
        return $this->dao->getWhereCount($where);
    }


    /**
     * 根据用户ID、产品类型和购买数量检查支付数量是否符合规则。
     * 此函数用于在用户支付前验证他们是否有资格购买指定数量的产品。
     * 它考虑了不同产品类型的特定购买限制，如单次购买最小数量、单次购买最大数量、每日购买限制等。
     *
     * @param array $ids 产品ID列表
     * @param int $uid 用户ID
     * @param int $productType 产品类型（0: 普通商品, 1: 促销商品）
     * @param int $cart_num 购买数量
     * @return bool 如果购买数量符合所有规则，则返回true；否则，抛出验证异常。
     * @throws ValidateException 如果购买数量不符合任何规则，则抛出此异常。
     */
    public function checkPayCountByUser($ids,$uid,$productType,$cart_num)
    {
        // 创建订单仓库和产品仓库实例
        $storeOrderRepository = app()->make(StoreOrderRepository::class);
        $productRepository = app()->make(ProductRepository::class);

        // 根据产品类型应用不同的购买限制检查
        switch ($productType) {
            // 普通商品的购买限制检查
            //普通商品
            case 0:
                $products = $productRepository->getSearch([])->where('product_id',$ids)->select();
                foreach ($products as $product) {
                    // 检查是否低于最小起购数量
                    if ($product['once_min_count'] > 0 &&  $product['once_min_count'] > $cart_num)
                        throw new ValidateException('[低于起购数:'.$product['once_min_count'].']'.mb_substr($product['store_name'],0,10).'...');
                    // 检查是否超过单次购买最大数量
                    if ($product['pay_limit'] == 1 && $product['once_max_count'] < $cart_num)
                        throw new ValidateException('[超出单次限购数：'.$product['once_max_count'].']'.mb_substr($product['store_name'],0,10).'...');
                    // 检查是否超过长期购买限制
                    if ($product['pay_limit'] == 2){
                        //如果长期限购
                        //已购买数量
                        $count = $storeOrderRepository->getMaxCountNumber($uid,$product['product_id']);
                        if (($cart_num + $count) > $product['once_max_count'])
                            throw new ValidateException('[超出限购总数：'. $product['once_max_count'].']'.mb_substr($product['store_name'],0,10).'...');
                    }
                }
                break;
            // 促销商品的购买限制检查
            case 1:
                $products = $productRepository->getSearch([])->where('product_id',$ids)->select();
                foreach ($products as $product) {
                    // 检查当天购买数量是否达到上限
                    if (!$storeOrderRepository->getDayPayCount($uid, $product['product_id'],$cart_num))
                        throw new ValidateException('本次活动您购买数量已达到上限');
                    // 检查活动期间购买数量是否达到上限
                    if (!$storeOrderRepository->getPayCount($uid, $product['product_id'],$cart_num))
                        throw new ValidateException('本次活动您该商品购买数量已达到上限');
                }
                break;
        }
        return true;
    }

    /**
     * 创建购物车项
     *
     * 该方法用于在购物车中添加新的项目。如果添加的项目不是新的（即$is_new标志为false），它会首先检查当前用户购物车中已有的非新、未支付、未失败的项目数量。
     * 如果数量超过了预设的限制，则会删除最旧的项目以保证总数在限制范围内。然后，无论是否进行了删除操作，都会继续添加新的购物车项目。
     *
     * @param array $data 添加到购物车的数据，包括商品信息和用户信息等。
     * @return bool|mixed 返回添加操作的结果，可能是新项目的ID或其他数据，也可能是false表示操作失败。
     */
    public function create(array $data)
    {
        $data = $this->normalizeAttrUnique($data);
        // 使用事务处理来确保数据的一致性
        return Db::transaction(function() use($data) {
            // 如果数据标记为非新项目
            if (!$data['is_new']) {
                // 查询当前用户购物车中符合条件的项目数量
                // 查询现有多少条数据
                $query = $this->dao->getSearch(['uid' => $data['uid'],'is_new' => 0,'is_pay' => 0,'is_fail' => 0 ])->order('create_time DESC');
                $count = $query->count();
                // 定义购物车项目数量的限制
                $limit = self::CART_LIMIT_COUNT;
                // 如果当前项目数量超过限制
                //超过总限制的条数全部删除
                if ($count >= $limit) {
                    // 获取需要删除的项目ID
                    $cartId = $query->limit($limit,$count)->column('cart_id');
                    // 删除超出数量限制的购物车项目
                    $this->dao->updates($cartId,['is_del' => 1]);
                }
            }
            // 继续添加新的购物车项目
            return $this->dao->create($data);
        });
    }

    /**
     * 规格名放开自由命名后，C 端传上来的 product_attr_unique 可能是 value_id / 规格名 / 历史 unique
     * （2026-12-23 B1）。购物车行、限购计数、扣库存、订单快照全都按 eb_store_product_attr_value.unique
     * 串起来，所以落库前统一归一成历史 unique —— 否则改名一次，老购物车就与 SKU 失联。
     *
     * 只处理普通商品（product_type=0）：活动商品（秒杀/预售/助力/拼团）的 unique 来自各活动 SKU 表，
     * 不在这里改写，保持原样。解析不到就原样返回，让下游按原有逻辑报错，绝不静默换成别的规格。
     */
    private function normalizeAttrUnique(array $data): array
    {
        if ((int)($data['product_type'] ?? 0) !== 0) return $data;
        $hint = $data['product_attr_unique'] ?? '';
        if (!is_scalar($hint) || trim((string)$hint) === '') return $data;
        $productId = (int)($data['product_id'] ?? 0);
        try {
            $row = app()->make(ProductAttrValueRepository::class)->resolveSku($productId, $hint);
        } catch (\Throwable $e) {
            return $data;
        }
        if ($row && (string)($row['unique'] ?? '') !== '') {
            $data['product_attr_unique'] = (string)$row['unique'];
        }
        return $data;
    }

    /**
     * 获取用户未删除、未失效、未支付的购物车ID列表，可按商家ID和游客标识过滤
     * @param int $uid 用户ID
     * @param int $merId 商家ID，为0时不限制商家
     * @param string $tourist_unique_key 游客唯一标识，为空时不限制
     * @return array 购物车ID列表
     */
    public function getCartIds(int $uid, int $merId = 0, string $tourist_unique_key = '')
    {
        $where['uid'] = $uid;
        if ($merId) {
            $where['mer_id'] = $merId;
        }
        if ($tourist_unique_key) {
            $where['tourist_unique_key'] = $tourist_unique_key;
        }
        $where['is_del'] = 0;
        $where['is_new'] = 0;
        $where['is_pay'] = 0;

        return $this->dao->getSearch($where)->column('cart_id');
    }

    /**
     * 本函数旨在为指定用户获取其购物车中的所有商品列表。
     * 它首先通过用户的UID和商户ID查询购物车数据
     * 然后对查询结果进行额外的处理和补充，以确保返回的购物车列表是完整且最新的。
     *
     * @param object $user 用户对象，包含用户的UID等信息。
     * @return mixed 返回经过检查的购物车列表。具体的返回类型取决于checkCartList函数的实现。
     */
    public function getMerchantList($user, int $merId, array $cartIds, $address = null)
    {
        // 游客uid为0
        $uid = $user ? $user->uid : 0;
        // 通过DAO层获取用户购物车的所有商品，同时附加一些额外的信息如支付次数、激活SKU等。
        $res = $this->dao->cartIbByData($cartIds, $uid, $address)->where('mer_id', $merId)->append(['checkCartProduct', 'UserPayCount', 'ActiveSku','spu']);

        // 对获取到的购物车列表进行检查和处理，确保数据的完整性和准确性，并返回处理后的列表。
        return $this->checkMechantCartList($res, $user);
    }


    /**
     * 检查购物车列表
     * 该方法用于验证购物车中的商品信息，包括商品状态、库存、优惠券等的合法性。
     * 同时，它还会处理与商家配置、优惠券可用性等相关的信息。
     *
     * @param Collection $res 购物车中的商品项集合
     * @param User $user 当前用户对象
     * @return array 返回包含合法商品列表和不合法商品列表的数组
     * @throws ValidateException 如果购物车中存在已支付的商品，则抛出异常
     */
    public function checkMechantCartList($res, $user)
    {
        $arr = $fail = [];

        $productRepository = app()->make(ProductRepository::class);
        $storeCartPriceDao = app()->make(StoreCartPriceDao::class);
        foreach ($res as $item) {
            if ($item['is_pay']) {
                throw new ValidateException('存在以支付购物车信息');
            }
            // 检查商品状态是否失效
            if (!$item['checkCartProduct']) {
                $item['product'] = $productRepository->getFailProduct($item['product_id']);
                $fail[] = $item;
                continue;
            }
            // 获取修改后价格信息
            $storeCartPriceInfo = $storeCartPriceDao->getCartPriceInfo($item['cart_id']);
            if ($storeCartPriceInfo) {
                $item['productAttr']['new_price'] = $storeCartPriceInfo['is_batch'] ? '' : $storeCartPriceInfo['new_price'];
                $item['productAttr']['new_batch_price'] = $storeCartPriceInfo['is_batch'] ? $storeCartPriceInfo['new_price'] : 0;
                $item['updatedTotalAmount'] = $storeCartPriceInfo['is_batch'] ? $storeCartPriceInfo['new_price'] : 0;
                $item['is_batch'] = $storeCartPriceInfo['is_batch'];
            }

            $arr[] = $item;
        }

        $list = array_values($arr);
        return compact('list', 'fail');
    }

    /**
     * 更新单个购物车商品的改价信息，已存在整单改价时不允许再进行单商品改价
     * @param int $cartId 购物车ID
     * @param array $params 改价参数
     * @return mixed 新增或更新改价信息的写入结果
     */
    public function updatePrice(int $cartId, array $params)
    {
        $make = app()->make(StoreCartPriceDao::class);
        if($info = $make->getCartPriceInfo($cartId)) {
            if($info['is_batch'] == 1) {
                throw new ValidateException('已经存在整单改价信息，不能再次单商品改价, cart_id: ' . $cartId);
            }

            return $make->edit($info['cart_price_id'], $cartId, $params);
        }
        return $make->add($cartId, $params);
    }

    /**
     * 整单改价：在事务内按改价比例将改价后金额分摊到每个购物车商品并写入改价信息，任一步失败则回滚
     * @param array $params 改价参数（含购物车ID、用户ID、商家ID、改价方式及改价金额等）
     * @return bool 改价成功返回true
     */
    public function batchUpdatePrice(array $params)
    {
        $cartList = $this->dao->cartIbByData($params['cart_ids'], $params['uid'], null)->where('mer_id', $params['merId'])->append(['checkCartProduct', 'UserPayCount', 'ActiveSku','spu']);

        try {
            Db::transaction(function () use ($cartList, $params) {
                $make = app()->make(StoreCartPriceDao::class);

                [$newPayPrice, $changeFeeRate, $updatePriceFlag] = $this->getNewPayPrice($params);
                $remainingPrice = $newPayPrice;
                $productPrice = 0;

                foreach ($cartList as $key => $item) {
                    // 整单改价后，给每个商品分摊改价后金额，最后一个商品使用剩余金额
                    $cartNum = $item['cart_num'];
                    $oldPrice = $productPrice = (float)bcmul($item['productAttr']['price'], $cartNum, 2);
                    if ($updatePriceFlag && $changeFeeRate != 1) {
                        if ((count($cartList) == $key + 1)) {
                            $newPrice = $remainingPrice;
                        } else {
                            $newPrice = (float)bcmul($productPrice, $changeFeeRate, 2);
                            $remainingPrice = max((float)bcsub($remainingPrice, $newPrice, 2), 0);
                        }
                    }

                    if($params['change_fee_type'] == 1) {
                        $reducePrice = bcsub($oldPrice, $newPrice, 2);
                    }

                    $cartId = $item['cart_id'];
                    $data['cart_id'] = $item['cart_id'];
                    $data['old_price'] = $oldPrice;
                    $data['type'] = $params['change_fee_type'];
                    $data['reduce_price'] = isset($reducePrice) ? $reducePrice : 0;
                    $data['discount_rate'] = $params['discount_rate'] ?? 0;
                    $data['new_price'] = $newPrice;
                    $data['is_batch'] = 1;
                    $data['update_time'] = date('Y-m-d H:i:s', time());

                    if($info = $make->getCartPriceInfo($cartId)) {
                        if($info['is_batch'] == 0) {
                            throw new ValidateException('已经存在单商品改价信息，不能再次整单改价, cart_id: ' . $cartId);
                        }

                        $res = $make->edit($info['cart_price_id'], $cartId, $data, true);
                        if(!$res) {
                            throw new ValidateException('更新购物车改价信息失败, cart_id: ' . $cartId);
                        }
                        continue;
                    }
                    $res = $make->add($cartId, $data, true);
                    if(!$res) {
                        throw new ValidateException('添加购物车改价信息失败, cart_id: ' . $cartId);
                    }
                }
            });
        } catch (ValidateException $e) {
            throw new ValidateException($e->getMessage());
        }

        return true;
    }
    /**
     * 计算整单改价后的价格
     *
     * @param array $data
     * @return float
     */
    private function getNewPayPrice(array $data) : array
    {
        $updatePriceFlag = 0;
        // 判断是否改价了，如果没有改价，则返回默认值
        if(!isset($data['change_fee_type']) || $data['change_fee_type'] === '') {
            return [0, 1, $updatePriceFlag];
        }

        $newPayPrice = $data['new_pay_price'] ?? 0;
        if($data['change_fee_type'] == 1){ // 立减
            $newPayPrice = bcsub($data['old_pay_price'], $data['reduce_price'], 2);
        }
        if($data['change_fee_type'] == 2){ // 折扣
            $newPayPrice = bcmul($data['old_pay_price'], $data['discount_rate']/100, 4);
        }
        $changeFeeRate = bcdiv($newPayPrice, $data['old_pay_price'], 4);
        $updatePriceFlag = 1;

        return [(float)$newPayPrice, (float)$changeFeeRate, $updatePriceFlag];
    }

    /**
     * D-509：是否为拿样活动商品副本（拿样价不参与客户档位价）
     */
    private function isSampleProduct(int $productId): bool
    {
        static $cache = [];
        if (!isset($cache[$productId])) {
            $cache[$productId] = Db::name('meishida_sample_activity')
                ->where('sample_product_id', $productId)
                ->where('status', 1)
                ->where('is_del', 0)
                ->count() > 0;
        }
        return $cache[$productId];
    }
}
