<?php
// +----------------------------------------------------------------------
// | 每食达 V4.1 合作线：账单与对账（8列口径）· 待核对 · 申诉 · 职人只读
// | 读模型只读 order_profit 快照（不按当前线重算）；默认排除测试单；月/日按快照结算时间
// | 平台/商户同构：平台可筛选商户、可导出；商户强制本店、强制排除测试单
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\facade\Db;

class ProfitLineBillRepository
{
    /** @var ProfitLineRepository */
    private $repo;
    /** @var ProfitLineOrderSettle */
    private $settle;

    public function __construct(?ProfitLineRepository $repo = null, ?ProfitLineOrderSettle $settle = null)
    {
        $this->repo = $repo ?: new ProfitLineRepository();
        $this->settle = $settle ?: new ProfitLineOrderSettle($this->repo);
    }

    public const STATUS_TEXT = [1 => '待结算', 2 => '已结算', 3 => '已冲正'];
    public const RULE_MODE_TEXT = ['lines' => '两线', 'new' => '历史快照', 'legacy' => '历史快照'];

    // ==================================================================
    // 基础查询（快照）
    // ==================================================================

    /**
     * 按筛选取快照行（V4 快照：rule_mode in legacy/new）
     * @param array $scope ['merchant_scope'=>bool,'mer_id'=>int,'can_include_test'=>bool]
     */
    private function baseQuery(array $filters, array $scope)
    {
        $q = Db::name(ProfitLineRepository::ORDER_PROFIT)->alias('p')
            ->whereIn('p.rule_mode', ['legacy', 'new', 'lines']);
        $merchantScope = !empty($scope['merchant_scope']);
        if ($merchantScope) {
            $q->where('p.mer_id', (int)$scope['mer_id']);
        } elseif (!empty($filters['mer_id'])) {
            $q->where('p.mer_id', (int)$filters['mer_id']);
        }
        $includeTest = !empty($filters['include_test']) && !empty($scope['can_include_test']);
        if (!$includeTest) {
            $q->where('p.is_test', 0);
        }
        $this->applyDateFilters($q, $filters);
        $this->applyStatusFilter($q, $filters);
        return [$q, $includeTest];
    }

    private function applyDateFilters($q, array $filters): void
    {
        if (!empty($filters['month']) && preg_match('/^\d{4}-\d{2}$/', (string)$filters['month'])) {
            $m = (string)$filters['month'];
            $start = $m . '-01 00:00:00';
            $end = date('Y-m-t 23:59:59', strtotime($start));
            $q->where('p.create_time', '>=', $start)->where('p.create_time', '<=', $end);
        }
        if (!empty($filters['start_date'])) {
            $q->where('p.create_time', '>=', $filters['start_date'] . ' 00:00:00');
        }
        if (!empty($filters['end_date'])) {
            $q->where('p.create_time', '<=', $filters['end_date'] . ' 23:59:59');
        }
    }

    private function applyStatusFilter($q, array $filters): void
    {
        $status = (string)($filters['status'] ?? 'all');
        if ($status === 'pending') {
            $q->where('p.status', 1);
        } elseif ($status === 'settled') {
            $q->where('p.status', 2);
        } elseif ($status === 'reversed') {
            $q->where('p.status', 3);
        } elseif ($status === 'pending_verify') {
            $q->where('p.pending_verify', 1)->where('p.pending_verify_handled', 0);
        }
        $source = (string)($filters['source'] ?? 'all');
        if ($source === 'line') {
            $q->where(function ($w) {
                $w->where('p.rule_mode', 'new')->where('p.line_status', ProfitLineRules::LINE_STATUS_MATCHED);
            });
        } elseif ($source === 'natural') {
            $q->where(function ($w) {
                $w->where('p.rule_mode', 'lines')->where('p.line_status', ProfitLineRules::LINE_STATUS_NATURAL)
                    ->whereOr(function ($w2) {
                        $w2->where('p.rule_mode', 'new')->where('p.line_status', ProfitLineRules::LINE_STATUS_NATURAL);
                    });
            });
        } elseif ($source === 'alliance') {
            $q->where('p.profit_line', 'alliance');
        } elseif ($source === 'legacy') {
            $q->where('p.rule_mode', 'legacy')->where('p.line_status', ProfitLineRules::LINE_STATUS_LEGACY_SALESMAN);
        } elseif ($source === 'legacy_natural') {
            $q->where('p.rule_mode', 'legacy')->where('p.line_status', ProfitLineRules::LINE_STATUS_LEGACY_NATURAL);
        } elseif ($source === 'pending_verify') {
            $q->where('p.pending_verify', 1)->where('p.pending_verify_handled', 0);
        }
    }

    /** 订单信息（订单号/支付时间/商品/件数/实付/邮费） */
    private function orderInfoMap(array $orderIds): array
    {
        $orderIds = array_values(array_unique(array_filter(array_map('intval', $orderIds))));
        $map = [];
        if (!$orderIds) {
            return $map;
        }
        try {
            foreach (Db::name('store_order')->whereIn('order_id', $orderIds)->select()->toArray() as $o) {
                $map[(int)$o['order_id']] = [
                    'order_sn' => (string)($o['order_sn'] ?? ''),
                    'pay_time' => $o['pay_time'] ?? null,
                    'pay_price' => round((float)($o['pay_price'] ?? 0), 2),
                    'pay_postage' => round((float)($o['pay_postage'] ?? 0), 2),
                ];
            }
        } catch (\Throwable $e) {
            // 订单表不可用：留空，明细以快照为准
        }
        try {
            $items = Db::name('store_order_product')->whereIn('order_id', $orderIds)->select()->toArray();
            $pids = array_values(array_unique(array_map(function ($i) {
                return (int)$i['product_id'];
            }, $items)));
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
            foreach ($agg as $oid => $a) {
                if (!isset($map[$oid])) {
                    $map[$oid] = ['order_sn' => '', 'pay_time' => null, 'pay_price' => 0.0, 'pay_postage' => 0.0];
                }
                $map[$oid]['item_count'] = $a['count'];
                $map[$oid]['product_name'] = $a['names'] ? ($a['names'][0] . (count($a['names']) > 1 ? ' 等' . count($a['names']) . '种' : '')) : '';
            }
        } catch (\Throwable $e) {
            // 商品表不可用忽略
        }
        return $map;
    }

    private function merNameMap(array $merIds): array
    {
        $merIds = array_values(array_unique(array_filter(array_map('intval', $merIds))));
        if (!$merIds) {
            return [];
        }
        try {
            return Db::name('merchant')->whereIn('mer_id', $merIds)->column('mer_name', 'mer_id');
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** 快照行 → BillRow（8 列口径） */
    private function toBillRow(array $p, array $orderInfo, array $merNames, bool $includeTest): array
    {
        $source = ProfitLineRules::sourceInfo($p);
        $oid = (int)$p['order_id'];
        $oi = $orderInfo[$oid] ?? ['order_sn' => '', 'pay_time' => null, 'pay_price' => 0.0, 'pay_postage' => 0.0, 'item_count' => 1, 'product_name' => ''];
        $gross = ProfitLineRules::money($p['profit_amount'] ?? 0);
        $pRate = ProfitLineRules::rateNum($p['platform_rate'] ?? 0);
        $dRate = ProfitLineRules::rateNum($p['distributor_rate'] ?? 0);
        $pFee = ProfitLineRules::money($p['platform_fee'] ?? 0);
        $dFee = ProfitLineRules::money($p['distributor_fee'] ?? 0);
        $mGross = ProfitLineRules::money($p['merchant_gross'] ?? 0);
        $cost = ProfitLineRules::money($p['cost_amount'] ?? 0);
        $costModule = ProfitLineRules::money($p['cost_module_amount'] ?? 0);
        $postage = ProfitLineRules::money($oi['pay_postage'] ?? 0);
        $costTotal = round($cost + $costModule + $postage, 2);
        $status = (int)($p['status'] ?? 1);
        $pending = (int)($p['pending_verify'] ?? 0);
        $handled = (int)($p['pending_verify_handled'] ?? 0);
        $pendingOpen = $pending === 1 && $handled === 0;
        $statusText = self::STATUS_TEXT[$status] ?? '待结算';
        if ($pendingOpen) {
            $statusText .= ' · 待核对';
        }
        if ((int)($p['is_test'] ?? 0) === 1) {
            $statusText = '测试单 · ' . $statusText;
        }
        $formula = '每单毛利 ' . ProfitLineRules::moneyText($gross) . '；平台分润佣金 ' . ProfitLineRules::moneyText($gross) . '×'
            . ProfitLineRules::rateText($pRate) . '%=' . ProfitLineRules::moneyText($pFee) . '；分销职人佣金 '
            . ProfitLineRules::moneyText($gross) . '×' . ProfitLineRules::rateText($dRate) . '%=' . ProfitLineRules::moneyText($dFee)
            . '；商户毛利 ' . ProfitLineRules::moneyText($gross) . '−' . ProfitLineRules::moneyText($pFee) . '−'
            . ProfitLineRules::moneyText($dFee) . '=' . ProfitLineRules::moneyText($mGross);
        return [
            'order_id' => $oid,
            'order_sn' => (string)($oi['order_sn'] ?? ''),
            'pay_time' => $oi['pay_time'] ?? null,
            'mer_id' => (int)$p['mer_id'],
            'mer_name' => (string)($merNames[(int)$p['mer_id']] ?? ''),
            'product_name' => (string)($oi['product_name'] ?? ''),
            'item_count' => (int)($oi['item_count'] ?? 1),
            'pay_price' => ProfitLineRules::money($oi['pay_price'] ?? 0),
            'postage' => $postage,
            'settle_amount' => ProfitLineRules::money($p['settle_amount'] ?? 0),
            'cost_amount' => $cost,
            'cost_module_amount' => $costModule,
            'cost_total' => $costTotal,
            'profit_amount' => $gross,
            'platform_rate' => $pRate,
            'platform_fee' => $pFee,
            'distributor_rate' => $dRate,
            'distributor_fee' => $dFee,
            'line_id' => (int)($p['line_id'] ?? 0),
            'line_status' => (string)($p['line_status'] ?? ''),
            'line_source_type' => $source['type'],
            'line_source_text' => $source['text'],
            'merchant_rate' => ProfitLineRules::rateNum($p['merchant_rate'] ?? 0),
            'merchant_gross' => $mGross,
            'rule_mode' => (string)($p['rule_mode'] ?? ''),
            'rule_mode_text' => ((string)($p['rule_mode'] ?? '') === 'lines')
                ? (((string)($p['profit_line'] ?? '') === 'alliance') ? '联盟内单' : '自然单')
                : (self::RULE_MODE_TEXT[$p['rule_mode'] ?? ''] ?? '历史快照'),
            'profit_line' => (string)($p['profit_line'] ?? ''),
            'distributor_uid' => (int)($p['distributor_uid'] ?? 0),
            'distributor_name' => (string)($p['distributor_name'] ?? ''),
            'status' => $status,
            'status_text' => $statusText,
            'pending_verify' => $pending,
            'pending_verify_handled' => $handled,
            'pending_verify_reason' => (string)($p['pending_verify_reason'] ?? ''),
            'pending_verify_reason_text' => ProfitLineRules::PENDING_REASON_TEXT[$p['pending_verify_reason'] ?? ''] ?? '',
            'is_test' => (int)($p['is_test'] ?? 0),
            'calc_version' => (string)($p['calc_version'] ?? ''),
            'formula' => $formula,
            'create_time' => $p['create_time'] ?? null,
            '_raw' => $p,
            '_order_info' => $oi,
        ];
    }

    /**
     * 取筛选后的全部 BillRow（供 list/summary/export 复用）
     * @return array{rows:array, test_hidden:bool, include_test:bool}
     */
    private function fetchBillRows(array $filters, array $scope): array
    {
        [$q, $includeTest] = $this->baseQuery($filters, $scope);
        $rows = $q->order('p.order_id desc')->select()->toArray();
        $orderIds = array_map(function ($r) {
            return (int)$r['order_id'];
        }, $rows);
        $merIds = array_map(function ($r) {
            return (int)$r['mer_id'];
        }, $rows);
        $orderInfo = $this->orderInfoMap($orderIds);
        $merNames = $this->merNameMap($merIds);
        $out = [];
        $keyword = trim((string)($filters['keyword'] ?? ''));
        foreach ($rows as $p) {
            $row = $this->toBillRow($p, $orderInfo, $merNames, $includeTest);
            if ($keyword !== '') {
                $hit = mb_strpos($row['order_sn'], $keyword) !== false
                    || mb_strpos($row['mer_name'], $keyword) !== false
                    || mb_strpos($row['product_name'], $keyword) !== false
                    || (string)$row['order_id'] === $keyword;
                if (!$hit) {
                    continue;
                }
            }
            $out[] = $row;
        }
        // 是否存在被隐藏的测试单（提示用）
        $testHidden = false;
        if (!$includeTest) {
            try {
                $tq = Db::name(ProfitLineRepository::ORDER_PROFIT)->alias('p')->whereIn('p.rule_mode', ['legacy', 'new', 'lines'])->where('p.is_test', 1);
                if (!empty($scope['merchant_scope'])) {
                    $tq->where('p.mer_id', (int)$scope['mer_id']);
                } elseif (!empty($filters['mer_id'])) {
                    $tq->where('p.mer_id', (int)$filters['mer_id']);
                }
                $testHidden = $tq->count() > 0;
            } catch (\Throwable $e) {
                $testHidden = false;
            }
        }
        return ['rows' => $out, 'test_hidden' => $testHidden, 'include_test' => $includeTest];
    }

    // ==================================================================
    // 平台/商户账单
    // ==================================================================

    public function billLst(array $filters, array $scope, int $page = 1, int $limit = 20): array
    {
        $page = max(1, $page);
        $limit = max(1, min(100, $limit));
        $res = $this->fetchBillRows($filters, $scope);
        $rows = $res['rows'];
        $count = count($rows);
        $slice = array_slice($rows, ($page - 1) * $limit, $limit);
        foreach ($slice as &$r) {
            unset($r['_raw'], $r['_order_info']);
        }
        unset($r);
        return [
            'list' => $slice,
            'count' => $count,
            'page' => $page,
            'limit' => $limit,
            'test_hidden' => $res['test_hidden'],
            'include_test' => $res['include_test'],
        ];
    }

    public function billSummary(array $filters, array $scope): array
    {
        $res = $this->fetchBillRows($filters, $scope);
        $rows = $res['rows'];
        $sum = [
            'month' => (string)($filters['month'] ?? date('Y-m')),
            'order_count' => 0,
            'pay_total' => 0.0,
            'cost_total' => 0.0,
            'profit_total' => 0.0,
            'platform_fee_total' => 0.0,
            'distributor_fee_total' => 0.0,
            'merchant_gross_total' => 0.0,
            'reversal_count' => 0,
            'reversal_profit_total' => 0.0,
            'pending_verify_count' => 0,
            'test_hidden' => $res['test_hidden'],
            'include_test' => $res['include_test'],
        ];
        $byLine = [];
        $byDay = [];
        foreach ($rows as $r) {
            $sum['order_count']++;
            $sum['pay_total'] += $r['pay_price'];
            $sum['cost_total'] += $r['cost_total'];
            $sum['profit_total'] += $r['profit_amount'];
            $sum['platform_fee_total'] += $r['platform_fee'];
            $sum['distributor_fee_total'] += $r['distributor_fee'];
            $sum['merchant_gross_total'] += $r['merchant_gross'];
            if ($r['status'] === 3) {
                $sum['reversal_count']++;
                $sum['reversal_profit_total'] += $r['profit_amount'];
            }
            if ($r['pending_verify'] === 1 && $r['pending_verify_handled'] === 0) {
                $sum['pending_verify_count']++;
            }
            $lk = $r['line_source_type'] . '|' . $r['line_id'] . '|' . $r['distributor_uid'] . '|' . $r['distributor_rate'];
            if (!isset($byLine[$lk])) {
                $byLine[$lk] = [
                    'line_id' => $r['line_id'],
                    'distributor_uid' => $r['distributor_uid'],
                    'distributor_name' => $r['distributor_name'],
                    'line_source_type' => $r['line_source_type'],
                    'source_text' => $r['line_source_text'],
                    'platform_rate' => $r['platform_rate'],
                    'distributor_rate' => $r['distributor_rate'],
                    'order_count' => 0,
                    'profit_total' => 0.0,
                    'platform_fee_total' => 0.0,
                    'distributor_fee_total' => 0.0,
                    'merchant_gross_total' => 0.0,
                ];
            }
            $byLine[$lk]['order_count']++;
            $byLine[$lk]['profit_total'] += $r['profit_amount'];
            $byLine[$lk]['platform_fee_total'] += $r['platform_fee'];
            $byLine[$lk]['distributor_fee_total'] += $r['distributor_fee'];
            $byLine[$lk]['merchant_gross_total'] += $r['merchant_gross'];
            $dk = substr((string)$r['create_time'], 0, 10);
            if (!isset($byDay[$dk])) {
                $byDay[$dk] = ['date' => $dk, 'order_count' => 0, 'profit_total' => 0.0, 'platform_fee_total' => 0.0, 'distributor_fee_total' => 0.0, 'merchant_gross_total' => 0.0];
            }
            $byDay[$dk]['order_count']++;
            $byDay[$dk]['profit_total'] += $r['profit_amount'];
            $byDay[$dk]['platform_fee_total'] += $r['platform_fee'];
            $byDay[$dk]['distributor_fee_total'] += $r['distributor_fee'];
            $byDay[$dk]['merchant_gross_total'] += $r['merchant_gross'];
        }
        foreach (['pay_total', 'cost_total', 'profit_total', 'platform_fee_total', 'distributor_fee_total', 'merchant_gross_total', 'reversal_profit_total'] as $k) {
            $sum[$k] = round($sum[$k], 2);
        }
        $lineOut = [];
        foreach ($byLine as $l) {
            foreach (['profit_total', 'platform_fee_total', 'distributor_fee_total', 'merchant_gross_total'] as $k) {
                $l[$k] = round($l[$k], 2);
            }
            $lineOut[] = $l;
        }
        usort($lineOut, function ($a, $b) {
            return $a['line_id'] <=> $b['line_id'];
        });
        $dayOut = [];
        foreach ($byDay as $d) {
            foreach (['profit_total', 'platform_fee_total', 'distributor_fee_total', 'merchant_gross_total'] as $k) {
                $d[$k] = round($d[$k], 2);
            }
            $dayOut[] = $d;
        }
        usort($dayOut, function ($a, $b) {
            return strcmp($a['date'], $b['date']);
        });
        $sum['by_line'] = $lineOut;
        $sum['by_day'] = $dayOut;
        return $sum;
    }

    public function billDetail(int $orderId, array $scope): array
    {
        if ($orderId <= 0) {
            throw ProfitLineException::fail('V4_PARAM_INVALID', '缺少 order_id', 400, [], 'order_id');
        }
        $q = Db::name(ProfitLineRepository::ORDER_PROFIT)->where('order_id', $orderId)->whereIn('rule_mode', ['legacy', 'new', 'lines']);
        if (!empty($scope['merchant_scope'])) {
            $q->where('mer_id', (int)$scope['mer_id']);
        }
        $p = $q->find();
        if (!$p) {
            throw ProfitLineException::fail('V4_NOT_FOUND', '账单不存在或无权查看', 404);
        }
        if ((int)$p['is_test'] === 1 && empty($scope['can_include_test'])) {
            throw ProfitLineException::fail('V4_NOT_FOUND', '账单不存在或无权查看', 404);
        }
        $orderInfo = $this->orderInfoMap([$orderId]);
        $merNames = $this->merNameMap([(int)$p['mer_id']]);
        $row = $this->toBillRow($p, $orderInfo, $merNames, !empty($scope['can_include_test']));
        $raw = $row['_raw'];
        unset($row['_raw'], $row['_order_info']);
        $snapshot = $this->settle->normalizeSnapshot($raw);
        $snapshot['distribute_json'] = $this->repo->decodeJson($raw['distribute_json'] ?? '');
        $snapshot['rule_snapshot_json'] = $this->repo->decodeJson($raw['rule_snapshot_json'] ?? '');
        $snapshot['order_sn'] = $row['order_sn'];
        $snapshot['pay_time'] = $row['pay_time'];
        $snapshot['mer_name'] = $row['mer_name'];
        $snapshot['product_name'] = $row['product_name'];
        $snapshot['pay_price'] = $row['pay_price'];
        $snapshot['postage'] = $row['postage'];
        $line = [
            'line_id' => (int)$raw['line_id'],
            'distributor_uid' => (int)$raw['distributor_uid'],
            'distributor_name' => (string)$raw['distributor_name'],
            'line_status' => (string)$raw['line_status'],
            'platform_rate' => $row['platform_rate'],
            'distributor_rate' => $row['distributor_rate'],
            'merchant_rate' => $row['merchant_rate'],
        ];
        $change = null;
        $changeId = 0;
        if (!empty($snapshot['rule_snapshot_json']['line']['effective_change_id'])) {
            $changeId = (int)$snapshot['rule_snapshot_json']['line']['effective_change_id'];
        } elseif (!empty($snapshot['rule_snapshot_json']['plan']['effective_change_id'])) {
            $changeId = (int)$snapshot['rule_snapshot_json']['plan']['effective_change_id'];
        }
        if ($changeId > 0) {
            $ch = Db::name(ProfitLineRepository::CHANGE)->where('change_id', $changeId)->find();
            if ($ch) {
                $change = $this->repo->changeSummaryRow($ch);
            }
        }
        $appeal = null;
        try {
            $ap = Db::name(ProfitLineRepository::APPEAL)->where('order_id', $orderId)->where('mer_id', (int)$p['mer_id'])
                ->order('appeal_id desc')->find();
            if ($ap) {
                $appeal = $this->normalizeAppeal($ap);
            }
        } catch (\Throwable $e) {
            $appeal = null;
        }
        return [
            'bill' => $row,
            'snapshot' => $snapshot,
            'line' => $line,
            'change' => $change,
            'appeal' => $appeal,
        ];
    }

    public const EXPORT_HEADERS = [
        '订单号', '支付时间', '商户ID', '商户', '商品', '实付', '成本', '每单毛利',
        '平台分润佣金', '平台分润佣金比例%', '分销职人佣金', '分销职人佣金比例%', '分销职人来源',
        '商户毛利', '商户毛利比例%', '规则模式', '状态', '待核对说明',
    ];

    /** 导出（CSV 文本；含 BOM；防公式注入；超出上限抛 V4_EXPORT_TOO_LARGE） */
    public function billExportCsv(array $filters, array $scope): array
    {
        $res = $this->fetchBillRows($filters, $scope);
        $rows = $res['rows'];
        if (count($rows) > 5000) {
            throw ProfitLineException::fail('V4_EXPORT_TOO_LARGE', '导出超过 5000 行，请缩小筛选范围', 400, ['count' => count($rows)]);
        }
        $lines = [];
        $lines[] = $this->csvLine(self::EXPORT_HEADERS);
        foreach ($rows as $r) {
            $state = $r['status_text'];
            if ($r['pending_verify'] === 1 && $r['pending_verify_handled'] === 0 && $r['pending_verify_reason_text'] !== '') {
                $state .= '（' . $r['pending_verify_reason_text'] . '）';
            }
            $lines[] = $this->csvLine([
                $r['order_sn'] !== '' ? $r['order_sn'] : (string)$r['order_id'],
                (string)($r['pay_time'] ?? ''),
                (string)$r['mer_id'],
                $r['mer_name'],
                $r['product_name'],
                ProfitLineRules::moneyText($r['pay_price']),
                ProfitLineRules::moneyText($r['cost_total']),
                ProfitLineRules::moneyText($r['profit_amount']),
                ProfitLineRules::moneyText($r['platform_fee']),
                ProfitLineRules::rateText($r['platform_rate']),
                ProfitLineRules::moneyText($r['distributor_fee']),
                ProfitLineRules::rateText($r['distributor_rate']),
                $r['line_source_text'],
                ProfitLineRules::moneyText($r['merchant_gross']),
                ProfitLineRules::rateText($r['merchant_rate']),
                $r['rule_mode_text'],
                $state,
                $r['pending_verify_reason_text'],
            ]);
        }
        return [
            'csv' => "\xEF\xBB\xBF" . implode("\r\n", $lines) . "\r\n",
            'count' => count($rows),
            'file_name' => 'profit-bill-' . date('Ymd-His') . '.csv',
            'test_hidden' => $res['test_hidden'],
        ];
    }

    private function csvLine(array $vals): string
    {
        $out = [];
        foreach ($vals as $v) {
            $s = (string)$v;
            if ($s !== '' && in_array($s[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
                $s = "'" . $s;
            }
            $s = str_replace('"', '""', $s);
            $out[] = '"' . $s . '"';
        }
        return implode(',', $out);
    }

    // ==================================================================
    // 待核对
    // ==================================================================

    public function pendingLst(array $filters, array $admin, int $page = 1, int $limit = 20): array
    {
        ProfitLineAuth::assertAdmin($admin, 'pendingLst');
        $page = max(1, $page);
        $limit = max(1, min(100, $limit));
        $q = Db::name(ProfitLineRepository::ORDER_PROFIT)->alias('p')->whereIn('p.rule_mode', ['legacy', 'new', 'lines'])
            ->where('p.pending_verify', 1)->where('p.is_test', 0);
        if (!empty($filters['mer_id'])) {
            $q->where('p.mer_id', (int)$filters['mer_id']);
        }
        $reason = (string)($filters['reason'] ?? 'all');
        if ($reason !== 'all' && $reason !== '') {
            $q->where('p.pending_verify_reason', $reason);
        }
        $handled = $filters['handled'] ?? 0;
        if ((string)$handled === '0') {
            $q->where('p.pending_verify_handled', 0);
        } elseif ((string)$handled === '1') {
            $q->where('p.pending_verify_handled', 1);
        }
        if (!empty($filters['month']) && preg_match('/^\d{4}-\d{2}$/', (string)$filters['month'])) {
            $m = (string)$filters['month'];
            $q->where('p.create_time', '>=', $m . '-01 00:00:00')->where('p.create_time', '<=', date('Y-m-t 23:59:59', strtotime($m . '-01')));
        }
        $count = (int)(clone $q)->count();
        $rows = $q->order('p.order_id desc')->page($page, $limit)->select()->toArray();
        $orderIds = array_map(function ($r) {
            return (int)$r['order_id'];
        }, $rows);
        $merIds = array_map(function ($r) {
            return (int)$r['mer_id'];
        }, $rows);
        $orderInfo = $this->orderInfoMap($orderIds);
        $merNames = $this->merNameMap($merIds);
        $adminNames = [];
        try {
            $adminIds = array_values(array_unique(array_filter(array_map(function ($r) {
                return (int)$r['pending_verify_handled_by'];
            }, $rows))));
            if ($adminIds) {
                $adminNames = Db::name('system_admin')->whereIn('admin_id', $adminIds)->column('account', 'admin_id');
            }
        } catch (\Throwable $e) {
            $adminNames = [];
        }
        $list = [];
        foreach ($rows as $p) {
            $source = ProfitLineRules::sourceInfo($p);
            $oi = $orderInfo[(int)$p['order_id']] ?? [];
            $list[] = [
                'order_id' => (int)$p['order_id'],
                'order_sn' => (string)($oi['order_sn'] ?? ''),
                'mer_id' => (int)$p['mer_id'],
                'mer_name' => (string)($merNames[(int)$p['mer_id']] ?? ''),
                'pay_time' => $oi['pay_time'] ?? null,
                'distributor_uid' => (int)$p['distributor_uid'],
                'distributor_name' => (string)$p['distributor_name'],
                'distributor_attr_source' => (string)$p['distributor_attr_source'],
                'line_status' => (string)$p['line_status'],
                'line_source_text' => $source['text'],
                'platform_fee' => ProfitLineRules::money($p['platform_fee']),
                'distributor_fee' => ProfitLineRules::money($p['distributor_fee']),
                'merchant_gross' => ProfitLineRules::money($p['merchant_gross']),
                'profit_amount' => ProfitLineRules::money($p['profit_amount']),
                'platform_rate' => ProfitLineRules::rateNum($p['platform_rate']),
                'distributor_rate' => ProfitLineRules::rateNum($p['distributor_rate']),
                'merchant_rate' => ProfitLineRules::rateNum($p['merchant_rate']),
                'pending_verify_reason' => (string)$p['pending_verify_reason'],
                'pending_verify_reason_text' => ProfitLineRules::PENDING_REASON_TEXT[$p['pending_verify_reason'] ?? ''] ?? '',
                'pending_verify_handled' => (int)$p['pending_verify_handled'],
                'pending_verify_action' => (string)$p['pending_verify_action'],
                'pending_verify_remark' => (string)$p['pending_verify_remark'],
                'handled_by_name' => (string)($adminNames[(int)$p['pending_verify_handled_by']] ?? ''),
                'handled_at' => $p['pending_verify_handled_at'] ?? null,
                'create_time' => $p['create_time'] ?? null,
            ];
        }
        $counts = ['line_missing' => 0, 'distributor_not_bound' => 0, 'negative_profit' => 0];
        try {
            $cq = Db::name(ProfitLineRepository::ORDER_PROFIT)->whereIn('rule_mode', ['legacy', 'new', 'lines'])
                ->where('pending_verify', 1)->where('pending_verify_handled', 0)->where('is_test', 0);
            if (!empty($filters['mer_id'])) {
                $cq->where('mer_id', (int)$filters['mer_id']);
            }
            foreach ($cq->field('pending_verify_reason')->select()->toArray() as $c) {
                $rs = (string)$c['pending_verify_reason'];
                if (isset($counts[$rs])) {
                    $counts[$rs]++;
                }
            }
        } catch (\Throwable $e) {
            // ignore
        }
        return ['list' => $list, 'count' => $count, 'page' => $page, 'limit' => $limit, 'counts' => $counts];
    }

    /** POST pending/handle（确认按自然单 / 忽略；幂等） */
    public function pendingHandle(array $params, array $admin): array
    {
        ProfitLineAuth::assertAdmin($admin, 'pendingHandle');
        $orderId = (int)($params['order_id'] ?? 0);
        $action = (string)($params['action'] ?? '');
        $remark = mb_substr(trim((string)($params['remark'] ?? '')), 0, 255);
        if ($orderId <= 0) {
            throw ProfitLineException::fail('V4_PARAM_INVALID', '缺少 order_id', 400, [], 'order_id');
        }
        if (!in_array($action, ['confirm', 'ignore'], true)) {
            throw ProfitLineException::fail('V4_PARAM_INVALID', 'action 只能为 confirm（确认按自然单）或 ignore（忽略）', 400, [], 'action');
        }
        $row = Db::name(ProfitLineRepository::ORDER_PROFIT)->where('order_id', $orderId)->whereIn('rule_mode', ['legacy', 'new', 'lines'])->find();
        if (!$row) {
            throw ProfitLineException::fail('V4_PENDING_NOT_FOUND', '待核对订单不存在', 404, ['order_id' => $orderId]);
        }
        if ((int)$row['pending_verify'] !== 1) {
            throw ProfitLineException::fail('V4_PENDING_NOT_FOUND', '该订单不在待核对状态', 404, ['order_id' => $orderId]);
        }
        if ((int)$row['pending_verify_handled'] === 1) {
            return [
                'order_id' => $orderId,
                'action' => (string)$row['pending_verify_action'],
                'remark' => (string)$row['pending_verify_remark'],
                'handled_by' => (int)$row['pending_verify_handled_by'],
                'handled_at' => $row['pending_verify_handled_at'] ?? null,
                'idempotent' => true,
            ];
        }
        $now = ProfitLineRules::now();
        $affected = Db::name(ProfitLineRepository::ORDER_PROFIT)->where('order_id', $orderId)->where('pending_verify', 1)
            ->where('pending_verify_handled', 0)->update([
                'pending_verify_handled' => 1,
                'pending_verify_handled_by' => (int)$admin['admin_id'],
                'pending_verify_handled_at' => $now,
                'pending_verify_action' => $action,
                'pending_verify_remark' => $remark,
                'update_time' => $now,
            ]);
        if ($affected !== 1) {
            $row2 = Db::name(ProfitLineRepository::ORDER_PROFIT)->where('order_id', $orderId)->find();
            return [
                'order_id' => $orderId,
                'action' => (string)($row2['pending_verify_action'] ?? $action),
                'remark' => (string)($row2['pending_verify_remark'] ?? ''),
                'handled_by' => (int)($row2['pending_verify_handled_by'] ?? 0),
                'handled_at' => $row2['pending_verify_handled_at'] ?? null,
                'idempotent' => true,
            ];
        }
        try {
            Db::name(ProfitLineRepository::LOG)->insert([
                'mer_id' => (int)$row['mer_id'],
                'change_id' => 0,
                'order_id' => $orderId,
                'action' => 'pending_handle',
                'actor_type' => 'admin',
                'actor_id' => (int)$admin['admin_id'],
                'actor_name' => (string)$admin['account'],
                'actor_role' => ProfitLineAuth::adminRole($admin),
                'detail_json' => $this->repo->encodeJson(['action' => $action, 'remark' => $remark, 'reason' => $row['pending_verify_reason']]),
                'ip' => '',
                'create_time' => $now,
            ]);
        } catch (\Throwable $e) {
            // 留痕失败不影响处理结果
        }
        return [
            'order_id' => $orderId,
            'action' => $action,
            'remark' => $remark,
            'handled_by' => (int)$admin['admin_id'],
            'handled_at' => $now,
            'idempotent' => false,
        ];
    }

    // ==================================================================
    // 申诉（P1 最小落库 + 列表 + 回复）
    // ==================================================================

    private function normalizeAppeal(array $r, array $merNames = [], array $orderSns = []): array
    {
        return [
            'appeal_id' => (int)$r['appeal_id'],
            'mer_id' => (int)$r['mer_id'],
            'mer_name' => (string)($merNames[(int)$r['mer_id']] ?? ''),
            'order_id' => (int)$r['order_id'],
            'order_sn' => (string)($orderSns[(int)$r['order_id']] ?? ''),
            'appeal_type' => (string)$r['appeal_type'],
            'appeal_type_text' => ['cost' => '成本有误', 'split' => '分账不符', 'other' => '其他'][$r['appeal_type']] ?? (string)$r['appeal_type'],
            'content' => (string)$r['content'],
            'contact' => (string)($r['contact'] ?? ''),
            'status' => (int)$r['status'],
            'status_text' => [0 => '待处理', 1 => '处理中', 2 => '已回复', 3 => '已关闭'][(int)$r['status']] ?? '',
            'result' => (string)($r['result'] ?? ''),
            'handled_by' => (int)($r['handled_by'] ?? 0),
            'handled_at' => $r['handled_at'] ?? null,
            'create_time' => $r['create_time'] ?? null,
        ];
    }

    /** POST appeal（商户主账号提交） */
    public function appealCreate(array $params, array $merchant): array
    {
        ProfitLineAuth::assertMerchant($merchant, 'appeal');
        $merId = (int)$merchant['mer_id'];
        $orderId = (int)($params['order_id'] ?? 0);
        $type = (string)($params['appeal_type'] ?? 'other');
        $content = mb_substr(trim((string)($params['content'] ?? '')), 0, 500);
        $contact = mb_substr(trim((string)($params['contact'] ?? '')), 0, 64);
        if (!in_array($type, ['cost', 'split', 'other'], true)) {
            throw ProfitLineException::fail('V4_APPEAL_INVALID', '申诉类型不合法', 400, [], 'appeal_type');
        }
        if ($orderId <= 0) {
            throw ProfitLineException::fail('V4_APPEAL_INVALID', '请选择申诉订单', 400, [], 'order_id');
        }
        if ($content === '') {
            throw ProfitLineException::fail('V4_APPEAL_INVALID', '请填写申诉内容', 400, [], 'content');
        }
        $snap = Db::name(ProfitLineRepository::ORDER_PROFIT)->where('order_id', $orderId)->where('mer_id', $merId)
            ->whereIn('rule_mode', ['legacy', 'new', 'lines'])->find();
        if (!$snap) {
            throw ProfitLineException::fail('V4_APPEAL_INVALID', '订单不存在或不属于本店', 400, [], 'order_id');
        }
        $open = Db::name(ProfitLineRepository::APPEAL)->where('mer_id', $merId)->where('order_id', $orderId)
            ->whereIn('status', [0, 1])->count();
        if ($open > 0) {
            throw ProfitLineException::fail('V4_APPEAL_INVALID', '该订单已有待处理申诉，请等待处理结果', 400, [], 'order_id');
        }
        $now = ProfitLineRules::now();
        $id = (int)Db::name(ProfitLineRepository::APPEAL)->insertGetId([
            'mer_id' => $merId,
            'order_id' => $orderId,
            'appeal_type' => $type,
            'content' => $content,
            'contact' => $contact,
            'status' => 0,
            'result' => '',
            'handled_by' => 0,
            'handled_at' => null,
            'create_by' => (int)$merchant['admin_id'],
            'create_time' => $now,
            'update_time' => $now,
        ]);
        try {
            Db::name(ProfitLineRepository::LOG)->insert([
                'mer_id' => $merId, 'change_id' => 0, 'order_id' => $orderId, 'action' => 'appeal_create',
                'actor_type' => 'merchant', 'actor_id' => (int)$merchant['admin_id'],
                'actor_name' => (string)$merchant['name'], 'actor_role' => 'merchant_owner',
                'detail_json' => $this->repo->encodeJson(['appeal_id' => $id, 'appeal_type' => $type, 'content' => $content]),
                'ip' => '', 'create_time' => $now,
            ]);
        } catch (\Throwable $e) {
            // ignore
        }
        return ['appeal_id' => $id, 'order_id' => $orderId, 'status' => 0, 'status_text' => '待处理', 'create_time' => $now];
    }

    public function appealLst(array $filters, array $scope, int $page = 1, int $limit = 20): array
    {
        $page = max(1, $page);
        $limit = max(1, min(100, $limit));
        $q = Db::name(ProfitLineRepository::APPEAL);
        if (!empty($scope['merchant_scope'])) {
            $q->where('mer_id', (int)$scope['mer_id']);
        } elseif (!empty($filters['mer_id'])) {
            $q->where('mer_id', (int)$filters['mer_id']);
        }
        if (isset($filters['status']) && $filters['status'] !== '' && $filters['status'] !== 'all') {
            $q->where('status', (int)$filters['status']);
        }
        $count = (int)(clone $q)->count();
        $rows = $q->order('appeal_id desc')->page($page, $limit)->select()->toArray();
        $merNames = $this->merNameMap(array_column($rows, 'mer_id'));
        $orderSns = [];
        $oids = array_values(array_filter(array_map(function ($r) {
            return (int)$r['order_id'];
        }, $rows)));
        if ($oids) {
            try {
                $orderSns = Db::name('store_order')->whereIn('order_id', $oids)->column('order_sn', 'order_id');
            } catch (\Throwable $e) {
                $orderSns = [];
            }
        }
        $list = [];
        foreach ($rows as $r) {
            $list[] = $this->normalizeAppeal($r, $merNames, $orderSns);
        }
        return ['list' => $list, 'count' => $count, 'page' => $page, 'limit' => $limit];
    }

    /** POST appeal/handle（平台处理：1 处理中 / 2 已回复 / 3 已关闭） */
    public function appealHandle(array $params, array $admin): array
    {
        ProfitLineAuth::assertAdmin($admin, 'appealHandle');
        $appealId = (int)($params['appeal_id'] ?? 0);
        $status = (int)($params['status'] ?? -1);
        $result = mb_substr(trim((string)($params['result'] ?? '')), 0, 500);
        if ($appealId <= 0) {
            throw ProfitLineException::fail('V4_PARAM_INVALID', '缺少 appeal_id', 400, [], 'appeal_id');
        }
        if (!in_array($status, [1, 2, 3], true)) {
            throw ProfitLineException::fail('V4_PARAM_INVALID', 'status 只能为 1（处理中）/2（已回复）/3（已关闭）', 400, [], 'status');
        }
        if (in_array($status, [2, 3], true) && $result === '') {
            throw ProfitLineException::fail('V4_APPEAL_INVALID', '回复/关闭须填写处理结果', 400, [], 'result');
        }
        $row = Db::name(ProfitLineRepository::APPEAL)->where('appeal_id', $appealId)->find();
        if (!$row) {
            throw ProfitLineException::fail('V4_NOT_FOUND', '申诉不存在', 404);
        }
        $now = ProfitLineRules::now();
        Db::name(ProfitLineRepository::APPEAL)->where('appeal_id', $appealId)->update([
            'status' => $status,
            'result' => $result !== '' ? $result : (string)$row['result'],
            'handled_by' => (int)$admin['admin_id'],
            'handled_at' => $now,
            'update_time' => $now,
        ]);
        try {
            Db::name(ProfitLineRepository::LOG)->insert([
                'mer_id' => (int)$row['mer_id'], 'change_id' => 0, 'order_id' => (int)$row['order_id'], 'action' => 'appeal_handle',
                'actor_type' => 'admin', 'actor_id' => (int)$admin['admin_id'], 'actor_name' => (string)$admin['account'],
                'actor_role' => ProfitLineAuth::adminRole($admin),
                'detail_json' => $this->repo->encodeJson(['appeal_id' => $appealId, 'status' => $status, 'result' => $result]),
                'ip' => '', 'create_time' => $now,
            ]);
        } catch (\Throwable $e) {
            // ignore
        }
        $row2 = Db::name(ProfitLineRepository::APPEAL)->where('appeal_id', $appealId)->find();
        return $this->normalizeAppeal($row2);
    }

    // ==================================================================
    // 职人端（只读本人）
    // ==================================================================

    /** 我的合作商户 & 比例（绑定商户 ∪ 我的线；未设线→提示） */
    public function distributorMerchants(int $uid): array
    {
        if ($uid <= 0) {
            throw ProfitLineException::fail('V4_FORBIDDEN', '请先登录', 403);
        }
        $merIds = [];
        try {
            foreach (Db::name(ProfitLineRepository::ROLE_BINDING)->where('role_key', 'salesman')->where('uid', $uid)
                         ->where('status', 1)->where('is_del', 0)->column('mer_id') as $m) {
                if ((int)$m > 0) {
                    $merIds[(int)$m] = true;
                }
            }
        } catch (\Throwable $e) {
        }
        try {
            foreach (Db::name(ProfitLineRepository::DIST_MERCHANT)->where('distributor_uid', $uid)->where('status', 1)
                         ->where('is_del', 0)->column('mer_id') as $m) {
                if ((int)$m > 0) {
                    $merIds[(int)$m] = true;
                }
            }
        } catch (\Throwable $e) {
        }
        $lineRows = Db::name(ProfitLineRepository::LINE)->where('distributor_uid', $uid)->where('status', 1)->select()->toArray();
        $lineMap = [];
        foreach ($lineRows as $l) {
            $lineMap[(int)$l['mer_id']] = $this->repo->normalizeLine($l);
            $merIds[(int)$l['mer_id']] = true;
        }
        $merIds = array_keys($merIds);
        sort($merIds);
        $merNames = $this->merNameMap($merIds);
        $list = [];
        foreach ($merIds as $mid) {
            $name = (string)($merNames[$mid] ?? ('品牌#' . $mid));
            if (isset($lineMap[$mid])) {
                $l = $lineMap[$mid];
                // 2026-12-25 敏感信息收口：职人端只下发本人分成比例（distributor_rate）；
                // 不下发平台抽成（platform_rate）、品牌留存（merchant_rate / merchant_gross_per_100）。
                $list[] = [
                    'mer_id' => $mid,
                    'mer_name' => $name,
                    'line_id' => $l['line_id'],
                    'distributor_name' => $l['distributor_name'],
                    'status' => 'active',
                    'status_text' => '合作中',
                    'distributor_rate' => $l['distributor_rate'],
                    'source_text' => $l['distributor_name'] . '线 ' . ProfitLineRules::rateText($l['distributor_rate']) . '%',
                    'hint' => '',
                ];
            } else {
                $list[] = [
                    'mer_id' => $mid,
                    'mer_name' => $name,
                    'line_id' => 0,
                    'distributor_name' => '',
                    'status' => 'no_line',
                    'status_text' => '未设合作线',
                    'distributor_rate' => null,
                    'source_text' => '未设合作线',
                    'hint' => '合作线未设置，联系品牌/平台',
                ];
            }
        }
        return ['list' => $list, 'count' => count($list)];
    }

    /** 职人收益明细（仅本人；按快照 distributor_uid；不含测试单） */
    public function distributorIncome(int $uid, array $filters, int $page = 1, int $limit = 20): array
    {
        if ($uid <= 0) {
            throw ProfitLineException::fail('V4_FORBIDDEN', '请先登录', 403);
        }
        $page = max(1, $page);
        $limit = max(1, min(100, $limit));
        $q = Db::name(ProfitLineRepository::ORDER_PROFIT)->alias('p')
            ->whereIn('p.rule_mode', ['legacy', 'new', 'lines'])->where('p.distributor_uid', $uid)->where('p.is_test', 0);
        $this->applyDateFilters($q, $filters);
        $count = (int)(clone $q)->count();
        $rows = $q->order('p.order_id desc')->page($page, $limit)->select()->toArray();
        $orderInfo = $this->orderInfoMap(array_column($rows, 'order_id'));
        $merNames = $this->merNameMap(array_column($rows, 'mer_id'));
        $list = [];
        foreach ($rows as $p) {
            $src = ProfitLineRules::sourceInfo($p);
            $oi = $orderInfo[(int)$p['order_id']] ?? [];
            $status = (int)$p['status'];
            $note = '';
            if ((int)$p['pending_verify'] === 1 && (int)$p['pending_verify_handled'] === 0) {
                $note = '合作线未设置/未匹配，本单佣金为 0，待平台核对';
            } elseif ($status === 3) {
                $note = '订单已退款/冲正，佣金冲回';
            }
            $list[] = [
                'order_id' => (int)$p['order_id'],
                'order_sn' => (string)($oi['order_sn'] ?? ''),
                'pay_time' => $oi['pay_time'] ?? null,
                'mer_id' => (int)$p['mer_id'],
                'mer_name' => (string)($merNames[(int)$p['mer_id']] ?? ''),
                'line_id' => (int)$p['line_id'],
                'line_status' => (string)$p['line_status'],
                'line_source_text' => $src['text'],
                // 2026-12-25 敏感信息收口：职人收益明细不下发平台抽成比例
                'distributor_rate' => ProfitLineRules::rateNum($p['distributor_rate']),
                'distributor_fee' => ProfitLineRules::money($p['distributor_fee']),
                'profit_amount' => ProfitLineRules::money($p['profit_amount']),
                'status' => $status,
                'status_text' => self::STATUS_TEXT[$status] ?? '',
                'pending_verify' => (int)$p['pending_verify'],
                'note' => $note,
            ];
        }
        return ['list' => $list, 'count' => $count, 'page' => $page, 'limit' => $limit];
    }

    public function distributorSummary(int $uid, array $filters): array
    {
        if ($uid <= 0) {
            throw ProfitLineException::fail('V4_FORBIDDEN', '请先登录', 403);
        }
        $q = Db::name(ProfitLineRepository::ORDER_PROFIT)->alias('p')
            ->whereIn('p.rule_mode', ['legacy', 'new', 'lines'])->where('p.distributor_uid', $uid)->where('p.is_test', 0);
        $this->applyDateFilters($q, $filters);
        $rows = $q->order('p.order_id desc')->select()->toArray();
        $sum = ['month' => (string)($filters['month'] ?? date('Y-m')), 'order_count' => 0, 'distributor_fee_total' => 0.0, 'profit_total' => 0.0, 'pending_count' => 0];
        foreach ($rows as $p) {
            $sum['order_count']++;
            $sum['distributor_fee_total'] += (float)$p['distributor_fee'];
            $sum['profit_total'] += (float)$p['profit_amount'];
            if ((int)$p['pending_verify'] === 1 && (int)$p['pending_verify_handled'] === 0) {
                $sum['pending_count']++;
            }
        }
        $sum['distributor_fee_total'] = round($sum['distributor_fee_total'], 2);
        $sum['profit_total'] = round($sum['profit_total'], 2);
        return $sum;
    }
}
