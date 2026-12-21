<?php
// +----------------------------------------------------------------------
// | 每食达二开：采购商等级（D-475 / 阶段 5 · A3；2026-12-12 方案 B 改造）
// | 口径（规划第 2 节）：行为积分制 0–100；等级 L1/L2/L3 由后台「等级规则」表驱动。
// |   认证 +20（eb_user.customer_type 属四类客户即视为资质已定档）
// |   采购偏好 +5（eb_meishida_buyer_pref 三项齐全）
// |   累计采购 10/25/40（净采购额 = 实付-运费-已完成退款，取最高档不叠加）
// |   履约 15/20（近 90 天已支付订单 ≥3 才计；取消率 <5% / <2%）
// |   复购 +10（有效已支付订单 ≥3）
// | 升级条件（后台可配）：认证 / 活跃分 / 有效订单数 / 累计采购 / 注册天数；
// | 命中「全部条件」的最高等级即当前等级；下一级未满足项用于小程序进度展示。
// | 红线：等级只给服务权益，不参与任何价格；本仓库不读写价格/成本定价字段。
// | 2026-12-15 阶段二（1.0.269）：等级权益/拿样额度按后台「等级规则」配置驱动
// |   - 规则存在：权益/额度以配置为准（显式 0 即 0，不回落常量）；规则表空才回落常量；
// |   - detail() 每级附 sample_quota（小数→整数次/月）；实际资格与拿样校验见 BuyerRightsRules；
// |   - 等级仍不参与任何价格计算。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use app\common\services\meishida\BuyerRightsRules;
use think\exception\ValidateException;
use think\facade\Db;

class BuyerLevelRepository
{
    const LEVEL = 'meishida_buyer_level';
    const AUDIT = 'meishida_buyer_level_audit';
    const PREF = 'meishida_buyer_pref';

    /** 四类客户类型：非空即视为采购资质已定档（试行映射） */
    const CUSTOMER_TYPES = ['wholesale', 'chain', 'restaurant', 'canteen'];

    /** 等级名兜底（L0 未定级） */
    const LEVEL_NAMES = [0 => '新客', 1 => '认证买家', 2 => '活跃买家', 3 => '核心买家'];

    /** 各级兜底权益（只给服务，不碰价格；表空时使用） */
    const LEVEL_RIGHTS = [0 => [], 1 => ['每月 1 次拿样额度'], 2 => ['每月 2 次拿样额度'], 3 => ['每月 3 次拿样额度']];

    /** 晋级兜底分数（表空时使用） */
    const NEXT_SCORE = [0 => 20, 1 => 40, 2 => 60, 3 => null];

    /** 拿样额度兜底（次/月） */
    const LEVEL_QUOTA = [0 => 0, 1 => 1, 2 => 2, 3 => 3];

    /** 分数构成口径（小程序「分数构成」页直接渲染） */
    const SCORE_RULES = [
        ['key' => 'cert', 'label' => '认证资质', 'hint' => '客户类型已定档 +20'],
        ['key' => 'pref', 'label' => '采购偏好', 'hint' => '完善偏好 +5'],
        ['key' => 'purchase', 'label' => '累计采购', 'hint' => '5千/2万/5万 → 10/25/40'],
        ['key' => 'fulfill', 'label' => '履约表现', 'hint' => '近90天取消率 <5% / <2%'],
        ['key' => 'repurchase', 'label' => '复购', 'hint' => '有效订单 ≥3 次 +10'],
    ];

    /** 实时计算（只读，不落库）：分数、等级、明细 */
    public function compute(int $uid): array
    {
        $user = Db::name('user')->where('uid', $uid)->field('uid,customer_type,create_time')->find();
        if (!$user) throw new ValidateException('用户不存在');

        $certScore = in_array((string)($user['customer_type'] ?? ''), self::CUSTOMER_TYPES, true) ? 20 : 0;

        $pref = Db::name(self::PREF)->where('uid', $uid)->find();
        $prefScore = 0;
        if ($pref && (int)($pref['monthly_range'] ?? 0) > 0 && (int)($pref['pack_form'] ?? 0) > 0
            && trim((string)($pref['cate_ids'] ?? '')) !== '') {
            $prefScore = 5;
        }

        // 累计采购：已支付订单（含已退款单）实付-运费，再扣已完成退款
        $orderWhere = ['uid' => $uid, 'paid' => 1, 'is_del' => 0];
        $gross = (float)Db::name('store_order')->where($orderWhere)->sum('pay_price')
            - (float)Db::name('store_order')->where($orderWhere)->sum('pay_postage');
        $refunded = 0.0;
        $refundRows = Db::name('store_refund_order')->where('uid', $uid)->where('status', 3)->where('is_del', 0)
            ->field('SUM(refund_price) rp, SUM(COALESCE(refund_postage,0)) rf')->find();
        if ($refundRows) {
            $refunded = (float)($refundRows['rp'] ?? 0) - (float)($refundRows['rf'] ?? 0);
        }
        $netPurchase = max(0.0, round($gross - $refunded, 2));
        $purchaseScore = $netPurchase >= 50000 ? 40 : ($netPurchase >= 20000 ? 25 : ($netPurchase >= 5000 ? 10 : 0));

        // 有效已支付订单（排除已退款 status=-1）
        $paidOrders = (int)Db::name('store_order')->where('uid', $uid)->where('paid', 1)->where('is_del', 0)
            ->where('status', '>=', 0)->count();

        // 近 90 天取消率
        $since = date('Y-m-d H:i:s', time() - 90 * 86400);
        $recentOrders = (int)Db::name('store_order')->where('uid', $uid)->where('create_time', '>=', $since)->count();
        $cancelIds = Db::name('store_order_status')->alias('s')
            ->join('store_order o', 'o.order_id = s.order_id')
            ->where('o.uid', $uid)
            ->where('s.change_type', 'cancel')
            ->where('s.change_time', '>=', $since)
            ->column('s.order_id');
        $canceled = count(array_unique(array_map('intval', $cancelIds)));
        $cancelRate = $recentOrders > 0 ? round($canceled * 100 / $recentOrders, 2) : 0.0;

        $fulfillScore = 0;
        if ($recentOrders >= 3) {
            $fulfillScore = $cancelRate < 2 ? 20 : ($cancelRate < 5 ? 15 : 0);
        }
        $repurchaseScore = $paidOrders >= 3 ? 10 : 0;

        // 纠纷：当前无平台仲裁入口，恒 0（遗留，待售后平台介入落地）
        $disputeCount = 0;

        $score = min(100, $certScore + $prefScore + $purchaseScore + $fulfillScore + $repurchaseScore);

        // 注册天数（升级条件可选维度）
        $createTs = strtotime((string)($user['create_time'] ?? '')) ?: time();
        $activeDays = max(0, (int)floor((time() - $createTs) / 86400));

        $ctx = [
            'score' => $score,
            'cert' => $certScore > 0 ? 1 : 0,
            'paid_orders' => $paidOrders,
            'total_purchase' => $netPurchase,
            'active_days' => $activeDays,
        ];
        $match = app()->make(MemberLevelRepository::class)->match($ctx);

        return [
            'uid' => $uid,
            'quarter' => $this->quarterLabel(),
            'score' => $score,
            'level' => (int)$match['level'],
            'breakdown' => [
                'cert' => $certScore,
                'pref' => $prefScore,
                'purchase' => $purchaseScore,
                'fulfill' => $fulfillScore,
                'repurchase' => $repurchaseScore,
            ],
            'total_purchase' => $netPurchase,
            'paid_orders' => $paidOrders,
            'cancel_rate' => $cancelRate,
            'dispute_count' => $disputeCount,
            'active_days' => $activeDays,
            'next_rule' => $match['next'],
        ];
    }

    /** 读取等级详情（实时计算，不落库；供 C 端展示） */
    public function detail(int $uid): array
    {
        $info = $this->compute($uid);
        $level = (int)$info['level'];
        $levelRepo = app()->make(MemberLevelRepository::class);

        $reduced = $this->reduceInfo($level, $levelRepo);
        $info['level_name'] = $reduced['level_name'];
        $info['level_code'] = $reduced['level_code'];
        $info['score_max'] = 100;
        $info['rights'] = $reduced['rights'];
        $info['benefits'] = $reduced['benefits'];
        $info['sample_quota'] = $reduced['sample_quota'];
        $info['score_rules'] = self::SCORE_RULES;

        $nextRule = $info['next_rule'] ?? null;
        $next = null;
        if ($nextRule) {
            $needScore = max(0, (int)($nextRule['condition']['min_score'] ?? 0) - (int)$info['score']);
            $needOrders = max(0, (int)($nextRule['condition']['min_orders'] ?? 0) - (int)$info['paid_orders']);
            $needPurchase = max(0.0, (float)($nextRule['condition']['min_purchase'] ?? 0) - (float)$info['total_purchase']);
            $next = [
                'level' => (int)$nextRule['level'],
                'level_code' => (string)$nextRule['level_code'],
                'level_name' => (string)$nextRule['name'],
                'need_score' => $needScore,
                'need_orders' => $needOrders,
                'need_purchase' => $needPurchase,
                'condition_text' => $this->nextPendingText($nextRule['condition'], $info),
            ];
        }
        $info['next'] = $next;

        // 等级规则列表（小程序「等级规则」页展示；只含启用等级）
        $rules = $levelRepo->rules(true);
        usort($rules, fn($a, $b) => $a['level'] <=> $b['level']);
        $levelRules = [];
        foreach ($rules as $rule) {
            $levelRules[] = [
                'level' => (int)$rule['level'],
                'level_code' => (string)$rule['level_code'],
                'name' => (string)$rule['name'],
                'condition_text' => (string)$rule['condition_text'],
                'condition' => $rule['condition'],
                'benefits' => array_values(array_filter($rule['benefits'], fn($b) => (int)($b['status'] ?? 1) === 1)),
                'sample_quota' => $this->sampleQuota((int)$rule['level']),
                'is_current' => (int)$rule['level'] === $level,
            ];
        }
        $info['levels'] = $levelRules;
        return $info;
    }

    /** 计算并落快照；$review=true 为季度评审（满足降级条件等级 -1） */
    public function refresh(int $uid, string $operator = 'cli', bool $review = false): array
    {
        $info = $this->compute($uid);
        $level = (int)$info['level'];
        $reason = $review ? '季度评审' : '常规快照';
        if ($review && ($info['cancel_rate'] > 15 || $info['dispute_count'] >= 2)) {
            $level = max(0, $level - 1);
            $reason = '季度评审降级：取消率>15%或纠纷≥2';
        }

        $prev = Db::name(self::LEVEL)->where('uid', $uid)->find();
        $fromLevel = $prev ? (int)$prev['level'] : -1;
        $now = time();
        $data = [
            'score' => $info['score'],
            'level' => $level,
            'cert_score' => $info['breakdown']['cert'],
            'pref_score' => $info['breakdown']['pref'],
            'purchase_score' => $info['breakdown']['purchase'],
            'fulfill_score' => $info['breakdown']['fulfill'],
            'repurchase_score' => $info['breakdown']['repurchase'],
            'total_purchase' => $info['total_purchase'],
            'paid_orders' => $info['paid_orders'],
            'cancel_rate' => $info['cancel_rate'],
            'dispute_count' => $info['dispute_count'],
            'quarter' => $info['quarter'],
            'update_time' => $now,
        ];
        if ($prev) {
            Db::name(self::LEVEL)->where('uid', $uid)->update($data);
        } else {
            $data['uid'] = $uid;
            $data['create_time'] = $now;
            Db::name(self::LEVEL)->insert($data);
        }

        $changed = $fromLevel !== $level;
        if ($changed) {
            Db::name(self::AUDIT)->insert([
                'uid' => $uid,
                'from_level' => $fromLevel,
                'to_level' => $level,
                'score' => $info['score'],
                'quarter' => $info['quarter'],
                'reason' => $reason,
                'operator' => $operator,
                'create_time' => $now,
            ]);
        }

        return [
            'uid' => $uid,
            'score' => $info['score'],
            'level' => $level,
            'level_name' => app()->make(MemberLevelRepository::class)->nameOf($level),
            'from_level' => $fromLevel,
            'changed' => $changed,
            'review' => $review,
            'reason' => $reason,
            'breakdown' => $info['breakdown'],
            'total_purchase' => $info['total_purchase'],
            'paid_orders' => $info['paid_orders'],
            'cancel_rate' => $info['cancel_rate'],
        ];
    }

    /**
     * 运营降级（刷样异常等）：当前等级 -1，最低 L0，写审计
     */
    public function downgrade(int $uid, string $reason, string $operator = 'sample_abuse'): array
    {
        $row = Db::name(self::LEVEL)->where('uid', $uid)->find();
        if (!$row) {
            $this->refresh($uid, $operator, false);
            $row = Db::name(self::LEVEL)->where('uid', $uid)->find();
        }
        $from = (int)($row['level'] ?? 0);
        $to = max(0, $from - 1);
        if ($to !== $from) {
            Db::name(self::LEVEL)->where('uid', $uid)->update([
                'level' => $to,
                'update_time' => time(),
            ]);
            Db::name(self::AUDIT)->insert([
                'uid' => $uid,
                'from_level' => $from,
                'to_level' => $to,
                'score' => (int)($row['score'] ?? 0),
                'quarter' => $this->quarterLabel(),
                'reason' => $reason,
                'operator' => $operator,
                'create_time' => time(),
            ]);
        }
        return ['uid' => $uid, 'from_level' => $from, 'to_level' => $to, 'changed' => $to !== $from, 'reason' => $reason];
    }

    /** 全量刷新（运营/季度评审用） */
    public function syncAll(string $operator = 'cli', bool $review = false): array
    {
        $uids = Db::name('user')->order('uid ASC')->column('uid');
        $changed = 0;
        $items = [];
        foreach ($uids as $uid) {
            try {
                $res = $this->refresh((int)$uid, $operator, $review);
                if ($res['changed']) {
                    $changed++;
                    $items[] = $res;
                }
            } catch (\Throwable $e) {
                // 单用户异常不阻断全量
                continue;
            }
        }
        return ['total' => count($uids), 'changed' => $changed, 'items' => $items, 'review' => $review];
    }

    /**
     * 等级对应拿样额度（次/月；配置驱动）
     * 规则存在：取启用中的 sample_quota 值（无该项/停用/显式 0 = 0）；
     * 规则表空/该级未启用：回落兜底常量（L1=1/L2=2/L3=3）。
     */
    public function sampleQuota(int $level): int
    {
        $rule = app()->make(MemberLevelRepository::class)->ruleByLevel($level);
        return BuyerRightsRules::levelQuotaFromBenefits($rule ? $rule['benefits'] : [], $level, $rule !== null);
    }

    public function quarterLabel(?int $timestamp = null): string
    {
        $timestamp = $timestamp ?? time();
        return date('Y', $timestamp) . 'Q' . (int)ceil((int)date('n', $timestamp) / 3);
    }

    /** 等级信息降维：名称/权益/拿样额度（规则存在→按配置；规则表空→回落常量） */
    private function reduceInfo(int $level, MemberLevelRepository $levelRepo): array
    {
        $rule = $levelRepo->ruleByLevel($level);
        $benefits = [];
        if ($rule) {
            foreach ($rule['benefits'] as $benefit) {
                if ((int)($benefit['status'] ?? 1) === 1) $benefits[] = $benefit;
            }
        }
        $rights = [];
        foreach ($benefits as $benefit) $rights[] = (string)$benefit['name'];
        // 规则存在时：不回落常量（管理员停用/清空权益 = 不展示、不承诺）；仅规则表空时回落
        if (!$rule) $rights = self::LEVEL_RIGHTS[$level] ?? [];
        $quota = BuyerRightsRules::levelQuotaFromBenefits($rule ? $rule['benefits'] : [], $level, $rule !== null);
        return [
            'level_name' => $rule ? (string)$rule['name'] : (self::LEVEL_NAMES[$level] ?? ('L' . $level)),
            'level_code' => $rule ? (string)$rule['level_code'] : ('L' . $level),
            'rights' => $rights,
            'benefits' => $benefits,
            'sample_quota' => $quota,
        ];
    }

    /** 下一级的未满足项文案（小程序进度展示） */
    private function nextPendingText(array $cond, array $info): string
    {
        $parts = [];
        if (!empty($cond['require_cert']) && empty($info['breakdown']['cert'])) $parts[] = '完成采购商认证';
        $needScore = (int)($cond['min_score'] ?? 0) - (int)$info['score'];
        if ($needScore > 0) $parts[] = '还差 ' . $needScore . ' 分';
        $needOrders = (int)($cond['min_orders'] ?? 0) - (int)$info['paid_orders'];
        if ($needOrders > 0) $parts[] = '再完成 ' . $needOrders . ' 单有效订单';
        $needPurchase = (float)($cond['min_purchase'] ?? 0) - (float)$info['total_purchase'];
        if ($needPurchase > 0) $parts[] = '累计采购再 ¥' . number_format($needPurchase, 2, '.', '');
        $needDays = (int)($cond['min_active_days'] ?? 0) - (int)($info['active_days'] ?? 0);
        if ($needDays > 0) $parts[] = '注册再满 ' . $needDays . ' 天';
        return $parts ? implode('、', $parts) : '条件已满足';
    }
}
