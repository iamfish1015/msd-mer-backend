<?php
// +----------------------------------------------------------------------
// | 每食达二开：M3 周结批次（D-628）
// | 口径：订单佣金/退款负项入统一奖励池；待结算奖励每周转可用；批次幂等。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\facade\Db;

class MeishidaSettlementRepository
{
    const BATCH = 'meishida_settle_batch';
    const REWARD = 'meishida_reward';
    const ORDER_COMMISSION = 'meishida_order_commission';

    const REWARD_COMMISSION = 3;
    const REWARD_REFUND = 6;

    /** 执行本周周结；同一 ISO 周只执行一次 */
    public function runWeekly(int $operatorId = 0): array
    {
        $switch = app()->make(MeishidaCommissionConfigRepository::class)->get('commission.switch_date');
        $switchDate = $switch ? trim((string)$switch['value']) : '';
        if ($switchDate === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $switchDate)) {
            return ['enabled' => false, 'reason' => 'switch_date_empty', 'created' => false,
                'batch_no' => '', 'batch' => null];
        }
        if (date('Y-m-d') < $switchDate) {
            return ['enabled' => false, 'reason' => 'before_switch_date', 'created' => false,
                'batch_no' => '', 'batch' => null];
        }
        $batchNo = 'W' . date('oW');
        $exists = Db::name(self::BATCH)->where('batch_no', $batchNo)->find();
        if ($exists) {
            return ['created' => false, 'batch_no' => $batchNo, 'batch' => $exists];
        }
        $stats = Db::transaction(function () use ($batchNo, $operatorId) {
            $now = date('Y-m-d H:i:s');
            $commissionCount = 0;
            $commissionAmount = 0.0;
            $refundCount = 0;
            $refundAmount = 0.0;
            $regionCount = 0;
            $regionAmount = 0.0;

            $rows = Db::name(self::ORDER_COMMISSION)->where('type', 1)
                ->where('status', 0)->order('id asc')->select()->toArray();
            foreach ($rows as $row) {
                $net = round((float)$row['fee_amount'] - (float)$row['reversed_amount'], 2);
                if ($net <= 0) {
                    Db::name(self::ORDER_COMMISSION)->where('id', $row['id'])
                        ->update(['status' => 2, 'settle_time' => $now, 'update_time' => $now]);
                    continue;
                }
                $this->reward((int)$row['uid'], $net, self::REWARD_COMMISSION, 'order_commission',
                    (int)$row['id'], '销售佣金', $now);
                Db::name(self::ORDER_COMMISSION)->where('id', $row['id'])
                    ->update(['status' => 1, 'settle_time' => $now, 'update_time' => $now]);
                $commissionCount++;
                $commissionAmount += $net;
            }

            $refunds = Db::name(self::ORDER_COMMISSION)->where('type', 3)
                ->whereIn('status', [2, 3])->order('id asc')->select()->toArray();
            foreach ($refunds as $row) {
                if ((int)$row['status'] === 2) {
                    // 待结算退款已在原佣金净额中冲减，这里只标记已处理
                    Db::name(self::ORDER_COMMISSION)->where('id', $row['id'])
                        ->update(['status' => 4, 'settle_time' => $now, 'update_time' => $now]);
                    continue;
                }
                if ((int)$row['uid'] > 0 && abs((float)$row['fee_amount']) > 0) {
                    $this->reward((int)$row['uid'], round((float)$row['fee_amount'], 2), self::REWARD_REFUND,
                        'order_commission_refund', (int)$row['id'], '退款扣回', $now);
                    $refundCount++;
                    $refundAmount += (float)$row['fee_amount'];
                }
                Db::name(self::ORDER_COMMISSION)->where('id', $row['id'])
                    ->update(['status' => 4, 'settle_time' => $now, 'update_time' => $now]);
            }

            $regions = Db::name(self::ORDER_COMMISSION)->where('type', 2)
                ->where('status', 0)->select()->toArray();
            foreach ($regions as $row) {
                Db::name(self::ORDER_COMMISSION)->where('id', $row['id'])
                    ->update(['status' => 1, 'settle_time' => $now, 'update_time' => $now]);
                $regionCount++;
                $regionAmount += (float)$row['fee_amount'];
            }

            $pending = Db::name(self::REWARD)->where('status', 0)->select()->toArray();
            $rewardCount = count($pending);
            $rewardAmount = 0.0;
            foreach ($pending as $row) $rewardAmount += (float)$row['amount'];
            if ($pending) {
                Db::name(self::REWARD)->where('status', 0)->update([
                    'status' => 1, 'batch_no' => $batchNo, 'update_time' => $now,
                ]);
            }

            $periodStart = date('Y-m-d', strtotime('monday this week'));
            $periodEnd = date('Y-m-d', strtotime($periodStart . ' +6 day'));
            $data = [
                'batch_no' => $batchNo,
                'period_start' => $periodStart,
                'period_end' => $periodEnd,
                'commission_count' => $commissionCount,
                'commission_amount' => round($commissionAmount, 2),
                'refund_count' => $refundCount,
                'refund_amount' => round($refundAmount, 2),
                'region_count' => $regionCount,
                'region_amount' => round($regionAmount, 2),
                'reward_count' => $rewardCount,
                'reward_amount' => round($rewardAmount, 2),
                'status' => 1,
                'operator_id' => $operatorId,
                'create_time' => $now,
            ];
            $id = Db::name(self::BATCH)->insertGetId($data);
            $data['batch_id'] = $id;
            return $data;
        });
        return ['created' => true, 'batch_no' => $batchNo, 'batch' => $stats];
    }

    public function batches(int $page, int $limit): array
    {
        $count = Db::name(self::BATCH)->count();
        $list = Db::name(self::BATCH)->order('batch_id desc')->page($page, $limit)->select()->toArray();
        return ['count' => $count, 'list' => $list];
    }

    public function latest(): ?array
    {
        return Db::name(self::BATCH)->order('batch_id desc')->find() ?: null;
    }

    private function reward(int $uid, float $amount, int $type, string $sourceType, int $sourceId, string $remark, string $now): void
    {
        if ($uid <= 0 || abs($amount) < 0.01) return;
        $exists = Db::name(self::REWARD)->where('source_type', $sourceType)->where('source_id', $sourceId)->find();
        if ($exists) return;
        Db::name(self::REWARD)->insert([
            'uid' => $uid,
            'related_uid' => 0,
            'type' => $type,
            'amount' => $amount,
            'status' => 0,
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'batch_no' => '',
            'remark' => $remark,
            'create_time' => $now,
            'update_time' => $now,
        ]);
    }
}
