<?php
// +----------------------------------------------------------------------
// | 每食达二开：M1 分销推广（D-574）
// | 推广员开通、分享链路、有效访客、访客里程碑、统一奖励池、首单奖励
// | 边界：只做推广奖励，不做 SKU 分佣（M2）；一单只算一次
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use app\common\services\meishida\IdentityConflictGuard;
use think\facade\Cache;
use think\facade\Db;
use think\exception\ValidateException;
use app\common\model\store\coupon\StoreCoupon;
use app\common\repositories\store\coupon\StoreCouponRepository;

class PromoterRepository
{
    const PROMOTER = 'meishida_promoter';
    const SHARE = 'meishida_share';
    const VISIT = 'meishida_visit';
    const REWARD = 'meishida_reward';
    const MILESTONE = 'meishida_visit_milestone';
    const BLACKLIST = 'meishida_blacklist';

    // 访客里程碑：门槛 => 累计现金奖励
    const MILESTONES = [30 => 3.00, 100 => 12.00, 300 => 40.00, 800 => 120.00, 1500 => 250.00];
    const FIRST_ORDER_REWARD = 10.00;
    const IP_DAILY_LIMIT = 50;
    const VISITOR_DAILY_LIMIT = 5; // 同一访客 uid 当日有效计数上限（跨推广员，D-578）
    const DEVICE_DAILY_LIMIT = 10; // 同一设备当日有效计数上限（D-578）
    const SHARE_TTL = 2592000; // 30 天归因缓存
    const PROTECT_DAYS = 180; // 客户首绑保护期
    const FIRST_COUPON_DEFAULT = 5.00; // 买家首单券默认面额（送券方案 A 保守档：无门槛 ¥5）

    /**
     * 申请成为推广员：提交后 status=0 待平台审核（audit_status=0），重复调用幂等
     * audit_status：0 待审核 / 1 已通过 / 2 已驳回；status：1 正常 / 0 未通过或停用
     */
    public function apply(int $uid): array
    {
        if ($uid <= 0) throw new ValidateException('请先登录');
        $row = Db::name(self::PROMOTER)->where('uid', $uid)->find();
        $now = date('Y-m-d H:i:s');
        if (!$row) {
            try {
                Db::name(self::PROMOTER)->insert([
                    'uid' => $uid,
                    'role' => 1,
                    'level' => 0,
                    'parent_uid' => 0,
                    'mer_id' => 0,
                    'status' => 0,
                    'audit_status' => 0,
                    'audit_remark' => '',
                    'open_time' => null,
                    'create_time' => $now,
                    'update_time' => $now,
                ]);
            } catch (\Throwable $e) {
                // 唯一键并发：已提交过申请，按库内最新状态返回
            }
            return $this->info($uid);
        }
        $audit = (int)($row['audit_status'] ?? 1);
        if ($audit === 0) return $this->info($uid); // 审核中：幂等返回
        if ($audit === 2) {
            // 驳回后允许修改后重新提交，回到待审核
            Db::name(self::PROMOTER)->where('uid', $uid)->update([
                'audit_status' => 0,
                'audit_remark' => '',
                'audit_uid' => 0,
                'audit_time' => null,
                'status' => 0,
                'update_time' => $now,
            ]);
            return $this->info($uid);
        }
        // 已通过：停用态仍不可自助恢复，正常态幂等返回
        if ((int)$row['status'] !== 1) throw new ValidateException('推广资格已暂停，请联系平台客服');
        return $this->info($uid);
    }

    /** 推广员首页数据：身份、等级、访客、奖励、里程碑 */
    public function info(int $uid): array
    {
        $promoter = Db::name(self::PROMOTER)->where('uid', $uid)->find();
        if (!$promoter) {
            return ['is_promoter' => 0, 'is_disabled' => 0, 'status_text' => '未开通', 'apply_status_text' => '未开通',
                'audit_status' => -1, 'audit_status_text' => '', 'audit_remark' => '', 'level' => 0, 'visit_month' => 0,
                'reward_total' => 0.00, 'reward_available' => 0.00, 'reward_pending' => 0.00, 'reward_frozen' => 0.00];
        }

        $audit = (int)($promoter['audit_status'] ?? 1);
        $approved = $audit === 1;
        $monthStart = date('Y-m-01');
        $visitMonth = Db::name(self::VISIT)->where('promoter_uid', $uid)
            ->where('valid', 1)->where('visit_date', '>=', $monthStart)->count();
        $sum = function (array $status) use ($uid) {
            return (float)Db::name(self::REWARD)->where('uid', $uid)->whereIn('status', $status)->sum('amount');
        };

        return [
            // 审核通过才算推广员；待审核/已驳回走 C 端申请态
            'is_promoter' => $approved ? 1 : 0,
            // A3：C 端据此展示「已暂停」态，隐藏分享/二维码
            'is_disabled' => ($approved && (int)$promoter['status'] !== 1) ? 1 : 0,
            'status_text' => $this->statusText($audit, (int)$promoter['status']),
            'apply_status_text' => $this->statusText($audit, (int)$promoter['status']),
            'audit_status' => $audit,
            'audit_status_text' => [0 => '审核中', 1 => '已通过', 2 => '已驳回'][$audit] ?? '',
            'audit_remark' => (string)($promoter['audit_remark'] ?? ''),
            'promoter_id' => (int)$promoter['promoter_id'],
            'level' => (int)$promoter['level'],
            'status' => (int)$promoter['status'],
            'open_time' => $promoter['open_time'],
            'visit_month' => $visitMonth,
            'reward_total' => round($sum([0, 1]) + $sum([2]), 2),
            'reward_available' => round($sum([1]), 2),
            'reward_pending' => round($sum([0]), 2),
            'reward_frozen' => round($sum([2]), 2),
            'share_id' => (string)Db::name(self::SHARE)->where('promoter_uid', $uid)->order('create_time desc')->value('share_id'),
        ];
    }

    /** 推广员状态文案：审核态优先，通过后区分正常/已暂停 */
    private function statusText(int $audit, int $status): string
    {
        if ($audit === 0) return '审核中';
        if ($audit === 2) return '已驳回';
        return $status === 1 ? '正常' : '已暂停';
    }

    /** 生成分享链路 */
    public function createShare(int $uid, string $scene, int $targetType, int $targetId): array
    {
        // P1-5：先判黑名单（拉黑优先于身份判断，避免 status=1 的黑名单号仍能拿分享链路）
        if ($this->isUserBlacklisted($uid)) throw new ValidateException('账号已被平台限制，请联系客服');
        // Q13：推广员正常 或 分销员正常 都可分享（D-795 两个角色各自独立，不互相成为前置）
        if (!$this->canShare($uid)) {
            $row = Db::name(self::PROMOTER)->where('uid', $uid)->find();
            if ($row && (int)$row['status'] !== 1) throw new ValidateException('推广资格已暂停，请联系平台客服');
            throw new ValidateException('请先开通推广员或分销员');
        }

        $scene = mb_substr(trim($scene), 0, 32);
        $targetType = in_array($targetType, [1, 2, 3, 4], true) ? $targetType : 1;
        $targetId = max(0, $targetId);
        $shareId = substr(md5($uid . '|' . microtime(true) . '|' . random_int(1000, 999999)), 0, 20);

        Db::name(self::SHARE)->insert([
            'share_id' => $shareId,
            'promoter_uid' => $uid,
            'scene' => $scene,
            'target_type' => $targetType,
            'target_id' => $targetId,
            'create_time' => date('Y-m-d H:i:s'),
        ]);

        return [
            'share_id' => $shareId,
            'path' => '/pages/meishida/home?share_id=' . $shareId,
            'target_type' => $targetType,
            'target_id' => $targetId,
        ];
    }

    /** 上报访客：停留≥3 秒、去重、黑名单、同 IP 日限 */
    public function reportVisit(int $uid, string $shareId, int $staySeconds, string $ip, string $device): array
    {
        if ($staySeconds < 3) return ['counted' => false, 'reason' => 'stay'];
        $share = Db::name(self::SHARE)->where('share_id', $shareId)->find();
        if (!$share) throw new ValidateException('分享链接无效');

        $promoterUid = (int)$share['promoter_uid'];
        if ($promoterUid === $uid) return ['counted' => false, 'reason' => 'self'];
        if ($this->isBlacklisted($uid, $ip, $device)) return ['counted' => false, 'reason' => 'blacklist'];

        $today = date('Y-m-d');
        if (Db::name(self::VISIT)->where('visitor_uid', $uid)->where('promoter_uid', $promoterUid)
            ->where('visit_date', $today)->find()) {
            return ['counted' => false, 'reason' => 'duplicate'];
        }

        // D-578 反作弊：被拉黑的推广员不再产生有效访客
        if ($this->isUserBlacklisted($promoterUid)) {
            $this->insertVisit($shareId, $promoterUid, $uid, $staySeconds, $ip, $device, $today, 0, 'promoter_blacklist');
            return ['counted' => false, 'reason' => 'promoter_blacklist'];
        }

        // A3/Q13：无分享资格（既非正常推广员也非正常分销员）时不计有效访客
        if (!$this->canShare($promoterUid)) {
            $this->insertVisit($shareId, $promoterUid, $uid, $staySeconds, $ip, $device, $today, 0, 'promoter_disabled');
            return ['counted' => false, 'reason' => 'promoter_disabled'];
        }

        if ($ip !== '' && Db::name(self::VISIT)->where('ip', $ip)->where('visit_date', $today)
            ->where('valid', 1)->count() >= $this->cfgInt('promoter.ip_daily_limit', self::IP_DAILY_LIMIT)) {
            $this->insertVisit($shareId, $promoterUid, $uid, $staySeconds, $ip, $device, $today, 0, 'ip_limit');
            return ['counted' => false, 'reason' => 'ip_limit'];
        }

        // D-578 反作弊：同一访客当日跨推广员刷访客
        if (Db::name(self::VISIT)->where('visitor_uid', $uid)->where('visit_date', $today)
            ->where('valid', 1)->count() >= $this->cfgInt('promoter.visitor_daily_limit', self::VISITOR_DAILY_LIMIT)) {
            $this->insertVisit($shareId, $promoterUid, $uid, $staySeconds, $ip, $device, $today, 0, 'visitor_limit');
            return ['counted' => false, 'reason' => 'visitor_limit'];
        }

        // D-578 反作弊：同一设备当日批量刷访客
        if ($device !== '' && Db::name(self::VISIT)->where('device', $device)->where('visit_date', $today)
            ->where('valid', 1)->count() >= $this->cfgInt('promoter.device_daily_limit', self::DEVICE_DAILY_LIMIT)) {
            $this->insertVisit($shareId, $promoterUid, $uid, $staySeconds, $ip, $device, $today, 0, 'device_limit');
            return ['counted' => false, 'reason' => 'device_limit'];
        }

        try {
            Db::transaction(function () use ($shareId, $promoterUid, $uid, $staySeconds, $ip, $device, $today) {
                $this->insertVisit($shareId, $promoterUid, $uid, $staySeconds, $ip, $device, $today, 1, '');
                $this->grantMilestone($promoterUid);
            });
        } catch (\Throwable $e) {
            return ['counted' => false, 'reason' => 'duplicate'];
        }

        // 30 天内下单归因：建单时读取
        Cache::set('msd_share_' . $uid, ['share_id' => $shareId, 'promoter_uid' => $promoterUid],
            $this->cfgInt('promoter.share_ttl_days', 30) * 86400);

        return ['counted' => true, 'reason' => '', 'promoter_uid' => $promoterUid];
    }

    /** 我的客户：通过分享进入的有效访客 + 首购/复购状态 */
    public function customers(int $uid, int $page, int $limit): array
    {
        $page = max(1, $page);
        $limit = max(1, min(100, $limit));
        // 最近 500 条有效访客，按访客去重（同一访客多次访问只展示一条）
        $rows = Db::name(self::VISIT)->where('promoter_uid', $uid)->where('valid', 1)
            ->field('visitor_uid,visit_date')->order('create_time desc')->limit(500)->select()->toArray();
        $map = [];
        foreach ($rows as $r) {
            $v = (int)$r['visitor_uid'];
            if ($v <= 0) continue;
            if (!isset($map[$v])) {
                $map[$v] = ['uid' => $v, 'last_visit' => (string)$r['visit_date'], 'visit_count' => 0];
            }
            $map[$v]['visit_count']++;
            if ((string)$r['visit_date'] > $map[$v]['last_visit']) $map[$v]['last_visit'] = (string)$r['visit_date'];
        }
        $total = count($map);
        $slice = array_slice(array_values($map), ($page - 1) * $limit, $limit);
        if (!$slice) return ['count' => $total, 'list' => []];

        $uids = array_column($slice, 'uid');
        $users = Db::name('user')->whereIn('uid', $uids)->field('uid,nickname,phone')->select()->toArray();
        $uMap = array_column($users, null, 'uid');

        $orderRows = Db::name('store_order')->where('msd_acq_uid', $uid)->where('paid', 1)
            ->where('is_del', 0)->whereIn('uid', $uids)
            ->field('uid,COUNT(*) as order_count,MIN(create_time) as first_time')
            ->group('uid')->select()->toArray();
        $oMap = array_column($orderRows, null, 'uid');

        $list = [];
        foreach ($slice as $item) {
            $v = (int)$item['uid'];
            $u = $uMap[$v] ?? [];
            $o = $oMap[$v] ?? [];
            $orders = (int)($o['order_count'] ?? 0);
            $list[] = [
                'uid' => $v,
                'nickname' => (string)($u['nickname'] ?? ('用户' . $v)),
                'phone' => (string)($u['phone'] ?? ''),
                'last_visit' => $item['last_visit'],
                'visit_count' => (int)$item['visit_count'],
                'order_count' => $orders,
                'first_time' => (string)($o['first_time'] ?? ''),
                'stage_text' => $orders >= 2 ? '复购客户' : ($orders === 1 ? '已首购' : '待首购'),
            ];
        }
        return ['count' => $total, 'list' => $list];
    }

    /** 推广二维码：按分享 share_id 生成小程序码（扫码进入首页并归因） */
    public function promoterQr(int $uid): array
    {
        // P1-5：先判黑名单（拉黑优先于身份判断）
        if ($this->isUserBlacklisted($uid)) throw new ValidateException('账号已被平台限制，请联系客服');
        // Q13：推广员正常 或 分销员正常 都可分享（D-795 两个角色各自独立，不互相成为前置）
        if (!$this->canShare($uid)) {
            $row = Db::name(self::PROMOTER)->where('uid', $uid)->find();
            if ($row && (int)$row['status'] !== 1) throw new ValidateException('推广资格已暂停，请联系平台客服');
            throw new ValidateException('请先开通推广员或分销员');
        }
        $shareId = (string)Db::name(self::SHARE)->where('promoter_uid', $uid)
            ->order('create_time desc')->value('share_id');
        if ($shareId === '') {
            $shareId = $this->createShare($uid, 'qrcode', 4, 0)['share_id'];
        }

        $dir = app()->getRootPath() . 'public/uploads/meishida/qrcode';
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new ValidateException('码图目录不可写');
        }
        $file = 'promoter_' . $shareId . '.png';
        $base = rtrim((string)request()->domain(), '/') . '/uploads/meishida/qrcode/';
        if (is_file($dir . '/' . $file) && filesize($dir . '/' . $file) > 0) {
            return ['image' => $base . $file, 'share_id' => $shareId,
                'path' => '/pages/meishida/home?share_id=' . $shareId];
        }

        $envVersion = 'trial';
        try {
            $cfg = Db::name('system_config_value')->where('mer_id', 0)
                ->where('config_key', 'routine_qrcode_env_version')->value('value');
            if (is_string($cfg) && in_array($cfg, ['release', 'trial', 'develop'], true)) $envVersion = $cfg;
        } catch (\Throwable $e) {
        }
        $content = $this->appCodeUnlimitDirect($shareId, 'pages/meishida/home', 430, $envVersion);
        if (@file_put_contents($dir . '/' . $file, $content) === false) {
            throw new ValidateException('码图保存失败');
        }
        return ['image' => $base . $file, 'share_id' => $shareId,
            'path' => '/pages/meishida/home?share_id=' . $shareId];
    }

    /** 直连微信接口生成小程序码（避开 SDK 取图问题） */
    private function appCodeUnlimitDirect(string $scene, string $page, int $width, string $envVersion): string
    {
        $token = $this->routineAccessToken();
        $url = 'https://api.weixin.qq.com/wxa/getwxacodeunlimit?access_token=' . urlencode($token);
        $payload = json_encode([
            'scene' => $scene,
            'page' => $page,
            'width' => $width,
            'check_path' => false,
            'env_version' => $envVersion,
        ], JSON_UNESCAPED_UNICODE);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_TIMEOUT => 30,
        ]);
        $res = curl_exec($ch);
        $err = curl_error($ch);
        curl_close($ch);
        if ($res === false) throw new ValidateException('推广码请求失败：' . $err);
        if (is_string($res) && (strpos($res, "\x89PNG") === 0 || strpos($res, "\xFF\xD8\xFF") === 0)) return $res;
        $json = json_decode((string)$res, true);
        throw new ValidateException('推广码生成失败：' . (is_array($json)
            ? (string)($json['errmsg'] ?? '未知错误') . '（' . (int)($json['errcode'] ?? 0) . '）'
            : '返回非图片'));
    }

    private function routineAccessToken(): string
    {
        $cacheKey = 'msd_routine_access_token';
        $token = Cache::get($cacheKey);
        if (is_string($token) && $token !== '') return $token;
        $cfg = systemConfig(['routine_appId', 'routine_appsecret']);
        $appid = (string)($cfg['routine_appId'] ?? '');
        $secret = (string)($cfg['routine_appsecret'] ?? '');
        if ($appid === '' || $secret === '') throw new ValidateException('小程序 AppID/Secret 未配置');
        $url = 'https://api.weixin.qq.com/cgi-bin/token?grant_type=client_credential&appid=' . urlencode($appid) . '&secret=' . urlencode($secret);
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20]);
        $res = curl_exec($ch);
        $err = curl_error($ch);
        curl_close($ch);
        if ($res === false) throw new ValidateException('获取微信 token 失败：' . $err);
        $json = json_decode((string)$res, true);
        if (empty($json['access_token'])) {
            throw new ValidateException('获取微信 token 失败：' . (string)($json['errmsg'] ?? '未知错误'));
        }
        Cache::set($cacheKey, $json['access_token'], 7000);
        return (string)$json['access_token'];
    }

    /** 当月里程碑进度 */
    public function milestones(int $uid): array
    {
        $month = date('Y-m');
        $count = Db::name(self::VISIT)->where('promoter_uid', $uid)->where('valid', 1)
            ->where('visit_date', '>=', $month . '-01')->count();
        $granted = Db::name(self::MILESTONE)->where('uid', $uid)->where('month', $month)->column('milestone');

        $list = [];
        foreach ($this->milestonesCfg() as $threshold => $amount) {
            $list[] = [
                'milestone' => $threshold,
                'reward' => $amount,
                'reached' => $count >= $threshold,
                'granted' => in_array($threshold, $granted, true),
            ];
        }
        return ['month' => $month, 'visitor_count' => $count, 'list' => $list];
    }

    /** 奖励流水 */
    public function rewards(int $uid, int $page, int $limit): array
    {
        $count = Db::name(self::REWARD)->where('uid', $uid)->count();
        $list = Db::name(self::REWARD)->where('uid', $uid)
            ->order('reward_id desc')->page($page, $limit)->select()->toArray();
        return ['count' => $count, 'list' => $list];
    }

    /** 首单奖励（cron 幂等）：确认收货 + 7 天、无未完结售后、同一买家只发一次 */
    public function firstOrderRewards(int $limit = 200): array
    {
        $cutoff = date('Y-m-d H:i:s', time() - 7 * 86400);
        $orders = Db::name('store_order')
            ->where('msd_acq_uid', '>', 0)
            ->where('paid', 1)
            ->where('is_del', 0)
            ->whereNotNull('verify_time')
            ->where('verify_time', '<=', $cutoff)
            ->field('order_id,uid,mer_id,msd_acq_uid,msd_acq_role,verify_time')
            ->order('order_id asc')
            ->limit($limit)
            ->select()->toArray();

        $granted = 0;
        $skipped = 0;
        $coupons = 0;
        $frozen = 0;
        $conflict = 0;
        foreach ($orders as $order) {
            $buyerUid = (int)$order['uid'];
            $promoterUid = (int)$order['msd_acq_uid'];
            if ($buyerUid <= 0 || $promoterUid <= 0 || $buyerUid === $promoterUid) {
                $skipped++;
                continue;
            }
            // D-578 风控：黑名单命中记冻结，不进可用余额；买家也不发券
            $blocked = $this->isUserBlacklisted($buyerUid) || $this->isUserBlacklisted($promoterUid);
            // M1-4 买家首单券（每人一次，独立于推广员奖励）
            if (!$blocked) {
                try {
                    if ($this->issueBuyerCoupon($buyerUid)) $coupons++;
                } catch (\Throwable $e) {
                    // 发券失败不阻断现金奖励
                }
            }
            if (Db::name(self::REWARD)->where('type', 2)->where('related_uid', $buyerUid)->find()) {
                $skipped++;
                continue;
            }
            $after = Db::name('meishida_after_sale')->where('order_id', (int)$order['order_id'])
                ->where('is_del', 0)->whereIn('status', [1, 2])->find();
            if ($after) {
                $skipped++;
                continue;
            }

            // B 方案（2026-12-12）兼身份「单笔禁双拿」：
            // ① 分销员成交单（msd_acq_role=2）不再发推广员首单奖励（分销员已拿本单订单分润）；
            // ② 其余场景统一过 IdentityConflictGuard（本店商户侧自拿 / 本单已命中其它平台收益等）。
            $rewardAmount = $this->cfgFloat('promoter.first_order_reward', self::FIRST_ORDER_REWARD);
            $guard = app()->make(IdentityConflictGuard::class);
            $acqRole = (int)($order['msd_acq_role'] ?? 0);
            $orderId = (int)$order['order_id'];
            $orderMerId = (int)($order['mer_id'] ?? 0);
            if ($acqRole === 2) {
                $guard->logDeny($promoterUid, $orderId, $orderMerId,
                    IdentityConflictGuard::T_PLATFORM . ':promoter', 'promoter_reward',
                    'DISTRIBUTOR_ACQ_ORDER',
                    '本单为分销员成交（分销员拿订单分润），推广员首单奖励不发（一单只发一条）',
                    'salesman', $rewardAmount);
                $this->insertRewardMarker($order, $promoterUid, $buyerUid,
                    '分销员成交单不发推广员首单奖励（兼身份禁双拿）');
                $conflict++;
                continue;
            }
            $decision = $guard->judge($promoterUid, $orderId, $orderMerId,
                IdentityConflictGuard::T_PLATFORM . ':promoter',
                ['amount' => $rewardAmount, 'source' => 'promoter_reward']);
            if (empty($decision['allow'])) {
                $this->insertRewardMarker($order, $promoterUid, $buyerUid,
                    mb_substr('推广员首单奖励不发：' . (string)$decision['reason'], 0, 255));
                $conflict++;
                continue;
            }

            $now = date('Y-m-d H:i:s');
            try {
                Db::name(self::REWARD)->insert([
                    'uid' => $promoterUid,
                    'related_uid' => $buyerUid,
                    'type' => 2,
                    'amount' => $rewardAmount,
                    'status' => $blocked ? 2 : 0,
                    'source_type' => 'order_first',
                    'source_id' => (int)$order['order_id'],
                    'batch_no' => '',
                    'remark' => $blocked ? '买家首单奖励（风控冻结）' : '买家首单奖励',
                    'create_time' => $now,
                    'update_time' => $now,
                ]);
                if ($blocked) $frozen++; else $granted++;
            } catch (\Throwable $e) {
                $skipped++;
            }
        }
        return ['scanned' => count($orders), 'granted' => $granted, 'skipped' => $skipped,
            'coupons' => $coupons, 'frozen' => $frozen, 'conflict' => $conflict];
    }

    /**
     * 首单奖励不发标记行（amount=0，status=2 冻结）：既留痕又占住「同一买家只发一次」的幂等键，
     * 避免同一买家后续订单被重复补发。
     */
    private function insertRewardMarker(array $order, int $promoterUid, int $buyerUid, string $remark): void
    {
        $now = date('Y-m-d H:i:s');
        try {
            if (Db::name(self::REWARD)->where('type', 2)->where('related_uid', $buyerUid)->find()) return;
            Db::name(self::REWARD)->insert([
                'uid' => $promoterUid,
                'related_uid' => $buyerUid,
                'type' => 2,
                'amount' => 0,
                'status' => 2,
                'source_type' => 'order_first',
                'source_id' => (int)$order['order_id'],
                'batch_no' => '',
                'remark' => mb_substr($remark, 0, 255),
                'create_time' => $now,
                'update_time' => $now,
            ]);
        } catch (\Throwable $e) {
            // 留痕失败不影响主流程（奖励本就不发）
        }
    }

    /**
     * M1-4 买家首单券：每人一次，面额取配置 promoter.first_coupon_price（默认 ¥5，方案 A）
     * 同一标题模板复用；sendCoupon 前先查用户已有券，保证幂等
     * 合规（2026-12-14）：模板 send_type=1（非领券中心），避免任意用户在领券中心白领首单券；
     * 仍可通过 validUserPlatformCoupon 在结算时作为平台券使用（该查询不按 send_type 过滤）。
     */
    private function issueBuyerCoupon(int $buyerUid): bool
    {
        if ($buyerUid <= 0) return false;
        $price = $this->cfgFloat('promoter.first_coupon_price', 0);
        if ($price <= 0) $price = (float)systemConfig('msd_first_coupon_price');
        if ($price <= 0) $price = self::FIRST_COUPON_DEFAULT;
        $priceText = number_format($price, 2, '.', '');
        $label = rtrim(rtrim($priceText, '0'), '.');
        $title = '首单买家券-' . $label . '元';

        $issued = Db::name('store_coupon_user')->alias('u')
            ->join('store_coupon c', 'u.coupon_id = c.coupon_id')
            ->where('u.uid', $buyerUid)->where('c.title', $title)->find();
        if ($issued) return false;

        $template = Db::name('store_coupon')->where('title', $title)
            ->where('type', 10)->where('is_del', 0)->find();
        if (!$template) {
            $now = time();
            $couponId = (int)Db::name('store_coupon')->insertGetId([
                'mer_id' => 0,
                'is_timeout' => 0,
                'start_time' => date('Y-m-d H:i:s', $now),
                'end_time' => date('Y-m-d H:i:s', $now + 365 * 86400),
                'is_limited' => 0,
                'total_count' => 0,
                'remain_count' => 0,
                'send_type' => 1,
                'full_reduction' => 0,
                'title' => $title,
                'coupon_price' => $priceText,
                'use_min_price' => 0,
                'coupon_type' => 0,
                'coupon_time' => 30,
                'use_start_time' => null,
                'use_end_time' => null,
                'sort' => 1,
                'status' => 1,
                'type' => 10,
                'is_del' => 0,
                'create_time' => date('Y-m-d H:i:s', $now),
            ]);
            $template = ['coupon_id' => $couponId];
        }

        $coupon = StoreCoupon::find($template['coupon_id']);
        if (!$coupon) return false;
        app()->make(StoreCouponRepository::class)->sendCoupon($coupon, $buyerUid, 'send');
        return true;
    }

    /**
     * 建单归因：首绑锁定优先，其次 30 天分享缓存；成功即写下单续期（180 天）
     * 自然流量/自购/推广员停用均不写；订单字段只写一次
     */
    public function attributeOrder(int $buyerUid, int $groupOrderId): bool
    {
        if ($buyerUid <= 0 || $groupOrderId <= 0) return false;
        if ($this->isUserBlacklisted($buyerUid)) return false;

        $cache = Cache::get('msd_share_' . $buyerUid);
        $cachePromoter = is_array($cache) ? (int)($cache['promoter_uid'] ?? 0) : 0;
        $cacheShare = is_array($cache) ? (string)($cache['share_id'] ?? '') : '';
        if ($cachePromoter === $buyerUid) {
            $cachePromoter = 0;
            $cacheShare = '';
        }

        $now = time();
        $bind = Db::name('meishida_invite_bind')->where('uid', $buyerUid)->find();
        $lockedPromoter = 0;
        if ($bind && (int)$bind['promoter_uid'] > 0 && !empty($bind['protect_until'])
            && strtotime((string)$bind['protect_until']) > $now) {
            $lockedPromoter = (int)$bind['promoter_uid'];
        }

        $promoterUid = $lockedPromoter ?: $cachePromoter;
        if ($promoterUid <= 0 || $promoterUid === $buyerUid) return false;

        // P0-B 获客角色：分销员=2（role_binding 生效，吃订单分润）/ 推广员=1（吃推广奖励）；
        // 写订单前按角色区分，避免分销员成交被记成推广员导致分润永远归 0
        $acqRole = $this->acquireRole($promoterUid);
        if ($acqRole === 0 && $lockedPromoter > 0) {
            // 锁定的推广员/分销员已停用：回退到本次分享来源
            $promoterUid = $cachePromoter;
            if ($promoterUid <= 0 || $promoterUid === $buyerUid) return false;
            $acqRole = $this->acquireRole($promoterUid);
        }
        if ($acqRole === 0) return false;
        if ($this->isUserBlacklisted($promoterUid)) return false;

        $shareId = ($cacheShare !== '' && $cachePromoter === $promoterUid) ? $cacheShare : '';

        $affected = Db::name('store_order')
            ->where('group_order_id', $groupOrderId)
            ->where('uid', $buyerUid)
            ->where('msd_acq_uid', 0)
            ->update([
                'msd_acq_role' => $acqRole,
                'msd_acq_uid' => $promoterUid,
                'msd_share_id' => $shareId,
            ]);

        // 客户首绑锁定 + 下单续期
        $nowText = date('Y-m-d H:i:s', $now);
        $protect = date('Y-m-d H:i:s', $now + $this->cfgInt('promoter.protect_days', self::PROTECT_DAYS) * 86400);
        try {
            if ($bind) {
                Db::name('meishida_invite_bind')->where('uid', $buyerUid)->update([
                    'promoter_uid' => $promoterUid,
                    'protect_until' => $protect,
                    'last_order_time' => $nowText,
                    'update_time' => $nowText,
                ]);
            } else {
                Db::name('meishida_invite_bind')->insert([
                    'uid' => $buyerUid,
                    'code_id' => 0,
                    'staff_uid' => 0,
                    'mer_id' => 0,
                    'first_order_id' => 0,
                    'reward_status' => 0,
                    'reward_inviter_points' => 0,
                    'reward_invitee_points' => 0,
                    'bind_time' => $nowText,
                    'promoter_uid' => $promoterUid,
                    'protect_until' => $protect,
                    'last_order_time' => $nowText,
                    'create_time' => $nowText,
                    'update_time' => $nowText,
                ]);
            }
        } catch (\Throwable $e) {
            // 绑定并发冲突：归因已写入，不影响下单
        }

        return $affected > 0;
    }

    // ---------------------------------------------------------------- helpers

    private function cfgFloat(string $key, float $default): float
    {
        try {
            return app()->make(MeishidaCommissionConfigRepository::class)->getFloat($key, $default);
        } catch (\Throwable $e) {
            return $default;
        }
    }

    private function cfgInt(string $key, int $default): int
    {
        try {
            return app()->make(MeishidaCommissionConfigRepository::class)->getInt($key, $default);
        } catch (\Throwable $e) {
            return $default;
        }
    }

    private function milestonesCfg(): array
    {
        $default = self::MILESTONES;
        try {
            $raw = app()->make(MeishidaCommissionConfigRepository::class)->getJson('promoter.milestones', []);
        } catch (\Throwable $e) {
            return $default;
        }
        if (!is_array($raw) || !$raw) return $default;
        $clean = [];
        foreach ($raw as $threshold => $amount) {
            $t = (int)$threshold;
            $a = (float)$amount;
            if ($t > 0 && $a >= 0) $clean[$t] = $a;
        }
        if (!$clean) return $default;
        ksort($clean);
        return $clean;
    }

    private function insertVisit(string $shareId, int $promoterUid, int $visitorUid, int $staySeconds,
                                 string $ip, string $device, string $date, int $valid, string $reason): void
    {
        Db::name(self::VISIT)->insert([
            'share_id' => $shareId,
            'promoter_uid' => $promoterUid,
            'visitor_uid' => $visitorUid,
            'stay_seconds' => $staySeconds,
            'ip' => $ip,
            'device' => $device,
            'visit_date' => $date,
            'valid' => $valid,
            'reason' => $reason,
            'create_time' => date('Y-m-d H:i:s'),
        ]);
    }

    private function grantMilestone(int $uid): void
    {
        $month = date('Y-m');
        $count = Db::name(self::VISIT)->where('promoter_uid', $uid)->where('valid', 1)
            ->where('visit_date', '>=', $month . '-01')->count();
        foreach ($this->milestonesCfg() as $threshold => $amount) {
            if ($count < $threshold) continue;
            if (Db::name(self::MILESTONE)->where('uid', $uid)->where('month', $month)
                ->where('milestone', $threshold)->find()) {
                continue;
            }
            $now = date('Y-m-d H:i:s');
            try {
                $id = Db::name(self::MILESTONE)->insertGetId([
                    'uid' => $uid,
                    'month' => $month,
                    'milestone' => $threshold,
                    'visitor_count' => $count,
                    'reward_amount' => $amount,
                    'status' => 0,
                    'create_time' => $now,
                ]);
                Db::name(self::REWARD)->insert([
                    'uid' => $uid,
                    'related_uid' => 0,
                    'type' => 1,
                    'amount' => $amount,
                    'status' => 0,
                    'source_type' => 'visit_milestone',
                    'source_id' => (int)$id,
                    'batch_no' => '',
                    'remark' => '访客里程碑 ' . $threshold . ' 人',
                    'create_time' => $now,
                    'update_time' => $now,
                ]);
            } catch (\Throwable $e) {
                // 并发重复：忽略
            }
        }
    }

    /**
     * Q13：是否具备分享资格。
     * 推广员 status=1，或分销员 role_binding(salesman)=启用；两者独立，互不为前置。
     */
    public function canShare(int $uid): bool
    {
        if ($uid <= 0) return false;
        $st = Db::name(self::PROMOTER)->where('uid', $uid)->value('status');
        if ($st !== null && (int)$st === 1) return true;
        $salesman = Db::name('meishida_role_binding')->where('uid', $uid)
            ->where('role_key', 'salesman')->where('status', 1)->where('is_del', 0)->count();
        return $salesman > 0;
    }

    /**
     * P0-B 获客角色（写 eb_store_order.msd_acq_role）：
     *   2=分销员（role_binding salesman/distributor 生效，订单分润归属）
     *   1=推广员（推广奖励归属）
     *   0=无资格，不归因
     * 双角色并存时取 2（分润为主，推广奖励由 firstOrderRewards 按 msd_acq_uid 独立发放）
     */
    private function acquireRole(int $uid): int
    {
        if ($uid <= 0) return 0;
        if ($this->isSalesman($uid)) return 2;
        $status = Db::name(self::PROMOTER)->where('uid', $uid)->value('status');
        return ($status !== null && (int)$status === 1) ? 1 : 0;
    }

    /** P0-B 分销员身份：role_binding(role_key in salesman/distributor, status=1, is_del=0) */
    private function isSalesman(int $uid): bool
    {
        if ($uid <= 0) return false;
        return Db::name('meishida_role_binding')->where('uid', $uid)
            ->whereIn('role_key', ['salesman', 'distributor'])
            ->where('status', 1)->where('is_del', 0)->count() > 0;
    }

    /** D-578：uid 是否在生效黑名单（供归因、奖励、审核队列复用） */
    public function isUserBlacklisted(int $uid): bool
    {
        if ($uid <= 0) return false;
        return (bool)Db::name(self::BLACKLIST)->where('target_type', 1)
            ->where('target_value', (string)$uid)->where('status', 1)->find();
    }

    private function isBlacklisted(int $uid, string $ip, string $device): bool
    {
        $targets = [[1, (string)$uid], [4, $ip], [5, $device]];
        foreach ($targets as $item) {
            if ($item[1] === '') continue;
            if (Db::name(self::BLACKLIST)->where('target_type', $item[0])
                ->where('target_value', $item[1])->where('status', 1)->find()) {
                return true;
            }
        }
        return false;
    }
}
