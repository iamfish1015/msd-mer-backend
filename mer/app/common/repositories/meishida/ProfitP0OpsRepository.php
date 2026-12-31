<?php
// +----------------------------------------------------------------------
// | 每食达 分润 P0 · T3：写侧运维仓储（扎账锁 / 调整项 / 争议单 / 商户确认变更）
// +----------------------------------------------------------------------
// | 边界（务必对照 stage-t2/06 部署单 §6）：
// |   ① **不写 profit_bill / profit_bill_item**（T2 唯一写入方）；账单重算只走
// |      T2 ProfitBillDraftRepository::generate()，本类最多只做「请求触发 + 结果透出」；
// |   ② 扎账锁不直接改账单 status=6（关账联动由 T5 按 04 §6 接），本类只落 profit_lock；
// |   ③ 争议裁定不重算账单 version_hash，只生成 profit_adjust + 置争议状态（账单重算由 T2/T5 触发）；
// |   ④ 每笔写操作落 eb_msd_operation_log（best-effort，写日志失败不影响业务）。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use app\common\services\v6\finance\ProfitP0Caliber;
use think\facade\Db;

class ProfitP0OpsRepository
{
    public const T_LOCK = 'meishida_profit_lock';
    public const T_DISPUTE = 'meishida_profit_dispute';
    public const T_ADJUST = 'meishida_profit_adjust';
    public const T_BILL = 'meishida_profit_bill';
    public const T_ITEM = 'meishida_profit_bill_item';
    public const T_CHANGE = 'meishida_profit_change';
    public const T_LOG = 'msd_operation_log';

    public const ADJUST_TYPES = ['blue', 'red', 'carry_in', 'carry_out', 'manual'];
    public const DISPUTE_TYPES = ['amount', 'rate', 'cost', 'missing', 'other'];
    public const DECISIONS = ['upheld', 'rejected', 'partial'];

    // ==================================================================
    // 闸门（04 §9 三条闸门的 T3 只读判据；写动作统一先过）
    // ==================================================================

    /** 账期锁（status 1 已锁 / 4 已封账 均拒绝写入） */
    public function periodLock(string $period): ?array
    {
        $row = Db::name(self::T_LOCK)->where('period', $period)
            ->where('scope_type', 'all')->where('scope_id', 0)->find();
        return $row ?: null;
    }

    public function assertPeriodWritable(string $period, string $action = 'write'): void
    {
        $lock = $this->periodLock($period);
        if ($lock && in_array((int)$lock['status'], [1, 4], true)) {
            throw ProfitP0Caliber::err('PERIOD_LOCKED', '该账期已扎账锁定，禁止写入（' . $action . '）', 409, 'period', [
                'period' => $period, 'lock_id' => (int)$lock['lock_id'], 'lock_status' => (int)$lock['status'],
            ]);
        }
    }

    // ==================================================================
    // 扎账锁
    // ==================================================================

    /**
     * 扎账（幂等：同一 period 重复调用返回首次结果，status 已 1/4 → STATE_CONFLICT）
     * @return array{lock:array,replayed:bool}
     */
    public function applyLock(string $period, int $adminId, string $remark = '', bool $allowed = false): array
    {
        if (!$allowed) {
            throw ProfitP0Caliber::err('PERM_DENIED', '扎账需权限「提现/打款审核」（profit.settle.audit）', 403, '', ['missing' => 'profit.settle.audit']);
        }
        $period = ProfitP0Caliber::assertPeriod($period);
        $existing = $this->periodLock($period);
        if ($existing) {
            $st = (int)$existing['status'];
            if ($st === 1) {
                return ['lock' => $this->lockOut($existing), 'replayed' => true];
            }
            if ($st === 4) {
                throw ProfitP0Caliber::err('STATE_CONFLICT', '该账期已年度封账，不可重复扎账', 409, 'period', [
                    'period' => $period, 'current_status' => $st, 'action' => 'lock_apply',
                ]);
            }
        }
        // 聚合（只读）
        $agg = $this->periodAggregateOf($period);
        if ($agg['bill_count'] <= 0) {
            throw ProfitP0Caliber::err('PARAM_INVALID', '账期未预生成账单，禁止扎账（先执行 profit/bill/generate）', 400, 'period', [
                'period' => $period, 'hint' => 'bills_not_generated',
            ]);
        }
        $hashes = $agg['hashes'];
        sort($hashes, SORT_STRING);
        $root = hash('sha256', implode('|', array_merge([$period], $hashes)));
        $lockAt = ProfitP0Caliber::lockAtOf($period);
        $now = date('Y-m-d H:i:s');
        $row = [
            'period' => $period,
            'scope_type' => 'all',
            'scope_id' => 0,
            'status' => 1,
            'lock_at' => $lockAt,
            'locked_at' => $now,
            'locked_by' => $adminId,
            'freeze_change_at' => date('Y-m-d H:i:s', strtotime($lockAt . ' -3 day')),
            'notice_at' => date('Y-m-d H:i:s', strtotime($lockAt . ' -7 day')),
            'preview_at' => date('Y-m-d H:i:s', strtotime($lockAt . ' -5 day')),
            'detail_count' => (int)$agg['detail_count'],
            'bill_count' => (int)$agg['bill_count'],
            'amount_total' => number_format($agg['amount_total_cents'] / 100, 2, '.', ''),
            'bill_hash_root' => $root,
            'is_annual_final' => 0,
            'remark' => mb_substr($remark, 0, 200),
            'update_time' => $now,
        ];
        if ($existing) {
            Db::name(self::T_LOCK)->where('lock_id', (int)$existing['lock_id'])->update($row);
            $lockId = (int)$existing['lock_id'];
            $replayed = false;
        } else {
            $row['create_time'] = $now;
            $lockId = (int)Db::name(self::T_LOCK)->insertGetId($row);
            $replayed = false;
        }
        $this->audit('profit.lock.apply', 'lock', $lockId, $adminId, 'platform', 0,
            '扎账 ' . $period, ['period' => $period, 'bill_count' => $row['bill_count'],
                'bill_hash_root' => $root, 'amount_total' => $row['amount_total']]);
        $lock = $this->periodLock($period);
        return ['lock' => $this->lockOut($lock), 'replayed' => $replayed];
    }

    /** 解锁（双人复核：checker != operator；年度封账永不可解） */
    public function unlock(int $lockId, int $operatorId, int $checkerId, string $reason, string $ip = ''): array
    {
        $row = Db::name(self::T_LOCK)->where('lock_id', $lockId)->find();
        if (!$row) {
            throw ProfitP0Caliber::err('NOT_FOUND', '扎账锁不存在', 404, 'lock_id', ['resource' => 'lock', 'id' => $lockId]);
        }
        if ((int)$row['is_annual_final'] === 1) {
            throw ProfitP0Caliber::err('STATE_CONFLICT', '年度封账永久不可解锁', 409, 'lock_id', [
                'lock_id' => $lockId, 'is_annual_final' => 1, 'action' => 'unlock',
            ]);
        }
        $st = (int)$row['status'];
        if (!in_array($st, [1, 2], true)) {
            throw ProfitP0Caliber::err('STATE_CONFLICT', '当前状态不允许解锁', 409, 'lock_id', [
                'lock_id' => $lockId, 'current_status' => $st, 'expect' => [1, 2], 'action' => 'unlock',
            ]);
        }
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) < 4) {
            throw ProfitP0Caliber::err('PARAM_INVALID', '解锁必须填写原因（≥4 字）', 400, 'reason');
        }
        if ($checkerId <= 0) {
            throw ProfitP0Caliber::err('PARAM_INVALID', '解锁必须提供复核人（双人复核）', 400, 'checker_admin_id');
        }
        if ($checkerId === $operatorId) {
            throw ProfitP0Caliber::err('PARAM_INVALID', '复核人不得与操作人相同（双人复核）', 400, 'checker_admin_id', [
                'operator_id' => $operatorId, 'checker_admin_id' => $checkerId,
            ]);
        }
        $now = date('Y-m-d H:i:s');
        $refreeze = date('Y-m-d H:i:s', strtotime($now . ' +24 hour'));
        Db::name(self::T_LOCK)->where('lock_id', $lockId)->update([
            'status' => 3,
            'unlocked_at' => $now,
            'unlocked_by' => $operatorId,
            'unlock_checker' => $checkerId,
            'unlock_reason' => mb_substr($reason, 0, 200),
            'refreeze_deadline' => $refreeze,
            'unlock_count' => (int)$row['unlock_count'] + 1,
            'update_time' => $now,
        ]);
        $this->audit('profit.lock.unlock', 'lock', $lockId, $operatorId, 'platform', 0,
            '解锁 ' . (string)$row['period'] . '：' . $reason,
            ['period' => (string)$row['period'], 'checker_admin_id' => $checkerId, 'refreeze_deadline' => $refreeze], $ip);
        $fresh = Db::name(self::T_LOCK)->where('lock_id', $lockId)->find();
        return $this->lockOut($fresh);
    }

    // ==================================================================
    // 调整项
    // ==================================================================

    public function createAdjust(array $in, int $adminId, string $requestId = '', bool $allowed = false): array
    {
        if (!$allowed) {
            throw ProfitP0Caliber::err('PERM_DENIED', '新增调整项需权限「设/改分润比例与规则」（profit.rule.edit）', 403, '', ['missing' => 'profit.rule.edit']);
        }
        $period = ProfitP0Caliber::assertPeriod((string)($in['period'] ?? ''));
        if ($period === '') {
            throw ProfitP0Caliber::err('PARAM_INVALID', '缺少 period', 400, 'period');
        }
        $this->assertPeriodWritable($period, 'adjust_create');

        $subjectType = (string)($in['subject_type'] ?? '');
        if (!isset(ProfitP0Caliber::SUBJECT_TEXT[$subjectType])) {
            throw ProfitP0Caliber::err('PARAM_INVALID', 'subject_type 不合法', 400, 'subject_type');
        }
        $subjectId = trim((string)($in['subject_id'] ?? ''));
        if ($subjectId === '') {
            throw ProfitP0Caliber::err('PARAM_INVALID', '缺少 subject_id', 400, 'subject_id');
        }
        $merId = (int)($in['mer_id'] ?? 0);
        if ($subjectType === 'merchant' && $merId <= 0) $merId = (int)$subjectId;
        $adjustType = (string)($in['adjust_type'] ?? 'manual');
        if (!in_array($adjustType, self::ADJUST_TYPES, true)) {
            throw ProfitP0Caliber::err('PARAM_INVALID', 'adjust_type 不合法', 400, 'adjust_type');
        }
        $amountCents = (int)($in['amount_cents'] ?? 0);
        if ($amountCents === 0) {
            throw ProfitP0Caliber::err('PARAM_INVALID', '调整金额不能为 0', 400, 'amount_cents');
        }
        if (in_array($adjustType, ['red', 'carry_out'], true) && $amountCents > 0) {
            throw ProfitP0Caliber::err('PARAM_INVALID', '红字/转出调整金额必须为负', 400, 'amount_cents');
        }
        if (in_array($adjustType, ['blue', 'carry_in'], true) && $amountCents < 0) {
            throw ProfitP0Caliber::err('PARAM_INVALID', '蓝字/转入调整金额必须为正', 400, 'amount_cents');
        }
        $reason = trim((string)($in['reason'] ?? ''));
        if (mb_strlen($reason) < 4) {
            throw ProfitP0Caliber::err('PARAM_INVALID', '调整原因必填（≥4 字）', 400, 'reason');
        }
        // 幂等：request_id 复用
        if ($requestId !== '') {
            $hit = Db::name(self::T_ADJUST)->where('request_id', $requestId)->find();
            if ($hit) {
                return ['adjust' => $this->adjustOut($hit), 'replayed' => true];
            }
        }
        // uk_source 兜底：同源同类型唯一
        $sourceType = (string)($in['source_type'] ?? 'manual');
        $sourceRef = (int)($in['source_ref'] ?? 0);
        // 人工调账（无来源单据）：uk_source = (source_type,source_ref,adjust_type,mer_id,subject_type,subject_id)
        // 会把「source_ref=0 的同类同主体调账」判成重复 → 这里给人工调账分配一个单调递增的合成 ref
        // （9 亿段位，与业务单据 ID 区间区分）；P0 建议 T1/T5 在唯一键上对 manual 放开或改用 request_id。
        if ($sourceType === 'manual' && $sourceRef <= 0) {
            $maxRef = (int)Db::name(self::T_ADJUST)->where('source_type', 'manual')->max('source_ref');
            $sourceRef = max(900000000, $maxRef) + 1;
        }
        if ($sourceRef > 0) {
            $hit = Db::name(self::T_ADJUST)->where('source_type', $sourceType)
                ->where('source_ref', $sourceRef)->where('adjust_type', $adjustType)->find();
            if ($hit) {
                return ['adjust' => $this->adjustOut($hit), 'replayed' => true];
            }
        }
        $now = date('Y-m-d H:i:s');
        $row = [
            'adjust_no' => $this->genNo('PA'),
            'period' => $period,
            'target_period' => ProfitP0Caliber::assertPeriod((string)($in['target_period'] ?? '')),
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'mer_id' => $merId,
            'order_id' => (int)($in['order_id'] ?? 0),
            'adjust_type' => $adjustType,
            'amount' => number_format($amountCents / 100, 2, '.', ''),
            'reason' => mb_substr($reason, 0, 200),
            'source_type' => $sourceType,
            'source_ref' => $sourceRef,
            'rate_version' => (int)($in['rate_version'] ?? 0),
            'status' => 1,
            'audit_by' => $adminId,
            'audit_at' => $now,
            'audit_remark' => 'T3 接口直建（超管）',
            'operator_id' => $adminId,
            'request_id' => mb_substr($requestId, 0, 64),
            'create_time' => $now,
            'update_time' => $now,
        ];
        $id = (int)Db::name(self::T_ADJUST)->insertGetId($row);
        $this->audit('profit.adjust.create', 'adjust', $id, $adminId, 'platform', $merId,
            '新增调整项 ' . $row['adjust_no'] . ' ' . $adjustType . ' ' . $row['amount'],
            ['period' => $period, 'subject_type' => $subjectType, 'subject_id' => $subjectId, 'amount_cents' => $amountCents]);
        $fresh = Db::name(self::T_ADJUST)->where('adjust_id', $id)->find();
        return ['adjust' => $this->adjustOut($fresh), 'replayed' => false];
    }

    // ==================================================================
    // 争议单
    // ==================================================================

    /** 商户/职人提交争议（03 §2.5；7 天争议期 04 §5） */
    public function createDispute(array $in, array $subject): array
    {
        $billId = (int)($in['bill_id'] ?? 0);
        if ($billId <= 0) {
            throw ProfitP0Caliber::err('PARAM_INVALID', '缺少 bill_id', 400, 'bill_id');
        }
        $bill = Db::name(self::T_BILL)->where('bill_id', $billId)->find();
        if (!$bill) {
            throw ProfitP0Caliber::err('NOT_FOUND', '账单不存在', 404, 'bill_id', ['resource' => 'bill', 'id' => $billId]);
        }
        $subjectType = (string)($subject['subject_type'] ?? 'merchant');
        $subjectId = (string)($subject['subject_id'] ?? '');
        // 越权：非本人主体一律 404（不泄露存在性）
        $owned = ((string)$bill['subject_type'] === $subjectType && (string)$bill['subject_id'] === $subjectId)
            || ((string)$bill['subject_type'] === 'merchant' && $subjectType === 'merchant' && (int)$bill['mer_id'] === (int)$subjectId);
        if (!$owned) {
            throw ProfitP0Caliber::err('NOT_FOUND', '账单不存在', 404, 'bill_id', ['resource' => 'bill', 'id' => $billId]);
        }
        $now = date('Y-m-d H:i:s');
        $deadline = $bill['dispute_deadline'] ?? null;
        if ($deadline !== null && $deadline !== '' && $now > (string)$deadline) {
            throw ProfitP0Caliber::err('DISPUTE_EXPIRED', '已超过争议期（出账 + 7 天）', 409, 'bill_id', [
                'deadline_at' => $deadline,
            ]);
        }
        if ((int)$bill['status'] === 9) {
            throw ProfitP0Caliber::err('STATE_CONFLICT', '账单已作废，不能提争议', 409, 'bill_id', [
                'current_status' => 9, 'action' => 'dispute_create',
            ]);
        }
        $disputeType = (string)($in['dispute_type'] ?? 'other');
        if (!in_array($disputeType, self::DISPUTE_TYPES, true)) {
            throw ProfitP0Caliber::err('PARAM_INVALID', 'dispute_type 不合法', 400, 'dispute_type');
        }
        $orderRef = (int)($in['order_ref'] ?? 0);
        $dup = Db::name(self::T_DISPUTE)->where('bill_id', $billId)->where('order_ref', $orderRef)
            ->whereIn('status', [0, 1])->find();
        if ($dup) {
            throw ProfitP0Caliber::err('STATE_CONFLICT', '同账单同订单已有未结争议', 409, 'bill_id', [
                'dispute_id' => (int)$dup['dispute_id'], 'dispute_no' => (string)$dup['dispute_no'],
            ]);
        }
        $content = trim((string)($in['content'] ?? ''));
        if ($content === '' || mb_strlen($content) > 500) {
            throw ProfitP0Caliber::err('PARAM_INVALID', '争议说明必填且 ≤500 字', 400, 'content');
        }
        $amountCents = (int)($in['amount_disputed_cents'] ?? 0);
        if ($amountCents <= 0) {
            throw ProfitP0Caliber::err('PARAM_INVALID', '争议金额必须大于 0', 400, 'amount_disputed_cents');
        }
        $row = [
            'dispute_no' => $this->genNo('PD'),
            'bill_id' => $billId,
            'period' => (string)$bill['period'],
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'mer_id' => (int)$bill['mer_id'],
            'order_ref' => $orderRef,
            'dispute_type' => $disputeType,
            'amount_disputed' => number_format($amountCents / 100, 2, '.', ''),
            'content' => mb_substr($content, 0, 500),
            'evidence_json' => json_encode(array_values((array)($in['evidence_urls'] ?? [])), JSON_UNESCAPED_UNICODE),
            'status' => 0,
            'deadline_at' => $deadline,
            'create_by' => $subjectType . ':' . $subjectId,
            'create_time' => $now,
            'update_time' => $now,
        ];
        $id = (int)Db::name(self::T_DISPUTE)->insertGetId($row);
        $this->audit('profit.dispute.create', 'dispute', $id, 0, $subjectType, (int)$bill['mer_id'],
            '提交争议 ' . $row['dispute_no'],
            ['bill_id' => $billId, 'period' => (string)$bill['period'], 'amount_cents' => $amountCents]);
        $fresh = Db::name(self::T_DISPUTE)->where('dispute_id', $id)->find();
        return $this->disputeOut($fresh);
    }

    /** 争议裁定（生成调整项；不重算账单，见类头 ③） */
    public function decideDispute(array $in, int $adminId, bool $allowed = false): array
    {
        if (!$allowed) {
            throw ProfitP0Caliber::err('PERM_DENIED', '争议裁定需权限「提现/打款审核」（profit.settle.audit）', 403, '', ['missing' => 'profit.settle.audit']);
        }
        $disputeId = (int)($in['dispute_id'] ?? 0);
        if ($disputeId <= 0) {
            throw ProfitP0Caliber::err('PARAM_INVALID', '缺少 dispute_id', 400, 'dispute_id');
        }
        $row = Db::name(self::T_DISPUTE)->where('dispute_id', $disputeId)->find();
        if (!$row) {
            throw ProfitP0Caliber::err('NOT_FOUND', '争议单不存在', 404, 'dispute_id', ['resource' => 'dispute', 'id' => $disputeId]);
        }
        $st = (int)$row['status'];
        if (!in_array($st, [0, 1], true)) {
            throw ProfitP0Caliber::err('STATE_CONFLICT', '该争议单已结案，不能重复裁定', 409, 'dispute_id', [
                'dispute_id' => $disputeId, 'current_status' => $st, 'expect' => [0, 1], 'action' => 'dispute_decide',
            ]);
        }
        $decision = (string)($in['decision'] ?? '');
        if (!in_array($decision, self::DECISIONS, true)) {
            throw ProfitP0Caliber::err('PARAM_INVALID', 'decision 必须是 upheld/rejected/partial', 400, 'decision');
        }
        $remark = trim((string)($in['decision_remark'] ?? ''));
        if ($remark === '') {
            throw ProfitP0Caliber::err('PARAM_INVALID', '裁定说明必填', 400, 'decision_remark');
        }
        $disputedCents = ProfitP0Caliber::cents($row['amount_disputed']);
        $amountCents = (int)($in['decision_amount_cents'] ?? 0);
        if ($decision === 'rejected') {
            $amountCents = 0;
        } else {
            if ($amountCents <= 0) {
                throw ProfitP0Caliber::err('PARAM_INVALID', '支持/部分支持必须填裁定金额', 400, 'decision_amount_cents');
            }
            if ($amountCents > $disputedCents) {
                throw ProfitP0Caliber::err('PARAM_INVALID', '裁定金额不得超过争议金额', 400, 'decision_amount_cents', [
                    'disputed_cents' => $disputedCents, 'decision_cents' => $amountCents,
                ]);
            }
        }
        $period = (string)$row['period'];
        $this->assertPeriodWritable($period, 'dispute_decide');

        $now = date('Y-m-d H:i:s');
        $adjustId = 0;
        if ($decision !== 'rejected' && $amountCents > 0) {
            $adjustCents = $amountCents > 0 ? $amountCents : 0;
            $adjustType = 'blue';
            if ((string)$row['subject_type'] === 'merchant') {
                // 商户争议「少给」→ 补差给商户（蓝字）；平台/职人同向处理
                $adjustType = 'blue';
            }
            $adjustRow = [
                'adjust_no' => $this->genNo('PA'),
                'period' => $period,
                'target_period' => ProfitP0Caliber::assertPeriod((string)($in['adjust_period'] ?? '')),
                'subject_type' => (string)$row['subject_type'],
                'subject_id' => (string)$row['subject_id'],
                'mer_id' => (int)$row['mer_id'],
                'order_id' => (int)$row['order_ref'],
                'adjust_type' => $adjustType,
                'amount' => number_format($adjustCents / 100, 2, '.', ''),
                'reason' => '争议裁定 ' . (string)$row['dispute_no'] . '：' . mb_substr($remark, 0, 120),
                'source_type' => 'manual',
                'source_ref' => $disputeId,
                'rate_version' => 0,
                'status' => 1,
                'audit_by' => $adminId,
                'audit_at' => $now,
                'audit_remark' => '争议裁定自动生成',
                'operator_id' => $adminId,
                'create_time' => $now,
                'update_time' => $now,
            ];
            $hit = Db::name(self::T_ADJUST)->where('source_type', 'manual')
                ->where('source_ref', $disputeId)->find();
            if ($hit) {
                $adjustId = (int)$hit['adjust_id'];
            } else {
                $adjustId = (int)Db::name(self::T_ADJUST)->insertGetId($adjustRow);
            }
        }
        $newStatus = ($decision === 'rejected') ? 3 : 2;
        Db::name(self::T_DISPUTE)->where('dispute_id', $disputeId)->update([
            'status' => $newStatus,
            'decision' => $decision,
            'decision_amount' => number_format($amountCents / 100, 2, '.', ''),
            'decision_remark' => mb_substr($remark, 0, 500),
            'decided_by' => $adminId,
            'decided_at' => $now,
            'adjust_id' => $adjustId,
            'update_time' => $now,
        ]);
        $this->audit('profit.dispute.decide', 'dispute', $disputeId, $adminId, 'platform', (int)$row['mer_id'],
            '争议裁定 ' . $decision, ['decision' => $decision, 'decision_cents' => $amountCents,
                'adjust_id' => $adjustId, 'period' => $period]);
        $fresh = Db::name(self::T_DISPUTE)->where('dispute_id', $disputeId)->find();
        return ['dispute' => $this->disputeOut($fresh), 'adjust_id' => $adjustId];
    }

    // ==================================================================
    // 商户确认平台变更（03 §2.2）
    // ==================================================================

    public function confirmChange(int $changeId, int $merId, string $action, string $reason, int $operatorId): array
    {
        $row = Db::name(self::T_CHANGE)->where('change_id', $changeId)->find();
        if (!$row) {
            throw ProfitP0Caliber::err('NOT_FOUND', '变更单不存在', 404, 'change_id', ['resource' => 'change', 'id' => $changeId]);
        }
        if ((int)$row['mer_id'] !== $merId) {
            // 跨商户：403 TENANT_MISMATCH（与 V6MerchantAuthMiddleware 口径一致）
            throw ProfitP0Caliber::err('TENANT_MISMATCH', '跨品牌访问被拒绝', 403, 'change_id', ['missing' => 'mer.scope']);
        }
        if ((int)$row['status'] !== 1) {
            throw ProfitP0Caliber::err('STATE_CONFLICT', '变更单不在待确认状态', 409, 'change_id', [
                'change_id' => $changeId, 'current_status' => (int)$row['status'], 'expect' => [1], 'action' => 'change_confirm',
            ]);
        }
        if (!in_array($action, ['agree', 'reject', 'revise'], true)) {
            throw ProfitP0Caliber::err('PARAM_INVALID', 'action 必须是 agree/reject/revise', 400, 'action');
        }
        $mark = '[商户' . ['agree' => '同意', 'reject' => '拒绝', 'revise' => '要求修改'][$action] . '@' . date('Y-m-d H:i:s') . ']';
        $remark = trim((string)($row['review_remark'] ?? '') . ' ' . $mark . ($reason !== '' ? ' ' . mb_substr($reason, 0, 120) : ''));
        $upd = ['review_remark' => mb_substr($remark, 0, 255), 'updated_at' => date('Y-m-d H:i:s')];
        if ($action !== 'agree') {
            // 5 态机里 3 = 已驳回；契约 §2.2 称「3 待修改」，语义映射见 02-权限与租户 §5
            $upd['status'] = 3;
            $upd['review_time'] = date('Y-m-d H:i:s');
            $upd['reviewer_id'] = 0;
            $upd['reviewer_name'] = 'merchant:' . $operatorId;
        }
        Db::name(self::T_CHANGE)->where('change_id', $changeId)->update($upd);
        $this->audit('profit.change.confirm', 'change', $changeId, 0, 'merchant', $merId,
            '商户确认变更 ' . $action, ['action' => $action, 'reason' => mb_substr($reason, 0, 120)]);
        $fresh = Db::name(self::T_CHANGE)->where('change_id', $changeId)->find();
        return [
            'change_id' => $changeId,
            'merchant_action' => $action,
            'status' => (int)$fresh['status'],
            'status_text' => [0 => '草稿', 1 => '待审', 2 => '已通过', 3 => '已驳回（待修改）', 4 => '已撤销'][(int)$fresh['status']] ?? '',
            'effective_note' => ($action === 'agree')
                ? '商户同意后仍需平台审批（除非平台发起且已预审批）'
                : '已退回平台，等待修改后重新提交',
        ];
    }

    // ==================================================================
    // 审计（eb_msd_operation_log，best-effort）
    // ==================================================================

    public function audit(
        string $opCode,
        string $targetType,
        int $targetId,
        int $operatorId,
        string $operatorType,
        int $merId,
        string $remark,
        array $after = [],
        string $ip = ''
    ): void {
        try {
            Db::name(self::T_LOG)->insert([
                'admin_id' => $operatorId,
                'module' => 'profit',
                'action' => $opCode,
                'target_id' => $targetId,
                'remark' => mb_substr($remark, 0, 255),
                'after_json' => json_encode($after, JSON_UNESCAPED_UNICODE),
                'ip' => mb_substr($ip, 0, 64),
                'create_time' => date('Y-m-d H:i:s'),
                'op_code' => $opCode,
                'domain' => 'finance',
                'source' => ($operatorType === 'merchant') ? 'merchant' : 'platform',
                'operator_type' => $operatorType,
                'merchant_id' => $merId,
                'target_type' => $targetType,
                'target_sn' => (string)$targetId,
                'result' => 1,
                'request_id' => '',
            ]);
        } catch (\Throwable $e) {
            // 审计失败不影响主流程（与 T2 一致）
        }
    }

    // ==================================================================
    // 内部
    // ==================================================================

    private function periodAggregateOf(string $period): array
    {
        $row = Db::name(self::T_BILL)->where('period', $period)
            ->field('COUNT(*) AS bill_count, COALESCE(SUM(payable_amount),0) AS amount_total')->find();
        $hashes = Db::name(self::T_BILL)->where('period', $period)->order('bill_no', 'asc')->column('version_hash');
        $detail = Db::name(self::T_ITEM)->where('bill_period', $period)->count();
        return [
            'bill_count' => (int)($row['bill_count'] ?? 0),
            'amount_total_cents' => ProfitP0Caliber::cents($row['amount_total'] ?? 0),
            'detail_count' => (int)$detail,
            'hashes' => array_values(array_filter(array_map('strval', (array)$hashes))),
        ];
    }

    private function genNo(string $prefix): string
    {
        return $prefix . date('Ymd') . str_pad((string)random_int(0, 9999), 4, '0', STR_PAD_LEFT);
    }

    public function lockOut(array $r): array
    {
        return (new ProfitP0QueryRepository())->lockView($r);
    }

    public function adjustOut(array $r): array
    {
        return (new ProfitP0QueryRepository())->adjustView($r);
    }

    public function disputeOut(array $r): array
    {
        return (new ProfitP0QueryRepository())->disputeView($r);
    }
}
