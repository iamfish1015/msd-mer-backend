<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 平台侧「结算/提现对账差异」服务
// +----------------------------------------------------------------------
// | 批次：settle-weekly-pay（资金闭环 R4）｜2026-12-19
// |
// | 回答一个问题：**账上写的、单据记的、实际打款的，三边对得上吗？**
// | 数据源（全部只读）：
// |   批次 eb_meishida_settlement_batch / 明细 eb_meishida_settlement_item
// |   分润快照 eb_meishida_order_profit（status 1待结算 / 2已结算 / 3已冲正）
// |   打款凭证 eb_meishida_settle_pay_voucher（target_type=settlement_batch|withdraw）
// |   提现单 eb_financial（status 0待审核/1已通过/-1已驳回；financial_status=1 已打款）
// |
// | 差异类型（severity 供前端排序）：
// |   batch_item_mismatch        批次金额 ≠ 明细合计                 high
// |   batch_item_count_mismatch  批次单量 ≠ 明细行数                 high
// |   paid_amount_mismatch       已打款凭证金额 ≠ 批次金额            high
// |   paid_without_voucher       批次已打款但没有凭证台账              medium
// |   batch_unpaid_overdue       已确认超 48h 未登记打款              medium
// |   settled_without_batch      快照已结算但没进任何批次（真丢单）    high
// |   reversed_after_paid        批次已打款后快照被冲正                high
// |   withdraw_unpaid_overdue    提现通过超 48h 未登记打款            medium
// |   withdraw_paid_without_voucher 提现已标记打款但无凭证台账         medium
// |   withdraw_amount_mismatch   提现打款凭证金额 ≠ 申请金额          high
// |
// | 缺数据规则（沿用 W3 口径）：表不可用 → degraded + list=[] + diff_total=null；
// |   「本期确实没有单据」→ 真实空态 list=[] + diff_total=0 + note 说明，不冒充缺数据。
// +----------------------------------------------------------------------

namespace app\common\services\v6\finance;

use think\facade\Db;

class V6ReconcileDiffService
{
    public const T_BATCH = 'meishida_settlement_batch';
    public const T_ITEM = 'meishida_settlement_item';
    public const T_ORDER_PROFIT = 'meishida_order_profit';
    public const T_VOUCHER = 'meishida_settle_pay_voucher';
    public const T_FINANCIAL = 'financial';

    public const V_TARGET_BATCH = 'settlement_batch';
    public const V_TARGET_WITHDRAW = 'withdraw';

    /** 明细返回上限（超出只给计数，不再拉行） */
    public const ROW_LIMIT = 200;

    /** 待打款超时阈值（小时） */
    public const UNPAID_ALERT_HOURS = 48;

    public function diff(array $params): array
    {
        $degraded = [];
        $detail = [];
        $list = [];
        $diffTotal = 0;
        $budget = self::ROW_LIMIT;

        // 兼容 period_start/period_end 写法（与 settle/preview、settle/generate 同一套入参习惯）
        $psAlias = trim((string)($params['period_start'] ?? ''));
        $peAlias = trim((string)($params['period_end'] ?? ''));
        if (trim((string)($params['period'] ?? '')) === '' && $psAlias !== '' && $peAlias !== '') {
            $params['period'] = $psAlias . '~' . $peAlias;
        }
        $period = V6FinanceSupport::parsePeriod($params);
        if (!$period['ok']) {
            return $this->paramError((string)$period['field'], (string)$period['msg']);
        }        $from = (string)$period['from'];
        $to = (string)$period['to'];
        $fromDate = substr($from, 0, 10);
        $toDate = substr($to, 0, 10);
        $now = V6FinanceSupport::now();
        $alertBefore = date('Y-m-d H:i:s', time() - self::UNPAID_ALERT_HOURS * 3600);

        $summary = [
            'batch_count' => null,
            'batch_total_cents' => null,
            'batch_total' => null,
            'item_total_cents' => null,
            'item_total' => null,
            'paid_total_cents' => null,
            'paid_total' => null,
            'snapshot_settled_cents' => null,
            'snapshot_settled' => null,
            'withdraw_passed_unpaid_cents' => null,
            'withdraw_passed_unpaid' => null,
            'withdraw_paid_cents' => null,
            'withdraw_paid' => null,
        ];

        // ---------- 1) 批次三边核对 ----------
        $batches = [];
        $batchOk = true;
        try {
            $batches = Db::query(
                'SELECT b.batch_id, b.batch_no, b.period_start, b.period_end, b.status,'
                . ' b.total_amount_cents, b.platform_amount_cents, b.distributor_amount_cents, b.merchant_amount_cents,'
                . ' b.order_count, b.confirmed_at, b.paid_at, b.created_at'
                . ' FROM eb_' . self::T_BATCH . ' b'
                . ' WHERE b.period_end >= :from AND b.period_start <= :to'
                . ' ORDER BY b.batch_id DESC',
                ['from' => $fromDate, 'to' => $toDate]
            );
        } catch (\Throwable $e) {
            $batchOk = false;
            $batches = [];
            $degraded[] = 'reconcile.batch_unavailable';
            $detail['reconcile.batch_unavailable'] = '结算批次表（eb_meishida_settlement_batch）不可用，本段差异无法计算';
        }

        $batchSum = 0;
        $itemSum = 0;
        $batchIds = [];
        foreach ((array)$batches as $b) {
            $bid = (int)$b['batch_id'];
            $batchIds[] = $bid;
            $batchTotal = (int)$b['total_amount_cents'];
            $batchSum += $batchTotal;

            $items = null;
            try {
                $rows = Db::query(
                    'SELECT COUNT(*) AS c, COALESCE(SUM(i.platform_amount_cents + i.distributor_amount_cents + i.merchant_amount_cents),0) AS s'
                    . ' FROM eb_' . self::T_ITEM . ' i WHERE i.batch_id = :bid',
                    ['bid' => $bid]
                );
                $items = is_array($rows) && isset($rows[0]) ? $rows[0] : ['c' => 0, 's' => 0];
            } catch (\Throwable $e) {
                $items = null;
                $degraded[] = 'reconcile.item_unavailable';
                $detail['reconcile.item_unavailable'] = '结算明细表（eb_meishida_settlement_item）不可用，批次三边核对跳过';
            }

            if ($items !== null) {
                $itemCount = (int)$items['c'];
                $itemTotal = (int)$items['s'];
                $itemSum += $itemTotal;
                if ($itemTotal !== $batchTotal) {
                    $diffTotal++;
                    $this->push($list, $budget, [
                        'diff_type' => 'batch_item_mismatch',
                        'diff_type_text' => '批次金额与明细合计不一致',
                        'severity' => 'high',
                        'target_type' => 'settlement_batch',
                        'target_id' => $bid,
                        'target_sn' => (string)$b['batch_no'],
                        'period' => (string)$b['period_start'] . '~' . (string)$b['period_end'],
                        'book_cents' => $batchTotal,
                        'book' => V6FinanceSupport::centsToYuan($batchTotal),
                        'actual_cents' => $itemTotal,
                        'actual' => V6FinanceSupport::centsToYuan($itemTotal),
                        'diff_cents' => $batchTotal - $itemTotal,
                        'diff' => V6FinanceSupport::centsToYuan($batchTotal - $itemTotal),
                        'detail' => '批次表记 ' . V6FinanceSupport::centsToYuan($batchTotal) . ' 元，明细合计 ' . V6FinanceSupport::centsToYuan($itemTotal) . ' 元',
                        'at' => V6FinanceSupport::ts($b['created_at']),
                    ]);
                }
                if ($itemCount !== (int)$b['order_count']) {
                    $diffTotal++;
                    $this->push($list, $budget, [
                        'diff_type' => 'batch_item_count_mismatch',
                        'diff_type_text' => '批次单量与明细行数不一致',
                        'severity' => 'high',
                        'target_type' => 'settlement_batch',
                        'target_id' => $bid,
                        'target_sn' => (string)$b['batch_no'],
                        'period' => (string)$b['period_start'] . '~' . (string)$b['period_end'],
                        'book_cents' => null,
                        'actual_cents' => null,
                        'detail' => '批次记 ' . (int)$b['order_count'] . ' 单，明细 ' . $itemCount . ' 行',
                        'at' => V6FinanceSupport::ts($b['created_at']),
                    ]);
                }
                // 明细关联快照是否还在（软校验：只有 order_profit 可读时才查）
                try {
                    $opCount = (int)Db::name(self::T_ORDER_PROFIT)->where('batch_id', $bid)->count();
                    if ($opCount !== $itemCount) {
                        $diffTotal++;
                        $this->push($list, $budget, [
                            'diff_type' => 'batch_item_count_mismatch',
                            'diff_type_text' => '明细行数与分润快照关联数不一致',
                            'severity' => 'medium',
                            'target_type' => 'settlement_batch',
                            'target_id' => $bid,
                            'target_sn' => (string)$b['batch_no'],
                            'detail' => '明细 ' . $itemCount . ' 行，回写快照 ' . $opCount . ' 条（差额 ' . ($itemCount - $opCount) . '）',
                            'at' => V6FinanceSupport::ts($b['created_at']),
                        ]);
                    }
                } catch (\Throwable $e) {
                    // 快照表不可用时不追加差异（避免噪音）
                }
            }

            if ((int)$b['status'] === 2) {
                if ((string)($b['paid_at'] ?? '') === '' || $b['paid_at'] === null) {
                    $diffTotal++;
                    $this->push($list, $budget, [
                        'diff_type' => 'paid_without_voucher',
                        'diff_type_text' => '批次标记已打款但缺少打款时间',
                        'severity' => 'medium',
                        'target_type' => 'settlement_batch',
                        'target_id' => $bid,
                        'target_sn' => (string)$b['batch_no'],
                        'book_cents' => $batchTotal,
                        'detail' => '批次状态为已打款，但打款时间为空',
                        'at' => V6FinanceSupport::ts($b['confirmed_at']),
                    ]);
                }
            } elseif ((int)$b['status'] === 1) {
                $confirmed = (string)($b['confirmed_at'] ?? '');
                if ($confirmed !== '' && strcmp($confirmed, $alertBefore) < 0) {
                    $diffTotal++;
                    $this->push($list, $budget, [
                        'diff_type' => 'batch_unpaid_overdue',
                        'diff_type_text' => '批次已确认但超过 ' . self::UNPAID_ALERT_HOURS . ' 小时未登记打款',
                        'severity' => 'medium',
                        'target_type' => 'settlement_batch',
                        'target_id' => $bid,
                        'target_sn' => (string)$b['batch_no'],
                        'book_cents' => $batchTotal,
                        'detail' => '确认时间 ' . $confirmed . '，至今未登记打款凭证',
                        'at' => $confirmed,
                    ]);
                }
            }
        }

        // 打款凭证（结算批次）
        $paidSum = 0;
        $paidOk = true;
        $vouchers = [];
        try {
            if ($batchIds) {
                $rows = Db::name(self::T_VOUCHER)
                    ->where('target_type', self::V_TARGET_BATCH)
                    ->whereIn('target_id', $batchIds)
                    ->select()->toArray();
            } else {
                $rows = [];
            }
            foreach ((array)$rows as $v) {
                $vouchers[(int)$v['target_id']] = $v;
                $paidSum += (int)$v['amount_cents'];
            }
        } catch (\Throwable $e) {
            $paidOk = false;
            $vouchers = [];
            $degraded[] = 'reconcile.voucher_unavailable';
            $detail['reconcile.voucher_unavailable'] = '打款凭证表（eb_meishida_settle_pay_voucher）不可用，打款核对跳过（请先执行 03 DDL）';
        }

        if ($paidOk) {
            foreach ((array)$batches as $b) {
                $bid = (int)$b['batch_id'];
                $batchTotal = (int)$b['total_amount_cents'];
                $v = $vouchers[$bid] ?? null;
                if ((int)$b['status'] === 2 && $v === null) {
                    $diffTotal++;
                    $this->push($list, $budget, [
                        'diff_type' => 'paid_without_voucher',
                        'diff_type_text' => '批次已打款但没有打款凭证台账',
                        'severity' => 'medium',
                        'target_type' => 'settlement_batch',
                        'target_id' => $bid,
                        'target_sn' => (string)$b['batch_no'],
                        'book_cents' => $batchTotal,
                        'detail' => '请在「结算单 → 标记打款」补录凭证号/凭证截图',
                        'at' => V6FinanceSupport::ts($b['paid_at']),
                    ]);
                }
                if ($v !== null && (int)$v['amount_cents'] !== $batchTotal) {
                    $diffTotal++;
                    $this->push($list, $budget, [
                        'diff_type' => 'paid_amount_mismatch',
                        'diff_type_text' => '打款凭证金额与批次金额不一致',
                        'severity' => 'high',
                        'target_type' => 'settlement_batch',
                        'target_id' => $bid,
                        'target_sn' => (string)$b['batch_no'],
                        'book_cents' => $batchTotal,
                        'book' => V6FinanceSupport::centsToYuan($batchTotal),
                        'actual_cents' => (int)$v['amount_cents'],
                        'actual' => V6FinanceSupport::centsToYuan((int)$v['amount_cents']),
                        'diff_cents' => $batchTotal - (int)$v['amount_cents'],
                        'diff' => V6FinanceSupport::centsToYuan($batchTotal - (int)$v['amount_cents']),
                        'detail' => '批次 ' . V6FinanceSupport::centsToYuan($batchTotal) . ' 元，凭证 ' . V6FinanceSupport::centsToYuan((int)$v['amount_cents']) . ' 元（凭证号 ' . (string)$v['voucher_no'] . '）',
                        'at' => V6FinanceSupport::ts($v['pay_time']),
                    ]);
                }
            }
        }

        // ---------- 2) 快照与批次边界 ----------
        try {
            // 已结算（status=2）却没有批次：真丢单
            $orphan = Db::query(
                'SELECT COUNT(*) AS c, COALESCE(SUM(p.merchant_gross),0) AS g'
                . ' FROM eb_' . self::T_ORDER_PROFIT . ' p'
                . ' WHERE p.create_time BETWEEN :from AND :to AND p.status = 2 AND (p.batch_id IS NULL OR p.batch_id = 0)',
                ['from' => $from, 'to' => $to]
            );
            $oc = (int)($orphan[0]['c'] ?? 0);
            if ($oc > 0) {
                $diffTotal++;
                $this->push($list, $budget, [
                    'diff_type' => 'settled_without_batch',
                    'diff_type_text' => '分润已结算但没有进任何结算批次',
                    'severity' => 'high',
                    'target_type' => 'order_profit',
                    'target_id' => 0,
                    'target_sn' => '',
                    'book_cents' => V6FinanceSupport::toCents($orphan[0]['g'] ?? 0),
                    'detail' => $oc . ' 笔分润快照状态为已结算，但 batch_id=0（应回查周结生成日志）',
                    'at' => null,
                ]);
            }
        } catch (\Throwable $e) {
            $degraded[] = 'reconcile.snapshot_unavailable';
            $detail['reconcile.snapshot_unavailable'] = '分润快照表不可用，漏结核对跳过';
        }

        try {
            $sum = Db::query(
                'SELECT COALESCE(SUM(p.platform_fee),0) AS pf, COALESCE(SUM(p.distributor_fee),0) AS df, COALESCE(SUM(p.merchant_gross),0) AS mg, COUNT(*) AS c'
                . ' FROM eb_' . self::T_ORDER_PROFIT . ' p'
                . ' WHERE p.create_time BETWEEN :from AND :to AND p.status = 2',
                ['from' => $from, 'to' => $to]
            );
            $s = is_array($sum) && isset($sum[0]) ? $sum[0] : [];
            $cents = (V6FinanceSupport::toCents($s['pf'] ?? 0) ?? 0)
                + (V6FinanceSupport::toCents($s['df'] ?? 0) ?? 0)
                + (V6FinanceSupport::toCents($s['mg'] ?? 0) ?? 0);
            $summary['snapshot_settled_cents'] = $cents;
            $summary['snapshot_settled'] = V6FinanceSupport::centsToYuan($cents);
        } catch (\Throwable $e) {
            // 已在上面降级
        }

        try {
            $rev = Db::query(
                'SELECT COUNT(*) AS c, COALESCE(SUM(p.merchant_gross),0) AS g'
                . ' FROM eb_' . self::T_ORDER_PROFIT . ' p'
                . ' INNER JOIN eb_' . self::T_BATCH . ' b ON b.batch_id = p.batch_id'
                . ' WHERE p.status = 3 AND b.status = 2 AND p.update_time BETWEEN :from AND :to',
                ['from' => $from, 'to' => $to]
            );
            $rc = (int)($rev[0]['c'] ?? 0);
            if ($rc > 0) {
                $diffTotal++;
                $this->push($list, $budget, [
                    'diff_type' => 'reversed_after_paid',
                    'diff_type_text' => '批次已打款后分润被冲正',
                    'severity' => 'high',
                    'target_type' => 'order_profit',
                    'target_id' => 0,
                    'target_sn' => '',
                    'book_cents' => V6FinanceSupport::toCents($rev[0]['g'] ?? 0),
                    'detail' => $rc . ' 笔分润在其批次打款后被冲正，需在下一期结算中扣回',
                    'at' => null,
                ]);
            }
        } catch (\Throwable $e) {
            // 表不可用时忽略该段（噪声控制）
        }

        // ---------- 3) 提现与打款 ----------
        $wPassed = 0;
        $wPaid = 0;
        try {
            $agg = Db::query(
                'SELECT'
                . ' SUM(CASE WHEN f.status = 1 AND f.financial_status <> 1 THEN 1 ELSE 0 END) AS pu_c,'
                . ' ' . V6FinanceSupport::centsExpr('CASE WHEN f.status = 1 AND f.financial_status <> 1 THEN f.extract_money ELSE 0 END') . ' AS pu_s,'
                . ' SUM(CASE WHEN f.status = 1 AND f.financial_status = 1 THEN 1 ELSE 0 END) AS pd_c,'
                . ' ' . V6FinanceSupport::centsExpr('CASE WHEN f.status = 1 AND f.financial_status = 1 THEN f.extract_money ELSE 0 END') . ' AS pd_s'
                . ' FROM eb_' . self::T_FINANCIAL . ' f'
                . ' WHERE f.is_del = 0 AND f.type = 0 AND f.create_time BETWEEN :from AND :to',
                ['from' => $from, 'to' => $to]
            );
            $a = is_array($agg) && isset($agg[0]) ? $agg[0] : [];
            $wPassed = (int)($a['pu_s'] ?? 0);
            $wPaid = (int)($a['pd_s'] ?? 0);
            $summary['withdraw_passed_unpaid_cents'] = $wPassed;
            $summary['withdraw_passed_unpaid'] = V6FinanceSupport::centsToYuan($wPassed);
            $summary['withdraw_paid_cents'] = $wPaid;
            $summary['withdraw_paid'] = V6FinanceSupport::centsToYuan($wPaid);

            // 通过超 48h 未打款
            $overdue = Db::query(
                'SELECT f.financial_id, f.financial_sn, f.mer_id, f.extract_money, f.status_time, m.mer_name'
                . ' FROM eb_' . self::T_FINANCIAL . ' f LEFT JOIN eb_merchant m ON m.mer_id = f.mer_id'
                . ' WHERE f.is_del = 0 AND f.type = 0 AND f.status = 1 AND f.financial_status <> 1'
                . ' AND f.status_time IS NOT NULL AND f.status_time < :alert'
                . ' ORDER BY f.status_time ASC LIMIT ' . self::ROW_LIMIT,
                ['alert' => $alertBefore]
            );
            foreach ((array)$overdue as $o) {
                $diffTotal++;
                $cents = V6FinanceSupport::toCents($o['extract_money']);
                $this->push($list, $budget, [
                    'diff_type' => 'withdraw_unpaid_overdue',
                    'diff_type_text' => '提现已通过但超过 ' . self::UNPAID_ALERT_HOURS . ' 小时未登记打款',
                    'severity' => 'medium',
                    'target_type' => 'withdraw',
                    'target_id' => (int)$o['financial_id'],
                    'target_sn' => (string)$o['financial_sn'],
                    'mer_id' => (int)$o['mer_id'],
                    'mer_name' => V6FinanceSupport::strOrNull($o['mer_name'] ?? null),
                    'book_cents' => $cents,
                    'book' => V6FinanceSupport::centsToYuan($cents),
                    'detail' => '通过时间 ' . (string)$o['status_time'] . '，未登记打款凭证',
                    'at' => V6FinanceSupport::ts($o['status_time']),
                ]);
            }

            // 已标记打款但无凭证台账 / 金额不一致
            if ($paidOk) {
                $paidW = Db::query(
                    'SELECT f.financial_id, f.financial_sn, f.mer_id, f.extract_money, f.update_time, m.mer_name'
                    . ' FROM eb_' . self::T_FINANCIAL . ' f LEFT JOIN eb_merchant m ON m.mer_id = f.mer_id'
                    . ' WHERE f.is_del = 0 AND f.type = 0 AND f.status = 1 AND f.financial_status = 1'
                    . ' AND f.create_time BETWEEN :from AND :to LIMIT ' . self::ROW_LIMIT,
                    ['from' => $from, 'to' => $to]
                );
                $wid = array_map(static fn($r) => (int)$r['financial_id'], (array)$paidW);
                $wv = [];
                if ($wid) {
                    $vrows = Db::name(self::T_VOUCHER)
                        ->where('target_type', self::V_TARGET_WITHDRAW)
                        ->whereIn('target_id', $wid)
                        ->select()->toArray();
                    foreach ((array)$vrows as $vr) {
                        $wv[(int)$vr['target_id']] = $vr;
                    }
                }
                foreach ((array)$paidW as $w) {
                    $fid = (int)$w['financial_id'];
                    $cents = V6FinanceSupport::toCents($w['extract_money']);
                    $v = $wv[$fid] ?? null;
                    if ($v === null) {
                        $diffTotal++;
                        $this->push($list, $budget, [
                            'diff_type' => 'withdraw_paid_without_voucher',
                            'diff_type_text' => '提现已标记打款但没有凭证台账',
                            'severity' => 'medium',
                            'target_type' => 'withdraw',
                            'target_id' => $fid,
                            'target_sn' => (string)$w['financial_sn'],
                            'mer_id' => (int)$w['mer_id'],
                            'mer_name' => V6FinanceSupport::strOrNull($w['mer_name'] ?? null),
                            'book_cents' => $cents,
                            'detail' => '请在「提现审核 → 打款」补录凭证号',
                            'at' => V6FinanceSupport::ts($w['update_time']),
                        ]);
                    } elseif ((int)$v['amount_cents'] !== $cents) {
                        $diffTotal++;
                        $this->push($list, $budget, [
                            'diff_type' => 'withdraw_amount_mismatch',
                            'diff_type_text' => '提现打款金额与申请金额不一致',
                            'severity' => 'high',
                            'target_type' => 'withdraw',
                            'target_id' => $fid,
                            'target_sn' => (string)$w['financial_sn'],
                            'mer_id' => (int)$w['mer_id'],
                            'mer_name' => V6FinanceSupport::strOrNull($w['mer_name'] ?? null),
                            'book_cents' => $cents,
                            'book' => V6FinanceSupport::centsToYuan($cents),
                            'actual_cents' => (int)$v['amount_cents'],
                            'actual' => V6FinanceSupport::centsToYuan((int)$v['amount_cents']),
                            'diff_cents' => $cents - (int)$v['amount_cents'],
                            'diff' => V6FinanceSupport::centsToYuan($cents - (int)$v['amount_cents']),
                            'detail' => '申请 ' . V6FinanceSupport::centsToYuan($cents) . ' 元，凭证 ' . V6FinanceSupport::centsToYuan((int)$v['amount_cents']) . ' 元（凭证号 ' . (string)$v['voucher_no'] . '）',
                            'at' => V6FinanceSupport::ts($v['pay_time']),
                        ]);
                    }
                }
            }
        } catch (\Throwable $e) {
            $degraded[] = 'reconcile.withdraw_unavailable';
            $detail['reconcile.withdraw_unavailable'] = '提现单表或凭证表不可用，提现对账段跳过';
        }

        $summary['batch_count'] = $batchOk ? count((array)$batches) : null;
        $summary['batch_total_cents'] = $batchOk ? $batchSum : null;
        $summary['batch_total'] = V6FinanceSupport::centsToYuan($batchOk ? $batchSum : null);
        $summary['item_total_cents'] = $batchOk ? $itemSum : null;
        $summary['item_total'] = V6FinanceSupport::centsToYuan($batchOk ? $itemSum : null);
        $summary['paid_total_cents'] = $paidOk ? $paidSum : null;
        $summary['paid_total'] = V6FinanceSupport::centsToYuan($paidOk ? $paidSum : null);

        // 排序：high 在前，再按时间倒序
        $sev = ['high' => 0, 'medium' => 1, 'low' => 2];
        usort($list, static function ($a, $b) use ($sev) {
            $sa = $sev[$a['severity']] ?? 9;
            $sb = $sev[$b['severity']] ?? 9;
            if ($sa !== $sb) {
                return $sa <=> $sb;
            }
            return strcmp((string)($b['at'] ?? ''), (string)($a['at'] ?? ''));
        });

        $noData = $batchOk && !$batches && $summary['withdraw_paid_cents'] === 0 && $summary['withdraw_passed_unpaid_cents'] === 0;
        $note = $noData
            ? '本期没有结算批次与提现单，因此没有可比对的账面/实际打款数据（这是空态，不是缺数据）'
            : ($diffTotal === 0 ? '本期批次金额、明细合计、打款凭证三边一致，未发现差异' : '共发现 ' . $diffTotal . ' 条差异，按严重度排序如下');

        return $this->ok([
            'period' => [
                'code' => (string)($period['code_period'] ?? ''),
                'label' => (string)($period['label'] ?? ''),
                'from' => $from,
                'to' => $to,
            ],
            'summary' => $summary,
            'list' => array_slice($list, 0, self::ROW_LIMIT),
            'diff_total' => $batchOk ? $diffTotal : null,
            'truncated' => $diffTotal > count($list),
            'note' => $note,
            'caliber' => V6FinanceSupport::profitCaliber([
                'reconcile_sides' => '账面=结算批次/明细；实际=打款凭证台账（eb_meishida_settle_pay_voucher）；提现=eb_financial',
                'reconcile_rule' => '金额一律整数分比较；差异>0 分即列出；缺表 → degraded + diff_total=null（不冒充 0）',
            ]),
        ], $degraded, $detail);
    }

    // ------------------------------------------------------------------
    // 内部
    // ------------------------------------------------------------------

    private function push(array &$list, int &$budget, array $row): void
    {
        if ($budget <= 0) {
            return;
        }
        $budget--;
        $list[] = $row;
    }

    private function ok(array $data, array $degraded = [], array $detail = []): array
    {
        return ['ok' => true, 'data' => $data, 'degraded' => array_values(array_unique($degraded)), 'degraded_detail' => $detail];
    }

    private function paramError(string $field, string $msg): array
    {
        return ['ok' => false, 'http' => 400, 'code' => 'PARAM_INVALID', 'msg' => $msg, 'field' => $field];
    }
}
