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


namespace app\controller\api\store\order;


use think\App;
use crmeb\basic\BaseController;
use app\common\services\meishida\RatingVisibilityService;
use crmeb\services\LockService;
use think\exception\ValidateException;
use app\validate\api\UserReceiptValidate;
use app\common\repositories\store\order\StoreCartRepository;
use app\common\repositories\delivery\DeliveryOrderRepository;
use app\common\repositories\merchant\MerchantMemberRepository;
use app\common\repositories\merchant\ShoppingCreditsRepository;
use app\common\repositories\store\order\StoreOrderRepository;
use app\common\repositories\store\order\StoreGroupOrderRepository;
use app\common\repositories\store\order\StoreOrderCreateRepository;
use app\common\repositories\store\order\StoreOrderReceiptRepository;
use app\common\repositories\store\order\v3\StoreOrderV3Repository;
use app\common\repositories\store\order\v3\dto\OrderCheckDTO;
use app\common\repositories\store\order\v3\dto\OrderCreateDTO;
use app\common\repositories\delivery\DeliveryConfigRepository;
use app\common\repositories\delivery\DeliveryStationRepository;
use app\common\repositories\store\product\StoreUserCardVerifyLogRepository;

/**
 * Class StoreOrder
 * @package app\controller\api\store\order
 * @author xaboy
 * @day 2020/6/10
 */
class StoreOrder extends BaseController
{
    /**
     * @var StoreOrderRepository
     */
    protected $repository;

    /**
     * StoreOrder constructor.
     * @param App $app
     * @param StoreOrderRepository $repository
     */
    public function __construct(App $app, StoreOrderRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function v2CheckOrder(StoreCartRepository $cartRepository, StoreOrderCreateRepository $orderCreateRepository)
    {
        $cartId = (array)$this->request->param('cart_id', []);
        $addressId = (int)$this->request->param('address_id');
        $couponIds = (array)$this->request->param('use_coupon', []);
        $takes = (array)$this->request->param('takes', []);
        $city_takes = (array)$this->request->param('city_takes', []);
        $useIntegral = (bool)$this->request->param('use_integral', false);
        $user = $this->request->userInfo();
        $uid = $user->uid;
        if (!($count = count($cartId)) || $count != count($cartRepository->validIntersection($cartId, $uid)))
            return app('json')->fail('数据无效');
        $orderInfo = $orderCreateRepository->v2CartIdByOrderInfo(
            $user,
            $cartId,
            $takes,
            $couponIds,
            $useIntegral,
            $addressId,
            $city_takes
        );

        return app('json')->success($orderInfo);
    }

    public function v2CreateOrder(StoreCartRepository $cartRepository, StoreOrderCreateRepository $orderCreateRepository)
    {
        $cartId = (array)$this->request->param('cart_id', []);
        $addressId = (int)$this->request->param('address_id');
        $couponIds = (array)$this->request->param('use_coupon', []);
        $takes = (array)$this->request->param('takes', []);
        $cityTakes = (array)$this->request->param('city_takes', []);
        $useIntegral = (bool)$this->request->param('use_integral', false);
        $receipt_data = (array)$this->request->param('receipt_data', []);
        $extend = (array)$this->request->param('extend', []);
        $mark = (array)$this->request->param('mark', []);
        $payType = $this->request->param('pay_type');
        $key = (string)$this->request->param('key');
        $post = (array)$this->request->param('post');
        if(!$key){
            return app('json')->fail('订单操作超时,请刷新页面');
        }
        $payType = ($payType === 'pc') ? 'balance' : $payType;
        if (!in_array($payType, StoreOrderRepository::PAY_TYPE, true))
            return app('json')->fail('请选择正确的支付方式');

        $validate = app()->make(UserReceiptValidate::class);
        foreach ($receipt_data as $receipt) {
            if (!is_array($receipt)) throw new ValidateException('发票信息有误');
            $validate->check($receipt);
        }

        $uid = $this->request->uid();
        if (!($count = count($cartId)) || $count != count($cartRepository->validIntersection($cartId, $uid)))
            return app('json')->fail('已生成订单，请勿重复提交～');

        // P1-9 下单前价格复核：确认页提交时带 expected_pay_price，与 check 缓存定格价不一致时明示差价；
        // 不传参（旧版小程序）保持原行为；开关 price_recheck.switch 关闭时 checkExpectedPayPrice 直接放行。
        $expectedPayPrice = $this->request->param('expected_pay_price');
        if ($expectedPayPrice !== null && $expectedPayPrice !== '') {
            if (!is_numeric($expectedPayPrice)) return app('json')->fail('价格参数有误，请刷新后重试');
            $priceCheck = $orderCreateRepository->checkExpectedPayPrice((int)$uid, $key, $expectedPayPrice);
            if (!empty($priceCheck['changed']) && !empty($priceCheck['enforced'])) {
                $message = $priceCheck['message'];
                unset($priceCheck['changed'], $priceCheck['enforced'], $priceCheck['message']);
                return app('json')->fail($message, array_merge(['code' => 'PRICE_CHANGED'], $priceCheck));
            }
        }

        if ($payType === ShoppingCreditsRepository::PAY_TYPE) {
            $merchantIds = $cartRepository->getSearch([])
                ->whereIn('cart_id', $cartId)
                ->where('uid', $uid)
                ->where('is_del', 0)
                ->where('is_new', 0)
                ->where('is_fail', 0)
                ->where('is_pay', 0)
                ->column('mer_id');
            $merchantIds = array_values(array_unique(array_map('intval', $merchantIds)));
            if (count($merchantIds) !== 1) {
                return app('json')->fail('购物金仅支持单店铺订单');
            }

            $member = app()->make(MerchantMemberRepository::class)->memberInfo($uid, $merchantIds[0]);
            if (empty($member['is_merchant_member'])) {
                return app('json')->fail('请先加入该店铺会员');
            }
            if ((int)($member['financial_status'] ?? 0) !== 1) {
                return app('json')->fail('购物金已冻结，请联系品牌');
            }
        }

        $groupOrder = app()->make(LockService::class)->exec('order.create', function () use ($key,
            $orderCreateRepository, $receipt_data, $mark, $extend, $cartId, $payType, $takes, $couponIds, $useIntegral, $addressId, $post, $cityTakes) {
            return $orderCreateRepository->v2CreateOrder($key, array_search($payType, StoreOrderRepository::PAY_TYPE)
                , $this->request->userInfo(), $cartId, $extend, $mark, $receipt_data, $takes, $couponIds,
                $useIntegral, $addressId, $post, $cityTakes);
        });
        //全部改成创建订单，下一步调用支付
        try{
            $orderList = $this->repository->getSearch([])->where('group_order_id',$groupOrder->group_order_id)->select();
            foreach ($orderList as $item ) {
                $this->repository->autoPrinter($item->order_id, $item->mer_id, 2);
            }
        }catch (\Exception $e) {

        }

        // D-403 担保交易两段式打点：新单进入「待卖家定价」，支付前由 guardPay 拦截
        $stage = 0;
        try {
            $stage = app()->make(\app\common\repositories\meishida\MeishidaOrderRepository::class)->initTwoStage((int)$groupOrder->group_order_id);
        } catch (\Throwable $e) {
        }

        return app('json')->success(['order_id' => $groupOrder->group_order_id, 'stage' => $stage]);
        /**
         * 以下是立即支付，返回支付或者跳转信息
         */
        //try {
        //    return $this->repository->pay($payType, $this->request->userInfo(), $groupOrder, $this->request->param('return_url'), $this->request->isApp());
        //} catch (\Exception $e) {
        //    return app('json')->status('error', $e->getMessage(), ['order_id' => $groupOrder->group_order_id]);
        //}
    }

    /**
     * @return mixed
     * @throws \think\db\exception\DataNotFoundException
     * @throws \think\db\exception\DbException
     * @throws \think\db\exception\ModelNotFoundException
     * @author xaboy
     * @day 2020/6/10
     */
    public function lst()
    {
        [$page, $limit] = $this->getPage();
        $where['uid'] = $this->request->uid();
        // 惠农 P1-10 补口：已取消/已退款列表（独立参数，纯增量，不改变原 status 语义）
        //   GET /api/order/list?cancelled=1          已取消（is_del=1 且未支付）+ 已退款（status=-1）
        //   GET /api/order/list?cancelled=1&include_deleted=1  追加「买家主动删除」终态单（仅审计/对账）
        //   行内新增 cancel_type / cancel_type_text：user_cancel 用户取消 / system_cancel 系统关单 /
        //   refunded 已退款 / user_delete 买家删除 / cancel 早期无流水取消；is_del 字段语义保持不变。
        $cancelled = (int)$this->request->param('cancelled', 0) === 1;
        if ($cancelled) {
            $where['cancelled'] = 1;
            $where['include_deleted'] = (int)$this->request->param('include_deleted', 0) === 1 ? 1 : 0;
            // 取消/退款单与 status 枚举无一一对应（取消写 is_del），取消态不按 status 过滤
            $where['status'] = -2;
        } else {
            $where['status'] = $this->request->param('status');
            if ($where['status'] != -2) {
                $where['paid'] = 1;
            }
        }
        $where['search'] = $this->request->param('store_name');
        $data = $this->repository->getList($where, $page, $limit);
        // 买家端：补充状态文案 + 操作权限位（前端只做显隐，不再自行拼状态/按钮）
        foreach ($data['list'] as $order) {
            foreach ($this->orderViewFields($order) as $field => $value) {
                $order->$field = $value;
            }
        }
        return app('json')->success($data);
    }

    /**
     * @param $id
     * @return mixed
     * @author xaboy
     * @day 2020/6/10
     */
    public function detail($id)
    {
        $order = $this->repository->getDetail((int)$id, $this->request->uid(), false);
        if (!$order)
            return app('json')->fail('订单不存在');
        // 买家端：补充状态文案 + 操作权限位（前端只做显隐）
        return app('json')->success(array_merge($order->toArray(), $this->orderViewFields($order)));
    }

    /**
     * 微信「订单管理 → 订单信息录入」path 对接：按订单号直查本人订单详情
     *
     * 小程序后台订单管理 path 配置为 pages/meishida-order/orders?order_sn=${商品订单号}，
     * 微信把 ${商品订单号} 替换为下单时传给微信的 out_trade_no：
     *   常规小程序支付（StoreOrderPayFactory 非合单）out_trade_no = eb_store_group_order.group_order_sn，
     *   单商户订单的 group_order_sn 与子单 order_sn 相同；合单/服务商支付才直接使用 eb_store_order.order_sn。
     * 所以先按子单 order_sn 精确查，再按组单 group_order_sn 兜底定位子单，最后复用 detail() 的详情组装逻辑。
     * 鉴权：路由挂 UserTokenMiddleware（route/api/meishida.php 的 meishida/order 组），只查当前用户自己的订单。
     *
     * @param StoreGroupOrderRepository $groupOrderRepository
     * @return mixed
     */
    public function detailBySn(StoreGroupOrderRepository $groupOrderRepository)
    {
        $sn = trim((string)$this->request->param('order_sn', ''));
        if ($sn === '') return app('json')->fail('缺少订单号');
        $uid = (int)$this->request->uid();
        // 子单号精确匹配（order_sn 唯一；不用 dao search，其 order_sn 条件是 LIKE 模糊匹配）
        $order = $this->repository->getWhere(['order_sn' => $sn, 'uid' => $uid, 'is_del' => 0]);
        if (!$order) {
            // 组单号兜底：常规支付 out_trade_no 是 group_order_sn，多商户订单与子单号不同
            $groupOrder = $groupOrderRepository->getWhere(['group_order_sn' => $sn, 'uid' => $uid]);
            if ($groupOrder) {
                $children = $this->repository->selectWhere([
                    'group_order_id' => (int)$groupOrder['group_order_id'],
                    'uid' => $uid,
                    'is_del' => 0,
                ]);
                // 取子单 order_id 最小的一单，保证同一订单卡每次打开落到同一详情
                foreach ($children as $child) {
                    if (!$order || (int)$child['order_id'] < (int)$order['order_id']) $order = $child;
                }
            }
        }
        if (!$order) return app('json')->fail('订单不存在或已删除');
        $orderDetail = $this->repository->getDetail((int)$order['order_id'], $uid, false);
        if (!$orderDetail) return app('json')->fail('订单不存在或已删除');
        // 与 detail() 同口径：模型字段 + 状态文案/操作权限位
        return app('json')->success(array_merge($orderDetail->toArray(), $this->orderViewFields($orderDetail)));
    }

    /**
     * 买家端订单展示字段：状态文案 + 操作权限位（前端只做显隐）
     *
     * status_text 以 eb_store_order.status 实际枚举为准（见 StoreOrderDao / OrderStatus 定义）：
     *   paid=0&status=0 待付款（两段式订单按 msd_trade_stage 细分为 待卖家定价/待确认运费）
     *   paid=1: status=0 待发货；1 待收货；2 待评价；3 已完成；9 拼团中；10 待付尾款；20 待核销
     *   status=11 尾款支付超时；-1 已退款（全额退款终态）；is_del=1 已取消（CRMEB 取消态，默认不出列表）
     *
     * 权限位口径：can_pay/can_cancel 仅未支付单；can_delete 仅终态（已完成/已退款/尾款超时）；
     *   can_confirm 待收货；can_refund 已支付且未完成（待收货/待评价）；can_comment 待评价。
     *
     * @param array|\think\Model $order
     * @return array
     */
    private function orderViewFields($order): array
    {
        $paid = (int)(is_array($order) ? ($order['paid'] ?? 0) : $order->paid);
        $status = (int)(is_array($order) ? ($order['status'] ?? 0) : $order->status);
        $isDel = (int)(is_array($order) ? ($order['is_del'] ?? 0) : $order->is_del);
        $stage = (int)(is_array($order) ? ($order['msd_trade_stage'] ?? 0) : ($order->msd_trade_stage ?? 0));
        // 2026-12-14：评分展示关闭期，status=2(待评价) 对外映射为「已完成」且 can_comment=0；
        // 仅改展示/入口字段：DB status 不变、can_refund(1/2) 不变、can_delete(3/-1/11) 不变、7 天自动完成逻辑不变。
        $ratingVisible = RatingVisibilityService::enabled();

        // P0-1：商户已删除/停用/关店时，买家订单**照常展示**，但必须给出明确提示，
        // 不允许「直接不可见且无提示」。状态判定与 ProductRepositoryTrait::merStatus 同口径。
        $merchant = is_array($order) ? ($order['merchant'] ?? null) : ($order->merchant ?? null);
        if ($merchant && !is_array($merchant)) $merchant = $merchant->toArray();
        // P0-4 快照优先（2026-12-13 追加）：下单时已停业 → 永久禁付（即使商户之后恢复营业，can_pay 仍为 0）
        $orderExtend = is_array($order) ? ($order['order_extend'] ?? '') : ($order->order_extend ?? '');
        $merchantClosedSnapshot = $this->orderSnapshotMerchantClosed($orderExtend) ? 1 : 0;
        $merchantClosed = $merchantClosedSnapshot;
        $merchantClosedText = $merchantClosedSnapshot ? '商户已停业' : '';
        if (is_array($merchant) && !empty($merchant['mer_id'])) {
            $merchantClosedCurrent = ((int)($merchant['is_del'] ?? 0) === 1
                || (int)($merchant['status'] ?? 1) !== 1
                || (int)($merchant['mer_state'] ?? 1) !== 1) ? 1 : 0;
            if ($merchantClosedCurrent) {
                $merchantClosed = 1;
                $merchantClosedText = (int)($merchant['is_del'] ?? 0) === 1 ? '商户已停业' : '店铺已暂停营业';
            }
        }

        if ($isDel === 1) {
            $statusText = '已取消';
        } elseif ($status === -1) {
            $statusText = '已退款';
        } elseif ($status === 11) {
            $statusText = '尾款支付超时';
        } elseif ($status === 9) {
            $statusText = '拼团中';
        } elseif ($status === 10) {
            $statusText = '待付尾款';
        } elseif ($status === 20) {
            $statusText = '待核销';
        } elseif ($paid === 0) {
            // 两段式（D-403）：stage 1/2 尚未定价/确认，不可支付
            $statusText = $stage === 1 ? '待卖家定价' : ($stage === 2 ? '待确认运费' : '待付款');
        } else {
            $statusMap = [0 => '待发货', 1 => '待收货', 2 => $ratingVisible ? '待评价' : '已完成', 3 => '已完成'];
            $statusText = $statusMap[$status] ?? '未知状态';
        }

        // 惠农 P1-10：取消/删除区分（仓库层按取消流水回填；旧后端无该属性时按 is_del/paid 兜底）
        $cancelType = (string)(is_array($order) ? ($order['cancel_type'] ?? '') : ($order->cancel_type ?? ''));
        $cancelTypeText = (string)(is_array($order) ? ($order['cancel_type_text'] ?? '') : ($order->cancel_type_text ?? ''));
        if ($cancelType === '') {
            if ($isDel === 1) {
                $cancelType = (int)$paid === 1 ? 'user_delete' : 'cancel';
                $cancelTypeText = (int)$paid === 1 ? '买家删除' : '已取消';
            } elseif ($status === -1) {
                $cancelType = 'refunded';
                $cancelTypeText = '已退款';
            }
        }

        $view = [
            'status_text' => $statusText,
            // 取消态细分：user_cancel 用户取消 / system_cancel 系统关单 / refunded 已退款 / user_delete 买家删除
            'cancel_type' => $cancelType,
            'cancel_type_text' => $cancelTypeText,
            // 商户停业提示位（仅展示用，不影响订单可见性/支付等既有权限位）
            'merchant_closed' => $merchantClosed,
            'merchant_closed_text' => $merchantClosedText,
            'merchant_closed_snapshot' => $merchantClosedSnapshot,
            // 两段式阶段 1/2 由 guardPay 拦截支付；P0-4 商户停业（merchant_closed=1）同样不可支付 — 前端均不展示「去支付」
            'can_pay' => $paid === 0 && $status === 0 && $isDel === 0 && $merchantClosed === 0 && !in_array($stage, [1, 2], true),
            'can_cancel' => $paid === 0 && $status === 0 && $isDel === 0,
            'can_delete' => $isDel === 0 && (($paid === 1 && $status === 3) || in_array($status, [-1, 11], true)),
            'can_confirm' => $paid === 1 && $status === 1 && $isDel === 0,
            'can_refund' => $paid === 1 && in_array($status, [1, 2], true) && $isDel === 0,
            'can_comment' => $ratingVisible && $paid === 1 && $status === 2 && $isDel === 0,
            // 惠农 P1-11 前半：已支付且未关闭的订单可申请开票（发票由平台统一开具）
            'can_invoice' => $paid === 1 && $isDel === 0 && !in_array($status, [-1, 11], true),
        ];
        // 每食达 1.0.269 v2：免费拿样·商户地址自提（无提货点）→ 订单详情 take 回落为下单冻结的商户自提信息
        $pickupTake = $this->pickupTakeFallback($order);
        if ($pickupTake !== null) $view['take'] = $pickupTake;
        return $view;
    }

    /**
     * 每食达 1.0.269 v2：免费拿样·商户地址自提（merchant_take_id=0，无提货点）
     * 订单详情 take 回落：取 merchant_take_info 中 self_pickup 条目 → station_name/station_address/contact_name/phone。
     * 既有提货点自提/同城配送（take 非空）返回 null，不覆盖原 take。
     */
    private function pickupTakeFallback($order): ?array
    {
        $take = is_array($order) ? ($order['take'] ?? null) : ($order->take ?? null);
        if (!empty($take)) return null;
        $raw = is_array($order) ? ($order['merchant_take_info'] ?? []) : ($order->merchant_take_info ?? []);
        if (is_string($raw)) $raw = json_decode($raw, true) ?: [];
        if (!is_array($raw) || !$raw) return null;
        $pick = null;
        if (!empty($raw['self_pickup'])) {
            $pick = $raw;
        } else {
            foreach ($raw as $v) {
                if (is_array($v) && !empty($v['self_pickup'])) { $pick = $v; break; }
            }
        }
        if (!$pick) return null;
        return [
            'station_name' => (string)($pick['station_name'] ?? ''),
            'station_address' => (string)($pick['station_address'] ?? ''),
            'contact_name' => (string)($pick['contact_name'] ?? ''),
            'phone' => (string)($pick['phone'] ?? ''),
        ];
    }

    /**
     * 获取核销订单的子订单列表
     *
     * @param $id
     * @return mixed
     */
    public function takeOrderList($id)
    {
        $list = $this->repository->getTakeOrderList((int)$id, $this->request->uid());
        if (is_null($list)) {
            return app('json')->fail('订单不存在');
        }
        return app('json')->success($list);
    }

    /**
     * @return mixed
     * @author xaboy
     * @day 2020/6/10
     */
    public function number()
    {
        return app('json')->success(['orderPrice' => $this->request->userInfo()->pay_price] + $this->repository->userOrderNumber($this->request->uid()));
    }

    /**
     * @param StoreGroupOrderRepository $groupOrderRepository
     * @return mixed
     * @author xaboy
     * @day 2020/6/10
     */
    public function groupOrderList(StoreGroupOrderRepository $groupOrderRepository)
    {
        [$page, $limit] = $this->getPage();
        $list = $groupOrderRepository->getList(['uid' => $this->request->uid(), 'paid' => 0], $page, $limit);
        return app('json')->success($list);
    }

    /**
     * @param $id
     * @param StoreGroupOrderRepository $groupOrderRepository
     * @return mixed
     * @author xaboy
     * @day 2020/6/10
     */
    public function groupOrderDetail($id, StoreGroupOrderRepository $groupOrderRepository)
    {
        $groupOrder = $groupOrderRepository->detail($this->request->uid(), (int)$id);
        if (!$groupOrder)
            return app('json')->fail('订单不存在');
        else
            return app('json')->success($groupOrder->append(['cancel_time', 'cancel_unix'])->toArray());
    }

    /**
     *  订单状态查询
     * @param $id
     * @param StoreGroupOrderRepository $groupOrderRepository
     * @return \think\response\Json
     * @author Qinii
     */
    public function groupOrderStatus($id, StoreGroupOrderRepository $groupOrderRepository)
    {
        $groupOrder = $groupOrderRepository->status($this->request->uid(), intval($id));
        if (!$groupOrder)
            return app('json')->fail('订单不存在');
        $activity_type = 0;
        $activity_id = 0;
        foreach ($groupOrder->orderList as $order) {
            $activity_type = max($order->activity_type, $activity_type);
            if ($order->activity_type == 4 && $groupOrder->paid) {
                $order->append(['orderProduct']);
                $activity_id = $order->orderProduct[0]['activity_id'];
            }
        }
        $groupOrder->activity_type = $activity_type;
        $groupOrder->activity_id = $activity_id;
        return app('json')->success($groupOrder->toArray());
    }

    /**
     * @param $id
     * @param StoreGroupOrderRepository $groupOrderRepository
     * @return mixed
     * @author xaboy
     * @day 2020/6/10
     */
    public function cancelGroupOrder($id, StoreGroupOrderRepository $groupOrderRepository)
    {
        $groupOrderRepository->cancel((int)$id, $this->request->uid());
        return app('json')->success('取消成功');
    }

    /**
     * P0-4：组单内任一子单商户已停业（删除 is_del=1 / 停用 status!=1 / 未营业 mer_state!=1）。
     * 口径与 orderViewFields() 的 merchant_closed 完全一致；groupOrderRepository::detail($flag=false)
     * 已带出子单 merchant 全字段，本方法只读判断，不改动任何既有支付链路。
     */
    private function groupOrderMerchantClosed($groupOrder): bool
    {
        $orderList = is_array($groupOrder) ? ($groupOrder['orderList'] ?? []) : ($groupOrder->orderList ?? []);
        if (!$orderList) return false;
        foreach ($orderList as $childOrder) {
            // P0-4 快照优先（2026-12-13 追加，老板拍板）：下单时商户已停业 → 永久禁付，之后恢复营业也不解锁。
            // 历史单无快照 → 回落到「当前商户状态」判定（兼容既有非法商户单的处理）。
            $extend = is_array($childOrder) ? ($childOrder['order_extend'] ?? null) : ($childOrder->order_extend ?? null);
            if ($this->orderSnapshotMerchantClosed($extend)) return true;
            $merchant = is_array($childOrder) ? ($childOrder['merchant'] ?? null) : ($childOrder->merchant ?? null);
            if (!$merchant) continue;
            if (!is_array($merchant)) {
                $merchant = method_exists($merchant, 'toArray') ? $merchant->toArray() : (array)$merchant;
            }
            if (empty($merchant['mer_id'])) continue;
            if ((int)($merchant['is_del'] ?? 0) === 1
                || (int)($merchant['status'] ?? 1) !== 1
                || (int)($merchant['mer_state'] ?? 1) !== 1) {
                return true;
            }
        }
        return false;
    }

    /**
     * P0-4 快照判定：order_extend JSON 内 __msd_merchant_snapshot.merchant_closed=1
     * 表示「下单时商户已停业」→ 支付永久禁付；无快照/解析失败 → false（历史单回落当前状态判定）。
     */
    private function orderSnapshotMerchantClosed($extendRaw): bool
    {
        if (is_array($extendRaw)) {
            $extend = $extendRaw;
        } else {
            $extendRaw = (string)$extendRaw;
            if ($extendRaw === '') return false;
            $extend = json_decode($extendRaw, true);
            if (!is_array($extend)) return false;
        }
        $snapshot = $extend['__msd_merchant_snapshot'] ?? null;
        return is_array($snapshot) && (int)($snapshot['merchant_closed'] ?? 0) === 1;
    }

    /**
     *  订单付款操作
     * @param $id
     * @param StoreGroupOrderRepository $groupOrderRepository
     * @return mixed|\think\response\Json
     * @author Qinii
     */
    public function groupOrderPay($id, StoreGroupOrderRepository $groupOrderRepository)
    {
        //TODO 佣金结算,佣金退回,物流查询
        $type = $this->request->param('type');
        $is_points = $this->request->param('is_points',0);
        if (!in_array($type, StoreOrderRepository::PAY_TYPE))
            return app('json')->fail('请选择正确的支付方式');
        $groupOrder = $groupOrderRepository->detail($this->request->uid(), (int)$id, false);
        if (!$groupOrder)
            return app('json')->fail('订单不存在或已支付');

        // P0-4 商户停业禁支付（2026-12-13，资金风险）：下单后商户被平台删除/停用/关店，待付款单不再受理
        // 任何支付方式（线上/线下/0 元确认统一拦），与下单侧 StoreOrderCreateRepository::assertMerchantOpen
        // 同口径；orderViewFields() 的 can_pay 同步置 0，旧客户端也隐藏「去支付」。
        // 目的：避免「钱付了、单子商户接不了」形成退款纠纷。
        if ($this->groupOrderMerchantClosed($groupOrder)) {
            return app('json')->fail('品牌已停业，暂不可支付，请联系客服');
        }


        // D-403 担保交易两段式：未完成卖家定价/买家确认前禁止支付
        try {
            app()->make(\app\common\repositories\meishida\MeishidaOrderRepository::class)->guardPay((int)$groupOrder['group_order_id']);
        } catch (\think\exception\ValidateException $e) {
            return app('json')->fail($e->getMessage());
        }

        $this->repository->changePayType($groupOrder, array_search($type, StoreOrderRepository::PAY_TYPE));

        // P0-② 0 元单保护（2026-12-13）：折后实付 0 元的订单不再直接置已支付，
        // 先落「0 元支付确认单」，平台后台二次确认后才走 paySuccess（库存/分润/事件同源）；
        // 历史已支付的 0 元单不受影响，非 0 元单链路零变化（防刷单/防白拿）。
        if ($groupOrder['pay_price'] == 0) {
            try {
                $zeroPay = app()->make(\app\common\repositories\meishida\MeishidaZeroPayRepository::class)
                    ->createPending($groupOrder);
            } catch (\think\exception\ValidateException $e) {
                return app('json')->fail($e->getMessage());
            } catch (\Throwable $e) {
                \think\facade\Log::error('[msd:zero-pay] create pending fail sn=' . ($groupOrder['group_order_sn'] ?? '')
                    . ' err=' . $e->getMessage());
                return app('json')->fail('0 元订单提交失败，请稍后重试或联系客服');
            }
            return app('json')->status('zero_pending', '0 元订单已提交，待平台确认后生效（防刷单保护）', [
                'channel' => 'zero_pay',
                'pay_channel' => 'zero_pay',
                'payable' => false,
                'order_id' => $groupOrder['group_order_id'],
                'order_sn' => $groupOrder['group_order_sn'],
                'pay_price' => $groupOrder['pay_price'],
                'zero_pay_id' => (int)($zeroPay['id'] ?? 0),
                'zero_pay_status' => (int)($zeroPay['status'] ?? 0),
                'zero_pay_status_text' => '待平台确认',
            ]);
        }

        if ($type == 'offline')  {
            if (count($groupOrder['orderList']) > 1) {
                return app('json')->fail('线下支付仅支持同店铺商品');
            }
            if (!systemConfig('offline_switch')) {
                return app('json')->fail('未开启线下支付功能');
            }
            if (!(($groupOrder['orderList'][0]->merchant['offline_switch']) ?? '')) {
                return app('json')->fail('该店铺未开启线下支付');
            }
            return app('json')->status('success', '线下支付，请告知收银员', ['order_id' => $groupOrder['group_order_id']]);
        }

        // 2026-12-29：旧版小程序（1.0.324 商品确认传 type=weixin）在 B2b 启用时禁止回落旧 v3（v3 会被微信 banned）
        // 仅针对小程序来源的 type=weixin；H5/公众号（无小程序来源特征）与 offline/余额支付不受影响
        if ($type === 'weixin') {
            try {
                $isMpClient = $this->request->header('Form-type') === 'routine'
                    || $this->request->header('X-Source') === '9ed24b559c4b4c3c'
                    || stripos((string)$this->request->header('referer'), 'servicewechat.com') !== false
                    || stripos((string)$this->request->header('user-agent'), 'miniProgram') !== false;
                if ($isMpClient) {
                    /** @var \app\common\services\pay\B2bPayService $b2bGuard */
                    $b2bGuard = app()->make(\app\common\services\pay\B2bPayService::class);
                    if ($b2bGuard->isEnabled()) {
                        \think\facade\Log::warning('[msd:order pay type guard] legacy type=weixin blocked sn=' . $groupOrder['group_order_sn']);
                        return app('json')->status('error', '请更新小程序至最新版本后重试', [
                            'channel' => 'b2b',
                            'order_id' => $groupOrder['group_order_id'],
                        ]);
                    }
                }
            } catch (\Throwable $e) {
                \think\facade\Log::warning('[msd:order pay type guard] ' . $e->getMessage());
                return app('json')->status('error', '支付通道暂不可用，请稍后重试或联系客服', [
                    'channel' => 'b2b',
                    'order_id' => $groupOrder['group_order_id'],
                ]);
            }
        }

        // B2b 门店助手支付（方案 A，2026-12-13 老板拍板）：
        // ① 自营直供订单（订单内全部商户 ∈ pay_self_merchants）→ B2b 线上收款（4493）
        // ② 撮合交易订单（含第三方商户，跨店组单一律按撮合）→ 不做线上代收，转线下对公/月结
        // ③ 未切换（pay_b2b_switch=0 / 插件未就绪）→ 原样走下面旧 v3 链路（零行为变化）
        // 注意：B2b 只适用于小程序支付（type=routine），公众号/H5/APP（weixin/h5/weixinQr…）不走此分支。
        if ($type === 'routine') {
            try {
                /** @var \app\common\services\pay\B2bPayService $b2b */
                $b2b = app()->make(\app\common\services\pay\B2bPayService::class);
                if ($b2b->isEnabled()) {
                    $merIds = [];
                    foreach ($groupOrder['orderList'] as $order) {
                        $merIds[] = (int)($order['mer_id'] ?? 0);
                    }
                    $channel = $b2b->resolveOrderChannel($merIds);
                    if ($channel['channel'] === 'offline') {
                        // 撮合单：标记为线下支付(7)，商户后台「订单 → 线下支付」确认收款
                        // 复用现有 POST /mer/store/order/offline/:id → StoreOrderRepository::offline()
                        $this->repository->changePayType($groupOrder, array_search('offline', StoreOrderRepository::PAY_TYPE));
                        return app('json')->status('offline', $channel['msg'], [
                            'channel' => 'offline',
                            'pay_channel' => 'offline',
                            'reason' => $channel['reason'],
                            'payable' => false,
                            'order_id' => $groupOrder['group_order_id'],
                            'order_sn' => $groupOrder['group_order_sn'],
                            'pay_price' => $groupOrder['pay_price'],
                            'mer_ids' => $channel['mer_ids'],
                        ]);
                    }
                    if ($channel['channel'] === 'b2b') {
                        try {
                            $params = $b2b->prepay([
                                'order_sn' => (string)$groupOrder['group_order_sn'],
                                'order_id' => (int)$groupOrder['group_order_id'],
                                'pay_amount' => (float)$groupOrder['pay_price'],
                                'description' => '每食达订单-' . $groupOrder['group_order_sn'],
                                'attach' => 'order',
                                'uid' => (int)$this->request->uid(),
                                // 2026-12-29 支付前 wx.login code：后端用它换最新 session_key 算用户态签名（非字符串按空处理）
                                'wx_code' => is_string($wxCodeRaw = $this->request->param('wx_code', '')) ? trim($wxCodeRaw) : '',
                            ]);
                            return app('json')->status('routine', '请完成支付', $params + [
                                'channel' => 'b2b',
                                'pay_channel' => 'b2b',
                                'pay_params' => $params,
                                'order_id' => $groupOrder['group_order_id'],
                                'pay_price' => $groupOrder['pay_price'],
                            ]);
                        } catch (\Throwable $e) {
                            // 已判定走 B2b 但参数生成失败：明确报错，不回退 v3（v3 必被 banned）
                            \think\facade\Log::warning('[msd:order b2b prepay fail] sn=' . $groupOrder['group_order_sn'] . ' ' . $e->getMessage());
                            return app('json')->status('error', '支付登录态获取失败，请返回重试；如仍失败请重新登录或联系客服', [
                                'channel' => 'b2b',
                                'order_id' => $groupOrder['group_order_id'],
                            ]);
                        }
                    }
                    // 已启用 B2b（switch=1）但渠道判定非 b2b（插件未就绪/探测异常/商户缺失）：
                    // 明确报错，绝不静默回退旧 v3（v3 在小程序 B2b 类目会被微信 banned）
                    \think\facade\Log::warning('[msd:order pay channel] b2b enabled but channel=' . ($channel['channel'] ?? '')
                        . ' reason=' . ($channel['reason'] ?? '') . ' sn=' . $groupOrder['group_order_sn']);
                    return app('json')->status('error', '支付通道暂不可用，请稍后重试或联系客服', [
                        'channel' => 'b2b',
                        'order_id' => $groupOrder['group_order_id'],
                    ]);
                }
            } catch (\Throwable $e) {
                \think\facade\Log::warning('[msd:order pay channel] sn=' . ($groupOrder['group_order_sn'] ?? '') . ' ' . $e->getMessage());
                // B2b 分支内异常：明确报错，不静默回退旧 v3
                return app('json')->status('error', '支付通道暂不可用，请稍后重试或联系客服', [
                    'channel' => 'b2b',
                    'order_id' => $groupOrder['group_order_id'],
                ]);
            }
        }

        try {
            return $this->repository->pay($type, $this->request->userInfo(), $groupOrder, $this->request->param('return_url'), $this->request->isApp());
        } catch (\Exception $e) {
            return app('json')->status('error', $e->getMessage(), ['order_id' => $groupOrder->group_order_id]);
        }
    }

    public function take($id)
    {
        $this->repository->takeOrder($id, $this->request->userInfo(), true);
        return app('json')->success('确认收货成功');
    }

    public function express($id)
    {
        $order = $this->repository->getWhere(['order_id' => $id, 'is_del' => 0]);
        if (!$order)
            return app('json')->fail('订单不存在');
        if (!$order->delivery_type || !$order->delivery_id)
            return app('json')->fail('订单未发货');
        $express = $this->repository->express($id,null);
        $order->append(['orderProduct']);
        return app('json')->success(compact('express', 'order'));
    }

    public function verifyCode($id)
    {
        $order = $this->repository->getWhere(['order_id' => $id, 'uid' => $this->request->uid(), 'is_del' => 0]);
        if (!$order) return app('json')->fail('订单状态有误');
        return app('json')->success(['qrcode' => $this->repository->wxQrcode($order)]);
    }

    public function del($id)
    {
        $this->repository->userDel($id, $this->request->uid());
        return app('json')->success('删除成功');
    }

    public function createReceipt($id)
    {
        $data = $this->request->params(['receipt_type' , 'receipt_title' , 'duty_paragraph', 'receipt_title_type', 'bank_name', 'bank_code', 'address','tel', 'email']);
        $order = $this->repository->getWhere(['order_id' => $id, 'uid' => $this->request->uid(), 'is_del' => 0]);
        if (!$order) return app('json')->fail('订单不属于您或不存在');
        // 惠农 P1-11 前半（平台统一开票口径）：仅已支付、未退款/未关闭的订单可申请开票；
        // 金额门槛与专票财务审核在平台发票侧落地（A-P1-05），此接口只做下单侧硬校验。
        if ((int)$order['paid'] !== 1) return app('json')->fail('订单未支付，暂不可申请开票');
        if ((int)$order['status'] === -1) return app('json')->fail('订单已退款，不可申请开票');
        if ((int)$order['status'] === 11) return app('json')->fail('订单已关闭，不可申请开票');
        app()->make(StoreOrderReceiptRepository::class)->add($data, $order);
        return app('json')->success('操作成功');
    }

    public function getOrderDelivery($id, DeliveryOrderRepository $orderRepository)
    {
        $res = $orderRepository->show($id, $this->request->uid());
        return app('json')->success($res);
    }

    public function getCashierOrder($id)
    {
        $data = $this->repository->payConfig($id, $this->request->uid());
        return app('json')->success($data);
    }

    public function payConfig()
    {
        $id = $this->request->param('id',0);
        $type = $this->request->param('type',0);
        if ($type) {
            $data = $this->repository->payConfigPresell($this->request->uid(), $id);
        } else {
            $data = $this->repository->payConfig($id, $this->request->uid());
        }
        return app('json')->success($data);
    }

    public function cancelOrder($id)
    {
        $order = $this->repository->getSearch(['uid' => $this->request->uid()])->where('order_id',$id)->find();
        if (!$order) return app('json')->fail('订单状态有误');
        //        if (!$order->refund_status) return app('json')->fail('订单已过退款/退货期限');
        if ($order->status < 0) return app('json')->fail('订单已退款');
        if ($order->status == 10 || !$order->is_cancel) return app('json')->fail('订单不支持退款');
        if ($order->is_virtual !== 4) return app('json')->fail('订单不支持退款');
        $this->repository->cancelOrder($order);
        return app('json')->success('订单已取消');
    }
    /**
     * 配送配置
     *
     * @return void
     */
    public function deliveryConfig()
    {
        $merId = $this->request->param('mer_id');
        if(!$merId) {
            return app('json')->fail('缺少品牌id');
        }

        $repository = app()->make(DeliveryConfigRepository::class);
        $setings = $repository->deliverySettings($merId);
        $setings['platformSettings'] = $repository->getDeliveryConfig(0);
        return app('json')->success($setings);
    }
    /**
     * 配送站点列表
     *
     * @return void
     */
    public function deliveryStationList()
    {
        $params = $this->request->params([['switch_city', 0], ['switch_take', 0], ['status', 1], 'mer_id', 'address_id', 'name_and_address_search', ['longitude',108.78], ['latitude',34.31]]);
        if(!$params['mer_id']) {
            return app('json')->fail('缺少品牌id');
        }
        // 同城配送需要收货地址id
        if($params['switch_city'] && !$params['address_id']) {
            return app('json')->fail('缺少收货地址id');
        }
        // 到店自提需要定位信息
        // if($params['switch_take'] && (!$params['longitude'] || !$params['latitude'])) {
        //     return app('json')->fail('缺少定位信息');
        // }

        $params['uid'] = $this->request->uid();
        $data = app()->make(DeliveryStationRepository::class)->getListSortByDistance($params);

        if(empty($data)) {
            return app('json')->fail('该供货方暂未设置提货点，请切换其他配送方式');
        }

        return app('json')->success($data);
    }
    /**
     * 第三方同城配送人员位置
     *
     * @param int $id
     * @return void
     */
    public function deliveryTrack(int $id)
    {
        if(!$id) {
            return app('json')->fail('参数错误');
        }

        return app('json')->success($this->repository->getDeliveryTrack($id));
    }

    /**
     * 次卡/年卡订单核销记录列表。
     *
     * 这里按订单和商户过滤 store_user_card_verify_log，用于查看某张次卡/年卡的核销流水。
     * 权限仍按当前客服/服务人员归属商户校验，避免跨商户查看核销记录。
     *
     * @param int|string $id 订单 ID。
     */
    public function verifyCardLog($id)
    {
        [$page, $limit] = $this->getPage();
        $storeUserCardVerifyLog = app()->make(StoreUserCardVerifyLogRepository::class);
        $where = [
            'order_id' => $id,
            'uid' => $this->request->uid(),
        ];
        $data = $storeUserCardVerifyLog->getList($where, $page, $limit);

        return  app('json')->success($data);
    }
}
