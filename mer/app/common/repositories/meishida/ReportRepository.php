<?php
// +----------------------------------------------------------------------
// | 每食达二开：经营数据报表（D-544 / J4）
// | 口径：成交=已支付未删除订单，按 pay_time 归期；退款=退款成功(status=3)，按 create_time 归期
// | 金额单位元；GMV 为支付金额（含运费），净成交=GMV-退款金额；客单价=GMV/支付订单数
// | 平台可按 mer_id 过滤；商家端强制本店
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Db;

class ReportRepository
{
    public function dashboard(array $params, int $forceMerId = 0): array
    {
        [$start, $end, $granularity] = $this->range($params);
        $merId = $forceMerId > 0 ? $forceMerId : max(0, (int)($params['mer_id'] ?? 0));
        $limit = (int)($params['limit'] ?? 0);
        if ($limit <= 0) $limit = 10;
        $limit = min(50, $limit);
        $merName = '';
        if ($merId > 0) {
            $merName = (string)Db::name('merchant')->where('mer_id', $merId)->value('mer_name');
            if ($merName === '') throw new ValidateException('品牌不存在');
        }

        return [
            'range' => ['start' => $start, 'end' => $end, 'granularity' => $granularity],
            'scope' => ['mer_id' => $merId, 'mer_name' => $merName],
            'overview' => $this->overview($start, $end, $merId),
            'trend' => $this->trend($start, $end, $merId, $granularity),
            'products' => $this->products($start, $end, $merId, $limit),
            'merchants' => $merId > 0 ? [] : $this->merchants($start, $end, $limit),
            'marketing' => $this->marketing($start, $end, $merId),
        ];
    }

    private function overview(string $start, string $end, int $merId): array
    {
        $row = $this->paidOrders($start, $end, $merId)
            ->field('COUNT(*) orders, SUM(pay_price) gmv, SUM(total_num) items, COUNT(DISTINCT uid) buyers')
            ->find() ?: [];
        $orders = (int)($row['orders'] ?? 0);
        $gmv = round((float)($row['gmv'] ?? 0), 2);
        $items = (int)($row['items'] ?? 0);
        $buyers = (int)($row['buyers'] ?? 0);

        $refund = $this->refunds($start, $end, $merId)
            ->field('COUNT(*) orders, SUM(refund_price) amount')
            ->find() ?: [];
        $refundOrders = (int)($refund['orders'] ?? 0);
        $refundAmount = round((float)($refund['amount'] ?? 0), 2);

        $pendingOrders = (int)Db::name('store_order')
            ->where('paid', 0)->where('status', 0)->where('is_del', 0)->where('is_system_del', 0)
            ->whereBetween('create_time', [$start . ' 00:00:00', $end . ' 23:59:59'])
            ->when($merId > 0, function ($q) use ($merId) { $q->where('mer_id', $merId); })
            ->count();

        return [
            'gmv' => $gmv,
            'orders' => $orders,
            'aov' => $orders > 0 ? round($gmv / $orders, 2) : 0,
            'buyers' => $buyers,
            'items' => $items,
            'refund_amount' => $refundAmount,
            'refund_orders' => $refundOrders,
            'refund_rate' => $gmv > 0 ? round($refundAmount / $gmv * 100, 2) : 0,
            'net_gmv' => round(max(0, $gmv - $refundAmount), 2),
            'pending_orders' => $pendingOrders,
        ];
    }

    private function trend(string $start, string $end, int $merId, string $granularity): array
    {
        $rows = $this->paidOrders($start, $end, $merId)
            ->field('DATE(o.pay_time) d, COUNT(*) orders, SUM(o.pay_price) gmv')
            ->group('d')->order('d ASC')->select()->toArray();

        $refundRows = $this->refunds($start, $end, $merId)
            ->field('DATE(r.create_time) d, SUM(r.refund_price) refund_amount')
            ->group('d')->order('d ASC')->select()->toArray();

        $map = [];
        foreach ($rows as $r) {
            $b = $this->bucketKey((string)$r['d'], $granularity);
            if (!isset($map[$b])) $map[$b] = ['orders' => 0, 'gmv' => 0.0, 'refund_amount' => 0.0];
            $map[$b]['orders'] += (int)$r['orders'];
            $map[$b]['gmv'] += (float)$r['gmv'];
        }
        foreach ($refundRows as $r) {
            $b = $this->bucketKey((string)$r['d'], $granularity);
            if (!isset($map[$b])) $map[$b] = ['orders' => 0, 'gmv' => 0.0, 'refund_amount' => 0.0];
            $map[$b]['refund_amount'] += (float)$r['refund_amount'];
        }
        ksort($map);

        $list = [];
        foreach ($map as $b => $v) {
            $list[] = [
                'bucket' => (string)$b,
                'orders' => (int)$v['orders'],
                'gmv' => round($v['gmv'], 2),
                'refund_amount' => round($v['refund_amount'], 2),
            ];
        }
        return $list;
    }

    private function products(string $start, string $end, int $merId, int $limit): array
    {
        $rows = Db::name('store_order_product')->alias('op')
            ->join('store_order o', 'o.order_id = op.order_id')
            ->join('store_product p', 'p.product_id = op.product_id', 'left')
            ->where('o.paid', 1)->where('o.is_del', 0)->where('o.is_system_del', 0)
            ->whereBetween('o.pay_time', [$start . ' 00:00:00', $end . ' 23:59:59'])
            ->when($merId > 0, function ($q) use ($merId) { $q->where('o.mer_id', $merId); })
            ->field("op.product_id, MAX(p.store_name) name, SUM(op.product_num) qty, SUM(op.total_price) amount")
            ->group('op.product_id')->order('amount DESC')->limit($limit)->select()->toArray();

        $list = [];
        foreach ($rows as $r) {
            $list[] = [
                'product_id' => (int)$r['product_id'],
                'name' => (string)($r['name'] ?: ('商品#' . $r['product_id'])),
                'qty' => (int)$r['qty'],
                'amount' => round((float)$r['amount'], 2),
            ];
        }
        return $list;
    }

    private function merchants(string $start, string $end, int $limit): array
    {
        $rows = $this->paidOrders($start, $end, 0)
            ->join('merchant m', 'm.mer_id = o.mer_id', 'left')
            ->field("o.mer_id, MAX(m.mer_name) name, COUNT(*) orders, SUM(o.pay_price) gmv")
            ->group('o.mer_id')->order('gmv DESC')->limit($limit)->select()->toArray();
        $list = [];
        foreach ($rows as $r) {
            $list[] = [
                'mer_id' => (int)$r['mer_id'],
                'name' => (string)($r['name'] ?: ('商户#' . $r['mer_id'])),
                'orders' => (int)$r['orders'],
                'gmv' => round((float)$r['gmv'], 2),
            ];
        }
        return $list;
    }

    private function marketing(string $start, string $end, int $merId): array
    {
        $couponBase = function () use ($start, $end, $merId) {
            return Db::name('store_coupon_user')
                ->when($merId > 0, function ($q) use ($merId) { $q->where('mer_id', $merId); });
        };
        $issued = (int)$couponBase()->whereBetween('create_time', [$start . ' 00:00:00', $end . ' 23:59:59'])->count();
        $used = (int)$couponBase()->where('status', 1)->whereBetween('use_time', [$start . ' 00:00:00', $end . ' 23:59:59'])->count();

        $couponDiscount = round((float)$this->paidOrders($start, $end, $merId)->sum('coupon_price')
            + (float)$this->paidOrders($start, $end, $merId)->sum('platform_coupon_price'), 2);

        $promotionDiscount = round((float)Db::name('meishida_promotion_order')->alias('po')
            ->join('store_order o', 'o.order_id = po.order_id')
            ->where('o.paid', 1)->where('o.is_del', 0)->where('o.is_system_del', 0)
            ->whereBetween('o.pay_time', [$start . ' 00:00:00', $end . ' 23:59:59'])
            ->when($merId > 0, function ($q) use ($merId) { $q->where('o.mer_id', $merId); })
            ->sum('po.discount_amount'), 2);

        $sample = Db::name('meishida_sample_record')
            ->whereBetween('create_time', [$start . ' 00:00:00', $end . ' 23:59:59'])
            ->when($merId > 0, function ($q) use ($merId) { $q->where('mer_id', $merId); })
            ->field('COUNT(*) cnt, SUM(sample_fee) fee')->find() ?: [];

        return [
            'coupon_issued' => $issued,
            'coupon_used' => $used,
            'coupon_discount' => $couponDiscount,
            'promotion_discount' => $promotionDiscount,
            'sample_count' => (int)($sample['cnt'] ?? 0),
            'sample_fee' => round((float)($sample['fee'] ?? 0), 2),
        ];
    }

    private function paidOrders(string $start, string $end, int $merId)
    {
        return Db::name('store_order')->alias('o')
            ->where('o.paid', 1)->where('o.is_del', 0)->where('o.is_system_del', 0)
            ->whereBetween('o.pay_time', [$start . ' 00:00:00', $end . ' 23:59:59'])
            ->when($merId > 0, function ($q) use ($merId) { $q->where('o.mer_id', $merId); });
    }

    private function refunds(string $start, string $end, int $merId)
    {
        return Db::name('store_refund_order')->alias('r')
            ->where('r.status', 3)->where('r.is_del', 0)->where('r.is_system_del', 0)
            ->whereBetween('r.create_time', [$start . ' 00:00:00', $end . ' 23:59:59'])
            ->when($merId > 0, function ($q) use ($merId) { $q->where('r.mer_id', $merId); });
    }

    private function bucketKey(string $date, string $granularity): string
    {
        $date = substr($date, 0, 10);
        if ($granularity === 'month') return substr($date, 0, 7);
        if ($granularity === 'week') {
            $ts = strtotime($date);
            $dow = (int)date('N', $ts);
            return date('Y-m-d', $ts - ($dow - 1) * 86400);
        }
        return $date;
    }

    private function range(array $params): array
    {
        $start = trim((string)($params['start'] ?? ''));
        $end = trim((string)($params['end'] ?? ''));
        $granularity = (string)($params['granularity'] ?? 'day');
        if (!in_array($granularity, ['day', 'week', 'month'], true)) $granularity = 'day';

        $end = $end ?: date('Y-m-d');
        $start = $start ?: date('Y-m-d', strtotime($end . ' -29 days'));
        $ts1 = strtotime($start);
        $ts2 = strtotime($end);
        if ($ts1 === false || $ts2 === false) throw new ValidateException('日期格式错误');
        if ($ts1 > $ts2) { $tmp = $start; $start = $end; $end = $tmp; $ts1 = strtotime($start); $ts2 = strtotime($end); }
        if (($ts2 - $ts1) / 86400 > 366) throw new ValidateException('时间范围不能超过 366 天');
        return [$start, $end, $granularity];
    }
}
