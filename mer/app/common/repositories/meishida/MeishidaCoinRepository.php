<?php
// +----------------------------------------------------------------------
// | 每食达二开：金币体系 G0（规则与接口，D-711 / D-712 / D-714）
// | 口径：
// |   1) 100 金币 = ¥1，金币只用于站内下单抵扣，不可提现；
// |   2) 滚动 90 天过期，先到期先扣；
// |   3) 签到 7 日递增、任务每日限次、签到/任务均按 uid+date 幂等；
// |   4) 抽奖今天抽、次日可领，7 天未领作废；
// |   5) 消费返币进入待领取池，7 天内领取，逾期作废。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use app\common\model\store\coupon\StoreCoupon;
use app\common\repositories\store\coupon\StoreCouponRepository;
use app\common\repositories\user\UserBillRepository;
use think\exception\ValidateException;
use think\facade\Db;

class MeishidaCoinRepository
{
    const ACCOUNT = 'meishida_coin_account';
    const FLOW = 'meishida_coin_flow';
    const SIGN = 'meishida_coin_sign';
    const TASK = 'meishida_coin_task';
    const TASK_LOG = 'meishida_coin_task_log';
    const COUPON = 'meishida_coin_coupon';
    const COUPON_LOG = 'meishida_coin_coupon_log';
    const LOTTERY = 'meishida_coin_lottery';

    const RATIO = 100;
    const EXPIRE_DAYS = 90;
    const SIGN_REWARDS = [20, 30, 40, 50, 60, 80, 150];
    const LOTTERY_MIN = 10;
    const LOTTERY_MAX = 50;

    public function config(): array
    {
        return [
            'ratio' => self::RATIO,
            'ratio_text' => '100 金币 = ¥1',
            'expire_days' => self::EXPIRE_DAYS,
            'sign_rewards' => self::SIGN_REWARDS,
            'lottery' => ['min' => self::LOTTERY_MIN, 'max' => self::LOTTERY_MAX, 'delay_hours' => 24, 'expire_days' => 7],
            'rules' => [
                '金币只用于站内下单抵扣，不可提现',
                '金币滚动 90 天有效，到期先扣最早获得的部分',
                '签到与任务按自然日计算，每日限次',
                '抽奖当日抽取、次日可领，7 天内未领作废'
            ]
        ];
    }

    public function account(int $uid): array
    {
        $this->expireCoins($uid);
        $this->expireLottery($uid);
        $row = Db::name(self::ACCOUNT)->where('uid', $uid)->find();
        if (!$row) {
            Db::name(self::ACCOUNT)->insert([
                'uid' => $uid, 'balance' => 0, 'pending' => 0,
                'total_earn' => 0, 'total_consume' => 0, 'update_time' => date('Y-m-d H:i:s')
            ]);
            $row = Db::name(self::ACCOUNT)->where('uid', $uid)->find();
        }
        $pending = (int)Db::name(self::FLOW)->where('uid', $uid)->where('type', 'earn')
            ->where('scene', 'rebate')->where('status', 0)->where('expire_at', '>', date('Y-m-d H:i:s'))->sum('amount');
        if ((int)$row['pending'] !== $pending) {
            Db::name(self::ACCOUNT)->where('uid', $uid)->update(['pending' => $pending, 'update_time' => date('Y-m-d H:i:s')]);
            $row['pending'] = $pending;
        }
        return [
            'balance' => (int)$row['balance'],
            'pending' => (int)$row['pending'],
            'total_earn' => (int)$row['total_earn'],
            'total_consume' => (int)$row['total_consume'],
            'yuan' => number_format((int)$row['balance'] / self::RATIO, 2, '.', '')
        ];
    }

    public function summary(int $uid): array
    {
        $acc = $this->account($uid);
        $today = date('Y-m-d 00:00:00');
        $month = date('Y-m-01 00:00:00');
        $todayEarn = (int)Db::name(self::FLOW)->where('uid', $uid)->where('type', 'earn')
            ->where('status', 1)->where('create_time', '>=', $today)->sum('amount');
        $todayCost = (int)Db::name(self::FLOW)->where('uid', $uid)->where('type', 'consume')
            ->where('create_time', '>=', $today)->sum('amount');
        $monthEarn = (int)Db::name(self::FLOW)->where('uid', $uid)->where('type', 'earn')
            ->where('status', 1)->where('create_time', '>=', $month)->sum('amount');
        return array_merge($acc, [
            'today_earn' => $todayEarn,
            'today_consume' => $todayCost,
            'month_earn' => $monthEarn,
            'signed_today' => (bool)Db::name(self::SIGN)->where('uid', $uid)->where('date', date('Y-m-d'))->find()
        ]);
    }

    public function flow(int $uid, int $page, int $limit): array
    {
        $this->expireCoins($uid);
        $q = Db::name(self::FLOW)->where('uid', $uid)->whereIn('status', [0, 1, 2]);
        $count = (clone $q)->count();
        $list = $q->order('flow_id desc')->page($page, $limit)
            ->field('flow_id,type,scene,amount,balance_after,remark,status,expire_at,create_time')->select()->toArray();
        foreach ($list as &$it) {
            $it['amount'] = (int)$it['amount'];
            $it['balance_after'] = (int)$it['balance_after'];
            $it['status_text'] = (int)$it['status'] === 0 ? '待领取' : ((int)$it['status'] === 2 ? '已过期' : '已入账');
        }
        unset($it);
        return compact('count', 'list');
    }

    /** 入账（幂等：uid+scene+ref） */
    public function credit(int $uid, int $amount, string $scene, string $ref, string $remark): array
    {
        $amount = (int)$amount;
        if ($amount <= 0) throw new ValidateException('金币数量不合法');
        return Db::transaction(function () use ($uid, $amount, $scene, $ref, $remark) {
            if ($ref !== '' && Db::name(self::FLOW)->where('uid', $uid)->where('scene', $scene)->where('ref', $ref)->find()) {
                return ['duplicated' => true, 'balance' => (int)Db::name(self::ACCOUNT)->where('uid', $uid)->value('balance')];
            }
            return $this->creditInternal($uid, $amount, $scene, $ref, $remark);
        });
    }

    private function creditInternal(int $uid, int $amount, string $scene, string $ref, string $remark): array
    {
        $acc = $this->ensureAccount($uid);
        $balance = (int)$acc['balance'] + $amount;
        $now = date('Y-m-d H:i:s');
        Db::name(self::FLOW)->insert([
            'uid' => $uid, 'type' => 'earn', 'scene' => $scene, 'amount' => $amount, 'remain' => $amount,
            'balance_after' => $balance, 'ref' => $ref, 'remark' => $remark, 'status' => 1,
            'expire_at' => date('Y-m-d H:i:s', strtotime('+' . self::EXPIRE_DAYS . ' days')), 'create_time' => $now
        ]);
        Db::name(self::ACCOUNT)->where('uid', $uid)->update([
            'balance' => $balance, 'total_earn' => (int)$acc['total_earn'] + $amount, 'update_time' => $now
        ]);
        $userBalance = (int)Db::name('user')->where('uid', $uid)->value('integral') + $amount;
        Db::name('user')->where('uid', $uid)->inc('integral', $amount)->update();
        app()->make(UserBillRepository::class)->incBill($uid, 'integral', 'sys_inc', [
            'link_id' => 0, 'status' => 1, 'title' => '金币收入',
            'number' => $amount, 'mark' => $remark, 'balance' => $userBalance
        ]);
        return ['balance' => $balance, 'amount' => $amount];
    }

    /** 扣减（先到期先扣） */
    public function debit(int $uid, int $amount, string $scene, string $ref, string $remark): array
    {
        $amount = (int)$amount;
        if ($amount <= 0) throw new ValidateException('金币数量不合法');
        return Db::transaction(function () use ($uid, $amount, $scene, $ref, $remark) {
            return $this->debitInternal($uid, $amount, $scene, $ref, $remark);
        });
    }

    private function debitInternal(int $uid, int $amount, string $scene, string $ref, string $remark): array
    {
        $this->expireCoins($uid);
        $acc = $this->ensureAccount($uid);
        if ((int)$acc['balance'] < $amount) throw new ValidateException('金币不足');
        $left = $amount;
        $batches = Db::name(self::FLOW)->where('uid', $uid)->where('type', 'earn')->where('status', 1)
            ->where('remain', '>', 0)->order('expire_at asc, flow_id asc')->select()->toArray();
        foreach ($batches as $b) {
            if ($left <= 0) break;
            $use = min($left, (int)$b['remain']);
            Db::name(self::FLOW)->where('flow_id', $b['flow_id'])->dec('remain', $use)->update();
            $left -= $use;
        }
        $balance = (int)$acc['balance'] - $amount;
        $now = date('Y-m-d H:i:s');
        Db::name(self::FLOW)->insert([
            'uid' => $uid, 'type' => 'consume', 'scene' => $scene, 'amount' => $amount, 'remain' => 0,
            'balance_after' => $balance, 'ref' => $ref, 'remark' => $remark, 'status' => 1,
            'expire_at' => null, 'create_time' => $now
        ]);
        Db::name(self::ACCOUNT)->where('uid', $uid)->update([
            'balance' => $balance, 'total_consume' => (int)$acc['total_consume'] + $amount, 'update_time' => $now
        ]);
        $userBalance = (int)Db::name('user')->where('uid', $uid)->value('integral') - $amount;
        Db::name('user')->where('uid', $uid)->where('integral', '>=', $amount)->dec('integral', $amount)->update();
        app()->make(UserBillRepository::class)->decBill($uid, 'integral', 'sys_dec', [
            'link_id' => 0, 'status' => 1, 'title' => '金币支出',
            'number' => $amount, 'mark' => $remark, 'balance' => $userBalance
        ]);
        return ['balance' => $balance];
    }

    /** 90 天过期：把过期批次置无效并扣减余额 */
    public function expireCoins(int $uid): int
    {
        $now = date('Y-m-d H:i:s');
        $rows = Db::name(self::FLOW)->where('uid', $uid)->where('type', 'earn')->where('status', 1)
            ->where('remain', '>', 0)->where('expire_at', '<', $now)->select()->toArray();
        if (!$rows) return 0;
        $total = 0;
        foreach ($rows as $r) {
            $total += (int)$r['remain'];
            Db::name(self::FLOW)->where('flow_id', $r['flow_id'])->update(['remain' => 0, 'status' => 2]);
        }
        $acc = $this->ensureAccount($uid);
        $balance = max(0, (int)$acc['balance'] - $total);
        Db::name(self::ACCOUNT)->where('uid', $uid)->update(['balance' => $balance, 'update_time' => $now]);
        if ($total > 0) {
            Db::name('user')->where('uid', $uid)->where('integral', '>=', $total)->dec('integral', $total)->update();
            Db::name(self::FLOW)->insert([
                'uid' => $uid, 'type' => 'consume', 'scene' => 'expire', 'amount' => $total, 'remain' => 0,
                'balance_after' => $balance, 'ref' => date('YmdHis'), 'remark' => '金币过期', 'status' => 1,
                'expire_at' => null, 'create_time' => $now
            ]);
        }
        return $total;
    }

    public function sign(int $uid): array
    {
        $today = date('Y-m-d');
        if (Db::name(self::SIGN)->where('uid', $uid)->where('date', $today)->find()) {
            throw new ValidateException('今天已经签过了');
        }
        $yesterday = date('Y-m-d', strtotime('-1 day'));
        $y = Db::name(self::SIGN)->where('uid', $uid)->where('date', $yesterday)->find();
        $streak = $y ? ((int)$y['streak'] + 1) : 1;
        $idx = min($streak, 7) - 1;
        $reward = self::SIGN_REWARDS[$idx];
        return Db::transaction(function () use ($uid, $today, $streak, $reward) {
            Db::name(self::SIGN)->insert([
                'uid' => $uid, 'date' => $today, 'streak' => $streak, 'reward' => $reward,
                'create_time' => date('Y-m-d H:i:s')
            ]);
            $r = $this->creditInternal($uid, $reward, 'sign', $today, '签到第 ' . $streak . ' 天');
            return ['streak' => $streak, 'reward' => $reward, 'balance' => $r['balance']];
        });
    }

    public function signBoard(int $uid): array
    {
        $today = date('Y-m-d');
        $signed = [];
        for ($i = 0; $i < 7; $i++) {
            $d = date('Y-m-d', strtotime('-' . $i . ' day'));
            if (Db::name(self::SIGN)->where('uid', $uid)->where('date', $d)->find()) $signed[] = $d;
        }
        $days = [];
        for ($i = 0; $i < 7; $i++) {
            $days[] = [
                'day' => $i + 1,
                'reward' => self::SIGN_REWARDS[$i],
                'done' => in_array(date('Y-m-d', strtotime('-' . (6 - $i) . ' day')), $signed, true),
                'today' => date('Y-m-d', strtotime('-' . (6 - $i) . ' day')) === $today
            ];
        }
        return ['days' => $days, 'streak' => count($signed), 'signed_today' => in_array($today, $signed, true)];
    }

    public function tasks(int $uid): array
    {
        $today = date('Y-m-d');
        $tasks = Db::name(self::TASK)->where('status', 1)->order('sort asc, task_id asc')->select()->toArray();
        $logs = Db::name(self::TASK_LOG)->where('uid', $uid)->where('date', $today)->field('task_id,COUNT(*) c')
            ->group('task_id')->select()->toArray();
        $doneMap = array_column($logs, 'c', 'task_id');
        $out = [];
        foreach ($tasks as $t) {
            $done = (int)($doneMap[$t['task_id']] ?? 0);
            $limit = max(1, (int)$t['limit_daily']);
            $out[] = [
                'task_id' => (int)$t['task_id'],
                'title' => (string)$t['title'],
                'description' => (string)$t['description'],
                'reward' => (int)$t['reward'],
                'limit_daily' => $limit,
                'done_count' => $done,
                'claimable' => $done < $limit
            ];
        }
        return ['list' => $out];
    }

    public function claimTask(int $uid, int $taskId): array
    {
        $today = date('Y-m-d');
        return Db::transaction(function () use ($uid, $taskId, $today) {
            $task = Db::name(self::TASK)->where('task_id', $taskId)->where('status', 1)->find();
            if (!$task) throw new ValidateException('任务不存在');
            $done = (int)Db::name(self::TASK_LOG)->where('uid', $uid)->where('task_id', $taskId)->where('date', $today)->count();
            if ($done >= max(1, (int)$task['limit_daily'])) throw new ValidateException('今日已完成');
            Db::name(self::TASK_LOG)->insert([
                'uid' => $uid, 'task_id' => $taskId, 'date' => $today, 'reward' => (int)$task['reward'],
                'create_time' => date('Y-m-d H:i:s')
            ]);
            $r = $this->creditInternal($uid, (int)$task['reward'], 'task',
                'task:' . $taskId . ':' . $today . ':' . ($done + 1), '任务：' . $task['title']);
            return ['reward' => (int)$task['reward'], 'balance' => $r['balance']];
        });
    }

    public function coupons(int $uid): array
    {
        $now = date('Y-m-d H:i:s');
        $today = date('Y-m-d');
        $list = Db::name(self::COUPON)->where('status', 1)->where('stock', '>', 0)
            ->where(function ($q) use ($now) {
                $q->whereNull('start_time')->whereOr('start_time', '<=', $now);
            })->where(function ($q) use ($now) {
                $q->whereNull('end_time')->whereOr('end_time', '>=', $now);
            })->order('sort asc, coupon_id asc')->select()->toArray();
        $exchanged = Db::name(self::COUPON_LOG)->where('uid', $uid)->where('date', $today)->column('coupon_id');
        $out = [];
        foreach ($list as $c) {
            $out[] = [
                'coupon_id' => (int)$c['coupon_id'],
                'title' => (string)$c['title'],
                'amount' => (string)$c['amount'],
                'threshold' => (string)$c['threshold'],
                'cost' => (int)$c['cost'],
                'rate_label' => (string)$c['rate_label'],
                'stock' => (int)$c['stock'],
                'exchanged_today' => in_array($c['coupon_id'], $exchanged, true)
            ];
        }
        return ['list' => $out];
    }

    public function exchangeCoupon(int $uid, int $couponId): array
    {
        $today = date('Y-m-d');
        return Db::transaction(function () use ($uid, $couponId, $today) {
            $c = Db::name(self::COUPON)->where('coupon_id', $couponId)->where('status', 1)->lock(true)->find();
            if (!$c) throw new ValidateException('权益不存在或已下架');
            if ((int)$c['stock'] <= 0) throw new ValidateException('该券已兑完');
            if (Db::name(self::COUPON_LOG)->where('uid', $uid)->where('coupon_id', $couponId)->where('date', $today)->find()) {
                throw new ValidateException('今日已兑换该券');
            }
            $this->debitInternal($uid, (int)$c['cost'], 'coupon', 'coupon:' . $couponId . ':' . $today, '兑换：' . $c['title']);
            $affected = Db::name(self::COUPON)->where('coupon_id', $couponId)->where('stock', '>', 0)->dec('stock', 1)->update();
            if (!$affected) throw new ValidateException('该券已兑完');
            $storeCouponId = $this->issueCoupon($uid, $c);
            Db::name(self::COUPON_LOG)->insert([
                'uid' => $uid, 'coupon_id' => $couponId, 'cost' => (int)$c['cost'], 'date' => $today,
                'store_coupon_id' => $storeCouponId, 'create_time' => date('Y-m-d H:i:s')
            ]);
            return ['coupon_id' => $couponId, 'store_coupon_id' => $storeCouponId, 'title' => $c['title']];
        });
    }

    /** 发平台券（type=10，mer_id=0），复用积分兑换同款做法 */
    private function issueCoupon(int $uid, array $c): int
    {
        $now = time();
        $days = 7;
        $couponId = (int)Db::name('store_coupon')->insertGetId([
            'mer_id' => 0, 'is_timeout' => 0,
            'start_time' => date('Y-m-d H:i:s', $now),
            'end_time' => date('Y-m-d H:i:s', $now + $days * 86400),
            'is_limited' => 1, 'total_count' => 1, 'remain_count' => 1,
            'send_type' => 0, 'full_reduction' => 0,
            'title' => '金币兑换-' . $c['title'] . '-' . $uid,
            'coupon_price' => number_format((float)$c['amount'], 2, '.', ''),
            'use_min_price' => number_format((float)$c['threshold'], 2, '.', ''),
            'coupon_type' => 0, 'coupon_time' => $days, 'use_start_time' => null, 'use_end_time' => null,
            'sort' => 1, 'status' => 1, 'type' => 10, 'is_del' => 0,
            'create_time' => date('Y-m-d H:i:s', $now)
        ]);
        $coupon = StoreCoupon::find($couponId);
        if (!$coupon) throw new ValidateException('券创建失败');
        app()->make(StoreCouponRepository::class)->sendCoupon($coupon, $uid, 'send');
        return $couponId;
    }

    public function lotteryInfo(int $uid): array
    {
        $today = date('Y-m-d');
        $this->expireLottery($uid);
        $todayRow = Db::name(self::LOTTERY)->where('uid', $uid)->where('date', $today)->find();
        $pending = Db::name(self::LOTTERY)->where('uid', $uid)->where('status', 'locked')
            ->where('date', '<', $today)->where('expire_at', '>', date('Y-m-d H:i:s'))
            ->order('lottery_id asc')->select()->toArray();
        $history = Db::name(self::LOTTERY)->where('uid', $uid)->order('lottery_id desc')->limit(10)->select()->toArray();
        return [
            'today' => $todayRow
                ? ['drawn' => true, 'amount' => (int)$todayRow['amount'], 'status' => (string)$todayRow['status']]
                : ['drawn' => false, 'amount' => 0, 'status' => ''],
            'pending' => array_map(function ($r) {
                return [
                    'id' => (int)$r['lottery_id'],
                    'amount' => (int)$r['amount'],
                    'date' => (string)$r['date'],
                    'expire' => substr((string)$r['expire_at'], 0, 10)
                ];
            }, $pending),
            'history' => array_map(function ($r) {
                return [
                    'id' => (int)$r['lottery_id'],
                    'date' => (string)$r['date'],
                    'amount' => (int)$r['amount'],
                    'status' => (string)$r['status']
                ];
            }, $history)
        ];
    }

    public function lotteryDraw(int $uid): array
    {
        $today = date('Y-m-d');
        if (Db::name(self::LOTTERY)->where('uid', $uid)->where('date', $today)->find()) {
            throw new ValidateException('今天已经抽过了，明天再来');
        }
        $amount = mt_rand(self::LOTTERY_MIN, self::LOTTERY_MAX);
        Db::name(self::LOTTERY)->insert([
            'uid' => $uid, 'date' => $today, 'amount' => $amount, 'status' => 'locked',
            'prize_name' => $amount . ' 金币',
            'expire_at' => date('Y-m-d H:i:s', strtotime('+7 days')),
            'create_time' => date('Y-m-d H:i:s')
        ]);
        return ['amount' => $amount, 'status' => 'locked', 'tip' => '明天可领取，7 天内有效'];
    }

    public function lotteryRedeem(int $uid): array
    {
        $now = date('Y-m-d H:i:s');
        $today = date('Y-m-d');
        $row = Db::name(self::LOTTERY)->where('uid', $uid)->where('status', 'locked')
            ->where('date', '<', $today)->where('expire_at', '>', $now)
            ->order('lottery_id asc')->find();
        if (!$row) throw new ValidateException('暂无可领取的抽奖');
        $r = $this->credit($uid, (int)$row['amount'], 'lottery', 'lottery:' . $row['lottery_id'], '抽奖领取');
        Db::name(self::LOTTERY)->where('lottery_id', $row['lottery_id'])->update([
            'status' => 'redeemed', 'redeem_time' => $now
        ]);
        return ['amount' => (int)$row['amount'], 'balance' => $r['balance']];
    }

    private function expireLottery(int $uid): void
    {
        Db::name(self::LOTTERY)->where('uid', $uid)->where('status', 'locked')
            ->where('expire_at', '<', date('Y-m-d H:i:s'))->update(['status' => 'expired']);
    }

    public function addRebate(int $uid, int $orderId, int $amount): void
    {
        $amount = (int)$amount;
        if ($amount <= 0) return;
        Db::transaction(function () use ($uid, $orderId, $amount) {
            if (Db::name(self::FLOW)->where('uid', $uid)->where('scene', 'rebate')->where('ref', 'order:' . $orderId)->find()) return;
            $acc = $this->ensureAccount($uid);
            Db::name(self::FLOW)->insert([
                'uid' => $uid, 'type' => 'earn', 'scene' => 'rebate', 'amount' => $amount, 'remain' => 0,
                'balance_after' => (int)$acc['balance'], 'ref' => 'order:' . $orderId, 'remark' => '消费返币待领取',
                'status' => 0, 'expire_at' => date('Y-m-d H:i:s', strtotime('+7 days')),
                'create_time' => date('Y-m-d H:i:s')
            ]);
            Db::name(self::ACCOUNT)->where('uid', $uid)->update([
                'pending' => (int)$acc['pending'] + $amount, 'update_time' => date('Y-m-d H:i:s')
            ]);
        });
    }

    public function claimRebate(int $uid): array
    {
        $now = date('Y-m-d H:i:s');
        $row = Db::name(self::FLOW)->where('uid', $uid)->where('scene', 'rebate')->where('status', 0)
            ->where('expire_at', '>', $now)->order('flow_id asc')->find();
        if (!$row) throw new ValidateException('暂无可领取的返币');
        return Db::transaction(function () use ($uid, $row) {
            $amount = (int)$row['amount'];
            $acc = $this->ensureAccount($uid);
            $balance = (int)$acc['balance'] + $amount;
            Db::name(self::FLOW)->where('flow_id', $row['flow_id'])->update([
                'status' => 1, 'remain' => $amount, 'balance_after' => $balance,
                'expire_at' => date('Y-m-d H:i:s', strtotime('+' . self::EXPIRE_DAYS . ' days'))
            ]);
            Db::name(self::ACCOUNT)->where('uid', $uid)->update([
                'balance' => $balance,
                'pending' => max(0, (int)$acc['pending'] - $amount),
                'total_earn' => (int)$acc['total_earn'] + $amount,
                'update_time' => date('Y-m-d H:i:s')
            ]);
            $userBalance = (int)Db::name('user')->where('uid', $uid)->value('integral') + $amount;
            Db::name('user')->where('uid', $uid)->inc('integral', $amount)->update();
            app()->make(UserBillRepository::class)->incBill($uid, 'integral', 'sys_inc', [
                'link_id' => 0, 'status' => 1, 'title' => '消费返币',
                'number' => $amount, 'mark' => '消费返币', 'balance' => $userBalance
            ]);
            return ['amount' => $amount, 'balance' => $balance];
        });
    }

    private function ensureAccount(int $uid): array
    {
        $row = Db::name(self::ACCOUNT)->where('uid', $uid)->find();
        if ($row) return $row;
        Db::name(self::ACCOUNT)->insert([
            'uid' => $uid, 'balance' => 0, 'pending' => 0, 'total_earn' => 0, 'total_consume' => 0,
            'update_time' => date('Y-m-d H:i:s')
        ]);
        return Db::name(self::ACCOUNT)->where('uid', $uid)->find();
    }
}
