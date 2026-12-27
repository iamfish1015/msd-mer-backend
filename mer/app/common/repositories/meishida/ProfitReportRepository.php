<?php
// +----------------------------------------------------------------------
// | 每食达 step7：现行分润报表（只读订单利润快照）
// | 与旧佣金报表分栏，不合计；旧口径见 MeishidaReportRepository
// | fix wave 3 · S3-N5：逐单叠加 eb_meishida_profit_reversal 退款冲正净额（与月结/周批同源 refundDeltas），
// |   部分退款（未达全额、快照 status 仍 1/2）后报表按净额展示；status=3 全额退款快照整行排除（base 已剔除）。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\facade\Db;
use app\common\services\meishida\TestDataIsolationService;

class ProfitReportRepository
{
    const PROFIT = 'meishida_order_profit';

    public function summary(array $where): array
    {
        $rows = $this->base($where)
            ->field('id,mer_id,settle_amount,cost_amount,cost_module_amount,profit_amount,merchant_amount,distribute_json,profit_line')
            ->order('id asc')->select()->toArray();
        $deltas = $this->refundDeltasOf(array_column($rows, 'id'));

        $orders = 0;
        $settle = 0.0;
        $cost = 0.0;
        $costModule = 0.0;
        $profit = 0.0;
        $merchant = 0.0;
        $platform = 0.0;
        $role = 0.0;
        $bind = 0.0;
        $split = [
            'natural' => ['line' => 'natural', 'count' => 0, 'profit' => 0.0, 'platform' => 0.0, 'role' => 0.0, 'merchant' => 0.0, 'bind' => 0.0],
            'alliance' => ['line' => 'alliance', 'count' => 0, 'profit' => 0.0, 'platform' => 0.0, 'role' => 0.0, 'merchant' => 0.0, 'bind' => 0.0],
            'legacy' => ['line' => 'legacy', 'count' => 0, 'profit' => 0.0, 'platform' => 0.0, 'role' => 0.0, 'merchant' => 0.0, 'bind' => 0.0],
        ];
        foreach ($rows as $item) {
            $rd = $deltas[(int)$item['id']] ?? null;
            $totalD = $rd ? ((int)($rd['total'] ?? 0)) / 100 : 0.0;
            $platD = $rd ? ((int)($rd['platform'] ?? 0)) / 100 : 0.0;
            $roleD = 0.0;
            if ($rd && !empty($rd['roles'])) {
                $roleD = array_sum(array_map('intval', (array)$rd['roles'])) / 100;
            }
            $bindD = $this->bucketSum($rd, 'bind') / 100;
            $dealD = $this->bucketSum($rd, 'deal') / 100;

            $orders++;
            $settle += (float)$item['settle_amount'];
            $cost += (float)$item['cost_amount'];
            $costModule += (float)$item['cost_module_amount'];
            $profit += (float)$item['profit_amount'] + $totalD;
            $merchant += (float)$item['merchant_amount'] + $dealD;

            $dist = json_decode((string)$item['distribute_json'], true);
            if (!is_array($dist)) $dist = [];
            // 冲正净额先计入对应段，再叠加 distribute_json 原始分段金额（尾差按段归属，恒等式仍闭合）
            $pPlat = $platD;
            $pRole = $roleD;
            $pBind = $bindD;
            foreach (ProfitLineRules::distributeLegs($dist) as $d) {
                $rk = (string)($d['role_key'] ?? '');
                $amount = round((float)($d['amount'] ?? 0), 2);
                if ($rk === 'platform') {
                    $pPlat += $amount;
                } elseif ($rk === 'bind_merchant') {
                    // 联盟内单：绑定商户 50% 段单列 bind（summary 闭合：platform + role + merchant + bind = profit）
                    $pBind += $amount;
                } elseif (!in_array($rk, ['merchant', 'deal_merchant', ''], true)) {
                    // role_amount 只统计个人角色段（平台/商户/绑定商户/成交商户段不计入，避免重复）
                    $pRole += $amount;
                }
            }
            $platform += $pPlat;
            $role += $pRole;
            $bind += $pBind;

            $pl = (string)($item['profit_line'] ?? '');
            $lk = ($pl === 'natural' || $pl === 'alliance') ? $pl : 'legacy';
            $split[$lk]['count']++;
            $split[$lk]['profit'] += round((float)$item['profit_amount'] + $totalD, 2);
            $split[$lk]['merchant'] += round((float)$item['merchant_amount'] + $dealD, 2);
            $split[$lk]['platform'] += $pPlat;
            $split[$lk]['role'] += $pRole;
            $split[$lk]['bind'] += $pBind;
        }
        foreach ($split as &$sp) {
            foreach (['profit', 'platform', 'role', 'merchant', 'bind'] as $f) {
                $sp[$f] = round($sp[$f], 2);
            }
        }
        unset($sp);

        return [
            'order_count' => $orders,
            'settle_amount' => round($settle, 2),
            'cost_amount' => round($cost, 2),
            'cost_module_amount' => round($costModule, 2),
            'profit_amount' => round($profit, 2),
            'merchant_amount' => round($merchant, 2),
            'role_amount' => round($role, 2),
            'platform_amount' => round($platform, 2),
            'bind_amount' => round($bind, 2),
            'line_split' => $split,
            'avg_profit' => $orders > 0 ? round($profit / $orders, 2) : 0,
        ];
    }

    public function byMerchant(array $where): array
    {
        $rows = $this->base($where)
            ->field('id,mer_id,settle_amount,profit_amount,merchant_amount')
            ->order('id asc')->select()->toArray();
        $deltas = $this->refundDeltasOf(array_column($rows, 'id'));
        $map = [];
        foreach ($rows as $r) {
            $mid = (int)$r['mer_id'];
            if (!isset($map[$mid])) {
                $map[$mid] = ['mer_id' => $mid, 'orders' => 0, 'settle' => 0.0, 'profit' => 0.0, 'merchant' => 0.0];
            }
            $rd = $deltas[(int)$r['id']] ?? null;
            $map[$mid]['orders']++;
            $map[$mid]['settle'] += (float)$r['settle_amount'];
            $map[$mid]['profit'] += (float)$r['profit_amount'] + ($rd ? ((int)($rd['total'] ?? 0)) / 100 : 0.0);
            $map[$mid]['merchant'] += (float)$r['merchant_amount'] + ($rd ? $this->bucketSum($rd, 'deal', $mid) / 100 : 0.0);
        }
        $rows = array_values($map);
        $ids = array_values(array_unique(array_filter(array_column($rows, 'mer_id'))));
        $names = $ids ? Db::name('merchant')->whereIn('mer_id', $ids)->column('mer_name', 'mer_id') : [];
        foreach ($rows as &$row) {
            $row['mer_name'] = $names[$row['mer_id']] ?? '';
            $row['orders'] = (int)$row['orders'];
            $row['settle'] = round((float)$row['settle'], 2);
            $row['profit'] = round((float)$row['profit'], 2);
            $row['merchant'] = round((float)$row['merchant'], 2);
        }
        unset($row);
        usort($rows, static function ($a, $b) {
            return $b['profit'] <=> $a['profit'];
        });
        return $rows;
    }

    public function byRole(array $where): array
    {
        $rows = $this->base($where)->field('id,order_id,distribute_json')->order('id asc')->select()->toArray();
        $deltas = $this->refundDeltasOf(array_column($rows, 'id'));
        $map = [];
        foreach ($rows as $row) {
            $dist = json_decode((string)$row['distribute_json'], true);
            if (!is_array($dist)) continue;
            foreach (ProfitLineRules::distributeLegs($dist) as $d) {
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
            $rd = $deltas[(int)$row['id']] ?? null;
            if ($rd && !empty($rd['roles'])) {
                foreach ((array)$rd['roles'] as $rk => $deltaCents) {
                    $rk = (string)$rk;
                    $deltaCents = (int)$deltaCents;
                    if ($rk === '' || $deltaCents === 0) continue;
                    if (!isset($map[$rk])) {
                        $map[$rk] = ['role_key' => $rk, 'role_name' => $rk, 'orders' => [], 'amount' => 0.0];
                    }
                    $map[$rk]['amount'] += $deltaCents / 100;
                }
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

    /** 退款冲正净额（只读；异常/表不可用 → 空，不阻断报表） */
    private function refundDeltasOf(array $profitIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $profitIds))));
        if (!$ids) {
            return [];
        }
        try {
            /** @var ProfitRefundReversalRepository $rev */
            $rev = app()->make(ProfitRefundReversalRepository::class);
            if (!$rev->tableReady()) {
                return [];
            }
            return $rev->refundDeltas($ids);
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** 冲正聚合里某桶（deal/bind）的整数分合计；指定商户无键时回退累加全部同桶 */
    private function bucketSum(?array $rd, string $bucket, int $merId = 0): int
    {
        if (!$rd) {
            return 0;
        }
        $map = (array)($rd['merchant'] ?? []);
        if ($merId > 0 && array_key_exists($merId . '|' . $bucket, $map)) {
            return (int)$map[$merId . '|' . $bucket];
        }
        $sum = 0;
        foreach ($map as $key => $v) {
            if (substr((string)$key, -strlen('|' . $bucket)) === '|' . $bucket) {
                $sum += (int)$v;
            }
        }
        return $sum;
    }
}
