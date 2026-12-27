<?php
// +----------------------------------------------------------------------
// | 每食达 step4：角色收益入账（只认订单分润，不含推广奖励）
// | 口径：
// |   1) 分润批次确认后，把 distribute_json 中各角色所得落到收益人账户；
// |   2) 幂等键 = biz_scope（业务单号）+ 角色 + 来源类型；禁止用 order_id=0 占位；
// |      订单分润写 order:{订单ID}；订单号缺失时退化为 profit:{利润快照ID}，保证唯一；
// |   3) 平台角色属于内部账，不入个人收益账户；
// |   4) 省/市合伙人按 region_partner 绑定的 uid；分销员按 invite_bind.staff_uid；
// |      服务商/团长暂无绑定表，先记 uid=0 待归属，不丢账。
// |   5) 2026-12-27 Task 5（分润两线）：calc_version=lines 快照的 distribute_json.items[] 已带
// |      role_key + uid + cents/amount → 直接按 uid + role_key 入账（不走 resolveUidDetail / 旧兼身份守卫）；
// |      alliance 的 bind_merchant/deal_merchant 是商户段（无 uid）不入个人账户；无 uid 行跳过；
// |      幂等 = biz_scope + role_key + uid（eb_meishida_role_income_log.uk_biz_role_uid）。
// |      旧快照（行列表 / v4 汇总）保持原逻辑不变。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use app\common\services\meishida\IdentityConflictGuard;
use think\facade\Db;

class RoleIncomeRepository
{
    const ACCOUNT = 'meishida_role_income';
    const LOG = 'meishida_role_income_log';
    const PROFIT = 'meishida_order_profit';

    const STATUS_AVAILABLE = 1;
    const STATUS_REVERSED = 3;

    const PLATFORM = 'platform';

    /**
     * 批次确认后入账（幂等）
     * @return array 汇总
     */
    public function creditBatch(int $batchId): array
    {
        if ($batchId <= 0) return $this->emptyResult();
        $rows = Db::name(self::PROFIT)->where('batch_id', $batchId)->where('status', 2)
            ->order('id asc')->select()->toArray();
        return $this->creditRows($rows);
    }

    /**
     * 回填：所有已出批次的分润快照（幂等，可重复执行）
     */
    public function creditAll(int $limit = 500): array
    {
        $rows = Db::name(self::PROFIT)->where('batch_id', '>', 0)->where('status', 2)
            ->order('id asc')->limit($limit)->select()->toArray();
        return $this->creditRows($rows);
    }

    /** 我的分润收益（账户汇总 + 流水分页） */
    public function mine(int $uid, int $page = 1, int $limit = 20): array
    {
        $accounts = Db::name(self::ACCOUNT)->where('uid', $uid)
            ->field('role_key,role_name,income_amount,update_time')
            ->order('income_amount desc,id asc')->select()->toArray();
        $total = 0.0;
        foreach ($accounts as &$row) {
            $row['income_amount'] = round((float)$row['income_amount'], 2);
            $total += $row['income_amount'];
        }
        unset($row);
        $total = round($total, 2);

        $used = (float)Db::name('meishida_withdraw')->where('uid', $uid)->where('source', 'profit')
            ->whereIn('status', [0, 1, 2])->sum('amount');

        $query = Db::name(self::LOG)->where('uid', $uid)->where('status', self::STATUS_AVAILABLE);
        // P0-3：测试单不进入角色收益/分销员佣金流水
        if ($testOrderIds = \app\common\services\meishida\TestDataIsolationService::testOrderIds()) {
            $query->whereNotIn('order_id', $testOrderIds);
        }
        $count = (int)(clone $query)->count();
        $logs = $query->order('id desc')->page($page, $limit)->select()->toArray();
        foreach ($logs as &$item) {
            $item['amount'] = round((float)$item['amount'], 2);
        }
        unset($item);

        return [
            'total_income' => $total,
            'used_amount' => round($used, 2),
            'withdrawable' => round(max(0, $total - $used), 2),
            'accounts' => $accounts,
            'count' => $count,
            'list' => $logs,
        ];
    }

    /** 平台：角色收益流水列表 */
    public function adminList(array $where, int $page, int $limit): array
    {
        $query = Db::name(self::LOG)->alias('l')->leftJoin('user u', 'u.uid = l.uid');
        // P0-3：测试单不进入平台角色收益流水
        if ($testOrderIds = \app\common\services\meishida\TestDataIsolationService::testOrderIds()) {
            $query->whereNotIn('l.order_id', $testOrderIds);
        }
        if (!empty($where['uid'])) $query->where('l.uid', (int)$where['uid']);
        if (!empty($where['role_key'])) $query->where('l.role_key', (string)$where['role_key']);
        if (!empty($where['batch_no'])) $query->where('l.batch_no', (string)$where['batch_no']);
        if (isset($where['status']) && $where['status'] !== '') $query->where('l.status', (int)$where['status']);
        if (!empty($where['keyword'])) {
            $kw = (string)$where['keyword'];
            $query->where(function ($q) use ($kw) {
                $q->whereLike('u.nickname', '%' . $kw . '%')
                    ->whereOr('u.phone', 'like', '%' . $kw . '%')
                    ->whereOr('l.order_id', (int)$kw);
            });
        }
        $count = (int)(clone $query)->count();
        $sum = (float)(clone $query)->sum('l.amount');
        $list = $query->field('l.*,u.nickname,u.phone')->order('l.id desc')
            ->page($page, $limit)->select()->toArray();
        foreach ($list as &$row) {
            $row['amount'] = round((float)$row['amount'], 2);
        }
        unset($row);
        return ['count' => $count, 'sum' => round($sum, 2), 'list' => $list];
    }

    /**
     * 退款冲正：把该订单已入账的分润置为已冲正，并扣回账户累计
     * 只冲订单分润（source_type=profit），不误伤同数字 order_id 的团购结算流水
     */
    public function reverseOrder(int $orderId): int
    {
        if ($orderId <= 0) return 0;
        $logs = Db::name(self::LOG)->where('order_id', $orderId)->where('source_type', 'profit')
            ->where('status', self::STATUS_AVAILABLE)
            ->select()->toArray();
        if (!$logs) return 0;
        $n = 0;
        foreach ($logs as $log) {
            Db::transaction(function () use ($log, &$n) {
                $affected = Db::name(self::LOG)->where('id', (int)$log['id'])
                    ->where('status', self::STATUS_AVAILABLE)->update([
                        'status' => self::STATUS_REVERSED,
                        'update_time' => date('Y-m-d H:i:s'),
                    ]);
                if (!$affected) return;
                $n++;
                $amount = round((float)$log['amount'], 2);
                if ($amount <= 0) return;
                // 允许账户转负：已提现部分形成待扣回，可提现按 0 兜底
                Db::name(self::ACCOUNT)->where('uid', (int)$log['uid'])
                    ->where('role_key', (string)$log['role_key'])
                    ->dec('income_amount', $amount)->update(['update_time' => date('Y-m-d H:i:s')]);
            });
        }
        return $n;
    }

    private function creditRows(array $rows): array
    {
        $result = ['orders' => 0, 'credited' => 0, 'unassigned' => 0, 'skipped' => 0, 'conflict' => 0, 'amount' => 0.0,
            'pending_attribution' => []];
        $guard = app()->make(IdentityConflictGuard::class);
        foreach ($rows as $row) {
            // P0-3：测试单（547/990927 等）不入账角色收益/分销员佣金
            $rowOrderId = (int)($row['order_id'] ?? 0);
            if ($rowOrderId > 0 && \app\common\services\meishida\TestDataIsolationService::isTestOrderId($rowOrderId)) {
                $result['skipped']++;
                continue;
            }
            $dist = json_decode((string)$row['distribute_json'], true);
            if (!is_array($dist) || !$dist) {
                $result['skipped']++;
                continue;
            }
            // Task 5（2026-12-27）：两线快照（calc_version=lines）→ distribute_json 为对象结构
            // {calc_version, profit_line, items[]{role_key,uid,name,ratio,cents,amount,bind_mode}, platform, merchant, degraded}
            // 旧快照（行列表 / v4 汇总）保持走下方原逻辑，完全不变。
            $linesShape = (($dist['calc_version'] ?? '') === 'lines') && isset($dist['items']) && is_array($dist['items']);
            $result['orders']++;
            $orderId = (int)$row['order_id'];
            // 业务单号：订单分润的正常业务键是 order:{订单ID}；
            // 若快照 order_id 异常为 0，退化为 profit:{利润快照ID}（真实主键，绝不用 0 占位）。
            $bizScope = $orderId > 0 ? 'order:' . $orderId : 'profit:' . (int)$row['id'];
            $order = Db::name('store_order')->where('order_id', (int)$row['order_id'])
                ->field('order_id,uid,mer_id,msd_acq_role,msd_acq_uid')->find() ?: [];
            $merCity = (string)Db::name('merchant')->where('mer_id', (int)$row['mer_id'])->value('mer_city');

            // B 方案（2026-12-12）：先解析本单全部候选收益（角色 -> 收益人 uid），
            // 同一 uid 命中多角色时按优先级取一；入账前统一过 IdentityConflictGuard 判重。
            $candidates = [];
            if ($linesShape) {
                // 两线新快照：items[] 每行 = 一个分润设置/自动归因段，收益人 uid 已在快照内确定 → 直接按 uid + role_key 入账，
                // 不再走 resolveUidDetail 反查；逐行独立入账（同 role_key 多对象不同 uid、同 uid 多角色均可），
                // 幂等键 = biz_scope + role_key + uid（uk_biz_role_uid）。
                // · alliance（联盟内单）items 为 bind_merchant / deal_merchant 商户段（带 mer_id、无 uid），不是个人收益 → 不入个人账户；
                // · 平台段在 platform 汇总字段里（不在 items）；无 uid / uid<=0 的行一律跳过，不记 uid=0 待归属；
                // · 不走 IdentityConflictGuard：快照 uid 是分润设置/归因的直接结果（不是反查猜测），
                //   旧「一单一条」守卫会误吞同 uid 多角色 / 同角色多对象的合法分润行。
                $profitLine = (string)($dist['profit_line'] ?? 'natural');
                if ($profitLine === 'alliance') {
                    $result['skipped']++;
                    continue;
                }
                $roleNameMap = [];
                try {
                    $roleNameMap = (array)Db::name('meishida_profit_role_type')->column('role_name', 'role_key');
                } catch (\Throwable $e) {
                    $roleNameMap = [];
                }
                // W1-B 兜底：即使历史/异常快照里出现同 role_key+uid 多行，先按 role_key+uid 聚合金额再入账
                // （与结算聚合、退款 linesLegs 合并口径一致，避免唯一键吞行/冲正倒挂）。
                $agg = [];
                foreach ($dist['items'] as $item) {
                    if (!is_array($item)) continue;
                    $roleKey = (string)($item['role_key'] ?? '');
                    if ($roleKey === '' || $roleKey === self::PLATFORM) continue;
                    if (in_array($roleKey, ['merchant', 'bind_merchant', 'deal_merchant'], true)) continue;
                    $uid = (int)($item['uid'] ?? 0);
                    if ($uid <= 0) continue;
                    $cents = isset($item['cents'])
                        ? (int)$item['cents']
                        : (int)round(((float)($item['amount'] ?? 0)) * 100);
                    if ($cents <= 0) continue;
                    $k = $roleKey . '|' . $uid;
                    if (!isset($agg[$k])) {
                        $agg[$k] = ['role_key' => $roleKey, 'uid' => $uid, 'cents' => 0];
                    }
                    $agg[$k]['cents'] += $cents;
                }
                foreach ($agg as $a) {
                    $roleKey = (string)$a['role_key'];
                    $uid = (int)$a['uid'];
                    $candidates[] = [
                        'role_key' => $roleKey,
                        'role_name' => (string)($roleNameMap[$roleKey]
                            ?? (ProfitRuleRepository::ROLE_NAMES[$roleKey] ?? $roleKey)),
                        'amount' => round(((int)$a['cents']) / 100, 2),
                        'uid' => $uid,
                        'assign_source' => 'lines_snapshot',
                        'assign_reason' => '两线快照指定收益人',
                        'lines_shape' => true,
                    ];
                }
            } else {
            foreach ($dist as $item) {
                if (!is_array($item)) continue;
                $roleKey = (string)($item['role_key'] ?? '');
                if ($roleKey === '' || $roleKey === self::PLATFORM) continue;
                $amount = round((float)($item['amount'] ?? 0), 2);
                if ($amount <= 0) continue;
                // 对外合作线：快照里直接带收益人 uid（外部职人不在角色绑定表里），优先按快照指定 uid 入账
                $explicitUid = (int)($item['uid'] ?? 0);
                if ($explicitUid > 0) {
                    $resolved = ['uid' => $explicitUid, 'source' => 'snapshot', 'reason' => '快照指定收益人'];
                } else {
                    $resolved = $this->resolveUidDetail($roleKey, $order, $merCity);
                }
                $candidates[] = [
                    'role_key' => $roleKey,
                    'role_name' => (string)($item['role_name'] ?? (ProfitRuleRepository::ROLE_NAMES[$roleKey] ?? $roleKey)),
                    'amount' => $amount,
                    'uid' => (int)$resolved['uid'],
                    'assign_source' => (string)$resolved['source'],
                    'assign_reason' => (string)$resolved['reason'],
                ];
            }
            }
            // 同一 uid 在本单命中的平台角色（同批候选 + 订单归因潜在角色），用于优先级取一
            $uidRoles = [];
            foreach ($candidates as $candidate) {
                $uid = (int)$candidate['uid'];
                if ($uid <= 0) continue;
                $uidRoles[$uid][] = (string)$candidate['role_key'];
                foreach ($guard->orderPotentialRoles($uid, $order) as $extraRole) {
                    $uidRoles[$uid][] = $extraRole;
                }
            }

            foreach ($candidates as $candidate) {
                $roleKey = (string)$candidate['role_key'];
                $roleName = (string)$candidate['role_name'];
                $amount = (float)$candidate['amount'];
                $uid = (int)$candidate['uid'];
                $isLinesCandidate = !empty($candidate['lines_shape']);
                $assignReason = (string)($candidate['assign_reason'] ?? '未绑定');
                // 幂等：旧快照沿用 biz_scope + role_key（历史口径不变）；
                // 两线快照按 biz_scope + role_key + uid（同单同角色可指向不同 uid，唯一键 uk_biz_role_uid 同步含 uid）
                $existsQuery = Db::name(self::LOG)->where('biz_scope', $bizScope)
                    ->where('role_key', $roleKey)->where('source_type', 'profit');
                if ($isLinesCandidate) {
                    $existsQuery->where('uid', $uid);
                }
                $exists = $existsQuery->find();
                if ($exists) {
                    $result['skipped']++;
                    continue;
                }

                // 兼身份单笔禁双拿：商户侧自拿 / 提成优先 / 同单多角色优先级 / 一单一条
                // uid=0（待归属）保持原逻辑不做判定；守卫异常自动降级放行。
                // 两线快照（lines_shape）不走旧守卫：收益人由分润设置/归因直接写入快照，逐行都是应发。
                if ($uid > 0 && !$isLinesCandidate) {
                    $decision = $guard->judge($uid, (int)$row['order_id'], (int)$row['mer_id'],
                        IdentityConflictGuard::T_PLATFORM . ':' . $roleKey, [
                            'siblings' => array_values(array_unique($uidRoles[$uid] ?? [])),
                            'amount' => $amount,
                            'source' => 'role_income',
                        ]);
                    if (empty($decision['allow'])) {
                        $result['conflict']++;
                        continue;
                    }
                }
                $now = date('Y-m-d H:i:s');
                try {
                    Db::transaction(function () use ($row, $bizScope, $roleKey, $roleName, $amount, $uid, $assignReason, $now, $isLinesCandidate) {
                        Db::name(self::LOG)->insert([
                            'uid' => $uid,
                            'role_key' => $roleKey,
                            'role_name' => $roleName,
                            'amount' => $amount,
                            'source_type' => 'profit',
                            'source_id' => (int)$row['id'],
                            'biz_scope' => $bizScope,
                            'order_id' => (int)$row['order_id'],
                            'batch_id' => (int)$row['batch_id'],
                            'batch_no' => (string)$row['batch_no'],
                            'mer_id' => (int)$row['mer_id'],
                            'status' => self::STATUS_AVAILABLE,
                            'remark' => $isLinesCandidate
                                ? '订单分润入账（两线快照指定收益人）'
                                : ($uid > 0
                                    ? ('订单分润入账（归属：' . $assignReason . '）')
                                    : ('待归属：' . mb_substr($assignReason, 0, 60)
                                        . '（订单商户#' . (int)$row['mer_id'] . '，需人工归属）')),
                            'create_time' => $now,
                            'update_time' => $now,
                        ]);
                        $account = Db::name(self::ACCOUNT)->where('uid', $uid)->where('role_key', $roleKey)->find();
                        if ($account) {
                            Db::name(self::ACCOUNT)->where('id', (int)$account['id'])
                                ->inc('income_amount', $amount)->update(['update_time' => $now]);
                        } else {
                            Db::name(self::ACCOUNT)->insert([
                                'uid' => $uid,
                                'role_key' => $roleKey,
                                'role_name' => $roleName,
                                'income_amount' => $amount,
                                'status' => 1,
                                'create_time' => $now,
                                'update_time' => $now,
                            ]);
                        }
                    });
                    $result['credited']++;
                    if ($uid === 0) {
                        $result['unassigned']++;
                        if (count($result['pending_attribution']) < 20) {
                            $result['pending_attribution'][] = [
                                'order_id' => (int)$row['order_id'],
                                'mer_id' => (int)$row['mer_id'],
                                'role_key' => $roleKey,
                                'amount' => $amount,
                                'reason' => $assignReason,
                            ];
                        }
                    }
                    $result['amount'] = round($result['amount'] + $amount, 2);
                } catch (\Throwable $e) {
                    // 唯一键并发：已入账，跳过
                    $result['skipped']++;
                }
            }
        }
        return $result;
    }

    /**
     * 角色 -> 收益人 uid + 归属原因（0=未绑定/归属歧义，待平台归属）
     * 团长/服务商走 RoleBindingRepository::resolveUidForOrder（商户级→订单归属→辖区唯一/唯一绑定的防跨店口径）。
     * @return array{uid:int,source:string,reason:string}
     */
    private function resolveUidDetail(string $roleKey, array $order, string $merCity): array
    {
        $binding = app()->make(RoleBindingRepository::class);
        if ($roleKey === 'province' || $roleKey === 'city') {
            $uid = $this->partnerUid($roleKey, $merCity);
            return $uid > 0
                ? ['uid' => $uid, 'source' => 'region_partner', 'reason' => '区域合伙人辖区匹配']
                : ['uid' => 0, 'source' => 'none', 'reason' => '无覆盖该城市的区域合伙人'];
        }
        if ($roleKey === 'salesman') {
            $uid = $this->resolveSalesmanUidForOrder($order);
            return $uid > 0
                ? ['uid' => $uid, 'source' => 'salesman', 'reason' => '分销员归因/绑定']
                : ['uid' => 0, 'source' => 'none', 'reason' => '无生效分销员归因或绑定'];
        }
        if (in_array($roleKey, ['service_provider', 'leader', 'leader_l1', 'leader_l2'], true)) {
            $resolved = $binding->resolveUidForOrder($roleKey, $order, $merCity);
            if ((int)$resolved['uid'] > 0) return $resolved;
            if (in_array($roleKey, ['leader_l1', 'leader_l2'], true)) {
                $fallback = $binding->resolveUidForOrder('leader', $order, $merCity);
                if ((int)$fallback['uid'] > 0) {
                    return ['uid' => (int)$fallback['uid'], 'source' => $fallback['source'],
                        'reason' => $fallback['reason'] . '（回落通用团长绑定）'];
                }
                return ['uid' => 0, 'source' => 'none', 'reason' => $fallback['reason']];
            }
            return $resolved;
        }
        return ['uid' => 0, 'source' => 'none', 'reason' => '未支持的角色'];
    }

    /**
     * 订单归属分销员 UID（分润入账与覆盖比例解析同源，保证「谁收钱就给谁设比例」）
     * 解析顺序：invite_bind.staff_uid → 订单归因 msd_acq_role=2 的 msd_acq_uid
     *          → role_binding(商户优先→全平台) → 0
     */
    public function resolveSalesmanUidForOrder(array $order): int
    {
        return (int)($this->resolveSalesmanAttribution($order)['uid'] ?? 0);
    }

    /**
     * P1 F2：分销员归因（带 unattributed 标记；不静默归因）
     * 顺序：渠道树(开关=1) → invite_bind → 订单归因(msd_acq_role=2) → role_binding（商户级优先；
     *       全平台兜底受开关 msd_profit_global_salesman_fallback 默认 0 关闭 + 唯一性保护）。
     * 全部未命中 → uid=0, source=unattributed（引擎在快照 rule_snapshot.attribution 中标记）。
     * @return array{uid:int,source:string,reason:string,unattributed:bool,ambiguous?:bool}
     */
    public function resolveSalesmanAttribution(array $order): array
    {
        // P1 T3 双读：开关打开时渠道树优先（新归因唯一来源），未命中回落下方旧顺序
        try {
            $channelTree = app()->make(ChannelTreeRepository::class);
            if ($channelTree->enabled()) {
                $treeUid = $channelTree->resolveSalesmanUid((int)($order['mer_id'] ?? 0));
                if ($treeUid > 0) {
                    return ['uid' => $treeUid, 'source' => 'channel_tree', 'reason' => '渠道树分销员绑定', 'unattributed' => false];
                }
            }
        } catch (\Throwable $e) {
            // 渠道树表缺失/异常：按开关关闭处理
        }
        $buyerUid = (int)($order['uid'] ?? 0);
        if ($buyerUid > 0) {
            $staffUid = (int)Db::name('meishida_invite_bind')->where('uid', $buyerUid)->value('staff_uid');
            if ($staffUid > 0) {
                return ['uid' => $staffUid, 'source' => 'invite_bind', 'reason' => '邀请绑定归因', 'unattributed' => false];
            }
        }
        if ((int)($order['msd_acq_role'] ?? 0) === 2) {
            $acqUid = (int)($order['msd_acq_uid'] ?? 0);
            if ($acqUid > 0) {
                return ['uid' => $acqUid, 'source' => 'order_attribution', 'reason' => '订单归因 msd_acq', 'unattributed' => false];
            }
        }
        // P0-B 兜底（P1 F2：开关默认关闭 + 唯一性保护；不再按 id 最大任取）
        $binding = app()->make(RoleBindingRepository::class)->resolveSalesmanBinding((int)($order['mer_id'] ?? 0));
        $uid = (int)($binding['uid'] ?? 0);
        return [
            'uid' => $uid,
            'source' => (string)($binding['source'] ?? ($uid > 0 ? 'global_binding' : 'unattributed')),
            'reason' => (string)($binding['reason'] ?? ''),
            'unattributed' => $uid <= 0,
            'ambiguous' => (bool)($binding['ambiguous'] ?? false),
        ];
    }

    private function partnerUid(string $level, string $city): int
    {
        $city = trim($city);
        if ($city === '') return 0;
        $variants = [$city];
        $bare = preg_replace('/市$/u', '', $city);
        if ($bare !== '' && $bare !== $city) $variants[] = $bare;

        $rows = Db::name('meishida_region_partner')->where('level', $level)
            ->where('status', 1)->where('is_del', 0)
            ->field('partner_id,uid,region_name,city_names')
            ->order('partner_id desc')->select()->toArray();
        foreach ($rows as $row) {
            if ($level === 'city') {
                if (in_array((string)$row['region_name'], $variants, true)) return (int)$row['uid'];
                continue;
            }
            $cities = preg_split('/[,，、\s]+/u', (string)($row['city_names'] ?? '')) ?: [];
            $cities = array_values(array_filter(array_map('trim', $cities)));
            foreach ($variants as $v) {
                if (in_array($v, $cities, true)) return (int)$row['uid'];
            }
        }
        return 0;
    }

    private function emptyResult(): array
    {
        return ['orders' => 0, 'credited' => 0, 'unassigned' => 0, 'skipped' => 0, 'amount' => 0.0,
            'pending_attribution' => []];
    }

    /**
     * 平台侧卖货身份 key 列表（展示/参考用；2026-12-12 B 方案下兼身份允许，
     * 单笔禁双拿由 IdentityConflictGuard 判定，本方法不再作为拦截依据）
     * 口径：role_binding 生效角色 ∪ 推广员 status=1 ∪ 平台业务员 status=1；
     *      只读查询；表/列缺失时返回已查到的部分（部署顺序不同也能安全降级）。
     * @return string[] 角色 key 列表，如 ['salesman','promoter']
     */
    public function platformRoleKeys(int $uid): array
    {
        if ($uid <= 0) return [];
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
        return array_values(array_unique($keys));
    }
}
