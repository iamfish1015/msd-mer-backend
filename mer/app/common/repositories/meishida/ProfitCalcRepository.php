<?php
// +----------------------------------------------------------------------
// | 每食达 阶段2 分润：订单利润计算与快照（候选C 已拍板）
// | 利润 = 结算价 − 成本价 − 成本模块；剩余按角色比例分配，未分配归商户
// | 幂等：biz_key = o:订单ID；退款冲正 status=3
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Db;
use app\common\services\meishida\TestDataIsolationService;
use think\facade\Log;

class ProfitCalcRepository
{
    const TABLE = 'meishida_order_profit';
    const COST_TABLE = 'meishida_cost_module';

    const STATUS_PENDING = 1;
    const STATUS_SETTLED = 2;
    const STATUS_REVERSED = 3;

    /** T1 扩列后 order_profit 才有 calc_version 列（生产未执行 → null 缓存，保持旧 SQL 不变） */
    private static $v2Column = null;

    /** 批量结算（扫描已支付订单，生成/更新快照，幂等） */
    public function settle(int $limit = 200, int $merId = 0, bool $dryRun = false): array
    {
        $query = Db::name('store_order')->where('paid', 1)->where('is_del', 0)
            ->where('status', '>=', 0);
        if ($merId > 0) $query->where('mer_id', $merId);
        $orders = $query->order('order_id asc')->limit($limit)->select()->toArray();

        $result = ['scanned' => count($orders), 'created' => 0, 'skipped' => 0, 'errors' => 0, 'dry_run' => $dryRun, 'samples' => []];
        foreach ($orders as $order) {
            try {
                $exists = Db::name(self::TABLE)->where('biz_key', 'o:' . (int)$order['order_id'])->find();
                if ($exists) { $result['skipped']++; continue; }
                $calc = $this->buildSnapshot($order);
                if ($dryRun) {
                    if (count($result['samples']) < 5) $result['samples'][] = $calc;
                    $result['created']++;
                    continue;
                }
                $this->insertSnapshot($order, $calc);
                $result['created']++;
            } catch (\Throwable $e) {
                $result['errors']++;
                if (!isset($result['first_error'])) $result['first_error'] = $order['order_id'] . ': ' . $e->getMessage();
            }
        }
        return $result;
    }

    /** 快照行（不写库）：算完去掉逐行明细，供批量/单订单复用 */
    private function buildSnapshot(array $order): array
    {
        $calc = $this->calcOrder($order);
        unset($calc['lines']);
        return $calc;
    }

    /** 快照落库（幂等键 biz_key=o:订单ID）；告警表异常不阻断快照 */
    private function insertSnapshot(array $order, array $calc): void
    {
        Db::transaction(function () use ($order, $calc) {
            $payload = $calc + [
                'order_id' => (int)$order['order_id'],
                'biz_key' => 'o:' . (int)$order['order_id'],
                'status' => self::STATUS_PENDING,
                'create_time' => date('Y-m-d H:i:s'),
                'update_time' => date('Y-m-d H:i:s'),
            ];
            // 2026-12-12 商户销售员提成（设计 v2.0 §2.5 ⑤）：
            // 支付时刻锁定「客户当前归属的商户销售员」写进快照，确认收货时按快照算提成，
            // 保护期外改绑不影响在途订单。列未迁移时 staffUidForSnapshot 返回 -1 → 跳过不写。
            try {
                $staffUid = app()->make(StaffCommissionRepository::class)
                    ->staffUidForSnapshot((int)$order['mer_id'], (int)$order['uid']);
                if ($staffUid >= 0) $payload['staff_uid'] = $staffUid;
            } catch (\Throwable $e) {
                // 提成归属旁路异常不阻断分润快照主流程
            }
            Db::name(self::TABLE)->insert($payload);
        });
        try {
            $this->writeAlerts($calc, (int)$order['order_id']);
        } catch (\Throwable $e) {
            // 旁路告警表缺失/异常不影响快照落库
        }
    }

    /**
     * 单订单落快照（支付成功事件 / 人工补跑；幂等 biz_key=o:订单ID）
     * @return array{order_id:int,status:string,calc?:array}
     */
    public function settleOne(int $orderId, bool $dryRun = false): array
    {
        $order = Db::name('store_order')->where('order_id', $orderId)->find();
        if (!$order) throw new ValidateException('订单不存在：' . $orderId);
        if ((int)$order['paid'] !== 1 || (int)$order['is_del'] !== 0) {
            throw new ValidateException('订单未支付或已删除：' . $orderId);
        }
        if (Db::name(self::TABLE)->where('biz_key', 'o:' . $orderId)->find()) {
            return ['order_id' => $orderId, 'status' => 'skipped'];
        }
        $calc = $this->buildSnapshot($order);
        if ($dryRun) return ['order_id' => $orderId, 'status' => 'dry_run', 'calc' => $calc];
        $this->insertSnapshot($order, $calc);
        return ['order_id' => $orderId, 'status' => 'created', 'calc' => $calc];
    }

    /** 组单支付成功：逐子单落快照（幂等；单个子单失败不影响其他） */
    public function settleGroupOrder(int $groupId): array
    {
        $result = ['group_order_id' => $groupId, 'scanned' => 0, 'created' => 0, 'skipped' => 0, 'errors' => 0];
        if ($groupId <= 0) return $result;
        $orderIds = Db::name('store_order')->where('group_order_id', $groupId)
            ->where('paid', 1)->where('is_del', 0)->order('order_id asc')->column('order_id');
        $result['scanned'] = count($orderIds);
        foreach ($orderIds as $orderId) {
            try {
                $one = $this->settleOne((int)$orderId);
                if ($one['status'] === 'created') $result['created']++; else $result['skipped']++;
            } catch (\Throwable $e) {
                $result['errors']++;
                if (!isset($result['first_error'])) $result['first_error'] = $orderId . ': ' . $e->getMessage();
            }
        }
        return $result;
    }

    /** P0-5：负利润/角色超90%告警（只在写快照时记录） */
    private function writeAlerts(array $calc, int $orderId): void
    {
        $profit = round((float)($calc['profit_amount'] ?? 0), 2);
        $now = date('Y-m-d H:i:s');
        if ($profit < 0) {
            Db::name('meishida_profit_alert')->insert([
                'type' => 'negative_profit', 'mer_id' => (int)($calc['mer_id'] ?? 0),
                'rule_id' => (int)($calc['rule_id'] ?? 0), 'order_id' => $orderId, 'status' => 0,
                'message' => '订单负利润 ' . $profit . ' 元，角色分配记 0，待平台审核',
                'create_time' => $now, 'update_time' => $now,
            ]);
            return;
        }
        $assigned = round($profit - (float)($calc['merchant_amount'] ?? 0), 2);
        if ($profit > 0 && $assigned > round($profit * 0.9, 2)) {
            Db::name('meishida_profit_alert')->insert([
                'type' => 'role_cap', 'mer_id' => (int)($calc['mer_id'] ?? 0),
                'rule_id' => (int)($calc['rule_id'] ?? 0), 'order_id' => $orderId, 'status' => 0,
                'message' => '角色分配合计 ' . $assigned . ' 超过利润90%，待平台审核',
                'create_time' => $now, 'update_time' => $now,
            ]);
        }
    }

    /**
     * D-20261212 权限层级：解析订单归属分销员的上级自定义比例
     * 未建覆盖表 / 无分销员归属 / 无覆盖 → null（订单金额与改造前一致）
     */
    private function resolveSalesmanOverride(array $order, int $merId): ?array
    {
        if ($merId <= 0) return null;
        try {
            $salesmanUid = app()->make(RoleIncomeRepository::class)->resolveSalesmanUidForOrder($order);
            if ($salesmanUid <= 0) return null;
            return app()->make(ProfitRoleOverrideRepository::class)->effectiveRate($salesmanUid, $merId);
        } catch (\Throwable $e) {
            // 覆盖表缺失/结构未就绪：视为无覆盖，不阻断订单分润
            return null;
        }
    }

    /**
     * 用上级覆盖值替换规则中「已存在」的 salesman 行：
     * - 规则未配置分销员行时不新增分配（避免无授权新增分配，改变订单金额）；
     * - 覆盖后角色合计 >100% 时不静默截断覆盖值，回退规则比例并记错误日志（保存侧已拦截，属防御）。
     */
    private function applySalesmanOverride(array $rule, array $override, int $orderId): array
    {
        $index = -1;
        $total = 0;
        $salesmanValue = 0;
        foreach (($rule['items'] ?? []) as $idx => $item) {
            if ((int)($item['rate_type'] ?? 1) !== 1) continue;
            $value = (int)round((float)($item['value'] ?? 0));
            $total += $value;
            if ((string)($item['role_key'] ?? '') === ProfitRoleOverrideRepository::CHILD_ROLE && $index < 0) {
                $index = $idx;
                $salesmanValue = $value;
            }
        }
        if ($index < 0) return $rule;
        $rate = (int)$override['rate'];
        $newTotal = $total - $salesmanValue + $rate;
        if ($newTotal > ProfitRuleRepository::HARD_TOTAL) {
            Log::warning(sprintf(
                '[profit-override] 规则%d 应用覆盖后角色合计 %d%% 超 100%%，订单%d 回退规则比例（override_id=%d rate=%d）',
                (int)($rule['rule_id'] ?? 0),
                $newTotal,
                $orderId,
                (int)($override['override_id'] ?? 0),
                $rate
            ));
            return $rule;
        }
        $rule['items'][$index]['value'] = $rate;
        $rule['items'][$index]['value_source'] = 'override';
        $rule['items'][$index]['override_id'] = (int)($override['override_id'] ?? 0);
        $rule['override'] = [
            'override_id' => (int)($override['override_id'] ?? 0),
            'rate' => $rate,
            'mer_id' => (int)($override['mer_id'] ?? 0),
            'source' => (string)($override['source'] ?? ''),
        ];
        return $rule;
    }

    /** 单订单计算（不写库）；D-705 逐行按 SKU 解析规则与成本 */
    public function calcOrder(array $order): array
    {
        $orderId = (int)$order['order_id'];
        $merId = (int)$order['mer_id'];
        $details = Db::name('store_order_product')->where('order_id', $orderId)->select()->toArray();
        if (!$details) throw new ValidateException('订单无商品明细');

        // 结算价 = 实付 − 邮费
        $settle = max(0, round((float)$order['pay_price'] - (float)$order['pay_postage'], 2));
        $sumLine = array_sum(array_map(function ($d) { return (float)$d['total_price']; }, $details));
        if ($sumLine <= 0) $sumLine = 1;

        $ruleRepo = app()->make(ProfitRuleRepository::class);
        $costTpl = app()->make(CostTemplateRepository::class);
        $attrCosts = $this->skuCosts(array_map(function ($d) { return (int)$d['product_id']; }, $details));
        // D-20261212 权限层级：上级 → 下属分销员 自定义比例（无覆盖表/无覆盖时返回 null，行为不变）
        $salesmanOverride = $this->resolveSalesmanOverride($order, $merId);

        $profitTotal = 0.0;
        $costTotal = 0.0;
        $costModuleTotal = 0.0;
        $costModuleDetail = [];
        $lines = [];
        $pctTotals = [];
        $fixedTotals = [];
        $fixedApplied = [];
        $primaryRuleId = 0;

        // 第一遍：按行解析规则与按件成本；同时收集订单总件数
        $totalQty = 0;
        $hasExplicitDelivery = false;
        $prepared = [];
        foreach ($details as $d) {
            $productId = (int)$d['product_id'];
            $sku = (string)$d['product_sku'];
            $num = max(1, (int)$d['product_num']);
            $totalQty += $num;
            $lineBase = round($settle * (float)$d['total_price'] / $sumLine, 2);
            $cost = $this->lineCost($d, $attrCosts);
            $costTotal += $cost;

            $rule = $ruleRepo->resolve($merId, $productId, $sku);
            if ($salesmanOverride !== null) {
                // 命中上级覆盖：替换规则中已存在的 salesman 行（未配置分销员行不新增，避免无授权新增分配）
                $rule = $this->applySalesmanOverride($rule, $salesmanOverride, $orderId);
            }
            if (!$primaryRuleId) $primaryRuleId = (int)$rule['rule_id'];
            $cm = $costTpl->resolve($merId, $productId, $sku, $num);
            foreach ($cm['items'] as $item) {
                if ((string)($item['type'] ?? '') === 'delivery') $hasExplicitDelivery = true;
            }
            $prepared[] = [
                'product_id' => $productId,
                'sku' => $sku,
                'num' => $num,
                'line_base' => $lineBase,
                'cost' => $cost,
                'rule' => $rule,
                'cm' => $cm,
            ];
        }

        // 订单级成本（按单）：配送费=基础价+超件加价；显式按件配送费优先，不重复
        $orderCost = $costTpl->resolveOrderLevel($merId, $totalQty, $hasExplicitDelivery);
        $orderCostTotal = (float)$orderCost['amount'];
        if ($orderCostTotal > 0) {
            foreach ($orderCost['items'] as $item) {
                $item['product_id'] = 0;
                $item['sku'] = '';
                $item['allocated_amount'] = $orderCostTotal;
                $costModuleDetail[] = $item;
            }
        }

        // 第二遍：把订单级成本按件数分摊到行，计算行利润与角色分配
        $allocatedOrderCost = 0.0;
        $preparedCount = count($prepared);
        foreach ($prepared as $idx => &$line) {
            if ($idx === $preparedCount - 1) {
                $share = round($orderCostTotal - $allocatedOrderCost, 2);
            } else {
                $share = round($orderCostTotal * $line['num'] / max(1, $totalQty), 2);
            }
            $allocatedOrderCost += $share;
            $line['order_cost_share'] = $share;
        }
        unset($line);

        foreach ($prepared as $p) {
            $productId = $p['product_id'];
            $sku = $p['sku'];
            $num = $p['num'];
            $lineBase = $p['line_base'];
            $cost = $p['cost'];
            $rule = $p['rule'];
            $cm = $p['cm'];
            $orderShare = (float)$p['order_cost_share'];

            $lineCostItems = $cm['items'];
            foreach ($cm['items'] as $item) {
                $item['product_id'] = $productId;
                $item['sku'] = $sku;
                $costModuleDetail[] = $item;
            }
            if ($orderShare > 0) {
                $lineCostItems[] = [
                    'type' => 'delivery',
                    'type_name' => '配送费',
                    'name' => '配送费（按单分摊）',
                    'unit_amount' => $orderShare,
                    'num' => 1,
                    'amount' => $orderShare,
                    'calc_unit' => 'order',
                    'source' => 'order_level',
                ];
            }
            $lineCostModule = round((float)$cm['amount'] + $orderShare, 2);
            $costModuleTotal += $lineCostModule;

            $lineProfit = round($lineBase - $cost - $lineCostModule, 2);
            $profitTotal += $lineProfit;

            $lineDistribute = [];
            foreach ($rule['items'] as $item) {
                $roleKey = (string)($item['role_key'] ?? '');
                $roleName = (string)($item['role_name'] ?? (ProfitRuleRepository::ROLE_NAMES[$roleKey] ?? $roleKey));
                $calcMode = (int)($item['calc_mode'] ?? 1) === 2 ? 2 : 1;
                if ((int)$item['rate_type'] === 2) {
                    // 定额：同一规则同一角色，整单只计一次
                    $key = (int)$rule['rule_id'] . '|' . $roleKey;
                    if (isset($fixedApplied[$key])) continue;
                    $fixedApplied[$key] = true;
                    $amt = round((float)$item['value'], 2);
                    if (!isset($fixedTotals[$roleKey])) {
                        $fixedTotals[$roleKey] = ['role_key' => $roleKey, 'role_name' => $roleName, 'rate_type' => 2, 'calc_mode' => $calcMode, 'value' => (float)$item['value'], 'amount' => 0.0];
                    }
                    $fixedTotals[$roleKey]['amount'] += $amt;
                    $lineDistribute[] = ['role_key' => $roleKey, 'role_name' => $roleName, 'rate_type' => 2, 'calc_mode' => $calcMode, 'value' => (float)$item['value'], 'amount' => $amt];
                    continue;
                }
                // 利润分成基数=行利润；流水分成基数=行结算价
                $base = $calcMode === 2 ? $lineBase : $lineProfit;
                $amt = round($base * (float)$item['value'] / 100, 2);
                $usedOverride = (string)($item['value_source'] ?? '') === 'override';
                if (!isset($pctTotals[$roleKey])) {
                    $pctTotals[$roleKey] = ['role_key' => $roleKey, 'role_name' => $roleName, 'rate_type' => 1, 'calc_mode' => $calcMode, 'value' => (float)$item['value'], 'amount' => 0.0];
                }
                $pctTotals[$roleKey]['amount'] += $amt;
                $row = ['role_key' => $roleKey, 'role_name' => $roleName, 'rate_type' => 1, 'calc_mode' => $calcMode, 'value' => (float)$item['value'], 'amount' => $amt];
                if ($usedOverride) {
                    // 审计留痕：命中上级自定义比例（未命中时快照结构与改造前完全一致）
                    $row['rate_source'] = 'override';
                    $row['override_id'] = (int)($item['override_id'] ?? 0);
                    $pctTotals[$roleKey]['rate_source'] = 'override';
                    $pctTotals[$roleKey]['override_id'] = (int)($item['override_id'] ?? 0);
                }
                $lineDistribute[] = $row;
            }

            $line = [
                'product_id' => $productId,
                'sku' => $sku,
                'num' => $num,
                'line_settle' => $lineBase,
                'line_cost' => $cost,
                'line_cost_module' => $lineCostModule,
                'line_profit' => $lineProfit,
                'rule_id' => (int)$rule['rule_id'],
                'rule_name' => (string)$rule['rule_name'],
                'rule_source' => (string)$rule['source'],
                'cost_source' => (string)$cm['source'],
                'cost_items' => $lineCostItems,
                'distribute' => $lineDistribute,
            ];
            // 仅命中上级覆盖时写入审计字段，未命中时快照结构与改造前完全一致
            if (!empty($rule['override'])) $line['rule_override'] = $rule['override'];
            $lines[] = $line;
        }

        $profitTotal = round($profitTotal, 2);
        $costTotal = round($costTotal, 2);
        $costModuleTotal = round($costModuleTotal, 2);

        $assigned = 0.0;
        foreach ($pctTotals as $row) $assigned += (float)$row['amount'];
        $fixedTotal = 0.0;
        foreach ($fixedTotals as $row) $fixedTotal += (float)$row['amount'];
        $assigned = round($assigned, 2);
        $fixedTotal = round($fixedTotal, 2);
        $merchantAmount = round($profitTotal - $assigned - $fixedTotal, 2);

        $distribute = [];
        if ($profitTotal < 0) {
            // P0-5：负利润角色分配记 0，商户承担负利润；告警在 settle 写快照时记录
            $merchantAmount = $profitTotal;
        } else {
            foreach ($pctTotals as $row) {
                $row['amount'] = round((float)$row['amount'], 2);
                $distribute[] = $row;
            }
            foreach ($fixedTotals as $row) {
                $row['amount'] = round((float)$row['amount'], 2);
                $distribute[] = $row;
            }
        }

        return [
            'group_order_id' => (int)$order['group_order_id'],
            'mer_id' => $merId,
            'buyer_uid' => (int)$order['uid'],
            'settle_amount' => $settle,
            'cost_amount' => $costTotal,
            'cost_module_amount' => $costModuleTotal,
            'cost_module_json' => json_encode($costModuleDetail, JSON_UNESCAPED_UNICODE),
            'profit_amount' => $profitTotal,
            'distribute_json' => json_encode($distribute, JSON_UNESCAPED_UNICODE),
            'merchant_amount' => $merchantAmount,
            'rule_id' => $primaryRuleId,
            'lines' => $lines,
            'lines_json' => json_encode($lines, JSON_UNESCAPED_UNICODE),
        ];
    }

    /** SKU 成本映射：product_id|unique => cost（含商品级兜底） */
    private function skuCosts(array $productIds): array
    {
        $productIds = array_values(array_unique(array_filter($productIds)));
        if (!$productIds) return [];
        $attrs = Db::name('store_product_attr_value')->whereIn('product_id', $productIds)
            ->field('product_id,unique,cost')->select()->toArray();
        $products = Db::name('store_product')->whereIn('product_id', $productIds)
            ->column('cost', 'product_id');
        $map = [];
        foreach ($attrs as $a) {
            $map[(int)$a['product_id'] . '|' . (string)$a['unique']] = (float)$a['cost'];
        }
        foreach ($products as $pid => $cost) {
            $map[(int)$pid . '|'] = (float)$cost;
        }
        return $map;
    }

    private function lineCost(array $detail, array $map): float
    {
        $pid = (int)$detail['product_id'];
        $sku = (string)$detail['product_sku'];
        $unit = $map[$pid . '|' . $sku] ?? ($map[$pid . '|'] ?? 0);
        return round($unit * (int)$detail['product_num'], 2);
    }

    /**
     * 退款冲正：
     * - 未结算(status=1) → 3，不生成负项；
     * - 已结算(status=2) → 保留原快照，新增 r:订单ID 负项(status=1)进下一批；
     * - 角色收益同步冲正（收益账户可转负，表示待扣回）。
     */
    public function reverse(int $limit = 100): array
    {
        $empty = ['reversed' => 0, 'pending' => 0, 'settled' => 0, 'adjustments' => 0];
        $orderIds = Db::name('store_refund_order')
            ->where('refund_type', 1)->where('status', 3)->where('is_del', 0)
            ->order('refund_order_id desc')->limit($limit)->column('order_id');
        if (!$orderIds) return $empty;
        $orderIds = array_values(array_unique(array_map('intval', $orderIds)));

        $query = Db::name(self::TABLE)->whereIn('order_id', $orderIds)
            ->whereIn('status', [self::STATUS_PENDING, self::STATUS_SETTLED])
            ->where('biz_key', 'not like', 'r:%');
        // P1 T7：已有 v2 快照的订单由 ProfitRefundReversalRepository 按「退款比例重算毛利池 + 逐主体冲正行」处理，
        // 旧整单冲正逻辑不得再碰（否则同一退款被整单冲一次 + v2 比例冲一次 = 双冲）。
        // 两线快照（calc_version='lines'）同理：由 ProfitRefundReversalRepository 按 distribute_json.items 逐行等比例回冲。
        // 生产未执行 T1（无 calc_version 列）时该分支不生效，SQL 与改造前完全一致（开关关闭逐字节回归）。
        if ($this->hasV2Column()) $query->whereNotIn('calc_version', [MeishidaProfitV2CalcRepository::CALC_VERSION, 'lines']);
        $rows = $query->order('order_id asc')->select()->toArray();
        if (!$rows) return $empty;

        $incomeRepo = app()->make(RoleIncomeRepository::class);
        $pending = 0;
        $settled = 0;
        $now = date('Y-m-d H:i:s');
        foreach ($rows as $row) {
            $orderId = (int)$row['order_id'];
            if ((int)$row['status'] === self::STATUS_PENDING) {
                Db::name(self::TABLE)->where('id', (int)$row['id'])
                    ->where('status', self::STATUS_PENDING)
                    ->update(['status' => self::STATUS_REVERSED, 'update_time' => $now]);
                $incomeRepo->reverseOrder($orderId);
                $pending++;
                continue;
            }

            // 已结算：幂等，一个订单只生成一条负项
            if (Db::name(self::TABLE)->where('biz_key', 'r:' . $orderId)->find()) continue;
            $dist = json_decode((string)$row['distribute_json'], true);
            $dist = is_array($dist) ? $dist : [];
            $negDist = [];
            if (array_is_list($dist)) {
                // 角色收益行列表（v2 / 对外合作线）：逐行金额取反
                foreach ($dist as $d) {
                    if (!is_array($d)) continue;
                    $d['amount'] = round(-1 * (float)($d['amount'] ?? 0), 2);
                    $negDist[] = $d;
                }
            } else {
                // v4 汇总结构（品牌联盟线）：保留结构并取反各段金额
                $negDist = $dist;
                foreach (['platform', 'distributor', 'merchant'] as $seg) {
                    if (isset($negDist[$seg]) && is_array($negDist[$seg]) && array_key_exists('fee', $negDist[$seg])) {
                        $negDist[$seg]['fee'] = round(-1 * (float)$negDist[$seg]['fee'], 2);
                    }
                    if (isset($negDist[$seg]) && is_array($negDist[$seg]) && array_key_exists('gross', $negDist[$seg])) {
                        $negDist[$seg]['gross'] = round(-1 * (float)$negDist[$seg]['gross'], 2);
                    }
                }
                foreach (['distributor_fee', 'merchant_gross'] as $k) {
                    // 兼容旧字段名（若结构化汇总里存在同名金额键）
                    if (isset($negDist[$k]) && is_numeric($negDist[$k])) {
                        $negDist[$k] = round(-1 * (float)$negDist[$k], 2);
                    }
                }
            }
            $negRow = [
                'order_id' => $orderId,
                'group_order_id' => (int)$row['group_order_id'],
                'mer_id' => (int)$row['mer_id'],
                'buyer_uid' => (int)$row['buyer_uid'],
                'settle_amount' => round(-1 * (float)$row['settle_amount'], 2),
                'cost_amount' => round(-1 * (float)$row['cost_amount'], 2),
                'cost_module_amount' => round(-1 * (float)$row['cost_module_amount'], 2),
                'cost_module_json' => (string)$row['cost_module_json'],
                'profit_amount' => round(-1 * (float)$row['profit_amount'], 2),
                'distribute_json' => json_encode($negDist, JSON_UNESCAPED_UNICODE),
                'lines_json' => '[]',
                'merchant_amount' => round(-1 * (float)$row['merchant_amount'], 2),
                'rule_id' => (int)$row['rule_id'],
                'status' => self::STATUS_PENDING,
                'batch_id' => 0,
                'batch_no' => '',
                'biz_key' => 'r:' . $orderId,
                'create_time' => $now,
                'update_time' => $now,
            ];
            // 对冲三段金额 + 线别/比例/归因/测试标记（对外合作线退款后对账单/总览净额归零；旧行缺失列时仅写存在的列）
            foreach (['platform_fee', 'distributor_fee', 'merchant_gross'] as $k) {
                if ($this->hasProfitColumn($k)) {
                    $negRow[$k] = round(-1 * (float)($row[$k] ?? 0), 2);
                }
            }
            foreach (['is_test', 'rule_mode', 'line_id', 'line_status', 'distributor_uid', 'distributor_name',
                         'platform_rate', 'distributor_rate', 'merchant_rate', 'rate_version', 'rate_effective_at',
                         'distributor_attr_source'] as $k) {
                if (array_key_exists($k, $row) && $this->hasProfitColumn($k)) {
                    $negRow[$k] = $row[$k];
                }
            }
            if ($this->hasProfitColumn('calc_version')) {
                $negRow['calc_version'] = (string)($row['calc_version'] ?? '');
            }
            if ($this->hasProfitColumn('line_type')) {
                $negRow['line_type'] = (int)($row['line_type'] ?? 1) === 2 ? 2 : 1;
                $negRow['external_bind_id'] = $row['external_bind_id'] ?? null;
            }
            Db::name(self::TABLE)->insert($negRow);
            $incomeRepo->reverseOrder($orderId);
            $settled++;
        }

        return [
            'reversed' => $pending + $settled,
            'pending' => $pending,
            'settled' => $settled,
            'adjustments' => $settled,
        ];
    }

    /** 任意 order_profit 列是否存在（结果缓存；缺列时旧行为不变） */
    private static $colCache = [];

    private function hasProfitColumn(string $column): bool
    {
        if (array_key_exists($column, self::$colCache)) {
            return (bool)self::$colCache[$column];
        }
        $ok = false;
        try {
            $table = Db::name(self::TABLE)->getTable();
            $cols = Db::query(
                'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
                [$table, $column]
            );
            $ok = !empty($cols);
        } catch (\Throwable $e) {
            $ok = false;
        }
        self::$colCache[$column] = $ok;
        return $ok;
    }

    /** order_profit 是否已有 T1 扩列 calc_version（v2 快照标识列）；无列时代码路径与旧版逐字节一致 */
    private function hasV2Column(): bool
    {
        if (self::$v2Column === null) {
            try {
                $table = Db::name(self::TABLE)->getTable();   // information_schema 需要含 eb_ 前缀的真实表名
                $cols = Db::query('SELECT COLUMN_NAME FROM information_schema.COLUMNS '
                    . 'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
                    [$table, 'calc_version']);
                self::$v2Column = !empty($cols);
            } catch (\Throwable $e) {
                self::$v2Column = false;
            }
        }
        return (bool)self::$v2Column;
    }

    /** 商户利润流水（逐笔） */
    public function listByMer(int $merId, int $page = 1, int $limit = 20, string $month = ''): array
    {
        $query = Db::name(self::TABLE)->where('mer_id', $merId);
        // P0-3：测试单隔离（商户账单/利润流水不出现 547/990927 等测试单）
        TestDataIsolationService::excludeTestOrders($query, 'order_id', self::TABLE);
        if ($month !== '') {
            $query->whereBetweenTime('create_time', $month . '-01 00:00:00', date('Y-m-t 23:59:59', strtotime($month . '-01')));
        }
        $count = (int)(clone $query)->count();
        $list = $query->order('id desc')->page($page, $limit)->select()->toArray();
        foreach ($list as &$row) {
            $row['distribute'] = json_decode((string)$row['distribute_json'], true) ?: [];
            $row['cost_modules'] = json_decode((string)$row['cost_module_json'], true) ?: [];
            $row['lines'] = json_decode((string)($row['lines_json'] ?? ''), true) ?: [];
        }
        unset($row);
        return ['count' => $count, 'list' => $list];
    }

    /** 汇总（某商户/某月） */
    public function summary(int $merId, string $month = ''): array
    {
        $query = Db::name(self::TABLE)->where('mer_id', $merId)->where('status', '<>', self::STATUS_REVERSED);
        // P0-3：测试单隔离（商户利润汇总/账单不把测试单算进单数与金额）
        TestDataIsolationService::excludeTestOrders($query, 'order_id', self::TABLE);
        if ($month !== '') {
            $query->whereBetweenTime('create_time', $month . '-01 00:00:00', date('Y-m-t 23:59:59', strtotime($month . '-01')));
        }
        $row = $query->field('COUNT(*) as cnt,SUM(settle_amount) as settle,SUM(cost_amount) as cost,SUM(cost_module_amount) as cost_module,SUM(profit_amount) as profit,SUM(merchant_amount) as merchant')->find();
        return [
            'order_count' => (int)($row['cnt'] ?? 0),
            'settle_amount' => round((float)($row['settle'] ?? 0), 2),
            'cost_amount' => round((float)($row['cost'] ?? 0), 2),
            'cost_module_amount' => round((float)($row['cost_module'] ?? 0), 2),
            'profit_amount' => round((float)($row['profit'] ?? 0), 2),
            'merchant_amount' => round((float)($row['merchant'] ?? 0), 2),
        ];
    }
}
