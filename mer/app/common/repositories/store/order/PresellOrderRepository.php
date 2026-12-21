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


use app\common\model\delivery\DeliveryStation;
use app\common\dao\store\order\PresellOrderDao;
use app\common\model\store\order\PresellOrder;
use app\common\model\user\User;
use app\common\repositories\BaseRepository;
use app\common\repositories\store\product\ProductPresellSkuRepository;
use app\common\repositories\store\product\ProductRepository;
use app\common\repositories\system\merchant\FinancialRecordRepository;
use app\common\repositories\system\merchant\MerchantRepository;
use app\common\repositories\user\UserBillRepository;
use app\common\repositories\user\UserMerchantRepository;
use app\common\repositories\user\UserRepository;
use crmeb\jobs\UserBrokerageLevelJob;
use crmeb\services\pay\factory\PresellOrderPayFactory;
use crmeb\services\pay\PayServices;
use think\Exception;
use think\exception\ValidateException;
use think\facade\Db;
use think\facade\Log;
use think\facade\Queue;

/**
 * Class PresellOrderRepository
 * @package app\common\repositories\store\order
 * @author xaboy
 * @day 2020/10/27
 * @mixin PresellOrderDao
 */
class PresellOrderRepository extends BaseRepository
{
    public function __construct(PresellOrderDao $dao)
    {
        $this->dao = $dao;
    }

    /**
     * 创建订单
     *
     * 本函数用于创建一个新的订单。它通过收集用户ID、订单ID、价格以及订单的开始和结束时间，
     * 来构造订单的基本信息。此外，它还会为预售价订单生成一个新的订单号。
     *
     * @param int $uid 用户ID。标识订单所属的用户。
     * @param string $orderId 订单ID。用于唯一标识订单。
     * @param float $price 订单价格。表示订单的总金额。
     * @param int $final_start_time 订单开始时间。表示订单的有效起始时间。
     * @param int $final_end_time 订单结束时间。表示订单的有效结束时间。
     * @return bool|object 返回创建的订单对象或false，如果创建失败。
     */
    public function createOrder($uid, $orderId, $price, $final_start_time, $final_end_time)
    {
        // 通过DAO层创建订单，传入包括用户ID、订单ID、开始时间、结束时间、价格以及预售价订单号等信息。
        return $this->dao->create([
            'uid' => $uid,
            'order_id' => $orderId,
            'final_start_time' => $final_start_time,
            'final_end_time' => $final_end_time,
            'pay_price' => $price,
            'presell_order_sn' => app()->make(StoreOrderRepository::class)->getNewOrderId(StoreOrderRepository::TYPE_SN_PRESELL)
        ]);
    }

    /**
     * 处理预售订单的支付逻辑。
     *
     * 根据支付方式的不同，选择不同的支付处理方式。支持余额支付以及微信、支付宝等第三方支付。
     * 对于移动端支付，会根据支付类型添加App后缀以区分支付渠道。
     * 在支付前，会触发一个事件，允许其他功能模块在支付前进行额外的操作或校验。
     * 根据支付类型和系统配置，选择使用合并支付服务或普通支付服务来生成支付配置。
     *
     * @param string $type 支付方式，可以是余额(balance)、微信(weixin)、支付宝(alipay)等。
     * @param User $user 进行支付的用户对象。
     * @param PresellOrder $order 预售订单对象。
     * @param string $return_url 支付宝支付时的回调URL，可选。
     * @param bool $isApp 是否为APP支付，用于区分微信支付的普通支付和APP支付。
     * @return array 返回包含支付配置和订单ID的信息。
     */
    public function pay($type, User $user, PresellOrder $order, $return_url = '', $isApp = false)
    {
        // 如果是余额支付，则直接调用余额支付方法
        if ($type === 'balance') {
            return $this->payBalance($user, $order);
        }

        // 在支付前触发一个事件，允许其他功能模块进行额外的操作或校验
        event('order.presell.pay.before', compact('order', 'type', 'isApp'));

        $dto = PresellOrderPayFactory::make($type, $user, $order, $return_url, $isApp);
        $config = app()->make(PayServices::class)->pay($dto);

        // 返回支付配置和订单ID，供前端进行支付操作
        return app('json')->status($dto->payType, $config + ['order_id' => $order['presell_order_id']]);
    }


    /**
     * 使用余额支付预售尾款订单。
     *
     * 资金安全（A-P0-02 补遗，与 StoreOrderRepository::payBalance 同一范式）：
     * 余额扣款必须「事务 + 行锁 + 条件更新」，禁止应用层判断后直接 bcsub 覆盖写。
     * 事务内顺序：锁尾款单行 → 锁内复查 paid=0/status=1 → 锁用户行 → 锁内复查余额 →
     *             UPDATE eb_user SET now_money=now_money-? WHERE uid=? AND now_money>=?（affected_rows=1 才继续）
     *             → 写 eb_user_bill → 标记尾款单支付成功（同一事务）。
     * 并发/重复点击：后到事务等在行锁上，读到 paid=1 → 明确报错；余额只够 1 单时只成功 1 单，余额不会为负。
     *
     * @param User $user 当前进行支付的用户对象。
     * @param PresellOrder $order 需要支付的预售价订单对象。
     * @throws ValidateException 如果支付方式未开启或用户余额不足，则抛出验证异常。
     * @return json 返回支付成功的响应。
     */
    public function payBalance(User $user, PresellOrder $order)
    {
        // 检查余额支付是否开启，如果没有开启则抛出异常。
        if (!systemConfig('yue_pay_status'))
            throw new ValidateException('未开启余额支付');

        $uid = (int)$user['uid'];
        $presellOrderId = (int)$order['presell_order_id'];
        $payPrice = (string)$order['pay_price'];
        // 取数据库最新用户做支付前快速失败（非权威判断，权威判断在事务行锁内）
        $freshUser = app()->make(UserRepository::class)->get($uid);
        if (!$freshUser) {
            throw new ValidateException('用户不存在');
        }
        if (bccomp((string)$freshUser['now_money'], $payPrice, 2) === -1)
            throw new ValidateException('余额不足，请更换支付方式');

        // 使用数据库事务来确保支付操作的原子性。
        Db::transaction(function () use ($uid, $presellOrderId) {
            // ① 先锁尾款单行，锁内复查未支付/未失效：防并发、重复点击、与超时取消竞态导致重复扣款
            /** @var PresellOrder|null $lockedPresellOrder */
            $lockedPresellOrder = PresellOrder::getDB()->where('presell_order_id', $presellOrderId)->lock(true)->find();
            if (!$lockedPresellOrder) {
                throw new ValidateException('尾款订单不存在');
            }
            if ((int)$lockedPresellOrder['paid'] === 1) {
                throw new ValidateException('尾款订单已支付，请勿重复支付');
            }
            if (!(int)$lockedPresellOrder['status']) {
                throw new ValidateException('尾款订单已失效');
            }
            // 以锁内单据金额为准，避免事务外的旧快照金额与库中不一致
            $lockedPayPrice = (string)$lockedPresellOrder['pay_price'];

            // ② 再锁用户行（与充值回调/充值退款保持「先单据、后用户」的加锁顺序，避免交叉死锁）
            /** @var User|null $lockedUser */
            $lockedUser = User::getDB()->where('uid', $uid)->lock(true)->find();
            if (!$lockedUser) {
                throw new ValidateException('用户不存在');
            }
            // 锁内复查余额（以数据库最新值为准，不信任事务外的应用层判断）
            if (bccomp((string)$lockedUser['now_money'], $lockedPayPrice, 2) === -1) {
                throw new ValidateException('余额不足，请更换支付方式');
            }
            $balance = bcsub((string)$lockedUser['now_money'], $lockedPayPrice, 2);

            // ③ 条件更新余额：WHERE now_money >= 尾款金额（防并发透支的最后兜底），affected_rows=1 才继续
            $affected = User::getDB()
                ->where('uid', $uid)
                ->where('now_money', '>=', $lockedPayPrice)
                ->dec('now_money', $lockedPayPrice)
                ->update();
            if (bccomp($lockedPayPrice, '0.00', 2) === 1 && $affected !== 1) {
                throw new ValidateException('余额不足，请更换支付方式');
            }

            // ④ 创建用户账单记录（扣款流水与余额、尾款单状态同一事务写入，缺一视为脏数据）
            $userBillRepository = app()->make(UserBillRepository::class);
            /** @var \app\common\model\user\UserBill|null $bill */
            $bill = $userBillRepository->decBill($uid, 'now_money', 'presell', [
                'link_id' => $presellOrderId,
                'status' => 1,
                'title' => '支付预售尾款',
                'number' => $lockedPayPrice,
                'mark' => '余额支付支付' . floatval($lockedPayPrice) . '元购买商品',
                'balance' => $balance
            ]);
            // ④-2 A-P0-06 业务台账第三写（biz_key=presell:{presell_order_id}）
            app()->make(\app\common\repositories\meishida\BalanceLogRepository::class)->writePresellConsume(
                $uid,
                $presellOrderId,
                (string)$lockedPresellOrder['presell_order_sn'],
                $lockedPayPrice,
                (string)$lockedUser['now_money'],
                $balance,
                (int)($bill['bill_id'] ?? 0),
                (int)$lockedPresellOrder['mer_id']
            );

            // ⑤ 标记订单为支付成功（用锁内最新单据对象，内部订单状态/财务记录同事务）
            $this->paySuccess($lockedPresellOrder);
        });

        // 返回支付成功的响应。
        return app('json')->status('success', '余额支付成功', ['order_id' => $presellOrderId]);
    }

    /**
     * 处理预售订单支付成功后的业务逻辑。
     *
     * @param PresellOrder $order 预售订单对象
     * @param int $is_combine 是否为合并支付，0表示正常支付，1表示合并支付
     * @param array $subOrders 子订单数组，包含交易号等信息
     *
     * 此函数在支付成功后，更新订单状态，记录支付信息，并处理相关的财务记录。
     * 同时，它还处理了订单相关的佣金计算和分佣逻辑。
     */
    public function paySuccess(PresellOrder $order, $is_combine = 0, array $subOrders = [])
    {
        $presellOrderId = (int)$order['presell_order_id'];
        // 资金安全（资金安全补遗第二批 A-P0-02d）：本方法同时服务余额支付、微信/支付宝尾款回调、0 元尾款三条入口，
        // 幂等必须收敛在本方法事务内：先锁尾款单行 → 锁内复查 paid=0 → 条件更新 WHERE paid=0（affected_rows=1）
        // → 财务记录 / 商户锁定金 / 分账快照 / 用户累计消费 / SKU 计数全部与「置已支付」同事务写入。
        // 并发或重复回调时后到事务在尾款单行锁上排队，锁内读到 paid=1 → 直接返回，不重复写任何资金台账。
        $processed = Db::transaction(function () use ($is_combine, $order, $subOrders, $presellOrderId) {
            $time = date('Y-m-d H:i:s');
            /** @var PresellOrder|null $lockedPresellOrder */
            $lockedPresellOrder = PresellOrder::getDB()->where('presell_order_id', $presellOrderId)->lock(true)->find();
            if (!$lockedPresellOrder) {
                return false;
            }
            // 锁内幂等：已支付（重复回调/并发回调/余额支付已提交）直接返回，不重复写财务记录/商户锁定金/分账
            if ((int)$lockedPresellOrder['paid'] === 1) {
                return false;
            }
            $order->paid = 1;
            $order->pay_time = $time;
            $update = [
                'paid' => 1,
                'pay_time' => $time,
                'is_combine' => $is_combine,
            ];
            if (isset($subOrders[$order->presell_order_sn])) {
                $order->transaction_id = $subOrders[$order->presell_order_sn]['transaction_id'];
                $update['transaction_id'] = $order->transaction_id;
            }
            $order->is_combine = $is_combine;
            $order->order->status = 0;

            $storeOrderRepository = app()->make(StoreOrderRepository::class);
            if ($order->order->order_type == 1) {
                $order->order->verify_code = $storeOrderRepository->verifyCode();
            }
            if (empty($order->order_sn)) {
                $order->order_sn = $storeOrderRepository->getOrderSn($order->order_id);
            }
            // 条件更新尾款单：WHERE paid=0，affected_rows=1 才代表本次真正入账（幂等最后兜底）
            $affected = PresellOrder::getDB()
                ->where('presell_order_id', $presellOrderId)
                ->where('paid', 0)
                ->update($update);
            if ($affected !== 1) {
                return false;
            }
            $order->order->save();
            //订单记录
            $statusRepository = app()->make(StoreOrderStatusRepository::class);
            $orderStatus = [
                'order_id' => $order->order_id,
                'order_sn' => $order->order_sn,
                'type' => $statusRepository::TYPE_ORDER,
                'change_message' => '订单尾款支付成功',
                'change_type' => $statusRepository::ORDER_STATUS_PRESELL,
            ];
            $i = 1;
            $finance = [];

            $final_price = $order->order->pay_price;
            $order_price = $order->pay_price;
            $pay_price = bcadd($order_price, $final_price, 2);
            $sn = app()->make(FinancialRecordRepository::class)->getSn();

            $finance[] = [
                'order_id' => $order->order_id,
                'order_sn' => $order->presell_order_sn,
                'user_info' => $order->user->nickname,
                'user_id' => $order->uid,
                'financial_type' => 'presell',
                'financial_pm' => 1,
                'type' => 2,
                'number' => $order->pay_price,
                'mer_id' => $order->mer_id,
                'financial_record_sn' => $sn . ($i++),
                'pay_type' => $order->pay_type,
            ];

            $finance[] = [
                'order_id' => $order->order->order_id,
                'order_sn' => $order->order->order_sn,
                'user_info' => $order->user->nickname,
                'user_id' => $order->uid,
                'financial_type' => 'mer_presell',
                'financial_pm' => 1,
                'type' => 0,
                'number' => $pay_price,
                'mer_id' => $order->mer_id,
                'financial_record_sn' => $sn . ($i++),
                'pay_type' => $order->pay_type,
            ];

//            $pay_price = bcsub($pay_price, bcadd($order->order['extension_one'], $order->order['extension_two'], 3), 2);
            if (isset($order->order->orderProduct[0]['cart_info']['presell_extension_one']) && $order->order->orderProduct[0]['cart_info']['presell_extension_one'] > 0) {
                $order_price = bcsub($order_price, $order->order->orderProduct[0]['cart_info']['presell_extension_one'], 2);
            }
            if (isset($order->order->orderProduct[0]['cart_info']['presell_extension_two']) && $order->order->orderProduct[0]['cart_info']['presell_extension_two'] > 0) {
                $order_price = bcsub($order_price, $order->order->orderProduct[0]['cart_info']['presell_extension_two'], 2);
            }
            if (isset($order->order->orderProduct[0]['cart_info']['final_extension_one']) && $order->order->orderProduct[0]['cart_info']['final_extension_one'] > 0) {
                $final_price = bcsub($final_price, $order->order->orderProduct[0]['cart_info']['final_extension_one'], 2);
            }
            if (isset($order->order->orderProduct[0]['cart_info']['final_extension_two']) && $order->order->orderProduct[0]['cart_info']['final_extension_two'] > 0) {
                $final_price = bcsub($final_price, $order->order->orderProduct[0]['cart_info']['final_extension_two'], 2);
            }
            if ($order->order['extension_one'] > 0) {
                $finance[] = [
                    'order_id' => $order->order->order_id,
                    'order_sn' => $order->order->order_sn,
                    'user_info' => $order->user->nickname,
                    'user_id' => $order->uid,
                    'financial_type' => 'brokerage_one',
                    'financial_pm' => 0,
                    'type' => 1,
                    'number' => $order->order['extension_one'],
                    'mer_id' => $order->mer_id,
                    'financial_record_sn' => $sn . ($i++),
                    'pay_type' => $order->pay_type,
                ];
            }

            if ($order->order['extension_two'] > 0) {
                $finance[] = [
                    'order_id' => $order->order->order_id,
                    'order_sn' => $order->order->order_sn,
                    'user_info' => $order->user->nickname,
                    'user_id' => $order->uid,
                    'financial_type' => 'brokerage_two',
                    'financial_pm' => 0,
                    'type' => 1,
                    'number' => $order->order['extension_two'],
                    'mer_id' => $order->mer_id,
                    'financial_record_sn' => $sn . ($i++),
                    'pay_type' => $order->pay_type,
                ];
            }
            if ($order->order->commission_rate > 0) {
                $commission_rate = ($order->order->commission_rate / 100);
                $finalRatePrice = bcmul($final_price, $commission_rate, 2);
                $orderRatePrice = bcmul($order_price, $commission_rate, 2);
                $ratePrice = bcadd($finalRatePrice, $orderRatePrice, 2);
                $finance[] = [
                    'order_id' => $order->order->order_id,
                    'order_sn' => $order->order->order_sn,
                    'user_info' => $order->user->nickname,
                    'user_id' => $order->uid,
                    'financial_type' => 'presell_charge',
                    'financial_pm' => 1,
                    'type' => 1,
                    'number' => $ratePrice,
                    'mer_id' => $order->mer_id,
                    'financial_record_sn' => $sn . ($i++),
                    'pay_type' => $order->pay_type,
                ];
//                $pay_price = bcsub($pay_price, $ratePrice, 2);
                $order_price = bcsub($order_price, $orderRatePrice, 2);
                $final_price = bcsub($final_price, $finalRatePrice, 2);
            }
            // 平台配送费在尾款收取，仅从尾款商户结算中剔除一次。
            if ((int)$order->order->city_delivery_type === DeliveryStation::TYPE_PLATFORM
                && !empty($order->order->orderProduct[0]['cart_info']['platform_postage_in_final'])
            ) {
                $order_price = bcsub($order_price, (string)$order->order->pay_postage, 2);
            }
            $finance[] = [
                'order_id' => $order->order->order_id,
                'order_sn' => $order->order->order_sn,
                'user_info' => $order->user->nickname,
                'user_id' => $order->uid,
                'financial_type' => 'presell_true',
                'financial_pm' => 1,
                'type' => 2,
                'number' => bcadd($order_price, $final_price, 2),
                'mer_id' => $order->mer_id,
                'financial_record_sn' => $sn . ($i++),
                'pay_type' => $order->pay_type,
            ];
            if (!$is_combine && $order->pay_type != 7) {
                app()->make(MerchantRepository::class)->addLockMoney($order->mer_id, 'presell', $order->presell_order_id, !$order->order->groupOrder->is_combine ? bcadd($order_price, $final_price, 2) : $order_price);
//                app()->make(MerchantRepository::class)->addMoney($order->mer_id, !$order->order->groupOrder->is_combine ? bcadd($order_price, $final_price, 2) : $order_price);
            } else if (!$order->order->groupOrder->is_combine && $order->pay_type != 7) {
                app()->make(MerchantRepository::class)->addLockMoney($order->mer_id, 'presell', $order->presell_order_id, $final_price);
//                app()->make(MerchantRepository::class)->addMoney($order->mer_id, $final_price);
            }

            if ($is_combine) {
                $storeOrderProfitsharingRepository = app()->make(StoreOrderProfitsharingRepository::class);
                $brokeragePrice = bcadd((string)$order->order->extension_one, (string)$order->order->extension_two, 2);
                $deliveryPrice = (string)($order->order->delivery_service_fee ?: '0');
                $platformPrice = bcsub(
                    (string)$order->pay_price,
                    bcadd($order_price, bcadd($brokeragePrice, $deliveryPrice, 2), 2),
                    2
                );
                if (bccomp($platformPrice, '0', 2) < 0) {
                    $platformPrice = '0.00';
                }
                $rows = $storeOrderProfitsharingRepository->buildProfitsharingRows(
                    $order->order,
                    (int)$is_combine,
                    $storeOrderProfitsharingRepository::PROFITSHARING_TYPE_PRESELL,
                    $platformPrice,
                    $deliveryPrice
                );
                foreach ($rows as &$row) {
                    $row['transaction_id'] = $order->transaction_id ?? '';
                }
                unset($row);
                if ($rows !== []) {
                    $storeOrderProfitsharingRepository->insertAll($rows);
                }
            }
            app()->make(UserRepository::class)->update($order->uid, [
                'pay_price' => Db::raw('pay_price+' . $order->pay_price),
            ]);

            app()->make(ProductPresellSkuRepository::class)->incCount($order->order->orderProduct[0]['activity_id'], $order->order->orderProduct[0]['product_sku'], 'two_pay');

            app()->make(UserMerchantRepository::class)->updatePayTime($order->uid, $order->mer_id, $order->pay_price, false);
            app()->make(FinancialRecordRepository::class)->insertAll($finance);
            $statusRepository->createUserLog($order->uid,$orderStatus);
            return true;
        });

        // 重复/并发回调：锁内已判定为已支付，直接返回，不重复投递队列任务、不重复触发事件
        if (!$processed) {
            return;
        }
        if ($order->user->spread_uid) {
            Queue::push(UserBrokerageLevelJob::class, ['uid' => $order->user->spread_uid, 'type' => 'spread_money', 'inc' => $order->pay_price]);
        }
        Queue::push(UserBrokerageLevelJob::class, ['uid' => $order->uid, 'type' => 'pay_money', 'inc' => $order->pay_price]);
        event('order.presll.paySuccess', compact('order'));
    }

    /**
     * 取消预售订单
     * 当预售订单超过支付时间未支付时，调用此函数进行订单取消操作。
     * 主要包括以下几个步骤：
     * 1. 根据预售订单ID查询订单信息，确认订单未支付。
     * 2. 更新订单状态为关闭，并对相关商品库存进行回滚。
     * 3. 如果订单有关联的预付分账信息，处理预付分账的退款及记录。
     * 4. 生成相关的财务记录。
     * 5. 触发相关的事件，供其他系统监听并执行相应的操作。
     *
     * @param int $id 预售订单ID
     */
    public function cancel($id)
    {
        $order = $this->dao->getWhere(['presell_order_id' => $id, 'paid' => 0]);
        if (!$order) return;
        //订单记录
        $statusRepository = app()->make(StoreOrderStatusRepository::class);

        $orderStatus = [
            'order_id' => $order->order_id,
            'order_sn' => $order->order_sn,
            'type' => $statusRepository::TYPE_ORDER,
            'change_message' => '预售订单超时支付自动关闭',
            'change_type' => $statusRepository::ORDER_STATUS_PRESELL_CLOSE,
        ];
        event('order.presll.fail.before', compact('order'));
        $productRepository = app()->make(ProductRepository::class);
        // 资金安全（资金安全补遗第二批 A-P0-02e）：取消必须在事务内锁尾款单行并复查「未支付且有效」。
        // 旧逻辑仅在事务外按 paid=0 取单、事务内不复查：若支付（微信/支付宝回调或余额支付）先提交，
        // 取消事务仍会把已支付尾款单置 status=0 并关闭关联订单 → 已付单被关闭 / 重复退定金分账。
        $cancelled = Db::transaction(function () use ($id, $productRepository, $order, $orderStatus, $statusRepository) {
            /** @var PresellOrder|null $lockedPresellOrder */
            $lockedPresellOrder = PresellOrder::getDB()->where('presell_order_id', $id)->lock(true)->find();
            if (!$lockedPresellOrder) return false;
            if ((int)$lockedPresellOrder['paid'] === 1) return false; // 已支付：拒绝取消，不得关闭已付尾款单
            if (!(int)$lockedPresellOrder['status']) return false;    // 已失效：幂等返回，避免重复回滚库存/重复退分账
            // 条件更新兜底：WHERE paid=0 AND status=1，affected_rows=1 才继续
            $affected = PresellOrder::getDB()
                ->where('presell_order_id', $id)
                ->where('paid', 0)
                ->where('status', 1)
                ->update(['status' => 0]);
            if ($affected !== 1) return false;
            $statusRepository->createSysLog($orderStatus);
            $order->status = 0;
            $order->order->status = 11;
            $order->order->save();
            foreach ($order->order->orderProduct as $cart) {
                try{
                    $productRepository->orderProductIncStock($order->order, $cart);
                }catch (Exception $e) {}
            }
            if ($order->order->firstProfitsharing && bccomp($order->order->firstProfitsharing->getProfitsharingAmount(), '0', 2) > 0) {
                $make = app()->make(FinancialRecordRepository::class);
                $profitsharing = $order->order->firstProfitsharing;
                $sn = $make->getSn();
                $financial = [[
                    'order_id' => $order->order->order_id,
                    'order_sn' => $order->order->order_sn,
                    'user_info' => $order->user->nickname,
                    'user_id' => $order->uid,
                    'financial_type' => 'presell_charge',
                    'financial_pm' => 1,
                    'type' => 1,
                    'number' => $profitsharing->getProfitsharingAmount(),
                    'mer_id' => $order->mer_id,
                    'financial_record_sn' => $sn . '0'
                ], [
                    'order_id' => $order->order->order_id,
                    'order_sn' => $order->order->order_sn,
                    'user_info' => $order->user->nickname,
                    'user_id' => $order->uid,
                    'financial_type' => 'mer_presell',
                    'financial_pm' => 1,
                    'type' => 0,
                    'number' => $profitsharing->getMerchantPrice(),
                    'mer_id' => $order->mer_id,
                    'financial_record_sn' => $sn . '1'
                ], [
                    'order_id' => $order->order->order_id,
                    'order_sn' => $order->order->order_sn,
                    'user_info' => $order->user->nickname,
                    'user_id' => $order->uid,
                    'financial_type' => 'presell_true',
                    'financial_pm' => 1,
                    'type' => 2,
                    'number' => $profitsharing->getMerchantPrice(),
                    'mer_id' => $order->mer_id,
                    'financial_record_sn' => $sn . '2'
                ]];
                $make->insertAll($financial);
                try {
                    app()->make(StoreOrderProfitsharingRepository::class)->profitsharing($order->order->firstProfitsharing);
                } catch (\Exception $e) {
                    Log::info('预售定金分账失败' . $order->order_id . $e->getMessage());
                }
            }
            return true;
        });
        // 已支付/已失效：不触发取消后置事件（避免下游按「已关闭」继续处理已付尾款单）
        if (!$cancelled) return;
        event('order.presll.fail', compact('order'));
    }

}
