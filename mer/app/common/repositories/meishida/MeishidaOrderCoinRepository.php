<?php
// +----------------------------------------------------------------------
// | 每食达二开：B1 金币订单抵扣 / 消费返币（D-764）
// | 口径（2026-11-30 拍板）：
// |   1) 抵扣上限 = 货款（不含运费）的 50%，100 金币起、100 步进；
// |   2) 返币 = 确认收货后实付货款的 1%，7 天待领；
// |   3) 秒杀/拼团/预售不允许抵扣；
// |   4) 已领返币遇到退款：扣回余额，不足部分记冲正；
// |   5) 所有动作幂等：唯一键 group_order_id + 金币流水 ref + 状态判断。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Cache;
use think\facade\Db;

class MeishidaOrderCoinRepository
{
    const TABLE = 'meishida_order_coin';
    const RATE = 100;          // 100 金币 = ¥1
    const MAX_RATIO = 0.5;     // 货款 50%
    const REBATE_RATE = 0.01;  // 实付货款 1%
    const MIN_COINS = 100;     // ¥1 起
    const STEP = 100;          // 100 金币步进

    public function preview(int $uid, int $groupId): array
    {
        $group = $this->group($uid, $groupId);
        $amounts = $this->amounts($groupId, (float)$group['total_price']);
        $row = Db::name(self::TABLE)->where('group_order_id', $groupId)->find();
        $balance = (int)app(MeishidaCoinRepository::class)->account($uid)['balance'];
        $block = $this->hasActivity($groupId);
        $max = $block ? 0 : $this->maxCoins($amounts['goods'], $balance);
        $pay = (float)$group['pay_price'];
        return [
            'switch' => 1,
            'group_order_id' => $groupId,
            'balance' => $balance,
            'rate' => self::RATE,
            'goods_amount' => number_format($amounts['goods'], 2, '.', ''),
            'freight' => number_format($amounts['freight'], 2, '.', ''),
            'max_deduct_coins' => $max,
            'max_deduct_yuan' => number_format($max / self::RATE, 2, '.', ''),
            'min_coins' => self::MIN_COINS,
            'step' => self::STEP,
            'pay_price' => number_format($pay, 2, '.', ''),
            'pay_price_after' => number_format(max(0.01, $pay - $max / self::RATE), 2, '.', ''),
            'deducted' => $row ? (int)$row['deduct_coins'] : 0,
            'deduct_status' => $row ? (int)$row['deduct_status'] : 0,
            'activity_block' => $block
        ];
    }

    public function deduct(int $uid, int $groupId, int $coins): array
    {
        if ($coins < self::MIN_COINS || $coins % self::STEP !== 0) {
            throw new ValidateException('请按 ' . self::STEP . ' 金币的整数倍抵扣，最低 ' . self::MIN_COINS);
        }
        $this->lock($uid, $groupId);
        try {
            return Db::transaction(function () use ($uid, $groupId, $coins) {
                $group = Db::name('store_group_order')->where('group_order_id', $groupId)->lock(true)->find();
                if (!$group || (int)$group['uid'] !== $uid) throw new ValidateException('订单不可抵扣');
                if ((int)$group['paid'] !== 0 || (int)$group['is_del'] !== 0) throw new ValidateException('订单不可抵扣');
                if ($this->hasActivity($groupId)) throw new ValidateException('活动订单暂不支持金币抵扣');
                $row = Db::name(self::TABLE)->where('group_order_id', $groupId)->lock(true)->find();
                if ($row && (int)$row['deduct_coins'] > 0) throw new ValidateException('订单已抵扣，请勿重复提交');
                $amounts = $this->amounts($groupId, (float)$group['total_price']);
                $balance = (int)app(MeishidaCoinRepository::class)->account($uid)['balance'];
                $max = $this->maxCoins($amounts['goods'], $balance);
                if ($coins > $max) throw new ValidateException('超过可抵扣上限');
                if ($balance < $coins) throw new ValidateException('金币不足');
                $yuan = $coins / self::RATE;
                $pay = (float)$group['pay_price'];
                if ($pay - $yuan < 0.01) throw new ValidateException('超过可抵扣上限');

                app(MeishidaCoinRepository::class)->debit(
                    $uid, $coins, 'order_deduct', 'order_deduct:' . $groupId, '订单抵扣'
                );
                $alloc = $this->allocate($groupId, $amounts['goods'], $yuan);
                Db::name('store_group_order')->where('group_order_id', $groupId)->update(['pay_price' => $pay - $yuan]);
                $now = date('Y-m-d H:i:s');
                Db::name(self::TABLE)->insert([
                    'uid' => $uid,
                    'group_order_id' => $groupId,
                    'order_sn' => (string)($group['order_sn'] ?? ''),
                    'goods_amount' => $amounts['goods'],
                    'freight_amount' => $amounts['freight'],
                    'deduct_coins' => $coins,
                    'deduct_yuan' => $yuan,
                    'deduct_status' => 1,
                    'pay_price_before' => $pay,
                    'pay_price_after' => $pay - $yuan,
                    'alloc' => json_encode($alloc, JSON_UNESCAPED_UNICODE),
                    'rebate_coins' => 0,
                    'rebate_status' => 0,
                    'rebate_flow_id' => 0,
                    'create_time' => $now,
                    'update_time' => $now
                ]);
                return [
                    'group_order_id' => $groupId,
                    'deduct_coins' => $coins,
                    'deduct_yuan' => number_format($yuan, 2, '.', ''),
                    'pay_price' => number_format($pay - $yuan, 2, '.', ''),
                    'balance' => $balance - $coins
                ];
            });
        } finally {
            $this->unlock($uid, $groupId);
        }
    }

    /** 确认收货：写消费返币（7 天待领），对未抵扣订单同样生效 */
    public function onTake(int $groupId): void
    {
        $group = Db::name('store_group_order')->where('group_order_id', $groupId)->find();
        if (!$group || (int)$group['paid'] !== 1) return;
        $row = Db::name(self::TABLE)->where('group_order_id', $groupId)->find();
        if ($row && (int)$row['rebate_status'] !== 0) return;
        $amounts = $this->amounts($groupId, (float)$group['total_price']);
        $paidGoods = max(0, (float)$group['pay_price'] - $amounts['freight']);
        $coins = (int)floor($paidGoods * self::REBATE_RATE * self::RATE);
        if ($coins <= 0) return;
        app(MeishidaCoinRepository::class)->addRebate((int)$group['uid'], $groupId, $coins);
        $flow = Db::name('meishida_coin_flow')->where('uid', (int)$group['uid'])
            ->where('scene', 'rebate')->where('ref', 'order:' . $groupId)->find();
        $now = date('Y-m-d H:i:s');
        if ($row) {
            Db::name(self::TABLE)->where('id', $row['id'])->update([
                'rebate_coins' => $coins,
                'rebate_status' => 1,
                'rebate_flow_id' => $flow ? (int)$flow['flow_id'] : 0,
                'update_time' => $now
            ]);
        } else {
            Db::name(self::TABLE)->insert([
                'uid' => (int)$group['uid'],
                'group_order_id' => $groupId,
                'order_sn' => '',
                'goods_amount' => $amounts['goods'],
                'freight_amount' => $amounts['freight'],
                'deduct_coins' => 0,
                'deduct_yuan' => 0,
                'deduct_status' => 0,
                'pay_price_before' => (float)$group['pay_price'],
                'pay_price_after' => (float)$group['pay_price'],
                'alloc' => '',
                'rebate_coins' => $coins,
                'rebate_status' => 1,
                'rebate_flow_id' => $flow ? (int)$flow['flow_id'] : 0,
                'create_time' => $now,
                'update_time' => $now
            ]);
        }
    }

    /** 取消未支付订单：退回抵扣金币 */
    public function onCancel(int $groupId): void
    {
        $this->refundDeduct($groupId, '取消订单退回');
    }

    /** 整单退款：退回抵扣金币 + 撤销/冲正返币 */
    public function onRefundAll(int $groupId): void
    {
        $this->refundDeduct($groupId, '订单退款退回');
        $this->reverseRebate($groupId);
    }

    public function status(int $uid, int $groupId): array
    {
        $row = Db::name(self::TABLE)->where('uid', $uid)->where('group_order_id', $groupId)->find();
        return $row ?: [];
    }

    /** 订单列表批量状态 */
    public function batch(int $uid, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids) return [];
        $rows = Db::name(self::TABLE)->where('uid', $uid)->whereIn('group_order_id', $ids)
            ->field('group_order_id,deduct_coins,deduct_yuan,deduct_status,rebate_coins,rebate_status')
            ->select()->toArray();
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'group_order_id' => (int)$r['group_order_id'],
                'deduct_coins' => (int)$r['deduct_coins'],
                'deduct_yuan' => number_format((float)$r['deduct_yuan'], 2, '.', ''),
                'deduct_status' => (int)$r['deduct_status'],
                'rebate_coins' => (int)$r['rebate_coins'],
                'rebate_status' => (int)$r['rebate_status']
            ];
        }
        return $out;
    }

    private function refundDeduct(int $groupId, string $remark): void
    {
        $row = Db::name(self::TABLE)->where('group_order_id', $groupId)->find();
        if (!$row || (int)$row['deduct_coins'] <= 0 || (int)$row['deduct_status'] === 3) return;
        Db::transaction(function () use ($row, $groupId, $remark) {
            app(MeishidaCoinRepository::class)->credit(
                (int)$row['uid'], (int)$row['deduct_coins'], 'order_refund',
                'order_refund:' . $groupId, $remark
            );
            Db::name(self::TABLE)->where('id', $row['id'])->update([
                'deduct_status' => 3, 'update_time' => date('Y-m-d H:i:s')
            ]);
        });
    }

    private function reverseRebate(int $groupId): void
    {
        $row = Db::name(self::TABLE)->where('group_order_id', $groupId)->find();
        if (!$row) return;
        $status = (int)$row['rebate_status'];
        if ($status === 1) {
            if ((int)$row['rebate_flow_id'] > 0) {
                $flow = Db::name('meishida_coin_flow')->where('flow_id', (int)$row['rebate_flow_id'])->find();
                if ($flow && (int)$flow['status'] === 0) {
                    Db::name('meishida_coin_flow')->where('flow_id', $flow['flow_id'])->update(['status' => 2]);
                    Db::name('meishida_coin_account')->where('uid', (int)$row['uid'])
                        ->where('pending', '>=', (int)$row['rebate_coins'])
                        ->dec('pending', (int)$row['rebate_coins'])->update();
                }
            }
            Db::name(self::TABLE)->where('id', $row['id'])->update([
                'rebate_status' => 3, 'update_time' => date('Y-m-d H:i:s')
            ]);
            return;
        }
        if ($status === 2) {
            $balance = (int)app(MeishidaCoinRepository::class)->account((int)$row['uid'])['balance'];
            $back = min($balance, (int)$row['rebate_coins']);
            if ($back > 0) {
                app(MeishidaCoinRepository::class)->debit(
                    (int)$row['uid'], $back, 'order_rebate_reverse',
                    'order_rebate_reverse:' . $groupId, '退款冲正返币'
                );
            }
            Db::name(self::TABLE)->where('id', $row['id'])->update([
                'rebate_status' => 4, 'update_time' => date('Y-m-d H:i:s')
            ]);
        }
    }

    private function group(int $uid, int $groupId): array
    {
        $group = Db::name('store_group_order')->where('group_order_id', $groupId)->find();
        if (!$group || (int)$group['uid'] !== $uid) throw new ValidateException('订单不存在');
        if ((int)$group['paid'] !== 0 || (int)$group['is_del'] !== 0) throw new ValidateException('订单已支付或已关闭');
        return $group;
    }

    private function amounts(int $groupId, float $fallbackGoods): array
    {
        $orders = Db::name('store_order')->where('group_order_id', $groupId)->select()->toArray();
        $goods = 0.0;
        $freight = 0.0;
        foreach ($orders as $o) {
            $pay = (float)$o['pay_price'];
            $post = (float)$o['pay_postage'];
            $goods += max(0, $pay - $post);
            $freight += $post;
        }
        if ($goods <= 0) $goods = max(0, $fallbackGoods);
        return ['goods' => $goods, 'freight' => $freight];
    }

    private function hasActivity(int $groupId): bool
    {
        $types = Db::name('store_order')->where('group_order_id', $groupId)->column('activity_type');
        foreach ($types as $t) {
            if ((int)$t > 0) return true;
        }
        return false;
    }

    private function maxCoins(float $goods, int $balance): int    {
        $max = (int)floor($goods * self::MAX_RATIO * self::RATE);
        $max = (int)floor($max / self::STEP) * self::STEP;
        return max(0, min($max, $balance));
    }

    private function allocate(int $groupId, float $goods, float $yuan): array
    {
        $orders = Db::name('store_order')->where('group_order_id', $groupId)->order('order_id asc')->select()->toArray();
        if (!$orders) throw new ValidateException('订单不可抵扣');
        $alloc = [];
        $left = $yuan;
        $count = count($orders);
        foreach ($orders as $i => $o) {
            $g = max(0, (float)$o['pay_price'] - (float)$o['pay_postage']);
            $part = ($i === $count - 1) ? $left : round($yuan * ($goods > 0 ? $g / $goods : 0), 2);
            $part = min($part, $left);
            $new = max(0.01, (float)$o['pay_price'] - $part);
            Db::name('store_order')->where('order_id', $o['order_id'])->update(['pay_price' => $new]);
            $alloc[] = ['order_id' => (int)$o['order_id'], 'deduct_yuan' => number_format($part, 2, '.', '')];
            $left = round($left - $part, 2);
        }
        return $alloc;
    }

    private function lock(int $uid, int $groupId): void
    {
        $key = 'msd_order_coin_' . $uid . '_' . $groupId;
        try {
            $redis = Cache::store('redis')->handler();
            $ok = $redis->set($key, 1, ['nx', 'ex' => 5]);
            if (!$ok) throw new ValidateException('操作太快，请稍后再试');
        } catch (ValidateException $e) {
            throw $e;
        } catch (\Throwable $e) {
        }
    }

    private function unlock(int $uid, int $groupId): void
    {
        try {
            Cache::store('redis')->handler()->del('msd_order_coin_' . $uid . '_' . $groupId);
        } catch (\Throwable $e) {
        }
    }
}
