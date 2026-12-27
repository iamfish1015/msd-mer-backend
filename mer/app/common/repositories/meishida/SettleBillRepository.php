<?php
// +----------------------------------------------------------------------
// | 每食达 · 月度分润结算单（SettleBill）
// +----------------------------------------------------------------------
// | 为什么要有它：既有 eb_meishida_settlement_batch 是「平台资金批次」（一个周期一张单，
// |   不按商户、不分线），商户侧看不到「我这个月靠哪条线挣了多少、能不能提」。
// | 本表是**商户结算单**：按 商户 × 自然月 × 线别（1 品牌联盟线 / 2 对外合作线）一张，
// |   逐单挂 order_profit 快照明细，金额=本店作为主体（绑定方/成交方）应得份额。
// |
// | 生成（每月 1 日跑上月，幂等）：
// |   ① 取窗口内 order_profit 快照（status IN (1,2)，排除测试单）；
// |   ② 每单按主体拆成「本店可得」行：绑定方 → bind 段、成交方 → deal 段、旧快照 → merchant_gross；
// |   ③ 按 (mer_id, line_type) 聚合建 bill + item；同 (period,mer,line) 已存在直接复用；
// |   ④ 全额退款（status=3）快照整行跳过，不入正项也不入冲正桶（不重复扣减）；部分退款净额=原份额+累计冲正；
// |   ⑤ 对账：Σitem.net = bill.net（必须 0 差异）→ 不为 0 则落 recon_diff 并告警。
// |
// | 提现联动（**不改既有提现逻辑**）：
// |   可提现上限 = 已确认结算单 net − 已占用（申请中+已通过）；
// |   申请时把金额交给既有 V6MerchantFinanceService::withdrawApply()（同一套校验/事务/审计/扣款），
// |   成功后落 eb_meishida_settle_bill_withdraw 关联行，用于「这张结算单被哪笔提现用掉」。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use app\common\services\v6\finance\V6FinanceSupport;
use app\common\services\v6\finance\V6MerchantFinanceService;
use app\common\services\v6write\V6WriteException;
use think\facade\Db;

class SettleBillRepository
{
    public const T_BILL = 'meishida_settle_bill';
    public const T_ITEM = 'meishida_settle_bill_item';
    public const T_LINK = 'meishida_settle_bill_withdraw';
    public const T_PROFIT = 'meishida_order_profit';
    public const T_ORDER = 'store_order';
    public const T_MERCHANT = 'merchant';
    public const T_FINANCIAL = 'financial';
    /** 结算单资金批次（本功能新增：确认 → 自动入批 → 走打款流程 → 回写结算单） */
    public const T_BATCH = 'meishida_settle_bill_batch';
    /** 打款凭证台账（沿用 settle-weekly-pay 同一张表；target_type='settle_bill' 与批次/提现区分） */
    public const T_VOUCHER = 'meishida_settle_pay_voucher';
    public const V_TARGET_BILL = 'settle_bill';

    /** 结算单状态 */
    public const ST_PENDING = 0;   // 已出账，待确认
    public const ST_CONFIRMED = 1; // 已确认（可申请提现）
    public const ST_PAID = 2;      // 已打款
    public const ST_CLOSED = 3;    // 已关闭（争议/作废）
    public const STATUS_TEXT = [
        self::ST_PENDING => '待确认',
        self::ST_CONFIRMED => '已确认',
        self::ST_PAID => '已打款',
        self::ST_CLOSED => '已关闭',
    ];

    /** 资金批次状态（0 待打款 → 1 已打款；关闭结算单 → 2 已作废） */
    public const BST_PENDING = 0;
    public const BST_PAID = 1;
    public const BST_VOID = 2;
    public const BATCH_STATUS_TEXT = [
        self::BST_PENDING => '待打款',
        self::BST_PAID => '已打款',
        self::BST_VOID => '已作废',
    ];

    /** 生成单行上限（防一次生成过大） */
    public const MAX_ROWS = 20000;

    // ==================================================================
    // 一、生成（每月 1 日 / 手动补跑；幂等）
    // ==================================================================

    /**
     * @param array $in  ['month' => 'YYYY-MM'（默认上一个月）, 'dry_run' => bool, 'remark' => string]
     * @param array $ctx 平台操作人上下文 ['admin'=>[], 'operator_id'=>int, 'operator_type'=>'admin'|'system']
     * @return array ok=true data{period,*,bills[],reused,dry_run}
     */
    public function generate(array $in, array $ctx = []): array
    {
        $month = trim((string)($in['month'] ?? ''));
        if ($month === '') {
            $month = date('Y-m', strtotime('first day of last month'));
        }
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            return $this->fail(400, 'PARAM_INVALID', 'month 须为 YYYY-MM（例：2026-11）', ['field' => 'month']);
        }
        $start = $month . '-01';
        $end = date('Y-m-t', strtotime($start));
        if (strcmp($end, V6FinanceSupport::today()) > 0) {
            return $this->fail(400, 'PERIOD_IN_FUTURE', '该月还没结束，不能出账（结算单只对已结束的自然月生成）', ['field' => 'month']);
        }
        $dryRun = !empty($in['dry_run']);
        $now = V6FinanceSupport::now();

        // ---- ① 取快照行（排除测试单）----
        try {
            $rows = $this->sourceRows($start, $end, 0);
        } catch (\Throwable $e) {
            return $this->fail(503, 'DEPENDENCY_UNAVAILABLE', '分润快照表暂不可用，无法生成结算单');
        }
        if (count($rows) > self::MAX_ROWS) {
            return $this->fail(400, 'PERIOD_TOO_LARGE', '该月分润单数超过 ' . self::MAX_ROWS . ' 条，请拆月处理', ['count' => count($rows)]);
        }

        // ---- ② 拆主体 → 按 (mer,line) 聚合 ----
        // 部分退款（未达全额、快照 status 仍 1/2）只在 eb_meishida_profit_reversal 留冲正行：
        // 预取窗口内各快照的累计冲减段，按主体份额净额出账（冲正只叠加一次）。
        // S2-N1（fix wave 3）：全额退款（status=3）快照整行跳过（既不入正项也不入冲正桶）——
        // 该快照原份额从未计入正项，若再从同月其它单净额里减一次就是重复扣减；与周批/对账单口径一致。
        $degraded = [];
        $detail = [];
        $refundDeltas = $this->loadRefundDeltas($rows, $degraded, $detail);
        $groups = [];   // key => ['mer_id'=>, 'line_type'=>, 'items'=>[]]
        $reversal = []; // key => ['count'=>, 'cents'=>]（全额退款不再入桶，恒空；列保持 0）
        foreach ($rows as $r) {
            $lineType = $this->lineTypeOf($r);
            $status = (int)($r['status'] ?? 1);
            if ($status === 3) {
                continue;
            }
            $profitLine = (string)($r['profit_line'] ?? '');
            $isTwoLine = ($profitLine === 'natural' || $profitLine === 'alliance');
            $subjects = $this->subjectsOf($r, $lineType);
            foreach ($subjects as $s) {
                if ((int)$s['mer_id'] <= 0) {
                    continue;
                }
                // 部分退款冲减：商户应结 = 原份额 + 累计冲正（负数）
                $s['amount_cents'] = (int)$s['amount_cents'] + $this->refundDeltaOf($refundDeltas, $r, $s);
                $k = $s['mer_id'] . '|' . $lineType;
                if (!isset($groups[$k])) {
                    $groups[$k] = ['mer_id' => (int)$s['mer_id'], 'line_type' => $lineType, 'items' => []];
                }
                $snapDelta = $refundDeltas[(int)$r['id']] ?? null;
                $pDelta = $snapDelta ? (int)($snapDelta['platform'] ?? 0) : 0;
                $tDelta = $snapDelta ? (int)($snapDelta['total'] ?? 0) : 0;
                // 快照级字段（实付/可分利润/平台分润佣金）只挂成交腿：两线联盟单 bind 腿置 0，
                // 避免自店/跨店多腿单汇总翻倍（每个快照在全局只被计一次）；旧快照不分腿保持原口径。
                // 部分退款：利润/平台按累计冲正净额（实付不变）。
                $snapshotLeg = !$isTwoLine || (string)$s['role'] === 'deal';
                $groups[$k]['items'][] = [
                    'order_id' => (int)$r['order_id'],
                    'order_profit_id' => (int)$r['id'],
                    'profit_amount_cents' => $snapshotLeg ? ((int)round((float)$r['profit_amount'] * 100) + $tDelta) : 0,
                    'settle_amount_cents' => $snapshotLeg ? (int)round((float)$r['settle_amount'] * 100) : 0,
                    'platform_amount_cents' => $snapshotLeg ? ((int)round((float)$r['platform_fee'] * 100) + $pDelta) : 0,
                    'merchant_amount_cents' => (int)$s['amount_cents'],
                    'role' => (string)$s['role'],
                    'distributor_uid' => (int)($r['distributor_uid'] ?? 0),
                    'distributor_name' => (string)($r['distributor_name'] ?? ''),
                ];
            }
        }

        // ---- ③ 建单（幂等）----
        $created = [];
        $reused = [];
        $errors = [];
        $merNames = $this->merchantNames(array_map(static fn($g) => (int)$g['mer_id'], array_values($groups)));
        foreach ($groups as $k => $g) {
            $merId = (int)$g['mer_id'];
            $lineType = (int)$g['line_type'];
            $items = $g['items'];
            $rev = $reversal[$k] ?? ['count' => 0, 'cents' => 0];
            $sum = $this->sumItems($items);
            $netCents = $sum['amount_cents'] - (int)$rev['cents'];
            $billNo = $this->genBillNo($month, $merId, $lineType);

            $exists = null;
            try {
                $exists = Db::name(self::T_BILL)->where('period', $month)->where('mer_id', $merId)->where('line_type', $lineType)->find();
            } catch (\Throwable $e) {
                return $this->fail(503, 'DEPENDENCY_UNAVAILABLE', '结算单表不可用，请先执行 DDL（sql/01-ddl-settle-bill.sql）');
            }
            if ($exists) {
                $reused[] = $this->billView($exists);
                continue;
            }
            $row = [
                'bill_no' => $billNo,
                'period' => $month,
                'period_start' => $start,
                'period_end' => $end,
                'mer_id' => $merId,
                'mer_name' => V6FinanceSupport::strOrNull($merNames[$merId] ?? '') ?? '',
                'line_type' => $lineType,
                'status' => self::ST_PENDING,
                // 订单数 = 去重后的来源快照数（自店联盟单同一快照有 bind/deal 两条明细，只算 1 单）
                'order_count' => count(array_unique(array_column($items, 'order_profit_id'))),
                'gross_amount_cents' => $sum['amount_cents'],
                'sell_amount_cents' => $sum['settle_amount_cents'],
                'profit_amount_cents' => $sum['profit_amount_cents'],
                'platform_amount_cents' => $sum['platform_amount_cents'],
                'bind_amount_cents' => $sum['bind_amount_cents'],
                'deal_amount_cents' => $sum['deal_amount_cents'],
                'reversal_count' => (int)$rev['count'],
                'reversal_amount_cents' => (int)$rev['cents'],
                'net_amount_cents' => $netCents,
                'recon_diff_cents' => 0,
                'snapshot_from_id' => $sum['min_profit_id'],
                'snapshot_to_id' => $sum['max_profit_id'],
                'operator_id' => (int)($ctx['operator_id'] ?? 0),
                'operator_name' => V6FinanceSupport::strOrNull(
                    (string)($ctx['admin']['account'] ?? (($ctx['operator_type'] ?? 'admin') === 'system' ? '系统（月结定时任务）' : ''))
                ) ?? '',
                'remark' => V6FinanceSupport::strOrNull((string)($in['remark'] ?? '')) ?? '',
                'request_id' => V6FinanceSupport::strOrNull((string)($in['request_id'] ?? '')) ?? '',
                'created_at' => $now,
                'updated_at' => $now,
            ];
            if ($dryRun) {
                $row['bill_id'] = 0;
                $row['dry_run'] = true;
                $created[] = $this->billView($row);
                continue;
            }
            try {
                $billId = Db::transaction(function () use ($row, $items, $now, $month, $merId, $lineType) {
                    $billId = (int)Db::name(self::T_BILL)->insertGetId($row);
                    $bno = (string)$row['bill_no'];
                    $chunk = [];
                    foreach ($items as $it) {
                        $chunk[] = [
                            'bill_id' => $billId,
                            'bill_no' => $bno,
                            'period' => $month,
                            'mer_id' => $merId,
                            'line_type' => $lineType,
                            'order_id' => (int)$it['order_id'],
                            'order_profit_id' => (int)$it['order_profit_id'],
                            'role' => V6FinanceSupport::strOrNull((string)$it['role']) ?? '',
                            'settle_amount_cents' => (int)$it['settle_amount_cents'],
                            'profit_amount_cents' => (int)$it['profit_amount_cents'],
                            'platform_amount_cents' => (int)$it['platform_amount_cents'],
                            'merchant_amount_cents' => (int)$it['merchant_amount_cents'],
                            'distributor_uid' => (int)$it['distributor_uid'],
                            'distributor_name' => V6FinanceSupport::strOrNull((string)$it['distributor_name']) ?? '',
                            'status' => self::ST_PENDING,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ];
                        if (count($chunk) >= 200) {
                            Db::name(self::T_ITEM)->insertAll($chunk);
                            $chunk = [];
                        }
                    }
                    if ($chunk) {
                        Db::name(self::T_ITEM)->insertAll($chunk);
                    }
                    // 对账自证：Σitem = gross（差额落列，页面标红）
                    $sum = (int)Db::name(self::T_ITEM)->where('bill_id', $billId)->sum('merchant_amount_cents');
                    $bill = Db::name(self::T_BILL)->where('bill_id', $billId)->find();
                    $diff = $sum - (int)$bill['gross_amount_cents'];
                    if ($diff !== 0) {
                        Db::name(self::T_BILL)->where('bill_id', $billId)->update([
                            'recon_diff_cents' => $diff,
                            'updated_at' => $now,
                        ]);
                    }
                    return $billId;
                });
            } catch (\Throwable $e) {
                $errors[] = ['mer_id' => $merId, 'line_type' => $lineType, 'msg' => $e->getMessage()];
                continue;
            }
            $bill = Db::name(self::T_BILL)->where('bill_id', $billId)->find();
            $created[] = $this->billView($bill);
        }

        return [
            'ok' => true,
            'data' => [
                'period' => $month,
                'period_start' => $start,
                'period_end' => $end,
                'source_rows' => count($rows),
                'created' => $created,
                'reused' => $reused,
                'errors' => $errors,
                'created_count' => count($created),
                'reused_count' => count($reused),
                'dry_run' => $dryRun,
                'note' => $dryRun ? '预演：未写任何库' : '已完成（同月同商户同线只生成一次）',
            ],
            'degraded' => array_values(array_unique($degraded)),
            'degraded_detail' => $detail,
        ];
    }

    // ==================================================================
    // 二、列表 / 详情 / 对账
    // ==================================================================

    /**
     * 结算单列表
     * @param array $filters ['period'=>'YYYY-MM'|'', 'period_from','period_to','mer_id','line_type','status','keyword']
     * @param array $scope   ['merchant_scope'=>bool,'mer_id'=>int]
     */
    public function bills(array $filters, array $scope, int $page = 1, int $pageSize = 20): array
    {
        $page = max(1, $page);
        $pageSize = max(1, min(100, $pageSize));
        $degraded = [];
        $detail = [];
        try {
            $q = Db::name(self::T_BILL);
            if (!empty($scope['merchant_scope'])) {
                $q->where('mer_id', (int)$scope['mer_id']);
            } elseif (!empty($filters['mer_id'])) {
                $q->where('mer_id', (int)$filters['mer_id']);
            }
            if (!empty($filters['period'])) {
                $q->where('period', (string)$filters['period']);
            }
            if (!empty($filters['period_from'])) {
                $q->where('period', '>=', (string)$filters['period_from']);
            }
            if (!empty($filters['period_to'])) {
                $q->where('period', '<=', (string)$filters['period_to']);
            }
            if (!empty($filters['line_type'])) {
                $q->where('line_type', (int)$filters['line_type']);
            }
            if (isset($filters['status']) && $filters['status'] !== '' && $filters['status'] !== 'all' && $filters['status'] !== null) {
                $q->where('status', (int)$filters['status']);
            }
            $kw = trim((string)($filters['keyword'] ?? ''));
            if ($kw !== '') {
                $q->where(function ($qq) use ($kw) {
                    $qq->whereLike('bill_no', '%' . $kw . '%')->whereOr('mer_name', 'like', '%' . $kw . '%');
                });
            }
            $total = (int)(clone $q)->count();
            $rows = $q->order('period desc, bill_id desc')->page($page, $pageSize)->select()->toArray();
        } catch (\Throwable $e) {
            $degraded[] = 'settle.bill.table_unavailable';
            $detail['settle.bill.table_unavailable'] = '结算单表不可用，请先执行 DDL（sql/01-ddl-settle-bill.sql）';
            return [
                'ok' => true,
                'data' => ['list' => [], 'total' => 0, 'page' => $page, 'pageSize' => $pageSize, 'summary' => null],
                'degraded' => $degraded,
                'degraded_detail' => $detail,
            ];
        }
        $list = [];
        $batchMap = $this->batchMap(array_map(static fn($r) => (int)$r['bill_id'], $rows));
        foreach ($rows as $r) {
            $list[] = $this->billView($r, $batchMap[(int)$r['bill_id']] ?? null, true);
        }
        $summary = $this->summaryOf($scope, $filters);
        return [
            'ok' => true,
            'data' => [
                'list' => $list,
                'total' => $total,
                'page' => $page,
                'pageSize' => $pageSize,
                'summary' => $summary,
                'note' => '金额口径：本店作为分润主体（绑定方/成交方）应得；已出账=待平台确认，已确认才可申请提现',
            ],
            'degraded' => $degraded,
            'degraded_detail' => $detail,
        ];
    }

    public function billDetail(int $billId, array $scope, int $page = 1, int $pageSize = 50): array
    {
        if ($billId <= 0) {
            return $this->fail(400, 'PARAM_INVALID', '缺少 bill_id', ['field' => 'bill_id']);
        }
        $bill = null;
        try {
            $bill = Db::name(self::T_BILL)->where('bill_id', $billId)->find();
        } catch (\Throwable $e) {
            return $this->fail(503, 'DEPENDENCY_UNAVAILABLE', '结算单表不可用，请先执行 DDL');
        }
        if (!$bill) {
            return $this->fail(404, 'BILL_NOT_FOUND', '结算单不存在');
        }
        if (!empty($scope['merchant_scope']) && (int)$bill['mer_id'] !== (int)$scope['mer_id']) {
            return $this->fail(404, 'BILL_NOT_FOUND', '结算单不存在');
        }
        $page = max(1, $page);
        $pageSize = max(1, min(100, $pageSize));
        $total = 0;
        $items = [];
        try {
            $total = (int)Db::name(self::T_ITEM)->where('bill_id', $billId)->count();
            $rows = Db::name(self::T_ITEM)->where('bill_id', $billId)->order('item_id asc')
                ->limit(($page - 1) * $pageSize, $pageSize)->select()->toArray();
            $orderIds = array_values(array_unique(array_map(static fn($r) => (int)$r['order_id'], $rows)));
            $sns = [];
            if ($orderIds) {
                try {
                    $sns = Db::name(self::T_ORDER)->whereIn('order_id', $orderIds)->column('order_sn', 'order_id');
                } catch (\Throwable $e) {
                    $sns = [];
                }
            }
            foreach ($rows as $r) {
                $items[] = [
                    'item_id' => (int)$r['item_id'],
                    'order_id' => (int)$r['order_id'],
                    'order_sn' => (string)($sns[(int)$r['order_id']] ?? ''),
                    'role' => (string)$r['role'],
                    'role_text' => ['bind' => '绑定方', 'deal' => '成交方', 'merchant' => '成交商户'][(string)$r['role']] ?? (string)$r['role'],
                    'settle_amount_cents' => (int)$r['settle_amount_cents'],
                    'settle_amount' => V6FinanceSupport::centsToYuan((int)$r['settle_amount_cents']),
                    'profit_amount_cents' => (int)$r['profit_amount_cents'],
                    'profit_amount' => V6FinanceSupport::centsToYuan((int)$r['profit_amount_cents']),
                    'platform_amount_cents' => (int)$r['platform_amount_cents'],
                    'platform_amount' => V6FinanceSupport::centsToYuan((int)$r['platform_amount_cents']),
                    'merchant_amount_cents' => (int)$r['merchant_amount_cents'],
                    'merchant_amount' => V6FinanceSupport::centsToYuan((int)$r['merchant_amount_cents']),
                    'distributor_uid' => (int)$r['distributor_uid'],
                    'distributor_name' => (string)$r['distributor_name'],
                    'status' => (int)$r['status'],
                    'status_text' => self::STATUS_TEXT[(int)$r['status']] ?? '',
                    'created_at' => V6FinanceSupport::ts($r['created_at'] ?? null),
                ];
            }
        } catch (\Throwable $e) {
            return $this->fail(503, 'DEPENDENCY_UNAVAILABLE', '结算单明细表不可用，请先执行 DDL');
        }
        $batch = $this->batchOf($billId);
        $view = $this->billView($bill, $batch, true);
        $view['items'] = [
            'list' => $items,
            'total' => $total,
            'page' => $page,
            'pageSize' => $pageSize,
        ];
        // 对账（实时复核：结算单金额 vs 明细 vs 源快照）
        $view['recon'] = $this->reconOfBill($bill);
        return [
            'ok' => true,
            'data' => $view,
            'degraded' => (array)($view['recon']['degraded'] ?? []),
            'degraded_detail' => (array)($view['recon']['degraded_detail'] ?? []),
        ];
    }

    /**
     * 平台对账看板：按 期/商户/线 对比「结算单金额」与「实时分润快照重算」，
     * 差异非 0 的行标红（diff_cents != 0）
     */
    public function recon(array $filters): array
    {
        $month = trim((string)($filters['period'] ?? ''));
        if ($month === '') {
            $month = date('Y-m');
        }
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            return $this->fail(400, 'PARAM_INVALID', 'period 须为 YYYY-MM', ['field' => 'period']);
        }
        $start = $month . '-01';
        $end = date('Y-m-t', strtotime($start));
        $degraded = [];
        $detail = [];

        // 实时重算（分润快照口径）
        try {
            $rows = $this->sourceRows($start, $end, 0);
        } catch (\Throwable $e) {
            return $this->fail(503, 'DEPENDENCY_UNAVAILABLE', '分润快照表暂不可用');
        }
        if (count($rows) > self::MAX_ROWS) {
            $degraded[] = 'settle.recon.too_large';
            $detail['settle.recon.too_large'] = '该月分润单数超过 ' . self::MAX_ROWS . ' 条，对账结果只覆盖前 ' . self::MAX_ROWS . ' 条';
            $rows = array_slice($rows, 0, self::MAX_ROWS);
        }
        $live = [];
        $liveRev = [];
        $refundDeltas = $this->loadRefundDeltas($rows, $degraded, $detail);
        foreach ($rows as $r) {
            $lineType = $this->lineTypeOf($r);
            $status = (int)($r['status'] ?? 1);
            if ($status === 3) {
                // S2-N1：全额退款（status=3）与 generate() 同口径——整行跳过（不计正项、也不计冲正桶），不重复扣减
                continue;
            }
            foreach ($this->subjectsOf($r, $lineType) as $s) {
                $k = (int)$s['mer_id'] . '|' . $lineType;
                if (!isset($live[$k])) {
                    $live[$k] = ['mer_id' => (int)$s['mer_id'], 'line_type' => $lineType, 'order_count' => 0, 'amount_cents' => 0];
                }
                $live[$k]['order_count']++;
                // 部分退款冲减：与 generate() 同口径（原份额 + 累计冲正）
                $live[$k]['amount_cents'] += (int)$s['amount_cents'] + $this->refundDeltaOf($refundDeltas, $r, $s);
            }
        }
        // 已生成的结算单
        $bills = [];
        $batchByBill = [];
        try {
            $bs = Db::name(self::T_BILL)->where('period', $month)->select()->toArray();
            foreach ($bs as $b) {
                $bills[(int)$b['mer_id'] . '|' . (int)$b['line_type']] = $b;
            }
            $batchByBill = $this->batchMap(array_map(static fn($b) => (int)$b['bill_id'], $bs));
        } catch (\Throwable $e) {
            $degraded[] = 'settle.bill.table_unavailable';
            $detail['settle.bill.table_unavailable'] = '结算单表不可用，请先执行 DDL';
        }
        $keys = array_unique(array_merge(array_keys($live), array_keys($bills)));
        $merNames = $this->merchantNames(array_merge(
            array_map(static fn($k) => (int)explode('|', $k)[0], array_keys($live)),
            array_map(static fn($k) => (int)explode('|', $k)[0], array_keys($bills))
        ));
        $out = [];
        $sumBill = 0;
        $sumLive = 0;
        $diffCount = 0;
        $sumBatch = 0;
        $batchDiffCount = 0;
        $batchMissingCount = 0;
        foreach ($keys as $k) {
            [$merId, $lineType] = array_map('intval', explode('|', $k));
            $lv = $live[$k] ?? ['order_count' => 0, 'amount_cents' => 0];
            $rv = $liveRev[$k] ?? ['count' => 0, 'amount_cents' => 0];
            $b = $bills[$k] ?? null;
            $bt = $b ? ($batchByBill[(int)$b['bill_id']] ?? null) : null;
            $batchAmt = $bt ? (int)$bt['amount_cents'] : 0;
            $billNet = $b ? (int)$b['net_amount_cents'] : 0;
            $batchDiff = $b ? ($batchAmt - $billNet) : 0;
            if ($b && !$bt && (int)$b['status'] !== self::ST_PENDING) {
                $batchMissingCount++;
            }
            if ($b && $bt && $batchDiff !== 0) {
                $batchDiffCount++;
            }
            $sumBatch += $batchAmt;
            // 实时口径与生成口径一致：正项 − 冲正 = 应结净额
            $liveNet = (int)$lv['amount_cents'] - (int)$rv['amount_cents'];
            $diff = $billNet - $liveNet;
            if ($diff !== 0) {
                $diffCount++;
            }
            $sumBill += $billNet;
            $sumLive += $liveNet;
            $out[] = [
                'mer_id' => $merId,
                'mer_name' => (string)($merNames[$merId] ?? ''),
                'line_type' => $lineType,
                'line_type_text' => $this->lineTypeText($lineType),
                'bill_id' => $b ? (int)$b['bill_id'] : 0,
                'bill_no' => $b ? (string)$b['bill_no'] : null,
                'bill_status' => $b ? (int)$b['status'] : null,
                'bill_status_text' => $b ? (self::STATUS_TEXT[(int)$b['status']] ?? '') : '未出账',
                'bill_amount_cents' => $billNet,
                'bill_amount' => V6FinanceSupport::centsToYuan($billNet),
                'live_gross_cents' => (int)$lv['amount_cents'],
                'live_gross' => V6FinanceSupport::centsToYuan((int)$lv['amount_cents']),
                'live_reversal_cents' => (int)$rv['amount_cents'],
                'live_reversal' => V6FinanceSupport::centsToYuan((int)$rv['amount_cents']),
                'live_amount_cents' => $liveNet,
                'live_amount' => V6FinanceSupport::centsToYuan($liveNet),
                'diff_cents' => $diff,
                'diff' => V6FinanceSupport::centsToYuan($diff),
                'match' => $diff === 0,
                'flag' => $diff === 0 ? '' : 'red',
                'order_count_live' => (int)$lv['order_count'],
                'order_count_bill' => $b ? (int)$b['order_count'] : 0,
                'reversal_count_live' => (int)$rv['count'],
                'reversal_count_bill' => $b ? (int)$b['reversal_count'] : 0,
                // 结算单 → 资金批次对账（金额不一致 → 标红）
                'batch_id' => $bt ? (int)$bt['batch_id'] : 0,
                'batch_no' => $bt ? (string)$bt['batch_no'] : null,
                'batch_status' => $bt ? (int)$bt['status'] : null,
                'batch_status_text' => $bt ? (self::BATCH_STATUS_TEXT[(int)$bt['status']] ?? '') : '未入批',
                'batch_amount_cents' => $batchAmt,
                'batch_amount' => V6FinanceSupport::centsToYuan($batchAmt),
                'batch_diff_cents' => $batchDiff,
                'batch_diff' => V6FinanceSupport::centsToYuan($batchDiff),
                'batch_match' => $b ? ($bt && $batchDiff === 0) : true,
                'batch_flag' => ($b && $bt && $batchDiff !== 0) ? 'red' : '',
            ];
        }
        usort($out, static function ($a, $b) {
            if ($a['match'] !== $b['match']) {
                return $a['match'] ? 1 : -1;
            }
            return $b['diff_cents'] <=> $a['diff_cents'];
        });
        return [
            'ok' => true,
            'data' => [
                'period' => $month,
                'period_start' => $start,
                'period_end' => $end,
                'rows' => $out,
                'summary' => [
                    'bill_total_cents' => $sumBill,
                    'bill_total' => V6FinanceSupport::centsToYuan($sumBill),
                    'live_total_cents' => $sumLive,
                    'live_total' => V6FinanceSupport::centsToYuan($sumLive),
                    'diff_total_cents' => $sumBill - $sumLive,
                    'diff_total' => V6FinanceSupport::centsToYuan($sumBill - $sumLive),
                    'diff_row_count' => $diffCount,
                    'row_count' => count($out),
                    'consistent' => $diffCount === 0,
                    // 资金批次口径：结算单净额合计 vs 资金批次金额合计
                    'batch_total_cents' => $sumBatch,
                    'batch_total' => V6FinanceSupport::centsToYuan($sumBatch),
                    'batch_diff_cents' => $sumBatch - $sumBill,
                    'batch_diff' => V6FinanceSupport::centsToYuan($sumBatch - $sumBill),
                    'batch_diff_row_count' => $batchDiffCount,
                    'batch_missing_count' => $batchMissingCount,
                    'note' => $diffCount === 0
                        ? '该月结算单金额与分润快照重算完全一致（0 差异）'
                        : '有 ' . $diffCount . ' 行存在差异（常见原因：结算单生成后又发生退款冲正/手工重算）→ 需人工核对',
                    'batch_note' => ($batchDiffCount === 0 && $batchMissingCount === 0)
                        ? '结算单金额 = 资金批次金额（0 差异）'
                        : ('有 ' . $batchDiffCount . ' 行金额不一致、' . $batchMissingCount . ' 张已确认单未入批 → 需人工核对'),
                ],
            ],
            'degraded' => $degraded,
            'degraded_detail' => $detail,
        ];
    }

    // ==================================================================
    // 三、状态机（确认 / 关闭）
    // ==================================================================

    public function confirm(int $billId, array $ctx, string $remark = ''): array
    {
        if ($billId <= 0) {
            return $this->fail(400, 'PARAM_INVALID', '缺少 bill_id', ['field' => 'bill_id']);
        }
        $now = V6FinanceSupport::now();
        try {
            return Db::transaction(function () use ($billId, $ctx, $remark, $now) {
                // 行锁：并发确认只有一个能进入状态变更分支
                $bill = Db::name(self::T_BILL)->where('bill_id', $billId)->lock(true)->find();
                if (!$bill) {
                    throw new V6WriteException(404, 'BILL_NOT_FOUND', '结算单不存在');
                }
                $st = (int)$bill['status'];
                if ($st === self::ST_CONFIRMED) {
                    // 幂等：重复确认不重复生成批次；顺带给「本功能上线前就已确认」的老单补入批
                    $batch = $this->enqueueBatchLocked($bill, $ctx, 'backfill', $now);
                    return ['ok' => true, 'data' => [
                        'bill' => $this->billView($bill, $batch),
                        'batch' => $this->batchView($batch),
                        'confirmed' => true,
                        'idempotent' => true,
                    ], 'degraded' => [], 'degraded_detail' => []];
                }
                if ($st !== self::ST_PENDING) {
                    throw new V6WriteException(409, 'BILL_STATE_CONFLICT', '仅「待确认」结算单可确认（当前：' . (self::STATUS_TEXT[$st] ?? $st) . '）', ['bill_id' => $billId, 'status' => $st]);
                }
                $affected = Db::name(self::T_BILL)->where('bill_id', $billId)->where('status', self::ST_PENDING)->update([
                    'status' => self::ST_CONFIRMED,
                    'confirm_operator_id' => (int)($ctx['operator_id'] ?? 0),
                    'confirm_operator_name' => V6FinanceSupport::strOrNull((string)($ctx['admin']['account'] ?? '')) ?? '',
                    'confirmed_at' => $now,
                    'remark' => V6FinanceSupport::strOrNull(trim(((string)$bill['remark'] !== '' ? (string)$bill['remark'] . ' ｜ ' : '') . $remark)) ?? '',
                    'updated_at' => $now,
                ]);
                if ($affected !== 1) {
                    throw new V6WriteException(409, 'BILL_STATE_CONFLICT', '结算单状态已被并发修改，请刷新后重试', ['bill_id' => $billId]);
                }
                Db::name(self::T_ITEM)->where('bill_id', $billId)->where('status', self::ST_PENDING)->update([
                    'status' => self::ST_CONFIRMED,
                    'updated_at' => $now,
                ]);
                // ★ 结算单 → 资金批次（金额 = 结算单 net，状态待打款）；同一事务，失败整体回滚
                $row = Db::name(self::T_BILL)->where('bill_id', $billId)->find() ?: $bill;
                $batch = $this->enqueueBatchLocked($row, $ctx, 'confirm', $now);
                return ['ok' => true, 'data' => [
                    'bill' => $this->billView($row, $batch),
                    'batch' => $this->batchView($batch),
                    'confirmed' => true,
                    'idempotent' => false,
                ], 'degraded' => [], 'degraded_detail' => []];
            });
        } catch (V6WriteException $e) {
            return $this->fail($e->getHttp(), $e->getErrorCode(), $e->getMessage(), (array)($e->getData() ?: []));
        } catch (\Throwable $e) {
            // 事务已回滚：不会出现「已确认但没进资金批次」的中间态
            return $this->fail(409, 'BILL_CONFIRM_ROLLBACK', '确认失败，已整体回滚（结算单仍为待确认、未生成资金批次）：' . $e->getMessage(), ['bill_id' => $billId]);
        }
    }

    public function close(int $billId, array $ctx, string $reason = ''): array
    {
        if ($billId <= 0) {
            return $this->fail(400, 'PARAM_INVALID', '缺少 bill_id', ['field' => 'bill_id']);
        }
        $reason = trim($reason);
        if ($reason === '') {
            return $this->fail(400, 'PARAM_INVALID', '关闭结算单必须填写原因', ['field' => 'reason']);
        }
        $bill = Db::name(self::T_BILL)->where('bill_id', $billId)->find();
        if (!$bill) {
            return $this->fail(404, 'BILL_NOT_FOUND', '结算单不存在');
        }
        if ((int)$bill['status'] === self::ST_PAID) {
            return $this->fail(409, 'BILL_STATE_CONFLICT', '已打款的结算单不能关闭');
        }
        $now = V6FinanceSupport::now();
        Db::name(self::T_BILL)->where('bill_id', $billId)->update([
            'status' => self::ST_CLOSED,
            'remark' => V6FinanceSupport::strOrNull(trim(((string)$bill['remark'] !== '' ? (string)$bill['remark'] . ' ｜ ' : '') . '关闭：' . $reason)) ?? '',
            'updated_at' => $now,
        ]);
        // 资金批次同步作废（未打款批次不得再被打款；已打款在上面已拒绝关闭）
        try {
            Db::name(self::T_BATCH)->where('bill_id', $billId)->where('status', self::BST_PENDING)->update([
                'status' => self::BST_VOID,
                'remark' => mb_substr('结算单关闭作废：' . $reason, 0, 255),
                'source' => 'void',
                'updated_at' => $now,
            ]);
        } catch (\Throwable $e) {
            // 批次表未建（未跑 04 DDL）时不阻断关闭
        }
        $row = Db::name(self::T_BILL)->where('bill_id', $billId)->find();
        return ['ok' => true, 'data' => ['bill' => $this->billView($row), 'closed' => true], 'degraded' => [], 'degraded_detail' => []];
    }

    /** 标记已打款（平台线下打款登记；红线仅超管，由控制器判权） */
    public function markPaid(int $billId, array $ctx, string $remark = ''): array
    {
        if ($billId <= 0) {
            return $this->fail(400, 'PARAM_INVALID', '缺少 bill_id', ['field' => 'bill_id']);
        }
        $now = V6FinanceSupport::now();
        try {
            return Db::transaction(function () use ($billId, $ctx, $remark, $now) {
                $bill = Db::name(self::T_BILL)->where('bill_id', $billId)->lock(true)->find();
                if (!$bill) {
                    throw new V6WriteException(404, 'BILL_NOT_FOUND', '结算单不存在');
                }
                if ((int)$bill['status'] !== self::ST_CONFIRMED) {
                    throw new V6WriteException(409, 'BILL_STATE_CONFLICT', '仅「已确认」结算单可标记打款', ['bill_id' => $billId, 'status' => (int)$bill['status']]);
                }
                Db::name(self::T_BILL)->where('bill_id', $billId)->where('status', self::ST_CONFIRMED)->update([
                    'status' => self::ST_PAID,
                    'pay_operator_id' => (int)($ctx['operator_id'] ?? 0),
                    'pay_operator_name' => V6FinanceSupport::strOrNull((string)($ctx['admin']['account'] ?? '')) ?? '',
                    'paid_at' => $now,
                    'remark' => V6FinanceSupport::strOrNull(trim(((string)$bill['remark'] !== '' ? (string)$bill['remark'] . ' ｜ ' : '') . $remark)) ?? '',
                    'updated_at' => $now,
                ]);
                Db::name(self::T_ITEM)->where('bill_id', $billId)->update(['status' => self::ST_PAID, 'updated_at' => $now]);
                // 资金批次同步回写（线下打款登记不写凭证号，与既有「仅备注打款」口径一致）
                try {
                    Db::name(self::T_BATCH)->where('bill_id', $billId)->where('status', self::BST_PENDING)->update([
                        'status' => self::BST_PAID,
                        'pay_operator_id' => (int)($ctx['operator_id'] ?? 0),
                        'pay_operator_name' => V6FinanceSupport::strOrNull((string)($ctx['admin']['account'] ?? '')) ?? '',
                        'paid_at' => $now,
                        'pay_time' => $now,
                        'remark' => mb_substr(trim('线下打款登记：' . $remark), 0, 255),
                        'updated_at' => $now,
                    ]);
                } catch (\Throwable $e) {
                    // 批次表未建（未跑 04 DDL）时不阻断既有打款登记
                }
                $row = Db::name(self::T_BILL)->where('bill_id', $billId)->find();
                $batch = $this->batchOf($billId);
                return ['ok' => true, 'data' => [
                    'bill' => $this->billView($row ?: $bill, $batch),
                    'batch' => $batch ? $this->batchView($batch) : null,
                    'paid' => true,
                ], 'degraded' => [], 'degraded_detail' => []];
            });
        } catch (V6WriteException $e) {
            return $this->fail($e->getHttp(), $e->getErrorCode(), $e->getMessage(), (array)($e->getData() ?: []));
        } catch (\Throwable $e) {
            return $this->fail(409, 'BILL_PAY_ROLLBACK', '打款登记失败，已回滚：' . $e->getMessage(), ['bill_id' => $billId]);
        }
    }

    // ==================================================================
    // 三·二、结算单 → 资金批次（确认自动入批 / 幂等 / 打款回写 / 对账）
    // ==================================================================
    // 为什么不直接复用 eb_meishida_settlement_batch：
    //   既有资金批次是「一个周期一张单（平台 + 职人 + 商户三段）」，UNIQUE(period_start,period_end)
    //   决定了它装不下「商户 × 月 × 线」的结算单（同月多商户/多线会撞唯一键）。
    //   所以结算单用独立台账（1 张结算单 = 1 笔批次，uk_bill 兜底幂等），
    //   但**打款口径与既有完全一致**：超管红线 + 打款凭证号 + 凭证台账 uk_target 防重复打款，
    //   既有 V6SettlementService::pay() 与 settlement_batch 表 **零改动**。
    // 事务边界：确认 / 入批 / 回写 都在同一事务；任一步失败整体回滚（不会出现两套账）。

    /** 补入资金批次（给「本功能上线前就已确认」的老单；幂等，已存在直接返回） */
    public function ensureBatch(int $billId, array $ctx = []): array
    {
        if ($billId <= 0) {
            return $this->fail(400, 'PARAM_INVALID', '缺少 bill_id', ['field' => 'bill_id']);
        }
        $now = V6FinanceSupport::now();
        try {
            return Db::transaction(function () use ($billId, $ctx, $now) {
                $bill = Db::name(self::T_BILL)->where('bill_id', $billId)->lock(true)->find();
                if (!$bill) {
                    throw new V6WriteException(404, 'BILL_NOT_FOUND', '结算单不存在');
                }
                $st = (int)$bill['status'];
                if ($st === self::ST_PENDING) {
                    throw new V6WriteException(409, 'BILL_NOT_CONFIRMED', '「待确认」结算单不能进资金批次，请先确认结算单');
                }
                if ($st === self::ST_CLOSED) {
                    throw new V6WriteException(409, 'BILL_CLOSED', '已关闭结算单不能进资金批次');
                }
                $before = $this->batchOf($billId);
                $batch = $this->enqueueBatchLocked($bill, $ctx, 'backfill', $now);
                $created = $before === null;
                return ['ok' => true, 'data' => [
                    'bill' => $this->billView($bill, $batch),
                    'batch' => $this->batchView($batch),
                    'created' => $created,
                    'idempotent' => !$created,
                ], 'degraded' => [], 'degraded_detail' => []];
            });
        } catch (V6WriteException $e) {
            return $this->fail($e->getHttp(), $e->getErrorCode(), $e->getMessage(), (array)($e->getData() ?: []));
        } catch (\Throwable $e) {
            return $this->fail(409, 'BILL_BATCH_ROLLBACK', '补入资金批次失败，已回滚：' . $e->getMessage(), ['bill_id' => $billId]);
        }
    }

    /**
     * 打款登记（待打款 → 已打款）：与既有 settlement_batch 打款同一口径
     * （超管红线 + 凭证号 + 凭证台账唯一键防重复打款），成功即回写结算单为「已打款」。
     * @param array $input ['voucher_no'=>必填, 'voucher_url'=>'', 'pay_time'=>'', 'remark'=>'', 'request_id'=>'']
     */
    public function payBatch(int $billId, array $ctx, array $input = []): array
    {
        if ($billId <= 0) {
            return $this->fail(400, 'PARAM_INVALID', '缺少 bill_id', ['field' => 'bill_id']);
        }
        if (empty($ctx['is_super'])) {
            return $this->fail(403, 'PERM_DENIED', '结算单打款登记为红线操作，仅超级管理员可执行', ['missing' => 'profit.settle.audit']);
        }
        $voucherNo = trim((string)($input['voucher_no'] ?? ''));
        if ($voucherNo === '' || mb_strlen($voucherNo) < 4 || mb_strlen($voucherNo) > 64) {
            return $this->fail(400, 'PARAM_INVALID', '打款凭证号必填（4–64 位，银行流水号/凭证号）', ['field' => 'voucher_no']);
        }
        $voucherUrl = trim((string)($input['voucher_url'] ?? ''));
        if ($voucherUrl !== '' && mb_strlen($voucherUrl) > 500) {
            return $this->fail(400, 'PARAM_INVALID', '凭证截图地址过长（≤500 字符）', ['field' => 'voucher_url']);
        }
        $payTime = V6FinanceSupport::now();
        $payTimeInput = trim((string)($input['pay_time'] ?? ''));
        if ($payTimeInput !== '') {
            $ts = strtotime($payTimeInput);
            if ($ts === false) {
                return $this->fail(400, 'PARAM_INVALID', '打款时间格式不正确（例：2026-12-22 10:30:00）', ['field' => 'pay_time']);
            }
            if ($ts > time() + 300) {
                return $this->fail(400, 'PARAM_INVALID', '打款时间不能晚于当前时间', ['field' => 'pay_time']);
            }
            $payTime = date('Y-m-d H:i:s', $ts);
        }
        $remark = trim((string)($input['remark'] ?? ''));
        $requestId = trim((string)($input['request_id'] ?? ''));
        $now = V6FinanceSupport::now();
        $degraded = [];
        $detail = [];
        try {
            return Db::transaction(function () use ($billId, $ctx, $voucherNo, $voucherUrl, $payTime, $remark, $requestId, $now, &$degraded, &$detail) {
                $bill = Db::name(self::T_BILL)->where('bill_id', $billId)->lock(true)->find();
                if (!$bill) {
                    throw new V6WriteException(404, 'BILL_NOT_FOUND', '结算单不存在');
                }
                $batch = Db::name(self::T_BATCH)->where('bill_id', $billId)->lock(true)->find();
                if (!$batch) {
                    // 老单/漏建：按需补建（幂等）后再打款
                    $batch = $this->enqueueBatchLocked($bill, $ctx, 'pay_backfill', $now);
                    $batch = Db::name(self::T_BATCH)->where('batch_id', (int)$batch['batch_id'])->lock(true)->find() ?: $batch;
                }
                $bId = (int)$batch['batch_id'];
                $bSt = (int)$batch['status'];
                if ($bSt === self::BST_PAID) {
                    // 幂等：同凭证号重放 → 回放成功；不同凭证号 → 409（防重复打款）
                    $v = null;
                    try {
                        $v = Db::name(self::T_VOUCHER)->where('target_type', self::V_TARGET_BILL)->where('target_id', $bId)->find();
                    } catch (\Throwable $e) {
                        $v = null;
                    }
                    $existingNo = $v ? (string)$v['voucher_no'] : (string)($batch['voucher_no'] ?? '');
                    if ($existingNo !== '' && $existingNo === $voucherNo) {
                        return ['ok' => true, 'data' => [
                            'bill' => $this->billView($bill, $batch),
                            'batch' => $this->batchView($batch),
                            'paid' => true,
                            'idempotent' => true,
                        ], 'degraded' => $degraded, 'degraded_detail' => $detail];
                    }
                    throw new V6WriteException(409, 'BILL_BATCH_ALREADY_PAID', '该结算单资金批次已登记打款（凭证号不同），不能重复打款', [
                        'bill_id' => $billId,
                        'batch_no' => (string)$batch['batch_no'],
                        'existing_voucher_no' => $existingNo,
                    ]);
                }
                if ($bSt !== self::BST_PENDING) {
                    throw new V6WriteException(409, 'BILL_BATCH_STATE_CONFLICT', '仅「待打款」资金批次可登记打款（当前：' . (self::BATCH_STATUS_TEXT[$bSt] ?? $bSt) . '）', [
                        'bill_id' => $billId, 'batch_status' => $bSt,
                    ]);
                }
                if ((int)$bill['status'] !== self::ST_CONFIRMED) {
                    throw new V6WriteException(409, 'BILL_STATE_CONFLICT', '仅「已确认」结算单可登记打款（当前：' . (self::STATUS_TEXT[(int)$bill['status']] ?? '') . '）', [
                        'bill_id' => $billId, 'status' => (int)$bill['status'],
                    ]);
                }
                $op = $this->operatorOf($ctx);
                $affected = Db::name(self::T_BATCH)->where('batch_id', $bId)->where('status', self::BST_PENDING)->update([
                    'status' => self::BST_PAID,
                    'pay_operator_id' => $op['id'],
                    'pay_operator_name' => $op['name'],
                    'paid_at' => $now,
                    'pay_time' => $payTime,
                    'voucher_no' => mb_substr($voucherNo, 0, 64),
                    'voucher_url' => mb_substr($voucherUrl, 0, 500),
                    'request_id' => mb_substr($requestId, 0, 64),
                    'remark' => mb_substr(trim(((string)($batch['remark'] ?? '') !== '' ? (string)$batch['remark'] . ' ｜ ' : '') . $remark), 0, 255),
                    'updated_at' => $now,
                ]);
                if ($affected !== 1) {
                    throw new V6WriteException(409, 'BILL_BATCH_STATE_CONFLICT', '资金批次状态已被并发修改，请刷新后重试', ['bill_id' => $billId]);
                }
                // 回写结算单：已确认 → 已打款（条件更新，冲突即整体回滚）
                $billAffected = Db::name(self::T_BILL)->where('bill_id', $billId)->where('status', self::ST_CONFIRMED)->update([
                    'status' => self::ST_PAID,
                    'pay_operator_id' => $op['id'],
                    'pay_operator_name' => $op['name'],
                    'paid_at' => $payTime,
                    'remark' => V6FinanceSupport::strOrNull(trim(((string)$bill['remark'] !== '' ? (string)$bill['remark'] . ' ｜ ' : '') . '资金批次打款（' . $voucherNo . '）' . ($remark !== '' ? '：' . $remark : ''))) ?? '',
                    'updated_at' => $now,
                ]);
                if ($billAffected !== 1) {
                    throw new V6WriteException(409, 'BILL_STATE_CONFLICT', '结算单状态已被并发修改，本次打款已回滚', ['bill_id' => $billId]);
                }
                Db::name(self::T_ITEM)->where('bill_id', $billId)->where('status', self::ST_CONFIRMED)->update([
                    'status' => self::ST_PAID,
                    'updated_at' => $now,
                ]);
                // 打款凭证台账（与既有 settlement_batch 打款共用同一张表；target_type='settle_bill' 区分）
                try {
                    $dup = Db::name(self::T_VOUCHER)->where('target_type', self::V_TARGET_BILL)->where('target_id', $bId)->find();
                    if ($dup) {
                        throw new V6WriteException(409, 'BILL_BATCH_ALREADY_PAID', '该笔批次已存在打款凭证（并发重复登记），本次已回滚', ['bill_id' => $billId]);
                    }
                    Db::name(self::T_VOUCHER)->insert([
                        'target_type' => self::V_TARGET_BILL,
                        'target_id' => $bId,
                        'target_sn' => mb_substr((string)$batch['batch_no'], 0, 64),
                        'mer_id' => (int)$batch['mer_id'],
                        'amount_cents' => (int)$batch['amount_cents'],
                        'voucher_no' => mb_substr($voucherNo, 0, 64),
                        'voucher_url' => mb_substr($voucherUrl, 0, 500),
                        'pay_time' => $payTime,
                        'account_type' => 0,
                        'account_masked' => '',
                        'operator_id' => $op['id'],
                        'operator_name' => $op['name'],
                        'source' => 'platform',
                        'remark' => mb_substr($remark, 0, 255),
                        'request_id' => mb_substr($requestId, 0, 64),
                        'created_at' => $now,
                    ]);
                } catch (V6WriteException $e) {
                    throw $e;
                } catch (\Throwable $e) {
                    // 凭证台账表未建/无权限：不阻断打款（批次与结算单已留痕），但如实降级声明
                    $degraded[] = 'settle.batch.voucher_ledger_unavailable';
                    $detail['settle.batch.voucher_ledger_unavailable'] = '打款凭证台账不可用（未跑 settle-weekly-pay DDL 或无权限），本次打款已在资金批次与结算单上留痕：' . $e->getMessage();
                }
                $row = Db::name(self::T_BILL)->where('bill_id', $billId)->find() ?: $bill;
                $bRow = Db::name(self::T_BATCH)->where('batch_id', $bId)->find() ?: $batch;
                return ['ok' => true, 'data' => [
                    'bill' => $this->billView($row, $bRow),
                    'batch' => $this->batchView($bRow),
                    'paid' => true,
                    'idempotent' => false,
                    'voucher' => [
                        'voucher_no' => $voucherNo,
                        'voucher_url' => $voucherUrl !== '' ? $voucherUrl : null,
                        'pay_time' => $payTime,
                    ],
                ], 'degraded' => $degraded, 'degraded_detail' => $detail];
            });
        } catch (V6WriteException $e) {
            return $this->fail($e->getHttp(), $e->getErrorCode(), $e->getMessage(), (array)($e->getData() ?: []));
        } catch (\Throwable $e) {
            return $this->fail(409, 'BILL_PAY_ROLLBACK', '打款登记失败，已回滚：' . $e->getMessage(), ['bill_id' => $billId]);
        }
    }

    /** 结算单的资金批次（不存在 = null） */
    public function batchOf(int $billId): ?array
    {
        if ($billId <= 0) {
            return null;
        }
        try {
            $r = Db::name(self::T_BATCH)->where('bill_id', $billId)->find();
            return $r ?: null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** 批量取资金批次（列表页 N+1 → 1 次查询） */
    private function batchMap(array $billIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $billIds))));
        if (!$ids) {
            return [];
        }
        try {
            $rows = Db::name(self::T_BATCH)->whereIn('bill_id', $ids)->select()->toArray();
        } catch (\Throwable $e) {
            return [];
        }
        $out = [];
        foreach ($rows as $r) {
            $out[(int)$r['bill_id']] = $r;
        }
        return $out;
    }

    /**
     * 入批（调用方必须已在事务内并对结算单行加锁）
     * 幂等：先按 bill_id 查（行锁），再以 uk_bill 唯一键兜底并发；金额 = 结算单 net。
     */
    private function enqueueBatchLocked(array $bill, array $ctx, string $source, string $now): array
    {
        $billId = (int)($bill['bill_id'] ?? 0);
        if ($billId <= 0) {
            throw new V6WriteException(400, 'PARAM_INVALID', '结算单ID缺失，无法入资金批次');
        }
        $exist = Db::name(self::T_BATCH)->where('bill_id', $billId)->lock(true)->find();
        if ($exist) {
            return $exist;
        }
        $net = (int)($bill['net_amount_cents'] ?? 0);
        if ($net < 0) {
            $net = 0;
        }
        $op = $this->operatorOf($ctx);
        $row = [
            'batch_no' => $this->genBatchNo(),
            'bill_id' => $billId,
            'bill_no' => mb_substr((string)($bill['bill_no'] ?? ''), 0, 32),
            'mer_id' => (int)($bill['mer_id'] ?? 0),
            'mer_name' => mb_substr((string)($bill['mer_name'] ?? ''), 0, 128),
            'period' => (string)($bill['period'] ?? ''),
            'period_start' => V6FinanceSupport::strOrNull($bill['period_start'] ?? null),
            'period_end' => V6FinanceSupport::strOrNull($bill['period_end'] ?? null),
            'line_type' => (int)($bill['line_type'] ?? 1),
            'amount_cents' => $net,
            'bill_net_cents' => $net,
            'recon_diff_cents' => 0,
            'status' => self::BST_PENDING,
            'source' => mb_substr($source, 0, 16),
            'operator_id' => $op['id'],
            'operator_name' => $op['name'],
            'created_at' => $now,
            'updated_at' => $now,
        ];
        try {
            $id = (int)Db::name(self::T_BATCH)->insertGetId($row);
        } catch (\Throwable $e) {
            // 并发下 uk_bill 冲突 → 回读已有行（幂等，不报错、不重复建）
            $again = Db::name(self::T_BATCH)->where('bill_id', $billId)->find();
            if ($again) {
                return $again;
            }
            throw new V6WriteException(409, 'BILL_BATCH_CONFLICT', '结算单资金批次写入失败（唯一键冲突）：' . $e->getMessage(), ['bill_id' => $billId]);
        }
        $row2 = Db::name(self::T_BATCH)->where('batch_id', $id)->find();
        if ($row2) {
            return $row2;
        }
        $row['batch_id'] = $id;
        return $row;
    }

    private function genBatchNo(): string
    {
        return 'PPB' . date('YmdHis') . str_pad((string)random_int(0, 9999), 4, '0', STR_PAD_LEFT);
    }

    private function batchView(?array $b): array
    {
        if (!$b) {
            return [];
        }
        $st = (int)($b['status'] ?? self::BST_PENDING);
        $amt = (int)($b['amount_cents'] ?? 0);
        $billNet = (int)($b['bill_net_cents'] ?? 0);
        $diff = (int)($b['recon_diff_cents'] ?? ($amt - $billNet));
        return [
            'batch_id' => (int)($b['batch_id'] ?? 0),
            'batch_no' => (string)($b['batch_no'] ?? ''),
            'bill_id' => (int)($b['bill_id'] ?? 0),
            'bill_no' => (string)($b['bill_no'] ?? ''),
            'mer_id' => (int)($b['mer_id'] ?? 0),
            'mer_name' => (string)($b['mer_name'] ?? ''),
            'period' => (string)($b['period'] ?? ''),
            'line_type' => (int)($b['line_type'] ?? 1),
            'amount_cents' => $amt,
            'amount' => V6FinanceSupport::centsToYuan($amt),
            'bill_net_cents' => $billNet,
            'bill_net' => V6FinanceSupport::centsToYuan($billNet),
            'recon_diff_cents' => $diff,
            'recon_diff' => V6FinanceSupport::centsToYuan($diff),
            'recon_flag' => $diff === 0 ? '' : 'red',
            'status' => $st,
            'status_text' => self::BATCH_STATUS_TEXT[$st] ?? ('状态' . $st),
            'source' => (string)($b['source'] ?? ''),
            'voucher_no' => (string)($b['voucher_no'] ?? ''),
            'voucher_url' => V6FinanceSupport::strOrNull($b['voucher_url'] ?? null),
            'pay_time' => V6FinanceSupport::ts($b['pay_time'] ?? null),
            'paid_at' => V6FinanceSupport::ts($b['paid_at'] ?? null),
            'pay_operator_name' => V6FinanceSupport::strOrNull($b['pay_operator_name'] ?? null),
            'remark' => V6FinanceSupport::strOrNull($b['remark'] ?? null),
            'created_at' => V6FinanceSupport::ts($b['created_at'] ?? null),
            'can_pay' => $st === self::BST_PENDING,
        ];
    }

    /** 对账：结算单净额 vs 资金批次金额（差异非 0 → flag=red，前端标红） */
    private function batchRecon(array $bill, ?array $batch): array
    {
        $billNet = (int)($bill['net_amount_cents'] ?? 0);
        if (!$batch) {
            return [
                'ok' => false,
                'missing' => true,
                'batch_id' => 0,
                'batch_no' => '',
                'amount_cents' => 0,
                'amount' => V6FinanceSupport::centsToYuan(0),
                'bill_net_cents' => $billNet,
                'bill_net' => V6FinanceSupport::centsToYuan($billNet),
                'diff_cents' => $billNet,
                'diff' => V6FinanceSupport::centsToYuan($billNet),
                'flag' => 'red',
                'note' => '还没有资金批次（点「补入资金批次」生成）',
            ];
        }
        $amt = (int)($batch['amount_cents'] ?? 0);
        $diff = $amt - $billNet;
        return [
            'ok' => $diff === 0,
            'missing' => false,
            'batch_id' => (int)($batch['batch_id'] ?? 0),
            'batch_no' => (string)($batch['batch_no'] ?? ''),
            'amount_cents' => $amt,
            'amount' => V6FinanceSupport::centsToYuan($amt),
            'bill_net_cents' => $billNet,
            'bill_net' => V6FinanceSupport::centsToYuan($billNet),
            'diff_cents' => $diff,
            'diff' => V6FinanceSupport::centsToYuan($diff),
            'flag' => $diff === 0 ? '' : 'red',
            'note' => $diff === 0
                ? '结算单净额 = 资金批次金额（0 差异）'
                : '结算单净额与资金批次金额不一致（差异 ' . V6FinanceSupport::centsToYuan($diff) . ' 元），需人工核对',
        ];
    }

    private function operatorOf(array $ctx): array
    {
        $name = V6FinanceSupport::strOrNull((string)($ctx['admin']['account'] ?? '')) ?? 'system';
        return [
            'id' => (int)($ctx['operator_id'] ?? 0),
            'name' => mb_substr($name, 0, 64),
        ];
    }

    // ==================================================================
    // 四、提现联动（只读上限 + 复用既有提现接口）
    // ==================================================================

    /** 商户可提现额度（结算单口径） */
    public function withdrawable(int $merId): array
    {
        if ($merId <= 0) {
            return $this->fail(400, 'PARAM_INVALID', '缺少商户身份');
        }
        $degraded = [];
        $detail = [];
        $confirmedNet = 0;
        $paidNet = 0;
        $pendingNet = 0;
        $batchPendingNet = 0; // 已确认但已进资金批次（待打款）→ 不再计入可提现，防同一笔钱两条出口
        $bills = [];
        try {
            $rows = Db::name(self::T_BILL)->where('mer_id', $merId)->order('period asc, bill_id asc')->select()->toArray();
            $bMap = $this->batchMap(array_map(static fn($b) => (int)$b['bill_id'], $rows));
            foreach ($rows as $b) {
                $st = (int)$b['status'];
                if ($st === self::ST_CONFIRMED) {
                    $bt = $bMap[(int)$b['bill_id']] ?? null;
                    if ($bt && (int)$bt['status'] === self::BST_PENDING) {
                        // 已进资金批次、等平台打款：不再作为提现来源（否则同一笔钱可被提现+打款各领一次）
                        $batchPendingNet += (int)$b['net_amount_cents'];
                    } else {
                        $confirmedNet += (int)$b['net_amount_cents'];
                    }
                    $bills[] = $this->billView($b, $bt, true);
                } elseif ($st === self::ST_PAID) {
                    $paidNet += (int)$b['net_amount_cents'];
                } elseif ($st === self::ST_PENDING) {
                    $pendingNet += (int)$b['net_amount_cents'];
                }
            }
        } catch (\Throwable $e) {
            $degraded[] = 'settle.bill.table_unavailable';
            $detail['settle.bill.table_unavailable'] = '结算单表不可用，请先执行 DDL';
        }
        $used = $this->usedCents($merId);
        $available = $confirmedNet - $used;
        if ($available < 0) {
            $available = 0;
            $degraded[] = 'settle.withdraw.over_used';
            $detail['settle.withdraw.over_used'] = '已占用提现额大于已确认结算单金额（可能含手工调账），可提现按 0 处理，请平台核对';
        }
        // 商户余额（既有真源之一）：申请仍由既有接口校验余额，这里只做提示
        $balanceCents = null;
        try {
            $balanceCents = V6FinanceSupport::merchantBalanceCents($merId);
        } catch (\Throwable $e) {
            $balanceCents = null;
        }
        return [
            'ok' => true,
            'data' => [
                'mer_id' => $merId,
                'confirmed_amount_cents' => $confirmedNet,
                'confirmed_amount' => V6FinanceSupport::centsToYuan($confirmedNet),
                'batch_pending_amount_cents' => $batchPendingNet,
                'batch_pending_amount' => V6FinanceSupport::centsToYuan($batchPendingNet),
                'pending_amount_cents' => $pendingNet,
                'pending_amount' => V6FinanceSupport::centsToYuan($pendingNet),
                'paid_amount_cents' => $paidNet,
                'paid_amount' => V6FinanceSupport::centsToYuan($paidNet),
                'used_amount_cents' => $used,
                'used_amount' => V6FinanceSupport::centsToYuan($used),
                'withdrawable_cents' => $available,
                'withdrawable' => V6FinanceSupport::centsToYuan($available),
                'merchant_balance_cents' => $balanceCents,
                'merchant_balance' => $balanceCents === null ? null : V6FinanceSupport::centsToYuan($balanceCents),
                'bills' => $bills,
                'policy' => V6FinanceSupport::withdrawPolicy(),
                'note' => '可提现上限 = 已确认结算单金额 − 已占用（申请中/已通过）；已进资金批次待打款的结算单不再计入（防同一笔钱两条出口）。实际申请仍走既有提现接口（余额/手续费/审核规则不变）',
            ],
            'degraded' => $degraded,
            'degraded_detail' => $detail,
        ];
    }

    /**
     * 从结算单金额发起提现：先按结算单上限校验，再**原样调用既有提现服务**，
     * 成功后落关联行（哪些结算单被这笔提现用掉）。既有提现逻辑零改动。
     * @param array $input ['amount'=>'100.00','request_id'=>'..','financial_type'=>2,'remark'=>'']
     */
    public function withdrawApply(int $merId, int $adminId, array $ctx, array $input): array
    {
        $w = $this->withdrawable($merId);
        if (empty($w['ok'])) {
            return $w;
        }
        $available = (int)$w['data']['withdrawable_cents'];
        $amountText = trim((string)($input['amount'] ?? ''));
        $cents = V6FinanceSupport::toCents($amountText);
        if ($cents === null || $cents <= 0) {
            return $this->fail(400, 'PARAM_INVALID', '请填写正确的提现金额', ['field' => 'amount']);
        }
        if ($available <= 0) {
            return $this->fail(409, 'NO_SETTLE_AMOUNT', '当前没有「已确认」的结算单金额可提现', [
                'confirmed_amount' => $w['data']['confirmed_amount'],
                'pending_amount' => $w['data']['pending_amount'],
                'hint' => '结算单需平台确认后才可提现；待确认金额 ' . $w['data']['pending_amount'] . ' 元',
            ]);
        }
        if ($cents > $available) {
            return $this->fail(409, 'SETTLE_AMOUNT_EXCEEDED', '超出结算单可提现金额（可提现 ' . V6FinanceSupport::centsToYuan($available) . ' 元）', [
                'withdrawable' => V6FinanceSupport::centsToYuan($available),
                'amount' => V6FinanceSupport::centsToYuan($cents),
                'field' => 'amount',
            ]);
        }
        $requestId = trim((string)($input['request_id'] ?? ''));
        if ($requestId === '') {
            return $this->fail(400, 'PARAM_INVALID', '缺少 request_id（幂等键，8–64 位）', ['field' => 'request_id']);
        }
        // 幂等：同 request_id 已经落过关联行 → 直接回放
        try {
            $exist = Db::name(self::T_LINK)->where('mer_id', $merId)->where('request_id', $requestId)->find();
            if ($exist) {
                return ['ok' => true, 'data' => [
                    'financial_id' => (int)$exist['financial_id'],
                    'amount_cents' => (int)$exist['amount_cents'],
                    'amount' => V6FinanceSupport::centsToYuan((int)$exist['amount_cents']),
                    'idempotent' => true,
                    'from' => 'settle_bill',
                    'links' => [['bill_id' => (int)$exist['bill_id'], 'amount_cents' => (int)$exist['amount_cents']]],
                ], 'degraded' => [], 'degraded_detail' => []];
            }
        } catch (\Throwable $e) {
            // 关联表不可用：不阻断申请，但后面会降级声明
        }

        // ---- 调用既有提现服务（不改一行既有逻辑）----
        /** @var V6MerchantFinanceService $svc */
        $svc = app()->make(V6MerchantFinanceService::class);
        $res = $svc->withdrawApply($merId, $adminId, $ctx, [
            'amount' => $amountText,
            'request_id' => $requestId,
            'financial_type' => $input['financial_type'] ?? '',
            'remark' => $this->withdrawRemark($w['data'], (string)($input['remark'] ?? '')),
        ]);
        if (empty($res['ok'])) {
            return $res;
        }
        $financialId = (int)($res['data']['financial_id'] ?? 0);
        $degraded = (array)($res['degraded'] ?? []);
        $detail = (array)($res['degraded_detail'] ?? []);

        // ---- 落关联：按结算单时间先后占用 ----
        $links = [];
        $left = $cents;
        $now = V6FinanceSupport::now();
        try {
            $rows = Db::name(self::T_BILL)->where('mer_id', $merId)->where('status', self::ST_CONFIRMED)
                ->order('period asc, bill_id asc')->select()->toArray();
            $bMap = $this->batchMap(array_map(static fn($b) => (int)$b['bill_id'], $rows));
            foreach ($rows as $b) {
                if ($left <= 0) {
                    break;
                }
                $bt = $bMap[(int)$b['bill_id']] ?? null;
                if ($bt && (int)$bt['status'] === self::BST_PENDING) {
                    // 已进资金批次（待平台打款）的结算单不再被提现占用，避免同一笔钱两条出口
                    continue;
                }
                $billNet = (int)$b['net_amount_cents'];
                $usedForBill = $this->usedCents($merId, (int)$b['bill_id']);
                $free = $billNet - $usedForBill;
                if ($free <= 0) {
                    continue;
                }
                $take = min($free, $left);
                Db::name(self::T_LINK)->insert([
                    'bill_id' => (int)$b['bill_id'],
                    'bill_no' => (string)$b['bill_no'],
                    'mer_id' => $merId,
                    'financial_id' => $financialId,
                    'financial_sn' => V6FinanceSupport::strOrNull((string)($res['data']['financial_sn'] ?? '')) ?? '',
                    'amount_cents' => $take,
                    'request_id' => mb_substr($requestId, 0, 64),
                    'period' => (string)$b['period'],
                    'created_at' => $now,
                ]);
                $links[] = ['bill_id' => (int)$b['bill_id'], 'bill_no' => (string)$b['bill_no'], 'amount_cents' => $take, 'amount' => V6FinanceSupport::centsToYuan($take)];
                $left -= $take;
            }
            if ($left > 0) {
                $degraded[] = 'settle.withdraw.partial_link';
                $detail['settle.withdraw.partial_link'] = '这笔提现里有 ' . V6FinanceSupport::centsToYuan($left) . ' 元未能对应到结算单（可能来自商户余额的其他来源），已按部分关联记录';
            }
        } catch (\Throwable $e) {
            $degraded[] = 'settle.withdraw.link_failed';
            $detail['settle.withdraw.link_failed'] = '提现申请已成功，但结算单关联行写入失败：' . $e->getMessage();
        }

        $out = (array)$res['data'];
        $out['from'] = 'settle_bill';
        $out['links'] = $links;
        $out['degraded_detail'] = $detail;
        return ['ok' => true, 'data' => $out, 'degraded' => array_values(array_unique($degraded)), 'degraded_detail' => $detail];
    }

    private function withdrawRemark(array $w, string $remark): string
    {
        $prefix = '分润结算单提现（已确认 ' . (string)$w['confirmed_amount'] . ' 元，可提现 ' . (string)$w['withdrawable'] . ' 元）';
        $remark = trim($remark);
        $out = $remark === '' ? $prefix : $prefix . '；' . $remark;
        return mb_substr($out, 0, 100);
    }

    // ==================================================================
    // 内部
    // ==================================================================

    /** 取分润快照原始行（当月、非测试单） */
    private function sourceRows(string $start, string $end, int $merId = 0): array
    {
        $q = Db::name(self::T_PROFIT)
            ->where('create_time', '>=', $start . ' 00:00:00')
            ->where('create_time', '<=', $end . ' 23:59:59')
            ->whereIn('status', [1, 2, 3]);
        if ($merId > 0) {
            $q->where(function ($qq) use ($merId) {
                $qq->where('mer_id', $merId)->whereOr('bind_mer_id', $merId)->whereOr('attrib_mer_id', $merId);
            });
        }
        try {
            $q->where('is_test', 0);
        } catch (\Throwable $e) {
            // 列缺失：忽略测试单过滤（由调用方 degraded 提示）
        }
        $rows = $q->order('id asc')->select()->toArray();
        // 测试单隔离（与既有 TestDataIsolationService 同源：V6FinanceSupport 的排除 SQL 口径）
        $testMer = [];
        try {
            $testMer = V6FinanceSupport::testMerchantIds();
        } catch (\Throwable $e) {
            $testMer = [];
        }
        if ($testMer) {
            $rows = array_values(array_filter($rows, static function ($r) use ($testMer) {
                return !in_array((int)$r['mer_id'], $testMer, true);
            }));
        }
        return $rows;
    }

    /**
     * 预取窗口内快照的退款冲正段（eb_meishida_profit_reversal.items_json，status=1）。
     * 读异常 / 冲正表不可用 → 返回 []（按快照原额继续）但记 degraded: refund_deltas_read_failed，不静默。
     * @param array<int,string> $degraded
     * @param array<string,string> $detail
     * @return array<int,array{platform:int,channel:int,merchant:array<string,int>,roles:array<string,int>,total:int}>
     */
    private function loadRefundDeltas(array $rows, array &$degraded = [], array &$detail = []): array
    {
        $ids = [];
        foreach ($rows as $r) {
            $pid = (int)($r['id'] ?? 0);
            if ($pid > 0) {
                $ids[] = $pid;
            }
        }
        $ids = array_values(array_unique($ids));
        if (!$ids) {
            return [];
        }
        try {
            /** @var ProfitRefundReversalRepository $rev */
            $rev = app()->make(ProfitRefundReversalRepository::class);
            if (!$rev->tableReady()) {
                $degraded[] = 'refund_deltas_read_failed';
                $detail['refund_deltas_read_failed'] = '退款冲正表不可用：本次未扣减部分退款冲正（按快照原额出账），请人工核对';
                return [];
            }
            return $rev->refundDeltas($ids);
        } catch (\Throwable $e) {
            // 冲正表读异常：不静默——按旧口径继续，但置 degraded 标记
            $degraded[] = 'refund_deltas_read_failed';
            $detail['refund_deltas_read_failed'] = '退款冲正读取失败：本次未扣减部分退款冲正（按快照原额出账），请人工核对';
            return [];
        }
    }

    /** 某主体份额应叠加的累计退款冲减分（负数；bind → bind_merchant 桶，deal/merchant → deal_merchant/merchant 桶） */
    private function refundDeltaOf(array $deltas, array $row, array $subject): int
    {
        $pid = (int)($row['id'] ?? 0);
        $merId = (int)($subject['mer_id'] ?? 0);
        if ($pid <= 0 || $merId <= 0 || !isset($deltas[$pid])) {
            return 0;
        }
        $bucket = ((string)($subject['role'] ?? '') === 'bind') ? 'bind' : 'deal';
        return (int)($deltas[$pid]['merchant'][$merId . '|' . $bucket] ?? 0);
    }

    /**
     * 单行快照 → 主体份额列表 [{mer_id, role, amount_cents}]
     * role: bind 绑定方 / deal 成交方 / merchant 成交商户（旧快照）
     */
    private function subjectsOf(array $p, int $lineType): array
    {
        // 两线新快照（W1-C）：金额一律取 distribute_json 快照分（不 round 重算），
        // 自店联盟单同时产出 bind_merchant 50% 与 deal_merchant 10%（合计 60%）。
        $profitLine = (string)($p['profit_line'] ?? '');
        if ($profitLine === 'natural' || $profitLine === 'alliance') {
            return $this->twoLineSubjects($p, $profitLine);
        }
        $profitCents = (int)round((float)($p['profit_amount'] ?? 0) * 100);
        $splitType = (int)($p['split_type'] ?? 0);
        $bindMerId = (int)($p['bind_mer_id'] ?? 0);
        $attribMerId = (int)($p['attrib_mer_id'] ?? 0);
        $dealMerId = $attribMerId > 0 ? $attribMerId : (int)$p['mer_id'];
        $bindRate = $p['bind_rate'] !== null ? (float)$p['bind_rate'] : null;
        $dealRate = $p['deal_rate'] !== null ? (float)$p['deal_rate'] : null;
        $lines = $this->linesOf($p);
        $out = [];

        // 对外合作线：绑定方 + 成交方两段（没有绑定方时就是成交商户全拿）
        if ($lineType === 2) {
            if ($bindMerId > 0) {
                $out[] = [
                    'mer_id' => $bindMerId,
                    'role' => 'bind',
                    'amount_cents' => $this->subjectCents($lines, 'bind_merchant', $bindRate, $profitCents),
                ];
            }
            if ($dealMerId > 0 && $dealMerId !== $bindMerId) {
                // V4.1 对外合作快照没有 deal_merchant 角色（只有 platform / external_distributor），
                // 且 deal_rate 列为 0.00 → 旧逻辑按 0% 算成 0；商户应得取快照 merchant_gross / 毛利三段差
                $dealCents = $this->subjectCents($lines, 'deal_merchant', $dealRate, $profitCents);
                if ($dealCents === 0) {
                    $dealCents = $this->merchantFallbackCents($p, $profitCents);
                }
                $out[] = [
                    'mer_id' => $dealMerId,
                    'role' => 'deal',
                    'amount_cents' => $dealCents,
                ];
            }
            return array_values(array_filter($out, static fn($s) => $s['mer_id'] > 0));
        }

        if ($splitType === 2) { // 自店单：绑定方拿
            if ($bindMerId > 0) {
                $out[] = [
                    'mer_id' => $bindMerId,
                    'role' => 'bind',
                    'amount_cents' => $this->subjectCents($lines, 'bind_merchant', $bindRate, $profitCents),
                ];
            }
        } elseif ($splitType === 3) { // 联盟跨店：绑定方 50 / 成交方 10
            if ($bindMerId > 0) {
                $out[] = [
                    'mer_id' => $bindMerId,
                    'role' => 'bind',
                    'amount_cents' => $this->subjectCents($lines, 'bind_merchant', $bindRate, $profitCents),
                ];
            }
            if ($dealMerId > 0) {
                $out[] = [
                    'mer_id' => $dealMerId,
                    'role' => 'deal',
                    'amount_cents' => $this->subjectCents($lines, 'deal_merchant', $dealRate, $profitCents),
                ];
            }
        } elseif ($splitType === 1) { // 散客单：成交商户拿
            if ($dealMerId > 0) {
                $dealCents = $this->subjectCents($lines, 'deal_merchant', $dealRate, $profitCents);
                if ($dealCents === 0) {
                    $dealCents = $this->merchantFallbackCents($p, $profitCents);
                }
                $out[] = [
                    'mer_id' => $dealMerId,
                    'role' => 'deal',
                    'amount_cents' => $dealCents,
                ];
            }
        } else { // 历史快照：商户毛利
            $merchantCents = (int)round((float)($p['merchant_gross'] ?? 0) * 100);
            if ((int)$p['mer_id'] > 0 && $merchantCents !== 0) {
                $out[] = ['mer_id' => (int)$p['mer_id'], 'role' => 'merchant', 'amount_cents' => $merchantCents];
            }
        }
        // 兜底：完全没有主体（例如散客单 deal 段缺失）→ 商户毛利归成交商户
        if (!$out) {
            $merchantCents = (int)round((float)($p['merchant_gross'] ?? 0) * 100);
            if ((int)$p['mer_id'] > 0 && $merchantCents !== 0) {
                $out[] = ['mer_id' => (int)$p['mer_id'], 'role' => 'merchant', 'amount_cents' => $merchantCents];
            }
        }
        return $out;
    }

    /**
     * 两线新快照主体份额（W1-C）：直接用 distribute_json 快照整数分，不按比例重算。
     *   alliance：items[] 中 bind_merchant（绑定商户 50%）与 deal_merchant（成交商户 10%）各成一段；
     *             自店（bind=deal）两行同 mer_id，两段都产出（15.00 + 3.00 = 18.00）。
     *   natural ：distribute.merchant.cents（成交商户固定 10%）归成交商户。
     */
    private function twoLineSubjects(array $p, string $profitLine): array
    {
        $dist = json_decode((string)($p['distribute_json'] ?? ''), true);
        $dist = is_array($dist) ? $dist : [];
        $out = [];
        if ($profitLine === 'alliance') {
            foreach ((array)($dist['items'] ?? []) as $it) {
                if (!is_array($it)) {
                    continue;
                }
                $rk = (string)($it['role_key'] ?? '');
                if ($rk !== 'bind_merchant' && $rk !== 'deal_merchant') {
                    continue;
                }
                $merId = (int)($it['mer_id'] ?? 0);
                if ($merId <= 0) {
                    continue;
                }
                $cents = isset($it['cents'])
                    ? (int)$it['cents']
                    : (int)round((float)($it['amount'] ?? 0) * 100);
                $out[] = [
                    'mer_id' => $merId,
                    'role' => $rk === 'bind_merchant' ? 'bind' : 'deal',
                    'amount_cents' => $cents,
                ];
            }
            if (!$out) {
                // 异常兜底：items 缺失时按快照列（bind_mer_id/merchant_gross）不给负数
                $bindMerId = (int)($p['bind_mer_id'] ?? 0);
                if ($bindMerId > 0) {
                    $out[] = ['mer_id' => $bindMerId, 'role' => 'bind', 'amount_cents' => 0];
                }
            }
            return $out;
        }
        // natural：成交商户 10% 段（distribute.merchant.cents 快照值）
        $merId = (int)($p['mer_id'] ?? 0);
        if ($merId > 0) {
            if (isset($dist['merchant']['cents'])) {
                $cents = (int)$dist['merchant']['cents'];
            } elseif (isset($dist['merchant']['amount'])) {
                $cents = (int)round((float)$dist['merchant']['amount'] * 100);
            } else {
                $cents = (int)round((float)($p['merchant_gross'] ?? 0) * 100);
            }
            if ($cents !== 0) {
                $out[] = ['mer_id' => $merId, 'role' => 'deal', 'amount_cents' => $cents];
            }
        }
        return $out;
    }

    private function subjectCents(array $lines, string $roleKey, ?float $rate, int $profitCents): int
    {
        if (isset($lines[$roleKey]['amount_cents']) && $lines[$roleKey]['amount_cents'] !== null) {
            return (int)$lines[$roleKey]['amount_cents'];
        }
        if ($rate !== null) {
            return (int)round($profitCents * $rate / 100);
        }
        return 0;
    }

    /** 快照里没有角色明细/比例为 0 时，商户应得回落：merchant_gross → 毛利 − 平台 − 职人 */
    private function merchantFallbackCents(array $p, int $profitCents): int
    {
        $mg = (int)round((float)($p['merchant_gross'] ?? 0) * 100);
        if ($mg !== 0) {
            return $mg;
        }
        $pf = (int)round((float)($p['platform_fee'] ?? 0) * 100);
        $df = (int)round((float)($p['distributor_fee'] ?? 0) * 100);
        if ($pf !== 0 || $df !== 0) {
            return $profitCents - $pf - $df;
        }
        return 0;
    }

    /** lines_json / distribute_json → {role_key: {rate, amount_cents}}（两线新结构按快照分，不重算） */
    private function linesOf(array $p): array
    {
        $profitLine = (string)($p['profit_line'] ?? '');
        if ($profitLine === 'natural' || $profitLine === 'alliance') {
            $d = json_decode((string)($p['distribute_json'] ?? ''), true);
            if (is_array($d) && isset($d['items']) && is_array($d['items']) && !array_is_list($d)) {
                $out = [];
                foreach ($d['items'] as $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $key = (string)($row['role_key'] ?? '');
                    if ($key === '') {
                        continue;
                    }
                    $cents = isset($row['cents']) && is_numeric($row['cents'])
                        ? (int)$row['cents']
                        : (isset($row['amount']) && is_numeric($row['amount']) ? (int)round((float)$row['amount'] * 100) : null);
                    $rate = isset($row['ratio']) && is_numeric($row['ratio']) ? round((float)$row['ratio'], 2) : null;
                    if (isset($out[$key]) && $out[$key]['amount_cents'] !== null && $cents !== null) {
                        $out[$key]['amount_cents'] += $cents;
                    } else {
                        $out[$key] = ['rate' => $rate, 'amount_cents' => $cents];
                    }
                }
                foreach (['platform', 'merchant'] as $seg) {
                    if (isset($d[$seg]) && is_array($d[$seg])) {
                        $cents = isset($d[$seg]['cents']) && is_numeric($d[$seg]['cents'])
                            ? (int)$d[$seg]['cents']
                            : (isset($d[$seg]['amount']) && is_numeric($d[$seg]['amount']) ? (int)round((float)$d[$seg]['amount'] * 100) : null);
                        $out[$seg] = ['rate' => null, 'amount_cents' => $cents];
                    }
                }
                if ($out) {
                    return $out;
                }
            }
        }
        $candidates = [trim((string)($p['lines_json'] ?? '')), trim((string)($p['distribute_json'] ?? ''))];
        foreach ($candidates as $raw) {
            if ($raw === '') {
                continue;
            }
            $d = json_decode($raw, true);
            if (!is_array($d)) {
                continue;
            }
            $list = isset($d['lines']) && is_array($d['lines']) ? $d['lines'] : $d;
            $out = [];
            foreach ((array)$list as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $key = (string)($row['role_key'] ?? $row['key'] ?? '');
                if ($key === '') {
                    continue;
                }
                $cents = null;
                if (isset($row['cents']) && is_numeric($row['cents'])) {
                    $cents = (int)round((float)$row['cents']);
                } elseif (isset($row['amount']) && is_numeric($row['amount'])) {
                    $cents = (int)round((float)$row['amount'] * 100);
                }
                $rate = null;
                if (isset($row['rate']) && is_numeric($row['rate'])) {
                    $rate = round((float)$row['rate'], 2);
                }
                $out[$key] = ['rate' => $rate, 'amount_cents' => $cents];
            }
            if ($out) {
                return $out;
            }
        }
        return [];
    }

    private function lineTypeOf(array $p): int
    {
        // 两线新快照：自然单=3 / 联盟内单=4（旧快照 profit_line='' 保持 1/2 口径不变）
        $pl = (string)($p['profit_line'] ?? '');
        if ($pl === 'natural') {
            return 3;
        }
        if ($pl === 'alliance') {
            return 4;
        }
        $v = isset($p['line_type']) && $p['line_type'] !== null ? (int)$p['line_type'] : 0;
        return $v === 2 ? 2 : 1;
    }

    /** 结算单线别文案（W1-S2-2：新两线用 自然单/联盟内单；旧快照统一「历史快照」） */
    private function lineTypeText(int $lineType): string
    {
        if ($lineType === 3) {
            return '自然单';
        }
        if ($lineType === 4) {
            return '联盟内单';
        }
        return '历史快照';
    }

    private function sumItems(array $items): array
    {
        $out = [
            'amount_cents' => 0,
            'settle_amount_cents' => 0,
            'profit_amount_cents' => 0,
            'platform_amount_cents' => 0,
            'bind_amount_cents' => 0,
            'deal_amount_cents' => 0,
            'min_profit_id' => 0,
            'max_profit_id' => 0,
        ];
        foreach ($items as $it) {
            $out['amount_cents'] += (int)$it['merchant_amount_cents'];
            $out['settle_amount_cents'] += (int)$it['settle_amount_cents'];
            $out['profit_amount_cents'] += (int)$it['profit_amount_cents'];
            $out['platform_amount_cents'] += (int)$it['platform_amount_cents'];
            if ((string)$it['role'] === 'bind') {
                $out['bind_amount_cents'] += (int)$it['merchant_amount_cents'];
            } elseif ((string)$it['role'] === 'deal') {
                $out['deal_amount_cents'] += (int)$it['merchant_amount_cents'];
            }
            $pid = (int)$it['order_profit_id'];
            if ($out['min_profit_id'] === 0 || $pid < $out['min_profit_id']) {
                $out['min_profit_id'] = $pid;
            }
            if ($pid > $out['max_profit_id']) {
                $out['max_profit_id'] = $pid;
            }
        }
        return $out;
    }

    /** 单张结算单实时对账：单金额 vs Σ明细 vs 源快照 */
    private function reconOfBill(array $bill): array
    {
        $billId = (int)$bill['bill_id'];
        $itemSum = 0;
        $profitIds = [];
        $okTable = true;
        try {
            $rows = Db::name(self::T_ITEM)->where('bill_id', $billId)->field('merchant_amount_cents,order_profit_id')->select()->toArray();
            foreach ($rows as $r) {
                $itemSum += (int)$r['merchant_amount_cents'];
                $profitIds[] = (int)$r['order_profit_id'];
            }
        } catch (\Throwable $e) {
            $okTable = false;
        }
        $gross = (int)$bill['gross_amount_cents'];
        $rev = (int)$bill['reversal_amount_cents'];
        $net = (int)$bill['net_amount_cents'];
        // 源快照重算（同一批 profit 行的本店份额；含部分退款冲减；status=3 全额退款不再贡献份额）
        $liveCents = null;
        $degraded = [];
        $detail = [];
        if ($okTable && $profitIds) {
            try {
                $liveCents = 0;
                // 注意：refundDeltas 以 profit_id 为整数键，不能 array_merge（会重排数字键）→ 一次预取
                $refundDeltas = $this->loadRefundDeltas(array_map(static function ($pid) {
                    return ['id' => (int)$pid];
                }, $profitIds), $degraded, $detail);
                foreach (array_chunk($profitIds, 500) as $chunk) {
                    $srcRows = Db::name(self::T_PROFIT)->whereIn('id', $chunk)->select()->toArray();
                    foreach ($srcRows as $p) {
                        $pStatus = (int)($p['status'] ?? 1);
                        // S2-N1：出账后整单全额退款（status=3）→ 该快照实时净额归 0（live_diff 标红，不把原份额算回）
                        if ($pStatus === 3) {
                            continue;
                        }
                        foreach ($this->subjectsOf($p, $this->lineTypeOf($p)) as $s) {
                            if ((int)$s['mer_id'] === (int)$bill['mer_id']) {
                                $liveCents += (int)$s['amount_cents'] + $this->refundDeltaOf($refundDeltas, $p, $s);
                            }
                        }
                    }
                }
            } catch (\Throwable $e) {
                $liveCents = null;
            }
        }
        $diff = $itemSum - $gross;
        $liveDiff = $liveCents === null ? null : ($liveCents - $gross);
        $ok = $okTable && $diff === 0 && ($liveCents === null || $liveDiff === 0);
        return [
            'ok' => $ok,
            'item_sum_cents' => $itemSum,
            'item_sum' => V6FinanceSupport::centsToYuan($itemSum),
            'gross_amount_cents' => $gross,
            'gross_amount' => V6FinanceSupport::centsToYuan($gross),
            'reversal_amount_cents' => $rev,
            'reversal_amount' => V6FinanceSupport::centsToYuan($rev),
            'net_amount_cents' => $net,
            'net_amount' => V6FinanceSupport::centsToYuan($net),
            'item_diff_cents' => $diff,
            'item_diff' => V6FinanceSupport::centsToYuan($diff),
            'live_amount_cents' => $liveCents,
            'live_amount' => $liveCents === null ? null : V6FinanceSupport::centsToYuan($liveCents),
            'live_diff_cents' => $liveDiff,
            'live_diff' => $liveDiff === null ? null : V6FinanceSupport::centsToYuan($liveDiff),
            'flag' => $ok ? '' : 'red',
            'degraded' => array_values(array_unique($degraded)),
            'degraded_detail' => $detail,
            'note' => $ok
                ? '结算单金额 = 明细合计 = 分润快照重算（0 差异）'
                : '存在差异：明细合计 ' . V6FinanceSupport::centsToYuan($itemSum) . ' 元 vs 结算单 ' . V6FinanceSupport::centsToYuan($gross)
                    . ' 元；快照重算 ' . ($liveCents === null ? '不可用' : V6FinanceSupport::centsToYuan($liveCents) . ' 元'),
        ];
    }

    /** 已占用（申请中/已通过；驳回 status=-1 自动释放） */
    private function usedCents(int $merId, int $billId = 0): int
    {
        if ($merId <= 0) {
            return 0;
        }
        try {
            $prefix = (string)Db::connect()->getConfig('prefix');
            $sql = 'SELECT COALESCE(SUM(l.amount_cents), 0) AS c'
                . ' FROM ' . $prefix . self::T_LINK . ' l'
                . ' LEFT JOIN ' . $prefix . self::T_FINANCIAL . ' f ON f.financial_id = l.financial_id'
                . ' WHERE l.mer_id = :mer AND (f.status IS NULL OR f.status <> -1)';
            $bind = ['mer' => $merId];
            if ($billId > 0) {
                $sql .= ' AND l.bill_id = :bid';
                $bind['bid'] = $billId;
            }
            $rows = Db::query($sql, $bind);
            return (int)round((float)($rows[0]['c'] ?? 0));
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /** 列表底部汇总（按当前筛选） */
    private function summaryOf(array $scope, array $filters): array
    {
        try {
            $q = Db::name(self::T_BILL);
            if (!empty($scope['merchant_scope'])) {
                $q->where('mer_id', (int)$scope['mer_id']);
            } elseif (!empty($filters['mer_id'])) {
                $q->where('mer_id', (int)$filters['mer_id']);
            }
            if (!empty($filters['period'])) {
                $q->where('period', (string)$filters['period']);
            }
            $rows = $q->field('bill_id,status,net_amount_cents,reversal_amount_cents,order_count,recon_diff_cents')->select()->toArray();
        } catch (\Throwable $e) {
            return null;
        }
        $out = [
            'bill_count' => 0,
            'order_count' => 0,
            'net_total_cents' => 0,
            'pending_cents' => 0,
            'confirmed_cents' => 0,
            'paid_cents' => 0,
            'reversal_total_cents' => 0,
            'diff_bill_count' => 0,
            // 资金批次口径（结算单确认后自动入批）
            'batch_pending_cents' => 0,
            'batch_pending_count' => 0,
            'batch_missing_count' => 0,
            'batch_diff_count' => 0,
        ];
        foreach ($rows as $r) {
            $out['bill_count']++;
            $out['order_count'] += (int)$r['order_count'];
            $out['net_total_cents'] += (int)$r['net_amount_cents'];
            $out['reversal_total_cents'] += (int)$r['reversal_amount_cents'];
            if ((int)$r['recon_diff_cents'] !== 0) {
                $out['diff_bill_count']++;
            }
            $st = (int)$r['status'];
            if ($st === self::ST_PENDING) {
                $out['pending_cents'] += (int)$r['net_amount_cents'];
            } elseif ($st === self::ST_CONFIRMED) {
                $out['confirmed_cents'] += (int)$r['net_amount_cents'];
            } elseif ($st === self::ST_PAID) {
                $out['paid_cents'] += (int)$r['net_amount_cents'];
            }
        }
        // 资金批次对账：待打款金额 / 未入批单数 / 金额不一致单数（差异标红）
        try {
            $bMap = $this->batchMap(array_map(static fn($r) => (int)$r['bill_id'], $rows));
            foreach ($rows as $r) {
                $bt = $bMap[(int)$r['bill_id']] ?? null;
                if (!$bt) {
                    if ((int)$r['status'] === self::ST_CONFIRMED) {
                        $out['batch_missing_count']++;
                    }
                    continue;
                }
                if ((int)$bt['status'] === self::BST_PENDING) {
                    $out['batch_pending_cents'] += (int)$bt['amount_cents'];
                    $out['batch_pending_count']++;
                }
                if ((int)$bt['amount_cents'] !== (int)$r['net_amount_cents']) {
                    $out['batch_diff_count']++;
                }
            }
        } catch (\Throwable $e) {
            // 批次表未建（未跑 04 DDL）时汇总按 0 处理
        }
        foreach (['net_total_cents', 'pending_cents', 'confirmed_cents', 'paid_cents', 'reversal_total_cents', 'batch_pending_cents'] as $k) {
            $out[$k . '_yuan'] = V6FinanceSupport::centsToYuan($out[$k]);
        }
        return $out;
    }

    private function billView(array $r, ?array $batch = null, bool $batchLoaded = false): array
    {
        $st = (int)($r['status'] ?? self::ST_PENDING);
        $net = (int)($r['net_amount_cents'] ?? 0);
        $gross = (int)($r['gross_amount_cents'] ?? 0);
        $lineType = (int)($r['line_type'] ?? 1);
        $out = [
            'bill_id' => (int)($r['bill_id'] ?? 0),
            'bill_no' => (string)($r['bill_no'] ?? ''),
            'period' => (string)($r['period'] ?? ''),
            'period_start' => V6FinanceSupport::strOrNull($r['period_start'] ?? null),
            'period_end' => V6FinanceSupport::strOrNull($r['period_end'] ?? null),
            'mer_id' => (int)($r['mer_id'] ?? 0),
            'mer_name' => (string)($r['mer_name'] ?? ''),
            'line_type' => $lineType,
            'line_type_text' => $this->lineTypeText($lineType),
            'status' => $st,
            'status_text' => self::STATUS_TEXT[$st] ?? ('状态' . $st),
            'order_count' => (int)($r['order_count'] ?? 0),
            'gross_amount_cents' => $gross,
            'gross_amount' => V6FinanceSupport::centsToYuan($gross),
            'sell_amount_cents' => (int)($r['sell_amount_cents'] ?? 0),
            'sell_amount' => V6FinanceSupport::centsToYuan((int)($r['sell_amount_cents'] ?? 0)),
            'profit_amount_cents' => (int)($r['profit_amount_cents'] ?? 0),
            'profit_amount' => V6FinanceSupport::centsToYuan((int)($r['profit_amount_cents'] ?? 0)),
            'platform_amount_cents' => (int)($r['platform_amount_cents'] ?? 0),
            'platform_amount' => V6FinanceSupport::centsToYuan((int)($r['platform_amount_cents'] ?? 0)),
            'bind_amount_cents' => (int)($r['bind_amount_cents'] ?? 0),
            'bind_amount' => V6FinanceSupport::centsToYuan((int)($r['bind_amount_cents'] ?? 0)),
            'deal_amount_cents' => (int)($r['deal_amount_cents'] ?? 0),
            'deal_amount' => V6FinanceSupport::centsToYuan((int)($r['deal_amount_cents'] ?? 0)),
            'reversal_count' => (int)($r['reversal_count'] ?? 0),
            'reversal_amount_cents' => (int)($r['reversal_amount_cents'] ?? 0),
            'reversal_amount' => V6FinanceSupport::centsToYuan((int)($r['reversal_amount_cents'] ?? 0)),
            'net_amount_cents' => $net,
            'net_amount' => V6FinanceSupport::centsToYuan($net),
            'recon_diff_cents' => (int)($r['recon_diff_cents'] ?? 0),
            'recon_diff' => V6FinanceSupport::centsToYuan((int)($r['recon_diff_cents'] ?? 0)),
            'recon_flag' => (int)($r['recon_diff_cents'] ?? 0) === 0 ? '' : 'red',
            'operator_name' => V6FinanceSupport::strOrNull($r['operator_name'] ?? null),
            'confirm_operator_name' => V6FinanceSupport::strOrNull($r['confirm_operator_name'] ?? null),
            'pay_operator_name' => V6FinanceSupport::strOrNull($r['pay_operator_name'] ?? null),
            'remark' => V6FinanceSupport::strOrNull($r['remark'] ?? null),
            'created_at' => V6FinanceSupport::ts($r['created_at'] ?? null),
            'confirmed_at' => V6FinanceSupport::ts($r['confirmed_at'] ?? null),
            'paid_at' => V6FinanceSupport::ts($r['paid_at'] ?? null),
            'can_confirm' => $st === self::ST_PENDING,
            'can_withdraw' => $st === self::ST_CONFIRMED,
            'dry_run' => !empty($r['dry_run']),
        ];
        // ★ 结算单 → 资金批次（确认自动入批；未传批次时按需查一次，列表页用 batchMap 预取避免 N+1）
        if (!$batchLoaded && $batch === null && (int)($r['bill_id'] ?? 0) > 0) {
            $batch = $this->batchOf((int)$r['bill_id']);
        }
        $out['batch'] = $batch ? $this->batchView($batch) : null;
        $out['batch_no'] = $batch ? (string)($batch['batch_no'] ?? '') : '';
        $out['batch_status'] = $batch ? (int)($batch['status'] ?? self::BST_PENDING) : null;
        $out['batch_status_text'] = $batch ? (self::BATCH_STATUS_TEXT[(int)($batch['status'] ?? 0)] ?? '') : '未入批';
        $out['batch_amount_cents'] = $batch ? (int)($batch['amount_cents'] ?? 0) : 0;
        $out['batch_amount'] = V6FinanceSupport::centsToYuan($out['batch_amount_cents']);
        $out['batch_recon'] = $this->batchRecon($r, $batch);
        // 已确认但还没入批（老单/异常）→ 平台可一键补入；入批后待打款 → 可打款登记
        $out['can_ensure_batch'] = $st === self::ST_CONFIRMED && !$batch;
        $out['can_pay_batch'] = $st === self::ST_CONFIRMED && $batch && (int)($batch['status'] ?? 0) === self::BST_PENDING;
        return $out;
    }

    private function merchantNames(array $merIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $merIds))));
        if (!$ids) {
            return [];
        }
        try {
            return Db::name(self::T_MERCHANT)->whereIn('mer_id', $ids)->column('mer_name', 'mer_id');
        } catch (\Throwable $e) {
            return [];
        }
    }

    private function genBillNo(string $month, int $merId, int $lineType): string
    {
        return 'PB' . str_replace('-', '', $month) . '-M' . $merId . '-L' . $lineType;
    }

    private function fail(int $http, string $code, string $msg, array $data = []): array
    {
        return ['ok' => false, 'http' => $http, 'code' => $code, 'msg' => $msg, 'data' => $data];
    }
}
