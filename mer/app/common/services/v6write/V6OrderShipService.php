<?php
// +----------------------------------------------------------------------
// | 每食达 M6 · 商户发货（W1）：快递单号 / 自送
// +----------------------------------------------------------------------
// | 复用旧链：StoreOrderRepository::runDelivery()（与 /mer/store/order/delivery 同一事务+通知链）。
// | 铁律：
// |   1) 仅「待发货」（status=0）可发；已发货/已完成/已退款一律拒绝（防重复发货）；
// |   2) 订单必须属于 token 的 mer_id（跨店 403 TENANT_MISMATCH）；
// |   3) 存在退款申请先处理；虚拟商品不走本接口；
// |   4) 发货通知由 runDelivery 既有链路写（order.shipped 事件 / 订阅消息 / IM / 站内信）；
// |   5) 统一审计 eb_msd_operation_log(op_code=order.ship)：operator + before/after + 结果；
// |   6) 幂等：同请求重放由 V6WriteSupport::run 拦截，不会二次发货。
// +----------------------------------------------------------------------

namespace app\common\services\v6write;

use app\common\repositories\store\order\StoreOrderRepository;
use app\common\services\v6\V6Support;
use think\facade\Db;
use think\facade\Log;

class V6OrderShipService
{
    const STATUS_TEXT = [
        -2 => '待付款',
        -1 => '已退款',
        0 => '待发货',
        1 => '待收货',
        2 => '待评价',
        3 => '已完成',
        9 => '拼团中',
    ];

    /** @param array $ctx V6MerchantContextService::resolve() 结果 */
    public function ship(array $params, array $ctx, int $merId): array
    {
        $reqMeta = V6WriteSupport::requestMeta();
        $operator = V6WriteSupport::merchantOperator($ctx);
        $adminId = (int)($ctx['admin']['merchant_admin_id'] ?? 0);

        $orderId = (int)($params['order_id'] ?? 0);
        $orderSn = trim((string)($params['order_sn'] ?? ''));
        if ($orderId <= 0 && $orderSn === '') {
            throw new V6WriteException(400, 'PARAM_INVALID', '缺少 order_id 或 order_sn', ['field' => 'order_id']);
        }
        $q = Db::name('store_order')->where('is_del', 0);
        if ($orderId > 0) {
            $q->where('order_id', $orderId);
        } else {
            $q->where('order_sn', $orderSn);
        }
        $order = $q->find();
        if (!$order) {
            throw new V6WriteException(404, 'NOT_FOUND', '订单不存在或已删除', ['order_id' => $orderId, 'order_sn' => $orderSn]);
        }
        $orderId = (int)$order['order_id'];
        // 越权红线：只能发本店订单
        if ((int)$order['mer_id'] !== $merId) {
            throw new V6WriteException(403, 'TENANT_MISMATCH', '无权操作其它品牌的订单', ['missing' => 'mer.scope']);
        }
        if ((int)$order['paid'] !== 1) {
            throw new V6WriteException(409, 'ORDER_NOT_PAID', '订单未支付，不能发货', ['order_id' => $orderId]);
        }
        if ((int)$order['status'] !== 0) {
            $text = self::STATUS_TEXT[(int)$order['status']] ?? ('状态' . (int)$order['status']);
            throw new V6WriteException(409, 'ORDER_ALREADY_SHIPPED', '订单当前为「' . $text . '」，仅待发货订单可发货', [
                'order_id' => $orderId,
                'status' => (int)$order['status'],
                'status_text' => $text,
            ]);
        }
        if ((int)($order['is_virtual'] ?? 0) === 1) {
            throw new V6WriteException(409, 'ORDER_VIRTUAL_NOT_SUPPORTED', '虚拟商品请走虚拟发货，本接口仅支持快递/自送', ['order_id' => $orderId]);
        }

        /** @var StoreOrderRepository $repo */
        $repo = app()->make(StoreOrderRepository::class);
        try {
            // 旧链语义：hasRefund()=true 表示「无待处理退款，可发货」；false=有退款申请
            if (method_exists($repo, 'hasRefund') && !$repo->hasRefund($orderId)) {
                throw new V6WriteException(409, 'ORDER_HAS_REFUND', '该订单存在退款申请，请先处理', ['order_id' => $orderId]);
            }
        } catch (V6WriteException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::warning('v6 ship refund check fail order=' . $orderId . ': ' . $e->getMessage());
        }

        // ---------- 配送方式与参数 ----------
        $mode = strtolower(trim((string)($params['mode'] ?? '')));
        $deliveryType = (int)($params['delivery_type'] ?? 0);
        if ($mode === '') {
            $mode = $deliveryType === 2 ? 'self' : 'express';
        }
        if (!in_array($mode, ['express', 'self'], true)) {
            throw new V6WriteException(400, 'PARAM_INVALID', 'mode 只能是 express（快递）或 self（自送）', ['field' => 'mode']);
        }
        $remark = V6WriteSupport::cut(trim((string)($params['remark'] ?? '')), 255);

        if ($mode === 'express') {
            $code = trim((string)($params['express_code'] ?? ''));
            if ($code === '') $code = trim((string)($params['express_name'] ?? ''));
            $trackingNo = trim((string)($params['tracking_no'] ?? ''));
            if ($code === '') {
                throw new V6WriteException(400, 'PARAM_INVALID', '请选择快递公司（express_code）', ['field' => 'express_code']);
            }
            if ($trackingNo === '') {
                throw new V6WriteException(400, 'PARAM_INVALID', '请填写快递单号（tracking_no）', ['field' => 'tracking_no']);
            }
            if (!preg_match('/^[A-Za-z0-9\-]{4,40}$/', $trackingNo)) {
                throw new V6WriteException(400, 'PARAM_INVALID', '快递单号格式不正确（4-40 位字母/数字/中划线）', ['field' => 'tracking_no']);
            }
            $express = Db::name('express')->where('code', $code)->where('is_show', 1)->find();
            if (!$express) {
                $express = Db::name('express')->where('name', $code)->where('is_show', 1)->find();
            }
            if (!$express) {
                throw new V6WriteException(400, 'EXPRESS_UNKNOWN', '快递公司不存在或未启用：' . $code, ['field' => 'express_code']);
            }
            $data = [
                'delivery_type' => 1, // DELIVER_TYPE_SHIPPING
                'delivery_name' => (string)$express['code'],
                'delivery_id' => $trackingNo,
                'remark' => $remark,
            ];
            $deliveryLabel = (string)$express['name'];
        } else {
            $courierName = trim((string)($params['courier_name'] ?? ''));
            $courierPhone = trim((string)($params['courier_phone'] ?? ''));
            if ($courierName === '') {
                throw new V6WriteException(400, 'PARAM_INVALID', '请填写送货人姓名（courier_name）', ['field' => 'courier_name']);
            }
            $courierName = V6WriteSupport::cut($courierName, 50);
            if ($courierPhone === '') {
                throw new V6WriteException(400, 'PARAM_INVALID', '请填写送货人手机号（courier_phone）', ['field' => 'courier_phone']);
            }
            if (!preg_match('/^1[3456789]\d{9}$/', $courierPhone)) {
                throw new V6WriteException(400, 'PARAM_INVALID', '送货人手机号格式不正确', ['field' => 'courier_phone']);
            }
            $data = [
                'delivery_type' => 2, // DELIVER_TYPE_DELIVERY
                'delivery_name' => $courierName,
                'delivery_id' => $courierPhone,
                'remark' => $remark,
            ];
            $deliveryLabel = '自送：' . $courierName;
        }

        $before = [
            'status' => (int)$order['status'],
            'status_text' => self::STATUS_TEXT[(int)$order['status']] ?? '',
            'delivery_type' => $order['delivery_type'] ?? null,
            'delivery_name' => $order['delivery_name'] ?? null,
            'delivery_id' => $order['delivery_id'] ?? null,
        ];

        // ---------- 事务：旧链发货 + 统一审计 ----------
        $tx = Db::transaction(function () use ($repo, $orderId, $merId, $data, $operator, $reqMeta, $order, $before, $remark) {
            // 与旧 /mer 同款调用（事务内再校验状态/退款；返回本次发货写入的数据）
            $repo->runDelivery($orderId, $merId, $data, ['is_split' => 0, 'split' => []], 'delivery');
            $fresh = Db::name('store_order')->where('order_id', $orderId)->find() ?: [];
            $after = [
                'status' => (int)($fresh['status'] ?? 0),
                'status_text' => self::STATUS_TEXT[(int)($fresh['status'] ?? 0)] ?? '',
                'delivery_type' => $fresh['delivery_type'] ?? null,
                'delivery_name' => $fresh['delivery_name'] ?? null,
                'delivery_id' => $fresh['delivery_id'] ?? null,
            ];
            V6WriteSupport::audit(
                'order.ship',
                [
                    'target' => ['type' => 'order', 'id' => $orderId, 'sn' => (string)($order['order_sn'] ?? '')],
                    'before' => $before,
                    'after' => $after,
                    'merchant_id' => $merId,
                    'remark' => '订单发货：' . ((string)($fresh['delivery_name'] ?? '')) . ' / ' . ((string)($fresh['delivery_id'] ?? ''))
                        . ($remark !== '' ? '（备注：' . $remark . '）' : ''),
                ],
                array_merge($reqMeta, ['operator' => $operator, 'source' => 'merchant']),
                [],
                true
            );
            return ['order' => $fresh, 'after' => $after];
        });

        $fresh = is_array($tx['order'] ?? null) ? $tx['order'] : [];
        $after = is_array($tx['after'] ?? null) ? $tx['after'] : [];
        $expressNo = (string)($fresh['delivery_id'] ?? '');

        return [
            'order_id' => $orderId,
            'order_sn' => (string)($order['order_sn'] ?? ''),
            'status' => (int)($fresh['status'] ?? 0),
            'status_text' => self::STATUS_TEXT[(int)($fresh['status'] ?? 0)] ?? '',
            'delivery_type' => (int)($fresh['delivery_type'] ?? 0),
            'delivery_type_text' => $mode === 'express' ? '快递发货' : '商家自送',
            'delivery_name' => (string)($fresh['delivery_name'] ?? ''),
            'express_no' => $mode === 'express' ? $expressNo : null,
            'delivery_label' => $deliveryLabel,
            'courier_phone_masked' => $mode === 'self' ? V6Support::maskPhone($expressNo) : null,
            'remark' => (string)($fresh['remark'] ?? ''),
            'before' => $before,
            'after' => $after,
            'notified' => true,
            'notified_note' => '发货通知由既有发货链写（order.shipped 事件/订阅消息/IM/站内信）',
            'operator' => ['merchant_admin_id' => $adminId, 'account' => $operator['account']],
            'shipped_at' => $after['status'] !== 0 ? V6WriteSupport::now() : null,
        ];
    }
}
