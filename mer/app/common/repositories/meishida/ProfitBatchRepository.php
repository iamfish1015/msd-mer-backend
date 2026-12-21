<?php

// +----------------------------------------------------------------------
// | 每食达：分润周结算批次 + 商户结算单
// | 口径：按自然周（周一-周日）汇总 order_profit 待结算快照，逐商户生成批次
// | 2026-12-12 商户销售员提成：批次新增 4 列（提成扣减/上期结转/商户净留/结转下期），
// |   staff_commission_amount = 本周生效（available_date 落在本周、status 1/2）的销售员提成合计；
// |   merchant_net_amount = merchant_amount − staff_commission_amount + carry_in_amount（负数结转下期）。
// |   提成行按 available_date 归属批次并回写 staff_commission.batch_id，便于下钻对账。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\facade\Db;
use app\common\services\meishida\TestDataIsolationService;

class ProfitBatchRepository
{
    const BATCH = 'meishida_profit_batch';
    const BATCH_ORDER = 'meishida_profit_batch_order';
    const PROFIT = 'meishida_order_profit';
    const COMMISSION = 'meishida_staff_commission';
    const COMMISSION_STATUS_AVAILABLE = 1;
    const COMMISSION_STATUS_WITHDRAWN = 2;

    /**
     * 执行周结；默认结算上一自然周
     * @param string $weekNo 例如 202649，为空取上一周
     * @param int $merId 0=全部商户
     * @param int $operatorId
     * @param bool $dryRun
     */
    public function runWeekly(string $weekNo = '', int $merId = 0, int $operatorId = 0, bool $dryRun = false): array
    {
        [$weekNo, $start, $end] = $this->period($weekNo);

        $query = Db::name(self::PROFIT)
            ->where('status', 1)
            ->where('batch_id', 0)
            ->where('create_time', '>=', $start . ' 00:00:00')
            ->where('create_time', '<=', $end . ' 23:59:59');
        // P0-3：测试单不进入周结算批次（商户结算单）
        TestDataIsolationService::excludeTestOrders($query, 'order_id', self::PROFIT);
        if ($merId > 0) $query->where('mer_id', $merId);
        $rows = $query->order('id asc')->select()->toArray();

        if (!$rows) {
            return ['week_no' => $weekNo, 'period_start' => $start, 'period_end' => $end,
                'created' => 0, 'skipped' => 0, 'orders' => 0, 'batches' => [], 'reason' => 'no_profit'];
        }

        $byMer = [];
        foreach ($rows as $row) $byMer[(int)$row['mer_id']][] = $row;

        $created = 0;
        $skipped = 0;
        $orderCount = 0;
        $batches = [];
        $now = date('Y-m-d H:i:s');

        foreach ($byMer as $mid => $items) {
            $exists = Db::name(self::BATCH)->where('week_no', $weekNo)->where('mer_id', $mid)->find();
            if ($exists) {
                $skipped++;
                $batches[] = ['mer_id' => $mid, 'batch_id' => (int)$exists['batch_id'],
                    'batch_no' => $exists['batch_no'], 'status' => 'exists'];
                continue;
            }

            $merName = (string)(Db::name('merchant')->where('mer_id', $mid)->value('mer_name') ?: '');
            $summary = $this->aggregate($items);
            // 商户销售员提成扣减（available_date 归属本批周期；已提现(status=2)同样由商户留存承担）
            $deduction = $this->commissionDeduction($mid, $start, $end);
            $carryIn = $this->previousCarryOut($mid);
            $net = $this->netAmount((float)$summary['merchant_amount'], (float)$deduction['amount'], $carryIn);
            $summary['staff_commission_amount'] = round((float)$deduction['amount'], 2);
            $summary['staff_commission_count'] = count($deduction['ids']);
            $summary['carry_in_amount'] = round($carryIn, 2);
            $summary['merchant_net_amount'] = $net['net'];
            $summary['carry_out_amount'] = $net['carry_out'];
            if ($dryRun) {
                $created++;
                $orderCount += count($items);
                $batches[] = ['mer_id' => $mid, 'mer_name' => $merName, 'status' => 'dry_run'] + $summary;
                continue;
            }

            $batchNo = $weekNo . '-M' . $mid;
            $batchId = Db::transaction(function () use ($weekNo, $start, $end, $mid, $merName, $batchNo, $items, $summary, $deduction, $operatorId, $now) {
                $row = [
                    'batch_no' => $batchNo,
                    'week_no' => $weekNo,
                    'period_start' => $start,
                    'period_end' => $end,
                    'mer_id' => $mid,
                    'mer_name' => $merName,
                    'order_count' => $summary['order_count'],
                    'settle_amount' => $summary['settle_amount'],
                    'profit_amount' => $summary['profit_amount'],
                    'merchant_amount' => $summary['merchant_amount'],
                    'platform_amount' => $summary['platform_amount'],
                    'role_amount' => $summary['role_amount'],
                    'status' => 1,
                    'operator_id' => $operatorId,
                    'create_time' => $now,
                    'update_time' => $now,
                ];
                if ($this->hasCommissionColumns()) {
                    $row['staff_commission_amount'] = $summary['staff_commission_amount'];
                    $row['carry_in_amount'] = $summary['carry_in_amount'];
                    $row['merchant_net_amount'] = $summary['merchant_net_amount'];
                    $row['carry_out_amount'] = $summary['carry_out_amount'];
                }
                $batchId = (int)Db::name(self::BATCH)->insertGetId($row);

                // 提成行归属批次（下钻/对账用；条件更新 batch_id=0，避免并发生成时重复归属）
                if (!empty($deduction['ids'])) {
                    Db::name(self::COMMISSION)->whereIn('id', $deduction['ids'])
                        ->where('batch_id', 0)->update([
                            'batch_id' => $batchId,
                            'update_time' => $now,
                        ]);
                }

                $profitIds = [];
                foreach ($items as $item) {
                    $profitIds[] = (int)$item['id'];
                    $dist = json_decode((string)$item['distribute_json'], true);
                    $dist = is_array($dist) ? $dist : [];
                    $roleAmount = 0.0;
                    $platformAmount = 0.0;
                    foreach ($dist as $d) {
                        $amount = round((float)($d['amount'] ?? 0), 2);
                        $roleAmount += $amount;
                        if ((string)($d['role_key'] ?? '') === 'platform') $platformAmount += $amount;
                    }
                    Db::name(self::BATCH_ORDER)->insert([
                        'batch_id' => $batchId,
                        'profit_id' => (int)$item['id'],
                        'order_id' => (int)$item['order_id'],
                        'group_order_id' => (int)$item['group_order_id'],
                        'mer_id' => $mid,
                        'buyer_uid' => (int)$item['buyer_uid'],
                        'settle_amount' => (float)$item['settle_amount'],
                        'profit_amount' => (float)$item['profit_amount'],
                        'merchant_amount' => (float)$item['merchant_amount'],
                        'platform_amount' => round($platformAmount, 2),
                        'role_amount' => round($roleAmount, 2),
                        'distribute_json' => (string)$item['distribute_json'],
                        'create_time' => $now,
                    ]);
                }

                Db::name(self::PROFIT)->whereIn('id', $profitIds)->update([
                    'status' => 2,
                    'batch_id' => $batchId,
                    'batch_no' => $batchNo,
                    'update_time' => $now,
                ]);

                return $batchId;
            });

            $created++;
            $orderCount += count($items);
            $batches[] = ['mer_id' => $mid, 'mer_name' => $merName, 'batch_id' => $batchId,
                'batch_no' => $batchNo, 'status' => 'created'] + $summary;
        }

        return ['week_no' => $weekNo, 'period_start' => $start, 'period_end' => $end,
            'created' => $created, 'skipped' => $skipped, 'orders' => $orderCount,
            'batches' => $batches, 'dry_run' => $dryRun];
    }

    public function batches(int $merId, int $page, int $limit, string $weekNo = ''): array
    {
        $query = Db::name(self::BATCH);
        if ($merId > 0) $query->where('mer_id', $merId);
        if ($weekNo !== '') $query->where('week_no', $weekNo);
        $count = (clone $query)->count();
        $list = $query->order('batch_id desc')->page($page, $limit)->select()->toArray();
        return ['count' => $count, 'list' => $list];
    }

    public function detail(int $batchId, int $merId = 0): ?array
    {
        $batch = Db::name(self::BATCH)->where('batch_id', $batchId)->find();
        if (!$batch) return null;
        if ($merId > 0 && (int)$batch['mer_id'] !== $merId) return null;

        $orders = Db::name(self::BATCH_ORDER)->alias('bo')
            ->leftJoin('store_order o', 'o.order_id = bo.order_id')
            ->where('bo.batch_id', $batchId)
            // P0-3：测试单不出现在结算单明细（防御性；历史批次也过滤）
            ->whereNotIn('bo.order_id', TestDataIsolationService::testOrderIds() ?: [0])
            ->field('bo.*,o.order_sn,o.pay_price,o.pay_postage,o.pay_time')
            ->order('bo.id asc')
            ->select()->toArray();

        // 销售员提成明细（按 available_date 归属本批次；供结算单详情下钻）
        $staffCommissions = Db::name(self::COMMISSION)->alias('k')
            ->leftJoin('user u', 'u.uid = k.staff_uid')
            ->where('k.batch_id', $batchId)
            ->whereNotIn('k.order_id', TestDataIsolationService::testOrderIds() ?: [0])
            ->field('k.id,k.mer_id,k.staff_uid,k.order_id,k.order_sn,k.profit_amount,k.merchant_amount,'
                . 'k.rate,k.amount,k.status,k.available_date,k.settle_time,u.nickname,u.phone')
            ->order('k.id asc')->select()->toArray();
        $staffCommissionAmount = 0.0;
        foreach ($staffCommissions as &$item) {
            $item['amount'] = round((float)$item['amount'], 2);
            $staffCommissionAmount += (float)$item['amount'];
        }
        unset($item);

        $summary = [
            'merchant_amount' => round((float)($batch['merchant_amount'] ?? 0), 2),
            'staff_commission_amount' => round((float)($batch['staff_commission_amount'] ?? $staffCommissionAmount), 2),
            'carry_in_amount' => round((float)($batch['carry_in_amount'] ?? 0), 2),
            'merchant_net_amount' => round((float)($batch['merchant_net_amount'] ?? 0), 2),
            'carry_out_amount' => round((float)($batch['carry_out_amount'] ?? 0), 2),
            'staff_commission_count' => count($staffCommissions),
        ];
        return ['batch' => $batch, 'orders' => $orders, 'staff_commissions' => $staffCommissions, 'summary' => $summary];
    }

    public function confirm(int $batchId, int $operatorId = 0): bool
    {
        $batch = Db::name(self::BATCH)->where('batch_id', $batchId)->find();
        if (!$batch) return false;
        Db::name(self::BATCH)->where('batch_id', $batchId)->update([
            'status' => 2, 'update_time' => date('Y-m-d H:i:s'),
        ]);
        // step4：批次确认即把角色分润落到收益账户（幂等，可重复调用）
        app()->make(RoleIncomeRepository::class)->creditBatch($batchId);
        return true;
    }

    private function aggregate(array $items): array
    {
        $settle = 0.0;
        $profit = 0.0;
        $merchant = 0.0;
        $platform = 0.0;
        $role = 0.0;
        foreach ($items as $item) {
            $settle += (float)$item['settle_amount'];
            $profit += (float)$item['profit_amount'];
            $merchant += (float)$item['merchant_amount'];
            $dist = json_decode((string)$item['distribute_json'], true);
            $dist = is_array($dist) ? $dist : [];
            foreach ($dist as $d) {
                $amount = (float)($d['amount'] ?? 0);
                $role += $amount;
                if ((string)($d['role_key'] ?? '') === 'platform') $platform += $amount;
            }
        }
        return [
            'order_count' => count($items),
            'settle_amount' => round($settle, 2),
            'profit_amount' => round($profit, 2),
            'merchant_amount' => round($merchant, 2),
            'platform_amount' => round($platform, 2),
            'role_amount' => round($role, 2),
        ];
    }

    /**
     * 本周应扣减的销售员提成（available_date 落在本周期、状态为可提现/已提现）
     * @return array{amount:float,ids:array}
     */
    private function commissionDeduction(int $merId, string $start, string $end): array
    {
        try {
            $rows = Db::name(self::COMMISSION)
                ->where('mer_id', $merId)
                ->whereIn('status', [self::COMMISSION_STATUS_AVAILABLE, self::COMMISSION_STATUS_WITHDRAWN])
                ->where('available_date', '>=', $start)
                ->where('available_date', '<=', $end)
                ->field('id,amount')->select()->toArray();
        } catch (\Throwable $e) {
            return ['amount' => 0.0, 'ids' => []];
        }
        $amount = 0.0;
        $ids = [];
        foreach ($rows as $row) {
            $amount += (float)$row['amount'];
            $ids[] = (int)$row['id'];
        }
        return ['amount' => round($amount, 2), 'ids' => $ids];
    }

    /** 上期结转（carry_out_amount 为负数=本期需抵扣；列缺失时返回 0） */
    private function previousCarryOut(int $merId): float
    {
        if (!$this->hasCommissionColumns()) return 0.0;
        try {
            $value = Db::name(self::BATCH)->where('mer_id', $merId)
                ->order('batch_id desc')->value('carry_out_amount');
            return round((float)$value, 2);
        } catch (\Throwable $e) {
            return 0.0;
        }
    }

    /**
     * 商户净留：net = 留存 − 本期提成 + 上期结转；不足时净留记 0，差额外结转下期（负数）
     * @return array{net:float,carry_out:float}
     */
    private function netAmount(float $merchantAmount, float $commissionAmount, float $carryIn): array
    {
        $net = round($merchantAmount - $commissionAmount + $carryIn, 2);
        $carryOut = 0.0;
        if ($net < 0) {
            $carryOut = $net;
            $net = 0.0;
        }
        return ['net' => $net, 'carry_out' => round($carryOut, 2)];
    }

    /** 结算单 4 个提成列是否已迁移（部署顺序容错：未 ALTER 时只跳过列写入，不阻断周结） */
    private function hasCommissionColumns(): bool
    {
        static $cache = null;
        if ($cache !== null) return $cache;
        try {
            $conn = Db::connect();
            $fields = $conn->getTableFields($conn->getConfig('prefix') . self::BATCH);
            // getTableFields() 返回字段名列表（array_keys 结果），不是关联数组
            $cache = is_array($fields) && in_array('staff_commission_amount', $fields, true);
        } catch (\Throwable $e) {
            $cache = false;
        }
        return $cache;
    }

    /** @return array [week_no, start, end] */
    private function period(string $weekNo): array
    {
        $weekNo = strtoupper(trim($weekNo));
        // 兼容 2026W49 与 202649 两种写法
        if (preg_match('/^(\d{4})W?(\d{1,2})$/', $weekNo, $m)) {
            $year = (int)$m[1];
            $week = (int)$m[2];
            $d = new \DateTime();
            $d->setISODate($year, $week, 1);
            $start = $d->format('Y-m-d');
            $end = date('Y-m-d', strtotime($start . ' +6 day'));
            return [sprintf('%04dW%02d', $year, $week), $start, $end];
        }

        $monday = date('Y-m-d', strtotime('monday last week'));
        $d = new \DateTime($monday);
        $canonical = sprintf('%04dW%02d', (int)$d->format('o'), (int)$d->format('W'));
        $end = date('Y-m-d', strtotime($monday . ' +6 day'));
        return [$canonical, $monday, $end];
    }
}
