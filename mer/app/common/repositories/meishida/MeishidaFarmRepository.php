<?php
// +----------------------------------------------------------------------
// | 每食达二开：达达冰雪家园 M3（后端状态机）
// | 口径：
// |   1) 1 块地、1 株作物、5 阶段（播种/发芽/抽枝/挂果/成熟）；
// |   2) 进度只信服务端，前端只渲染；阶段按 grow_at 时间推进；
// |   3) 浇水每日免费 3 次，用完后 20 金币/次，加速 2 小时；
// |   4) 施肥 50 金币/次，加速 24 小时；每日上限 5 次；
// |   5) 收获按权重抽奖，金币走 MeishidaCoinRepository 入账；收获后自动种下一季；
// |   6) 所有写操作：Redis 短锁 + DB 行锁 + 事务；收获后 stage 重置，重复调用自然失败。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Cache;
use think\facade\Db;

class MeishidaFarmRepository
{
    const PLOT = 'meishida_farm_plot';
    const CROP = 'meishida_farm_crop';
    const LOG = 'meishida_farm_log';
    const ZONE = 'meishida_farm_zone';
    const HOME = 'meishida_farm_home';
    const WAREHOUSE = 'meishida_farm_warehouse';

    const FREE_WATER = 3;
    const WATER_COST = 20;
    const FERT_COST = 50;
    const WATER_HOURS = 2;
    const FERT_HOURS = 24;
    const STAGE_HOURS = 6;
    const STAGE_TOTAL = 5;
    const MAX_PAID_WATER = 8;
    const MAX_FERT = 5;

    const STAGE_NAMES = ['播种', '发芽', '抽枝', '挂果', '成熟'];

    const DEFAULT_POOL = [
        ['type' => 'coin', 'amount' => 50, 'weight' => 35, 'name' => '50 金币'],
        ['type' => 'coin', 'amount' => 80, 'weight' => 40, 'name' => '80 金币'],
        ['type' => 'coin', 'amount' => 120, 'weight' => 10, 'name' => '120 金币'],
        ['type' => 'growth', 'amount' => 10, 'weight' => 15, 'name' => '成长值 +10']
    ];

    public function status(int $uid, int $plotId = 0): array
    {
        $plot = $this->ensurePlot($uid, $plotId);
        $plot = $this->resetDaily($plot);
        $plot = $this->settle($plot);
        return $this->payload($uid, $plot);
    }

    /** M4：我的家园（雪屋 + 四块地 + 仓库占位） */
    public function home(int $uid): array
    {
        $this->ensureHome($uid);
        $home = Db::name(self::HOME)->where('uid', $uid)->find();
        return [
            'home' => [
                'home_id' => (int)$home['home_id'],
                'community_no' => (int)$home['community_no'],
                'slot_no' => (int)$home['slot_no'],
                'x' => (int)$home['x'],
                'y' => (int)$home['y'],
                'level' => (int)$home['level'],
                'name' => $home['name'] ?: ('雪屋 ' . ((int)$home['community_no']) . '-' . ((int)$home['slot_no'])),
                'style_id' => (int)$home['style_id'],
                'visit_count' => (int)$home['visit_count'],
                'like_count' => (int)$home['like_count']
            ],
            'plots' => $this->plots($uid),
            'warehouse' => [],
            'zones' => Db::name(self::ZONE)->where('status', 1)->order('sort asc')->select()->toArray(),
            'server_time' => time()
        ];
    }

    /** M4：四块地摘要 */
    public function plots(int $uid): array
    {
        $this->ensurePlots($uid);
        $rows = Db::name(self::PLOT)->where('uid', $uid)->order('slot_no asc')->select()->toArray();
        $out = [];
        foreach ($rows as $r) {
            $r = $this->resetDaily($r);
            $r = $this->settle($r);
            $crop = $this->crop((int)$r['crop_id']);
            $stage = (int)$r['stage'];
            $mature = $stage >= self::STAGE_TOTAL - 1;
            $out[] = [
                'plot_id' => (int)$r['plot_id'],
                'slot_no' => (int)$r['slot_no'],
                'level' => (int)$r['level'],
                'stage' => $stage,
                'stage_name' => self::STAGE_NAMES[$stage],
                'stage_text' => '阶段 ' . ($stage + 1) . '/' . self::STAGE_TOTAL . ' · ' . self::STAGE_NAMES[$stage],
                'mature' => $mature,
                'mature_in' => $mature ? 0 : max(0, (int)$r['grow_at'] - time()),
                'crop' => ['crop_id' => (int)$crop['crop_id'], 'name' => $crop['name'], 'subtitle' => $crop['subtitle']],
                'water_free_left' => max(0, self::FREE_WATER - (int)$r['water_free']),
                'growth' => (int)$r['growth']
            ];
        }
        return $out;
    }

    public function water(int $uid, int $plotId = 0): array
    {
        $this->lock($uid, 'water');
        try {
            return Db::transaction(function () use ($uid, $plotId) {
                $plot = $this->lockPlot($uid, $plotId);
                $plot = $this->resetDaily($plot);
                $plot = $this->settle($plot);
                if ((int)$plot['stage'] >= self::STAGE_TOTAL - 1) {
                    throw new ValidateException('已经成熟，直接收获');
                }
                $stageBefore = (int)$plot['stage'];
                $free = (int)$plot['water_free'];
                $paid = (int)$plot['water_paid'];
                $cost = 0;
                if ($free < self::FREE_WATER) {
                    $free++;
                } else {
                    if ($paid >= self::MAX_PAID_WATER) {
                        throw new ValidateException('今天浇水次数已达上限');
                    }
                    $cost = self::WATER_COST;
                    app()->make(MeishidaCoinRepository::class)->debit(
                        $uid, $cost, 'farm_water', 'farmw' . $uid . time() . random_int(100, 999), '家园浇水'
                    );
                    $paid++;
                }
                // 口径：浇水推进 1 个阶段（与 M1/M2 一致），不是单纯减时间
                $growAt = $stageBefore + 1 >= self::STAGE_TOTAL - 1
                    ? time()
                    : time() + $this->stageHours($this->crop((int)$plot['crop_id'])) * 3600;
                Db::name(self::PLOT)->where('plot_id', $plot['plot_id'])->update([
                    'stage' => $stageBefore + 1,
                    'water_free' => $free, 'water_paid' => $paid, 'grow_at' => $growAt,
                    'update_time' => date('Y-m-d H:i:s')
                ]);
                $plot['stage'] = $stageBefore + 1;
                $plot['water_free'] = $free;
                $plot['water_paid'] = $paid;
                $plot['grow_at'] = $growAt;
                $plot = $this->settle($plot);
                $this->writeLog($uid, 'water', $cost, $stageBefore, (int)$plot['stage'], [
                    'free_left' => max(0, self::FREE_WATER - $free), 'paid_today' => $paid
                ]);
                $res = $this->payload($uid, $plot);
                $res['cost'] = $cost;
                return $res;
            });
        } finally {
            $this->unlock($uid, 'water');
        }
    }

    public function fert(int $uid, int $plotId = 0): array
    {
        $this->lock($uid, 'fert');
        try {
            return Db::transaction(function () use ($uid, $plotId) {
                $plot = $this->lockPlot($uid, $plotId);
                $plot = $this->resetDaily($plot);
                $plot = $this->settle($plot);
                if ((int)$plot['stage'] >= self::STAGE_TOTAL - 1) {
                    throw new ValidateException('已经成熟，直接收获');
                }
                if ((int)$plot['fert_count'] >= self::MAX_FERT) {
                    throw new ValidateException('今天施肥次数已达上限');
                }
                $stageBefore = (int)$plot['stage'];
                app()->make(MeishidaCoinRepository::class)->debit(
                    $uid, self::FERT_COST, 'farm_fert', 'farmf' . $uid . time() . random_int(100, 999), '家园施肥'
                );
                // 口径：施肥推进 1 个阶段（等价加速 1 天）
                $growAt = $stageBefore + 1 >= self::STAGE_TOTAL - 1
                    ? time()
                    : time() + $this->stageHours($this->crop((int)$plot['crop_id'])) * 3600;
                Db::name(self::PLOT)->where('plot_id', $plot['plot_id'])->update([
                    'stage' => $stageBefore + 1,
                    'fert_count' => (int)$plot['fert_count'] + 1, 'grow_at' => $growAt,
                    'update_time' => date('Y-m-d H:i:s')
                ]);
                $plot['stage'] = $stageBefore + 1;
                $plot['fert_count'] = (int)$plot['fert_count'] + 1;
                $plot['grow_at'] = $growAt;
                $plot = $this->settle($plot);
                $this->writeLog($uid, 'fert', self::FERT_COST, $stageBefore, (int)$plot['stage'], [
                    'fert_left' => max(0, self::MAX_FERT - (int)$plot['fert_count'])
                ]);
                $res = $this->payload($uid, $plot);
                $res['cost'] = self::FERT_COST;
                return $res;
            });
        } finally {
            $this->unlock($uid, 'fert');
        }
    }

    public function harvest(int $uid, int $plotId = 0): array
    {
        $this->lock($uid, 'harvest');
        try {
            return Db::transaction(function () use ($uid, $plotId) {
                $plot = $this->lockPlot($uid, $plotId);
                $plot = $this->resetDaily($plot);
                $plot = $this->settle($plot);
                if ((int)$plot['stage'] < self::STAGE_TOTAL - 1) {
                    throw new ValidateException('还没成熟，再等等');
                }
                $crop = $this->crop((int)$plot['crop_id']);
                $reward = $this->draw($this->pool($crop));
                $rewards = [];
                if ($reward['type'] === 'coin') {
                    app()->make(MeishidaCoinRepository::class)->credit(
                        $uid, (int)$reward['amount'], 'farm_harvest',
                        'farmh' . $uid . time() . random_int(100, 999), '家园收获'
                    );
                    $rewards[] = ['type' => 'coin', 'amount' => (int)$reward['amount'], 'name' => $reward['name']];
                } else {
                    Db::name(self::PLOT)->where('plot_id', $plot['plot_id'])->inc('growth', (int)$reward['amount'])->update();
                    $rewards[] = ['type' => 'growth', 'amount' => (int)$reward['amount'], 'name' => $reward['name']];
                }
                $stageHours = $this->stageHours($crop);
                $now = time();
                Db::name(self::PLOT)->where('plot_id', $plot['plot_id'])->update([
                    'stage' => 0,
                    'grow_at' => $now + $stageHours * 3600,
                    'update_time' => date('Y-m-d H:i:s')
                ]);
                $this->writeLog($uid, 'harvest', 0, self::STAGE_TOTAL - 1, 0, ['rewards' => $rewards]);
                $plot['stage'] = 0;
                $plot['grow_at'] = $now + $stageHours * 3600;
                $res = $this->payload($uid, $plot);
                $res['rewards'] = $rewards;
                return $res;
            });
        } finally {
            $this->unlock($uid, 'harvest');
        }
    }

    private function payload(int $uid, array $plot): array
    {
        $crop = $this->crop((int)$plot['crop_id']);
        $stage = (int)$plot['stage'];
        $now = time();
        $mature = $stage >= self::STAGE_TOTAL - 1;
        $acc = app()->make(MeishidaCoinRepository::class)->account($uid);
        return [
            'plot_id' => (int)$plot['plot_id'],
            'slot_no' => (int)($plot['slot_no'] ?? 0),
            'crop' => [
                'crop_id' => (int)$crop['crop_id'],
                'name' => $crop['name'],
                'subtitle' => $crop['subtitle']
            ],
            'stage' => $stage,
            'stage_name' => self::STAGE_NAMES[$stage],
            'stage_text' => '阶段 ' . ($stage + 1) . '/' . self::STAGE_TOTAL . ' · ' . self::STAGE_NAMES[$stage],
            'stage_total' => self::STAGE_TOTAL,
            'mature' => $mature,
            'mature_in' => $mature ? 0 : max(0, (int)$plot['grow_at'] - $now),
            'grow_at' => (int)$plot['grow_at'],
            'water' => [
                'free_total' => self::FREE_WATER,
                'free_left' => max(0, self::FREE_WATER - (int)$plot['water_free']),
                'paid_today' => (int)$plot['water_paid'],
                'max_paid' => self::MAX_PAID_WATER,
                'cost' => self::WATER_COST,
                'hours' => self::WATER_HOURS
            ],
            'fert' => [
                'cost' => self::FERT_COST,
                'left' => max(0, self::MAX_FERT - (int)$plot['fert_count']),
                'max' => self::MAX_FERT,
                'hours' => self::FERT_HOURS
            ],
            'balance' => (int)$acc['balance'],
            'growth' => (int)$plot['growth'],
            'rewards' => $this->publicPool($crop),
            'server_time' => $now,
            'rules' => [
                '浇水每日免费 ' . self::FREE_WATER . ' 次，用完后 ' . self::WATER_COST . ' 金币/次',
                '施肥 ' . self::FERT_COST . ' 金币/次，加速 1 天',
                '收获礼包有机会获得金币或成长值，概率见 rewards',
                '演示作物与奖励由服务端下发，进度只信服务端'
            ]
        ];
    }

    private function ensurePlot(int $uid, int $plotId = 0): array
    {
        $this->ensurePlots($uid);
        $q = Db::name(self::PLOT)->where('uid', $uid);
        if ($plotId > 0) $q->where('plot_id', $plotId);
        $plot = $q->order('slot_no asc')->find();
        if (!$plot) throw new ValidateException('地块不存在');
        return $plot;
    }

    private function ensurePlots(int $uid): void
    {
        $crop = $this->crop(1);
        $now = time();
        for ($i = 0; $i < 4; $i++) {
            if (Db::name(self::PLOT)->where('uid', $uid)->where('slot_no', $i)->find()) continue;
            try {
                Db::name(self::PLOT)->insert([
                    'uid' => $uid,
                    'zone_id' => 1,
                    'slot_no' => $i,
                    'level' => 1,
                    'crop_id' => (int)$crop['crop_id'],
                    'stage' => 0,
                    'grow_at' => $now + $this->stageHours($crop) * 3600,
                    'water_free' => 0,
                    'water_paid' => 0,
                    'fert_count' => 0,
                    'water_date' => date('Y-m-d'),
                    'growth' => 0,
                    'create_time' => date('Y-m-d H:i:s'),
                    'update_time' => date('Y-m-d H:i:s')
                ]);
            } catch (\Throwable $e) {
                // 并发首插：唯一键冲突后跳过
            }
        }
    }

    private function ensureHome(int $uid): void
    {
        if (Db::name(self::HOME)->where('uid', $uid)->find()) return;
        $community = 1;
        $slot = (int)Db::name(self::HOME)->where('community_no', 1)->max('slot_no') + 1;
        if ($slot > 24) {
            $community = 2;
            $slot = (int)Db::name(self::HOME)->where('community_no', 2)->max('slot_no') + 1;
        }
        $pos = max(0, $slot - 1);
        $x = ($pos % 6) * 100;
        $y = intdiv($pos, 6) * 100;
        try {
            Db::name(self::HOME)->insert([
                'uid' => $uid,
                'zone_id' => 2,
                'community_no' => $community,
                'slot_no' => $slot,
                'x' => $x,
                'y' => $y,
                'style_id' => 1,
                'level' => 1,
                'name' => '',
                'visit_count' => 0,
                'like_count' => 0,
                'create_time' => date('Y-m-d H:i:s'),
                'update_time' => date('Y-m-d H:i:s')
            ]);
        } catch (\Throwable $e) {
        }
    }

    private function lockPlot(int $uid, int $plotId = 0): array
    {
        $this->ensurePlots($uid);
        $q = Db::name(self::PLOT)->where('uid', $uid);
        if ($plotId > 0) $q->where('plot_id', $plotId);
        $plot = $q->order('slot_no asc')->lock(true)->find();
        if (!$plot) throw new ValidateException('地块不存在');
        return $plot;
    }

    private function resetDaily(array $plot): array
    {
        if (($plot['water_date'] ?? '') === date('Y-m-d')) return $plot;
        Db::name(self::PLOT)->where('plot_id', $plot['plot_id'])->update([
            'water_free' => 0, 'water_paid' => 0, 'fert_count' => 0,
            'water_date' => date('Y-m-d'), 'update_time' => date('Y-m-d H:i:s')
        ]);
        $plot['water_free'] = 0;
        $plot['water_paid'] = 0;
        $plot['fert_count'] = 0;
        $plot['water_date'] = date('Y-m-d');
        return $plot;
    }

    private function settle(array $plot): array
    {
        $stage = (int)$plot['stage'];
        if ($stage >= self::STAGE_TOTAL - 1) return $plot;
        $crop = $this->crop((int)$plot['crop_id']);
        $hours = $this->stageHours($crop);
        $now = time();
        $growAt = (int)$plot['grow_at'];
        $changed = false;
        while ($stage < self::STAGE_TOTAL - 1 && $now >= $growAt) {
            $stage++;
            $changed = true;
            $growAt = $stage >= self::STAGE_TOTAL - 1 ? $now : $growAt + $hours * 3600;
        }
        if ($changed) {
            Db::name(self::PLOT)->where('plot_id', $plot['plot_id'])->update([
                'stage' => $stage, 'grow_at' => $growAt, 'update_time' => date('Y-m-d H:i:s')
            ]);
            $plot['stage'] = $stage;
            $plot['grow_at'] = $growAt;
        }
        return $plot;
    }

    private function crop(int $cropId): array
    {
        $row = Db::name(self::CROP)->where('crop_id', $cropId)->find();
        if (!$row) {
            $row = [
                'crop_id' => 1, 'name' => '冰晶番茄', 'subtitle' => '雪地里的第一株冻品作物',
                'stage_hours' => self::STAGE_HOURS, 'reward_pool' => ''
            ];
        }
        return $row;
    }

    private function stageHours(array $crop): int
    {
        $h = (int)($crop['stage_hours'] ?? self::STAGE_HOURS);
        return $h > 0 ? $h : self::STAGE_HOURS;
    }

    private function pool(array $crop): array
    {
        $raw = $crop['reward_pool'] ?? '';
        $pool = $raw ? json_decode($raw, true) : null;
        if (!is_array($pool) || !$pool) return self::DEFAULT_POOL;
        $total = 0;
        foreach ($pool as $p) $total += max(0, (int)($p['weight'] ?? 0));
        return $total > 0 ? $pool : self::DEFAULT_POOL;
    }

    private function publicPool(array $crop): array
    {
        $pool = $this->pool($crop);
        $total = 0;
        foreach ($pool as $p) $total += max(0, (int)($p['weight'] ?? 0));
        $out = [];
        foreach ($pool as $p) {
            $w = max(0, (int)($p['weight'] ?? 0));
            if ($w <= 0) continue;
            $out[] = [
                'type' => $p['type'] ?? 'coin',
                'amount' => (int)($p['amount'] ?? 0),
                'name' => $p['name'] ?? '',
                'weight' => $w,
                'percent' => $total > 0 ? round($w * 100 / $total, 1) : 0
            ];
        }
        return $out;
    }

    private function draw(array $pool): array
    {
        $total = 0;
        foreach ($pool as $p) $total += max(0, (int)($p['weight'] ?? 0));
        if ($total <= 0) return self::DEFAULT_POOL[0];
        $r = random_int(1, $total);
        $acc = 0;
        foreach ($pool as $p) {
            $w = max(0, (int)($p['weight'] ?? 0));
            if ($w <= 0) continue;
            $acc += $w;
            if ($r <= $acc) {
                return [
                    'type' => $p['type'] ?? 'coin',
                    'amount' => (int)($p['amount'] ?? 0),
                    'name' => $p['name'] ?? ''
                ];
            }
        }
        return self::DEFAULT_POOL[0];
    }

    private function writeLog(int $uid, string $action, int $cost, int $before, int $after, array $extra = []): void
    {
        Db::name(self::LOG)->insert([
            'uid' => $uid,
            'action' => $action,
            'cost' => $cost,
            'stage_before' => $before,
            'stage_after' => $after,
            'extra' => json_encode($extra, JSON_UNESCAPED_UNICODE),
            'create_time' => date('Y-m-d H:i:s')
        ]);
    }

    private function lock(int $uid, string $action): void
    {
        $key = 'msd_farm_' . $action . '_' . $uid;
        try {
            $redis = Cache::store('redis')->handler();
            $ok = $redis->set($key, 1, ['nx', 'ex' => 5]);
            if (!$ok) throw new ValidateException('操作太快，请稍后再试');
        } catch (ValidateException $e) {
            throw $e;
        } catch (\Throwable $e) {
            // Redis 不可用时退化为 DB 行锁
        }
    }

    private function unlock(int $uid, string $action): void
    {
        try {
            Cache::store('redis')->handler()->del('msd_farm_' . $action . '_' . $uid);
        } catch (\Throwable $e) {
        }
    }
}
