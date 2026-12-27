<?php
// +----------------------------------------------------------------------
// | 每食达 P1 T7：分润 v2 退款回冲（只对已有 v2 快照的订单生效；旧单不追溯）
// | 口径（设计 §3.6 / 施工单 T7 / lead 2026-12-14 派工）：
// |   ① 只扫 refund_type IN (1,2) 且 status=3 的成功退款单；订单必须已有 v2 快照（calc_version=v2），
// |      无 v2 快照的旧单完全不走这里（旧链路 msd:profit-refund 保持原行为）；
// |   ② 部分退：按「累计退款金额 / 原结算金额」比例重算毛利池与各段（G' = G × (1−退款比例)，
// |      用快照规则副本回放，绝不读当前规则表），逐主体差额写冲正行（负数/正数差额），
// |      不改原快照行、不删原行（快照不可变，只追加 status=3 冲正行）；
// |   ③ 全额退（比例≈1）→ G'=0，各主体净额冲平为 0；
// |   ④ 幂等：uk_profit_reversal(order_id, refund_order_id) 唯一键；同一退款重复回调只冲一次；
// |      另以「目标净额 − 当前净额」差额判定，重复扫描差 0 → 不写行；
// |   ⑤ 已入账角色收益：仅当该单已生成 role_income_log（批次已确认入账）时，追加负项冲正日志并扣回账户
// |      （允许账户转负=待扣回，沿用现有口径）；未入账则只记快照冲正行（入账时按净额发放）；
// |   ⑥ 商户业务员提成：按快照 merchant_staff 净额精确同步提成台账（T6 双算修复配套）。
// | 平账：原快照行 + 全部冲正行 = 退款后应有净额；Σ各角色净额 = 原应发 × (1−退款比例)（整数分闭合）。
// | 开关：msd_profit_v2_enabled=0 或冲正表不存在 → 拒绝执行，不写任何数据。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Db;

class ProfitRefundReversalRepository
{
    const TABLE = 'meishida_profit_reversal';
    const PROFIT_TABLE = 'meishida_order_profit';
    const ITEM_TABLE = 'meishida_profit_snapshot_item';
    const REFUND_TABLE = 'store_refund_order';
    const ORDER_TABLE = 'store_order';
    const ROLE_LOG = 'meishida_role_income_log';
    const ROLE_ACCOUNT = 'meishida_role_income';

    const SRC_CRON = 'cron';
    const SRC_COMMAND = 'command';
    const SRC_MANUAL = 'manual';

    private static $ready = null;

    /** 冲正表是否已建（生产 T1b 未执行 → false，绝不对生产库产生写/查询错误） */
    public function tableReady(): bool
    {
        if (self::$ready === null) {
            try {
                $table = Db::name(self::TABLE)->getTable();   // information_schema 需要含 eb_ 前缀的真实表名
                $tables = Db::query('SELECT TABLE_NAME FROM information_schema.TABLES '
                    . 'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table]);
                self::$ready = !empty($tables);
            } catch (\Throwable $e) {
                self::$ready = false;
            }
        }
        return (bool)self::$ready;
    }

    public function enabled(): bool
    {
        if (!$this->tableReady()) return false;
        // 两线引擎（profit.v4_enabled=1）的快照同样走本类回冲（按 distribute_json.items 逐行等比例）
        return $this->v2Enabled() || $this->linesEnabled();
    }

    /** 分润 v2 引擎开关（msd_profit_v2_enabled=1） */
    private function v2Enabled(): bool
    {
        try {
            return (bool)app()->make(MeishidaProfitV2CalcRepository::class)->enabled();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** 两线引擎开关（profit.v4_enabled=1；Task 4 新快照 calc_version='lines'） */
    private function linesEnabled(): bool
    {
        try {
            return (bool)ProfitLineRules::cfg('v4_enabled', false);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * 只读：按快照 ID 汇总已落库的退款冲正（eb_meishida_profit_reversal.items_json，status=1）。
     * 供月结结算单（SettleBillRepository）/ 周批（ProfitBatchRepository）把部分退款（未达全额、
     * 快照 status 仍为 1/2）按对象段计入商户应结净额；金额为整数分，冲正为负数。
     * @param array<int|string> $profitIds
     * @return array<int,array{platform:int,channel:int,merchant:array<string,int>,roles:array<string,int>,total:int}>
     */
    public function refundDeltas(array $profitIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $profitIds))));
        $out = [];
        if (!$ids || !$this->tableReady()) {
            return $out;
        }
        foreach (array_chunk($ids, 500) as $chunk) {
            $revs = Db::name(self::TABLE)->whereIn('profit_id', $chunk)->where('status', 1)
                ->field('profit_id,items_json')->order('id asc')->select()->toArray();
            foreach ($revs as $rev) {
                $pid = (int)($rev['profit_id'] ?? 0);
                if ($pid <= 0) {
                    continue;
                }
                $items = json_decode((string)($rev['items_json'] ?? ''), true);
                if (!is_array($items)) {
                    continue;
                }
                if (!isset($out[$pid])) {
                    $out[$pid] = ['platform' => 0, 'channel' => 0, 'merchant' => [], 'roles' => [], 'total' => 0];
                }
                foreach ($items as $it) {
                    if (!is_array($it)) {
                        continue;
                    }
                    $cents = (int)round((float)($it['amount'] ?? 0) * 100);
                    if ($cents === 0) {
                        continue;
                    }
                    $segment = (string)($it['segment'] ?? '');
                    $out[$pid]['total'] += $cents;
                    if ($segment === 'platform') {
                        $out[$pid]['platform'] += $cents;
                        continue;
                    }
                    if ($segment === 'channel') {
                        $out[$pid]['channel'] += $cents;
                        // 报表按个人角色维度（byRole）需要按 role_key 拆分冲正；无 role_key 的历史行只进 channel 合计
                        $rkRole = (string)($it['role_key'] ?? '');
                        if ($rkRole !== '') {
                            $out[$pid]['roles'][$rkRole] = (int)($out[$pid]['roles'][$rkRole] ?? 0) + $cents;
                        }
                        continue;
                    }
                    if ($segment !== 'merchant') {
                        continue;
                    }
                    $merId = (int)($it['mer_id'] ?? 0);
                    if ($merId <= 0) {
                        $sid = $it['subject_id'] ?? '';
                        $merId = is_numeric($sid) ? (int)$sid : 0;
                    }
                    if ($merId <= 0) {
                        continue;
                    }
                    $rk = (string)($it['role_key'] ?? '');
                    if ($rk === 'bind_merchant') {
                        $bucket = 'bind';
                    } elseif (in_array($rk, ['deal_merchant', 'merchant', 'merchant_gross'], true)) {
                        $bucket = 'deal';
                    } else {
                        continue;
                    }
                    $key = $merId . '|' . $bucket;
                    $out[$pid]['merchant'][$key] = (int)($out[$pid]['merchant'][$key] ?? 0) + $cents;
                }
            }
        }
        return $out;
    }

    // ==================================================================
    // 扫描 / 回冲
    // ==================================================================

    /**
     * 扫描成功退款单（refund_type IN (1,2)）并对已有 v2 快照的订单逐笔回冲
     * @return array{scanned:int,reversed:int,skipped:int,failed:int,items:int,amount:float,samples:array,errors:array}
     */
    public function scan(int $limit = 200, string $source = self::SRC_CRON): array
    {
        $out = ['scanned' => 0, 'reversed' => 0, 'skipped' => 0, 'failed' => 0,
            'items' => 0, 'amount' => 0.0, 'samples' => [], 'errors' => []];
        if (!$this->enabled()) {
            $out['disabled'] = true;
            return $out;
        }
        $limit = max(1, $limit);
        $versions = [];
        if ($this->v2Enabled()) $versions[] = MeishidaProfitV2CalcRepository::CALC_VERSION;
        if ($this->linesEnabled()) $versions[] = 'lines';
        if (!$versions) {
            $out['disabled'] = true;
            return $out;
        }
        $refunds = Db::name(self::REFUND_TABLE)->alias('r')
            ->join('meishida_order_profit p', 'p.biz_key = CONCAT(\'o:\', r.order_id)')
            ->where('r.refund_type', 'in', [1, 2])
            ->where('r.status', 3)->where('r.is_del', 0)
            ->whereIn('p.calc_version', $versions)
            ->field('r.refund_order_id,r.order_id,r.refund_type')
            ->order('r.refund_order_id desc')->limit($limit)->select()->toArray();
        $out['scanned'] = count($refunds);
        foreach ($refunds as $refund) {
            try {
                $one = $this->reverseRefund((int)$refund['order_id'], (int)$refund['refund_order_id'], $source);
                if (($one['status'] ?? '') === 'reversed') {
                    $out['reversed']++;
                    $out['items'] += (int)($one['item_count'] ?? 0);
                    $out['amount'] = round($out['amount'] + (float)($one['total_reversal'] ?? 0), 2);
                    if (count($out['samples']) < 10) $out['samples'][] = $one;
                } else {
                    $out['skipped']++;
                }
            } catch (\Throwable $e) {
                $out['failed']++;
                if (count($out['errors']) < 10) {
                    $out['errors'][] = $refund['order_id'] . '/' . $refund['refund_order_id'] . ': ' . $e->getMessage();
                }
            }
        }
        return $out;
    }

    /**
     * 单笔退款回冲（幂等；事务内订单行锁 + 唯一键）
     * @return array{status:string,order_id:int,refund_order_id:int,refund_ratio:float,item_count:int,
     *               total_reversal:float,before_profit:float,after_profit:float}
     */
    public function reverseRefund(int $orderId, int $refundOrderId, string $source = self::SRC_COMMAND): array
    {
        if (!$this->tableReady()) {
            throw new ValidateException('分润 v2 退款回冲未启用（开关=0 或冲正表未建），拒绝执行');
        }
        $v2On = $this->v2Enabled();
        $linesOn = $this->linesEnabled();
        if (!$v2On && !$linesOn) {
            throw new ValidateException('分润 v2 退款回冲未启用（开关=0 或冲正表未建），拒绝执行');
        }
        if ($orderId <= 0 || $refundOrderId <= 0) throw new ValidateException('订单/退款单 ID 必填');
        $now = date('Y-m-d H:i:s');

        return Db::transaction(function () use ($orderId, $refundOrderId, $source, $now, $v2On) {
            Db::name(self::ORDER_TABLE)->where('order_id', $orderId)->lock(true)->find();
            $refund = Db::name(self::REFUND_TABLE)->where('refund_order_id', $refundOrderId)->find();
            if (!$refund || (int)$refund['order_id'] !== $orderId) {
                throw new ValidateException('退款单不存在或与订单不匹配：' . $refundOrderId);
            }
            if ((int)$refund['status'] !== 3 || (int)$refund['is_del'] !== 0) {
                return $this->result('skipped', $orderId, $refundOrderId, ['reason' => 'refund_not_success']);
            }
            if (!in_array((int)$refund['refund_type'], [1, 2], true)) {
                return $this->result('skipped', $orderId, $refundOrderId, ['reason' => 'refund_type_not_in_scope']);
            }
            $snap = Db::name(self::PROFIT_TABLE)->where('biz_key', 'o:' . $orderId)->lock(true)->find();
            if (!$snap) {
                return $this->result('skipped', $orderId, $refundOrderId, ['reason' => 'no_v2_snapshot']);
            }
            $isLines = $this->isLinesSnapshot($snap);
            if (!$isLines && (string)$snap['calc_version'] !== MeishidaProfitV2CalcRepository::CALC_VERSION) {
                return $this->result('skipped', $orderId, $refundOrderId, ['reason' => 'no_v2_snapshot']);
            }
            if (!$isLines && !$v2On) {
                throw new ValidateException('分润 v2 退款回冲未启用（开关=0 或冲正表未建），拒绝执行');
            }
            $profitId = (int)$snap['id'];
            // 幂等：同一退款只冲一次（唯一键兜底）
            $exists = Db::name(self::TABLE)->where('order_id', $orderId)
                ->where('refund_order_id', $refundOrderId)->find();
            if ($exists) {
                return $this->result('skipped', $orderId, $refundOrderId, [
                    'reason' => 'duplicate', 'reversal_id' => (int)$exists['id'],
                    'refund_ratio' => (float)$exists['refund_ratio'],
                ]);
            }

            // ① 累计退款（商品部分 = refund_price − refund_postage，与提成链路同口径）
            $settleAmount = $this->snapshotSettleAmount($snap, $orderId);
            if ($settleAmount <= 0) {
                throw new ValidateException('快照结算金额缺失/为 0，无法按比例回冲：' . $orderId);
            }
            $refunds = Db::name(self::REFUND_TABLE)->where('order_id', $orderId)
                ->where('refund_type', 'in', [1, 2])->where('status', 3)->where('is_del', 0)
                ->field('refund_price,refund_postage')->select()->toArray();
            $cumRefund = 0.0;
            foreach ($refunds as $r) {
                $cumRefund += max(0, round((float)$r['refund_price'] - (float)$r['refund_postage'], 2));
            }
            $ratio = min(1.0, round($cumRefund / $settleAmount, 6));
            if ($ratio <= 0.000001) {
                return $this->result('skipped', $orderId, $refundOrderId, ['reason' => 'refund_ratio_zero']);
            }

            // ①-b 两线新快照（profit_line 非空 / distribute_json.items）：按 items 逐行等比例回冲，不走 v2 规则副本重放
            if ($isLines) {
                return $this->reverseLinesSnapshot(
                    $snap, $refund, $ratio, $cumRefund, $orderId, $refundOrderId, $source, $now, $profitId
                );
            }

            // ② 重算目标毛利池（整数分）：G' = round(G × (1−退款比例))；全额退=0
            $originalCents = (int)round((float)$snap['profit_amount'] * 100);
            $targetCents = $ratio >= 0.999999 ? 0 : (int)round($originalCents * (1 - $ratio));
            $target = $this->recalcFromSnapshot($snap, $targetCents);

            // ③ 当前净额（原始行 + 已追加冲正行）→ 逐主体差额
            /** @var ProfitSnapshotRepository $snapRepo */
            $snapRepo = app()->make(ProfitSnapshotRepository::class);
            $netItems = $snapRepo->netItems($profitId);
            $netKeyed = [];
            $origIdByKey = [];
            foreach ($netItems as $it) {
                $key = $this->itemKey($it);
                // 同一主体可能有多笔冲正行：净额必须累加（不能覆盖成最后一行）
                $netKeyed[$key] = ($netKeyed[$key] ?? 0) + (int)round((float)$it['amount'] * 100);
                if ((int)$it['status'] === ProfitSnapshotRepository::ITEM_VALID) {
                    $origIdByKey[$key] = (int)$it['item_id'];
                }
            }
            $targetKeyed = [];
            foreach ((array)$target['items'] as $it) {
                $targetKeyed[$this->itemKey($it)] = (int)round((float)$it['amount'] * 100);
            }
            $deltas = [];
            foreach ($targetKeyed as $key => $targetCentsOne) {
                $cur = $netKeyed[$key] ?? 0;
                $delta = $targetCentsOne - $cur;
                if ($delta === 0) continue;
                $deltas[$key] = $delta;
            }
            foreach ($netKeyed as $key => $cur) {
                if (isset($targetKeyed[$key])) continue;
                $deltas[$key] = -$cur;   // 目标中不存在的行 → 全额冲掉
            }
            $bizKey = 'r:' . $orderId . ':' . $refundOrderId;
            $totalReversalCents = 0;
            $rows = [];
            foreach ($deltas as $key => $deltaCents) {
                $totalReversalCents += $deltaCents;
                $targetItem = $this->findTargetItem($target['items'], $key);
                $netItem = $this->findNetItem($netItems, $key);
                $base = $targetItem ?: $netItem;
                $rows[] = [
                    'segment' => (string)($base['segment'] ?? ''),
                    'subject_type' => (string)($base['subject_type'] ?? ''),
                    'subject_id' => (string)($base['subject_id'] ?? ''),
                    'role_key' => (string)($base['role_key'] ?? ''),
                    'role_name' => (string)($base['role_name'] ?? ''),
                    'calc_type' => (string)($base['calc_type'] ?? 'reversal'),
                    'value_base' => (string)($base['value_base'] ?? ''),
                    'ratio' => (float)($base['ratio'] ?? 0),
                    'tier_id' => 0,
                    'base_amount' => (float)($base['base_amount'] ?? 0),
                    'amount' => round($deltaCents / 100, 2),
                    'rule_id' => (int)($base['rule_id'] ?? 0),
                    'rule_scope' => (string)($base['rule_scope'] ?? ''),
                    'rule_source' => 'reversal',
                    'is_capped' => (int)($base['is_capped'] ?? 0),
                    'reversal_of' => (int)($origIdByKey[$key] ?? 0),
                ];
            }
            $itemCount = 0;
            if ($rows) {
                $itemCount = $snapRepo->appendReversalItems($profitId, $orderId, (int)$snap['mer_id'], $rows, $bizKey);
            }

            // ④ 冲正记录（幂等唯一键）
            $currentNetCents = array_sum($netKeyed);
            $reversalId = (int)Db::name(self::TABLE)->insertGetId([
                'profit_id' => $profitId,
                'order_id' => $orderId,
                'mer_id' => (int)$snap['mer_id'],
                'refund_order_id' => $refundOrderId,
                'refund_type' => (int)$refund['refund_type'],
                'refund_goods_amount' => round(max(0, (float)$refund['refund_price'] - (float)$refund['refund_postage']), 2),
                'cumulative_refund_amount' => round($cumRefund, 2),
                'refund_ratio' => $ratio,
                'before_profit' => round($originalCents / 100, 2),
                'current_net_profit' => round($currentNetCents / 100, 2),
                'after_profit' => round($targetCents / 100, 2),
                'items_json' => json_encode($rows, JSON_UNESCAPED_UNICODE),
                'item_count' => $itemCount,
                'total_reversal' => round($totalReversalCents / 100, 2),
                'rule_set_id' => (int)$snap['rule_set_id'],
                'rule_set_version' => (int)$snap['rule_set_version'],
                'snapshot_hash' => (string)$snap['snapshot_hash'],
                'status' => 1,
                'source' => mb_substr($source, 0, 16),
                'create_time' => $now,
            ]);

            // ⑤ 已入账角色收益冲正（仅已入账的渠道主体；平台/商户/业务员不在角色收益账户）
            $roleAdj = $this->syncRoleIncome($orderId, $profitId, $rows, $bizKey, $snap, $ratio);

            // ⑥ 业务员提成台账按快照净额同步（T6 双算修复配套）
            $staffAdj = ['status' => 'skipped'];
            try {
                $netStaff = 0.0;
                foreach ($netItems as $it) {
                    if ((string)$it['role_key'] === 'merchant_staff') $netStaff = round((float)$it['amount'] + 0, 2);
                }
                foreach ($rows as $row) {
                    if ((string)$row['role_key'] === 'merchant_staff') $netStaff = round($netStaff + (float)$row['amount'], 2);
                }
                if ($netStaff < 0) $netStaff = 0.0;
                $staffAdj = app()->make(StaffCommissionRepository::class)
                    ->applyV2RefundSnapshot($orderId, $netStaff, $ratio, $refundOrderId);
            } catch (\Throwable $e) {
                $staffAdj = ['status' => 'error', 'message' => $e->getMessage()];
            }

            return $this->result('reversed', $orderId, $refundOrderId, [
                'reversal_id' => $reversalId,
                'profit_id' => $profitId,
                'refund_type' => (int)$refund['refund_type'],
                'refund_ratio' => $ratio,
                'item_count' => $itemCount,
                'total_reversal' => round($totalReversalCents / 100, 2),
                'before_profit' => round($originalCents / 100, 2),
                'current_net_profit' => round($currentNetCents / 100, 2),
                'after_profit' => round($targetCents / 100, 2),
                'biz_key' => $bizKey,
                'role_income_adjust' => $roleAdj,
                'staff_commission_sync' => $staffAdj,
            ]);
        });
    }

    // ==================================================================
    // 查询
    // ==================================================================

    public function lst(array $where = [], int $page = 1, int $limit = 20): array
    {
        $query = Db::name(self::TABLE);
        foreach (['order_id', 'refund_order_id', 'profit_id', 'mer_id', 'status'] as $f) {
            if (!empty($where[$f])) $query->where($f, (int)$where[$f]);
        }
        $count = (int)(clone $query)->count();
        $list = $query->order('id desc')->page(max(1, $page), min(100, max(1, $limit)))->select()->toArray();
        return ['count' => $count, 'list' => $list];
    }

    public function detail(int $orderId): array
    {
        $snap = app()->make(ProfitSnapshotRepository::class)->findByOrder($orderId);
        if (!$snap) throw new ValidateException('该订单尚无分润快照：' . $orderId);
        if ($this->isLinesSnapshot($snap)) {
            $items = $this->linesNetItems($snap);
        } else {
            $items = app()->make(ProfitSnapshotRepository::class)->netItems((int)$snap['id']);
        }
        $reversals = Db::name(self::TABLE)->where('order_id', $orderId)->order('id asc')->select()->toArray();
        $netCents = 0;
        foreach ($items as $it) $netCents += (int)round((float)$it['amount'] * 100);
        return [
            'order_id' => $orderId,
            'profit' => $snap,
            'net_items' => $items,
            'reversals' => $reversals,
            'net_amount' => round($netCents / 100, 2),
            'original_amount' => round((float)$snap['profit_amount'], 2),
            'closed' => true,
        ];
    }

    // ==================================================================
    // 内部
    // ==================================================================

    private function result(string $status, int $orderId, int $refundOrderId, array $extra = []): array
    {
        return array_merge([
            'status' => $status, 'order_id' => $orderId, 'refund_order_id' => $refundOrderId,
            'refund_ratio' => 0.0, 'item_count' => 0, 'total_reversal' => 0.0,
            'before_profit' => 0.0, 'after_profit' => 0.0,
        ], $extra);
    }

    /** 快照原始结算金额（优先 rule_snapshot_json.settle_amount；旧快照回退订单实付-运费） */
    private function snapshotSettleAmount(array $snap, int $orderId): float
    {
        $ruleset = json_decode((string)$snap['rule_snapshot_json'], true);
        if (is_array($ruleset) && isset($ruleset['settle_amount']) && (float)$ruleset['settle_amount'] > 0) {
            return round((float)$ruleset['settle_amount'], 2);
        }
        $order = Db::name(self::ORDER_TABLE)->where('order_id', $orderId)
            ->field('pay_price,pay_postage')->find() ?: [];
        return max(0, round((float)($order['pay_price'] ?? 0) - (float)($order['pay_postage'] ?? 0), 2));
    }

    /** 用快照规则副本按目标毛利池回放重算（不读当前规则表） */
    private function recalcFromSnapshot(array $snap, int $targetCents): array
    {
        $ruleset = json_decode((string)$snap['rule_snapshot_json'], true);
        if (!is_array($ruleset) || !isset($ruleset['profit_cents'])) {
            throw new ValidateException('快照规则副本缺失或非法，无法重算回冲：' . (int)$snap['order_id']);
        }
        $ruleset['profit_cents'] = $targetCents;
        $engine = app()->make(MeishidaProfitV2CalcRepository::class);
        return $engine->calculateFromSnapshot($ruleset);
    }

    /**
     * 两线新快照判定：calc_version='lines'，或 distribute_json 为 {calc_version:lines, items:[...]} 结构
     * 且不是 v2 规则副本（rule_snapshot_json 无 profit_cents）。旧快照（无 profit_line/items）返回 false。
     */
    private function isLinesSnapshot(array $snap): bool
    {
        $calc = (string)($snap['calc_version'] ?? '');
        if ($calc === 'lines') {
            return true;
        }
        if ($calc === MeishidaProfitV2CalcRepository::CALC_VERSION) {
            return false;
        }
        $dist = json_decode((string)($snap['distribute_json'] ?? ''), true);
        if (!is_array($dist) || array_is_list($dist)) {
            return false;
        }
        if (!array_key_exists('items', $dist) || !is_array($dist['items'])) {
            return false;
        }
        $ruleset = json_decode((string)($snap['rule_snapshot_json'] ?? ''), true);
        if (is_array($ruleset) && isset($ruleset['profit_cents'])) {
            return false; // v2 规则副本结构
        }
        return (string)($dist['calc_version'] ?? '') === 'lines' || (string)($dist['profit_line'] ?? '') !== '';
    }

    /**
     * 两线快照原始分段（platform / items / merchant）→ key => ['row'=>..,'cents'=>int]
     * 个人收益行：segment=channel + uid（role_key+uid 定位）；联盟单商户行：segment=merchant + mer_id。
     */
    private function linesLegs(array $dist, int $merId): array
    {
        $legs = [];
        $platKey = 'platform|platform|0|platform';
        $legs[$platKey] = [
            'row' => [
                'segment' => 'platform', 'subject_type' => 'platform', 'subject_id' => '0',
                'role_key' => 'platform', 'role_name' => '平台', 'mer_id' => 0, 'uid' => 0,
            ],
            'cents' => (int)($dist['platform']['cents'] ?? 0),
        ];
        $dealCovered = false;
        foreach ((array)($dist['items'] ?? []) as $it) {
            if (!is_array($it)) continue;
            $roleKey = (string)($it['role_key'] ?? '');
            if ($roleKey === '') continue;
            $cents = isset($it['cents'])
                ? (int)$it['cents']
                : (int)round((float)($it['amount'] ?? 0) * 100);
            $uid = (int)($it['uid'] ?? 0);
            $itMerId = (int)($it['mer_id'] ?? 0);
            $name = (string)($it['name'] ?? '');
            if ($uid > 0 && $roleKey !== 'platform' && $roleKey !== 'merchant') {
                $row = [
                    'segment' => 'channel', 'subject_type' => 'user', 'subject_id' => (string)$uid,
                    'role_key' => $roleKey, 'role_name' => $name !== '' ? $name : $roleKey,
                    'mer_id' => 0, 'uid' => $uid,
                ];
            } else {
                $row = [
                    'segment' => 'merchant', 'subject_type' => 'merchant',
                    'subject_id' => $itMerId > 0 ? (string)$itMerId : '0',
                    'role_key' => $roleKey, 'role_name' => $name !== '' ? $name : $roleKey,
                    'mer_id' => $itMerId, 'uid' => 0,
                ];
                // 联盟单：deal_merchant 行已代表成交商户段（distribute.merchant 是同一段金额，不重复计入）
                if ($roleKey === 'deal_merchant' && $itMerId === $merId) {
                    $dealCovered = true;
                }
            }
            $key = $this->itemKey($row);
            if (isset($legs[$key])) {
                $legs[$key]['cents'] += $cents;
            } else {
                $legs[$key] = ['row' => $row, 'cents' => $cents];
            }
        }
        if (!$dealCovered) {
            $mKey = 'merchant|merchant|' . $merId . '|merchant';
            $mCents = isset($dist['merchant']['cents'])
                ? (int)$dist['merchant']['cents']
                : (int)round((float)($dist['merchant']['amount'] ?? 0) * 100);
            if (isset($legs[$mKey])) {
                $legs[$mKey]['cents'] += $mCents;
            } else {
                $legs[$mKey] = [
                    'row' => [
                        'segment' => 'merchant', 'subject_type' => 'merchant', 'subject_id' => (string)$merId,
                        'role_key' => 'merchant', 'role_name' => '商户', 'mer_id' => $merId, 'uid' => 0,
                    ],
                    'cents' => $mCents,
                ];
            }
        }
        return $legs;
    }

    /**
     * 两线新快照退款回冲（在 reverseRefund 事务内调用）：
     * 按 distribute_json.items 逐行等比例回冲（role_key+uid 定位收益人；平台段吃舍入差）；
     * 冲正明细写 eb_meishida_profit_reversal.items_json（原快照不可变）；累计全额时原快照 status 置 3。
     */
    private function reverseLinesSnapshot(
        array $snap,
        array $refund,
        float $ratio,
        float $cumRefund,
        int $orderId,
        int $refundOrderId,
        string $source,
        string $now,
        int $profitId
    ): array {
        $dist = json_decode((string)($snap['distribute_json'] ?? ''), true);
        if (!is_array($dist)) {
            throw new ValidateException('两线快照 distribute_json 非法，无法回冲：' . $orderId);
        }
        $originalCents = (int)round((float)$snap['profit_amount'] * 100);
        if ($originalCents <= 0) {
            return $this->result('skipped', $orderId, $refundOrderId, ['reason' => 'non_positive_profit']);
        }
        $merId = (int)($snap['mer_id'] ?? 0);
        $legs = $this->linesLegs($dist, $merId);
        $legsSum = 0;
        foreach ($legs as $leg) {
            $legsSum += (int)$leg['cents'];
        }
        if ($legsSum !== $originalCents) {
            throw new ValidateException('两线快照分段合计与 profit_amount 不一致（' . $legsSum . ' vs ' . $originalCents . '）：' . $orderId);
        }

        // 目标净额：总额 = round(原基数 × (1−比例))；非平台段 floor，平台段 = 总额 − 其余段（吃舍入差）
        $targetTotalCents = $ratio >= 0.999999 ? 0 : (int)round($originalCents * (1 - $ratio));
        $targets = [];
        $others = 0;
        $platKey = 'platform|platform|0|platform';
        foreach ($legs as $key => $leg) {
            if ($key === $platKey) continue;
            $t = (int)floor($leg['cents'] * (1 - $ratio) + 1e-9);
            if ($t < 0) $t = 0;
            if ($t > $leg['cents']) $t = $leg['cents'];
            $targets[$key] = $t;
            $others += $t;
        }
        $platTarget = $targetTotalCents - $others;
        if ($platTarget < 0) $platTarget = 0;
        $targets[$platKey] = $platTarget;

        // 当前净额 = 原始分段 + 历史冲正（items_json）累计
        $prevDelta = [];
        $prevRows = Db::name(self::TABLE)->where('profit_id', $profitId)->where('order_id', $orderId)
            ->order('id asc')->select()->toArray();
        foreach ($prevRows as $pr) {
            $its = json_decode((string)($pr['items_json'] ?? ''), true);
            if (!is_array($its)) continue;
            foreach ($its as $it) {
                if (!is_array($it)) continue;
                $k = $this->itemKey($it);
                $prevDelta[$k] = ($prevDelta[$k] ?? 0) + (int)round((float)($it['amount'] ?? 0) * 100);
            }
        }

        $rows = [];
        $totalReversalCents = 0;
        $curNetCents = 0;
        foreach ($legs as $key => $leg) {
            $curNet = (int)$leg['cents'] + (int)($prevDelta[$key] ?? 0);
            $curNetCents += $curNet;
            $target = (int)($targets[$key] ?? 0);
            $delta = $target - $curNet;
            if ($delta === 0) continue;
            $totalReversalCents += $delta;
            $r = $leg['row'];
            $row = [
                'segment' => $r['segment'],
                'subject_type' => $r['subject_type'],
                'subject_id' => $r['subject_id'],
                'role_key' => $r['role_key'],
                'role_name' => $r['role_name'],
                'calc_type' => 'lines_reversal',
                'value_base' => 'profit_amount',
                'ratio' => round($ratio * 100, 4),
                'tier_id' => 0,
                'base_amount' => round((int)$leg['cents'] / 100, 2),
                'amount' => round($delta / 100, 2),
                'rule_id' => 0,
                'rule_scope' => '',
                'rule_source' => 'reversal',
                'is_capped' => 0,
                'reversal_of' => 0,
            ];
            if ($r['segment'] === 'channel' && (int)$r['uid'] > 0) {
                $row['uid'] = (int)$r['uid'];
            }
            if ((int)$r['mer_id'] > 0) {
                $row['mer_id'] = (int)$r['mer_id'];
            }
            $rows[] = $row;
        }

        $bizKey = 'r:' . $orderId . ':' . $refundOrderId;
        $reversalId = (int)Db::name(self::TABLE)->insertGetId([
            'profit_id' => $profitId,
            'order_id' => $orderId,
            'mer_id' => $merId,
            'refund_order_id' => $refundOrderId,
            'refund_type' => (int)($refund['refund_type'] ?? 1),
            'refund_goods_amount' => round(max(0, (float)($refund['refund_price'] ?? 0) - (float)($refund['refund_postage'] ?? 0)), 2),
            'cumulative_refund_amount' => round($cumRefund, 2),
            'refund_ratio' => $ratio,
            'before_profit' => round($originalCents / 100, 2),
            'current_net_profit' => round($curNetCents / 100, 2),
            'after_profit' => round($targetTotalCents / 100, 2),
            'items_json' => json_encode($rows, JSON_UNESCAPED_UNICODE),
            'item_count' => count($rows),
            'total_reversal' => round($totalReversalCents / 100, 2),
            'rule_set_id' => (int)($snap['rule_set_id'] ?? 0),
            'rule_set_version' => (int)($snap['rule_set_version'] ?? 0),
            'snapshot_hash' => (string)($snap['snapshot_hash'] ?? ''),
            'status' => 1,
            'source' => mb_substr($source, 0, 16),
            'create_time' => $now,
        ]);

        // 已入账角色收益冲正（仅个人收益行 role_key+uid 定位；未入账则跳过，入账时按净额发放）
        $roleAdj = $this->syncRoleIncome($orderId, $profitId, $rows, $bizKey, $snap, $ratio);

        // 累计全额冲销（净额归零）：原快照置「已冲正」（不改写任何金额；与旧整单冲正 status=3 同口径）
        if ($targetTotalCents === 0) {
            Db::name(self::PROFIT_TABLE)->where('id', $profitId)->whereIn('status', [1, 2])
                ->update(['status' => 3, 'update_time' => $now]);
        }

        return $this->result('reversed', $orderId, $refundOrderId, [
            'reversal_id' => $reversalId,
            'profit_id' => $profitId,
            'refund_type' => (int)($refund['refund_type'] ?? 1),
            'refund_ratio' => $ratio,
            'item_count' => count($rows),
            'total_reversal' => round($totalReversalCents / 100, 2),
            'before_profit' => round($originalCents / 100, 2),
            'current_net_profit' => round($curNetCents / 100, 2),
            'after_profit' => round($targetTotalCents / 100, 2),
            'biz_key' => $bizKey,
            'snapshot_kind' => 'lines',
            'role_income_adjust' => $roleAdj,
            'staff_commission_sync' => ['status' => 'skipped'],
        ]);
    }

    /** 两线快照净额明细（原始分段 + 全部冲正行；供 detail() 只读展示） */
    private function linesNetItems(array $snap): array
    {
        $dist = json_decode((string)($snap['distribute_json'] ?? ''), true);
        if (!is_array($dist)) {
            return [];
        }
        $out = [];
        $legs = $this->linesLegs($dist, (int)($snap['mer_id'] ?? 0));
        foreach ($legs as $leg) {
            $r = $leg['row'];
            $out[] = [
                'segment' => $r['segment'],
                'subject_type' => $r['subject_type'],
                'subject_id' => $r['subject_id'],
                'role_key' => $r['role_key'],
                'role_name' => $r['role_name'],
                'amount' => round((int)$leg['cents'] / 100, 2),
                'status' => 1,
            ];
        }
        $revs = Db::name(self::TABLE)->where('profit_id', (int)($snap['id'] ?? 0))->order('id asc')->select()->toArray();
        foreach ($revs as $rev) {
            $its = json_decode((string)($rev['items_json'] ?? ''), true);
            if (!is_array($its)) continue;
            foreach ($its as $it) {
                if (!is_array($it)) continue;
                $out[] = [
                    'segment' => (string)($it['segment'] ?? ''),
                    'subject_type' => (string)($it['subject_type'] ?? ''),
                    'subject_id' => (string)($it['subject_id'] ?? ''),
                    'role_key' => (string)($it['role_key'] ?? ''),
                    'role_name' => (string)($it['role_name'] ?? ''),
                    'amount' => round((float)($it['amount'] ?? 0), 2),
                    'status' => 3,
                ];
            }
        }
        return $out;
    }

    /** 已入账角色收益冲正：追加负项日志 + 扣回账户（幂等：biz_scope=rv:订单:退款） */
    private function syncRoleIncome(int $orderId, int $profitId, array $rows, string $bizKey, array $snap, float $ratio): array
    {
        $result = ['logs' => 0, 'amount' => 0.0, 'skipped' => 0];
        $scope = 'rv:' . $orderId . ':' . $this->refundIdFromBizKey($bizKey);
        $now = date('Y-m-d H:i:s');
        foreach ($rows as $row) {
            $roleKey = (string)($row['role_key'] ?? '');
            $segment = (string)($row['segment'] ?? '');
            if ($roleKey === '' || $roleKey === 'platform' || $roleKey === 'merchant' || $roleKey === 'merchant_staff') {
                continue;   // 平台内部账/商户留存/业务员提成（单独台账）不进角色收益账户
            }
            if ($segment !== 'channel') continue;
            $delta = round((float)($row['amount'] ?? 0), 2);
            if ($delta === 0.0) continue;
            // 仅当该单该角色已入账（批次已确认）才冲账户；未入账则入账时按净额发放
            // 两线快照：按 role_key + uid 定位收益人（旧行无 uid 时沿用 order_id + role_key）
            $logQuery = Db::name(self::ROLE_LOG)->where('order_id', $orderId)->where('role_key', $roleKey)
                ->where('source_type', 'profit')->where('status', 1);
            if ((int)($row['uid'] ?? 0) > 0) {
                $logQuery->where('uid', (int)$row['uid']);
            }
            $log = $logQuery->find();
            if (!$log) {
                $result['skipped']++;
                continue;
            }
            // 两线快照：按 role_key + uid 定位收益人（旧行无 uid 时沿用 order_id + role_key）
            // Task 5：同一 role_key 的多条两线分润行可指向不同 uid → 冲正幂等同样补 uid（biz_scope + role_key + uid）
            $logUid = (int)($log['uid'] ?? 0);
            $existsQuery = Db::name(self::ROLE_LOG)->where('biz_scope', $scope)
                ->where('role_key', $roleKey)->where('source_type', 'profit_reversal');
            if ($logUid > 0) {
                $existsQuery->where('uid', $logUid);
            }
            $exists = $existsQuery->find();
            if ($exists) {
                $result['skipped']++;
                continue;
            }
            Db::name(self::ROLE_LOG)->insert([
                'uid' => (int)$log['uid'],
                'role_key' => $roleKey,
                'role_name' => (string)$log['role_name'],
                'amount' => $delta,   // 负数=冲正
                'source_type' => 'profit_reversal',
                'source_id' => $profitId,
                'biz_scope' => $scope,
                'order_id' => $orderId,
                'batch_id' => 0,
                'batch_no' => '',
                'mer_id' => (int)$snap['mer_id'],
                'status' => 1,
                'remark' => '退款回冲冲正（累计退款比例 ' . round($ratio * 100, 2) . '%）',
                'create_time' => $now,
                'update_time' => $now,
            ]);
            $account = Db::name(self::ROLE_ACCOUNT)->where('uid', (int)$log['uid'])
                ->where('role_key', $roleKey)->find();
            if ($account) {
                Db::name(self::ROLE_ACCOUNT)->where('id', (int)$account['id'])
                    ->inc('income_amount', $delta)->update(['update_time' => $now]);
            }
            $result['logs']++;
            $result['amount'] = round($result['amount'] + $delta, 2);
        }
        return $result;
    }

    /**
     * P1 F1：锁毛利 G 变化后的「已入账收益 / 已生成提成」差额对账（多退少补）
     * 背景：T6 锁毛利会重算快照（明细整行替换，Σ明细=新 G），但已通过批次日结入账的渠道收益、
     *       已生成的业务员提成仍停留在"预快照"金额 → 锁后多发/少发。本方法在同一事务内对齐：
     *   ① 渠道角色：已入账（role_income_log source_type=profit）→ 按主体差额追加 profit_reversal 日志并调整账户（可转负）；
     *      未入账 → 不写日志（入账时按快照新净额发放）；
     *   ② 业务员提成：按快照 merchant_staff 新净额同步（待审改金额；可提/已提 → 钱包扣回/补发）；
     *   ③ 快照本身不改（由 lockCost 负责）；不写 eb_meishida_profit_reversal 记录（避免与 T7 退款冲正链/T10 对账口径冲突）。
     * 幂等：biz_scope='lk:订单:costVersion' 唯一 + 提成 remark 标记 锁毛利#v{version} + lockCost 对已锁订单 skip。
     * 必须由 lockCost 的同一事务调用；抛异常=整笔锁毛利回滚。
     * @return array{g_before:float,g_after:float,g_delta:float,deltas:array,role_income:array,staff_commission:array,applied:bool}
     */
    public function applyLockCostDelta(int $orderId, int $profitId, array $oldItems, array $newItems, int $costVersion, array $snap, float $oldG, float $newG): array
    {
        $out = ['g_before' => round($oldG, 2), 'g_after' => round($newG, 2), 'g_delta' => round($newG - $oldG, 2),
            'deltas' => [], 'role_income' => ['logs' => 0, 'amount' => 0.0, 'skipped' => 0],
            'staff_commission' => ['status' => 'skipped'], 'applied' => false];
        $oldMap = $this->lockItemMap($oldItems);
        $newMap = $this->lockItemMap($newItems);
        $keys = array_values(array_unique(array_merge(array_keys($oldMap), array_keys($newMap))));
        sort($keys);
        $rows = [];
        foreach ($keys as $key) {
            $o = $oldMap[$key] ?? null;
            $n = $newMap[$key] ?? null;
            $base = $n ?: $o;
            $oldAmt = round((float)($o['amount'] ?? 0), 2);
            $newAmt = round((float)($n['amount'] ?? 0), 2);
            $delta = round($newAmt - $oldAmt, 2);
            if (abs($delta) < 0.005) continue;
            $rows[] = [
                'segment' => (string)($base['segment'] ?? ''), 'subject_type' => (string)($base['subject_type'] ?? ''),
                'subject_id' => (string)($base['subject_id'] ?? ''), 'role_key' => (string)($base['role_key'] ?? ''),
                'role_name' => (string)($base['role_name'] ?? ($base['role_key'] ?? '')),
                'old_amount' => $oldAmt, 'new_amount' => $newAmt, 'delta' => $delta,
            ];
        }
        $out['deltas'] = $rows;
        $scope = 'lk:' . $orderId . ':' . $costVersion;
        // ① 渠道角色已入账收益（负=冲回，正=补发；账户可转负）
        foreach ($rows as $row) {
            $roleKey = (string)$row['role_key'];
            if ($roleKey === '' || $roleKey === 'platform' || $roleKey === 'merchant' || $roleKey === 'merchant_staff') continue;
            if ((string)$row['segment'] !== 'channel') continue;
            $res = $this->syncLockRoleIncome($orderId, $profitId, $row, $scope, $snap, $oldG, $newG);
            $out['role_income']['logs'] += $res['logs'];
            $out['role_income']['skipped'] += $res['skipped'];
            $out['role_income']['amount'] = round($out['role_income']['amount'] + $res['amount'], 2);
        }
        // ② 业务员提成（待审改金额；可提/已提 → 钱包扣回/补发；幂等按版本标记）
        $oldStaff = $this->lockRoleAmount($oldMap, 'merchant_staff');
        $newStaff = $this->lockRoleAmount($newMap, 'merchant_staff');
        $out['old_staff'] = $oldStaff;
        $out['new_staff'] = $newStaff;
        $out['staff_commission'] = app()->make(StaffCommissionRepository::class)
            ->applyV2LockSnapshot($orderId, $newStaff, $costVersion, $oldG, $newG);
        $out['applied'] = !empty($rows) || abs($newStaff - $oldStaff) >= 0.005
            || $out['role_income']['logs'] > 0 || (($out['staff_commission']['status'] ?? '') === 'synced');
        return $out;
    }

    /** 锁毛利差额对账：明细行按（段|主体类型|主体ID|角色）建索引 */
    private function lockItemMap(array $items): array
    {
        $map = [];
        foreach ($items as $it) {
            $key = implode('|', [(string)($it['segment'] ?? ''), (string)($it['subject_type'] ?? ''),
                (string)($it['subject_id'] ?? ''), (string)($it['role_key'] ?? '')]);
            $map[$key] = $it;
        }
        return $map;
    }

    /** 锁毛利差额对账：按角色汇总明细金额 */
    private function lockRoleAmount(array $map, string $roleKey): float
    {
        $sum = 0.0;
        foreach ($map as $it) {
            if ((string)($it['role_key'] ?? '') === $roleKey) $sum += (float)($it['amount'] ?? 0);
        }
        return round($sum, 2);
    }

    /**
     * P1 F1：锁毛利差额对已入账渠道收益的同步（追加负/正项日志 + 调整账户；幂等 biz_scope=lk:订单:版本）
     * 未入账（无 profit 日志）→ 跳过（入账时按快照新净额发放，不产生历史差额）。
     */
    private function syncLockRoleIncome(int $orderId, int $profitId, array $row, string $scope, array $snap, float $oldG, float $newG): array
    {
        $result = ['logs' => 0, 'amount' => 0.0, 'skipped' => 0];
        $roleKey = (string)($row['role_key'] ?? '');
        $delta = round((float)($row['delta'] ?? 0), 2);
        if ($roleKey === '' || abs($delta) < 0.005) {
            $result['skipped']++;
            return $result;
        }
        $log = Db::name(self::ROLE_LOG)->where('order_id', $orderId)->where('role_key', $roleKey)
            ->where('source_type', 'profit')->where('status', 1)->find();
        if (!$log) {
            $result['skipped']++;
            return $result;
        }
        $exists = Db::name(self::ROLE_LOG)->where('biz_scope', $scope)->where('role_key', $roleKey)
            ->where('source_type', 'profit_reversal')->find();
        if ($exists) {
            $result['skipped']++;
            return $result;
        }
        $now = date('Y-m-d H:i:s');
        Db::name(self::ROLE_LOG)->insert([
            'uid' => (int)$log['uid'],
            'role_key' => $roleKey,
            'role_name' => (string)$log['role_name'],
            'amount' => $delta,   // 负=锁毛利 G 下降冲回；正=G 上升补发
            'source_type' => 'profit_reversal',
            'source_id' => $profitId,
            'biz_scope' => $scope,
            'order_id' => $orderId,
            'batch_id' => 0,
            'batch_no' => '',
            'mer_id' => (int)($snap['mer_id'] ?? 0),
            'status' => 1,
            'remark' => '锁毛利差额' . ($delta < 0 ? '冲回' : '补发') . '（G ' . round($oldG, 2) . '→' . round($newG, 2) . '）',
            'create_time' => $now,
            'update_time' => $now,
        ]);
        $account = Db::name(self::ROLE_ACCOUNT)->where('uid', (int)$log['uid'])
            ->where('role_key', $roleKey)->find();
        if ($account) {
            Db::name(self::ROLE_ACCOUNT)->where('id', (int)$account['id'])
                ->inc('income_amount', $delta)->update(['update_time' => $now]);
        }
        $result['logs']++;
        $result['amount'] = $delta;
        return $result;
    }

    private function refundIdFromBizKey(string $bizKey): string
    {
        $parts = explode(':', $bizKey);
        return (string)($parts[2] ?? '0');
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

    private function findTargetItem(array $items, string $key): ?array
    {
        foreach ($items as $it) {
            if ($this->itemKey($it) === $key) return $it;
        }
        return null;
    }

    private function findNetItem(array $items, string $key): ?array
    {
        foreach ($items as $it) {
            if ($this->itemKey($it) === $key) return $it;
        }
        return null;
    }
}
