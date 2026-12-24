<?php
// +----------------------------------------------------------------------
// | 每食达 M6 · 商户端订单详情 / 面单打印数据服务
// +----------------------------------------------------------------------
// | 数据源：eb_store_order、eb_store_order_product、eb_store_order_status、
// |         eb_meishida_after_sale、eb_msd_logistics_node、eb_msd_logistics_batch
// | 隔离：所有查询强制 mer_id = 会话 mer_id（跨店统一 404，不泄漏存在性）。
// | 权限：路由 order.view；高敏字段（收货人手机/地址/成本）按
// |       order.customer.view / product.cost.view 二次判权，缺码脱敏并标 degraded。
// | 只读：详情接口不写任何业务表；面单打印 POST 写 eb_meishida_print_task / _log。
// +----------------------------------------------------------------------

namespace app\common\services\v6;

use app\common\repositories\meishida\ProfitDetailRepository;
use app\common\repositories\meishida\PrintTaskRepository;
use app\common\services\meishida\OrderSkuSnapshotService;
use app\common\services\meishida\logistics\LogisticsSupport;
use think\facade\Db;
use think\facade\Log;

class M6OrderDetailService
{
    private const PAY_TYPE_TEXT = [
        1 => '微信支付',
        2 => '微信小程序支付',
        3 => '微信 H5 支付',
        6 => '微信扫码支付',
        8 => '微信 JSAPI 支付',
    ];

    private const AFTER_SALE_STATUS_TEXT = [
        1 => '待商家审核',
        2 => '已同意',
        3 => '已拒绝',
        4 => '已撤销',
    ];

    private const REFUND_STATUS_TEXT = [
        0 => '待退款',
        1 => '退款中',
        2 => '已退款',
        -1 => '退款失败',
    ];

    private const AFTER_SALE_TYPE_TEXT = [
        1 => '仅退款',
        2 => '退货退款',
        3 => '仅退款',
    ];

    private const REFUND_SWITCH_TEXT = [
        0 => '不支持退款',
        1 => '支持退款',
        2 => '部分退款',
    ];

    private function can(array $ctx, string $code): bool
    {
        try {
            /** @var V6MerchantContextService $svc */
            $svc = app()->make(V6MerchantContextService::class);
            return (bool)$svc->can($ctx, $code);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * 商户端订单详情
     * @return array{ok:bool,http:int,code:string,msg:string,data:?array,degraded:array}
     */
    public function detail(array $lookup, int $merId, array $ctx): array
    {
        $orderId = (int)($lookup['order_id'] ?? 0);
        $orderSn = trim((string)($lookup['order_sn'] ?? ''));
        if ($orderId <= 0 && $orderSn === '') {
            return ['ok' => false, 'http' => 400, 'code' => 'PARAM_INVALID', 'msg' => '请提供 order_id 或 order_sn', 'data' => ['field' => 'order_id'], 'degraded' => []];
        }
        $row = $this->findOrder($orderId, $orderSn, $merId);
        if (!$row) {
            return ['ok' => false, 'http' => 404, 'code' => 'ORDER_NOT_FOUND', 'msg' => '订单不存在或不在当前店铺范围', 'data' => null, 'degraded' => []];
        }

        $orderId = (int)$row['order_id'];
        $degraded = [];
        $canCustomer = $this->can($ctx, 'order.customer.view');
        $canCost = $this->can($ctx, 'product.cost.view');
        if (!$canCustomer) {
            $degraded[] = 'order.customer.permission';
        }
        if (!$canCost) {
            $degraded[] = 'product.cost.permission';
        }

        $items = $this->items($orderId, $canCost, $degraded);
        $address = $this->addressBlock($row, $canCustomer);
        $payment = $this->paymentBlock($row);
        $operations = $this->operations($orderId, $degraded);
        $times = $this->times($row, $operations['raw_status_rows'] ?? []);
        unset($operations['raw_status_rows']);

        $afterSales = $this->afterSales($orderId);
        $refund = [
            'is_refunded' => (int)$row['status'] === -1 ? 1 : 0,
            'refund_switch' => (int)($row['refund_switch'] ?? 0),
            'refund_switch_text' => self::REFUND_SWITCH_TEXT[(int)($row['refund_switch'] ?? 0)] ?? null,
            'after_sale_count' => count($afterSales),
            'active_after_sale_count' => count(array_filter($afterSales, static function ($x) {
                return (int)($x['status'] ?? 0) !== 4;
            })),
            'latest' => $afterSales[0] ?? null,
        ];

        $logistics = $this->logisticsBlock($row);
        $track = $this->logisticsTrack($orderId, $merId, $degraded);
        $nodes = $this->logisticsNodes($orderId, (string)($row['order_sn'] ?? ''));

        $profit = $this->profitSummary($orderId, $merId);

        $base = $this->formatBase($row, $degraded, $canCustomer);
        $status = (int)$base['status'];
        $paid = (int)$row['paid'];

        $data = array_merge($base, [
            'items' => $items,
            'address' => $address,
            'receiver' => $address,
            'payment' => $payment,
            'operations' => $operations,
            'times' => $times,
            'logistics' => $logistics,
            'logistics_track' => $track,
            'logistics_nodes' => $nodes,
            'after_sales' => $afterSales,
            'refund' => $refund,
            'profit_summary' => $profit,
            'actions' => [
                'can_ship' => $paid === 1 && $status === 0 && $this->can($ctx, 'order.ship'),
                'can_print' => true,
                'can_view_cost' => $canCost,
                'can_view_customer' => $canCustomer,
                'print_path' => '/m6/api/order/print',
                'detail_path' => '/m6/api/order/detail',
                'profit_detail_path' => '/m6/api/order/profit-detail',
            ],
            'permissions' => [
                'order.view' => true,
                'order.customer.view' => $canCustomer,
                'product.cost.view' => $canCost,
                'order.ship' => $this->can($ctx, 'order.ship'),
            ],
            'sensitive' => $canCustomer ? 1 : 0,
            'mer_id' => $merId,
            'degraded' => array_values(array_unique($degraded)),
        ]);

        return ['ok' => true, 'http' => 200, 'code' => 'OK', 'msg' => 'success', 'data' => $data, 'degraded' => array_values(array_unique($degraded))];
    }

    /**
     * 面单打印数据（预览 / 落任务）
     * @return array{ok:bool,http:int,code:string,msg:string,data:?array,degraded:array}
     */
    public function printLabel(array $lookup, int $merId, int $adminId, array $ctx, array $params = [], bool $record = false): array
    {
        $orderId = (int)($lookup['order_id'] ?? 0);
        $orderSn = trim((string)($lookup['order_sn'] ?? ''));
        if ($orderId <= 0 && $orderSn === '') {
            return ['ok' => false, 'http' => 400, 'code' => 'PARAM_INVALID', 'msg' => '请提供 order_id 或 order_sn', 'data' => ['field' => 'order_id'], 'degraded' => []];
        }
        $row = $this->findOrder($orderId, $orderSn, $merId);
        if (!$row) {
            return ['ok' => false, 'http' => 404, 'code' => 'ORDER_NOT_FOUND', 'msg' => '订单不存在或不在当前店铺范围', 'data' => null, 'degraded' => []];
        }

        $orderId = (int)$row['order_id'];
        $orderSn = (string)$row['order_sn'];
        $degraded = [];
        $canCustomer = $this->can($ctx, 'order.customer.view');
        if (!$canCustomer) {
            $degraded[] = 'order.customer.permission';
        }
        $items = $this->items($orderId, false, $degraded);
        $address = $this->addressBlock($row, $canCustomer);

        $printed = $this->printedSummary($merId, $orderSn);
        $reprint = !empty($params['reprint']) || $printed['printed_count'] > 0;
        $paper = trim((string)($params['paper'] ?? 'waybill100x150'));
        if ($paper === '') {
            $paper = 'waybill100x150';
        }
        $now = date('Y-m-d H:i:s');
        $merName = $this->merName($merId);
        $trackingNo = trim((string)($row['logistics_no'] ?? ''));
        $company = trim((string)($row['delivery_name'] ?? ''));
        if ($trackingNo === '') {
            $degraded[] = 'order.print.no_tracking_no';
        }
        $barcode = $trackingNo !== '' ? $trackingNo : $orderSn;

        $printData = [
            'order_id' => $orderId,
            'order_sn' => $orderSn,
            'mer_id' => $merId,
            'mer_name' => $merName,
            'shop_name' => $merName,
            'template' => 'waybill',
            'paper' => $paper,
            'receiver' => $address,
            'consignee' => $address['name'],
            'consignee_phone' => $address['phone'],
            'consignee_address' => $address['address'],
            'masked' => $address['masked'] ? 1 : 0,
            'items' => $items['list'],
            'items_total' => $items['total'],
            'total_num' => (int)($row['total_num'] ?? 0),
            'logistics' => [
                'company' => $company !== '' ? $company : null,
                'tracking_no' => $trackingNo !== '' ? $trackingNo : null,
                'logistics_no' => $trackingNo !== '' ? $trackingNo : null,
                'batch_no' => trim((string)($row['logistics_batch_no'] ?? '')) ?: null,
                'delivery_type' => (string)($row['delivery_type'] ?? ''),
                'delivery_type_text' => V6OrderService::DELIVERY_TYPE_TEXT[(string)($row['delivery_type'] ?? '')] ?? null,
                'logistics_status' => (string)($row['logistics_status'] ?? '') ?: null,
            ],
            'barcode' => $barcode,
            'qr_text' => $orderSn,
            'remark' => trim((string)($row['mark'] ?? '')) ?: null,
            'pay_price' => V6Support::moneyOrNull($row['pay_price'] ?? null),
            'delivery_type' => (string)($row['delivery_type'] ?? ''),
            'delivery_type_text' => V6OrderService::DELIVERY_TYPE_TEXT[(string)($row['delivery_type'] ?? '')] ?? null,
            'printed_count' => $printed['printed_count'],
            'printed_at' => $printed['printed_at'],
            'is_reprint' => $reprint ? 1 : 0,
            'reprint' => $reprint ? 1 : 0,
            'generated_at' => $now,
            'mask_rule' => $address['mask_rule'],
        ];

        $data = [
            'print_data' => $printData,
            'printed' => $reprint,
            'printed_count' => $printed['printed_count'],
            'printed_at' => $printed['printed_at'],
            'is_reprint' => $reprint ? 1 : 0,
            'latest_task' => $printed['latest_task'],
            'task' => null,
            'replayed' => false,
            'mer_id' => $merId,
            'degraded' => array_values(array_unique($degraded)),
        ];

        if ($record) {
            try {
                $repo = app()->make(PrintTaskRepository::class);
                $idemKey = trim((string)($params['request_id'] ?? ($params['idempotency_key'] ?? '')));
                if ($idemKey === '') {
                    $idemKey = trim((string)request()->header('x-idempotency-key', ''));
                }
                if ($idemKey !== '') {
                    $exist = $repo->byIdem($idemKey, $merId);
                    if ($exist) {
                        $present = $repo->present($exist);
                        $data['task'] = [
                            'task_id' => (int)$present['task_id'],
                            'task_no' => (string)$present['task_no'],
                            'status' => (string)$present['status'],
                            'status_name' => (string)$present['status_name'],
                            'doc_type' => (string)$present['doc_type'],
                            'doc_no' => (string)$present['doc_no'],
                            'printed_at' => $present['printed_at'] ?? null,
                        ];
                        $data['replayed'] = true;
                        $data['is_reprint'] = (int)($present['reprint_count'] ?? 0) > 0 ? 1 : 0;
                        $data['print_data']['task'] = $data['task'];
                        return ['ok' => true, 'http' => 200, 'code' => 'OK', 'msg' => 'success', 'data' => $data, 'degraded' => array_values(array_unique($degraded))];
                    }
                }

                $admin = (array)($ctx['admin'] ?? []);
                $operatorName = trim((string)($admin['account'] ?? ($admin['real_name'] ?? '')));
                if ($operatorName === '') {
                    $operatorName = 'mer:' . $merId;
                }
                $taskStatus = 'success';
                $create = $repo->create([
                    'idempotency_key' => $idemKey,
                    'doc_type' => 'waybill',
                    'doc_no' => $orderSn,
                    'biz_type' => 'order',
                    'biz_no' => $orderSn,
                    'paper' => $paper,
                    'driver' => 'browser',
                    'mer_id' => $merId,
                    'payload' => $printData,
                    'status' => $taskStatus,
                    'operator_type' => 'merchant',
                    'operator_uid' => $adminId,
                    'operator_name' => $operatorName,
                    'printed_at' => $now,
                    'reprint_count' => $reprint ? 1 : 0,
                    'attempt_count' => 1,
                    'remark' => $reprint ? '商户端补打面单' : '商户端打印面单',
                ]);
                $task = [
                    'task_id' => (int)$create['task_id'],
                    'task_no' => (string)$create['task_no'],
                    'status' => (string)$create['status'],
                    'status_name' => '打印成功',
                    'doc_type' => 'waybill',
                    'doc_no' => $orderSn,
                    'printed_at' => $now,
                ];
                $logId = 0;
                try {
                    $logId = (int)Db::name('meishida_print_log')->insertGetId([
                        'task_id' => $task['task_id'],
                        'task_no' => $task['task_no'],
                        'doc_type' => 'waybill',
                        'doc_no' => $orderSn,
                        'mer_id' => $merId,
                        'attempt_no' => $printed['printed_count'] + 1,
                        'action' => $reprint ? 'reprint' : 'print',
                        'driver' => 'browser',
                        'device_id' => 0,
                        'device_no' => '',
                        'status' => 'success',
                        'is_reprint' => $reprint ? 1 : 0,
                        'reprint_seq' => $printed['printed_count'],
                        'request_json' => json_encode(['order_id' => $orderId, 'order_sn' => $orderSn, 'paper' => $paper], JSON_UNESCAPED_UNICODE),
                        'response_json' => json_encode(['task_no' => $task['task_no'], 'barcode' => $barcode], JSON_UNESCAPED_UNICODE),
                        'operator_type' => 'merchant',
                        'operator_uid' => $adminId,
                        'operator_name' => $operatorName,
                        'create_time' => $now,
                    ]);
                } catch (\Throwable $e) {
                    $degraded[] = 'order.print.log_unavailable';
                }
                $task['log_id'] = $logId;
                $data['task'] = $task;
                $data['printed'] = true;
                $data['printed_count'] = $printed['printed_count'] + 1;
                $data['printed_at'] = $now;
                $data['is_reprint'] = $reprint ? 1 : 0;
                $data['print_data']['printed_count'] = $data['printed_count'];
                $data['print_data']['printed_at'] = $now;
                $data['print_data']['is_reprint'] = $data['is_reprint'];
                $data['print_data']['task'] = $task;
                $data['latest_task'] = $task;
            } catch (\Throwable $e) {
                $degraded[] = 'order.print.task_unavailable';
                try {
                    Log::warning('[m6order.print] task create failed: ' . $e->getMessage());
                } catch (\Throwable $ignore) {
                }
            }
        }

        $data['degraded'] = array_values(array_unique($degraded));
        return ['ok' => true, 'http' => 200, 'code' => 'OK', 'msg' => 'success', 'data' => $data, 'degraded' => array_values(array_unique($degraded))];
    }

    // ==================================================================
    // 查询与格式化
    // ==================================================================

    private function findOrder(int $orderId, string $orderSn, int $merId): ?array
    {
        try {
            $q = Db::name('store_order')->alias('o')
                ->where('o.mer_id', $merId)
                ->where('o.is_del', 0)
                ->where('o.is_system_del', 0);
            if ($orderId > 0) {
                $q->where('o.order_id', $orderId);
            } else {
                $q->where('o.order_sn', $orderSn);
            }
            $row = $q->field(
                'o.order_id,o.order_sn,o.mer_id,o.uid,o.real_name,o.user_phone,o.user_address,'
                . 'o.total_num,o.total_price,o.total_postage,o.pay_price,o.pay_postage,o.coupon_price,'
                . 'o.platform_coupon_price,o.paid,o.pay_time,o.pay_type,o.create_time,o.status,'
                . 'o.delivery_type,o.delivery_name,o.delivery_id,o.mark,o.admin_mark,o.remark,'
                . 'o.transaction_id,o.logistics_status,o.logistics_no,o.logistics_batch_no,'
                . 'o.logistics_updated_at,o.logistics_signed_at,o.verify_time,o.refund_switch,'
                . 'o.msd_trade_stage,o.msd_quoted,o.verify_status'
            )->find();
            return is_array($row) && $row ? $row : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function formatBase(array $r, array &$degraded, bool $canCustomer): array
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
                $statusText = '未知状态';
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
        $logisticsStatus = trim((string)($r['logistics_status'] ?? ''));
        $logisticsText = $logisticsStatus !== ''
            ? (LogisticsSupport::LOGISTICS_STATUS_TEXT[$logisticsStatus] ?? $logisticsStatus)
            : null;

        $realName = trim((string)($r['real_name'] ?? ''));
        $phone = trim((string)($r['user_phone'] ?? ''));
        $buyerName = $realName === '' ? null : ($canCustomer ? $realName : V6Support::maskName($realName));
        $buyerPhone = $phone === '' ? null : ($canCustomer ? $phone : V6Support::maskPhone($phone));

        $base = [
            'order_id' => (int)$r['order_id'],
            'order_sn' => (string)$r['order_sn'],
            'mer_id' => (int)$r['mer_id'],
            'mer_name' => $this->merName((int)$r['mer_id']),
            'uid' => (int)$r['uid'],
            'buyer_name' => $buyerName,
            'buyer_phone' => $buyerPhone,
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
            'create_time' => (string)($r['create_time'] ?? '') ?: null,
            'status' => $statusCode,
            'status_text' => $statusText,
            'delivery_type' => $deliveryType,
            'delivery_type_text' => $deliveryText,
            'delivery_name' => trim((string)($r['delivery_name'] ?? '')) ?: null,
            'delivery_id' => V6OrderDetailService::maskDeliveryId($r['delivery_id'] ?? ''),
            'logistics_status' => $logisticsStatus !== '' ? $logisticsStatus : null,
            'logistics_status_text' => $logisticsText,
            'logistics_no' => trim((string)($r['logistics_no'] ?? '')) ?: null,
            'logistics_batch_no' => trim((string)($r['logistics_batch_no'] ?? '')) ?: null,
            'logistics_updated_at' => trim((string)($r['logistics_updated_at'] ?? '')) ?: null,
            'logistics_signed_at' => trim((string)($r['logistics_signed_at'] ?? '')) ?: null,
            'msd_trade_stage' => (int)($r['msd_trade_stage'] ?? 0),
            'msd_quoted' => (int)($r['msd_quoted'] ?? 0),
            'remark' => trim((string)($r['mark'] ?? '')) ?: null,
            'admin_mark' => trim((string)($r['admin_mark'] ?? '')) ?: null,
            'refund_switch' => (int)($r['refund_switch'] ?? 0),
            'shift' => null,
            'delivery_date' => null,
            'cutoff_at' => null,
            'deadline_at' => null,
            'left_seconds' => null,
            'late_minutes' => null,
            'left_text' => null,
        ];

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

    private function items(int $orderId, bool $canCost, array &$degraded): array
    {
        $out = [
            'list' => [], 'total' => 0, 'amount' => null, 'amount_pay' => null,
            'amount_before_discount' => null, 'amount_discount' => null,
            'money_rule' => 'price/unit_price=行单价（优先 cart_info.price_snapshot.unit_price）；total_price=行商品总价（优惠前）；line_pay_amount=行实付（product_price）；cost=成本（需 product.cost.view）',
            'degraded' => [],
        ];
        try {
            $rows = Db::name('store_order_product')->where('order_id', $orderId)
                ->order('order_product_id', 'asc')->select()->toArray();
        } catch (\Throwable $e) {
            $degraded[] = 'order.items.unavailable';
            $out['degraded'] = ['order.items.unavailable'];
            return $out;
        }
        if (!$rows) {
            $out['degraded'] = [];
            return $out;
        }
        $pids = array_values(array_unique(array_map(static function ($r) {
            return (int)($r['product_id'] ?? 0);
        }, $rows)));
        $prodMap = [];
        if ($pids) {
            try {
                $prows = Db::name('store_product')->whereIn('product_id', $pids)
                    ->field('product_id,store_name,image')->select()->toArray();
                foreach ($prows as $p) {
                    $prodMap[(int)$p['product_id']] = $p;
                }
            } catch (\Throwable $e) {
                $prodMap = [];
            }
        }

        $amountCents = 0;
        $amountPayCents = 0;
        $amountKnown = true;
        foreach ($rows as $r) {
            $ci = json_decode((string)($r['cart_info'] ?? ''), true);
            if (!is_array($ci)) {
                $ci = [];
            }
            $prod = isset($ci['product']) && is_array($ci['product']) ? $ci['product'] : [];
            $attr = isset($ci['productAttr']) && is_array($ci['productAttr']) ? $ci['productAttr'] : [];
            $snap = isset($ci['price_snapshot']) && is_array($ci['price_snapshot']) ? $ci['price_snapshot'] : [];
            $pid = (int)($r['product_id'] ?? 0);
            $sku = trim((string)($attr['sku'] ?? ''));
            try {
                $skuUnit = OrderSkuSnapshotService::resolve($ci, $pid, (string)($r['product_sku'] ?? ''));
            } catch (\Throwable $e) {
                $skuUnit = ['unit' => '', 'box_spec' => ''];
            }
            $name = trim((string)($prod['store_name'] ?? ''));
            if ($name === '') {
                $name = trim((string)($prodMap[$pid]['store_name'] ?? ''));
            }
            if ($name === '') {
                $degraded[] = 'order.items.name.missing';
            }
            $image = trim((string)($prod['image'] ?? ($attr['image'] ?? '')));
            if ($image === '') {
                $image = trim((string)($prodMap[$pid]['image'] ?? ''));
            }
            $num = (int)($r['product_num'] ?? 0);
            $subtotal = V6Support::moneyOrNull($r['total_price'] ?? null);
            $linePay = V6Support::moneyOrNull($r['product_price'] ?? null);
            $unitPrice = null;
            $unitSource = null;
            if (isset($snap['unit_price']) && is_numeric($snap['unit_price'])) {
                $unitPrice = V6Support::moneyOrNull($snap['unit_price']);
                $unitSource = 'cart_info.price_snapshot.unit_price';
            } elseif ($num > 0 && $subtotal !== null) {
                $unitPrice = $this->centsToAmount((int)round($this->toCents($subtotal) / $num));
                $unitSource = 'derived.total_price/product_num';
            }
            $discount = null;
            if ($subtotal !== null && $linePay !== null) {
                $discount = $this->centsToAmount($this->toCents($subtotal) - $this->toCents($linePay));
            }
            $cost = $canCost ? V6Support::moneyOrNull($r['cost'] ?? null) : null;
            $nameOut = $name !== '' ? $name : null;
            $imageOut = $image !== '' ? $image : null;
            $skuOut = $sku !== '' ? $sku : null;
            $out['list'][] = [
                'order_product_id' => (int)($r['order_product_id'] ?? 0),
                'product_id' => $pid,
                // 平台端字段名
                'store_name' => $nameOut,
                'image' => $imageOut,
                'sku' => $skuOut,
                'product_num' => $num,
                'unit_price' => $unitPrice,
                'price_source' => $unitSource,
                'subtotal_before_discount' => $subtotal,
                'discount_amount' => $discount,
                'line_pay_amount' => $linePay,
                // 前端订单详情字段名（OrderDetailItem）
                'id' => (string)(int)($r['order_product_id'] ?? 0),
                'name' => $nameOut,
                'unit_name' => $skuUnit['unit'] !== '' ? $skuUnit['unit'] : null,
                'box_spec' => $skuUnit['box_spec'] !== '' ? $skuUnit['box_spec'] : null,
                'price' => $unitPrice,
                'num' => $num,
                'total_price' => $subtotal,
                'cost' => $cost,
                'is_refund' => (int)($r['is_refund'] ?? 0),
                'refund_num' => (int)($r['refund_num'] ?? 0),
                'refund_switch' => (int)($r['refund_switch'] ?? 0),
            ];
            if ($subtotal === null || $linePay === null) {
                $amountKnown = false;
            } else {
                $amountCents += $this->toCents($subtotal);
                $amountPayCents += $this->toCents($linePay);
            }
        }
        $out['total'] = count($out['list']);
        $out['amount'] = $amountKnown && $out['list'] ? $this->centsToAmount($amountCents) : null;
        $out['amount_before_discount'] = $out['amount'];
        $out['amount_pay'] = $amountKnown && $out['list'] ? $this->centsToAmount($amountPayCents) : null;
        $out['amount_discount'] = ($amountKnown && $out['list']) ? $this->centsToAmount($amountCents - $amountPayCents) : null;
        $out['degraded'] = array_values(array_unique(array_filter($degraded, static function ($d) {
            return strpos((string)$d, 'order.items.') === 0;
        })));
        return $out;
    }

    private function addressBlock(array $r, bool $canCustomer): array
    {
        $name = trim((string)($r['real_name'] ?? ''));
        $phone = trim((string)($r['user_phone'] ?? ''));
        $addr = trim((string)($r['user_address'] ?? ''));
        if ($canCustomer) {
            return [
                'available' => ($name !== '' || $phone !== '' || $addr !== ''),
                'name' => $name !== '' ? $name : null,
                'phone' => $phone !== '' ? $phone : null,
                'address' => $addr !== '' ? $addr : null,
                'masked' => false,
                'mask_rule' => '当前账号有 order.customer.view，返回完整收货信息',
            ];
        }
        return [
            'available' => ($name !== '' || $phone !== '' || $addr !== ''),
            'name' => V6Pii::name($name),
            'phone' => V6Pii::phone($phone),
            'address' => V6Pii::address($addr),
            'masked' => true,
            'mask_rule' => '姓名只留姓 / 手机号 138****1234 / 地址保留到区（县）；需 order.customer.view 才返回完整值',
        ];
    }

    private function paymentBlock(array $r): array
    {
        $payType = (int)($r['pay_type'] ?? 0);
        return [
            'pay_price' => V6Support::moneyOrNull($r['pay_price'] ?? null),
            'pay_postage' => V6Support::moneyOrNull($r['pay_postage'] ?? null),
            'total_price' => V6Support::moneyOrNull($r['total_price'] ?? null),
            'total_postage' => V6Support::moneyOrNull($r['total_postage'] ?? null),
            'coupon_price' => V6Support::moneyOrNull($r['coupon_price'] ?? null),
            'platform_coupon_price' => V6Support::moneyOrNull($r['platform_coupon_price'] ?? null),
            'paid' => (int)($r['paid'] ?? 0),
            'pay_type' => $payType,
            'pay_type_text' => self::PAY_TYPE_TEXT[$payType] ?? null,
            'pay_time' => $r['pay_time'] ?: null,
            'transaction_id' => V6Pii::transactionId($r['transaction_id'] ?? ''),
            'money_rule' => '含运费不含税；pay_price = pay_postage；两位小数字符串；流水号只留末 4 位',
        ];
    }

    private function operations(int $orderId, array &$degraded): array
    {
        $out = ['list' => [], 'total' => 0, 'raw_status_rows' => []];
        try {
            $rows = Db::name('store_order_status')->where('order_id', $orderId)
                ->order('change_time', 'asc')->limit(100)->select()->toArray();
        } catch (\Throwable $e) {
            $degraded[] = 'order.operations.unavailable';
            $out['degraded'] = ['order.operations.unavailable'];
            return $out;
        }
        $out['raw_status_rows'] = $rows;
        foreach ($rows as $r) {
            $out['list'][] = [
                'change_type' => (string)($r['change_type'] ?? ''),
                'change_message' => V6Pii::text($r['change_message'] ?? '', 200),
                'nickname' => V6Pii::name($r['nickname'] ?? '') ?? '',
                'user_type' => (int)($r['user_type'] ?? 0),
                'change_time' => (string)($r['change_time'] ?? '') ?: null,
            ];
        }
        $out['total'] = count($out['list']);
        $out['empty'] = $out['total'] === 0;
        return $out;
    }

    private function times(array $r, array $statusRows): array
    {
        $deliveryTime = null;
        $takeTime = null;
        $overTime = null;
        foreach ($statusRows as $s) {
            $type = (string)($s['change_type'] ?? '');
            $t = trim((string)($s['change_time'] ?? ''));
            if ($t === '') {
                continue;
            }
            if ($deliveryTime === null && strpos($type, 'delivery_') === 0) {
                $deliveryTime = $t;
            }
            if ($takeTime === null && $type === 'take') {
                $takeTime = $t;
            }
            if ($overTime === null && ($type === 'over' || $type === 'auto_over')) {
                $overTime = $t;
            }
        }
        $signedAt = trim((string)($r['logistics_signed_at'] ?? ''));
        $receiveTime = $signedAt !== '' ? $signedAt : $takeTime;
        $receiveSource = $signedAt !== '' ? 'order.logistics_signed_at' : ($takeTime !== null ? 'order_status.take' : null);
        return [
            'create_time' => (string)($r['create_time'] ?? '') ?: null,
            'pay_time' => $r['pay_time'] ?: null,
            'delivery_time' => $deliveryTime,
            'delivery_time_source' => $deliveryTime !== null ? 'order_status.delivery_*' : null,
            'receive_time' => $receiveTime,
            'receive_time_source' => $receiveSource,
            'finish_time' => $overTime,
            'finish_time_source' => $overTime !== null ? 'order_status.over|auto_over' : null,
        ];
    }

    private function afterSales(int $orderId): array
    {
        $rows = [];
        try {
            $rows = Db::name('meishida_after_sale')->where('order_id', $orderId)
                ->where('is_del', 0)->order('id', 'desc')->limit(20)->select()->toArray();
        } catch (\Throwable $e) {
            return [];
        }
        $out = [];
        foreach ($rows as $r) {
            $st = (int)($r['status'] ?? 0);
            $rs = (int)($r['refund_status'] ?? 0);
            $type = (int)($r['type'] ?? 0);
            $ct = $r['create_time'] ?? null;
            if (is_numeric($ct) && (int)$ct > 0) {
                $ct = date('Y-m-d H:i:s', (int)$ct);
            } elseif ($ct === '0' || $ct === 0 || $ct === '') {
                $ct = null;
            }
            $at = $r['audit_time'] ?? null;
            if (is_numeric($at) && (int)$at > 0) {
                $at = date('Y-m-d H:i:s', (int)$at);
            } elseif ($at === '0' || $at === 0 || $at === '') {
                $at = null;
            }
            $out[] = [
                'id' => (int)($r['id'] ?? 0),
                'after_sale_id' => (int)($r['id'] ?? 0),
                'order_id' => (int)($r['order_id'] ?? 0),
                'order_product_id' => (int)($r['order_product_id'] ?? 0),
                'type' => $type,
                'type_text' => self::AFTER_SALE_TYPE_TEXT[$type] ?? ('类型' . $type),
                'qty' => (int)($r['qty'] ?? 0),
                'amount' => V6Support::moneyOrNull($r['amount'] ?? null),
                'approved_amount' => V6Support::moneyOrNull($r['approved_amount'] ?? null),
                'reason' => (string)($r['reason'] ?? ''),
                'merchant_reply' => (string)($r['merchant_reply'] ?? ''),
                'status' => $st,
                'status_text' => self::AFTER_SALE_STATUS_TEXT[$st] ?? ('状态' . $st),
                'refund_status' => $rs,
                'refund_status_text' => self::REFUND_STATUS_TEXT[$rs] ?? ('退款状态' . $rs),
                'refund_order_sn' => (string)($r['refund_order_sn'] ?? ''),
                'refund_fail_reason' => (string)($r['refund_fail_reason'] ?? ''),
                'refund_time' => $r['refund_time'] ?? null,
                'create_time' => $ct,
                'audit_time' => $at,
            ];
        }
        return $out;
    }

    private function logisticsBlock(array $r): array
    {
        $status = trim((string)($r['logistics_status'] ?? ''));
        return [
            'status' => $status !== '' ? $status : null,
            'status_text' => $status !== '' ? (LogisticsSupport::LOGISTICS_STATUS_TEXT[$status] ?? $status) : null,
            'no' => trim((string)($r['logistics_no'] ?? '')) ?: null,
            'logistics_no' => trim((string)($r['logistics_no'] ?? '')) ?: null,
            'batch_no' => trim((string)($r['logistics_batch_no'] ?? '')) ?: null,
            'company' => trim((string)($r['delivery_name'] ?? '')) ?: null,
            'delivery_type' => (string)($r['delivery_type'] ?? ''),
            'delivery_type_text' => V6OrderService::DELIVERY_TYPE_TEXT[(string)($r['delivery_type'] ?? '')] ?? null,
            'updated_at' => trim((string)($r['logistics_updated_at'] ?? '')) ?: null,
            'signed_at' => trim((string)($r['logistics_signed_at'] ?? '')) ?: null,
        ];
    }

    private function logisticsTrack(int $orderId, int $merId, array &$degraded): array
    {
        try {
            /** @var V6MerchantDeliveryService $svc */
            $svc = app()->make(V6MerchantDeliveryService::class);
            $res = $svc->track(['order_id' => $orderId], $merId);
            if (!empty($res['not_found']) || !empty($res['forbidden']) || isset($res['error'])) {
                $out = ['available' => false, 'reason' => 'NO_TRACK_DATA', 'timeline' => [], 'delivery' => null, 'courier' => null];
                return $out;
            }
            $d = (array)($res['data'] ?? []);
            return [
                'available' => true,
                'order' => $d['order'] ?? null,
                'delivery' => $d['delivery'] ?? null,
                'courier' => $d['courier'] ?? null,
                'timeline' => $d['timeline'] ?? [],
                'cold_chain' => $d['cold_chain'] ?? null,
                'exceptions' => $d['exceptions'] ?? [],
                'degraded' => array_values((array)($res['degraded'] ?? [])),
            ];
        } catch (\Throwable $e) {
            $degraded[] = 'order.logistics.track_unavailable';
            return ['available' => false, 'reason' => 'TRACK_UNAVAILABLE', 'timeline' => [], 'delivery' => null, 'courier' => null];
        }
    }

    private function logisticsNodes(int $orderId, string $orderSn): array
    {
        try {
            $q = Db::name('msd_logistics_node');
            if ($orderId > 0) {
                $q->where('order_id', $orderId);
            } elseif ($orderSn !== '') {
                $q->where('order_sn', $orderSn);
            } else {
                return [];
            }
            $rows = $q->order('node_seq asc,node_id asc')->limit(100)->select()->toArray();
        } catch (\Throwable $e) {
            return [];
        }
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'node_id' => (int)($r['node_id'] ?? 0),
                'order_id' => (int)($r['order_id'] ?? 0),
                'order_sn' => (string)($r['order_sn'] ?? ''),
                'batch_no' => (string)($r['batch_no'] ?? ''),
                'node' => (string)($r['node'] ?? ''),
                'op' => (string)($r['op'] ?? ''),
                'node_seq' => (int)($r['node_seq'] ?? 0),
                'operator_name' => (string)($r['operator_name'] ?? ''),
                'operator_role' => (string)($r['operator_role'] ?? ''),
                'scanned_at' => $r['scanned_at'] ?? null,
                'reported_at' => $r['reported_at'] ?? null,
                'source' => (string)($r['source'] ?? ''),
                'location_lat' => $r['location_lat'] ?? null,
                'location_lng' => $r['location_lng'] ?? null,
                'create_time' => $r['create_time'] ?? null,
            ];
        }
        return $out;
    }

    private function profitSummary(int $orderId, int $merId): array
    {
        try {
            /** @var ProfitDetailRepository $repo */
            $repo = app()->make(ProfitDetailRepository::class);
            $res = $repo->detail($orderId, ['kind' => ProfitDetailRepository::ROLE_MERCHANT, 'mer_id' => $merId]);
            if (empty($res['ok'])) {
                return [
                    'available' => false,
                    'code' => (string)($res['code'] ?? 'PROFIT_NOT_FOUND'),
                    'reason' => (string)($res['msg'] ?? '该订单暂无本店可见的分润明细'),
                    'detail_path' => '/m6/api/order/profit-detail',
                ];
            }
            $d = (array)($res['data'] ?? []);
            return [
                'available' => true,
                'order_id' => $orderId,
                'profit_amount' => $d['profit_amount'] ?? null,
                'platform_fee' => $d['platform']['amount'] ?? null,
                'distributor_fee' => $d['distributor']['amount'] ?? null,
                'merchant_gross' => $d['merchant']['amount'] ?? null,
                'bind' => $d['bind'] ?? null,
                'deal' => $d['deal'] ?? null,
                'status' => $d['snapshot']['status'] ?? null,
                'status_text' => $d['snapshot']['status_text'] ?? null,
                'line_type' => $d['line_type'] ?? null,
                'line_type_text' => $d['line_type_text'] ?? null,
                'split_type' => $d['split_type'] ?? null,
                'split_type_text' => $d['split_type_text'] ?? null,
                'viewer' => $d['viewer'] ?? null,
                'degraded' => array_values((array)($res['degraded'] ?? [])),
                'detail_path' => '/m6/api/order/profit-detail',
            ];
        } catch (\Throwable $e) {
            return [
                'available' => false,
                'code' => 'PROFIT_UNAVAILABLE',
                'reason' => '分润明细暂不可用',
                'detail_path' => '/m6/api/order/profit-detail',
            ];
        }
    }

    private function printedSummary(int $merId, string $orderSn): array
    {
        $out = ['printed_count' => 0, 'printed_at' => null, 'latest_task' => null];
        try {
            $q = Db::name('meishida_print_task')->where('mer_id', $merId)
                ->where('doc_type', 'waybill')->where('doc_no', $orderSn)
                ->whereIn('status', ['success', 'printed']);
            $out['printed_count'] = (int)(clone $q)->count();
            $latest = $q->order('task_id', 'desc')->find();
            if ($latest) {
                $out['printed_at'] = $latest['printed_at'] ?? ($latest['create_time'] ?? null);
                $out['latest_task'] = [
                    'task_id' => (int)$latest['task_id'],
                    'task_no' => (string)$latest['task_no'],
                    'status' => (string)$latest['status'],
                    'doc_type' => (string)$latest['doc_type'],
                    'doc_no' => (string)$latest['doc_no'],
                    'printed_at' => $latest['printed_at'] ?? null,
                ];
            }
        } catch (\Throwable $e) {
            // 表缺失时按未打印返回，不抛 500
        }
        return $out;
    }

    private function merName(int $merId): ?string
    {
        if ($merId <= 0) {
            return null;
        }
        try {
            $v = trim((string)Db::name('merchant')->where('mer_id', $merId)->value('mer_name'));
            return $v !== '' ? $v : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function durationText(int $seconds): string
    {
        $seconds = max(0, $seconds);
        if ($seconds < 60) {
            return $seconds . ' 秒';
        }
        if ($seconds < 3600) {
            return (int)floor($seconds / 60) . ' 分钟';
        }
        $h = (int)floor($seconds / 3600);
        $m = (int)floor(($seconds % 3600) / 60);
        return $h . ' 小时 ' . $m . ' 分';
    }

    private function toCents($v): int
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

    private function centsToAmount(int $cents): string
    {
        $neg = $cents < 0;
        $c = $neg ? -$cents : $cents;
        $out = intdiv($c, 100) . '.' . str_pad((string)($c % 100), 2, '0', STR_PAD_LEFT);
        return $neg ? '-' . $out : $out;
    }
}
