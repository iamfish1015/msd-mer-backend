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

        // 两线口径（fix wave 1 W1-C）：周批包含「成交商户腿」与「联盟绑定商户 50% 腿」。
        //   规则（写入文档）：每张快照按主体拆腿——
        //     · 自然单 / 历史快照：成交商户得 merchant_amount（主腿，未入批 status=1&&batch_id=0 才处理，保持旧口径）；
        //     · 联盟内单：成交商户得 deal_merchant 10%（主腿，负责把快照置 status=2/batch_id）；
        //                 绑定商户得 bind_merchant 50%（绑定腿，进 bind_mer_id 商户自己的周批，
        //                 batch_order.share_role='bind'，不抢快照归属；自店 bind=deal 时两腿合并入同一商户批）。
        //   口径与 SettleBillRepository::subjectsOf() 的主体份额一致（按快照 cents 取分）。
        $query = Db::name(self::PROFIT)
            ->whereIn('status', [1, 2])
            ->where('create_time', '>=', $start . ' 00:00:00')
            ->where('create_time', '<=', $end . ' 23:59:59');
        // P0-3：测试单不进入周结算批次（商户结算单）
        TestDataIsolationService::excludeTestOrders($query, 'order_id', self::PROFIT);
        if ($merId > 0) {
            $query->where(function ($q) use ($merId) {
                $q->where('mer_id', $merId)->whereOr('bind_mer_id', $merId);
            });
        }
        $rows = $query->order('id asc')->select()->toArray();

        // 部分退款（未达全额、快照 status 仍 1/2）冲正段：按对象段计入周批商户/平台/角色净额
        // 冲正读异常/表不可用 → 记 degraded: refund_deltas_read_failed（不静默）
        $batchDegraded = [];
        $refundDeltas = $this->loadRefundDeltas($rows, $batchDegraded);
        $byMer = [];
        foreach ($rows as $row) {
            $this->collectLegs($row, $byMer, $merId, $refundDeltas);
        }
        if (!$byMer) {
            return ['week_no' => $weekNo, 'period_start' => $start, 'period_end' => $end,
                'created' => 0, 'skipped' => 0, 'orders' => 0, 'batches' => [], 'reason' => 'no_profit',
                'degraded' => array_values(array_unique($batchDegraded))];
        }

        $created = 0;
        $skipped = 0;
        $orderCount = 0;
        $batches = [];
        $now = date('Y-m-d H:i:s');

        foreach ($byMer as $mid => $legMap) {
            $exists = Db::name(self::BATCH)->where('week_no', $weekNo)->where('mer_id', $mid)->find();
            if ($exists) {
                $skipped++;
                $batches[] = ['mer_id' => $mid, 'batch_id' => (int)$exists['batch_id'],
                    'batch_no' => $exists['batch_no'], 'status' => 'exists'];
                continue;
            }
            $items = array_values($legMap);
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
                foreach ($items as $leg) {
                    $item = $leg['row'];
                    if (!empty($leg['claim'])) {
                        $profitIds[] = (int)$item['id'];
                    }
                    $insert = [
                        'batch_id' => $batchId,
                        'profit_id' => (int)$item['id'],
                        'order_id' => (int)$item['order_id'],
                        'group_order_id' => (int)$item['group_order_id'],
                        'mer_id' => $mid,
                        'buyer_uid' => (int)$item['buyer_uid'],
                        'settle_amount' => (float)$leg['settle_amount'],
                        'profit_amount' => (float)$leg['profit_amount'],
                        'merchant_amount' => round((int)$leg['cents'] / 100, 2),
                        'platform_amount' => round((float)$leg['platform_amount'], 2),
                        'role_amount' => round((float)$leg['role_amount'], 2),
                        'distribute_json' => (string)$item['distribute_json'],
                        'create_time' => $now,
                    ];
                    if ($this->hasShareRoleColumn()) {
                        $insert['share_role'] = (string)$leg['share_role'];
                    }
                    Db::name(self::BATCH_ORDER)->insert($insert);
                }

                if ($profitIds) {
                    Db::name(self::PROFIT)->whereIn('id', array_values(array_unique($profitIds)))->update([
                        'status' => 2,
                        'batch_id' => $batchId,
                        'batch_no' => $batchNo,
                        'update_time' => $now,
                    ]);
                }

                return $batchId;
            });

            $created++;
            $orderCount += count($items);
            $batches[] = ['mer_id' => $mid, 'mer_name' => $merName, 'batch_id' => $batchId,
                'batch_no' => $batchNo, 'status' => 'created'] + $summary;
        }

        return ['week_no' => $weekNo, 'period_start' => $start, 'period_end' => $end,
            'created' => $created, 'skipped' => $skipped, 'orders' => $orderCount,
            'batches' => $batches, 'dry_run' => $dryRun,
            'degraded' => array_values(array_unique($batchDegraded))];
    }

    /**
     * 快照 → 分腿（写入 $byMer[mid][profitId|share_role]）。
     * 金额取 distribute_json 快照分（联盟单 bind_merchant/deal_merchant cents）；旧结构按 merchant_amount 列。
     */
    private function collectLegs(array $row, array &$byMer, int $filterMer, array $refundDeltas = []): void
    {
        $dealMerId = (int)($row['mer_id'] ?? 0);
        $profitId = (int)($row['id'] ?? 0);
        if ($dealMerId <= 0 || $profitId <= 0) {
            return;
        }
        $rowStatus = (int)($row['status'] ?? 0);
        $rowBatch = (int)($row['batch_id'] ?? 0);
        $unbatched = ($rowStatus === 1 && $rowBatch === 0);
        $dist = json_decode((string)($row['distribute_json'] ?? ''), true);
        $dist = is_array($dist) ? $dist : [];
        $amt = $this->distributeAmounts($dist);
        $pl = (string)($row['profit_line'] ?? '');

        // 部分退款冲正段（负数分；无冲正 → 0）：平台 / 个人角色 / 商户段分别按冲正净额
        $rd = $refundDeltas[$profitId] ?? null;
        $platformDelta = $rd ? ((int)($rd['platform'] ?? 0)) / 100 : 0.0;
        $channelDelta = $rd ? ((int)($rd['channel'] ?? 0)) / 100 : 0.0;
        $merDelta = static function (int $mid, string $bucket) use ($rd): int {
            if (!$rd || $mid <= 0) {
                return 0;
            }
            return (int)($rd['merchant'][$mid . '|' . $bucket] ?? 0);
        };
        $netPlatform = round((float)$amt['platform'] + $platformDelta, 2);
        $netRole = round((float)$amt['role'] + $channelDelta, 2);

        if ($pl !== 'alliance') {
            // 自然单 / 历史快照：主腿（成交商户），仅未入批行进入周批（保持旧口径）
            if (!$unbatched) {
                return;
            }
            if ($filterMer > 0 && $filterMer !== $dealMerId) {
                return;
            }
            $cents = (int)round((float)($row['merchant_amount'] ?? 0) * 100) + $merDelta($dealMerId, 'deal');
            if ($rd) {
                // 部分退款后：profit_amount = 平台 + 角色 + 商户三段净额（闭合）
                $profitAmount = round($netPlatform + $netRole + $cents / 100, 2);
                $platformAmount = $netPlatform;
                $roleAmount = $netRole;
            } else {
                $profitAmount = (float)$row['profit_amount'];
                $platformAmount = (float)$amt['platform'];
                $roleAmount = (float)$amt['role'];
            }
            $byMer[$dealMerId][$profitId . '|deal'] = [
                'row' => $row,
                'share_role' => 'deal',
                'cents' => $cents,
                'settle_amount' => (float)$row['settle_amount'],
                'profit_amount' => $profitAmount,
                'platform_amount' => $platformAmount,
                'role_amount' => $roleAmount,
                'claim' => true,
            ];
            return;
        }

        // 联盟内单：从 items 取 bind_merchant / deal_merchant 快照分
        $bindMerId = (int)($row['bind_mer_id'] ?? 0);
        $bindCents = null;
        $dealCents = null;
        foreach ((array)($dist['items'] ?? []) as $it) {
            if (!is_array($it)) {
                continue;
            }
            $rk = (string)($it['role_key'] ?? '');
            $cents = isset($it['cents'])
                ? (int)$it['cents']
                : (int)round((float)($it['amount'] ?? 0) * 100);
            if ($rk === 'bind_merchant') {
                $bindCents = $cents;
                if ((int)($it['mer_id'] ?? 0) > 0) {
                    $bindMerId = (int)$it['mer_id'];
                }
            } elseif ($rk === 'deal_merchant') {
                $dealCents = $cents;
            }
        }
        if ($dealCents === null) {
            $dealCents = (int)round((float)($row['merchant_amount'] ?? 0) * 100);
        }
        if ($bindCents === null && $bindMerId > 0) {
            // 异常快照无 bind item：按 bind_rate 列向下取整兜底（不产生负值）
            $profitCents = (int)round((float)($row['profit_amount'] ?? 0) * 100);
            $bindRate = (float)($row['bind_rate'] ?? 0);
            $bindCents = $bindRate > 0 ? intdiv($profitCents * (int)round($bindRate * 100), 10000) : 0;
        }
        // 部分退款净额（无冲正时等于原快照分）
        $dealNet = (int)$dealCents + $merDelta($dealMerId, 'deal');
        $bindNet = (int)$bindCents + $merDelta($bindMerId, 'bind');

        if ($filterMer <= 0 || $filterMer === $dealMerId) {
            if ($bindMerId > 0 && $bindMerId === $dealMerId) {
                // 自店：绑定商户 = 成交商户 → 两腿合并为一条（成交商户净额 = bind + deal）；
                // 快照级字段只计一次：profit_amount = 平台 + 角色 + 商户段（闭合）
                $legCents = $bindNet + $dealNet;
                $byMer[$dealMerId][$profitId . '|deal'] = [
                    'row' => $row,
                    'share_role' => 'deal',
                    'cents' => $legCents,
                    'settle_amount' => (float)$row['settle_amount'],
                    'profit_amount' => round($netPlatform + $netRole + $legCents / 100, 2),
                    'platform_amount' => $netPlatform,
                    'role_amount' => $netRole,
                    'claim' => $unbatched,
                ];
            } else {
                // 跨店成交腿：快照级 settle 只挂成交腿；profit_amount = 平台 + 角色 + 成交商户段
                $byMer[$dealMerId][$profitId . '|deal'] = [
                    'row' => $row,
                    'share_role' => 'deal',
                    'cents' => $dealNet,
                    'settle_amount' => (float)$row['settle_amount'],
                    'profit_amount' => round($netPlatform + $netRole + $dealNet / 100, 2),
                    'platform_amount' => $netPlatform,
                    'role_amount' => $netRole,
                    'claim' => $unbatched,
                ];
            }
        }
        if ($bindMerId > 0 && $bindMerId !== $dealMerId && ($filterMer <= 0 || $filterMer === $bindMerId)) {
            // 联盟跨店绑定商户腿：不复制整单平台/角色/实付；profit_amount 只计本腿份额（= 绑定商户段净额）
            $byMer[$bindMerId][$profitId . '|bind'] = [
                'row' => $row,
                'share_role' => 'bind',
                'cents' => $bindNet,
                'settle_amount' => 0.0,
                'profit_amount' => round($bindNet / 100, 2),
                'platform_amount' => 0.0,
                'role_amount' => 0.0,
                'claim' => false,
            ];
        }
    }

    /**
     * 预取窗口内快照的退款冲正段（同 SettleBillRepository 口径）。
     * 无表/异常 → 返回空但记 degraded: refund_deltas_read_failed（不静默）。
     * @param array<int,string> $degraded
     */
    private function loadRefundDeltas(array $rows, array &$degraded = []): array
    {
        $ids = [];
        foreach ($rows as $r) {
            $pid = (int)($r['id'] ?? 0);
            if ($pid > 0) {
                $ids[] = $pid;
            }
        }
        $ids = array_values(array_unique($ids));
        if (!$ids) {
            return [];
        }
        try {
            /** @var ProfitRefundReversalRepository $rev */
            $rev = app()->make(ProfitRefundReversalRepository::class);
            if (!$rev->tableReady()) {
                $degraded[] = 'refund_deltas_read_failed';
                return [];
            }
            return $rev->refundDeltas($ids);
        } catch (\Throwable $e) {
            $degraded[] = 'refund_deltas_read_failed';
            return [];
        }
    }

    /** distribute_json → 平台 / 角色（个人）/ 商户段金额（元）；两线新结构走 distributeLegs 口径 */
    private function distributeAmounts(array $dist): array
    {
        $out = ['platform' => 0.0, 'role' => 0.0, 'bind' => 0.0, 'deal' => 0.0, 'merchant' => 0.0];
        foreach (ProfitLineRules::distributeLegs($dist) as $d) {
            $rk = (string)($d['role_key'] ?? '');
            $amount = round((float)($d['amount'] ?? 0), 2);
            if ($rk === 'platform') {
                $out['platform'] += $amount;
            } elseif ($rk === 'merchant') {
                $out['merchant'] += $amount;
            } elseif ($rk === 'bind_merchant') {
                $out['bind'] += $amount;
            } elseif ($rk === 'deal_merchant') {
                $out['deal'] += $amount;
            } elseif ($rk !== '') {
                $out['role'] += $amount;
            }
        }
        return $out;
    }

    /** batch_order.share_role 列是否已迁移（未迁移时兼容不写该列） */
    private function hasShareRoleColumn(): bool
    {
        static $cache = null;
        if ($cache !== null) return $cache;
        try {
            $conn = Db::connect();
            $fields = $conn->getTableFields($conn->getConfig('prefix') . self::BATCH_ORDER);
            $cache = is_array($fields) && in_array('share_role', $fields, true);
        } catch (\Throwable $e) {
            $cache = false;
        }
        return $cache;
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

    private function aggregate(array $legs): array
    {
        $settle = 0.0;
        $profit = 0.0;
        $merchant = 0.0;
        $platform = 0.0;
        $role = 0.0;
        foreach ($legs as $leg) {
            $settle += (float)($leg['settle_amount'] ?? 0);
            $profit += (float)($leg['profit_amount'] ?? 0);
            $merchant += round((int)($leg['cents'] ?? 0) / 100, 2);
            $platform += (float)($leg['platform_amount'] ?? 0);
            $role += (float)($leg['role_amount'] ?? 0);
        }
        return [
            'order_count' => count($legs),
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
