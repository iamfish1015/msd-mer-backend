<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · E 域「结算单」写服务（M3：生成批次 / 确认 / 打款 + 列表详情）
// +----------------------------------------------------------------------
// | 角色：R4 profit-full-be｜2026-12-18｜方案 B 完整版
// |
// | 真源（新增两表，DDL 见 02-m3-settlement-ddl.sql）：
// |   eb_meishida_settlement_batch 结算批次（一个周期一张单）
// |   eb_meishida_settlement_item  明细（逐单三段金额，关联 eb_meishida_order_profit.id）
// | 口径：
// |   · 金额一律整数分；出参 *_cents(int) + 两位小数字符串
// |   · 批次金额 = 平台 + 职人 + 商户三段之和；同时给 order_count / mer_count
// |   · 生成只取「分润快照 status=1 待结算」的非测试单；生成成功后快照 1→2 并回写 batch_id/batch_no
// |   · 售后期：available_at 为空视为可结（历史数据全为空）；非空则须 <= 生成时刻
// |   · 状态机 0待结算 →(confirm) 1已结算 →(pay, 红线仅超管) 2已打款；不可跳级/回退
// | 幂等：同一周期重复 generate → 409 BATCH_PERIOD_EXISTS（附带已有批次）；请求级幂等由 V6WriteSupport 兜底
// +----------------------------------------------------------------------

namespace app\common\services\v6\finance;

use app\common\services\v6write\V6WriteException;
use app\common\services\v6write\V6WriteSupport;
use think\facade\Db;
use think\facade\Log;

class V6SettlementService
{
    public const T_BATCH = 'meishida_settlement_batch';
    public const T_ITEM = 'meishida_settlement_item';
    public const T_ORDER_PROFIT = 'meishida_order_profit';
    public const T_ORDER = 'store_order';
    public const T_MERCHANT = 'merchant';
    /** 打款凭证台账（settle-weekly-pay 新增；唯一键 target_type+target_id 防重复打款） */
    public const T_VOUCHER = 'meishida_settle_pay_voucher';
    public const V_TARGET_BATCH = 'settlement_batch';

    public const ST_PENDING = 0;
    public const ST_SETTLED = 1;
    public const ST_PAID = 2;

    public const STATUS_TEXT = [
        self::ST_PENDING => '待结算',
        self::ST_SETTLED => '已结算',
        self::ST_PAID => '已打款',
    ];

    /** 明细单页上限 */
    public const ITEM_PAGE_MAX = 100;

    // ==================================================================
    // 一、生成批次（周结手动触发；cron 后续接同一条服务方法）
    // ==================================================================

    /**
     * @param array $in  ['period'|('period_start','period_end'), 'remark', 'request_id']
     * @param array $ctx 平台操作人上下文
     */
    public function generate(array $in, array $ctx): array
    {
        [$start, $end] = $this->resolvePeriod($in);
        if (strcmp($start, $end) > 0) {
            throw new V6WriteException(400, 'PARAM_INVALID', '结算周期起点不得晚于终点', ['field' => 'period_start']);
        }
        if (strcmp($end, V6FinanceSupport::today()) > 0) {
            throw new V6WriteException(400, 'PERIOD_IN_FUTURE', '结算周期终点不能晚于今天（未完成的周期不收口）', ['field' => 'period_end']);
        }

        // 已有同周期批次 → 幂等语义：直接返回已有（不重复生成、不报错）
        $exist = $this->findBatchByPeriod($start, $end);
        if ($exist) {
            return [
                'batch' => $this->batchView($exist),
                'generated' => false,
                'reused' => true,
                'note' => '该周期已生成过结算批次，未重复生成',
            ];
        }

        $now = V6FinanceSupport::now();
        $op = $this->platformOperator($ctx);
        $from = $start . ' 00:00:00';
        $to = $end . ' 23:59:59';

        return Db::transaction(function () use ($start, $end, $from, $to, $now, $op, $in, $ctx) {
            $bind = ['from' => $from, 'to' => $to, 'now' => $now];
            $where = ' WHERE p.status = 1 AND p.create_time BETWEEN :from AND :to';
            $where .= ' AND (p.available_at IS NULL OR p.available_at <= :now)';
            $where .= V6FinanceSupport::profitExcludeSql('p.', $bind);
            $sql = 'SELECT p.id, p.order_id, p.mer_id, p.settle_amount, p.profit_amount, p.platform_fee,'
                . ' p.distributor_fee, p.merchant_gross, p.line_id, p.line_status, p.distributor_uid, p.distributor_name'
                . ' FROM eb_' . self::T_ORDER_PROFIT . ' p' . $where
                . ' ORDER BY p.id ASC FOR UPDATE';
            $rows = Db::query($sql, $bind);
            if (!is_array($rows) || !$rows) {
                throw new V6WriteException(409, 'NO_PENDING_ORDERS', '该周期没有待结算分润（可能已结算或无可结订单）', [
                    'period_start' => $start,
                    'period_end' => $end,
                ]);
            }

            // 三段金额整数分 + 汇总（不做浮点）
            $items = [];
            $sumSettle = 0;
            $sumProfit = 0;
            $sumPlatform = 0;
            $sumDistributor = 0;
            $sumMerchant = 0;
            $merIds = [];
            $minId = 0;
            $maxId = 0;
            foreach ($rows as $r) {
                $settle = V6FinanceSupport::toCents($r['settle_amount']) ?? 0;
                $profit = V6FinanceSupport::toCents($r['profit_amount']) ?? 0;
                $pf = V6FinanceSupport::toCents($r['platform_fee']) ?? 0;
                $df = V6FinanceSupport::toCents($r['distributor_fee']) ?? 0;
                $mg = V6FinanceSupport::toCents($r['merchant_gross']) ?? 0;
                $oid = (int)$r['id'];
                $minId = $minId === 0 ? $oid : min($minId, $oid);
                $maxId = max($maxId, $oid);
                $merIds[(int)$r['mer_id']] = true;
                $sumSettle += $settle;
                $sumProfit += $profit;
                $sumPlatform += $pf;
                $sumDistributor += $df;
                $sumMerchant += $mg;
                $items[] = [
                    'order_id' => (int)$r['order_id'],
                    'mer_id' => (int)$r['mer_id'],
                    'order_profit_id' => $oid,
                    'settle_amount_cents' => $settle,
                    'profit_amount_cents' => $profit,
                    'platform_amount_cents' => $pf,
                    'distributor_amount_cents' => $df,
                    'merchant_amount_cents' => $mg,
                    'line_id' => (int)$r['line_id'],
                    'line_status' => (string)$r['line_status'],
                    'distributor_uid' => (int)$r['distributor_uid'],
                    'distributor_name' => V6WriteSupport::cut((string)$r['distributor_name'], 64),
                ];
            }

            $batchNo = $this->genBatchNo();
            $batchId = (int)Db::name(self::T_BATCH)->insertGetId([
                'batch_no' => $batchNo,
                'period_start' => $start,
                'period_end' => $end,
                'status' => self::ST_PENDING,
                'total_amount_cents' => $sumPlatform + $sumDistributor + $sumMerchant,
                'platform_amount_cents' => $sumPlatform,
                'distributor_amount_cents' => $sumDistributor,
                'merchant_amount_cents' => $sumMerchant,
                'order_count' => count($items),
                'mer_count' => count($merIds),
                'snapshot_from_id' => $minId,
                'snapshot_to_id' => $maxId,
                'operator_id' => (int)$op['id'],
                'operator_name' => V6WriteSupport::cut((string)$op['name'], 64),
                'remark' => V6WriteSupport::cut((string)($in['remark'] ?? ''), 255),
                'request_id' => V6WriteSupport::cut((string)($in['request_id'] ?? ''), 64),
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            // 商户名快照（batch insert 前一次查齐）
            $merNames = [];
            try {
                $mers = Db::name(self::T_MERCHANT)->whereIn('mer_id', array_keys($merIds))->field('mer_id,mer_name')->select()->toArray();
                foreach ((array)$mers as $m) {
                    $merNames[(int)$m['mer_id']] = (string)$m['mer_name'];
                }
            } catch (\Throwable $e) {
                $merNames = [];
            }

            foreach (array_chunk($items, 200) as $chunk) {
                $batchRows = [];
                foreach ($chunk as $it) {
                    $batchRows[] = array_merge($it, [
                        'batch_id' => $batchId,
                        'batch_no' => $batchNo,
                        'mer_name' => V6WriteSupport::cut($merNames[$it['mer_id']] ?? '', 128),
                        'status' => self::ST_PENDING,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
                Db::name(self::T_ITEM)->insertAll($batchRows);
            }

            // 快照回写：1 待结算 → 2 已结算（带 status=1 条件，冲突即回滚）
            $ids = array_map(static fn($it) => (int)$it['order_profit_id'], $items);
            $affected = 0;
            foreach (array_chunk($ids, 500) as $chunk) {
                $affected += (int)Db::name(self::T_ORDER_PROFIT)->whereIn('id', $chunk)->where('status', 1)->update([
                    'status' => 2,
                    'batch_id' => $batchId,
                    'batch_no' => $batchNo,
                    'update_time' => $now,
                ]);
            }
            if ($affected !== count($ids)) {
                throw new V6WriteException(409, 'SETTLE_CONFLICT', '生成结算时部分分润已被并发结算，本次已回滚，请刷新后重试', [
                    'expected' => count($ids),
                    'affected' => $affected,
                ]);
            }

            // 审计（事务内必须成功）
            $this->audit('profit.settlement.generate', 'settlement.generate', [
                'batch_id' => $batchId,
                'batch_no' => $batchNo,
                'period_start' => $start,
                'period_end' => $end,
                'order_count' => count($items),
                'mer_count' => count($merIds),
                'platform_amount_cents' => $sumPlatform,
                'distributor_amount_cents' => $sumDistributor,
                'merchant_amount_cents' => $sumMerchant,
                'total_amount_cents' => $sumPlatform + $sumDistributor + $sumMerchant,
            ], $ctx);

            $batch = Db::name(self::T_BATCH)->where('batch_id', $batchId)->find();
            return [
                'batch' => $this->batchView($batch),
                'generated' => true,
                'reused' => false,
                'totals' => [
                    'settle_amount_cents' => $sumSettle,
                    'settle_amount' => V6FinanceSupport::centsToYuan($sumSettle),
                    'profit_amount_cents' => $sumProfit,
                    'profit_amount' => V6FinanceSupport::centsToYuan($sumProfit),
                    'platform_amount_cents' => $sumPlatform,
                    'platform_amount' => V6FinanceSupport::centsToYuan($sumPlatform),
                    'distributor_amount_cents' => $sumDistributor,
                    'distributor_amount' => V6FinanceSupport::centsToYuan($sumDistributor),
                    'merchant_amount_cents' => $sumMerchant,
                    'merchant_amount' => V6FinanceSupport::centsToYuan($sumMerchant),
                ],
            ];
        });
    }

    // ==================================================================
    // 二、确认（0 待结算 → 1 已结算）
    // ==================================================================

    public function confirm(int $batchId, array $ctx, string $remark = ''): array
    {
        if ($batchId <= 0) {
            throw new V6WriteException(400, 'PARAM_INVALID', '缺少 batch_id', ['field' => 'batch_id']);
        }
        $now = V6FinanceSupport::now();
        $op = $this->platformOperator($ctx);
        return Db::transaction(function () use ($batchId, $ctx, $remark, $now, $op) {
            $batch = Db::name(self::T_BATCH)->where('batch_id', $batchId)->lock(true)->find();
            if (!$batch) {
                throw new V6WriteException(404, 'BATCH_NOT_FOUND', '结算批次不存在', ['batch_id' => $batchId]);
            }
            if ((int)$batch['status'] !== self::ST_PENDING) {
                throw new V6WriteException(409, 'BATCH_STATE_CONFLICT', '仅待结算批次可确认（当前：' . $this->statusText((int)$batch['status']) . '）', [
                    'batch_id' => $batchId, 'status' => (int)$batch['status'],
                ]);
            }
            $affected = Db::name(self::T_BATCH)->where('batch_id', $batchId)->where('status', self::ST_PENDING)->update([
                'status' => self::ST_SETTLED,
                'confirm_operator_id' => (int)$op['id'],
                'confirm_operator_name' => V6WriteSupport::cut((string)$op['name'], 64),
                'confirmed_at' => $now,
                'remark' => V6WriteSupport::cut(trim(((string)$batch['remark'] !== '' ? (string)$batch['remark'] . ' ｜ ' : '') . $remark), 255),
                'updated_at' => $now,
            ]);
            if ($affected !== 1) {
                throw new V6WriteException(409, 'BATCH_STATE_CONFLICT', '结算批次状态已被并发修改，请刷新后重试', ['batch_id' => $batchId]);
            }
            // 明细同步为已结算（0→1）
            Db::name(self::T_ITEM)->where('batch_id', $batchId)->where('status', self::ST_PENDING)->update([
                'status' => self::ST_SETTLED,
                'updated_at' => $now,
            ]);
            $this->audit('profit.settlement.confirm', 'settlement.confirm', [
                'batch_id' => $batchId,
                'batch_no' => (string)$batch['batch_no'],
                'from_status' => self::ST_PENDING,
                'to_status' => self::ST_SETTLED,
                'remark' => $remark,
            ], $ctx);
            $row = Db::name(self::T_BATCH)->where('batch_id', $batchId)->find();
            return ['batch' => $this->batchView($row), 'confirmed' => true];
        });
    }

    // ==================================================================
    // 三、标记打款（1 已结算 → 2 已打款；红线仅超管）
    // ==================================================================

    /**
     * @param array $voucher 打款凭证（settle-weekly-pay 新增）：{voucher_no, voucher_url?, pay_time?, request_id?}
     *                       voucher_no 为空 = 兼容老的「仅备注」打款（新前端强制必填，见控制器 settlePay）
     */
    public function pay(int $batchId, string $remark, array $ctx, array $voucher = []): array
    {
        if ($batchId <= 0) {
            throw new V6WriteException(400, 'PARAM_INVALID', '缺少 batch_id', ['field' => 'batch_id']);
        }
        if (!\app\common\services\v6\V6PlatformPermService::allows((array)($ctx['admin'] ?? []), 'profit.settle.audit')) {
            throw new V6WriteException(403, 'PERM_DENIED', '标记打款需权限「提现/打款审核」（profit.settle.audit）', ['missing' => 'profit.settle.audit']);
        }
        $voucherNo = trim((string)($voucher['voucher_no'] ?? ''));
        $voucherUrl = trim((string)($voucher['voucher_url'] ?? ''));
        $payTimeInput = trim((string)($voucher['pay_time'] ?? ''));
        $now = V6FinanceSupport::now();
        $payTime = $now;
        if ($payTimeInput !== '') {
            $ts = strtotime($payTimeInput);
            if ($ts === false) {
                throw new V6WriteException(400, 'PARAM_INVALID', '打款时间格式不正确（例：2026-12-19 10:30:00）', ['field' => 'pay_time']);
            }
            if ($ts > time() + 300) {
                throw new V6WriteException(400, 'PARAM_INVALID', '打款时间不能晚于当前时间', ['field' => 'pay_time']);
            }
            $payTime = date('Y-m-d H:i:s', $ts);
        }
        if ($voucherNo !== '' && (mb_strlen($voucherNo) < 4 || mb_strlen($voucherNo) > 64)) {
            throw new V6WriteException(400, 'PARAM_INVALID', '打款凭证号长度须 4–64 位', ['field' => 'voucher_no']);
        }
        if ($voucherUrl !== '' && mb_strlen($voucherUrl) > 500) {
            throw new V6WriteException(400, 'PARAM_INVALID', '凭证截图地址过长（≤500 字符）', ['field' => 'voucher_url']);
        }
        $op = $this->platformOperator($ctx);
        return Db::transaction(function () use ($batchId, $ctx, $remark, $now, $op, $voucherNo, $voucherUrl, $payTime, $voucher) {
            $batch = Db::name(self::T_BATCH)->where('batch_id', $batchId)->lock(true)->find();
            if (!$batch) {
                throw new V6WriteException(404, 'BATCH_NOT_FOUND', '结算批次不存在', ['batch_id' => $batchId]);
            }
            if ((int)$batch['status'] === self::ST_PAID) {
                // 已打款：同凭证号重放 → 幂等返回；不同凭证号 → 409（唯一键防重复打款）
                if ($voucherNo !== '') {
                    $v = Db::name(self::T_VOUCHER)->where('target_type', self::V_TARGET_BATCH)->where('target_id', $batchId)->find();
                    if ($v && (string)$v['voucher_no'] === $voucherNo) {
                        return ['batch' => $this->batchView($batch), 'paid' => true, 'idempotent' => true];
                    }
                    if ($v) {
                        throw new V6WriteException(409, 'BATCH_ALREADY_PAID', '该批次已用其他凭证号登记过打款，不能重复打款', [
                            'batch_id' => $batchId,
                            'existing_voucher_no' => (string)$v['voucher_no'],
                        ]);
                    }
                }
                throw new V6WriteException(409, 'BATCH_ALREADY_PAID', '该批次已标记打款，不能重复操作', ['batch_id' => $batchId]);
            }
            if ((int)$batch['status'] !== self::ST_SETTLED) {
                throw new V6WriteException(409, 'BATCH_STATE_CONFLICT', '仅已结算批次可标记打款（当前：' . $this->statusText((int)$batch['status']) . '）', [
                    'batch_id' => $batchId, 'status' => (int)$batch['status'],
                ]);
            }
            if ($voucherNo !== '') {
                $exist = Db::name(self::T_VOUCHER)->where('target_type', self::V_TARGET_BATCH)->where('target_id', $batchId)->find();
                if ($exist) {
                    if ((string)$exist['voucher_no'] === $voucherNo) {
                        $row0 = Db::name(self::T_BATCH)->where('batch_id', $batchId)->find();
                        return ['batch' => $this->batchView($row0), 'paid' => true, 'idempotent' => true];
                    }
                    throw new V6WriteException(409, 'BATCH_ALREADY_PAID', '该批次已用其他凭证号登记过打款，不能重复打款', [
                        'batch_id' => $batchId,
                        'existing_voucher_no' => (string)$exist['voucher_no'],
                    ]);
                }
            }
            $affected = Db::name(self::T_BATCH)->where('batch_id', $batchId)->where('status', self::ST_SETTLED)->update([
                'status' => self::ST_PAID,
                'pay_operator_id' => (int)$op['id'],
                'pay_operator_name' => V6WriteSupport::cut((string)$op['name'], 64),
                'paid_at' => $payTime,
                'remark' => V6WriteSupport::cut(trim(((string)$batch['remark'] !== '' ? (string)$batch['remark'] . ' ｜ ' : '') . $remark), 255),
                'updated_at' => $now,
            ]);
            if ($affected !== 1) {
                throw new V6WriteException(409, 'BATCH_STATE_CONFLICT', '结算批次状态已被并发修改，请刷新后重试', ['batch_id' => $batchId]);
            }
            Db::name(self::T_ITEM)->where('batch_id', $batchId)->where('status', self::ST_SETTLED)->update([
                'status' => self::ST_PAID,
                'updated_at' => $now,
            ]);
            if ($voucherNo !== '') {
                try {
                    Db::name(self::T_VOUCHER)->insert([
                        'target_type' => self::V_TARGET_BATCH,
                        'target_id' => $batchId,
                        'target_sn' => V6WriteSupport::cut((string)$batch['batch_no'], 64),
                        'mer_id' => 0,
                        'amount_cents' => (int)$batch['total_amount_cents'],
                        'voucher_no' => V6WriteSupport::cut($voucherNo, 64),
                        'voucher_url' => V6WriteSupport::cut($voucherUrl, 500),
                        'pay_time' => $payTime,
                        'account_type' => 0,
                        'account_masked' => '',
                        'operator_id' => (int)$op['id'],
                        'operator_name' => V6WriteSupport::cut((string)$op['name'], 64),
                        'source' => 'platform',
                        'remark' => V6WriteSupport::cut($remark, 255),
                        'request_id' => V6WriteSupport::cut((string)($voucher['request_id'] ?? ''), 64),
                        'created_at' => $now,
                    ]);
                } catch (\Throwable $e) {
                    throw new V6WriteException(409, 'BATCH_ALREADY_PAID', '该批次已被并发登记打款（凭证唯一键冲突），本次已回滚', [
                        'batch_id' => $batchId,
                    ]);
                }
            }
            $this->audit('profit.settlement.pay', 'settlement.pay', [
                'batch_id' => $batchId,
                'batch_no' => (string)$batch['batch_no'],
                'from_status' => self::ST_SETTLED,
                'to_status' => self::ST_PAID,
                'total_amount_cents' => (int)$batch['total_amount_cents'],
                'voucher_no' => $voucherNo,
                'pay_time' => $payTime,
                'remark' => $remark,
            ], $ctx);
            $row = Db::name(self::T_BATCH)->where('batch_id', $batchId)->find();
            return ['batch' => $this->batchView($row), 'paid' => true, 'voucher' => $voucherNo !== '' ? [
                'voucher_no' => $voucherNo,
                'voucher_url' => $voucherUrl !== '' ? $voucherUrl : null,
                'pay_time' => $payTime,
            ] : null];
        });
    }

    // ==================================================================
    // 三·补、待结算预览（周结命令 --dry-run / 页面「将生成什么」用；只读不算账）
    // ==================================================================

    public function preview(array $in): array
    {
        [$start, $end] = $this->resolvePeriod($in);
        if (strcmp($start, $end) > 0) {
            throw new V6WriteException(400, 'PARAM_INVALID', '结算周期起点不得晚于终点', ['field' => 'period_start']);
        }
        $from = $start . ' 00:00:00';
        $to = $end . ' 23:59:59';
        $bind = ['from' => $from, 'to' => $to, 'now' => V6FinanceSupport::now()];
        $where = ' WHERE p.status = 1 AND p.create_time BETWEEN :from AND :to'
            . ' AND (p.available_at IS NULL OR p.available_at <= :now)'
            . V6FinanceSupport::profitExcludeSql('p.', $bind);
        $sql = 'SELECT COUNT(*) AS c, COUNT(DISTINCT p.mer_id) AS mc,'
            . ' ' . V6FinanceSupport::centsExpr('p.settle_amount') . ' AS settle_cents,'
            . ' ' . V6FinanceSupport::centsExpr('p.profit_amount') . ' AS profit_cents,'
            . ' ' . V6FinanceSupport::centsExpr('p.platform_fee') . ' AS plat_cents,'
            . ' ' . V6FinanceSupport::centsExpr('p.distributor_fee') . ' AS dist_cents,'
            . ' ' . V6FinanceSupport::centsExpr('p.merchant_gross') . ' AS mer_cents'
            . ' FROM eb_' . self::T_ORDER_PROFIT . ' p' . $where;
        try {
            $rows = Db::query($sql, $bind);
        } catch (\Throwable $e) {
            throw new V6WriteException(503, 'DEPENDENCY_UNAVAILABLE', '分润快照表不可用，无法预览待结算');
        }
        $r = is_array($rows) && isset($rows[0]) ? $rows[0] : [];
        $count = (int)($r['c'] ?? 0);
        $exist = $this->findBatchByPeriod($start, $end);
        $existView = null;
        if ($exist) {
            $existView = $this->batchView($exist);
            $vm = $this->voucherMap([(int)($exist['batch_id'] ?? 0)]);
            $bid = (int)($exist['batch_id'] ?? 0);
            if (isset($vm[$bid])) {
                $existView['has_voucher'] = true;
                $existView['voucher'] = $vm[$bid];
            }
        }
        return [
            'ok' => true,
            'data' => [
                'period_start' => $start,
                'period_end' => $end,
                'order_count' => $count,
                'mer_count' => (int)($r['mc'] ?? 0),
                'settle_amount_cents' => (int)($r['settle_cents'] ?? 0),
                'profit_amount_cents' => (int)($r['profit_cents'] ?? 0),
                'platform_amount_cents' => (int)($r['plat_cents'] ?? 0),
                'distributor_amount_cents' => (int)($r['dist_cents'] ?? 0),
                'merchant_amount_cents' => (int)($r['mer_cents'] ?? 0),
                'existing_batch' => $existView,
                'can_generate' => $count > 0 && $exist === null,
                'note' => $exist !== null
                    ? '该周期已有结算批次（生成会按幂等返回已有批次，不重复扣单）'
                    : ($count > 0 ? '该周期有待结算分润，可生成批次' : '该周期没有待结算分润（空周期不会生成批次）'),
            ],
            'degraded' => [],
            'degraded_detail' => [],
        ];
    }

    // ==================================================================
    // 四、列表（真数据：结算批次 + 待结算池）
    // ==================================================================

    public function list(array $params, int $page, int $pageSize): array
    {
        $degraded = [];
        $detail = [];
        $offset = ($page - 1) * $pageSize;

        $period = V6FinanceSupport::parsePeriod($params);
        if (!$period['ok']) {
            return $this->paramError((string)$period['field'], (string)$period['msg']);
        }
        $statusRaw = trim((string)($params['status'] ?? ''));
        $status = null;
        if ($statusRaw !== '' && $statusRaw !== 'all') {
            if (!preg_match('/^\d+$/', $statusRaw) || (int)$statusRaw > 2) {
                return $this->paramError('status', 'status 仅支持 0待结算 / 1已结算 / 2已打款 / all');
            }
            $status = (int)$statusRaw;
        }

        $bind = ['from' => substr($period['from'], 0, 10), 'to' => substr($period['to'], 0, 10)];
        $where = ' WHERE (b.period_end IS NULL OR b.period_start IS NULL OR (b.period_end >= :from AND b.period_start <= :to))';
        if ($status !== null) {
            $where .= ' AND b.status = :status';
            $bind['status'] = $status;
        }

        $total = null;
        $rows = [];
        try {
            $t = Db::query('SELECT COUNT(*) AS c FROM eb_' . self::T_BATCH . ' b' . $where, $bind);
            $total = (int)($t[0]['c'] ?? 0);
            $rows = Db::query('SELECT b.* FROM eb_' . self::T_BATCH . ' b' . $where
                . ' ORDER BY b.period_start DESC, b.batch_id DESC LIMIT ' . (int)$offset . ',' . (int)$pageSize, $bind);
        } catch (\Throwable $e) {
            $degraded[] = 'profit.settle.table_unavailable';
            $detail['profit.settle.table_unavailable'] = '结算批次表（eb_meishida_settlement_batch）不可用，请先执行 02 DDL';
            $total = null; // 不可用 ≠ 0 条
            $rows = [];
        }

        $list = [];
        $batchIds = [];
        foreach ((array)$rows as $r) {
            $list[] = $this->batchView($r);
            $batchIds[] = (int)($r['batch_id'] ?? 0);
        }
        // 打款凭证（一次查齐，避免 N+1）
        $vm = $this->voucherMap($batchIds);
        foreach ($list as $i => $v) {
            $bid = (int)($v['batch_id'] ?? 0);
            if (isset($vm[$bid])) {
                $list[$i]['has_voucher'] = true;
                $list[$i]['voucher'] = $vm[$bid];
            }
        }

        // 待结算池（status=1 快照，未入批）：与周期无关的全量（页面"待结算"角标）
        $pending = null;
        try {
            $bind2 = [];
            $w2 = ' WHERE p.status = 1';
            $w2 .= V6FinanceSupport::profitExcludeSql('p.', $bind2);
            $sql = 'SELECT COUNT(*) AS c,'
                . ' ' . V6FinanceSupport::centsExpr('p.profit_amount') . ' AS profit_cents,'
                . ' ' . V6FinanceSupport::centsExpr('p.platform_fee') . ' AS plat_cents,'
                . ' ' . V6FinanceSupport::centsExpr('p.distributor_fee') . ' AS dist_cents,'
                . ' ' . V6FinanceSupport::centsExpr('p.merchant_gross') . ' AS mer_cents,'
                . ' MIN(p.create_time) AS oldest'
                . ' FROM eb_' . self::T_ORDER_PROFIT . ' p' . $w2;
            $rr = Db::query($sql, $bind2);
            $r = is_array($rr) && isset($rr[0]) ? $rr[0] : null;
            if ($r !== null) {
                $pending = [
                    'order_count' => (int)$r['c'],
                    'profit_amount_cents' => (int)$r['profit_cents'],
                    'profit_amount' => V6FinanceSupport::centsToYuan((int)$r['profit_cents']),
                    'platform_amount_cents' => (int)$r['plat_cents'],
                    'distributor_amount_cents' => (int)$r['dist_cents'],
                    'merchant_amount_cents' => (int)$r['mer_cents'],
                    'merchant_amount' => V6FinanceSupport::centsToYuan((int)$r['mer_cents']),
                    'oldest_at' => V6FinanceSupport::ts($r['oldest']),
                ];
            }
        } catch (\Throwable $e) {
            $degraded[] = 'profit.settle.pending_unavailable';
            $detail['profit.settle.pending_unavailable'] = '待结算快照汇总失败（分润快照表不可用）';
        }

        $data = V6FinanceSupport::pageEnvelope($list, $total === null ? 0 : $total, $page, $pageSize, [
            'period' => ['code' => $period['code_period'], 'label' => $period['label'], 'from' => $period['from'], 'to' => $period['to']],
            'pending' => $pending,
            'total_available' => $total !== null,
            'filters' => ['status' => $status],
            'note' => '真源=eb_meishida_settlement_batch（V6 结算批次）+ eb_meishida_order_profit（待结算池）。老表 eb_meishida_settle_batch（D-628）不参与本列表。',
            'caliber' => V6FinanceSupport::profitCaliber([
                'settle_source' => 'eb_meishida_settlement_batch / eb_meishida_settlement_item（V6 新增）',
            ]),
        ]);
        return $this->ok($data, $degraded, $detail);
    }

    // ==================================================================
    // 五、详情（批次 + 明细 + 按商户汇总）
    // ==================================================================

    public function detail(int $batchId, int $page, int $pageSize): array
    {
        if ($batchId <= 0) {
            throw new V6WriteException(400, 'PARAM_INVALID', '缺少 batch_id', ['field' => 'batch_id']);
        }
        if ($pageSize > self::ITEM_PAGE_MAX) {
            $pageSize = self::ITEM_PAGE_MAX;
        }
        $degraded = [];
        $detail = [];
        try {
            $batch = Db::name(self::T_BATCH)->where('batch_id', $batchId)->find();
        } catch (\Throwable $e) {
            throw new V6WriteException(503, 'DEPENDENCY_UNAVAILABLE', '结算批次表不可用，请先执行 02 DDL');
        }
        if (!$batch) {
            throw new V6WriteException(404, 'BATCH_NOT_FOUND', '结算批次不存在', ['batch_id' => $batchId]);
        }

        $offset = ($page - 1) * $pageSize;
        $total = 0;
        $items = [];
        try {
            $total = (int)Db::name(self::T_ITEM)->where('batch_id', $batchId)->count();
            $rows = Db::name(self::T_ITEM)->where('batch_id', $batchId)->order('item_id asc')
                ->limit($offset, $pageSize)->select()->toArray();
            // 订单号补齐（一次查齐，缺行不失败）
            $orderIds = array_values(array_unique(array_map(static fn($r) => (int)$r['order_id'], (array)$rows)));
            $orderSns = [];
            if ($orderIds) {
                try {
                    $os = Db::name(self::T_ORDER)->whereIn('order_id', $orderIds)->field('order_id,order_sn')->select()->toArray();
                    foreach ((array)$os as $o) {
                        $orderSns[(int)$o['order_id']] = (string)$o['order_sn'];
                    }
                } catch (\Throwable $e) {
                    $degraded[] = 'profit.settle.order_sn_unavailable';
                    $detail['profit.settle.order_sn_unavailable'] = '订单号补齐失败（订单表不可用），明细仍可核对金额';
                }
            }
            foreach ((array)$rows as $r) {
                $items[] = [
                    'item_id' => (int)$r['item_id'],
                    'order_id' => (int)$r['order_id'],
                    'order_sn' => $orderSns[(int)$r['order_id']] ?? null,
                    'mer_id' => (int)$r['mer_id'],
                    'mer_name' => V6FinanceSupport::strOrNull($r['mer_name'] ?? ''),
                    'order_profit_id' => (int)$r['order_profit_id'],
                    'settle_amount_cents' => (int)$r['settle_amount_cents'],
                    'settle_amount' => V6FinanceSupport::centsToYuan((int)$r['settle_amount_cents']),
                    'profit_amount_cents' => (int)$r['profit_amount_cents'],
                    'profit_amount' => V6FinanceSupport::centsToYuan((int)$r['profit_amount_cents']),
                    'platform_amount_cents' => (int)$r['platform_amount_cents'],
                    'platform_amount' => V6FinanceSupport::centsToYuan((int)$r['platform_amount_cents']),
                    'distributor_amount_cents' => (int)$r['distributor_amount_cents'],
                    'distributor_amount' => V6FinanceSupport::centsToYuan((int)$r['distributor_amount_cents']),
                    'merchant_amount_cents' => (int)$r['merchant_amount_cents'],
                    'merchant_amount' => V6FinanceSupport::centsToYuan((int)$r['merchant_amount_cents']),
                    'line_id' => (int)$r['line_id'],
                    'line_status' => (string)$r['line_status'],
                    'distributor_uid' => (int)$r['distributor_uid'],
                    'distributor_name' => V6FinanceSupport::strOrNull($r['distributor_name'] ?? ''),
                    'status' => (int)$r['status'],
                    'status_text' => self::STATUS_TEXT[(int)$r['status']] ?? ('状态' . (int)$r['status']),
                ];
            }
        } catch (\Throwable $e) {
            $degraded[] = 'profit.settle.items_unavailable';
            $detail['profit.settle.items_unavailable'] = '结算明细表（eb_meishida_settlement_item）不可用';
        }

        // 按商户汇总（明细全量 GROUP BY，不做分页）
        $merSummary = [];
        try {
            $g = Db::query('SELECT mer_id, mer_name, COUNT(*) AS c,'
                . ' CAST(ROUND(COALESCE(SUM(platform_amount_cents),0)) AS SIGNED) AS plat,'
                . ' CAST(ROUND(COALESCE(SUM(distributor_amount_cents),0)) AS SIGNED) AS dist,'
                . ' CAST(ROUND(COALESCE(SUM(merchant_amount_cents),0)) AS SIGNED) AS mer'
                . ' FROM eb_' . self::T_ITEM . ' WHERE batch_id = :bid GROUP BY mer_id, mer_name ORDER BY mer DESC',
                ['bid' => $batchId]);
            foreach ((array)$g as $s) {
                $merSummary[] = [
                    'mer_id' => (int)$s['mer_id'],
                    'mer_name' => V6FinanceSupport::strOrNull($s['mer_name'] ?? ''),
                    'order_count' => (int)$s['c'],
                    'platform_amount_cents' => (int)$s['plat'],
                    'distributor_amount_cents' => (int)$s['dist'],
                    'merchant_amount_cents' => (int)$s['mer'],
                    'merchant_amount' => V6FinanceSupport::centsToYuan((int)$s['mer']),
                ];
            }
        } catch (\Throwable $e) {
            $merSummary = [];
        }

        $batchView = $this->batchView($batch);
        $vm = $this->voucherMap([$batchId]);
        if (isset($vm[$batchId])) {
            $batchView['has_voucher'] = true;
            $batchView['voucher'] = $vm[$batchId];
        }
        $data = [
            'batch' => $batchView,
            'mer_summary' => $merSummary,
            'items' => V6FinanceSupport::pageEnvelope($items, $total, $page, $pageSize),
            'can_confirm' => (int)$batch['status'] === self::ST_PENDING,
            'can_pay' => (int)$batch['status'] === self::ST_SETTLED,
            'caliber' => V6FinanceSupport::profitCaliber([
                'settle_source' => 'eb_meishida_settlement_batch / eb_meishida_settlement_item（V6 新增）',
            ]),
        ];
        return $this->ok($data, $degraded, $detail);
    }

    // ==================================================================
    // 内部
    // ==================================================================

    private function batchView(array $r): array
    {
        $st = (int)($r['status'] ?? 0);
        $total = (int)($r['total_amount_cents'] ?? 0);
        $plat = (int)($r['platform_amount_cents'] ?? 0);
        $dist = (int)($r['distributor_amount_cents'] ?? 0);
        $mer = (int)($r['merchant_amount_cents'] ?? 0);
        return [
            'batch_id' => (int)($r['batch_id'] ?? 0),
            'batch_no' => (string)($r['batch_no'] ?? ''),
            'period_start' => V6FinanceSupport::strOrNull((string)($r['period_start'] ?? '')),
            'period_end' => V6FinanceSupport::strOrNull((string)($r['period_end'] ?? '')),
            'status' => $st,
            'status_text' => self::STATUS_TEXT[$st] ?? ('状态' . $st),
            'total_amount_cents' => $total,
            'total_amount' => V6FinanceSupport::centsToYuan($total),
            'platform_amount_cents' => $plat,
            'platform_amount' => V6FinanceSupport::centsToYuan($plat),
            'distributor_amount_cents' => $dist,
            'distributor_amount' => V6FinanceSupport::centsToYuan($dist),
            'merchant_amount_cents' => $mer,
            'merchant_amount' => V6FinanceSupport::centsToYuan($mer),
            'order_count' => (int)($r['order_count'] ?? 0),
            'mer_count' => (int)($r['mer_count'] ?? 0),
            'operator_id' => (int)($r['operator_id'] ?? 0),
            'operator_name' => V6FinanceSupport::strOrNull($r['operator_name'] ?? ''),
            'confirm_operator_id' => (int)($r['confirm_operator_id'] ?? 0),
            'confirm_operator_name' => V6FinanceSupport::strOrNull($r['confirm_operator_name'] ?? ''),
            'pay_operator_id' => (int)($r['pay_operator_id'] ?? 0),
            'pay_operator_name' => V6FinanceSupport::strOrNull($r['pay_operator_name'] ?? ''),
            'remark' => V6FinanceSupport::strOrNull($r['remark'] ?? ''),
            'created_at' => V6FinanceSupport::ts($r['created_at'] ?? null),
            'confirmed_at' => V6FinanceSupport::ts($r['confirmed_at'] ?? null),
            'paid_at' => V6FinanceSupport::ts($r['paid_at'] ?? null),
            'has_voucher' => false,
            'voucher' => null,
            'can_confirm' => $st === self::ST_PENDING,
            'can_pay' => $st === self::ST_SETTLED,
        ];
    }

    /** 打款凭证映射：target_type=settlement_batch，target_id=batch_id */
    private function voucherMap(array $batchIds): array
    {
        $ids = array_values(array_filter(array_map('intval', $batchIds), static fn($v) => $v > 0));
        if (!$ids) {
            return [];
        }
        try {
            $rows = Db::name(self::T_VOUCHER)
                ->where('target_type', self::V_TARGET_BATCH)
                ->whereIn('target_id', $ids)
                ->select()->toArray();
        } catch (\Throwable $e) {
            return [];
        }
        $map = [];
        foreach ((array)$rows as $r) {
            $map[(int)$r['target_id']] = [
                'voucher_no' => (string)$r['voucher_no'],
                'voucher_url' => V6FinanceSupport::strOrNull($r['voucher_url'] ?? null),
                'pay_time' => V6FinanceSupport::ts($r['pay_time'] ?? null),
                'operator_name' => V6FinanceSupport::strOrNull($r['operator_name'] ?? null),
                'amount_cents' => (int)$r['amount_cents'],
                'amount' => V6FinanceSupport::centsToYuan((int)$r['amount_cents']),
            ];
        }
        return $map;
    }

    /** 周期解析：period 参数优先；否则 period_start/period_end；都没有 → 上周一~上周日 */
    private function resolvePeriod(array $in): array
    {
        $ps = trim((string)($in['period_start'] ?? ''));
        $pe = trim((string)($in['period_end'] ?? ''));
        if ($ps !== '' || $pe !== '') {
            if (!V6FinanceSupport::isValidDate($ps) || !V6FinanceSupport::isValidDate($pe)) {
                throw new V6WriteException(400, 'PARAM_INVALID', 'period_start/period_end 须为 YYYY-MM-DD 真实日期', ['field' => $ps === '' ? 'period_start' : 'period_end']);
            }
            return [$ps, $pe];
        }
        $periodRaw = trim((string)($in['period'] ?? ''));
        if ($periodRaw !== '') {
            $p = V6FinanceSupport::parsePeriod(['period' => $periodRaw]);
            if (empty($p['ok'])) {
                throw new V6WriteException(400, 'PARAM_INVALID', (string)($p['msg'] ?? 'period 非法'), ['field' => 'period']);
            }
            return [substr((string)$p['from'], 0, 10), substr((string)$p['to'], 0, 10)];
        }
        // 默认上周一 ~ 上周日（周结口径）
        $dow = (int)date('N'); // 1=周一
        $thisMonday = strtotime('-' . ($dow - 1) . ' days');
        $start = date('Y-m-d', $thisMonday - 7 * 86400);
        $end = date('Y-m-d', $thisMonday - 86400);
        return [$start, $end];
    }

    private function findBatchByPeriod(string $start, string $end): ?array
    {
        try {
            $row = Db::name(self::T_BATCH)->where('period_start', $start)->where('period_end', $end)->find();
        } catch (\Throwable $e) {
            throw new V6WriteException(503, 'DEPENDENCY_UNAVAILABLE', '结算批次表不可用，请先执行 M3 DDL（02-m3-settlement-ddl.sql）');
        }
        return $row ?: null;
    }

    private function platformOperator(array $ctx): array
    {
        $admin = (array)($ctx['admin'] ?? []);
        return [
            'type' => 'platform_admin',
            'id' => (int)($ctx['operator_id'] ?? ($admin['admin_id'] ?? 0)),
            'name' => (string)($admin['account'] ?? ''),
        ];
    }

    private function genBatchNo(): string
    {
        for ($i = 0; $i < 3; $i++) {
            $no = 'SB' . date('YmdHis') . str_pad((string)random_int(0, 9999), 4, '0', STR_PAD_LEFT);
            try {
                $exists = Db::name(self::T_BATCH)->where('batch_no', $no)->count();
            } catch (\Throwable $e) {
                $exists = 0;
            }
            if (!$exists) {
                return $no;
            }
        }
        return 'SB' . date('YmdHis') . str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    }

    private function audit(string $opCode, string $action, array $after, array $ctx): void
    {
        $op = $this->platformOperator($ctx);
        $meta = V6WriteSupport::requestMeta();
        $payload = [
            'target' => [
                'type' => 'settlement',
                'id' => (int)($after['batch_id'] ?? 0),
                'sn' => (string)($after['batch_no'] ?? ''),
                'merchant_id' => 0,
            ],
            'before' => [],
            'after' => $after,
            'module' => 'settlement',
            'action' => $action,
            'merchant_id' => 0,
            'remark' => V6WriteSupport::cut((string)($after['remark'] ?? ''), 255),
        ];
        $opt = [
            'operator' => [
                'type' => ((string)($ctx['operator_type'] ?? '') === 'system') ? 'system' : 'platform_admin',
                'id' => (int)$op['id'],
                'account' => (string)$op['name'],
                'name' => ((string)($ctx['operator_type'] ?? '') === 'system') ? '系统（周结定时任务）' : (string)$op['name'],
                'role' => '平台',
                'merchant_id' => 0,
            ],
            // 周结命令（system 操作人）来源记 cron；手动接口记 platform（便于对账时区分）
            'source' => ((string)($ctx['operator_type'] ?? '') === 'system') ? 'cron' : 'platform',
            'ip' => (string)($meta['ip'] ?? ''),
            'ua' => (string)($meta['ua'] ?? ''),
            'request_id' => (string)($meta['request_id'] ?? ''),
            'result' => 1,
        ];
        V6WriteSupport::audit($opCode, $payload, $opt, ['domain' => 'finance', 'module' => 'settlement', 'action' => $action], true);
    }

    private function statusText(int $st): string
    {
        return self::STATUS_TEXT[$st] ?? ('状态' . $st);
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
