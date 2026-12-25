<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · E 域「分润变更单 + 审批」写服务（M1/M2 核心）
// +----------------------------------------------------------------------
// | 角色：R4 profit-full-be｜2026-12-18｜方案 B 完整版
// |
// | 状态机（真源 eb_meishida_profit_change）：
// |   0 草稿 --submit--> 1 待审 --approve(仅超管)--> 2 已通过(已生效)
// |                     1 --reject(必填原因)--> 3 已驳回
// |                     0/1 --cancel--> 4 已撤销
// |   · 只有 2 会写业务表（profit_plan / profit_line / profit_line_log）
// |   · 1 由 V6 路由权限码 profit.rule.edit（红线=仅 level=0 超管）把关；服务层再校验一次 is_super
// |   · 同一商户同一时刻只允许 1 张进行中单（应用层 409 + DB uk_pending 兜底）
// |
// | 校验（fail-closed，比例一律「百分数两位小数」整数化比较，不做浮点相等）：
// |   平台比例 0–20；职人比例 0–60；商户毛利 = 100-平台-职人 ≥ 20；平台+职人 ≤ 80
// |
// | 铁律：金额/比例不落浮点；缺数据 null + degraded；写操作事务 + 审计（eb_msd_operation_log）
// |       + 合作线留痕（eb_meishida_profit_line_log）；不打印、不落任何凭据；
// |       mer_id 由调用方从 token/入参裁决（商户端只认 token 的 mer_id）。
// +----------------------------------------------------------------------

namespace app\common\services\v6\finance;

use app\common\services\v6write\V6WriteException;
use app\common\services\v6write\V6WriteSupport;
use think\facade\Db;
use think\facade\Log;

class V6ProfitChangeService
{
    /** 表名（Db::name 自动补 eb_ 前缀） */
    public const T_CHANGE = 'meishida_profit_change';
    public const T_PLAN = 'meishida_profit_plan';
    public const T_LINE = 'meishida_profit_line';
    public const T_LINE_LOG = 'meishida_profit_line_log';
    public const T_ORDER_PROFIT = 'meishida_order_profit';
    public const T_MERCHANT = 'merchant';
    public const T_SYSTEM_ADMIN = 'system_admin';

    // ---- 变更类型 ----
    public const TYPE_RATE = 'rate';
    public const TYPE_LINE_CREATE = 'line_create';
    public const TYPE_LINE_UPDATE = 'line_update';
    public const TYPE_LINE_DELETE = 'line_delete';

    public const TYPE_TEXT = [
        self::TYPE_RATE => '自然单平台比例',
        self::TYPE_LINE_CREATE => '新增合作线',
        self::TYPE_LINE_UPDATE => '修改合作线比例',
        self::TYPE_LINE_DELETE => '删除合作线',
    ];

    /** 商户端允许提交的类型（自然单平台比例只由平台侧发起） */
    public const MERCHANT_TYPES = [self::TYPE_LINE_CREATE, self::TYPE_LINE_UPDATE, self::TYPE_LINE_DELETE];

    // ---- 状态机 ----
    public const ST_DRAFT = 0;
    public const ST_PENDING = 1;
    public const ST_APPROVED = 2;
    public const ST_REJECTED = 3;
    public const ST_CANCELLED = 4;

    public const STATUS_TEXT = [
        self::ST_DRAFT => '草稿',
        self::ST_PENDING => '待审核',
        self::ST_APPROVED => '已通过',
        self::ST_REJECTED => '已驳回',
        self::ST_CANCELLED => '已撤销',
    ];

    /** 比例红线（百分数） */
    public const RATE_PLATFORM_MAX = 20.0;
    public const RATE_DISTRIBUTOR_MAX = 60.0;
    public const RATE_MERCHANT_MIN = 20.0;
    public const RATE_TOTAL_MAX = 80.0;

    /** 运营可审批的最大调幅（百分点）：≤10 运营（持 profit.change.audit）可审；>10 需超管（2026-12-25 确认） */
    public const OPS_MAX_DELTA = 10.0;

    /** change/list 排序白名单 */
    public const CHANGE_SORT = ['at', 'change_id'];

    // ==================================================================
    // 一、变更单：创建（草稿）
    // ==================================================================

    /**
     * 创建草稿（平台/商户共用）。
     * 入参（平台）：mer_id, type, target_line_id, distributor_uid, distributor_name,
     *              base_platform_rate, platform_rate, distributor_rate, reason
     * 入参（商户）：同上去掉 mer_id（只认 token）
     * @param array $in  已白名单化的参数
     * @param array $ctx 操作人上下文（scope/platform|merchant, operator_*, mer_id, is_super...）
     * @return array
     */
    public function create(array $in, array $ctx): array
    {
        $scope = (string)($ctx['scope'] ?? 'platform');
        $merId = $this->resolveMerId($in, $ctx);
        $type = strtolower(trim((string)($in['type'] ?? '')));
        if (!isset(self::TYPE_TEXT[$type])) {
            throw new V6WriteException(400, 'PARAM_INVALID', 'type 仅支持 rate / line_create / line_update / line_delete', ['field' => 'type']);
        }
        if ($scope === 'merchant' && !in_array($type, self::MERCHANT_TYPES, true)) {
            throw new V6WriteException(403, 'TYPE_NOT_ALLOWED', '品牌端只能提交合作线变更（增/改/删），自然单平台比例由平台侧发起', ['field' => 'type']);
        }
        $this->assertMerchantExists($merId);

        $reason = V6WriteSupport::cut(trim((string)($in['reason'] ?? '')), 255);
        if ($reason === '') {
            throw new V6WriteException(400, 'REASON_REQUIRED', '请填写变更原因', ['field' => 'reason']);
        }

        // 目标线 / 职人 / 比例 统一在这里算（before/after 都由服务端生成，前端只给目标值）
        $built = $this->buildTarget($merId, $type, $in);
        $after = $built['after'];
        $before = $built['before'];
        $lineId = (int)$built['target_line_id'];
        $distUid = (int)($after['distributor_uid'] ?? 0);
        $distName = V6WriteSupport::cut((string)($after['distributor_name'] ?? ''), 64);

        $op = $this->operatorOf($ctx);
        $now = V6FinanceSupport::now();

        // 同一商户进行中单（0/1）互斥：同申请人草稿复用，否则 409
        $exist = $this->findActiveChange($merId);
        if ($exist) {
            $opTypeNorm = ((string)$op['type'] === 'merchant_admin') ? 'merchant' : 'admin';
            $existType = (string)($exist['applicant_type'] ?? '');
            $existTypeNorm = in_array($existType, ['merchant', 'merchant_admin'], true) ? 'merchant' : 'admin';
            $sameApplicant = ($existTypeNorm === $opTypeNorm) && ((int)$exist['applicant_id'] === (int)$op['id']);
            if ((int)$exist['status'] === self::ST_PENDING) {
                throw new V6WriteException(409, 'CHANGE_PENDING_EXISTS', '该品牌已有待审核变更单，请先处理或撤销后再提交', [
                    'change_id' => (int)$exist['change_id'],
                    'change_no' => (string)$exist['change_no'],
                ]);
            }
            if (!$sameApplicant) {
                throw new V6WriteException(409, 'CHANGE_DRAFT_EXISTS', '该品牌已有他人草稿，请先由本人提交或由超管撤销', [
                    'change_id' => (int)$exist['change_id'],
                    'change_no' => (string)$exist['change_no'],
                ]);
            }
            // 同申请人草稿：就地更新（幂等语义），返回 reused
            $updated = Db::name(self::T_CHANGE)->where('change_id', (int)$exist['change_id'])
                ->where('status', self::ST_DRAFT)->where('version', (int)$exist['version'])
                ->update([
                    'type' => $type,
                    'target_line_id' => $lineId,
                    'target_distributor_uid' => $distUid,
                    'target_distributor_name' => $distName,
                    'before_json' => $this->json($before),
                    'after_json' => $this->json($after),
                    'diff_json' => $this->json($built['diff']),
                    'reason' => $reason,
                    'updated_at' => $now,
                    'version' => (int)$exist['version'] + 1,
                ]);
            if ($updated !== 1) {
                throw new V6WriteException(409, 'CHANGE_STATE_CONFLICT', '草稿已被其他请求修改，请刷新后重试', ['change_id' => (int)$exist['change_id']]);
            }
            $row = $this->loadChange((int)$exist['change_id']);
            $this->audit('profit.change.create', 'change.update', $row, $ctx, ['reused' => true]);
            return ['change' => $this->changeView($row), 'reused' => true];
        }

        $changeNo = $this->genChangeNo();
        $row = [
            'change_no' => $changeNo,
            'mer_id' => $merId,
            'type' => $type,
            'target_line_id' => $lineId,
            'target_distributor_uid' => $distUid,
            'target_distributor_name' => $distName,
            'before_json' => $this->json($before),
            'after_json' => $this->json($after),
            'diff_json' => $this->json($built['diff']),
            'reason' => $reason,
            'applicant_id' => (int)$op['id'],
            // 统一落库为 admin|merchant（操作人明细仍保留在 applicant_name/applicant_role）
            'applicant_type' => ((string)$op['type'] === 'merchant_admin') ? 'merchant' : 'admin',
            'applicant_name' => V6WriteSupport::cut((string)$op['name'], 64),
            'applicant_role' => V6WriteSupport::cut((string)$op['role'], 64),
            'source' => $scope === 'merchant' ? 'merchant' : 'platform',
            'status' => self::ST_DRAFT,
            'version' => 0,
            'request_id' => V6WriteSupport::cut((string)($in['request_id'] ?? ''), 64),
            'created_at' => $now,
            'updated_at' => $now,
        ];
        try {
            $id = (int)Db::name(self::T_CHANGE)->insertGetId($row);
        } catch (\Throwable $e) {
            // 唯一键（uk_pending/uk_change_no）冲突 → 409，不把 SQL 原文抛给前端
            Log::warning('[v6profit] change create conflict: ' . $e->getMessage());
            throw new V6WriteException(409, 'CHANGE_PENDING_EXISTS', '该品牌已有进行中的变更单，请刷新后查看', ['mer_id' => $merId]);
        }
        $row = $this->loadChange($id);
        $this->audit('profit.change.create', 'change.create', $row, $ctx, []);
        return ['change' => $this->changeView($row), 'reused' => false];
    }

    // ==================================================================
    // 二、提交（草稿 → 待审）
    // ==================================================================

    public function submit(int $changeId, array $ctx, bool $autoApprove = false): array
    {
        if ($changeId <= 0) {
            throw new V6WriteException(400, 'PARAM_INVALID', '缺少 change_id', ['field' => 'change_id']);
        }
        $row = $this->loadChange($changeId);
        $this->assertOwnerOrSuper($row, $ctx, 'submit');

        if ((int)$row['status'] !== self::ST_DRAFT) {
            throw new V6WriteException(409, 'CHANGE_STATE_CONFLICT', '仅草稿可提交（当前：' . $this->statusText((int)$row['status']) . '）', [
                'change_id' => $changeId, 'status' => (int)$row['status'],
            ]);
        }
        // 提交前 fail-closed 重校验（草稿期间目标数据可能已变：线被删/比例被改）
        $this->revalidate($row);

        $now = V6FinanceSupport::now();
        $affected = Db::name(self::T_CHANGE)->where('change_id', $changeId)
            ->where('status', self::ST_DRAFT)->where('version', (int)$row['version'])
            ->update(['status' => self::ST_PENDING, 'version' => (int)$row['version'] + 1, 'updated_at' => $now]);
        if ($affected !== 1) {
            throw new V6WriteException(409, 'CHANGE_STATE_CONFLICT', '变更单状态已变化，请刷新后重试', ['change_id' => $changeId]);
        }
        $row['status'] = self::ST_PENDING;
        $row['version'] = (int)$row['version'] + 1;
        $row['updated_at'] = $now;
        $this->audit('profit.change.submit', 'change.submit', $row, $ctx, []);

        $out = ['change' => $this->changeView($row)];
        if ($autoApprove) {
            $applied = $this->decide($changeId, 1, '超管直达（提交即通过）', $ctx);
            return array_merge($out, $applied);
        }
        return $out;
    }

    // ==================================================================
    // 三、审批（通过 → 生效；驳回必填原因）
    // ==================================================================

    public function decide(int $changeId, int $approve, string $remark, array $ctx): array
    {
        if ($changeId <= 0) {
            throw new V6WriteException(400, 'PARAM_INVALID', '缺少 change_id', ['field' => 'change_id']);
        }
        if (!in_array($approve, [0, 1], true)) {
            throw new V6WriteException(400, 'PARAM_INVALID', 'approve 只能为 1（通过）或 0（驳回）', ['field' => 'approve']);
        }
        $remark = V6WriteSupport::cut(trim($remark), 255);
        if ($approve === 0 && $remark === '') {
            throw new V6WriteException(400, 'REVIEW_REMARK_REQUIRED', '驳回必须填写驳回原因', ['field' => 'remark']);
        }

        $row = $this->loadChange($changeId);
        // 审批权限（2026-12-25）：超管全量；持 profit.change.audit 的运营仅可审「调幅 ≤10 个百分点」的变更；
        // 新增/删除合作线、调幅 >10 个百分点仍需超管（服务层兜底，fail-closed）。
        if (empty($ctx['is_super'])) {
            $thr = $this->approvalThreshold($row);
            if (empty($ctx['can_ops_audit'])) {
                throw new V6WriteException(403, 'PERM_DENIED', '仅超管或已授权的运营可审批分润变更单', ['missing' => 'profit.change.audit']);
            }
            if (!empty($thr['needs_super'])) {
                throw new V6WriteException(403, 'CHANGE_NEEDS_SUPER', '该变更需超管审批（调幅超过 10 个百分点，或为新增/删除合作线）', [
                    'missing' => 'change.needs_super',
                    'rate_delta' => $thr['delta'],
                ]);
            }
        }
        if ((int)$row['status'] === self::ST_APPROVED) {
            throw new V6WriteException(409, 'CHANGE_ALREADY_EFFECTIVE', '该变更单已通过并生效，不能重复审批', ['change_id' => $changeId]);
        }
        if ((int)$row['status'] !== self::ST_PENDING) {
            throw new V6WriteException(409, 'CHANGE_STATE_CONFLICT', '该变更单当前状态不可审批（' . $this->statusText((int)$row['status']) . '）', [
                'change_id' => $changeId, 'status' => (int)$row['status'],
            ]);
        }

        $now = V6FinanceSupport::now();
        $op = $this->operatorOf($ctx);

        return Db::transaction(function () use ($row, $changeId, $approve, $remark, $ctx, $now, $op) {
            // 行锁重取（防并发双审批）：锁后状态仍必须是 1
            $locked = Db::name(self::T_CHANGE)->where('change_id', $changeId)->lock(true)->find();
            if (!$locked || (int)$locked['status'] !== self::ST_PENDING) {
                throw new V6WriteException(409, 'CHANGE_STATE_CONFLICT', '变更单已被处理，请刷新后重试', ['change_id' => $changeId]);
            }

            if ($approve === 1) {
                // 失效校验（目标数据可能在待审期间被别人改了/删了）
                $this->revalidate($locked);
                $effect = $this->applyOnApprove($locked, $ctx, $now);
            } else {
                $effect = null;
            }

            $affected = Db::name(self::T_CHANGE)->where('change_id', $changeId)
                ->where('status', self::ST_PENDING)->where('version', (int)$locked['version'])
                ->update([
                    'status' => $approve === 1 ? self::ST_APPROVED : self::ST_REJECTED,
                    'reviewer_id' => (int)$op['id'],
                    'reviewer_name' => V6WriteSupport::cut((string)$op['name'], 64),
                    'review_remark' => $remark,
                    'review_time' => $now,
                    'effective_time' => $approve === 1 ? $now : null,
                    'version' => (int)$locked['version'] + 1,
                    'updated_at' => $now,
                ]);
            if ($affected !== 1) {
                throw new V6WriteException(409, 'CHANGE_STATE_CONFLICT', '审批冲突：变更单状态已被并发修改，请刷新后重试', ['change_id' => $changeId]);
            }

            $locked['status'] = $approve === 1 ? self::ST_APPROVED : self::ST_REJECTED;
            $locked['review_remark'] = $remark;
            $locked['review_time'] = $now;
            $locked['effective_time'] = $approve === 1 ? $now : null;
            $locked['reviewer_id'] = (int)$op['id'];

            $this->audit($approve === 1 ? 'profit.change.approve' : 'profit.change.reject', $approve === 1 ? 'change.approve' : 'change.reject', $locked, $ctx, [
                'approve' => $approve,
                'remark' => $remark,
                'effect' => $effect,
            ]);
            $this->logLine((int)$locked['mer_id'], $changeId, $approve === 1 ? 'change_approved' : 'change_rejected', $ctx, [
                'change_no' => (string)$locked['change_no'],
                'type' => (string)$locked['type'],
                'remark' => $remark,
                'effect' => $effect,
            ]);

            return [
                'change' => $this->changeView($locked),
                'applied' => $approve === 1,
                'effect' => $effect,
            ];
        });
    }

    // ==================================================================
    // 四、撤销
    // ==================================================================

    public function cancel(int $changeId, string $reason, array $ctx): array
    {
        if ($changeId <= 0) {
            throw new V6WriteException(400, 'PARAM_INVALID', '缺少 change_id', ['field' => 'change_id']);
        }
        $row = $this->loadChange($changeId);
        $this->assertOwnerOrSuper($row, $ctx, 'cancel');
        if (!in_array((int)$row['status'], [self::ST_DRAFT, self::ST_PENDING], true)) {
            throw new V6WriteException(409, 'CHANGE_STATE_CONFLICT', '仅草稿/待审可撤销（当前：' . $this->statusText((int)$row['status']) . '）', [
                'change_id' => $changeId, 'status' => (int)$row['status'],
            ]);
        }
        $reason = V6WriteSupport::cut(trim($reason), 255);
        if ($reason === '') {
            $reason = '申请人撤销';
        }
        $now = V6FinanceSupport::now();
        $affected = Db::name(self::T_CHANGE)->where('change_id', $changeId)
            ->whereIn('status', [self::ST_DRAFT, self::ST_PENDING])->where('version', (int)$row['version'])
            ->update([
                'status' => self::ST_CANCELLED,
                'reason' => V6WriteSupport::cut(((string)$row['reason'] !== '' ? (string)$row['reason'] : '') . ($row['reason'] !== '' ? ' ｜ 撤销：' : '撤销：') . $reason, 255),
                'review_remark' => $reason,
                'version' => (int)$row['version'] + 1,
                'updated_at' => $now,
            ]);
        if ($affected !== 1) {
            throw new V6WriteException(409, 'CHANGE_STATE_CONFLICT', '撤销冲突：状态已变化，请刷新后重试', ['change_id' => $changeId]);
        }
        $row['status'] = self::ST_CANCELLED;
        $row['review_remark'] = $reason;
        $this->audit('profit.change.cancel', 'change.cancel', $row, $ctx, ['reason' => $reason]);
        $this->logLine((int)$row['mer_id'], $changeId, 'change_cancelled', $ctx, ['change_no' => (string)$row['change_no'], 'reason' => $reason]);
        return ['change' => $this->changeView($row)];
    }

    // ==================================================================
    // 五、详情
    // ==================================================================

    public function detail(int $changeId): array
    {
        if ($changeId <= 0) {
            throw new V6WriteException(400, 'PARAM_INVALID', '缺少 change_id', ['field' => 'change_id']);
        }
        $row = $this->loadChange($changeId);
        $data = $this->changeView($row);
        // 当前生效态（审批页对照用）
        $data['current'] = $this->currentState((int)$row['mer_id'], (int)$row['target_line_id'], (int)($row['target_distributor_uid'] ?? 0));
        return ['change' => $data];
    }

    // ==================================================================
    // 六、变更记录列表（V6 变更单 + V4.1 合作线变更单 + 规则变更流水）
    // ==================================================================

    /**
     * 合并三类变更记录（沿用 W3 只读 change/list 的出参字段，新增 source=change）。
     * @param array $params ['period','date_from','date_to','mer_id','status','source']
     */
    public function changeList(array $params, int $page, int $pageSize, string $orderBy): array
    {
        $degraded = [];
        $detail = [];
        $offset = ($page - 1) * $pageSize;

        $period = V6FinanceSupport::parsePeriod($params);
        if (!$period['ok']) {
            return $this->paramError((string)$period['field'], (string)$period['msg']);
        }
        $merId = 0;
        $rawMer = trim((string)($params['mer_id'] ?? ''));
        if ($rawMer !== '') {
            if (!preg_match('/^\d+$/', $rawMer) || (int)$rawMer <= 0) {
                return $this->paramError('mer_id', 'mer_id 非法（须为正整数）');
            }
            $merId = (int)$rawMer;
        }
        $statusRaw = strtolower(trim((string)($params['status'] ?? '')));
        $status = null;
        if ($statusRaw !== '' && $statusRaw !== 'all') {
            if (!preg_match('/^\d+$/', $statusRaw)) {
                return $this->paramError('status', 'status 仅支持数字或 all');
            }
            $status = (int)$statusRaw;
        }
        $source = strtolower(trim((string)($params['source'] ?? '')));
        if ($source === 'all') {
            $source = '';
        }
        if ($source !== '' && !in_array($source, ['change', 'line', 'rule'], true)) {
            return $this->paramError('source', 'source 仅支持 change / line / rule / all');
        }

        $unionSql = [];
        $unionBind = [];
        $counts = ['change' => null, 'line' => null, 'rule' => null];

        // ① V6 变更单（本期新真源）
        if ($source === '' || $source === 'change') {
            try {
                $b = ['v_from' => $period['from'], 'v_to' => $period['to']];
                $w = ' WHERE c.created_at BETWEEN :v_from AND :v_to';
                if ($merId > 0) {
                    $w .= ' AND c.mer_id = :v_mer';
                    $b['v_mer'] = $merId;
                }
                if ($status !== null) {
                    $w .= ' AND c.status = :v_st';
                    $b['v_st'] = $status;
                }
                $c1 = Db::query('SELECT COUNT(*) AS c FROM eb_' . self::T_CHANGE . ' c' . $w, $b);
                $counts['change'] = (int)($c1[0]['c'] ?? 0);
                $unionSql[] = 'SELECT \'change\' AS src, c.change_id AS change_id, c.change_no AS change_no,'
                    . ' c.type AS target_type, c.status AS status, c.mer_id AS mer_id, m.mer_name AS mer_name,'
                    . ' c.reason AS reason, c.applicant_name AS operator_name, c.applicant_role AS operator_role,'
                    . ' c.created_at AS at, c.effective_time AS effective_at, c.review_time AS audited_at,'
                    . ' NULL AS confirmed_at, 0 AS archived, c.source AS origin, c.before_json AS before_json, c.after_json AS after_json'
                    . ' FROM eb_' . self::T_CHANGE . ' c'
                    . ' LEFT JOIN eb_' . self::T_MERCHANT . ' m ON m.mer_id = c.mer_id' . $w;
                $unionBind = array_merge($unionBind, $b);
            } catch (\Throwable $e) {
                $degraded[] = 'profit.change.v6_unavailable';
                $detail['profit.change.v6_unavailable'] = 'V6 变更单表（eb_meishida_profit_change）不可用，请先执行 01 DDL';
                $counts['change'] = null;
            }
        }

        // ② V4.1 合作线变更单（老链路，保留可查）
        if ($source === '' || $source === 'line') {
            try {
                $b = ['l_from' => $period['from'], 'l_to' => $period['to']];
                $w = ' WHERE c.create_time BETWEEN :l_from AND :l_to';
                if ($merId > 0) {
                    $w .= ' AND c.mer_id = :l_mer';
                    $b['l_mer'] = $merId;
                }
                if ($status !== null) {
                    $w .= ' AND c.status = :l_st';
                    $b['l_st'] = $status;
                }
                $c1 = Db::query('SELECT COUNT(*) AS c FROM eb_meishida_profit_line_change c' . $w, $b);
                $counts['line'] = (int)($c1[0]['c'] ?? 0);
                $unionSql[] = 'SELECT \'line\' AS src, c.change_id AS change_id, c.change_no AS change_no,'
                    . ' c.change_type AS target_type, c.status AS status, c.mer_id AS mer_id, c.mer_name AS mer_name,'
                    . ' c.reason AS reason, c.operator_name AS operator_name, c.operator_role AS operator_role,'
                    . ' c.submitted_at AS at, c.effective_at AS effective_at, c.audited_at AS audited_at,'
                    . ' c.confirmed_at AS confirmed_at, c.archived AS archived, c.source AS origin, NULL AS before_json, NULL AS after_json'
                    . ' FROM eb_meishida_profit_line_change c' . $w;
                $unionBind = array_merge($unionBind, $b);
            } catch (\Throwable $e) {
                $degraded[] = 'profit.change.line_unavailable';
                $detail['profit.change.line_unavailable'] = '合作线变更单表（eb_meishida_profit_line_change）不可用';
                $counts['line'] = null;
            }
        }

        // ③ 规则变更流水（无状态机）
        if ($source === '' || $source === 'rule') {
            try {
                $b = ['r_from' => $period['from'], 'r_to' => $period['to']];
                $w = ' WHERE rc.create_time BETWEEN :r_from AND :r_to';
                $c2 = Db::query('SELECT COUNT(*) AS c FROM eb_meishida_profit_rule_change rc' . $w, $b);
                $counts['rule'] = (int)($c2[0]['c'] ?? 0);
                $unionSql[] = 'SELECT \'rule\' AS src, rc.change_id AS change_id, CONCAT(\'RC\', rc.change_id) AS change_no,'
                    . ' rc.target_type AS target_type, CAST(NULL AS SIGNED) AS status, 0 AS mer_id, \'\' AS mer_name,'
                    . ' rc.reason AS reason, rc.operator_name AS operator_name, \'\' AS operator_role,'
                    . ' rc.create_time AS at, rc.effective_from AS effective_at, NULL AS audited_at,'
                    . ' NULL AS confirmed_at, 0 AS archived, \'\' AS origin, NULL AS before_json, NULL AS after_json'
                    . ' FROM eb_meishida_profit_rule_change rc' . $w;
                $unionBind = array_merge($unionBind, $b);
            } catch (\Throwable $e) {
                $degraded[] = 'profit.change.rule_unavailable';
                $detail['profit.change.rule_unavailable'] = '规则变更流水表（eb_meishida_profit_rule_change）不可用';
                $counts['rule'] = null;
            }
        }

        if (!$unionSql) {
            $data = V6FinanceSupport::pageEnvelope([], 0, $page, $pageSize, [
                'counts' => $counts,
                'total_available' => false,
                'caliber' => V6FinanceSupport::profitCaliber(),
            ]);
            return $this->ok($data, $degraded, $detail);
        }

        $sortField = $this->safeSortField($orderBy, self::CHANGE_SORT, 'at');
        $sortDir = $this->safeSortDir($orderBy);
        $total = 0;
        foreach ($counts as $v) {
            $total += (int)($v ?? 0);
        }

        $list = [];
        try {
            $sql = 'SELECT * FROM (' . implode(' UNION ALL ', $unionSql) . ') u ORDER BY u.' . $sortField . ' ' . $sortDir
                . ', u.change_id DESC LIMIT ' . (int)$offset . ',' . (int)$pageSize;
            $rows = Db::query($sql, $unionBind);
            foreach ((array)$rows as $r) {
                $src = (string)$r['src'];
                $st = $r['status'] === null ? null : (int)$r['status'];
                $type = (string)$r['target_type'];
                if ($src === 'change') {
                    $actionText = self::TYPE_TEXT[$type] ?? $type;
                    $statusText = $st === null ? null : (self::STATUS_TEXT[$st] ?? ('状态' . $st));
                    $sourceText = '分润变更单';
                } elseif ($src === 'line') {
                    $actionText = $this->changeTypeText($type);
                    $statusText = $st === null ? null : (V6FinanceSupport::LINE_CHANGE_STATUS_TEXT[$st] ?? ('状态' . $st));
                    $sourceText = '合作线变更单(V4.1)';
                } else {
                    $actionText = V6FinanceSupport::RULE_CHANGE_ACTION_TEXT[$type] ?? $type;
                    $statusText = null;
                    $sourceText = '规则变更流水';
                }
                $thr = $src === 'change'
                    ? $this->approvalThreshold(['type' => $type, 'before_json' => (string)($r['before_json'] ?? ''), 'after_json' => (string)($r['after_json'] ?? '')])
                    : ['delta' => null, 'needs_super' => true];
                $list[] = [
                    'source' => $src,
                    'source_text' => $sourceText,
                    'change_id' => (int)$r['change_id'],
                    'change_no' => V6FinanceSupport::strOrNull($r['change_no']),
                    'type' => $type,
                    'target_type' => $type,
                    'action_text' => $actionText,
                    'status' => $st,
                    'status_text' => $statusText,
                    'mer_id' => (int)$r['mer_id'],
                    'mer_name' => V6FinanceSupport::strOrNull($r['mer_name']),
                    'reason' => V6FinanceSupport::strOrNull($r['reason']),
                    'operator_name' => V6FinanceSupport::strOrNull($r['operator_name']),
                    'operator_role' => V6FinanceSupport::strOrNull($r['operator_role']),
                    'origin' => V6FinanceSupport::strOrNull($r['origin']),
                    'submitted_at' => V6FinanceSupport::ts($r['at']),
                    'effective_at' => V6FinanceSupport::ts($r['effective_at']),
                    'audited_at' => V6FinanceSupport::ts($r['audited_at']),
                    'confirmed_at' => V6FinanceSupport::ts($r['confirmed_at']),
                    'archived' => (int)$r['archived'] === 1,
                    'rate_delta' => $thr['delta'],
                    'needs_super' => $thr['needs_super'],
                ];
            }
        } catch (\Throwable $e) {
            $degraded[] = 'profit.change.list';
            $detail['profit.change.list'] = '变更记录联查失败';
        }

        $data = V6FinanceSupport::pageEnvelope($list, $total, $page, $pageSize, [
            'period' => ['code' => $period['code_period'], 'label' => $period['label'], 'from' => $period['from'], 'to' => $period['to']],
            'counts' => $counts,
            'total_available' => ($counts['change'] !== null && $counts['line'] !== null && $counts['rule'] !== null),
            'filters' => [
                'mer_id' => $merId > 0 ? $merId : null,
                'status' => $status,
                'source' => $source === '' ? null : $source,
            ],
            'note' => 'source=change 为本期 V6 变更单（5 态：草稿/待审/已通过/已驳回/已撤销）；source=line 为 V4.1 合作线变更单（8 态）；source=rule 为规则变更流水（无状态）。status 过滤同时作用于 change/line，对 rule 不生效。',
            'caliber' => V6FinanceSupport::profitCaliber([
                'change_source' => 'eb_meishida_profit_change（V6 变更单）+ eb_meishida_profit_line_change（V4.1）+ eb_meishida_profit_rule_change（规则流水）',
            ]),
        ]);
        return $this->ok($data, $degraded, $detail);
    }

    // ==================================================================
    // 七、M2 合作线保存 / 删除（走变更单；超管直达可自动通过）
    // ==================================================================

    public function lineSave(array $in, array $ctx): array
    {
        $merId = $this->resolveMerId($in, $ctx);
        $this->assertMerchantExists($merId);
        $lineId = (int)($in['line_id'] ?? 0);
        $ex = null;
        if ($lineId > 0) {
            $ex = Db::name(self::T_LINE)->where('line_id', $lineId)->where('mer_id', $merId)->where('status', 1)->find();
            if (!$ex) {
                throw new V6WriteException(404, 'LINE_NOT_FOUND', '合作线不存在或已停用', ['line_id' => $lineId]);
            }
        }
        $type = $ex ? self::TYPE_LINE_UPDATE : self::TYPE_LINE_CREATE;
        $in['type'] = $type;
        if ($ex) {
            $in['distributor_uid'] = (int)$ex['distributor_uid'];
            $in['target_line_id'] = $lineId;
        }
        $created = $this->create($in, $ctx);
        $changeId = (int)$created['change']['change_id'];
        $submitted = $this->submit($changeId, $ctx, false);
        return array_merge($created, $submitted, ['auto_approved' => false]);
    }

    public function lineDelete(array $in, array $ctx): array
    {
        $merId = $this->resolveMerId($in, $ctx);
        $lineId = (int)($in['line_id'] ?? 0);
        if ($lineId <= 0) {
            throw new V6WriteException(400, 'PARAM_INVALID', '缺少 line_id', ['field' => 'line_id']);
        }
        $ex = Db::name(self::T_LINE)->where('line_id', $lineId)->where('mer_id', $merId)->where('status', 1)->find();
        if (!$ex) {
            throw new V6WriteException(404, 'LINE_NOT_FOUND', '合作线不存在或已停用', ['line_id' => $lineId]);
        }
        $in['type'] = self::TYPE_LINE_DELETE;
        $in['target_line_id'] = $lineId;
        if (trim((string)($in['reason'] ?? '')) === '') {
            $in['reason'] = '删除合作线（职人 uid=' . (int)$ex['distributor_uid'] . '）';
        }
        if (empty($in['distributor_uid'])) {
            $in['distributor_uid'] = (int)$ex['distributor_uid'];
        }
        $created = $this->create($in, $ctx);
        $changeId = (int)$created['change']['change_id'];
        $submitted = $this->submit($changeId, $ctx, false);
        return array_merge($created, $submitted, ['auto_approved' => false]);
    }

    /**
     * 超管直达：创建+提交+审批通过（仅 is_super；非超管抛 403）。
     * 供 v6 profit/line/save|delete 使用（这两条路由本身挂 profit.rule.edit 红线）。
     */
    public function lineSaveDirect(array $in, array $ctx): array
    {
        if (empty($ctx['is_super'])) {
            throw new V6WriteException(403, 'PERM_DENIED', '仅超管可直接设置合作线', ['missing' => 'profit.rule.edit']);
        }
        $created = $this->lineSave($in, $ctx);
        $changeId = (int)$created['change']['change_id'];
        $decided = $this->decide($changeId, 1, V6WriteSupport::cut((string)($in['review_remark'] ?? '超管直达'), 255), $ctx);
        return array_merge($created, $decided, ['auto_approved' => true]);
    }

    public function lineDeleteDirect(array $in, array $ctx): array
    {
        if (empty($ctx['is_super'])) {
            throw new V6WriteException(403, 'PERM_DENIED', '仅超管可直接删除合作线', ['missing' => 'profit.rule.edit']);
        }
        $created = $this->lineDelete($in, $ctx);
        $changeId = (int)$created['change']['change_id'];
        $decided = $this->decide($changeId, 1, V6WriteSupport::cut((string)($in['review_remark'] ?? '超管直达'), 255), $ctx);
        return array_merge($created, $decided, ['auto_approved' => true]);
    }

    // ==================================================================
    // 八、合作线总览（商户端页面真数据：方案 + 生效线 + 进行中变更单）
    // ==================================================================

    public function lineList(int $merId): array
    {
        if ($merId <= 0) {
            throw new V6WriteException(401, 'UNAUTHORIZED', '未登录或登录已过期');
        }
        $degraded = [];
        $detail = [];
        $plan = null;
        $lines = [];
        try {
            $p = Db::name(self::T_PLAN)->where('mer_id', $merId)->find();
            if ($p) {
                $plan = [
                    'mer_id' => (int)$p['mer_id'],
                    'mode' => (string)$p['mode'],
                    'mode_text' => (string)$p['mode'] === 'legacy' ? '旧规则' : '合作线模型',
                    'base_platform_rate' => V6FinanceSupport::pct($p['base_platform_rate']),
                    // 自然单：平台=base_platform_rate，职人 0，商户=剩余
                    'natural' => [
                        'platform_rate' => V6FinanceSupport::pct($p['base_platform_rate']),
                        'distributor_rate' => '0.00',
                        'merchant_rate' => V6FinanceSupport::pct(100.0 - (float)$p['base_platform_rate']),
                    ],
                    'confirmed_at' => V6FinanceSupport::ts($p['confirmed_at'] ?? null),
                    'update_time' => V6FinanceSupport::ts($p['update_time'] ?? null),
                ];
            }
        } catch (\Throwable $e) {
            $degraded[] = 'profit.line.plan_unavailable';
            $detail['profit.line.plan_unavailable'] = '分润方案表（eb_meishida_profit_plan）不可用';
        }
        try {
            $rows = Db::name(self::T_LINE)->where('mer_id', $merId)->where('status', 1)
                ->order('line_id asc')->select()->toArray();
            foreach ((array)$rows as $r) {
                $lines[] = [
                    'line_id' => (int)$r['line_id'],
                    'distributor_uid' => (int)$r['distributor_uid'],
                    'distributor_name' => V6FinanceSupport::strOrNull($r['distributor_name'] ?? ''),
                    'platform_rate' => V6FinanceSupport::pct($r['platform_rate']),
                    'distributor_rate' => V6FinanceSupport::pct($r['distributor_rate']),
                    'merchant_rate' => V6FinanceSupport::pct($r['merchant_rate']),
                    'status' => (int)$r['status'],
                    'effective_time' => V6FinanceSupport::ts($r['effective_time'] ?? null),
                    'update_time' => V6FinanceSupport::ts($r['update_time'] ?? null),
                ];
            }
        } catch (\Throwable $e) {
            $degraded[] = 'profit.line.unavailable';
            $detail['profit.line.unavailable'] = '合作线表（eb_meishida_profit_line）不可用';
        }
        $pending = null;
        try {
            $c = Db::name(self::T_CHANGE)->where('mer_id', $merId)->whereIn('status', [self::ST_DRAFT, self::ST_PENDING])
                ->order('change_id', 'desc')->find();
            if ($c) {
                $pending = $this->changeView($c);
            }
        } catch (\Throwable $e) {
            $degraded[] = 'profit.change.v6_unavailable';
            $detail['profit.change.v6_unavailable'] = 'V6 变更单表（eb_meishida_profit_change）不可用，请先执行 01 DDL';
        }
        $data = [
            'mer_id' => $merId,
            'plan' => $plan,
            'lines' => $lines,
            'line_count' => count($lines),
            'pending_change' => $pending,
            'limits' => [
                'platform_rate_max' => $this->fmtRate(self::RATE_PLATFORM_MAX),
                'distributor_rate_max' => $this->fmtRate(self::RATE_DISTRIBUTOR_MAX),
                'merchant_rate_min' => $this->fmtRate(self::RATE_MERCHANT_MIN),
                'total_rate_max' => $this->fmtRate(self::RATE_TOTAL_MAX),
            ],
            'caliber' => V6FinanceSupport::profitCaliber([
                'profit_line' => 'eb_meishida_profit_line（生效态，status=1）',
            ]),
        ];
        return $this->ok($data, $degraded, $detail);
    }

    // ==================================================================
    // 内部：目标构建 / 校验
    // ==================================================================

    /**
     * 生成 before/after/diff（服务端权威计算；前端只给目标值）。
     * @return array{before:?array,after:array,diff:array,target_line_id:int}
     */
    private function buildTarget(int $merId, string $type, array $in): array
    {
        if ($type === self::TYPE_RATE) {
            $plan = Db::name(self::T_PLAN)->where('mer_id', $merId)->find();
            if (!$plan) {
                throw new V6WriteException(409, 'MERCHANT_PLAN_MISSING', '该品牌还没有分润方案（eb_meishida_profit_plan 无行），请先初始化方案再改比例', ['mer_id' => $merId]);
            }
            $rate = $this->parseRate($in['base_platform_rate'] ?? $in['platform_rate'] ?? null, 'base_platform_rate');
            $this->assertRate($rate, 0.0, self::RATE_PLATFORM_MAX, '平台比例', 'base_platform_rate');
            $before = [
                'mode' => (string)$plan['mode'],
                'base_platform_rate' => V6FinanceSupport::pct($plan['base_platform_rate']),
            ];
            $after = ['base_platform_rate' => $this->fmtRate($rate)];
            return [
                'before' => $before,
                'after' => $after,
                'diff' => [
                    'summary' => '自然单平台比例 ' . ($before['base_platform_rate'] ?? '?') . '% → ' . $after['base_platform_rate'] . '%',
                    'merchant_rate_after' => $this->fmtRate(100.0 - $rate),
                ],
                'target_line_id' => 0,
            ];
        }

        if ($type === self::TYPE_LINE_CREATE) {
            $uid = (int)($in['distributor_uid'] ?? 0);
            if ($uid <= 0) {
                throw new V6WriteException(400, 'PARAM_INVALID', '缺少职人 uid（distributor_uid）', ['field' => 'distributor_uid']);
            }
            $exist = Db::name(self::T_LINE)->where('mer_id', $merId)->where('distributor_uid', $uid)->where('status', 1)->find();
            if ($exist) {
                throw new V6WriteException(409, 'LINE_EXISTS', '该职人在本品牌已有生效合作线，请改为修改', ['line_id' => (int)$exist['line_id']]);
            }
            $rates = $this->parseRates($in, 'platform_rate', 'distributor_rate');
            $after = [
                'distributor_uid' => $uid,
                'distributor_name' => V6WriteSupport::cut(trim((string)($in['distributor_name'] ?? '')), 64),
                'platform_rate' => $this->fmtRate($rates['platform']),
                'distributor_rate' => $this->fmtRate($rates['distributor']),
                'merchant_rate' => $this->fmtRate($rates['merchant']),
            ];
            return [
                'before' => ['line' => null],
                'after' => $after,
                'diff' => [
                    'summary' => '新增合作线：平台 ' . $after['platform_rate'] . '% / 职人 ' . $after['distributor_rate'] . '% / 商户 ' . $after['merchant_rate'] . '%',
                ],
                'target_line_id' => 0,
            ];
        }

        // line_update / line_delete 需要目标线（target_line_id 为空串时回落到 line_id）
        $lineId = (int)($in['target_line_id'] ?? 0);
        if ($lineId <= 0) {
            $lineId = (int)($in['line_id'] ?? 0);
        }
        if ($lineId <= 0) {
            throw new V6WriteException(400, 'PARAM_INVALID', '缺少目标合作线 line_id', ['field' => 'line_id']);
        }
        $line = Db::name(self::T_LINE)->where('line_id', $lineId)->where('mer_id', $merId)->find();
        if (!$line) {
            throw new V6WriteException(404, 'LINE_NOT_FOUND', '合作线不存在或不属于该品牌', ['line_id' => $lineId]);
        }
        if ((int)$line['status'] !== 1) {
            throw new V6WriteException(409, 'LINE_INACTIVE', '合作线已停用，不能修改/删除', ['line_id' => $lineId]);
        }
        $before = [
            'line_id' => (int)$line['line_id'],
            'distributor_uid' => (int)$line['distributor_uid'],
            'distributor_name' => (string)$line['distributor_name'],
            'platform_rate' => V6FinanceSupport::pct($line['platform_rate']),
            'distributor_rate' => V6FinanceSupport::pct($line['distributor_rate']),
            'merchant_rate' => V6FinanceSupport::pct($line['merchant_rate']),
            'status' => (int)$line['status'],
        ];
        if ($type === self::TYPE_LINE_DELETE) {
            $this->assertNoUnsettled($lineId, $merId);
            $after = [
                'line_id' => $lineId,
                'distributor_uid' => (int)$line['distributor_uid'],
                'distributor_name' => (string)$line['distributor_name'],
                'status' => 0,
            ];
            return [
                'before' => $before,
                'after' => $after,
                'diff' => ['summary' => '删除合作线（职人 uid=' . (int)$line['distributor_uid'] . '）：只停用历史保留，不物理删除'],
                'target_line_id' => $lineId,
            ];
        }

        $rates = $this->parseRates($in, 'platform_rate', 'distributor_rate');
        $after = [
            'line_id' => $lineId,
            'distributor_uid' => (int)$line['distributor_uid'],
            'distributor_name' => (string)$line['distributor_name'],
            'platform_rate' => $this->fmtRate($rates['platform']),
            'distributor_rate' => $this->fmtRate($rates['distributor']),
            'merchant_rate' => $this->fmtRate($rates['merchant']),
        ];
        return [
            'before' => $before,
            'after' => $after,
            'diff' => [
                'summary' => '平台 ' . ($before['platform_rate'] ?? '?') . '%→' . $after['platform_rate'] . '%，职人 '
                    . ($before['distributor_rate'] ?? '?') . '%→' . $after['distributor_rate'] . '%，商户 '
                    . ($before['merchant_rate'] ?? '?') . '%→' . $after['merchant_rate'] . '%（下一单起生效）',
            ],
            'target_line_id' => $lineId,
        ];
    }

    /** 提交/审批前重校验（目标数据可能已变，fail-closed） */
    private function revalidate(array $row): void
    {
        $merId = (int)$row['mer_id'];
        $type = (string)$row['type'];
        $after = $this->decode((string)($row['after_json'] ?? ''));
        if ($type === self::TYPE_RATE) {
            $plan = Db::name(self::T_PLAN)->where('mer_id', $merId)->find();
            if (!$plan) {
                throw new V6WriteException(409, 'MERCHANT_PLAN_MISSING', '该品牌分润方案已不存在，变更单不可生效', ['mer_id' => $merId]);
            }
            $rate = $this->parseRate($after['base_platform_rate'] ?? null, 'base_platform_rate');
            $this->assertRate($rate, 0.0, self::RATE_PLATFORM_MAX, '平台比例', 'base_platform_rate');
            return;
        }
        if ($type === self::TYPE_LINE_CREATE) {
            $uid = (int)($after['distributor_uid'] ?? 0);
            $exist = $uid > 0 ? Db::name(self::T_LINE)->where('mer_id', $merId)->where('distributor_uid', $uid)->where('status', 1)->find() : null;
            if ($exist) {
                throw new V6WriteException(409, 'LINE_EXISTS', '该职人已有生效合作线，不能重复新增（请驳回后改为修改）', ['line_id' => (int)$exist['line_id']]);
            }
            $p = $this->parseRate($after['platform_rate'] ?? null, 'platform_rate');
            $d = $this->parseRate($after['distributor_rate'] ?? null, 'distributor_rate');
            $this->assertPair($p, $d);
            return;
        }
        $lineId = (int)$row['target_line_id'];
        $line = Db::name(self::T_LINE)->where('line_id', $lineId)->where('mer_id', $merId)->find();
        if (!$line || (int)$line['status'] !== 1) {
            throw new V6WriteException(409, 'LINE_INACTIVE', '目标合作线已被停用/不存在，变更单不可生效', ['line_id' => $lineId]);
        }
        if ($type === self::TYPE_LINE_DELETE) {
            $this->assertNoUnsettled($lineId, $merId);
            return;
        }
        $p = $this->parseRate($after['platform_rate'] ?? null, 'platform_rate');
        $d = $this->parseRate($after['distributor_rate'] ?? null, 'distributor_rate');
        $this->assertPair($p, $d);
    }

    /**
     * 生效动作（调用方必须已开事务且已锁 change 行）。
     * @return array 生效结果（供审计/留痕）
     */
    private function applyOnApprove(array $row, array $ctx, string $now): array
    {
        $merId = (int)$row['mer_id'];
        $changeId = (int)$row['change_id'];
        $type = (string)$row['type'];
        $after = $this->decode((string)($row['after_json'] ?? ''));
        $before = $this->decode((string)($row['before_json'] ?? ''));
        $op = $this->operatorOf($ctx);
        $adminId = (int)$op['id'];

        if ($type === self::TYPE_RATE) {
            $rate = $this->fmtRate($this->parseRate($after['base_platform_rate'] ?? null, 'base_platform_rate'));
            $plan = Db::name(self::T_PLAN)->where('mer_id', $merId)->lock(true)->find();
            if (!$plan) {
                throw new V6WriteException(409, 'MERCHANT_PLAN_MISSING', '该品牌分润方案不存在，无法生效', ['mer_id' => $merId]);
            }
            $affected = Db::name(self::T_PLAN)->where('mer_id', $merId)->update([
                'base_platform_rate' => $rate,
                'operator_id' => $adminId,
                'update_time' => $now,
            ]);
            if ($affected < 1) {
                throw new V6WriteException(409, 'EFFECT_CONFLICT', '分润方案更新失败，可能被并发修改', ['mer_id' => $merId]);
            }
            return [
                'table' => 'eb_meishida_profit_plan',
                'mer_id' => $merId,
                'base_platform_rate' => $rate,
                'before' => $before,
                'change_id' => $changeId,
            ];
        }

        if ($type === self::TYPE_LINE_CREATE) {
            $uid = (int)($after['distributor_uid'] ?? 0);
            if ($uid <= 0) {
                throw new V6WriteException(400, 'PARAM_INVALID', '职人 uid 缺失，无法生效', ['field' => 'distributor_uid']);
            }
            $p = $this->fmtRate($this->parseRate($after['platform_rate'] ?? null, 'platform_rate'));
            $d = $this->fmtRate($this->parseRate($after['distributor_rate'] ?? null, 'distributor_rate'));
            $m = $this->fmtRate($this->parseRate($after['merchant_rate'] ?? null, 'merchant_rate'));
            $exist = Db::name(self::T_LINE)->where('mer_id', $merId)->where('distributor_uid', $uid)->where('status', 1)->find();
            if ($exist) {
                throw new V6WriteException(409, 'LINE_EXISTS', '该职人已有生效合作线，不能重复新增', ['line_id' => (int)$exist['line_id']]);
            }
            $lineId = (int)Db::name(self::T_LINE)->insertGetId([
                'mer_id' => $merId,
                'distributor_uid' => $uid,
                'distributor_name' => V6WriteSupport::cut((string)($after['distributor_name'] ?? ''), 64),
                'platform_rate' => $p,
                'distributor_rate' => $d,
                'merchant_rate' => $m,
                'status' => 1,
                'effective_time' => $now,
                'created_by' => $adminId,
                'created_by_name' => V6WriteSupport::cut((string)$op['name'], 64),
                'created_by_type' => 'admin',
                'confirmed_by' => $adminId,
                'confirmed_at' => $now,
                'remark' => 'V6变更单#' . $changeId,
                'create_time' => $now,
                'update_time' => $now,
            ]);
            return [
                'table' => 'eb_meishida_profit_line',
                'action' => 'insert',
                'line_id' => $lineId,
                'mer_id' => $merId,
                'distributor_uid' => $uid,
                'platform_rate' => $p,
                'distributor_rate' => $d,
                'merchant_rate' => $m,
            ];
        }

        $lineId = (int)$row['target_line_id'];
        $line = Db::name(self::T_LINE)->where('line_id', $lineId)->lock(true)->find();
        if (!$line || (int)$line['mer_id'] !== $merId) {
            throw new V6WriteException(409, 'LINE_INACTIVE', '目标合作线不存在', ['line_id' => $lineId]);
        }
        if ((int)$line['status'] !== 1) {
            throw new V6WriteException(409, 'LINE_INACTIVE', '目标合作线已停用，不能改动', ['line_id' => $lineId]);
        }

        if ($type === self::TYPE_LINE_DELETE) {
            $this->assertNoUnsettled($lineId, $merId);
            $affected = Db::name(self::T_LINE)->where('line_id', $lineId)->where('status', 1)->update([
                'status' => 0,
                'deleted_by' => $adminId,
                'deleted_at' => $now,
                'update_time' => $now,
            ]);
            if ($affected !== 1) {
                throw new V6WriteException(409, 'EFFECT_CONFLICT', '合作线删除失败，可能被并发修改', ['line_id' => $lineId]);
            }
            return ['table' => 'eb_meishida_profit_line', 'action' => 'disable', 'line_id' => $lineId, 'mer_id' => $merId];
        }

        // line_update
        $p = $this->fmtRate($this->parseRate($after['platform_rate'] ?? null, 'platform_rate'));
        $d = $this->fmtRate($this->parseRate($after['distributor_rate'] ?? null, 'distributor_rate'));
        $m = $this->fmtRate($this->parseRate($after['merchant_rate'] ?? null, 'merchant_rate'));
        $affected = Db::name(self::T_LINE)->where('line_id', $lineId)->where('status', 1)->update([
            'platform_rate' => $p,
            'distributor_rate' => $d,
            'merchant_rate' => $m,
            'effective_time' => $now,
            'confirmed_by' => $adminId,
            'confirmed_at' => $now,
            'update_time' => $now,
        ]);
        if ($affected !== 1) {
            throw new V6WriteException(409, 'EFFECT_CONFLICT', '合作线更新失败，可能被并发修改', ['line_id' => $lineId]);
        }
        return [
            'table' => 'eb_meishida_profit_line',
            'action' => 'update',
            'line_id' => $lineId,
            'mer_id' => $merId,
            'before' => $before,
            'platform_rate' => $p,
            'distributor_rate' => $d,
            'merchant_rate' => $m,
        ];
    }

    /** 无未结分润：该线仍有 status=1 的快照 → 409 */
    private function assertNoUnsettled(int $lineId, int $merId): void
    {
        try {
            $cnt = (int)Db::name(self::T_ORDER_PROFIT)
                ->where('mer_id', $merId)
                ->where('line_id', $lineId)
                ->where('status', 1)
                ->where('is_test', 0)
                ->count();
        } catch (\Throwable $e) {
            // fail-closed：查不了就不许删（宁可拒绝）
            throw new V6WriteException(503, 'DEPENDENCY_UNAVAILABLE', '分润快照表不可用，暂不能删除合作线');
        }
        if ($cnt > 0) {
            throw new V6WriteException(409, 'LINE_HAS_UNSETTLED', '该合作线还有 ' . $cnt . ' 笔未结分润，请先结算/冲正后再删除', [
                'line_id' => $lineId,
                'unsettled_count' => $cnt,
            ]);
        }
    }

    // ==================================================================
    // 内部：比例 / 参数
    // ==================================================================

    private function parseRates(array $in, string $pKey, string $dKey): array
    {
        $p = $this->parseRate($in[$pKey] ?? null, $pKey);
        $d = $this->parseRate($in[$dKey] ?? null, $dKey);
        $this->assertPair($p, $d);
        $merchant = 100.0 - $p - $d;
        return ['platform' => $p, 'distributor' => $d, 'merchant' => round($merchant, 2)];
    }

    /** 平台/职人双比例联合校验：平台 0–20；职人 0–60；合计 ≤80；商户毛利 ≥20（等同合计≤80） */
    private function assertPair(float $p, float $d): void
    {
        $this->assertRate($p, 0.0, self::RATE_PLATFORM_MAX, '平台比例', 'platform_rate');
        $this->assertRate($d, 0.0, self::RATE_DISTRIBUTOR_MAX, '职人比例', 'distributor_rate');
        $total = round($p + $d, 2);
        if ($total > self::RATE_TOTAL_MAX) {
            throw new V6WriteException(400, 'RATE_OUT_OF_RANGE', '平台+职人合计不得超过 ' . self::RATE_TOTAL_MAX . '%（当前 ' . $this->fmtRate($total) . '%）', [
                'field' => 'distributor_rate', 'total' => $this->fmtRate($total),
            ]);
        }
        $merchant = round(100.0 - $total, 2);
        if ($merchant < self::RATE_MERCHANT_MIN) {
            throw new V6WriteException(400, 'RATE_OUT_OF_RANGE', '品牌毛利不得低于 ' . self::RATE_MERCHANT_MIN . '%（当前 ' . $this->fmtRate($merchant) . '%）', [
                'field' => 'distributor_rate', 'merchant_rate' => $this->fmtRate($merchant),
            ]);
        }
    }

    private function assertRate(float $v, float $min, float $max, string $label, string $field): void
    {
        if ($v < $min || $v > $max) {
            throw new V6WriteException(400, 'RATE_OUT_OF_RANGE', $label . '须在 ' . $this->fmtRate($min) . '–' . $this->fmtRate($max) . '% 之间', [
                'field' => $field, 'min' => $this->fmtRate($min), 'max' => $this->fmtRate($max),
            ]);
        }
    }

    /** 解析百分比（接受 20 / 20.5 / "20.50"），非法抛 400；四舍五入到 2 位 */
    private function parseRate($raw, string $field): float
    {
        if ($raw === null || $raw === '') {
            throw new V6WriteException(400, 'PARAM_INVALID', '缺少比例参数 ' . $field, ['field' => $field]);
        }
        $s = trim((string)$raw);
        if (!preg_match('/^\d+(\.\d{1,2})?$/', $s)) {
            throw new V6WriteException(400, 'PARAM_INVALID', $field . ' 须为非负百分数（最多两位小数，如 20 或 15.50）', ['field' => $field]);
        }
        return round((float)$s, 2);
    }

    private function fmtRate(float $v): string
    {
        return number_format(round($v, 2), 2, '.', '');
    }

    // ==================================================================
    // 内部：商户 / 操作人 / 状态
    // ==================================================================

    /** mer_id 裁决：商户端只认 token；平台端必须显式给 mer_id（超管）；运营端也允许指定（create 权限由路由码控制） */
    private function resolveMerId(array $in, array $ctx): int
    {
        $scope = (string)($ctx['scope'] ?? 'platform');
        if ($scope === 'merchant') {
            $merId = (int)($ctx['mer_id'] ?? 0);
            if ($merId <= 0) {
                throw new V6WriteException(401, 'UNAUTHORIZED', '未登录或登录已过期');
            }
            if (!empty($in['mer_id']) && (int)$in['mer_id'] !== $merId) {
                throw new V6WriteException(403, 'TENANT_MISMATCH', '品牌端只能操作本品牌合作线', ['missing' => 'mer.scope']);
            }
            return $merId;
        }
        $merId = (int)($in['mer_id'] ?? 0);
        if ($merId <= 0) {
            throw new V6WriteException(400, 'PARAM_INVALID', '缺少 mer_id（平台端须指定品牌）', ['field' => 'mer_id']);
        }
        return $merId;
    }

    private function assertMerchantExists(int $merId): void
    {
        try {
            $m = Db::name(self::T_MERCHANT)->where('mer_id', $merId)->find();
        } catch (\Throwable $e) {
            throw new V6WriteException(503, 'DEPENDENCY_UNAVAILABLE', '品牌服务暂不可用');
        }
        if (!$m) {
            throw new V6WriteException(404, 'MERCHANT_NOT_FOUND', '品牌不存在', ['mer_id' => $merId]);
        }
        if (isset($m['is_del']) && (int)$m['is_del'] !== 0) {
            throw new V6WriteException(409, 'MERCHANT_CLOSED', '品牌已关闭，不能变更分润', ['mer_id' => $merId]);
        }
    }

    private function findActiveChange(int $merId): ?array
    {
        try {
            $row = Db::name(self::T_CHANGE)->where('mer_id', $merId)->whereIn('status', [self::ST_DRAFT, self::ST_PENDING])
                ->order('change_id', 'desc')->find();
        } catch (\Throwable $e) {
            throw new V6WriteException(503, 'DEPENDENCY_UNAVAILABLE', '变更单表不可用，请先执行 M1 DDL（01-m1-profit-change-ddl.sql）');
        }
        return $row ?: null;
    }

    private function loadChange(int $changeId): array
    {
        try {
            $row = Db::name(self::T_CHANGE)->where('change_id', $changeId)->find();
        } catch (\Throwable $e) {
            throw new V6WriteException(503, 'DEPENDENCY_UNAVAILABLE', '变更单表不可用，请先执行 M1 DDL（01-m1-profit-change-ddl.sql）');
        }
        if (!$row) {
            throw new V6WriteException(404, 'CHANGE_NOT_FOUND', '变更单不存在', ['change_id' => $changeId]);
        }
        return $row;
    }

    /** 提交/撤销权限：本人或超管 */
    private function assertOwnerOrSuper(array $row, array $ctx, string $action): void
    {
        $scope = (string)($ctx['scope'] ?? 'platform');
        if (!empty($ctx['is_super'])) {
            return;
        }
        $opId = (int)($ctx['operator_id'] ?? 0);
        $opType = (string)($ctx['operator_type'] ?? '');
        $applicantType = (string)($row['applicant_type'] ?? '');
        $isMerchantApplicant = in_array($applicantType, ['merchant', 'merchant_admin'], true);
        $sameType = ($isMerchantApplicant && $opType === 'merchant_admin')
            || (!$isMerchantApplicant && $opType === 'platform_admin');
        if (!$sameType || (int)$row['applicant_id'] !== $opId) {
            throw new V6WriteException(403, 'PERM_DENIED', '只能操作自己提交的变更单', ['missing' => 'profit.view']);
        }
        if ($scope === 'merchant' && (int)$row['mer_id'] !== (int)($ctx['mer_id'] ?? 0)) {
            throw new V6WriteException(403, 'TENANT_MISMATCH', '跨店操作被拒绝', ['missing' => 'mer.scope']);
        }
    }

    private function operatorOf(array $ctx): array
    {
        $admin = (array)($ctx['admin'] ?? []);
        $type = (string)($ctx['operator_type'] ?? 'platform_admin');
        $name = (string)($admin['account'] ?? '');
        if ($type === 'merchant_admin') {
            $roleName = (string)($ctx['role_name'] ?? '');
            if ($roleName === '') {
                $roleName = (int)($admin['level'] ?? 1) === 0 ? '店主' : '员工';
            }
            $merchantName = (string)($admin['account'] ?? $name);
            return [
                'type' => 'merchant_admin',
                'id' => (int)($ctx['operator_id'] ?? 0),
                'name' => $merchantName,
                'role' => $roleName,
                'merchant_id' => (int)($ctx['mer_id'] ?? 0),
            ];
        }
        $level = (int)($admin['level'] ?? 1);
        return [
            'type' => 'platform_admin',
            'id' => (int)($ctx['operator_id'] ?? 0),
            'name' => $name !== '' ? $name : (string)($admin['real_name'] ?? ''),
            'role' => $level === 0 ? '超管' : ('role' . (string)($admin['roles'] ?? '')),
            'merchant_id' => 0,
        ];
    }

    private function statusText(int $st): string
    {
        return self::STATUS_TEXT[$st] ?? ('状态' . $st);
    }

    /**
     * 审批门槛（2026-12-25 确认）：运营（持 profit.change.audit）仅可审批「调幅 ≤ OPS_MAX_DELTA 个百分点」的
     * 改比例类变更（rate 改自然单平台比例、line_update 改合作线，按平台/职人/商户三方最大变动点数计）；
     * 新增/删除合作线一律需超管。delta=null 表示不适用（一律需超管）。
     * @return array{delta:?float,needs_super:bool}
     */
    private function approvalThreshold(array $row): array
    {
        $type = (string)($row['type'] ?? '');
        $before = $this->decode((string)($row['before_json'] ?? ''));
        $after = $this->decode((string)($row['after_json'] ?? ''));
        $delta = null;
        if ($type === self::TYPE_RATE) {
            $delta = abs(round((float)($after['base_platform_rate'] ?? 0) - (float)($before['base_platform_rate'] ?? 0), 2));
        } elseif ($type === self::TYPE_LINE_UPDATE) {
            $bp = (float)($before['platform_rate'] ?? 0);
            $bd = (float)($before['distributor_rate'] ?? 0);
            $ap = (float)($after['platform_rate'] ?? 0);
            $ad = (float)($after['distributor_rate'] ?? 0);
            $bm = 100.0 - $bp - $bd;
            $am = 100.0 - $ap - $ad;
            $delta = max(
                abs(round($ap - $bp, 2)),
                abs(round($ad - $bd, 2)),
                abs(round($am - $bm, 2))
            );
        }
        $needs = ($delta === null) || ($delta > self::OPS_MAX_DELTA + 0.0001);
        return ['delta' => $delta, 'needs_super' => $needs];
    }

    private function changeView(array $row): array
    {
        $before = $this->decode((string)($row['before_json'] ?? ''));
        $after = $this->decode((string)($row['after_json'] ?? ''));
        $diff = $this->decode((string)($row['diff_json'] ?? ''));
        $st = (int)($row['status'] ?? self::ST_DRAFT);
        $thr = $this->approvalThreshold($row);
        return [
            'change_id' => (int)($row['change_id'] ?? 0),
            'change_no' => (string)($row['change_no'] ?? ''),
            'mer_id' => (int)($row['mer_id'] ?? 0),
            'mer_name' => $this->merNameOf((int)($row['mer_id'] ?? 0)),
            'type' => (string)($row['type'] ?? ''),
            'type_text' => self::TYPE_TEXT[(string)($row['type'] ?? '')] ?? (string)($row['type'] ?? ''),
            'target_line_id' => (int)($row['target_line_id'] ?? 0),
            'target_distributor_uid' => (int)($row['target_distributor_uid'] ?? 0),
            'target_distributor_name' => (string)($row['target_distributor_name'] ?? ''),
            'before' => $before ?: null,
            'after' => $after ?: null,
            'diff' => $diff ?: null,
            'rate_delta' => $thr['delta'],
            'needs_super' => $thr['needs_super'],
            'reason' => V6FinanceSupport::strOrNull($row['reason'] ?? ''),
            'applicant_id' => (int)($row['applicant_id'] ?? 0),
            'applicant_type' => (string)($row['applicant_type'] ?? ''),
            'applicant_name' => V6FinanceSupport::strOrNull($row['applicant_name'] ?? ''),
            'applicant_role' => V6FinanceSupport::strOrNull($row['applicant_role'] ?? ''),
            'source' => (string)($row['source'] ?? ''),
            'status' => $st,
            'status_text' => $this->statusText($st),
            'can_decide' => $st === self::ST_PENDING,
            'can_cancel' => in_array($st, [self::ST_DRAFT, self::ST_PENDING], true),
            'reviewer_id' => (int)($row['reviewer_id'] ?? 0),
            'reviewer_name' => V6FinanceSupport::strOrNull($row['reviewer_name'] ?? ''),
            'review_remark' => V6FinanceSupport::strOrNull($row['review_remark'] ?? ''),
            'review_time' => V6FinanceSupport::ts($row['review_time'] ?? null),
            'effective_time' => V6FinanceSupport::ts($row['effective_time'] ?? null),
            'created_at' => V6FinanceSupport::ts($row['created_at'] ?? null),
            'updated_at' => V6FinanceSupport::ts($row['updated_at'] ?? null),
            'version' => (int)($row['version'] ?? 0),
        ];
    }

    /** 商户名（变更单详情补 mer_name；查不到返回 null，不编造） */
    private function merNameOf(int $merId): ?string
    {
        if ($merId <= 0) {
            return null;
        }
        try {
            $name = Db::name(V6FinanceSupport::T_MERCHANT)->where('mer_id', $merId)->value('mer_name');
            return V6FinanceSupport::strOrNull($name);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** 当前生效态（审批页对照）：自然单比例 + 目标线 + 目标职人现有线 */
    private function currentState(int $merId, int $lineId, int $distUid): array
    {
        $out = ['plan' => null, 'line' => null, 'distributor_lines' => []];
        try {
            $plan = Db::name(self::T_PLAN)->where('mer_id', $merId)->find();
            if ($plan) {
                $out['plan'] = [
                    'mode' => (string)$plan['mode'],
                    'base_platform_rate' => V6FinanceSupport::pct($plan['base_platform_rate']),
                    'confirmed_at' => V6FinanceSupport::ts($plan['confirmed_at'] ?? null),
                ];
            }
            if ($lineId > 0) {
                $line = Db::name(self::T_LINE)->where('line_id', $lineId)->where('mer_id', $merId)->find();
                if ($line) {
                    $out['line'] = [
                        'line_id' => (int)$line['line_id'],
                        'distributor_uid' => (int)$line['distributor_uid'],
                        'distributor_name' => (string)$line['distributor_name'],
                        'platform_rate' => V6FinanceSupport::pct($line['platform_rate']),
                        'distributor_rate' => V6FinanceSupport::pct($line['distributor_rate']),
                        'merchant_rate' => V6FinanceSupport::pct($line['merchant_rate']),
                        'status' => (int)$line['status'],
                    ];
                }
            }
            if ($distUid > 0) {
                $rows = Db::name(self::T_LINE)->where('mer_id', $merId)->where('distributor_uid', $distUid)
                    ->field('line_id,distributor_uid,distributor_name,platform_rate,distributor_rate,merchant_rate,status')
                    ->select()->toArray();
                foreach ((array)$rows as $r) {
                    $out['distributor_lines'][] = [
                        'line_id' => (int)$r['line_id'],
                        'distributor_uid' => (int)$r['distributor_uid'],
                        'distributor_name' => (string)$r['distributor_name'],
                        'platform_rate' => V6FinanceSupport::pct($r['platform_rate']),
                        'distributor_rate' => V6FinanceSupport::pct($r['distributor_rate']),
                        'merchant_rate' => V6FinanceSupport::pct($r['merchant_rate']),
                        'status' => (int)$r['status'],
                    ];
                }
            }
        } catch (\Throwable $e) {
            // 对照态缺失不影响主流程（页面显示 null 即可）
        }
        return $out;
    }

    // ==================================================================
    // 内部：留痕 / 审计 / 工具
    // ==================================================================

    /** 合作线操作留痕（eb_meishida_profit_line_log，append-only；写失败不阻断主流程） */
    private function logLine(int $merId, int $changeId, string $action, array $ctx, array $detail): void
    {
        try {
            $op = $this->operatorOf($ctx);
            $meta = V6WriteSupport::requestMeta();
            Db::name(self::T_LINE_LOG)->insert([
                'mer_id' => $merId,
                'change_id' => $changeId,
                'order_id' => 0,
                'action' => $action,
                'actor_type' => $op['type'] === 'merchant_admin' ? 'merchant' : 'admin',
                'actor_id' => (int)$op['id'],
                'actor_name' => V6WriteSupport::cut((string)$op['name'], 64),
                'actor_role' => V6WriteSupport::cut((string)$op['role'], 64),
                'detail_json' => $this->json($detail),
                'ip' => (string)($meta['ip'] ?? ''),
                'create_time' => V6FinanceSupport::now(),
            ]);
        } catch (\Throwable $e) {
            try {
                Log::warning('[v6profit] line_log fail change=' . $changeId . ': ' . $e->getMessage());
            } catch (\Throwable $ignore) {
            }
        }
    }

    /** 统一审计（eb_msd_operation_log）；$must=true 时失败抛异常回滚事务 */
    private function audit(string $opCode, string $action, array $row, array $ctx, array $extra): void
    {
        $op = $this->operatorOf($ctx);
        $meta = V6WriteSupport::requestMeta();
        $payload = [
            'target' => [
                'type' => 'profit_change',
                'id' => (int)$row['change_id'],
                'sn' => (string)$row['change_no'],
                'merchant_id' => (int)$row['mer_id'],
            ],
            'before' => [
                'status' => $this->statusText((int)($row['status'] ?? 0)),
                'type' => (string)($row['type'] ?? ''),
                'change_no' => (string)($row['change_no'] ?? ''),
            ],
            'after' => array_merge([
                'status' => (string)$this->statusText((int)($row['status'] ?? 0)),
                'type' => (string)($row['type'] ?? ''),
                'mer_id' => (int)($row['mer_id'] ?? 0),
                'target_line_id' => (int)($row['target_line_id'] ?? 0),
                'reason' => (string)($row['reason'] ?? ''),
            ], $extra),
            'module' => 'profit',
            'action' => $action,
            'merchant_id' => (int)($row['mer_id'] ?? 0),
            'remark' => V6WriteSupport::cut((string)($extra['remark'] ?? $row['review_remark'] ?? $row['reason'] ?? ''), 255),
        ];
        $opt = [
            'operator' => [
                'type' => $op['type'] === 'merchant_admin' ? 'merchant_admin' : 'platform_admin',
                'id' => (int)$op['id'],
                'account' => (string)$op['name'],
                'name' => (string)$op['name'],
                'role' => (string)$op['role'],
                'merchant_id' => (int)$op['merchant_id'],
            ],
            'source' => (string)($ctx['scope'] ?? 'platform') === 'merchant' ? 'merchant' : 'platform',
            'ip' => (string)($meta['ip'] ?? ''),
            'ua' => (string)($meta['ua'] ?? ''),
            'request_id' => (string)($meta['request_id'] ?? ''),
            'result' => 1,
        ];
        // 事务内审计必须成功（失败回滚业务写入）
        V6WriteSupport::audit($opCode, $payload, $opt, ['domain' => 'finance', 'module' => 'profit', 'action' => $action], true);
    }

    private function genChangeNo(): string
    {
        for ($i = 0; $i < 3; $i++) {
            $no = 'PC' . date('YmdHis') . str_pad((string)random_int(0, 9999), 4, '0', STR_PAD_LEFT);
            try {
                $exists = Db::name(self::T_CHANGE)->where('change_no', $no)->count();
            } catch (\Throwable $e) {
                $exists = 0;
            }
            if (!$exists) {
                return $no;
            }
        }
        return 'PC' . date('YmdHis') . str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    }

    private function json($v): string
    {
        $s = json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return $s === false ? '{}' : $s;
    }

    private function decode(string $s): array
    {
        if ($s === '') {
            return [];
        }
        $v = json_decode($s, true);
        return is_array($v) ? $v : [];
    }

    private function changeTypeText(string $type): string
    {
        $map = [
            'platform' => '平台发起',
            'distributor_proxy' => '平台代录',
            'distributor_merchant' => '商户发起',
            'rollback_legacy' => '回退旧规则',
        ];
        return $map[$type] ?? $type;
    }

    private function safeSortField(string $orderBy, array $whitelist, string $default): string
    {
        $f = strtolower(trim(explode(' ', $orderBy)[0] ?? ''));
        return in_array($f, $whitelist, true) ? $f : $default;
    }

    private function safeSortDir(string $orderBy): string
    {
        $parts = preg_split('/\s+/', strtolower(trim($orderBy))) ?: [];
        return (($parts[1] ?? 'desc') === 'asc') ? 'asc' : 'desc';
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
