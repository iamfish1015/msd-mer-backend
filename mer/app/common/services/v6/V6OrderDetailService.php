<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · GAP-2 · 订单详情（GET /v6/api/order/detail/{order_id}）
// +----------------------------------------------------------------------
// | 数据源：eb_store_order（主）+ eb_store_order_product（商品明细）
// |         + eb_merchant（商户名）+ eb_store_order_status（操作记录/时间推导）
// |         + eb_meishida_after_sale（售后/退款状态，用于可执行动作）
// |         + eb_msd_logistics_batch（同城批次状态，用于能否改派）
// | 四区块：items 商品明细 / address 收货与地址 / payment 支付与金额 / operations 操作记录
// | 口径：
// |   1) 可见性与 /v6/api/order/list 完全同源（同一 baseQuery：is_del=0、
// |      is_system_del=0、排除测试单/测试商户、pay_price>0.01、备注含「支付测试」，
// |      超管可 include_test=1 放开）→ 列表里能看到的单，详情一定打得到；
// |      看不到的一律 404（不区分「不存在」与「不在数据范围」，防探测）。
// |   2) PII 一律脱敏，且**永不返回原文**：姓名只留姓、手机号 138****1234、
// |      地址只到区/县、操作记录里的手机号/身份证/银行卡/邮箱按正则二次清洗、
// |      支付流水号只留末 4 位。
// |      [2026-12-19 B1 修复] 配送员标识 delivery_id 历史上是**完整手机号**（与列表不一致），
// |      本次统一：delivery_id / delivery_phone 一律按手机号脱敏；库里的手机号原文
// |      **不再从接口下发**（含 sensitive 段），确有回访需求走站内通知/客服链路。
// |   3) 敏感块（收货人与地址、支付流水号、商品成本）需要 order.detail.view /
// |      product.cost.view；缺码时该块返回 null + degraded，不返回假数据。
// |   4) 缺数据 null + degraded，禁止 0 兜底（0 只能是真实统计值）。
// |   5) [2026-12-19 B1 新增] 金额口径（本 fork 实测）：
// |      eb_store_order_product.product_price = **行实付金额**（已 ×数量、已扣券后优惠，
// |      写入口径见 app/common/repositories/store/order/StoreOrderCreateRepository.php
// |      「product_price 为行实付金额 = cart.true_price，不是单价」），
// |      eb_store_order_product.total_price = **行商品总价（优惠前）**，
// |      行单价 = cart_info.price_snapshot.unit_price（下单时阶梯价快照）。
// |      → 明细行下发 unit_price / subtotal_before_discount / discount_amount /
// |        line_pay_amount；老字段 price/total_price 保留但语义写清（price=单价）。
// |   6) [2026-12-19 B1 新增] actions：可执行动作**只列后端已有接口**，
// |      按「订单状态 + 售后/批次状态 + 当前操作人权限」下发；没有接口的能力
// |      放在 actions.unavailable 里说明原因，不下发假按钮。
// |   7) [2026-12-19 B1 新增] 时间：收货/完成**后端没有独立业务时间字段**。
// |      收货时间取 eb_store_order.logistics_signed_at（字段，优先），否则取
// |      订单日志 change_type=take；完成时间取订单日志 change_type=over/auto_over。
// |      推导值一律带 source 标识；无记录返回 null（不按状态编造）。
// | 只读：本类只有 SELECT，不写库、不写审计表。
// +----------------------------------------------------------------------

namespace app\common\services\v6;

use app\common\services\meishida\OrderSkuSnapshotService;
use app\common\services\meishida\logistics\LogisticsSupport;
use app\common\services\meishida\TestDataIsolationService;
use think\facade\Db;

class V6OrderDetailService
{
    /** 支付方式文案（只登记生产已确认的微信系下标；未登记值返回 null + degraded） */
    public const PAY_TYPE_TEXT = [
        1 => '微信支付',
        2 => '微信小程序支付',
        3 => '微信 H5 支付',
        6 => '微信扫码支付',
        8 => '微信付款码支付',
    ];

    /** 可改派/派单的批次状态（与 app\common\services\v6write\V6FulfillAssignService::ASSIGNABLE_STATUS 同源） */
    public const ASSIGNABLE_BATCH_STATUS = ['draft', 'sorting', 'assembled'];

    /** 批次状态中文（与 V6FulfillAssignService::BATCH_STATUS_TEXT 同源，取不到的按原值展示） */
    public const BATCH_STATUS_TEXT = [
        'draft' => '待配货',
        'sorting' => '分拣中',
        'assembled' => '待发车',
        'shipped' => '已发车',
        'delivered' => '已送达',
        'cancelled' => '已取消',
    ];

    /** 售后审核状态（与 eb_meishida_after_sale.status 同源：1 待商家审核 / 2 已同意 / 3 已拒绝 / 4 已撤销） */
    public const AFTER_SALE_STATUS_TEXT = [
        1 => '待商家审核',
        2 => '已同意',
        3 => '已拒绝',
        4 => '已撤销',
    ];

    /** 退款状态（与 app\common\repositories\meishida\AfterSaleRepository 同源） */
    public const REFUND_STATUS_TEXT = [
        0 => '待退款',
        1 => '退款中',
        2 => '已退款',
        -1 => '退款失败',
    ];

    /** 订单日志里代表「发货」的 change_type 前缀 */
    private const DELIVERY_LOG_PREFIX = 'delivery_';

    /** 金额口径文案（前端原样展示，不进错误提示） */
    public const MONEY_RULE_ITEMS =
        '本 fork 口径：行单价=cart_info.price_snapshot.unit_price（下单阶梯价快照），'
        . 'subtotal_before_discount=行商品总价（优惠前）=单价×数量，'
        . 'line_pay_amount=行实付金额（已扣券后优惠，即 eb_store_order_product.product_price），'
        . 'discount_amount=优惠前-行实付；items.amount=各行优惠前合计，items.amount_pay=各行实付合计';
    public const MONEY_RULE_PAYMENT =
        '含运费不含税（pay_price 含 pay_postage）；两位小数字符串';
    public const TIME_RULE =
        'create_time/pay_time 为订单表原值；发货时间取订单日志 delivery_* 最早一条；'
        . '收货时间优先取订单表 logistics_signed_at，否则取订单日志 take；'
        . '完成时间取订单日志 over/auto_over；推导值都带 *_source，无记录一律 null（不按状态编造）';
    public const ACTION_RULE =
        'actions 只列后端已有接口（POST /v6/api/notice/send、/v6/api/fulfill/assign、'
        . '/v6/api/refund/decide、/v6/api/refund/register、/v6/api/refund/register/confirm、'
        . 'GET /v6/api/refund/detail）；按订单状态+售后/批次状态+操作人权限下发；'
        . 'enabled=false 表示权不足或前置条件不满足，disabled_reason 给人话；'
        . 'actions.unavailable 列出「想做但后端没有接口」的能力，前端不要渲染成按钮';

    /** 订单主表取字段（与列表同源 + 详情需要的地址/支付/优惠字段 + 时间推导字段） */
    private function fields(): string
    {
        return 'o.order_id,o.order_sn,o.mer_id,o.uid,o.real_name,o.user_phone,o.user_address,'
            . 'o.total_num,o.total_price,o.total_postage,o.pay_price,o.pay_postage,o.coupon_price,'
            . 'o.platform_coupon_price,o.paid,o.pay_time,o.pay_type,o.create_time,o.status,'
            . 'o.delivery_type,o.delivery_name,o.delivery_id,o.mark,o.admin_mark,o.remark,'
            . 'o.transaction_id,o.logistics_status,o.logistics_no,o.logistics_batch_no,'
            . 'o.logistics_updated_at,o.logistics_signed_at,o.verify_time,'
            . 'o.msd_trade_stage,o.msd_quoted,o.refund_switch';
    }

    /**
     * 订单详情。
     *
     * @param array $lookup ['order_id'=>int, 'order_sn'=>string] 至少一个
     * @param array $admin  平台管理员行（eb_system_admin）
     * @param bool  $includeTest 超管放开测试单
     * @return array{found:bool, reason:string, data:?array, degraded:array}
     */
    public function detail(array $lookup, array $admin, bool $includeTest = false): array
    {
        $orderId = (int)($lookup['order_id'] ?? 0);
        $orderSn = trim((string)($lookup['order_sn'] ?? ''));
        if ($orderId <= 0 && $orderSn === '') {
            return ['found' => false, 'reason' => 'missing_key', 'data' => null, 'degraded' => []];
        }

        $degraded = [];
        $row = null;
        try {
            $q = $this->baseQuery($includeTest);
            if ($orderId > 0) {
                $q->where('o.order_id', $orderId);
            } else {
                $q->where('o.order_sn', $orderSn);
            }
            $row = $q->field($this->fields())->find();
        } catch (\Throwable $e) {
            return ['found' => false, 'reason' => 'source_unavailable', 'data' => null, 'degraded' => ['order.detail.source.unavailable']];
        }
        if (!$row) {
            return ['found' => false, 'reason' => 'not_found', 'data' => null, 'degraded' => $degraded];
        }

        /** @var V6PlatformPermService $perm */
        $perm = app()->make(V6PlatformPermService::class);
        $canDetail = (bool)$perm->can($admin, 'order.detail.view');
        $canCost = (bool)$perm->can($admin, 'product.cost.view');

        if (!$canDetail) {
            $degraded[] = 'order.pii.permission';
        }
        if (!$canCost) {
            $degraded[] = 'product.cost.permission';
        }

        $orderId = (int)$row['order_id'];
        $statusRows = $this->statusRows($orderId, $degraded);
        $afterSaleRows = $this->afterSaleRows($orderId);
        $batch = $this->batchInfo((string)($row['logistics_batch_no'] ?? ''));

        $data = $this->formatBase($row, $degraded);
        $data['items'] = $this->items($orderId, $canCost, $degraded);
        $data['address'] = $canDetail ? $this->address($row) : null;
        $data['payment'] = $this->payment($row, $canDetail, $degraded);
        $data['operations'] = $this->operations($statusRows, $degraded);
        $data['times'] = $this->times($row, $statusRows);
        $data['actions'] = $this->actions($row, $admin, $perm, $batch, $afterSaleRows, (string)($data['left_text'] ?? ''));
        $data['sensitive'] = $canDetail ? 1 : 0;
        $data['sensitive_detail'] = $this->sensitiveDetail($row, $canDetail);
        $data['degraded'] = array_values(array_unique($degraded));

        return ['found' => true, 'reason' => 'ok', 'data' => $data, 'degraded' => array_values(array_unique($degraded))];
    }

    // ==================================================================
    // 查询基座（与 /v6/api/order/list 同源，改一处必须同步另一处）
    // ==================================================================

    private function baseQuery(bool $includeTest)
    {
        $q = Db::name('store_order')->alias('o')->where('o.is_del', 0)->where('o.is_system_del', 0);
        if (!$includeTest) {
            TestDataIsolationService::excludeTestOrders($q, 'o.order_id');
            TestDataIsolationService::excludeTestMerchants($q, 'o.mer_id');
            $q->where('o.pay_price', '>', 0.01);
            $q->where(function ($sub) {
                $sub->whereRaw('(o.mark IS NULL OR o.mark NOT LIKE ?)', ['%支付测试%']);
                $sub->whereRaw('(o.admin_mark IS NULL OR o.admin_mark NOT LIKE ?)', ['%支付测试%']);
                $sub->whereRaw('(o.remark IS NULL OR o.remark NOT LIKE ?)', ['%支付测试%']);
                $sub->whereRaw('(o.real_name IS NULL OR o.real_name NOT LIKE ?)', ['%支付测试%']);
            });
        }
        return $q;
    }

    // ==================================================================
    // 区块 0：平铺行（前端 RawOrderDetailRow 直接消费）
    // ==================================================================

    private function formatBase(array $r, array &$degraded): array
    {
        $status = (int)$r['status'];
        $paid = (int)$r['paid'];
        if ($paid === 0 && $status !== -1) {
            $statusCode = -2;
            $statusText = '待付款';
        } else {
            $statusCode = $status;
            $statusText = V6OrderService::STATUS_TEXT[$status] ?? null;
            if ($statusText === null) {
                $degraded[] = 'order.status.unknown';
            }
        }

        $deliveryType = (string)($r['delivery_type'] ?? '');
        $deliveryText = V6OrderService::DELIVERY_TYPE_TEXT[$deliveryType] ?? null;
        if ($deliveryType !== '' && $deliveryText === null) {
            $degraded[] = 'order.delivery_type.unknown';
        }

        $payType = (int)($r['pay_type'] ?? 0);
        $payTypeText = self::PAY_TYPE_TEXT[$payType] ?? null;
        if ($payType > 0 && $payTypeText === null) {
            $degraded[] = 'order.pay_type.unknown';
        }

        $logisticsStatus = trim((string)($r['logistics_status'] ?? ''));
        $logisticsText = null;
        if ($logisticsStatus !== '') {
            $logisticsText = LogisticsSupport::LOGISTICS_STATUS_TEXT[$logisticsStatus] ?? $logisticsStatus;
        }

        $merName = $this->merName((int)$r['mer_id']);

        // [2026-12-19 B1] 配送员标识统一脱敏：库里 delivery_id 存的是手机号（与 /order/list 同口径）
        $deliveryIdMasked = self::maskDeliveryId($r['delivery_id'] ?? '');
        $receiverName = V6Pii::name($r['real_name'] ?? '');
        $receiverPhone = V6Pii::phone($r['user_phone'] ?? '');

        $base = [
            'order_id' => (int)$r['order_id'],
            'order_sn' => (string)$r['order_sn'],
            'mer_id' => (int)$r['mer_id'],
            'mer_name' => $merName,
            'buyer_name' => $receiverName,
            'buyer_phone' => $receiverPhone,
            'total_num' => (int)($r['total_num'] ?? 0),
            'total_price' => V6Support::moneyOrNull($r['total_price'] ?? null),
            'total_postage' => V6Support::moneyOrNull($r['total_postage'] ?? null),
            'pay_price' => V6Support::moneyOrNull($r['pay_price'] ?? null),
            'pay_postage' => V6Support::moneyOrNull($r['pay_postage'] ?? null),
            'coupon_price' => V6Support::moneyOrNull($r['coupon_price'] ?? null),
            'platform_coupon_price' => V6Support::moneyOrNull($r['platform_coupon_price'] ?? null),
            'paid' => $paid,
            'pay_time' => $r['pay_time'] ?: null,
            'pay_type' => $payType,
            'pay_type_text' => $payTypeText,
            'create_time' => (string)($r['create_time'] ?? ''),
            'status' => $statusCode,
            'status_text' => $statusText,
            'delivery_type' => $deliveryType,
            'delivery_type_text' => $deliveryText,
            'delivery_name' => (string)($r['delivery_name'] ?? '') ?: null,
            // delivery_id / delivery_phone：配送员手机号，一律脱敏（永不返回完整号）
            'delivery_id' => $deliveryIdMasked,
            'delivery_phone' => $deliveryIdMasked,
            'delivery_id_masked' => $deliveryIdMasked === null ? null : 1,
            'delivery_mask_rule' => '配送员手机号 138****1234（与 /order/list 同口径，完整号不经接口下发）',
            // 收货人别名（顶层，脱敏）：address 块需要 order.detail.view，缺码时前端仍能展示脱敏收货人
            'receiver_name' => $receiverName,
            'receiver_phone' => $receiverPhone,
            'logistics_status' => $logisticsStatus !== '' ? $logisticsStatus : null,
            'logistics_status_text' => $logisticsText,
            'logistics_no' => (string)($r['logistics_no'] ?? '') ?: null,
            'logistics_batch_no' => (string)($r['logistics_batch_no'] ?? '') ?: null,
            'logistics_updated_at' => (string)($r['logistics_updated_at'] ?? '') ?: null,
            'msd_trade_stage' => (int)($r['msd_trade_stage'] ?? 0),
            'msd_quoted' => (int)($r['msd_quoted'] ?? 0),
            'remark' => (string)($r['mark'] ?? '') ?: null,
            'shift' => null,
            'delivery_date' => null,
            'cutoff_at' => null,
            'deadline_at' => null,
            'left_seconds' => null,
            'late_minutes' => null,
            'left_text' => null,
        ];

        // 剩余发货时长：复用已上线 LogisticsSupport（与订单列表同源）
        try {
            $rules = LogisticsSupport::slotRules();
            $nowTs = time();
            $slot = LogisticsSupport::deliverySlotFrom($rules, (string)($r['create_time'] ?? ''), $nowTs);
            $rem = LogisticsSupport::remainingFrom($rules, (string)$slot['delivery_date'], (string)$slot['shift'], $nowTs);
            $base['shift'] = $rem['shift'];
            $base['delivery_date'] = $rem['delivery_date'];
            $base['cutoff_at'] = $rem['cutoff_at'];
            $base['deadline_at'] = $rem['deadline_at'];
            $base['left_seconds'] = $rem['left_seconds'];
            $base['late_minutes'] = $rem['late_minutes'];
            $base['left_text'] = $rem['left_seconds'] >= 0
                ? '剩余 ' . $this->durationText($rem['left_seconds'])
                : '已超时 ' . $this->durationText(-$rem['left_seconds']);
        } catch (\Throwable $e) {
            $degraded[] = 'order.remaining';
        }

        return $base;
    }

    // ==================================================================
    // 区块 1：商品明细（eb_store_order_product + cart_info 快照）
    // ==================================================================
    //
    // [2026-12-19 B1] 金额口径修正（根因）：
    //   原实现把 eb_store_order_product.product_price 当「单价」下发（price 字段），
    //   但本 fork 写单时该列存的是**行实付金额**（= cart.true_price，已乘数量、已扣券后优惠），
    //   于是 990939 这种单出现「单价 ¥1.00 × 2 件 = 小计 ¥1.00」的观感（数据没错，映射错）。
    //   现在：unit_price 取 cart_info.price_snapshot.unit_price（下单阶梯价快照，权威），
    //   无快照时用 total_price/product_num 推导并标注来源；price 保留为「单价」兼容字段。

    private function items(int $orderId, bool $canCost, array &$degraded): array
    {
        $out = [
            'list' => [], 'total' => null, 'amount' => null,
            'amount_pay' => null, 'amount_before_discount' => null, 'amount_discount' => null,
            'unit_price_available' => null, 'discount_reconciled' => null,
            'money_rule' => self::MONEY_RULE_ITEMS,
        ];
        try {
            $rows = Db::name('store_order_product')
                ->where('order_id', $orderId)
                ->order('order_product_id', 'asc')
                ->select()->toArray();
        } catch (\Throwable $e) {
            $degraded[] = 'order.items.unavailable';
            $out['degraded'] = ['order.items.unavailable'];
            return $out;
        }

        $amountCents = 0;         // 优惠前合计
        $amountPayCents = 0;      // 行实付合计
        $amountKnown = true;
        $unitMissing = 0;
        $unitKnown = 0;
        $reconciledAll = true;

        foreach ($rows as $r) {
            $ci = json_decode((string)($r['cart_info'] ?? ''), true);
            if (!is_array($ci)) {
                $ci = [];
            }
            $prod = isset($ci['product']) && is_array($ci['product']) ? $ci['product'] : [];
            $attr = isset($ci['productAttr']) && is_array($ci['productAttr']) ? $ci['productAttr'] : [];
            $snap = isset($ci['price_snapshot']) && is_array($ci['price_snapshot']) ? $ci['price_snapshot'] : [];
            // 规格级单位/包装规格：订单快照优先；历史订单无快照时回退当前 SKU → 商品级
            $skuUnit = OrderSkuSnapshotService::resolve($ci, (int)($r['product_id'] ?? 0), (string)($r['product_sku'] ?? ''));

            $name = trim((string)($prod['store_name'] ?? ''));
            if ($name === '') {
                $degraded[] = 'order.items.name.missing';
            }
            $image = trim((string)($prod['image'] ?? ($attr['image'] ?? '')));
            $sku = trim((string)($attr['sku'] ?? ''));
            $num = (int)($r['product_num'] ?? 0);

            // subtotal_before_discount = total_price（行商品总价，优惠前）
            $subtotal = V6Support::moneyOrNull($r['total_price'] ?? null);
            // line_pay_amount = product_price（本 fork：行实付金额，已乘数量、已扣券后优惠）
            $linePay = V6Support::moneyOrNull($r['product_price'] ?? null);

            // 行单价：优先下单快照；无快照则用 total_price/数量 推导（标注来源）
            $unitPrice = null;
            $unitSource = null;
            if (isset($snap['unit_price']) && is_numeric($snap['unit_price'])) {
                $unitPrice = V6Support::moneyOrNull($snap['unit_price']);
                $unitSource = 'cart_info.price_snapshot.unit_price';
            } elseif ($num > 0 && $subtotal !== null) {
                $unitPrice = self::centsToAmount((int)round(self::toCents($subtotal) / $num));
                $unitSource = 'derived.total_price/product_num';
            }
            if ($unitPrice === null) {
                $unitMissing++;
            } else {
                $unitKnown++;
            }

            // 行优惠 = 优惠前 - 行实付（分计算，避免浮点）
            $discount = null;
            if ($subtotal !== null && $linePay !== null) {
                $discount = self::centsToAmount(self::toCents($subtotal) - self::toCents($linePay));
            }

            // 优惠构成（行级优惠列，单位元）
            $breakdown = [
                'coupon_price' => V6Support::moneyOrNull($r['coupon_price'] ?? null),
                'platform_coupon_price' => V6Support::moneyOrNull($r['platform_coupon_price'] ?? null),
                'svip_discount' => V6Support::moneyOrNull($r['svip_discount'] ?? null),
                'merchant_member_discount_price' => V6Support::moneyOrNull($r['merchant_member_discount_price'] ?? null),
                'integral_price' => V6Support::moneyOrNull($r['integral_price'] ?? null),
            ];
            $breakdownCents = 0;
            foreach ($breakdown as $v) {
                $breakdownCents += self::toCents($v);
            }
            $reconciled = $discount !== null && abs($breakdownCents - self::toCents($discount)) <= 1;
            if (!$reconciled) {
                $reconciledAll = false;
            }

            $cost = null;
            if ($canCost) {
                $cost = V6Support::moneyOrNull($r['cost'] ?? null);
            }

            if ($subtotal === null || $linePay === null) {
                $amountKnown = false;
            } else {
                $amountCents += self::toCents($subtotal);
                $amountPayCents += self::toCents($linePay);
            }

            $out['list'][] = [
                'order_product_id' => (int)($r['order_product_id'] ?? 0),
                'product_id' => (int)($r['product_id'] ?? 0),
                'store_name' => $name !== '' ? $name : null,
                'image' => $image !== '' ? $image : null,
                'sku' => $sku !== '' ? $sku : null,
                // unit_name 改为该行 SKU 的售卖单位（快照 → 当前 SKU → 商品级），不再直接取商品级
                'unit_name' => $skuUnit['unit'] !== '' ? $skuUnit['unit'] : null,
                'box_spec' => $skuUnit['box_spec'] !== '' ? $skuUnit['box_spec'] : null,
                // price 保留兼容：语义已改为「行单价」（= unit_price），不再是行实付金额
                'price' => $unitPrice,
                'unit_price' => $unitPrice,
                'price_source' => $unitSource,
                'product_num' => $num,
                // total_price 保留兼容：语义 = 行商品总价（优惠前）
                'total_price' => $subtotal,
                'subtotal_before_discount' => $subtotal,
                'discount_amount' => $discount,
                'discount_breakdown' => $breakdown,
                'discount_reconciled' => $reconciled,
                // 行实付金额（本 fork 的 product_price 列原义）
                'line_pay_amount' => $linePay,
                'cost' => $cost,
                'is_refund' => (int)($r['is_refund'] ?? 0),
                'refund_num' => (int)($r['refund_num'] ?? 0),
                'refund_switch' => (int)($r['refund_switch'] ?? 0),
            ];
        }

        $out['total'] = count($out['list']);
        $out['amount'] = $amountKnown && $out['list'] ? $this->centsToAmount($amountCents) : null;
        $out['amount_before_discount'] = $out['amount'];
        $out['amount_pay'] = $amountKnown && $out['list'] ? $this->centsToAmount($amountPayCents) : null;
        $out['amount_discount'] = ($amountKnown && $out['list'])
            ? $this->centsToAmount($amountCents - $amountPayCents)
            : null;
        $out['unit_price_available'] = $out['list'] ? ($unitMissing === 0) : null;
        $out['discount_reconciled'] = $out['list'] ? $reconciledAll : null;
        $out['degraded'] = array_values(array_filter($degraded, static function ($d) {
            return strpos((string)$d, 'order.items.') === 0;
        }));
        return $out;
    }

    // ==================================================================
    // 区块 2：收货与地址（PII 脱敏：只到区/县）
    // ==================================================================

    private function address(array $r): array
    {
        return [
            'available' => true,
            'name' => V6Pii::name($r['real_name'] ?? ''),
            'phone' => V6Pii::phone($r['user_phone'] ?? ''),
            'address' => V6Pii::address($r['user_address'] ?? ''),
            'masked' => 1,
            'mask_rule' => '姓名只留姓 / 手机号 138****1234 / 地址保留到区（县）',
        ];
    }

    // ==================================================================
    // 区块 3：支付与金额
    // ==================================================================

    private function payment(array $r, bool $canSensitive, array &$degraded): array
    {
        $payType = (int)($r['pay_type'] ?? 0);
        $method = self::PAY_TYPE_TEXT[$payType] ?? null;
        return [
            'pay_price' => V6Support::moneyOrNull($r['pay_price'] ?? null),
            'pay_postage' => V6Support::moneyOrNull($r['pay_postage'] ?? null),
            'total_price' => V6Support::moneyOrNull($r['total_price'] ?? null),
            'total_postage' => V6Support::moneyOrNull($r['total_postage'] ?? null),
            'coupon_price' => V6Support::moneyOrNull($r['coupon_price'] ?? null),
            'platform_coupon_price' => V6Support::moneyOrNull($r['platform_coupon_price'] ?? null),
            'paid' => (int)($r['paid'] ?? 0),
            'pay_type' => $payType,
            'pay_type_text' => $method,
            'pay_time' => $r['pay_time'] ?: null,
            'transaction_id' => $canSensitive ? V6Pii::transactionId($r['transaction_id'] ?? '') : null,
            'money_rule' => self::MONEY_RULE_PAYMENT,
        ];
    }

    // ==================================================================
    // 区块 4：操作记录（eb_store_order_status；文本内嵌 PII 二次清洗）
    // ==================================================================

    /** 只读订单日志（供 operations 与 times 共用；失败不抛，degraded 由调用方口径决定） */
    private function statusRows(int $orderId, array &$degraded): array
    {
        try {
            return Db::name('store_order_status')
                ->where('order_id', $orderId)
                ->order('change_time', 'asc')
                ->limit(100)
                ->select()->toArray();
        } catch (\Throwable $e) {
            $degraded[] = 'order.operations.unavailable';
            return [];
        }
    }

    private function operations(array $rows, array &$degraded): array
    {
        $out = ['list' => [], 'total' => null, 'empty' => null, 'empty_text' => null];
        $unavailable = in_array('order.operations.unavailable', $degraded, true);
        if ($unavailable) {
            $out['degraded'] = ['order.operations.unavailable'];
            $out['empty'] = null;
            return $out;
        }
        foreach ($rows as $r) {
            $out['list'][] = [
                'change_type' => (string)($r['change_type'] ?? ''),
                'change_message' => V6Pii::text($r['change_message'] ?? '', 200),
                'nickname' => V6Pii::name($r['nickname'] ?? ''),
                'user_type' => (int)($r['user_type'] ?? 0),
                'change_time' => (string)($r['change_time'] ?? '') ?: null,
            ];
        }
        $out['total'] = count($out['list']);
        // [2026-12-19 B1] 空日志时明确告知（不是错误，也不编造节点）
        $out['empty'] = $out['total'] === 0;
        $out['empty_text'] = $out['empty'] ? '这笔订单没有操作日志记录（eb_store_order_status 无行）' : null;
        $out['degraded'] = array_values(array_filter($degraded, static function ($d) {
            return strpos((string)$d, 'order.operations.') === 0;
        }));
        return $out;
    }

    // ==================================================================
    // 区块 5：[2026-12-19 B1 新增] 时间（收货/完成时间推导 + 来源标识）
    // ==================================================================
    //
    // 事实（实测 2026-12-19）：eb_store_order 没有「收货时间/完成时间」业务字段；
    // 有 logistics_signed_at（签收时间，B6 签收链路写入）与 verify_time（核销时间）。
    // 因此：收货时间 = logistics_signed_at → 否 → 订单日志 take；完成时间 = 订单日志 over/auto_over。
    // 全部带 source；没有就 null，绝不按 status 反推编造。

    private function times(array $r, array $statusRows): array
    {
        $deliveryTime = null;
        foreach ($statusRows as $s) {
            $type = (string)($s['change_type'] ?? '');
            if (strpos($type, self::DELIVERY_LOG_PREFIX) === 0) {
                $t = trim((string)($s['change_time'] ?? ''));
                if ($t !== '') {
                    $deliveryTime = $t;
                    break;
                }
            }
        }
        $takeTime = null;
        $overTime = null;
        foreach ($statusRows as $s) {
            $type = (string)($s['change_type'] ?? '');
            $t = trim((string)($s['change_time'] ?? ''));
            if ($t === '') {
                continue;
            }
            if ($type === 'take' && $takeTime === null) {
                $takeTime = $t;
            }
            if (($type === 'over' || $type === 'auto_over') && $overTime === null) {
                $overTime = $t;
            }
        }

        $signedAt = trim((string)($r['logistics_signed_at'] ?? ''));
        $receiveTime = null;
        $receiveSource = null;
        if ($signedAt !== '') {
            $receiveTime = $signedAt;
            $receiveSource = 'order.logistics_signed_at';
        } elseif ($takeTime !== null) {
            $receiveTime = $takeTime;
            $receiveSource = 'order_status.take';
        }

        return [
            'create_time' => (string)($r['create_time'] ?? '') ?: null,
            'pay_time' => $r['pay_time'] ?: null,
            'delivery_time' => $deliveryTime,
            'delivery_time_source' => $deliveryTime !== null ? 'order_status.delivery_*' : null,
            'receive_time' => $receiveTime,
            'receive_time_source' => $receiveSource,
            'finish_time' => $overTime,
            'finish_time_source' => $overTime !== null ? 'order_status.over|auto_over' : null,
            'time_rule' => self::TIME_RULE,
        ];
    }

    // ==================================================================
    // 区块 6：[2026-12-19 B1 新增] 可执行动作（只列后端已有接口）
    // ==================================================================

    /**
     * @param array $row           订单主表行
     * @param array $admin         当前操作人
     * @param V6PlatformPermService $perm 判权服务
     * @param array|null $batch    同城批次行（无则 null）
     * @param array $afterSaleRows 该订单售后单（按 id 倒序）
     * @param string $leftText     剩余发货时长文案（formatBase 已算好，进催发货通知正文）
     */
    private function actions(array $row, array $admin, V6PlatformPermService $perm, ?array $batch, array $afterSaleRows, string $leftText = ''): array
    {
        $orderSn = (string)($row['order_sn'] ?? '');
        $merId = (int)($row['mer_id'] ?? 0);
        $status = (int)($row['status'] ?? 0);
        $paid = (int)($row['paid'] ?? 0);
        $batchNo = trim((string)($row['logistics_batch_no'] ?? ''));

        $list = [];
        $unavailable = [];

        $canNotice = $perm->can($admin, 'notice.edit');
        $canAssign = $perm->can($admin, 'fulfill.batch.edit');
        $canRefundAudit = $perm->can($admin, 'order.refund.audit');
        $canOrderView = $perm->can($admin, 'order.view');

        // ---------- ① 待发货：催发货（真接口：站内通知发给商户） ----------
        if ($paid === 1 && $status === 0) {
            $leftText = trim($leftText);
            $waited = $leftText !== '' ? $leftText : '';
            $content = '订单 ' . $orderSn . ' 已支付' . ($waited !== '' ? '（' . $waited . '）' : '') . '，'
                . '仍未发货，请尽快在商户端「待发货」处理；如无法发货请联系平台运营。';
            $enabled = $canNotice && $merId > 0;
            $list[] = [
                'code' => 'ship.remind',
                'label' => '催发货',
                'group' => 'ship',
                'kind' => 'write',
                'method' => 'POST',
                'path' => '/v6/api/notice/send',
                'body' => [
                    'title' => '待发货提醒：' . $orderSn,
                    'content' => $content,
                    'type' => 'system',
                    'audience' => 'merchant',
                    'mer_ids' => $merId > 0 ? [$merId] : [],
                ],
                'requires' => [],
                'perm' => 'notice.edit',
                'enabled' => $enabled,
                'disabled_reason' => $enabled ? null : ($merId <= 0 ? '这笔订单缺少商户信息，发不了提醒' : '当前账号没有「发公告/通知」权限（notice.edit）'),
                'danger' => false,
                'confirm' => '给品牌发一条站内提醒（品牌端站内消息，不推微信）',
                'idempotency' => 'request_id',
                'note' => '只落站内消息，不承诺微信/短信触达',
            ];
            $unavailable[] = [
                'code' => 'order.ship',
                'label' => '平台发货',
                'reason' => '平台端没有发货接口：发货在品牌端完成（POST /m6/api/order/ship，权限 order.ship）；平台侧只能催发货',
            ];
        }

        // ---------- ② 同城派单/改派（真接口：fulfill/assign，仅未发车批次可派） ----------
        if ($paid === 1 && in_array($status, [0, 1], true) && $batchNo !== '') {
            if ($batch === null) {
                $unavailable[] = [
                    'code' => 'fulfill.reassign',
                    'label' => '改派配送员',
                    'reason' => '订单上的批次号 ' . $batchNo . ' 在配送批次表里查不到，无法改派',
                ];
            } else {
                $batchStatus = (string)($batch['status'] ?? '');
                $batchStatusText = self::BATCH_STATUS_TEXT[$batchStatus] ?? $batchStatus;
                $assignable = in_array($batchStatus, self::ASSIGNABLE_BATCH_STATUS, true);
                if (!$assignable) {
                    $unavailable[] = [
                        'code' => 'fulfill.reassign',
                        'label' => '改派配送员',
                        'reason' => '批次 ' . $batchNo . ' 当前为「' . $batchStatusText . '」，已发车的批次不能改派（仅待配货/分拣中/待发车可派单）',
                    ];
                } else {
                    $enabled = $canAssign;
                    $list[] = [
                        'code' => 'fulfill.reassign',
                        'label' => '改派配送员',
                        'group' => 'fulfill',
                        'kind' => 'form',
                        'method' => 'POST',
                        'path' => '/v6/api/fulfill/assign',
                        'body' => [
                            'batch_no' => $batchNo,
                            'order_sns' => [$orderSn],
                        ],
                        'requires' => [[
                            'field' => 'staff_id',
                            'label' => '配送员ID',
                            'required' => true,
                            'hint' => '从 GET /v6/api/fulfill/courier/list 选配送员（该列表需 fulfill.delivery.config 权限）',
                        ]],
                        'perm' => 'fulfill.batch.edit',
                        'enabled' => $enabled,
                        'disabled_reason' => $enabled ? null : '当前账号没有「批次/交接编辑」权限（fulfill.batch.edit）',
                        'danger' => false,
                        'confirm' => '把这笔订单改派给另一位配送员（批次 ' . $batchNo . ' 当前为「' . $batchStatusText . '」）',
                        'idempotency' => null,
                        'note' => '复用 OpsStaffDispatchService 派单链路，会写派单人/时间与批次节点',
                    ];
                }
            }
        }

        // ---------- ③ 售后/退款处置（真接口：refund/decide、refund/register、refund/register/confirm、refund/detail） ----------
        $afterSaleActions = $this->afterSaleActions($afterSaleRows, $canRefundAudit, $canOrderView);
        foreach ($afterSaleActions['list'] as $a) {
            $list[] = $a;
        }
        foreach ($afterSaleActions['unavailable'] as $u) {
            $unavailable[] = $u;
        }

        // ---------- ④ 已完成类订单：明确「退款登记」的前置条件（接口真实存在，但不是无条件可点） ----------
        if ($paid === 1 && in_array($status, [2, 3], true) && !$afterSaleActions['has_active']) {
            $list[] = [
                'code' => 'refund.register',
                'label' => '退款登记',
                'group' => 'refund',
                'kind' => 'form',
                'method' => 'POST',
                'path' => '/v6/api/refund/register',
                'body' => ['after_sale_id' => null, 'channel' => 'wechat'],
                'requires' => [
                    ['field' => 'after_sale_id', 'label' => '售后工单ID', 'required' => true, 'hint' => '本单暂无售后单'],
                    ['field' => 'trade_no', 'label' => '渠道流水号/回单号', 'required' => true],
                    ['field' => 'real_amount', 'label' => '实退金额', 'required' => true],
                    ['field' => 'refund_time', 'label' => '退款时间', 'required' => true],
                    ['field' => 'voucher_images', 'label' => '退款凭证图(1-5张)', 'required' => true],
                ],
                'perm' => 'order.refund.audit',
                'enabled' => false,
                'disabled_reason' => '这笔订单还没有可登记的售后单：需先由买家/品牌发起售后并审核通过（平台端没有「新建售后单」接口）',
                'danger' => false,
                'confirm' => null,
                'idempotency' => null,
                'note' => '接口存在，但必须先有 eb_meishida_after_sale 工单；无工时按钮置灰，不造假',
            ];
            $unavailable[] = [
                'code' => 'after_sale.create',
                'label' => '新建售后单/发起退款',
                'reason' => 'V6 平台端没有「新建售后单」接口；售后由买家（小程序）或品牌发起。旧系统有 /sys/meishida/order/b2b-refund，但鉴权/信封不同，本包不下发以免前端混用两套鉴权',
            ];
        }

        // ---------- ⑤ 待收货：催配送没有接口，明确说明（不造按钮） ----------
        if ($paid === 1 && $status === 1) {
            $unavailable[] = [
                'code' => 'order.urge_delivery',
                'label' => '催配送/催单',
                'reason' => '没有「按订单催配送员」的后端接口；如需催办请联系配送员或走客服会话',
            ];
        }

        $enabledCount = 0;
        foreach ($list as $a) {
            if (!empty($a['enabled'])) {
                $enabledCount++;
            }
        }

        // 去重 unavailable（同一 code 只留第一条）
        $seen = [];
        $unavailableOut = [];
        foreach ($unavailable as $u) {
            $code = (string)($u['code'] ?? '');
            if ($code === '' || isset($seen[$code])) {
                continue;
            }
            $seen[$code] = true;
            $unavailableOut[] = $u;
        }

        return [
            'list' => $list,
            'total' => count($list),
            'enabled_count' => $enabledCount,
            'actor' => [
                'admin_id' => (int)($admin['admin_id'] ?? 0),
                'is_super' => V6PlatformPermService::isSuper($admin),
                'perms' => [
                    'notice.edit' => $canNotice,
                    'fulfill.batch.edit' => $canAssign,
                    'order.refund.audit' => $canRefundAudit,
                    'order.view' => $canOrderView,
                ],
            ],
            'unavailable' => $unavailableOut,
            'caliber' => self::ACTION_RULE,
        ];
    }

    /**
     * 售后单 → 动作（独立方法便于只读验证时用合成数据核对；不写库）
     *
     * @return array{list:array, unavailable:array, has_active:bool}
     */
    private function afterSaleActions(array $rows, bool $canAudit, bool $canView): array
    {
        $out = ['list' => [], 'unavailable' => [], 'has_active' => false];
        if (!$rows) {
            return $out;
        }
        $multiple = count($rows) > 1;
        foreach ($rows as $as) {
            $asId = (int)($as['id'] ?? 0);
            if ($asId <= 0) {
                continue;
            }
            $status = (int)($as['status'] ?? 0);
            $refundStatus = (int)($as['refund_status'] ?? 0);
            if ($status === 4) {
                continue; // 已撤销：无动作
            }
            $out['has_active'] = true;
            $suffix = $multiple ? '（售后#' . $asId . '）' : '';
            $statusText = self::AFTER_SALE_STATUS_TEXT[$status] ?? ('状态' . $status);
            $refundText = self::REFUND_STATUS_TEXT[$refundStatus] ?? ('退款状态' . $refundStatus);

            // 只读动作：查看售后单（refund/detail 真实存在）
            if ($canView) {
                $out['list'][] = [
                    'code' => 'refund.detail',
                    'label' => '查看售后单' . $suffix,
                    'group' => 'refund',
                    'kind' => 'read',
                    'method' => 'GET',
                    'path' => '/v6/api/refund/detail',
                    'body' => ['after_sale_id' => $asId],
                    'requires' => [],
                    'perm' => 'order.view',
                    'enabled' => true,
                    'disabled_reason' => null,
                    'danger' => false,
                    'confirm' => null,
                    'idempotency' => null,
                    'note' => '售后状态：' . $statusText . ' / 退款状态：' . $refundText,
                ];
            }

            // 待商家审核 → 同意/驳回（refund/decide）
            if ($status === 1) {
                $out['list'][] = [
                    'code' => 'refund.audit.agree',
                    'label' => '售后同意退款' . $suffix,
                    'group' => 'refund',
                    'kind' => 'form',
                    'method' => 'POST',
                    'path' => '/v6/api/refund/decide',
                    'body' => ['after_sale_id' => $asId, 'decision' => 'agree'],
                    'requires' => [[
                        'field' => 'approved_amount',
                        'label' => '核定金额（可空=按申请金额）',
                        'required' => false,
                        'hint' => '申请金额 ¥' . (string)($as['amount'] ?? '—'),
                    ]],
                    'perm' => 'order.refund.audit',
                    'enabled' => $canAudit,
                    'disabled_reason' => $canAudit ? null : '当前账号没有「退款/售后审核」权限（order.refund.audit）',
                    'danger' => false,
                    'confirm' => '同意这笔售后退款？同意后进入退款发起/人工退款登记环节',
                    'idempotency' => 'X-Idempotency-Key',
                    'note' => '走既有 B2bRefundService 资金链路',
                ];
                $out['list'][] = [
                    'code' => 'refund.audit.refuse',
                    'label' => '售后驳回' . $suffix,
                    'group' => 'refund',
                    'kind' => 'form',
                    'method' => 'POST',
                    'path' => '/v6/api/refund/decide',
                    'body' => ['after_sale_id' => $asId, 'decision' => 'refuse', 'reason' => ''],
                    'requires' => [[
                        'field' => 'reason',
                        'label' => '驳回理由（≥4 字）',
                        'required' => true,
                        'hint' => '会写进售后单与订单日志',
                    ]],
                    'perm' => 'order.refund.audit',
                    'enabled' => $canAudit,
                    'disabled_reason' => $canAudit ? null : '当前账号没有「退款/售后审核」权限（order.refund.audit）',
                    'danger' => true,
                    'confirm' => '驳回这笔售后申请？买家会收到驳回结果',
                    'idempotency' => 'X-Idempotency-Key',
                    'note' => '驳回必填理由（≥4 字）',
                ];
            }

            // 已同意 + 待退款/退款失败 → 退款登记（refund/register）
            if ($status === 2 && ($refundStatus === 0 || $refundStatus === -1)) {
                $out['list'][] = [
                    'code' => 'refund.register',
                    'label' => '退款登记' . $suffix,
                    'group' => 'refund',
                    'kind' => 'form',
                    'method' => 'POST',
                    'path' => '/v6/api/refund/register',
                    'body' => [
                        'after_sale_id' => $asId,
                        'channel' => 'wechat',
                        'real_amount' => V6Support::moneyOrNull($as['approved_amount'] ?? ($as['amount'] ?? null)),
                    ],
                    'requires' => [
                        ['field' => 'trade_no', 'label' => '渠道流水号/回单号', 'required' => true],
                        ['field' => 'refund_time', 'label' => '退款时间', 'required' => true],
                        ['field' => 'voucher_images', 'label' => '退款凭证图(1-5张)', 'required' => true],
                    ],
                    'perm' => 'order.refund.audit',
                    'enabled' => $canAudit,
                    'disabled_reason' => $canAudit ? null : '当前账号没有「退款/售后审核」权限（order.refund.audit）',
                    'danger' => false,
                    'confirm' => '登记一笔已实际打款的退款（登记后售后单进入「退款中」，需再确认）',
                    'idempotency' => 'X-Idempotency-Key',
                    'note' => '渠道枚举：wechat/alipay/bank_transfer/cash/other；实退金额≤核定金额',
                ];
            }

            // 退款中 → 确认已退款（refund/register/confirm）
            if ($refundStatus === 1) {
                $out['list'][] = [
                    'code' => 'refund.register.confirm',
                    'label' => '确认已退款' . $suffix,
                    'group' => 'refund',
                    'kind' => 'form',
                    'method' => 'POST',
                    'path' => '/v6/api/refund/register/confirm',
                    'body' => ['after_sale_id' => $asId],
                    'requires' => [[
                        'field' => 'note',
                        'label' => '确认备注（可空）',
                        'required' => false,
                        'hint' => '会写进退款登记单与订单日志',
                    ]],
                    'perm' => 'order.refund.audit',
                    'enabled' => $canAudit,
                    'disabled_reason' => $canAudit ? null : '当前账号没有「退款/售后审核」权限（order.refund.audit）',
                    'danger' => false,
                    'confirm' => '确认钱已退到买家？确认后售后单置「已退款」（全退时订单置已退款）',
                    'idempotency' => 'X-Idempotency-Key',
                    'note' => '回写 eb_store_refund_order.status=3（REFUND_STATUS_SUCCESS）',
                ];
            }

            if ($status === 2 && $refundStatus === 2) {
                // 已退款：无可执行动作，仅保留查看
                continue;
            }
        }
        return $out;
    }

    /**
     * [2026-12-19 B1] sensitive 段：复用既有机制（sensitive=1/0 + address 缺码置空），
     * 但**不新增完整手机号/地址出口**（红线：脱敏优先，宁少给不给全量手机号）。
     * 这里只回「哪些字段被脱敏、完整值是否可经接口获得」，不让前端误以为拿到了全量。
     */
    private function sensitiveDetail(array $r, bool $canDetail): ?array
    {
        if (!$canDetail) {
            return null;
        }
        return [
            'available' => true,
            'gated_by' => 'order.detail.view',
            'full_value_available' => false,
            'masked_fields' => [
                'buyer_phone', 'receiver_phone', 'delivery_id', 'delivery_phone',
                'receiver_name', 'receiver_address', 'transaction_id',
            ],
            'mask_rule' => '姓名只留姓 / 手机号 138****1234 / 地址只到区县 / 流水号只留末4位；接口层不下发完整手机号与完整地址',
            'full_value_note' => '按 GAP-2 合规口径，接口层不提供完整手机号/地址；回访请走站内通知或客服会话',
        ];
    }

    /** 售后单（只读；失败返回空数组，不新增前端不认识的 degraded 码） */
    private function afterSaleRows(int $orderId): array
    {
        try {
            return Db::name('meishida_after_sale')
                ->where('order_id', $orderId)
                ->where('is_del', 0)
                ->order('id', 'desc')
                ->limit(20)
                ->select()->toArray();
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** 同城批次（只读；取不到返回 null） */
    private function batchInfo(string $batchNo): ?array
    {
        $batchNo = trim($batchNo);
        if ($batchNo === '') {
            return null;
        }
        try {
            $row = Db::name('msd_logistics_batch')->where('batch_no', $batchNo)->find();
            return is_array($row) && $row ? $row : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    // ==================================================================
    // 小工具
    // ==================================================================

    /**
     * [2026-12-19 B1] 配送员标识脱敏（与 V6OrderService::maskDeliveryId 同源，两处必须同步）：
     *   · 内嵌 11 位手机号 → 前 3 后 4；
     *   · 纯数字（≥7 位，非手机号）→ 只留末 4 位；
     *   · 其他字符串 → 首字 + **** + 末字（≤2 字全遮）。
     * 空值返回 null（不返回空串冒充有值）。
     */
    public static function maskDeliveryId($v): ?string
    {
        $s = trim((string)$v);
        if ($s === '') {
            return null;
        }
        if (preg_match('/1[3-9]\d{9}/', $s, $m)) {
            $p = $m[0];
            return str_replace($p, substr($p, 0, 3) . '****' . substr($p, -4), $s);
        }
        if (preg_match('/^\d{7,}$/', $s)) {
            return '****' . substr($s, -4);
        }
        $len = function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : strlen($s);
        if ($len <= 2) {
            return str_repeat('*', max(4, $len));
        }
        $first = function_exists('mb_substr') ? mb_substr($s, 0, 1, 'UTF-8') : substr($s, 0, 1);
        $last = function_exists('mb_substr') ? mb_substr($s, -1, 1, 'UTF-8') : substr($s, -1);
        return $first . '****' . $last;
    }

    private function merName(int $merId): ?string
    {
        if ($merId <= 0) {
            return null;
        }
        try {
            $name = Db::name('merchant')->where('mer_id', $merId)->value('mer_name');
            $name = trim((string)$name);
            return $name !== '' ? $name : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function durationText(int $seconds): string
    {
        $seconds = max(0, $seconds);
        if ($seconds < 60) return $seconds . ' 秒';
        if ($seconds < 3600) return (int)floor($seconds / 60) . ' 分钟';
        $h = (int)floor($seconds / 3600);
        $m = (int)floor(($seconds % 3600) / 60);
        return $h . ' 小时 ' . $m . ' 分';
    }

    /** 元（decimal 字符串）→ 整数分（不走浮点） */
    public static function toCents($v): int
    {
        $s = trim((string)$v);
        if (!preg_match('/^-?\d+(\.\d+)?$/', $s)) {
            return 0;
        }
        $neg = $s[0] === '-';
        if ($neg) {
            $s = substr($s, 1);
        }
        $p = explode('.', $s, 2);
        $cents = ((int)$p[0]) * 100 + (int)str_pad(substr($p[1] ?? '', 0, 2), 2, '0');
        return $neg ? -$cents : $cents;
    }

    /** 整数分 → 两位小数字符串 */
    public static function centsToAmount(int $cents): string
    {
        $neg = $cents < 0;
        $c = $neg ? -$cents : $cents;
        $out = intdiv($c, 100) . '.' . str_pad((string)($c % 100), 2, '0', STR_PAD_LEFT);
        return $neg ? '-' . $out : $out;
    }
}
