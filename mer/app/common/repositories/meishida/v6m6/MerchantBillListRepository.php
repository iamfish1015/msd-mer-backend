<?php
// +----------------------------------------------------------------------
// | 每食达 V6/M6 · 分润账单列表只读仓储（GET /m6/api/bill/list 的数据层）
// +----------------------------------------------------------------------
// | 数据源（不新造表）：
// |   主：eb_meishida_order_profit（分润快照，逐单一行：实付/成本/毛利/平台分润佣金/分润对象佣金/商户毛利/状态/线别）
// |   辅：eb_meishida_profit_snapshot_item（逐主体明细，segment=platform|channel|merchant；用于补缺与交叉核对）
// |   关联：eb_store_order（订单号/支付时间/实付/运费）、eb_store_order_product + eb_store_product（商品名）
// | 术语（严格）：平台分润佣金 / 分润对象佣金 / 商户毛利；两线线别 = 自然单 / 联盟内单，旧快照 = 历史快照（不得标「自然单」）。
// | 隔离：WHERE p.mer_id = :mer（会话注入），本类不接受外部 mer_id。
// | 缺数据：字段 null + degraded 码；禁止 0 兜底。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida\v6m6;

use app\common\services\meishida\v6m6\V6M6Caliber;
use think\facade\Db;

class MerchantBillListRepository
{
    /** 分润快照状态（与 ProfitSnapshotRepository / ProfitLineBillRepository 一致） */
    public const STATUS_TEXT = [1 => '待结算', 2 => '已结算', 3 => '已冲正'];

    /** 来源（两线线别 / 历史快照；不用"抽成/服务费/池/留存"旧词，不再把旧快照标成「自然单」） */
    public const SOURCE_TEXT = [
        'matched' => '历史快照',
        'natural' => '自然单',
        'alliance' => '联盟内单',
        'line_missing' => '历史快照·待核对',
        'distributor_not_bound' => '历史快照·待核对',
        'legacy_salesman' => '历史快照',
        'legacy_natural' => '历史快照',
    ];

    /** status 入参别名 */
    private const STATUS_ALIAS = [
        'all' => 0, '1' => 1, '2' => 2, '3' => 3,
        'pending' => 1, 'settled' => 2, 'reversed' => 3,
    ];

    /**
     * @param int   $merId 会话商户
     * @param array $params date_from/date_to/status/page/pageSize
     * @return array{list:array,total:int,page:int,pageSize:int,meta:array}|array{error:array}
     */
    public function paginate(int $merId, array $params)
    {
        $t0 = microtime(true);
        $degraded = [];
        $degradedDetail = [];

        if ($merId <= 0) {
            return [
                'list' => [], 'total' => 0, 'page' => 1, 'pageSize' => V6M6Caliber::PAGE_SIZE_DEFAULT,
                'meta' => $this->meta($t0, [], ['bill.scope_missing'], ['bill.scope_missing' => '会话缺少 mer_id，已拒绝查询'], []),
            ];
        }

        // 测试商户（默认 13/46 演示店）不出数据
        if (in_array($merId, V6M6Caliber::testMerchantIds(), true)) {
            return [
                'list' => [], 'total' => 0, 'page' => 1, 'pageSize' => V6M6Caliber::PAGE_SIZE_DEFAULT,
                'meta' => $this->meta($t0, [], ['bill.test_merchant'],
                    ['bill.test_merchant' => '该商户属于测试商户（test.merchant_ids），账单按口径不返回数据'], []),
            ];
        }

        $page = V6M6Caliber::page($params['page'] ?? null);
        $pageSize = V6M6Caliber::pageSize($params['pageSize'] ?? null);
        $offset = ($page - 1) * $pageSize;

        // ---- 参数校验（严格 400，不静默吞掉） ----
        $from = trim((string)($params['date_from'] ?? ''));
        $to = trim((string)($params['date_to'] ?? ''));
        foreach ([['date_from', $from], ['date_to', $to]] as [$field, $val]) {
            if ($val !== '' && !$this->isValidDate($val)) {
                return ['error' => $this->paramError($field, '日期格式须为 YYYY-MM-DD（且为真实存在的日期）')];
            }
        }
        if ($from !== '' && $to !== '' && strcmp($from, $to) > 0) {
            return ['error' => $this->paramError('date_from', 'date_from 不得晚于 date_to')];
        }
        $statusRaw = strtolower(trim((string)($params['status'] ?? 'all')));
        if ($statusRaw === '') {
            $statusRaw = 'all';
        }
        if (!array_key_exists($statusRaw, self::STATUS_ALIAS)) {
            return ['error' => $this->paramError('status', 'status 仅支持 all/1/2/3（或 pending/settled/reversed）')];
        }
        $status = self::STATUS_ALIAS[$statusRaw];

        $testIds = V6M6Caliber::testOrderIds();
        $where = "p.mer_id = :mer AND p.is_test = 0";
        if ($testIds) {
            $where .= ' AND p.order_id NOT IN (' . implode(',', array_map('intval', $testIds)) . ')';
        }
        $bind = ['mer' => $merId];
        if ($from !== '') {
            $where .= ' AND p.create_time >= :from';
            $bind['from'] = $from . ' 00:00:00';
        }
        if ($to !== '') {
            $where .= ' AND p.create_time <= :to';
            $bind['to'] = $to . ' 23:59:59';
        }
        if ($status > 0) {
            $where .= ' AND p.status = :st';
            $bind['st'] = $status;
        } else {
            // 口径：status=all（默认）时合计与明细均剔除已冲正（status=3）；查看冲正单请传 status=3/reversed
            $where .= ' AND p.status <> 3';
        }

        $sql = "SELECT p.id AS profit_id, p.order_id, p.mer_id, p.status, p.rule_mode, p.line_status, p.profit_line,
                       p.cost_amount, p.cost_module_amount, p.profit_amount,
                       p.platform_fee, p.distributor_fee, p.merchant_gross, p.pending_verify, p.pending_verify_handled,
                       p.create_time
                FROM `eb_" . V6M6Caliber::PROFIT_TABLE . "` p
                WHERE {$where}
                ORDER BY p.order_id DESC
                LIMIT {$pageSize} OFFSET {$offset}";

        $profitRows = [];
        try {
            $profitRows = Db::query($sql, $bind);
        } catch (\Throwable $e) {
            return [
                'list' => [], 'total' => 0, 'page' => $page, 'pageSize' => $pageSize,
                'meta' => $this->meta($t0, [], ['bill.profit.unavailable'],
                    ['bill.profit.unavailable' => '分润快照表不可读：' . mb_substr($e->getMessage(), 0, 120)], []),
            ];
        }

        $total = 0;
        try {
            $c = Db::query("SELECT COUNT(*) AS c FROM `eb_" . V6M6Caliber::PROFIT_TABLE . "` p WHERE {$where}", $bind);
            $total = (int)($c[0]['c'] ?? 0);
        } catch (\Throwable $e) {
            $degraded[] = 'bill.total.unavailable';
            $degradedDetail['bill.total.unavailable'] = '总数统计失败，total 置 0 仅影响分页器';
        }

        // ---- 汇总（当前筛选全量，供页面顶部卡片） ----
        $summary = null;
        try {
            $s = Db::query(
                "SELECT COUNT(*) AS order_count,
                        " . $this->sumCents('p.profit_amount') . " AS profit_total_cents,
                        " . $this->sumCents('p.cost_amount + p.cost_module_amount + COALESCE(o.pay_postage, 0)') . " AS cost_total_cents,
                        " . $this->sumCents('COALESCE(o.pay_price, 0)') . " AS pay_total_cents,
                        " . $this->sumCents('p.platform_fee') . " AS platform_fee_total_cents,
                        " . $this->sumCents('p.distributor_fee') . " AS distributor_fee_total_cents,
                        " . $this->sumCents('p.merchant_gross') . " AS merchant_gross_total_cents
                 FROM `eb_" . V6M6Caliber::PROFIT_TABLE . "` p
                 LEFT JOIN `eb_" . V6M6Caliber::ORDER_TABLE . "` o ON o.order_id = p.order_id
                 WHERE {$where}", $bind);
            $s = $s[0] ?? [];
            $summary = [
                'order_count' => (int)($s['order_count'] ?? 0),
                'profit_total_cents' => (int)($s['profit_total_cents'] ?? 0),
                'profit_total' => V6M6Caliber::centsToAmount((int)($s['profit_total_cents'] ?? 0)),
                'platform_fee_total_cents' => (int)($s['platform_fee_total_cents'] ?? 0),
                'platform_fee_total' => V6M6Caliber::centsToAmount((int)($s['platform_fee_total_cents'] ?? 0)),
                'distributor_fee_total_cents' => (int)($s['distributor_fee_total_cents'] ?? 0),
                'distributor_fee_total' => V6M6Caliber::centsToAmount((int)($s['distributor_fee_total_cents'] ?? 0)),
                'merchant_gross_total_cents' => (int)($s['merchant_gross_total_cents'] ?? 0),
                'merchant_gross_total' => V6M6Caliber::centsToAmount((int)($s['merchant_gross_total_cents'] ?? 0)),
                'cost_total_cents' => (int)($s['cost_total_cents'] ?? 0),
                'cost_total' => V6M6Caliber::centsToAmount((int)($s['cost_total_cents'] ?? 0)), // 含运费
                'pay_total_cents' => (int)($s['pay_total_cents'] ?? 0),
                'pay_total' => V6M6Caliber::centsToAmount((int)($s['pay_total_cents'] ?? 0)),
            ];
            // 已冲正单单独统计（不计入上方合计/明细）
            if ($status === 0) {
                $revWhere = "p.mer_id = :mer AND p.is_test = 0 AND p.status = 3";
                $revBind = ['mer' => $merId];
                if ($testIds) {
                    $revWhere .= ' AND p.order_id NOT IN (' . implode(',', array_map('intval', $testIds)) . ')';
                }
                if ($from !== '') {
                    $revWhere .= ' AND p.create_time >= :from';
                    $revBind['from'] = $from . ' 00:00:00';
                }
                if ($to !== '') {
                    $revWhere .= ' AND p.create_time <= :to';
                    $revBind['to'] = $to . ' 23:59:59';
                }
                $rv = Db::query("SELECT COUNT(*) AS c, " . $this->sumCents('p.merchant_gross') . " AS mg
                                 FROM `eb_" . V6M6Caliber::PROFIT_TABLE . "` p WHERE {$revWhere}", $revBind);
                $summary['reversed_order_count'] = (int)($rv[0]['c'] ?? 0);
                $summary['reversed_merchant_gross_total_cents'] = (int)($rv[0]['mg'] ?? 0);
                $summary['reversed_merchant_gross_total'] = V6M6Caliber::centsToAmount((int)($rv[0]['mg'] ?? 0));
            }
        } catch (\Throwable $e) {
            $degraded[] = 'bill.summary.unavailable';
            $degradedDetail['bill.summary.unavailable'] = '汇总统计失败';
        }

        // ---- 关联订单 / 商品 / 商户 / 明细 ----
        $orderIds = array_map(static fn($r) => (int)$r['order_id'], $profitRows);
        $profitIds = array_map(static fn($r) => (int)$r['profit_id'], $profitRows);
        $orders = $this->orderMap($orderIds);
        $products = $this->productMap($orderIds);
        $merName = $this->merName($merId);
        $items = $this->snapshotItemMap($profitIds, $degraded, $degradedDetail);

        // 覆盖度：已支付订单里有多少没有分润快照（有订单无账单 = 对账缺口，必须让前端知道）
        try {
            $cover = "SELECT COUNT(*) AS c FROM `eb_" . V6M6Caliber::ORDER_TABLE . "` o
                      LEFT JOIN `eb_" . V6M6Caliber::PROFIT_TABLE . "` p ON p.order_id = o.order_id
                      WHERE o.mer_id = :mer AND o.paid = 1 AND o.is_del = 0 AND o.is_system_del = 0 AND o.status <> -1";
            if ($testIds) {
                $cover .= ' AND o.order_id NOT IN (' . implode(',', array_map('intval', $testIds)) . ')';
            }
            $cover .= ' AND p.id IS NULL';
            $cov = Db::query($cover, ['mer' => $merId]);
            $missing = (int)($cov[0]['c'] ?? 0);
            if ($missing > 0) {
                $degraded[] = 'bill.profit.missing';
                $degradedDetail['bill.profit.missing'] = $missing . ' 笔已支付订单没有分润快照（未生成/未落库），账单不覆盖这部分订单';
            }
        } catch (\Throwable $e) {
            $degraded[] = 'bill.coverage.unavailable';
            $degradedDetail['bill.coverage.unavailable'] = '覆盖度统计失败';
        }

        $list = [];
        foreach ($profitRows as $p) {
            $list[] = $this->toRow($p, $orders, $products, $merName, $items);
        }

        return [
            'list' => $list,
            'total' => $total,
            'page' => $page,
            'pageSize' => $pageSize,
            'meta' => $this->meta($t0, [], $degraded, $degradedDetail, [
                'date_from' => $from !== '' ? $from : null,
                'date_to' => $to !== '' ? $to : null,
                'status' => $statusRaw,
                'summary' => $summary,
                'test_order_ids' => $testIds,
            ]),
        ];
    }

    // ==================================================================
    // 行组装
    // ==================================================================

    private function toRow(array $p, array $orders, array $products, ?string $merName, array $items): array
    {
        $orderId = (int)$p['order_id'];
        $o = $orders[$orderId] ?? null;
        $rowDegraded = [];

        // 金额一律「整数分」计算 + 两位小数字符串出参：不做浮点运算（老板 2026-12-18 口径要求）
        $payPriceCents = $o ? V6M6Caliber::toCents($o['pay_price'] ?? null) : null;
        $payTime = $o ? $this->ts($o['pay_time'] ?? null) : null;
        $orderSn = $o ? $this->str($o['order_sn'] ?? null) : null;
        if (!$o) {
            $rowDegraded[] = 'bill.order.missing';
        }

        // 成本 = 成本额 + 成本模块 + 运费（含运费口径）；订单缺失时运费不可知 → null
        $costAmountCents = V6M6Caliber::toCents($p['cost_amount'] ?? null);
        $costModuleCents = V6M6Caliber::toCents($p['cost_module_amount'] ?? null);
        $postageCents = $o ? V6M6Caliber::toCents($o['pay_postage'] ?? null) : null;
        $costTotalCents = null;
        if ($costAmountCents !== null || $costModuleCents !== null) {
            if ($postageCents !== null) {
                $costTotalCents = (int)$costAmountCents + (int)$costModuleCents + (int)$postageCents;
            } else {
                $rowDegraded[] = 'bill.cost.postage_missing';
            }
        } elseif ($o) {
            $rowDegraded[] = 'bill.cost.missing';
        }

        // 三项分佣：优先 order_profit 快照列；列缺/为 null 时回落到 profit_snapshot_item 的 segment 合计
        $profitCents = V6M6Caliber::toCents($p['profit_amount'] ?? null);
        $platformCents = V6M6Caliber::toCents($p['platform_fee'] ?? null);
        $distributorCents = V6M6Caliber::toCents($p['distributor_fee'] ?? null);
        $merchantGrossCents = V6M6Caliber::toCents($p['merchant_gross'] ?? null);
        $feeSource = 'order_profit';
        $it = $items[(int)$p['profit_id']] ?? null;
        if ($it !== null) {
            if ($platformCents === null && array_key_exists('platform', $it)) {
                $platformCents = (int)$it['platform']; // snapshotItemMap 内已是整数分
                $feeSource = 'snapshot_item';
            }
            if ($distributorCents === null && array_key_exists('channel', $it)) {
                $distributorCents = (int)$it['channel'];
                $feeSource = 'snapshot_item';
            }
            if ($merchantGrossCents === null && array_key_exists('merchant', $it)) {
                $merchantGrossCents = (int)$it['merchant'];
                $feeSource = 'snapshot_item';
            }
        }
        if ($platformCents === null) {
            $rowDegraded[] = 'bill.platform_fee.missing';
        }
        if ($distributorCents === null) {
            $rowDegraded[] = 'bill.distributor_fee.missing';
        }
        if ($merchantGrossCents === null) {
            $rowDegraded[] = 'bill.merchant_gross.missing';
        }
        if ($profitCents === null) {
            $rowDegraded[] = 'bill.profit.missing';
        }

        // 线别 / 来源（fix wave 3 · S2-1）：以 profit_line 为准——
        //   两线新快照 natural → 自然单，alliance → 联盟内单（rule_mode='lines'）；
        //   旧快照 profit_line=''（旧 20/80 行 line_status 仍为 natural）→ 历史快照，绝不标「自然单」。
        $rawPl = strtolower(trim((string)($p['profit_line'] ?? '')));
        $isTwoLine = ($rawPl === 'natural' || $rawPl === 'alliance');
        $ruleModeRaw = strtolower(trim((string)($p['rule_mode'] ?? '')));
        if ($isTwoLine) {
            $ruleMode = 'lines';
            $profitLine = $rawPl;
            $lineLabel = $rawPl === 'alliance' ? '联盟内单' : '自然单';
            $lineStatus = $rawPl;
            $lineStatusText = $lineLabel;
            $source = $lineLabel;
        } else {
            // 旧快照：rule_mode 原样（new/legacy/空），profit_line 显式给空串；标签统一「历史快照」
            $ruleMode = $ruleModeRaw === 'lines' ? 'legacy' : $ruleModeRaw;
            $profitLine = '';
            $lineLabel = '历史快照';
            $lineStatus = 'history';
            $lineStatusText = '历史快照';
            $source = '历史快照';
        }

        // 状态
        $status = (int)($p['status'] ?? 1);
        $statusText = self::STATUS_TEXT[$status] ?? null;
        if ($statusText === null) {
            $statusText = '未知状态';
            $rowDegraded[] = 'bill.status.unknown';
        }
        if ((int)($p['pending_verify'] ?? 0) === 1 && (int)($p['pending_verify_handled'] ?? 0) === 0) {
            $statusText .= ' · 待核对';
        }

        $prod = $products[$orderId] ?? null;

        return [
            'order_id' => $orderId,
            'order_sn' => $orderSn,
            'pay_time' => $payTime,
            'mer_id' => (int)$p['mer_id'],
            'mer_name' => $merName,
            'product_name' => $prod['product_name'] ?? null,
            'item_count' => $prod['item_count'] ?? null,
            'pay_price_cents' => $payPriceCents,
            'pay_price' => V6M6Caliber::centsToAmount($payPriceCents),
            'cost_total_cents' => $costTotalCents,
            'cost_total' => V6M6Caliber::centsToAmount($costTotalCents),
            'profit_amount_cents' => $profitCents,
            'profit_amount' => V6M6Caliber::centsToAmount($profitCents),
            'platform_fee_cents' => $platformCents,
            'platform_fee' => V6M6Caliber::centsToAmount($platformCents),
            'distributor_fee_cents' => $distributorCents,
            'distributor_fee' => V6M6Caliber::centsToAmount($distributorCents),
            'merchant_gross_cents' => $merchantGrossCents,
            'merchant_gross' => V6M6Caliber::centsToAmount($merchantGrossCents),
            'source' => $source,
            'rule_mode' => $ruleMode,
            'rule_mode_text' => $lineLabel,
            'profit_line' => $profitLine,
            'line_status' => $lineStatus,
            'line_status_text' => $lineStatusText,
            'line_label' => $lineLabel,
            'status' => $status,
            'status_text' => $statusText,
            'fee_source' => $feeSource,
            'degraded' => array_values(array_unique($rowDegraded)),
        ];
    }

    // ==================================================================
    // 关联查询
    // ==================================================================

    private function orderMap(array $orderIds): array
    {
        $orderIds = array_values(array_unique(array_filter(array_map('intval', $orderIds))));
        if (!$orderIds) {
            return [];
        }
        try {
            $rows = Db::name(V6M6Caliber::ORDER_TABLE)->whereIn('order_id', $orderIds)
                ->field('order_id,order_sn,pay_time,pay_price,pay_postage')
                ->select()->toArray();
            $map = [];
            foreach ($rows as $r) {
                $map[(int)$r['order_id']] = $r;
            }
            return $map;
        } catch (\Throwable $e) {
            return [];
        }
    }

    private function productMap(array $orderIds): array
    {
        $orderIds = array_values(array_unique(array_filter(array_map('intval', $orderIds))));
        if (!$orderIds) {
            return [];
        }
        try {
            $items = Db::name('store_order_product')->whereIn('order_id', $orderIds)
                ->field('order_id,product_id,product_num')->select()->toArray();
            if (!$items) {
                return [];
            }
            $pids = array_values(array_unique(array_map(static fn($i) => (int)$i['product_id'], $items)));
            $names = $pids ? Db::name('store_product')->whereIn('product_id', $pids)->column('store_name', 'product_id') : [];
            $agg = [];
            foreach ($items as $it) {
                $oid = (int)$it['order_id'];
                if (!isset($agg[$oid])) {
                    $agg[$oid] = ['count' => 0, 'names' => []];
                }
                $agg[$oid]['count'] += (int)($it['product_num'] ?? 1);
                $n = (string)($names[(int)$it['product_id']] ?? '');
                if ($n !== '' && !in_array($n, $agg[$oid]['names'], true)) {
                    $agg[$oid]['names'][] = $n;
                }
            }
            $map = [];
            foreach ($agg as $oid => $a) {
                $name = $a['names'] ? ($a['names'][0] . (count($a['names']) > 1 ? ' 等' . count($a['names']) . '种' : '')) : null;
                $map[$oid] = ['item_count' => $a['count'], 'product_name' => $name];
            }
            return $map;
        } catch (\Throwable $e) {
            return [];
        }
    }

    private function merName(int $merId): ?string
    {
        try {
            $v = Db::name(V6M6Caliber::MERCHANT_TABLE)->where('mer_id', $merId)->value('mer_name');
            return $v === null || $v === '' ? null : (string)$v;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * 逐主体明细：profit_id => ['platform'=>x,'channel'=>y,'merchant'=>z]
     * 仅取 status=1（有效行）；冲正行（status=3）不计入。
     */
    private function snapshotItemMap(array $profitIds, array &$degraded, array &$degradedDetail): array
    {
        $profitIds = array_values(array_unique(array_filter(array_map('intval', $profitIds))));
        if (!$profitIds) {
            return [];
        }
        try {
            $rows = Db::name(V6M6Caliber::SNAPSHOT_ITEM_TABLE)->whereIn('profit_id', $profitIds)
                ->where('status', 1)
                ->field('profit_id,segment,amount')->select()->toArray();
            if (!$rows) {
                $degraded[] = 'bill.snapshot_item.empty';
                $degradedDetail['bill.snapshot_item.empty'] = '本页订单没有逐主体分润明细（profit_snapshot_item 无有效行）：三项分佣均取 order_profit 快照列';
                return [];
            }
            $map = [];
            foreach ($rows as $r) {
                $pid = (int)$r['profit_id'];
                $seg = (string)$r['segment'];
                if (!isset($map[$pid])) {
                    $map[$pid] = [];
                }
                // 逐主体明细同样用整数分累加（不做浮点）
                $map[$pid][$seg] = ($map[$pid][$seg] ?? 0) + (int)V6M6Caliber::toCents($r['amount']);
            }
            return $map;
        } catch (\Throwable $e) {
            $degraded[] = 'bill.snapshot_item.unavailable';
            $degradedDetail['bill.snapshot_item.unavailable'] = '逐主体明细表不可读：三项分佣全部取 order_profit 快照列';
            return [];
        }
    }

    // ==================================================================
    // 杂项
    // ==================================================================

    // ==================================================================
    // 账单汇总（GET /m6/api/bill/summary 的数据层）
    // ==================================================================
    // | 口径（本期应收 / 已结 / 待结；与列表同一数据源 eb_meishida_order_profit）：
    // |   待结 receivable(应收) = status=1 的 merchant_gross（商户毛利）合计
    // |   已结 received(已收)   = status=2 的 merchant_gross 合计
    // |   冲正 reversed         = status=3 的 merchant_gross 合计
    // |   逾期 overdue          = 待结(status=1) 中「快照生成时间 create_time 距今 > 账期」的部分
    // |   账期默认 18 天（V6M6Caliber::CREDIT_DAYS_DEFAULT），可由
    // |   eb_meishida_commission_config.config_key='m6.customer.credit_days' 覆盖。
    // |   金额：SQL 侧 ROUND(x*100) 取整分后 SUM，PHP 侧只做整数格式化 → 无浮点误差。
    // |   缺数据：null + degraded，禁止 0 兜底。
    // |   period 入参：'YYYY-MM'（整月）｜'YYYY-MM-DD~YYYY-MM-DD'（区间）｜空（默认本月）。
    // ==================================================================

    /** status 文案（与列表一致） */
    public const STATUS_KEYS = [1 => 'pending', 2 => 'settled', 3 => 'reversed'];

    /**
     * @param int   $merId 会话商户
     * @param array $params period/date_from/date_to
     * @return array{error:array}|array{data:?array,caliber:array,degraded:array}
     */
    public function summary(int $merId, array $params)
    {
        $t0 = microtime(true);
        $degraded = [];
        $degradedDetail = [];

        if ($merId <= 0) {
            $degraded[] = 'bill.scope_missing';
            return $this->summaryOk(null, null, $degraded, ['bill.scope_missing' => '会话缺少 mer_id，已拒绝查询'], $t0, []);
        }
        if (in_array($merId, V6M6Caliber::testMerchantIds(), true)) {
            $degraded[] = 'bill.test_merchant';
            return $this->summaryOk(null, null, $degraded,
                ['bill.test_merchant' => '该商户属于测试商户（test.merchant_ids），账单按口径不返回数据'], $t0, []);
        }

        // ---- period 解析（严格 400，不静默吞掉）----
        $period = $this->parsePeriod($params);
        if (isset($period['error'])) {
            return ['error' => $period['error']];
        }
        $from = $period['from'];
        $to = $period['to'];

        $testIds = V6M6Caliber::testOrderIds();
        $where = "p.mer_id = :mer AND p.is_test = 0 AND p.create_time >= :from AND p.create_time <= :to";
        $bind = ['mer' => $merId, 'from' => $from . ' 00:00:00', 'to' => $to . ' 23:59:59'];
        if ($testIds) {
            $where .= ' AND p.order_id NOT IN (' . implode(',', array_map('intval', $testIds)) . ')';
        }

        $creditDays = V6M6Caliber::creditDays();
        $cutoff = V6M6Caliber::dueCutoff($creditDays);

        try {
            $row = Db::query(
                "SELECT SUM(CASE WHEN p.status <> 3 THEN 1 ELSE 0 END) AS order_count,
                        " . $this->summaryCents('CASE WHEN p.status <> 3 THEN p.profit_amount ELSE 0 END') . " AS gross_cents,
                        " . $this->summaryCents('CASE WHEN p.status <> 3 THEN p.merchant_gross ELSE 0 END') . " AS merchant_net_cents,
                        " . $this->summaryCents('CASE WHEN p.status <> 3 THEN p.platform_fee ELSE 0 END') . " AS platform_fee_cents,
                        " . $this->summaryCents('CASE WHEN p.status <> 3 THEN p.distributor_fee ELSE 0 END') . " AS distributor_fee_cents,
                        " . $this->summaryCents('CASE WHEN p.status <> 3 THEN p.cost_amount + p.cost_module_amount + COALESCE(o.pay_postage, 0) ELSE 0 END') . " AS cost_cents,
                        " . $this->summaryCents('CASE WHEN p.status <> 3 THEN COALESCE(o.pay_price, 0) ELSE 0 END') . " AS pay_cents,
                        SUM(CASE WHEN p.status = 1 THEN CAST(ROUND(p.merchant_gross * 100) AS SIGNED) ELSE 0 END) AS pending_cents,
                        SUM(CASE WHEN p.status = 2 THEN CAST(ROUND(p.merchant_gross * 100) AS SIGNED) ELSE 0 END) AS settled_cents,
                        SUM(CASE WHEN p.status = 3 THEN CAST(ROUND(p.merchant_gross * 100) AS SIGNED) ELSE 0 END) AS reversed_cents,
                        SUM(CASE WHEN p.status = 1 AND p.create_time < '{$cutoff}'
                                 THEN CAST(ROUND(p.merchant_gross * 100) AS SIGNED) ELSE 0 END) AS overdue_cents,
                        SUM(CASE WHEN p.status = 1 AND p.create_time < '{$cutoff}' THEN 1 ELSE 0 END) AS overdue_count,
                        SUM(CASE WHEN p.status = 1 THEN 1 ELSE 0 END) AS pending_count,
                        SUM(CASE WHEN p.status = 2 THEN 1 ELSE 0 END) AS settled_count,
                        SUM(CASE WHEN p.status = 3 THEN 1 ELSE 0 END) AS reversed_count
                 FROM `eb_" . V6M6Caliber::PROFIT_TABLE . "` p
                 LEFT JOIN `eb_" . V6M6Caliber::ORDER_TABLE . "` o ON o.order_id = p.order_id
                 WHERE {$where}",
                $bind
            );
        } catch (\Throwable $e) {
            $degraded[] = 'bill.summary.unavailable';
            return $this->summaryOk($period, null, $degraded,
                ['bill.summary.unavailable' => '分润快照表不可读：' . mb_substr($e->getMessage(), 0, 120)], $t0, []);
        }
        $r = $row[0] ?? [];

        $data = [
            'period' => [
                'code' => $period['code'],
                'label' => $from . '~' . $to,
                'from' => $from,
                'to' => $to,
            ],
            'order_count' => (int)($r['order_count'] ?? 0),
            // 应收（本期待结）
            'receivable_cents' => (int)($r['pending_cents'] ?? 0),
            'receivable' => V6M6Caliber::centsToAmount((int)($r['pending_cents'] ?? 0)),
            // 已收（本期已结 / 已打款）
            'received_cents' => (int)($r['settled_cents'] ?? 0),
            'received' => V6M6Caliber::centsToAmount((int)($r['settled_cents'] ?? 0)),
            // 逾期（待结中超账期的部分）
            'overdue_cents' => (int)($r['overdue_cents'] ?? 0),
            'overdue' => V6M6Caliber::centsToAmount((int)($r['overdue_cents'] ?? 0)),
            'overdue_count' => (int)($r['overdue_count'] ?? 0),
            // 三项分佣与毛利（与列表列同名口径）
            'gross_cents' => (int)($r['gross_cents'] ?? 0),
            'gross' => V6M6Caliber::centsToAmount((int)($r['gross_cents'] ?? 0)),
            'platform_commission_cents' => (int)($r['platform_fee_cents'] ?? 0),
            'platform_commission' => V6M6Caliber::centsToAmount((int)($r['platform_fee_cents'] ?? 0)),
            'staff_commission_cents' => (int)($r['distributor_fee_cents'] ?? 0),
            'staff_commission' => V6M6Caliber::centsToAmount((int)($r['distributor_fee_cents'] ?? 0)),
            'merchant_net_cents' => (int)($r['merchant_net_cents'] ?? 0),
            'merchant_net' => V6M6Caliber::centsToAmount((int)($r['merchant_net_cents'] ?? 0)),
            'cost_total_cents' => (int)($r['cost_cents'] ?? 0),
            'cost_total' => V6M6Caliber::centsToAmount((int)($r['cost_cents'] ?? 0)),
            'pay_total_cents' => (int)($r['pay_cents'] ?? 0),
            'pay_total' => V6M6Caliber::centsToAmount((int)($r['pay_cents'] ?? 0)),
            'reversed_cents' => (int)($r['reversed_cents'] ?? 0),
            'reversed' => V6M6Caliber::centsToAmount((int)($r['reversed_cents'] ?? 0)),
            'reversed_order_count' => (int)($r['reversed_count'] ?? 0),
            'status_breakdown' => [
                'pending' => ['count' => (int)($r['pending_count'] ?? 0), 'amount' => V6M6Caliber::centsToAmount((int)($r['pending_cents'] ?? 0))],
                'settled' => ['count' => (int)($r['settled_count'] ?? 0), 'amount' => V6M6Caliber::centsToAmount((int)($r['settled_cents'] ?? 0))],
                'reversed' => ['count' => (int)($r['reversed_count'] ?? 0), 'amount' => V6M6Caliber::centsToAmount((int)($r['reversed_cents'] ?? 0))],
            ],
            'rule' => '本期口径：合计（单量/可分配利润/成本/实付/三项分佣）剔除已冲正(status=3)，冲正单单列 reversed；待结=status1 商户毛利合计；已结=status2；逾期=待结中超账期（' . $creditDays . ' 天，起算点=分润快照生成时间 create_time）的部分；成本含运费；金额含运费不含税',
        ];

        return $this->summaryOk($period, $data, $degraded, $degradedDetail, $t0, [
            'credit_days' => $creditDays,
            'due_cutoff' => $cutoff,
        ]);
    }

    /** 金额列 → 整数分（SUM 前先四舍五入到分，避免 decimal 转浮点；表达式整体加括号，保证 a+b 先算再 *100） */
    private function sumCents(string $expr): string
    {
        return 'SUM(CAST(ROUND((' . $expr . ') * 100) AS SIGNED))';
    }

    /** 金额列 → 整数分（SUM 前先四舍五入到分，避免 decimal 转浮点） */
    private function summaryCents(string $expr): string
    {
        return $this->sumCents($expr);
    }

    /**
     * period 解析：'YYYY-MM' / 'YYYY-MM-DD~YYYY-MM-DD' / 'YYYY-MM-DD' / 空（本月）
     * @return array{code?:string,from?:string,to?:string,error?:array}
     */
    private function parsePeriod(array $params): array
    {
        $period = trim((string)($params['period'] ?? ''));
        $from = trim((string)($params['date_from'] ?? ''));
        $to = trim((string)($params['date_to'] ?? ''));

        if ($period !== '') {
            if (preg_match('/^\d{4}-\d{2}$/', $period)) {
                $ts = strtotime($period . '-01');
                if ($ts === false) {
                    return ['error' => $this->paramError('period', 'period 不是合法月份（YYYY-MM）')];
                }
                return ['code' => $period, 'from' => date('Y-m-01', $ts), 'to' => date('Y-m-t', $ts)];
            }
            if (preg_match('/^(\d{4}-\d{2}-\d{2})\s*[~,]\s*(\d{4}-\d{2}-\d{2})$/', $period, $m)) {
                $from = $m[1];
                $to = $m[2];
            } elseif (preg_match('/^\d{4}-\d{2}-\d{2}$/', $period)) {
                $from = $period;
                $to = $period;
            } else {
                return ['error' => $this->paramError('period', 'period 仅支持 YYYY-MM 或 YYYY-MM-DD~YYYY-MM-DD')];
            }
        }

        foreach ([['date_from', $from], ['date_to', $to]] as [$field, $val]) {
            if ($val !== '' && !$this->isValidDate($val)) {
                return ['error' => $this->paramError($field, '日期格式须为 YYYY-MM-DD（且为真实存在的日期）')];
            }
        }
        if ($from !== '' && $to !== '' && strcmp($from, $to) > 0) {
            return ['error' => $this->paramError('date_from', 'date_from 不得晚于 date_to')];
        }
        if ($from === '' && $to === '') {
            return ['code' => date('Y-m'), 'from' => date('Y-m-01'), 'to' => date('Y-m-t')];
        }
        if ($from === '') {
            $from = date('Y-m-01', strtotime($to));
        }
        if ($to === '') {
            $to = date('Y-m-t', strtotime($from));
        }
        $code = substr($from, 0, 7) === substr($to, 0, 7) ? substr($from, 0, 7) : ($from . '~' . $to);
        return ['code' => $code, 'from' => $from, 'to' => $to];
    }

    private function summaryOk(?array $period, ?array $data, array $degraded, array $degradedDetail, float $t0, array $more): array
    {
        return [
            'data' => $data,
            'caliber' => $this->meta($t0, [], $degraded, $degradedDetail, array_merge([
                'period' => $period,
                'amount_unit' => '出参 *_cents 为整数分；不带 _cents 的为两位小数字符串（仅展示）',
                'summary_rule' => '合计（单量/可分配利润/成本/实付/三项分佣）剔除已冲正(status=3)，冲正单单列 reversed/status_breakdown.reversed；本期应收=status1 待结商户毛利；已收=status2 已结；逾期=待结中超账期（起算点=分润快照生成时间 create_time）；成本含运费',
            ], $more)),
            'degraded' => array_values(array_unique($degraded)),
        ];
    }

    /** 严格日期校验：格式 YYYY-MM-DD 且为真实存在的日期（2026-13-01 / 2026-02-30 一律拒） */
    private function isValidDate(string $v): bool
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m)) {
            return false;
        }
        return checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
    }

    private function paramError(string $field, string $message): array
    {
        return ['status' => 400, 'code' => 'PARAM_INVALID', 'field' => $field, 'msg' => $message];
    }

    private function str($v): ?string
    {
        if ($v === null) {
            return null;
        }
        $s = (string)$v;
        return $s === '' ? null : $s;
    }

    private function ts($v): ?string
    {
        if ($v === null || $v === '' || $v === '0000-00-00 00:00:00') {
            return null;
        }
        return (string)$v;
    }

    private function meta(float $t0, array $extra, array $degraded, array $degradedDetail, array $more): array
    {
        $meta = [
            'caliber' => V6M6Caliber::CALIBER_VERSION,
            'timezone' => V6M6Caliber::TZ,
            'amount_rule' => '含运费不含税；两位小数；千分位由前端处理',
            'amount_unit' => '出参 *_cents 为整数分（建议前端用整数做计算）；不带 _cents 的金额字段为两位小数字符串（仅展示）；后端不做浮点运算',
            'date_filter_field' => 'order_profit.create_time（快照生成时间，与既有 /mer/meishida/profit-line/bill/lst 一致）',
            'degraded' => array_values(array_unique($degraded)),
            'degraded_detail' => $degradedDetail,
            'server_time' => V6M6Caliber::now(),
            'took_ms' => round((microtime(true) - $t0) * 1000, 2),
        ];
        return array_merge($meta, $extra, $more);
    }
}
