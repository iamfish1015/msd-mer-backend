<?php
// +----------------------------------------------------------------------
// | 每食达二开：天天抽红包 R1（D-744）
// | 口径：每日免费 1 次；签到 / 完善资料 / 当天下单 各 +1 次，每日最多 3 次
// | 奖品：站内金币（100 金币 = ¥1），不发实物、不发券
// | 预算：每日金币预算 50,000（¥500），超预算自动降档，不出现负数
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use app\common\repositories\user\UserRepository;
use think\exception\ValidateException;
use think\facade\Db;

class MeishidaRedpacketRepository
{
    const PRIZE = 'meishida_redpacket_prize';
    const LOG = 'meishida_redpacket_log';
    const FREE_TIMES = 1;
    const MAX_TIMES = 3;
    const DAY_COIN_BUDGET = 50000;

    public function info(int $uid): array
    {
        $day = date('Y-m-d');
        $used = $this->usedToday($uid, $day);
        $tasks = $this->tasks($uid);
        $allowed = $this->allowedTimes($tasks);
        $records = Db::name(self::LOG)->where('uid', $uid)->order('log_id desc')->limit(10)
            ->field('log_id,prize_name,amount,create_time')->select()->toArray();
        return [
            'left' => max(0, $allowed - $used),
            'used' => $used,
            'allowed' => $allowed,
            'max' => self::MAX_TIMES,
            'tasks' => $tasks,
            'records' => array_map(function ($r) {
                return [
                    'id' => (int)$r['log_id'],
                    'name' => (string)$r['prize_name'],
                    'amount' => (int)$r['amount'],
                    'time' => substr((string)$r['create_time'], 5, 11)
                ];
            }, $records),
            'budget_left' => $this->budgetLeft($day)
        ];
    }

    public function draw(int $uid): array
    {
        $day = date('Y-m-d');
        return Db::transaction(function () use ($uid, $day) {
            $used = $this->usedToday($uid, $day);
            $tasks = $this->tasks($uid);
            if ($used >= $this->allowedTimes($tasks)) {
                throw new ValidateException('今日次数已用完');
            }

            $hit = $this->pick($day);
            if (!$hit) throw new ValidateException('奖品已抽完，明天再来');

            $amount = (int)$hit['amount'];
            if ($hit['prize_type'] === 'integral' && $amount > 0) {
                $user = Db::name('user')->where('uid', $uid)->field('integral')->find();
                $balance = (int)($user['integral'] ?? 0) + $amount;
                app()->make(UserRepository::class)->incIntegral($uid, $amount, '天天抽红包', 'integral/sys_inc', [
                    'status' => 1,
                    'mark' => '天天抽红包,获得金币' . $amount,
                    'number' => $amount,
                    'balance' => $balance
                ]);
            }
            if ((int)$hit['stock'] > 0) {
                Db::name(self::PRIZE)->where('prize_id', $hit['prize_id'])->dec('stock')->update();
            }
            Db::name(self::LOG)->insert([
                'uid' => $uid,
                'prize_id' => (int)$hit['prize_id'],
                'prize_name' => (string)$hit['name'],
                'prize_type' => (string)$hit['prize_type'],
                'amount' => $amount,
                'day' => $day,
                'create_time' => date('Y-m-d H:i:s')
            ]);

            return [
                'prize' => ['name' => (string)$hit['name'], 'amount' => $amount, 'type' => (string)$hit['prize_type']],
                'left' => max(0, $this->allowedTimes($this->tasks($uid)) - $used - 1)
            ];
        });
    }

    private function usedToday(int $uid, string $day): int
    {
        return (int)Db::name(self::LOG)->where('uid', $uid)->where('day', $day)->count();
    }

    private function budgetLeft(string $day): int
    {
        $granted = (int)Db::name(self::LOG)->where('day', $day)->where('prize_type', 'integral')->sum('amount');
        return max(0, self::DAY_COIN_BUDGET - $granted);
    }

    private function pick(string $day): array
    {
        $prizes = Db::name(self::PRIZE)->where('status', 1)->order('sort asc, prize_id asc')->select()->toArray();
        $budget = $this->budgetLeft($day);
        $pool = [];
        foreach ($prizes as $p) {
            if ((int)$p['stock'] === 0) continue;
            if ($p['prize_type'] === 'integral' && (int)$p['amount'] > $budget) continue;
            $pool[] = $p;
        }
        if (!$pool) return [];
        $total = 0;
        foreach ($pool as $p) $total += max(1, (int)$p['weight']);
        $r = mt_rand(1, $total);
        $hit = $pool[count($pool) - 1];
        foreach ($pool as $p) {
            $r -= max(1, (int)$p['weight']);
            if ($r <= 0) { $hit = $p; break; }
        }
        return $hit;
    }

    private function allowedTimes(array $tasks): int
    {
        $done = 0;
        foreach ($tasks as $t) if (!empty($t['done'])) $done++;
        return min(self::MAX_TIMES, self::FREE_TIMES + $done);
    }

    private function tasks(int $uid): array
    {
        $day = date('Y-m-d');
        $signed = (int)Db::name('user_sign')->where('uid', $uid)
            ->where('create_time', '>=', $day . ' 00:00:00')->count() > 0;
        $user = Db::name('user')->where('uid', $uid)->field('nickname,avatar')->find() ?: [];
        $profile = trim((string)($user['nickname'] ?? '')) !== '' && trim((string)($user['avatar'] ?? '')) !== '';
        $ordered = (int)Db::name('store_order')->where('uid', $uid)->where('paid', 1)
            ->where('pay_time', '>=', $day . ' 00:00:00')->count() > 0;
        return [
            ['k' => 'sign', 'name' => '每日签到', 'desc' => '签到即得 1 次', 'done' => $signed, 'btn' => '去签到'],
            ['k' => 'profile', 'name' => '完善资料', 'desc' => '补全头像与昵称', 'done' => $profile, 'btn' => '去完善'],
            ['k' => 'order', 'name' => '当天下单', 'desc' => '下单后自动 +1 次', 'done' => $ordered, 'btn' => '去下单']
        ];
    }
}
