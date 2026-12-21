<?php
// +----------------------------------------------------------------------
// | 每食达 P1 分润 v2 快照落库与回放（T5）
// | 口径（分润规则引擎设计 v1 §3.8/§5.3–§5.5 / 分润P1施工单 T5 / lead 2026-12-14 派工）：
// |   ① 每单一份全量快照：order_profit（含 12 个新列：规则集版本/三段/各主体/规则副本
// |      calc_version/snapshot_hash/cost_locked 等）+ profit_snapshot_item 逐主体明细行；
// |   ② 幂等：同一订单重复触发只落一份（biz_key=o:订单ID + 事务内订单行锁），二次执行 0 变更；
// |   ③ 快照不可变：只追加不覆盖；规则后续变更不影响已生成快照，回放只读 rule_snapshot_json；
// |   ④ 商户留存行必须落库（D9：Σitems = profit_amount 的闭合前提）；
// |   ⑤ snapshot_hash = md5(规范化 JSON: calc_version+毛利+三段+逐主体明细)，防篡改/供回放比对。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Db;

class ProfitSnapshotRepository
{
    const PROFIT_TABLE = 'meishida_order_profit';
    const ITEM_TABLE = 'meishida_profit_snapshot_item';
    const ORDER_TABLE = 'store_order';

    const STATUS_PENDING = 1;
    const STATUS_SETTLED = 2;
    const STATUS_REVERSED = 3;

    /** 明细行状态：1=有效（原始行） 3=冲正行（T7 退款回冲，不改原行、只追加） */
    const ITEM_VALID = 1;
    const ITEM_REVERSAL = 3;

    /**
     * 落库一份快照（幂等 + 快照不可变）
     * - 事务内先锁订单行（并发安全），再按 biz_key 查重；已存在 → 不覆盖，返回 skipped；
     * - 幂等重复触发时比对 snapshot_hash：一致=正常幂等；不一致=冲突（不覆盖，返回 hash_match=false 供告警）。
     * @param array $order store_order 行
     * @param array $calc MeishidaProfitV2CalcRepository::calculate() 结果
     * @param string $stage pay=支付预快照 / lock=锁毛利
     * @return array{status:string,profit_id:int,item_count:int,hash_match:bool,existing_hash?:string}
     */
    public function persist(array $order, array $calc, string $stage = 'pay'): array
    {
        $orderId = (int)$order['order_id'];
        if ($orderId <= 0) throw new ValidateException('订单 ID 非法，无法落分润快照');
        if (empty($calc['items']) || !isset($calc['profit_amount'])) {
            throw new ValidateException('分润计算结果为空，拒绝落库');
        }
        $bizKey = 'o:' . $orderId;
        $now = date('Y-m-d H:i:s');
        $stage = in_array($stage, ['pay', 'lock', 'manual'], true) ? $stage : 'pay';

        return Db::transaction(function () use ($order, $calc, $orderId, $bizKey, $now, $stage) {
            // ① 订单级行锁（防同一单并发结算）
            Db::name(self::ORDER_TABLE)->where('order_id', $orderId)->lock(true)->find();

            // ② 幂等：已存在快照 → 不覆盖（快照不可变），只回读比对 hash
            $existing = Db::name(self::PROFIT_TABLE)->where('biz_key', $bizKey)->lock(true)->find();
            if ($existing) {
                return [
                    'status' => 'skipped',
                    'profit_id' => (int)$existing['id'],
                    'item_count' => (int)Db::name(self::ITEM_TABLE)->where('profit_id', (int)$existing['id'])->count(),
                    'hash_match' => ((string)$existing['snapshot_hash'] === (string)$calc['snapshot_hash']),
                    'existing_hash' => (string)$existing['snapshot_hash'],
                ];
            }

            // ③ 主快照行（order_profit：12 个新列 + 旧链路兼容列）
            $locked = $stage === 'lock' ? 1 : 0;
            $profitId = (int)Db::name(self::PROFIT_TABLE)->insertGetId([
                'order_id' => $orderId,
                'group_order_id' => (int)($order['group_order_id'] ?? 0),
                'mer_id' => (int)($order['mer_id'] ?? 0),
                'buyer_uid' => (int)($order['uid'] ?? 0),
                'staff_uid' => (int)($calc['staff_uid'] ?? 0),
                'settle_amount' => $this->money($calc['settle_amount'] ?? 0),
                'cost_amount' => $this->money($calc['cost_amount'] ?? 0),
                'cost_module_amount' => $this->money($calc['cost_module_amount'] ?? 0),
                'cost_module_json' => (string)($calc['cost_module_json'] ?? '[]'),
                'profit_amount' => $this->money($calc['profit_amount'] ?? 0),
                // 旧链路兼容：distribute_json 只含角色收益行（平台/渠道/业务员），商户留存走 merchant_amount
                'distribute_json' => (string)($calc['distribute_json'] ?? '[]'),
                'segment_json' => (string)($calc['segment_json'] ?? '{}'),
                'subject_json' => (string)($calc['subject_json'] ?? '{}'),
                'rule_snapshot_json' => (string)($calc['rule_snapshot_json'] ?? '{}'),
                'calc_version' => (string)($calc['calc_version'] ?? MeishidaProfitV2CalcRepository::CALC_VERSION),
                'snapshot_hash' => (string)($calc['snapshot_hash'] ?? ''),
                'cost_locked' => $locked,
                'locked_at' => $locked ? $now : null,
                'cost_version' => $locked ? 1 : 0,
                'available_at' => null,
                'recalc_count' => 0,
                'lines_json' => '[]',
                'merchant_amount' => $this->money($calc['merchant_amount'] ?? 0),
                'rule_id' => $this->primaryRuleId($calc),
                'rule_set_id' => (int)($calc['rule_set_id'] ?? 0),
                'rule_set_version' => (int)($calc['rule_set_version'] ?? 0),
                // P0（T2）：比例版本快照（calc 未携带 rate 块时 0/null，落库与改造前一致）
                'rate_version' => (int)($calc['rate']['version'] ?? 0),
                'rate_effective_at' => $calc['rate']['effective_at'] ?? null,
                'rate_snapshot_json' => mb_substr((string)($calc['rate_snapshot_json'] ?? ''), 0, 512),
                'status' => self::STATUS_PENDING,
                'batch_id' => 0,
                'batch_no' => '',
                'biz_key' => $bizKey,
                'create_time' => $now,
                'update_time' => $now,
            ]);

            // ④ 逐主体明细行（含商户留存行，D9：Σamount = profit_amount）
            $rows = [];
            foreach ((array)$calc['items'] as $item) {
                $rows[] = [
                    'profit_id' => $profitId,
                    'order_id' => $orderId,
                    'mer_id' => (int)($order['mer_id'] ?? 0),
                    // P0（T2）：明细行 4 个比例快照字段（calc 未携带 rate 块时 0/空，与改造前一致）
                    'line_id' => (int)($calc['rate']['line_id'] ?? 0),
                    'line_type' => (string)($calc['rate']['line_type'] ?? ''),
                    'rate_version' => (int)($calc['rate']['version'] ?? 0),
                    'rate_effective_at' => $calc['rate']['effective_at'] ?? null,
                    'segment' => (string)($item['segment'] ?? ''),
                    'subject_type' => (string)($item['subject_type'] ?? ''),
                    'subject_id' => (string)($item['subject_id'] ?? ''),
                    'role_key' => (string)($item['role_key'] ?? ''),
                    'role_name' => mb_substr((string)($item['role_name'] ?? ''), 0, 32),
                    'calc_type' => (string)($item['calc_type'] ?? ''),
                    'value_base' => (string)($item['value_base'] ?? ''),
                    'ratio' => number_format((float)($item['ratio'] ?? 0), 4, '.', ''),
                    'tier_id' => (int)($item['tier_id'] ?? 0),
                    'base_amount' => $this->money($item['base_amount'] ?? 0),
                    'amount' => $this->money($item['amount'] ?? 0),
                    'rule_id' => (int)($item['rule_id'] ?? 0),
                    'rule_scope' => (string)($item['rule_scope'] ?? ''),
                    'rule_source' => (string)($item['rule_source'] ?? 'builtin'),
                    'is_capped' => (int)($item['is_capped'] ?? 0),
                    'status' => 1,
                    'reversal_of' => 0,
                    'biz_key' => $bizKey,
                    'create_time' => $now,
                ];
            }
            if ($rows) Db::name(self::ITEM_TABLE)->insertAll($rows);

            return [
                'status' => 'created',
                'profit_id' => $profitId,
                'item_count' => count($rows),
                'hash_match' => true,
            ];
        });
    }

    /** 按订单读快照主行（biz_key 优先，兼容旧单） */
    public function findByOrder(int $orderId): ?array
    {
        $row = Db::name(self::PROFIT_TABLE)->where('biz_key', 'o:' . $orderId)->find();
        return $row ?: null;
    }

    /** 明细行（默认只取有效行 status=1，按 item_id 升序稳定输出） */
    public function items(int $profitId, bool $onlyValid = true): array
    {
        $query = Db::name(self::ITEM_TABLE)->where('profit_id', $profitId);
        if ($onlyValid) $query->where('status', 1);
        return $query->order('item_id asc')->select()->toArray();
    }

    /** 快照详情（主行 + 明细；供后台查询/回放页使用） */
    public function detail(int $orderId): array
    {
        $row = $this->findByOrder($orderId);
        if (!$row) throw new ValidateException('该订单尚无分润快照：' . $orderId);
        $items = $this->items((int)$row['id']);
        $sum = 0.0;
        foreach ($items as $item) $sum += (float)$item['amount'];
        return [
            'profit' => $row,
            'items' => $items,
            'segment' => json_decode((string)$row['segment_json'], true) ?: [],
            'subject' => json_decode((string)$row['subject_json'], true) ?: [],
            'distribute' => json_decode((string)$row['distribute_json'], true) ?: [],
            'items_sum' => round($sum, 2),
            'closed' => abs($sum - (float)$row['profit_amount']) < 0.005,
        ];
    }

    /**
     * 回放：用快照里的规则副本重算，并与快照逐项比对（不读当前规则表）
     * @return array{match:bool,snapshot_hash:string,replay_hash:string,profit_amount:float,replay_profit:float,
     *               items_diff:array,replay:array}
     */
    public function replay(int $orderId): array
    {
        $row = $this->findByOrder($orderId);
        if (!$row) throw new ValidateException('该订单尚无分润快照，无法回放：' . $orderId);
        $snapshot = json_decode((string)$row['rule_snapshot_json'], true);
        if (!is_array($snapshot)) {
            throw new ValidateException('快照规则副本缺失或非法（rule_snapshot_json），无法回放');
        }
        $engine = app()->make(MeishidaProfitV2CalcRepository::class);
        $replay = $engine->calculateFromSnapshot($snapshot);
        $items = $this->items((int)$row['id']);

        // 逐主体比对（segment+subject_type+subject_id+role_key → amount）
        $want = [];
        foreach ($items as $item) {
            $want[$this->itemKey($item)] = number_format((float)$item['amount'], 2, '.', '');
        }
        $got = [];
        foreach ((array)$replay['items'] as $item) {
            $got[$this->itemKey($item)] = number_format((float)$item['amount'], 2, '.', '');
        }
        $diff = [];
        foreach ($want as $key => $amount) {
            if (!isset($got[$key])) {
                $diff[] = ['key' => $key, 'snapshot' => $amount, 'replay' => null];
            } elseif ($got[$key] !== $amount) {
                $diff[] = ['key' => $key, 'snapshot' => $amount, 'replay' => $got[$key]];
            }
        }
        foreach ($got as $key => $amount) {
            if (!isset($want[$key])) $diff[] = ['key' => $key, 'snapshot' => null, 'replay' => $amount];
        }

        return [
            'order_id' => $orderId,
            'profit_id' => (int)$row['id'],
            'match' => empty($diff)
                && ((string)$row['snapshot_hash'] === (string)$replay['snapshot_hash'])
                && (abs((float)$row['profit_amount'] - (float)$replay['profit_amount']) < 0.005),
            'snapshot_hash' => (string)$row['snapshot_hash'],
            'replay_hash' => (string)$replay['snapshot_hash'],
            'profit_amount' => (float)$row['profit_amount'],
            'replay_profit' => (float)$replay['profit_amount'],
            'items_diff' => $diff,
            'replay' => [
                'segment' => $replay['segment'],
                'items' => $replay['items'],
                'warnings' => $replay['warnings'],
                'skips' => $replay['skips'],
                'rule_set' => $replay['rule_set'],
            ],
        ];
    }

    /**
     * 快照列表（后台查询页；支持商户/日期/calc_version/分页）
     */
    public function lst(array $where = [], int $page = 1, int $limit = 20): array
    {
        $page = max(1, $page);
        $limit = min(100, max(1, $limit));
        $query = Db::name(self::PROFIT_TABLE);
        if (!empty($where['mer_id'])) $query->where('mer_id', (int)$where['mer_id']);
        if (!empty($where['order_id'])) $query->where('order_id', (int)$where['order_id']);
        if (!empty($where['calc_version'])) $query->where('calc_version', (string)$where['calc_version']);
        if (!empty($where['start_time'])) $query->where('create_time', '>=', (string)$where['start_time']);
        if (!empty($where['end_time'])) $query->where('create_time', '<=', (string)$where['end_time']);
        $count = (int)(clone $query)->count();
        $list = $query->order('id desc')->page($page, $limit)->select()->toArray();
        return ['count' => $count, 'list' => $list];
    }

    private function itemKey(array $item): string
    {
        return implode('|', [
            (string)($item['segment'] ?? ''),
            (string)($item['subject_type'] ?? ''),
            (string)($item['subject_id'] ?? ''),
            (string)($item['role_key'] ?? ''),
        ]);
    }

    // ==================================================================
    // P1 T6：锁毛利（支付预快照=预估 → 发货锁毛利=确定）
    // ==================================================================

    /**
     * 锁毛利：用"当前成本口径"重算快照并置 cost_locked=1（快照不可变原则的既定阶段转换：
     * 支付预快照=预估、锁毛利=确定；只允许发生一次，幂等重复调用返回 skipped/0 变更）
     * - 快照不存在 → 拒绝（必须先有支付预快照）；
     * - 已锁定 → skipped；
     * - 已发生退款冲正行（status=3）→ 拒绝（P2 支持退款后重算）；
     * - 重算后整行替换明细（此时尚无冲正行，安全），cost_version+1 / recalc_count+1 / locked_at=now。
     * @param array $order store_order 行
     * @param array $calc MeishidaProfitV2CalcRepository::calculate() 结果（当前成本口径）
     * @return array{status:string,profit_id:int,hash_match:bool,before_profit:float,after_profit:float,item_count:int}
     */
    public function lockCost(array $order, array $calc, array $meta = []): array
    {
        $orderId = (int)($order['order_id'] ?? 0);
        if ($orderId <= 0) throw new ValidateException('订单 ID 非法，无法锁毛利');
        if (empty($calc['items']) || !isset($calc['profit_amount'])) {
            throw new ValidateException('分润计算结果为空，拒绝锁毛利');
        }
        $bizKey = 'o:' . $orderId;
        $now = date('Y-m-d H:i:s');

        return Db::transaction(function () use ($order, $calc, $orderId, $bizKey, $now, $meta) {
            Db::name(self::ORDER_TABLE)->where('order_id', $orderId)->lock(true)->find();
            $existing = Db::name(self::PROFIT_TABLE)->where('biz_key', $bizKey)->lock(true)->find();
            if (!$existing) throw new ValidateException('该订单尚无支付预快照，无法锁毛利：' . $orderId);
            $profitId = (int)$existing['id'];
            $hashMatch = ((string)$existing['snapshot_hash'] === (string)$calc['snapshot_hash']);
            $before = round((float)$existing['profit_amount'], 2);
            if ((int)$existing['cost_locked'] === 1) {
                return [
                    'status' => 'skipped', 'reason' => 'already_locked', 'profit_id' => $profitId,
                    'hash_match' => $hashMatch, 'before_profit' => $before, 'after_profit' => $before,
                    'item_count' => (int)Db::name(self::ITEM_TABLE)->where('profit_id', $profitId)
                        ->where('status', self::ITEM_VALID)->count(),
                ];
            }
            $revCount = (int)Db::name(self::ITEM_TABLE)->where('profit_id', $profitId)
                ->where('status', self::ITEM_REVERSAL)->count();
            if ($revCount > 0) {
                throw new ValidateException('该订单已发生退款冲正（冲正行 ' . $revCount . ' 条），拒绝锁毛利（P2 支持退款后重算）');
            }
            $costVersion = (int)$existing['cost_version'] + 1;
            Db::name(self::PROFIT_TABLE)->where('id', $profitId)->update([
                'group_order_id' => (int)($order['group_order_id'] ?? $existing['group_order_id']),
                'mer_id' => (int)($order['mer_id'] ?? $existing['mer_id']),
                'buyer_uid' => (int)($order['uid'] ?? $existing['buyer_uid']),
                'staff_uid' => (int)($calc['staff_uid'] ?? 0),
                'settle_amount' => $this->money($calc['settle_amount'] ?? 0),
                'cost_amount' => $this->money($calc['cost_amount'] ?? 0),
                'cost_module_amount' => $this->money($calc['cost_module_amount'] ?? 0),
                'cost_module_json' => (string)($calc['cost_module_json'] ?? '[]'),
                'profit_amount' => $this->money($calc['profit_amount'] ?? 0),
                'distribute_json' => (string)($calc['distribute_json'] ?? '[]'),
                'segment_json' => (string)($calc['segment_json'] ?? '{}'),
                'subject_json' => (string)($calc['subject_json'] ?? '{}'),
                'rule_snapshot_json' => (string)($calc['rule_snapshot_json'] ?? '{}'),
                'calc_version' => (string)($calc['calc_version'] ?? MeishidaProfitV2CalcRepository::CALC_VERSION),
                'snapshot_hash' => (string)($calc['snapshot_hash'] ?? ''),
                'rule_id' => $this->primaryRuleId($calc),
                'rule_set_id' => (int)($calc['rule_set_id'] ?? $existing['rule_set_id']),
                'rule_set_version' => (int)($calc['rule_set_version'] ?? $existing['rule_set_version']),
                // P0（T2）：锁毛利重算同样刷新比例版本快照（口径与支付预快照一致）
                'rate_version' => (int)($calc['rate']['version'] ?? $existing['rate_version'] ?? 0),
                'rate_effective_at' => $calc['rate']['effective_at'] ?? ($existing['rate_effective_at'] ?? null),
                'rate_snapshot_json' => mb_substr((string)($calc['rate_snapshot_json'] ?? ($existing['rate_snapshot_json'] ?? '')), 0, 512),
                'merchant_amount' => $this->money($calc['merchant_amount'] ?? 0),
                'cost_locked' => 1,
                'locked_at' => $now,
                'cost_version' => $costVersion,
                'recalc_count' => (int)$existing['recalc_count'] + 1,
                'update_time' => $now,
            ]);
            // P1 F1：锁毛利前先取旧净额明细（供「已入账收益/已生成提成」差额对账；旧行即将被新净额整行替换）
            $oldItems = Db::name(self::ITEM_TABLE)->where('profit_id', $profitId)
                ->where('status', self::ITEM_VALID)
                ->field('segment,subject_type,subject_id,role_key,role_name,amount')
                ->order('item_id asc')->select()->toArray();
            // 明细整行替换（锁毛利前不退款 → 无冲正行，安全）
            Db::name(self::ITEM_TABLE)->where('profit_id', $profitId)->delete();
            $rows = [];
            foreach ((array)$calc['items'] as $item) {
                $rows[] = [
                    'profit_id' => $profitId,
                    'order_id' => $orderId,
                    'mer_id' => (int)($order['mer_id'] ?? 0),
                    // P0（T2）：明细行 4 个比例快照字段
                    'line_id' => (int)($calc['rate']['line_id'] ?? 0),
                    'line_type' => (string)($calc['rate']['line_type'] ?? ''),
                    'rate_version' => (int)($calc['rate']['version'] ?? 0),
                    'rate_effective_at' => $calc['rate']['effective_at'] ?? null,
                    'segment' => (string)($item['segment'] ?? ''),
                    'subject_type' => (string)($item['subject_type'] ?? ''),
                    'subject_id' => (string)($item['subject_id'] ?? ''),
                    'role_key' => (string)($item['role_key'] ?? ''),
                    'role_name' => mb_substr((string)($item['role_name'] ?? ''), 0, 32),
                    'calc_type' => (string)($item['calc_type'] ?? ''),
                    'value_base' => (string)($item['value_base'] ?? ''),
                    'ratio' => number_format((float)($item['ratio'] ?? 0), 4, '.', ''),
                    'tier_id' => (int)($item['tier_id'] ?? 0),
                    'base_amount' => $this->money($item['base_amount'] ?? 0),
                    'amount' => $this->money($item['amount'] ?? 0),
                    'rule_id' => (int)($item['rule_id'] ?? 0),
                    'rule_scope' => (string)($item['rule_scope'] ?? ''),
                    'rule_source' => (string)($item['rule_source'] ?? 'builtin'),
                    'is_capped' => (int)($item['is_capped'] ?? 0),
                    'status' => self::ITEM_VALID,
                    'reversal_of' => 0,
                    'biz_key' => $bizKey,
                    'create_time' => $now,
                ];
            }
            if ($rows) Db::name(self::ITEM_TABLE)->insertAll($rows);
            // P1 F1：锁毛利 G 变化 → 已入账渠道收益 / 已生成业务员提成 差额对账（同事务；失败抛异常回滚整笔锁毛利）
            $lockAdjust = ['g_before' => $before, 'g_after' => round((float)$calc['profit_amount'], 2),
                'g_delta' => round((float)$calc['profit_amount'] - $before, 2),
                'deltas' => [], 'role_income' => ['logs' => 0, 'amount' => 0.0, 'skipped' => 0],
                'staff_commission' => ['status' => 'skipped'], 'applied' => false];
            if (abs((float)$calc['profit_amount'] - $before) >= 0.005 || $oldItems) {
                /** @var \app\common\repositories\meishida\ProfitRefundReversalRepository $revRepo */
                $revRepo = app()->make(\app\common\repositories\meishida\ProfitRefundReversalRepository::class);
                try {
                    $lockAdjust = $revRepo->applyLockCostDelta(
                        $orderId, $profitId, $oldItems, (array)$calc['items'], $costVersion,
                        $existing, (float)$before, (float)$calc['profit_amount']
                    );
                } catch (\Throwable $e) {
                    // 对账失败必须回滚整笔锁毛利，避免"快照已重算、账未同步"的静默不一致
                    throw new ValidateException('锁毛利差额对账失败（已回滚本次锁毛利）：' . $e->getMessage());
                }
            }
            return [
                'status' => 'locked', 'profit_id' => $profitId, 'hash_match' => $hashMatch,
                'before_profit' => $before, 'after_profit' => round((float)$calc['profit_amount'], 2),
                'item_count' => count($rows), 'cost_version' => $costVersion,
                'locked_at' => $now,
                'lock_adjust' => $lockAdjust,
            ];
        });
    }

    // ==================================================================
    // P1 T7：退款回冲行（只追加，不改原快照）
    // ==================================================================

    /** 逐主体净额（原始有效行 + 冲正行；status IN (1,3)，按 item_id 升序） */
    public function netItems(int $profitId): array
    {
        if ($profitId <= 0) return [];
        return Db::name(self::ITEM_TABLE)->where('profit_id', $profitId)
            ->whereIn('status', [self::ITEM_VALID, self::ITEM_REVERSAL])
            ->order('item_id asc')->select()->toArray();
    }

    /** 冲正行（status=3） */
    public function reversals(int $profitId): array
    {
        if ($profitId <= 0) return [];
        return Db::name(self::ITEM_TABLE)->where('profit_id', $profitId)
            ->where('status', self::ITEM_REVERSAL)->order('item_id asc')->select()->toArray();
    }

    /** 净值（原始行 + 冲正行合计，元） */
    public function netAmount(int $profitId): float
    {
        $sum = 0.0;
        foreach ($this->netItems($profitId) as $it) $sum += (float)$it['amount'];
        return round($sum, 2);
    }

    /** 净值（分，整数分闭合用） */
    public function netCents(int $profitId): int
    {
        $cents = 0;
        foreach ($this->netItems($profitId) as $it) $cents += (int)round((float)$it['amount'] * 100);
        return $cents;
    }

    /**
     * 追加冲正行（幂等：同 biz_key 同主体行重复写入由 uk_item 拦截，调用方先查重）
     * @param array $rows 每行含 segment/subject_type/subject_id/role_key/role_name/calc_type/value_base/ratio/
     *                    base_amount/amount/rule_id/rule_scope/rule_source/is_capped/reversal_of
     * @return int 实际写入行数
     */
    public function appendReversalItems(int $profitId, int $orderId, int $merId, array $rows, string $bizKey): int
    {
        if ($profitId <= 0 || !$rows) return 0;
        $now = date('Y-m-d H:i:s');
        $insert = [];
        foreach ($rows as $item) {
            $insert[] = [
                'profit_id' => $profitId,
                'order_id' => $orderId,
                'mer_id' => $merId,
                'segment' => (string)($item['segment'] ?? ''),
                'subject_type' => (string)($item['subject_type'] ?? ''),
                'subject_id' => (string)($item['subject_id'] ?? ''),
                'role_key' => (string)($item['role_key'] ?? ''),
                'role_name' => mb_substr((string)($item['role_name'] ?? ''), 0, 32),
                'calc_type' => (string)($item['calc_type'] ?? ''),
                'value_base' => (string)($item['value_base'] ?? ''),
                'ratio' => number_format((float)($item['ratio'] ?? 0), 4, '.', ''),
                'tier_id' => (int)($item['tier_id'] ?? 0),
                'base_amount' => $this->money($item['base_amount'] ?? 0),
                'amount' => $this->money($item['amount'] ?? 0),
                'rule_id' => (int)($item['rule_id'] ?? 0),
                'rule_scope' => (string)($item['rule_scope'] ?? ''),
                'rule_source' => (string)($item['rule_source'] ?? 'reversal'),
                'is_capped' => (int)($item['is_capped'] ?? 0),
                'status' => self::ITEM_REVERSAL,
                'reversal_of' => (int)($item['reversal_of'] ?? 0),
                'biz_key' => mb_substr($bizKey, 0, 64),
                'create_time' => $now,
            ];
        }
        Db::name(self::ITEM_TABLE)->insertAll($insert);
        return count($insert);
    }

    /** 快照主行（按 profit_id） */
    public function findById(int $profitId): ?array
    {
        if ($profitId <= 0) return null;
        $row = Db::name(self::PROFIT_TABLE)->where('id', $profitId)->find();
        return $row ?: null;
    }

    private function primaryRuleId(array $calc): int
    {
        $platform = $calc['rule_snapshot']['segment_rules']['platform'] ?? null;
        if (is_array($platform) && (int)($platform['rule_id'] ?? 0) > 0) return (int)$platform['rule_id'];
        $channel = $calc['rule_snapshot']['segment_rules']['channel'] ?? null;
        if (is_array($channel) && (int)($channel['rule_id'] ?? 0) > 0) return (int)$channel['rule_id'];
        return 0;
    }

    private function money($value): string
    {
        return number_format((float)$value, 2, '.', '');
    }
}
