<?php
// +----------------------------------------------------------------------
// | 每食达 P1 · T10：分润 v2 对账与异常告警（只读校验 + 报告 + 告警）
// | 口径（分润P1施工单 T10 / lead 2026-12-14 派工 / 设计 §2.6）：
// |   ① Σ明细(status=1) = order_profit 主行 profit_amount（整数分严格相等）
// |   ② Σ三段(platform/channel/merchant) = G（并与快照 segment_json 逐段互证，含渠道预算余额回商户）
// |   ③ 各角色净额 = 应发 − 冲正：净额(status=1+3) 与「快照规则副本按最新累计退款比例回放」逐主体比对，
// |      并校验冲正记录链（before=原G / current=上一目标净额 / after=round(G×(1−比例))）与冲正行合计
// |   ④ 整数分余数无丢弃：金额分精确、Σ分=G分、冲正后 Σ净分=round(G分×(1−比例))、商户留存承接渠道余额
// | 附加：⑤ 角色账户一致性 Σrole_income_log(status=1) = role_income.income_amount（V-I4）
// |      ⑥ 负净额超阈值 → 告警触发（不计入硬差异）
// | T10-2（2026-12-15 收口）追加只读交叉核对（不改变 ①–⑥ 既有口径，缺省行为向后兼容）：
// |   ⑦ 快照缺失 snapshot_missing：灰度/生效范围内已支付订单无 v2 快照（或仅 legacy 快照）
// |      灰度越界 gray_scope_violation：白名单非空时白名单外商户出现 v2 快照
// |   ⑧ 实付-结算-毛利池 order_pool：订单实付−运费 = 结算金额；G = 结算−SKU成本−成本模块−订单级成本；
// |      快照主行/规则副本/明细段互证；成本明细 vs 快照订单级成本（差异为告警项）
// |   ⑨ 越界钳制 guard_bounds（落库值越界=硬差异）/ guard_clamped（规则比例被钳制/缩放=告警项）/
// |      subject_capped（主体封顶=告警项）
// |   ⑩ 重复冲正 duplicate_reversal：同订单同退款多条冲正记录 / 同原明细同 biz_key 多条冲正行
// |   ⑪ 入账一致性 income_posting（告警项）：已出批次但无入账日志 / 入账净额与快照角色净额不符
// | 告警项（warnings）触发告警但不使对账 FAIL；硬差异（diffs）使 status=fail、退出码 2。
// | 硬约束：本仓储的校验路径**只读**（SELECT/仓储读方法/纯 PHP 计算）；唯一的写路径是
// |   `--db-alert` 显式开启时的 profit_alert 行（默认关闭）与报告/状态文件（runtime），
// |   生产默认不写任何数据库行（对账命令默认仅输出报告 + 可选 webhook 告警）。
// | 不修改 T4–T7 冻结的仓储签名与计算逻辑：回放只调用既有 calculateFromSnapshot()。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\facade\Db;

class ProfitReconRepository
{
    const PROFIT_TABLE = 'meishida_order_profit';
    const ITEM_TABLE = 'meishida_profit_snapshot_item';
    const REVERSAL_TABLE = 'meishida_profit_reversal';
    const ALERT_TABLE = 'meishida_profit_alert';
    const ORDER_TABLE = 'store_order';
    const ROLE_LOG = 'meishida_role_income_log';
    const ROLE_ACCOUNT = 'meishida_role_income';
    const CONFIG_TABLE = 'meishida_commission_config';
    const RULE_SET_TABLE = 'meishida_profit_rule_set';

    const SWITCH_KEY = 'msd_profit_v2_enabled';
    const WEBHOOK_KEY = 'profit_alert_webhook';
    const NEGATIVE_THRESHOLD_KEY = 'profit_alert_negative_threshold';

    const ITEM_VALID = 1;
    const ITEM_REVERSAL = 3;

    const CHECK_ITEMS = 'items_vs_main';          // ① Σ明细 = 主行
    const CHECK_SEGMENT = 'segment_vs_g';         // ② Σ三段 = G
    const CHECK_NET = 'role_net';                 // ③ 各角色净额 = 应发 − 冲正
    const CHECK_CENTS = 'cents_closed';           // ④ 整数分余数无丢弃
    const CHECK_ACCOUNT = 'account_consistency';  // ⑤ 角色账户一致性
    const CHECK_ORPHAN = 'orphan_reversal';       // ③ 子项：冲正行无原始行指向
    const CHECK_REV_CHAIN = 'reversal_chain';     // ③ 子项：冲正记录链
    const CHECK_NEGATIVE = 'negative_net';        // ⑥ 负净额超阈值（告警触发，不计硬差异）
    // T10-2 追加（只读交叉核对）
    const CHECK_SNAPSHOT_MISSING = 'snapshot_missing';      // ⑦ 已支付但无 v2 快照（硬差异）
    const CHECK_GRAY_SCOPE = 'gray_scope_violation';        // ⑦ 灰度白名单外商户出现 v2 快照（硬差异）
    const CHECK_ORDER_POOL = 'order_pool';                  // ⑧ 实付-结算-毛利池交叉（硬差异）
    const CHECK_GUARD = 'guard_bounds';                     // ⑨ 落库段比例/保底/渠道预算越界（硬差异）
    const CHECK_CLAMPED = 'guard_clamped';                  // ⑨ 规则比例被钳制/缩放（告警项）
    const CHECK_CAPPED = 'subject_capped';                  // ⑨ 主体封顶/分组上限（告警项）
    const CHECK_DUP_REVERSAL = 'duplicate_reversal';        // ⑩ 重复冲正（硬差异）
    const CHECK_INCOME = 'income_posting';                  // ⑪ 入账一致性（告警项）
    const CHECK_COST_DRIFT = 'cost_detail_drift';           // ⑧ 成本明细 vs 快照订单级成本（告警项）
    const CHECK_ORDER_MISSING = 'order_missing';            // ⑧ 快照对应订单行缺失（告警项）

    const ORDER_START_KEY = 'profit.engine_order_start';    // 灰度生效起点（date 或 unix ts；0/空=未设）
    const WHITELIST_KEY = 'profit.engine_merchant_whitelist'; // 灰度白名单（JSON 数组）
    const DB_ALERT_HARD = 'recon_diff';                     // 站内告警：硬差异
    const DB_ALERT_WARN = 'recon_warn';                     // 站内告警：告警项（负毛利/钳制/未入账等）

    /** @var MeishidaProfitV2CalcRepository|null */
    private $engine = null;

    // ==================================================================
    // 开关 / 就绪 / 环境
    // ==================================================================

    /** v2 引擎开关（缺行/异常=关闭；与引擎 enabled() 同口径，直读表防 Swoole 缓存） */
    public function enabled(): bool
    {
        try {
            $row = Db::name(self::CONFIG_TABLE)->where('config_key', self::SWITCH_KEY)
                ->where('status', 1)->find();
            if (!$row) return false;
            return (int)$row['value'] === 1;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * v2 对账所需表/列是否就绪（生产 T1 未执行 → false；对账只输出 not_ready，不做任何写）
     * @return array{ready:bool,missing:array,reversal:bool}
     */
    public function tablesReady(): array
    {
        $missing = [];
        $itemTable = $this->realTable(self::ITEM_TABLE);
        $revTable = $this->realTable(self::REVERSAL_TABLE);
        $profitTable = $this->realTable(self::PROFIT_TABLE);
        $tables = [];
        try {
            $rows = Db::query('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() '
                . 'AND TABLE_NAME IN (?,?,?)', [$profitTable, $itemTable, $revTable]);
            foreach ($rows as $r) $tables[(string)$r['TABLE_NAME']] = true;
        } catch (\Throwable $e) {
            return ['ready' => false, 'missing' => ['information_schema'], 'reversal' => false];
        }
        if (!isset($tables[$profitTable])) $missing[] = self::PROFIT_TABLE;
        if (!isset($tables[$itemTable])) $missing[] = self::ITEM_TABLE;
        $cols = [];
        if (!in_array(self::PROFIT_TABLE, $missing, true)) {
            try {
                $rows = Db::query('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() '
                    . 'AND TABLE_NAME = ? AND COLUMN_NAME IN (?,?,?)', [$profitTable, 'calc_version', 'segment_json', 'rule_snapshot_json']);
                foreach ($rows as $r) $cols[(string)$r['COLUMN_NAME']] = true;
            } catch (\Throwable $e) {
                $missing[] = 'order_profit.columns';
            }
        }
        foreach (['calc_version', 'segment_json'] as $c) {
            if (!isset($cols[$c])) $missing[] = 'order_profit.' . $c;
        }
        return [
            'ready' => empty($missing),
            'missing' => $missing,
            'reversal' => isset($tables[$revTable]),
        ];
    }

    /** 当前数据库环境：drill / test / prod（用于告警消息标注） */
    public function envName(): string
    {
        try {
            $rows = Db::query('SELECT DATABASE() AS db');
            $db = (string)($rows[0]['db'] ?? '');
            if ($db === '') return 'unknown';
            if (strpos($db, 'drill') !== false) return 'drill';
            if (strpos($db, 'test') !== false) return 'test';
            return 'prod';
        } catch (\Throwable $e) {
            return 'unknown';
        }
    }

    /** 单值配置读取（缺行返回 default） */
    public function configValue(string $key, $default = null)
    {
        try {
            $row = Db::name(self::CONFIG_TABLE)->where('config_key', $key)->where('status', 1)->find();
            return $row ? $row['value'] : $default;
        } catch (\Throwable $e) {
            return $default;
        }
    }

    // ==================================================================
    // 对账主入口
    // ==================================================================

    /**
     * 执行对账（只读校验）
     * @param array $scope mode=date|range|single / from / to / date / order_id
     * @param array $opt limit / deep(含账户一致性) 等
     * @return array 报告结构（见顶部注释；含 diffs/warnings/stats/checks）
     */
    public function runRecon(array $scope, array $opt = []): array
    {
        $started = microtime(true);
        $mode = (string)($scope['mode'] ?? 'date');
        $limit = max(1, (int)($opt['limit'] ?? 20000));
        $env = (string)($opt['env'] ?? 'auto');
        if ($env === 'auto' || $env === '') $env = $this->envName();

        $report = [
            'status' => 'pass',
            'mode' => $mode,
            'scope' => $scope,
            'env' => $env,
            'enabled' => false,
            'tables_ready' => false,
            'orders' => 0,
            'items' => 0,
            'diffs' => 0,
            'warnings' => 0,
            'diff_rows' => [],
            'warning_rows' => [],
            'checks' => [
                self::CHECK_ITEMS => 0,
                self::CHECK_SEGMENT => 0,
                self::CHECK_NET => 0,
                self::CHECK_CENTS => 0,
                self::CHECK_ACCOUNT => 0,
                self::CHECK_ORPHAN => 0,
                self::CHECK_REV_CHAIN => 0,
                self::CHECK_NEGATIVE => 0,
                self::CHECK_SNAPSHOT_MISSING => 0,
                self::CHECK_GRAY_SCOPE => 0,
                self::CHECK_ORDER_POOL => 0,
                self::CHECK_GUARD => 0,
                self::CHECK_CLAMPED => 0,
                self::CHECK_CAPPED => 0,
                self::CHECK_DUP_REVERSAL => 0,
                self::CHECK_INCOME => 0,
                self::CHECK_COST_DRIFT => 0,
                self::CHECK_ORDER_MISSING => 0,
            ],
            'stats' => [],
            'started_at' => date('Y-m-d H:i:s'),
            'duration_ms' => 0,
            'generated_at' => date('Y-m-d H:i:s'),
            'skip_reason' => '',
        ];

        // ① 开关感知：关闭 → 只读状态输出（退出码 0，由命令层控制）
        $report['enabled'] = $this->enabled();
        if (!$report['enabled']) {
            $report['status'] = 'disabled';
            $report['skip_reason'] = '分润 P1 引擎未启用（配置项 ' . self::SWITCH_KEY
                . '=0/无配置行），v2 未启用，仅做只读检查，未执行对账校验';
            $report['duration_ms'] = $this->elapsed($started);
            return $report;
        }

        // ② 表/列就绪探测（生产 T1 未执行 → not_ready，不报错、不写库）
        $ready = $this->tablesReady();
        $report['tables_ready'] = $ready['ready'];
        if (!$ready['ready']) {
            $report['status'] = 'not_ready';
            $report['skip_reason'] = '分润 v2 对账所需表/列未就绪（' . implode(',', $ready['missing'])
                . '），v2 未部署完成，仅做只读检查';
            $report['duration_ms'] = $this->elapsed($started);
            return $report;
        }
        $reversalReady = (bool)$ready['reversal'];

        // ③ 取对账主行（快照）
        $rows = $this->loadProfitRows($scope, $limit);
        if ($rows === null) {
            // T10-2：单笔模式若订单已支付但缺 v2 快照 → 明确判 FAIL（snapshot_missing），而非笼统 error
            if ($mode === 'single') {
                $miss = $this->checkSingleSnapshotMissing($scope);
                if ($miss !== null) {
                    $report['diff_rows'] = [$miss];
                    $report['diffs'] = 1;
                    $report['checks'][self::CHECK_SNAPSHOT_MISSING] = 1;
                    $report['stats'] = [
                        'order_count' => 0, 'item_count' => 0, 'reversed_orders' => 0,
                        'negative_profit_orders' => 0, 'negative_net_orders' => 0,
                        'g_total' => '0.00', 'net_total' => '0.00',
                        'date_from' => '', 'date_to' => '', 'limit' => $limit, 'truncated' => false,
                        'reversal_table_ready' => $reversalReady,
                        'paid_orders' => 1, 'expected_v2_orders' => 1, 'missing_snapshots' => 1,
                        'out_of_scope_orders' => 0, 'gray_scope_violations' => 0,
                        'max_abs_diff_cents' => 0,
                    ];
                    $report['status'] = 'fail';
                    $report['duration_ms'] = $this->elapsed($started);
                    $report['generated_at'] = date('Y-m-d H:i:s');
                    return $report;
                }
            }
            $report['status'] = 'error';
            $report['skip_reason'] = '未找到订单快照（order_id=' . (int)($scope['order_id'] ?? 0) . '）';
            $report['duration_ms'] = $this->elapsed($started);
            return $report;
        }
        $report['orders'] = count($rows);
        $report['stats'] = [
            'order_count' => count($rows),
            'item_count' => 0,
            'reversed_orders' => 0,
            'negative_profit_orders' => 0,
            'negative_net_orders' => 0,
            'g_total' => '0.00',
            'net_total' => '0.00',
            'date_from' => (string)($scope['from'] ?? ''),
            'date_to' => (string)($scope['to'] ?? ''),
            'limit' => $limit,
            'truncated' => count($rows) >= $limit,
            'reversal_table_ready' => $reversalReady,
            'paid_orders' => 0,
            'expected_v2_orders' => 0,
            'missing_snapshots' => 0,
            'out_of_scope_orders' => 0,
            'gray_scope_violations' => 0,
            'pool_checked' => 0,
            'clamped_orders' => 0,
            'clamped_subjects' => 0,
            'capped_items' => 0,
            'duplicate_reversals' => 0,
            'income_posted_orders' => 0,
            'income_unposted_orders' => 0,
            'cost_detail_drift_orders' => 0,
            'order_missing_orders' => 0,
            'snapshot_missing_from' => '',
            'snapshot_missing_skipped' => '',
        ];

        $diffs = [];
        $warnings = [];
        $checks = $report['checks'];
        $itemCount = 0;
        $gCentsTotal = 0;
        $netCentsTotal = 0;
        $negativeProfitOrders = 0;

        // ④ 分块取明细并聚合（避免 1 万单 rule_snapshot_json 占内存）
        $sums = [];      // pid => [orig,net,rev,seg[platform|channel|merchant],revCount,itemCount,negCents]
        $orderByPid = [];
        foreach ($rows as $row) $orderByPid[(int)$row['id']] = $row;
        foreach (array_chunk(array_keys($orderByPid), 500) as $chunk) {
            $items = Db::name(self::ITEM_TABLE)
                ->whereIn('profit_id', $chunk)
                ->field('profit_id,status,segment,amount')
                ->select()->toArray();
            foreach ($items as $it) {
                $pid = (int)$it['profit_id'];
                if (!isset($sums[$pid])) {
                    $sums[$pid] = ['orig' => 0, 'net' => 0, 'rev' => 0,
                        'seg' => ['platform' => 0, 'channel' => 0, 'merchant' => 0, 'other' => 0],
                        'revCount' => 0, 'itemCount' => 0];
                }
                $c = $this->toCents($it['amount']);
                $st = (int)$it['status'];
                $sums[$pid]['net'] += $c;
                $sums[$pid]['itemCount']++;
                if ($st === self::ITEM_VALID) {
                    $sums[$pid]['orig'] += $c;
                    $segName = (string)$it['segment'];
                    if (!isset($sums[$pid]['seg'][$segName])) $segName = 'other';
                    $sums[$pid]['seg'][$segName] += $c;
                } elseif ($st === self::ITEM_REVERSAL) {
                    $sums[$pid]['rev'] += $c;
                    $sums[$pid]['revCount']++;
                } else {
                    $sums[$pid]['other_status'] = true;
                }
                $itemCount++;
            }
        }
        $report['stats']['item_count'] = $itemCount;
        $report['items'] = $itemCount;

        // ⑤ 逐单四项硬校验（①②④ + 负毛利统计）
        foreach ($orderByPid as $pid => $row) {
            $orderId = (int)$row['order_id'];
            $gCents = $this->toCents($row['profit_amount']);
            $gCentsTotal += $gCents;
            $sum = $sums[$pid] ?? ['orig' => 0, 'net' => 0, 'rev' => 0,
                'seg' => ['platform' => 0, 'channel' => 0, 'merchant' => 0, 'other' => 0],
                'revCount' => 0, 'itemCount' => 0];
            $netCents = $sum['net'];
            $netCentsTotal += $netCents;
            if ($gCents < 0) $negativeProfitOrders++;

            // ① Σ明细(status=1) = 主行金额（整数分）
            if ($sum['orig'] !== $gCents) {
                $diffs[] = $this->diff($orderId, self::CHECK_ITEMS,
                    $this->fmtCents($gCents), $this->fmtCents($sum['orig']),
                    $this->fmtCents($sum['orig'] - $gCents),
                    'Σ明细行(status=1) 与 order_profit.profit_amount 不相等（整数分差异 ' . ($sum['orig'] - $gCents) . ' 分）');
                $checks[self::CHECK_ITEMS]++;
            }

            // ② Σ三段 = G（明细按段求和 + 快照 segment_json 逐段互证）
            $segCheck = $this->checkSegment($row, $sum['seg'], $gCents, $diffs);
            if ($segCheck) $checks[self::CHECK_SEGMENT]++;

            // ④ 整数分余数无丢弃（金额分精确 + 分段分精确 + 未识别的 status）
            $centsCheck = false;
            if ($sum['itemCount'] > 0 && !$this->isCentsExact($row['profit_amount'])) {
                $diffs[] = $this->diff($orderId, self::CHECK_CENTS,
                    '整数分', '非整数分', '', 'profit_amount 不是整数分（' . $row['profit_amount'] . '）');
                $centsCheck = true;
            }
            if (!empty($sum['other_status'])) {
                $diffs[] = $this->diff($orderId, self::CHECK_CENTS,
                    'status∈{1,3}', '存在其他 status', '', '明细行 status 非 1(有效)/3(冲正)，无法判定闭合');
                $centsCheck = true;
            }
            if ($sum['itemCount'] > 0 && $sum['seg']['other'] !== 0) {
                $diffs[] = $this->diff($orderId, self::CHECK_CENTS,
                    'seg∈{platform,channel,merchant}', $this->fmtCents($sum['seg']['other']), '',
                    '存在未识别分段的明细金额，整数分余数可能被丢弃');
                $centsCheck = true;
            }
            if ($centsCheck) $checks[self::CHECK_CENTS]++;

            // ⑥ 负毛利单（告警触发，不计硬差异）
            if ($gCents < 0) {
                $warnings[] = $this->warning($orderId, self::CHECK_NEGATIVE, 'negative_profit',
                    '负毛利单：G=' . $this->fmtCents($gCents) . '（角色分配记 0，商户承担）');
                $checks[self::CHECK_NEGATIVE]++;
            }

            // 负净额超阈值（在冲正单的主体聚合里判定；这里先记录候选）
            $sums[$pid]['gCents'] = $gCents;
        }
        $report['stats']['negative_profit_orders'] = $negativeProfitOrders;
        $report['stats']['g_total'] = $this->fmtCents($gCentsTotal);
        $report['stats']['net_total'] = $this->fmtCents($netCentsTotal);

        // ⑥ 冲正单：③ 各角色净额 = 应发 − 冲正（回放目标逐主体比对）+ 冲正记录链 + 冲正行合计
        $reversedPids = [];
        foreach ($sums as $pid => $s) if ((int)($s['revCount'] ?? 0) > 0) $reversedPids[] = $pid;
        $report['stats']['reversed_orders'] = count($reversedPids);

        if ($reversedPids && $reversalReady) {
            $revCheck = $this->checkReversals($reversedPids, $orderByPid, $sums, $diffs, $warnings);
            $checks[self::CHECK_NET] += $revCheck['net'];
            $checks[self::CHECK_ORPHAN] += $revCheck['orphan'];
            $checks[self::CHECK_REV_CHAIN] += $revCheck['chain'];
            $checks[self::CHECK_CENTS] += $revCheck['cents'];
            $checks[self::CHECK_NEGATIVE] += $revCheck['negative'];
            $report['stats']['negative_net_orders'] = $revCheck['negative_orders'];
        } elseif ($reversedPids && !$reversalReady) {
            $diffs[] = $this->diff((int)($orderByPid[$reversedPids[0]]['order_id'] ?? 0), self::CHECK_REV_CHAIN,
                '冲正表就绪', '缺失', '', '存在冲正行但冲正记录表 eb_meishida_profit_reversal 不存在');
            $checks[self::CHECK_REV_CHAIN]++;
        }

        // ⑦ 附加：角色账户一致性（V-I4）
        $acct = $this->checkAccountConsistency($diffs);
        $checks[self::CHECK_ACCOUNT] += $acct;

        // ⑦′ T10-2 追加只读交叉核对：快照缺失/灰度越界/实付-结算-毛利池/越界钳制/重复冲正/入账一致性
        $cross = $this->crossCheck($scope, $orderByPid, $sums, $reversalReady, $diffs, $warnings);
        foreach ($cross['checks'] as $k => $v) {
            if (isset($checks[$k])) $checks[$k] += (int)$v;
        }
        foreach ($cross['stats'] as $k => $v) {
            $report['stats'][$k] = $v;
        }

        // ⑧ 汇总
        $report['diff_rows'] = $diffs;
        $report['warning_rows'] = $warnings;
        $report['diffs'] = count($diffs);
        $report['warnings'] = count($warnings);
        $report['checks'] = $checks;
        $report['stats']['max_abs_diff_cents'] = $this->maxAbsDiffCents($diffs);
        $report['status'] = $report['diffs'] > 0 ? 'fail' : ($report['warnings'] > 0 ? 'warn' : 'pass');
        $report['duration_ms'] = $this->elapsed($started);
        $report['generated_at'] = date('Y-m-d H:i:s');
        return $report;
    }

    // ==================================================================
    // 单笔 / 区间取数
    // ==================================================================

    /** @return array|null null=指定单未找到快照 */
    private function loadProfitRows(array $scope, int $limit): ?array
    {
        $field = 'id,order_id,mer_id,profit_amount,segment_json,status,calc_version,create_time,rule_set_id,rule_set_version';
        $mode = (string)($scope['mode'] ?? 'date');
        if ($mode === 'single') {
            $orderId = (int)($scope['order_id'] ?? 0);
            if ($orderId <= 0) return null;
            $row = Db::name(self::PROFIT_TABLE)->where('order_id', $orderId)
                ->where('calc_version', MeishidaProfitV2CalcRepository::CALC_VERSION)
                ->field($field)->order('id asc')->find();
            return $row ? [$row] : null;
        }
        $from = (string)($scope['from'] ?? date('Y-m-d'));
        $to = (string)($scope['to'] ?? $from);
        $query = Db::name(self::PROFIT_TABLE)
            ->where('calc_version', MeishidaProfitV2CalcRepository::CALC_VERSION)
            ->where('create_time', '>=', $from . ' 00:00:00')
            ->where('create_time', '<=', $to . ' 23:59:59');
        if (!empty($scope['mer_id'])) $query->where('mer_id', (int)$scope['mer_id']);
        return $query->field($field)->order('id asc')->limit($limit)->select()->toArray();
    }

    // ==================================================================
    // ② Σ三段 = G
    // ==================================================================

    /**
     * @return bool 是否产生差异
     */
    private function checkSegment(array $row, array $segCents, int $gCents, array &$diffs): bool
    {
        $orderId = (int)$row['order_id'];
        $flag = 0;
        $json = json_decode((string)($row['segment_json'] ?? ''), true);
        if (!is_array($json)) {
            $diffs[] = $this->diff($orderId, self::CHECK_SEGMENT, 'segment_json 合法', '缺失/非法', '', '快照 segment_json 缺失或非法，无法校验三段');
            return true;
        }
        $p = $this->toCents($json['platform'] ?? 0);
        $cb = $this->toCents($json['channel_budget'] ?? 0);
        $ca = $this->toCents($json['channel_actual'] ?? 0);
        $mg = $this->toCents($json['merchant_gross'] ?? 0);
        $ms = $this->toCents($json['merchant_staff'] ?? 0);
        $mr = $this->toCents($json['merchant_retain'] ?? 0);
        $left = $this->toCents($json['leftover'] ?? 0);

        // 2.1 明细按段求和 vs segment_json 记录
        foreach ([[self::SEG_PLATFORM, $p, 'platform'], [self::SEG_CHANNEL, $ca, 'channel_actual'],
                     [self::SEG_MERCHANT, $ms + $mr, 'merchant_staff+merchant_retain']] as $one) {
            $actual = (int)($segCents[$one[0]] ?? 0);
            if ($actual !== $one[1]) {
                $diffs[] = $this->diff($orderId, self::CHECK_SEGMENT,
                    $this->fmtCents($one[1]), $this->fmtCents($actual), $this->fmtCents($actual - $one[1]),
                    '明细按段求和 ≠ segment_json.' . $one[2]);
                $flag = 1;
            }
        }
        // 2.2 Σ三段 = G（platform + channel_actual + merchant_gross）
        if ($p + $ca + $mg !== $gCents) {
            $diffs[] = $this->diff($orderId, self::CHECK_SEGMENT,
                $this->fmtCents($gCents), $this->fmtCents($p + $ca + $mg),
                $this->fmtCents($p + $ca + $mg - $gCents), 'Σ三段(platform+channel_actual+merchant_gross) ≠ G');
            $flag = 1;
        }
        // 2.3 商户毛利 = G − platform − channel_actual（渠道未发完余额回商户段）
        if ($mg !== $gCents - $p - $ca) {
            $diffs[] = $this->diff($orderId, self::CHECK_SEGMENT,
                $this->fmtCents($gCents - $p - $ca), $this->fmtCents($mg),
                $this->fmtCents($mg - ($gCents - $p - $ca)), 'merchant_gross ≠ G − platform − channel_actual（余额未回商户段）');
            $flag = 1;
        }
        // 2.4 渠道预算/余额口径
        $wantLeft = max(0, $cb - $ca);
        if ($left !== $wantLeft) {
            $diffs[] = $this->diff($orderId, self::CHECK_SEGMENT,
                $this->fmtCents($wantLeft), $this->fmtCents($left),
                $this->fmtCents($left - $wantLeft), 'leftover ≠ max(0, channel_budget − channel_actual)');
            $flag = 1;
        }
        // 2.5 merchant_gross = merchant_staff + merchant_retain
        if ($mg !== $ms + $mr) {
            $diffs[] = $this->diff($orderId, self::CHECK_SEGMENT,
                $this->fmtCents($ms + $mr), $this->fmtCents($mg),
                $this->fmtCents($mg - $ms - $mr), 'merchant_gross ≠ merchant_staff + merchant_retain');
            $flag = 1;
        }
        // 2.6 完整分段求和 = G（兜底，防其它分段被丢弃）
        $segTotal = (int)($segCents[self::SEG_PLATFORM] ?? 0) + (int)($segCents[self::SEG_CHANNEL] ?? 0)
            + (int)($segCents[self::SEG_MERCHANT] ?? 0);
        if ($segTotal !== $gCents) {
            $diffs[] = $this->diff($orderId, self::CHECK_SEGMENT,
                $this->fmtCents($gCents), $this->fmtCents($segTotal),
                $this->fmtCents($segTotal - $gCents), '明细三段合计 ≠ G（存在未入段/丢弃金额）');
            $flag = 1;
        }
        return (bool)$flag;
    }

    // ==================================================================
    // ③ 各角色净额 = 应发 − 冲正 + 冲正记录链 + 冲正行合计
    // ==================================================================

    /**
     * @return array{net:int,orphan:int,chain:int,cents:int,negative:int,negative_orders:int}
     */
    private function checkReversals(array $pids, array $orderByPid, array $sums, array &$diffs, array &$warnings): array
    {
        $out = ['net' => 0, 'orphan' => 0, 'chain' => 0, 'cents' => 0, 'negative' => 0, 'negative_orders' => 0];
        $threshold = (int)round((float)$this->configValue(self::NEGATIVE_THRESHOLD_KEY, 0.01) * 100);
        if ($threshold < 0) $threshold = 1;

        // 逐主体净额（status 1+3）与冲正行按 biz_key 合计；并校验冲正行指向的原行存在
        $subjectRows = [];
        $bizRows = [];
        foreach (array_chunk($pids, 500) as $chunk) {
            $rows = Db::name(self::ITEM_TABLE)->whereIn('profit_id', $chunk)
                ->field('profit_id,item_id,status,segment,subject_type,subject_id,role_key,role_name,reversal_of,biz_key,amount')
                ->order('item_id asc')->select()->toArray();
            $validIds = [];
            $revRows = [];
            foreach ($rows as $r) {
                $pid = (int)$r['profit_id'];
                $key = $this->itemKey($r);
                if (!isset($subjectRows[$pid]['net'][$key])) {
                    $subjectRows[$pid]['net'][$key] = 0;
                    $subjectRows[$pid]['orig'][$key] = 0;
                }
                $subjectRows[$pid]['net'][$key] += $this->toCents($r['amount']);
                if ((int)$r['status'] === self::ITEM_VALID) {
                    $subjectRows[$pid]['orig'][$key] += $this->toCents($r['amount']);
                    $validIds[$pid][(int)$r['item_id']] = true;
                } elseif ((int)$r['status'] === self::ITEM_REVERSAL) {
                    $revRows[] = $r;
                    $bk = (string)$r['biz_key'];
                    $bizRows[$pid][$bk] = ($bizRows[$pid][$bk] ?? 0) + $this->toCents($r['amount']);
                }
            }
            // 冲正行必须指向存在的原明细行（孤儿冲正 = 净额口径不可信）
            foreach ($revRows as $r) {
                $pid = (int)$r['profit_id'];
                $orig = (int)$r['reversal_of'];
                $orderId = (int)($orderByPid[$pid]['order_id'] ?? 0);
                if ($orig <= 0) {
                    $diffs[] = $this->diff($orderId, self::CHECK_ORPHAN,
                        'reversal_of>0', '0', '', '冲正行未指向原明细行（reversal_of=0）');
                    $out['orphan']++;
                } elseif (!isset($validIds[$pid][$orig])) {
                    $diffs[] = $this->diff($orderId, self::CHECK_ORPHAN,
                        '指向存在的原明细', 'item_id=' . $orig . ' 不存在', '', '冲正行 reversal_of 指向的原明细行不存在');
                    $out['orphan']++;
                }
            }
        }

        // 冲正记录（按订单）
        $orderIds = [];
        foreach ($pids as $pid) $orderIds[] = (int)($orderByPid[$pid]['order_id'] ?? 0);
        $records = [];
        foreach (array_chunk($orderIds, 500) as $chunk) {
            $rows = Db::name(self::REVERSAL_TABLE)->whereIn('order_id', $chunk)
                ->order('id asc')->select()->toArray();
            foreach ($rows as $r) $records[(int)$r['order_id']][] = $r;
        }

        $engine = $this->engine();
        foreach ($pids as $pid) {
            $row = $orderByPid[$pid];
            $orderId = (int)$row['order_id'];
            $gCents = (int)($sums[$pid]['gCents'] ?? $this->toCents($row['profit_amount']));
            $net = $subjectRows[$pid]['net'] ?? [];
            $recs = $records[$orderId] ?? [];

            // 无冲正记录的冲正行 → 差异
            if (empty($recs)) {
                $diffs[] = $this->diff($orderId, self::CHECK_REV_CHAIN,
                    '冲正记录存在', '缺失', '', '存在冲正行但无 eb_meishida_profit_reversal 冲正记录');
                $out['chain']++;
                continue;
            }
            $last = end($recs);
            $ratio = (float)$last['refund_ratio'];

            // 3.1 冲正记录链：before=原G / current=上一目标 / after=round(G×(1−累计比例)) 单调
            $prevTarget = $gCents;
            foreach ($recs as $i => $rec) {
                $expAfter = ((float)$rec['refund_ratio'] >= 0.999999) ? 0
                    : (int)round($gCents * (1 - (float)$rec['refund_ratio']));
                $gotBefore = $this->toCents($rec['before_profit']);
                $gotAfter = $this->toCents($rec['after_profit']);
                $gotCurrent = $this->toCents($rec['current_net_profit']);
                if ($gotBefore !== $gCents) {
                    $diffs[] = $this->diff($orderId, self::CHECK_REV_CHAIN, $this->fmtCents($gCents), $this->fmtCents($gotBefore),
                        $this->fmtCents($gotBefore - $gCents), '冲正记录#' . ($i + 1) . ' before_profit ≠ 原快照 G');
                    $out['chain']++;
                }
                if ($gotCurrent !== $prevTarget) {
                    $diffs[] = $this->diff($orderId, self::CHECK_REV_CHAIN, $this->fmtCents($prevTarget), $this->fmtCents($gotCurrent),
                        $this->fmtCents($gotCurrent - $prevTarget), '冲正记录#' . ($i + 1) . ' current_net_profit ≠ 上一目标净额（链条断裂）');
                    $out['chain']++;
                }
                if ($gotAfter !== $expAfter) {
                    $diffs[] = $this->diff($orderId, self::CHECK_REV_CHAIN, $this->fmtCents($expAfter), $this->fmtCents($gotAfter),
                        $this->fmtCents($gotAfter - $expAfter), '冲正记录#' . ($i + 1) . ' after_profit ≠ round(G×(1−累计比例))');
                    $out['chain']++;
                }
                // 3.2 冲正记录总冲正 vs 冲正行合计（按 biz_key）
                $bizKey = 'r:' . $orderId . ':' . (int)$rec['refund_order_id'];
                $itemSum = (int)($bizRows[$pid][$bizKey] ?? 0);
                $wantTotal = $gotAfter - $gotCurrent;
                if ($itemSum !== $wantTotal) {
                    $diffs[] = $this->diff($orderId, self::CHECK_REV_CHAIN, $this->fmtCents($wantTotal), $this->fmtCents($itemSum),
                        $this->fmtCents($itemSum - $wantTotal), '冲正记录#' . ($i + 1) . ' total_reversal ≠ 该笔冲正行合计（biz_key=' . $bizKey . '）');
                    $out['chain']++;
                }
                $prevTarget = $gotAfter;
            }

            // 3.3 目标净额（最后一个冲正记录 after_profit）→ 用快照规则副本回放，逐主体比对净额
            $targetCents = $this->toCents($last['after_profit']);
            $expectTarget = ((float)$last['refund_ratio'] >= 0.999999) ? 0
                : (int)round($gCents * (1 - (float)$last['refund_ratio']));
            $netTotal = 0;
            foreach ($net as $c) $netTotal += $c;
            if ($netTotal !== $expectTarget) {
                $diffs[] = $this->diff($orderId, self::CHECK_NET, $this->fmtCents($expectTarget), $this->fmtCents($netTotal),
                    $this->fmtCents($netTotal - $expectTarget), 'Σ角色净额 ≠ round(G×(1−冲正比例))（应发−冲正未闭合）');
                $out['net']++;
            }
            if ($targetCents !== $expectTarget) {
                $diffs[] = $this->diff($orderId, self::CHECK_CENTS, $this->fmtCents($expectTarget), $this->fmtCents($targetCents),
                    $this->fmtCents($targetCents - $expectTarget), '冲正记录 after_profit ≠ 整数分目标（余数被丢弃）');
                $out['cents']++;
            }
            $snap = $this->loadRuleSnapshot($pid);
            if (!$snap) {
                $diffs[] = $this->diff($orderId, self::CHECK_NET, 'rule_snapshot_json 可用', '缺失', '', '快照规则副本缺失，无法回放校验角色净额');
                $out['net']++;
            } else {
                try {
                    $snapshot = json_decode($snap, true);
                    if (!is_array($snapshot)) throw new \RuntimeException('json 解析失败');
                    $snapshot['profit_cents'] = $targetCents;
                    $replay = $engine->calculateFromSnapshot($snapshot);
                    $want = [];
                    foreach ((array)$replay['items'] as $it) {
                        $key = $this->itemKey($it);
                        $want[$key] = ($want[$key] ?? 0) + $this->toCents($it['amount']);
                    }
                    // 逐主体：净额 vs 回放目标
                    $keys = array_unique(array_merge(array_keys($net), array_keys($want)));
                    foreach ($keys as $key) {
                        $got = (int)($net[$key] ?? 0);
                        $exp = (int)($want[$key] ?? 0);
                        if ($got !== $exp) {
                            $diffs[] = $this->diff($orderId, self::CHECK_NET, $this->fmtCents($exp), $this->fmtCents($got),
                                $this->fmtCents($got - $exp), '角色净额不符（应发−冲正）：主体 ' . $key);
                            $out['net']++;
                        }
                    }
                } catch (\Throwable $e) {
                    $diffs[] = $this->diff($orderId, self::CHECK_NET, '回放成功', '异常', '',
                        '按快照规则回放失败：' . mb_substr($e->getMessage(), 0, 120));
                    $out['net']++;
                }
            }

            // 3.4 负净额超阈值（告警触发，不计硬差异）
            foreach ($net as $key => $c) {
                if ($c < -$threshold) {
                    $warnings[] = $this->warning($orderId, self::CHECK_NEGATIVE, 'negative_net',
                        '角色净额为负且超阈值：主体 ' . $key . ' 净额 ' . $this->fmtCents($c)
                        . '（阈值 -' . $this->fmtCents($threshold) . '）');
                    $out['negative']++;
                    $out['negative_orders']++;
                }
            }
        }
        return $out;
    }

    /** 快照规则副本（仅冲正单按需读取，避免 1 万单大字段占内存） */
    private function loadRuleSnapshot(int $pid): string
    {
        try {
            return (string)Db::name(self::PROFIT_TABLE)->where('id', $pid)->value('rule_snapshot_json');
        } catch (\Throwable $e) {
            return '';
        }
    }

    // ==================================================================
    // ⑤ 角色账户一致性（Σ已入账日志 = 账户余额）
    // ==================================================================

    private function checkAccountConsistency(array &$diffs): int
    {
        $flag = 0;
        try {
            $logs = Db::name(self::ROLE_LOG)->where('status', 1)
                ->field('uid,role_key,SUM(amount) AS s')->group('uid,role_key')->select()->toArray();
            $accounts = Db::name(self::ROLE_ACCOUNT)->field('uid,role_key,income_amount')->select()->toArray();
        } catch (\Throwable $e) {
            return 0;   // 账户表未就绪：跳过（不影响主对账）
        }
        $map = [];
        foreach ($accounts as $a) $map[(int)$a['uid'] . '|' . (string)$a['role_key']] = $this->toCents($a['income_amount']);
        foreach ($logs as $lg) {
            $key = (int)$lg['uid'] . '|' . (string)$lg['role_key'];
            $want = $this->toCents($lg['s']);
            $got = (int)($map[$key] ?? 0);
            if ($want !== $got) {
                $diffs[] = $this->diff(0, self::CHECK_ACCOUNT, $this->fmtCents($want), $this->fmtCents($got),
                    $this->fmtCents($got - $want),
                    '角色账户一致性：uid=' . (int)$lg['uid'] . ' role=' . (string)$lg['role_key']
                    . ' Σrole_income_log(status=1) ≠ role_income.income_amount');
                $flag++;
            }
        }
        return $flag;
    }

    // ==================================================================
    // T10-2 只读交叉核对（快照缺失/灰度越界/实付-结算-毛利池/越界钳制/重复冲正/入账一致性）
    // ==================================================================

    /**
     * 交叉核对入口（只读）
     * @return array{checks:array,stats:array}
     */
    private function crossCheck(array $scope, array $orderByPid, array $sums, bool $reversalReady, array &$diffs, array &$warnings): array
    {
        $checks = [
            self::CHECK_SNAPSHOT_MISSING => 0,
            self::CHECK_GRAY_SCOPE => 0,
            self::CHECK_ORDER_POOL => 0,
            self::CHECK_GUARD => 0,
            self::CHECK_CLAMPED => 0,
            self::CHECK_CAPPED => 0,
            self::CHECK_DUP_REVERSAL => 0,
            self::CHECK_INCOME => 0,
            self::CHECK_COST_DRIFT => 0,
            self::CHECK_ORDER_MISSING => 0,
        ];
        $stats = [
            'paid_orders' => 0,
            'expected_v2_orders' => 0,
            'missing_snapshots' => 0,
            'out_of_scope_orders' => 0,
            'gray_scope_violations' => 0,
            'pool_checked' => 0,
            'clamped_orders' => 0,
            'clamped_subjects' => 0,
            'capped_items' => 0,
            'duplicate_reversals' => 0,
            'income_posted_orders' => 0,
            'income_unposted_orders' => 0,
            'cost_detail_drift_orders' => 0,
            'order_missing_orders' => 0,
            'snapshot_missing_from' => '',
            'snapshot_missing_skipped' => '',
        ];

        $this->checkSnapshotCoverage($scope, $orderByPid, $diffs, $stats, $checks);
        if ($orderByPid) {
            $this->checkOrderPool($orderByPid, $diffs, $warnings, $stats, $checks);
            $this->checkGuards($orderByPid, $diffs, $warnings, $stats, $checks);
            if ($reversalReady) {
                $this->checkDuplicateReversals($orderByPid, $diffs, $stats, $checks);
            }
            $this->checkIncomePosting($orderByPid, $warnings, $stats, $checks);
        }
        return ['checks' => $checks, 'stats' => $stats];
    }

    /** 灰度白名单（JSON 数组；空=全量/未灰度；解析失败按空处理） */
    private function grayWhitelist(): array
    {
        $raw = trim((string)$this->configValue(self::WHITELIST_KEY, '[]'));
        if ($raw === '') return [];
        $arr = json_decode($raw, true);
        if (!is_array($arr)) return [];
        $out = [];
        foreach ($arr as $v) {
            $m = (int)(is_array($v) ? ($v['mer_id'] ?? 0) : $v);
            if ($m > 0) $out[] = $m;
        }
        return array_values(array_unique($out));
    }

    /**
     * 灰度生效起点：profit.engine_order_start（'YYYY-MM-DD HH:MM:SS' 或 unix 时间戳；0/空/非法=null）
     * 未设置时由 checkSnapshotCoverage() 以窗口内最早 v2 快照 create_time 近似，避免历史订单误报。
     */
    private function orderStart(): ?string
    {
        $v = trim((string)$this->configValue(self::ORDER_START_KEY, '0'));
        if ($v === '' || $v === '0') return null;
        if (ctype_digit($v)) {
            $ts = (int)$v;
            if ($ts < 1000000000) return null;
            return date('Y-m-d H:i:s', $ts);
        }
        $ts = strtotime($v);
        if ($ts === false || $ts <= 0) return null;
        return date('Y-m-d H:i:s', $ts);
    }

    /** 单笔模式：订单已支付、在灰度范围内且已过生效起点，却无 v2 快照 → 返回 snapshot_missing 差异；否则 null（保持原 error 语义） */
    private function checkSingleSnapshotMissing(array $scope): ?array
    {
        $orderId = (int)($scope['order_id'] ?? 0);
        if ($orderId <= 0) return null;
        try {
            $order = Db::name(self::ORDER_TABLE)->where('order_id', $orderId)
                ->field('order_id,mer_id,paid,is_del,pay_time')->find();
        } catch (\Throwable $e) {
            return null;
        }
        if (!$order || (int)$order['paid'] !== 1 || (int)$order['is_del'] !== 0) return null;
        $merId = (int)($order['mer_id'] ?? 0);
        $whitelist = $this->grayWhitelist();
        if ($whitelist && !in_array($merId, $whitelist, true)) return null;
        $start = $this->orderStart();
        $payTime = (string)($order['pay_time'] ?? '');
        if ($start !== null && $payTime !== '' && $payTime < $start) return null;
        return $this->diff($orderId, self::CHECK_SNAPSHOT_MISSING, 'v2 快照存在', '缺失', '',
            '订单已支付但未找到 v2 快照（calc_version=v2；mer_id=' . $merId . '，pay_time=' . $payTime . '）');
    }

    /**
     * ⑦ 快照缺失 + 灰度越界（只读）
     *  - 已支付订单（paid=1,is_del=0，pay_time 在窗口内）满足「已过生效起点」且「属于灰度范围」时，必须有 v2 快照；
     *  - 白名单非空时，白名单外商户出现 v2 快照 = 灰度越界（硬差异）。
     */
    private function checkSnapshotCoverage(array $scope, array $orderByPid, array &$diffs, array &$stats, array &$checks): void
    {
        $mode = (string)($scope['mode'] ?? 'date');
        if ($mode === 'single') return;
        $from = (string)($scope['from'] ?? '');
        $to = (string)($scope['to'] ?? '');
        if ($from === '' || $to === '') return;
        $whitelist = $this->grayWhitelist();

        // 灰度越界：白名单非空时，v2 快照只能出现在白名单商户
        if ($whitelist) {
            foreach ($orderByPid as $row) {
                $merId = (int)($row['mer_id'] ?? 0);
                if ($merId > 0 && !in_array($merId, $whitelist, true)) {
                    $orderId = (int)($row['order_id'] ?? 0);
                    $diffs[] = $this->diff($orderId, self::CHECK_GRAY_SCOPE,
                        '白名单商户（[' . implode(',', $whitelist) . ']）', 'mer_id=' . $merId, '',
                        '灰度白名单外商户出现 v2 快照（calc_version=v2）；请检查开关/白名单/监听器回落逻辑');
                    $checks[self::CHECK_GRAY_SCOPE]++;
                    $stats['gray_scope_violations']++;
                }
            }
        }

        try {
            $all = Db::name(self::ORDER_TABLE)->where('paid', 1)->where('is_del', 0)
                ->where('pay_time', '>=', $from . ' 00:00:00')->where('pay_time', '<=', $to . ' 23:59:59')
                ->field('order_id,mer_id,pay_time,pay_price,pay_postage')->order('order_id asc')->limit(50000)->select()->toArray();
        } catch (\Throwable $e) {
            $stats['snapshot_missing_skipped'] = '读取订单表失败：' . mb_substr($e->getMessage(), 0, 80);
            return;
        }
        $stats['paid_orders'] = count($all);

        // 生效起点：优先 profit.engine_order_start；未设时以窗口内最早 v2 快照 create_time 近似
        $start = $this->orderStart();
        if ($start === null) {
            $earliest = null;
            foreach ($orderByPid as $row) {
                $t = (string)($row['create_time'] ?? '');
                if ($t !== '' && ($earliest === null || $t < $earliest)) $earliest = $t;
            }
            if ($earliest === null) {
                $stats['snapshot_missing_skipped'] = '未设置 ' . self::ORDER_START_KEY . ' 且窗口内无 v2 快照，无法判定生效起点（跳过快照缺失校验）';
                return;
            }
            $start = $earliest;
        }
        $stats['snapshot_missing_from'] = $start;

        // 生效范围内且属于灰度范围的已支付单 → 必须有 v2 快照
        $expected = [];
        foreach ($all as $o) {
            $payTime = (string)($o['pay_time'] ?? '');
            if ($payTime === '' || $payTime < $start) continue;
            $merId = (int)($o['mer_id'] ?? 0);
            if ($whitelist && !in_array($merId, $whitelist, true)) continue;
            $expected[(int)$o['order_id']] = $o;
        }
        $stats['expected_v2_orders'] = count($expected);
        $stats['out_of_scope_orders'] = max(0, count($all) - count($expected));

        $have = [];
        foreach ($orderByPid as $row) $have[(int)$row['order_id']] = true;
        $missing = [];
        foreach ($expected as $orderId => $o) {
            if (!isset($have[$orderId])) $missing[$orderId] = $o;
        }
        if (!$missing) return;

        // 区分「无任何快照」与「仅 legacy/非 v2 快照」
        $legacySet = [];
        try {
            foreach (array_chunk(array_keys($missing), 500) as $chunk) {
                $rows = Db::name(self::PROFIT_TABLE)->whereIn('order_id', $chunk)
                    ->field('order_id,calc_version')->select()->toArray();
                foreach ($rows as $r) $legacySet[(int)$r['order_id']] = (string)($r['calc_version'] ?? '');
            }
        } catch (\Throwable $e) {
            // 查询失败时仍按「无 v2 快照」报告
        }
        foreach ($missing as $orderId => $o) {
            $hasLegacy = isset($legacySet[$orderId]);
            $diffs[] = $this->diff($orderId, self::CHECK_SNAPSHOT_MISSING,
                'v2 快照存在', $hasLegacy ? '仅 legacy/非 v2 快照' : '缺失', '',
                '灰度生效范围内已支付订单无 v2 快照（mer_id=' . (int)$o['mer_id'] . '，pay_time=' . (string)$o['pay_time']
                . '，生效起点=' . $start . '）' . ($hasLegacy ? '；存在 calc_version=' . ($legacySet[$orderId] ?: 'legacy') . ' 旧快照' : ''));
            $checks[self::CHECK_SNAPSHOT_MISSING]++;
            $stats['missing_snapshots']++;
        }
    }

    /**
     * ⑧ 订单实付 ↔ 结算 ↔ 毛利池 ↔ 快照 交叉核对（只读、分块取数）
     *  - 订单实付−运费 = 快照 settle_amount；
     *  - G = settle_amount − SKU成本 − 成本模块 − 订单级成本（order_cost_amount 取快照规则副本）；
     *  - 规则副本 profit_cents/settle/cost/module 与主行互证；merchant_amount = merchant_gross − merchant_staff；
     *  - 订单级成本明细合计 vs 快照 order_cost_amount（差异=告警项）；
     *  - 订单行缺失 → 告警项（仍校验内部毛利池）。
     */
    private function checkOrderPool(array $orderByPid, array &$diffs, array &$warnings, array &$stats, array &$checks): void
    {
        foreach (array_chunk(array_keys($orderByPid), 200) as $chunk) {
            $rows = Db::name(self::PROFIT_TABLE)->whereIn('id', $chunk)
                ->field('id,order_id,mer_id,settle_amount,cost_amount,cost_module_amount,profit_amount,merchant_amount,segment_json,rule_snapshot_json')
                ->select()->toArray();
            $orderIds = array_values(array_unique(array_map(function ($r) { return (int)$r['order_id']; }, $rows)));
            $orders = [];
            if ($orderIds) {
                try {
                    foreach (Db::name(self::ORDER_TABLE)->whereIn('order_id', $orderIds)
                        ->field('order_id,mer_id,pay_price,pay_postage,paid,is_del')->select()->toArray() as $o) {
                        $orders[(int)$o['order_id']] = $o;
                    }
                } catch (\Throwable $e) {
                    $orders = [];
                }
            }
            $costSums = [];
            $costReady = false;
            if ($orderIds) {
                try {
                    $cs = Db::name('meishida_order_cost_detail')->whereIn('order_id', $orderIds)
                        ->field('order_id,SUM(amount) AS s')->group('order_id')->select()->toArray();
                    foreach ($cs as $c) $costSums[(int)$c['order_id']] = $this->toCents($c['s']);
                    $costReady = true;
                } catch (\Throwable $e) {
                    $costReady = false;
                }
            }
            foreach ($rows as $r) {
                $orderId = (int)$r['order_id'];
                $stats['pool_checked']++;
                $snap = json_decode((string)($r['rule_snapshot_json'] ?? ''), true);
                if (!is_array($snap)) {
                    $diffs[] = $this->diff($orderId, self::CHECK_ORDER_POOL, 'rule_snapshot_json 合法', '缺失/非法', '',
                        '快照规则副本缺失/非法，无法核对毛利池（结算−SKU成本−成本模块−订单级成本）');
                    $checks[self::CHECK_ORDER_POOL]++;
                    continue;
                }
                $settleC = $this->toCents($r['settle_amount']);
                $costC = $this->toCents($r['cost_amount']);
                $moduleC = $this->toCents($r['cost_module_amount']);
                $orderCostC = $this->toCents($snap['order_cost_amount'] ?? 0);
                $gC = $this->toCents($r['profit_amount']);
                $flag = false;

                // 8.1 订单实付−运费 = 结算金额
                $order = $orders[$orderId] ?? null;
                if (!$order) {
                    $warnings[] = $this->warning($orderId, self::CHECK_ORDER_MISSING, 'order_missing',
                        '快照对应订单行不存在（store_order 无 order_id=' . $orderId . '），无法核对实付/结算；仅校验内部毛利池');
                    $checks[self::CHECK_ORDER_MISSING]++;
                    $stats['order_missing_orders']++;
                } elseif ((int)($order['paid'] ?? 0) === 1 && (int)($order['is_del'] ?? 0) === 0) {
                    $wantSettle = $this->toCents(max(0, round((float)$order['pay_price'] - (float)$order['pay_postage'], 2)));
                    if ($wantSettle !== $settleC) {
                        $diffs[] = $this->diff($orderId, self::CHECK_ORDER_POOL,
                            $this->fmtCents($wantSettle), $this->fmtCents($settleC),
                            $this->fmtCents($settleC - $wantSettle),
                            '快照结算金额 ≠ 订单实付−运费（pay_price=' . $order['pay_price'] . '，pay_postage=' . $order['pay_postage'] . '）');
                        $flag = true;
                    }
                }

                // 8.2 毛利池 G = 结算 − SKU成本 − 成本模块 − 订单级成本
                $wantG = $settleC - $costC - $moduleC - $orderCostC;
                if ($wantG !== $gC) {
                    $diffs[] = $this->diff($orderId, self::CHECK_ORDER_POOL,
                        $this->fmtCents($wantG), $this->fmtCents($gC), $this->fmtCents($gC - $wantG),
                        'G ≠ 结算−SKU成本−成本模块−订单级成本（' . $this->fmtCents($settleC) . '−' . $this->fmtCents($costC)
                        . '−' . $this->fmtCents($moduleC) . '−' . $this->fmtCents($orderCostC) . '）');
                    $flag = true;
                }

                // 8.3 规则副本与主行互证
                if ((int)($snap['profit_cents'] ?? -999999999) !== $gC) {
                    $diffs[] = $this->diff($orderId, self::CHECK_ORDER_POOL,
                        $this->fmtCents($gC), (string)($snap['profit_cents'] ?? '缺失'), '',
                        '规则副本 profit_cents ≠ 主行 profit_amount（快照内部不一致）');
                    $flag = true;
                }
                foreach ([['settle_amount', '结算金额'], ['cost_amount', 'SKU成本'], ['cost_module_amount', '成本模块']] as $map) {
                    $gotC = $this->toCents($r[$map[0]]);
                    $wantC = $this->toCents($snap[$map[0]] ?? 0);
                    if ($gotC !== $wantC) {
                        $diffs[] = $this->diff($orderId, self::CHECK_ORDER_POOL,
                            $this->fmtCents($wantC), $this->fmtCents($gotC), $this->fmtCents($gotC - $wantC),
                            '规则副本 ' . $map[1] . ' ≠ 主行 ' . $map[0] . '（快照内部不一致）');
                        $flag = true;
                    }
                }

                // 8.4 merchant_amount = merchant_gross − merchant_staff
                $seg = json_decode((string)($r['segment_json'] ?? ''), true);
                if (is_array($seg)) {
                    $mgC = $this->toCents($seg['merchant_gross'] ?? 0);
                    $msC = $this->toCents($seg['merchant_staff'] ?? 0);
                    $maC = $this->toCents($r['merchant_amount']);
                    $wantMa = $mgC - $msC;
                    if ($maC !== $wantMa) {
                        $diffs[] = $this->diff($orderId, self::CHECK_ORDER_POOL,
                            $this->fmtCents($wantMa), $this->fmtCents($maC), $this->fmtCents($maC - $wantMa),
                            'merchant_amount ≠ 商户段留存（merchant_gross − merchant_staff）');
                        $flag = true;
                    }
                } else {
                    $diffs[] = $this->diff($orderId, self::CHECK_ORDER_POOL, 'segment_json 合法', '缺失/非法', '',
                        '快照 segment_json 缺失/非法，无法核对商户金额');
                    $flag = true;
                }

                // 8.5 订单级成本明细 vs 快照规则副本（差异=告警项；可能为锁毛利后补录成本）
                if ($costReady) {
                    $dbCostC = (int)($costSums[$orderId] ?? 0);
                    if ($dbCostC !== $orderCostC) {
                        $warnings[] = $this->warning($orderId, self::CHECK_COST_DRIFT, 'cost_detail_drift',
                            '订单级成本明细合计 ' . $this->fmtCents($dbCostC) . ' ≠ 快照规则副本 order_cost_amount '
                            . $this->fmtCents($orderCostC) . '（若为锁毛利后补录成本，请核对是否需重算）');
                        $checks[self::CHECK_COST_DRIFT]++;
                        $stats['cost_detail_drift_orders']++;
                    }
                }
                if ($flag) $checks[self::CHECK_ORDER_POOL]++;
            }
        }
    }

    /**
     * ⑨ 越界钳制（只读）
     *  - guard_bounds（硬差异）：落库段比例越界、平台/渠道金额 ≠ pct(G,比例)、渠道实发>预算、商户段低于保底；
     *  - guard_clamped（告警项）：规则原始值→生效值发生钳制/保底压缩、渠道内比例合计>100% 缩放、主体封顶；
     *  - subject_capped（告警项）：明细 is_capped=1。
     */
    private function checkGuards(array $orderByPid, array &$diffs, array &$warnings, array &$stats, array &$checks): void
    {
        $defaultCfg = [
            'platform' => ['min' => 10.0, 'max' => 20.0],
            'channel' => ['min' => 10.0, 'max' => 60.0],
            'merchant_floor' => 10.0,
        ];
        foreach (array_chunk(array_keys($orderByPid), 200) as $chunk) {
            $rows = Db::name(self::PROFIT_TABLE)->whereIn('id', $chunk)
                ->field('id,order_id,profit_amount,segment_json,rule_snapshot_json')->select()->toArray();
            $capped = [];
            try {
                $capRows = Db::name(self::ITEM_TABLE)->whereIn('profit_id', $chunk)->where('is_capped', 1)
                    ->field('profit_id,role_key')->select()->toArray();
                foreach ($capRows as $c) $capped[(int)$c['profit_id']][] = (string)$c['role_key'];
            } catch (\Throwable $e) {
                // is_capped 列缺失时跳过封顶统计
            }
            foreach ($rows as $r) {
                $orderId = (int)$r['order_id'];
                $pid = (int)$r['id'];
                $gC = $this->toCents($r['profit_amount']);
                $seg = json_decode((string)($r['segment_json'] ?? ''), true);
                if (!is_array($seg)) continue;      // segment_json 缺失已由 ② 报错
                $snap = json_decode((string)($r['rule_snapshot_json'] ?? ''), true);
                $snap = is_array($snap) ? $snap : [];

                // 主体封顶：即使 G≤0 也可能有告警（通常为 0）
                $capRoles = $capped[$pid] ?? [];
                if ($capRoles) {
                    $checks[self::CHECK_CAPPED]++;
                    $stats['capped_items'] += count($capRoles);
                }
                if ($gC <= 0) {
                    if ($capRoles) {
                        $warnings[] = $this->warning($orderId, self::CHECK_CLAMPED, 'guard_clamped',
                            '主体封顶/上限 ' . count($capRoles) . ' 条（' . implode(',', array_slice(array_unique($capRoles), 0, 4)) . '）');
                        $checks[self::CHECK_CLAMPED]++;
                        $stats['clamped_orders']++;
                        $stats['clamped_subjects'] += count($capRoles);
                    }
                    continue;
                }

                $cfg = is_array($snap['config'] ?? null) ? $snap['config'] : $defaultCfg;
                $pMin = (float)($cfg['platform']['min'] ?? 10);
                $pMax = (float)($cfg['platform']['max'] ?? 20);
                $cMin = (float)($cfg['channel']['min'] ?? 10);
                $cMax = (float)($cfg['channel']['max'] ?? 60);
                $floor = (float)($cfg['merchant_floor'] ?? ($snap['segments_floor']['merchant'] ?? 10));
                $ratios = (array)($seg['ratios'] ?? []);
                $pRatio = (float)($ratios['platform'] ?? 0);
                $cRatio = (float)($ratios['channel'] ?? 0);
                $pC = $this->toCents($seg['platform'] ?? 0);
                $cbC = $this->toCents($seg['channel_budget'] ?? 0);
                $caC = $this->toCents($seg['channel_actual'] ?? 0);
                $mgC = $this->toCents($seg['merchant_gross'] ?? 0);
                $flag = false;

                // 9.1 落库比例区间
                if ($pRatio < $pMin - 0.000001 || $pRatio > $pMax + 0.000001) {
                    $diffs[] = $this->diff($orderId, self::CHECK_GUARD, '[' . $pMin . '%,' . $pMax . '%]',
                        $pRatio . '%', '', '落库平台段比例越界（guard 未生效/被篡改）');
                    $flag = true;
                }
                if ($cRatio < $cMin - 0.000001 || $cRatio > $cMax + 0.000001) {
                    $diffs[] = $this->diff($orderId, self::CHECK_GUARD, '[' . $cMin . '%,' . $cMax . '%]',
                        $cRatio . '%', '', '落库渠道段比例越界（guard 未生效/被篡改）');
                    $flag = true;
                }
                // 9.2 比例→金额（整数分）
                $wantP = $this->pctCents($gC, $pRatio);
                if ($wantP !== $pC) {
                    $diffs[] = $this->diff($orderId, self::CHECK_GUARD, $this->fmtCents($wantP), $this->fmtCents($pC),
                        $this->fmtCents($pC - $wantP), '平台段金额 ≠ pct(G, 平台段比例)');
                    $flag = true;
                }
                $wantBudget = $this->pctCents($gC, $cRatio);
                if ($wantBudget !== $cbC) {
                    $diffs[] = $this->diff($orderId, self::CHECK_GUARD, $this->fmtCents($wantBudget), $this->fmtCents($cbC),
                        $this->fmtCents($cbC - $wantBudget), '渠道段预算 ≠ pct(G, 渠道段比例)');
                    $flag = true;
                }
                // 9.3 渠道实发不超预算、不超 G、非负；商户段保底
                if ($caC > $cbC) {
                    $diffs[] = $this->diff($orderId, self::CHECK_GUARD, $this->fmtCents($cbC), $this->fmtCents($caC),
                        $this->fmtCents($caC - $cbC), '渠道实发 > 渠道预算（超预算未缩放）');
                    $flag = true;
                }
                if ($caC < 0 || $pC < 0 || $mgC < 0) {
                    $diffs[] = $this->diff($orderId, self::CHECK_GUARD, '各段金额≥0',
                        'platform=' . $this->fmtCents($pC) . ' channel=' . $this->fmtCents($caC) . ' merchant=' . $this->fmtCents($mgC),
                        '', '落库分段金额为负');
                    $flag = true;
                }
                $floorC = $this->pctCents($gC, $floor);
                if ($mgC < $floorC - 1) {
                    $diffs[] = $this->diff($orderId, self::CHECK_GUARD, '≥' . $this->fmtCents($floorC), $this->fmtCents($mgC),
                        $this->fmtCents($mgC - $floorC), '商户段低于保底 ' . $floor . '%（商户保底未生效）');
                    $flag = true;
                }
                if ($flag) $checks[self::CHECK_GUARD]++;

                // 9.4 钳制/缩放事件（告警项）：规则原始比例 vs 生效比例；渠道内比例合计>100%；主体封顶
                $notes = [];
                $rawP = $snap['segment_rules']['platform']['value'] ?? null;
                $rawC = $snap['segment_rules']['channel']['value'] ?? null;
                if (is_numeric($rawP) && abs((float)$rawP - $pRatio) > 0.0001) $notes[] = '平台 ' . (float)$rawP . '%→' . $pRatio . '%';
                if (is_numeric($rawC) && abs((float)$rawC - $cRatio) > 0.0001) $notes[] = '渠道 ' . (float)$rawC . '%→' . $cRatio . '%';
                $rawSum = 0.0;
                $hasChRule = false;
                foreach ((array)($snap['channel_rules'] ?? []) as $cr) {
                    if ((string)($cr['calc_type'] ?? '') === 'fixed_ratio'
                        && (string)($cr['value_base'] ?? '') === 'segment') {
                        $rawSum += (float)($cr['value'] ?? 0);
                        $hasChRule = true;
                    }
                }
                if ($hasChRule && $rawSum > 100.001) {
                    $notes[] = '渠道内规则比例合计 ' . round($rawSum, 2) . '%>100%（已按最大余数法缩放）';
                }
                if ($capRoles) {
                    $notes[] = '主体封顶/上限 ' . count($capRoles) . ' 条（' . implode(',', array_slice(array_unique($capRoles), 0, 4)) . '）';
                }
                if ($notes) {
                    $warnings[] = $this->warning($orderId, self::CHECK_CLAMPED, 'guard_clamped',
                        '越界钳制/封顶：' . implode('；', $notes));
                    $checks[self::CHECK_CLAMPED]++;
                    $stats['clamped_orders']++;
                    $stats['clamped_subjects'] += count($capRoles);
                }
            }
        }
    }

    /**
     * ⑩ 重复冲正（只读）
     *  - 同订单同退款多一条冲正记录（uk_profit_reversal 应唯一）；
     *  - 同原明细行同 biz_key 多条冲正行（同一退款对同一原行重复回冲）。
     */
    private function checkDuplicateReversals(array $orderByPid, array &$diffs, array &$stats, array &$checks): void
    {
        $orderIds = [];
        foreach ($orderByPid as $r) {
            $oid = (int)($r['order_id'] ?? 0);
            if ($oid > 0) $orderIds[$oid] = true;
        }
        $orderIds = array_keys($orderIds);
        $groups = [];
        foreach (array_chunk($orderIds, 500) as $chunk) {
            try {
                $rows = Db::name(self::REVERSAL_TABLE)->whereIn('order_id', $chunk)
                    ->field('id,order_id,refund_order_id')->select()->toArray();
            } catch (\Throwable $e) {
                return;
            }
            foreach ($rows as $r) {
                $k = (int)$r['order_id'] . '|' . (int)$r['refund_order_id'];
                $groups[$k] = ($groups[$k] ?? 0) + 1;
            }
        }
        foreach ($groups as $k => $n) {
            if ($n <= 1) continue;
            list($oid, $rid) = array_map('intval', explode('|', $k));
            $diffs[] = $this->diff($oid, self::CHECK_DUP_REVERSAL, '同订单同退款 1 条冲正记录', $n . ' 条', '',
                '重复冲正记录：order_id=' . $oid . ' refund_order_id=' . $rid . ' 共 ' . $n . ' 条（uk_profit_reversal 应唯一）');
            $checks[self::CHECK_DUP_REVERSAL]++;
            $stats['duplicate_reversals']++;
        }

        $pids = array_keys($orderByPid);
        $itemGroups = [];
        foreach (array_chunk($pids, 500) as $chunk) {
            try {
                $rows = Db::name(self::ITEM_TABLE)->whereIn('profit_id', $chunk)->where('status', self::ITEM_REVERSAL)
                    ->field('profit_id,reversal_of,biz_key')->select()->toArray();
            } catch (\Throwable $e) {
                return;
            }
            foreach ($rows as $r) {
                $k = (int)$r['profit_id'] . '|' . (int)$r['reversal_of'] . '|' . (string)$r['biz_key'];
                $itemGroups[$k] = ($itemGroups[$k] ?? 0) + 1;
            }
        }
        foreach ($itemGroups as $k => $n) {
            if ($n <= 1) continue;
            list($pid, $revOf) = array_map('intval', explode('|', $k, 2));
            $oid = (int)($orderByPid[$pid]['order_id'] ?? 0);
            $diffs[] = $this->diff($oid, self::CHECK_DUP_REVERSAL, '同原明细同退款 1 条冲正行', $n . ' 条', '',
                '重复冲正行：profit_id=' . $pid . ' reversal_of=' . $revOf . ' 共 ' . $n . ' 条（同原明细同 biz_key 重复回冲）');
            $checks[self::CHECK_DUP_REVERSAL]++;
            $stats['duplicate_reversals']++;
        }
    }

    /**
     * ⑪ 入账一致性（只读告警项）
     *  - 已出批次/已结算（batch_id>0 或 status=2）但无入账日志 → income_missing；
     *  - 有入账日志时，逐角色净入账（profit + profit_reversal）应等于快照角色净额（平台/商户留存不入收益账）。
     */
    private function checkIncomePosting(array $orderByPid, array &$warnings, array &$stats, array &$checks): void
    {
        foreach (array_chunk(array_keys($orderByPid), 200) as $chunk) {
            $rows = Db::name(self::PROFIT_TABLE)->whereIn('id', $chunk)
                ->field('id,order_id,status,batch_id')->select()->toArray();
            $orderIds = [];
            foreach ($rows as $r) $orderIds[] = (int)$r['order_id'];
            if (!$orderIds) continue;
            $logs = [];
            try {
                $logRows = Db::name(self::ROLE_LOG)->whereIn('order_id', $orderIds)
                    ->whereIn('source_type', ['profit', 'profit_reversal'])->where('status', 1)
                    ->field('order_id,role_key,SUM(amount) AS s')->group('order_id,role_key')->select()->toArray();
                foreach ($logRows as $l) {
                    $logs[(int)$l['order_id']][(string)$l['role_key']] = $this->toCents($l['s']);
                }
            } catch (\Throwable $e) {
                return;
            }
            $items = [];
            foreach (array_chunk(array_keys($orderByPid), 500) as $c2) {
                $ir = Db::name(self::ITEM_TABLE)->whereIn('profit_id', $c2)
                    ->whereIn('status', [self::ITEM_VALID, self::ITEM_REVERSAL])
                    ->field('order_id,role_key,amount')->select()->toArray();
                foreach ($ir as $it) {
                    $oid = (int)$it['order_id'];
                    $rk = (string)$it['role_key'];
                    $items[$oid][$rk] = ($items[$oid][$rk] ?? 0) + $this->toCents($it['amount']);
                }
            }
            foreach ($rows as $r) {
                $oid = (int)$r['order_id'];
                $posted = ((int)$r['batch_id'] > 0) || ((int)$r['status'] === 2);
                if (!$posted) continue;
                $stats['income_posted_orders']++;
                $orderLogs = $logs[$oid] ?? [];
                $netItems = $items[$oid] ?? [];
                // 应入账角色 = 非 platform / merchant（平台与商户留存不走 role_income 收益账）
                $expect = [];
                foreach ($netItems as $rk => $c) {
                    if (in_array($rk, ['platform', 'merchant'], true)) continue;
                    if ($c !== 0) $expect[$rk] = $c;
                }
                if (!$orderLogs) {
                    if ($expect) {
                        $warnings[] = $this->warning($oid, self::CHECK_INCOME, 'income_missing',
                            '已出批次/已结算（batch_id=' . (int)$r['batch_id'] . '，status=' . (int)$r['status']
                            . '）但无角色入账日志（role_income_log）；待入账/入账失败，请核对');
                        $checks[self::CHECK_INCOME]++;
                        $stats['income_unposted_orders']++;
                    }
                    continue;
                }
                $roles = array_unique(array_merge(array_keys($orderLogs), array_keys($expect)));
                $bad = [];
                foreach ($roles as $rk) {
                    if (in_array($rk, ['platform', 'merchant'], true)) continue;
                    $got = (int)($orderLogs[$rk] ?? 0);
                    $want = (int)($expect[$rk] ?? 0);
                    if ($got !== $want) {
                        $bad[] = $rk . ' 入账 ' . $this->fmtCents($got) . ' ≠ 净额 ' . $this->fmtCents($want);
                    }
                }
                if ($bad) {
                    $warnings[] = $this->warning($oid, self::CHECK_INCOME, 'income_mismatch',
                        '入账净额与快照角色净额不符：' . implode('；', array_slice($bad, 0, 4)));
                    $checks[self::CHECK_INCOME]++;
                    $stats['income_unposted_orders']++;
                }
            }
        }
    }

    // ==================================================================
    // 健康汇总（后台只读接口；不新增任何写库路径）
    // ==================================================================

    /**
     * 业务监控摘要：今日快照数 / 计算失败数 / G≤0 单数 / 冲正数 / 最近对账时间与结果
     * 只执行 SELECT 与本地文件读取（last-recon.json），绝不写库。
     */
    public function health(): array
    {
        $today = date('Y-m-d');
        $out = [
            'enabled' => $this->enabled(),
            'env' => $this->envName(),
            'date' => $today,
            'switch_key' => self::SWITCH_KEY,
            'tables_ready' => false,
            'readonly' => true,
            'today' => [
                'snapshots' => 0,
                'calc_failed' => null,
                'negative_profit' => 0,
                'reversals' => 0,
                'reversal_items' => 0,
                'alerts' => [],
                'alerts_total' => 0,
            ],
            'last_recon' => null,
            'generated_at' => date('Y-m-d H:i:s'),
        ];
        $ready = $this->tablesReady();
        $out['tables_ready'] = $ready['ready'];
        if ($ready['ready']) {
            $start = $today . ' 00:00:00';
            $end = $today . ' 23:59:59';
            try {
                $v2 = MeishidaProfitV2CalcRepository::CALC_VERSION;
                $out['today']['snapshots'] = (int)Db::name(self::PROFIT_TABLE)
                    ->where('calc_version', $v2)->where('create_time', '>=', $start)
                    ->where('create_time', '<=', $end)->count();
                $out['today']['negative_profit'] = (int)Db::name(self::PROFIT_TABLE)
                    ->where('calc_version', $v2)->where('create_time', '>=', $start)
                    ->where('create_time', '<=', $end)->where('profit_amount', '<=', 0)->count();
            } catch (\Throwable $e) {
                // 探测失败时保持默认 0，不阻断接口
            }
            if (!empty($ready['reversal'])) {
                try {
                    $out['today']['reversals'] = (int)Db::name(self::REVERSAL_TABLE)
                        ->where('create_time', '>=', $start)->where('create_time', '<=', $end)->count();
                    $out['today']['reversal_items'] = (int)Db::name(self::ITEM_TABLE)
                        ->where('status', self::ITEM_REVERSAL)
                        ->where('create_time', '>=', $start)->where('create_time', '<=', $end)->count();
                } catch (\Throwable $e) {
                }
            }
            try {
                $rows = Db::name(self::ALERT_TABLE)->where('create_time', '>=', $start)
                    ->where('create_time', '<=', $end)
                    ->field('type,COUNT(*) AS n')->group('type')->select()->toArray();
                $total = 0;
                foreach ($rows as $r) {
                    $out['today']['alerts'][(string)$r['type']] = (int)$r['n'];
                    $total += (int)$r['n'];
                }
                $out['today']['alerts_total'] = $total;
            } catch (\Throwable $e) {
            }
            // 计算失败数（仅开关开启时有意义）：今日已支付但无 v2 快照的订单数
            if ($out['enabled']) {
                try {
                    $v2 = MeishidaProfitV2CalcRepository::CALC_VERSION;
                    $paidOrders = (int)Db::name(self::ORDER_TABLE)
                        ->where('paid', 1)->where('pay_time', '>=', $start)->where('pay_time', '<=', $end)->count();
                    $withSnap = (int)Db::name(self::PROFIT_TABLE)->alias('p')
                        ->join('store_order o', 'o.order_id = p.order_id')
                        ->where('p.calc_version', $v2)
                        ->where('o.paid', 1)->where('o.pay_time', '>=', $start)
                        ->where('o.pay_time', '<=', $end)->count();
                    $out['today']['calc_failed'] = max(0, $paidOrders - $withSnap);
                    $out['today']['paid_orders'] = $paidOrders;
                } catch (\Throwable $e) {
                    $out['today']['calc_failed'] = null;
                }
            }
        }
        $out['last_recon'] = $this->readLastState();
        // T10-2：站内告警通道（profit_alert type=recon_diff/recon_warn；只读最近 10 条；不新增写库）
        $out['recent_recon_alerts'] = $this->recentReconAlerts(10);
        return $out;
    }

    // ==================================================================
    // 报告输出（JSON + CSV，UTF-8 BOM）
    // ==================================================================

    /** @return array{json:string,csv:string} 实际写入的绝对路径 */
    public function writeReports(array $report, string $outDir = ''): array
    {
        $dir = $this->resolveRuntimeDir($outDir);
        $files = ['json' => '', 'csv' => ''];
        $tag = $this->reportTag($report);
        $jsonFile = $dir . '/recon-' . $tag . '.json';
        $csvFile = $dir . '/recon-' . $tag . '.csv';
        $payload = json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        if (@file_put_contents($jsonFile, $payload) === false) {
            throw new \RuntimeException('对账报告写入失败：' . $jsonFile);
        }
        $files['json'] = $jsonFile;
        // CSV：差异明细（UTF-8 BOM，Excel 直接打开不乱码）
        $fp = @fopen($csvFile, 'wb');
        if ($fp === false) throw new \RuntimeException('对账 CSV 写入失败：' . $csvFile);
        fwrite($fp, "\xEF\xBB\xBF");
        fputcsv($fp, ['order_id', 'check', 'expected', 'actual', 'diff', 'detail']);
        foreach ((array)($report['diff_rows'] ?? []) as $d) {
            fputcsv($fp, [$d['order_id'], $d['check'], $d['expected'], $d['actual'], $d['diff'], $d['detail']]);
        }
        fclose($fp);
        $files['csv'] = $csvFile;
        // 每日/区间最新一份（便于后台/运维直接取）
        @copy($jsonFile, $dir . '/last-report.json');
        $report['report_files'] = $files;
        $this->writeLastState($report);
        return $files;
    }

    /** 状态文件：最近一次对账时间/范围/结果（健康接口读取；仅文件，不写库） */
    public function writeLastState(array $report): void
    {
        try {
            $dir = $this->resolveRuntimeDir();
            $state = [
                'time' => date('Y-m-d H:i:s'),
                'status' => (string)($report['status'] ?? 'unknown'),
                'mode' => (string)($report['mode'] ?? ''),
                'env' => (string)($report['env'] ?? ''),
                'from' => (string)($report['scope']['from'] ?? ''),
                'to' => (string)($report['scope']['to'] ?? ''),
                'orders' => (int)($report['orders'] ?? 0),
                'diffs' => (int)($report['diffs'] ?? 0),
                'warnings' => (int)($report['warnings'] ?? 0),
                'duration_ms' => (int)($report['duration_ms'] ?? 0),
                'missing_snapshots' => (int)($report['stats']['missing_snapshots'] ?? 0),
                'out_of_scope_orders' => (int)($report['stats']['out_of_scope_orders'] ?? 0),
                'gray_scope_violations' => (int)($report['stats']['gray_scope_violations'] ?? 0),
                'clamped_orders' => (int)($report['stats']['clamped_orders'] ?? 0),
                'income_unposted_orders' => (int)($report['stats']['income_unposted_orders'] ?? 0),
                'pool_checked' => (int)($report['stats']['pool_checked'] ?? 0),
                'report_files' => $report['report_files'] ?? [],
                'single_order_id' => (int)($report['scope']['order_id'] ?? 0),
            ];
            @file_put_contents($dir . '/last-recon.json', json_encode($state, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        } catch (\Throwable $e) {
            // 状态文件写失败不影响对账结果
        }
    }

    public function readLastState(): ?array
    {
        try {
            $file = $this->resolveRuntimeDir() . '/last-recon.json';
            if (!is_file($file)) return null;
            $state = json_decode((string)@file_get_contents($file), true);
            return is_array($state) ? $state : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** 今日站内告警（profit_alert type=recon_diff/recon_warn；health 只读展示；不新增写库） */
    public function recentReconAlerts(int $limit = 10): array
    {
        $out = [];
        try {
            $rows = Db::name(self::ALERT_TABLE)->whereIn('type', [self::DB_ALERT_HARD, self::DB_ALERT_WARN])
                ->field('alert_id,type,order_id,message,status,create_time')
                ->order('alert_id desc')->limit(max(1, $limit))->select()->toArray();
            foreach ($rows as $r) {
                $out[] = [
                    'alert_id' => (int)$r['alert_id'],
                    'type' => (string)$r['type'],
                    'order_id' => (int)$r['order_id'],
                    'message' => (string)$r['message'],
                    'status' => (int)$r['status'],
                    'create_time' => (string)$r['create_time'],
                ];
            }
        } catch (\Throwable $e) {
            // 告警表缺失/异常：返回空列表，不阻断 health
        }
        return $out;
    }

    // ==================================================================
    // 告警（企业微信 webhook；dry-run / 降级写 runtime 日志）
    // ==================================================================

    /**
     * 告警触发判定
     * @return array{need:bool,triggers:array}
     */
    public function alertTriggers(array $report): array
    {
        $triggers = [];
        $diffs = (int)($report['diffs'] ?? 0);
        $maxAbs = (int)($report['stats']['max_abs_diff_cents'] ?? 0);
        $checks = (array)($report['checks'] ?? []);
        if ($diffs > 0) $triggers[] = 'diff_rows_gt0(' . $diffs . ')';
        if ($maxAbs > 1) $triggers[] = 'single_diff_gt_0.01(' . $this->fmtCents($maxAbs) . ')';
        if ((int)($checks[self::CHECK_ITEMS] ?? 0) > 0) $triggers[] = 'items_ne_main';
        if ((int)($checks[self::CHECK_NEGATIVE] ?? 0) > 0) $triggers[] = 'negative_net_over_threshold';
        // T10-2 新增触发：硬差异（快照缺失/灰度越界/实付-毛利池/越界钳制/重复冲正）+ 告警项（钳制/封顶/入账/成本漂移/订单缺失）
        $triggerMap = [
            self::CHECK_SNAPSHOT_MISSING => 'snapshot_missing',
            self::CHECK_GRAY_SCOPE => 'gray_scope_violation',
            self::CHECK_ORDER_POOL => 'order_pool_mismatch',
            self::CHECK_GUARD => 'guard_bounds',
            self::CHECK_DUP_REVERSAL => 'duplicate_reversal',
            self::CHECK_CLAMPED => 'guard_clamped',
            self::CHECK_CAPPED => 'subject_capped',
            self::CHECK_INCOME => 'income_unposted_or_mismatch',
            self::CHECK_COST_DRIFT => 'cost_detail_drift',
            self::CHECK_ORDER_MISSING => 'order_missing',
        ];
        foreach ($triggerMap as $k => $name) {
            $n = (int)($checks[$k] ?? 0);
            if ($n > 0) $triggers[] = $name . '(' . $n . ')';
        }
        return ['need' => !empty($triggers), 'triggers' => $triggers];
    }

    /**
     * 企业微信 webhook 地址解析（按优先级；返回空=未配置）
     * 1) CLI --webhook  2) 配置 profit_alert_webhook  3) 环境变量 MSD_PROFIT_ALERT_WEBHOOK
     * 4) /etc/msd-alert.env 的 WEBHOOK=（项目既有告警约定文件）
     */
    public function resolveWebhook(string $override = ''): string
    {
        $override = trim($override);
        if ($override !== '') return $override;
        $cfg = trim((string)$this->configValue(self::WEBHOOK_KEY, ''));
        if ($cfg !== '') return $cfg;
        $env = trim((string)getenv('MSD_PROFIT_ALERT_WEBHOOK'));
        if ($env !== '') return $env;
        $file = '/etc/msd-alert.env';
        if (is_file($file)) {
            $lines = @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
            foreach ($lines as $line) {
                if (preg_match('/^\s*WEBHOOK\s*=\s*(.*)$/', $line, $m)) {
                    $v = trim($m[1], " \t\"'");
                    if ($v !== '') return $v;
                }
            }
        }
        return '';
    }

    /**
     * 构造企业微信消息（markdown；同时保留结构化 payload 供 dry-run/日志）
     * @return array{payload:array,markdown:string,webhook_masked:string,triggers:array}
     */
    public function buildAlertPayload(array $report, string $webhook = ''): array
    {
        $trigger = $this->alertTriggers($report);
        $env = (string)($report['env'] ?? 'unknown');
        $envLabel = $env === 'drill' ? '演练 drill' : ($env === 'test' ? '测试 test' : '生产 prod');
        $scope = (string)($report['scope']['from'] ?? '');
        if ((string)($report['mode'] ?? '') === 'single') {
            $scope = '单笔 order_id=' . (int)($report['scope']['order_id'] ?? 0);
        } elseif ($scope !== '' && $scope !== (string)($report['scope']['to'] ?? '')) {
            $scope .= ' ~ ' . (string)$report['scope']['to'];
        }
        $lines = [];
        $lines[] = '**每食达 · 分润对账告警**（' . $envLabel . '）';
        $lines[] = '> 时间：' . date('Y-m-d H:i:s') . '　范围：' . ($scope === '' ? '全部' : $scope);
        $lines[] = '> 状态：**' . strtoupper((string)$report['status']) . '**　订单：' . (int)$report['orders']
            . '　硬差异：' . (int)$report['diffs'] . ' 行　告警项：' . (int)$report['warnings'];
        if (!empty($trigger['triggers'])) {
            $lines[] = '> 触发：' . implode('；', $trigger['triggers']);
        }
        $checkNames = [
            self::CHECK_ITEMS => '①Σ明细≠主行',
            self::CHECK_SEGMENT => '②Σ三段≠G',
            self::CHECK_NET => '③角色净额不符',
            self::CHECK_CENTS => '④整数分未闭合',
            self::CHECK_ACCOUNT => '⑤账户不一致',
            self::CHECK_ORPHAN => '冲正行孤儿',
            self::CHECK_REV_CHAIN => '冲正记录链',
            self::CHECK_SNAPSHOT_MISSING => '⑦快照缺失',
            self::CHECK_GRAY_SCOPE => '⑦灰度越界',
            self::CHECK_ORDER_POOL => '⑧实付/毛利池不符',
            self::CHECK_GUARD => '⑨越界钳制',
            self::CHECK_CLAMPED => '⑨钳制/缩放事件',
            self::CHECK_CAPPED => '⑨主体封顶',
            self::CHECK_DUP_REVERSAL => '⑩重复冲正',
            self::CHECK_INCOME => '⑪入账异常',
            self::CHECK_COST_DRIFT => '⑧成本明细漂移',
            self::CHECK_ORDER_MISSING => '⑧订单行缺失',
        ];
        $counter = [];
        foreach ((array)($report['diff_rows'] ?? []) as $d) {
            $c = (string)($d['check'] ?? '');
            $counter[$c] = ($counter[$c] ?? 0) + 1;
        }
        if ($counter) {
            $parts = [];
            foreach ($counter as $c => $n) $parts[] = ($checkNames[$c] ?? $c) . '×' . $n;
            $lines[] = '**差异类型**：' . implode('，', $parts);
        }
        $top = array_slice((array)($report['diff_rows'] ?? []), 0, 10);
        if ($top) {
            $lines[] = '';
            $lines[] = '**Top10 差异单**：';
            $i = 0;
            foreach ($top as $d) {
                $i++;
                $lines[] = $i . '. `' . (int)$d['order_id'] . '` ' . ($checkNames[(string)$d['check']] ?? (string)$d['check'])
                    . ' 期望 ' . $d['expected'] . ' / 实际 ' . $d['actual'] . '（差 ' . ($d['diff'] === '' ? '-' : $d['diff']) . '）';
            }
        }
        $stats = (array)($report['stats'] ?? []);
        if (array_key_exists('pool_checked', $stats)) {
            $lines[] = '> 交叉核对：毛利池 ' . (int)$stats['pool_checked'] . ' 单；快照缺失 ' . (int)($stats['missing_snapshots'] ?? 0)
                . '；灰度越界 ' . (int)($stats['gray_scope_violations'] ?? 0) . '；钳制 ' . (int)($stats['clamped_orders'] ?? 0)
                . '；入账异常 ' . (int)($stats['income_unposted_orders'] ?? 0);
        }
        $negTop = array_slice((array)($report['warning_rows'] ?? []), 0, 8);
        if ($negTop) {
            $lines[] = '';
            $lines[] = '**告警项（负毛利/钳制/封顶/未入账/成本漂移等）**：';
            foreach ($negTop as $w) {
                $wc = (string)($w['check'] ?? '');
                $lines[] = '- `' . (int)$w['order_id'] . '` [' . ($checkNames[$wc] ?? $wc) . '] ' . $w['detail'];
            }
        }
        $files = (array)($report['report_files'] ?? []);
        if (!empty($files['json'])) $lines[] = '';
        if (!empty($files['json'])) $lines[] = '报告：' . basename((string)$files['json']) . '（runtime/profit-recon）';
        $markdown = implode("\n", $lines);
        // 企业微信机器人 markdown 上限 4096 字节；text 上限 2048；超长截断
        if (strlen($markdown) > 4000) $markdown = mb_substr($markdown, 0, 1200, 'UTF-8') . "\n…（完整报告见 runtime/profit-recon）";
        $payload = [
            'msgtype' => 'markdown',
            'markdown' => ['content' => $markdown],
        ];
        return [
            'payload' => $payload,
            'markdown' => $markdown,
            'webhook_masked' => $this->maskWebhook($webhook),
            'triggers' => $trigger['triggers'],
        ];
    }

    /**
     * 发送企业微信告警（webhook 不可用 → 写 runtime 日志并返回 failed）
     * @return array{status:string,http_code:int,response:string,webhook_masked:string,log:string,payload:array}
     */
    public function sendAlert(array $report, array $opt = []): array
    {
        $webhook = $this->resolveWebhook((string)($opt['webhook'] ?? ''));
        $built = $this->buildAlertPayload($report, $webhook);
        $mode = (string)($opt['mode'] ?? 'auto');   // auto=有差异才发 / always=无条件发 / dry-run=只打印
        $result = [
            'status' => 'skipped',
            'mode' => $mode,
            'http_code' => 0,
            'response' => '',
            'webhook_masked' => $built['webhook_masked'],
            'payload' => $built['payload'],
            'markdown' => $built['markdown'],
            'triggers' => $built['triggers'],
            'log' => '',
        ];
        $trigger = $this->alertTriggers($report);
        if ($mode === 'never') return array_merge($result, ['status' => 'skipped', 'reason' => 'alert=never']);
        if ($mode === 'auto' && !$trigger['need']) {
            return array_merge($result, ['status' => 'skipped', 'reason' => '无差异/无告警触发条件']);
        }
        if ($mode === 'dry-run' || !empty($opt['dry_run'])) {
            $result['status'] = 'dry_run';
            $result['reason'] = 'dry-run：仅打印 payload（未真实发送）';
            return $result;
        }
        if ($webhook === '') {
            $log = $this->logAlertFailure('未配置企业微信 webhook（CLI --webhook / 配置 ' . self::WEBHOOK_KEY
                . ' / 环境变量 MSD_PROFIT_ALERT_WEBHOOK / /etc/msd-alert.env WEBHOOK 均为空），告警未发送', $built);
            return array_merge($result, ['status' => 'failed', 'reason' => 'no_webhook', 'log' => $log]);
        }
        $json = json_encode($built['payload'], JSON_UNESCAPED_UNICODE);
        $httpCode = 0;
        $body = '';
        try {
            if (function_exists('curl_init')) {
                $ch = curl_init($webhook);
                curl_setopt_array($ch, [
                    CURLOPT_POST => true,
                    CURLOPT_POSTFIELDS => $json,
                    CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_TIMEOUT => 10,
                    CURLOPT_CONNECTTIMEOUT => 5,
                ]);
                $resp = curl_exec($ch);
                $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $err = curl_error($ch);
                curl_close($ch);
                if ($resp === false) $body = 'curl_error: ' . $err;
                else $body = (string)$resp;
            } else {
                $ctx = stream_context_create(['http' => [
                    'method' => 'POST',
                    'header' => "Content-Type: application/json\r\n",
                    'content' => $json,
                    'timeout' => 10,
                ]]);
                $resp = @file_get_contents($webhook, false, $ctx);
                if ($resp === false) {
                    $httpCode = 0;
                    $body = 'stream_error';
                } else {
                    $httpCode = 200;
                    $body = (string)$resp;
                }
            }
        } catch (\Throwable $e) {
            $body = 'exception: ' . $e->getMessage();
        }
        $ok = $httpCode >= 200 && $httpCode < 300 && $this->wecomAckOk($body);
        $result['http_code'] = $httpCode;
        $result['response'] = mb_substr($body, 0, 500);
        if ($ok) {
            $result['status'] = 'sent';
            return $result;
        }
        $log = $this->logAlertFailure('企业微信告警发送失败：http=' . $httpCode . ' response=' . mb_substr($body, 0, 300), $built);
        return array_merge($result, ['status' => 'failed', 'reason' => 'webhook_send_failed', 'log' => $log]);
    }

    /** 企业微信返回体判定（qyapi: {"errcode":0,"errmsg":"ok"}；通用 2xx 空体视为成功） */
    private function wecomAckOk(string $body): bool
    {
        $trim = trim($body);
        if ($trim === '') return true;
        $j = json_decode($trim, true);
        if (is_array($j) && array_key_exists('errcode', $j)) return (int)$j['errcode'] === 0;
        if (is_array($j) && array_key_exists('code', $j)) return (int)$j['code'] === 0;
        return true;    // 非企微格式 webhook：2xx 即视为已投递
    }

    /** 降级：webhook 不可用/发送失败 → runtime 日志（含完整 payload 便于补发） */
    private function logAlertFailure(string $message, array $built): string
    {
        try {
            $dir = $this->resolveRuntimeDir();
            $file = $dir . '/alert-fail.log';
            $line = '[' . date('Y-m-d H:i:s') . '] ' . $message . PHP_EOL
                . '  triggers=' . json_encode($built['triggers'], JSON_UNESCAPED_UNICODE) . PHP_EOL
                . '  payload=' . json_encode($built['payload'], JSON_UNESCAPED_UNICODE) . PHP_EOL;
            @file_put_contents($file, $line, FILE_APPEND);
            return $file;
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * 可选：把差异写入 profit_alert（type=recon_diff）——仅 `--db-alert` 显式开启时调用；
     * 生产默认关闭（对账命令默认不写任何数据库行）。失败不阻断。
     * @return int 写入行数
     */
    public function writeDbAlerts(array $report, int $max = 10): int
    {
        $now = date('Y-m-d H:i:s');
        $todayStart = date('Y-m-d 00:00:00');
        $insert = [];
        foreach (array_slice((array)($report['diff_rows'] ?? []), 0, max(1, $max)) as $d) {
            $msg = '对账差异(' . (string)$d['check'] . ') 期望=' . $d['expected'] . ' 实际=' . $d['actual']
                . ' 差额=' . ($d['diff'] === '' ? '-' : $d['diff']) . ' ' . (string)$d['detail'];
            $insert[] = [
                'type' => self::DB_ALERT_HARD,
                'mer_id' => 0,
                'rule_id' => 0,
                'order_id' => (int)$d['order_id'],
                'message' => mb_substr($msg, 0, 255),
                'status' => 0,
                'create_time' => $now,
                'update_time' => $now,
            ];
        }
        // T10-2：告警项（负毛利/钳制/未入账/成本漂移/订单缺失）同样落站内告警，type=recon_warn
        foreach (array_slice((array)($report['warning_rows'] ?? []), 0, max(1, $max)) as $w) {
            $msg = '对账告警(' . (string)($w['check'] ?? '') . ') ' . (string)($w['detail'] ?? '');
            $insert[] = [
                'type' => self::DB_ALERT_WARN,
                'mer_id' => 0,
                'rule_id' => 0,
                'order_id' => (int)($w['order_id'] ?? 0),
                'message' => mb_substr($msg, 0, 255),
                'status' => 0,
                'create_time' => $now,
                'update_time' => $now,
            ];
        }
        if (!$insert) return 0;
        try {
            // 同日去重：重复执行/重跑同一日期不重复刷屏（同 type+order_id+message 已存在则跳过）
            $exists = [];
            $rows = Db::name(self::ALERT_TABLE)->whereIn('type', [self::DB_ALERT_HARD, self::DB_ALERT_WARN])
                ->where('create_time', '>=', $todayStart)
                ->field('type,order_id,message')->select()->toArray();
            foreach ($rows as $r) {
                $exists[(string)$r['type'] . '|' . (int)$r['order_id'] . '|' . (string)$r['message']] = true;
            }
            $toInsert = [];
            foreach ($insert as $row) {
                $k = $row['type'] . '|' . $row['order_id'] . '|' . $row['message'];
                if (isset($exists[$k])) continue;
                $exists[$k] = true;
                $toInsert[] = $row;
            }
            if ($toInsert) Db::name(self::ALERT_TABLE)->insertAll($toInsert);
            return count($toInsert);
        } catch (\Throwable $e) {
            return 0;
        }
    }

    // ==================================================================
    // 工具
    // ==================================================================

    /** 运行时目录（默认 runtime/profit-recon；仅本仓储的报告/状态文件写此目录） */
    public function resolveRuntimeDir(string $outDir = ''): string
    {
        $dir = trim($outDir);
        if ($dir === '') {
            $dir = rtrim((string)runtime_path(), '/\\') . DIRECTORY_SEPARATOR . 'profit-recon';
        }
        if (!is_dir($dir)) @mkdir($dir, 0775, true);
        if (!is_dir($dir)) throw new \RuntimeException('对账报告目录不可写：' . $dir);
        return rtrim(str_replace('\\', '/', $dir), '/');
    }

    public function reportTag(array $report): string
    {
        $scope = (array)($report['scope'] ?? []);
        $mode = (string)($report['mode'] ?? 'date');
        if ($mode === 'single') $tag = 'single-' . (int)($scope['order_id'] ?? 0);
        else $tag = $mode . '-' . preg_replace('/[^0-9]/', '', (string)($scope['from'] ?? ''))
            . '-' . preg_replace('/[^0-9]/', '', (string)($scope['to'] ?? ''));
        return $tag . '-' . date('Ymd-His');
    }

    private function diff(int $orderId, string $check, string $expected, string $actual, string $diff, string $detail): array
    {
        return [
            'order_id' => $orderId,
            'check' => $check,
            'expected' => $expected,
            'actual' => $actual,
            'diff' => $diff,
            'detail' => $detail,
        ];
    }

    private function warning(int $orderId, string $check, string $type, string $detail): array
    {
        return ['order_id' => $orderId, 'check' => $check, 'type' => $type, 'detail' => $detail];
    }

    private function itemKey(array $item): string
    {
        return implode('|', [
            (string)($item['segment'] ?? ''),
            (string)($item['subject_type'] ?? ''),
            (string)($item['subject_id'] ?? ''),
            (string)($item['role_key'] ?? ''),
        ]);
    }

    private function maxAbsDiffCents(array $diffs): int
    {
        $max = 0;
        foreach ($diffs as $d) {
            $v = (string)($d['diff'] ?? '');
            if ($v === '' || $v === '-') continue;
            $c = abs((int)round((float)str_replace(',', '', $v) * 100));
            if ($c > $max) $max = $c;
        }
        return $max;
    }

    private function engine(): MeishidaProfitV2CalcRepository
    {
        if (!$this->engine) $this->engine = app()->make(MeishidaProfitV2CalcRepository::class);
        return $this->engine;
    }

    private function realTable(string $short): string
    {
        try {
            return Db::name($short)->getTable();
        } catch (\Throwable $e) {
            return 'eb_' . $short;
        }
    }

    /** 金额 → 整数分（四舍五入到分，浮点容差） */
    public function toCents($yuan): int
    {
        return (int)round(((float)$yuan) * 100);
    }

    /** 按百分比取整数分（与引擎 pctCents 同口径：四舍五入到分） */
    private function pctCents(int $cents, $pct): int
    {
        return (int)round($cents * (float)$pct / 100);
    }

    public function fmtCents(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }

    private function isCentsExact($yuan): bool
    {
        $v = (float)$yuan * 100;
        return abs($v - round($v)) < 0.0001;
    }

    private function elapsed(float $started): int
    {
        return (int)round((microtime(true) - $started) * 1000);
    }

    private function maskWebhook(string $url): string
    {
        if ($url === '') return '';
        return (string)preg_replace('/(key=)[A-Za-z0-9_\-]+/', '$1***', $url);
    }

    /** 分段常量（与引擎保持一致） */
    const SEG_PLATFORM = 'platform';
    const SEG_CHANNEL = 'channel';
    const SEG_MERCHANT = 'merchant';
}
