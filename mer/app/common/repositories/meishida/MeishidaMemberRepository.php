<?php
// +----------------------------------------------------------------------
// | 每食达二开：G8 采购会员（D-527；2026-12-12 方案 B + 文案收敛 A 改造）
// | 口径：
// |   1) 0 元方案开通即生效，写 eb_meishida_member_order；非 0 元未接支付，仅后台可配；
// |   2) 会员状态 = 有效期内会员订单（优先）+ 认证状态；旧 member_user 表继续同步（兼容拿样/排序加权）；
// |   3) 权益全部结构化下发：benefits_json [{code,name,desc,value,status}]，status=0 不下发、小程序不渲染；
// |   4) 能兑现的权益：拿样额度（MeishidaSampleRepository 已接入）、每月平台券（下发到 store_coupon）、会员标识；
// |      客服优先响应等未实现项以 status=0 保留在后台，不在小程序展示；
// |   5) 会员只做服务权益，不参与价格/档位价/券门槛；原生 SVIP/店铺会员零写入。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use app\common\model\store\coupon\StoreCoupon;
use app\common\repositories\store\coupon\StoreCouponRepository;
use think\exception\ValidateException;
use think\facade\Db;

class MeishidaMemberRepository
{
    const PLAN = 'meishida_member_plan';
    const USER = 'meishida_member_user';
    const LOG = 'meishida_member_rights_log';
    const ORDER = 'meishida_member_order';
    const BENEFIT_LOG = 'meishida_member_benefit_log';

    const BUYER = 'buyer';
    const MERCHANT = 'merchant';
    const DAYS = 30;

    /** 权益目录：code => 元信息（小程序文案 + 后台勾选 + 是否已实现） */
    const BENEFIT_CATALOG = [
        'sample_quota' => [
            'name' => '拿样额度', 'desc' => '每月额外拿样额度，额度按月重置', 'unit' => '次/月',
            'value' => 1, 'icon' => '样', 'group' => 'buyer', 'implemented' => 1,
        ],
        'monthly_coupon' => [
            'name' => '每月平台券', 'desc' => '开通当月自动到账，每月自动续发', 'unit' => '元/月',
            'value' => 5, 'icon' => '券', 'group' => 'buyer', 'implemented' => 1,
        ],
        'member_badge' => [
            'name' => '会员标识', 'desc' => '我的页会员卡展示「已开通」状态', 'unit' => '',
            'value' => 1, 'icon' => '标', 'group' => 'buyer', 'implemented' => 1,
        ],
        'priority_service' => [
            'name' => '客服优先响应', 'desc' => '客服工单优先处理（暂未实现，不建议开启）', 'unit' => '',
            'value' => 1, 'icon' => '服', 'group' => 'buyer', 'implemented' => 0,
        ],
        'sort_boost' => [
            'name' => 'C 端排序加权', 'desc' => '商户街与商品列表优先展示，不改价格与销量', 'unit' => '',
            'value' => 1, 'icon' => '加', 'group' => 'merchant', 'implemented' => 1,
        ],
        'list_badge' => [
            'name' => '商户会员标识', 'desc' => '商户街商户卡展示「会员」标识（暂未实现）', 'unit' => '',
            'value' => 1, 'icon' => '标', 'group' => 'merchant', 'implemented' => 0,
        ],
        'dashboard' => [
            'name' => '经营看板入口', 'desc' => '会员中心直达经营概览', 'unit' => '',
            'value' => 1, 'icon' => '看', 'group' => 'merchant', 'implemented' => 1,
        ],
    ];

    /** 默认方案种子（0 元可直接开通；付费方案标「后续开放」且默认下架） */
    public static function defaultPlans(): array
    {
        return [
            [
                'type' => self::BUYER, 'plan_code' => 'buyer_free', 'name' => '采购会员（0 元体验）',
                'price' => '0.00', 'duration_days' => self::DAYS,
                'benefits' => [
                    ['code' => 'sample_quota', 'name' => '拿样额度 +1', 'desc' => '每月多拿 1 次样品，额度按月重置', 'value' => 1, 'status' => 1],
                    ['code' => 'monthly_coupon', 'name' => '每月 5 元券', 'desc' => '平台券，开通当月自动到账', 'value' => 5, 'status' => 1],
                    ['code' => 'member_badge', 'name' => '会员标识', 'desc' => '我的页会员卡展示「已开通」状态', 'value' => 1, 'status' => 1],
                    ['code' => 'priority_service', 'name' => '客服优先响应', 'desc' => '客服工单优先处理（暂未实现，不展示）', 'value' => 1, 'status' => 0],
                ],
                'status' => 1, 'sort' => 20, 'remark' => '0 元体验方案，开通即生效',
            ],
            [
                'type' => self::BUYER, 'plan_code' => 'buyer_year', 'name' => '采购会员（年卡·后续开放）',
                'price' => '99.00', 'duration_days' => 365,
                'benefits' => [
                    ['code' => 'sample_quota', 'name' => '拿样额度 +2', 'desc' => '每月多拿 2 次样品，额度按月重置', 'value' => 2, 'status' => 1],
                    ['code' => 'monthly_coupon', 'name' => '每月 5 元券', 'desc' => '平台券，开通当月自动到账', 'value' => 5, 'status' => 1],
                    ['code' => 'member_badge', 'name' => '会员标识', 'desc' => '我的页会员卡展示「已开通」状态', 'value' => 1, 'status' => 1],
                ],
                'status' => 0, 'sort' => 10, 'remark' => '付费方案：在线支付后续开放，当前仅后台可配',
            ],
            [
                'type' => self::MERCHANT, 'plan_code' => 'merchant_free', 'name' => '商家会员（0 元体验）',
                'price' => '0.00', 'duration_days' => self::DAYS,
                'benefits' => [
                    ['code' => 'sort_boost', 'name' => 'C 端排序加权', 'desc' => '商户街与商品列表优先展示，不改价格与销量', 'value' => 1, 'status' => 1],
                    ['code' => 'dashboard', 'name' => '经营看板入口', 'desc' => '会员中心直达经营概览', 'value' => 1, 'status' => 1],
                    ['code' => 'list_badge', 'name' => '商户会员标识', 'desc' => '商户街商户卡展示「会员」标识（暂未实现，不展示）', 'value' => 1, 'status' => 0],
                ],
                'status' => 1, 'sort' => 5, 'remark' => '0 元体验方案，开通即生效',
            ],
        ];
    }

    public static function benefitMeta(string $code): array
    {
        $meta = self::BENEFIT_CATALOG[$code] ?? [];
        return array_merge([
            'name' => $code, 'desc' => '', 'unit' => '', 'value' => 0,
            'icon' => '礼', 'group' => 'buyer', 'implemented' => 0,
        ], $meta);
    }

    /** 后台权益勾选目录（$group=buyer/merchant，null=全部） */
    public static function benefitCatalog(?string $group = null): array
    {
        $out = [];
        foreach (self::BENEFIT_CATALOG as $code => $meta) {
            if ($group && ($meta['group'] ?? '') !== $group) continue;
            $out[] = array_merge(['code' => $code], $meta);
        }
        return $out;
    }

    /**
     * 方案种子（幂等；后台/命令行初始化用）
     */
    public function seedPlans(): array
    {
        $planRepo = app()->make(MemberPlanRepository::class);
        $ids = [];
        foreach (self::defaultPlans() as $plan) {
            $exists = Db::name(self::PLAN)->where('plan_code', $plan['plan_code'])->find();
            if (!$exists) {
                // 兼容老数据：同类型 + 同价格的首行复用为默认方案（避免重复方案）
                $exists = Db::name(self::PLAN)->where('type', $plan['type'])
                    ->where('price', $plan['price'])->order('plan_id asc')->find();
            }
            $payload = $plan;
            if ($exists) $payload['plan_id'] = (int)$exists['plan_id'];
            $saved = $planRepo->save($payload);
            $ids[$plan['plan_code']] = (int)$saved['plan_id'];
        }
        return $ids;
    }

    /** C 端方案（默认买家；兼容老调用返回全部启用方案） */
    public function plans(?string $type = null): array
    {
        $planRepo = app()->make(MemberPlanRepository::class);
        if ($type) return $planRepo->appPlans($type);
        $buyer = $planRepo->appPlans(self::BUYER);
        $merchant = $planRepo->appPlans(self::MERCHANT);
        return array_merge($buyer, $merchant);
    }

    /**
     * 会员状态（买家 + 商家员工 + 等级 + 权益 + 页面文案）
     */
    public function status(int $uid): array
    {
        $planRepo = app()->make(MemberPlanRepository::class);
        $orderRepo = app()->make(MemberOrderRepository::class);

        $levelInfo = [];
        try {
            $levelInfo = app()->make(BuyerLevelRepository::class)->detail($uid);
        } catch (\Throwable $e) {
            $levelInfo = $this->emptyLevelInfo();
        }

        $buyerPlans = $planRepo->appPlans(MemberPlanRepository::TYPE_BUYER);
        $buyerPlan = $this->pickFreePlan($buyerPlans);
        $buyerOrder = $orderRepo->activeOrder($uid, self::BUYER);
        $buyerLastOrder = $buyerOrder ?: $orderRepo->lastOrder($uid, self::BUYER);
        $buyerLegacy = Db::name(self::USER)->where('type', self::BUYER)->where('target_id', $uid)->find();
        $buyer = $this->buildMemberView([
            'uid' => $uid, 'member_type' => self::BUYER, 'target_id' => $uid,
            'order' => $buyerOrder, 'last_order' => $buyerLastOrder,
            'legacy' => $buyerLegacy, 'plans' => $buyerPlans, 'plan' => $buyerPlan,
            'level' => $levelInfo,
        ]);

        $merchant = null;
        // scope-batch2（2026-12-20）：原实现取第一条绑定（role asc,id asc），
        // 一账号多店时（uid18）会员状态里 merchant 块的 mer_id / 权益 / 订购单会串到别家店。
        // 统一走 MerchantProductRepository::scopedStaffRow()（fail-closed）。
        // C 端契约保持：纯买家（无绑定）merchant 块仍为 null；真歧义原样抛出 400。
        $staff = null;
        try {
            $staff = app()->make(MerchantProductRepository::class)->scopedStaffRow($uid);
        } catch (ValidateException $e) {
            if (mb_strpos($e->getMessage(), 'MERCHANT_AMBIGUOUS') !== false) {
                throw $e;
            }
            $staff = null;
        }
        if ($staff) {
            $merId = (int)$staff['mer_id'];
            $merchantPlans = $planRepo->appPlans(MemberPlanRepository::TYPE_MERCHANT);
            $merchantOrder = $orderRepo->activeOrder($uid, self::MERCHANT, $merId);
            $merchantLastOrder = $merchantOrder ?: $orderRepo->lastOrder($uid, self::MERCHANT, $merId);
            $merchantLegacy = Db::name(self::USER)->where('type', self::MERCHANT)->where('target_id', $merId)->find();
            $merchant = $this->buildMemberView([
                'uid' => $uid, 'member_type' => self::MERCHANT, 'target_id' => $merId,
                'order' => $merchantOrder, 'last_order' => $merchantLastOrder,
                'legacy' => $merchantLegacy, 'plans' => $merchantPlans,
                'plan' => $this->pickFreePlan($merchantPlans), 'level' => [],
            ]);
            $merchant['mer_id'] = $merId;
            $merchant['staff_role'] = (int)$staff['role'];
        }

        $benefits = $this->displayBenefits($buyer, $levelInfo);
        return [
            'enabled' => $this->enabled() ? 1 : 0,
            'buyer' => $buyer,
            'merchant' => $merchant,
            'plans' => array_merge($buyerPlans, $planRepo->appPlans(MemberPlanRepository::TYPE_MERCHANT)),
            'level' => $this->levelPayload($levelInfo),
            'level_rules' => $levelInfo['levels'] ?? [],
            'benefits' => $benefits,
            'copy' => $this->pageCopy($buyerPlan, $buyer),
        ];
    }

    /**
     * 买家开通/续期（当前仅 0 元方案；非 0 元返回「后续开放」）
     */
    public function joinBuyer(int $uid, array $opt = []): array
    {
        if (!$this->enabled()) throw new ValidateException('采购会员功能已关闭');
        $levelInfo = app()->make(BuyerLevelRepository::class)->detail($uid);
        if ((int)($levelInfo['level'] ?? 0) < 1) {
            throw new ValidateException('请先完成采购商认证');
        }
        $planRepo = app()->make(MemberPlanRepository::class);
        $plan = $this->resolveJoinPlan($planRepo, self::BUYER, (int)($opt['plan_id'] ?? 0));
        $orderRepo = app()->make(MemberOrderRepository::class);

        $base = time();
        $activeOrder = $orderRepo->activeOrder($uid, self::BUYER);
        if ($activeOrder && !empty($activeOrder['end_time'])) {
            $base = max($base, strtotime((string)$activeOrder['end_time']));
        } else {
            $legacy = Db::name(self::USER)->where('type', self::BUYER)->where('target_id', $uid)->find();
            if ($legacy && !empty($legacy['end_time'])) $base = max($base, strtotime((string)$legacy['end_time']));
        }
        $start = date('Y-m-d H:i:s');
        $end = date('Y-m-d H:i:s', $base + (int)$plan['duration_days'] * 86400);

        $order = null;
        Db::transaction(function () use ($uid, $plan, $start, $end, $orderRepo, &$order) {
            $order = $orderRepo->createOrder([
                'uid' => $uid, 'member_type' => self::BUYER, 'target_id' => $uid,
                'plan_id' => $plan['plan_id'], 'plan_name' => $plan['name'],
                'price' => $plan['price'], 'duration_days' => $plan['duration_days'],
                'pay_type' => 'free', 'pay_status' => 1, 'status' => 1,
                'start_time' => $start, 'end_time' => $end,
                'remark' => '0 元开通，即时生效；续期从到期日累加',
            ]);
            $now = date('Y-m-d H:i:s');
            $row = Db::name(self::USER)->where('type', self::BUYER)->where('target_id', $uid)->lock(true)->find();
            if ($row) {
                Db::name(self::USER)->where('member_id', (int)$row['member_id'])->update([
                    'end_time' => $end, 'status' => 1, 'plan_id' => (int)$plan['plan_id'],
                    'uid' => $uid, 'update_time' => $now,
                ]);
            } else {
                Db::name(self::USER)->insert([
                    'type' => self::BUYER, 'target_id' => $uid, 'uid' => $uid, 'mer_id' => 0,
                    'plan_id' => (int)$plan['plan_id'], 'start_time' => $start, 'end_time' => $end,
                    'source' => 'free', 'status' => 1, 'create_time' => $now, 'update_time' => $now,
                ]);
            }
            $this->writeLegacyLog(self::BUYER, $uid, 'join', (string)$plan['price'], '', $end);
        });

        // 权益发放（能兑现项逐条落记录）
        $this->issuePlanBenefits($uid, self::BUYER, $plan, $order);

        $status = $this->status($uid);
        $buyer = $status['buyer'];
        $buyer['order_no'] = $order['order_no'] ?? '';
        $buyer['order_id'] = (int)($order['order_id'] ?? 0);
        return $buyer;
    }

    /**
     * 商家开通/续期（0 元）
     *
     * F-2（2026-12-20）：计费口径必须落在正确的店。
     * 原实现 staff($uid, 0, true) 对多店账号取 id 最小行（uid18 恒取 mer46）→ 会员订单/权益写进别家店。
     * 现在：$merIdHint 显式优先（前端切店），否则 fail-closed 解析（唯一绑定 / 唯一店主店 / 400 歧义）。
     */
    public function joinMerchant(int $uid, int $merIdHint = 0, array $opt = []): array
    {
        if (!$this->enabled()) throw new ValidateException('采购会员功能已关闭');
        $staff = app()->make(MerchantProductRepository::class)->scopedStaffRow($uid, $merIdHint, true);
        $merId = (int)$staff['mer_id'];
        $certLevel = (int)Db::name('meishida_merchant_ext')->where('mer_id', $merId)->value('cert_level');
        if ($certLevel < 1) throw new ValidateException('请先完成商家主体认证');

        $planRepo = app()->make(MemberPlanRepository::class);
        $plan = $this->resolveJoinPlan($planRepo, self::MERCHANT, (int)($opt['plan_id'] ?? 0));
        $orderRepo = app()->make(MemberOrderRepository::class);

        $base = time();
        $activeOrder = $orderRepo->activeOrder($uid, self::MERCHANT, $merId);
        if ($activeOrder && !empty($activeOrder['end_time'])) {
            $base = max($base, strtotime((string)$activeOrder['end_time']));
        } else {
            $legacy = Db::name(self::USER)->where('type', self::MERCHANT)->where('target_id', $merId)->find();
            if ($legacy && !empty($legacy['end_time'])) $base = max($base, strtotime((string)$legacy['end_time']));
        }
        $start = date('Y-m-d H:i:s');
        $end = date('Y-m-d H:i:s', $base + (int)$plan['duration_days'] * 86400);

        $order = null;
        Db::transaction(function () use ($uid, $merId, $plan, $start, $end, $orderRepo, &$order) {
            $order = $orderRepo->createOrder([
                'uid' => $uid, 'member_type' => self::MERCHANT, 'target_id' => $merId,
                'plan_id' => $plan['plan_id'], 'plan_name' => $plan['name'],
                'price' => $plan['price'], 'duration_days' => $plan['duration_days'],
                'pay_type' => 'free', 'pay_status' => 1, 'status' => 1,
                'start_time' => $start, 'end_time' => $end,
                'remark' => '0 元开通，即时生效；续期从到期日累加',
            ]);
            $now = date('Y-m-d H:i:s');
            $row = Db::name(self::USER)->where('type', self::MERCHANT)->where('target_id', $merId)->lock(true)->find();
            if ($row) {
                Db::name(self::USER)->where('member_id', (int)$row['member_id'])->update([
                    'end_time' => $end, 'status' => 1, 'plan_id' => (int)$plan['plan_id'],
                    'uid' => $uid, 'update_time' => $now,
                ]);
            } else {
                Db::name(self::USER)->insert([
                    'type' => self::MERCHANT, 'target_id' => $merId, 'uid' => $uid, 'mer_id' => $merId,
                    'plan_id' => (int)$plan['plan_id'], 'start_time' => $start, 'end_time' => $end,
                    'source' => 'free', 'status' => 1, 'create_time' => $now, 'update_time' => $now,
                ]);
            }
            $this->writeLegacyLog(self::MERCHANT, $merId, 'join', (string)$plan['price'], '', $end);
        });

        $this->issuePlanBenefits($uid, self::MERCHANT, $plan, $order);

        $status = $this->status($uid);
        return $status['merchant'];
    }

    /**
     * 我的权益与发放记录（C 端）
     */
    public function benefits(int $uid): array
    {
        $status = $this->status($uid);
        $orderRepo = app()->make(MemberOrderRepository::class);
        return [
            'benefits' => $status['benefits'],
            'logs' => $orderRepo->userBenefitLogs($uid),
            'level' => $status['level'],
            'member' => $status['buyer'],
        ];
    }

    /**
     * 月包补贴发（每日 cron）
     */
    public function issueMonthlyCoupons(): array
    {
        $period = date('Y-m');
        $planRepo = app()->make(MemberPlanRepository::class);
        $plans = [];
        foreach ($planRepo->appPlans(self::BUYER) as $plan) $plans[$plan['plan_id']] = $plan;
        $rows = Db::name(self::USER)->where('type', self::BUYER)->where('status', 1)
            ->where('end_time', '>', date('Y-m-d H:i:s'))->select()->toArray();
        $issued = 0;
        $skip = 0;
        foreach ($rows as $row) {
            $plan = $plans[(int)$row['plan_id']] ?? null;
            if ($this->issueMonthlyCoupon((int)$row['target_id'], $period, $plan)) $issued++;
            else $skip++;
        }
        return ['period' => $period, 'members' => count($rows), 'issued' => $issued, 'skipped' => $skip];
    }

    /**
     * 会员过期标记
     */
    public function syncExpire(): array
    {
        $count = Db::name(self::USER)->where('status', 1)->where('end_time', '<', date('Y-m-d H:i:s'))
            ->update(['status' => 2, 'update_time' => date('Y-m-d H:i:s')]);
        return ['expired' => $count];
    }

    /**
     * 有效买家会员（拿样额度 +1 用）：订单优先，旧表兜底
     */
    public function isBuyerMember(int $uid): bool
    {
        $order = Db::name(self::ORDER)->where('uid', $uid)->where('member_type', self::BUYER)
            ->where('pay_status', 1)->where('status', 1)
            ->where('end_time', '>', date('Y-m-d H:i:s'))->count();
        if ($order > 0) return true;
        return Db::name(self::USER)->where('type', self::BUYER)->where('target_id', $uid)
            ->where('status', 1)->where('end_time', '>', date('Y-m-d H:i:s'))->count() > 0;
    }

    /** 有效商家会员 ID（排序加权用；订单 + 旧表合并） */
    public function memberMerIds(): array
    {
        $ids = [];
        try {
            $ids = array_merge($ids, array_map('intval', Db::name(self::ORDER)
                ->where('member_type', self::MERCHANT)->where('pay_status', 1)->where('status', 1)
                ->where('end_time', '>', date('Y-m-d H:i:s'))->column('target_id')));
        } catch (\Throwable $e) {
            // 新表未建时忽略
        }
        $ids = array_merge($ids, array_map('intval', Db::name(self::USER)
            ->where('type', self::MERCHANT)->where('status', 1)
            ->where('end_time', '>', date('Y-m-d H:i:s'))->column('target_id')));
        return array_values(array_unique(array_filter($ids)));
    }

    public function isMerchantMember(int $merId): bool
    {
        return in_array($merId, $this->memberMerIds(), true);
    }

    /** 买家会员的「拿样额度 +N」N 值（按方案权益配置，兜底 1） */
    public function buyerSampleBonus(int $uid): int
    {
        if (!$this->isBuyerMember($uid)) return 0;
        $order = Db::name(self::ORDER)->where('uid', $uid)->where('member_type', self::BUYER)
            ->where('pay_status', 1)->where('status', 1)
            ->where('end_time', '>', date('Y-m-d H:i:s'))->order('order_id desc')->find();
        $plan = null;
        if ($order) {
            $plan = app()->make(MemberPlanRepository::class)->planById((int)$order['plan_id']);
        }
        if (!$plan) {
            $legacy = Db::name(self::USER)->where('type', self::BUYER)->where('target_id', $uid)->find();
            if ($legacy) $plan = app()->make(MemberPlanRepository::class)->planById((int)$legacy['plan_id']);
            if (!$plan) $plan = app()->make(MemberPlanRepository::class)->freePlan(self::BUYER);
        }
        if (!$plan) return 1;
        $value = app()->make(MemberPlanRepository::class)->benefitValue($plan['benefits'], 'sample_quota', 1);
        return max(1, (int)$value);
    }

    /**
     * 测试清理：会员/订单/权益流水/会员月包券
     */
    public function clean(): array
    {
        $couponIds = array_values(array_filter(array_map('intval',
            Db::name(self::LOG)->where('right_type', 'monthly_coupon')->column('value'))));
        if ($couponIds) {
            Db::name('store_coupon_user')->whereIn('coupon_id', $couponIds)->delete();
            Db::name('store_coupon_product')->whereIn('coupon_id', $couponIds)->delete();
            Db::name('store_coupon')->whereIn('coupon_id', $couponIds)->delete();
        }
        $users = (int)Db::name(self::USER)->count();
        $orders = (int)Db::name(self::ORDER)->count();
        Db::name(self::LOG)->where('log_id', '>', 0)->delete();
        Db::name(self::BENEFIT_LOG)->where('log_id', '>', 0)->delete();
        Db::name(self::ORDER)->where('order_id', '>', 0)->delete();
        Db::name(self::USER)->where('member_id', '>', 0)->delete();
        Db::name('store_coupon')->whereLike('title', '会员月包%')->delete();
        return ['members' => $users, 'orders' => $orders, 'coupons' => count($couponIds)];
    }

    // ---------------------------------------------------------------- helpers

    /** 选择可开通方案：指定 plan_id 优先；否则取启用中的 0 元方案 */
    private function resolveJoinPlan(MemberPlanRepository $planRepo, string $type, int $planId): array
    {
        if ($planId > 0) {
            $plan = $planRepo->planById($planId);
            if (!$plan || $plan['type'] !== $type) throw new ValidateException('会员方案不存在');
            if ((int)$plan['status'] !== 1) throw new ValidateException('该会员方案已下架');
        } else {
            $plan = $planRepo->freePlan($type);
            if (!$plan) throw new ValidateException('会员方案未配置或已下架');
        }
        if ((float)$plan['price'] > 0) {
            throw new ValidateException('该方案为付费方案，在线支付后续开放；当前仅支持 0 元方案');
        }
        return $plan;
    }

    /** 方案里的 0 元方案（无 0 元则取第一个启用方案，仅用于展示） */
    private function pickFreePlan(array $plans): ?array
    {
        foreach ($plans as $plan) {
            if ((float)$plan['price'] <= 0) return $plan;
        }
        return $plans[0] ?? null;
    }

    /**
     * 会员视图（订单优先，旧 member_user 表兜底）
     */
    private function buildMemberView(array $ctx): array
    {
        $order = $ctx['order'] ?? null;
        $lastOrder = $ctx['last_order'] ?? $order;
        $legacy = $ctx['legacy'] ?? null;
        $plans = $ctx['plans'] ?? [];
        $defaultPlan = $ctx['plan'] ?? null;

        $active = false;
        $expired = false;
        $startTime = '';
        $endTime = '';
        $planId = 0;
        $planName = '';
        $orderNo = '';
        $orderId = 0;

        if ($order) {
            $active = true;
            $startTime = (string)$order['start_time'];
            $endTime = (string)$order['end_time'];
            $planId = (int)$order['plan_id'];
            $planName = (string)$order['plan_name'];
            $orderNo = (string)$order['order_no'];
            $orderId = (int)$order['order_id'];
        } elseif ($legacy && (int)($legacy['status'] ?? 0) === 1
            && !empty($legacy['end_time']) && strtotime((string)$legacy['end_time']) > time()) {
            $active = true;
            $startTime = (string)($legacy['start_time'] ?? '');
            $endTime = (string)($legacy['end_time'] ?? '');
            $planId = (int)($legacy['plan_id'] ?? 0);
        } elseif ($lastOrder && !empty($lastOrder['end_time']) && strtotime((string)$lastOrder['end_time']) <= time()) {
            $expired = true;
            $startTime = (string)$lastOrder['start_time'];
            $endTime = (string)$lastOrder['end_time'];
            $planId = (int)$lastOrder['plan_id'];
            $planName = (string)$lastOrder['plan_name'];
            $orderNo = (string)$lastOrder['order_no'];
            $orderId = (int)$lastOrder['order_id'];
        } elseif ($legacy && !empty($legacy['end_time'])) {
            $expired = true;
            $startTime = (string)($legacy['start_time'] ?? '');
            $endTime = (string)($legacy['end_time'] ?? '');
            $planId = (int)($legacy['plan_id'] ?? 0);
        }

        $plan = null;
        foreach ($plans as $item) {
            if ((int)$item['plan_id'] === $planId) { $plan = $item; break; }
        }
        if (!$plan) $plan = $defaultPlan;
        if (!$plan && $plans) $plan = $plans[0];
        if ($plan) {
            if ($planName === '') $planName = (string)$plan['name'];
            if ($planId <= 0) $planId = (int)$plan['plan_id'];
        }

        $endTs = $endTime ? strtotime($endTime) : 0;
        $daysLeft = $active && $endTs > 0 ? max(0, (int)ceil(($endTs - time()) / 86400)) : 0;
        $memberBenefits = [];
        if ($plan) {
            foreach ($plan['benefits'] as $benefit) {
                if ((int)($benefit['status'] ?? 1) !== 1) continue;
                $meta = self::benefitMeta((string)$benefit['code']);
                $memberBenefits[] = [
                    'code' => (string)$benefit['code'],
                    'name' => (string)$benefit['name'],
                    'desc' => (string)$benefit['desc'],
                    'value' => (float)$benefit['value'],
                    'icon' => $meta['icon'],
                    'source' => 'member',
                    'source_name' => $plan['name'],
                    'status' => 1,
                ];
            }
        }

        $priceText = $plan ? (string)$plan['price_text'] : '0 元开通';
        $duration = $plan ? (int)$plan['duration_days'] : self::DAYS;
        $endText = $endTime ? date('Y.m.d', $endTs) : '';
        $memberType = (string)($ctx['member_type'] ?? self::BUYER);
        $title = $memberType === self::MERCHANT ? '商家会员' : '采购会员';

        if ($active) {
            $note = ($planName ?: $title) . ' · 至 ' . ($endText ?: '--') . ' · 剩 ' . $daysLeft . ' 天';
            $stateText = '有效中';
        } elseif ($expired) {
            $note = $title . '已过期，续期后继续享会员权益';
            $stateText = '已过期';
        } else {
            $sampleBenefit = $this->planBenefitValue($plan, 'sample_quota', 1);
            $note = $memberType === self::BUYER
                ? '认证买家专享 · 每月多 ' . (int)$sampleBenefit . ' 次拿样额度'
                : '商户管理员认证后可开通 · C 端排序加权';
            $stateText = '未开通';
        }

        return [
            'is_member' => $active,
            'status' => $active ? 1 : ($expired ? 2 : 0),
            'state_text' => $stateText,
            'member_type' => $memberType,
            'plan_id' => $planId,
            'plan_name' => $planName ?: $title,
            'price' => $plan['price'] ?? '0.00',
            'price_text' => $priceText,
            'duration_days' => $duration,
            'duration_text' => $duration . ' 天',
            'start_time' => $startTime,
            'end_time' => $endTime,
            'end_text' => $endText,
            'days_left' => $daysLeft,
            'order_no' => $orderNo,
            'order_id' => $orderId,
            'benefits' => $memberBenefits,
            'rights' => $plan['rights'] ?? [],
            'note' => $note,
            'join_text' => $active ? ('续期 +' . $duration . ' 天') : $priceText,
        ];
    }

    /** 会员方案权益值（兜底） */
    private function planBenefitValue(?array $plan, string $code, float $default = 0): float
    {
        if (!$plan) return $default;
        return app()->make(MemberPlanRepository::class)->benefitValue($plan['benefits'], $code, $default);
    }

    /**
     * 合并展示权益：会员权益 + 当前等级权益（去重，只含 status=1）
     */
    private function displayBenefits(array $buyer, array $levelInfo): array
    {
        $list = [];
        $seen = [];
        foreach (($buyer['benefits'] ?? []) as $benefit) {
            $code = (string)$benefit['code'];
            $seen[$code] = true;
            $list[] = $benefit;
        }
        foreach (($levelInfo['benefits'] ?? []) as $benefit) {
            if ((int)($benefit['status'] ?? 1) !== 1) continue;
            $code = (string)$benefit['code'];
            if (isset($seen[$code])) continue;
            $meta = self::benefitMeta($code);
            $list[] = [
                'code' => $code,
                'name' => (string)$benefit['name'],
                'desc' => (string)$benefit['desc'],
                'value' => (float)$benefit['value'],
                'icon' => $meta['icon'],
                'source' => 'level',
                'source_name' => (string)($levelInfo['level_name'] ?? ''),
                'status' => 1,
            ];
        }
        return $list;
    }

    /** 等级卡片 payload（小程序直接渲染） */
    private function levelPayload(array $levelInfo): array
    {
        if (!$levelInfo) return $this->emptyLevelInfo();
        $score = (int)($levelInfo['score'] ?? 0);
        $scoreMax = (int)($levelInfo['score_max'] ?? 100);
        return [
            'level' => (int)($levelInfo['level'] ?? 0),
            'level_code' => (string)($levelInfo['level_code'] ?? 'L' . (int)($levelInfo['level'] ?? 0)),
            'name' => (string)($levelInfo['level_name'] ?? ''),
            'score' => $score,
            'score_max' => $scoreMax,
            'score_pct' => $scoreMax > 0 ? min(100, (int)round($score * 100 / $scoreMax)) : 0,
            'benefits' => array_values(array_filter(($levelInfo['benefits'] ?? []), fn($b) => (int)($b['status'] ?? 1) === 1)),
            'rights' => $levelInfo['rights'] ?? [],
            'next' => $levelInfo['next'] ?? null,
            'progress_text' => $this->progressText($levelInfo),
            'quarter' => (string)($levelInfo['quarter'] ?? ''),
        ];
    }

    /** 进度文案（小程序等级卡 / 我的页共用） */
    private function progressText(array $levelInfo): string
    {
        $next = $levelInfo['next'] ?? null;
        if (!$next) return '已达最高等级';
        $text = '距 ' . $next['level_code'] . ' ' . $next['level_name'];
        if ((int)($next['need_score'] ?? 0) > 0) return $text . ' 还差 ' . (int)$next['need_score'] . ' 分';
        if (!empty($next['condition_text'])) return $text . '：' . $next['condition_text'];
        return $text;
    }

    /**
     * 会员功能总开关：读 msd_member_enabled（2026-12-13 关闭期；缺省/异常一律视为关闭，fail-safe）
     * 关闭期口径：只拒写接口 + 下发前端显隐字段，读接口照常返回（避免「我的」页 loadMember 提前 return）。
     */
    private function enabled(): bool
    {
        try {
            return systemConfigNoCache('msd_member_enabled') === '1';
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** 页面文案（全部由接口下发，小程序不再写死） */
    private function pageCopy(?array $plan, array $buyer): array
    {
        $priceText = $plan['price_text'] ?? '0 元开通';
        $duration = (int)($plan['duration_days'] ?? self::DAYS);
        $sampleQuota = (int)$this->planBenefitValue($plan, 'sample_quota', 1);
        return [
            'notice' => $this->enabled() ? '' : '采购会员功能已关闭，后续开放另行通知',
            'hero_sub' => $priceText . ' · 体验 ' . $duration . ' 天 · 只加服务与曝光，不改商品价格',
            'join_agree' => '我已阅读并同意会员服务说明：' . $priceText . '，有效期 ' . $duration . ' 天，可续期；'
                . '会员仅提供服务权益与曝光排序，不参与商品价格、档位价与券门槛计算；到期未续期自动失效。',
            'rule' => '会员为服务权益版，' . $priceText . '；有效期 ' . $duration . ' 天，续期从当前到期日累加；'
                . '会员只提供服务权益与 C 端曝光排序，不参与商品价格、档位价与券门槛计算；到期未续期自动失效。',
            'sample_hint' => '认证买家专享 · 每月多 ' . $sampleQuota . ' 次拿样额度',
            'level_link' => '查看等级规则与分数构成',
            'benefit_title' => '会员权益',
            'level_title' => '采购等级',
            'member_title' => '采购会员',
            'join_success' => '开通成功',
        ];
    }

    private function emptyLevelInfo(): array
    {
        return [
            'level' => 0, 'level_code' => 'L0', 'level_name' => '新客', 'score' => 0,
            'score_max' => 100, 'rights' => [], 'benefits' => [], 'levels' => [],
            'next' => ['level' => 1, 'level_code' => 'L1', 'level_name' => '认证买家', 'need_score' => 20, 'condition_text' => '完成采购商认证'],
            'breakdown' => ['cert' => 0, 'pref' => 0, 'purchase' => 0, 'fulfill' => 0, 'repurchase' => 0],
            'quarter' => app()->make(BuyerLevelRepository::class)->quarterLabel(),
        ];
    }

    /** 开通后按方案权益逐条发放 + 落记录 */
    private function issuePlanBenefits(int $uid, string $memberType, array $plan, array $order): void
    {
        $orderRepo = app()->make(MemberOrderRepository::class);
        $period = date('Y-m');
        $expire = (string)($order['end_time'] ?? '');
        foreach ($plan['benefits'] as $benefit) {
            if ((int)($benefit['status'] ?? 1) !== 1) continue;
            $code = (string)$benefit['code'];
            if ($code === 'monthly_coupon') {
                // 走真实发券；内部会写 benefit_log
                $this->issueMonthlyCoupon($uid, $period, $plan, $order);
                continue;
            }
            $orderRepo->writeLog([
                'uid' => $uid, 'member_type' => $memberType, 'source' => 'member',
                'benefit_type' => $code, 'benefit_name' => (string)$benefit['name'],
                'amount' => (float)$benefit['value'], 'period' => $period,
                'status' => 1, 'expire_time' => $expire ?: null,
                'remark' => '开通发放', 'order_id' => (int)($order['order_id'] ?? 0),
            ]);
        }
    }

    private function writeLegacyLog(string $type, int $targetId, string $rightType, string $value, string $period, ?string $expire = null): void
    {
        Db::name(self::LOG)->insert([
            'type' => $type,
            'target_id' => $targetId,
            'right_type' => $rightType,
            'value' => $value,
            'period' => $period,
            'status' => 1,
            'expire_time' => $expire,
            'create_time' => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * 发当月平台券（同月幂等）；金额/名称由方案权益配置决定
     */
    private function issueMonthlyCoupon(int $uid, string $period = '', ?array $plan = null, ?array $order = null): bool
    {
        $period = $period ?: date('Y-m');
        $exists = Db::name(self::LOG)->where('type', self::BUYER)->where('target_id', $uid)
            ->where('right_type', 'monthly_coupon')->where('period', $period)->find();
        if ($exists) return false;

        if (!$plan) $plan = app()->make(MemberPlanRepository::class)->freePlan(self::BUYER);
        $amount = $this->planBenefitValue($plan, 'monthly_coupon', 5);
        if ($amount <= 0) return false;
        $amountText = number_format($amount, 2, '.', '');
        $amountShort = rtrim(rtrim($amountText, '0'), '.');

        $now = time();
        $couponId = (int)Db::name('store_coupon')->insertGetId([
            'mer_id' => 0,
            'is_timeout' => 0,
            'start_time' => date('Y-m-d H:i:s', $now),
            'end_time' => date('Y-m-d H:i:s', $now + 30 * 86400),
            'is_limited' => 1,
            'total_count' => 1,
            'remain_count' => 1,
            'send_type' => 0,
            'full_reduction' => 0,
            'title' => '会员月包-' . $amountShort . '元平台券-' . $period,
            'coupon_price' => $amountText,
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
        $coupon = StoreCoupon::find($couponId);
        if (!$coupon) throw new ValidateException('会员券创建失败');
        app()->make(StoreCouponRepository::class)->sendCoupon($coupon, $uid, 'send');
        $expire = date('Y-m-d H:i:s', $now + 30 * 86400);
        $this->writeLegacyLog(self::BUYER, $uid, 'monthly_coupon', (string)$couponId, $period, $expire);
        app()->make(MemberOrderRepository::class)->writeLog([
            'uid' => $uid, 'member_type' => self::BUYER, 'source' => 'member',
            'benefit_type' => 'monthly_coupon', 'benefit_name' => '每月平台券',
            'amount' => $amount, 'value' => (string)$couponId, 'period' => $period,
            'status' => 1, 'expire_time' => $expire, 'remark' => '会员月包自动发放',
            'order_id' => (int)($order['order_id'] ?? 0),
        ]);
        return true;
    }
}
