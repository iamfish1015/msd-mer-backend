<?php

namespace app\common\repositories\store\order;

use app\common\model\delivery\DeliveryStation;
use app\validate\api\{UserAddressValidate};
use crmeb\jobs\SendSmsJob;
use think\facade\{Db, Cache, Queue, Log};
use crmeb\services\SwooleTaskService;
use think\exception\ValidateException;
use app\common\repositories\system\RecordRepository;
use app\common\repositories\system\form\FormRepository;
use app\common\repositories\store\StoreCategoryRepository;
use app\common\repositories\system\merchant\MerchantRepository;
use app\common\model\merchant\MerchantMemberProductPrice;
use app\common\repositories\merchant\MerchantMemberRepository;
use app\common\repositories\delivery\DeliveryConfigRepository;
use app\common\repositories\delivery\DeliveryStationRepository;
use app\common\repositories\store\coupon\{StoreCouponRepository, StoreCouponUserRepository};
use app\common\repositories\user\{
    UserRepository,
    UserBillRepository,
    UserAddressRepository,
    UserMerchantRepository,
    MemberinterestsRepository
};
use app\common\repositories\store\product\{
    ProductReservationRepository,
    ProductAttrValueReservationRepository,
    ProductRepository,
    ProductTierPriceRepository,
    StoreDiscountRepository,
    ProductGroupSkuRepository,
    ProductGroupUserRepository,
    ProductAttrValueRepository,
    ProductAssistSkuRepository,
    ProductPresellSkuRepository,
    StoreProductCardRuleRepository
};
use app\common\repositories\meishida\MeishidaPromotionRepository;
use app\common\repositories\meishida\MeishidaCommissionConfigRepository;
use app\common\services\meishida\OrderSkuSnapshotService;

class StoreOrderCreateRepository extends StoreOrderRepository
{
    protected $seckill_stock_key = [];
    //获取商户的配置
    public $configFiled = ['mer_integral_status', 'mer_integral_rate', 'mer_store_stock', 'svip_coupon_merge','enable_assigned','enable_tostore_assigned'];
    //商户的字段
    public $merchantField = ['mer_id,category_id,mer_name,mer_state,mer_avatar,is_trader,type_id,delivery_way,commission_rate,commission_switch,status,is_del'];

    const DEFAULT_DELIVERY = ['mer_delivery','mer_take','mer_city_takes'];

    /**
     * 订单确认页面数据
     * @param $user
     * @param array $cartId
     * @param array|null $takes
     * @param array|null $useCoupon
     * @param bool $useIntegral
     * @param int|null $addressId
     * @param false $createOrder
     * @return array|bool[]
     */
    public function v2CartIdByOrderInfo($user, array $cartId, array $takes = null, array $useCoupon = null, bool
    $useIntegral = false, int $addressId = null, array $cityTakes = [])
    {
        $uid = $user->uid;
        $userIntegral = $user->integral;
        $key = md5(json_encode(compact('cartId', 'takes', 'useCoupon', 'useIntegral', 'addressId','cityTakes'))) . $uid;
        //验证地址
        $address = $this->validateAddress($addressId, $uid);

        $svip_status = $user->is_svip > 0 && systemConfig('svip_switch_status') == '1';
        $svip_integral_rate = $svip_status ? app()->make(MemberinterestsRepository::class)->getSvipInterestVal(MemberinterestsRepository::HAS_TYPE_PAY) : 0;

        //获取购物车信息
        [
            $order_type, //订单类型
            $order_model,//商品种类
            $mer_form_id,//商户表单id
            $merchantCartList //购物车数据
        ] = $this->validateCartList($cartId,$address,$user,$svip_status);
        // P1-4：商户停用/删除后商品不可下单（确认订单阶段即拦截，避免「能进确认页、提交才失败」）
        $this->assertMerchantOpen($merchantCartList);
        $isServiceCardOrder = $order_model == ProductRepository::DEFINE_TYPE_SERVICE_CARD;
        $mer_form_info = new \stdClass();
        //虚拟订单自定义数据
        $order_extend = [];
        if ($mer_form_id > 0) {
            $mer_form_info = app()->make(FormRepository::class)->get($mer_form_id);
        }
        $order_price = 0;
        $total_true_price = 0;
        $order_total_price = 0;
        $order_coupon_price = 0;
        $noDeliver = false;
        $presellType = 0;
        $fn = [];
        $enabledPlatformCoupon = !$order_type;
        $order_total_postage = 0;
        $orderDeliveryStatus = true;
        $order_svip_discount = 0;
        $order_merchant_member_discount = 0;
        // D-787 卖家自定义运费（平台审核通过后生效；无配置用平台默认 1 件 3.5 元、满 2 件免）
        $freightPlans = app()->make(\app\common\repositories\meishida\MerchantFreightRepository::class)
            ->plansOf(array_column($merchantCartList, 'mer_id'));
        $freightDefaults = app()->make(\app\common\repositories\meishida\MerchantFreightRepository::class)->defaults();
        // 每食达 1.0.269 v2（免费拿样履约）：识别拿样商品副本与普通商品；跨商户含拿样不可同单
        $sampleRules = $this->resolveSampleOrderRules($merchantCartList);
        $isSampleOrder = !empty($sampleRules['has']);
        if ($isSampleOrder && count($merchantCartList) > 1) {
            throw new ValidateException('拿样商品请与同一品牌的商品一起下单，或单独选择自提');
        }
        // 循环计算每个店铺的订单数据
        foreach ($merchantCartList as &$merchantCart) {
            //运费计算规则
            $postageRule = [];
            // 当前商户 所有商品的 总金额
            $total_price = 0;
            // 当前商户 总商品数
            $total_num = 0;
            // 实际支付金额
            $valid_total_price = 0;
            // 邮费
            $postage_price = 0;
            // 商品金额
            $product_price = [];
            // 预售定金
            $final_price = 0;
            // 预售尾款金额
            $down_price = 0;
            // 合计优惠金额
            $total_svip_discount = 0;
            $total_merchant_member_discount = 0;
            // 商品订单是否支持退款状态
            $order_refund_switch = 0;
            $merchantTakeId = 0;
            //用户选择自提的的商户中是否存在当前商户 [1=>1,2=>2]
            $isTake = false;
            // 预约到店判断
            if(isset($takes[0]) && $takes[0] == $merchantCart['mer_id']) {
                $isTake = true;
            }
            $merchant_take_info = [];
            // 每食达 1.0.269 v2：免费拿样·商户地址自提（takes[mer_id] = {take_id:0, self_pickup:1}）
            $isSelfPickupReq = !empty($takes[$merchantCart['mer_id']]['self_pickup']);
            $selfPickupAllowed = $isSelfPickupReq && $isSampleOrder;
            if ($selfPickupAllowed) {
                $isTake = true;
                $merchantTakeId = 0;
                $merchant_take_info = $takes;
            } elseif ($isSelfPickupReq) {
                // 非拿样订单不支持商户地址自提（普通自提仍走提货点）
                throw new ValidateException("【{$merchantCart['mer_name']}】供货方暂未设置提货点，请切换其他配送方式");
            }
            // 普通自提判断
            if(!$selfPickupAllowed && isset($takes[$merchantCart['mer_id']]['take_id'])) {
                $isTake = true;
                $merchant_take_info = $takes;
                $merchantTakeId = $takes[$merchantCart['mer_id']]['take_id'];
                if(!$merchantTakeId) {
                    throw new ValidateException("【{$merchantCart['mer_name']}】供货方暂未设置提货点，请切换其他配送方式");
                }
            }

            // 同城配送判断
            $isCityTake = false;
            if(isset($cityTakes[$merchantCart['mer_id']]['take_id'])) {
                $isCityTake = true;
                $merchant_take_info = $cityTakes;
                $merchantTakeId = $cityTakes[$merchantCart['mer_id']]['take_id'];
                if(!$merchantTakeId) {
                    throw new ValidateException("【{$merchantCart['mer_name']}】供货方暂未设置提货点，请切换其他配送方式");
                }
            }
            $merWayRaw = $merchantCart['delivery_way'] ?? '';
            $merWayList = is_array($merWayRaw) ? $merWayRaw : explode(',', (string)$merWayRaw);
            $merWayList = array_values(array_filter(array_map(static fn($v) => trim((string)$v), $merWayList), 'strlen'));
            if (!$merWayList) {
                // 2026-12-30 商户未配置配送方式（历史空值）时不施加商户级限制，按商品级 delivery_way 判定；
                // 原逻辑把空值默认成「仅快递」，与商品「同城配送(3)」取交集为空 → 下单报「配送方式有误」。
                [$merTake, $merDelivery, $merCityTakes] = [true, true, true];
            } else {
                [$merTake, $merDelivery, $merCityTakes] = $this->validateDelivery($merWayRaw);
            }

            [$_merTake, $_merDelivery, $_merCityTakes] = [$merTake, $merDelivery,$merCityTakes];
            $product_cart = [];
            $merSampleNum = 0;
            $merNormalNum = 0;
            foreach ($merchantCart['list'] as $k => $cart) {
                $productTaks = $_merTake;
                $productDelivery = $_merDelivery;
                $productCityTakes = $_merCityTakes;
                if ($this->isServiceCardCart($cart)) {
                    [$productTaks, $productDelivery, $productCityTakes] = $this->serviceCardDeliveryAbility($cart);
                } else {
                    //如果商品有配送方式信息
                    if ($cart['product']['delivery_way']) {
                        //商品是否支持自提
                        [$productTaks, $productDelivery,$productCityTakes] = $this->validateDelivery($cart['product']['delivery_way']);
                    }
                }
                // 每食达 1.0.269 v2：拿样商品不限制配送方式、不计入配送件数/运费
                $isSampleItem = $isSampleOrder && $this->isSampleProduct((int)($cart['product_id'] ?? ($cart['product']['product_id'] ?? 0)));
                $merchantCart['list'][$k]['is_sample'] = $isSampleItem ? 1 : 0;
                if ($isSampleItem) {
                    $merSampleNum += (int)$cart['cart_num'];
                    $merchantCart['list'][$k]['allow_city_take'] = true;
                    $merchantCart['list'][$k]['allow_take'] = true;
                    $merchantCart['list'][$k]['allow_delivery'] = true;
                    continue;
                }
                $merNormalNum += (int)$cart['cart_num'];
                //这里根据每个商品的状态去判断商户所有的商品是否都应该支持自提
                $merTake = $merTake && $productTaks;
                $merDelivery = $merDelivery && $productDelivery;
                $merCityTakes = $merCityTakes && $productCityTakes;


                //默认根据商户选择的支持配送方式走
                $merchantCart['list'][$k]['allow_city_take'] = $productCityTakes;
                $merchantCart['list'][$k]['allow_take'] = $productTaks;
                $merchantCart['list'][$k]['allow_delivery'] = $productDelivery;
                //如果是预售订单 获取预售的订单的首款,尾款预售类型
                if ($order_type == 2) {
                    $final_price = bcadd($final_price, bcmul($cart['cart_num'], $cart['productPresellAttr']['final_price'], 2), 2);
                    $presellType = $cart['productPresell']['presell_type'];
                    if ($presellType == 2)
                        $down_price = bcadd($down_price, bcmul($cart['cart_num'], $cart['productPresellAttr']['down_price'], 2), 2);
                }
            }
            unset($cart);
            // 每食达 1.0.269 v2：拿样订单配送规则
            //   - 仅拿样：只能「到店/仓库自提」（未选自提时 check 允许返回 take_required 标记，create 时拦截）；
            //   - 含普通商品：可「随单配送」（仅普通商品计件数/运费）或「到店/仓库自提」；
            //   - 拿样商品本身不限制配送方式；自提使用商户地址（无需提货点）。
            if ($isSampleOrder) {
                if ($isSelfPickupReq) {
                    $merTake = true;
                    $merDelivery = false;
                    $merCityTakes = false;
                } elseif ($merSampleNum > 0 && $merNormalNum === 0) {
                    $merTake = false;
                    $merDelivery = false;
                    $merCityTakes = false;
                } else {
                    $merTake = false;
                }
                $deliveryStatus = $isSelfPickupReq || $merDelivery || $merCityTakes;
                if (!$isSelfPickupReq && $merNormalNum > 0 && !$merDelivery && !$merCityTakes) {
                    throw new ValidateException('本单含仅支持自提的商品，请选择「到店/仓库自提」');
                }
            } else {
                // 当前商户所有商品配送方式是否支持当前的选择
                $deliveryStatus = ($merDelivery || $merTake || $merCityTakes);
                if(!$deliveryStatus && count($merchantCart['list']) == 1) {
                    throw new ValidateException("【{$merchantCart['mer_name']}】，配送方式有误，请检查");
                }
                if(!$deliveryStatus && count($merchantCart['list']) > 1) {
                    throw new ValidateException("【{$merchantCart['mer_name']}】，存在多个商品配送方式不统一，请分开下单");
                }
            }
            // 预览阶段若当前选择不可用，则自动回退到商户和商品共同支持的配送方式。
            [$isTake, $isCityTake] = $this->normalizeDeliverySelection(
                $isTake,
                $isCityTake,
                $merTake,
                $merDelivery,
                $merCityTakes
            );
            if ($isTake && $selfPickupAllowed) {
                // 自提：冻结商户地址为自提点信息（写入 merchant_take_info / city_take，order_type=1）
                $merchantTakeId = 0;
                $merchant_take_info = $this->selfPickupTakeInfo($merchantCart);
            } elseif ($isTake) {
                $merchantTakeId = (int)($takes[$merchantCart['mer_id']]['take_id'] ?? 0);
                $merchant_take_info = isset($takes[$merchantCart['mer_id']]) ? $takes : [];
            } else if ($isCityTake) {
                $merchantTakeId = (int)($cityTakes[$merchantCart['mer_id']]['take_id'] ?? 0);
                $merchant_take_info = isset($cityTakes[$merchantCart['mer_id']]) ? $cityTakes : [];
            } else {
                $merchantTakeId = 0;
                $merchant_take_info = [];
            }
            $merchantCart['take_id'] = $merchantTakeId;

            $enabledCoupon = !($order_type && $order_type != 2);
            //只有预售和普通商品可以用优惠券
            if (!$enabledCoupon) $merchantCart['coupon'] = [];
            $svip_coupon_merge = merchantConfig($merchantCart['mer_id'], 'svip_coupon_merge');
            $use_svip = 0;
            $city_take_postage = 0;
            $delivery_settlement_fee = 0;
            $delivery_service_fee = 0;
            $city_delivery_type = 0;
            $delivery_grab_status = 0;
            if ($isCityTake && $merCityTakes && $address) {
                $checkCityTake = $this->checkCityTake($merchantCart, $address->toArray());
                $deliveryStatus = $checkCityTake && $deliveryStatus;
            }
            // 验证上门服务是否在商品支持范围内
            if($order_model == 4 && !$isTake && $address) {
                $checkHomeServiceRange = $this->checkHomeServiceRange($merchantCart['mer_id'], $address->toArray());
                $deliveryStatus = $checkHomeServiceRange;
            }

            //获取运费规则和统计商品数据
            foreach ($merchantCart['list'] as &$cart) {
                $svip_discount = 0;
                $merchant_member_discount = 0;
                $price = bcmul($cart['cart_num'], $this->cartByPrice($cart), 2);
                $cart['total_price'] = $price;
                $cart['postage_price'] = 0;
                $cart['svip_discount'] = 0;
                $cart['merchant_member_discount_price'] = 0;
                $total_price = bcadd($total_price, $price, 2);
                $total_num += $cart['cart_num'];
                $_price = bcmul($cart['cart_num'], $this->cartByCouponPrice($cart), 2);
                $cart['svip_coupon_merge'] = 1;
                if ($cart['productAttr']['show_svip_price'] && !$cart['product_type']) {
                    $svip_discount = max(bcmul($cart['cart_num'], bcsub($cart['productAttr']['org_price'] ?? 0, $cart['productAttr']['price'], 2), 2), 0);
                    if ($svip_coupon_merge != '1') {
                        $_price = 0;
                        $cart['svip_coupon_merge'] = 0;
                    }
                    $use_svip = 1;
                }
                if (!empty($cart['productAttr']['show_merchant_member_price']) && !$cart['product_type']) {
                    $merchant_member_discount = max(bcmul(
                        $cart['cart_num'],
                        bcsub($cart['productAttr']['org_price'] ?? 0, $cart['productAttr']['price'], 2),
                        2
                    ), 0);
                }
                $valid_total_price = bcadd($valid_total_price, $_price, 2);
                $cart['allow_price'] = $_price;
                $cart['temp_number'] = 0;
                $total_svip_discount = bcadd($total_svip_discount, $svip_discount, 2);
                $cart['svip_discount'] = $svip_discount;
                $total_merchant_member_discount = bcadd($total_merchant_member_discount, $merchant_member_discount, 2);
                $cart['merchant_member_discount_price'] = $merchant_member_discount;
                $cart['refund_switch'] = $cart['product']['refund_switch'];
                if ($cart['refund_switch']) $order_refund_switch = 1;
                if (!isset($product_cart[$cart['product_id']]))
                    $product_cart[$cart['product_id']] = [$cart['cart_id']];
                else
                    $product_cart[$cart['product_id']][] = $cart['cart_id'];

                if ($_price > 0) {
                    $product_price[$cart['product_id']] = bcadd($product_price[$cart['product_id']] ?? 0, $_price, 2);
                }
                // 每食达二开：未绑定运费模板时关系不存在，需判空（D-562）
                $temp1 = $cart['product']['temp'] ?? null;
                // 同城去模板化：快递必须有商户快递模板；同城系统模板不可用于快递
                if (!$isTake && !$isCityTake && !$order_model
                    && empty($cart['product']['delivery_free'])
                    && (int)$cart['product_type'] !== 10
                    && (!$temp1 || !empty($temp1['is_system']))) {
                    $pname = $cart['product']['store_name'] ?? '';
                    throw new ValidateException('商品【' . $pname . '】未配置快递运费模板，请先到运费模板设置');
                }
                if (!$temp1)  {
                    continue;
                }
                $number = $this->productByTempNumber($cart);
                $fn[] = function () use ($cart) {
                    unset($cart['product']['temp']);
                };
                // 模板不存在，数量为0，包邮，虚拟商品，套餐商品的包邮
                if (
                    $number <= 0 ||
                    $order_model ||
                    $cart['product']['delivery_free'] ||
                    ($cart['product_type'] == 10 && $cart['productDiscount']['free_shipping'])
                ) {
                    continue;
                }
                $cart['temp_number'] = $number;
                $free = $temp1['free'][0] ?? null;
                $region = $temp1['region'][0] ?? null;
                //undelivery 0不限制  1自定义 2仅支持添加的配送区域
                //不包邮 & 不自提
                if (
                    !$cart['product']['delivery_free'] &&
                    !$isTake &&
                    !$isCityTake &&
                    // 用户地址不存在 ｜｜ 仅配送选择的地区但没有配送地区也没有包邮地区
                    (!$address || ($temp1['undelivery'] == 2 && !$free && (!$region || !$region['city_id'])))
                ) {
                    $cart['undelivered'] = true;
                    $noDeliver = true;
                    continue;
                }
                $cart['undelivered'] = (!$isTake) && $temp1['undelivery'] == 1 && isset($temp1['undelives']);
                if ($cart['undelivered']) {
                    $noDeliver = true; continue;
                }
                $tempId = $cart['product']['temp_id'];
                if (!isset($postageRule[$tempId])) {
                    $postageRule[$tempId] = ['free' => null, 'region' => null, 'cart' => [], 'price' => 0];
                }

                $freeRule = $postageRule[$tempId]['free'];
                $regionRule = $postageRule[$tempId]['region'];

                $postageRule[$tempId]['cart'][] = $cart['cart_id'];
                $postageRule[$tempId]['price'] = bcadd($postageRule[$tempId]['price'], $cart['price'], 2);

                if ($temp1['appoint'] && $free) {
                    if (!isset($freeRule)) {
                        $freeRule = $free;
                        $freeRule['cart_price'] = 0;
                        $freeRule['cart_number'] = 0;
                    }
                    $freeRule['cart_number'] = bcadd($freeRule['cart_number'], $number, 2);
                    $freeRule['cart_price'] = bcadd($freeRule['cart_price'], $price, 2);
                }

                if ($region) {
                    if (!isset($regionRule)) {
                        $regionRule = $region;
                        $regionRule['cart_price'] = 0;
                        $regionRule['cart_number'] = 0;
                    }
                    $regionRule['cart_number'] = bcadd($regionRule['cart_number'], $number, 2);
                    $regionRule['cart_price'] = bcadd($regionRule['cart_price'], $price, 2);
                }
                $postageRule[$tempId]['free'] = $freeRule;
                $postageRule[$tempId]['region'] = $regionRule;
            }
            unset($cart);

            // 不是自提则计算运费
            if (!$isTake && !$isCityTake) {
                //计算运费
                foreach ($postageRule as $item) {
                    $freeRule = $item['free'];
                    if ($freeRule && $freeRule['cart_number'] >= $freeRule['number'] && $freeRule['cart_price'] >= $freeRule['price'])
                        continue;
                    if (!$item['region']) continue;
                    $regionRule = $item['region'];
                    $postage = $regionRule['first_price'];
                    if ($regionRule['first'] > 0 && $regionRule['cart_number'] > $regionRule['first']) {
                        $num = ceil(bcdiv(bcsub($regionRule['cart_number'], $regionRule['first'], 2), $regionRule['continue'], 2));
                        $postage = bcadd($postage, bcmul($num, $regionRule['continue_price'], 2), 2);
                    }
                    $postage_price = bcadd($postage_price, $postage, 2);
                    $cartNum = count($item['cart']);
                    //计算每个商品的运费比例
                    foreach ($merchantCart['list'] as &$cart) {
                        if (in_array($cart['cart_id'], $item['cart'])) {
                            if (--$cartNum) {
                                $cart['postage_price'] = bcmul($postage, bcdiv($cart['temp_number'], $regionRule['cart_number'], 3), 2);
                                $postage = bcsub($postage, $cart['postage_price'], 2);
                            } else {
                                $cart['postage_price'] = $postage;
                            }
                        }
                    }
                    unset($cart);
                }
                unset($item);
            }

            // D-783/787 平台阶梯 + 卖家自定义：按商户发货单计，未满免邮件数按每件运费收，满件数免
            if (!$isTake && !$isCityTake && !$order_model && !$isServiceCardOrder) {
                $plan = $freightPlans[(int)$merchantCart['mer_id']] ?? null;
                $freeMin = $plan ? max(2, (int)$plan['free_min_qty']) : (int)$freightDefaults['free_min_qty'];
                $firstPrice = $plan ? max(0, (float)$plan['first_price']) : (float)$freightDefaults['first_price'];
                $postage_price = 0;
                foreach ($merchantCart['list'] as &$cartItem) {
                    $cartItem['postage_price'] = 0;
                }
                unset($cartItem);
                // 每食达 1.0.269 v2：拿样商品不计件数、不计运费；普通商品按原规则（1 件 ¥3.5 / 满 2 件免）
                if ((int)$merNormalNum > 0 && (int)$merNormalNum < $freeMin) {
                    foreach ($merchantCart['list'] as &$cartItem) {
                        if (!empty($cartItem['is_sample'])) continue;
                        $fee = bcmul((string)$firstPrice, (string)(int)$cartItem['cart_num'], 2);
                        if ((float)$fee > 0) {
                            $cartItem['postage_price'] = $fee;
                            $postage_price = bcadd($postage_price, $fee, 2);
                        }
                    }
                    unset($cartItem);
                }
            }
            $coupon_price = 0;
            $use_coupon_product = [];
            $use_store_coupon = 0;
            $useCouponFlag = isset($useCoupon[$merchantCart['mer_id']]);
            $merCouponIds = (array)($useCoupon[$merchantCart['mer_id']] ?? []);
            $merCouponIds = array_reverse($merCouponIds);
            $sortIds = $merCouponIds;
            unset($defaultSort);
            $defaultSort = [];
            if (count($merCouponIds)) {
                foreach ($merchantCart['coupon'] as &$item) {
                    $defaultSort[] = &$item;
                    if (!in_array($item['coupon_user_id'], $sortIds, true)) {
                        $sortIds[] = $item['coupon_user_id'];
                    }
                }
                unset($item);
                usort($merchantCart['coupon'], function ($a, $b) use ($sortIds) {
                    return array_search($a['coupon_user_id'], $sortIds) > array_search($b['coupon_user_id'], $sortIds) ? 1 : -1;
                });
            }

            //过滤不可用店铺优惠券
            foreach ($merchantCart['coupon'] as &$coupon) {
                if (!$coupon['coupon']['type']) continue;
                $coupon['disabled'] = false;
                $coupon['checked'] = false;
                if (count(array_intersect(array_column($coupon['product'], 'product_id'), array_keys($product_price))) == 0) {
                    $coupon['disabled'] = true;
                    continue;
                }
                if ($svip_coupon_merge != '1' && $use_svip) {
                    $coupon['disabled'] = true;
                    continue;
                }
                $flag = false;
                foreach ($coupon['product'] as $_product) {
                    if (isset($product_price[$_product['product_id']]) && $product_price[$_product['product_id']] >= $coupon['use_min_price']) {
                        $flag = true;
                        break;
                    }
                }
                if (!$flag) {
                    $coupon['disabled'] = true;
                }
            }
            unset($coupon);
            //计算商品券金额
            foreach ($merchantCart['coupon'] as &$coupon) {
                if (!$coupon['coupon']['type']) continue;
                if ($coupon['disabled']) continue;

                foreach ($coupon['product'] as $_product) {
                    if (isset($product_price[$_product['product_id']]) && $product_price[$_product['product_id']] >= $coupon['use_min_price']) {
                        if ($useCouponFlag) {
                            if (!in_array($coupon['coupon_user_id'], $merCouponIds) || isset($use_coupon_product[$_product['product_id']])) {
                                continue;
                            }
                        } else if (isset($use_coupon_product[$_product['product_id']])) {
                            continue;
                        }
                        $coupon_price = bcadd($coupon_price, $coupon['coupon_price'], 2);
                        $use_coupon_product[$_product['product_id']] = $coupon;
                        $coupon['checked'] = true;
                        break;
                    }
                }
                unset($_product);
            }
            unset($coupon);
            $pay_price = max(bcsub($valid_total_price, $coupon_price, 2), 0);
            $_pay_price = $pay_price;
            //计算店铺券
            foreach ($merchantCart['coupon'] as &$coupon) {
                if ($coupon['coupon']['type']) continue;
                $coupon['checked'] = false;
                $coupon['disabled'] = $pay_price <= 0;
                if ($use_store_coupon || $pay_price <= 0) continue;
                if ($svip_coupon_merge != '1' && $use_svip) {
                    $coupon['disabled'] = true;
                    continue;
                }
                //店铺券
                if ($valid_total_price >= $coupon['use_min_price']) {
                    if ($useCouponFlag) {
                        if (!in_array($coupon['coupon_user_id'], $merCouponIds)) {
                            continue;
                        }
                    }
                    $use_store_coupon = $coupon;
                    $coupon_price = bcadd($coupon_price, $coupon['coupon_price'], 2);
                    $_pay_price = bcsub($_pay_price, $coupon['coupon_price'], 2);
                    $coupon['checked'] = true;
                } else {
                    $coupon['disabled'] = true;
                }
            }
            unset($coupon);
            if ($isCityTake && $merCityTakes && $address && $deliveryStatus) {
                [$city_take_postage, $city_delivery_type, $delivery_settlement_fee, $delivery_service_fee, $deliverySettings] = $this->getDeliveryFee(
                    $total_price,
                    $merchantCart,
                    $address,
                    $cityTakes[$merchantCart['mer_id']]['time'] ?? null,
                    $cityTakes[$merchantCart['mer_id']]['date'] ?? null
                );
                // 配送提示使用实际配送来源的配置，避免平台配送沿用商户提示。
                if (isset($merchant_take_info[$merchantCart['mer_id']])) {
                    if ((int)($deliverySettings['delivery_time_type'] ?? 0) === 1) {
                        unset($merchant_take_info[$merchantCart['mer_id']]['remarks']);
                    } else {
                        $merchant_take_info[$merchantCart['mer_id']]['remarks'] = (string)($deliverySettings['delivery_prompt'] ?? '');
                    }
                }
                if ((int)$city_delivery_type === DeliveryStation::TYPE_PLATFORM) {
                    $delivery_grab_status = (int)systemConfig('platform_delivery_grab_status') === 1 ? 1 : 0;
                } else if ((int)$city_delivery_type === 0) {
                    $delivery_grab_status = (int)merchantConfig($merchantCart['mer_id'], 'mer_delivery_order_status') === 1 ? 1 : 0;
                }
            }

            $productCouponRate = [];
            $storeCouponRate = null;
            $useCouponIds = [];
            //计算优惠占比
            foreach ($use_coupon_product as $productId => $coupon) {
                $productCouponRate[$productId] = [
                    'rate' => $product_price[$productId] > 0 ? bcdiv($coupon['coupon_price'], $product_price[$productId], 4) : 1,
                    'coupon_price' => $coupon['coupon_price'],
                    'price' => $product_price[$productId]
                ];
                $useCouponIds[] = $coupon['coupon_user_id'];
            }
            if ($use_store_coupon) {
                $storeCouponRate = [
                    'rate' => $pay_price > 0 ? bcdiv($use_store_coupon['coupon_price'], $pay_price, 4) : 1,
                    'coupon_price' => $use_store_coupon['coupon_price'],
                    'price' => $coupon_price
                ];
                $useCouponIds[] = $use_store_coupon['coupon_user_id'];
            }

            //计算单个商品实际支付金额
            foreach ($merchantCart['list'] as $_k => &$cart) {
                $cartTotalPrice = bcmul($this->cartByPrice($cart), $cart['cart_num'], 2);
                $_cartTotalPrice = $cartTotalPrice;
                if (!$cart['product_type'] && $cartTotalPrice > 0) {
                    if (isset($productCouponRate[$cart['product_id']])) {
                        //计算每个商品优惠金额(商品券)
                        if ($productCouponRate[$cart['product_id']]['rate'] >= 1) {
                            $cartTotalPrice = 0;
                        } else {
                            array_pop($product_cart);
                            if (!count($product_cart)) {
                                $cartTotalPrice = bcsub($cartTotalPrice, $productCouponRate[$cart['product_id']]['coupon_price'], 2);
                                $productCouponRate[$cart['product_id']]['coupon_price'] = 0;
                            } else {
                                $couponPrice = bcmul($cartTotalPrice, $productCouponRate[$cart['product_id']]['rate'], 2);
                                $cartTotalPrice = bcsub($cartTotalPrice, $couponPrice, 2);
                                $productCouponRate[$cart['product_id']]['coupon_price'] = bcsub($productCouponRate[$cart['product_id']]['coupon_price'], $couponPrice, 2);
                            }
                        }
                    }
                    //(店铺券)
                    if ($storeCouponRate && $cartTotalPrice > 0) {
                        if ($storeCouponRate['rate'] >= 1) {
                            $cartTotalPrice = 0;
                        } else {
                            if (count($merchantCart['list']) == $_k + 1) {
                                $cartTotalPrice = bcsub($cartTotalPrice, $storeCouponRate['coupon_price'], 2);
                            } else {
                                $couponPrice = bcmul($cartTotalPrice, $storeCouponRate['rate'], 2);
                                $cartTotalPrice = bcsub($cartTotalPrice, $couponPrice, 2);
                                $storeCouponRate['coupon_price'] = bcsub($storeCouponRate['coupon_price'], $couponPrice, 2);
                            }
                        }
                    }
                }

                //单个商品实际支付金额
                $cart['coupon_price'] = bcsub($_cartTotalPrice, $cartTotalPrice, 2);
                $cart['true_price'] = $cartTotalPrice;
            }
            unset($cart, $_k);
            $total_true_price = bcadd($_pay_price, $total_true_price, 2);
            if (count($merchantCartList) > 1 || count($merchantCart['list']) > 1) {
                $orderDeliveryStatus = $orderDeliveryStatus && $deliveryStatus;
            }
            $merchantCart['order'] = [
                'true_price' => $_pay_price,
                'city_take_postage' => $city_take_postage,
                'delivery_settlement_fee' => $delivery_settlement_fee,
                'delivery_service_fee' => $delivery_service_fee,
                'city_delivery_type' => $city_delivery_type,
                'delivery_grab_status' => $delivery_grab_status,
                'platform_coupon_price' => 0,
                'valid_total_price' => $valid_total_price,
                'total_price' => $total_price,
                'final_price' => $final_price,
                'down_price' => $down_price,
                'coupon_price' => $coupon_price,
                'svip_coupon_merge' => $svip_coupon_merge,
                'postage_price' => $postage_price,
                'isTake' => $isTake,
                'total_num' => $total_num,
                'enabledCoupon' => $enabledCoupon,
                'useCouponIds' => $useCouponIds,
                'allow_take' => $merTake,
                'allow_delivery' => $merDelivery,
                'allow_city_take' => $merCityTakes,
                'isCityTake' => $isCityTake,
                'delivery_status' => $deliveryStatus,
                'svip_discount' => $total_svip_discount,
                'merchant_member_discount_price' => $total_merchant_member_discount,
                'use_svip' => $use_svip,
                'order_refund_switch' => $order_refund_switch,
                'take_id' => $merchantTakeId,
                'city_take' => $merchant_take_info,
                'default_delivery' => $order_model == 4
                    ? ''
                    : ($isTake
                        ? self::DEFAULT_DELIVERY[1]
                        : ($isCityTake
                            ? self::DEFAULT_DELIVERY[2]
                            : self::DEFAULT_DELIVERY[array_search(true, [$merDelivery, $merTake, $merCityTakes], true)])),
            ];
            if ($isServiceCardOrder) {
                $serviceCardInfo = $this->serviceCardMerchantInfo($merchantCart, $isTake);
                $merchantCart = array_merge($merchantCart, $serviceCardInfo);
                $merchantCart['order'] = array_merge($merchantCart['order'], $serviceCardInfo);
            }
            $endPostage = $isCityTake ? $city_take_postage : $postage_price;
            $order_total_postage = bcadd($order_total_postage, $endPostage, 2);
            $order_svip_discount = bcadd($total_svip_discount, $order_svip_discount, 2);
            $order_merchant_member_discount = bcadd(
                $total_merchant_member_discount,
                $order_merchant_member_discount,
                2
            );
            if (count($defaultSort)) {
                $merchantCart['coupon'] = &$defaultSort;
            }
        }

        unset($merchantCart);
//--------------- 到这里是 循环商户的 -----------------
        $usePlatformCouponId = $useCoupon[0] ?? 0;
        $usePlatformCouponId = is_array($usePlatformCouponId) ? array_pop($usePlatformCouponId) : $usePlatformCouponId;
        $usePlatformCouponFlag = isset($useCoupon[0]);

        foreach ($merchantCartList as &$merchantCart) {
            if (!$merchantCart['order']['use_svip'])
                continue;
            $totalMergePrice = 0;
            foreach ($merchantCart['list'] as &$cart) {
                if (!$cart['svip_coupon_merge']) {
                    $totalMergePrice = bcadd($totalMergePrice, $cart['true_price'], 2);
                    $cart['allow_price'] = $cart['true_price'];
                }
            }
            unset($cart);
            if ($totalMergePrice > 0) {
                $total_true_price = bcadd($total_true_price, $totalMergePrice, 2);
                $merchantCart['order']['valid_total_price'] = bcadd($merchantCart['order']['valid_total_price'], $totalMergePrice, 2);
                $merchantCart['order']['true_price'] = $merchantCart['order']['valid_total_price'];
            }
        }
        unset($merchantCart);

        // ===== 多件优惠（阶梯价）vs 平台券「取最优不叠加」：先按订单汇总两方案金额 =====
        // 仅普通商品订单适用；预售/活动/会员价/商户券场景 enabled=false，保持既有逻辑不动。
        // 开关 msd_coupon_stack_opt：1/缺省=启用「券与多件优惠取最优不叠加」；0=回退旧叠加逻辑（不改代码即可回滚）
        $multiBuyEligible = (!$order_type && !$order_model) && $this->couponStackOptEnabled();
        $multiBuyTotals = $multiBuyEligible ? $this->multiBuyTotals($merchantCartList) : null;
        $multiBuyEnabled = $multiBuyEligible && !empty($multiBuyTotals['enabled']);
        $multiBuyMargin = null;

        //计算平台券优惠金额
//        if ($total_true_price > 0) {
        $StoreCouponUser = app()->make(StoreCouponUserRepository::class);
        $platformCoupon = $StoreCouponUser->validUserPlatformCoupon($uid);
        if ($enabledPlatformCoupon && count($platformCoupon)) {
            $catePriceLst = [];
            $storePriceLst = [];
            $_cartNum = 0;
            // 券门槛判定基数（方案 B 口径）：方案 B 按原价成交 → 门槛按原价合计判定；
            // 规则未生效（多件优惠不可用/非普通订单）时沿用原有阶梯价口径（$total_true_price）。
            $couponGateTotal = $multiBuyEnabled ? (string)$multiBuyTotals['base_total'] : $total_true_price;

            foreach ($merchantCartList as &$merchantCart) {
                if ($merchantCart['order']['true_price'] <= 0) continue;
                $merBaseAmount = '0.00';
                foreach ($merchantCart['list'] as &$cart) {
                    $_cartNum++;
                    $cartAmount = (string)$cart['true_price'];
                    if ($multiBuyEnabled) {
                        $tierUnit = (float)($cart['productAttr']['price'] ?? 0);
                        $baseUnit = (float)($cart['productAttr']['base_unit_price'] ?? 0);
                        if ($baseUnit <= 0) $baseUnit = $tierUnit;
                        $cartAmount = bcmul((string)$baseUnit, (string)max(1, (int)($cart['cart_num'] ?? 1)), 2);
                    }
                    if ($cart['product']['cate_id']) {
                        if (!isset($catePriceLst[$cart['product']['cate_id']])) {
                            $catePriceLst[$cart['product']['cate_id']] = ['price' => 0, 'cart' => []];
                        }
                        $catePriceLst[$cart['product']['cate_id']]['price'] = bcadd($catePriceLst[$cart['product']['cate_id']]['price'], $cartAmount, 2);
                        $catePriceLst[$cart['product']['cate_id']]['cart'][] = &$cart;
                    }
                    $merBaseAmount = bcadd($merBaseAmount, $cartAmount, 2);
                }
                unset($cart);
                $storePriceLst[$merchantCart['mer_id']] = [
                    'price' => $merBaseAmount,
                    'num' => count($merchantCart['list'])
                ];
            }
            unset($merchantCart);
            $flag = false;
            $platformCouponRate = null;

            foreach ($platformCoupon as &$coupon) {
                $coupon['checked'] = false;
                $coupon['compare_note'] = '';
                $coupon['effective_amount'] = '';
                //通用券
                if ($coupon['coupon']['type'] === StoreCouponRepository::TYPE_PLATFORM_ALL) {
                    $coupon['disabled'] = $couponGateTotal <= 0 || $coupon['use_min_price'] > $couponGateTotal;
                    if (!$platformCouponRate && !$coupon['disabled'] && !$flag && ((!$usePlatformCouponId && !$usePlatformCouponFlag) || $usePlatformCouponId == $coupon['coupon_user_id'])) {
                        $platformCouponRate = [
                            'id' => $coupon['coupon_user_id'],
                            'type' => $coupon['coupon']['type'],
                            'price' => $couponGateTotal,
                            'coupon_price' => $coupon['coupon_price'],
                            'use_count' => $_cartNum,
                            'check' => function ($cart) {
                                return true;
                            }
                        ];
                        $coupon['checked'] = true;
                        $flag = true;
                    }
                    //品类券
                } else if ($coupon['coupon']['type'] === StoreCouponRepository::TYPE_PLATFORM_CATE) {
                    $_price = 0;
                    $_use_count = 0;
                    $cateIds = $coupon['product']->column('product_id');
                    $allCateIds = array_unique(array_merge(app()->make(StoreCategoryRepository::class)->allChildren($cateIds), $cateIds));
                    $flag2 = true;
                    foreach ($allCateIds as $cateId) {
                        if (isset($catePriceLst[$cateId])) {
                            $_price = bcadd($catePriceLst[$cateId]['price'], $_price, 2);
                            $_use_count += count($catePriceLst[$cateId]['cart']);
                            $flag2 = false;
                        }
                    }
                    $coupon['disabled'] = $flag2 || $coupon['use_min_price'] > $_price;
                    //品类券可用
                    if (!$platformCouponRate && !$coupon['disabled'] && !$flag && !$flag2 && ((!$usePlatformCouponId && !$usePlatformCouponFlag) || $usePlatformCouponId == $coupon['coupon_user_id'])) {
                        $platformCouponRate = [
                            'id' => $coupon['coupon_user_id'],
                            'type' => $coupon['coupon']['type'],
                            'price' => $_price,
                            'use_cate' => $allCateIds,
                            'coupon_price' => $coupon['coupon_price'],
                            'use_count' => $_use_count,
                            'check' => function ($cart) use ($allCateIds) {
                                return in_array($cart['product']['cate_id'], $allCateIds);
                            }
                        ];
                        $coupon['checked'] = true;
                        $flag = true;
                    }
                    //跨店券
                } else if ($coupon['coupon']['type'] === StoreCouponRepository::TYPE_PLATFORM_STORE) {
                    $_price = 0;
                    $_use_count = 0;
                    $flag2 = true;
                    foreach ($coupon['product'] as $item) {
                        $merId = $item['product_id'];
                        if (isset($storePriceLst[$merId])) {
                            $_price = bcadd($storePriceLst[$merId]['price'], $_price, 2);
                            $_use_count += $storePriceLst[$merId]['num'];
                            $flag2 = false;
                        }
                    }
                    $coupon['disabled'] = $flag2 || $coupon['use_min_price'] > $_price;
                    //店铺券可用
                    if (!$platformCouponRate && !$coupon['disabled'] && !$flag && !$flag2 && ((!$usePlatformCouponId && !$usePlatformCouponFlag) || $usePlatformCouponId == $coupon['coupon_user_id'])) {
                        $_merIds = $coupon['product']->column('product_id');
                        $platformCouponRate = [
                            'id' => $coupon['coupon_user_id'],
                            'type' => $coupon['coupon']['type'],
                            'price' => $_price,
                            'use_store' => $_merIds,
                            'coupon_price' => $coupon['coupon_price'],
                            'use_count' => $_use_count,
                            'check' => function ($cart) use ($_merIds) {
                                return in_array($cart['mer_id'], $_merIds);
                            }
                        ];
                        $coupon['checked'] = true;
                        $flag = true;
                    }
                }
            }
            unset($coupon);
        }
//        }

        // 每食达 D-535：平台满减（仅普通商品；门槛=商品实付不含运费；与平台券互斥取最优）
        $promotion = null;
        $promotionApplied = false;
        $promotionItems = [];
        $promotionBase = '0.00';
        if (!$order_type && !$order_model) {
            $promotionItems = $this->promotionEligibleItems($merchantCartList);
            foreach ($promotionItems as $promotionItem) {
                $promotionBase = bcadd($promotionBase, $promotionItem['amount'], 2);
            }
        }
        $promotionQuote = null;
        if (bccomp($promotionBase, '0', 2) > 0) {
            $promotionQuote = app()->make(MeishidaPromotionRepository::class)->quote((float)$promotionBase);
        }
        // ===== 多件优惠（阶梯价）vs 平台券：取最优不叠加（方案 A / 方案 B） =====
        // 方案 A：按阶梯价成交、不用券；方案 B：按原价（qty=1 档）成交、用平台券。
        // 比较口径：多件优惠省下金额 = 原价合计 − 阶梯价合计；券可抵金额 = min(券面, floor(0.5×毛利池), 原价合计)。
        // 券门槛按方案 B 原价判定（已在选券时生效）。取对买家更优者；金额相等时取方案 A（保留优惠券，
        // 与 D-535「满减 vs 券 金额相等保留券」口径一致）。
        $multiBuyWinner = 'none';
        $multiBuyNote = '';
        $couponCandidateId = 0;
        $couponCandidateFace = 0.0;
        $couponCappedAmount = 0.0;
        $couponWasCapped = false;
        $couponCapUsable = true;
        if ($multiBuyEnabled) {
            // 毛利保护估算：G_est = 原价合计 − SKU 成本 − 成本模块（口径对齐分润引擎 G）
            $multiBuyMargin = $this->multiBuyMargin($merchantCartList, (string)$multiBuyTotals['base_total']);
        }
        if (isset($platformCouponRate)) {
            $couponCandidateId = (int)$platformCouponRate['id'];
            $couponCandidateFace = (float)$platformCouponRate['coupon_price'];
            if ($multiBuyEnabled) {
                $cap = (float)$multiBuyMargin['cap'];
                $capped = min($couponCandidateFace, $cap, (float)$multiBuyTotals['base_total']);
                if ($capped < 1.00) {
                    // 毛利保护：上限不足 ¥1（含 G_est≤0）→ 本单不可用券，避免「券面 5 元只抵 0.05 元」的观感
                    $couponCapUsable = false;
                    $platformCouponRate = null;
                    foreach ($platformCoupon as &$platformCouponItem) {
                        $platformCouponItem['checked'] = false;
                        $platformCouponItem['disabled'] = true;
                        $platformCouponItem['compare_note'] = '本单暂不可用券';
                        $platformCouponItem['effective_amount'] = '0.00';
                    }
                    unset($platformCouponItem);
                } else {
                    $couponCappedAmount = round($capped, 2);
                    $couponWasCapped = bccomp(
                        number_format($couponCappedAmount, 2, '.', ''),
                        number_format($couponCandidateFace, 2, '.', ''),
                        2
                    ) < 0;
                    $platformCouponRate['coupon_price'] = number_format($couponCappedAmount, 2, '.', '');
                    $capNote = $couponWasCapped
                        ? '按本单优惠上限抵 ¥' . number_format($couponCappedAmount, 2, '.', '')
                            . '（券面 ¥' . number_format($couponCandidateFace, 2, '.', '') . '）'
                        : '';
                    foreach ($platformCoupon as &$platformCouponItem) {
                        if ((int)$platformCouponItem['coupon_user_id'] === $couponCandidateId) {
                            $platformCouponItem['effective_amount'] = number_format($couponCappedAmount, 2, '.', '');
                            $platformCouponItem['compare_note'] = $capNote;
                        }
                    }
                    unset($platformCouponItem);
                }
            }
        }
        $platformCouponFace = 0;
        if (isset($platformCouponRate)) {
            $platformCouponFace = $multiBuyEnabled
                ? $couponCappedAmount
                : min((float)$platformCouponRate['coupon_price'], (float)$promotionBase);
        }
        if ($promotionQuote) {
            $promotion = [
                'applied' => false,
                'promotion_id' => (int)$promotionQuote['promotion_id'],
                'discount_id' => (int)$promotionQuote['discount_id'],
                'name' => (string)$promotionQuote['name'],
                'threshold' => (string)$promotionQuote['threshold'],
                'amount' => (string)$promotionQuote['amount'],
                'discount_amount' => (string)$promotionQuote['discount_amount'],
                'coupon_price' => number_format($platformCouponFace, 2, '.', ''),
                'coupon_applied' => false,
                'items' => $promotionItems,
                'allocation' => [],
                'compare_text' => '',
            ];
            // 金额大者生效；金额相等时满减生效（平台券保留给用户下次使用）
            if (bccomp($promotionQuote['discount_amount'], (string)$platformCouponFace, 2) >= 0) {
                $allocation = app()->make(MeishidaPromotionRepository::class)
                    ->allocate((float)$promotionQuote['discount_amount'], $promotionItems);
                if ($allocation) {
                    $promotionApplied = true;
                    $promotion['applied'] = true;
                    $promotion['allocation'] = $allocation;
                    // 互斥：放弃平台券，券不核销
                    $platformCouponRate = null;
                    foreach ($platformCoupon as &$platformCouponItem) {
                        $platformCouponItem['checked'] = false;
                        $platformCouponItem['disabled'] = true;
                        if (empty($platformCouponItem['compare_note'])) {
                            $platformCouponItem['compare_note'] = '满减活动已生效，本单不用券';
                            $platformCouponItem['effective_amount'] = '0.00';
                        }
                    }
                    unset($platformCouponItem);
                    foreach ($merchantCartList as &$merchantCart) {
                        $merchantPromotion = '0.00';
                        foreach ($merchantCart['list'] as &$cart) {
                            $cartPromotion = $allocation[(int)$cart['cart_id']] ?? '0.00';
                            $cart['promotion_price'] = $cartPromotion;
                            $merchantPromotion = bcadd($merchantPromotion, $cartPromotion, 2);
                        }
                        unset($cart);
                        $merchantCart['order']['true_price'] = bcsub($merchantCart['order']['true_price'], $merchantPromotion, 2);
                        $merchantCart['order']['promotion_price'] = $merchantPromotion;
                    }
                    unset($merchantCart);
                }
            }
        }

        // 方案 A/B 取最优（仅规则生效且满减未生效时）：券更优 → 商品切回原价用券；否则阶梯价生效、券不核销
        if ($multiBuyEnabled && !$promotionApplied) {
            $tierDiscCents = (int)round((float)$multiBuyTotals['tier_discount'] * 100);
            $candCents = isset($platformCouponRate) ? (int)round($couponCappedAmount * 100) : 0;
            if (isset($platformCouponRate) && $candCents > $tierDiscCents) {
                // 方案 B：券更优 → 全单普通商品切回原价 + 用券
                $this->applyMultiBuyCouponPlan($merchantCartList);
                $multiBuyWinner = 'coupon';
                $multiBuyNote = $couponWasCapped
                    ? '已用优惠券抵 ¥' . number_format($couponCappedAmount, 2, '.', '')
                        . '（券面 ¥' . number_format($couponCandidateFace, 2, '.', '') . '，按本单优惠上限）；与多件优惠不叠加'
                    : '已用优惠券抵 ¥' . number_format($couponCappedAmount, 2, '.', '')
                        . '（与多件优惠取最优，不叠加）';
                if ($tierDiscCents > 0) {
                    $multiBuyNote .= '；若用多件优惠可省 ¥' . number_format((float)$multiBuyTotals['tier_discount'], 2, '.', '');
                }
                foreach ($platformCoupon as &$platformCouponItem) {
                    if ((int)$platformCouponItem['coupon_user_id'] === $couponCandidateId) {
                        $platformCouponItem['compare_note'] = '本单已用此券（与多件优惠取最优，不叠加）'
                            . ($couponWasCapped ? '；按上限抵 ¥' . number_format($couponCappedAmount, 2, '.', '') : '');
                        $platformCouponItem['effective_amount'] = number_format($couponCappedAmount, 2, '.', '');
                    }
                }
                unset($platformCouponItem);
            } else {
                // 方案 A：多件优惠更优（或金额相等保留券）/ 无可用券 → 阶梯价生效、券不核销
                $multiBuyWinner = $tierDiscCents > 0 ? 'tier' : 'none';
                if (isset($platformCouponRate)) {
                    if ($candCents === $tierDiscCents) {
                        $multiBuyNote = '多件优惠已省 ¥' . number_format((float)$multiBuyTotals['tier_discount'], 2, '.', '')
                            . '（券抵扣金额相同，本单保留优惠券下次使用）';
                    } else {
                        $multiBuyNote = '多件优惠已省 ¥' . number_format((float)$multiBuyTotals['tier_discount'], 2, '.', '')
                            . '（比用券省 ¥' . number_format(((float)$multiBuyTotals['tier_discount'] - $couponCappedAmount), 2, '.', '')
                            . '，与券取最优，本单不使用优惠券）';
                    }
                    $platformCouponRate = null;
                    foreach ($platformCoupon as &$platformCouponItem) {
                        $platformCouponItem['checked'] = false;
                        $platformCouponItem['disabled'] = true;
                        $platformCouponItem['compare_note'] = '多件优惠更优，本单不用券';
                        $platformCouponItem['effective_amount'] = '0.00';
                    }
                    unset($platformCouponItem);
                } elseif ($tierDiscCents > 0) {
                    $multiBuyNote = '多件优惠已省 ¥' . number_format((float)$multiBuyTotals['tier_discount'], 2, '.', '');
                } elseif (!$couponCapUsable) {
                    $multiBuyNote = '本单暂不可用券';
                }
            }
        } elseif ($promotionApplied && $multiBuyEnabled) {
            $multiBuyWinner = 'promotion';
            $multiBuyNote = '满减活动已生效，本单不用券';
            if ((float)$multiBuyTotals['tier_discount'] > 0) {
                $multiBuyNote .= '；多件优惠已省 ¥' . number_format((float)$multiBuyTotals['tier_discount'], 2, '.', '');
            }
        }
        if ($multiBuyEnabled && $multiBuyWinner === 'coupon') {
            $total_true_price = (string)$multiBuyTotals['base_total'];
        }

        $usePlatformCouponId = 0;
        $total_platform_coupon_price = 0;
        //计算平台优惠券
        if (isset($platformCouponRate)) {
            $_coupon_price = $platformCouponRate['coupon_price'];
            foreach ($merchantCartList as &$merchantCart) {
                $_ids = array_column($merchantCart['list'], 'cart_id');
                usort($merchantCart['list'], function ($a, $b) {
                    return $a['true_price'] > $b['true_price'] ? 1 : -1;
                });
                $_price = 0;
                foreach ($merchantCart['list'] as &$cart) {
                    if ($cart['true_price'] <= 0 || !$platformCouponRate['check']($cart)) continue;

                    if ($platformCouponRate['use_count'] === 1) {
                        $couponPrice = min($platformCouponRate['coupon_price'], $cart['true_price']);
                    } else {
                        $couponPrice = min(max(0.01, bcmul($_coupon_price, bcdiv($cart['true_price'], $platformCouponRate['price'], 6), 2)), $cart['true_price']);
                    }
                    $platformCouponRate['coupon_price'] = bcsub($platformCouponRate['coupon_price'], $couponPrice, 2);
                    $cart['true_price'] = bcsub($cart['true_price'], $couponPrice, 2);
                    $cart['platform_coupon_price'] = $couponPrice;
                    $platformCouponRate['use_count']--;
                    $_price = bcadd($couponPrice, $_price, 2);
                }
                unset($cart);
                $merchantCart['order']['platform_coupon_price'] = $_price;
                $merchantCart['order']['true_price'] = bcsub($merchantCart['order']['true_price'], $_price, 2);
                $total_platform_coupon_price = bcadd($total_platform_coupon_price, $_price, 2);
                usort($merchantCart['list'], function ($a, $b) use ($_ids) {
                    return array_search($a['cart_id'], $_ids) > array_search($b['cart_id'], $_ids) ? 1 : -1;
                });
            }
            $usePlatformCouponId = $platformCouponRate['id'];
            unset($merchantCart);
        }
        if ($promotion) {
            $promotion['coupon_applied'] = $usePlatformCouponId > 0;
            if ($promotionApplied) {
                $promotion['compare_text'] = '已享满减 ¥' . $promotion['discount_amount'] . '，平台券本次不可用';
            } elseif ($promotion['coupon_applied']) {
                $promotion['compare_text'] = '平台券 ¥' . $promotion['coupon_price'] . ' 优于满减 ¥' . $promotion['discount_amount'] . '，已用平台券';
            } elseif ($multiBuyEnabled && $multiBuyWinner === 'tier') {
                $promotion['compare_text'] = '多件优惠已省 ¥' . (string)$multiBuyTotals['tier_discount']
                    . '，优于满减 ¥' . $promotion['discount_amount'] . '，本单不使用优惠券';
            } else {
                $promotion['compare_text'] = '满减 ¥' . $promotion['discount_amount'] . ' 已生效';
            }
        }

        // 多件优惠/券 取最优结果（确认页展示与对账用）
        $multiBuy = null;
        if ($multiBuyEnabled) {
            $multiBuy = [
                'enabled' => true,
                'applied' => $multiBuyWinner !== 'coupon'
                    && bccomp((string)$multiBuyTotals['tier_discount'], '0', 2) > 0,
                'winner' => $multiBuyWinner,
                'base_total' => (string)$multiBuyTotals['base_total'],
                'tier_total' => (string)$multiBuyTotals['tier_total'],
                'discount_amount' => (string)$multiBuyTotals['tier_discount'],
                'coupon_face' => number_format($couponCandidateFace, 2, '.', ''),
                'coupon_discount' => $multiBuyWinner === 'coupon' ? (string)$total_platform_coupon_price : '0.00',
                'coupon_capped' => $couponWasCapped,
                'compare_text' => $multiBuyNote,
            ];
        }
        $couponGateAmount = $multiBuyEnabled ? (string)$multiBuyTotals['base_total'] : (string)$total_true_price;

        //积分配置
        $sysIntegralConfig = systemConfig(['integral_money', 'integral_status', 'integral_order_rate']);
        $merIntegralFlag = false;
        $order_total_integral = 0;
        $order_total_integral_price = 0;
        $order_total_give_integral = 0;
        $allow_no_address = true;

        foreach ($merchantCartList as &$merchantCart) {
            $allow_no_address = $allow_no_address && $merchantCart['order']['isTake'];
            $merIntegralConfig = $merchantCart['take'];
            $merIntegralConfig['mer_integral_rate'] = min(1, $merIntegralConfig['mer_integral_rate'] > 0 ? bcdiv($merIntegralConfig['mer_integral_rate'], 100, 4) : $merIntegralConfig['mer_integral_rate']);
            $total_integral = 0;
            $total_integral_price = 0;
            $merIntegralFlag = $merIntegralFlag || ((bool)$merIntegralConfig['mer_integral_status']);
            $integralFlag = $useIntegral && !$promotionApplied && $sysIntegralConfig['integral_status'] && $sysIntegralConfig['integral_money'] > 0 && $merIntegralConfig['mer_integral_status'];

            //计算积分抵扣
            foreach ($merchantCart['list'] as &$cart) {
                // 普通下单商品（包含次卡/年卡）均按相同规则参与积分抵扣
                if ($cart['product_type'] == 0 && $integralFlag && $userIntegral > 0 && $merchantCart['order']['true_price'] > 0) {
                    $integralRate = $cart['product']['integral_rate'];
                    if ($integralRate < 0) {
                        $integralRate = $merIntegralConfig['mer_integral_rate'];
                    } else if ($integralRate > 0) {
                        $integralRate = min(bcdiv($integralRate, 100, 4), 1);
                    }
                    if ($integralRate > 0) {
                        $productIntegralPrice = min(bcmul(bcmul($this->cartByPrice($cart), $cart['cart_num'], 2), $integralRate, 2), $cart['true_price']);
                        if ($productIntegralPrice > 0) {
                            $productIntegral = ceil(bcdiv($productIntegralPrice, $sysIntegralConfig['integral_money'], 3));
                            if ($productIntegral <= $userIntegral) {
                                $userIntegral = bcsub($userIntegral, $productIntegral, 0);
                                //使用多少积分抵扣了多少金额
                                $cart['integral'] = [
                                    'use' => $productIntegral,
                                    'price' => $productIntegralPrice
                                ];
                            } else {
                                $productIntegralPrice = bcmul($userIntegral, $sysIntegralConfig['integral_money'], 2);
                                //使用多少积分抵扣了多少金额
                                $cart['integral'] = [
                                    'use' => $userIntegral,
                                    'price' => $productIntegralPrice
                                ];
                                $userIntegral = 0;
                            }

                            $cart['true_price'] = bcsub($cart['true_price'], $cart['integral']['price'], 2);
                            $merchantCart['order']['true_price'] = bcsub($merchantCart['order']['true_price'], $cart['integral']['price'], 2);

                            $total_integral_price = bcadd($total_integral_price, $cart['integral']['price'], 2);
                            $total_integral = bcadd($total_integral, $cart['integral']['use'], 0);
                            continue;
                        }
                    }
                }
                $cart['integral'] = null;
            }
            unset($cart);
            $order_total_integral = bcadd($order_total_integral, $total_integral, 0);
            $order_total_integral_price = bcadd($order_total_integral_price, $total_integral_price, 2);

            $_pay_price = $merchantCart['order']['true_price'];
            $valid_total_price = $merchantCart['order']['valid_total_price'];
            $total_price = $merchantCart['order']['total_price'];
            $final_price = $merchantCart['order']['final_price'];
            $down_price = $merchantCart['order']['down_price'];
            $coupon_price = $merchantCart['order']['coupon_price'];
            $postage_price = $merchantCart['order']['postage_price'];
            $city_take_postage = $merchantCart['order']['city_take_postage'];
            //计算订单商品金额
            $org_price = bcadd(bcsub($total_price, $valid_total_price, 2), max($_pay_price, 0), 2);
            if ($presellType == 2) {
                $org_price = max(bcsub($org_price, $final_price, 2), $down_price);
            }

            //获取可优惠金额
            $coupon_price = min($coupon_price, bcsub($total_price, $down_price, 2));
            $order_coupon_price = bcadd($coupon_price, $order_coupon_price, 2);

            //计算订单金额
            if ($order_type != 2 || $presellType != 2) {
                $endPostage = $merchantCart['order']['isCityTake'] ? $city_take_postage : $postage_price;
                $pay_price = bcadd($endPostage, $org_price, 2);
            } else {
                $pay_price = $org_price;
            }

            $giveIntegralFlag = $sysIntegralConfig['integral_status'] && $sysIntegralConfig['integral_order_rate'] > 0;
            $total_give_integral = 0;
            // 计算赠送积分，次卡/年卡与普通商品保持一致
            if ($giveIntegralFlag && !$order_type && $pay_price > 0) {
                $total_give_integral = floor(bcmul($pay_price, $sysIntegralConfig['integral_order_rate'], 0));
                if ($total_give_integral > 0 && $svip_status && $svip_integral_rate > 0) {
                    $total_give_integral = bcmul($svip_integral_rate, $total_give_integral, 0);
                }
            }
            $order_total_give_integral = bcadd($total_give_integral, $order_total_give_integral, 0);

            foreach ($fn as $callback) {
                $callback();
            }

            $merchantCart['order']['order_type'] = $order_type;
            $merchantCart['order']['total_give_integral'] = $total_give_integral;
            $merchantCart['order']['total_integral_price'] = $total_integral_price;
            $merchantCart['order']['total_integral'] = $total_integral;
            $merchantCart['order']['org_price'] = $org_price;
            $merchantCart['order']['pay_price'] = $pay_price;
            $merchantCart['order']['coupon_price'] = $coupon_price;
            $order_price = bcadd($order_price, $pay_price, 2);

            $order_total_price = bcadd($order_total_price, $total_price, 2);
        }
        unset($merchantCart);

        if ($order_model) {
            $allow_no_address = false;
        }

        foreach ($merchantCartList as &$merchantCart) {
            foreach ($merchantCart['list'] as &$cart) {
                $cart['total_price'] = bcadd(
                    bcadd($cart['total_price'], $cart['svip_discount'], 2),
                    $cart['merchant_member_discount_price'],
                    2
                );
            }
            unset($cart);
            $merchantCart['order']['total_price'] = bcadd(
                bcadd($merchantCart['order']['total_price'], $merchantCart['order']['svip_discount'], 2),
                $merchantCart['order']['merchant_member_discount_price'],
                2
            );
            $order_total_price = bcadd(
                bcadd($order_total_price, $merchantCart['order']['svip_discount'], 2),
                $merchantCart['order']['merchant_member_discount_price'],
                2
            );
        }
        unset($merchantCart);

        $status = ($address || $order_model || $allow_no_address) ? ($noDeliver ? 'noDeliver' : 'finish') : 'noAddress';
        $order = $merchantCartList;
        $total_price = $order_total_price;

        $openIntegral = $merIntegralFlag && !$order_type && !$promotionApplied && $sysIntegralConfig['integral_status'] && $sysIntegralConfig['integral_money'] > 0;
        $total_coupon = bcadd(
            $order_merchant_member_discount,
            bcadd(
                $order_svip_discount,
                bcadd(bcadd($total_platform_coupon_price, $order_coupon_price, 2), $order_total_integral_price, 2),
                2
            ),
            2
        );

        // 每食达 1.0.269 v2：拿样订单确认页/提交所需信息（自提点=商户地址；仅拿样 take_required）
        $samplePayload = [];
        if ($isSampleOrder) {
            $firstGroup = $merchantCartList[0] ?? [];
            $firstOrder = $firstGroup['order'] ?? [];
            $sampleMerId = (int)($firstGroup['mer_id'] ?? 0);
            $pickupInfo = $this->selfPickupTakeInfo($firstGroup);
            $samplePayload = [
                'has' => true,
                'only' => !empty($sampleRules['only']),
                'mer_id' => $sampleMerId,
                'is_take' => !empty($firstOrder['isTake']),
                'take_required' => !empty($sampleRules['only']) && empty($firstOrder['isTake']),
                'allow_take' => true,
                'allow_delivery' => empty($sampleRules['only']),
                'pickup' => $pickupInfo[$sampleMerId] ?? [],
            ];
        }

        $data = compact(
                'order_type',
                'order_model',
                'order_extend',
                'mer_form_id',
                'mer_form_info',
                'order_total_postage',
                'order_price',
                'total_price',
                'platformCoupon',
                'enabledPlatformCoupon',
                'usePlatformCouponId',
                'order_total_integral',
                'order_total_integral_price',
                'order_total_give_integral',
                'order_svip_discount',
                'order_merchant_member_discount',
                'total_platform_coupon_price',
                'total_coupon',
                'order_coupon_price',
                'status',
                'address',
                'openIntegral',
                'useIntegral',
                'key',
                'order_refund_switch',
                'promotion',
                'order'
            ) + [
                'multi_buy' => $multiBuy,
                'coupon_gate_amount' => $couponGateAmount,
                'allow_address' => !$allow_no_address,
                'order_delivery_status' => $orderDeliveryStatus,
                'sample' => $samplePayload,
            ];
        if ($isServiceCardOrder) {
            $data = array_merge($data, $this->serviceCardOrderInfo($merchantCartList));
        }
        Cache::set('order_create_cache' . $uid . '_' . $key, $data, 600);
        return $data;
    }

    /**
     * P1-9 下单前价格复核：比对用户确认页看到的应付（expected_pay_price）与 check 缓存定格价
     * - check 缓存即 create 实际使用的价格快照（create 内 verifyPrices 会再比对档位表）；
     * - 开关 price_recheck.switch 关闭 → 直接放行（旧版小程序不传参同样不受影响）；
     * - 差异 > price_recheck.diff_threshold 且 enforce=1 → 返回明确差价供前端二次确认；
     *   enforce=0 时只记日志、不拦截（提示模式）。
     * @param int $uid 当前用户
     * @param string $key 下单 key（check 返回、create 必传）
     * @param mixed $expectedPayPrice 前端展示的应付金额
     * @return array
     */
    public function checkExpectedPayPrice(int $uid, string $key, $expectedPayPrice): array
    {
        $result = [
            'checked' => false,
            'changed' => false,
            'enforced' => false,
            'message' => '',
            'pay_price' => '',
            'expected_pay_price' => '',
            'diff_amount' => '',
            'threshold' => 0.01,
            'orders' => [],
        ];
        if ($uid <= 0 || $key === '') return $result;
        try {
            $cfg = app()->make(MeishidaCommissionConfigRepository::class);
            if (!$cfg->getBool('price_recheck.switch', false)) return $result;
            $threshold = max(0, $cfg->getFloat('price_recheck.diff_threshold', 0.01));
            $enforce = $cfg->getBool('price_recheck.enforce', true);
        } catch (\Throwable $e) {
            return $result;
        }
        $orderInfo = Cache::get('order_create_cache' . $uid . '_' . $key);
        if (!$orderInfo || !isset($orderInfo['order_price'])) return $result;

        $actual = round((float)$orderInfo['order_price'], 2);
        $expected = round((float)$expectedPayPrice, 2);
        $diff = round($actual - $expected, 2);
        $result['checked'] = true;
        $result['threshold'] = $threshold;
        $result['pay_price'] = number_format($actual, 2, '.', '');
        $result['expected_pay_price'] = number_format($expected, 2, '.', '');
        $result['diff_amount'] = number_format($diff, 2, '.', '');
        if (abs($diff) <= $threshold + 0.000001) return $result;

        $result['changed'] = true;
        foreach ((array)($orderInfo['order'] ?? []) as $merchantCart) {
            $result['orders'][] = [
                'mer_id' => (int)($merchantCart['mer_id'] ?? 0),
                'mer_name' => (string)($merchantCart['mer_name'] ?? ''),
                'pay_price' => number_format((float)($merchantCart['order']['pay_price'] ?? 0), 2, '.', ''),
            ];
        }
        $result['message'] = '订单金额已变动：¥' . $result['expected_pay_price']
            . ' → ¥' . $result['pay_price']
            . '，差额 ¥' . number_format(abs($diff), 2, '.', '')
            . '；请确认后重新提交';
        if (!$enforce) {
            Log::warning('[price-recheck] 应付变动未拦截(提示模式) uid=' . $uid
                . ' expected=' . $result['expected_pay_price']
                . ' actual=' . $result['pay_price']);
            return $result;
        }
        $result['enforced'] = true;
        return $result;
    }

    /**
     * 订单创建
     * @param $key
     * @param int $pay_type
     * @param $user
     * @param array $cartId
     * @param array $extend
     * @param array $mark
     * @param array $receipt_data
     * @param array|null $takes
     * @param array|null $useCoupon
     * @param bool $useIntegral
     * @param int|null $addressId
     * @param array $post
     * @param array $cityTakes 提交的同城配送数据（商户ID => take_id、station_type、date、week、time）
     * @return mixed
     * @throws \think\db\exception\DbException
     */
    public function v2CreateOrder($key, int $pay_type, $user, array $cartId, array $extend, array $mark, array
    $receipt_data, array $takes = null, array $useCoupon = null, bool $useIntegral = false, int $addressId = null, array $post = [], array $cityTakes = [])
    {

        $uid = $user->uid;
        $cache_key = 'order_create_cache' . $uid . '_' . $key;
        $orderInfo = Cache::get($cache_key);
        if (!$orderInfo) {
            throw new ValidateException('订单操作超时,请刷新页面');
        }

        if ($pay_type == 7 && count($orderInfo['order']) > 1) {
            throw new ValidateException('线下支付每次仅能购买一个店铺商品');
        }
        $order_model = $orderInfo['order_model'];
        $isServiceCardOrder = $order_model == ProductRepository::DEFINE_TYPE_SERVICE_CARD;
//        $order_extend = $orderInfo['order_extend'];
        if (!$orderInfo['order_delivery_status']) {
            throw new ValidateException('部分商品配送方式不一致,请单独下单');
        }

        if ($orderInfo['order_price'] > 1000000)throw new ValidateException('支付金额超出最大限制');
        $order_extend = [];
        // 验证商品表单是否必填
        if ($orderInfo['mer_form_id'] > 0) {
            $order_extend = $this->getFormInfo($orderInfo['mer_form_id'],$extend,$order_model);
        }
        if ($orderInfo['status'] == 'noDeliver') throw new ValidateException('部分商品不支持该区域');
        if ($orderInfo['status'] == 'noAddress') throw new ValidateException('请选择地址');
        if (!$order_model && $orderInfo['allow_address']) {
            if (!$orderInfo['address']) throw new ValidateException('请选择正确的收货地址');
            if (!$orderInfo['address']['province_id']) throw new ValidateException('请完善收货地址信息');
        }
        $orderType = $orderInfo['order_type'];
        if ($orderType && (count($orderInfo['order']) > 1 || ($orderType != 10 && count($orderInfo['order'][0]['list']) > 1))) {
            throw new ValidateException('活动商品请单独购买');
        }

        $merchantCartList = $orderInfo['order'];
        // 每食达 1.0.269 v2（免费拿样履约）：仅拿样必须自提；跨商户含拿样不可同单（check 已拦截，create 兜底）
        $sampleInfo = $orderInfo['sample'] ?? [];
        if (!empty($sampleInfo['has'])) {
            $allTake = true;
            foreach ($merchantCartList as $mc) {
                $allTake = $allTake && !empty($mc['order']['isTake']);
            }
            if (!empty($sampleInfo['only']) && !$allTake) {
                throw new ValidateException('免费拿样请选择「到店/仓库自提」，或与同一品牌的其他商品一起下单随单配送');
            }
            if (count($merchantCartList) > 1) {
                throw new ValidateException('拿样商品请与同一品牌的商品一起下单，或单独选择自提');
            }
        }
        // P1-4：确认订单 → 创建订单之间有缓存窗口，创建前按缓存内的商户状态再校验一次
        $this->assertMerchantOpen($merchantCartList);
        // 2026-12-23 取消多档位价：下单前按「该 SKU 售价」重算，封 check→create 缓存窗口的价格漂移
        if (!$orderInfo['order_model']) {
            app()->make(ProductTierPriceRepository::class)->verifySkuPrices($merchantCartList, $user);
        }
        $cartSpread = 0;
        $hasTake = false;
        $allSelfPickupTake = true;

        foreach ($merchantCartList as $merchantCart) {
            if ($merchantCart['order']['isTake'] && !$isServiceCardOrder) {
                $hasTake = true;
                $takeRow = $merchantCart['order']['city_take'][(int)$merchantCart['mer_id']] ?? null;
                if (!(is_array($takeRow) && !empty($takeRow['self_pickup']))) {
                    $allSelfPickupTake = false;
                }
            }
            if ($merchantCart['order']['isCityTake']) {
                $merId = (int)$merchantCart['mer_id'];
                $cachedTake = (array)($merchantCart['order']['city_take'][$merId] ?? []);
                $submittedTake = (array)($cityTakes[$merId] ?? []);
                // O-39：week 仅展示字段，不参与一致性/必填校验，避免前端未传 week 时卡死
                foreach (['take_id', 'station_type', 'date', 'time'] as $field) {
                    if ((string)($cachedTake[$field] ?? '') !== (string)($submittedTake[$field] ?? '')) {
                        throw new ValidateException('配送信息已变化，请刷新订单后重新提交');
                    }
                }

                $settingsMerId = (int)$merchantCart['order']['city_delivery_type'] === DeliveryStation::TYPE_PLATFORM ? 0 : $merId;
                $deliverySettings = app()->make(DeliveryConfigRepository::class)->getDeliveryConfig($settingsMerId);
                if (!$deliverySettings) {
                    throw new ValidateException('配送设置不存在，请刷新订单后重新提交');
                }
                if ((int)$deliverySettings['delivery_time_type'] === 1
                    && (empty($cachedTake['date']) || empty($cachedTake['time']))) {
                    throw new ValidateException('请选择配送时间');
                }
            }
            //检查发票状态
            if (isset($receipt_data[$merchantCart['mer_id']]) && !$merchantCart['openReceipt'])
                throw new ValidateException('该店铺不支持开发票');

            foreach ($merchantCart['list'] as $cart) {
                if ($isServiceCardOrder) {
                    $this->assertServiceCardCart($cart);
                }
                if (!$cartSpread && $cart['spread_id']) {
                    $cartSpread = $cart['spread_id'];
                }
            }
            if($merchantCart['order']['isCityTake'] && !$merchantCart['order']['delivery_status']) {
                throw new ValidateException("品牌：【{$merchantCart['mer_name']}】的订单，不在配送范围内，请检查");
            }
        }
        // 1.0.269 截单边界竞态（P2）：create 时权威重校验。
        // check 结果仅用于展示/预校验；若 check→create 之间跨过 08:00/13:00 截单点或最新同城配置发生变化，
        // 以 create 时刻的服务端时间 + 最新规则重判班次/截单窗口，不满足则拒绝（不产生已闭班次单）。
        // 仅平台同城（city_delivery_type=3）走平台截单口径；B3/商户自配送（type!=3）不在本校验范围。
        $this->assertCityDeliveryWindowAtCreate($merchantCartList);
        // 每食达 1.0.269 v2：商户地址自提（免费拿样/含拿样单）无需填写收货人；原提货点自提仍校验
        if ($hasTake && !$allSelfPickupTake) {
            app()->make(UserAddressValidate::class)->scene('take')->check($post);
        }

        if ($cartSpread) {
            app()->make(UserRepository::class)->bindSpread($user, $cartSpread);
        }
        $ex = systemConfig('extension_status');
        $spreadUser = null;
        $topUser = null;
        $get_extension_info = get_extension_info($user);
        $isSelfBuy = $get_extension_info['isSelfBuy'];
        if ($ex) {
            if ($isSelfBuy) {
                $spreadUser = $user;
                $topUser = $user->valid_spread;
            } else {
                $spreadUser = $user->valid_spread;
                $topUser = $user->valid_top;
            }
        }
        $spreadUid = $spreadUser->uid ?? 0;
        $topUid = $topUser->uid ?? 0;
        $giveCouponIds = [];
        $address = $orderInfo['address'];
        $allUseCoupon = $orderInfo['usePlatformCouponId'] ? [$orderInfo['usePlatformCouponId']] : [];
        $totalNum = 0;
        $totalPostage = 0;
        $totalCost = 0;
        $cartIds = [];
        $orderList = [];
        //Cache::delete($cache_key);
        //订单支付以后是否支持取消， 目前仅用于预约商品
        $is_cancel = 0;
        foreach ($merchantCartList as $k => $merchantCart) {
            $cost = 0;
            $total_extension_one = 0;
            $total_extension_two = 0;
            //计算佣金和赠送的优惠券
            foreach ($merchantCart['list'] as &$cart) {
                if($order_model == 4) {
                   $is_cancel = $cart['reservation']['is_cancel_reservation'];
                }
                $cartIds[] = $cart['cart_id'];
                $giveCouponIds = array_merge($giveCouponIds, $cart['product']['give_coupon_ids'] ?: []);
                // 每食达 X-006：check 时已剥离 productAttr.cost（D-006），内部成本走 cost_price
                $cart['cost'] = $cart['cost_price'] ?? ($cart['productAttr']['cost'] ?? 0);
                $cost = bcadd(bcmul($cart['cost'], $cart['cart_num'], 2), $cost, 2);
                $extension_one = 0;
                $extension_two = 0;
                if ($ex || $orderType == 4) {
                    //预售订单
                    if ($orderType == 2) {
                        $_payPrice = $merchantCart['order']['pay_price'];
                        $rate = $cart['productPresell']['presell_type'] == 2 ? bcdiv($cart['productPresellAttr']['down_price'], $cart['productPresellAttr']['presell_price'], 3) : 1;
                        $one_price = $_payPrice > 0 ? bcdiv($_payPrice, $cart['cart_num'], 2) : 0;
                        if ($spreadUid && $cart['productPresellAttr']['bc_extension_one'] > 0) {
                            $org_extension = $cart['productPresellAttr']['bc_extension_one'];
                            if ($spreadUser->brokerage_level > 0 && $spreadUser->brokerage && $spreadUser->brokerage->extension_one_rate > 0) {
                                $org_extension = bcmul($org_extension, 1 + $spreadUser->brokerage->extension_one_rate, 2);
                            }
                            $_extension_one = bcmul($rate, $org_extension, 3);
                            $presell_extension_one = 0;
                            if ($cart['true_price'] > 0) {
                                $extension_one = bcmul(bcdiv($one_price, $cart['productPresellAttr']['down_price'], 3), $_extension_one, 2);
                            }
                            if ($rate < 1) {
                                $presell_extension_one = bcmul(1 - $rate, $org_extension, 2);
                            }
                            $cart['final_extension_one'] = bcmul($extension_one, $cart['cart_num'], 2);
                            $extension_one = bcadd($extension_one, $presell_extension_one, 2);
                            $cart['presell_extension_one'] = bcmul($presell_extension_one, $cart['cart_num'], 2);
                        }
                        if ($topUid && $cart['productPresellAttr']['bc_extension_two'] > 0) {
                            $org_extension = $cart['productPresellAttr']['bc_extension_two'];
                            if ($topUser->brokerage_level > 0 && $topUser->brokerage && $topUser->brokerage->extension_two_rate > 0) {
                                $org_extension = bcmul($org_extension, 1 + $topUser->brokerage->extension_two_rate, 2);
                            }
                            $_extension_two = bcmul($rate, $org_extension, 2);
                            $presell_extension_two = 0;
                            if ($cart['true_price'] > 0) {
                                $extension_two = bcmul(bcdiv($one_price, $cart['productPresellAttr']['down_price'], 3), $_extension_two, 2);
                            }
                            if ($rate < 1) {
                                $presell_extension_two = bcmul(1 - $rate, $org_extension, 2);
                            }
                            $cart['final_extension_two'] = bcmul($extension_two, $cart['cart_num'], 2);;
                            $extension_two = bcadd($extension_two, $presell_extension_two, 2);
                            $cart['presell_extension_two'] = bcmul($presell_extension_two, $cart['cart_num'], 2);
                        }
                    } else if ($orderType == 4) {
                        $extension_one = 0;
                        $extension_two = 0;
                        $topUid = 0;
                        $isSelfBuy = 0;
                        $spreadUid = 0;
                        if ($cart['product']['productGroup']['leader_extension']) {
                            $frate = $cart['product']['productGroup']['leader_rate'];
                            $productGroupUserRepository = app()->make(ProductGroupUserRepository::class);
                            $group_buying = $productGroupUserRepository->getWhere(['group_buying_id' => $cart['source_id'],'is_leader' => 1, 'is_del' => 0]);
                            if ($group_buying) {
                                $spreadUid = $group_buying['uid'] ?? 0;
                                $extension_one = $cart['true_price'] > 0 ? bcmul($cart['true_price'],bcdiv($frate, 100,3), 2) : 0;
                            }
                        }
                    }else if (!$orderType) {
                        if ($spreadUid && $cart['productAttr']['bc_extension_one'] > 0) {
                            $org_extension = $cart['productAttr']['bc_extension_one'];
                            if ($spreadUser->brokerage_level > 0 && $spreadUser->brokerage && $spreadUser->brokerage->extension_one_rate > 0) {
                                $org_extension = bcmul($org_extension, 1 + $spreadUser->brokerage->extension_one_rate, 2);
                            }
                            $extension_one = $cart['true_price'] > 0 ? bcmul(bcdiv($cart['true_price'], $cart['total_price'], 3), $org_extension, 2) : 0;
                        }
                        if ($topUid && $cart['productAttr']['bc_extension_two'] > 0) {
                            $org_extension = $cart['productAttr']['bc_extension_two'];
                            if ($topUser->brokerage_level > 0 && $topUser->brokerage && $topUser->brokerage->extension_two_rate > 0) {
                                $org_extension = bcmul($org_extension, 1 + $topUser->brokerage->extension_two_rate, 2);
                            }
                            $extension_two = $cart['true_price'] > 0 ? bcmul(bcdiv($cart['true_price'], $cart['total_price'], 3), $org_extension, 2) : 0;
                        }
                    }
                }
                $cart['extension_one'] = $extension_one;
                $cart['extension_two'] = $extension_two;
                $total_extension_one = bcadd($total_extension_one, bcmul($extension_one, $cart['cart_num'], 2), 2);
                $total_extension_two = bcadd($total_extension_two, bcmul($extension_two, $cart['cart_num'], 2), 2);
            }
            unset($cart);

            $rate = 0;
            if ($merchantCart['commission_switch']) {
                $rate = $merchantCart['commission_rate'];
            } else if (
                isset($merchantCart['merchantCategory']['commission_rate']) && $merchantCart['merchantCategory']['commission_rate'] > 0
            )
            {
                $rate = bcmul($merchantCart['merchantCategory']['commission_rate'], 100, 4);
            }

            $user_address = isset($address) ? ($address['province'] . $address['city'] . $address['district'] . $address['street'] . $address['detail']) : '';
            $selfPickupTake = $this->selfPickupInfoFromTake($merchantCart);
            if ($selfPickupTake) {
                // 每食达 1.0.269 v2：自提单收货信息回落为自提点地址 + 下单用户联系方式（无需地址）；展示以 take 为准
                $user_address = (string)($selfPickupTake['station_address'] ?? '');
            }
            //整理订单数据
            $_order = [
                'cartInfo' => $merchantCart,
                'activity_type' => $orderInfo['order_type'],
                'commission_rate' => (float)$rate,
                'order_type' => $merchantCart['order']['isTake'] ? 1 : ($merchantCart['order']['isCityTake'] ? 2 : 0),
                'city_delivery_type' => $merchantCart['order']['city_delivery_type'],
                'delivery_settlement_fee' => $merchantCart['order']['isCityTake'] ? $merchantCart['order']['delivery_settlement_fee'] : 0,
                'delivery_service_fee' => $merchantCart['order']['isCityTake'] ? $merchantCart['order']['delivery_service_fee'] : 0,
                'delivery_grab_status' => $merchantCart['order']['delivery_grab_status'],
                'is_virtual' => $order_model,
                'extension_one' => $total_extension_one,
                'extension_two' => $total_extension_two,
                'order_sn' => $this->getNewOrderId(StoreOrderRepository::TYPE_SN_ORDER) . ($k + 1),
                'uid' => $uid,
                'spread_uid' => $spreadUid,
                'top_uid' => $topUid,
                'is_selfbuy' => $isSelfBuy,
                'real_name' => $merchantCart['order']['isTake']
                    ? (($post['real_name'] ?? '') ?: ($selfPickupTake ? (($user->real_name ?? '') ?: ($user->nickname ?? '')) : ''))
                    : (($address['real_name'] ?? '') ?: ($post['real_name'] ?? '')),
                'user_phone' => $merchantCart['order']['isTake']
                    ? (($post['phone'] ?? '') ?: ($selfPickupTake ? ($user->phone ?? '') : ''))
                    : (($address['phone'] ?? '') ?: ($post['phone'] ?? '')),
                'user_address' => $user_address,
                'cart_id' => implode(',', array_column($merchantCart['list'], 'cart_id')),
                'total_num' => $merchantCart['order']['total_num'],
                'total_price' => $merchantCart['order']['total_price'],
                'total_postage' => $merchantCart['order']['isCityTake'] ? $merchantCart['order']['city_take_postage'] : $merchantCart['order']['postage_price'],
                'pay_postage' => $merchantCart['order']['isCityTake'] ? $merchantCart['order']['city_take_postage'] : $merchantCart['order']['postage_price'],
                'svip_discount' => $merchantCart['order']['svip_discount'],
                'merchant_member_discount_price' => $merchantCart['order']['merchant_member_discount_price'],
                'pay_price' => $merchantCart['order']['pay_price'],
                'integral' => $merchantCart['order']['total_integral'],
                'integral_price' => $merchantCart['order']['total_integral_price'],
                'give_integral' => $merchantCart['order']['total_give_integral'],
                'mer_id' => $merchantCart['mer_id'],
                'cost' => $cost,
                'order_extend' => $this->buildOrderExtendForMerchant($order_extend, $merchantCart),
                'coupon_id' => implode(',', $merchantCart['order']['useCouponIds']),
                'mark' => $mark[$merchantCart['mer_id']] ?? '',
                'coupon_price' => bcadd($merchantCart['order']['coupon_price'], $merchantCart['order']['platform_coupon_price'], 2),
                'platform_coupon_price' => $merchantCart['order']['platform_coupon_price'],
                'pay_type' => $pay_type,
                'refund_switch' => $merchantCart['order']['order_refund_switch'],
                'is_cancel' => $is_cancel,
                'enable_assigned' =>  $merchantCart['order']['isTake'] ? $merchantCart['take']['enable_tostore_assigned']
            :$merchantCart['take']['enable_assigned'],
                'merchant_take_id' => $merchantCart['order']['take_id'],
                'merchant_take_info' => json_encode($merchantCart['order']['city_take']),
            ];
            $allUseCoupon = array_merge($allUseCoupon, $merchantCart['order']['useCouponIds']);
            // 2026-12-12 P0-6：券抵扣后最低 ¥0.01，防止 pay_price=0 触发自动支付成功（transaction_id 为空）
            if (bccomp((string)($_order['coupon_price'] ?? '0'), '0', 2) === 1
                && bccomp((string)$_order['pay_price'], '0.01', 2) === -1) {
                $_order['pay_price'] = '0.01';
            }
            $orderList[] = $_order;
            $totalPostage = bcadd($totalPostage, $_order['total_postage'], 2);
            $totalCost = bcadd($totalCost, $cost, 2);
            $totalNum += $merchantCart['order']['total_num'];
        }
        // 2026-12-12 P0-6：组订单兜底同口径（券抵扣导致 0 元时置 0.01）
        $_groupCouponPrice = bcadd((string)($orderInfo['total_platform_coupon_price'] ?? '0'), (string)($orderInfo['order_coupon_price'] ?? '0'), 2);
        if (bccomp($_groupCouponPrice, '0', 2) === 1
            && bccomp((string)$orderInfo['order_price'], '0.01', 2) === -1) {
            $orderInfo['order_price'] = '0.01';
        }
        $groupOrder = [
            'uid' => $uid,
            'group_order_sn' => count($orderList) === 1 ? $orderList[0]['order_sn'] : ($this->getNewOrderId(StoreOrderRepository::TYPE_SN_ORDER) . '0'),
            'total_postage' => $totalPostage,
            'total_price' => $orderInfo['total_price'],
            'total_num' => $totalNum,
            'real_name' => ($address['real_name'] ?? '') ?: ($orderList[0]['real_name'] ?? ''),
            'user_phone' => ($address['phone'] ?? '') ?: ($orderList[0]['user_phone'] ?? ''),
            'user_address' => $user_address !== '' ? $user_address : ($orderList[0]['user_address'] ?? ''),
            'pay_price' => $orderInfo['order_price'],
            'coupon_price' => bcadd($orderInfo['total_platform_coupon_price'], $orderInfo['order_coupon_price'], 2),
            'pay_postage' => $totalPostage,
            'cost' => $totalCost,
            'coupon_id' => $orderInfo['usePlatformCouponId'] > 0 ? $orderInfo['usePlatformCouponId'] : '',
            'pay_type' => $pay_type,
            'give_coupon_ids' => $giveCouponIds,
            'integral' => $orderInfo['order_total_integral'],
            'integral_price' => $orderInfo['order_total_integral_price'],
            'give_integral' => $orderInfo['order_total_give_integral'],
            'activity_type' => $orderInfo['order_type'],
        ];
        event('order.create.before', compact('groupOrder', 'orderList'));

        try{
            $group = Db::transaction(function () use ($ex, $user, $topUid, $spreadUid, $uid, $receipt_data, $cartIds,
                $allUseCoupon, $groupOrder, $orderList, $orderInfo,$order_model) {
                $storeGroupOrderRepository = app()->make(StoreGroupOrderRepository::class);
                $storeCartRepository = app()->make(StoreCartRepository::class);
                $attrValueRepository = app()->make(ProductAttrValueRepository::class);
                $productRepository = app()->make(ProductRepository::class);
                $storeOrderProductRepository = app()->make(StoreOrderProductRepository::class);
                $couponUserRepository = app()->make(StoreCouponUserRepository::class);
                //订单记录
                $storeOrderStatusRepository = app()->make(StoreOrderStatusRepository::class);
                $userMerchantRepository = app()->make(UserMerchantRepository::class);

                //减库存
                foreach ($orderList as $order) {
                    foreach ($order['cartInfo']['list'] as $cart) {
                        if (!isset($uniqueList[$cart['productAttr']['product_id'] . $cart['productAttr']['unique']]))
                            $uniqueList[$cart['productAttr']['product_id'] . $cart['productAttr']['unique']] = true;
                        else
                            throw new ValidateException('购物车商品信息重复');
                        try {
                            if ($cart['product_type'] == '1') {
                                $seckillKey = $productRepository->getSeckillStockCache($cart['product'], $cart['productAttr']['unique']);
                                $pop = $productRepository->pop($seckillKey['key'], $cart['product_type'] ,$cart['cart_num']);
                                if ($pop === false) throw new ValidateException('库存不足');
                                $this->seckill_stock_key = [
                                    'key' => $seckillKey['key'],
                                    'num' => $cart['cart_num']
                                ];
                                $attrValueRepository->descSkuStock($cart['product']['old_product_id'], $cart['productAttr']['sku'], $cart['cart_num']);//减少sku库存
                                $productRepository->descStock($cart['product']['old_product_id'], $cart['cart_num']);
                                $productRepository->incSales($cart['product']['product_id'], $cart['cart_num']);
                                $attrValueRepository->incSales($cart['product']['product_id'], $cart['productAttr']['sku'],$cart['cart_num']);//增加秒杀sku的销量
                            } else if ($cart['product_type'] == '2') {
                                $productPresellSkuRepository = app()->make(ProductPresellSkuRepository::class);
                                $productPresellSkuRepository->descStock($cart['productPresellAttr']['product_presell_id'], $cart['productPresellAttr']['unique'], $cart['cart_num']);
                                $attrValueRepository->descStock($cart['productAttr']['product_id'], $cart['productAttr']['unique'], $cart['cart_num']);
                                $productRepository->descStock($cart['product']['product_id'], $cart['cart_num']);
                            } else if ($cart['product_type'] == '3') {
                                app()->make(ProductAssistSkuRepository::class)->descStock($cart['productAssistAttr']['product_assist_id'], $cart['productAssistAttr']['unique'], $cart['cart_num']);
                                $productRepository->descStock($cart['product']['old_product_id'], $cart['cart_num']);
                                $attrValueRepository->descStock($cart['product']['old_product_id'], $cart['productAttr']['unique'], $cart['cart_num']);
                            } else if ($cart['product_type'] == '4') {
                                app()->make(ProductGroupSkuRepository::class)->descStock($cart['activeSku']['product_group_id'], $cart['activeSku']['unique'], $cart['cart_num']);
                                $productRepository->descStock($cart['product']['old_product_id'], $cart['cart_num']);
                                $attrValueRepository->descStock($cart['product']['old_product_id'], $cart['productAttr']['unique'], $cart['cart_num']);
                            } else {
                                if ($order_model == 4) {
                                    if(!$this->validateReservation($cart)) {
                                        throw new ValidateException('当前时间已经预约满了～');
                                    }
                                    $productRepository->incSales($cart['product']['product_id'], $cart['cart_num']);
                                } else {
                                    $attrValueRepository->descStock($cart['productAttr']['product_id'], $cart['productAttr']['unique'], $cart['cart_num']);
                                    $productRepository->descStock($cart['product']['product_id'], $cart['cart_num']);
                                    if ($cart['integral'] && $cart['integral']['use'] > 0) {
                                        $productRepository->incIntegral($cart['product']['product_id'], $cart['integral']['use'], $cart['integral']['price']);
                                    }
                                }

                            }
                        } catch (\Exception $e) {
                            throw new ValidateException('库存不足');
                        }
                    }
                }

                if ($orderInfo['order_type'] == 10 && !app()->make(StoreDiscountRepository::class)->decStock($orderList[0]['cartInfo']['list'][0]['source_id'])) {
                    throw new ValidateException('套餐库不足');
                }

                //修改购物车状态
                $storeCartRepository->updates($cartIds, [
                    'is_pay' => 1
                ]);

                //使用优惠券（幂等/并发保护：仅「未使用且未失效」的券可核销；条件不满足 → 整单回滚，
                //避免同一张券在 check→create 缓存窗口内被两单同时核销）
                $couponUseIds = array_values(array_unique(array_filter(array_map('intval', (array)$allUseCoupon))));
                if (count($couponUseIds)) {
                    $useTime = date('Y-m-d H:i:s');
                    $couponAffected = Db::name('store_coupon_user')
                        ->whereIn('coupon_user_id', $couponUseIds)
                        ->where('status', 0)
                        ->where('is_fail', 0)
                        ->update(['use_time' => $useTime, 'status' => 1]);
                    if ((int)$couponAffected !== count($couponUseIds)) {
                        throw new ValidateException('优惠券状态已变化，请重新确认订单');
                    }
                }

                //创建订单
                $groupOrder = $storeGroupOrderRepository->create($groupOrder);
                $bills = [];

                if ($groupOrder['integral'] > 0) {
                    $user->integral = bcsub($user->integral, $groupOrder['integral'], 0);
                    app()->make(UserBillRepository::class)->decBill($user['uid'], 'integral', 'deduction', [
                        'link_id' => $groupOrder['group_order_id'],
                        'status' => 1,
                        'title' => '购买商品',
                        'number' => $groupOrder['integral'],
                        'mark' => '购买商品使用金币抵扣' . floatval($groupOrder['integral_price']) . '元',
                        'balance' => $user->integral
                    ]);
                    $user->save();
                }

                foreach ($orderList as $k => $order) {
                    $orderList[$k]['group_order_id'] = $groupOrder->group_order_id;
                }

                $orderProduct = [];
                $orderStatus = [];
                foreach ($orderList as $order) {
                    $cartInfo = $order['cartInfo'];
                    unset($order['cartInfo']);
                    //创建子订单
                    $_order = $this->dao->create($order);

                    // D-535 满减快照（旁路表，不改订单核心字段）
                    if (!empty($orderInfo['promotion']['applied'])) {
                        $promotionInfo = $orderInfo['promotion'];
                        $orderCartIds = array_map('intval', array_filter(explode(',', (string)$order['cart_id'])));
                        $promotionItems = [];
                        $promotionAmount = '0.00';
                        foreach (($promotionInfo['items'] ?? []) as $promotionItem) {
                            $cartId = (int)$promotionItem['cart_id'];
                            if (!in_array($cartId, $orderCartIds, true)) continue;
                            $promotionItem['discount'] = (string)($promotionInfo['allocation'][$cartId] ?? '0.00');
                            $promotionItems[] = $promotionItem;
                            $promotionAmount = bcadd($promotionAmount, $promotionItem['discount'], 2);
                        }
                        if ($promotionItems) {
                            app()->make(MeishidaPromotionRepository::class)->snapshot([
                                'order_id' => (int)$_order->order_id,
                                'promotion_id' => (int)$promotionInfo['promotion_id'],
                                'discount_id' => (int)$promotionInfo['discount_id'],
                                'threshold' => (string)$promotionInfo['threshold'],
                                'amount' => (string)$promotionInfo['amount'],
                                'discount_amount' => $promotionAmount,
                                'items' => $promotionItems,
                                'coupon_compare' => [
                                    'coupon_price' => (string)$promotionInfo['coupon_price'],
                                    'promotion_amount' => (string)$promotionInfo['discount_amount'],
                                    'winner' => 'promotion',
                                ],
                            ]);
                        }
                    }

                    if ($order['integral'] > 0) {
                        $bills[] = [
                            'uid' => $uid,
                            'link_id' => $_order->order_id,
                            'pm' => 0,
                            'title' => '金币抵扣',
                            'category' => 'mer_integral',
                            'type' => 'deduction',
                            'number' => $order['integral'],
                            'balance' => $user->integral,
                            'mark' => '购买商品使用' . $order['integral'] . '金币抵扣' . floatval($order['integral_price']) . '元',
                            'mer_id' => $order['mer_id'],
                            'status' => 1
                        ];
                    }

                    //创建发票信息
                    if (isset($receipt_data[$_order['mer_id']])) {
                        app()->make(StoreOrderReceiptRepository::class)->add($receipt_data[$_order['mer_id']], $_order);
                    }

                    $orderStatus[] = [
                        'order_id' => $_order->order_id,
                        'order_sn' => $_order->order_sn,
                        'type' => $storeOrderStatusRepository::TYPE_ORDER,
                        'change_message' => '订单生成',
                        'change_type' => $storeOrderStatusRepository::ORDER_STATUS_CREATE,
                        'uid' => $user->uid,
                        'nickname' => $user->nickname,
                        'user_type' => $storeOrderStatusRepository::U_TYPE_USER,
                    ];

                    foreach ($cartInfo['list'] as $cart) {

                        // 口径说明（P1-1 巡检复核）：本 fork 中 eb_store_order_product.product_price 为
                        // 「行实付金额」= cart.true_price（已乘数量、已扣券后优惠），不是单价；
                        // 行单价见 cart_info.price_snapshot.unit_price（阶梯价快照），行商品总价（优惠前）为 total_price。
                        // 退款/拆单/改价代码（StoreRefundOrderRepository、StoreOrderSplitRepository）均按行金额口径使用该列。
                        $productPrice = $cart['true_price'];
                        $extension_one = $cart['extension_one'];
                        $extension_two = $cart['extension_two'];

                        //计算预售订单尾款
                        if ($cartInfo['order']['order_type'] == 2) {
                            $finalPrice = max(bcsub($cartInfo['order']['final_price'], $cartInfo['order']['coupon_price'], 2), 0);
                            $allFinalPrice = $order['order_type'] ? $finalPrice : bcadd($finalPrice, $order['pay_postage'], 2);
                            if ($cart['productPresell']['presell_type'] == 1) {
                                $productPrice = bcsub($cartInfo['order']['pay_price'], $order['pay_postage'], 2);
                            } else {
                                $productPrice = bcadd($cartInfo['order']['pay_price'], $finalPrice, 2);
                            }
                            //生成尾款订单
                            if ($cart['productPresell']['presell_type'] == 2) {
                                $presellOrderRepository = app()->make(PresellOrderRepository::class);
                                $presellOrderRepository->create([
                                    'uid' => $uid,
                                    'order_id' => $_order->order_id,
                                    'mer_id' => $_order->mer_id,
                                    'final_start_time' => $cart['productPresell']['final_start_time'],
                                    'final_end_time' => $cart['productPresell']['final_end_time'],
                                    'pay_price' => $allFinalPrice,
                                    'presell_order_sn' => $this->getNewOrderId(StoreOrderRepository::TYPE_SN_PRESELL)
                                ]);
                            }
                            app()->make(ProductPresellSkuRepository::class)->incCount($cart['source_id'], $cart['productAttr']['unique'], 'one_take');
                        }

                        // 规格级售卖单位/包装规格随 cart_info 冻结（SKU 级优先，缺失回退商品级；历史订单读取侧兜底）
                        $cart = OrderSkuSnapshotService::freeze($cart);
                        $order_cart = [
                            'product' => $cart['product'],
                            'productAttr' => $cart['productAttr'],
                            'reservation' => $cart['reservation'] ?? [],
                            'product_type' => $cart['product_type'],
                        ];
                        // 每食达 D-048：下单价格快照（成交价、价目表版本、取价时间），随 cart_info 落库
                        if (($cart['product_type'] ?? 0) === 0 && isset($cart['productAttr']['tier_snapshot'])) {
                            $order_cart['price_snapshot'] = $cart['productAttr']['tier_snapshot'];
                        }

                        if ($cart['product_type'] == '2') {
                            $order_cart['productPresell'] = $cart['productPresell'];
                            $order_cart['productPresellAttr'] = $cart['productPresellAttr'];
                            $order_cart['final_extension_one'] = $cart['final_extension_one'] ?? 0;
                            $order_cart['final_extension_two'] = $cart['final_extension_two'] ?? 0;
                            $order_cart['presell_extension_one'] = $cart['presell_extension_one'] ?? 0;
                            $order_cart['presell_extension_two'] = $cart['presell_extension_two'] ?? 0;
                        } else if ($cart['product_type'] == '3') {
                            $order_cart['productAssistAttr'] = $cart['productAssistAttr'];
                            $order_cart['productAssistSet'] = $cart['productAssistSet'];
                        } else if ($cart['product_type'] == '4') {
                            $order_cart['activeSku'] = $cart['activeSku'];
                        } else if ($cart['product_type'] == '10') {
                            $order_cart['active'] = $cart['productDiscount'];
                            $order_cart['activeSku'] = $cart['productDiscountAttr'];
                        }

                        $orderProduct[] = [
                            'order_id' => $_order->order_id,
                            'cart_id' => $cart['cart_id'],
                            'uid' => $uid,
                            'product_id' => $cart['product_id'],
                            'activity_id' => $cart['source'] >= 1 ? $cart['source_id'] : $cart['product_id'],
                            'total_price' => $cart['total_price'],
                            'product_price' => $productPrice,
                            'extension_one' => $extension_one,
                            'extension_two' => $extension_two,
                            'postage_price' => $cart['postage_price'],
                            'svip_discount' => $cart['svip_discount'],
                            'merchant_member_discount_price' => $cart['merchant_member_discount_price'],
                            'cost' => $cart['cost'],
                            'coupon_price' => $cart['coupon_price'],
                            'platform_coupon_price' => $cart['platform_coupon_price'] ?? 0,
                            'product_sku' => $cart['productAttr']['unique'],
                            'settlement_price' => bcmul($cart['productAttr']['settlement_price'], $cart['cart_num'], 2),
                            'product_num' => $cart['cart_num'],
                            'refund_num' => $cart['cart_num'],
                            'integral_price' => $cart['integral']['price'] ?? 0,
                            'integral' => $cart['integral'] ? bcdiv($cart['integral']['use'], $cart['cart_num'], 0) : 0,
                            'integral_total' => $cart['integral'] ? $cart['integral']['use'] : 0,
                            'product_type' => $cart['product_type'],
                            'cart_info' => json_encode($order_cart),
                            'refund_switch' => $cart['refund_switch'],
                            'reservation_date' => $cart['reservation_date'],
                            'reservation_id' => $cart['reservation_id'],
                            'reservation_time_part' => ($cart['reservationAttr'] ?? '') && $cart['reservationAttr']  ?
                        $cart['reservationAttr']['start_time'] .'-'.$cart['reservationAttr']['end_time'] : '',
                        ];
                    }
                    $userMerchantRepository->getInfo($uid, $order['mer_id']);
                    app()->make(MerchantRepository::class)->incSales($order['mer_id'], $order['total_num']);
                }

                if (count($bills) > 0) {
                    app()->make(UserBillRepository::class)->insertAll($bills);
                }
                $storeOrderStatusRepository->batchCreateLog($orderStatus);
                $storeOrderProductRepository->insertAll($orderProduct);
                event('order.create', compact('groupOrder'));
                return $groupOrder;
            });
        } catch (\Exception $e) {
            if (!empty($this->seckill_stock_key)) {
                app()->make(ProductRepository::class)->push($this->seckill_stock_key['key'],1,
                    $this->seckill_stock_key['num'],true);
            }
            throw new ValidateException($e->getMessage());
        }
        foreach ($merchantCartList as $merchantCart) {
            foreach ($merchantCart['list'] as $cart) {
                if (($cart['productAttr']['stock'] - $cart['cart_num']) < (int)merchantConfig($merchantCart['mer_id'], 'mer_store_stock')) {
                    SwooleTaskService::merchant('notice', [
                        'type' => 'min_stock',
                        'data' => [
                            'title' => '库存不足',
                            'message' => $cart['product']['store_name'] . '(' . $cart['productAttr']['sku'] . ')库存不足',
                            'id' => $cart['product']['product_id']
                        ]
                    ], $merchantCart['mer_id']);
                }
            }
        }
        Queue::push(SendSmsJob::class, ['tempId' => 'ORDER_CREATE', 'id' => $group->group_order_id]);
        if ($addressId)
            app()->make(RecordRepository::class)->addRecord(RecordRepository::TYPE_ADDRESS_RECORD,['address_id' => $addressId,'num' => count($orderList)]);
        Cache::delete($cache_key);
        return $group;
    }

    /**
     * 获取表单信息：按表单配置校验并整理用户提交的扩展表单数据，必填项缺失时抛出异常
     * @param int $mer_form_id 商户表单ID
     * @param array $extends 用户提交的表单扩展数据（以购物车/商品为键的二维数组）
     * @return array 整理后的订单扩展表单数据
     */
    protected function getFormInfo($mer_form_id, $extends)
    {
        $params = app()->make(FormRepository::class)->getFormKeys($mer_form_id);
        $order_extend = [];
        try {
            foreach ($extends as $key => $extend) {
                foreach ($extend as $k => $v) {
                    if ($params['val'][$k]['val'] && !$v)
                        throw new ValidateException($params['val'][$k]['label'] . '为必填项');
                    if ($params['val'][$k]['type'] == 'uploadPicture') {
                        $order_extend[$key][$params['val'][$k]['label']] = $v;
                    } else {
                        $order_extend[$key][$params['val'][$k]['label']] = is_array($v) ? implode(',',$v) : $v;
                    }
                }
            }
        } catch (\Exception $e) {

        }

        return $order_extend;
    }

    /**
     * 获取用户的收获地址信息
     * @param $addressId
     * @param $uid
     * @return array|\think\Model|null
     * @author Qinii
     */
    protected function validateAddress($addressId, $uid)
    {
        $address = null;
        //验证地址
        if ($addressId) {
            $addressRepository = app()->make(UserAddressRepository::class);
            $address = $addressRepository->getWhere(['uid' => $uid, 'address_id' => $addressId]);
        }
        return $address;
    }

    /**
     * 解析配送方式，返回是否支持自提、快递配送、同城配送的标志
     * @param string|array $way 配送方式（1自提、2快递配送、3同城配送），可为逗号分隔字符串或数组
     * @return array [是否自提, 是否快递配送, 是否同城配送]
     */
    protected function validateDelivery($way)
    {
        $takes = false;
        $city_takes = false;
        $delivery = true;
        if ($way) {
            $delivery_way = is_array($way) ? $way : explode(',', $way);
            $takes = in_array('1', $delivery_way, true);
            $delivery = in_array('2', $delivery_way, true);
            $city_takes = in_array('3', $delivery_way, true);
        }
        return [$takes,$delivery,$city_takes];
    }

    /**
     * 根据用户选择的配送方式与商家支持范围，归一化为最终的配送方式选择
     * @param bool $isTake 用户是否选择自提
     * @param bool $isCityTake 用户是否选择同城配送
     * @param bool $allowTake 商家是否支持自提
     * @param bool $allowDelivery 商家是否支持快递配送
     * @param bool $allowCityTake 商家是否支持同城配送
     * @return array [是否自提, 是否同城配送]
     */
    protected function normalizeDeliverySelection(
        bool $isTake,
        bool $isCityTake,
        bool $allowTake,
        bool $allowDelivery,
        bool $allowCityTake
    ): array
    {
        if ($isTake && $allowTake) {
            return [true, false];
        }
        if ($isCityTake && $allowCityTake) {
            return [false, true];
        }
        if (!$isTake && !$isCityTake && $allowDelivery) {
            return [false, false];
        }

        if ($allowDelivery) {
            return [false, false];
        }
        if ($allowTake) {
            return [true, false];
        }

        // 同城配送还需要前端选择配送站点，不能仅凭“支持同城”直接选中。
        return [false, false];
    }

    /**
     * 校验购物车并组装下单数据：验证购物车基本信息和商户信息，整理以商户为单位的购物车列表
     * @param array $cartId 购物车ID列表
     * @param mixed $address 收货地址信息
     * @param object $user 用户对象
     * @param bool $svip_status 用户是否为SVIP会员且SVIP开关开启
     * @return array [订单类型, 订单模式, 商户表单ID, 以商户为单位的购物车列表]
     */
    protected function validateCartList($cartId,$address,$user, $svip_status)
    {
        $storeCartRepository = app()->make(StoreCartRepository::class);
        $cartData = $storeCartRepository->cartIbByData($cartId, $user->uid, $address);
        //获取各种ID合集
        $data = $this->getIdsData($cartData);
        //验证购物车信息 - 异常全部处理掉
        [$order_type, $order_model, $mer_form_id] = $this->validateCartBasic($data, $cartData);
        //去掉过期的优惠券信息
        if (in_array($order_type,[0,2])) {
            app()->make(StoreCouponUserRepository::class)->failCoupon($user->uid);
        }
        //获取商户的基本信息
        $merchantData = $this->getMerchantData($data['merIds'], $user, $order_type);
        //获取以商户为单位的购物车信心列表
        $merchantCartList = $this->getMerchantCartList(
            $cartData,
            $merchantData,
            $order_type,
            $svip_status,
            (int)$user->uid
        );
        return [$order_type, $order_model, $mer_form_id, $merchantCartList];
    }

    /**
     * 汇总购物车数据的各类ID信息：商品类型、支付状态、各商品购买数量合计、商户ID集合
     * @param \think\Collection $res 购物车数据集合
     * @return array 包含 product_type、is_pays、productNum、merIds 的数组
     */
    protected function getIdsData($res)
    {
        // 购物车所有商户的信息
        $toArray = $res->toArray();
        $product_type = array_unique(array_column($toArray, 'product_type'));
        $is_pays = array_unique(array_column($toArray,'is_pay'));
        $merIds = array_unique(array_column($toArray,'mer_id'));
        if (count($merIds) > 1 && systemConfig('sys_switch_combine') == 0) {
            throw new ValidateException('多个品牌无法合并支付，请分开下单');
        }
        // 获取每个商品的ID数组
        $product_ids = array_column($toArray,'product_id');
        $num_data = array_column($toArray,'cart_num');

        // 获取每个商品ID出现的次数及购买数量，作为验证限购数量使用
        foreach ($product_ids as $key => $value) {
            if (!isset($productNum[$value])) {
                $productNum[$value] = 0;
            }
            //每个商品出现的次数 ['id' => 'num']
            $productNum[$value] += $num_data[$key];
        }
        return compact('product_type','is_pays','productNum','merIds');
    }

    /**
     * 校验购物车基础信息：商品类型、支付状态、商品有效性、限购数量、活动商品等，不合法时抛出异常
     * @param array $data getIdsData 汇总的各类ID数据
     * @param \think\Collection $res 购物车数据集合
     * @return array [订单类型, 订单模式, 商户表单ID]
     */
    protected function validateCartBasic($data, $res)
    {
        // 购物车所有商户的信息
        if (count($data['product_type']) > 1)throw new ValidateException('存在多类型商品');
        if (count($data['is_pays']) > 1 || $data['is_pays'][0] == 1) throw new ValidateException('存在已购买商品请重新添加购物车');

        $order_type = $data['product_type'][0];
        $mer_form_id = 0;
        $order_model = null;
        $productNum = $data['productNum'];

        $storeOrderRepository = app()->make(StoreOrderRepository::class);
        foreach ($res as $k => $cart) {
            if (!$cart['checkCartProduct']) $this->returnFail($cart);
            if ($cart['is_pay'])throw new ValidateException('存在以支付购物车信息');
            if ($cart['cart_num'] <= 0) throw new ValidateException('购买商品数必须大于0');
            if ((int)$cart['product']['product_type'] === 0 && (int)$cart['product']['is_price_negotiable'] === 1) {
                throw new ValidateException('该商品价格面议，暂不支持直接购买');
            }
            $currentOrderModel = (int)$cart['product']['type'];
            if (!$mer_form_id) $mer_form_id = $cart['product']['mer_form_id'];
            if ($order_model === null) {
                $order_model = $currentOrderModel;
            } else if ($currentOrderModel !== $order_model) {
                throw new ValidateException('不同类型商品请分开下单');
            }
            if ($mer_form_id && $k) throw new ValidateException('存在表单信息商品，请单独购买');
            if ($order_model && $order_model != ProductRepository::DEFINE_TYPE_SERVICE_CARD && $k) {
                throw new ValidateException('虚拟商品必须单独购买');
            }
            if ($currentOrderModel == ProductRepository::DEFINE_TYPE_SERVICE_CARD) {
                $this->assertServiceCardCart($cart);
            }
            if ($order_model == 4 && !$this->validateReservation($cart))
                throw new ValidateException('当前时间已经预约满了～');
            if ($order_type == 0 ) {
                if ($cart['product']['pay_limit'] == 1) {
                    if ($cart['product']['once_max_count'] < $cart['cart_num']) {
                        throw new ValidateException('[超出单次限购数：' . $cart['product']['once_max_count'] . ']' . mb_substr($cart['product']['store_name'], 0, 10) . '...');
                    }
                } else if ($cart['product']['pay_limit'] == 2) {
                    $count = $productNum[$cart['product_id']];
                    if ($count > $cart['product']['once_max_count']) {
                        throw new ValidateException('[超出限购总数：' . $cart['product']['once_max_count'] . ']' . mb_substr($cart['product']['store_name'], 0, 10) . '...');
                    }
                    $pay_count = $storeOrderRepository->getMaxCountNumber($cart['uid'], $cart['product_id']);
                    if (($count + $pay_count) > $cart['product']['once_max_count']) {
                        throw new ValidateException('[超出限购总数：' . $cart['product']['once_max_count'] . ']' . mb_substr($cart['product']['store_name'], 0, 10) . '...');
                    }
                } else {
                    if ($cart['product']['once_min_count'] > 0 && $cart['product']['once_min_count'] > $cart['cart_num']) {
                        throw new ValidateException('[低于起购数:' . $cart['product']['once_min_count'] . ']' . mb_substr($cart['product']['store_name'], 0, 10) . '...');
                    }
                }
            } else {
                if (($order_type != 10 && $k != 0) || (count($data['merIds']) != 1) ) {
                    throw new ValidateException('活动商品必须单独购买');
                }
            }
        }
        // G9 D-531：普通商品自定义限购（确认与建单共用本校验；活动商品沿用各自限购）
        if ($order_type == 0) {
            $limitRepository = app()->make(\app\common\repositories\meishida\MeishidaPurchaseLimitRepository::class);
            foreach ($res as $cart) {
                $limitRepository->check(
                    (int)$cart['uid'],
                    (int)$cart['product_id'],
                    (string)($cart['product_attr_unique'] ?? ''),
                    (int)$cart['cart_num'],
                    0,
                    (string)($cart['product']['store_name'] ?? '')
                );
            }
        }
        return [$order_type, (int)($order_model ?? 0), $mer_form_id];
    }

    /**
     *  存在失效商品就抛出异常
     * @param $fail
     * @return mixed
     * @author Qinii
     */
    protected function returnFail($item)
    {
        $fail['product'] = app()->make(ProductRepository::class)->getFailProduct($item['product_id']);
        if ($item['is_fail']) {
            throw new ValidateException('[已失效]' . mb_substr($fail['product']['store_name'], 0, 10) . '...');
        }
        if (in_array($item['product_type'], [1, 2, 3]) && !$item['userPayCount']) {
            throw new ValidateException('[超出限购数]' . mb_substr($fail['product']['store_name'], 0, 10) . '...');
        }
        throw new ValidateException('[已失效]' . mb_substr($fail['product']['store_name'], 0, 10) . '...');
    }

    /**
     * 获取订单涉及商户的详细信息（含商户分类、优惠券、开票状态），并整理为以商户ID为键的数组
     * @param array $merIds 商户ID列表
     * @param object $user 用户对象
     * @param int $order_type 订单类型
     * @return array 以商户ID为键的商户信息数组
     */
    protected function getMerchantData($merIds, $user, $order_type)
    {
        $uid = $user->uid;
        // 商户分类关联查询
        $merWith = ['merchantCategory'];
        // 商户优惠券关联查询
        if (in_array($order_type, [0,2]))
            $merWith['coupon'] = function ($query) use ($uid) {$query->where('uid', $uid);};

        $merchantInfoData = app()->make(MerchantRepository::class)->getSearch([])
            ->whereIn('mer_id',$merIds)
            ->with($merWith)->field($this->merchantField)
            ->select()->append(['openReceipt'])->toArray();

        // 整理为 ['商户ID' => [ 商户信息]] 的格式
        $keyArray = array_column($merchantInfoData,'mer_id');
        $merchantInfoData = array_combine($keyArray,$merchantInfoData);

        return $merchantInfoData;
    }

    /**
     * P0-4（2026-12-13 老板拍板）：下单时把商户营业状态冻结进 order_extend JSON 快照，
     * 供支付门禁判定「创建时已停业 → 永久禁付（商户之后恢复营业也不解锁）」。
     * 无 DDL：复用既有 order_extend 文本字段（与商品表单扩展键值共存，原键值原样保留）；
     * 历史单无该键 → 支付侧回落「当前状态」判定（兼容，不改变既有订单行为）。
     */
    protected function buildOrderExtendForMerchant(array $orderExtend, array $merchantCart): string
    {
        $merchantClosed = ((int)($merchantCart['is_del'] ?? 0) === 1
            || (int)($merchantCart['status'] ?? 1) !== 1
            || (int)($merchantCart['mer_state'] ?? 1) !== 1) ? 1 : 0;
        $orderExtend['__msd_merchant_snapshot'] = [
            'merchant_closed' => $merchantClosed,
            'mer_id' => (int)($merchantCart['mer_id'] ?? 0),
            'snapshot_time' => time(),
            'source' => 'order_create',
        ];
        return json_encode($orderExtend, JSON_UNESCAPED_UNICODE);
    }

    /**
     * 校验下单涉及商户当前可营业（status=1 且 mer_state=1 且未删除）。
     *
     * P1-4：平台停用/删除商户后，其商品不可再下单。商户状态取自 getMerchantData() 的同一次查询
     * （merchantField 已补 status/is_del），确认订单与创建订单两处都会校验：
     * 确认订单拦住「进确认页」，创建订单拦住「确认页停留期间商户被停用」的缓存窗口。
     *
     * @param array $merchantCartList 以商户为单位的购物车列表
     * @return void
     * @throws ValidateException
     */
    protected function assertMerchantOpen(array $merchantCartList): void
    {
        foreach ($merchantCartList as $merchantCart) {
            $merId = (int)($merchantCart['mer_id'] ?? 0);
            if ($merId <= 0) {
                throw new ValidateException('店铺已暂停营业，商品暂不可下单');
            }
            if ((int)($merchantCart['is_del'] ?? 0) === 1
                || (int)($merchantCart['status'] ?? 1) !== 1
                || (int)($merchantCart['mer_state'] ?? 1) !== 1) {
                $merName = trim((string)($merchantCart['mer_name'] ?? ''));
                throw new ValidateException(($merName !== '' ? "【{$merName}】" : '') . '店铺已暂停营业，商品暂不可下单');
            }
        }
    }

    /**
     *  验证购物车信息
     * @param $res
     * @return array
     * @author Qinii
     */
    protected function getMerchantCartList($res, $merchantInfoData, $order_type, $svip_status, int $uid)
    {
        $arr = [];
        // 每食达 X-006：普通订单按客户类型注入档位价（D-038 唯一基准）
        $tierUser = null;
        if (!$order_type) {
            $tierUser = app()->make(UserRepository::class)->get($uid);
        }
        $memberLevelCache = [];
        $memberPriceCache = [];
        $memberRepository = app()->make(MerchantMemberRepository::class);
        foreach ($res as $item) {
            //商户信息
            if (!isset($arr[$item['mer_id']])) {
                $merchantData = $merchantInfoData[$item['mer_id']] ?? ['mer_id' => 0];
                $merchantData['take'] = merchantConfig($item['mer_id'], $this->configFiled);
                $arr[$item['mer_id']] = $merchantData;
            }
            $isServiceCardCart = $this->isServiceCardCart($item);
            $showMerchantMemberPrice = false;
            $priceSetting = (int)($item['product']['member_price_setting'] ?? 0);
            $priceType = (int)($item['product']['svip_price_type'] ?? 0);
            if (
                !$order_type
                && $priceSetting === 2
                && $priceType > 0
                && isset($item['productAttr']['price'])
            ) {
                $merId = (int)$item['mer_id'];
                if (!array_key_exists($merId, $memberLevelCache)) {
                    $memberLevelCache[$merId] = $memberRepository->memberDiscount($uid, $merId);
                }
                $memberLevel = $memberLevelCache[$merId];
                if ($memberLevel) {
                    $originalPrice = (string)$item['productAttr']['price'];
                    $fixedPrice = null;
                    if ($priceType === 2) {
                        $cacheKey = implode(':', [
                            $merId,
                            (int)$item['product_id'],
                            (int)$memberLevel['level'],
                        ]);
                        if (!array_key_exists($cacheKey, $memberPriceCache)) {
                            $memberPriceCache[$cacheKey] = MerchantMemberProductPrice::getDB()
                                ->where('mer_id', $merId)
                                ->where('product_id', (int)$item['product_id'])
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
                && !$order_type
                && $priceSetting === 1
                && $svip_status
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
            if ($isServiceCardCart) {
                $this->prepareServiceCardCart($item);
            }
            switch($order_type)
            {
                case 2:
                    $item->append(['productPresell', 'productPresellAttr']);
                    break;
                case 3:
                    $item->append(['productAssistAttr']);
                    break;
                case 4:
                    $item->append(['activeSku']);
                    break;
                case 10:
                    $item->append(['productDiscount', 'productDiscountAttr']);
                    $item['productAttr']['price'] = $item['productDiscountAttr']['active_price'];
                    $item['productAttr']['show_svip_price'] = false;
                    break;
                default:
                    break;
            }
            // 2026-12-23 取消多档位价：注入单价 = 该 SKU 售价（缺价回落商品价）；未认证/无价 → price=0
            // D-049：无价商品禁止下单；D-509：拿样商品副本使用拿样价，不参与该取价、不按 0 元价拦截
            $itemData = is_object($item) ? $item->toArray() : $item;
            $isSampleCart = $this->isSampleProduct((int)($itemData['product_id'] ?? $itemData['product']['product_id'] ?? 0));
            if (!$order_type && $tierUser && !$isServiceCardCart && !$isSampleCart) {
                // MSD_PRICE_FALLBACK_20261212：记录注入前的基础价，SKU/商品价都为 0 时回落为「起价」成交
                $msdBasePrice = (float)($itemData['productAttr']['price'] ?? 0);
                if ($msdBasePrice <= 0) $msdBasePrice = (float)($itemData['product']['price'] ?? 0);
                $tierRepo = app()->make(ProductTierPriceRepository::class);
                $tierRepo->applySkuPrice($itemData, $tierUser);
                // 负利润前置拦截：低于成本且未获平台审核 → 禁止下单
                $tierRepo->assertBelowCostApproved($itemData);
                if (isset($itemData['productAttr']['cost'])) {
                    $itemData['cost_price'] = $itemData['productAttr']['cost'];
                    unset($itemData['productAttr']['cost']);
                }
                if (!isset($itemData['cost_price'])) $itemData['cost_price'] = (float)($itemData['product']['cost'] ?? 0);
                if (isset($itemData['product']['cost'])) unset($itemData['product']['cost']); // D-006
                // D-006：attr_value 模型带出的嵌套 product 含完整原始行，一并剥离
                if (isset($itemData['productAttr']['product']['cost'])) unset($itemData['productAttr']['product']['cost']);
                if (bccomp((string)($itemData['productAttr']['price'] ?? 0), '0', 2) <= 0) {
                    // MSD_PRICE_FALLBACK_20261212：无可售价格 → 回落基础价，仅当基础价也为 0 才拦截
                    if (bccomp((string)$msdBasePrice, '0', 2) === 1) {
                        $itemData['productAttr']['price'] = $msdBasePrice;
                    } else {
                        throw new ValidateException('商品【' . mb_substr($itemData['product']['store_name'] ?? '未知', 0, 16) . '】未配价，暂不可下单');
                    }
                }
                // 「券 vs 多件优惠 取最优」方案 B 用：记录同一取价口径下 qty=1 的「原价」单价。
                // 2026-12-23 取消档位后基准价 = SKU 售价（含大客户专属价），不再存在「多件更便宜」的第二档。
                $msdBaseInfo = $tierRepo->basePrice(
                    (int)($itemData['product_id'] ?? 0),
                    (string)($itemData['productAttr']['unique'] ?? ''),
                    (string)($tierUser['customer_type'] ?? ''),
                    (int)($tierUser['uid'] ?? 0)
                );
                $msdBaseUnit = (float)($msdBaseInfo['price'] ?? 0);
                $msdBaseSource = (string)($msdBaseInfo['source'] ?? 'none');
                if ($msdBaseUnit <= 0) {
                    $msdBaseUnit = $msdBasePrice > 0 ? $msdBasePrice : (float)($itemData['productAttr']['price'] ?? 0);
                    $msdBaseSource = $msdBaseUnit > 0 ? 'fallback' : 'none';
                }
                $itemData['productAttr']['base_unit_price'] = round($msdBaseUnit, 2);
                $itemData['productAttr']['base_price_source'] = $msdBaseSource;
                $itemData['productAttr']['base_tier_min_qty'] = (int)($msdBaseInfo['tier_min_qty'] ?? 0);
                $item = $itemData;
            } elseif ($isSampleCart || $isServiceCardCart || !$order_type) {
                if (is_object($item)) {
                    $itemData = $item->toArray();
                }
                if (isset($itemData['productAttr']['cost'])) {
                    $itemData['cost_price'] = $itemData['productAttr']['cost'];
                    unset($itemData['productAttr']['cost']);
                }
                if (!isset($itemData['cost_price'])) $itemData['cost_price'] = (float)($itemData['product']['cost'] ?? 0);
                if (isset($itemData['product']['cost'])) unset($itemData['product']['cost']); // D-006
                $item = $itemData;
            }
            // G9 D-533：确认页行下发限购文案（普通商品；按 SKU）
            if (!$order_type) {
                $item['limit_text'] = app()->make(\app\common\repositories\meishida\MeishidaPurchaseLimitRepository::class)
                    ->textForProduct($item['product'] ?? [], (string)($item['product_attr_unique'] ?? ''));
            }
            $arr[$item['mer_id']]['list'][] = $item;
        }
        $list = array_values($arr);
        return $list;
    }

    /**
     * 判断购物车项是否为次卡/年卡商品。
     *
     * 下单链路里只有普通商品类型下的服务卡才走次卡/年卡校验和配送方式转换。
     * 秒杀、拼团、预售等活动商品即使带有类似字段，也不能进入这条权益发放流程。
     *
     * @param mixed $cart 购物车项。
     */
    protected function isServiceCardCart($cart): bool
    {
        return (int)($cart['product_type'] ?? -1) === ProductRepository::PRODUCT_TYPE_NORMAL
            && (int)($cart['product']['type'] ?? ProductRepository::DEFINE_TYPE_ENTITY) === ProductRepository::DEFINE_TYPE_SERVICE_CARD;
    }

    /**
     * 校验购物车项是否满足次卡/年卡下单条件。
     *
     * 次卡/年卡只允许作为普通商品下单，不参与秒杀、拼团等活动流程。
     * 这里同时校验商品上下架、SKU 库存、规则存在和固定有效期是否已结束。
     * 该校验会在确认订单和创建订单两个阶段执行，避免确认页之后规则被改坏仍能下单。
     *
     * @param mixed $cart 购物车项。
     */
    protected function assertServiceCardCart($cart): void
    {
        if ((int)($cart['product']['product_type'] ?? -1) !== ProductRepository::PRODUCT_TYPE_NORMAL) {
            throw new ValidateException('次卡/年卡必须使用普通商品下单');
        }
        if ((int)($cart['product']['is_show'] ?? 0) !== 1 || (int)($cart['product']['is_used'] ?? 0) !== 1) {
            throw new ValidateException('商品已下架');
        }
        if ((int)($cart['productAttr']['stock'] ?? 0) < (int)$cart['cart_num']) {
            throw new ValidateException('库存不足');
        }

        $rule = $this->resolveServiceCardRule($cart);
        if ($this->isServiceCardRuleExpired($rule)) {
            throw new ValidateException('次卡/年卡有效期已结束');
        }
    }

    /**
     * 为次卡/年卡购物车项补充规则快照和服务方式信息。
     *
     * 确认订单页需要展示 card_rule、service_type 等信息，创建订单时也会把这些内容写入 cart_info。
     * 后续发卡会从订单商品 cart_info 读取下单时的 SKU 与规则，避免商品编辑后影响历史订单。
     *
     * @param mixed $cart 购物车项，按引用写入规则展示字段。
     */
    protected function prepareServiceCardCart(&$cart): void
    {
        $rule = $this->resolveServiceCardRule($cart);
        if ($this->isServiceCardRuleExpired($rule)) {
            throw new ValidateException('次卡/年卡有效期已结束');
        }

        $ruleData = app()->make(ProductRepository::class)->formatProductCardRule($rule->toArray());
        $serviceType = (int)($ruleData['service_type'] ?? StoreProductCardRuleRepository::SERVICE_TYPE_STORE);
        if (!in_array($serviceType, StoreProductCardRuleRepository::SERVICE_TYPES, true)) {
            $serviceType = StoreProductCardRuleRepository::SERVICE_TYPE_STORE;
        }
        $serviceTypeLabel = StoreProductCardRuleRepository::SERVICE_TYPE_LABELS[$serviceType] ?? '';
        $ruleData['service_type'] = $serviceType;
        $ruleData['service_type_label'] = $serviceTypeLabel;
        $ruleData['service_type_text'] = $serviceTypeLabel;

        $cart['productAttr']['card_rule'] = $ruleData;
        $cart['productAttr']['service_type'] = $serviceType;
        $cart['productAttr']['service_type_label'] = $serviceTypeLabel;
        $cart['service_type'] = $serviceType;
        $cart['service_type_label'] = $serviceTypeLabel;
    }

    /**
     * 查找购物车 SKU 对应的启用次卡/年卡规则。
     *
     * 规则必须按商户、商品、SKU 精确命中。优先使用 value_id，兼容 unique 兜底。
     * 找不到规则说明该 SKU 没有可售权益配置，不能继续下单。
     *
     * @param mixed $cart 购物车项。
     * @return mixed
     */
    protected function resolveServiceCardRule($cart)
    {
        $rule = app()->make(StoreProductCardRuleRepository::class)->getEnabledRule(
            (int)$cart['mer_id'],
            (int)$cart['product_id'],
            (int)($cart['productAttr']['value_id'] ?? 0),
            (string)($cart['productAttr']['unique'] ?? '')
        );
        if (!$rule) {
            throw new ValidateException('次卡/年卡规格规则不存在');
        }

        return $rule;
    }

    /**
     * 按自然日判断固定有效期规则是否过期。
     *
     * 结束日期当天仍可购买，避免 DATE 值被当作当天 00:00:00 而提前过期。
     */
    protected function isServiceCardRuleExpired($rule): bool
    {
        if ((int)$rule['validity_type'] !== StoreProductCardRuleRepository::VALIDITY_TYPE_DATE_RANGE
            || !$rule['valid_end_time']
        ) {
            return false;
        }

        $endTime = strtotime((string)$rule['valid_end_time']);

        return $endTime && date('Y-m-d', $endTime) < date('Y-m-d');
    }

    /**
     * 将次卡/年卡规则的服务方式转换为订单配送能力。
     *
     * 到店服务对应自提/到店核销；上门服务对应配送地址流程；
     * 次卡/年卡不走普通快递或同城配送，因此第三个返回值固定为 false。
     *
     * @param mixed $cart 购物车项。
     * @return array [支持到店, 支持上门, 支持同城]
     */
    protected function serviceCardDeliveryAbility($cart): array
    {
        $serviceType = (int)($cart['service_type'] ?? $cart['productAttr']['card_rule']['service_type'] ?? StoreProductCardRuleRepository::SERVICE_TYPE_STORE);
        if (!in_array($serviceType, StoreProductCardRuleRepository::SERVICE_TYPES, true)) {
            $serviceType = StoreProductCardRuleRepository::SERVICE_TYPE_STORE;
        }

        return [
            in_array($serviceType, [StoreProductCardRuleRepository::SERVICE_TYPE_STORE, StoreProductCardRuleRepository::SERVICE_TYPE_BOTH], true),
            in_array($serviceType, [StoreProductCardRuleRepository::SERVICE_TYPE_HOME, StoreProductCardRuleRepository::SERVICE_TYPE_BOTH], true),
            false,
        ];
    }

    /**
     * 汇总商户维度的次卡/年卡服务方式信息。
     *
     * 同一商户订单中如果所有卡服务方式一致，就回传 service_type 供前端展示；
     * 如果混合了不同服务方式，只保留用户本次选择的 selected_service_type。
     * selected_service_type 由确认订单页选择的到店/上门结果推导，用于创建订单时决定 order_type。
     *
     * @param array $merchantCart 单个商户下的购物车集合。
     * @param bool $isTake 用户本次是否选择到店服务。
     * @return array
     */
    protected function serviceCardMerchantInfo(array $merchantCart, bool $isTake): array
    {
        $serviceType = 0;
        foreach ($merchantCart['list'] as $cart) {
            $cartServiceType = (int)($cart['service_type'] ?? $cart['productAttr']['card_rule']['service_type'] ?? 0);
            if (!$cartServiceType) {
                continue;
            }
            if ($serviceType === 0) {
                $serviceType = $cartServiceType;
            } else if ($serviceType !== $cartServiceType) {
                $serviceType = 0;
                break;
            }
        }

        $selectedServiceType = $isTake
            ? StoreProductCardRuleRepository::SERVICE_TYPE_STORE
            : StoreProductCardRuleRepository::SERVICE_TYPE_HOME;
        $info = [
            'selected_service_type' => $selectedServiceType,
            'selected_service_type_label' => StoreProductCardRuleRepository::SERVICE_TYPE_LABELS[$selectedServiceType] ?? '',
        ];

        if ($serviceType > 0) {
            $info['service_type'] = $serviceType;
            $info['service_type_label'] = StoreProductCardRuleRepository::SERVICE_TYPE_LABELS[$serviceType] ?? '';
        }

        return $info;
    }

    /**
     * 构建次卡/年卡订单级服务信息。
     *
     * v2 下单最终需要把 selected_service_type 转成订单字段：
     * 到店服务：order_type = 1，isTake = true，不需要收货地址；
     * 上门服务：order_type = 0，isTake = false，同样不允许走普通物流配送。
     *
     * @param array $merchantCartList 按商户分组后的购物车数据。
     * @return array
     */
    protected function serviceCardOrderInfo(array $merchantCartList): array
    {
        foreach ($merchantCartList as $merchantCart) {
            if (!isset($merchantCart['selected_service_type'])) {
                continue;
            }

            $selectedServiceType = (int)$merchantCart['selected_service_type'];
            return [
                'service_type' => (int)($merchantCart['service_type'] ?? 0),
                'service_type_label' => (string)($merchantCart['service_type_label'] ?? ''),
                'selected_service_type' => $selectedServiceType,
                'selected_service_type_label' => (string)($merchantCart['selected_service_type_label'] ?? ''),
                'delivery_order_type' => $selectedServiceType === StoreProductCardRuleRepository::SERVICE_TYPE_STORE ? 1 : 0,
                'isTake' => $selectedServiceType === StoreProductCardRuleRepository::SERVICE_TYPE_STORE,
                'allow_address' => false,
            ];
        }

        return [];
    }

    /**
     * 校验预约商品在预约日期的库存是否充足
     * @param array $cart 购物车商品数据（含 product_id、reservation_id、reservation_date、cart_num）
     * @return bool 预约库存充足返回true，否则返回false
     */
    public function validateReservation($cart)
    {
        $valueReservationRepository = app()->make(ProductAttrValueReservationRepository::class);
        $val = $valueReservationRepository->validateStock($cart['product_id'], $cart['reservation_id'], $cart['reservation_date'], $cart['cart_num']);
        return $val === false ? false : true;
    }

    const RANGE_TYPE_METHOD = [
        1 => 'checkRadius',
        2 => 'checkRegion',
        3 => 'checkFence',
    ];
    /**
     * 检查同城配送范围
     *
     * @param array $merchantCart
     * @param array $address
     * @return boolean
     */
    protected function checkCityTake(array $merchantCart, array $address) : bool
    {
        $deliveryStationRepository = app()->make(DeliveryStationRepository::class);
        $deliveryStation = $deliveryStationRepository->deliveryStationInfo($merchantCart['take_id'], $merchantCart['mer_id']);

        $checkMethod = self::RANGE_TYPE_METHOD[$deliveryStation['range_type']];
        return $deliveryStationRepository->$checkMethod($address, $deliveryStation);
    }
    /**
     * 同城配送费用计算
     *
     * @param float $totalPrice
     * @param array $merchantCart
     * @param array $address
     * @param string|null $deliveryTime
     * @return array [配送费, 配送站点类型, 结算配送费, 配送服务费, 生效的配送配置]
     */
    protected function getDeliveryFee(float $totalPrice, $merchantCart, $address, ?string $deliveryTime = null, ?string $deliveryDate = null) : array
    {
        // 计算重量
        $totalWeight = 0;
        foreach($merchantCart['list'] as $item) {
            $totalWeight += $item['productAttr']['weight'] * $item['cart_num'];
        }
        $deliveryConfigRepository = app()->make(DeliveryConfigRepository::class);
        $deliverySettings = $deliveryConfigRepository->getDeliveryConfig($merchantCart['mer_id']);
        $deliveryStation = app()->make(DeliveryStationRepository::class)->deliveryStationInfo(
            $merchantCart['take_id'],
            $merchantCart['mer_id']
        );
        $isPlatformDelivery = (int)$deliveryStation['type'] === DeliveryStation::TYPE_PLATFORM;
        if ($isPlatformDelivery) {
            if ((int)systemConfig('platform_delivery_status') !== 1) {
                throw new ValidateException('平台配送暂未开启，请切换其他配送方式');
            }
            $deliverySettings = $deliveryConfigRepository->getDeliveryConfig(0);
            // getDeliveryConfig 返回模型对象，平台计费统一转为数组
            if (is_object($deliverySettings) && method_exists($deliverySettings, 'toArray')) {
                $deliverySettings = $deliverySettings->toArray();
            }
        }
        if (!$deliverySettings) {
            $deliveryName = $isPlatformDelivery ? '平台' : '商户：【' . $merchantCart['mer_name'] . '】';
            throw new ValidateException($deliveryName . '未设置配送费用信息，无法计算配送费，请切换其他配送方式');
        }
        $deliveryName = $isPlatformDelivery ? '平台配送' : '商户：【' . $merchantCart['mer_name'] . '】';

        // 每食达同城计费（2026-12-08 口径）：
        // 用户端 1 件 3.5 元、2 件起免；邮政成本 7 元起步/3 件，超 3 件每件 +1 元；缺口=成本-用户实付（商户承担）。
        if ($isPlatformDelivery) {
            $cityRule = app()->make(\app\common\repositories\meishida\CityDeliveryRuleRepository::class)->get();
            $this->validatePlatformCityDelivery($deliveryStation, $address, $deliverySettings, $cityRule, $totalPrice, $deliveryTime, $deliveryDate);
            $itemCount = 0;
            foreach ($merchantCart['list'] as $item) {
                // 每食达 1.0.269 v2：拿样商品不计件数、不计同城运费；普通商品按原规则（1 件 ¥3.5 / 满 2 件免）
                if (!empty($item['is_sample'])) continue;
                $itemCount += (int)$item['cart_num'];
            }
            $postalCount = max(1, $itemCount);
            $userFee = ($itemCount === 0 || $itemCount >= $cityRule['free_count']) ? 0.00 : $cityRule['user_fee'];
            $postalCost = $cityRule['postal_base_cost'] + max(0, $postalCount - $cityRule['postal_base_count']) * $cityRule['postal_step_cost'];
            $serviceFee = bcmul(bcdiv((string)$deliverySettings['commission_rate'], '100', 2), (string)$postalCost, 2);
            return [(float)$userFee, DeliveryStation::TYPE_PLATFORM, (float)$postalCost, $serviceFee, $deliverySettings];
        }

        // 是否到达起送价
        if ($totalPrice < $deliverySettings['min_delivery_amount']) {
            throw new ValidateException($deliveryName . '订单金额不能低于起送价，起送价：¥' . $deliverySettings['min_delivery_amount']);
        }
        $deliveryFee = $deliveryConfigRepository->deliveryFee(
            $merchantCart['take_id'],
            $totalWeight,
            $deliverySettings->toArray(),
            $address->toArray(),
            $merchantCart['mer_id'],
            $deliveryTime
        );
        $serviceFee = bcmul(bcdiv($deliverySettings['commission_rate'], 100, 2), $deliveryFee, 2);
        // 包邮金额为 0 表示未启用包邮；达到有效包邮金额时仍保留实际配送成本用于结算。
        if ((float)$deliverySettings['free_shipping_amount'] > 0
            && $totalPrice >= $deliverySettings['free_shipping_amount']
        ) {
            return [0, (int)$deliveryStation['type'], $deliveryFee, $serviceFee, $deliverySettings];
        }
        return [$deliveryFee, (int)$deliveryStation['type'], $deliveryFee, $serviceFee, $deliverySettings];
    }

    /**
     * 1.0.269 · create 时权威重校验同城截单/班次窗口（截单边界竞态 P2）
     *
     * 背景：v2CreateOrder 读取 check 阶段缓存的 orderInfo（价格/运费/city_take 等），原逻辑只比对前端回传的
     * city_takes 与缓存逐字段一致，不再按 create 时刻判定截单窗口。若 check 发生在截单点之前（07:59:5x / 12:59:5x）
     * 而 create 落在截单点之后（08:00:0x / 13:00:0x），或 check→create 之间最新配置变化（cutoff/时段/双班开关），
     * 就可能生成班次已关闭的订单。check 结果仅用于展示，create 以服务端当前时间 + 最新配置为准。
     *
     * 口径：
     *  - 仅校验平台同城订单（order.city_delivery_type === DeliveryStation::TYPE_PLATFORM=3）；
     *    商户自配送 / B3（type != 3）跳过，避免与 B3 单班口径交叉。
     *  - 使用缓存 order.city_take[mer_id] 的 date/time（进入本方法前已与前端回传 city_takes 逐字段比对一致）。
     *  - 时间取 date('Y-m-d H:i')：HH:MM 截单点按整分钟判定，07:59:59→07:59（早班）、08:00:00→08:00（午班）、
     *    12:59:59→12:59（午班）、13:00:00→13:00（已截单），与 08:00/13:00 整点切班语义一致。
     *  - 规则每次现读 CityDeliveryRuleRepository::get()（含 msd_city_shift2_enabled 开关、时段、两截单点）。
     *  - 不满足时用原口径明确文案抛 ValidateException（不产生错误班次单）；正常时段行为/运费/文案不变。
     *  - 与 validatePlatformCityDelivery() 共用 CityDeliveryRuleRepository::validateCityWindow()，判定只有一处真源。
     *
     * @param array       $merchantCartList 缓存 orderInfo['order']（按商户分组，含 order.city_take / isCityTake / city_delivery_type）
     * @param string|null $now              仅测试可注入（'Y-m-d H:i' 或 'Y-m-d H:i:s'）；运行时 null → date('Y-m-d H:i')
     * @param array|null  $cityRule         仅测试可注入；运行时 null → 现读 CityDeliveryRuleRepository::get()
     */
    protected function assertCityDeliveryWindowAtCreate(array $merchantCartList, ?string $now = null, ?array $cityRule = null): void
    {
        $rule = $cityRule;
        $nowStr = $now ?? date('Y-m-d H:i');
        foreach ($merchantCartList as $merchantCart) {
            $order = (array)($merchantCart['order'] ?? []);
            if (empty($order['isCityTake'])) {
                continue;
            }
            if ((int)($order['city_delivery_type'] ?? 0) !== DeliveryStation::TYPE_PLATFORM) {
                // 商户自配送 / B3（非平台站）不套用平台截单/双班窗口
                continue;
            }
            if ($rule === null) {
                $rule = app()->make(\app\common\repositories\meishida\CityDeliveryRuleRepository::class)->get();
            }
            $merId = (int)($merchantCart['mer_id'] ?? 0);
            $cachedTake = (array)($order['city_take'][$merId] ?? []);
            $error = \app\common\repositories\meishida\CityDeliveryRuleRepository::validateCityWindow(
                (string)($cachedTake['time'] ?? ''),
                $cachedTake['date'] ?? null,
                $rule,
                $nowStr
            );
            if ($error !== null) {
                throw new ValidateException($error);
            }
        }
    }

    /**
     * 5.4 平台同城下单校验：城市 / 半径 / 起送价 / 截单 / 时段
     * 1.0.267 及以前（second_shift_enabled=0）：每天 08:00 截单（单班）；08:00 前下单当天送达，超过 08:00 顺延次日。
     * 1.0.268 双截单（second_shift_enabled=1）：每天 08:00、13:00 两次截单；08:00 前下单当日送达（早班），
     *   08:00-13:00 下单当日送达（午班），超过 13:00 次日送达；具体窗口与文案见 CityDeliveryRuleRepository::validateSecondShiftWindow()。
     * 开关=0 时保持旧逻辑（老结算页兼容）；开关=1 时走双截单纯函数校验。
     * 1.0.269：双截单/旧单截单统一由 CityDeliveryRuleRepository::validateCityWindow() 分发，文案与边界判定不变；
     *   create 时另经 assertCityDeliveryWindowAtCreate() 用同一入口 + 服务端当前时间 + 最新配置权威重校验。
     *
     * @param string|null $now 仅测试可注入（'Y-m-d H:i'）；运行时为 null → date('Y-m-d H:i')（服务器本地时间，与旧逻辑一致）
     */
    protected function validatePlatformCityDelivery(array $station, $address, array $deliverySettings, array $cityRule, float $totalPrice, ?string $deliveryTime, ?string $deliveryDate, ?string $now = null): void
    {
        $addressArr = is_array($address) ? $address : (method_exists($address, 'toArray') ? $address->toArray() : []);
        $addressCity = (string)($addressArr['city'] ?? '');
        $stationCity = (string)($station['city_name'] ?? '');
        if ($stationCity !== '' && $addressCity !== ''
            && mb_strpos($addressCity, $stationCity) === false
            && mb_strpos($stationCity, $addressCity) === false) {
            throw new ValidateException('收货地址不在平台同城配送范围（' . $stationCity . '）');
        }

        $lat = (float)($addressArr['latitude'] ?? 0);
        $lng = (float)($addressArr['longitude'] ?? 0);
        $stationLat = (float)($station['lat'] ?? 0);
        $stationLng = (float)($station['lng'] ?? 0);
        // 平台规则 radius 为唯一口径；站点 radius 仅作历史兜底
        $radius = (float)($cityRule['radius'] ?? 0) ?: (float)($station['radius'] ?? 0);
        if ($lat > 0 && $lng > 0 && $stationLat > 0 && $stationLng > 0 && $radius > 0) {
            $distance = $this->distanceKm($lat, $lng, $stationLat, $stationLng);
            if ($distance > $radius) {
                throw new ValidateException('收货地址超出平台配送范围（' . $radius . ' 公里，当前约 ' . round($distance, 1) . ' 公里）');
            }
        }

        if ($totalPrice < (float)$deliverySettings['min_delivery_amount']) {
            throw new ValidateException('订单金额不能低于起送价：¥' . $deliverySettings['min_delivery_amount']);
        }

        if ($deliveryTime) {
            $now = $now ?? date('Y-m-d H:i');
            // 1.0.269：双截单（validateSecondShiftWindow）/ 旧单截单（validateSingleShiftWindow）统一入口，
            // 与 create 时权威重校验共用同一真源；旧逻辑判定顺序、边界（08:00 整点 > 才拒）与文案逐字保留。
            $error = \app\common\repositories\meishida\CityDeliveryRuleRepository::validateCityWindow(
                (string)$deliveryTime,
                $deliveryDate,
                $cityRule,
                $now
            );
            if ($error !== null) {
                throw new ValidateException($error);
            }
        }
    }

    /** 两坐标间球面距离（公里） */
    protected function distanceKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $earth = 6371;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) * sin($dLat / 2)
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) * sin($dLng / 2);
        return $earth * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }
    /**
     * 检查上门服务是否在商品支持范围内
     *
     * @param int $merId
     * @param array $address
     * @return boolean
     */
    protected function checkHomeServiceRange(int $merId, array $address) : bool
    {
        return app()->make(ProductReservationRepository::class)->checkRangeByType($merId, $address);
    }

    /**
     * D-535：满减可参与明细
     * 仅普通商品（product_type=0），排除拿样活动商品副本；基数=商品实付（不含运费）
     */
    private function promotionEligibleItems(array $merchantCartList): array
    {
        $productIds = [];
        foreach ($merchantCartList as $merchantCart) {
            foreach ($merchantCart['list'] as $cart) {
                if ((int)($cart['product_type'] ?? 0) === 0) {
                    $productIds[(int)$cart['product_id']] = true;
                }
            }
        }
        $sampleProductIds = [];
        if ($productIds) {
            $sampleProductIds = array_map('intval', Db::name('meishida_sample_activity')
                ->whereIn('sample_product_id', array_keys($productIds))
                ->where('status', 1)
                ->where('is_del', 0)
                ->column('sample_product_id'));
        }
        $items = [];
        foreach ($merchantCartList as $merchantCart) {
            foreach ($merchantCart['list'] as $cart) {
                if ((int)($cart['product_type'] ?? 0) !== 0) continue;
                $productId = (int)$cart['product_id'];
                if (in_array($productId, $sampleProductIds, true)) continue;
                $amount = (string)$cart['true_price'];
                if (bccomp($amount, '0', 2) <= 0) continue;
                $items[] = [
                    'cart_id' => (int)$cart['cart_id'],
                    'product_id' => $productId,
                    'sku' => (string)($cart['productAttr']['unique'] ?? ''),
                    'num' => (int)$cart['cart_num'],
                    'amount' => $amount,
                ];
            }
        }
        return $items;
    }

    // ==================================================================
    // 多件优惠（阶梯价）vs 平台券「取最优不叠加」+ 毛利保护（送券方案 A，2026-12-14）
    //   方案 A：商品按阶梯价（productAttr.price，按数量命中档位）成交、不用券；
    //   方案 B：商品按原价（productAttr.base_unit_price，同口径 qty=1 档）成交、用平台券。
    //   仅普通商品订单生效；活动/预售/会员价/商户券场景 enabled=false，保持既有逻辑。
    // ==================================================================

    /**
     * 多件优惠两方案金额汇总（订单级）
     * @return array{enabled:bool,base_total:string,tier_total:string,tier_discount:string}
     */
    private function multiBuyTotals(array $merchantCartList): array
    {
        $enabled = true;
        $baseTotal = '0.00';
        $tierTotal = '0.00';
        foreach ($merchantCartList as $merchantCart) {
            // 商户券/会员价/SVIP 场景保持既有逻辑（本次不纳入取最优，避免影响存量口径）
            if (bccomp((string)($merchantCart['order']['coupon_price'] ?? 0), '0', 2) !== 0
                || !empty($merchantCart['order']['useCouponIds'])
                || bccomp((string)($merchantCart['order']['svip_discount'] ?? 0), '0', 2) !== 0
                || bccomp((string)($merchantCart['order']['merchant_member_discount_price'] ?? 0), '0', 2) !== 0
                || !empty($merchantCart['order']['use_svip'])) {
                $enabled = false;
            }
            foreach ($merchantCart['list'] as $cart) {
                if ((int)($cart['product_type'] ?? 0) !== 0) {
                    $enabled = false;
                    continue;
                }
                if (bccomp((string)($cart['svip_discount'] ?? 0), '0', 2) !== 0
                    || bccomp((string)($cart['merchant_member_discount_price'] ?? 0), '0', 2) !== 0
                    || !empty($cart['productAttr']['show_svip_price'])
                    || !empty($cart['productAttr']['show_merchant_member_price'])) {
                    $enabled = false;
                }
                $num = max(1, (int)($cart['cart_num'] ?? 1));
                $tierUnit = (float)($cart['productAttr']['price'] ?? 0);
                $baseUnit = (float)($cart['productAttr']['base_unit_price'] ?? 0);
                if ($baseUnit <= 0) $baseUnit = $tierUnit;
                $tierTotal = bcadd($tierTotal, bcmul((string)$tierUnit, (string)$num, 2), 2);
                $baseTotal = bcadd($baseTotal, bcmul((string)$baseUnit, (string)$num, 2), 2);
            }
        }
        $tierDiscount = bcsub($baseTotal, $tierTotal, 2);
        if (bccomp($tierDiscount, '0', 2) < 0) $tierDiscount = '0.00';
        return [
            'enabled' => $enabled,
            'base_total' => $baseTotal,
            'tier_total' => $tierTotal,
            'tier_discount' => $tierDiscount,
        ];
    }

    /**
     * 毛利保护估算（方案 B：原价−券）
     * G_est = 商品金额（原价合计） − ΣSKU供货成本 − 成本模块（配送/打包/其他） − 订单级自定义成本（下单时按 0）
     * 口径对齐 MeishidaProfitV2CalcRepository::buildContext：
     *   成本 = store_product_attr_value.cost → store_product.cost（缺成本按 0=不额外保护）；
     *   成本模块 = CostTemplateRepository（按件项 + 订单级默认配送 7 元/单、超含件数每件 +1 元）；
     *   订单级自定义成本（order_cost_detail）在下单时尚未录入，按 0。
     * 券额上限 = floor(0.5 × G_est)，且保证券后 G_est > 0（G_est≤0 时上限 0=不可用券）。
     * @return array{g_est:string,cap:string,cost_total:string,cost_module_total:string}
     */
    private function multiBuyMargin(array $merchantCartList, string $baseTotal): array
    {
        $costTotal = '0.00';
        $moduleTotal = '0.00';
        try {
            $costTpl = app()->make(\app\common\repositories\meishida\CostTemplateRepository::class);
        } catch (\Throwable $e) {
            $costTpl = null;
        }
        foreach ($merchantCartList as $merchantCart) {
            $merId = (int)($merchantCart['mer_id'] ?? 0);
            $totalQty = 0;
            $lines = [];
            foreach ($merchantCart['list'] as $cart) {
                $num = max(1, (int)($cart['cart_num'] ?? 1));
                $totalQty += $num;
                $cost = (float)($cart['cost_price'] ?? ($cart['productAttr']['cost'] ?? 0));
                $costTotal = bcadd($costTotal, bcmul((string)$cost, (string)$num, 2), 2);
                $lines[] = [
                    'product_id' => (int)($cart['product_id'] ?? 0),
                    'sku' => (string)($cart['productAttr']['unique'] ?? ''),
                    'num' => $num,
                ];
            }
            if (!$lines || !$costTpl) continue;
            try {
                $hasExplicitDelivery = false;
                foreach ($lines as $line) {
                    $cm = $costTpl->resolve($merId, $line['product_id'], $line['sku'], $line['num']);
                    $moduleTotal = bcadd($moduleTotal, (string)round((float)($cm['amount'] ?? 0), 2), 2);
                    foreach (($cm['items'] ?? []) as $it) {
                        if ((string)($it['type'] ?? '') === 'delivery') $hasExplicitDelivery = true;
                    }
                }
                $orderCost = $costTpl->resolveOrderLevel($merId, max(1, $totalQty), $hasExplicitDelivery);
                $moduleTotal = bcadd($moduleTotal, (string)round((float)($orderCost['amount'] ?? 0), 2), 2);
            } catch (\Throwable $e) {
                // 成本模块缺失/异常：按 0 兜底（与分润引擎一致；保护退化为按券面，仍受 G>0 约束）
            }
        }
        $gCents = $this->moneyToCents($baseTotal) - $this->moneyToCents($costTotal) - $this->moneyToCents($moduleTotal);
        // floor(0.5 × G)：按分取整，券后 G = G − cap ≥ ceil(0.5×G) > 0（G>0 时严格成立）
        $capCents = $gCents > 0 ? intdiv($gCents, 2) : 0;
        return [
            'g_est' => number_format($gCents / 100, 2, '.', ''),
            'cap' => number_format($capCents / 100, 2, '.', ''),
            'cost_total' => $costTotal,
            'cost_module_total' => $moduleTotal,
        ];
    }

    /**
     * 方案 B 生效：普通商品行从阶梯价切回原价（qty=1 原价），同步行/商户金额与取价快照。
     * 仅当 multiBuyTotals.enabled=true 且已决定「券更优」时调用（商户券/SVIP/会员价已由 enabled 守卫排除）。
     */
    private function applyMultiBuyCouponPlan(array &$merchantCartList): void
    {
        foreach ($merchantCartList as &$merchantCart) {
            $merBase = '0.00';
            foreach ($merchantCart['list'] as &$cart) {
                $pa = $cart['productAttr'] ?? [];
                $tierUnit = (float)($pa['price'] ?? 0);
                $baseUnit = (float)($pa['base_unit_price'] ?? 0);
                if ($baseUnit <= 0) $baseUnit = $tierUnit;
                $num = max(1, (int)($cart['cart_num'] ?? 1));
                $merBase = bcadd($merBase, bcmul((string)$baseUnit, (string)$num, 2), 2);
                if ((int)($cart['product_type'] ?? 0) !== 0) continue;
                if ($baseUnit <= 0 || bccomp((string)$baseUnit, (string)$tierUnit, 2) === 0) continue;
                $newLine = bcmul((string)$baseUnit, (string)$num, 2);
                $cart['productAttr']['tier_price_before_waive'] = $tierUnit;
                $cart['productAttr']['multi_buy_waived'] = 1;
                $cart['productAttr']['price'] = $baseUnit;
                $cart['productAttr']['price_raw'] = $baseUnit;
                if (isset($cart['productAttr']['tier_snapshot']) && is_array($cart['productAttr']['tier_snapshot'])) {
                    $snap = $cart['productAttr']['tier_snapshot'];
                    $origTierMinQty = (int)($snap['tier_type'] ?? 0);
                    $snap['unit_price'] = $baseUnit;
                    $baseMinQty = (int)($cart['productAttr']['base_tier_min_qty'] ?? 0);
                    if ($baseMinQty > 0 || (string)($cart['productAttr']['base_price_source'] ?? '') === 'tier') {
                        $snap['tier_type'] = $baseMinQty;
                    }
                    $snap['multi_buy'] = [
                        'applied' => false,
                        'winner' => 'coupon',
                        'tier_min_qty' => $origTierMinQty,
                        'tier_unit_price' => $tierUnit,
                        'base_unit_price' => $baseUnit,
                    ];
                    $cart['productAttr']['tier_snapshot'] = $snap;
                }
                $cart['total_price'] = $newLine;
                $cart['allow_price'] = $newLine;
                $cart['true_price'] = $newLine;
            }
            unset($cart);
            // 商户级合计切回原价合计（与多件优惠合计同口径）
            $merchantCart['order']['total_price'] = $merBase;
            $merchantCart['order']['valid_total_price'] = $merBase;
            $merchantCart['order']['true_price'] = $merBase;
        }
        unset($merchantCart);
    }

    /** 金额（元，2 位小数串）→ 整数分 */
    private function moneyToCents(string $amount): int
    {
        return (int)round((float)$amount * 100);
    }

    /**
     * 「券与多件优惠取最优不叠加」开关（msd_coupon_stack_opt）
     * 1=启用（缺配置行按启用，保证默认行为）；0=关闭，回退到旧的「阶梯价 + 券叠加」逻辑。
     * 兜底：配置表/读取异常按启用处理（与默认语义一致），避免因配置异常把规则静默关掉。
     */
    private function couponStackOptEnabled(): bool
    {
        try {
            // 直接读表（不经仓储实例缓存）：Swoole 常驻/CLI 长进程内后台改开关后下一单立即生效，
            // 回滚时把开关置 0 也无需清进程缓存（与 msd_profit_v2_enabled 开关同口径）。
            $row = Db::name('meishida_commission_config')
                ->where('config_key', 'msd_coupon_stack_opt')
                ->where('status', 1)
                ->find();
            if (!$row) return true;
            return (int)$row['value'] === 1;
        } catch (\Throwable $e) {
            return true;
        }
    }

    /**
     * D-509：是否为拿样活动商品副本（拿样价不参与客户档位价、不按 0 元价拦截）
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

    /**
     * 每食达 1.0.269 v2（免费拿样履约）：识别购物车中的拿样商品副本与普通商品
     * @return array{has:bool,only:bool,mer_ids:array,sample_num:int,normal_num:int}
     */
    protected function resolveSampleOrderRules(array $merchantCartList): array
    {
        $sampleRows = 0;
        $normalRows = 0;
        $sampleNum = 0;
        $normalNum = 0;
        $merIds = [];
        foreach ($merchantCartList as $merchantCart) {
            foreach (($merchantCart['list'] ?? []) as $cart) {
                $pid = (int)($cart['product_id'] ?? ($cart['product']['product_id'] ?? 0));
                $num = (int)($cart['cart_num'] ?? 0);
                if ($pid > 0 && $this->isSampleProduct($pid)) {
                    $sampleRows++;
                    $sampleNum += $num;
                    $merIds[(int)($merchantCart['mer_id'] ?? 0)] = true;
                } else {
                    $normalRows++;
                    $normalNum += $num;
                }
            }
        }
        return [
            'has' => $sampleRows > 0,
            'only' => $sampleRows > 0 && $normalRows === 0,
            'mer_ids' => array_keys($merIds),
            'sample_num' => $sampleNum,
            'normal_num' => $normalNum,
        ];
    }

    /**
     * 每食达 1.0.269 v2（免费拿样·商户地址自提）：冻结自提点信息（商户名称/地址/电话/联系人）
     * 写入 order.merchant_take_info / city_take；不新增表/字段、不依赖提货点/运营配置。
     */
    protected function selfPickupTakeInfo(array $merchantCart): array
    {
        $merId = (int)($merchantCart['mer_id'] ?? 0);
        if ($merId <= 0) return [];
        $mer = Db::name('merchant')->where('mer_id', $merId)->field('mer_id,mer_name,real_name,mer_phone,mer_address')->find();
        if (!$mer) return [];
        return [$merId => [
            'take_id' => 0,
            'self_pickup' => 1,
            'station_name' => (string)($mer['mer_name'] ?? ''),
            'station_address' => (string)($mer['mer_address'] ?? ''),
            'contact_name' => (string)(($mer['real_name'] ?? '') ?: ($mer['mer_name'] ?? '')),
            'phone' => (string)($mer['mer_phone'] ?? ''),
            'remarks' => '到店/仓库自提（免费拿样）',
        ]];
    }

    /** 取当前商户组的自提信息（非自提单返回空数组） */
    protected function selfPickupInfoFromTake(array $merchantCart): array
    {
        $take = $merchantCart['order']['city_take'][(int)($merchantCart['mer_id'] ?? 0)] ?? null;
        return (is_array($take) && !empty($take['self_pickup'])) ? $take : [];
    }
}

