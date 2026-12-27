<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · E 域「平台分润与结算」只读 BFF 服务（W3-be-finance）
// +----------------------------------------------------------------------
// | 覆盖 6 条接口（数据层全部在这里，控制器只做信封与权限）：
// |   ① GET /v6/api/profit/overview      分润总览（本期平台佣金/职人佣金/商户毛利/单量）
// |   ② GET /v6/api/profit/rule/list     分润方案/规则列表（合作线 + 自然单 + 旧规则 + 规则集）
// |   ③ GET /v6/api/profit/settle/list   结算单列表（周结批次 + 待结算快照）
// |   ④ GET /v6/api/profit/bill/list     分润账单（订单级：平台分润佣金/角色分润/商户毛利拆分，含 自然单/联盟内单/历史快照 线别）
// |   ⑤ GET /v6/api/profit/todo/list     待办（规则变更待审/待确认 + 快照待核对 + 提现/结算待审）
// |   ⑥ GET /v6/api/profit/change/list   规则变更记录（合作线变更单 + 规则变更单）
// +----------------------------------------------------------------------
// | 真源（不新造表、不写库、不 DDL）：
// |   eb_meishida_order_profit      分润快照（逐单：实付/成本/毛利/三段佣金/状态/规则模式）
// |   eb_meishida_profit_plan       商户分润方案（mode=new|legacy，base_platform_rate=自然单平台%）
// |   eb_meishida_profit_line       合作线（逐职人：平台/职人/商户三段%）
// |   eb_meishida_profit_line_change 合作线变更单（状态机 0待审..7归档）
// |   eb_meishida_profit_rule(_item) 旧规则（legacy，逐商户 平台/分销员/省合伙人%）
// |   eb_meishida_profit_rule_set / _v2 规则集（P1 默认集：平台段20/渠道段30/商户段剩余）
// |   eb_meishida_profit_rule_change 规则变更流水
// |   eb_meishida_settle_batch      周结批次
// |   eb_financial / eb_meishida_withdraw  提现单（平台待审/待打款待办）
// | 口径：一律以快照为真源；不用 SQL NOW()/UNIX_TIMESTAMP() 参与业务窗口。
// | 缺数据：null + degraded[]，禁止 0 兜底（表存在且确实 0 行 → 真实 0）。
// +----------------------------------------------------------------------

namespace app\common\services\v6\finance;

use think\facade\Db;

class V6ProfitService
{
    private const P = 'eb_';

    /** bill/list 排序白名单 */
    public const BILL_SORT = ['create_time', 'platform_fee', 'distributor_fee', 'merchant_gross', 'settle_amount', 'order_id'];

    /** settle/list 排序白名单 */
    public const SETTLE_SORT = ['batch_id', 'period_start', 'create_time'];

    /** change/list 排序白名单 */
    public const CHANGE_SORT = ['at', 'change_id'];

    /** 后台待办桶（顺序 = 展示顺序；severity 供前端排序） */
    public const TODO_BUCKETS = [
        'rule_change.pending_audit' => ['title' => '分润变更待平台审核', 'severity' => 'high', 'action' => '去审核分润变更单'],
        'rule_change.pending_confirm' => ['title' => '分润变更待品牌确认', 'severity' => 'medium', 'action' => '催办/等待商户确认'],
        'rule_set.pending_audit' => ['title' => '分润规则集待审核', 'severity' => 'medium', 'action' => '去审核规则集'],
        'snapshot.pending_verify' => ['title' => '分润快照待核对', 'severity' => 'high', 'action' => '核对分润快照异常（待核对）'],
        'withdraw.pending_audit' => ['title' => '品牌提现待审核', 'severity' => 'high', 'action' => '去财务审核提现'],
        'withdraw.pending_pay' => ['title' => '分润提现待打款', 'severity' => 'medium', 'action' => '去登记打款'],
    ];

    // ==================================================================
    // ① 分润总览
    // ==================================================================
    public function overview(array $params): array
    {
        $degraded = [];
        $detail = [];

        $period = V6FinanceSupport::parsePeriod($params);
        if (!$period['ok']) {
            return $this->paramError((string)$period['field'], (string)$period['msg']);
        }
        $merId = $this->merFilter($params);
        if ($merId === false) {
            return $this->paramError('mer_id', 'mer_id 非法（须为正整数）');
        }

        $bind = ['from' => $period['from'], 'to' => $period['to']];
        $where = 'WHERE p.create_time BETWEEN :from AND :to';
        $where .= V6FinanceSupport::profitExcludeSql('p.', $bind);
        if ($merId > 0) {
            $where .= ' AND p.mer_id = :mer';
            $bind['mer'] = $merId;
        }

        $data = [
            'scope' => 'platform',
            'mer_id' => $merId > 0 ? $merId : null,
            'period' => [
                'code' => $period['code_period'],
                'label' => $period['label'],
                'from' => $period['from'],
                'to' => $period['to'],
            ],
            'order_count' => null,
            'gmv_cents' => null,
            'gmv' => null,
            'profit_pool_cents' => null,
            'profit_pool' => null,
            'platform_commission_cents' => null,
            'platform_commission' => null,
            'distributor_commission_cents' => null,
            'distributor_commission' => null,
            'merchant_gross_cents' => null,
            'merchant_gross' => null,
            'rate' => ['platform' => null, 'distributor' => null, 'merchant' => null],
            'status_breakdown' => [],
            'rule_mode_breakdown' => [],
            'coverage' => null,
            'pending_verify' => null,
        ];

        // 1) 主聚合（快照三段 + 单量 + 可分配利润）；口径：合计剔除已冲正（status=3），冲正单只在 status_breakdown.reversed 单列
        try {
            $whereActive = $where . ' AND p.status <> 3';
            $sql = 'SELECT COUNT(*) AS order_count,'
                . ' ' . V6FinanceSupport::centsExpr('p.settle_amount') . ' AS gmv_cents,'
                . ' ' . V6FinanceSupport::centsExpr('p.profit_amount') . ' AS pool_cents,'
                . ' ' . V6FinanceSupport::centsExpr('p.platform_fee') . ' AS plat_cents,'
                . ' ' . V6FinanceSupport::centsExpr('p.distributor_fee') . ' AS dist_cents,'
                . ' ' . V6FinanceSupport::centsExpr('p.merchant_gross') . ' AS mer_cents,'
                . ' SUM(CASE WHEN p.pending_verify = 1 THEN 1 ELSE 0 END) AS pending_verify_cnt,'
                . ' ' . V6FinanceSupport::centsExpr('CASE WHEN p.pending_verify = 1 THEN p.merchant_gross ELSE 0 END') . ' AS pending_verify_cents'
                . ' FROM ' . self::P . V6FinanceSupport::T_ORDER_PROFIT . ' p ' . $whereActive;
            $row = Db::query($sql, $bind);
            $row = is_array($row) && isset($row[0]) ? $row[0] : null;
            if ($row === null) {
                $degraded[] = 'profit.overview.aggregate';
                $detail['profit.overview.aggregate'] = '主聚合未返回行';
            } else {
                $cnt = (int)$row['order_count'];
                $data['order_count'] = $cnt;
                $data['gmv_cents'] = (int)$row['gmv_cents'];
                $data['gmv'] = V6FinanceSupport::centsToYuan($data['gmv_cents']);
                $data['profit_pool_cents'] = (int)$row['pool_cents'];
                $data['profit_pool'] = V6FinanceSupport::centsToYuan($data['profit_pool_cents']);
                $data['platform_commission_cents'] = (int)$row['plat_cents'];
                $data['platform_commission'] = V6FinanceSupport::centsToYuan($data['platform_commission_cents']);
                $data['distributor_commission_cents'] = (int)$row['dist_cents'];
                $data['distributor_commission'] = V6FinanceSupport::centsToYuan($data['distributor_commission_cents']);
                $data['merchant_gross_cents'] = (int)$row['mer_cents'];
                $data['merchant_gross'] = V6FinanceSupport::centsToYuan($data['merchant_gross_cents']);
                $data['rate'] = [
                    'platform' => V6FinanceSupport::ratePct($data['platform_commission_cents'], $data['profit_pool_cents']),
                    'distributor' => V6FinanceSupport::ratePct($data['distributor_commission_cents'], $data['profit_pool_cents']),
                    'merchant' => V6FinanceSupport::ratePct($data['merchant_gross_cents'], $data['profit_pool_cents']),
                ];
                if ($cnt > 0 && (int)$data['profit_pool_cents'] <= 0) {
                    // 有单但可分配利润 <=0：比例无法有意义，声明口径缺口而不是返 0%
                    $degraded[] = 'profit.overview.rate_no_base';
                    $detail['profit.overview.rate_no_base'] = '本期可分配利润<=0，比例不返 0，改为 null';
                }
                $data['pending_verify'] = [
                    'count' => (int)$row['pending_verify_cnt'],
                    'merchant_gross_cents' => (int)$row['pending_verify_cents'],
                    'merchant_gross' => V6FinanceSupport::centsToYuan((int)$row['pending_verify_cents']),
                ];
            }
        } catch (\Throwable $e) {
            $degraded[] = 'profit.overview.aggregate';
            $detail['profit.overview.aggregate'] = '分润快照聚合失败（表/列缺失或 SQL 异常）';
        }

        // 2) 状态分桶（1 待结算 / 2 已结算 / 3 已冲正）
        try {
            $sql = 'SELECT p.status AS st, COUNT(*) AS c,'
                . ' ' . V6FinanceSupport::centsExpr('p.platform_fee') . ' AS plat_cents,'
                . ' ' . V6FinanceSupport::centsExpr('p.distributor_fee') . ' AS dist_cents,'
                . ' ' . V6FinanceSupport::centsExpr('p.merchant_gross') . ' AS mer_cents'
                . ' FROM ' . self::P . V6FinanceSupport::T_ORDER_PROFIT . ' p ' . $where
                . ' GROUP BY p.status';
            $rows = Db::query($sql, $bind);
            $buckets = [];
            foreach ([1, 2, 3] as $st) {
                $buckets[$st] = [
                    'status' => $st,
                    'status_text' => V6FinanceSupport::PROFIT_STATUS_TEXT[$st] ?? (string)$st,
                    'count' => 0,
                    'platform_fee_cents' => 0,
                    'platform_fee' => '0.00',
                    'distributor_fee_cents' => 0,
                    'distributor_fee' => '0.00',
                    'merchant_gross_cents' => 0,
                    'merchant_gross' => '0.00',
                ];
            }
            foreach ((array)$rows as $r) {
                $st = (int)$r['st'];
                if (!isset($buckets[$st])) {
                    continue;
                }
                $buckets[$st]['count'] = (int)$r['c'];
                $buckets[$st]['platform_fee_cents'] = (int)$r['plat_cents'];
                $buckets[$st]['platform_fee'] = V6FinanceSupport::centsToYuan((int)$r['plat_cents']);
                $buckets[$st]['distributor_fee_cents'] = (int)$r['dist_cents'];
                $buckets[$st]['distributor_fee'] = V6FinanceSupport::centsToYuan((int)$r['dist_cents']);
                $buckets[$st]['merchant_gross_cents'] = (int)$r['mer_cents'];
                $buckets[$st]['merchant_gross'] = V6FinanceSupport::centsToYuan((int)$r['mer_cents']);
            }
            $data['status_breakdown'] = [
                'pending' => $buckets[1],
                'settled' => $buckets[2],
                'reversed' => $buckets[3],
            ];
        } catch (\Throwable $e) {
            $degraded[] = 'profit.overview.status_breakdown';
            $detail['profit.overview.status_breakdown'] = '状态分桶查询失败';
        }

        // 3) 规则模式分桶（new=合作线 / legacy=旧规则 / 空=V4 前快照）
        try {
            $sql = 'SELECT COALESCE(p.rule_mode, \'\') AS rm, COALESCE(p.profit_line, \'\') AS pl, COUNT(*) AS c,'
                . ' ' . V6FinanceSupport::centsExpr('p.platform_fee') . ' AS plat_cents,'
                . ' ' . V6FinanceSupport::centsExpr('p.merchant_gross') . ' AS mer_cents'
                . ' FROM ' . self::P . V6FinanceSupport::T_ORDER_PROFIT . ' p ' . $whereActive
                . ' GROUP BY COALESCE(p.rule_mode, \'\'), COALESCE(p.profit_line, \'\')';
            $rows = Db::query($sql, $bind);
            // 桶：两线自然单 / 两线联盟内单 / 历史快照（旧 new / legacy / 空合并为「历史快照」口径分桶但保留原键）
            $defs = [
                'lines_natural' => ['rule_mode' => 'lines', 'profit_line' => 'natural', 'rule_mode_text' => '自然单'],
                'lines_alliance' => ['rule_mode' => 'lines', 'profit_line' => 'alliance', 'rule_mode_text' => '联盟内单'],
                'new' => ['rule_mode' => 'new', 'profit_line' => '', 'rule_mode_text' => '历史快照'],
                'legacy' => ['rule_mode' => 'legacy', 'profit_line' => '', 'rule_mode_text' => '历史快照'],
                'unmarked' => ['rule_mode' => null, 'profit_line' => '', 'rule_mode_text' => '历史快照'],
            ];
            $map = [];
            foreach ($defs as $k => $def) {
                $map[$k] = $def + [
                    'count' => 0,
                    'platform_fee_cents' => 0,
                    'platform_fee' => '0.00',
                    'merchant_gross_cents' => 0,
                    'merchant_gross' => '0.00',
                ];
            }
            foreach ((array)$rows as $r) {
                $rm = (string)$r['rm'];
                $pl = (string)$r['pl'];
                if ($rm === 'lines') {
                    $k = $pl === 'alliance' ? 'lines_alliance' : 'lines_natural';
                } elseif ($rm === 'new') {
                    $k = 'new';
                } elseif ($rm === 'legacy') {
                    $k = 'legacy';
                } else {
                    $k = 'unmarked';
                }
                $map[$k]['count'] += (int)$r['c'];
                $map[$k]['platform_fee_cents'] += (int)$r['plat_cents'];
                $map[$k]['merchant_gross_cents'] += (int)$r['mer_cents'];
            }
            foreach ($map as &$bucket) {
                $bucket['platform_fee'] = V6FinanceSupport::centsToYuan($bucket['platform_fee_cents']);
                $bucket['merchant_gross'] = V6FinanceSupport::centsToYuan($bucket['merchant_gross_cents']);
            }
            unset($bucket);
            $data['rule_mode_breakdown'] = $map;
        } catch (\Throwable $e) {
            $degraded[] = 'profit.overview.rule_mode_breakdown';
            $detail['profit.overview.rule_mode_breakdown'] = '规则模式分桶查询失败（rule_mode 列缺失）';
        }

        // 4) 快照覆盖率（本期内已支付订单中有多少已生成分润快照）
        try {
            $cbind = ['from' => $period['from'], 'to' => $period['to']];
            $cw = 'WHERE o.paid = 1 AND o.is_del = 0 AND o.status <> -1 AND o.pay_time BETWEEN :from AND :to';
            $cw .= V6FinanceSupport::orderExcludeSql('o.', $cbind);
            if ($merId > 0) {
                $cw .= ' AND o.mer_id = :mer';
                $cbind['mer'] = $merId;
            }
            $sql = 'SELECT COUNT(*) AS paid_cnt,'
                . ' SUM(CASE WHEN p.id IS NULL THEN 1 ELSE 0 END) AS missing_cnt'
                . ' FROM ' . self::P . V6FinanceSupport::T_ORDER . ' o'
                . ' LEFT JOIN ' . self::P . V6FinanceSupport::T_ORDER_PROFIT . ' p ON p.order_id = o.order_id AND p.is_test = 0'
                . ' ' . $cw;
            $rows = Db::query($sql, $cbind);
            $r = is_array($rows) && isset($rows[0]) ? $rows[0] : null;
            if ($r !== null) {
                $paid = (int)$r['paid_cnt'];
                $missing = (int)$r['missing_cnt'];
                $covered = max(0, $paid - $missing);
                $data['coverage'] = [
                    'window' => 'order.pay_time（与快照 create_time 窗口口径不同，仅作覆盖度参考）',
                    'paid_orders' => $paid,
                    'snapshotted_orders' => $covered,
                    'missing_snapshot_orders' => $missing,
                    'coverage_rate' => $paid > 0 ? round($covered / $paid * 100, 2) : null,
                ];
                if ($missing > 0) {
                    $degraded[] = 'profit.overview.snapshot_missing';
                    $detail['profit.overview.snapshot_missing'] = '本期有 ' . $missing . ' 笔已支付订单尚未生成分润快照（不计入三段佣金合计）';
                }
            }
        } catch (\Throwable $e) {
            $degraded[] = 'profit.overview.coverage';
            $detail['profit.overview.coverage'] = '快照覆盖率查询失败';
        }

        $data['caliber'] = V6FinanceSupport::profitCaliber();
        return $this->ok($data, $degraded, $detail);
    }

    // ==================================================================
    // ② 分润方案 / 规则列表（合作线 + 自然单 + 旧规则 + 规则集）
    // ==================================================================
    public function ruleList(array $params, int $page, int $pageSize): array
    {
        $degraded = [];
        $detail = [];
        $offset = ($page - 1) * $pageSize;

        $merId = $this->merFilter($params);
        if ($merId === false) {
            return $this->paramError('mer_id', 'mer_id 非法（须为正整数）');
        }
        $mode = strtolower(trim((string)($params['mode'] ?? '')));
        if ($mode !== '' && !in_array($mode, ['new', 'legacy'], true)) {
            return $this->paramError('mode', 'mode 仅支持 new / legacy');
        }
        $keyword = trim((string)($params['keyword'] ?? ''));
        if (mb_strlen($keyword) > 64) {
            return $this->paramError('keyword', 'keyword 过长（≤64 字符）');
        }

        $bind = [];
        $where = ' WHERE 1=1';
        if ($merId > 0) {
            $where .= ' AND pl.mer_id = :mer';
            $bind['mer'] = $merId;
        }
        if ($mode !== '') {
            $where .= ' AND pl.mode = :mode';
            $bind['mode'] = $mode;
        }
        if ($keyword !== '') {
            $where .= ' AND (m.mer_name LIKE :kw OR pl.mer_id = :mrid)';
            $bind['kw'] = '%' . $keyword . '%';
            $bind['mrid'] = (int)$keyword;
        }

        $total = 0;
        $rows = [];
        try {
            $t = Db::query('SELECT COUNT(*) AS c FROM ' . self::P . V6FinanceSupport::T_PLAN . ' pl'
                . ' LEFT JOIN ' . self::P . V6FinanceSupport::T_MERCHANT . ' m ON m.mer_id = pl.mer_id' . $where, $bind);
            $total = (int)($t[0]['c'] ?? 0);
            $rows = Db::query('SELECT pl.mer_id, pl.mode, pl.base_platform_rate, pl.legacy_ever, pl.mode_changed_at,'
                . ' pl.effective_change_id, pl.confirmed_at, pl.operator_id, pl.update_time, m.mer_name, m.status AS mer_status, m.is_del AS mer_is_del'
                . ' FROM ' . self::P . V6FinanceSupport::T_PLAN . ' pl'
                . ' LEFT JOIN ' . self::P . V6FinanceSupport::T_MERCHANT . ' m ON m.mer_id = pl.mer_id'
                . $where . ' ORDER BY pl.mer_id ASC LIMIT ' . (int)$offset . ',' . (int)$pageSize, $bind);
        } catch (\Throwable $e) {
            $degraded[] = 'profit.rule.plan_unavailable';
            $detail['profit.rule.plan_unavailable'] = '分润方案表（eb_meishida_profit_plan）不可用，本列表为空态';
            $total = null; // 不可用 ≠ 0 条
            $rows = [];
        }

        $merIds = [];
        foreach ((array)$rows as $r) {
            $merIds[] = (int)$r['mer_id'];
        }
        $merIds = array_values(array_unique(array_filter($merIds)));

        $linesMap = [];
        $stoppedMap = [];
        $pendingMap = [];
        $legacyMap = [];
        $legacyItems = [];
        if ($merIds) {
            $in = implode(',', $merIds);
            // 生效合作线
            try {
                $ls = Db::query('SELECT line_id, mer_id, distributor_uid, distributor_name, platform_rate, distributor_rate,'
                    . ' merchant_rate, status, effective_time, confirmed_at, update_time'
                    . ' FROM ' . self::P . V6FinanceSupport::T_LINE
                    . ' WHERE mer_id IN (' . $in . ') AND status = 1 ORDER BY merchant_rate DESC, line_id ASC');
                foreach ((array)$ls as $l) {
                    $linesMap[(int)$l['mer_id']][] = [
                        'line_id' => (int)$l['line_id'],
                        'distributor_uid' => (int)$l['distributor_uid'],
                        'distributor_name' => V6FinanceSupport::strOrNull($l['distributor_name']),
                        'platform_rate' => V6FinanceSupport::pct($l['platform_rate']),
                        'distributor_rate' => V6FinanceSupport::pct($l['distributor_rate']),
                        'merchant_rate' => V6FinanceSupport::pct($l['merchant_rate']),
                        'status' => 1,
                        'status_text' => '生效',
                        'effective_time' => V6FinanceSupport::ts($l['effective_time']),
                        'confirmed_at' => V6FinanceSupport::ts($l['confirmed_at']),
                    ];
                }
                $st = Db::query('SELECT mer_id, COUNT(*) AS c FROM ' . self::P . V6FinanceSupport::T_LINE
                    . ' WHERE mer_id IN (' . $in . ') AND status = 0 GROUP BY mer_id');
                foreach ((array)$st as $s) {
                    $stoppedMap[(int)$s['mer_id']] = (int)$s['c'];
                }
            } catch (\Throwable $e) {
                $degraded[] = 'profit.rule.line_unavailable';
                $detail['profit.rule.line_unavailable'] = '分润线配置表（历史）不可用，lines 为空态';
            }

            // 进行中的合作线变更单（0 待平台审核 / 1 待商户确认）
            try {
                $cs = Db::query('SELECT change_id, change_no, mer_id, change_type, status, submitted_at, effective_at, reason'
                    . ' FROM ' . self::P . V6FinanceSupport::T_LINE_CHANGE
                    . ' WHERE mer_id IN (' . $in . ') AND status IN (0,1) AND archived = 0'
                    . ' ORDER BY change_id DESC');
                foreach ((array)$cs as $c) {
                    $mid = (int)$c['mer_id'];
                    if (isset($pendingMap[$mid])) {
                        continue;
                    }
                    $pendingMap[$mid] = [
                        'change_id' => (int)$c['change_id'],
                        'change_no' => (string)$c['change_no'],
                        'change_type' => (string)$c['change_type'],
                        'status' => (int)$c['status'],
                        'status_text' => V6FinanceSupport::LINE_CHANGE_STATUS_TEXT[(int)$c['status']] ?? (string)$c['status'],
                        'submitted_at' => V6FinanceSupport::ts($c['submitted_at']),
                        'effective_at' => V6FinanceSupport::ts($c['effective_at']),
                        'reason' => V6FinanceSupport::strOrNull($c['reason']),
                    ];
                }
            } catch (\Throwable $e) {
                $degraded[] = 'profit.rule.pending_change_unavailable';
                $detail['profit.rule.pending_change_unavailable'] = '分润变更单表不可用，pending_change 为空态';
            }

            // 旧规则（legacy）：每商户取版本最高的一条 + 明细
            try {
                $rs = Db::query('SELECT rule_id, mer_id, rule_name, version, status, audit_status, effective_from, effective_to, update_time'
                    . ' FROM ' . self::P . V6FinanceSupport::T_RULE
                    . ' WHERE mer_id IN (' . $in . ') AND is_del = 0 ORDER BY mer_id ASC, version DESC, rule_id DESC');
                $ruleIds = [];
                foreach ((array)$rs as $r) {
                    $mid = (int)$r['mer_id'];
                    if (isset($legacyMap[$mid])) {
                        continue;
                    }
                    $legacyMap[$mid] = [
                        'rule_id' => (int)$r['rule_id'],
                        'rule_name' => (string)$r['rule_name'],
                        'version' => (int)$r['version'],
                        'status' => (int)$r['status'],
                        'status_text' => ((int)$r['status'] === 1) ? '启用' : '停用',
                        'audit_status' => (int)$r['audit_status'],
                        'audit_status_text' => $this->auditText((int)$r['audit_status']),
                        'effective_from' => $this->dateOnly($r['effective_from']),
                        'effective_to' => $this->dateOnly($r['effective_to']),
                        'items' => [],
                    ];
                    $ruleIds[] = (int)$r['rule_id'];
                }
                if ($ruleIds) {
                    $ii = implode(',', array_values(array_unique($ruleIds)));
                    $is = Db::query('SELECT item_id, rule_id, role_key, role_name, rate_type, calc_mode, value'
                        . ' FROM ' . self::P . V6FinanceSupport::T_RULE_ITEM
                        . ' WHERE rule_id IN (' . $ii . ') ORDER BY rule_id ASC, sort ASC, item_id ASC');
                    foreach ((array)$is as $i) {
                        $legacyItems[(int)$i['rule_id']][] = [
                            'role_key' => (string)$i['role_key'],
                            'role_name' => (string)$i['role_name'],
                            'rate_type' => (int)$i['rate_type'],
                            'rate_type_text' => ((int)$i['rate_type'] === 2) ? '定额（元/单）' : '比例（%）',
                            'calc_mode' => (int)$i['calc_mode'],
                            'calc_mode_text' => ((int)$i['calc_mode'] === 2) ? '流水分成' : '利润分成',
                            'value' => V6FinanceSupport::pct($i['value']),
                        ];
                    }
                }
            } catch (\Throwable $e) {
                $degraded[] = 'profit.rule.legacy_unavailable';
                $detail['profit.rule.legacy_unavailable'] = '旧规则表（eb_meishida_profit_rule/_item）不可用，legacy 为空态';
            }
        }

        $list = [];
        foreach ((array)$rows as $r) {
            $mid = (int)$r['mer_id'];
            $base = V6FinanceSupport::pct($r['base_platform_rate']);
            $mode = (string)$r['mode'];
            $naturalMerchant = null;
            if ($base !== null) {
                // 自然单商户毛利% = 100 - 平台%（职人固定 0）
                $naturalMerchant = V6FinanceSupport::pct(100 - (float)$base);
            }
            $legacy = $legacyMap[$mid] ?? null;
            if ($legacy !== null) {
                $legacy['items'] = $legacyItems[$legacy['rule_id']] ?? [];
            }
            $list[] = [
                'mer_id' => $mid,
                'mer_name' => V6FinanceSupport::strOrNull($r['mer_name']),
                'merchant_status' => $this->merchantStatusText(V6FinanceSupport::intOrNull($r['mer_status']), V6FinanceSupport::intOrNull($r['mer_is_del'])),
                'mode' => $mode,
                'mode_text' => V6FinanceSupport::RULE_MODE_TEXT[$mode] ?? $mode,
                'legacy_ever' => (int)$r['legacy_ever'] === 1,
                'base_platform_rate' => $base,
                'mode_changed_at' => V6FinanceSupport::ts($r['mode_changed_at']),
                'confirmed_at' => V6FinanceSupport::ts($r['confirmed_at']),
                'natural' => [
                    'platform_rate' => $base,
                    'distributor_rate' => '0.00',
                    'merchant_rate' => $naturalMerchant,
                    'source' => 'eb_meishida_profit_plan.base_platform_rate（自然单=无职人：平台按基础比例，职人 0，其余归商户）',
                ],
                'lines' => $linesMap[$mid] ?? [],
                'line_count' => count($linesMap[$mid] ?? []),
                'stopped_line_count' => $stoppedMap[$mid] ?? 0,
                'legacy' => $legacy,
                'pending_change' => $pendingMap[$mid] ?? null,
            ];
        }

        // 生效规则集（平台默认，全商户共用一份）
        $activeRuleSet = null;
        $ruleSets = [];
        try {
            $sets = Db::query('SELECT set_id, set_name, scope_type, scope_id, version, priority, status, audit_status,'
                . ' effective_from, effective_to, remark FROM ' . self::P . V6FinanceSupport::T_RULE_SET
                . ' WHERE is_del = 0 ORDER BY priority ASC, version DESC, set_id DESC LIMIT 20');
            $this->ruleSetsFacade($sets, $ruleSets, $activeRuleSet, $degraded, $detail);
        } catch (\Throwable $e) {
            $degraded[] = 'profit.rule.set_unavailable';
            $detail['profit.rule.set_unavailable'] = '规则集表（eb_meishida_profit_rule_set/_v2）不可用';
        }

        $data = V6FinanceSupport::pageEnvelope($list, $total, $page, $pageSize, [
            'natural_baseline' => [
                'platform_rate' => $this->configNumber('profit.segment_platform_default'),
                'platform_rate_min' => $this->configNumber('profit.segment_platform_min'),
                'platform_rate_max' => $this->configNumber('profit.segment_platform_max'),
                'merchant_floor' => $this->configNumber('profit.segment_merchant_floor'),
                'channel_default' => $this->configNumber('profit.segment_channel_default'),
                'note' => '自然单=平台 base_platform_rate%，分销职人 0%，其余归品牌毛利；合作线逐职人单独设定',
            ],
            'active_rule_set' => $activeRuleSet,
            'rule_sets' => $ruleSets,
            'summary' => $this->ruleSummary($list, $total),
            'caliber' => V6FinanceSupport::profitCaliber(),
        ]);
        return $this->ok($data, $degraded, $detail);
    }

    /** 规则集聚合（拆出便于 ruleList 保持可读） */
    private function ruleSetsFacade(array $sets, array &$ruleSets, ?array &$activeRuleSet, array &$degraded, array &$detail): void
    {
        $setIds = [];
        foreach ((array)$sets as $s) {
            $setIds[] = (int)$s['set_id'];
        }
        $itemsMap = [];
        if ($setIds) {
            try {
                $ii = implode(',', array_values(array_unique($setIds)));
                $items = Db::query('SELECT rule_id, rule_scope, set_id, segment, rule_name, subject_type, subject_id,'
                    . ' value_base, calc_type, value, fixed_amount, scope_type, mer_id, priority, status, effective_from'
                    . ' FROM ' . self::P . V6FinanceSupport::T_RULE_V2
                    . ' WHERE set_id IN (' . $ii . ') AND is_del = 0'
                    . ' ORDER BY set_id ASC, FIELD(segment,\'platform\',\'channel\',\'merchant\'), priority ASC, rule_id ASC');
                foreach ((array)$items as $i) {
                    $itemsMap[(int)$i['set_id']][] = [
                        'rule_id' => (int)$i['rule_id'],
                        'segment' => (string)$i['segment'],
                        'segment_text' => $this->segmentText((string)$i['segment']),
                        'rule_name' => (string)$i['rule_name'],
                        'subject_type' => (string)$i['subject_type'],
                        'subject_id' => (string)$i['subject_id'],
                        'value_base' => (string)$i['value_base'],
                        'calc_type' => (string)$i['calc_type'],
                        'value' => V6FinanceSupport::pct($i['value']),
                        'fixed_amount' => ($i['fixed_amount'] === null) ? null : V6FinanceSupport::pct($i['fixed_amount']),
                        'scope_type' => (string)$i['scope_type'],
                        'mer_id' => (int)$i['mer_id'],
                        'status' => (int)$i['status'],
                    ];
                }
            } catch (\Throwable $e) {
                $degraded[] = 'profit.rule.set_items_unavailable';
                $detail['profit.rule.set_items_unavailable'] = '规则集明细（eb_meishida_profit_rule_v2）不可用';
            }
        }
        foreach ((array)$sets as $s) {
            $item = [
                'set_id' => (int)$s['set_id'],
                'set_name' => (string)$s['set_name'],
                'scope_type' => (string)$s['scope_type'],
                'scope_id' => (int)$s['scope_id'],
                'version' => (int)$s['version'],
                'priority' => (int)$s['priority'],
                'status' => (int)$s['status'],
                'status_text' => $this->ruleSetStatusText((int)$s['status']),
                'audit_status' => (int)$s['audit_status'],
                'audit_status_text' => $this->auditText((int)$s['audit_status']),
                'effective_from' => V6FinanceSupport::ts($s['effective_from']),
                'effective_to' => V6FinanceSupport::ts($s['effective_to']),
                'remark' => V6FinanceSupport::strOrNull($s['remark']),
                'items' => $itemsMap[(int)$s['set_id']] ?? [],
                'item_count' => count($itemsMap[(int)$s['set_id']] ?? []),
            ];
            $ruleSets[] = $item;
            if ($activeRuleSet === null && (int)$s['status'] === 1) {
                $activeRuleSet = $item;
            }
        }
    }

    // ==================================================================
    // ③ 结算单列表（周结批次 + 待结算）
    // ==================================================================
    public function settleList(array $params, int $page, int $pageSize): array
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
            if (!preg_match('/^\d+$/', $statusRaw)) {
                return $this->paramError('status', 'status 仅支持数字（1 已完成）或 all');
            }
            $status = (int)$statusRaw;
        }

        $bind = ['from' => substr($period['from'], 0, 10), 'to' => substr($period['to'], 0, 10)];
        // 区间重叠判定：与期间有任何交集即命中
        $where = ' WHERE (b.period_end IS NULL OR b.period_start IS NULL OR (b.period_end >= :from AND b.period_start <= :to))';
        if ($status !== null) {
            $where .= ' AND b.status = :status';
            $bind['status'] = $status;
        }

        $total = 0;
        $rows = [];
        try {
            $t = Db::query('SELECT COUNT(*) AS c FROM ' . self::P . V6FinanceSupport::T_SETTLE_BATCH . ' b' . $where, $bind);
            $total = (int)($t[0]['c'] ?? 0);
            $rows = Db::query('SELECT b.batch_id, b.batch_no, b.period_start, b.period_end, b.commission_count, b.commission_amount,'
                . ' b.refund_count, b.refund_amount, b.region_count, b.region_amount, b.reward_count, b.reward_amount,'
                . ' b.status, b.operator_id, b.create_time'
                . ' FROM ' . self::P . V6FinanceSupport::T_SETTLE_BATCH . ' b' . $where
                . ' ORDER BY b.batch_id DESC LIMIT ' . (int)$offset . ',' . (int)$pageSize, $bind);
        } catch (\Throwable $e) {
            $degraded[] = 'profit.settle.batch_unavailable';
            $detail['profit.settle.batch_unavailable'] = '周结批次表（eb_meishida_settle_batch）不可用，本列表为空态';
            $total = null; // 不可用 ≠ 0 条
            $rows = [];
        }

        $list = [];
        foreach ((array)$rows as $r) {
            $list[] = [
                'batch_id' => (int)$r['batch_id'],
                'batch_no' => (string)$r['batch_no'],
                'period_start' => $this->dateOnly($r['period_start']),
                'period_end' => $this->dateOnly($r['period_end']),
                'commission_count' => (int)$r['commission_count'],
                'commission_amount_cents' => V6FinanceSupport::toCents($r['commission_amount']),
                'commission_amount' => V6FinanceSupport::pct($r['commission_amount']),
                'refund_count' => (int)$r['refund_count'],
                'refund_amount_cents' => V6FinanceSupport::toCents($r['refund_amount']),
                'refund_amount' => V6FinanceSupport::pct($r['refund_amount']),
                'region_count' => (int)$r['region_count'],
                'region_amount_cents' => V6FinanceSupport::toCents($r['region_amount']),
                'region_amount' => V6FinanceSupport::pct($r['region_amount']),
                'reward_count' => (int)$r['reward_count'],
                'reward_amount_cents' => V6FinanceSupport::toCents($r['reward_amount']),
                'reward_amount' => V6FinanceSupport::pct($r['reward_amount']),
                'status' => (int)$r['status'],
                'status_text' => ((int)$r['status'] === 1) ? '已完成' : ('状态' . (int)$r['status']),
                'operator_id' => (int)$r['operator_id'],
                'create_time' => V6FinanceSupport::ts($r['create_time']),
            ];
        }

        // 待结算快照（status=1）：本周结批次的"待办池"
        $pending = null;
        try {
            $bind2 = [];
            $w2 = ' WHERE p.status = 1 AND p.create_time BETWEEN :from AND :to';
            $w2 .= V6FinanceSupport::profitExcludeSql('p.', $bind2);
            $bind2['from'] = $period['from'];
            $bind2['to'] = $period['to'];
            $sql = 'SELECT COUNT(*) AS c,'
                . ' ' . V6FinanceSupport::centsExpr('p.merchant_gross') . ' AS mer_cents,'
                . ' ' . V6FinanceSupport::centsExpr('p.platform_fee') . ' AS plat_cents,'
                . ' MIN(p.create_time) AS oldest'
                . ' FROM ' . self::P . V6FinanceSupport::T_ORDER_PROFIT . ' p' . $w2;
            $rr = Db::query($sql, $bind2);
            $r = is_array($rr) && isset($rr[0]) ? $rr[0] : null;
            if ($r !== null) {
                $pending = [
                    'order_count' => (int)$r['c'],
                    'merchant_gross_cents' => (int)$r['mer_cents'],
                    'merchant_gross' => V6FinanceSupport::centsToYuan((int)$r['mer_cents']),
                    'platform_fee_cents' => (int)$r['plat_cents'],
                    'platform_fee' => V6FinanceSupport::centsToYuan((int)$r['plat_cents']),
                    'oldest_at' => V6FinanceSupport::ts($r['oldest']),
                ];
            }
        } catch (\Throwable $e) {
            $degraded[] = 'profit.settle.pending_unavailable';
            $detail['profit.settle.pending_unavailable'] = '待结算快照汇总失败（分润快照表不可用）';
        }

        $data = V6FinanceSupport::pageEnvelope($list, $total, $page, $pageSize, [
            'period' => ['code' => $period['code_period'], 'label' => $period['label'], 'from' => $period['from'], 'to' => $period['to']],
            'pending' => $pending,
            'note' => '品牌打款结算单没有独立表：本列表为周结批次（eb_meishida_settle_batch）。空表 = 尚未执行周结，属真实空态；待结算金额看 pending（分润快照 status=1）。',
            'caliber' => V6FinanceSupport::profitCaliber(['settle_source' => 'eb_meishida_settle_batch（周结批次）']),
        ]);
        return $this->ok($data, $degraded, $detail);
    }

    // ==================================================================
    // ④ 分润账单（订单级三段拆分）
    // ==================================================================
    public function billList(array $params, int $page, int $pageSize, string $orderBy): array
    {
        $degraded = [];
        $detail = [];
        $offset = ($page - 1) * $pageSize;

        $period = V6FinanceSupport::parsePeriod($params);
        if (!$period['ok']) {
            return $this->paramError((string)$period['field'], (string)$period['msg']);
        }
        $merId = $this->merFilter($params);
        if ($merId === false) {
            return $this->paramError('mer_id', 'mer_id 非法（须为正整数）');
        }
        $statusRaw = strtolower(trim((string)($params['status'] ?? 'all')));
        $statusMap = ['all' => 0, '1' => 1, '2' => 2, '3' => 3, 'pending' => 1, 'settled' => 2, 'reversed' => 3];
        if ($statusRaw === '') {
            $statusRaw = 'all';
        }
        if (!isset($statusMap[$statusRaw])) {
            return $this->paramError('status', 'status 仅支持 all/1/2/3（或 pending/settled/reversed）');
        }
        $status = $statusMap[$statusRaw];
        $ruleMode = strtolower(trim((string)($params['rule_mode'] ?? '')));
        if ($ruleMode !== '' && !in_array($ruleMode, ['new', 'legacy', 'unmarked', 'lines'], true)) {
            return $this->paramError('rule_mode', 'rule_mode 仅支持 lines / new / legacy / unmarked');
        }
        $keyword = trim((string)($params['keyword'] ?? ''));
        if (mb_strlen($keyword) > 64) {
            return $this->paramError('keyword', 'keyword 过长（≤64 字符）');
        }

        $bind = ['from' => $period['from'], 'to' => $period['to']];
        $where = ' WHERE p.create_time BETWEEN :from AND :to';
        $where .= V6FinanceSupport::profitExcludeSql('p.', $bind);
        if ($merId > 0) {
            $where .= ' AND p.mer_id = :mer';
            $bind['mer'] = $merId;
        }
        if ($status > 0) {
            $where .= ' AND p.status = :st';
            $bind['st'] = $status;
        }
        if ($ruleMode === 'unmarked') {
            $where .= ' AND (p.rule_mode IS NULL OR p.rule_mode = \'\')';
        } elseif ($ruleMode !== '') {
            $where .= ' AND p.rule_mode = :rm';
            $bind['rm'] = $ruleMode;
        }
        if ($keyword !== '') {
            if (preg_match('/^\d+$/', $keyword)) {
                $where .= ' AND (p.order_id = :kwid OR o.order_sn LIKE :kw)';
                $bind['kwid'] = (int)$keyword;
                $bind['kw'] = '%' . $keyword . '%';
            } else {
                $where .= ' AND o.order_sn LIKE :kw';
                $bind['kw'] = '%' . $keyword . '%';
            }
        }

        // ===== 2026-12-23 B1 新增筛选（全部走命名绑定，SQL 片段里只有常量列名）=====
        //   状态多选 status[]：与单值 status 互斥（控制器在多选时把 status 置 all）。本表 status 是 1/2/3 扁平枚举。
        $statusList = array_values(array_unique(array_filter(array_map('intval', (array)($params['status_list'] ?? [])), static function ($v) {
            return $v >= 1 && $v <= 3;
        })));
        if ($statusList) {
            $where .= ' AND p.status IN (' . implode(',', $statusList) . ')';
        } elseif ($status === 0) {
            // 口径：默认 all 合计/明细剔除已冲正（status=3）；要查看冲正单请显式 status=3/reversed
            $where .= ' AND p.status <> 3';
        }
        //   订单号精确/模糊（order_sn_like 由控制器并入 keyword；这里另给"只按订单号"的窄口径）
        $snLike = trim((string)($params['order_sn_like'] ?? ''));
        if ($snLike !== '') {
            $bind['osn'] = '%' . str_replace(['%', '_'], ['\%', '\_'], $snLike) . '%';
            $where .= ' AND o.order_sn LIKE :osn';
        }
        //   结算金额 / 平台佣金 区间（列是 decimal 元，与列表展示同口径）
        foreach ([['settle_amount', 'p.settle_amount'], ['platform_fee', 'p.platform_fee'],
                     ['merchant_gross', 'p.merchant_gross']] as [$key, $col]) {
            if (isset($params[$key . '_min']) && $params[$key . '_min'] !== null) {
                $bind[$key . 'min'] = (float)$params[$key . '_min'];
                $where .= ' AND ' . $col . ' >= :' . $key . 'min';
            }
            if (isset($params[$key . '_max']) && $params[$key . '_max'] !== null) {
                $bind[$key . 'max'] = (float)$params[$key . '_max'];
                $where .= ' AND ' . $col . ' <= :' . $key . 'max';
            }
        }
        //   生成时间区间（比 period 更窄的边界；两者是相与关系，语义见 caliber）
        $createdFrom = trim((string)($params['created_from'] ?? ''));
        if ($createdFrom !== '') {
            $bind['cfrom'] = $createdFrom;
            $where .= ' AND p.create_time >= :cfrom';
        }
        $createdTo = trim((string)($params['created_to'] ?? ''));
        if ($createdTo !== '') {
            $bind['cto'] = $createdTo;
            $where .= ' AND p.create_time <= :cto';
        }

        $total = 0;
        $totals = null;
        $rows = [];
        try {
            $base = ' FROM ' . self::P . V6FinanceSupport::T_ORDER_PROFIT . ' p'
                . ' LEFT JOIN ' . self::P . V6FinanceSupport::T_ORDER . ' o ON o.order_id = p.order_id'
                . ' LEFT JOIN ' . self::P . V6FinanceSupport::T_MERCHANT . ' m ON m.mer_id = p.mer_id';
            $t = Db::query('SELECT COUNT(*) AS c' . $base . $where, $bind);
            $total = (int)($t[0]['c'] ?? 0);
            $sum = Db::query('SELECT'
                . ' ' . V6FinanceSupport::centsExpr('p.settle_amount') . ' AS settle_cents,'
                . ' ' . V6FinanceSupport::centsExpr('p.cost_amount') . ' AS cost_cents,'
                . ' ' . V6FinanceSupport::centsExpr('p.profit_amount') . ' AS pool_cents,'
                . ' ' . V6FinanceSupport::centsExpr('p.platform_fee') . ' AS plat_cents,'
                . ' ' . V6FinanceSupport::centsExpr('p.distributor_fee') . ' AS dist_cents,'
                . ' ' . V6FinanceSupport::centsExpr('p.merchant_gross') . ' AS mer_cents'
                . $base . $where, $bind);
            $s = is_array($sum) && isset($sum[0]) ? $sum[0] : null;
            if ($s !== null) {
                $totals = [
                    'order_count' => $total,
                    'settle_amount_cents' => (int)$s['settle_cents'],
                    'settle_amount' => V6FinanceSupport::centsToYuan((int)$s['settle_cents']),
                    'cost_amount_cents' => (int)$s['cost_cents'],
                    'cost_amount' => V6FinanceSupport::centsToYuan((int)$s['cost_cents']),
                    'profit_amount_cents' => (int)$s['pool_cents'],
                    'profit_amount' => V6FinanceSupport::centsToYuan((int)$s['pool_cents']),
                    'platform_fee_cents' => (int)$s['plat_cents'],
                    'platform_fee' => V6FinanceSupport::centsToYuan((int)$s['plat_cents']),
                    'distributor_fee_cents' => (int)$s['dist_cents'],
                    'distributor_fee' => V6FinanceSupport::centsToYuan((int)$s['dist_cents']),
                    'merchant_gross_cents' => (int)$s['mer_cents'],
                    'merchant_gross' => V6FinanceSupport::centsToYuan((int)$s['mer_cents']),
                ];
            }
            $rows = Db::query('SELECT p.id AS profit_id, p.order_id, p.mer_id, p.settle_amount, p.cost_amount, p.profit_amount,'
                . ' p.platform_rate, p.platform_fee, p.distributor_rate, p.distributor_fee, p.merchant_rate, p.merchant_gross,'
                . ' p.rule_mode, p.profit_line, p.line_status, p.status, p.is_test, p.pending_verify, p.pending_verify_reason,'
                . ' p.batch_no, p.distributor_uid, p.distributor_name, p.create_time, p.available_at,'
                . ' o.order_sn, o.pay_time, o.pay_price, o.status AS order_status, m.mer_name'
                . $base . $where . ' ORDER BY p.' . $this->safeSortField($orderBy) . ' ' . $this->safeSortDir($orderBy)
                . ', p.id DESC LIMIT ' . (int)$offset . ',' . (int)$pageSize, $bind);
        } catch (\Throwable $e) {
            $degraded[] = 'profit.bill.unavailable';
            $detail['profit.bill.unavailable'] = '分润账单查询失败（分润快照/订单表不可用），本列表为空态';
            $total = null; // 不可用 ≠ 0 条
            $totals = null;
            $rows = [];
        }

        $list = [];
        foreach ((array)$rows as $r) {
            $pf = V6FinanceSupport::toCents($r['platform_fee']);
            $df = V6FinanceSupport::toCents($r['distributor_fee']);
            $mg = V6FinanceSupport::toCents($r['merchant_gross']);
            $rm = (string)($r['rule_mode'] ?? '');
            $ls = (string)($r['line_status'] ?? '');
            $pl = (string)($r['profit_line'] ?? '');
            $isTwoLine = ($pl === 'natural' || $pl === 'alliance');
            $list[] = [
                'profit_id' => (int)$r['profit_id'],
                'order_id' => (int)$r['order_id'],
                'order_sn' => V6FinanceSupport::strOrNull($r['order_sn']),
                'mer_id' => (int)$r['mer_id'],
                'mer_name' => V6FinanceSupport::strOrNull($r['mer_name']),
                'order_status' => V6FinanceSupport::intOrNull($r['order_status']),
                'paid_at' => V6FinanceSupport::ts($r['pay_time']),
                'order_pay_price' => V6FinanceSupport::pct($r['pay_price']),
                'settle_amount_cents' => V6FinanceSupport::toCents($r['settle_amount']),
                'settle_amount' => V6FinanceSupport::centsToYuan(V6FinanceSupport::toCents($r['settle_amount'])),
                'cost_amount_cents' => V6FinanceSupport::toCents($r['cost_amount']),
                'cost_amount' => V6FinanceSupport::centsToYuan(V6FinanceSupport::toCents($r['cost_amount'])),
                'profit_amount_cents' => V6FinanceSupport::toCents($r['profit_amount']),
                'profit_amount' => V6FinanceSupport::centsToYuan(V6FinanceSupport::toCents($r['profit_amount'])),
                'platform' => [
                    'rate' => V6FinanceSupport::pct($r['platform_rate']),
                    'fee_cents' => $pf,
                    'fee' => V6FinanceSupport::centsToYuan($pf),
                ],
                'distributor' => [
                    'uid' => (int)$r['distributor_uid'],
                    'name' => V6FinanceSupport::strOrNull($r['distributor_name']),
                    'rate' => V6FinanceSupport::pct($r['distributor_rate']),
                    'fee_cents' => $df,
                    'fee' => V6FinanceSupport::centsToYuan($df),
                ],
                'merchant' => [
                    'rate' => V6FinanceSupport::pct($r['merchant_rate']),
                    'gross_cents' => $mg,
                    'gross' => V6FinanceSupport::centsToYuan($mg),
                ],
                'rule_mode' => $rm === '' ? null : $rm,
                'rule_mode_text' => V6FinanceSupport::ruleModeText($rm, $pl),
                'profit_line' => $pl === '' ? null : $pl,
                // fix wave 3 · S3-N6：rule_source 统一为两线线别 / 历史快照（不再输出旧词「合作线 / 旧规则」）
                'rule_source' => $this->ruleSourceOf($rm, $pl),
                // line_status：仅两线新快照输出 natural / alliance；旧快照统一 history（不再透传旧值 natural）
                'line_status' => $isTwoLine ? ($ls === '' ? $pl : $ls) : 'history',
                // 两线口径（fix wave 2 · E1）：旧快照 profit_line=''（历史 20/80 行 line_status 仍为 natural）不得标成「自然单」
                'line_status_text' => $isTwoLine
                    ? (V6FinanceSupport::LINE_STATUS_TEXT[$ls] ?? (V6FinanceSupport::LINE_STATUS_TEXT[$pl] ?? $pl))
                    : '历史快照',
                'status' => (int)$r['status'],
                'status_text' => V6FinanceSupport::PROFIT_STATUS_TEXT[(int)$r['status']] ?? (string)$r['status'],
                'batch_no' => V6FinanceSupport::strOrNull($r['batch_no']),
                'is_test' => (int)$r['is_test'] === 1,
                'pending_verify' => (int)$r['pending_verify'] === 1,
                'pending_verify_reason' => V6FinanceSupport::strOrNull($r['pending_verify_reason']),
                'available_at' => V6FinanceSupport::ts($r['available_at']),
                'snapshot_at' => V6FinanceSupport::ts($r['create_time']),
            ];
        }

        $data = V6FinanceSupport::pageEnvelope($list, $total, $page, $pageSize, [
            'period' => ['code' => $period['code_period'], 'label' => $period['label'], 'from' => $period['from'], 'to' => $period['to']],
            'filters' => [
                'mer_id' => $merId > 0 ? $merId : null,
                'status' => $statusRaw,
                'rule_mode' => $ruleMode === '' ? null : $ruleMode,
                'keyword' => $keyword === '' ? null : $keyword,
                // 2026-12-23 B1：新增筛选的生效回显（供前端 chip 与排障）
                'status_list' => $statusList ?: null,
                'order_sn_like' => $snLike === '' ? null : $snLike,
                'settle_amount_min' => $params['settle_amount_min'] ?? null,
                'settle_amount_max' => $params['settle_amount_max'] ?? null,
                'platform_fee_min' => $params['platform_fee_min'] ?? null,
                'platform_fee_max' => $params['platform_fee_max'] ?? null,
                'merchant_gross_min' => $params['merchant_gross_min'] ?? null,
                'merchant_gross_max' => $params['merchant_gross_max'] ?? null,
                'created_from' => $createdFrom === '' ? null : $createdFrom,
                'created_to' => $createdTo === '' ? null : $createdTo,
            ],
            'totals' => $totals,
            'caliber' => V6FinanceSupport::profitCaliber([
                'bill_source' => 'eb_meishida_order_profit（逐单快照）+ eb_store_order（订单号/支付时间）',
                'rule_mode' => 'lines=两线（按 profit_line 区分 自然单/联盟内单）/ new / legacy / 空=历史快照（unmarked）',
                'keep_identity' => '平台分润佣金 + 角色分润 + 商户毛利（+ 成本 = 可分配利润，逐单可复算）',
            ]),
        ]);
        return $this->ok($data, $degraded, $detail);
    }

    // ==================================================================
    // ⑤ 待办
    // ==================================================================
    public function todoList(array $params): array
    {
        $degraded = [];
        $detail = [];
        $only = trim((string)($params['bucket'] ?? ''));

        $items = [];

        // 1) 合作线变更待平台审核 / 待商户确认
        try {
            $rows = Db::query('SELECT status, COUNT(*) AS c, MIN(submitted_at) AS oldest'
                . ' FROM ' . self::P . V6FinanceSupport::T_LINE_CHANGE
                . ' WHERE status IN (0,1) AND archived = 0 GROUP BY status');
            $map = [];
            foreach ((array)$rows as $r) {
                $map[(int)$r['status']] = ['c' => (int)$r['c'], 'oldest' => $r['oldest']];
            }
            $items[] = $this->todoItem('rule_change.pending_audit', $map[0]['c'] ?? 0, null, $map[0]['oldest'] ?? null);
            $items[] = $this->todoItem('rule_change.pending_confirm', $map[1]['c'] ?? 0, null, $map[1]['oldest'] ?? null);
        } catch (\Throwable $e) {
            $degraded[] = 'profit.todo.rule_change_unavailable';
            $detail['profit.todo.rule_change_unavailable'] = '分润变更单表不可用（认为 0 条不等于"无待办"，此项不参与 total）';
            $items[] = $this->todoUnavailable('rule_change.pending_audit');
            $items[] = $this->todoUnavailable('rule_change.pending_confirm');
        }

        // 2) 规则集 / 旧规则待审核
        try {
            $c1 = (int)Db::query('SELECT COUNT(*) AS c FROM ' . self::P . V6FinanceSupport::T_RULE_SET
                . ' WHERE audit_status = 0 AND is_del = 0')[0]['c'];
            $c2 = (int)Db::query('SELECT COUNT(*) AS c FROM ' . self::P . V6FinanceSupport::T_RULE
                . ' WHERE audit_status = 0 AND is_del = 0')[0]['c'];
            $items[] = $this->todoItem('rule_set.pending_audit', $c1 + $c2, null, null);
        } catch (\Throwable $e) {
            $degraded[] = 'profit.todo.rule_set_unavailable';
            $detail['profit.todo.rule_set_unavailable'] = '规则集/旧规则审核状态不可读';
            $items[] = $this->todoUnavailable('rule_set.pending_audit');
        }

        // 3) 分润快照待核对
        try {
            $r = Db::query('SELECT COUNT(*) AS c,'
                . ' ' . V6FinanceSupport::centsExpr('merchant_gross') . ' AS cents, MIN(create_time) AS oldest'
                . ' FROM ' . self::P . V6FinanceSupport::T_ORDER_PROFIT . ' WHERE pending_verify = 1 AND is_test = 0')[0];
            $items[] = $this->todoItem('snapshot.pending_verify', (int)$r['c'], (int)$r['cents'], $r['oldest'] ?? null);
        } catch (\Throwable $e) {
            $degraded[] = 'profit.todo.snapshot_unavailable';
            $detail['profit.todo.snapshot_unavailable'] = '分润快照待核对字段不可读';
            $items[] = $this->todoUnavailable('snapshot.pending_verify');
        }

        // 4) 商户提现待审核（eb_financial.status=0）
        try {
            $r = Db::query('SELECT COUNT(*) AS c,'
                . ' ' . V6FinanceSupport::centsExpr('extract_money') . ' AS cents, MIN(create_time) AS oldest'
                . ' FROM ' . self::P . V6FinanceSupport::T_FINANCIAL . ' WHERE status = 0 AND is_del = 0 AND type = 0')[0];
            $items[] = $this->todoItem('withdraw.pending_audit', (int)$r['c'], (int)$r['cents'], $r['oldest'] ?? null);
        } catch (\Throwable $e) {
            $degraded[] = 'profit.todo.withdraw_unavailable';
            $detail['profit.todo.withdraw_unavailable'] = '商户提现单表（eb_financial）不可读';
            $items[] = $this->todoUnavailable('withdraw.pending_audit');
        }

        // 5) 分润提现待打款（eb_meishida_withdraw.status=1）
        try {
            $r = Db::query('SELECT COUNT(*) AS c,'
                . ' ' . V6FinanceSupport::centsExpr('net_amount') . ' AS cents, MIN(create_time) AS oldest'
                . ' FROM ' . self::P . V6FinanceSupport::T_WITHDRAW . ' WHERE status = 1')[0];
            $items[] = $this->todoItem('withdraw.pending_pay', (int)$r['c'], (int)$r['cents'], $r['oldest'] ?? null);
        } catch (\Throwable $e) {
            $degraded[] = 'profit.todo.payout_unavailable';
            $detail['profit.todo.withdraw.payout_unavailable'] = '分润提现单表（eb_meishida_withdraw）不可读';
            $items[] = $this->todoUnavailable('withdraw.pending_pay');
        }

        if ($only !== '') {
            $items = array_values(array_filter($items, static function ($it) use ($only) {
                return (string)($it['bucket'] ?? '') === $only;
            }));
            if (!$items) {
                return $this->paramError('bucket', '未识别的待办桶（可选：' . implode(' / ', array_keys(self::TODO_BUCKETS)) . '）');
            }
        }

        $total = 0;
        foreach ($items as $it) {
            if (empty($it['unavailable'])) {
                $total += (int)($it['count'] ?? 0);
            }
        }

        $data = [
            'items' => $items,
            'total_count' => $total,
            'generated_at' => V6FinanceSupport::now(),
            'caliber' => V6FinanceSupport::profitCaliber([
                'todo_source' => '分润变更单 / 规则集旧规则审核状态 / 分润快照待核对 / 商户提现待审 / 分润提现待打款',
                'todo_note' => '单项数据不可读时返回 unavailable=true，不计入 total（不把"读不到"当成 0）',
            ]),
        ];
        return $this->ok($data, $degraded, $detail);
    }

    private function todoItem(string $bucket, int $count, ?int $cents, $oldest): array
    {
        $meta = self::TODO_BUCKETS[$bucket] ?? ['title' => $bucket, 'severity' => 'low', 'action' => ''];
        return [
            'bucket' => $bucket,
            'title' => $meta['title'],
            'severity' => $meta['severity'],
            'action_hint' => $meta['action'],
            'count' => $count,
            'amount_cents' => $cents,
            'amount' => V6FinanceSupport::centsToYuan($cents),
            'oldest_at' => V6FinanceSupport::ts($oldest),
            'unavailable' => false,
        ];
    }

    private function todoUnavailable(string $bucket): array
    {
        $meta = self::TODO_BUCKETS[$bucket] ?? ['title' => $bucket, 'severity' => 'low', 'action' => ''];
        return [
            'bucket' => $bucket,
            'title' => $meta['title'],
            'severity' => $meta['severity'],
            'action_hint' => $meta['action'],
            'count' => null,
            'amount_cents' => null,
            'amount' => null,
            'oldest_at' => null,
            'unavailable' => true,
        ];
    }

    // ==================================================================
    // ⑥ 规则变更记录
    // ==================================================================
    public function changeList(array $params, int $page, int $pageSize, string $orderBy): array
    {
        $degraded = [];
        $detail = [];
        $offset = ($page - 1) * $pageSize;

        $period = V6FinanceSupport::parsePeriod($params);
        if (!$period['ok']) {
            return $this->paramError((string)$period['field'], (string)$period['msg']);
        }
        $merId = $this->merFilter($params);
        if ($merId === false) {
            return $this->paramError('mer_id', 'mer_id 非法（须为正整数）');
        }
        $statusRaw = strtolower(trim((string)($params['status'] ?? '')));
        $status = null;
        if ($statusRaw !== '' && $statusRaw !== 'all') {
            if (!preg_match('/^\d+$/', $statusRaw)) {
                return $this->paramError('status', 'status 仅支持数字（0–7）或 all');
            }
            $status = (int)$statusRaw;
        }
        $source = strtolower(trim((string)($params['source'] ?? '')));
        if ($source !== '' && !in_array($source, ['line', 'rule', 'all'], true)) {
            return $this->paramError('source', 'source 仅支持 line / rule / all');
        }
        if ($source === 'all') {
            $source = '';
        }

        // 两个来源各自用独立绑定前缀（l_ / r_），避免 UNION 子查询同名绑定互相覆盖。
        $unionSql = [];
        $unionBind = [];
        $counts = ['line' => null, 'rule' => null];

        // 合作线变更单（有完整状态机）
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
                $c1 = Db::query('SELECT COUNT(*) AS c FROM ' . self::P . V6FinanceSupport::T_LINE_CHANGE . ' c' . $w, $b);
                $counts['line'] = (int)($c1[0]['c'] ?? 0);
                $unionSql[] = 'SELECT \'line\' AS src, c.change_id AS change_id, c.change_no AS change_no,'
                    . ' c.change_type AS target_type, c.status AS status, c.mer_id AS mer_id, c.mer_name AS mer_name,'
                    . ' c.reason AS reason, c.operator_name AS operator_name, c.operator_role AS operator_role,'
                    . ' c.submitted_at AS at, c.effective_at AS effective_at, c.audited_at AS audited_at,'
                    . ' c.confirmed_at AS confirmed_at, c.archived AS archived, c.source AS origin'
                    . ' FROM ' . self::P . V6FinanceSupport::T_LINE_CHANGE . ' c' . $w;
                $unionBind = array_merge($unionBind, $b);
            } catch (\Throwable $e) {
                $degraded[] = 'profit.change.line_unavailable';
                $detail['profit.change.line_unavailable'] = '合作线变更单表（eb_meishida_profit_line_change）不可用';
                $counts['line'] = null;
            }
        }

        // 规则变更流水（无状态机，只有 action；不受 status 过滤影响）
        if ($source === '' || $source === 'rule') {
            try {
                $b2 = ['r_from' => $period['from'], 'r_to' => $period['to']];
                $w2 = ' WHERE rc.create_time BETWEEN :r_from AND :r_to';
                $c2 = Db::query('SELECT COUNT(*) AS c FROM ' . self::P . V6FinanceSupport::T_RULE_CHANGE . ' rc' . $w2, $b2);
                $counts['rule'] = (int)($c2[0]['c'] ?? 0);
                $unionSql[] = 'SELECT \'rule\' AS src, rc.change_id AS change_id, CONCAT(\'RC\', rc.change_id) AS change_no,'
                    . ' rc.target_type AS target_type, CAST(NULL AS SIGNED) AS status, 0 AS mer_id, \'\' AS mer_name,'
                    . ' rc.reason AS reason, rc.operator_name AS operator_name, \'\' AS operator_role,'
                    . ' rc.create_time AS at, rc.effective_from AS effective_at, NULL AS audited_at,'
                    . ' NULL AS confirmed_at, 0 AS archived, \'\' AS origin'
                    . ' FROM ' . self::P . V6FinanceSupport::T_RULE_CHANGE . ' rc' . $w2;
                $unionBind = array_merge($unionBind, $b2);
            } catch (\Throwable $e) {
                $degraded[] = 'profit.change.rule_unavailable';
                $detail['profit.change.rule_unavailable'] = '规则变更流水表（eb_meishida_profit_rule_change）不可用';
                $counts['rule'] = null;
            }
        }

        if (!$unionSql) {
            // 两条来源都不可用 → 空态 + degraded（total 不返 0 冒充"无记录"）
            $data = V6FinanceSupport::pageEnvelope([], 0, $page, $pageSize, [
                'counts' => $counts,
                'total_available' => false,
                'caliber' => V6FinanceSupport::profitCaliber(),
            ]);
            return $this->ok($data, $degraded, $detail);
        }

        $sortField = $this->safeSortField($orderBy, self::CHANGE_SORT, 'at');
        $sortDir = $this->safeSortDir($orderBy);
        $total = (int)$counts['line'] + (int)$counts['rule'];

        $list = [];
        try {
            $sql = 'SELECT * FROM (' . implode(' UNION ALL ', $unionSql) . ') u ORDER BY u.' . $sortField . ' ' . $sortDir
                . ', u.change_id DESC LIMIT ' . (int)$offset . ',' . (int)$pageSize;
            $rows = Db::query($sql, $unionBind);
            foreach ((array)$rows as $r) {
                $src = (string)$r['src'];
                $st = $r['status'] === null ? null : (int)$r['status'];
                $list[] = [
                    'source' => $src,
                    'source_text' => $src === 'line' ? '合作线变更单' : '规则变更流水',
                    'change_id' => (int)$r['change_id'],
                    'change_no' => V6FinanceSupport::strOrNull($r['change_no']),
                    'target_type' => (string)$r['target_type'],
                    'action_text' => $src === 'rule'
                        ? (V6FinanceSupport::RULE_CHANGE_ACTION_TEXT[(string)$r['target_type']] ?? (string)$r['target_type'])
                        : $this->changeTypeText((string)$r['target_type']),
                    'status' => $st,
                    'status_text' => $st === null
                        ? null
                        : (V6FinanceSupport::LINE_CHANGE_STATUS_TEXT[$st] ?? ('状态' . $st)),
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
                ];
            }
        } catch (\Throwable $e) {
            $degraded[] = 'profit.change.list';
            $detail['profit.change.list'] = '变更记录联查失败';
        }

        $data = V6FinanceSupport::pageEnvelope($list, $total, $page, $pageSize, [
            'period' => ['code' => $period['code_period'], 'label' => $period['label'], 'from' => $period['from'], 'to' => $period['to']],
            'counts' => $counts,
            'total_available' => ($counts['line'] !== null && $counts['rule'] !== null),
            'filters' => [
                'mer_id' => $merId > 0 ? $merId : null,
                'status' => $status,
                'source' => $source === '' ? null : $source,
            ],
            'note' => 'status 过滤只作用于「合作线变更单」（8 态状态机）；「规则变更流水」无状态字段，按 action 记录，不受 status 过滤影响。',
            'caliber' => V6FinanceSupport::profitCaliber([
                'change_source' => 'eb_meishida_profit_line_change（合作线变更单）+ eb_meishida_profit_rule_change（规则变更流水）',
            ]),
        ]);
        return $this->ok($data, $degraded, $detail);
    }

    // ==================================================================
    // 内部工具
    // ==================================================================

    /** mer_id 过滤参数：'' → 0（不过滤）；非法 → false */
    private function merFilter(array $params)
    {
        $raw = $params['mer_id'] ?? '';
        if ($raw === '' || $raw === null) {
            return 0;
        }
        if (!preg_match('/^\d+$/', (string)$raw)) {
            return false;
        }
        $n = (int)$raw;
        return $n > 0 ? $n : false;
    }

    private function ok(array $data, array $degraded, array $detail): array
    {
        return [
            'ok' => true,
            'data' => $data,
            'degraded' => array_values(array_unique($degraded)),
            'degraded_detail' => $detail,
        ];
    }

    private function paramError(string $field, string $msg): array
    {
        return ['ok' => false, 'http' => 400, 'code' => 'PARAM_INVALID', 'msg' => $msg, 'field' => $field];
    }

    private function auditText(int $v): string
    {
        return [0 => '待审核', 1 => '已通过', 2 => '已驳回'][$v] ?? ('状态' . $v);
    }

    private function segmentText(string $segment): string
    {
        return [
            'platform' => '平台段',
            'channel' => '渠道段',
            'merchant' => '商户段',
        ][$segment] ?? $segment;
    }

    private function ruleSetStatusText(int $status): string
    {
        return [0 => '草稿', 1 => '生效', 2 => '停用', 3 => '已归档'][$status] ?? ('状态' . $status);
    }

    private function changeTypeText(string $type): string
    {
        return [
            'platform' => '平台发起变更',
            'distributor_proxy' => '职人代录变更',
            'distributor_merchant' => '商户自助变更',
            'rollback_legacy' => '回退旧规则',
        ][$type] ?? $type;
    }

    private function ruleSourceOf(string $ruleMode, string $profitLine = ''): string
    {
        // fix wave 3 · S3-N6：两线新快照 → 自然单/联盟内单；旧快照（new/legacy/v1/空）统一「历史快照」，不再用旧词
        if ($ruleMode === 'lines' || $profitLine === 'natural' || $profitLine === 'alliance') {
            return $profitLine === 'alliance' ? '联盟内单' : '自然单';
        }
        return '历史快照';
    }

    private function merchantStatusText(?int $status, ?int $isDel): ?string
    {
        if ($status === null && $isDel === null) {
            return null;
        }
        if ($isDel === 1) {
            return '已删除';
        }
        if ($status === 1) {
            return '正常';
        }
        if ($status === 0) {
            return '已停用';
        }
        return null;
    }

    /** 日期列只取日期部分（NULL/全零 → null） */
    private function dateOnly($v): ?string
    {
        if ($v === null) {
            return null;
        }
        $s = substr((string)$v, 0, 10);
        if ($s === '' || $s === '0000-00-00') {
            return null;
        }
        return $this->validDate($s) ? $s : null;
    }

    private function validDate(string $s): bool
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) {
            return false;
        }
        [$y, $m, $d] = array_map('intval', explode('-', $s));
        return checkdate($m, $d, $y);
    }

    /** 配置项数值（commission_config.config_key；缺行/非法 → null，不兜底 0） */
    private function configNumber(string $key): ?string
    {
        try {
            $v = Db::name(V6FinanceSupport::T_COMMISSION_CONFIG)->where('config_key', $key)->value('value');
            if ($v === null || trim((string)$v) === '' || !is_numeric(trim((string)$v))) {
                return null;
            }
            return V6FinanceSupport::pct((float)trim((string)$v));
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function ruleSummary(array $list, int $total): array
    {
        $newCount = 0;
        $legacyCount = 0;
        $lineTotal = 0;
        $pending = 0;
        foreach ($list as $r) {
            if (($r['mode'] ?? '') === 'new') {
                $newCount++;
            } elseif (($r['mode'] ?? '') === 'legacy') {
                $legacyCount++;
            }
            $lineTotal += (int)($r['line_count'] ?? 0);
            if (!empty($r['pending_change'])) {
                $pending++;
            }
        }
        return [
            'merchant_total' => $total,
            'page_new_count' => $newCount,
            'page_legacy_count' => $legacyCount,
            'page_line_total' => $lineTotal,
            'page_pending_change_count' => $pending,
            'note' => '计数为本页统计；merchant_total 为过滤后总品牌数',
        ];
    }

    /** 排序字段白名单校验（SQL 片段只由本方法产出） */
    private function safeSortField(string $orderBy, array $whitelist = self::BILL_SORT, string $default = 'create_time'): string
    {
        $field = trim(explode(' ', $orderBy)[0] ?? '');
        return in_array($field, $whitelist, true) ? $field : $default;
    }

    private function safeSortDir(string $orderBy): string
    {
        return stripos($orderBy, ' asc') !== false ? 'ASC' : 'DESC';
    }

}
