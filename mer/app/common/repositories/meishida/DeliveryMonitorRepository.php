<?php
// +----------------------------------------------------------------------
// | 每食达 5.2：平台配送监控看板（进行中的自配送/同城订单）
// | 口径：已支付且未完成（status 1/2）；按轨迹有效节点分类
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\facade\Db;

class DeliveryMonitorRepository
{
    const MAX_SCAN = 800;

    public function adminList(array $where, int $page, int $limit): array
    {
        $q = Db::name('store_order')->where('paid', 1)->where('is_del', 0)
            ->whereIn('status', [1, 2]);
        if (!empty($where['start_date'])) $q->where('create_time', '>=', $where['start_date'] . ' 00:00:00');
        if (!empty($where['end_date'])) $q->where('create_time', '<=', $where['end_date'] . ' 23:59:59');
        $orders = $q->field('order_id,order_sn,mer_id,uid,real_name,user_phone,user_address,status,city_delivery_type,merchant_take_id,total_num,pay_price,create_time')
            ->order('order_id desc')->limit(self::MAX_SCAN)->select()->toArray();

        $orderIds = array_column($orders, 'order_id');
        $tracks = $orderIds ? Db::name('meishida_delivery_track')->whereIn('order_id', $orderIds)
            ->order('track_id asc')->select()->toArray() : [];
        $byOrder = [];
        foreach ($tracks as $t) $byOrder[(int)$t['order_id']][] = $t;
        $merNames = $orders ? Db::name('merchant')->whereIn('mer_id', array_values(array_unique(array_column($orders, 'mer_id'))))
            ->column('mer_name', 'mer_id') : [];

        $trackRepo = app()->make(MeishidaDeliveryTrackRepository::class);
        $keyword = trim((string)($where['keyword'] ?? ''));
        $tab = (string)($where['tab'] ?? 'all');
        $rows = [];
        $summary = ['total' => 0, 'pending' => 0, 'shipping' => 0, 'exception' => 0, 'delivered' => 0, 'reported' => 0];
        foreach ($orders as $order) {
            $state = $trackRepo->nodeState($byOrder[(int)$order['order_id']] ?? []);
            $row = [
                'order_id' => (int)$order['order_id'],
                'order_sn' => (string)$order['order_sn'],
                'mer_id' => (int)$order['mer_id'],
                'mer_name' => (string)($merNames[$order['mer_id']] ?? ('商户#' . $order['mer_id'])),
                'receiver_name' => (string)$order['real_name'],
                'receiver_phone' => (string)$order['user_phone'],
                'receiver_address' => (string)$order['user_address'],
                'total_num' => (int)$order['total_num'],
                'pay_price' => (string)$order['pay_price'],
                'order_status' => (int)$order['status'],
                'delivery_mode' => $trackRepo->deliveryMode($order),
                'effective_node' => $state['effective_node'],
                'latest_text' => $state['latest_text'],
                'latest_time' => $state['latest_time'],
                'exception_active' => (int)$state['exception_active'],
                'exception_remark' => $state['exception_remark'],
                'reported' => (int)$state['reported'],
                'create_time' => (string)$order['create_time'],
            ];
            $summary['total']++;
            if ($row['exception_active']) $summary['exception']++;
            elseif ($row['effective_node'] === 'delivered') $summary['delivered']++;
            elseif (in_array($row['effective_node'], ['accept', 'pickup'], true)) $summary['shipping']++;
            else $summary['pending']++;
            if ($row['reported']) $summary['reported']++;

            if ($tab === 'pending' && $row['effective_node'] !== '') continue;
            if ($tab === 'shipping' && !in_array($row['effective_node'], ['accept', 'pickup'], true)) continue;
            if ($tab === 'exception' && !$row['exception_active']) continue;
            if ($tab === 'delivered' && $row['effective_node'] !== 'delivered') continue;
            if ($keyword !== '') {
                $hay = $row['order_sn'] . ' ' . $row['receiver_name'] . ' ' . $row['receiver_phone'] . ' ' . $row['mer_name'];
                if (mb_stripos($hay, $keyword) === false) continue;
            }
            $rows[] = $row;
        }

        $count = count($rows);
        $list = array_slice($rows, max(0, ($page - 1) * $limit), $limit);
        return ['count' => $count, 'list' => $list, 'summary' => $summary];
    }
}
