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
// |   ④ 冲正行（status=3）单列 reversal_amount，net = gross − reversal；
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
        $groups = [];   // key => ['mer_id'=>, 'line_type'=>, 'items'=>[], 'reversal'=>...]
        $reversal = []; // key => ['count'=>, 'cents'=>]
        foreach ($rows as $r) {
            $lineType = $this->lineTypeOf($r);
            $status = (int)($r['status'] ?? 1);
            $subjects = $this->subjectsOf($r, $lineType);
            if ($status === 3) {
                // 冲正单：不计入正项，单列冲减（仅在能定位到本店时计入）
                foreach ($subjects as $s) {
                    $k = $s['mer_id'] . '|' . $lineType;
                    if (!isset($reversal[$k])) {
                        $reversal[$k] = ['count' => 0, 'cents' => 0];
                    }
                    $reversal[$k]['count']++;
                    $reversal[$k]['cents'] += (int)$s['amount_cents'];
                }
                continue;
            }
            foreach ($subjects as $s) {
                if ((int)$s['mer_id'] <= 0) {
                    continue;
                }
                $k = $s['mer_id'] . '|' . $lineType;
                if (!isset($groups[$k])) {
                    $groups[$k] = ['mer_id' => (int)$s['mer_id'], 'line_type' => $lineType, 'items' => []];
                }
                $groups[$k]['items'][] = [
                    'order_id' => (int)$r['order_id'],
                    'order_profit_id' => (int)$r['id'],
                    'profit_amount_cents' => (int)round((float)$r['profit_amount'] * 100),
                    'settle_amount_cents' => (int)round((float)$r['settle_amount'] * 100),
                    'platform_amount_cents' => (int)round((float)$r['platform_fee'] * 100),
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
                'order_count' => count($items),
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
            'degraded' => [],
            'degraded_detail' => [],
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
        foreach ($rows as $r) {
            $list[] = $this->billView($r);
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
                'note' => '金额口径：本品牌作为分润主体（绑定方/成交方）应得；已出账=待平台确认，已确认才可申请提现',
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
        $view = $this->billView($bill);
        $view['items'] = [
            'list' => $items,
            'total' => $total,
            'page' => $page,
            'pageSize' => $pageSize,
        ];
        // 对账（实时复核：结算单金额 vs 明细 vs 源快照）
        $view['recon'] = $this->reconOfBill($bill);
        return ['ok' => true, 'data' => $view, 'degraded' => [], 'degraded_detail' => []];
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
        foreach ($rows as $r) {
            $lineType = $this->lineTypeOf($r);
            $status = (int)($r['status'] ?? 1);
            if ($status === 3) {
                // 冲正单：单列冲减（与生成时口径一致），不混进正项
                foreach ($this->subjectsOf($r, $lineType) as $s) {
                    $k = (int)$s['mer_id'] . '|' . $lineType;
                    if (!isset($liveRev[$k])) {
                        $liveRev[$k] = ['count' => 0, 'amount_cents' => 0];
                    }
                    $liveRev[$k]['count']++;
                    $liveRev[$k]['amount_cents'] += (int)$s['amount_cents'];
                }
                continue;
            }
            foreach ($this->subjectsOf($r, $lineType) as $s) {
                $k = (int)$s['mer_id'] . '|' . $lineType;
                if (!isset($live[$k])) {
                    $live[$k] = ['mer_id' => (int)$s['mer_id'], 'line_type' => $lineType, 'order_count' => 0, 'amount_cents' => 0];
                }
                $live[$k]['order_count']++;
                $live[$k]['amount_cents'] += (int)$s['amount_cents'];
            }
        }
        // 已生成的结算单
        $bills = [];
        try {
            $bs = Db::name(self::T_BILL)->where('period', $month)->select()->toArray();
            foreach ($bs as $b) {
                $bills[(int)$b['mer_id'] . '|' . (int)$b['line_type']] = $b;
            }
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
        foreach ($keys as $k) {
            [$merId, $lineType] = array_map('intval', explode('|', $k));
            $lv = $live[$k] ?? ['order_count' => 0, 'amount_cents' => 0];
            $rv = $liveRev[$k] ?? ['count' => 0, 'amount_cents' => 0];
            $b = $bills[$k] ?? null;
            $billNet = $b ? (int)$b['net_amount_cents'] : 0;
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
                'line_type_text' => $lineType === 2 ? '对外合作线' : '品牌联盟线',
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
                    'note' => $diffCount === 0
                        ? '该月结算单金额与分润快照重算完全一致（0 差异）'
                        : '有 ' . $diffCount . ' 行存在差异（常见原因：结算单生成后又发生退款冲正/手工重算）→ 需人工核对',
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
            $bill = Db::name(self::T_BILL)->where('bill_id', $billId)->find();
        } catch (\Throwable $e) {
            return $this->fail(503, 'DEPENDENCY_UNAVAILABLE', '结算单表不可用');
        }
        if (!$bill) {
            return $this->fail(404, 'BILL_NOT_FOUND', '结算单不存在');
        }
        $st = (int)$bill['status'];
        if ($st === self::ST_CONFIRMED) {
            return ['ok' => true, 'data' => ['bill' => $this->billView($bill), 'confirmed' => true, 'idempotent' => true], 'degraded' => [], 'degraded_detail' => []];
        }
        if ($st !== self::ST_PENDING) {
            return $this->fail(409, 'BILL_STATE_CONFLICT', '仅「待确认」结算单可确认（当前：' . (self::STATUS_TEXT[$st] ?? $st) . '）');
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
            return $this->fail(409, 'BILL_STATE_CONFLICT', '结算单状态已被并发修改，请刷新后重试');
        }
        Db::name(self::T_ITEM)->where('bill_id', $billId)->where('status', self::ST_PENDING)->update([
            'status' => self::ST_CONFIRMED,
            'updated_at' => $now,
        ]);
        $row = Db::name(self::T_BILL)->where('bill_id', $billId)->find();
        return ['ok' => true, 'data' => ['bill' => $this->billView($row), 'confirmed' => true, 'idempotent' => false], 'degraded' => [], 'degraded_detail' => []];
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
        $row = Db::name(self::T_BILL)->where('bill_id', $billId)->find();
        return ['ok' => true, 'data' => ['bill' => $this->billView($row), 'closed' => true], 'degraded' => [], 'degraded_detail' => []];
    }

    /** 标记已打款（平台线下打款登记；红线仅超管，由控制器判权） */
    public function markPaid(int $billId, array $ctx, string $remark = ''): array
    {
        if ($billId <= 0) {
            return $this->fail(400, 'PARAM_INVALID', '缺少 bill_id', ['field' => 'bill_id']);
        }
        $bill = Db::name(self::T_BILL)->where('bill_id', $billId)->find();
        if (!$bill) {
            return $this->fail(404, 'BILL_NOT_FOUND', '结算单不存在');
        }
        if ((int)$bill['status'] !== self::ST_CONFIRMED) {
            return $this->fail(409, 'BILL_STATE_CONFLICT', '仅「已确认」结算单可标记打款');
        }
        $now = V6FinanceSupport::now();
        Db::name(self::T_BILL)->where('bill_id', $billId)->update([
            'status' => self::ST_PAID,
            'pay_operator_id' => (int)($ctx['operator_id'] ?? 0),
            'pay_operator_name' => V6FinanceSupport::strOrNull((string)($ctx['admin']['account'] ?? '')) ?? '',
            'paid_at' => $now,
            'remark' => V6FinanceSupport::strOrNull(trim(((string)$bill['remark'] !== '' ? (string)$bill['remark'] . ' ｜ ' : '') . $remark)) ?? '',
            'updated_at' => $now,
        ]);
        Db::name(self::T_ITEM)->where('bill_id', $billId)->update(['status' => self::ST_PAID, 'updated_at' => $now]);
        $row = Db::name(self::T_BILL)->where('bill_id', $billId)->find();
        return ['ok' => true, 'data' => ['bill' => $this->billView($row), 'paid' => true], 'degraded' => [], 'degraded_detail' => []];
    }

    // ==================================================================
    // 四、提现联动（只读上限 + 复用既有提现接口）
    // ==================================================================

    /** 商户可提现额度（结算单口径） */
    public function withdrawable(int $merId): array
    {
        if ($merId <= 0) {
            return $this->fail(400, 'PARAM_INVALID', '缺少品牌身份');
        }
        $degraded = [];
        $detail = [];
        $confirmedNet = 0;
        $paidNet = 0;
        $pendingNet = 0;
        $bills = [];
        try {
            $rows = Db::name(self::T_BILL)->where('mer_id', $merId)->order('period asc, bill_id asc')->select()->toArray();
            foreach ($rows as $b) {
                $st = (int)$b['status'];
                if ($st === self::ST_CONFIRMED) {
                    $confirmedNet += (int)$b['net_amount_cents'];
                    $bills[] = $this->billView($b);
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
                'note' => '可提现上限 = 已确认结算单金额 − 已占用（申请中/已通过）。实际申请仍走既有提现接口（余额/手续费/审核规则不变）',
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
            foreach ($rows as $b) {
                if ($left <= 0) {
                    break;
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
     * 单行快照 → 主体份额列表 [{mer_id, role, amount_cents}]
     * role: bind 绑定方 / deal 成交方 / merchant 成交商户（旧快照）
     */
    private function subjectsOf(array $p, int $lineType): array
    {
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
                $out[] = [
                    'mer_id' => $dealMerId,
                    'role' => 'deal',
                    'amount_cents' => $this->subjectCents($lines, 'deal_merchant', $dealRate, $profitCents),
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
                $out[] = [
                    'mer_id' => $dealMerId,
                    'role' => 'deal',
                    'amount_cents' => $this->subjectCents($lines, 'deal_merchant', $dealRate, $profitCents),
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

    /** lines_json / distribute_json → {role_key: {rate, amount_cents}} */
    private function linesOf(array $p): array
    {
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
        $v = isset($p['line_type']) && $p['line_type'] !== null ? (int)$p['line_type'] : 0;
        return $v === 2 ? 2 : 1;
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
        // 源快照重算（同一批 profit 行的本店份额）
        $liveCents = null;
        if ($okTable && $profitIds) {
            try {
                $liveCents = 0;
                foreach (array_chunk($profitIds, 500) as $chunk) {
                    $rows = Db::name(self::T_PROFIT)->whereIn('id', $chunk)->select()->toArray();
                    foreach ($rows as $p) {
                        foreach ($this->subjectsOf($p, $this->lineTypeOf($p)) as $s) {
                            if ((int)$s['mer_id'] === (int)$bill['mer_id']) {
                                $liveCents += (int)$s['amount_cents'];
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
            $rows = $q->field('status,net_amount_cents,reversal_amount_cents,order_count,recon_diff_cents')->select()->toArray();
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
        foreach (['net_total_cents', 'pending_cents', 'confirmed_cents', 'paid_cents', 'reversal_total_cents'] as $k) {
            $out[$k . '_yuan'] = V6FinanceSupport::centsToYuan($out[$k]);
        }
        return $out;
    }

    private function billView(array $r): array
    {
        $st = (int)($r['status'] ?? self::ST_PENDING);
        $net = (int)($r['net_amount_cents'] ?? 0);
        $gross = (int)($r['gross_amount_cents'] ?? 0);
        $lineType = (int)($r['line_type'] ?? 1);
        return [
            'bill_id' => (int)($r['bill_id'] ?? 0),
            'bill_no' => (string)($r['bill_no'] ?? ''),
            'period' => (string)($r['period'] ?? ''),
            'period_start' => V6FinanceSupport::strOrNull($r['period_start'] ?? null),
            'period_end' => V6FinanceSupport::strOrNull($r['period_end'] ?? null),
            'mer_id' => (int)($r['mer_id'] ?? 0),
            'mer_name' => (string)($r['mer_name'] ?? ''),
            'line_type' => $lineType,
            'line_type_text' => $lineType === 2 ? '对外合作线' : '品牌联盟线',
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
