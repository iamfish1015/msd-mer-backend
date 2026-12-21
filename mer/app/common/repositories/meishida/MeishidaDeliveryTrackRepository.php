<?php
// +----------------------------------------------------------------------
// | 每食达 阶段5 切片5.2：配送轨迹（商户接单/取货/送达 + 照片留痕）
// | 数据：eb_meishida_delivery_track（多节点留痕）；同步 eb_delivery_order 状态
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Db;

class MeishidaDeliveryTrackRepository
{
    const TRACK = 'meishida_delivery_track';

    const NODES = ['accept', 'pickup', 'delivered', 'exception', 'resume', 'report'];

    const NODE_LABELS = [
        'accept' => '商户已接单',
        'pickup' => '已取货出发',
        'delivered' => '已送达',
        'exception' => '配送异常',
        'resume' => '异常已解除',
        'report' => '已报送平台',
    ];

    /** 商户配送单列表：已支付、未完成（待发货/待收货） */
    public function merchantList(int $merId, int $page, int $limit, string $tab = 'all'): array
    {
        $q = Db::name('store_order')
            ->where('mer_id', $merId)
            ->where('paid', 1)
            ->whereIn('status', [1, 2])
            ->where('is_del', 0)
            ->where('is_system_del', 0);
        if ($tab === 'pending') {
            $q->where('status', 1);
        } elseif ($tab === 'shipping') {
            $q->where('status', 2);
        }
        $count = (clone $q)->count();
        $rows = $q->field('order_id,group_order_id,order_sn,total_num,pay_price,real_name,user_phone,user_address,remark,status,city_delivery_type,merchant_take_id,create_time')
            ->order('order_id DESC')
            ->page($page, $limit)
            ->select()->toArray();

        $orderIds = array_column($rows, 'order_id');
        $tracks = $orderIds ? Db::name(self::TRACK)
            ->whereIn('order_id', $orderIds)
            ->order('track_id ASC')
            ->select()->toArray() : [];
        $byOrder = [];
        foreach ($tracks as $t) {
            $byOrder[(int)$t['order_id']][] = $t;
        }

        $list = [];
        foreach ($rows as $row) {
            $nodes = $byOrder[(int)$row['order_id']] ?? [];
            $state = $this->nodeState($nodes);
            $list[] = [
                'order_id' => (int)$row['order_id'],
                'order_sn' => (string)$row['order_sn'],
                'total_num' => (int)$row['total_num'],
                'pay_price' => (string)$row['pay_price'],
                'receiver_name' => (string)$row['real_name'],
                'receiver_phone' => (string)$row['user_phone'],
                'receiver_address' => (string)$row['user_address'],
                'remark' => (string)$row['remark'],
                'order_status' => (int)$row['status'],
                'delivery_mode' => $this->deliveryMode($row),
                'latest_node' => $state['latest_node'],
                'latest_text' => $state['latest_text'],
                'latest_time' => $state['latest_time'],
                'effective_node' => $state['effective_node'],
                'exception_active' => $state['exception_active'],
                'exception_remark' => $state['exception_remark'],
                'reported' => $state['reported'],
                'latest_images' => $state['latest_images'],
                'create_time' => (string)$row['create_time'],
            ];
        }
        return ['count' => $count, 'list' => $list];
    }

    /** 写入节点：accept/pickup/delivered/exception */
    public function addNode(int $uid, int $orderId, string $node, array $images, string $remark, string $lat = '', string $lng = '', int $operatorType = 1, int $merId = 0): array
    {
        if (!in_array($node, self::NODES, true)) throw new ValidateException('不支持的配送节点');
        $order = Db::name('store_order')->where('order_id', $orderId)->find();
        if (!$order) throw new ValidateException('订单不存在');
        if ($merId > 0 && (int)$order['mer_id'] !== $merId) throw new ValidateException('无权操作该订单');
        if ((int)$order['paid'] !== 1) throw new ValidateException('订单未支付，不能操作配送');
        if (!in_array((int)$order['status'], [1, 2], true)) throw new ValidateException('当前订单状态不可操作配送');

        $images = array_values(array_filter(array_map('strval', $images), function ($v) {
            return $v !== '';
        }));
        if (count($images) > 6) $images = array_slice($images, 0, 6);
        if (in_array($node, ['pickup', 'delivered'], true) && !count($images)) {
            throw new ValidateException($node === 'pickup' ? '取货请上传照片' : '送达请上传照片');
        }
        if ($node === 'exception' && trim($remark) === '') {
            throw new ValidateException('请填写异常说明');
        }

        $exists = Db::name(self::TRACK)->where('order_id', $orderId)->column('node');
        if ($node === 'resume') {
            $allNodes = Db::name(self::TRACK)->where('order_id', $orderId)->order('track_id ASC')->select()->toArray();
            $state = $this->nodeState($allNodes);
            if (!$state['exception_active']) {
                throw new ValidateException('当前没有待解除的异常');
            }
        }
        if ($node === 'pickup' && !in_array('accept', $exists, true) && !in_array('pickup', $exists, true)) {
            throw new ValidateException('请先接单再取货');
        }
        if ($node === 'delivered' && !in_array('pickup', $exists, true) && !in_array('delivered', $exists, true)) {
            throw new ValidateException('请先取货再送达');
        }
        if ($node === 'report') {
            if (!in_array('delivered', $exists, true)) {
                throw new ValidateException('请先完成送达再报送平台');
            }
            if (in_array('report', $exists, true)) {
                throw new ValidateException('该订单已报送平台');
            }
        }

        $now = date('Y-m-d H:i:s');
        $deliveryId = (int)(Db::name('delivery_order')->where('order_id', $orderId)->order('delivery_order_id DESC')->value('delivery_order_id') ?: 0);
        Db::name(self::TRACK)->insert([
            'order_id' => $orderId,
            'delivery_order_id' => $deliveryId,
            'node' => $node,
            'images' => $images ? json_encode($images, JSON_UNESCAPED_UNICODE) : '',
            'operator_type' => $operatorType,
            'operator_id' => $uid,
            'lat' => mb_substr($lat, 0, 20),
            'lng' => mb_substr($lng, 0, 20),
            'remark' => mb_substr(trim($remark), 0, 255),
            'create_time' => $now,
        ]);

        // 同步原生配送单（存在则更新），便于平台/客服沿用现有配送视图
        if ($deliveryId > 0) {
            $update = [];
            if ($node === 'pickup') {
                $update = ['status' => 2, 'pickup_images' => json_encode($images, JSON_UNESCAPED_UNICODE), 'pickup_time' => $now];
            } elseif ($node === 'delivered') {
                $update = ['status' => 3, 'confirm_images' => json_encode($images, JSON_UNESCAPED_UNICODE), 'confirm_time' => $now];
            } elseif ($node === 'exception') {
                $update = ['status' => 4, 'reason' => mb_substr(trim($remark), 0, 255)];
            } elseif ($node === 'resume') {
                $update = ['status' => in_array('pickup', $exists, true) ? 2 : 1, 'reason' => ''];
            }
            if ($update) Db::name('delivery_order')->where('delivery_order_id', $deliveryId)->update($update);
        }

        // 2026-12-12 P0-9：取货=发货，订单状态 0待发货 → 1待收货。
        // 旧逻辑直接把订单置为 2（待评价），导致买家无法「确认收货」、verify_time 永远为空、售后硬校验必失败。
        if ($node === 'pickup' && (int)$order['status'] === 0) {
            Db::name('store_order')->where('order_id', $orderId)->update([
                'status' => 1,
                'delivery_type' => $order['delivery_type'] === null ? 1 : $order['delivery_type'],
            ]);
        }
        // 2026-12-12 P0-9：送达只确保进入「待收货」，由买家确认收货（takeOrder 写 verify_time），不再自动置待评价。
        if ($node === 'delivered' && (int)$order['status'] === 0) {
            Db::name('store_order')->where('order_id', $orderId)->update(['status' => 1]);
        }

        // 取货出发 = 发货：订阅消息 + 站内信 + IM（失败不影响主流程）
        if ($node === 'pickup') {
            try {
                $first = Db::name('store_order_product')->where('order_id', $orderId)->find();
                $cart = $first ? json_decode((string)($first['cart_info'] ?? ''), true) : [];
                $productName = (string)($cart['product']['store_name'] ?? '');
                $sn = (string)$order['order_sn'];
                $ctx = ['order' => [
                    'product_name' => $productName,
                    'order_sn' => $sn,
                    'delivery_time' => date('Y-m-d H:i'),
                    'address' => (string)($order['user_address'] ?? ''),
                    'delivery_name' => '自配送',
                    'delivery_id' => '',
                ]];
                app()->make(\app\common\services\meishida\SubscribeNotifyService::class)
                    ->orderDelivered((int)$order['uid'], $orderId, $ctx);
                app()->make(\app\common\services\meishida\ImMessageService::class)
                    ->text((int)$order['mer_id'], (int)$order['uid'], '您的订单 ' . $sn . ' 已取货出发，请注意查收。');
                // P0 通知 1.0.267：自配送取货出发 = 发货 → order.shipped（与快递发货共用 dedupe，同单只发一次）
                $v2Pickup = false;
                try {
                    $v2Pickup = \app\common\services\meishida\NoticeDispatchService::fire('order.shipped', [
                        'order_id' => $orderId,
                        'order_sn' => $sn,
                        'uid' => (int)$order['uid'],
                        'mer_id' => (int)$order['mer_id'],
                        'order_mer_id' => (int)$order['mer_id'],
                        'product_name' => $productName,
                        'address' => (string)($order['user_address'] ?? ''),
                        'delivery_name' => '自配送',
                        'delivery_no' => '',
                        'delivery_text' => '（自配送取货出发）',
                        'delivery_time' => date('Y-m-d H:i:s'),
                    ]);
                } catch (\Throwable $e) {
                }
                if (!$v2Pickup) {
                    app()->make(\app\common\services\meishida\NoticeCenterService::class)->push(
                        (int)$order['uid'],
                        'order_delivery',
                        '订单已发货',
                        '您的订单 ' . $sn . ' 已取货出发，请注意查收。',
                        '/pages/meishida-order/delivery-track?order_id=' . $orderId,
                        (int)$order['mer_id']
                    );
                }
            } catch (\Throwable $e) {
            }
        }

        return $this->detail($orderId);
    }

    /** 订单轨迹（商户/买家共用，调用方负责鉴权） */
    public function detail(int $orderId): array
    {
        $order = Db::name('store_order')
            ->field('order_id,mer_id,uid,order_sn,status,total_num,real_name,user_phone,user_address,city_delivery_type,merchant_take_id,create_time')
            ->where('order_id', $orderId)->find();
        if (!$order) throw new ValidateException('订单不存在');
        $tracks = Db::name(self::TRACK)->where('order_id', $orderId)->order('track_id ASC')->select()->toArray();
        $state = $this->nodeState($tracks);
        $nodes = [];
        foreach ($tracks as $t) {
            $imgs = json_decode((string)($t['images'] ?? ''), true);
            $nodes[] = [
                'track_id' => (int)$t['track_id'],
                'node' => (string)$t['node'],
                'label' => self::NODE_LABELS[$t['node']] ?? $t['node'],
                'images' => is_array($imgs) ? $imgs : [],
                'operator_type' => (int)$t['operator_type'],
                'remark' => (string)$t['remark'],
                'create_time' => (string)$t['create_time'],
            ];
        }
        return [
            'order' => [
                'order_id' => (int)$order['order_id'],
                'order_sn' => (string)$order['order_sn'],
                'status' => (int)$order['status'],
                'total_num' => (int)$order['total_num'],
                'receiver_name' => (string)$order['real_name'],
                'receiver_phone' => (string)$order['user_phone'],
                'receiver_address' => (string)$order['user_address'],
                'delivery_mode' => $this->deliveryMode($order),
                'effective_node' => $state['effective_node'],
                'exception_active' => $state['exception_active'],
                'exception_remark' => $state['exception_remark'],
                'reported' => $state['reported'],
                'latest_images' => $state['latest_images'],
            ],
            'nodes' => $nodes,
        ];
    }

    /** 计算有效节点 / 异常状态 / 最近照片 */
    public function nodeState(array $nodes): array
    {
        $latest = $nodes ? end($nodes) : null;
        $effective = '';
        $lastExceptionIdx = -1;
        $lastResumeIdx = -1;
        $lastDeliveredIdx = -1;
        $lastReportIdx = -1;
        $exceptionRemark = '';
        foreach ($nodes as $i => $n) {
            $nd = (string)($n['node'] ?? '');
            if (in_array($nd, ['accept', 'pickup', 'delivered'], true)) $effective = $nd;
            if ($nd === 'delivered') $lastDeliveredIdx = $i;
            if ($nd === 'report') $lastReportIdx = $i;
            if ($nd === 'exception') {
                $lastExceptionIdx = $i;
                $exceptionRemark = (string)($n['remark'] ?? '');
            }
            if ($nd === 'resume') $lastResumeIdx = $i;
        }
        $exceptionActive = $lastExceptionIdx >= 0 && $lastExceptionIdx > $lastResumeIdx;
        $reported = $lastReportIdx >= 0 && $lastReportIdx > $lastDeliveredIdx;
        // 最近一次现场照片（取货/送达）：即使随后报异常也保留回显，便于核对
        $latestImages = [];
        foreach ($nodes as $n) {
            if (in_array((string)($n['node'] ?? ''), ['pickup', 'delivered'], true)) {
                $imgs = json_decode((string)($n['images'] ?? ''), true);
                if (is_array($imgs) && count($imgs)) $latestImages = array_values($imgs);
            }
        }
        if ($reported) {
            $text = '已报送平台';
        } elseif ($exceptionActive) {
            $text = '配送异常';
        } else {
            $text = $effective ? (self::NODE_LABELS[$effective] ?? $effective) : '待接单';
        }
        return [
            'latest_node' => $latest ? (string)$latest['node'] : '',
            'effective_node' => $effective,
            'exception_active' => $exceptionActive,
            'exception_remark' => $exceptionActive ? $exceptionRemark : '',
            'reported' => $reported,
            'latest_images' => $latestImages,
            'latest_text' => $text,
            'latest_time' => $latest ? (string)$latest['create_time'] : '',
        ];
    }

    public function deliveryMode(array $order): string
    {
        if ((int)($order['city_delivery_type'] ?? 0) === 3) return '同城配送 · 邮政专送';
        if ((int)($order['city_delivery_type'] ?? 0) > 0) return '同城配送';
        if ((int)($order['merchant_take_id'] ?? 0) > 0) return '自配送';
        return '全国物流';
    }
}
