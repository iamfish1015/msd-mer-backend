<?php
// +----------------------------------------------------------------------
// | 每食达：商户销售员提成引擎（生成 / T+N 生效 / 退款冲正 / 上限 / 兼身份单笔禁双拿）
// | 口径（《商户销售员体系-现状与设计》v2.0 已拍板，唯一真源）：
// |   D1 纯提成：提成额 = 订单毛利 × 商户设置的提成率（无底薪/无阶梯）
// |   D2 提成基数 = 订单毛利（order_profit.profit_amount，与平台分润同源快照），
// |      计算顺序：先角色分润 → 定商户留存 → 再从留存里算提成，不挤占任何角色份额；
// |      上限：提成 ≤ 留存 × 平台上限比例（默认 50%），单销售员提成率硬上限默认 30%。
// |   D3 结算：确认收货 + T+N（默认 7 天）生效，落独立表 eb_meishida_staff_commission。
// |   D4 提现：独立钱包 eb_meishida_staff_wallet，withdraw.wallet_type=merchant_staff。
// |   2026-12-12 B 方案（老板拍板）：允许商户侧与平台角色兼身份，不再做身份互斥；
// |      改为「单笔订单禁双拿」——同一笔订单同一 uid 只发一条收益，默认商户销售员提成优先，
// |      判定统一走 app\common\services\meishida\IdentityConflictGuard，冲突写
// |      eb_meishida_role_conflict_log（后台可查「为什么这单没发」）。
// | 幂等：UNIQUE(order_id, staff_uid)；无提成场景写 staff_uid=0 的标记行（status=4），
// |       避免同一订单被反复扫描；T+N 生效用「条件更新 status=0→1」串行化；
// |       退款冲正用 refunded_ratio 记录进度，重复跑不重复扣钱。
// | 本文件只做「读 order_profit 结果 + 写提成台账/钱包」，不改角色分润、不改规则比例。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use app\common\services\meishida\IdentityConflictGuard;
use app\common\services\meishida\ProfitSimRules;
use think\exception\ValidateException;
use think\facade\Db;

class StaffCommissionRepository
{
    const TABLE = 'meishida_staff_commission';
    const WALLET = 'meishida_staff_wallet';
    const PROFIT = 'meishida_order_profit';
    const ORDER = 'store_order';
    const STAFF = 'meishida_merchant_staff';
    const RATE = 'meishida_merchant_staff_profit';
    const REFUND = 'store_refund_order';

    // 提成状态机
    const STATUS_PENDING = 0;   // 待生效
    const STATUS_AVAILABLE = 1; // 可提现
    const STATUS_WITHDRAWN = 2; // 已提现
    const STATUS_REVERSED = 3;  // 已冲正
    const STATUS_VOID = 4;      // 已作废（无提成/退款取消/离职停发）

    // 审核状态
    const AUDIT_NONE = 0;
    const AUDIT_PENDING = 1;
    const AUDIT_PASS = 2;
    const AUDIT_REJECT = 3;

    const PLATFORM_ROLE_LABELS = [
        'salesman' => '平台分销员',
        'distributor' => '平台分销员',
        'leader' => '平台团长',
        'leader_l1' => '平台团长',
        'leader_l2' => '平台团长',
        'service_provider' => '平台服务商',
        'province' => '省合伙人',
        'city' => '市合伙人',
        'promoter' => '平台推广员',
        'platform_staff' => '平台业务员',
    ];

    // =================================================================
    // 平台参数
    // =================================================================

    /** 平台全局参数（缺省回落定稿默认值；percent 类以小数存：0.5=50%） */
    public function config(): array
    {
        // 每次取新实例读取配置（避免常驻进程/同进程内配置缓存导致后台调参不生效）
        $cfg = app()->make(MeishidaCommissionConfigRepository::class, [], true);
        $raw = function (string $key, $default) use ($cfg) {
            $row = $cfg->get($key);
            return $row ? $row['value'] : $default;
        };
        $ratio = function ($value) {
            $f = (float)$value;
            if ($f < 0) $f = 0;
            if ($f > 1) $f = 1;
            return $f;
        };
        $int = function ($value, int $min, int $max) {
            $v = (int)$value;
            if ($v < $min) $v = $min;
            if ($v > $max) $v = $max;
            return $v;
        };
        return [
            'enabled' => (int)$raw('staff_commission.enabled', 1) === 1,
            'max_ratio_of_retention' => $ratio($raw('staff_commission.max_ratio_of_retention', 0.5)),
            // P1 F4：默认审核线 0.4 → 0.8（老板口径 40%→80%）：默认留存 42% × 0.8 = 33.6 > 默认提成 20
            // → 正常提成不再全部转审，仅"异常高提成"才转审核；配置行 staff_commission.audit_ratio_of_retention 同步 0.4→0.8
            'audit_ratio_of_retention' => $ratio($raw('staff_commission.audit_ratio_of_retention', 0.8)),
            'max_rate_per_staff' => min(100, max(0, (float)$raw('staff_commission.max_rate_per_staff', 30))),
            'settle_delay_days' => $int($raw('staff_commission.settle_delay_days', 7), 0, 90),
            'protect_days' => $int($raw('staff_commission.protect_days', 7), 0, 365),
            'self_deal_block' => (int)$raw('staff_commission.self_deal_block', 1) === 1,
            'monthly_cap' => max(0, (float)$raw('staff_commission.monthly_cap', 0)),
        ];
    }

    // =================================================================
    // 身份 / 提成率 / 兼身份单笔禁双拿
    // =================================================================

    /** 员工行（本店、未删） */
    public function staffRow(int $merId, int $uid): array
    {
        if ($merId <= 0 || $uid <= 0) return [];
        return Db::name(self::STAFF)->where('mer_id', $merId)->where('uid', $uid)
            ->where('is_del', 0)->find() ?: [];
    }

    /** 是否本店管理员 */
    public function isMerchantAdmin(int $merId, int $uid): bool
    {
        $row = $this->staffRow($merId, $uid);
        return $row && (int)$row['role'] === 1;
    }

    /** 提成率配置行（本店） */
    public function rateRow(int $merId, int $uid): array
    {
        if ($merId <= 0 || $uid <= 0) return [];
        return Db::name(self::RATE)->where('mer_id', $merId)->where('staff_uid', $uid)->find() ?: [];
    }

    /** 销售员判定：本店 role=2 员工 + 有效提成率配置（本版用配置即身份，不新增 is_salesman 列） */
    public function isSalesman(int $merId, int $uid): bool
    {
        $staff = $this->staffRow($merId, $uid);
        if (!$staff || (int)$staff['role'] !== 2) return false;
        $rate = $this->rateRow($merId, $uid);
        return $rate && (int)$rate['status'] === 1 && (float)$rate['ratio'] > 0;
    }

    /** 当前所属商户（未删除员工身份；0=不是任何商户员工） */
    public function staffMerId(int $uid): int
    {
        if ($uid <= 0) return 0;
        $row = Db::name(self::STAFF)->where('uid', $uid)->where('is_del', 0)->find();
        return $row ? (int)$row['mer_id'] : 0;
    }

    /** 平台侧卖货身份 key（展示与人工研判用；B 方案下兼身份允许，不再作为拦截依据） */
    public function platformRoleKeys(int $uid): array
    {
        if ($uid <= 0) return [];
        $incomeRepo = app()->make(RoleIncomeRepository::class);
        if (method_exists($incomeRepo, 'platformRoleKeys')) {
            return $incomeRepo->platformRoleKeys($uid);
        }
        // 兼容未合入基线补丁的旧版引擎：等价只读兜底查询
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

    public function platformRoleLabels(int $uid): array
    {
        $labels = [];
        foreach ($this->platformRoleKeys($uid) as $key) {
            $labels[] = self::PLATFORM_ROLE_LABELS[$key] ?? ('平台角色:' . $key);
        }
        return array_values(array_unique($labels));
    }

    /** 兼身份判定：该 uid 是否同时持有平台卖货身份（仅供参考展示，B 方案不据此拦截提成） */
    public function isDualIdentity(int $uid): bool
    {
        return count($this->platformRoleKeys($uid)) > 0;
    }

    /**
     * 商户留存率（提成上限的基数）：先角色分润、定留存，再谈提成。
     * 口径：只统计「按利润比例」的角色项（rate_type=1 && calc_mode=1）；
     *      流水比例/定额项不占留存率口径。规则缺失走引擎内置兜底（平台 10% → 留存 90%）。
     * @return array{rule_id:int,rule_name:string,source:string,role_rate_total:float,retention_rate:float}
     */
    public function retentionRate(int $merId): array
    {
        $ruleRepo = app()->make(ProfitRuleRepository::class);
        if (method_exists($ruleRepo, 'staffRetentionRate')) {
            return $ruleRepo->staffRetentionRate($merId);
        }
        // 兼容未合入基线补丁的旧版引擎：用公开 resolve() 现算（口径与补丁方法一致）
        $rule = $ruleRepo->resolve($merId);
        $total = 0.0;
        foreach (($rule['items'] ?? []) as $item) {
            if ((int)($item['rate_type'] ?? 1) !== 1) continue;
            if ((int)($item['calc_mode'] ?? 1) !== 1) continue;
            $total += (float)($item['value'] ?? 0);
        }
        $total = round($total, 2);
        return [
            'rule_id' => (int)($rule['rule_id'] ?? 0),
            'rule_name' => (string)($rule['rule_name'] ?? ''),
            'source' => (string)($rule['source'] ?? ''),
            'role_rate_total' => $total,
            'retention_rate' => round(max(0, 100 - $total), 2),
        ];
    }

    /**
     * 提成率上限（占订单毛利%）：min(平台单角色硬上限, 商户留存率 × 提成合计上限比例)
     * @return array{retention_rate:float,cap_rate:float,max_rate_per_staff:float,allocated:float,remaining:float}
     */
    public function rateLimit(int $merId): array
    {
        $cfg = $this->config();
        $retention = $this->retentionRate($merId);
        $capRate = round($retention['retention_rate'] * $cfg['max_ratio_of_retention'], 4);
        $maxRate = round(min($cfg['max_rate_per_staff'], $capRate), 4);
        $allocated = round((float)Db::name(self::RATE)->where('mer_id', $merId)->where('status', 1)->sum('ratio'), 4);
        return [
            'retention_rate' => $retention['retention_rate'],
            'rule_id' => $retention['rule_id'],
            'rule_name' => $retention['rule_name'],
            'max_ratio_of_retention' => $cfg['max_ratio_of_retention'],
            'cap_rate' => $capRate,
            'max_rate_per_staff' => $cfg['max_rate_per_staff'],
            'max_rate' => $maxRate,
            'allocated' => $allocated,
            'remaining' => round(max(0, $capRate - $allocated), 4),
        ];
    }

    /**
     * 提成金额纯函数（1.0.269 抽取；与 buildOne() 同源，行为不变）：
     *   rate 硬上限钳制 → 金额 = round(G × rate%, 2) → 可选退款比例折减 → 订单级上限 = 留存 × max_ratio_of_retention。
     * 唯一公式实现见 ProfitSimRules::staffAmountFor()；结算 buildOne() 与业务员提成试算（ProfitSimService）共用。
     * @return array{rate:float,rate_capped:bool,cap_amount:float,amount:float,cap_hit:bool}
     */
    public function simulateAmount(float $profit, float $retention, float $ratio, array $cfg, float $refundRatio = 0.0): array
    {
        return ProfitSimRules::staffAmountFor($profit, $retention, $ratio, $cfg, $refundRatio);
    }

    // =================================================================
    // 生成提成（确认收货 → 落台账，幂等）
    // =================================================================

    /**
     * 扫描「已确认收货、已出毛利快照、尚无提成台账」的订单，生成待生效提成。
     * @param array{limit?:int,mer_id?:int,dry_run?:bool} $options
     */
    public function generate(array $options = []): array
    {
        $cfg = $this->config();
        $result = ['enabled' => $cfg['enabled'], 'scanned' => 0, 'created' => 0, 'marker' => 0,
            'skipped' => 0, 'errors' => 0, 'samples' => [], 'settle_delay_days' => $cfg['settle_delay_days']];
        if (!$cfg['enabled']) {
            $result['reason'] = 'staff_commission_disabled';
            return $result;
        }
        $limit = max(1, (int)($options['limit'] ?? 200));
        $merId = (int)($options['mer_id'] ?? 0);
        $dryRun = !empty($options['dry_run']);

        $hasSnapStaff = $this->hasColumn(self::PROFIT, 'staff_uid');
        $fields = 'o.order_id,o.order_sn,o.mer_id,o.uid,o.verify_time,o.pay_price,o.pay_postage,'
            . 'p.id AS profit_id,p.profit_amount,p.merchant_amount';
        if ($hasSnapStaff) $fields .= ',p.staff_uid AS snap_staff_uid';

        $query = Db::name(self::ORDER)->alias('o')
            ->join(self::PROFIT . ' p', 'p.order_id = o.order_id')
            ->leftJoin(self::TABLE . ' c', 'c.order_id = o.order_id')
            ->where('o.paid', 1)->where('o.is_del', 0)
            ->whereIn('o.status', [2, 3])
            ->whereNotNull('o.verify_time')
            ->where('o.mer_id', '>', 0)
            ->where('p.status', '<>', 3)
            ->whereNull('c.id');
        if ($merId > 0) $query->where('o.mer_id', $merId);
        $orders = $query->field($fields)->order('o.order_id asc')->limit($limit)->select()->toArray();
        $result['scanned'] = count($orders);

        foreach ($orders as $order) {
            try {
                $one = $this->buildOne($order, $cfg, $hasSnapStaff);
                if ($dryRun) {
                    if (count($result['samples']) < 5) $result['samples'][] = $one;
                    if ($one['action'] === 'create') $result['created']++;
                    else $result['marker'] += $one['action'] === 'marker' ? 1 : 0;
                    continue;
                }
                if ($one['action'] === 'marker') {
                    // 事务 + order_id 行锁：并发任务同一单只会留下一条标记行
                    Db::transaction(function () use ($order, $one) {
                        $this->insertMarker($order, $one['remark']);
                    });
                    $result['marker']++;
                    continue;
                }
                if ($one['action'] === 'skip') {
                    $result['skipped']++;
                    continue;
                }
                $written = Db::transaction(function () use ($order, $one) {
                    return $this->insertRow($order['order_id'], $one['row']);
                });
                if ($written) {
                    $result['created']++;
                    if ((int)$one['row']['audit_status'] === self::AUDIT_PENDING) {
                        $this->writeAlert('staff_commission_audit', (int)$order['mer_id'],
                            (int)$order['order_id'], (string)$one['row']['remark']);
                    }
                    if ($one['row']['staff_uid'] > 0) {
                        try {
                            app()->make(StaffCustomerRepository::class)->recordOrder(
                                (int)$order['mer_id'], (int)$order['uid'],
                                (int)$one['row']['staff_uid'], (float)$order['pay_price']
                            );
                        } catch (\Throwable $e) {
                            // 客户统计失败不影响提成主流程
                        }
                    }
                } else {
                    $result['skipped']++;
                }
            } catch (\Throwable $e) {
                $result['errors']++;
                if (!isset($result['first_error'])) {
                    $result['first_error'] = $order['order_id'] . ': ' . $e->getMessage();
                }
            }
        }
        return $result;
    }

    /** 单订单试算（不写库）：供命令 --order=ID 复算算例 */
    public function preview(int $orderId): array
    {
        $order = Db::name(self::ORDER)->where('order_id', $orderId)->find();
        if (!$order) throw new ValidateException('订单不存在：' . $orderId);
        $profit = Db::name(self::PROFIT)->where('order_id', $orderId)->find();
        if (!$profit) throw new ValidateException('该订单尚无毛利快照（先跑 msd:profit-settle）');
        $row = [
            'order_id' => (int)$order['order_id'],
            'order_sn' => (string)$order['order_sn'],
            'mer_id' => (int)$order['mer_id'],
            'uid' => (int)$order['uid'],
            'verify_time' => $order['verify_time'],
            'pay_price' => (float)$order['pay_price'],
            'pay_postage' => (float)$order['pay_postage'],
            'profit_id' => (int)$profit['id'],
            'profit_amount' => (float)$profit['profit_amount'],
            'merchant_amount' => (float)$profit['merchant_amount'],
            'snap_staff_uid' => (int)($profit['staff_uid'] ?? 0),
        ];
        return $this->buildOne($row, $this->config(), $this->hasColumn(self::PROFIT, 'staff_uid'));
    }

    /**
     * 单订单生成提成（供后续「确认收货事件」钩子直接调用；幂等）
     * 说明：本版为了不触碰高风险大文件 StoreOrderRepository，确认收货后由每日任务扫描生成；
     *       若后续要在 takeOrder() 里即时生成，只需加一行 app()->make(...)->generateForOrder($orderId)。
     * @return array{order_id:int,status:string,remark?:string,row?:array}
     */
    public function generateForOrder(int $orderId, bool $dryRun = false): array
    {
        $cfg = $this->config();
        if (!$cfg['enabled']) {
            return ['order_id' => $orderId, 'status' => 'skipped', 'remark' => '总开关关闭'];
        }
        $hasSnapStaff = $this->hasColumn(self::PROFIT, 'staff_uid');
        $fields = 'o.order_id,o.order_sn,o.mer_id,o.uid,o.verify_time,o.pay_price,o.pay_postage,'
            . 'p.id AS profit_id,p.profit_amount,p.merchant_amount';
        if ($hasSnapStaff) $fields .= ',p.staff_uid AS snap_staff_uid';
        $order = Db::name(self::ORDER)->alias('o')
            ->join(self::PROFIT . ' p', 'p.order_id = o.order_id')
            ->where('o.order_id', $orderId)->where('o.paid', 1)->where('o.is_del', 0)
            ->where('p.status', '<>', 3)
            ->field($fields)->find();
        if (!$order) return ['order_id' => $orderId, 'status' => 'skipped', 'remark' => '订单不存在/未支付/无毛利快照'];
        if (Db::name(self::TABLE)->where('order_id', $orderId)->find()) {
            return ['order_id' => $orderId, 'status' => 'skipped', 'remark' => '提成行已存在（幂等）'];
        }
        $one = $this->buildOne($order, $cfg, $hasSnapStaff);
        if ($dryRun) return ['order_id' => $orderId, 'status' => 'dry_run'] + $one;
        if ($one['action'] === 'marker') {
            Db::transaction(function () use ($order, $one) {
                $this->insertMarker($order, $one['remark']);
            });
            return ['order_id' => $orderId, 'status' => 'marker', 'remark' => $one['remark']];
        }
        if ($one['action'] !== 'create') {
            return ['order_id' => $orderId, 'status' => 'skipped', 'remark' => (string)($one['remark'] ?? '')];
        }
        $written = Db::transaction(function () use ($orderId, $one) {
            return $this->insertRow($orderId, $one['row']);
        });
        if ($written && (int)$one['row']['audit_status'] === self::AUDIT_PENDING) {
            $this->writeAlert('staff_commission_audit', (int)$order['mer_id'], $orderId, (string)$one['row']['remark']);
        }
        return ['order_id' => $orderId, 'status' => $written ? 'created' : 'exists', 'row' => $one['row']];
    }

    /**
     * 单订单算出应写行（不写库）
     * @return array{action:string,remark?:string,row?:array}
     */
    private function buildOne(array $order, array $cfg, bool $hasSnapStaff): array
    {
        // P1 T6：v2 引擎开启且该单已有 v2 快照 → 提成金额直接读快照 merchant_staff 行
        // （不再按旧 order_profit 公式重算，避免"快照一份 + 旧链路再算一份"双算）。
        $v2Snap = $this->v2SnapshotForOrder((int)$order['order_id']);
        if ($v2Snap !== null) {
            return $this->buildOneFromV2Snapshot($order, $cfg, $v2Snap);
        }
        $merId = (int)$order['mer_id'];
        $buyerUid = (int)$order['uid'];
        $profit = round((float)$order['profit_amount'], 2);
        $retention = round((float)$order['merchant_amount'], 2);

        // ① 归属：优先支付时快照（order_profit.staff_uid），否则按当前商户级归属
        $staffUid = 0;
        if ($hasSnapStaff && !empty($order['snap_staff_uid'])) {
            $staffUid = (int)$order['snap_staff_uid'];
        }
        if ($staffUid <= 0) {
            $staffUid = app()->make(StaffCustomerRepository::class)->ownerOf($merId, $buyerUid);
        }
        if ($staffUid <= 0) {
            return ['action' => 'marker', 'remark' => '无归属销售员（客户未归因本店销售员）'];
        }
        // ② 自购拦截
        if ($cfg['self_deal_block'] && $staffUid === $buyerUid) {
            return ['action' => 'marker', 'remark' => '自购单不生成提成（buyer_uid = staff_uid）'];
        }
        // ③ 提成率（商户设置，快照）
        $rate = $this->rateRow($merId, $staffUid);
        if (!$rate || (int)$rate['status'] !== 1) {
            return ['action' => 'marker', 'remark' => '销售员未设置有效提成率'];
        }
        $rateValue = round((float)$rate['ratio'], 2);
        if ($rateValue <= 0) {
            return ['action' => 'marker', 'remark' => '提成率为 0，不生成提成'];
        }
        // ④ 毛利必须为正；毛利≤0 提成=0（商户承担负毛利）
        if ($profit <= 0) {
            return ['action' => 'marker', 'remark' => '订单毛利≤0，不计提成（毛利 ' . $profit . '）'];
        }
        // ④-2 生成前已发生退款：全额退款不提成（正常会被订单状态过滤，双保险）；
        //      部分退款按「剩余毛利比例」计提，并把退款进度写入行（后续冲正任务幂等续算）。
        $refundRatio = $this->refundedRatio((int)$order['order_id']);
        if ($refundRatio >= 0.9999) {
            return ['action' => 'marker', 'remark' => '订单已退款，不生成提成'];
        }
        // ⑤ 提成额 = 毛利 × 提成率；上限 ①订单级 ≤ 留存 × 平台上限比例
        // 1.0.269：改用抽取的纯函数 simulateAmount()（= ProfitSimRules::staffAmountFor），与提成试算同源；行为不变。
        $computed = $this->simulateAmount($profit, $retention, $rateValue, $cfg, $refundRatio);
        $rateValue = $computed['rate'];
        $amount = $computed['amount'];
        $capAmount = $computed['cap_amount'];
        $capBase = max(0, $retention);
        $capped = $computed['rate_capped'] || $computed['cap_hit'];
        $audit = $capped;
        $auditLine = round($capBase * $cfg['audit_ratio_of_retention'], 2);
        if ($amount > $auditLine) $audit = true;
        // ⑥ 单销售员月提成上限（0=不限；超出截断并转审核）
        if ($cfg['monthly_cap'] > 0) {
            $usedMonth = round((float)Db::name(self::TABLE)->where('staff_uid', $staffUid)
                ->whereIn('status', [self::STATUS_PENDING, self::STATUS_AVAILABLE, self::STATUS_WITHDRAWN])
                ->where('create_time', '>=', date('Y-m-01 00:00:00'))
                ->where('create_time', '<=', date('Y-m-t 23:59:59'))
                ->sum('amount'), 2);
            $remaining = round($cfg['monthly_cap'] - $usedMonth, 2);
            if ($remaining <= 0) {
                $amount = 0.0;
                $capped = true;
                $audit = true;
            } elseif ($amount > $remaining) {
                $amount = $remaining;
                $capped = true;
                $audit = true;
            }
        }
        if ($amount < 0) $amount = 0.0;
        // ⑦ 兼身份单笔禁双拿（B 方案 2026-12-12）：允许兼身份，销售员提成默认优先；
        //    仅当本单平台分润已先入账时二选一不发提成，统一写冲突日志（后台可查）。
        $decision = app()->make(IdentityConflictGuard::class)->judge(
            $staffUid,
            (int)$order['order_id'],
            $merId,
            IdentityConflictGuard::T_STAFF,
            ['amount' => $amount, 'source' => 'staff_commission']
        );
        if (empty($decision['allow'])) {
            return ['action' => 'marker', 'remark' => mb_substr('提成不发：' . (string)$decision['reason'], 0, 255)];
        }
        // ⑧ 确认收货时间 / 生效日
        $confirmTime = $this->toDateTime($order['verify_time']);
        if ($confirmTime === '') {
            return ['action' => 'skip', 'remark' => '缺少确认收货时间'];
        }
        $availableDate = date('Y-m-d', strtotime($confirmTime . ' +' . $cfg['settle_delay_days'] . ' days'));

        $remark = '确认收货生成；毛利 ' . $profit . ' × 提成率 ' . $rateValue . '% = ' . $amount;
        if ($refundRatio > 0) $remark .= '（已退 ' . round($refundRatio * 100, 2) . '%，按剩余毛利计提）';
        if ($capped) $remark .= '；已达上限截断（订单上限 ' . $capAmount . '）';
        $platformLabels = $this->platformRoleLabels($staffUid);
        if ($platformLabels) {
            // 兼身份允许：本单提成照发，仅在备注留痕便于对账
            $remark .= '；兼身份（平台身份：' . implode('/', $platformLabels) . '），本单按提成优先发放';
        }
        if ((int)$rate['status'] !== 1) $remark .= '；提成率配置非启用';

        return ['action' => 'create', 'row' => [
            'mer_id' => $merId,
            'staff_uid' => $staffUid,
            'buyer_uid' => $buyerUid,
            'order_id' => (int)$order['order_id'],
            'order_sn' => (string)$order['order_sn'],
            'profit_id' => (int)$order['profit_id'],
            'profit_amount' => $profit,
            'merchant_amount' => $retention,
            'rate' => $rateValue,
            'amount' => $amount,
            'cap_ratio' => round($cfg['max_ratio_of_retention'] * 100, 2),
            'status' => self::STATUS_PENDING,
            'audit_status' => $audit ? self::AUDIT_PENDING : self::AUDIT_NONE,
            'confirm_time' => $confirmTime,
            'available_date' => $availableDate,
            'refunded_ratio' => round($refundRatio, 4),
            'remark' => mb_substr($remark, 0, 255),
        ]];
    }

    /**
     * v2 快照单：返回 order_profit 主行（calc_version=v2），否则 null（开关关闭/legacy 单返回 null，走旧链路）
     */
    private function v2SnapshotForOrder(int $orderId): ?array
    {
        if ($orderId <= 0) return null;
        try {
            /** @var MeishidaProfitV2CalcRepository $engine */
            $engine = app()->make(MeishidaProfitV2CalcRepository::class);
            if (!$engine->enabled()) return null;
        } catch (\Throwable $e) {
            return null;
        }
        try {
            $row = app()->make(ProfitSnapshotRepository::class)->findByOrder($orderId);
        } catch (\Throwable $e) {
            return null;
        }
        if (!$row) return null;
        return (string)($row['calc_version'] ?? '') === MeishidaProfitV2CalcRepository::CALC_VERSION ? $row : null;
    }

    /**
     * v2 快照单生成提成行（T6 双算修复唯一入口）
     * - 归属：取快照 merchant_staff 明细行的 subject_id（支付时锁定的归属，不读当前客户归属）；
     * - 金额：取快照 merchant_staff 行净额（原始行 + T7 冲正行），引擎已按「商户段/上限」约束；
     * - 幂等：提成台账 UNIQUE(order_id) / 应用层查重，同一单只发一份。
     */
    private function buildOneFromV2Snapshot(array $order, array $cfg, array $snap): array
    {
        $merId = (int)$order['mer_id'];
        $buyerUid = (int)$order['uid'];
        $orderId = (int)$order['order_id'];
        $profitId = (int)$snap['id'];
        /** @var ProfitSnapshotRepository $snapRepo */
        $snapRepo = app()->make(ProfitSnapshotRepository::class);
        $items = $snapRepo->netItems($profitId);
        $staffRow = null;
        $merchantRow = null;
        $netCents = 0;
        $merchantCents = 0;
        foreach ($items as $it) {
            $cents = (int)round((float)$it['amount'] * 100);
            $netCents += $cents;
            if ((string)$it['role_key'] === 'merchant_staff') {
                $staffRow = $it;
            }
            if ((string)$it['segment'] === 'merchant' && (string)$it['subject_type'] === 'merchant') {
                $merchantRow = $it;
                $merchantCents += $cents;
            }
        }
        $netProfit = round($netCents / 100, 2);
        $merchantAmount = round($merchantCents / 100, 2);
        $staffUid = $staffRow ? (int)$staffRow['subject_id'] : 0;
        $amount = $staffRow ? round((float)$staffRow['amount'], 2) : 0.0;
        if ($staffUid <= 0) {
            return ['action' => 'marker', 'remark' => 'V2 快照无业务员提成行（支付时未归属销售员/提成 0），本单不提成'];
        }
        if ($amount <= 0) {
            return ['action' => 'marker', 'remark' => 'V2 快照业务员提成净额为 0（可能已全额退款/引擎判定为 0），本单不提成'];
        }
        if ($cfg['self_deal_block'] && $staffUid === $buyerUid) {
            return ['action' => 'marker', 'remark' => '自购单不生成提成（V2 快照 buyer_uid = staff_uid）'];
        }
        $confirmTime = $this->toDateTime($order['verify_time']);
        if ($confirmTime === '') {
            return ['action' => 'skip', 'remark' => '缺少确认收货时间'];
        }
        $availableDate = date('Y-m-d', strtotime($confirmTime . ' +' . $cfg['settle_delay_days'] . ' days'));
        // 记录已退比例（T7 冲正后净额已同步，供旧退款任务幂等跳过；比例来自退款单累计）
        $refundRatio = 0.0;
        try {
            $refundRatio = $this->refundedRatio($orderId);
        } catch (\Throwable $e) {
            $refundRatio = 0.0;
        }
        // 审核线：提成 > 留存 × 审核比例 → 待审核（与旧链路同口径，便于后台统一处理）
        $audit = false;
        $capBase = max(0, $merchantAmount);
        $auditLine = round($capBase * $cfg['audit_ratio_of_retention'], 2);
        if ($amount > $auditLine) $audit = true;
        // 兼身份单笔禁双拿守卫（与旧链路一致）
        $decision = app()->make(IdentityConflictGuard::class)->judge(
            $staffUid,
            $orderId,
            $merId,
            IdentityConflictGuard::T_STAFF,
            ['amount' => $amount, 'source' => 'staff_commission_v2']
        );
        if (empty($decision['allow'])) {
            return ['action' => 'marker', 'remark' => mb_substr('提成不发：' . (string)$decision['reason'], 0, 255)];
        }
        $rate = round((float)($staffRow['ratio'] ?? 0), 4);
        if ($rate <= 0 && $netProfit > 0) $rate = round($amount / $netProfit * 100, 4);
        $remark = '确认收货生成；V2快照提成（金额取自快照 merchant_staff 净额，不再按旧 order_profit 重算）；'
            . '毛利 ' . $netProfit . '；提成 ' . $amount . '（比例 ' . $rate . '%）';
        if ($refundRatio > 0) $remark .= '；已退 ' . round($refundRatio * 100, 2) . '%（净额已冲减）';
        if ($audit) $remark .= '；超过审核线 ' . $auditLine . '，转审核';
        return ['action' => 'create', 'row' => [
            'mer_id' => $merId,
            'staff_uid' => $staffUid,
            'buyer_uid' => $buyerUid,
            'order_id' => $orderId,
            'order_sn' => (string)$order['order_sn'],
            'profit_id' => $profitId,
            'profit_amount' => $netProfit,
            'merchant_amount' => $merchantAmount,
            'rate' => $rate,
            'amount' => $amount,
            // v2 行由 T7 按快照净额精确同步（不走比例重算），cap_ratio 置 100 防旧比例重算误截断
            'cap_ratio' => 100.00,
            'status' => self::STATUS_PENDING,
            'audit_status' => $audit ? self::AUDIT_PENDING : self::AUDIT_NONE,
            'confirm_time' => $confirmTime,
            'available_date' => $availableDate,
            'refunded_ratio' => round($refundRatio, 4),
            'remark' => mb_substr($remark, 0, 255),
        ]];
    }

    /**
     * P1 T7：v2 快照退款冲正后，按快照 merchant_staff 净额精确同步提成台账（幂等：refunded_ratio 进度）
     * - 待生效：金额改为净额，净额=0 → 作废；
     * - 可提现/已提现：差额从钱包扣回（允许转负=待扣回），净额=0 → 已冲正；
     * @return array{status:string,amount:float,new_amount:float,deduct:float}
     */
    public function applyV2RefundSnapshot(int $orderId, float $netStaffAmount, float $refundRatio, int $refundId = 0): array
    {
        $skip = ['status' => 'skipped', 'amount' => 0.0, 'new_amount' => 0.0, 'deduct' => 0.0];
        if ($orderId <= 0) return $skip;
        $row = Db::name(self::TABLE)->where('order_id', $orderId)->lock(true)->find();
        if (!$row || (int)$row['staff_uid'] <= 0) return $skip;
        if (!in_array((int)$row['status'], [self::STATUS_PENDING, self::STATUS_AVAILABLE, self::STATUS_WITHDRAWN], true)) {
            return $skip;
        }
        $ratio = min(1.0, max(0.0, $refundRatio));
        if ($ratio <= (float)$row['refunded_ratio'] + 0.00005) return $skip;
        $oldAmount = round((float)$row['amount'], 2);
        $newAmount = round(max(0.0, $netStaffAmount), 2);
        if ($newAmount > $oldAmount) $newAmount = $oldAmount;   // 冲正只减不增
        $deduct = round($oldAmount - $newAmount, 2);
        $status = (int)$row['status'];
        $newStatus = $status;
        $now = date('Y-m-d H:i:s');
        if ($status === self::STATUS_PENDING) {
            if ($newAmount <= 0) $newStatus = self::STATUS_VOID;
        } else {
            if ($newAmount <= 0) $newStatus = self::STATUS_REVERSED;
            if ($deduct > 0) {
                app()->make(StaffWalletRepository::class)->debit((int)$row['staff_uid'], (int)$row['mer_id'], $deduct);
            }
        }
        $remark = (string)$row['remark'] . '；T7退款冲正 ' . round($ratio * 100, 2) . '%'
            . ($deduct > 0 ? '，扣回 ' . $deduct : '') . '（按快照净额同步）';
        Db::name(self::TABLE)->where('id', (int)$row['id'])->update([
            'amount' => $newAmount,
            'status' => $newStatus,
            'refunded_ratio' => round($ratio, 4),
            'refunded_amount' => round((float)$row['refunded_amount'] + $deduct, 2),
            'last_refund_id' => $refundId,
            'remark' => mb_substr($remark, 0, 255),
            'update_time' => $now,
        ]);
        return ['status' => 'synced', 'amount' => $deduct, 'new_amount' => $newAmount, 'deduct' => $deduct];
    }

    /**
     * P1 F1：锁毛利 G 变化后同步提成台账（多退少补；与 T7 退款冲正同构，幂等：remark 标记 锁毛利#v{costVersion}）
     * - 待生效(0)：按新净额改金额（净额=0 → 作废），不搬钱包；
     * - 可提现(1)/已提现(2)：差额<0 → 钱包扣回（允许转负）；差额>0 → 钱包补发；净额=0 → 已冲正；
     * - 已冲正/已作废：跳过（不改历史）。
     * 说明：锁毛利重算后快照 merchant_staff 行为新净额；本方法把"已生成台账"的金额同步到新净额，
     *       使「台账 = 快照净额」，避免锁后多提/少提。
     * @return array{status:string,old_amount?:float,new_amount?:float,delta?:float,deduct?:float,credit?:float}
     */
    public function applyV2LockSnapshot(int $orderId, float $netStaffAmount, int $costVersion, float $oldG = 0.0, float $newG = 0.0): array
    {
        $skip = ['status' => 'skipped', 'old_amount' => 0.0, 'new_amount' => 0.0, 'delta' => 0.0, 'deduct' => 0.0, 'credit' => 0.0];
        if ($orderId <= 0) return $skip;
        $row = Db::name(self::TABLE)->where('order_id', $orderId)->lock(true)->find();
        if (!$row || (int)$row['staff_uid'] <= 0) return $skip;
        if (!in_array((int)$row['status'], [self::STATUS_PENDING, self::STATUS_AVAILABLE, self::STATUS_WITHDRAWN], true)) {
            return $skip;
        }
        $oldAmount = round((float)$row['amount'], 2);
        $newAmount = round(max(0.0, $netStaffAmount), 2);
        $delta = round($newAmount - $oldAmount, 2);
        if (abs($delta) < 0.005) {
            return ['status' => 'skipped', 'reason' => 'no_change', 'old_amount' => $oldAmount, 'new_amount' => $newAmount,
                'delta' => 0.0, 'deduct' => 0.0, 'credit' => 0.0];
        }
        $marker = '锁毛利#v' . $costVersion;
        if (strpos((string)($row['remark'] ?? ''), $marker) !== false) {
            return ['status' => 'skipped', 'reason' => 'already_synced', 'old_amount' => $oldAmount, 'new_amount' => $newAmount,
                'delta' => 0.0, 'deduct' => 0.0, 'credit' => 0.0];
        }
        $status = (int)$row['status'];
        $newStatus = $status;
        $deduct = 0.0;
        $credit = 0.0;
        $now = date('Y-m-d H:i:s');
        if ($status === self::STATUS_PENDING) {
            if ($newAmount <= 0) $newStatus = self::STATUS_VOID;
        } else {
            if ($newAmount <= 0) $newStatus = self::STATUS_REVERSED;
            if ($delta < 0) {
                $deduct = round(-$delta, 2);
                app()->make(StaffWalletRepository::class)->debit((int)$row['staff_uid'], (int)$row['mer_id'], $deduct);
            } elseif ($delta > 0) {
                $credit = $delta;
                app()->make(StaffWalletRepository::class)->credit((int)$row['staff_uid'], (int)$row['mer_id'], $credit);
            }
        }
        $remark = (string)($row['remark'] ?? '') . '；' . $marker . ' 锁毛利重算 G ' . round($oldG, 2) . '→' . round($newG, 2)
            . '：提成 ' . $oldAmount . '→' . $newAmount
            . ($deduct > 0 ? '（扣回 ' . $deduct . '）' : ($credit > 0 ? '（补发 ' . $credit . '）' : ''));
        $update = [
            'amount' => $newAmount,
            'status' => $newStatus,
            'remark' => mb_substr($remark, 0, 255),
            'update_time' => $now,
        ];
        if ($deduct > 0) {
            $update['refunded_amount'] = round((float)$row['refunded_amount'] + $deduct, 2);
        }
        Db::name(self::TABLE)->where('id', (int)$row['id'])->update($update);
        return ['status' => 'synced', 'old_amount' => $oldAmount, 'new_amount' => $newAmount, 'delta' => $delta,
            'deduct' => $deduct, 'credit' => $credit, 'new_status' => $newStatus];
    }

    /** 幂等写入提成行（返回 false=已存在） */
    private function insertRow(int $orderId, array $row): bool
    {
        $exists = Db::name(self::TABLE)->where('order_id', $orderId)->lock(true)->find();
        if ($exists) return false;
        $now = date('Y-m-d H:i:s');
        $row['create_time'] = $now;
        $row['update_time'] = $now;
        try {
            Db::name(self::TABLE)->insert($row);
        } catch (\Throwable $e) {
            $msg = $e->getMessage();
            if (strpos($msg, 'Duplicate') !== false || strpos($msg, '1062') !== false) return false;
            throw $e;
        }
        return true;
    }

    /** 无提成标记行（staff_uid=0；避免订单被反复扫描） */
    private function insertMarker(array $order, string $remark): void
    {
        $exists = Db::name(self::TABLE)->where('order_id', (int)$order['order_id'])->lock(true)->find();
        if ($exists) return;
        $now = date('Y-m-d H:i:s');
        try {
            Db::name(self::TABLE)->insert([
                'mer_id' => (int)$order['mer_id'],
                'staff_uid' => 0,
                'buyer_uid' => (int)$order['uid'],
                'order_id' => (int)$order['order_id'],
                'order_sn' => (string)$order['order_sn'],
                'profit_id' => (int)$order['profit_id'],
                'profit_amount' => round((float)$order['profit_amount'], 2),
                'merchant_amount' => round((float)$order['merchant_amount'], 2),
                'rate' => 0,
                'amount' => 0,
                'status' => self::STATUS_VOID,
                'audit_status' => self::AUDIT_NONE,
                'confirm_time' => $this->toDateTime($order['verify_time']) ?: null,
                'available_date' => null,
                'remark' => mb_substr($remark, 0, 255),
                'create_time' => $now,
                'update_time' => $now,
            ]);
        } catch (\Throwable $e) {
            $msg = $e->getMessage();
            if (strpos($msg, 'Duplicate') === false && strpos($msg, '1062') === false) throw $e;
        }
    }

    // =================================================================
    // T+N 生效（待生效 → 可提现 → 入独立钱包）
    // =================================================================

    /**
     * 把 available_date 已到、审核通过的待生效提成入钱包（幂等）
     * @param array{limit?:int,mer_id?:int} $options
     */
    public function activate(array $options = []): array
    {
        $cfg = $this->config();
        $result = ['enabled' => $cfg['enabled'], 'scanned' => 0, 'activated' => 0,
            'voided' => 0, 'reversed' => 0, 'held' => 0, 'skipped' => 0, 'errors' => 0, 'amount' => 0.0];
        if (!$cfg['enabled']) {
            $result['reason'] = 'staff_commission_disabled';
            return $result;
        }
        $limit = max(1, (int)($options['limit'] ?? 500));
        $merId = (int)($options['mer_id'] ?? 0);
        $today = date('Y-m-d');
        $query = Db::name(self::TABLE)
            ->where('status', self::STATUS_PENDING)
            ->where('audit_status', '<>', self::AUDIT_PENDING)
            ->where('available_date', '<=', $today)
            ->where('staff_uid', '>', 0)
            ->where('amount', '>', 0);
        if ($merId > 0) $query->where('mer_id', $merId);
        $rows = $query->order('id asc')->limit($limit)->select()->toArray();
        $result['scanned'] = count($rows);

        foreach ($rows as $item) {
            try {
                $one = Db::transaction(function () use ($item) {
                    return $this->activateOne((int)$item['id']);
                });
                foreach (['activated', 'voided', 'reversed', 'held', 'skipped'] as $k) {
                    if (!empty($one[$k])) $result[$k] += $one[$k];
                }
                if (!empty($one['amount'])) $result['amount'] = round($result['amount'] + $one['amount'], 2);
            } catch (\Throwable $e) {
                $result['errors']++;
                if (!isset($result['first_error'])) $result['first_error'] = $item['id'] . ': ' . $e->getMessage();
            }
        }
        return $result;
    }

    /** 单条生效（事务内调用） */
    private function activateOne(int $id): array
    {
        $row = Db::name(self::TABLE)->where('id', $id)->lock(true)->find();
        if (!$row || (int)$row['status'] !== self::STATUS_PENDING) return ['skipped' => 1];
        $orderId = (int)$row['order_id'];
        $merId = (int)$row['mer_id'];
        $staffUid = (int)$row['staff_uid'];
        $now = date('Y-m-d H:i:s');

        // ① 退款优先：已成功退款的订单不得生效
        //    - 新发现退款：先按累计退款比例重算/作废（progress 记入 refunded_ratio）
        //    - 已处理过的部分退款：金额已缩，继续按剩余金额走生效流程
        //    - 已全额退款：作废，不入钱包
        $refundRatio = $this->refundedRatio($orderId);
        if ($refundRatio > 0) {
            $adjust = $this->applyRefundRatio($row, $refundRatio, 0);
            if ($adjust['status'] !== 'skipped') return ['reversed' => 1];
            if ($refundRatio >= 0.9999) return ['voided' => 1];
            $row = Db::name(self::TABLE)->where('id', $id)->lock(true)->find();
            if (!$row || (int)$row['status'] !== self::STATUS_PENDING) return ['skipped' => 1];
        }
        // ② 销售员离职/身份失效：未生效提成停发
        $staff = Db::name(self::STAFF)->where('mer_id', $merId)->where('uid', $staffUid)->where('is_del', 0)->find();
        $rate = Db::name(self::RATE)->where('mer_id', $merId)->where('staff_uid', $staffUid)->find();
        if (!$staff || (int)$staff['role'] !== 2 || !$rate || (int)$rate['status'] !== 1) {
            Db::name(self::TABLE)->where('id', $id)->where('status', self::STATUS_PENDING)->update([
                'status' => self::STATUS_VOID, 'audit_status' => self::AUDIT_NONE,
                'remark' => mb_substr('销售员已离职/提成率停用，未生效提成停发。' . (string)$row['remark'], 0, 255),
                'update_time' => $now,
            ]);
            return ['voided' => 1];
        }
        // ③ 兼身份单笔禁双拿（B 方案）：提成默认优先；
        //    仅当本单平台分润已先入账（一单只发一条）时作废不发，并写冲突日志。
        $decision = app()->make(IdentityConflictGuard::class)->judge(
            $staffUid,
            $orderId,
            $merId,
            IdentityConflictGuard::T_STAFF,
            ['amount' => (float)$row['amount'], 'source' => 'staff_commission']
        );
        if (empty($decision['allow'])) {
            Db::name(self::TABLE)->where('id', $id)->where('status', self::STATUS_PENDING)->update([
                'status' => self::STATUS_VOID,
                'remark' => mb_substr('提成不发：' . (string)$decision['reason'] . '。' . (string)$row['remark'], 0, 255),
                'update_time' => $now,
            ]);
            return ['voided' => 1];
        }
        $amount = round((float)$row['amount'], 2);
        if ($amount <= 0) return ['skipped' => 1];
        // ④ 条件更新抢占：并发/重复任务只有一个能把 0→1（失败则不入钱包）
        $affected = Db::name(self::TABLE)->where('id', $id)->where('status', self::STATUS_PENDING)->update([
            'status' => self::STATUS_AVAILABLE,
            'settle_time' => $now,
            'update_time' => $now,
        ]);
        if (!$affected) return ['skipped' => 1];
        // ⑤ 入独立钱包（同一事务；失败回滚状态，不会少账/多账）
        $wallet = app()->make(StaffWalletRepository::class)->credit($staffUid, $merId, $amount);
        Db::name(self::TABLE)->where('id', $id)->update([
            'wallet_id' => (int)$wallet['wallet_id'], 'update_time' => $now,
        ]);
        return ['activated' => 1, 'amount' => $amount];
    }

    // =================================================================
    // 退款 / 取消 / 作废冲正
    // =================================================================

    /**
     * 扫描已成功退款的订单，按退款比例冲正提成（幂等）
     * @param array{limit?:int} $options
     */
    public function applyRefunds(array $options = []): array
    {
        $limit = max(1, (int)($options['limit'] ?? 200));
        $refunds = Db::name(self::REFUND)
            ->where('refund_type', 1)->where('status', 3)->where('is_del', 0)
            ->order('refund_order_id desc')->limit($limit)->select()->toArray();
        $result = ['scanned' => count($refunds), 'adjusted' => 0, 'voided' => 0,
            'reversed' => 0, 'unsettled' => 0, 'skipped' => 0, 'errors' => 0, 'amount' => 0.0];
        foreach ($refunds as $refund) {
            try {
                $one = Db::transaction(function () use ($refund) {
                    return $this->reverseByOrder((int)$refund['order_id'], (int)$refund['refund_order_id']);
                });
                foreach (['adjusted', 'voided', 'reversed', 'unsettled', 'skipped'] as $k) {
                    if (!empty($one[$k])) $result[$k] += $one[$k];
                }
                if (!empty($one['amount'])) $result['amount'] = round($result['amount'] + $one['amount'], 2);
            } catch (\Throwable $e) {
                $result['errors']++;
                if (!isset($result['first_error'])) $result['first_error'] = $refund['order_id'] . ': ' . $e->getMessage();
            }
        }
        return $result;
    }

    /** 按订单累计退款比例冲正（事务内调用） */
    private function reverseByOrder(int $orderId, int $refundId = 0): array
    {
        $rows = Db::name(self::TABLE)->where('order_id', $orderId)
            ->where('staff_uid', '>', 0)
            ->whereIn('status', [self::STATUS_PENDING, self::STATUS_AVAILABLE, self::STATUS_WITHDRAWN])
            ->select()->toArray();
        if (!$rows) return ['skipped' => 1];
        $ratio = $this->refundedRatio($orderId);
        if ($ratio <= 0) return ['skipped' => 1];
        $out = ['adjusted' => 0, 'voided' => 0, 'reversed' => 0, 'unsettled' => 0, 'amount' => 0.0];
        foreach ($rows as $item) {
            $row = Db::name(self::TABLE)->where('id', (int)$item['id'])->lock(true)->find();
            if (!$row) continue;
            $one = $this->applyRefundRatio($row, $ratio, $refundId);
            if ($one['status'] === 'skipped') {
                $out['skipped'] = ($out['skipped'] ?? 0) + 1;
                continue;
            }
            $out['adjusted']++;
            if ($one['status'] === 'voided') $out['voided']++;
            if ($one['status'] === 'reversed') $out['reversed']++;
            if ($one['status'] === 'unsettled') $out['unsettled']++;
            $out['amount'] = round($out['amount'] + $one['amount'], 2);
        }
        if ($out['adjusted'] === 0) $out['skipped'] = 1;
        return $out;
    }

    /**
     * 按累计退款比例调整单行（幂等：refunded_ratio 为进度）
     * - 待生效(status=0)：按剩余毛利重算金额；全额退款→作废，不动钱包
     * - 可提现/已提现(status=1/2)：扣可提现余额（允许转负=待扣回）；全额→已冲正
     */
    private function applyRefundRatio(array $row, float $ratio, int $refundId): array
    {
        $ratio = min(1.0, max(0.0, $ratio));
        $prev = (float)$row['refunded_ratio'];
        if ($ratio <= $prev + 0.00005) return ['status' => 'skipped', 'amount' => 0.0];
        $status = (int)$row['status'];
        $amount = round((float)$row['amount'], 2);
        $statusText = 'adjusted';
        $newAmount = $amount;
        $deduct = 0.0;
        $newStatus = $status;
        $now = date('Y-m-d H:i:s');

        if ($status === self::STATUS_PENDING) {
            // 未生效：按剩余毛利重算（不碰钱包）
            $recalc = $this->recalcAmount($row, 1 - $ratio);
            $newAmount = $recalc;
            if ($ratio >= 0.9999) {
                $newStatus = self::STATUS_VOID;
                $statusText = 'voided';
            } else {
                $statusText = 'unsettled';
            }
        } else {
            // 已入钱包：按比例扣回（可转负）
            // 金额本身已随上次退款缩过，故按「剩余比例」折算目标额，避免多次部分退款重复扣多。
            $remain = max(0.000001, 1 - $prev);
            $newAmount = round($amount * (1 - $ratio) / $remain, 2);
            if ($newAmount > $amount) $newAmount = $amount;
            if ($newAmount < 0) $newAmount = 0.0;
            $deduct = round($amount - $newAmount, 2);
            if ($deduct > $amount) $deduct = $amount;
            if ($ratio >= 0.9999) {
                $newStatus = self::STATUS_REVERSED;
                $statusText = 'reversed';
            }
            if ($deduct > 0) {
                app()->make(StaffWalletRepository::class)->debit((int)$row['staff_uid'], (int)$row['mer_id'], $deduct);
            }
        }
        $remark = (string)$row['remark'] . '；退款冲正 ' . round($ratio * 100, 2) . '%'
            . ($deduct > 0 ? '，扣回 ' . $deduct : '');
        Db::name(self::TABLE)->where('id', (int)$row['id'])->update([
            'amount' => $newAmount,
            'status' => $newStatus,
            'refunded_ratio' => round($ratio, 4),
            'refunded_amount' => round((float)$row['refunded_amount'] + $deduct, 2),
            'last_refund_id' => $refundId,
            'remark' => mb_substr($remark, 0, 255),
            'update_time' => $now,
        ]);
        return ['status' => $statusText, 'amount' => $deduct];
    }

    /** 按剩余毛利比例重算提成额（含订单级上限） */
    private function recalcAmount(array $row, float $remainRatio): float
    {
        $profit = round((float)$row['profit_amount'] * $remainRatio, 2);
        $rate = (float)$row['rate'];
        $amount = round($profit * $rate / 100, 2);
        $capAmount = round(max(0, (float)$row['merchant_amount']) * ((float)$row['cap_ratio'] / 100), 2);
        $capAmount = round($capAmount * $remainRatio, 2);
        if ($amount > $capAmount) $amount = $capAmount;
        if ($amount < 0) $amount = 0.0;
        return $amount;
    }

    /** 订单累计退款比例（已成功退款金额/商品实付，0-1） */
    private function refundedRatio(int $orderId): float
    {
        $order = Db::name(self::ORDER)->where('order_id', $orderId)
            ->field('order_id,pay_price,pay_postage,status,is_del')->find();
        if (!$order) return 1.0;
        if ((int)$order['status'] === -1) return 1.0; // 整单退款关闭
        $goodsPaid = max(0.01, round((float)$order['pay_price'] - (float)$order['pay_postage'], 2));
        $rows = Db::name(self::REFUND)->where('order_id', $orderId)
            ->where('refund_type', 1)->where('status', 3)->where('is_del', 0)
            ->field('refund_price,refund_postage')->select()->toArray();
        $sum = 0.0;
        foreach ($rows as $r) {
            $sum += max(0, round((float)$r['refund_price'] - (float)$r['refund_postage'], 2));
        }
        return min(1.0, round($sum / $goodsPaid, 6));
    }

    /** 离职停发：该销售员所有未生效提成作废（客户归属走 StaffCustomerRepository::releaseByStaff） */
    public function voidPendingByStaff(int $merId, int $staffUid): int
    {
        if ($merId <= 0 || $staffUid <= 0) return 0;
        return (int)Db::name(self::TABLE)->where('mer_id', $merId)->where('staff_uid', $staffUid)
            ->where('status', self::STATUS_PENDING)->update([
                'status' => self::STATUS_VOID,
                'remark' => '销售员离职，未生效提成停发',
                'update_time' => date('Y-m-d H:i:s'),
            ]);
    }

    // =================================================================
    // 查询 / 看板 / 审核
    // =================================================================

    /** 销售员：我的提成（type=pending/available/withdrawn/reversed/all） */
    public function myList(int $uid, int $merId, string $type, int $page, int $limit): array
    {
        $query = Db::name(self::TABLE)->alias('k')
            ->leftJoin(self::ORDER . ' o', 'o.order_id = k.order_id')
            ->where('k.staff_uid', $uid)->where('k.status', '<>', self::STATUS_VOID);
        if ($merId > 0) $query->where('k.mer_id', $merId);
        if ($type === 'pending') {
            $query->where('k.status', self::STATUS_PENDING);
        } elseif ($type === 'available') {
            $query->where('k.status', self::STATUS_AVAILABLE);
        } elseif ($type === 'withdrawn') {
            $query->where('k.status', self::STATUS_WITHDRAWN);
        } elseif ($type === 'reversed') {
            $query->whereIn('k.status', [self::STATUS_REVERSED]);
        }
        $count = (int)(clone $query)->count();
        $sum = (float)(clone $query)->sum('k.amount');
        $list = $query->field('k.id,k.mer_id,k.order_id,k.order_sn,k.profit_amount,k.merchant_amount,k.rate,k.amount,'
            . 'k.status,k.audit_status,k.confirm_time,k.available_date,k.settle_time,k.remark,k.create_time,'
            . 'o.pay_price,o.pay_postage')
            ->order('k.id desc')->page($page, $limit)->select()->toArray();
        foreach ($list as &$row) {
            $row['status_text'] = $this->statusText((int)$row['status']);
            $row['amount'] = round((float)$row['amount'], 2);
        }
        unset($row);
        return ['count' => $count, 'sum' => round($sum, 2), 'list' => $list];
    }

    /** 销售员看板：我的客户 / 我的提成 / 待生效 / 已生效 / 钱包 */
    public function myDashboard(int $uid, int $merId = 0): array
    {
        $merId = $merId > 0 ? $merId : $this->staffMerId($uid);
        $wallet = app()->make(StaffWalletRepository::class)->overview($uid);
        $pending = round((float)Db::name(self::TABLE)->where('staff_uid', $uid)->where('mer_id', $merId)
            ->where('status', self::STATUS_PENDING)->where('audit_status', '<>', self::AUDIT_PENDING)->sum('amount'), 2);
        $audit = round((float)Db::name(self::TABLE)->where('staff_uid', $uid)->where('mer_id', $merId)
            ->where('status', self::STATUS_PENDING)->where('audit_status', self::AUDIT_PENDING)->sum('amount'), 2);
        $available = round((float)Db::name(self::TABLE)->where('staff_uid', $uid)->where('mer_id', $merId)
            ->where('status', self::STATUS_AVAILABLE)->sum('amount'), 2);
        $withdrawn = round((float)Db::name(self::TABLE)->where('staff_uid', $uid)->where('mer_id', $merId)
            ->where('status', self::STATUS_WITHDRAWN)->sum('amount'), 2);
        $monthIncome = round((float)Db::name(self::TABLE)->where('staff_uid', $uid)->where('mer_id', $merId)
            ->whereIn('status', [self::STATUS_AVAILABLE, self::STATUS_WITHDRAWN])
            ->where('settle_time', '>=', date('Y-m-01 00:00:00'))
            ->sum('amount'), 2);
        $customerCount = (int)Db::name('meishida_staff_customer')->where('mer_id', $merId)
            ->where('staff_uid', $uid)->whereIn('status', [1, 2])->count();
        $rate = $merId > 0 ? $this->rateRow($merId, $uid) : [];
        $staff = $merId > 0 ? $this->staffRow($merId, $uid) : [];
        return [
            'is_salesman' => $merId > 0 && $this->isSalesman($merId, $uid),
            'mer_id' => $merId,
            'staff_role' => (int)($staff['role'] ?? 0),
            'ratio' => round((float)($rate['ratio'] ?? 0), 2),
            'rate_status' => (int)($rate['status'] ?? 0),
            'commission_pending' => $pending,
            'commission_audit' => $audit,
            'commission_available' => $available,
            'commission_withdrawn' => $withdrawn,
            'commission_month' => $monthIncome,
            'commission_total' => round($available + $withdrawn, 2),
            'customer_count' => $customerCount,
            'wallet' => $wallet,
        ];
    }

    /** 商户端：提成台账（管理员看全店） */
    public function merList(int $merId, array $where, int $page, int $limit): array
    {
        $query = $this->ledgerQuery($where);
        $query->where('k.mer_id', $merId);
        return $this->ledgerPage($query, $where, $page, $limit);
    }

    /** 平台端：全平台提成台账 */
    public function adminList(array $where, int $page, int $limit): array
    {
        return $this->ledgerPage($this->ledgerQuery($where), $where, $page, $limit);
    }

    private function ledgerQuery(array $where)
    {
        $query = Db::name(self::TABLE)->alias('k')
            ->leftJoin(self::ORDER . ' o', 'o.order_id = k.order_id')
            ->leftJoin('user u', 'u.uid = k.staff_uid')
            ->where('k.staff_uid', '>', 0);
        if (!empty($where['mer_id'])) $query->where('k.mer_id', (int)$where['mer_id']);
        if (!empty($where['staff_uid'])) $query->where('k.staff_uid', (int)$where['staff_uid']);
        if (!empty($where['order_id'])) $query->where('k.order_id', (int)$where['order_id']);
        if (!empty($where['order_sn'])) $query->where('k.order_sn', (string)$where['order_sn']);
        if (isset($where['status']) && $where['status'] !== '') $query->where('k.status', (int)$where['status']);
        if (isset($where['audit_status']) && $where['audit_status'] !== '') {
            $query->where('k.audit_status', (int)$where['audit_status']);
        }
        if (!empty($where['start_time'])) $query->where('k.create_time', '>=', $where['start_time']);
        if (!empty($where['end_time'])) $query->where('k.create_time', '<=', $where['end_time']);
        if (!empty($where['keyword'])) {
            $kw = mb_substr((string)$where['keyword'], 0, 32);
            $query->where(function ($q) use ($kw) {
                $q->whereLike('u.nickname', '%' . $kw . '%')
                    ->whereOr('o.order_sn', 'like', '%' . $kw . '%')
                    ->whereOr('k.order_sn', 'like', '%' . $kw . '%');
            });
        }
        return $query;
    }

    private function ledgerPage($query, array $where, int $page, int $limit): array
    {
        $count = (int)(clone $query)->count();
        $sum = (float)(clone $query)->sum('k.amount');
        $list = $query->field('k.*,o.pay_price,o.pay_postage,o.status AS order_status,u.nickname,u.phone')
            ->order('k.id desc')->page($page, $limit)->select()->toArray();
        $merIds = array_values(array_unique(array_filter(array_column($list, 'mer_id'))));
        $merNames = $merIds ? Db::name('merchant')->whereIn('mer_id', $merIds)->column('mer_name', 'mer_id') : [];
        foreach ($list as &$row) {
            $row['mer_name'] = (string)($merNames[$row['mer_id']] ?? '');
            $row['status_text'] = $this->statusText((int)$row['status']);
            $row['audit_status_text'] = $this->auditText((int)$row['audit_status']);
            $row['amount'] = round((float)$row['amount'], 2);
        }
        unset($row);
        return ['count' => $count, 'sum' => round($sum, 2), 'list' => $list];
    }

    /** 商户端总览：留存率 / 上限 / 已分配 / 各销售员汇总 */
    public function merOverview(int $merId): array
    {
        $limit = $this->rateLimit($merId);
        $sellers = Db::name(self::RATE)->alias('p')
            ->leftJoin(self::STAFF . ' s', 's.mer_id = p.mer_id AND s.uid = p.staff_uid AND s.is_del = 0')
            ->leftJoin('user u', 'u.uid = p.staff_uid')
            ->where('p.mer_id', $merId)
            ->field('p.staff_uid,p.ratio,p.status,p.remark,p.update_time,u.nickname,u.phone,s.role,s.group_type')
            ->order('p.status desc,p.ratio desc')->select()->toArray();
        foreach ($sellers as &$seller) {
            $uid = (int)$seller['staff_uid'];
            $seller['commission_available'] = round((float)Db::name(self::TABLE)->where('mer_id', $merId)
                ->where('staff_uid', $uid)->where('status', self::STATUS_AVAILABLE)->sum('amount'), 2);
            $seller['commission_pending'] = round((float)Db::name(self::TABLE)->where('mer_id', $merId)
                ->where('staff_uid', $uid)->where('status', self::STATUS_PENDING)->sum('amount'), 2);
            $seller['commission_total'] = round((float)Db::name(self::TABLE)->where('mer_id', $merId)
                ->where('staff_uid', $uid)->whereIn('status', [self::STATUS_AVAILABLE, self::STATUS_WITHDRAWN])->sum('amount'), 2);
            $seller['customer_count'] = (int)Db::name('meishida_staff_customer')->where('mer_id', $merId)
                ->where('staff_uid', $uid)->whereIn('status', [1, 2])->count();
            $seller['dual_identity'] = $this->platformRoleLabels($uid);
            $seller['is_salesman'] = $this->isSalesman($merId, $uid);
        }
        unset($seller);
        $totals = [
            'commission_pending' => round((float)Db::name(self::TABLE)->where('mer_id', $merId)
                ->where('status', self::STATUS_PENDING)->sum('amount'), 2),
            'commission_available' => round((float)Db::name(self::TABLE)->where('mer_id', $merId)
                ->where('status', self::STATUS_AVAILABLE)->sum('amount'), 2),
            'commission_withdrawn' => round((float)Db::name(self::TABLE)->where('mer_id', $merId)
                ->where('status', self::STATUS_WITHDRAWN)->sum('amount'), 2),
            'commission_total' => round((float)Db::name(self::TABLE)->where('mer_id', $merId)
                ->whereIn('status', [self::STATUS_AVAILABLE, self::STATUS_WITHDRAWN])->sum('amount'), 2),
            'customer_count' => (int)Db::name('meishida_staff_customer')->where('mer_id', $merId)
                ->whereIn('status', [1, 2])->count(),
        ];
        return ['mer_id' => $merId, 'limit' => $limit, 'sellers' => $sellers, 'totals' => $totals];
    }

    /** 平台端总览：全平台提成/钱包/待审 */
    public function adminSummary(array $where = []): array
    {
        $query = Db::name(self::TABLE)->where('staff_uid', '>', 0);
        if (!empty($where['mer_id'])) $query->where('mer_id', (int)$where['mer_id']);
        $byStatus = [];
        foreach ([self::STATUS_PENDING, self::STATUS_AVAILABLE, self::STATUS_WITHDRAWN, self::STATUS_REVERSED] as $status) {
            $q = clone $query;
            $byStatus[$status] = [
                'count' => (int)$q->where('status', $status)->count(),
                'amount' => round((float)$q->where('status', $status)->sum('amount'), 2),
            ];
        }
        $auditPending = (clone $query)->where('audit_status', self::AUDIT_PENDING)->count();
        $wallet = Db::name(self::WALLET);
        if (!empty($where['mer_id'])) $wallet->where('mer_id', (int)$where['mer_id']);
        return [
            'by_status' => $byStatus,
            'audit_pending_count' => (int)$auditPending,
            'wallet_available' => round((float)(clone $wallet)->sum('available_amount'), 2),
            'wallet_income' => round((float)(clone $wallet)->sum('total_income'), 2),
            'wallet_withdrawn' => round((float)(clone $wallet)->sum('withdrawn_amount'), 2),
            'seller_count' => (int)Db::name(self::RATE)->where('status', 1)->count(),
            'config' => $this->config(),
        ];
    }

    /** 平台审核：2=通过，3=驳回（驳回即作废不发） */
    public function audit(int $id, int $status, int $operatorUid = 0, string $remark = ''): array
    {
        if (!in_array($status, [self::AUDIT_PASS, self::AUDIT_REJECT], true)) {
            throw new ValidateException('审核状态无效');
        }
        $row = Db::name(self::TABLE)->where('id', $id)->find();
        if (!$row) throw new ValidateException('提成记录不存在');
        if ((int)$row['audit_status'] !== self::AUDIT_PENDING) {
            throw new ValidateException('该记录不在待审核状态');
        }
        $now = date('Y-m-d H:i:s');
        $update = ['audit_status' => $status, 'update_time' => $now];
        if ($status === self::AUDIT_REJECT) {
            $update['status'] = self::STATUS_VOID;
        }
        if ($remark !== '') {
            $update['remark'] = mb_substr((string)$row['remark'] . '；平台审核：' . $remark, 0, 255);
        }
        Db::name(self::TABLE)->where('id', $id)
            ->where('audit_status', self::AUDIT_PENDING)->update($update);
        return ['id' => $id, 'audit_status' => $status];
    }

    public function statusText(int $status): string
    {
        $map = [
            self::STATUS_PENDING => '待生效',
            self::STATUS_AVAILABLE => '可提现',
            self::STATUS_WITHDRAWN => '已提现',
            self::STATUS_REVERSED => '已冲正',
            self::STATUS_VOID => '已作废',
        ];
        return $map[$status] ?? ('状态' . $status);
    }

    public function auditText(int $auditStatus): string
    {
        $map = [self::AUDIT_NONE => '正常', self::AUDIT_PENDING => '待审核', self::AUDIT_PASS => '审核通过', self::AUDIT_REJECT => '审核驳回'];
        return $map[$auditStatus] ?? ('审核' . $auditStatus);
    }

    // =================================================================
    // 内部工具
    // =================================================================

    /** 表是否存在某列（部署顺序容错：未执行 ALTER 时降级） */
    public function hasColumn(string $table, string $column): bool
    {
        static $cache = [];
        $key = $table . '.' . $column;
        if (array_key_exists($key, $cache)) return $cache[$key];
        try {
            $conn = Db::connect();
            $fields = $conn->getTableFields($conn->getConfig('prefix') . $table);
            // getTableFields() 返回字段名列表（array_keys 结果），不是关联数组
            $cache[$key] = is_array($fields) && in_array($column, $fields, true);
        } catch (\Throwable $e) {
            $cache[$key] = false;
        }
        return $cache[$key];
    }

    /**
     * 写 order_profit.staff_uid 用（ProfitCalcRepository 支付快照接入点）：
     * @return int -1=该列未迁移（调用方跳过不写）；>=0=支付时刻归属销售员 uid（0=无）
     */
    public function staffUidForSnapshot(int $merId, int $buyerUid): int
    {
        if (!$this->hasColumn(self::PROFIT, 'staff_uid')) return -1;
        try {
            return app()->make(StaffCustomerRepository::class)->attributeStaffUid($merId, $buyerUid);
        } catch (\Throwable $e) {
            return 0;
        }
    }

    private function toDateTime($value): string
    {
        if ($value === null || $value === '') return '';
        if (is_numeric($value)) return date('Y-m-d H:i:s', (int)$value);
        $ts = strtotime((string)$value);
        return $ts > 0 ? date('Y-m-d H:i:s', $ts) : '';
    }

    /** 提成告警（复用 eb_meishida_profit_alert 表；写失败不影响主流程） */
    private function writeAlert(string $type, int $merId, int $orderId, string $message): void
    {
        try {
            $now = date('Y-m-d H:i:s');
            Db::name('meishida_profit_alert')->insert([
                'type' => $type,
                'mer_id' => $merId,
                'rule_id' => 0,
                'order_id' => $orderId,
                'status' => 0,
                'message' => mb_substr($message, 0, 255),
                'create_time' => $now,
                'update_time' => $now,
            ]);
        } catch (\Throwable $e) {
            // 告警表缺失/异常不阻断提成生成
        }
    }
}
