<?php
// +----------------------------------------------------------------------
// | 每食达：天天砍价（D-794 / 基准卡 82）
// | 规则：单均补贴 ¥1–5；随机砍价；最多 10 人必成；24h 内核销
// | 口径：平台补差、商户按原价结算；砍价券不与平台券/金币叠加
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use app\common\model\store\coupon\StoreCoupon;
use app\common\repositories\store\coupon\StoreCouponRepository;
use app\common\repositories\user\UserRepository;
use think\exception\ValidateException;
use think\facade\Cache;
use think\facade\Db;

class MeishidaBargainRepository
{
    const ACTIVITY = 'meishida_bargain_activity';
    const ORDER = 'meishida_bargain_order';
    const HELP = 'meishida_bargain_help';

    const ST_ACTIVE = 0;
    const ST_SUCCESS = 1;
    const ST_ORDERED = 2;
    const ST_EXPIRED = 3;
    const ST_REFUND = 4;

    const MAX_HELPERS = 10;
    const DAILY_START = 1;
    const DAILY_HELP = 3;
    const EXPIRE_HOURS = 24;
    const HELPER_COIN = 10;
    const NEW_HELPER_COIN = 20;

    // 补贴档位：¥1 35%、¥2 28%、¥3 20%、¥4 11%、¥5 6%（期望 ¥2.25）
    const TARGET_WEIGHTS = [
        ['amount' => 1.00, 'weight' => 35],
        ['amount' => 2.00, 'weight' => 28],
        ['amount' => 3.00, 'weight' => 20],
        ['amount' => 4.00, 'weight' => 11],
        ['amount' => 5.00, 'weight' => 6],
    ];

    // 发起人首刀：¥0.30 20%、¥0.50 35%、¥0.80 25%、¥1.00 15%、¥1.50 5%（期望 ¥0.66）
    const FIRST_CUTS = [
        ['amount' => 0.30, 'weight' => 20],
        ['amount' => 0.50, 'weight' => 35],
        ['amount' => 0.80, 'weight' => 25],
        ['amount' => 1.00, 'weight' => 15],
        ['amount' => 1.50, 'weight' => 5],
    ];

    // 好友每刀：¥0.10 35%、¥0.20 28%、¥0.30 18%、¥0.50 12%、¥0.80 5%、
    // ¥1.00 1.5%、¥1.50 0.4%、¥2.00 0.1%（期望 ¥0.268）
    const HELPER_CUTS = [
        ['amount' => 0.10, 'weight' => 350],
        ['amount' => 0.20, 'weight' => 280],
        ['amount' => 0.30, 'weight' => 180],
        ['amount' => 0.50, 'weight' => 120],
        ['amount' => 0.80, 'weight' => 50],
        ['amount' => 1.00, 'weight' => 15],
        ['amount' => 1.50, 'weight' => 4],
        ['amount' => 2.00, 'weight' => 1],
    ];

    /** 活动列表（含我的进行中砍价） */
    public function getList(int $uid): array
    {
        $this->expireStale();
        $now = date('Y-m-d H:i:s');
        $rows = Db::name(self::ACTIVITY)
            ->where('status', 1)
            ->where('start_time', '<=', $now)
            ->where('end_time', '>=', $now)
            ->order('sort desc, activity_id desc')
            ->limit(20)
            ->select()->toArray();

        $my = [];
        if ($uid > 0) {
            $mine = Db::name(self::ORDER)
                ->where('uid', $uid)
                ->whereIn('status', [self::ST_ACTIVE, self::ST_SUCCESS])
                ->order('bargain_id desc')
                ->select()->toArray();
            foreach ($mine as $m) {
                $my[(int)$m['activity_id']] = [
                    'bargain_id' => (int)$m['bargain_id'],
                    'status' => (int)$m['status'],
                    'target_amount' => $this->money($m['target_amount']),
                    'cut_amount' => $this->money($m['cut_amount']),
                    'help_count' => (int)$m['help_count'],
                ];
            }
        }

        $list = [];
        foreach ($rows as $r) {
            $list[] = $this->activityView($r, $my[(int)$r['activity_id']] ?? null);
        }
        return ['list' => $list, 'rules' => $this->rules()];
    }

    /** 砍价单详情 */
    public function detail(int $uid, int $bargainId): array
    {
        $this->expireStale();
        $order = Db::name(self::ORDER)->where('bargain_id', $bargainId)->find();
        if (!$order) throw new ValidateException('砍价不存在');
        $order = $this->syncCoupon($order);
        $activity = Db::name(self::ACTIVITY)->where('activity_id', (int)$order['activity_id'])->find();
        if (!$activity) throw new ValidateException('活动不存在');

        $helpers = Db::name(self::HELP)->where('bargain_id', $bargainId)->order('help_id desc')->limit(30)->select()->toArray();
        $uids = array_column($helpers, 'uid');
        $users = $uids ? Db::name('user')->whereIn('uid', $uids)->column('nickname,avatar', 'uid') : [];
        $helpView = [];
        foreach ($helpers as $h) {
            $u = $users[(int)$h['uid']] ?? [];
            $helpView[] = [
                'nickname' => $this->nickname($u['nickname'] ?? '', (int)$h['uid']),
                'avatar' => (string)($u['avatar'] ?? ''),
                'amount' => $this->money($h['cut_amount']),
                'is_new' => (int)$h['is_new'],
                'time' => substr((string)$h['create_time'], 5, 11),
            ];
        }

        $isOwner = $uid > 0 && (int)$order['uid'] === $uid;
        $myHelp = $uid > 0 ? Db::name(self::HELP)->where('bargain_id', $bargainId)->where('uid', $uid)->find() : null;
        $dailyHelp = $uid > 0 ? (int)Db::name(self::HELP)->where('uid', $uid)->where('day', date('Y-m-d'))->count() : 0;
        $canHelp = $uid > 0 && !$isOwner && (int)$order['status'] === self::ST_ACTIVE && !$myHelp && $dailyHelp < self::DAILY_HELP;

        $coupon = null;
        if ((int)$order['coupon_id'] > 0) {
            $cu = Db::name('store_coupon_user')->where('coupon_id', (int)$order['coupon_id'])->where('uid', (int)$order['uid'])->find();
            if ($cu) {
                $coupon = [
                    'coupon_id' => (int)$order['coupon_id'],
                    'title' => (string)$cu['coupon_title'],
                    'amount' => $this->money($cu['coupon_price']),
                    'status' => (int)$cu['status'],
                    'status_text' => (int)$cu['status'] === 0 ? '未使用' : ((int)$cu['status'] === 1 ? '已使用' : '已过期'),
                    'end_time' => (string)($cu['end_time'] ?? ''),
                ];
            }
        }

        $helpHint = '';
        if ($uid <= 0) {
            $helpHint = '登录后帮砍';
        } elseif ($isOwner) {
            $helpHint = '邀请好友帮砍';
        } elseif ($myHelp) {
            $helpHint = '你已帮砍 ¥' . $this->money($myHelp['cut_amount']);
        } elseif ((int)$order['status'] !== self::ST_ACTIVE) {
            $helpHint = '该砍价已结束';
        } elseif ($dailyHelp >= self::DAILY_HELP) {
            $helpHint = '今日助力次数已用完';
        } else {
            $helpHint = '暂不可助力';
        }

        return [
            'activity' => $this->activityView($activity, null),
            'bargain' => [
                'bargain_id' => (int)$order['bargain_id'],
                'uid' => (int)$order['uid'],
                'status' => (int)$order['status'],
                'status_text' => $this->statusText((int)$order['status']),
                'target_amount' => $this->money($order['target_amount']),
                'cut_amount' => $this->money($order['cut_amount']),
                'remain_amount' => $this->money(max(0, (float)$order['target_amount'] - (float)$order['cut_amount'])),
                'help_count' => (int)$order['help_count'],
                'expire_time' => (string)$order['expire_time'],
                'create_time' => (string)$order['create_time'],
            ],
            'helpers' => $helpView,
            'is_owner' => $isOwner,
            'is_login' => $uid > 0,
            'can_help' => $canHelp,
            'helped' => (bool)$myHelp,
            'my_help_amount' => $myHelp ? $this->money($myHelp['cut_amount']) : '',
            'help_hint' => $helpHint,
            'coupon' => $coupon,
            'rules' => $this->rules(),
        ];
    }

    /** 我的砍价 */
    public function mine(int $uid): array
    {
        $this->expireStale();
        $rows = Db::name(self::ORDER)->where('uid', $uid)->order('bargain_id desc')->limit(50)->select()->toArray();
        $activityIds = array_unique(array_column($rows, 'activity_id'));
        $activities = $activityIds ? Db::name(self::ACTIVITY)->whereIn('activity_id', $activityIds)->column('*', 'activity_id') : [];
        $list = [];
        foreach ($rows as $r) {
            $r = $this->syncCoupon($r);
            $a = $activities[(int)$r['activity_id']] ?? [];
            $list[] = [
                'bargain_id' => (int)$r['bargain_id'],
                'activity_id' => (int)$r['activity_id'],
                'product_id' => (int)$r['product_id'],
                'product_name' => (string)($a['product_name'] ?? ''),
                'product_image' => (string)($a['product_image'] ?? ''),
                'original_price' => $this->money($a['original_price'] ?? 0),
                'status' => (int)$r['status'],
                'status_text' => $this->statusText((int)$r['status']),
                'target_amount' => $this->money($r['target_amount']),
                'cut_amount' => $this->money($r['cut_amount']),
                'remain_amount' => $this->money(max(0, (float)$r['target_amount'] - (float)$r['cut_amount'])),
                'help_count' => (int)$r['help_count'],
                'expire_time' => (string)$r['expire_time'],
                'coupon_id' => (int)$r['coupon_id'],
                'create_time' => (string)$r['create_time'],
            ];
        }
        return ['list' => $list];
    }

    /** 发起或恢复砍价 */
    public function start(int $uid, int $activityId, string $deviceId, string $ip): array
    {
        if ($uid <= 0) throw new ValidateException('请先登录');
        if ($activityId <= 0) throw new ValidateException('活动不存在');
        $this->expireStale();
        $day = date('Y-m-d');

        $bargainId = Db::transaction(function () use ($uid, $activityId, $deviceId, $ip, $day) {
            $activity = Db::name(self::ACTIVITY)->where('activity_id', $activityId)->lock(true)->find();
            if (!$activity) throw new ValidateException('活动不存在');
            $now = date('Y-m-d H:i:s');
            if ((int)$activity['status'] !== 1) throw new ValidateException('活动未开始');
            if ($activity['start_time'] > $now || $activity['end_time'] < $now) throw new ValidateException('活动不在时间内');
            $product = Db::name('store_product')->where('product_id', (int)$activity['product_id'])->find();
            if (!$product || (int)$product['is_show'] !== 1 || (int)$product['status'] !== 1) {
                throw new ValidateException('该商品已下架');
            }

            // 已有进行中的砍价：同一活动直接恢复；其他活动先完成
            // 先锁用户行，避免双击/并发产生两个进行中砍价
            Db::name('user')->where('uid', $uid)->lock(true)->find();
            $active = Db::name(self::ORDER)->where('uid', $uid)->where('status', self::ST_ACTIVE)->find();
            if ($active) {
                if ((int)$active['activity_id'] === $activityId) {
                    return (int)$active['bargain_id'];
                }
                throw new ValidateException('你有一个砍价正在进行，先完成或等它过期');
            }
            $todayStarts = (int)Db::name(self::ORDER)->where('uid', $uid)->where('day', $day)->count();
            if ($todayStarts >= self::DAILY_START) throw new ValidateException('今天已发起过砍价，明天再来');

            // 预算/名额
            $quotaLeft = (int)$activity['quota_total'] - (int)$activity['quota_used'] - (int)$activity['quota_reserved'];
            if ($quotaLeft <= 0) throw new ValidateException('本期名额已抢完');
            $todayQuota = (int)Db::name(self::ORDER)->where('activity_id', $activityId)->where('day', $day)
                ->whereIn('status', [self::ST_ACTIVE, self::ST_SUCCESS, self::ST_ORDERED])->count();
            if ($todayQuota >= (int)$activity['quota_daily']) throw new ValidateException('今日名额已抢完，明天再来');

            $budgetLeft = (float)$activity['budget_total'] - (float)$activity['budget_used'] - (float)$activity['budget_reserved'];
            if ($budgetLeft <= 0) throw new ValidateException('本期补贴预算已用完');
            $todayBudget = (float)Db::name(self::ORDER)->where('activity_id', $activityId)->where('day', $day)
                ->whereIn('status', [self::ST_ACTIVE, self::ST_SUCCESS, self::ST_ORDERED])->sum('target_amount');
            if ($todayBudget >= (float)$activity['budget_daily']) throw new ValidateException('今日补贴预算已用完，明天再来');

            $target = $this->pickAmount(self::TARGET_WEIGHTS);
            $target = max((float)$activity['subsidy_min'], min((float)$activity['subsidy_max'], $target));
            // 券面额不能高于商品原价，避免 0 元订单
            $priceCap = max(0.01, (float)$activity['original_price'] - 0.01);
            if ($target > $priceCap) $target = $priceCap;
            if ($target > $budgetLeft) {
                if ($budgetLeft < (float)$activity['subsidy_min']) throw new ValidateException('本期补贴预算已用完');
                $target = floor($budgetLeft * 100) / 100;
            }
            if ($target < 0.01) throw new ValidateException('本期补贴预算已用完');

            $first = min($this->pickAmount(self::FIRST_CUTS), $target);
            $first = floor($first * 100) / 100;
            $complete = $first >= $target - 0.001;

            $bargainId = Db::name(self::ORDER)->insertGetId([
                'activity_id' => $activityId,
                'uid' => $uid,
                'product_id' => (int)$activity['product_id'],
                'target_amount' => number_format($target, 2, '.', ''),
                'cut_amount' => number_format($first, 2, '.', ''),
                'help_count' => 0,
                'status' => $complete ? self::ST_SUCCESS : self::ST_ACTIVE,
                'day' => $day,
                'expire_time' => date('Y-m-d H:i:s', time() + self::EXPIRE_HOURS * 3600),
                'device_id' => $deviceId,
                'ip' => $ip,
                'create_time' => date('Y-m-d H:i:s'),
                'update_time' => date('Y-m-d H:i:s'),
            ]);

            if ($complete) {
                Db::name(self::ACTIVITY)->where('activity_id', $activityId)->update([
                    'quota_used' => Db::raw('quota_used + 1'),
                    'budget_used' => Db::raw('budget_used + ' . $target),
                    'update_time' => date('Y-m-d H:i:s')
                ]);
                $this->issueCoupon($uid, $bargainId, $activity, $target);
            } else {
                Db::name(self::ACTIVITY)->where('activity_id', $activityId)->update([
                    'quota_reserved' => Db::raw('quota_reserved + 1'),
                    'budget_reserved' => Db::raw('budget_reserved + ' . $target),
                    'update_time' => date('Y-m-d H:i:s')
                ]);
            }

            return $bargainId;
        });

        return $this->detail($uid, (int)$bargainId);
    }

    /** 帮砍一刀 */
    public function help(int $uid, int $bargainId, string $deviceId, string $ip): array
    {
        if ($uid <= 0) throw new ValidateException('请先登录');
        $this->expireStale();
        $day = date('Y-m-d');

        $result = Db::transaction(function () use ($uid, $bargainId, $deviceId, $ip, $day) {
            $order = Db::name(self::ORDER)->where('bargain_id', $bargainId)->lock(true)->find();
            if (!$order) throw new ValidateException('砍价不存在');
            if ((int)$order['uid'] === $uid) throw new ValidateException('不能帮自己砍');
            if ((int)$order['status'] !== self::ST_ACTIVE) throw new ValidateException('该砍价已结束');
            if ($order['expire_time'] < date('Y-m-d H:i:s')) throw new ValidateException('该砍价已过期');

            $exists = Db::name(self::HELP)->where('bargain_id', $bargainId)->where('uid', $uid)->find();
            if ($exists) throw new ValidateException('你已经帮砍过了');
            $dailyHelp = (int)Db::name(self::HELP)->where('uid', $uid)->where('day', $day)->count();
            if ($dailyHelp >= self::DAILY_HELP) throw new ValidateException('今天助力次数已用完');

            if ($deviceId !== '') {
                if ($deviceId === (string)$order['device_id']) throw new ValidateException('不能使用发起人的设备助力');
                $sameDevice = Db::name(self::HELP)->where('bargain_id', $bargainId)->where('device_id', $deviceId)->where('uid', '<>', $uid)->find();
                if ($sameDevice) throw new ValidateException('该设备已助力过');
            }

            $activity = Db::name(self::ACTIVITY)->where('activity_id', (int)$order['activity_id'])->find();
            if (!$activity) throw new ValidateException('活动不存在');
            if ((int)$activity['status'] !== 1 || $activity['end_time'] < date('Y-m-d H:i:s')) {
                throw new ValidateException('活动已结束');
            }

            $target = (float)$order['target_amount'];
            $cut = (float)$order['cut_amount'];
            $remain = max(0, $target - $cut);
            if ($remain <= 0.001) throw new ValidateException('该砍价已到底价');

            $isNew = $this->isNewBuyer($uid) ? 1 : 0;
            $amount = $this->pickAmount(self::HELPER_CUTS);
            if ($isNew) $amount = $amount * 1.5;
            $amount = floor($amount * 100) / 100;
            $nextCount = (int)$order['help_count'] + 1;
            if ($nextCount >= self::MAX_HELPERS) $amount = $remain; // 第 10 人必成
            $amount = min($amount, $remain);
            if ($amount < 0.01) $amount = min(0.01, $remain);

            Db::name(self::HELP)->insert([
                'bargain_id' => $bargainId,
                'activity_id' => (int)$order['activity_id'],
                'uid' => $uid,
                'cut_amount' => number_format($amount, 2, '.', ''),
                'is_new' => $isNew,
                'device_id' => $deviceId,
                'ip' => $ip,
                'risk_status' => 0,
                'day' => $day,
                'create_time' => date('Y-m-d H:i:s'),
            ]);

            $newCut = floor(($cut + $amount) * 100) / 100;
            $complete = $newCut >= $target - 0.001;
            Db::name(self::ORDER)->where('bargain_id', $bargainId)->update([
                'cut_amount' => number_format($newCut, 2, '.', ''),
                'help_count' => $nextCount,
                'status' => $complete ? self::ST_SUCCESS : self::ST_ACTIVE,
                'update_time' => date('Y-m-d H:i:s'),
            ]);

            if ($complete) {
                Db::name(self::ACTIVITY)->where('activity_id', (int)$order['activity_id'])->update([
                    'quota_reserved' => Db::raw('GREATEST(quota_reserved - 1, 0)'),
                    'quota_used' => Db::raw('quota_used + 1'),
                    'budget_reserved' => Db::raw('GREATEST(budget_reserved - ' . $target . ', 0)'),
                    'budget_used' => Db::raw('budget_used + ' . $target),
                    'update_time' => date('Y-m-d H:i:s')
                ]);
                $this->issueCoupon((int)$order['uid'], $bargainId, $activity, $target);
            }

            $coin = $isNew ? self::NEW_HELPER_COIN : self::HELPER_COIN;
            try {
                $balance = (int)Db::name('user')->where('uid', $uid)->value('integral') + $coin;
                app()->make(UserRepository::class)->incIntegral($uid, $coin, '天天砍价助力', 'integral/sys_inc', [
                    'status' => 1,
                    'mark' => '天天砍价,助力奖励' . $coin . '金币',
                    'number' => $coin,
                    'balance' => $balance
                ]);
            } catch (\Throwable $e) {
                // 金币奖励失败不回滚助力，避免用户白帮
            }

            return [
                'cut_amount' => $this->money($amount),
                'remain_amount' => $this->money(max(0, $target - $newCut)),
                'completed' => $complete,
                'coin' => $coin,
                'bargain_id' => $bargainId,
            ];
        });

        $result['detail'] = $this->detail($uid, $bargainId);
        return $result;
    }

    /** 概率与规则（公示） */
    public function rules(): array
    {
        return [
            'subsidy' => [
                'min' => 1.00,
                'max' => 5.00,
                'weights' => array_map(function ($x) {
                    return ['amount' => $this->money($x['amount']), 'weight' => $x['weight']];
                }, self::TARGET_WEIGHTS),
            ],
            'first_cut' => array_map(function ($x) {
                return ['amount' => $this->money($x['amount']), 'weight' => $x['weight']];
            }, self::FIRST_CUTS),
            'helper_cut' => array_map(function ($x) {
                return ['amount' => $this->money($x['amount']), 'weight' => $x['weight']];
            }, self::HELPER_CUTS),
            'max_helpers' => self::MAX_HELPERS,
            'daily_start' => self::DAILY_START,
            'daily_help' => self::DAILY_HELP,
            'expire_hours' => self::EXPIRE_HOURS,
            'helper_coin' => self::HELPER_COIN,
            'new_helper_coin' => self::NEW_HELPER_COIN,
            'notes' => [
                '单均补贴 1–5 元，平台补差，商户按原价结算',
                '最多 10 人助力必到底价，不做「永远差 0.01」',
                '砍成后 24 小时内下单，砍价券不与平台券/金币叠加',
                '同一用户对同一砍价只能助力 1 次，每天最多助力 3 次'
            ]
        ];
    }

    // ---------------- 管理端 ----------------

    public function adminActivities(array $where, int $page, int $limit): array
    {
        $query = Db::name(self::ACTIVITY);
        if (!empty($where['keyword'])) {
            $query->whereLike('product_name', '%' . $where['keyword'] . '%');
        }
        if (isset($where['status']) && $where['status'] !== '') {
            $query->where('status', (int)$where['status']);
        }
        $count = (clone $query)->count();
        $list = $query->order('sort desc, activity_id desc')->page($page, $limit)->select()->toArray();
        foreach ($list as &$row) {
            $row['quota_left'] = max(0, (int)$row['quota_total'] - (int)$row['quota_used'] - (int)$row['quota_reserved']);
            $row['budget_left'] = $this->money(max(0, (float)$row['budget_total'] - (float)$row['budget_used'] - (float)$row['budget_reserved']));
            $row['original_price'] = $this->money($row['original_price']);
            $row['subsidy_min'] = $this->money($row['subsidy_min']);
            $row['subsidy_max'] = $this->money($row['subsidy_max']);
            $row['budget_total'] = $this->money($row['budget_total']);
            $row['budget_daily'] = $this->money($row['budget_daily']);
            $row['budget_used'] = $this->money($row['budget_used']);
            $row['today_starts'] = (int)Db::name(self::ORDER)->where('activity_id', (int)$row['activity_id'])->where('day', date('Y-m-d'))->count();
        }
        return ['list' => $list, 'count' => $count];
    }

    public function adminProduct(int $productId): array
    {
        $p = Db::name('store_product')->where('product_id', $productId)->find();
        if (!$p) throw new ValidateException('商品不存在');
        return [
            'product_id' => (int)$p['product_id'],
            'product_name' => (string)$p['store_name'],
            'product_image' => (string)$p['image'],
            'original_price' => $this->money($p['price'] ?? 0),
            'mer_id' => (int)$p['mer_id'],
            'is_show' => (int)($p['is_show'] ?? 0),
            'status' => (int)($p['status'] ?? 0),
        ];
    }

    public function adminSave(array $data): array
    {
        $id = (int)($data['activity_id'] ?? 0);
        $productId = (int)($data['product_id'] ?? 0);
        if ($productId <= 0) throw new ValidateException('请选择商品');
        $p = $this->adminProduct($productId);
        if ((int)$p['is_show'] !== 1 || (int)$p['status'] !== 1) {
            throw new ValidateException('商品未上架或已下架，不能创建砍价活动');
        }
        $subsidyMin = max(1.00, min(5.00, (float)($data['subsidy_min'] ?? 1.00)));
        $subsidyMax = max($subsidyMin, min(5.00, (float)($data['subsidy_max'] ?? 5.00)));
        // 券面额不能高于原价，否则会出现 0 元订单
        $priceCap = max(0.01, (float)$p['original_price'] - 0.01);
        if ($subsidyMin > $priceCap) throw new ValidateException('商品原价过低，无法设置该补贴');
        $subsidyMax = min($subsidyMax, $priceCap);
        $quotaTotal = max(1, (int)($data['quota_total'] ?? 100));
        $quotaDaily = max(1, min($quotaTotal, (int)($data['quota_daily'] ?? 20)));
        $budgetTotal = max(1, (float)($data['budget_total'] ?? 500));
        $budgetDaily = max(1, min($budgetTotal, (float)($data['budget_daily'] ?? 100)));
        $save = [
            'product_id' => $productId,
            'product_name' => $p['product_name'],
            'product_image' => $p['product_image'],
            'mer_id' => $p['mer_id'],
            'original_price' => number_format((float)$p['original_price'], 2, '.', ''),
            'subsidy_min' => number_format($subsidyMin, 2, '.', ''),
            'subsidy_max' => number_format($subsidyMax, 2, '.', ''),
            'quota_total' => $quotaTotal,
            'quota_daily' => $quotaDaily,
            'budget_total' => number_format($budgetTotal, 2, '.', ''),
            'budget_daily' => number_format($budgetDaily, 2, '.', ''),
            'start_time' => (string)($data['start_time'] ?? ''),
            'end_time' => (string)($data['end_time'] ?? ''),
            'status' => (int)($data['status'] ?? 0),
            'sort' => (int)($data['sort'] ?? 0),
            'update_time' => date('Y-m-d H:i:s')
        ];
        if ($save['start_time'] === '' || $save['end_time'] === '') throw new ValidateException('请填写活动起止时间');
        if ($save['start_time'] >= $save['end_time']) throw new ValidateException('结束时间必须晚于开始时间');
        if ($id > 0) {
            $exists = Db::name(self::ACTIVITY)->where('activity_id', $id)->find();
            if (!$exists) throw new ValidateException('活动不存在');
            if ((int)$exists['product_id'] !== $productId) {
                $records = (int)Db::name(self::ORDER)->where('activity_id', $id)->count();
                if ($records > 0) throw new ValidateException('已有砍价记录，不能更换商品');
            }
            $usedQuota = (int)$exists['quota_used'] + (int)$exists['quota_reserved'];
            if ($quotaTotal < $usedQuota) throw new ValidateException('总名额不能小于已用/预占名额');
            $usedBudget = (float)$exists['budget_used'] + (float)$exists['budget_reserved'];
            if ($budgetTotal < $usedBudget) throw new ValidateException('总预算不能小于已用/预占预算');
            Db::name(self::ACTIVITY)->where('activity_id', $id)->update($save);
        } else {
            $save['create_time'] = date('Y-m-d H:i:s');
            $save['quota_used'] = 0;
            $save['quota_reserved'] = 0;
            $save['budget_used'] = 0;
            $save['budget_reserved'] = 0;
            $id = (int)Db::name(self::ACTIVITY)->insertGetId($save);
        }
        return ['activity_id' => $id];
    }

    public function adminToggle(int $id, int $status): void
    {
        $exists = Db::name(self::ACTIVITY)->where('activity_id', $id)->find();
        if (!$exists) throw new ValidateException('活动不存在');
        Db::name(self::ACTIVITY)->where('activity_id', $id)->update(['status' => $status ? 1 : 0, 'update_time' => date('Y-m-d H:i:s')]);
    }

    public function adminRecords(array $where, int $page, int $limit): array
    {
        $this->expireStale();
        $query = Db::name(self::ORDER)->alias('o')
            ->leftJoin('user u', 'u.uid = o.uid')
            ->leftJoin('meishida_bargain_activity a', 'a.activity_id = o.activity_id')
            ->field('o.*,u.nickname,u.avatar,a.product_name,a.product_image,a.original_price');
        if (isset($where['status']) && $where['status'] !== '') $query->where('o.status', (int)$where['status']);
        if (!empty($where['keyword'])) {
            $query->where(function ($q) use ($where) {
                $q->whereLike('u.nickname', '%' . $where['keyword'] . '%')
                    ->whereOr('o.bargain_id', (int)$where['keyword']);
            });
        }
        if (!empty($where['activity_id'])) $query->where('o.activity_id', (int)$where['activity_id']);
        $count = (clone $query)->count();
        $list = $query->order('o.bargain_id desc')->page($page, $limit)->select()->toArray();
        foreach ($list as &$row) {
            $row['target_amount'] = $this->money($row['target_amount']);
            $row['cut_amount'] = $this->money($row['cut_amount']);
            $row['original_price'] = $this->money($row['original_price'] ?? 0);
            $row['status_text'] = $this->statusText((int)$row['status']);
            $row['nickname'] = $this->nickname($row['nickname'] ?? '', (int)$row['uid']);
        }
        return ['list' => $list, 'count' => $count];
    }

    public function adminStats(array $where = []): array
    {
        $this->expireStale();
        $query = Db::name(self::ORDER);
        if (!empty($where['activity_id'])) $query->where('activity_id', (int)$where['activity_id']);
        $total = (clone $query)->count();
        $success = (clone $query)->whereIn('status', [self::ST_SUCCESS, self::ST_ORDERED])->count();
        $ordered = (clone $query)->where('status', self::ST_ORDERED)->count();
        $expired = (clone $query)->where('status', self::ST_EXPIRED)->count();
        $budgetUsed = (float)(clone $query)->whereIn('status', [self::ST_SUCCESS, self::ST_ORDERED])->sum('target_amount');
        // 预估 GMV：已下单的砍价单按活动原价估算（一期无订单号回写）
        $orderedRows = (clone $query)->where('status', self::ST_ORDERED)->select()->toArray();
        $activityIds = array_unique(array_column($orderedRows, 'activity_id'));
        $prices = $activityIds ? Db::name(self::ACTIVITY)->whereIn('activity_id', $activityIds)->column('original_price', 'activity_id') : [];
        $gmv = 0;
        foreach ($orderedRows as $r) $gmv += (float)($prices[(int)$r['activity_id']] ?? 0);
        $newUser = (int)Db::name(self::HELP)->where('is_new', 1)->count();
        return [
            'total' => $total,
            'success' => $success,
            'ordered' => $ordered,
            'expired' => $expired,
            'success_rate' => $total > 0 ? round($success * 100 / $total, 1) : 0,
            'use_rate' => $success > 0 ? round($ordered * 100 / $success, 1) : 0,
            'budget_used' => $this->money($budgetUsed),
            'gmv_estimate' => $this->money($gmv),
            'roi' => $budgetUsed > 0 ? round($gmv / $budgetUsed, 2) : 0,
            'new_help' => $newUser,
            'budget_used_raw' => $budgetUsed,
            'gmv_raw' => $gmv
        ];
    }

    public function adminRefund(int $bargainId): void
    {
        Db::transaction(function () use ($bargainId) {
            $order = Db::name(self::ORDER)->where('bargain_id', $bargainId)->lock(true)->find();
            if (!$order) throw new ValidateException('砍价不存在');
            if ((int)$order['status'] === self::ST_REFUND) return;
            $fromStatus = (int)$order['status'];
            $affected = Db::name(self::ORDER)->where('bargain_id', $bargainId)
                ->where('status', '<>', self::ST_REFUND)
                ->update(['status' => self::ST_REFUND, 'update_time' => date('Y-m-d H:i:s')]);
            if (!$affected) return;

            // 未使用的砍价券立即作废，避免退款后继续用券
            if ((int)$order['coupon_id'] > 0) {
                Db::name('store_coupon_user')->where('coupon_id', (int)$order['coupon_id'])
                    ->where('uid', (int)$order['uid'])->where('status', 0)
                    ->update(['status' => 2, 'is_fail' => 1]);
            }

            if ($fromStatus === self::ST_ACTIVE) {
                Db::name(self::ACTIVITY)->where('activity_id', (int)$order['activity_id'])->update([
                    'quota_reserved' => Db::raw('GREATEST(quota_reserved - 1, 0)'),
                    'budget_reserved' => Db::raw('GREATEST(budget_reserved - ' . (float)$order['target_amount'] . ', 0)'),
                    'update_time' => date('Y-m-d H:i:s')
                ]);
            } elseif (in_array($fromStatus, [self::ST_SUCCESS, self::ST_ORDERED], true)) {
                Db::name(self::ACTIVITY)->where('activity_id', (int)$order['activity_id'])->update([
                    'quota_used' => Db::raw('GREATEST(quota_used - 1, 0)'),
                    'budget_used' => Db::raw('GREATEST(budget_used - ' . (float)$order['target_amount'] . ', 0)'),
                    'update_time' => date('Y-m-d H:i:s')
                ]);
            }
        });
    }

    // ---------------- 内部 ----------------

    private function activityView(array $r, ?array $myBargain): array
    {
        $quotaLeft = max(0, (int)$r['quota_total'] - (int)$r['quota_used'] - (int)$r['quota_reserved']);
        return [
            'activity_id' => (int)$r['activity_id'],
            'product_id' => (int)$r['product_id'],
            'product_name' => (string)$r['product_name'],
            'product_image' => (string)$r['product_image'],
            'original_price' => $this->money($r['original_price']),
            'subsidy_min' => $this->money($r['subsidy_min']),
            'subsidy_max' => $this->money($r['subsidy_max']),
            'quota_total' => (int)$r['quota_total'],
            'quota_left' => $quotaLeft,
            'start_time' => (string)$r['start_time'],
            'end_time' => (string)$r['end_time'],
            'status' => (int)$r['status'],
            'my_bargain' => $myBargain,
        ];
    }

    private function pickAmount(array $pool): float
    {
        $total = 0;
        foreach ($pool as $p) $total += max(1, (int)$p['weight']);
        $r = mt_rand(1, $total);
        foreach ($pool as $p) {
            $r -= max(1, (int)$p['weight']);
            if ($r <= 0) return (float)$p['amount'];
        }
        return (float)$pool[count($pool) - 1]['amount'];
    }

    private function isNewBuyer(int $uid): bool
    {
        return (int)Db::name('store_order')->where('uid', $uid)->where('paid', 1)->count() === 0;
    }

    private function issueCoupon(int $uid, int $bargainId, array $activity, float $amount): void
    {
        $now = time();
        $title = '天天砍价-' . mb_substr((string)$activity['product_name'], 0, 12) . '-¥' . $this->money($amount);
        $couponId = (int)Db::name('store_coupon')->insertGetId([
            'mer_id' => 0,
            'is_timeout' => 0,
            'start_time' => date('Y-m-d H:i:s', $now),
            'end_time' => date('Y-m-d H:i:s', $now + 86400),
            'is_limited' => 1,
            'total_count' => 1,
            'remain_count' => 1,
            'send_type' => 0,
            'full_reduction' => 0,
            'title' => $title,
            'coupon_price' => number_format($amount, 2, '.', ''),
            'use_min_price' => (int)floor((float)$activity['original_price']),
            'coupon_type' => 0,
            'coupon_time' => 1,
            'use_start_time' => null,
            'use_end_time' => null,
            'sort' => 1,
            'status' => 1,
            'type' => 10,
            'is_del' => 0,
            'create_time' => date('Y-m-d H:i:s', $now)
        ]);
        $coupon = StoreCoupon::find($couponId);
        if (!$coupon) throw new ValidateException('砍价券创建失败');
        app()->make(StoreCouponRepository::class)->sendCoupon($coupon, $uid, 'send');
        Db::name(self::ORDER)->where('bargain_id', $bargainId)->update([
            'coupon_id' => $couponId,
            'coupon_expire_time' => date('Y-m-d H:i:s', $now + 86400),
            'update_time' => date('Y-m-d H:i:s')
        ]);
    }

    /** 过期与券状态同步（懒处理） */
    private function expireStale(): void
    {
        // 10 秒节流，避免每次 GET 都写库
        $cacheKey = 'meishida_bargain_expire_at';
        $last = (int)Cache::get($cacheKey, 0);
        if ($last > 0 && time() - $last < 10) return;
        Cache::set($cacheKey, time(), 10);

        $now = date('Y-m-d H:i:s');
        $active = Db::name(self::ORDER)->where('status', self::ST_ACTIVE)->where('expire_time', '<', $now)->limit(100)->select()->toArray();
        foreach ($active as $o) {
            Db::transaction(function () use ($o) {
                $affected = Db::name(self::ORDER)->where('bargain_id', (int)$o['bargain_id'])->where('status', self::ST_ACTIVE)->update([
                    'status' => self::ST_EXPIRED, 'update_time' => date('Y-m-d H:i:s')
                ]);
                if ($affected) {
                    Db::name(self::ACTIVITY)->where('activity_id', (int)$o['activity_id'])->update([
                        'quota_reserved' => Db::raw('GREATEST(quota_reserved - 1, 0)'),
                        'budget_reserved' => Db::raw('GREATEST(budget_reserved - ' . (float)$o['target_amount'] . ', 0)'),
                        'update_time' => date('Y-m-d H:i:s')
                    ]);
                }
            });
        }
        $success = Db::name(self::ORDER)->where('status', self::ST_SUCCESS)->limit(100)->select()->toArray();
        foreach ($success as $o) {
            $this->syncCoupon($o);
        }
    }

    private function syncCoupon(array $order): array
    {
        $status = (int)$order['status'];
        if ($status !== self::ST_SUCCESS) return $order;
        $couponId = (int)$order['coupon_id'];
        if ($couponId <= 0) return $order;
        $cu = Db::name('store_coupon_user')->where('coupon_id', $couponId)->where('uid', (int)$order['uid'])->find();
        $now = date('Y-m-d H:i:s');
        if ($cu && (int)$cu['status'] === 1) {
            Db::name(self::ORDER)->where('bargain_id', (int)$order['bargain_id'])->update(['status' => self::ST_ORDERED, 'update_time' => $now]);
            $order['status'] = self::ST_ORDERED;
            return $order;
        }
        $expired = ($cu && (int)$cu['status'] === 2) || (!$cu) || ($order['coupon_expire_time'] && $order['coupon_expire_time'] < $now);
        if ($expired) {
            Db::transaction(function () use ($order, $now) {
                $affected = Db::name(self::ORDER)->where('bargain_id', (int)$order['bargain_id'])->where('status', self::ST_SUCCESS)->update([
                    'status' => self::ST_EXPIRED, 'update_time' => $now
                ]);
                if ($affected) {
                    Db::name(self::ACTIVITY)->where('activity_id', (int)$order['activity_id'])->update([
                        'quota_used' => Db::raw('GREATEST(quota_used - 1, 0)'),
                        'budget_used' => Db::raw('GREATEST(budget_used - ' . (float)$order['target_amount'] . ', 0)'),
                        'update_time' => $now
                    ]);
                }
            });
            $order['status'] = self::ST_EXPIRED;
        }
        return $order;
    }

    private function statusText(int $status): string
    {
        $map = [
            self::ST_ACTIVE => '砍价中',
            self::ST_SUCCESS => '已砍成',
            self::ST_ORDERED => '已下单',
            self::ST_EXPIRED => '已过期',
            self::ST_REFUND => '已退款',
        ];
        return $map[$status] ?? '未知';
    }

    private function nickname(string $nickname, int $uid): string
    {
        $nickname = trim($nickname);
        if ($nickname !== '') return $nickname;
        return '用户' . ($uid > 0 ? substr((string)$uid, -4) : '');
    }

    private function money($v): string
    {
        return number_format((float)$v, 2, '.', '');
    }
}
