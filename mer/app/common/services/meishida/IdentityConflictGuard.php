<?php
// +----------------------------------------------------------------------
// | 每食达：兼身份「单笔订单禁双拿」统一判定守卫（B 方案，2026-12-12 老板拍板）
// | 口径（唯一真源）：
// |   1) 允许同一 uid 同时拥有商户侧（管理员/业务员/销售员）与平台角色（分销员/团长/
// |      推广员/达人/区域合伙人/服务商），不做身份互斥、不清理存量；
// |   2) 按「单笔订单」判定，同一笔订单同一 uid 只能命中一条收益：
// |      平台分润 or 商户销售员提成，不得同时入账；
// |   3) 优先商户销售员提成（钱从商户留存出，不占平台池）；该 uid 是本单商户的商户侧
// |      人员时，本单平台分润不发（禁止商户侧自拿）；
// |   4) 多平台角色同时命中同一单：按优先级取一
// |      分销员 > 团长 > 推广员 > 达人 > 区域合伙人 > 服务商，其余记跳过原因；
// |   5) 只对「兼身份 uid」做判定并写冲突日志；无兼身份场景金额与改造前逐分一致；
// |   6) 守卫读库异常一律降级放行（allow）并 Log::warning，绝不因守卫故障漏发收益。
// | 调用点：RoleIncomeRepository（订单分润入账前）/ GroupBuyRepository（团长团购结算入账前）
// |         / PromoterRepository（推广员首单奖励前）/ MeishidaStarRecruitRepository（达人佣金入账前）
// |         / StaffCommissionRepository（销售员提成生成与生效前）
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use think\facade\Db;
use think\facade\Log;

class IdentityConflictGuard
{
    /** 候选收益类型：平台角色收益 / 商户销售员提成 */
    const T_PLATFORM = 'platform';
    const T_STAFF = 'staff_commission';

    /** 平台角色中文名 */
    const ROLE_NAMES = [
        'salesman' => '平台分销员',
        'distributor' => '平台分销员',
        'leader' => '平台团长',
        'leader_l1' => '一级团长',
        'leader_l2' => '二级团长',
        'promoter' => '平台推广员',
        'star' => '平台达人',
        'province' => '省合伙人',
        'city' => '城市合伙人',
        'service_provider' => '平台服务商',
        'platform_staff' => '平台业务员',
    ];

    /**
     * 平台角色优先级：数字越小越优先（老板拍板：分销员 > 团长 > 推广员 > 达人；
     * 区域合伙人/服务商为区域或商户级绑定，排在达人之后，仅用于兜底判重）
     */
    const PLATFORM_PRIORITY = [
        'salesman' => 10,
        'distributor' => 10,
        'leader' => 20,
        'leader_l1' => 20,
        'leader_l2' => 20,
        'promoter' => 30,
        'star' => 40,
        'province' => 50,
        'city' => 50,
        'service_provider' => 60,
        'platform_staff' => 70,
    ];

    /** 同级优先级决胜顺序（仅用于同一 uid 多角色同单去重） */
    const PRIORITY_ORDER = [
        'salesman', 'distributor', 'leader', 'leader_l1', 'leader_l2',
        'promoter', 'star', 'province', 'city', 'service_provider', 'platform_staff',
    ];

    /** 商户侧角色（A 域）中文名 */
    const MERCHANT_SIDE_NAMES = [
        1 => '商户管理员',
        2 => '商户业务员',
        3 => '商户销售员',
    ];

    /** 冲突原因码中文名（后台筛选/展示用） */
    const REASON_TEXT = [
        'MERCHANT_SELF_DEAL' => '商户侧自拿拦截',
        'STAFF_COMMISSION_TAKEN' => '本单已发销售员提成',
        'ROLE_PRIORITY' => '多平台角色按优先级跳过',
        'PLATFORM_INCOME_EXISTS' => '本单已发其它平台收益',
        'PLATFORM_PRIORITY_LOWER_PAID' => '低优先级已先入账（转人工）',
        'PLATFORM_INCOME_TAKEN' => '本单已发平台分润（提成不发）',
        'DISTRIBUTOR_ACQ_ORDER' => '分销员成交单（推广奖励不发）',
    ];

    /** 请求内缓存：uid => 平台角色 key 列表 */
    private static $roleCache = [];
    /** 请求内缓存：uid:merId => 商户侧身份行（false=无） */
    private static $merchantSideCache = [];

    // =================================================================
    // 对外入口
    // =================================================================

    /**
     * 生产入口：判定某 uid 在某订单上能否拿某类收益
     * @param int $uid     收益人
     * @param int $orderId 订单ID（达人成交等无订单场景传 0，用 biz_scope 区分）
     * @param int $merId   本单所属商户
     * @param string $candidate 候选类型：platform:salesman / platform:leader / platform:promoter
     *                          / platform:star / platform:province / platform:city / platform:service_provider
     *                          / staff_commission
     * @param array $ctx 上下文（可选）：siblings=本单同 uid 命中的其它平台角色；
     *                   amount=候选金额；source=调用来源；biz_scope；dry_run=1 只判不写日志；
     *                   以及 merchant_side/platform_roles/existing_platform/existing_staff_commission 覆盖项（测试用）
     * @return array{allow:bool,code:string,reason:string,hit_type:string,candidate:string,candidate_name:string,hit_name:string,degraded?:bool}
     */
    public function judge(int $uid, int $orderId, int $merId, string $candidate, array $ctx = []): array
    {
        $ctx['uid'] = $uid;
        $ctx['order_id'] = $orderId;
        $ctx['mer_id'] = $merId;
        $ctx['candidate'] = $candidate;
        $ctx['source'] = (string)($ctx['source'] ?? '');
        $ctx['biz_scope'] = (string)($ctx['biz_scope'] ?? ($orderId > 0 ? 'order:' . $orderId : ''));

        try {
            if ($uid > 0) {
                if (!array_key_exists('merchant_side', $ctx)) {
                    $ctx['merchant_side'] = $this->merchantSide($uid, $merId);
                }
                if (!array_key_exists('platform_roles', $ctx)) {
                    $ctx['platform_roles'] = $this->platformRoles($uid);
                }
                if (!array_key_exists('existing_platform', $ctx)) {
                    $ctx['existing_platform'] = $orderId > 0 ? $this->existingPlatformIncome($uid, $orderId) : [];
                }
                if (!array_key_exists('existing_staff_commission', $ctx)) {
                    $ctx['existing_staff_commission'] = $orderId > 0 && $this->hasStaffCommission($uid, $orderId);
                }
            }
            $result = $this->decide($ctx);
        } catch (\Throwable $e) {
            Log::warning('[identity-conflict] 守卫读库异常，降级放行 uid=' . $uid . ' order=' . $orderId
                . ' candidate=' . $candidate . ' err=' . $e->getMessage());
            return [
                'allow' => true,
                'code' => 'GUARD_DEGRADED',
                'reason' => '身份冲突守卫异常，按原逻辑放行',
                'hit_type' => '',
                'candidate' => $candidate,
                'candidate_name' => $this->candidateName($candidate),
                'hit_name' => '',
                'degraded' => true,
            ];
        }

        if (empty($result['allow']) && empty($ctx['dry_run'])) {
            try {
                $this->writeConflict($ctx, $result);
            } catch (\Throwable $e) {
                // 日志表缺失/异常绝不阻断收益主流程
                Log::warning('[identity-conflict] 写冲突日志失败 uid=' . $uid . ' order=' . $orderId
                    . ' code=' . (string)($result['code'] ?? '') . ' err=' . $e->getMessage());
            }
        }
        return $result;
    }

    /**
     * 纯逻辑判定（不读库、不写库，供单测与影子回归）
     * @param array $ctx 必填：uid, candidate；平台候选需 mer_id/merchant_side 等（缺失按放行处理）
     */
    public function decide(array $ctx): array
    {
        $uid = (int)($ctx['uid'] ?? 0);
        $candidate = (string)($ctx['candidate'] ?? '');
        $candidateName = $this->candidateName($candidate);
        $base = [
            'allow' => true,
            'code' => 'ALLOW',
            'reason' => '',
            'hit_type' => '',
            'candidate' => $candidate,
            'candidate_name' => $candidateName,
            'hit_name' => '',
        ];
        if ($uid <= 0) {
            // 未归属收益人（uid=0 待归属）保持原逻辑，不做冲突判定
            return array_merge($base, ['code' => 'ALLOW_UNASSIGNED']);
        }

        $existingPlatform = $this->normalizeExisting($ctx['existing_platform'] ?? []);
        $existingStaff = !empty($ctx['existing_staff_commission']);
        $merId = (int)($ctx['mer_id'] ?? 0);

        if (strpos($candidate, self::T_PLATFORM . ':') === 0) {
            $roleKey = substr($candidate, strlen(self::T_PLATFORM) + 1);

            // ① 商户侧自拿：该 uid 是本单商户的商户侧人员 → 平台分润不发
            $merchantSide = $ctx['merchant_side'] ?? null;
            if (is_array($merchantSide) && $merId > 0 && (int)($merchantSide['mer_id'] ?? 0) === $merId) {
                $sideName = $this->merchantSideName((int)($merchantSide['role'] ?? 0));
                return $this->deny($base, 'MERCHANT_SELF_DEAL', $roleKey, '',
                    '该账号是本单品牌（mer_id=' . $merId . '）的' . $sideName
                    . '，本单' . $candidateName . '收益不发（禁止品牌侧自拿）');
            }

            // ② 本单已给该 uid 生成商户销售员提成 → 提成优先，平台分润不发
            if ($existingStaff) {
                return $this->deny($base, 'STAFF_COMMISSION_TAKEN', $roleKey, self::T_STAFF,
                    '本单已给该账号生成品牌销售员提成，' . $candidateName
                    . '收益不发（一单只发一条，品牌提成优先）');
            }

            // ③ 多平台角色同时命中同一单：按优先级取一
            $siblings = array_values(array_unique(array_filter(array_map('strval', (array)($ctx['siblings'] ?? [])))));
            $siblings[] = $roleKey;
            $winner = $this->priorityWinner($siblings);
            if ($winner !== '' && $winner !== $roleKey) {
                return $this->deny($base, 'ROLE_PRIORITY', $roleKey, $winner,
                    '本单该账号同时命中' . $this->candidateName(self::T_PLATFORM . ':' . $winner)
                    . '与' . $candidateName . '，按优先级只发'
                    . $this->candidateName(self::T_PLATFORM . ':' . $winner) . '，' . $candidateName . '跳过');
            }

            // ④ 本单该 uid 已有其它平台收益入账 → 一单只发一条
            $hit = $this->topExisting($existingPlatform);
            if ($hit !== null) {
                $hitKey = (string)$hit['role_key'];
                $hitName = $this->candidateName(self::T_PLATFORM . ':' . $hitKey);
                $hitPriority = $this->priorityOf($hitKey);
                $candidatePriority = $this->priorityOf($roleKey);
                if ($hitPriority <= $candidatePriority) {
                    return $this->deny($base, 'PLATFORM_INCOME_EXISTS', $roleKey, $hitKey,
                        '本单该账号已命中' . $hitName . '收益，' . $candidateName
                        . '重复不发（一单只发一条）');
                }
                // 本单已入账的是低优先级角色、候选是更高优先级：为避免重复入账不自动补发，转人工
                return $this->deny($base, 'PLATFORM_PRIORITY_LOWER_PAID', $roleKey, $roleKey,
                    '本单该账号已入账' . $hitName . '，按优先级应发' . $candidateName
                    . '；为避免重复入账，本次' . $candidateName . '暂缓并转人工处理');
            }
            return $base;
        }

        if ($candidate === self::T_STAFF) {
            // ⑤ 销售员提成：默认优先（钱从商户留存出）；
            //    仅当本单平台分润已先入账时，二选一不再发提成
            $hit = $this->topExisting($existingPlatform);
            if ($hit !== null) {
                $hitKey = (string)$hit['role_key'];
                return $this->deny($base, 'PLATFORM_INCOME_TAKEN', self::T_STAFF, $hitKey,
                    '本单该账号已入账' . $this->candidateName(self::T_PLATFORM . ':' . $hitKey)
                    . '分润，销售员提成不发（一单只发一条；默认提成优先，但本单平台已先入账）');
            }
            return $base;
        }

        // 未知候选类型：不拦截（保持原逻辑）
        return array_merge($base, ['code' => 'ALLOW_UNKNOWN_CANDIDATE']);
    }

    /**
     * 按订单当前归因字段推断该 uid 在本单的潜在平台角色（供调用方补齐 siblings，跨链路优先级用）
     * 说明：订单归因只有一个获客角色——分销员成交(msd_acq_role=2) / 推广员成交(1)。
     * @return string[] 如 ['salesman'] / ['promoter'] / []
     */
    public function orderPotentialRoles(int $uid, array $order): array
    {
        $roles = [];
        if ($uid <= 0 || !$order) return $roles;
        if ((int)($order['msd_acq_uid'] ?? 0) !== $uid) return $roles;
        $acqRole = (int)($order['msd_acq_role'] ?? 0);
        if ($acqRole === 1) $roles[] = 'promoter';
        if ($acqRole === 2) $roles[] = 'salesman';
        return $roles;
    }

    /**
     * 调用方业务级拒绝：统一写冲突日志（如分销员成交单不再发推广员首单奖励）
     */
    public function logDeny(int $uid, int $orderId, int $merId, string $candidate, string $source,
        string $code, string $reason, string $hitType = '', float $amount = 0.0, string $bizScope = ''): void
    {
        try {
            $this->writeConflict([
                'uid' => $uid,
                'order_id' => $orderId,
                'mer_id' => $merId,
                'candidate' => $candidate,
                'source' => $source,
                'biz_scope' => $bizScope !== '' ? $bizScope : ($orderId > 0 ? 'order:' . $orderId : ''),
                'amount' => $amount,
            ], [
                'code' => $code,
                'reason' => $reason,
                'hit_type' => $hitType,
                'candidate_name' => $this->candidateName($candidate),
                'hit_name' => $hitType !== '' ? $this->candidateName($hitType) : '',
            ]);
        } catch (\Throwable $e) {
            Log::warning('[identity-conflict] 写冲突日志失败 uid=' . $uid . ' order=' . $orderId
                . ' code=' . $code . ' err=' . $e->getMessage());
        }
    }

    // =================================================================
    // 读库：身份 / 已有收益
    // =================================================================

    /** 平台角色 key 列表（role_binding / 推广员 / 平台业务员 / 区域合伙人 / 团长 / 服务商 / 达人） */
    public function platformRoles(int $uid): array
    {
        if ($uid <= 0) return [];
        if (isset(self::$roleCache[$uid])) return self::$roleCache[$uid];
        $keys = [];
        try {
            $rows = Db::name('meishida_role_binding')->where('uid', $uid)
                ->where('status', 1)->where('is_del', 0)->column('role_key');
            foreach ((array)$rows as $key) {
                if ((string)$key !== '') $keys[] = (string)$key;
            }
        } catch (\Throwable $e) {
        }
        try {
            if (Db::name('meishida_promoter')->where('uid', $uid)->where('status', 1)->find()) {
                $keys[] = 'promoter';
            }
        } catch (\Throwable $e) {
        }
        try {
            if (Db::name('meishida_platform_staff')->where('uid', $uid)->where('status', 1)->find()) {
                $keys[] = 'platform_staff';
            }
        } catch (\Throwable $e) {
        }
        try {
            $levels = Db::name('meishida_region_partner')->where('uid', $uid)
                ->where('status', 1)->where('is_del', 0)->column('level');
            foreach ((array)$levels as $level) {
                if ((string)$level !== '') $keys[] = (string)$level;
            }
        } catch (\Throwable $e) {
        }
        try {
            if (Db::name('meishida_leader_profile')->where('uid', $uid)->where('status', 1)->where('is_del', 0)->find()) {
                $keys[] = 'leader';
            }
        } catch (\Throwable $e) {
        }
        try {
            if (Db::name('meishida_service_provider')->where('uid', $uid)->where('status', 1)->where('is_del', 0)->find()) {
                $keys[] = 'service_provider';
            }
        } catch (\Throwable $e) {
        }
        try {
            if (Db::name('meishida_star_apply')->where('uid', $uid)->where('status', 1)->where('is_del', 0)->find()) {
                $keys[] = 'star';
            }
        } catch (\Throwable $e) {
        }
        self::$roleCache[$uid] = array_values(array_unique($keys));
        return self::$roleCache[$uid];
    }

    /** 商户侧身份行（本单商户、未删除）；null=非该商户商户侧人员 */
    public function merchantSide(int $uid, int $merId): ?array
    {
        if ($uid <= 0 || $merId <= 0) return null;
        $cacheKey = $uid . ':' . $merId;
        if (array_key_exists($cacheKey, self::$merchantSideCache)) {
            return self::$merchantSideCache[$cacheKey] ?: null;
        }
        $row = [];
        try {
            $row = Db::name('meishida_merchant_staff')->where('mer_id', $merId)->where('uid', $uid)
                ->where('is_del', 0)->order('id asc')->find() ?: [];
        } catch (\Throwable $e) {
            $row = [];
        }
        $row = $row ? [
            'mer_id' => (int)$row['mer_id'],
            'role' => (int)$row['role'],
            'role_name' => $this->merchantSideName((int)$row['role']),
        ] : [];
        self::$merchantSideCache[$cacheKey] = $row;
        return $row ?: null;
    }

    /** 本单该 uid 已入账/已命中的平台收益（role_income_log + 推广奖励） */
    public function existingPlatformIncome(int $uid, int $orderId): array
    {
        $out = [];
        if ($uid <= 0 || $orderId <= 0) return $out;
        try {
            $rows = Db::name('meishida_role_income_log')->where('uid', $uid)->where('order_id', $orderId)
                ->where('status', '<>', 3)->where('amount', '>', 0)
                ->field('role_key,amount,source_type')->select()->toArray();
            foreach ($rows as $row) {
                $out[] = [
                    'role_key' => (string)$row['role_key'],
                    'amount' => round((float)$row['amount'], 2),
                    'source' => (string)($row['source_type'] ?? 'role_income'),
                ];
            }
        } catch (\Throwable $e) {
        }
        try {
            $reward = Db::name('meishida_reward')->where('uid', $uid)->where('source_id', $orderId)
                ->where('amount', '>', 0)->whereIn('status', [0, 1, 2])
                ->field('amount,source_type')->find();
            if ($reward) {
                $out[] = [
                    'role_key' => 'promoter',
                    'amount' => round((float)$reward['amount'], 2),
                    'source' => (string)($reward['source_type'] ?? 'promoter_reward'),
                ];
            }
        } catch (\Throwable $e) {
        }
        return $out;
    }

    /** 本单该 uid 是否已有销售员提成（status=4 已作废不算） */
    public function hasStaffCommission(int $uid, int $orderId): bool
    {
        if ($uid <= 0 || $orderId <= 0) return false;
        try {
            return (bool)Db::name('meishida_staff_commission')->where('order_id', $orderId)
                ->where('staff_uid', $uid)->where('status', '<>', 4)->find();
        } catch (\Throwable $e) {
            return false;
        }
    }

    // =================================================================
    // 后台查询：回答「为什么这单没发」
    // =================================================================

    /**
     * 冲突日志列表（按 uid / order_id / mer_id / 原因 / 时间筛选）
     * @return array{count:int,list:array,reason_options:array}
     */
    public function conflictLogs(array $where, int $page = 1, int $limit = 20): array
    {
        $query = Db::name('meishida_role_conflict_log');
        if (!empty($where['uid'])) $query->where('uid', (int)$where['uid']);
        if (!empty($where['order_id'])) $query->where('order_id', (int)$where['order_id']);
        if (!empty($where['mer_id'])) $query->where('mer_id', (int)$where['mer_id']);
        if (!empty($where['reason_code'])) $query->where('reason_code', (string)$where['reason_code']);
        if (!empty($where['candidate_type'])) $query->where('candidate_type', (string)$where['candidate_type']);
        if (!empty($where['source'])) $query->where('source', (string)$where['source']);
        if (!empty($where['start_time'])) $query->where('create_time', '>=', (string)$where['start_time']);
        if (!empty($where['end_time'])) $query->where('create_time', '<=', (string)$where['end_time']);
        if (!empty($where['keyword'])) {
            $kw = mb_substr((string)$where['keyword'], 0, 32);
            $query->where(function ($q) use ($kw) {
                $q->whereLike('reason', '%' . $kw . '%')
                    ->whereOr('reason_code', 'like', '%' . $kw . '%')
                    ->whereOr('candidate_name', 'like', '%' . $kw . '%');
            });
        }
        $count = (int)(clone $query)->count();
        $page = max(1, $page);
        $limit = min(100, max(1, $limit));
        $list = $query->order('id desc')->page($page, $limit)->select()->toArray();
        $uids = array_values(array_unique(array_filter(array_map('intval', array_column($list, 'uid')))));
        $users = $uids ? Db::name('user')->whereIn('uid', $uids)->column('nickname,phone', 'uid') : [];
        $merIds = array_values(array_unique(array_filter(array_map('intval', array_column($list, 'mer_id')))));
        $merNames = $merIds ? Db::name('merchant')->whereIn('mer_id', $merIds)->column('mer_name', 'mer_id') : [];
        foreach ($list as &$row) {
            $uid = (int)$row['uid'];
            $row['nickname'] = (string)($users[$uid]['nickname'] ?? '');
            $row['phone'] = (string)($users[$uid]['phone'] ?? '');
            $row['mer_name'] = (string)($merNames[(int)$row['mer_id']] ?? '');
            $row['reason_text'] = self::REASON_TEXT[(string)$row['reason_code']] ?? (string)$row['reason_code'];
            $row['amount'] = round((float)$row['amount'], 2);
        }
        unset($row);
        return ['count' => $count, 'list' => $list, 'reason_options' => $this->reasonOptions()];
    }

    /** 按原因码汇总（后台首页/报表用） */
    public function conflictSummary(array $where = []): array
    {
        $rows = Db::name('meishida_role_conflict_log')
            ->field('reason_code,COUNT(*) AS cnt,ROUND(SUM(amount),2) AS amount')
            ->group('reason_code')->select()->toArray();
        $total = 0;
        $sum = 0.0;
        foreach ($rows as &$row) {
            $row['reason_text'] = self::REASON_TEXT[(string)$row['reason_code']] ?? (string)$row['reason_code'];
            $row['cnt'] = (int)$row['cnt'];
            $row['amount'] = round((float)$row['amount'], 2);
            $total += $row['cnt'];
            $sum += $row['amount'];
        }
        unset($row);
        return ['total' => $total, 'amount' => round($sum, 2), 'items' => $rows];
    }

    /** 原因码 -> 中文名选项（前端筛选下拉） */
    public function reasonOptions(): array
    {
        $out = [];
        foreach (self::REASON_TEXT as $code => $text) {
            $out[] = ['code' => $code, 'text' => $text];
        }
        return $out;
    }

    // =================================================================
    // 内部：优先级 / 文案 / 落库
    // =================================================================

    private function priorityOf(string $roleKey): int
    {
        return self::PLATFORM_PRIORITY[$roleKey] ?? 999;
    }

    /** 同一 uid 同单多角色：返回优先级最高的角色 key（未知角色不参与决胜） */
    private function priorityWinner(array $roles): string
    {
        $known = [];
        foreach ($roles as $roleKey) {
            $roleKey = (string)$roleKey;
            if (isset(self::PLATFORM_PRIORITY[$roleKey])) $known[] = $roleKey;
        }
        if (!$known) return '';
        $known = array_values(array_unique($known));
        usort($known, function ($a, $b) {
            $pa = $this->priorityOf($a);
            $pb = $this->priorityOf($b);
            if ($pa !== $pb) return $pa <=> $pb;
            $ia = array_search($a, self::PRIORITY_ORDER, true);
            $ib = array_search($b, self::PRIORITY_ORDER, true);
            $ia = $ia === false ? 999 : $ia;
            $ib = $ib === false ? 999 : $ib;
            return $ia <=> $ib;
        });
        return (string)$known[0];
    }

    /** 已在账平台收益中取优先级最高的一条 */
    private function topExisting(array $existing): ?array
    {
        if (!$existing) return null;
        usort($existing, function ($a, $b) {
            return $this->priorityOf((string)($a['role_key'] ?? '')) <=> $this->priorityOf((string)($b['role_key'] ?? ''));
        });
        return $existing[0];
    }

    private function normalizeExisting($rows): array
    {
        if (!is_array($rows)) return [];
        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row)) continue;
            $roleKey = (string)($row['role_key'] ?? '');
            if ($roleKey === '') continue;
            $out[] = [
                'role_key' => $roleKey,
                'amount' => round((float)($row['amount'] ?? 0), 2),
                'source' => (string)($row['source'] ?? ''),
            ];
        }
        return $out;
    }

    private function deny(array $base, string $code, string $candidateRole, string $hitRole, string $reason): array
    {
        $hitName = '';
        if ($hitRole === self::T_STAFF) {
            $hitName = '商户销售员提成';
        } elseif ($hitRole !== '') {
            $hitName = $this->candidateName(self::T_PLATFORM . ':' . $hitRole);
        }
        return array_merge($base, [
            'allow' => false,
            'code' => $code,
            'reason' => $reason,
            'hit_type' => $hitRole,
            'hit_name' => $hitName,
        ]);
    }

    private function candidateName(string $candidate): string
    {
        if ($candidate === self::T_STAFF) return '商户销售员提成';
        if (strpos($candidate, self::T_PLATFORM . ':') === 0) {
            $roleKey = substr($candidate, strlen(self::T_PLATFORM) + 1);
            return self::ROLE_NAMES[$roleKey] ?? ('平台角色:' . $roleKey);
        }
        return $candidate;
    }

    private function merchantSideName(int $role): string
    {
        return self::MERCHANT_SIDE_NAMES[$role] ?? ('商户侧角色' . $role);
    }

    /** 写冲突日志（表缺失/异常由调用方吞掉，不影响收益主流程） */
    private function writeConflict(array $ctx, array $result): void
    {
        $now = date('Y-m-d H:i:s');
        Db::name('meishida_role_conflict_log')->insert([
            'uid' => (int)($ctx['uid'] ?? 0),
            'order_id' => (int)($ctx['order_id'] ?? 0),
            'mer_id' => (int)($ctx['mer_id'] ?? 0),
            'biz_scope' => mb_substr((string)($ctx['biz_scope'] ?? ''), 0, 64),
            'candidate_type' => mb_substr((string)($ctx['candidate'] ?? ''), 0, 32),
            'candidate_name' => mb_substr((string)($result['candidate_name'] ?? ''), 0, 32),
            'hit_type' => mb_substr((string)($result['hit_type'] ?? ''), 0, 32),
            'hit_name' => mb_substr((string)($result['hit_name'] ?? ''), 0, 32),
            'decision' => 1,
            'reason_code' => mb_substr((string)($result['code'] ?? ''), 0, 48),
            'reason' => mb_substr((string)($result['reason'] ?? ''), 0, 255),
            'amount' => round((float)($ctx['amount'] ?? 0), 2),
            'source' => mb_substr((string)($ctx['source'] ?? ''), 0, 32),
            'create_time' => $now,
            'update_time' => $now,
        ]);
    }
}
