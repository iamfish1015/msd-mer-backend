<?php
// +----------------------------------------------------------------------
// | 每食达二开：A3 订单佣金快照 + A4 退款扣回（D-627）
// | 口径：确认收货 + 7 天；一单一个获客角色；按订单快照；退款未结算取消、
// |       已结算生成下批负项；区域费与佣金同表分 type 记录。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\facade\Db;

class MeishidaOrderCommissionRepository
{
    const TABLE = 'meishida_order_commission';
    const TYPE_MARK = 0;
    const TYPE_COMMISSION = 1;
    const TYPE_REGION = 2;
    const TYPE_REFUND = 3;

    const STATUS_PENDING = 0;
    const STATUS_SETTLED = 1;
    const STATUS_CANCELLED = 2;
    const STATUS_CLAWBACK = 3;
    const STATUS_CLAWED = 4;

    const ROLE_MAP = [1 => 'promoter', 2 => 'salesperson', 3 => 'platform_distributor'];

    /** A3：扫描确认收货满 7 天订单，生成佣金/区域费快照（幂等） */
    public function settleOrders(int $limit = 200): array
    {
        $switch = app()->make(MeishidaCommissionConfigRepository::class)->get('commission.switch_date');
        $switchDate = $switch ? trim((string)$switch['value']) : '';
        if ($switchDate === '') {
            return ['enabled' => false, 'reason' => 'switch_date_empty', 'scanned' => 0,
                'commission' => 0, 'region' => 0, 'marker' => 0, 'errors' => 0];
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $switchDate)) {
            return ['enabled' => false, 'reason' => 'switch_date_invalid', 'scanned' => 0,
                'commission' => 0, 'region' => 0, 'marker' => 0, 'errors' => 0];
        }
        $cutoff = date('Y-m-d H:i:s', time() - 7 * 86400);
        $processed = Db::name(self::TABLE)->whereIn('type', [self::TYPE_MARK, self::TYPE_COMMISSION, self::TYPE_REGION])
            ->column('order_id');
        $query = Db::name('store_order')
            ->where('paid', 1)->where('is_del', 0)->where('status', '<>', -1)
            ->where('create_time', '>=', $switchDate . ' 00:00:00')
            ->whereNotNull('verify_time')->where('verify_time', '<=', $cutoff)
            ->order('order_id asc')->limit($limit);
        if ($processed) $query->whereNotIn('order_id', $processed);
        $orders = $query->select()->toArray();

        $result = ['enabled' => true, 'switch_date' => $switchDate, 'scanned' => count($orders),
            'commission' => 0, 'region' => 0, 'marker' => 0, 'errors' => 0];
        foreach ($orders as $order) {
            try {
                $one = Db::transaction(function () use ($order) {
                    return $this->settleOne($order);
                });
                $result['commission'] += $one['commission'];
                $result['region'] += $one['region'];
                $result['marker'] += $one['marker'];
            } catch (\Throwable $e) {
                $result['errors']++;
            }
        }
        return $result;
    }

    /** A4：扫描已成功退款单，未结算取消、已结算生成下批负项（幂等） */
    public function applyRefunds(int $limit = 200): array
    {
        $refunds = Db::name('store_refund_order')
            ->where('refund_type', 1)->where('status', 3)->where('is_del', 0)
            ->order('refund_order_id desc')->limit($limit)->select()->toArray();
        $result = ['scanned' => count($refunds), 'adjusted' => 0, 'skipped' => 0, 'errors' => 0];
        foreach ($refunds as $refund) {
            try {
                $n = Db::transaction(function () use ($refund) {
                    return $this->refundOne($refund);
                });
                $result['adjusted'] += $n;
                if ($n === 0) $result['skipped']++;
            } catch (\Throwable $e) {
                $result['errors']++;
            }
        }
        return $result;
    }

    /** 后台快照列表 */
    public function list(array $where, int $page, int $limit): array
    {
        $query = Db::name(self::TABLE)->alias('a')
            ->leftJoin('store_order o', 'o.order_id = a.order_id');
        if (!empty($where['order_id'])) $query->where('a.order_id', (int)$where['order_id']);
        if (isset($where['mer_id']) && $where['mer_id'] !== '') $query->where('a.mer_id', (int)$where['mer_id']);
        if (isset($where['type']) && $where['type'] !== '') $query->where('a.type', (int)$where['type']);
        if (isset($where['status']) && $where['status'] !== '') $query->where('a.status', (int)$where['status']);
        if (!empty($where['start_time'])) $query->where('a.create_time', '>=', $where['start_time']);
        if (!empty($where['end_time'])) $query->where('a.create_time', '<=', $where['end_time']);

        $count = (clone $query)->count();
        $sum = (clone $query)->sum('a.fee_amount');
        $rows = $query->field('a.*,o.order_sn,o.user_address')->order('a.id desc')
            ->page($page, $limit)->select()->toArray();
        $merIds = array_values(array_unique(array_filter(array_column($rows, 'mer_id'))));
        $merNames = $merIds ? Db::name('merchant')->whereIn('mer_id', $merIds)->column('mer_name', 'mer_id') : [];
        foreach ($rows as &$row) {
            $row['mer_name'] = $merNames[$row['mer_id']] ?? '';
        }
        return ['count' => $count, 'sum' => round((float)$sum, 2), 'list' => $rows];
    }

    /** 单订单快照：佣金 + 区域费；无结果写标记行 */
    private function settleOne(array $order): array
    {
        $orderId = (int)$order['order_id'];
        $rows = $this->commissionRows($order);
        $region = $this->regionRow($order);
        if ($region) $rows[] = $region;
        if (!$rows) {
            $this->insertIgnore([[
                'order_id' => $orderId,
                'group_order_id' => (int)$order['group_order_id'],
                'mer_id' => (int)$order['mer_id'],
                'buyer_uid' => (int)$order['uid'],
                'type' => self::TYPE_MARK,
                'role' => 'none',
                'biz_key' => 'n:' . $orderId,
                'status' => self::STATUS_CANCELLED,
                'remark' => '无可结算佣金/区域费',
                'create_time' => date('Y-m-d H:i:s'),
                'update_time' => date('Y-m-d H:i:s'),
            ]]);
            return ['commission' => 0, 'region' => 0, 'marker' => 1];
        }
        $commission = 0;
        $regionCount = 0;
        foreach ($rows as $row) {
            if ($row['type'] === self::TYPE_COMMISSION) $commission++;
            if ($row['type'] === self::TYPE_REGION) $regionCount++;
        }
        $this->insertIgnore($rows);
        return ['commission' => $commission, 'region' => $regionCount, 'marker' => 0];
    }

    private function commissionRows(array $order): array
    {
        $orderId = (int)$order['order_id'];
        $merId = (int)$order['mer_id'];
        $acqUid = (int)$order['msd_acq_uid'];
        if ($acqUid <= 0) return [];
        $promoter = Db::name('meishida_promoter')->where('uid', $acqUid)->where('status', 1)->find();
        if (!$promoter) return [];
        $role = self::ROLE_MAP[(int)$promoter['role']] ?? 'promoter';

        $details = Db::name('store_order_product')->where('order_id', $orderId)->select()->toArray();
        if (!$details) return [];
        $sumLine = array_sum(array_map(function ($d) { return (float)$d['total_price']; }, $details));
        $orderBase = $this->orderBase($order);
        $repo = app()->make(MeishidaCommissionRepository::class);
        $agg = [];
        foreach ($details as $detail) {
            $pool = $repo->resolve($merId, (int)$detail['product_id'], (string)$detail['product_sku']);
            if (!$pool || (int)$pool['status'] !== 1) continue;
            $share = null;
            foreach (($pool['shares'] ?? []) as $item) {
                if (($item['role'] ?? '') === $role) { $share = $item; break; }
            }
            if (!$share) continue;

            $qty = (int)$detail['product_num'];
            $lineTotal = (float)$detail['total_price'];
            $lineBase = $sumLine > 0 ? $orderBase * $lineTotal / $sumLine : 0;
            $poolType = (int)$pool['pool_type'];
            $comm = 0.0;
            if ($poolType === MeishidaCommissionRepository::TYPE_RATIO) {
                $comm = $lineBase * (float)$pool['rate'] * (float)$share['rate'];
            } elseif ($poolType === MeishidaCommissionRepository::TYPE_FIXED) {
                $comm = $qty * (float)$share['amount'];
            } else {
                $tier = $this->matchTier($pool['tier_json'] ?? [], $qty);
                if ($tier) {
                    if ((float)($tier['rate'] ?? 0) > 0) {
                        $comm = $lineBase * (float)$tier['rate'] * (float)$share['rate'];
                    } elseif ((float)($tier['fixed'] ?? 0) > 0) {
                        $comm = $qty * (float)$tier['fixed'] * ((float)$share['amount'] > 0 ? 1 : (float)$share['rate']);
                    }
                }
            }
            $comm = round($comm, 2);
            if ($comm <= 0) continue;
            $key = (int)$pool['pool_id'] . '|' . $role;
            if (!isset($agg[$key])) {
                $agg[$key] = [
                    'pool_id' => (int)$pool['pool_id'],
                    'role' => $role,
                    'base' => 0.0,
                    'qty' => 0,
                    'comm' => 0.0,
                    'rate' => (float)$share['rate'],
                    'fixed' => (float)$share['amount'],
                ];
            }
            $agg[$key]['base'] += $lineBase;
            $agg[$key]['qty'] += $qty;
            $agg[$key]['comm'] += $comm;
        }

        $rows = [];
        $now = date('Y-m-d H:i:s');
        foreach ($agg as $item) {
            $rows[] = [
                'order_id' => $orderId,
                'group_order_id' => (int)$order['group_order_id'],
                'mer_id' => $merId,
                'buyer_uid' => (int)$order['uid'],
                'type' => self::TYPE_COMMISSION,
                'role' => $item['role'],
                'uid' => $acqUid,
                'pool_id' => $item['pool_id'],
                'base_amount' => round($item['base'], 2),
                'quantity' => $item['qty'],
                'rate' => round($item['rate'], 4),
                'fixed_amount' => round($item['fixed'], 4),
                'fee_amount' => round($item['comm'], 2),
                'status' => self::STATUS_PENDING,
                'biz_key' => 'c:' . $orderId . ':' . $item['pool_id'] . ':' . $item['role'],
                'remark' => '订单佣金快照',
                'create_time' => $now,
                'update_time' => $now,
            ];
        }
        return $rows;
    }

    private function regionRow(array $order): ?array
    {
        $base = $this->orderBase($order);
        if ($base <= 0) return null;
        $region = app()->make(MeishidaRegionFeeRepository::class)
            ->resolve((int)$order['mer_id'], (string)$order['user_address'], $base, (int)$order['total_num']);
        if (!$region || (float)$region['fee_amount'] <= 0) return null;
        $now = date('Y-m-d H:i:s');
        return [
            'order_id' => (int)$order['order_id'],
            'group_order_id' => (int)$order['group_order_id'],
            'mer_id' => (int)$order['mer_id'],
            'buyer_uid' => (int)$order['uid'],
            'type' => self::TYPE_REGION,
            'role' => 'region',
            'uid' => 0,
            'region_level' => $region['level'],
            'region_name' => $region['region_name'],
            'plan' => $region['plan'],
            'base_amount' => round($base, 2),
            'quantity' => (int)$order['total_num'],
            'rate' => $region['fee_type'] === 'ratio' ? round((float)$region['value'], 4) : 0,
            'fixed_amount' => $region['fee_type'] === 'ratio' ? 0 : round((float)$region['value'], 4),
            'fee_amount' => round((float)$region['fee_amount'], 2),
            'bearer' => $region['bearer'],
            'status' => self::STATUS_PENDING,
            'biz_key' => 'r:' . (int)$order['order_id'],
            'remark' => '区域服务费快照',
            'create_time' => $now,
            'update_time' => $now,
        ];
    }

    /** A4 单退款单处理，返回新增调整行数 */
    private function refundOne(array $refund): int
    {
        $orderId = (int)$refund['order_id'];
        $refundId = (int)$refund['refund_order_id'];
        $order = Db::name('store_order')->where('order_id', $orderId)->find();
        if (!$order) return 0;
        $rows = Db::name(self::TABLE)->where('order_id', $orderId)
            ->whereIn('type', [self::TYPE_COMMISSION, self::TYPE_REGION])->select()->toArray();
        if (!$rows) return 0;

        $goodsRefund = max(0, (float)$refund['refund_price'] - (float)$refund['refund_postage']);
        $goodsPaid = max(0.01, (float)$order['pay_price'] - (float)$order['pay_postage']);
        $ratio = min(1, $goodsRefund / $goodsPaid);
        if ($ratio <= 0) return 0;

        $created = 0;
        $now = date('Y-m-d H:i:s');
        foreach ($rows as $row) {
            $rowType = (int)$row['type'];
            $status = (int)$row['status'];
            if (!in_array($status, [self::STATUS_PENDING, self::STATUS_SETTLED], true)) continue;
            $key = 'cr:' . $orderId . ':' . $refundId . ':' . (int)$row['id'];
            if (Db::name(self::TABLE)->where('biz_key', $key)->find()) continue;
            $remaining = round((float)$row['fee_amount'] - (float)$row['reversed_amount'], 2);
            if ($remaining <= 0.001) continue;
            $amount = min(round((float)$row['fee_amount'] * $ratio, 2), $remaining);
            if ($amount <= 0) continue;
            $adjStatus = $status === self::STATUS_SETTLED ? self::STATUS_CLAWBACK : self::STATUS_CANCELLED;
            Db::name(self::TABLE)->insert([
                'order_id' => $orderId,
                'group_order_id' => (int)$row['group_order_id'],
                'mer_id' => (int)$row['mer_id'],
                'buyer_uid' => (int)$row['buyer_uid'],
                'type' => self::TYPE_REFUND,
                'role' => $row['role'],
                'uid' => (int)$row['uid'],
                'pool_id' => (int)$row['pool_id'],
                'region_level' => $row['region_level'],
                'region_name' => $row['region_name'],
                'plan' => $row['plan'],
                'fee_amount' => -$amount,
                'reversed_amount' => 0,
                'bearer' => $row['bearer'],
                'status' => $adjStatus,
                'refund_order_id' => $refundId,
                'biz_key' => $key,
                'remark' => $adjStatus === self::STATUS_CLAWBACK ? '退款扣回（下批）' : '退款取消',
                'create_time' => $now,
                'update_time' => $now,
            ]);
            $newReversed = round((float)$row['reversed_amount'] + $amount, 2);
            $update = ['reversed_amount' => $newReversed, 'update_time' => $now];
            if ($status === self::STATUS_PENDING && $newReversed >= (float)$row['fee_amount'] - 0.01) {
                $update['status'] = self::STATUS_CANCELLED;
            }
            Db::name(self::TABLE)->where('id', (int)$row['id'])->update($update);
            $created++;
        }
        return $created;
    }

    private function matchTier($tiers, int $qty): ?array
    {
        if (!is_array($tiers)) return null;
        foreach ($tiers as $tier) {
            $min = (int)($tier['min'] ?? 0);
            $max = (int)($tier['max'] ?? 0);
            if ($qty >= $min && $qty <= $max) return $tier;
        }
        return null;
    }

    private function orderBase(array $order): float
    {
        return max(0, round((float)$order['pay_price'] - (float)$order['pay_postage'], 2));
    }

    private function insertIgnore(array $rows): void
    {
        foreach ($rows as $row) {
            try {
                Db::name(self::TABLE)->insert($row);
            } catch (\Throwable $e) {
                $msg = $e->getMessage();
                // 只忽略唯一键冲突，其他 SQL 错误必须暴露
                if (strpos($msg, 'Duplicate') === false && strpos($msg, '1062') === false) throw $e;
            }
        }
    }
}
