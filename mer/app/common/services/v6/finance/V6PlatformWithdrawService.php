<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 平台端「商户提现审批 + 打款」写/读服务
// +----------------------------------------------------------------------
// | 批次：settle-weekly-pay（资金闭环 R4）｜2026-12-19
// |
// | 真源：eb_financial（crmeb 商户余额提现单，与已上线 /m6/api/withdraw/apply 同一张表）
// |   status          0 待审核 / 1 已通过（待打款） / -1 已驳回
// |   financial_status 0 未打款 / 1 已打款（老后台「修改凭证」= 打款登记，语义一致）
// |   image            打款凭证截图（老结构），admin_mark 记凭证号/备注
// | 附加：eb_meishida_settle_pay_voucher（打款凭证台账，唯一键 target 保证不重复打款）
// |
// | 状态机：
// |   0 待审核 --approve--> 1 已通过（待打款） --pay--> 已打款（financial_status=1）
// |   0 待审核 --reject(必填原因)--> -1 已驳回（**同事务退回商户余额**）
// | 铁律：
// |   1) 通过/驳回/打款：路由 profit.settle.audit + 服务层权限码双闸（超管或持码账号可执行）；
// |   2) **不做自动转账**：打款只登记「已打款 + 凭证号/截图/时间」，钱由平台线下转账；
// |   3) 每步事务 + 行锁 + 幂等（重复打款 409 / 同凭证重放 200 idempotent）；
// |   4) 驳回必须同事务把钱退回余额（addMoney），并复核余额增量，否则整体回滚；
// |   5) 审计 eb_msd_operation_log：withdraw.audit.approve / withdraw.audit.reject / withdraw.pay，
// |      审计只记金额与凭证号，不记完整卡号。
// +----------------------------------------------------------------------

namespace app\common\services\v6\finance;

use app\common\repositories\system\merchant\MerchantRepository;
use app\common\services\v6write\V6WriteException;
use app\common\services\v6write\V6WriteSupport;
use think\facade\Db;

class V6PlatformWithdrawService
{
    public const T_FINANCIAL = 'financial';
    public const T_MERCHANT = 'merchant';
    public const T_VOUCHER = 'meishida_settle_pay_voucher';

    public const ST_PENDING = 0;
    public const ST_PASSED = 1;
    public const ST_REJECTED = -1;

    public const ST_TEXT = [0 => '待审核', 1 => '已通过（待打款）', -1 => '已驳回'];

    /** 打款凭证类型 */
    public const V_TARGET_WITHDRAW = 'withdraw';

    /** 凭证号长度 */
    public const VOUCHER_NO_MIN = 4;
    public const VOUCHER_NO_MAX = 64;
    public const VOUCHER_URL_MAX = 500;
    /** 驳回原因最少字数（写不清原因等于没留痕） */
    public const REJECT_REASON_MIN = 2;
    public const REJECT_REASON_MAX = 100;

    /** 通过后超过 N 小时未打款 → 对账列为「待打款超时」 */
    public const UNPAID_ALERT_HOURS = 48;

    // ==================================================================
    // 一、列表（平台看提现申请）
    // ==================================================================

    /**
     * @param array $params status(all|0|1|-1) / period / date_from / date_to / mer_id / keyword / financial_status
     */
    public function list(array $params, int $page, int $pageSize): array
    {
        $degraded = [];
        $detail = [];
        $offset = ($page - 1) * $pageSize;

        $status = null;
        $statusRaw = strtolower(trim((string)($params['status'] ?? 'all')));
        if ($statusRaw === '') {
            $statusRaw = 'all';
        }
        $alias = ['all' => null, 'pending' => 0, 'passed' => 1, 'rejected' => -1, '0' => 0, '1' => 1, '-1' => -1];
        if (!array_key_exists($statusRaw, $alias)) {
            return $this->paramError('status', 'status 仅支持 all / 0待审核 / 1已通过 / -1已驳回（或 pending/passed/rejected）');
        }
        $status = $alias[$statusRaw];

        $period = V6FinanceSupport::parsePeriod($params);
        if (!$period['ok']) {
            return $this->paramError((string)$period['field'], (string)$period['msg']);
        }

        $bind = ['from' => $period['from'], 'to' => $period['to']];
        $where = ' WHERE f.is_del = 0 AND f.type = 0 AND f.create_time BETWEEN :from AND :to';
        if ($status !== null) {
            $where .= ' AND f.status = :st';
            $bind['st'] = $status;
        }
        $merId = (int)($params['mer_id'] ?? 0);
        if ($merId > 0) {
            $where .= ' AND f.mer_id = :mer';
            $bind['mer'] = $merId;
        }
        $kw = trim((string)($params['keyword'] ?? ''));
        if ($kw !== '') {
            $where .= ' AND (f.financial_sn LIKE :kw OR m.mer_name LIKE :kw2)';
            $bind['kw'] = '%' . $kw . '%';
            $bind['kw2'] = '%' . $kw . '%';
        }
        $fsRaw = trim((string)($params['financial_status'] ?? ''));
        if ($fsRaw !== '' && $fsRaw !== 'all') {
            if (!in_array($fsRaw, ['0', '1'], true)) {
                return $this->paramError('financial_status', 'financial_status 仅支持 0 未打款 / 1 已打款 / all');
            }
            $where .= ' AND f.financial_status = :fs';
            $bind['fs'] = (int)$fsRaw;
        }

        $total = null;
        $rows = [];
        try {
            $t = Db::query('SELECT COUNT(*) AS c FROM eb_' . self::T_FINANCIAL . ' f LEFT JOIN eb_' . self::T_MERCHANT . ' m ON m.mer_id = f.mer_id' . $where, $bind);
            $total = (int)($t[0]['c'] ?? 0);
            $rows = Db::query('SELECT f.financial_id, f.financial_sn, f.mer_id, f.extract_money, f.financial_type,'
                . ' f.financial_account, f.financial_status, f.status, f.refusal, f.admin_mark, f.mark, f.image,'
                . ' f.mer_money, f.admin_id, f.mer_admin_id, f.create_time, f.status_time, f.update_time,'
                . ' m.mer_name'
                . ' FROM eb_' . self::T_FINANCIAL . ' f LEFT JOIN eb_' . self::T_MERCHANT . ' m ON m.mer_id = f.mer_id'
                . $where . ' ORDER BY f.status ASC, f.create_time DESC, f.financial_id DESC LIMIT ' . (int)$offset . ',' . (int)$pageSize, $bind);
        } catch (\Throwable $e) {
            $degraded[] = 'withdraw.list_unavailable';
            $detail['withdraw.list_unavailable'] = '提现单表（eb_financial）不可用，列表为空态（不是 0 条的真实统计）';
            $total = null;
            $rows = [];
        }

        // 本页凭证映射（一次查齐，避免 N+1）
        $vouchers = $this->voucherMap(array_map(static fn($r) => (int)$r['financial_id'], (array)$rows));

        $list = [];
        $now = V6FinanceSupport::now();
        foreach ((array)$rows as $r) {
            $cents = V6FinanceSupport::toCents($r['extract_money']);
            $st = (int)$r['status'];
            $fs = (int)$r['financial_status'];
            $fid = (int)$r['financial_id'];
            $v = $vouchers[$fid] ?? null;
            $canPay = $st === self::ST_PASSED && $fs !== 1;
            $list[] = [
                'financial_id' => $fid,
                'financial_sn' => (string)$r['financial_sn'],
                'mer_id' => (int)$r['mer_id'],
                'mer_name' => V6FinanceSupport::strOrNull($r['mer_name']),
                'amount_cents' => $cents,
                'amount' => V6FinanceSupport::centsToYuan($cents),
                'status' => $st,
                'status_text' => self::ST_TEXT[$st] ?? ('状态' . $st),
                'financial_status' => $fs,
                'financial_status_text' => $fs === 1 ? '已打款' : '未打款',
                'refusal' => V6FinanceSupport::strOrNull($r['refusal']),
                'remark' => V6FinanceSupport::strOrNull($r['mark']),
                'admin_mark' => V6FinanceSupport::strOrNull($r['admin_mark']),
                'has_voucher' => trim((string)($r['image'] ?? '')) !== '' || $v !== null,
                'voucher' => $v,
                'account_type' => V6FinanceSupport::intOrNull($r['financial_type']),
                'account_type_text' => V6FinanceSupport::FINANCIAL_TYPE_TEXT[(int)$r['financial_type']] ?? null,
                'account_masked' => $this->maskAccountJson((string)($r['financial_account'] ?? ''), (int)$r['financial_type']),
                'balance_after_cents' => V6FinanceSupport::toCents($r['mer_money']),
                'balance_after' => V6FinanceSupport::centsToYuan(V6FinanceSupport::toCents($r['mer_money'])),
                'applied_at' => V6FinanceSupport::ts($r['create_time']),
                'audited_at' => V6FinanceSupport::ts($r['status_time']),
                'paid_at' => $fs === 1 ? ($v['pay_time'] ?? V6FinanceSupport::ts($r['update_time'])) : null,
                'overdue_unpaid' => $canPay && $this->hoursSince((string)($r['status_time'] ?? $r['create_time'] ?? '')) >= self::UNPAID_ALERT_HOURS,
                'can_approve' => $st === self::ST_PENDING,
                'can_reject' => $st === self::ST_PENDING,
                'can_pay' => $canPay,
            ];
        }

        // 汇总（全量过滤条件，不受分页影响）
        $summary = null;
        try {
            $bind2 = ['from' => $period['from'], 'to' => $period['to']];
            $w2 = ' WHERE f.is_del = 0 AND f.type = 0 AND f.create_time BETWEEN :from AND :to';
            if ($merId > 0) {
                $w2 .= ' AND f.mer_id = :mer';
                $bind2['mer'] = $merId;
            }
            $agg = Db::query('SELECT'
                . ' SUM(CASE WHEN f.status = 0 THEN 1 ELSE 0 END) AS pending_cnt,'
                . ' ' . V6FinanceSupport::centsExpr('CASE WHEN f.status = 0 THEN f.extract_money ELSE 0 END') . ' AS pending_cents,'
                . ' SUM(CASE WHEN f.status = 1 AND f.financial_status <> 1 THEN 1 ELSE 0 END) AS passed_unpaid_cnt,'
                . ' ' . V6FinanceSupport::centsExpr('CASE WHEN f.status = 1 AND f.financial_status <> 1 THEN f.extract_money ELSE 0 END') . ' AS passed_unpaid_cents,'
                . ' SUM(CASE WHEN f.status = 1 AND f.financial_status = 1 THEN 1 ELSE 0 END) AS paid_cnt,'
                . ' ' . V6FinanceSupport::centsExpr('CASE WHEN f.status = 1 AND f.financial_status = 1 THEN f.extract_money ELSE 0 END') . ' AS paid_cents,'
                . ' SUM(CASE WHEN f.status = -1 THEN 1 ELSE 0 END) AS rejected_cnt,'
                . ' ' . V6FinanceSupport::centsExpr('CASE WHEN f.status = -1 THEN f.extract_money ELSE 0 END') . ' AS rejected_cents'
                . ' FROM eb_' . self::T_FINANCIAL . ' f' . $w2, $bind2);
            $a = is_array($agg) && isset($agg[0]) ? $agg[0] : [];
            $summary = [
                'pending_count' => (int)($a['pending_cnt'] ?? 0),
                'pending_amount_cents' => (int)($a['pending_cents'] ?? 0),
                'pending_amount' => V6FinanceSupport::centsToYuan((int)($a['pending_cents'] ?? 0)),
                'passed_unpaid_count' => (int)($a['passed_unpaid_cnt'] ?? 0),
                'passed_unpaid_amount_cents' => (int)($a['passed_unpaid_cents'] ?? 0),
                'passed_unpaid_amount' => V6FinanceSupport::centsToYuan((int)($a['passed_unpaid_cents'] ?? 0)),
                'paid_count' => (int)($a['paid_cnt'] ?? 0),
                'paid_amount_cents' => (int)($a['paid_cents'] ?? 0),
                'paid_amount' => V6FinanceSupport::centsToYuan((int)($a['paid_cents'] ?? 0)),
                'rejected_count' => (int)($a['rejected_cnt'] ?? 0),
                'rejected_amount_cents' => (int)($a['rejected_cents'] ?? 0),
                'rejected_amount' => V6FinanceSupport::centsToYuan((int)($a['rejected_cents'] ?? 0)),
            ];
        } catch (\Throwable $e) {
            $degraded[] = 'withdraw.summary_unavailable';
            $detail['withdraw.summary_unavailable'] = '提现汇总读取失败';
        }

        return $this->ok(V6FinanceSupport::pageEnvelope($list, $total, $page, $pageSize, [
            'summary' => $summary,
            'filters' => ['status' => $statusRaw],
            'note' => '提现金额在品牌申请时即从余额扣减；平台驳回时同事务退回余额；打款只登记凭证，不做自动转账。',
            'caliber' => V6FinanceSupport::profitCaliber([
                'withdraw_source' => 'eb_financial（status 0待审核/1已通过/-1已驳回；financial_status=1 表示已打款）',
            ]),
        ]), $degraded, $detail);
    }

    // ==================================================================
    // 二、审批（通过 = 待打款 / 驳回 = 退余额）
    // ==================================================================

    public function decide(int $financialId, bool $approve, string $reason, array $ctx): array
    {
        if ($financialId <= 0) {
            throw new V6WriteException(400, 'PARAM_INVALID', '缺少提现单号 financial_id', ['field' => 'financial_id']);
        }
        if (!\app\common\services\v6\V6PlatformPermService::allows((array)($ctx['admin'] ?? []), 'profit.settle.audit')) {
            throw new V6WriteException(403, 'PERM_DENIED', '提现审批需权限「提现/打款审核」（profit.settle.audit）', ['missing' => 'profit.settle.audit']);
        }
        $reason = trim($reason);
        if (!$approve) {
            if ($reason === '') {
                throw new V6WriteException(400, 'REASON_REQUIRED', '驳回必须填写原因（会展示给品牌）', ['field' => 'reason']);
            }
            if (mb_strlen($reason) < self::REJECT_REASON_MIN) {
                throw new V6WriteException(400, 'REASON_REQUIRED', '驳回原因至少 ' . self::REJECT_REASON_MIN . ' 个字', ['field' => 'reason']);
            }
            if (mb_strlen($reason) > self::REJECT_REASON_MAX) {
                throw new V6WriteException(400, 'PARAM_INVALID', '驳回原因过长（≤' . self::REJECT_REASON_MAX . ' 字）', ['field' => 'reason']);
            }
        }
        $now = V6FinanceSupport::now();
        $opId = (int)($ctx['operator_id'] ?? 0);
        $opName = $this->operatorName($ctx);

        $out = Db::transaction(function () use ($financialId, $approve, $reason, $now, $opId, $opName, $ctx) {
            $row = Db::name(self::T_FINANCIAL)->where('financial_id', $financialId)->where('is_del', 0)->lock(true)->find();
            if (!$row) {
                throw new V6WriteException(404, 'WITHDRAW_NOT_FOUND', '提现申请不存在或已删除', ['financial_id' => $financialId]);
            }
            if ((int)$row['type'] !== 0) {
                throw new V6WriteException(400, 'WITHDRAW_TYPE_UNSUPPORTED', '仅支持余额提现单审批（保证金类请走老后台）', ['financial_id' => $financialId]);
            }
            $st = (int)$row['status'];
            if ($st !== self::ST_PENDING) {
                throw new V6WriteException(409, 'WITHDRAW_STATE_CONFLICT', '该提现申请已处理（当前：' . (self::ST_TEXT[$st] ?? ('状态' . $st)) . '），不能重复审批', [
                    'financial_id' => $financialId,
                    'status' => $st,
                ]);
            }
            $cents = V6FinanceSupport::toCents($row['extract_money']) ?? 0;
            $merId = (int)$row['mer_id'];
            $refunded = false;
            $balanceAfter = null;

            if ($approve) {
                $affected = Db::name(self::T_FINANCIAL)->where('financial_id', $financialId)->where('status', self::ST_PENDING)->update([
                    'status' => self::ST_PASSED,
                    'refusal' => '',
                    'admin_id' => $opId > 0 ? $opId : null,
                    'status_time' => $now,
                    'update_time' => $now,
                    'admin_mark' => $this->appendMark((string)($row['admin_mark'] ?? ''), '平台通过：' . $opName),
                ]);
                if ($affected !== 1) {
                    throw new V6WriteException(409, 'WITHDRAW_STATE_CONFLICT', '提现单状态已被并发修改，请刷新后重试', ['financial_id' => $financialId]);
                }
            } else {
                // 驳回：同事务退回商户余额（与老后台 cancel() 同一语义），并复核余额增量
                $mer = Db::name(self::T_MERCHANT)->where('mer_id', $merId)->field('mer_id,mer_money,is_del')->lock(true)->find();
                if (!$mer) {
                    throw new V6WriteException(404, 'MERCHANT_NOT_FOUND', '提现单所属品牌不存在，无法退回余额', ['mer_id' => $merId]);
                }
                $before = V6FinanceSupport::toCents($mer['mer_money']);
                if ($before === null) {
                    throw new V6WriteException(503, 'BALANCE_UNAVAILABLE', '品牌余额暂不可读，驳回已回滚');
                }
                $want = $before + $cents;
                /** @var MerchantRepository $merRepo */
                $merRepo = app()->make(MerchantRepository::class);
                $merRepo->addMoney($merId, V6FinanceSupport::centsToFloat($cents));
                $after = V6FinanceSupport::toCents(Db::name(self::T_MERCHANT)->where('mer_id', $merId)->value('mer_money'));
                if ($after === null || $after !== $want) {
                    throw new V6WriteException(503, 'BALANCE_WRITE_MISMATCH', '退回余额未生效（已回滚，资金未变动），请稍后重试', [
                        'mer_id' => $merId,
                        'balance_before_cents' => $before,
                        'expect_after_cents' => $want,
                        'actual_after_cents' => $after,
                    ]);
                }
                $affected = Db::name(self::T_FINANCIAL)->where('financial_id', $financialId)->where('status', self::ST_PENDING)->update([
                    'status' => self::ST_REJECTED,
                    'refusal' => V6WriteSupport::cut($reason, self::REJECT_REASON_MAX),
                    'admin_id' => $opId > 0 ? $opId : null,
                    'status_time' => $now,
                    'update_time' => $now,
                    'admin_mark' => $this->appendMark((string)($row['admin_mark'] ?? ''), '平台驳回：' . $reason),
                ]);
                if ($affected !== 1) {
                    throw new V6WriteException(409, 'WITHDRAW_STATE_CONFLICT', '提现单状态已被并发修改（已回滚，余额未变动），请刷新后重试', ['financial_id' => $financialId]);
                }
                $refunded = true;
                $balanceAfter = $after;
            }

            // 审计（事务内必须成功，失败整体回滚）
            $opCode = $approve ? 'withdraw.audit.approve' : 'withdraw.audit.reject';
            $this->auditMust($opCode, $merId, $ctx, [
                'target' => ['type' => 'withdraw', 'id' => $financialId, 'sn' => (string)$row['financial_sn'], 'merchant_id' => $merId],
                'after' => [
                    'status' => $approve ? self::ST_PASSED : self::ST_REJECTED,
                    'status_text' => $approve ? '已通过（待打款）' : '已驳回',
                    'amount_cents' => $cents,
                    'amount' => V6FinanceSupport::centsToYuan($cents),
                    'reject_reason' => $approve ? null : $reason,
                    'refunded' => $refunded,
                ],
                'remark' => ($approve ? '平台通过提现 ' : '平台驳回提现 ') . V6FinanceSupport::centsToYuan($cents) . ' 元'
                    . ($approve ? '（待打款）' : '，退回余额'),
            ]);

            $fresh = Db::name(self::T_FINANCIAL)->where('financial_id', $financialId)->find();
            return [
                'financial_id' => $financialId,
                'financial_sn' => (string)$row['financial_sn'],
                'mer_id' => $merId,
                'amount_cents' => $cents,
                'amount' => V6FinanceSupport::centsToYuan($cents),
                'status' => (int)$fresh['status'],
                'status_text' => self::ST_TEXT[(int)$fresh['status']] ?? null,
                'approved' => $approve,
                'refunded' => $refunded,
                'balance_after_cents' => $balanceAfter,
                'balance_after' => V6FinanceSupport::centsToYuan($balanceAfter),
                'audited_at' => $now,
                'next_step' => $approve ? '已通过，等待打款登记' : '已驳回，金额已退回商户余额',
            ];
        });

        return $this->ok($out);
    }

    // ==================================================================
    // 三、打款登记（只标记状态，不转账）
    // ==================================================================

    /**
     * @param array $in {voucher_no, voucher_url?, pay_time?, remark?, request_id?}
     */
    public function pay(int $financialId, array $in, array $ctx): array
    {
        if ($financialId <= 0) {
            throw new V6WriteException(400, 'PARAM_INVALID', '缺少提现单号 financial_id', ['field' => 'financial_id']);
        }
        if (!\app\common\services\v6\V6PlatformPermService::allows((array)($ctx['admin'] ?? []), 'profit.settle.audit')) {
            throw new V6WriteException(403, 'PERM_DENIED', '打款登记需权限「提现/打款审核」（profit.settle.audit）', ['missing' => 'profit.settle.audit']);
        }
        $voucherNo = trim((string)($in['voucher_no'] ?? ''));
        if ($voucherNo === '') {
            throw new V6WriteException(400, 'VOUCHER_REQUIRED', '请填写打款凭证号/银行流水号（打款必须可追溯）', ['field' => 'voucher_no']);
        }
        if (mb_strlen($voucherNo) < self::VOUCHER_NO_MIN || mb_strlen($voucherNo) > self::VOUCHER_NO_MAX) {
            throw new V6WriteException(400, 'PARAM_INVALID', '凭证号长度须 ' . self::VOUCHER_NO_MIN . '–' . self::VOUCHER_NO_MAX . ' 位', ['field' => 'voucher_no']);
        }
        $voucherUrl = trim((string)($in['voucher_url'] ?? ''));
        if ($voucherUrl !== '') {
            if (mb_strlen($voucherUrl) > self::VOUCHER_URL_MAX) {
                throw new V6WriteException(400, 'PARAM_INVALID', '凭证截图地址过长（≤' . self::VOUCHER_URL_MAX . ' 字符）', ['field' => 'voucher_url']);
            }
            if (!preg_match('#^https?://#i', $voucherUrl) && !preg_match('#^/[A-Za-z0-9_\-./]#', $voucherUrl)) {
                throw new V6WriteException(400, 'PARAM_INVALID', '凭证截图地址格式不正确（http(s) 或站内相对路径）', ['field' => 'voucher_url']);
            }
        }
        $now = V6FinanceSupport::now();
        $payTime = trim((string)($in['pay_time'] ?? ''));
        if ($payTime === '') {
            $payTime = $now;
        } else {
            $ts = strtotime($payTime);
            if ($ts === false) {
                throw new V6WriteException(400, 'PARAM_INVALID', '打款时间格式不正确（例：2026-12-19 10:30:00）', ['field' => 'pay_time']);
            }
            if ($ts > time() + 300) {
                throw new V6WriteException(400, 'PARAM_INVALID', '打款时间不能晚于当前时间', ['field' => 'pay_time']);
            }
            $payTime = date('Y-m-d H:i:s', $ts);
        }
        $remark = trim((string)($in['remark'] ?? ''));
        if (mb_strlen($remark) > 200) {
            throw new V6WriteException(400, 'PARAM_INVALID', '备注过长（≤200 字）', ['field' => 'remark']);
        }
        $requestId = trim((string)($in['request_id'] ?? ''));
        $opId = (int)($ctx['operator_id'] ?? 0);
        $opName = $this->operatorName($ctx);

        $out = Db::transaction(function () use ($financialId, $voucherNo, $voucherUrl, $payTime, $remark, $requestId, $ctx, $opId, $opName, $now) {
            $row = Db::name(self::T_FINANCIAL)->where('financial_id', $financialId)->where('is_del', 0)->lock(true)->find();
            if (!$row) {
                throw new V6WriteException(404, 'WITHDRAW_NOT_FOUND', '提现申请不存在或已删除', ['financial_id' => $financialId]);
            }
            $st = (int)$row['status'];
            $fs = (int)$row['financial_status'];
            $cents = V6FinanceSupport::toCents($row['extract_money']) ?? 0;
            $merId = (int)$row['mer_id'];

            // 幂等：已有本单凭证 → 同凭证号重放 200；不同凭证号 409
            $exist = Db::name(self::T_VOUCHER)->where('target_type', self::V_TARGET_WITHDRAW)->where('target_id', $financialId)->find();
            if ($exist) {
                if ((string)$exist['voucher_no'] === $voucherNo) {
                    return [
                        'financial_id' => $financialId,
                        'financial_sn' => (string)$row['financial_sn'],
                        'mer_id' => $merId,
                        'amount_cents' => $cents,
                        'amount' => V6FinanceSupport::centsToYuan($cents),
                        'status' => $st,
                        'status_text' => self::ST_TEXT[$st] ?? null,
                        'financial_status' => 1,
                        'financial_status_text' => '已打款',
                        'paid' => true,
                        'idempotent' => true,
                        'voucher_no' => $voucherNo,
                        'voucher_url' => V6FinanceSupport::strOrNull($exist['voucher_url'] ?? null),
                        'pay_time' => V6FinanceSupport::ts($exist['pay_time'] ?? null),
                        'note' => '该提现单已用同一凭证号登记过打款，本次未重复写入',
                    ];
                }
                throw new V6WriteException(409, 'WITHDRAW_ALREADY_PAID', '该提现单已登记过打款（凭证号不同），不能重复打款', [
                    'financial_id' => $financialId,
                    'existing_voucher_no' => (string)$exist['voucher_no'],
                ]);
            }
            if ($st === self::ST_REJECTED) {
                throw new V6WriteException(409, 'WITHDRAW_STATE_CONFLICT', '该提现申请已驳回，不能打款', ['financial_id' => $financialId]);
            }
            if ($st !== self::ST_PASSED) {
                throw new V6WriteException(409, 'WITHDRAW_NOT_APPROVED', '该提现申请还未通过审核，不能打款', [
                    'financial_id' => $financialId,
                    'status' => $st,
                ]);
            }
            if ($fs === 1) {
                throw new V6WriteException(409, 'WITHDRAW_ALREADY_PAID', '该提现单已标记已打款，不能重复操作', ['financial_id' => $financialId]);
            }

            $accountMasked = $this->maskAccountJson((string)($row['financial_account'] ?? ''), (int)$row['financial_type']);
            try {
                Db::name(self::T_VOUCHER)->insert([
                    'target_type' => self::V_TARGET_WITHDRAW,
                    'target_id' => $financialId,
                    'target_sn' => V6WriteSupport::cut((string)$row['financial_sn'], 64),
                    'mer_id' => $merId,
                    'amount_cents' => $cents,
                    'voucher_no' => V6WriteSupport::cut($voucherNo, self::VOUCHER_NO_MAX),
                    'voucher_url' => V6WriteSupport::cut($voucherUrl, self::VOUCHER_URL_MAX),
                    'pay_time' => $payTime,
                    'account_type' => (int)$row['financial_type'],
                    'account_masked' => V6WriteSupport::cut((string)$accountMasked, 64),
                    'operator_id' => $opId,
                    'operator_name' => V6WriteSupport::cut($opName, 64),
                    'source' => 'platform',
                    'remark' => V6WriteSupport::cut($remark, 255),
                    'request_id' => V6WriteSupport::cut($requestId, 64),
                    'created_at' => $now,
                ]);
            } catch (\Throwable $e) {
                // 唯一键冲突 = 并发重复打款
                throw new V6WriteException(409, 'WITHDRAW_ALREADY_PAID', '该提现单已被并发登记打款（唯一键冲突），本次未写入', [
                    'financial_id' => $financialId,
                ]);
            }

            $update = [
                'financial_status' => 1,
                'admin_id' => $opId > 0 ? $opId : null,
                'update_time' => $payTime,
                'admin_mark' => $this->appendMark((string)($row['admin_mark'] ?? ''), '已打款 ' . $voucherNo . ($remark !== '' ? '：' . $remark : '')),
            ];
            if ($voucherUrl !== '') {
                $update['image'] = $voucherUrl;
            }
            $affected = Db::name(self::T_FINANCIAL)->where('financial_id', $financialId)->where('financial_status', '<>', 1)->update($update);
            if ($affected !== 1) {
                throw new V6WriteException(409, 'WITHDRAW_STATE_CONFLICT', '提现单打款状态已被并发修改，本次已回滚', ['financial_id' => $financialId]);
            }

            $this->auditMust('withdraw.pay', $merId, $ctx, [
                'target' => ['type' => 'withdraw', 'id' => $financialId, 'sn' => (string)$row['financial_sn'], 'merchant_id' => $merId],
                'after' => [
                    'status' => self::ST_PASSED,
                    'financial_status' => 1,
                    'financial_status_text' => '已打款',
                    'amount_cents' => $cents,
                    'amount' => V6FinanceSupport::centsToYuan($cents),
                    'voucher_no' => $voucherNo,
                    'pay_time' => $payTime,
                ],
                'remark' => '登记提现打款 ' . V6FinanceSupport::centsToYuan($cents) . ' 元，凭证号 ' . $voucherNo,
            ]);

            return [
                'financial_id' => $financialId,
                'financial_sn' => (string)$row['financial_sn'],
                'mer_id' => $merId,
                'amount_cents' => $cents,
                'amount' => V6FinanceSupport::centsToYuan($cents),
                'status' => self::ST_PASSED,
                'status_text' => self::ST_TEXT[self::ST_PASSED],
                'financial_status' => 1,
                'financial_status_text' => '已打款',
                'paid' => true,
                'idempotent' => false,
                'voucher_no' => $voucherNo,
                'voucher_url' => $voucherUrl !== '' ? $voucherUrl : null,
                'pay_time' => $payTime,
                'note' => '打款已登记（只标记状态，平台线下转账；不做自动转账）',
            ];
        });

        return $this->ok($out);
    }

    // ==================================================================
    // 四、详情（对账/客服排障用）
    // ==================================================================

    public function detail(int $financialId): array
    {
        if ($financialId <= 0) {
            return $this->paramError('financial_id', '缺少提现单号 financial_id');
        }
        try {
            $row = Db::name(self::T_FINANCIAL)->where('financial_id', $financialId)->where('is_del', 0)->find();
        } catch (\Throwable $e) {
            return $this->ok(['withdraw' => null], ['withdraw.table_unavailable'], ['withdraw.table_unavailable' => '提现单表不可用']);
        }
        if (!$row) {
            return $this->paramError('financial_id', '提现申请不存在');
        }
        $mer = null;
        try {
            $mer = Db::name(self::T_MERCHANT)->where('mer_id', (int)$row['mer_id'])->field('mer_id,mer_name,mer_money')->find();
        } catch (\Throwable $e) {
            $mer = null;
        }
        $v = Db::name(self::T_VOUCHER)->where('target_type', self::V_TARGET_WITHDRAW)->where('target_id', $financialId)->find();
        $cents = V6FinanceSupport::toCents($row['extract_money']);
        $st = (int)$row['status'];
        return $this->ok([
            'withdraw' => [
                'financial_id' => (int)$row['financial_id'],
                'financial_sn' => (string)$row['financial_sn'],
                'mer_id' => (int)$row['mer_id'],
                'mer_name' => V6FinanceSupport::strOrNull($mer['mer_name'] ?? null),
                'amount_cents' => $cents,
                'amount' => V6FinanceSupport::centsToYuan($cents),
                'status' => $st,
                'status_text' => self::ST_TEXT[$st] ?? ('状态' . $st),
                'financial_status' => (int)$row['financial_status'],
                'financial_status_text' => (int)$row['financial_status'] === 1 ? '已打款' : '未打款',
                'refusal' => V6FinanceSupport::strOrNull($row['refusal']),
                'remark' => V6FinanceSupport::strOrNull($row['mark']),
                'admin_mark' => V6FinanceSupport::strOrNull($row['admin_mark']),
                'account_type' => V6FinanceSupport::intOrNull($row['financial_type']),
                'account_type_text' => V6FinanceSupport::FINANCIAL_TYPE_TEXT[(int)$row['financial_type']] ?? null,
                'account_masked' => $this->maskAccountJson((string)($row['financial_account'] ?? ''), (int)$row['financial_type']),
                'applied_at' => V6FinanceSupport::ts($row['create_time']),
                'audited_at' => V6FinanceSupport::ts($row['status_time']),
                'paid_at' => $v ? V6FinanceSupport::ts($v['pay_time']) : null,
            ],
            'voucher' => $v ? [
                'voucher_no' => (string)$v['voucher_no'],
                'voucher_url' => V6FinanceSupport::strOrNull($v['voucher_url'] ?? null),
                'pay_time' => V6FinanceSupport::ts($v['pay_time']),
                'operator_name' => V6FinanceSupport::strOrNull($v['operator_name'] ?? null),
                'amount_cents' => (int)$v['amount_cents'],
                'amount' => V6FinanceSupport::centsToYuan((int)$v['amount_cents']),
            ] : null,
            'note' => '账号信息只显示后四位；完整账号不通过任何接口回显',
        ]);
    }

    // ==================================================================
    // 内部
    // ==================================================================

    private function voucherMap(array $ids): array
    {
        $ids = array_values(array_filter(array_map('intval', $ids), static fn($v) => $v > 0));
        if (!$ids) {
            return [];
        }
        try {
            $rows = Db::name(self::T_VOUCHER)
                ->where('target_type', self::V_TARGET_WITHDRAW)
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
                'pay_time' => V6FinanceSupport::ts($r['pay_time']),
                'operator_name' => V6FinanceSupport::strOrNull($r['operator_name'] ?? null),
                'amount_cents' => (int)$r['amount_cents'],
                'amount' => V6FinanceSupport::centsToYuan((int)$r['amount_cents']),
            ];
        }
        return $map;
    }

    private function maskAccountJson(string $json, int $type): ?string
    {
        $s = trim($json);
        if ($s === '') {
            return null;
        }
        $acc = json_decode($s, true);
        if (!is_array($acc)) {
            return V6FinanceSupport::maskAccount($s);
        }
        $v = '';
        if ($type === 1) {
            $v = (string)($acc['bank_code'] ?? '');
        } elseif ($type === 2) {
            $v = (string)($acc['wechat'] ?? '');
        } elseif ($type === 3) {
            $v = (string)($acc['alipay'] ?? '');
        }
        return $v === '' ? null : V6FinanceSupport::maskAccount($v);
    }

    private function appendMark(string $old, string $add): string
    {
        $add = trim($add);
        if ($add === '') {
            return V6WriteSupport::cut($old, 255);
        }
        $old = trim($old);
        $next = $old === '' ? $add : $old . ' ｜ ' . $add;
        return V6WriteSupport::cut($next, 255);
    }

    private function operatorName(array $ctx): string
    {
        $admin = (array)($ctx['admin'] ?? []);
        $name = trim((string)($admin['real_name'] ?? ''));
        if ($name === '') {
            $name = trim((string)($admin['account'] ?? ''));
        }
        if (preg_match('/^\d{11}$/', $name)) {
            return substr($name, 0, 3) . '****' . substr($name, -4);
        }
        return V6WriteSupport::cut($name, 32);
    }

    private function hoursSince(string $at): float
    {
        $ts = strtotime($at);
        if ($ts === false) {
            return 0.0;
        }
        return max(0.0, (time() - $ts) / 3600);
    }

    /** 审计：必须成功（失败抛 500 → 事务回滚）；只记金额/凭证号，不记完整账号 */
    private function auditMust(string $opCode, int $merId, array $ctx, array $payload): void
    {
        $admin = (array)($ctx['admin'] ?? []);
        $meta = V6WriteSupport::requestMeta();
        $opt = [
            'operator' => [
                'type' => 'platform_admin',
                'id' => (int)($ctx['operator_id'] ?? 0),
                'account' => V6WriteSupport::cut((string)($admin['account'] ?? ''), 32),
                'name' => $this->operatorName($ctx),
                'role' => '平台',
                'merchant_id' => 0,
            ],
            'source' => 'platform',
            'ip' => (string)($meta['ip'] ?? ''),
            'ua' => (string)($meta['ua'] ?? ''),
            'request_id' => (string)($meta['request_id'] ?? ''),
            'result' => 1,
        ];
        $data = array_merge([
            'merchant_id' => $merId,
            'module' => 'withdraw',
            'action' => 'pay',
            'before' => [],
        ], $payload);
        $ok = V6WriteSupport::audit($opCode, $data, $opt, ['domain' => 'finance', 'module' => 'withdraw', 'action' => 'pay'], true);
        if (!$ok) {
            throw new V6WriteException(500, 'AUDIT_WRITE_FAILED', '操作审计写入失败，已回滚本次操作，请稍后重试');
        }
    }

    private function ok(array $data, array $degraded = [], array $detail = []): array
    {
        return ['ok' => true, 'data' => $data, 'degraded' => array_values(array_unique($degraded)), 'degraded_detail' => $detail];
    }

    private function paramError(string $field, string $msg, array $extra = []): array
    {
        return ['ok' => false, 'http' => 400, 'code' => 'PARAM_INVALID', 'msg' => $msg, 'field' => $field, 'data' => $extra];
    }
}
