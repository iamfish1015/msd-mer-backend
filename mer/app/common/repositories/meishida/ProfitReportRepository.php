<?php
// +----------------------------------------------------------------------
// | 每食达 step7：现行分润报表（只读订单利润快照）
// | 与旧佣金报表分栏，不合计；旧口径见 MeishidaReportRepository
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\facade\Db;
use app\common\services\meishida\TestDataIsolationService;

class ProfitReportRepository
{
    const PROFIT = 'meishida_order_profit';

    public function summary(array $where): array
    {
        $row = $this->base($where)
            ->field('COUNT(*) cnt,SUM(settle_amount) settle,SUM(cost_amount) cost,SUM(cost_module_amount) cost_module,SUM(profit_amount) profit,SUM(merchant_amount) merchant')
            ->find();
        $orders = (int)($row['cnt'] ?? 0);
        $profit = round((float)($row['profit'] ?? 0), 2);
        $merchant = round((float)($row['merchant'] ?? 0), 2);

        $platform = 0.0;
        $role = 0.0;
        $rows = $this->base($where)->field('distribute_json')->select()->toArray();
        foreach ($rows as $item) {
            $dist = json_decode((string)$item['distribute_json'], true);
            if (!is_array($dist)) continue;
            foreach ($dist as $d) {
                $amount = round((float)($d['amount'] ?? 0), 2);
                $role += $amount;
                if ((string)($d['role_key'] ?? '') === 'platform') $platform += $amount;
            }
        }

        return [
            'order_count' => $orders,
            'settle_amount' => round((float)($row['settle'] ?? 0), 2),
            'cost_amount' => round((float)($row['cost'] ?? 0), 2),
            'cost_module_amount' => round((float)($row['cost_module'] ?? 0), 2),
            'profit_amount' => $profit,
            'merchant_amount' => $merchant,
            'role_amount' => round($role, 2),
            'platform_amount' => round($platform, 2),
            'avg_profit' => $orders > 0 ? round($profit / $orders, 2) : 0,
        ];
    }

    public function byMerchant(array $where): array
    {
        $rows = $this->base($where)->group('mer_id')
            ->field('mer_id,COUNT(*) orders,SUM(settle_amount) settle,SUM(profit_amount) profit,SUM(merchant_amount) merchant')
            ->order('profit desc')->select()->toArray();
        $ids = array_values(array_unique(array_filter(array_column($rows, 'mer_id'))));
        $names = $ids ? Db::name('merchant')->whereIn('mer_id', $ids)->column('mer_name', 'mer_id') : [];
        foreach ($rows as &$row) {
            $row['mer_name'] = $names[$row['mer_id']] ?? '';
            $row['settle'] = round((float)$row['settle'], 2);
            $row['profit'] = round((float)$row['profit'], 2);
            $row['merchant'] = round((float)$row['merchant'], 2);
        }
        unset($row);
        return $rows;
    }

    public function byRole(array $where): array
    {
        $rows = $this->base($where)->field('order_id,distribute_json')->select()->toArray();
        $map = [];
        foreach ($rows as $row) {
            $dist = json_decode((string)$row['distribute_json'], true);
            if (!is_array($dist)) continue;
            foreach ($dist as $d) {
                $key = (string)($d['role_key'] ?? '');
                if ($key === '') continue;
                if (!isset($map[$key])) {
                    $map[$key] = [
                        'role_key' => $key,
                        'role_name' => (string)($d['role_name'] ?? $key),
                        'orders' => [],
                        'amount' => 0.0,
                    ];
                }
                $map[$key]['orders'][(int)$row['order_id']] = true;
                $map[$key]['amount'] += (float)($d['amount'] ?? 0);
            }
        }
        $list = [];
        foreach ($map as $item) {
            $list[] = [
                'role_key' => $item['role_key'],
                'role_name' => $item['role_name'],
                'orders' => count($item['orders']),
                'amount' => round($item['amount'], 2),
            ];
        }
        usort($list, function ($a, $b) { return $b['amount'] <=> $a['amount']; });
        return $list;
    }

    private function base(array $where)
    {
        $query = Db::name(self::PROFIT)->where('status', '<>', 3);
        // P0-3：测试单/测试商户隔离（平台分润报表不把测试单计入分佣/汇总）
        TestDataIsolationService::excludeTestOrders($query, 'order_id', self::PROFIT);
        TestDataIsolationService::excludeTestMerchants($query, 'mer_id');
        if (!empty($where['mer_id'])) $query->where('mer_id', (int)$where['mer_id']);
        if (!empty($where['start_time'])) $query->where('create_time', '>=', $where['start_time']);
        if (!empty($where['end_time'])) $query->where('create_time', '<=', $where['end_time']);
        return $query;
    }
}
