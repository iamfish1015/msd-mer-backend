<?php
// +----------------------------------------------------------------------
// | 每食达二开：A6 分佣报表（D-628）
// | 口径：GMV=已支付未删除非退款订单实付；佣金/区域费取快照净额；
// |       奖励成本只计活动类（访客/首单/等级），销售佣金不重复计。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\facade\Db;
use app\common\services\meishida\TestDataIsolationService;

class MeishidaReportRepository
{
    const ORDER_COMMISSION = 'meishida_order_commission';
    const REWARD = 'meishida_reward';
    const WITHDRAW = 'meishida_withdraw';

    public function summary(array $where): array
    {
        $orders = $this->orderQuery($where);
        $orderCount = (clone $orders)->count();
        $gmv = (float)(clone $orders)->sum('pay_price');

        $commission = (float)$this->commissionQuery($where)
            ->whereIn('a.type', [1, 3])->where('a.role', '<>', 'region')->sum('a.fee_amount');
        $region = (float)$this->commissionQuery($where)
            ->whereIn('a.type', [2, 3])->where('a.role', 'region')->sum('a.fee_amount');
        $refund = abs((float)$this->commissionQuery($where)->where('a.type', 3)->sum('a.fee_amount'));

        $rewardQuery = Db::name(self::REWARD)->whereIn('type', [1, 2, 5]);
        if (!empty($where['start_time'])) $rewardQuery->where('create_time', '>=', $where['start_time']);
        if (!empty($where['end_time'])) $rewardQuery->where('create_time', '<=', $where['end_time']);
        $activityReward = (float)$rewardQuery->sum('amount');

        $withdrawQuery = Db::name(self::WITHDRAW)->where('status', 2);
        if (!empty($where['start_time'])) $withdrawQuery->where('pay_time', '>=', $where['start_time']);
        if (!empty($where['end_time'])) $withdrawQuery->where('pay_time', '<=', $where['end_time']);
        $withdrawn = (float)$withdrawQuery->sum('net_amount');

        $natural = (clone $orders)->where('msd_acq_uid', 0);
        $naturalOrders = (clone $natural)->count();
        $naturalGmv = (float)(clone $natural)->sum('pay_price');

        $cost = $commission + $region + $activityReward;
        return [
            'gmv' => round($gmv, 2),
            'orders' => $orderCount,
            'commission' => round($commission, 2),
            'region_fee' => round($region, 2),
            'activity_reward' => round($activityReward, 2),
            'cost' => round($cost, 2),
            'refund_amount' => round($refund, 2),
            'withdrawn' => round($withdrawn, 2),
            'commission_rate' => $gmv > 0 ? round($commission / $gmv, 4) : 0,
            'cost_rate' => $gmv > 0 ? round($cost / $gmv, 4) : 0,
            'roi' => $cost > 0 ? round($gmv / $cost, 2) : 0,
            'natural_orders' => $naturalOrders,
            'natural_gmv' => round($naturalGmv, 2),
        ];
    }

    public function byRole(array $where): array
    {
        return $this->commissionQuery($where)->whereIn('a.type', [1, 2, 3])
            ->group('a.role')->field('a.role,COUNT(DISTINCT a.order_id) orders,SUM(a.fee_amount) amount')
            ->order('amount desc')->select()->toArray();
    }

    public function byMerchant(array $where): array
    {
        $rows = $this->commissionQuery($where)->whereIn('a.type', [1, 2, 3])
            ->group('a.mer_id')->field('a.mer_id,COUNT(DISTINCT a.order_id) orders,SUM(a.fee_amount) amount')
            ->order('amount desc')->select()->toArray();
        $ids = array_values(array_unique(array_filter(array_column($rows, 'mer_id'))));
        $names = $ids ? Db::name('merchant')->whereIn('mer_id', $ids)->column('mer_name', 'mer_id') : [];
        foreach ($rows as &$row) $row['mer_name'] = $names[$row['mer_id']] ?? '';
        return $rows;
    }

    public function byUser(array $where): array
    {
        $rows = $this->commissionQuery($where)->whereIn('a.type', [1, 3])
            ->where('a.uid', '>', 0)->group('a.uid,a.role')
            ->field('a.uid,a.role,COUNT(DISTINCT a.order_id) orders,SUM(a.fee_amount) amount')
            ->order('amount desc')->limit(100)->select()->toArray();
        $ids = array_values(array_unique(array_filter(array_column($rows, 'uid'))));
        $names = $ids ? Db::name('user')->whereIn('uid', $ids)->column('nickname', 'uid') : [];
        foreach ($rows as &$row) $row['nickname'] = $names[$row['uid']] ?? '';
        return $rows;
    }

    public function byScene(array $where): array
    {
        $orderRows = $this->orderQuery($where)->alias('o')
            ->leftJoin('meishida_share s', 's.share_id = o.msd_share_id')
            ->group("COALESCE(NULLIF(s.scene,''),'自然流量')")
            ->field("COALESCE(NULLIF(s.scene,''),'自然流量') scene,COUNT(*) orders,SUM(o.pay_price) gmv")
            ->select()->toArray();
        $commissionRows = $this->commissionQuery($where)->whereIn('a.type', [1, 3])
            ->where('a.role', '<>', 'region')
            ->group("COALESCE(NULLIF(s.scene,''),'自然流量')")
            ->field("COALESCE(NULLIF(s.scene,''),'自然流量') scene,SUM(a.fee_amount) commission")
            ->select()->toArray();
        $map = [];
        foreach ($orderRows as $row) {
            $map[$row['scene']] = ['scene' => $row['scene'], 'orders' => (int)$row['orders'],
                'gmv' => round((float)$row['gmv'], 2), 'commission' => 0.0];
        }
        foreach ($commissionRows as $row) {
            if (!isset($map[$row['scene']])) {
                $map[$row['scene']] = ['scene' => $row['scene'], 'orders' => 0, 'gmv' => 0, 'commission' => 0.0];
            }
            $map[$row['scene']]['commission'] = round((float)$row['commission'], 2);
        }
        return array_values($map);
    }

    public function natural(array $where): array
    {
        $orders = $this->orderQuery($where)->where('msd_acq_uid', 0);
        return [
            'orders' => (clone $orders)->count(),
            'gmv' => round((float)(clone $orders)->sum('pay_price'), 2),
        ];
    }

    private function orderQuery(array $where)
    {
        $query = Db::name('store_order')->where('paid', 1)->where('is_del', 0)->where('status', '<>', -1);
        // P0-3：测试单/测试商户不计入经营汇总（GMV/订单数/自然流量）
        TestDataIsolationService::excludeTestOrders($query, 'order_id');
        TestDataIsolationService::excludeTestMerchants($query, 'mer_id');
        if (!empty($where['mer_id'])) $query->where('mer_id', (int)$where['mer_id']);
        if (!empty($where['start_time'])) $query->where('create_time', '>=', $where['start_time']);
        if (!empty($where['end_time'])) $query->where('create_time', '<=', $where['end_time']);
        return $query;
    }

    private function commissionQuery(array $where)
    {
        $query = Db::name(self::ORDER_COMMISSION)->alias('a')
            ->join('store_order o', 'o.order_id = a.order_id')
            ->leftJoin('meishida_share s', 's.share_id = o.msd_share_id')
            ->where('o.paid', 1)->where('o.is_del', 0)->where('o.status', '<>', -1);
        // P0-3：测试单/测试商户不计入分佣报表（按佣金快照 order_id 与订单商户双排除）
        TestDataIsolationService::excludeTestOrders($query, 'a.order_id');
        TestDataIsolationService::excludeTestMerchants($query, 'o.mer_id');
        if (!empty($where['mer_id'])) $query->where('o.mer_id', (int)$where['mer_id']);
        if (!empty($where['start_time'])) $query->where('o.create_time', '>=', $where['start_time']);
        if (!empty($where['end_time'])) $query->where('o.create_time', '<=', $where['end_time']);
        return $query;
    }
}
