<?php
// +----------------------------------------------------------------------
// | 每食达二开：G5 签到 + 积分（D-513）
// | 复用原生 UserSignRepository / UserBillRepository，不另建签到引擎
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use app\common\repositories\user\UserBillRepository;
use app\common\repositories\user\UserSignRepository;
use think\exception\ValidateException;
use think\facade\Db;

class MeishidaSignRepository
{
    /** 7 天奖励标签（原生 sign_day_config 的 sign_day 值） */
    const DAY_LABELS = ['第一天', '第二天', '第三天', '第四天', '第五天', '第六天', '奖励'];

    /**
     * 签到中心信息：今日状态、连续天数、7 天奖励、积分余额
     */
    public function info(int $uid): array
    {
        $sign = app()->make(UserSignRepository::class);
        $native = $sign->info($uid);
        $isSign = (int)($native['is_sign'] ?? 0);
        $streak = (int)($native['sign_num'] ?? 0);

        // 7 天循环：已签第 7 天后，次日回到第 1 天
        $todayIndex = $isSign ? max(1, min(7, $streak)) : min(7, $streak + 1);
        if (!$isSign && $streak >= 7) $todayIndex = 1;

        $pointsByLabel = [];
        foreach (($native['title'] ?? []) as $row) {
            $value = $row['value'] ?? [];
            if (is_string($value)) {
                $decoded = json_decode($value, true);
                $value = is_array($decoded) ? $decoded : [];
            }
            $label = (string)($value['sign_day'] ?? '');
            if ($label !== '') $pointsByLabel[$label] = (int)($value['sign_integral'] ?? 0);
        }

        $days = [];
        foreach (self::DAY_LABELS as $i => $label) {
            $day = $i + 1;
            $signed = $isSign ? ($day <= $streak) : ($day <= $streak);
            if (!$isSign && $streak >= 7) $signed = false;
            $days[] = [
                'day' => $day,
                'label' => $label === '奖励' ? '第7天' : $label,
                'points' => $pointsByLabel[$label] ?? 0,
                'signed' => $signed,
                'today' => $day === $todayIndex,
            ];
        }

        $user = Db::name('user')->where('uid', $uid)->field('uid,integral')->find();
        return [
            'is_sign' => $isSign,
            'sign_num' => $streak,
            'today_index' => $todayIndex,
            'count' => (int)($native['count'] ?? 0),
            'integral' => (int)($user['integral'] ?? 0),
            'days' => $days,
        ];
    }

    /**
     * 签到：原生每日一次 + 连续奖励 + 积分流水
     */
    public function sign(int $uid): array
    {
        $sign = app()->make(UserSignRepository::class);
        if ($sign->getSign($uid, date('Y-m-d'))) {
            throw new ValidateException('您今日已签到');
        }
        $ret = $sign->create($uid);
        $user = Db::name('user')->where('uid', $uid)->field('integral')->find();
        return [
            'gain' => (int)($ret['integral'] ?? 0),
            'integral' => (int)($user['integral'] ?? 0),
        ];
    }

    /**
     * 积分明细（复用原生积分流水）
     */
    public function integralRecords(int $uid, int $page, int $limit): array
    {
        return app()->make(UserBillRepository::class)
            ->userList(['category' => 'integral'], $uid, $page, $limit);
    }
}
