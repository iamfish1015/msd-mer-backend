<?php
// +----------------------------------------------------------------------
// | 每食达 · 分润对账单（只读聚合视图）· 服务层
// ----------------------------------------------------------------------
// 文件：app/common/services/meishida/ProfitStatementService.php
// 归属：profit-statements（对账单：联盟对账单 / 对外合作对账单 / 我的对账单）
//
// 边界（老板 2026-12-21 口径 + lead 边界通知）：
//   ① **对账单不是结算单**：不建表、不落账、不写任何数据；只读聚合 `eb_meishida_order_profit`。
//      结算单由 profit-detail-settle 的 `eb_meishida_settle_bill` 负责；本服务只在表存在时**可选**
//      读它的状态（见 settleFlags），表不存在时降级到 `order_profit.status + profit_batch.status`。
//   ② 两条线靠 `order_profit.line_type` 区分：1=品牌联盟线（散客/自店/联盟跨店）/ 2=对外合作线。
//      该列未部署 → 降级：品牌线 `split_type > 0`、合作线 `rule_mode='new' AND line_id>0`，
//      并在 `degraded[]` 给 `line_type_not_deployed`（页面顶部提示「过渡口径」，不静默）。
//   ③ 联盟圈表（`eb_meishida_profit_alliance[_mer]`）缺失 → 只降级（alliance_table_missing），
//      联盟对账单只出「未归圈」一行，**不让缺表把整页打成错误态**。
//   ④ 金额：DB 是 decimal(12,2) 元；本服务**统一换算整数分**返回（`*_cents`），前端只做展示。
//      平台/绑定方 = Σ truncate(G × 快照比例)；成交方 = ΣG − 平台 − 绑定方（**尾差归成交方**，与 v2 引擎一致）。
//   ⑤ 已排除测试单（`is_test=0`）与已冲正（`status=3`）；分润记录 status：1待结算 2已结算 3已冲正。
//   ⑥ 全只读：本文件内不存在任何 INSERT / UPDATE / DELETE / DDL。
//
// 依赖（生产现状，见 _schema/schema-20261218.sql）：
//   eb_meishida_order_profit   （54+ 列，含 split_type 前的 6 列由 S0 补；line_type 由对外合作线补）
//   eb_meishida_profit_batch   （周结批次：status 1已生成 2已确认 3已作废）
//   eb_meishida_profit_line    （V4.1 本店职人合作线，非对外合作线；仅用于兜底展示职人名）
//   eb_merchant                （mer_name）
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use think\facade\Db;
use think\facade\Log;

class ProfitStatementService
{
    /** 分润记录表 */
    public const T_PROFIT = 'eb_meishida_order_profit';
    /** 周结批次 */
    public const T_BATCH = 'eb_meishida_profit_batch';
    /** 联盟圈 */
    public const T_ALLIANCE = 'eb_meishida_profit_alliance';
    /** 联盟成员 */
    public const T_ALLIANCE_MER = 'eb_meishida_profit_alliance_mer';
    /** 商户主表 */
    public const T_MERCHANT = 'eb_merchant';
    /** 结算单（profit-detail-settle 建；可缺） */
    public const T_SETTLE_BILL = 'eb_meishida_settle_bill';
    /** 对外合作绑定（profit-external-line 建；可缺） */
    public const T_EXTERNAL_BIND = 'eb_meishida_profit_external_bind';
    /** 分润记录 status 文案 */
    public const STATUS_TEXT = [1 => '待结算', 2 => '已结算', 3 => '已冲正'];
    /** 单型文案（旧三分法，仅兼容保留；两线口径用 LINE_LABEL_*） */
    public const SPLIT_TEXT = [1 => '散客单', 2 => '自店单', 3 => '联盟跨店单'];

    /** 两线口径行标签（fix wave 2 · E1）：profit_line='' → 历史快照；natural → 自然单；alliance → 联盟内单 */
    public const LINE_LABEL_NATURAL = '自然单';
    public const LINE_LABEL_ALLIANCE = '联盟内单';
    public const LINE_LABEL_LEGACY = '历史快照';

    /** 口径说明（页面「计算方式」直接展示，避免运营问技术） */
    public const CALIBER_ALLIANCE = '两线口径：自然单 / 联盟内单（绑定商户 / 成交商户）/ 历史快照；GMV=分润单结算价合计（实付−运费）；金额按成交快照复算；已排除测试单';
    public const CALIBER_EXTERNAL = '历史快照口径：分润按快照金额计；平台分润佣金/分润对象取成交快照，商户毛利=可分配利润−平台分润佣金−分润对象佣金';
    public const CALIBER_MINE = '我拿多少=成交单（可分配利润−平台分润佣金）+作为绑定方（非成交方）拿的绑定商户分润；已结算=批次已确认';

    /** @var array<string,bool>|null 结构探测结果（单请求内只探一次） */
    private $schema = null;
    /** @var array<string,bool> 本次调用内退款冲正读失败等动态降级标记 */
    private $extraDegraded = [];

    // ==================================================================
    // 结构探测（决定用哪套 SQL；缺列/缺表只降级，不抛）
    // ==================================================================

    /**
     * 结构探测：哪些新列/新表已部署。
     * 用 information_schema 一次查完（只读），失败则全部按「未部署」处理（比抛错安全）。
     *
     * @return array<string,bool>
     */
    public function schema(): array
    {
        if ($this->schema !== null) {
            return $this->schema;
        }
        $out = [
            'line_type' => false,
            'split_type' => false,
            'bind_mer_id' => false,
            'bind_rate' => false,
            'deal_rate' => false,
            'alliance' => false,
            'alliance_mer' => false,
            'settle_bill' => false,
            'external_bind' => false,
        ];
        try {
            $cols = Db::query(
                "SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?",
                [self::T_PROFIT]
            );
            $names = [];
            foreach ($cols as $row) {
                $names[strtolower((string)($row['COLUMN_NAME'] ?? ''))] = true;
            }
            foreach (['line_type', 'split_type', 'bind_mer_id', 'bind_rate', 'deal_rate'] as $c) {
                $out[$c] = isset($names[$c]);
            }
            $tables = Db::query(
                "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (?,?,?,?)",
                [self::T_ALLIANCE, self::T_ALLIANCE_MER, self::T_SETTLE_BILL, self::T_EXTERNAL_BIND]
            );
            $tn = [];
            foreach ($tables as $row) {
                $tn[strtolower((string)($row['TABLE_NAME'] ?? ''))] = true;
            }
            $out['alliance'] = isset($tn[strtolower(self::T_ALLIANCE)]);
            $out['alliance_mer'] = isset($tn[strtolower(self::T_ALLIANCE_MER)]);
            $out['settle_bill'] = isset($tn[strtolower(self::T_SETTLE_BILL)]);
            $out['external_bind'] = isset($tn[strtolower(self::T_EXTERNAL_BIND)]);
        } catch (\Throwable $e) {
            /* 探测失败：按未部署处理（走过渡口径 + 降级提示），绝不让页面 500 */
            try {
                Log::warning('[profit.statement] schema probe failed: ' . $e->getMessage());
            } catch (\Throwable $ignore) {
            }
        }
        return $this->schema = $out;
    }

    /** 降级码（严格只报「确实缺」的，不虚报） */
    public function degradedCodes(): array
    {
        $s = $this->schema();
        $out = [];
        if (!$s['line_type']) {
            $out[] = 'line_type_not_deployed';
        }
        if (!$s['split_type'] || !$s['bind_mer_id'] || !$s['bind_rate'] || !$s['deal_rate']) {
            $out[] = 'split_v2_not_deployed';
        }
        if (!$s['alliance'] || !$s['alliance_mer']) {
            $out[] = 'alliance_table_missing';
        }
        if (!$s['settle_bill']) {
            $out[] = 'settle_bill_table_missing';
        }
        if (!$s['external_bind']) {
            $out[] = 'external_bind_table_missing';
        }
        $out[] = 'recompute_tail_deal';
        foreach (array_keys($this->extraDegraded) as $d) {
            $out[] = $d;
        }
        return array_values(array_unique($out));
    }

    /**
     * 读取退款冲正净额（只读；同 SettleBill/ProfitBatch 的 refundDeltas 口径）。
     * 表不可用 / 读异常 → 返回 [] 并记 dynamic degraded: refund_deltas_read_failed（不静默）。
     * @return array<int,array{platform:int,channel:int,merchant:array<string,int>,roles:array<string,int>,total:int}>
     */
    private function refundDeltasOf(array $profitIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $profitIds))));
        if (!$ids) {
            return [];
        }
        try {
            /** @var \app\common\repositories\meishida\ProfitRefundReversalRepository $rev */
            $rev = app()->make(\app\common\repositories\meishida\ProfitRefundReversalRepository::class);
            if (!$rev->tableReady()) {
                $this->extraDegraded['refund_deltas_read_failed'] = true;
                return [];
            }
            return $rev->refundDeltas($ids);
        } catch (\Throwable $e) {
            $this->extraDegraded['refund_deltas_read_failed'] = true;
            try {
                Log::warning('[profit.statement] refund deltas read failed: ' . $e->getMessage());
            } catch (\Throwable $ignore) {
            }
            return [];
        }
    }

    // ==================================================================
    // ① 平台 · 联盟对账单（按联盟圈聚合）
    // ==================================================================

    /**
     * @param array{period?:string,alliance_id?:string,keyword?:string,page?:int,pageSize?:int} $q
     * @return array{data:array,degraded:array}
     */
    public function allianceStatement(array $q): array
    {
        $this->extraDegraded = [];
        $s = $this->schema();
        [$from, $to] = $this->periodRange((string)($q['period'] ?? ''));
        $page = max(1, (int)($q['page'] ?? 1));
        $pageSize = min(100, max(1, (int)($q['pageSize'] ?? 20)));
        $degraded = $this->degradedCodes();

        $rows = [];
        if ($s['split_type'] && $s['bind_mer_id'] && $s['bind_rate'] && $s['deal_rate']) {
            $rows = $this->allianceAggRows($from, $to, $q, $s);
        } else {
            /* 过渡口径：v2 数据层未部署 → 联盟圈维度不可算，只出「未归圈」一行（有数就给，不编造联盟圈） */
            $natural = $this->naturalAggRow($from, $to);
            if ($natural !== null) {
                $rows[] = $natural;
            }
        }

        $keyword = trim((string)($q['keyword'] ?? ''));
        $allianceId = trim((string)($q['alliance_id'] ?? ''));
        if ($keyword !== '' || $allianceId !== '') {
            $rows = array_values(array_filter($rows, static function ($r) use ($keyword, $allianceId) {
                if ($allianceId !== '' && (string)$r['alliance_id'] !== $allianceId) {
                    return false;
                }
                if ($keyword !== '' && mb_stripos((string)$r['alliance_name'], $keyword) === false
                    && (string)$r['alliance_id'] !== $keyword) {
                    return false;
                }
                return true;
            }));
        }

        $totals = $this->sumTotals($rows);
        $total = count($rows);
        $list = array_slice($rows, ($page - 1) * $pageSize, $pageSize);
        $degraded = $this->degradedCodes();

        return ['data' => [
            'period' => $this->periodInfo((string)($q['period'] ?? '')),
            'list' => $list,
            'total' => $total,
            'page' => $page,
            'pageSize' => $pageSize,
            'summary' => array_merge($totals, [
                'alliance_count' => $total,
                'mer_count' => array_sum(array_column($rows, 'mer_count')),
                'diff_alliance_count' => count(array_filter($rows, static function ($r) {
                    return (int)$r['diff_cents'] !== 0;
                })),
                'pending_count' => array_sum(array_column($rows, 'pending_count')),
                'settled_count' => array_sum(array_column($rows, 'settled_count')),
            ]),
            'caliber' => self::CALIBER_ALLIANCE,
            'degraded' => $degraded,
        ], 'degraded' => $degraded];
    }

    /**
     * 平台对账单聚合（fix wave 2 · E1 两线口径）：按 profit_line 分桶
     *   natural → 自然单；alliance → 联盟内单；'' → 历史快照。
     * fix wave 3 · S3-N5：逐单先叠加退款冲正净额（platform / total / bind 桶，同源 refundDeltas），再按桶汇总。
     * 数值口径：GMV=Σsettle_amount；平台分润佣金=Σ(platform_fee+冲正)；
     * 绑定商户分润=Σ(TRUNCATE(profit_amount×bind_rate/100,2)+bind冲正)；
     * 成交商户分润=分润池(profit_amount+total冲正) − 平台分润佣金 − 绑定商户分润。
     */
    private function allianceAggRows(string $from, string $to, array $q, array $s): array
    {
        $lineCond = $s['line_type'] ? 'op.line_type = 1' : 'op.rule_mode = ?';
        // 占位顺序必须与 SQL 文本一致：lineCond(?) → create_time >= ? → create_time <= ?
        $binds = [];
        if (!$s['line_type']) {
            $binds[] = 'new';
        }
        $binds[] = $from;
        $binds[] = $to;

        $sql = "SELECT op.id, op.mer_id, op.profit_line, op.bind_mer_id, op.split_type, op.status,
                op.settle_amount, op.profit_amount, op.platform_fee, op.bind_rate
            FROM " . self::T_PROFIT . " op
            WHERE {$lineCond}
              AND op.create_time >= ? AND op.create_time <= ?
              AND op.is_test = 0 AND op.status <> 3
            ORDER BY op.id ASC";

        try {
            $raw = Db::query($sql, $binds);
        } catch (\Throwable $e) {
            try {
                Log::warning('[profit.statement] alliance agg failed: ' . $e->getMessage());
            } catch (\Throwable $ignore) {
            }
            return [];
        }
        $deltas = $this->refundDeltasOf(array_map(static fn($r) => (int)$r['id'], $raw));
        $buckets = [];
        foreach ($raw as $r) {
            $plRaw = (string)($r['profit_line'] ?? '');
            $pl = ($plRaw === 'natural' || $plRaw === 'alliance') ? $plRaw : '';
            $bucket = $this->lineBucketOf($pl);
            $k = $bucket['key'];
            if (!isset($buckets[$k])) {
                $buckets[$k] = [
                    'mer_set' => [], 'order_count' => 0, 'gmv' => 0, 'platform' => 0, 'bind' => 0, 'gross' => 0,
                    'natural_cnt' => 0, 'self_cnt' => 0, 'cross_cnt' => 0, 'pending_cnt' => 0, 'settled_cnt' => 0,
                ];
            }
            $pid = (int)$r['id'];
            $rd = $deltas[$pid] ?? null;
            $profitCents = (int)round((float)($r['profit_amount'] ?? 0) * 100);
            $bindRateH = (int)round((float)($r['bind_rate'] ?? 0) * 100);
            $bindOrig = $bindRateH > 0 ? intdiv($profitCents * $bindRateH, 10000) : 0;
            $bindDelta = $this->refundBucketCents($rd, 'bind', (int)($r['bind_mer_id'] ?? 0));
            $buckets[$k]['mer_set'][(int)$r['mer_id']] = true;
            $buckets[$k]['order_count']++;
            $buckets[$k]['gmv'] += $this->cents($r['settle_amount'] ?? 0);
            $buckets[$k]['platform'] += $this->cents($r['platform_fee'] ?? 0) + (int)($rd['platform'] ?? 0);
            $buckets[$k]['bind'] += $bindOrig + $bindDelta;
            $buckets[$k]['gross'] += $profitCents + (int)($rd['total'] ?? 0);
            $st = (int)($r['split_type'] ?? 0);
            if ($st === 1) {
                $buckets[$k]['natural_cnt']++;
            } elseif ($st === 2) {
                $buckets[$k]['self_cnt']++;
            } elseif ($st === 3) {
                $buckets[$k]['cross_cnt']++;
            }
            $rs = (int)($r['status'] ?? 0);
            if ($rs === 1) {
                $buckets[$k]['pending_cnt']++;
            } elseif ($rs === 2) {
                $buckets[$k]['settled_cnt']++;
            }
        }

        $rows = [];
        foreach ($buckets as $k => $b) {
            $bucket = $this->lineBucketOf($k === 'legacy' ? '' : $k);
            $platform = (int)$b['platform'];
            $bind = (int)$b['bind'];
            $gross = (int)$b['gross'];
            $rows[] = [
                'alliance_id' => $bucket['id'],
                'alliance_name' => $bucket['label'],
                'line_key' => $bucket['key'],
                'line_label' => $bucket['label'],
                'profit_line' => $bucket['pl'],
                'mer_count' => count($b['mer_set']),
                'order_count' => (int)$b['order_count'],
                'gmv_cents' => (int)$b['gmv'],
                'gross_cents' => $gross,
                'platform_fee_cents' => $platform,
                'bind_fee_cents' => $bind,
                'deal_fee_cents' => $gross - $platform - $bind,
                'split_mix' => [
                    'natural' => (int)$b['natural_cnt'],
                    'self' => (int)$b['self_cnt'],
                    'cross' => (int)$b['cross_cnt'],
                ],
                'pending_count' => (int)$b['pending_cnt'],
                'settled_count' => (int)$b['settled_cnt'],
                'diff_cents' => $this->diffOf(0, $gross, $platform, $bind),
            ];
        }
        // 固定展示顺序：自然单 → 联盟内单 → 历史快照
        $order = ['natural' => 0, 'alliance' => 1, 'legacy' => 2];
        usort($rows, static function ($a, $b) use ($order) {
            return ($order[$a['line_key']] ?? 9) <=> ($order[$b['line_key']] ?? 9);
        });
        return $rows;
    }

    /** 从退款冲正聚合里取某商户某桶（bind/deal）的整数分冲减；指定商户无键时回退累加全部同桶（防御） */
    private function refundBucketCents(?array $rd, string $bucket, int $merId = 0): int
    {
        if (!$rd) {
            return 0;
        }
        $map = (array)($rd['merchant'] ?? []);
        if ($merId > 0 && array_key_exists($merId . '|' . $bucket, $map)) {
            return (int)$map[$merId . '|' . $bucket];
        }
        $sum = 0;
        foreach ($map as $key => $v) {
            if (substr((string)$key, -strlen('|' . $bucket)) === '|' . $bucket) {
                $sum += (int)$v;
            }
        }
        return $sum;
    }

    /** profit_line 值 → 两线桶（key/label/id/pl） */
    private function lineBucketOf(string $profitLine): array
    {
        if ($profitLine === 'natural') {
            return ['key' => 'natural', 'label' => self::LINE_LABEL_NATURAL, 'id' => 1, 'pl' => 'natural'];
        }
        if ($profitLine === 'alliance') {
            return ['key' => 'alliance', 'label' => self::LINE_LABEL_ALLIANCE, 'id' => 2, 'pl' => 'alliance'];
        }
        return ['key' => 'legacy', 'label' => self::LINE_LABEL_LEGACY, 'id' => 3, 'pl' => ''];
    }

    /** 过渡口径：两线列未部署时给一行「历史快照」（全部旧快照记录） */
    private function naturalAggRow(string $from, string $to): ?array
    {
        $sql = "SELECT COUNT(*) AS order_count,
                COALESCE(SUM(op.settle_amount), 0) AS gmv,
                COALESCE(SUM(op.platform_fee), 0) AS platform_fee,
                COALESCE(SUM(op.profit_amount), 0) AS gross,
                SUM(op.status = 1) AS pending_cnt,
                SUM(op.status = 2) AS settled_cnt
            FROM " . self::T_PROFIT . " op
            WHERE op.create_time >= ? AND op.create_time <= ? AND op.is_test = 0 AND op.status <> 3";
        try {
            $r = Db::query($sql, [$from, $to]);
        } catch (\Throwable $e) {
            return null;
        }
        $r = $r[0] ?? null;
        if (!$r || (int)$r['order_count'] === 0) {
            return null;
        }
        $platform = $this->cents($r['platform_fee'] ?? 0);
        $gross = $this->cents($r['gross'] ?? 0);
        return [
            'alliance_id' => 3,
            'alliance_name' => self::LINE_LABEL_LEGACY,
            'line_key' => 'legacy',
            'line_label' => self::LINE_LABEL_LEGACY,
            'profit_line' => '',
            'mer_count' => 0,
            'order_count' => (int)$r['order_count'],
            'gmv_cents' => $this->cents($r['gmv'] ?? 0),
            'gross_cents' => $gross,
            'platform_fee_cents' => $platform,
            'bind_fee_cents' => 0,
            'deal_fee_cents' => $gross - $platform,
            'split_mix' => ['natural' => 0, 'self' => 0, 'cross' => 0],
            'pending_count' => (int)($r['pending_cnt'] ?? 0),
            'settled_count' => (int)($r['settled_cnt'] ?? 0),
            'diff_cents' => 0,
        ];
    }

    // ==================================================================
    // ② 平台 · 联盟对账明细（按商户拆分）
    // ==================================================================

    /** @return array{data:array,degraded:array} */
    public function allianceDetail(int $allianceId, array $q = []): array
    {
        $this->extraDegraded = [];
        $s = $this->schema();
        [$from, $to] = $this->periodRange((string)($q['period'] ?? ''));
        $degraded = $this->degradedCodes();
        $list = [];
        // alliance_id 在两线口径下作为分桶选择器：1=自然单 / 2=联盟内单 / 3=历史快照；其他值=全部
        $bucketMap = [1 => 'natural', 2 => 'alliance', 3 => 'legacy'];
        $bucketKey = $bucketMap[$allianceId] ?? '';
        $header = $bucketKey !== '' ? $this->lineBucketOf($bucketKey === 'legacy' ? '' : $bucketKey) : null;

        if ($s['split_type'] && $s['bind_mer_id'] && $s['bind_rate'] && $s['deal_rate']) {
            $lineCond = $s['line_type'] ? 'op.line_type = 1' : 'op.rule_mode = ?';
            $binds = [];
            if (!$s['line_type']) {
                $binds[] = 'new';
            }
            $binds[] = $from;
            $binds[] = $to;
            $sql = "SELECT op.id, op.mer_id, op.profit_line, op.bind_mer_id, op.split_type, op.status,
                    op.settle_amount, op.profit_amount, op.platform_fee, op.bind_rate
                FROM " . self::T_PROFIT . " op
                WHERE {$lineCond} AND op.create_time >= ? AND op.create_time <= ?
                  AND op.is_test = 0 AND op.status <> 3
                ORDER BY op.id ASC";
            try {
                $raw = Db::query($sql, $binds);
            } catch (\Throwable $e) {
                try {
                    Log::warning('[profit.statement] alliance detail failed: ' . $e->getMessage());
                } catch (\Throwable $ignore) {
                }
                $raw = [];
            }
            // S3-N5：只保留所选桶的行，再叠加退款冲正净额后按商户聚合
            $bucketRaw = [];
            foreach ($raw as $r) {
                $plRaw = (string)($r['profit_line'] ?? '');
                $pl = ($plRaw === 'natural' || $plRaw === 'alliance') ? $plRaw : '';
                if ($bucketKey !== '') {
                    $want = $bucketKey === 'legacy' ? '' : $bucketKey;
                    if ($pl !== $want) {
                        continue;
                    }
                }
                $bucketRaw[] = $r;
            }
            $deltas = $this->refundDeltasOf(array_map(static fn($r) => (int)$r['id'], $bucketRaw));
            $byMer = [];
            foreach ($bucketRaw as $r) {
                $mid = (int)$r['mer_id'];
                if (!isset($byMer[$mid])) {
                    $byMer[$mid] = [
                        'mer_id' => $mid, 'order_count' => 0, 'gmv' => 0, 'gross' => 0, 'platform' => 0, 'bind' => 0,
                        'natural_cnt' => 0, 'self_cnt' => 0, 'cross_cnt' => 0, 'pending_cnt' => 0, 'settled_cnt' => 0,
                    ];
                }
                $pid = (int)$r['id'];
                $rd = $deltas[$pid] ?? null;
                $profitCents = (int)round((float)($r['profit_amount'] ?? 0) * 100);
                $bindRateH = (int)round((float)($r['bind_rate'] ?? 0) * 100);
                $bindOrig = $bindRateH > 0 ? intdiv($profitCents * $bindRateH, 10000) : 0;
                $bindDelta = $this->refundBucketCents($rd, 'bind', (int)($r['bind_mer_id'] ?? 0));
                $byMer[$mid]['order_count']++;
                $byMer[$mid]['gmv'] += $this->cents($r['settle_amount'] ?? 0);
                $byMer[$mid]['platform'] += $this->cents($r['platform_fee'] ?? 0) + (int)($rd['platform'] ?? 0);
                $byMer[$mid]['bind'] += $bindOrig + $bindDelta;
                $byMer[$mid]['gross'] += $profitCents + (int)($rd['total'] ?? 0);
                $st = (int)($r['split_type'] ?? 0);
                if ($st === 1) {
                    $byMer[$mid]['natural_cnt']++;
                } elseif ($st === 2) {
                    $byMer[$mid]['self_cnt']++;
                } elseif ($st === 3) {
                    $byMer[$mid]['cross_cnt']++;
                }
                $rs = (int)($r['status'] ?? 0);
                if ($rs === 1) {
                    $byMer[$mid]['pending_cnt']++;
                } elseif ($rs === 2) {
                    $byMer[$mid]['settled_cnt']++;
                }
            }
            $roleText = $bucketKey === 'natural' ? '成交商户' : ($bucketKey === 'alliance' ? '联盟内单商户' : ($bucketKey === 'legacy' ? '历史快照商户' : '商户'));
            $aggRows = array_values($byMer);
            usort($aggRows, static function ($a, $b) {
                $c = $b['platform'] <=> $a['platform'];
                return $c !== 0 ? $c : ($a['mer_id'] <=> $b['mer_id']);
            });
            foreach ($aggRows as $r) {
                $platform = (int)$r['platform'];
                $bind = (int)$r['bind'];
                $gross = (int)$r['gross'];
                $list[] = [
                    'mer_id' => (int)$r['mer_id'],
                    'mer_name' => $this->merName((int)$r['mer_id']),
                    'role_text' => $roleText,
                    'order_count' => (int)$r['order_count'],
                    'gmv_cents' => (int)$r['gmv'],
                    'gross_cents' => $gross,
                    'platform_fee_cents' => $platform,
                    'bind_fee_cents' => $bind,
                    'deal_fee_cents' => $gross - $platform - $bind,
                    'split_mix' => [
                        'natural' => (int)$r['natural_cnt'],
                        'self' => (int)$r['self_cnt'],
                        'cross' => (int)$r['cross_cnt'],
                    ],
                    'pending_count' => (int)$r['pending_cnt'],
                    'settled_count' => (int)$r['settled_cnt'],
                    'diff_cents' => 0,
                ];
            }
        }
        $degraded = $this->degradedCodes();

        $alliance = [
            'alliance_id' => $allianceId,
            'alliance_name' => $header !== null ? (string)$header['label'] : '分润两线',
            'line_key' => $header !== null ? (string)$header['key'] : '',
            'line_label' => $header !== null ? (string)$header['label'] : '',
            'owner_mer_id' => 0,
            'owner_mer_name' => '',
            'member_count' => count($list),
        ];

        return ['data' => [
            'period' => $this->periodInfo((string)($q['period'] ?? '')),
            'alliance' => $alliance,
            'list' => $list,
            'totals' => $this->sumTotals($list),
            'caliber' => '按商户拆分：联盟内单绑定商户分润归绑定商户，成交商户分润归成交商户；平台分润佣金不落商户',
            'degraded' => $degraded,
        ], 'degraded' => $degraded];
    }

    // ==================================================================
    // ③ 平台 · 对外合作对账单（商户 × 外部职人）
    // ==================================================================

    /** @return array{data:array,degraded:array} */
    public function externalStatement(array $q): array
    {
        $this->extraDegraded = [];
        $s = $this->schema();
        [$from, $to] = $this->periodRange((string)($q['period'] ?? ''));
        $page = max(1, (int)($q['page'] ?? 1));
        $pageSize = min(100, max(1, (int)($q['pageSize'] ?? 20)));
        $degraded = $this->degradedCodes();

        $lineCond = $s['line_type']
            ? 'op.line_type = 2'
            : "op.rule_mode = 'new' AND op.line_id > 0 AND op.distributor_uid > 0";
        $binds = [$from, $to];
        $kw = trim((string)($q['keyword'] ?? ''));
        $where = '';
        if ($kw !== '') {
            /* 关键字：商户名 / 职人名 / 职人 uid（uid 走数字匹配，防注入用参数化） */
            $where .= " AND (m.mer_name LIKE ? OR op.distributor_name LIKE ? OR CAST(op.distributor_uid AS CHAR) = ?)";
            $like = '%' . $kw . '%';
            $binds[] = $like;
            $binds[] = $like;
            $binds[] = $kw;
        }
        if (trim((string)($q['mer_id'] ?? '')) !== '') {
            $where .= ' AND op.mer_id = ?';
            $binds[] = (int)$q['mer_id'];
        }
        if (trim((string)($q['distributor_uid'] ?? '')) !== '') {
            $where .= ' AND op.distributor_uid = ?';
            $binds[] = (int)$q['distributor_uid'];
        }

        /* 逐单取行后在 PHP 聚合（S3-N5：叠加退款冲正净额；比例取最近一单快照 op.platform_rate/distributor_rate） */
        $sql = "SELECT op.id, op.mer_id, m.mer_name, op.distributor_uid, op.distributor_name,
                op.settle_amount, op.profit_amount, op.platform_fee, op.distributor_fee, op.merchant_gross,
                op.status, op.batch_no, op.platform_rate, op.distributor_rate
            FROM " . self::T_PROFIT . " op
            LEFT JOIN " . self::T_MERCHANT . " m ON m.mer_id = op.mer_id
            WHERE {$lineCond} AND op.create_time >= ? AND op.create_time <= ?
              AND op.is_test = 0 AND op.status <> 3 {$where}
            ORDER BY op.id ASC";

        $raw = [];
        try {
            $raw = Db::query($sql, $binds);
        } catch (\Throwable $e) {
            try {
                Log::warning('[profit.statement] external agg failed: ' . $e->getMessage());
            } catch (\Throwable $ignore) {
            }
            $raw = [];
        }
        $deltas = $this->refundDeltasOf(array_map(static fn($r) => (int)$r['id'], $raw));
        $groups = [];
        foreach ($raw as $r) {
            $mid = (int)$r['mer_id'];
            $uid = (int)$r['distributor_uid'];
            $gk = $mid . '|' . $uid;
            if (!isset($groups[$gk])) {
                $groups[$gk] = [
                    'mer_id' => $mid, 'mer_name' => '', 'distributor_uid' => $uid, 'distributor_name' => '',
                    'order_count' => 0, 'gmv' => 0, 'gross' => 0, 'platform' => 0, 'dist' => 0, 'merchant' => 0,
                    'pending_cnt' => 0, 'settled_cnt' => 0, 'batch_no' => '',
                    'platform_rate' => null, 'distributor_rate' => null,
                ];
            }
            $pid = (int)$r['id'];
            $rd = $deltas[$pid] ?? null;
            $g = &$groups[$gk];
            $mn = (string)($r['mer_name'] ?? '');
            if ($mn !== '' && strcmp($mn, $g['mer_name']) > 0) {
                $g['mer_name'] = $mn;
            }
            $dn = (string)($r['distributor_name'] ?? '');
            if ($dn !== '' && strcmp($dn, $g['distributor_name']) > 0) {
                $g['distributor_name'] = $dn;
            }
            $g['order_count']++;
            $g['gmv'] += $this->cents($r['settle_amount'] ?? 0);
            $g['gross'] += $this->cents($r['profit_amount'] ?? 0) + (int)($rd['total'] ?? 0);
            $g['platform'] += $this->cents($r['platform_fee'] ?? 0) + (int)($rd['platform'] ?? 0);
            $g['dist'] += $this->cents($r['distributor_fee'] ?? 0) + (int)($rd['channel'] ?? 0);
            $g['merchant'] += $this->cents($r['merchant_gross'] ?? 0) + $this->refundBucketCents($rd, 'deal', $mid);
            if ((int)$r['status'] === 1) {
                $g['pending_cnt']++;
            } elseif ((int)$r['status'] === 2) {
                $g['settled_cnt']++;
            }
            $bn = (string)($r['batch_no'] ?? '');
            if ($bn !== '' && strcmp($bn, $g['batch_no']) > 0) {
                $g['batch_no'] = $bn;
            }
            // 最近一单（ORDER BY op.id ASC → 后写覆盖）= GROUP_CONCAT(... ORDER BY op.id DESC) 第一条
            $g['platform_rate'] = $this->numOrNull($r['platform_rate'] ?? null);
            $g['distributor_rate'] = $this->numOrNull($r['distributor_rate'] ?? null);
            unset($g);
        }
        $rows = [];
        $bindRates = $s['external_bind'] ? $this->externalBindRates() : [];
        foreach ($groups as $r) {
            $merId = (int)$r['mer_id'];
            $uid = (int)$r['distributor_uid'];
            $gross = (int)$r['gross'];
            $platform = (int)$r['platform'];
            $dist = (int)$r['dist'];
            $merchantFee = (int)$r['merchant'];
            if ($merchantFee === 0 && $gross > 0) {
                /* 快照缺失时按恒等式回退（平台/分润对象有了，差值归商户） */
                $merchantFee = $gross - $platform - $dist;
            }
            $rate = $bindRates[$merId . ':' . $uid] ?? null;
            // 比例口径：历史快照不追溯 → 优先用快照比例（op.platform_rate / op.distributor_rate）；
            // 仅当快照列为空（老快照）时才回退到当前生效绑定比例。
            $snapPlatform = $r['platform_rate'];
            $snapDist = $r['distributor_rate'];
            $platformRate = $snapPlatform !== null ? $snapPlatform : ($rate['platform_rate'] ?? null);
            $distributorRate = $snapDist !== null ? $snapDist : ($rate['bind_rate'] ?? null);
            $merchantRate = ($platformRate !== null && $distributorRate !== null)
                ? round(100 - $platformRate - $distributorRate, 2)
                : ($rate['merchant_rate'] ?? null);
            $rows[] = [
                'key' => 'ext-' . $merId . '-' . $uid,
                'line_label' => self::LINE_LABEL_LEGACY,
                'profit_line' => '',
                'mer_id' => $merId,
                'mer_name' => (string)$r['mer_name'],
                'distributor_uid' => $uid,
                'distributor_name' => (string)$r['distributor_name'],
                'platform_rate' => $platformRate,
                'distributor_rate' => $distributorRate,
                'merchant_rate' => $merchantRate,
                'order_count' => (int)$r['order_count'],
                'gmv_cents' => (int)$r['gmv'],
                'gross_cents' => $gross,
                'platform_fee_cents' => $platform,
                'merchant_fee_cents' => $merchantFee,
                'distributor_fee_cents' => $dist,
                'pending_count' => (int)$r['pending_cnt'],
                'settled_count' => (int)$r['settled_cnt'],
                'batch_no' => (string)$r['batch_no'],
                'diff_cents' => 0,
            ];
        }
        usort($rows, static function ($a, $b) {
            $c = $b['distributor_fee_cents'] <=> $a['distributor_fee_cents'];
            return $c !== 0 ? $c : ($a['mer_id'] <=> $b['mer_id']);
        });
        $degraded = $this->degradedCodes();

        $summary = [
            'mer_count' => count(array_unique(array_column($rows, 'mer_id'))),
            'distributor_count' => count(array_unique(array_column($rows, 'distributor_uid'))),
            'order_count' => array_sum(array_column($rows, 'order_count')),
            'gmv_cents' => array_sum(array_column($rows, 'gmv_cents')),
            'gross_cents' => array_sum(array_column($rows, 'gross_cents')),
            'platform_fee_cents' => array_sum(array_column($rows, 'platform_fee_cents')),
            'merchant_fee_cents' => array_sum(array_column($rows, 'merchant_fee_cents')),
            'distributor_fee_cents' => array_sum(array_column($rows, 'distributor_fee_cents')),
            'pending_count' => array_sum(array_column($rows, 'pending_count')),
            'settled_count' => array_sum(array_column($rows, 'settled_count')),
            'diff_count' => count(array_filter($rows, static function ($r) {
                return (int)$r['diff_cents'] !== 0;
            })),
        ];

        return ['data' => [
            'period' => $this->periodInfo((string)($q['period'] ?? '')),
            'list' => array_slice($rows, ($page - 1) * $pageSize, $pageSize),
            'total' => count($rows),
            'page' => $page,
            'pageSize' => $pageSize,
            'summary' => $summary,
            'caliber' => self::CALIBER_EXTERNAL,
            'degraded' => $degraded,
        ], 'degraded' => $degraded];
    }

    /** 旧对外合作线绑定表（仅历史只读口径用）→ [mer:uid => [platform_rate, bind_rate, merchant_rate]] */
    private function externalBindRates(): array
    {
        $out = [];
        try {
            $rows = Db::query("SELECT mer_id, staff_uid, bind_rate, platform_rate FROM " . self::T_EXTERNAL_BIND . " WHERE status = 1");
            foreach ($rows as $r) {
                $platform = $this->numOrNull($r['platform_rate'] ?? null);
                $bind = $this->numOrNull($r['bind_rate'] ?? null);
                $merchantRate = ($platform === null || $bind === null) ? null : (100 - $platform - $bind);
                $out[(int)$r['mer_id'] . ':' . (int)$r['staff_uid']] = [
                    'platform_rate' => $platform,
                    'bind_rate' => $bind,
                    'merchant_rate' => $merchantRate,
                ];
            }
        } catch (\Throwable $e) {
            /* 表结构可能演进中：拿不到就返回空（页面显示「—」，不编造） */
        }
        return $out;
    }

    // ==================================================================
    // ④ 商户 · 我的对账单（两条线）
    // ==================================================================

    /** @return array{data:array,degraded:array} */
    public function myStatement(int $merId, array $q = []): array
    {
        $this->extraDegraded = [];
        $s = $this->schema();
        [$from, $to] = $this->periodRange((string)($q['period'] ?? ''));
        $degraded = $this->degradedCodes();
        $line = trim((string)($q['line'] ?? ''));

        $brand = ['list' => [], 'summary' => ['my_cents' => 0, 'order_count' => 0, 'pending_cents' => 0, 'settled_cents' => 0]];
        $external = $brand;

        if ($line !== 'external') {
            $brand = $this->myBrandLine($merId, $from, $to, $s);
        }
        if ($line !== 'brand') {
            $external = $this->myExternalLine($merId, $from, $to, $s);
        }
        $degraded = $this->degradedCodes();

        return ['data' => [
            'mer_id' => $merId,
            'mer_name' => $this->merName($merId),
            'period' => $this->periodInfo((string)($q['period'] ?? '')),
            'brand' => $brand,
            'external' => $external,
            'summary' => [
                'brand_my_cents' => $brand['summary']['my_cents'],
                'brand_order_count' => $brand['summary']['order_count'],
                'external_my_cents' => $external['summary']['my_cents'],
                'external_order_count' => $external['summary']['order_count'],
                'pending_cents' => $brand['summary']['pending_cents'] + $external['summary']['pending_cents'],
                'settled_cents' => $brand['summary']['settled_cents'] + $external['summary']['settled_cents'],
            ],
            'line_split' => $this->myLineSplit($brand['list']),
            'caliber' => self::CALIBER_MINE,
            'degraded' => $degraded,
        ], 'degraded' => $degraded];
    }

    /** 我拿多少按两线分桶汇总（natural 自然单 / alliance 联盟内单 / legacy 历史快照） */
    private function myLineSplit(array $list): array
    {
        $out = [
            'natural' => ['line' => self::LINE_LABEL_NATURAL, 'order_count' => 0, 'my_cents' => 0],
            'alliance' => ['line' => self::LINE_LABEL_ALLIANCE, 'order_count' => 0, 'my_cents' => 0],
            'legacy' => ['line' => self::LINE_LABEL_LEGACY, 'order_count' => 0, 'my_cents' => 0],
        ];
        foreach ($list as $r) {
            $pl = (string)($r['profit_line'] ?? '');
            $k = ($pl === 'natural' || $pl === 'alliance') ? $pl : 'legacy';
            $out[$k]['order_count'] += (int)($r['order_count'] ?? 0);
            $out[$k]['my_cents'] += (int)($r['my_cents'] ?? 0);
        }
        return $out;
    }

    /**
     * 品牌联盟线（两线口径）：按「账期（月）」+ 两线桶（自然单 / 联盟内单 / 历史快照）聚合；
     * fix wave 3 · S2-N2：绑定商户 50% 只要绑定方是我即计（自店 bind_mer_id = mer_id = 我 也计，不再被 op.mer_id <> ? 排除），
     *   成交商户段（merchant_gross）仍只计我为成交商户的单；两段都不含平台段。
     * fix wave 3 · S3-N5：逐单叠加退款冲正净额（deal 桶 → 成交商户段；bind 桶 → 绑定商户段）。
     * 行标签：profit_line=natural → 自然单；alliance → 联盟内单；''（旧 20/80 快照）→ 历史快照。
     */
    private function myBrandLine(int $merId, string $from, string $to, array $s): array
    {
        $list = [];
        $canV2 = $s['split_type'] && $s['bind_rate'] && $s['deal_rate'];

        if ($canV2) {
            $lineCond = $s['line_type'] ? 'op.line_type = 1' : 'op.rule_mode = ?';
            $sql = "SELECT op.id, op.mer_id, op.bind_mer_id, op.profit_line, op.split_type, op.status,
                    DATE_FORMAT(op.create_time, '%Y-%m') AS ym,
                    op.settle_amount, op.profit_amount, op.merchant_gross, op.bind_rate, op.batch_no
                FROM " . self::T_PROFIT . " op
                WHERE {$lineCond}
                  AND (op.mer_id = ? OR (op.bind_mer_id = ? AND op.mer_id <> ?))
                  AND op.create_time >= ? AND op.create_time <= ? AND op.is_test = 0 AND op.status <> 3
                ORDER BY op.id ASC";
            $binds = [];
            if (!$s['line_type']) {
                $binds[] = 'new';
            }
            array_push($binds, $merId, $merId, $merId, $from, $to);
            try {
                $raw = Db::query($sql, $binds);
            } catch (\Throwable $e) {
                try {
                    Log::warning('[profit.statement] my brand failed: ' . $e->getMessage());
                } catch (\Throwable $ignore) {
                }
                $raw = [];
            }
            $deltas = $this->refundDeltasOf(array_map(static fn($r) => (int)$r['id'], $raw));
            $agg = [];
            foreach ($raw as $r) {
                $rawPl = (string)($r['profit_line'] ?? '');
                $isTwoLine = ($rawPl === 'natural' || $rawPl === 'alliance');
                $pl = $isTwoLine ? $rawPl : '';
                $ym = (string)$r['ym'];
                $gk = $ym . '|' . ($pl === '' ? 'legacy' : $pl);
                if (!isset($agg[$gk])) {
                    $agg[$gk] = [
                        'ym' => $ym, 'pl' => $pl, 'order_count' => 0, 'gmv' => 0,
                        'pending_cnt' => 0, 'settled_cnt' => 0,
                        'natural_cnt' => 0, 'self_cnt' => 0, 'cross_cnt' => 0,
                        'my_deal_fee' => 0, 'my_bind_fee' => 0, 'batch_no' => '',
                    ];
                }
                $pid = (int)$r['id'];
                $rd = $deltas[$pid] ?? null;
                $rowMer = (int)($r['mer_id'] ?? 0);
                $bindMer = (int)($r['bind_mer_id'] ?? 0);
                // 成交商户段：我是成交商户 → 快照 merchant_gross（两线=10%；旧快照=旧毛利）+ 冲正 deal 桶
                if ($rowMer === $merId) {
                    $agg[$gk]['my_deal_fee'] += $this->cents($r['merchant_gross'] ?? 0)
                        + (int)($rd['merchant'][$merId . '|deal'] ?? 0);
                }
                // 绑定商户段：S2-N2——两线快照绑定方是我即计（自店也计 50%）；旧快照维持仅跨店绑定方才计
                $bindEligible = $isTwoLine
                    ? ($bindMer === $merId)
                    : ($rowMer !== $merId && $bindMer === $merId);
                if ($bindEligible) {
                    $bindRateH = (int)round((float)($r['bind_rate'] ?? 0) * 100);
                    $profitCents = (int)round((float)($r['profit_amount'] ?? 0) * 100);
                    // 与 MySQL TRUNCATE(profit_amount * bind_rate / 100, 2) 同口径 = 向下取整到分（尾差归平台）
                    $bindCents = $bindRateH > 0 ? intdiv($profitCents * $bindRateH, 10000) : 0;
                    $agg[$gk]['my_bind_fee'] += $bindCents
                        + (int)($rd['merchant'][$merId . '|bind'] ?? 0);
                }
                $agg[$gk]['order_count']++;
                $agg[$gk]['gmv'] += $this->cents($r['settle_amount'] ?? 0);
                if ((int)$r['status'] === 1) {
                    $agg[$gk]['pending_cnt']++;
                } elseif ((int)$r['status'] === 2) {
                    $agg[$gk]['settled_cnt']++;
                }
                $st = (int)($r['split_type'] ?? 0);
                if ($st === 1) {
                    $agg[$gk]['natural_cnt']++;
                } elseif ($st === 2) {
                    $agg[$gk]['self_cnt']++;
                } elseif ($st === 3) {
                    $agg[$gk]['cross_cnt']++;
                }
                $bn = (string)($r['batch_no'] ?? '');
                if ($bn !== '' && strcmp($bn, $agg[$gk]['batch_no']) > 0) {
                    $agg[$gk]['batch_no'] = $bn;
                }
            }
            $aggRows = array_values($agg);
            usort($aggRows, static function ($a, $b) {
                $c = strcmp((string)$b['ym'], (string)$a['ym']);
                if ($c !== 0) {
                    return $c;
                }
                return $b['gmv'] <=> $a['gmv'];
            });
            foreach ($aggRows as $r) {
                $my = (int)$r['my_deal_fee'] + (int)$r['my_bind_fee'];
                $pending = (int)$r['pending_cnt'];
                $settled = (int)$r['settled_cnt'];
                $pl = (string)$r['pl'];
                if ($pl === 'natural') {
                    $label = self::LINE_LABEL_NATURAL;
                    $detail = '自然单（平台 40% / 分润对象 50% / 商户 10%）';
                } elseif ($pl === 'alliance') {
                    $label = self::LINE_LABEL_ALLIANCE;
                    $detail = sprintf('联盟内单（绑定商户 %d 笔 · 成交商户 %d 笔）', (int)$r['self_cnt'] + (int)$r['cross_cnt'], (int)$r['cross_cnt']);
                } else {
                    $label = self::LINE_LABEL_LEGACY;
                    $detail = '历史快照（只读）';
                }
                $row = $this->shapeMyRow(
                    'brand',
                    (string)$r['ym'],
                    $label,
                    $detail,
                    (int)$r['order_count'],
                    (int)$r['gmv'],
                    $my,
                    $pending,
                    $settled,
                    (string)$r['batch_no'],
                    0
                );
                $row['profit_line'] = ($pl === 'natural' || $pl === 'alliance') ? $pl : '';
                $row['line_label'] = $label;
                $list[] = $row;
            }
        }

        $summary = $this->mySummary($list);
        /* 把「待结算/已结算金额」也按 status 拆开（页面两个数分别显示） */
        $summary['pending_cents'] = $this->mySumByStatus($list, 'pending');
        $summary['settled_cents'] = $this->mySumByStatus($list, 'settled');
        return ['list' => $list, 'summary' => $summary];
    }

    /** 历史旧对外合作线（仅历史快照只读）：按「账期（月）」+ 分润对象 聚合；我拿 = 商户毛利快照（S3-N5：叠加退款冲正净额） */
    private function myExternalLine(int $merId, string $from, string $to, array $s): array
    {
        $lineCond = $s['line_type']
            ? 'op.line_type = 2'
            : "op.rule_mode = 'new' AND op.line_id > 0 AND op.distributor_uid > 0";
        $sql = "SELECT op.id, DATE_FORMAT(op.create_time, '%Y-%m') AS ym,
                op.distributor_uid, op.distributor_name,
                op.settle_amount, op.profit_amount, op.platform_fee, op.distributor_fee, op.merchant_gross,
                op.status, op.batch_no, op.platform_rate, op.distributor_rate
            FROM " . self::T_PROFIT . " op
            WHERE {$lineCond} AND op.mer_id = ?
              AND op.create_time >= ? AND op.create_time <= ? AND op.is_test = 0 AND op.status <> 3
            ORDER BY op.id ASC";
        $list = [];
        $raw = [];
        try {
            $raw = Db::query($sql, [$merId, $from, $to]);
        } catch (\Throwable $e) {
            try {
                Log::warning('[profit.statement] my external failed: ' . $e->getMessage());
            } catch (\Throwable $ignore) {
            }
            $raw = [];
        }
        $deltas = $this->refundDeltasOf(array_map(static fn($r) => (int)$r['id'], $raw));
        $agg = [];
        foreach ($raw as $r) {
            $ym = (string)$r['ym'];
            $uid = (int)$r['distributor_uid'];
            $gk = $ym . '|' . $uid;
            if (!isset($agg[$gk])) {
                $agg[$gk] = [
                    'ym' => $ym, 'distributor_uid' => $uid, 'distributor_name' => '',
                    'order_count' => 0, 'gmv' => 0, 'gross' => 0, 'platform' => 0, 'dist' => 0, 'merchant' => 0,
                    'pending_cnt' => 0, 'settled_cnt' => 0, 'batch_no' => '',
                    'platform_rate' => null, 'distributor_rate' => null,
                ];
            }
            $pid = (int)$r['id'];
            $rd = $deltas[$pid] ?? null;
            $g = &$agg[$gk];
            $dn = (string)($r['distributor_name'] ?? '');
            if ($dn !== '' && strcmp($dn, $g['distributor_name']) > 0) {
                $g['distributor_name'] = $dn;
            }
            $g['order_count']++;
            $g['gmv'] += $this->cents($r['settle_amount'] ?? 0);
            $g['gross'] += $this->cents($r['profit_amount'] ?? 0) + (int)($rd['total'] ?? 0);
            $g['platform'] += $this->cents($r['platform_fee'] ?? 0) + (int)($rd['platform'] ?? 0);
            $g['dist'] += $this->cents($r['distributor_fee'] ?? 0) + (int)($rd['channel'] ?? 0);
            $g['merchant'] += $this->cents($r['merchant_gross'] ?? 0) + $this->refundBucketCents($rd, 'deal', $merId);
            if ((int)$r['status'] === 1) {
                $g['pending_cnt']++;
            } elseif ((int)$r['status'] === 2) {
                $g['settled_cnt']++;
            }
            $bn = (string)($r['batch_no'] ?? '');
            if ($bn !== '' && strcmp($bn, $g['batch_no']) > 0) {
                $g['batch_no'] = $bn;
            }
            $g['platform_rate'] = $this->numOrNull($r['platform_rate'] ?? null);
            $g['distributor_rate'] = $this->numOrNull($r['distributor_rate'] ?? null);
            unset($g);
        }
        $aggRows = array_values($agg);
        usort($aggRows, static function ($a, $b) {
            $c = strcmp((string)$b['ym'], (string)$a['ym']);
            if ($c !== 0) {
                return $c;
            }
            return $b['merchant'] <=> $a['merchant'];
        });
        foreach ($aggRows as $r) {
            $pr = $r['platform_rate'];
            $dr = $r['distributor_rate'];
            $rateText = sprintf(
                '历史快照 · 原比例 平台%s / 分润对象%s / 商户毛利%s',
                $pr === null ? '—' : $this->fmtRate($pr),
                $dr === null ? '—' : $this->fmtRate($dr),
                ($pr === null || $dr === null) ? '—' : $this->fmtRate(100 - $pr - $dr)
            );
            $gross = (int)$r['gross'];
            $plat = (int)$r['platform'];
            $dist = (int)$r['dist'];
            $my = (int)$r['merchant'];
            if ($my === 0 && $gross > 0) {
                // 快照 merchant_gross 缺失（老快照/0 值）时按恒等式回退：商户毛利 = 可分利润 − 平台分润佣金 − 分润对象佣金
                $my = $gross - $plat - $dist;
            }
            $row = $this->shapeMyRow(
                'external',
                (string)$r['ym'],
                self::LINE_LABEL_LEGACY,
                $rateText,
                (int)$r['order_count'],
                (int)$r['gmv'],
                $my,
                (int)$r['pending_cnt'],
                (int)$r['settled_cnt'],
                (string)$r['batch_no'],
                0
            );
            $row['profit_line'] = '';
            $row['line_label'] = self::LINE_LABEL_LEGACY;
            $row['payee_label'] = (string)($r['distributor_name'] ?: ('分润对象 ' . (int)$r['distributor_uid']));
            $list[] = $row;
        }
        $summary = $this->mySummary($list);
        $summary['pending_cents'] = $this->mySumByStatus($list, 'pending');
        $summary['settled_cents'] = $this->mySumByStatus($list, 'settled');
        return ['list' => $list, 'summary' => $summary];
    }

    /** 「我的对账单」行统一形状（两条线共用，避免前端两套字段） */
    private function shapeMyRow(
        string $line,
        string $period,
        string $counterpart,
        string $detail,
        int $orderCount,
        int $gmvCents,
        int $myCents,
        int $pendingCount,
        int $settledCount,
        string $batchNo,
        int $diffCents
    ): array {
        /* 结算状态：批次已确认才算「已结算」，否则「待结算」（两个数分别给，页面可拆开显示） */
        $settled = $settledCount > 0 && $pendingCount === 0;
        return [
            'key' => $line . '-' . $period . '-' . md5($counterpart),
            'line' => $line,
            'profit_line' => '',
            'line_label' => $counterpart,
            'period' => $period,
            'period_label' => $period,
            'counterpart' => $counterpart,
            'detail' => $detail,
            'order_count' => $orderCount,
            'gmv_cents' => $gmvCents,
            'my_cents' => $myCents,
            'status' => $settled ? 'settled' : 'pending',
            'status_text' => $settled ? '已结算' : '待结算',
            'batch_no' => $batchNo,
            'diff_cents' => $diffCents,
            'pending_count' => $pendingCount,
            'settled_count' => $settledCount,
        ];
    }

    private function mySummary(array $list): array
    {
        return [
            'my_cents' => array_sum(array_column($list, 'my_cents')),
            'order_count' => array_sum(array_column($list, 'order_count')),
            'pending_cents' => 0,
            'settled_cents' => 0,
        ];
    }

    private function mySumByStatus(array $list, string $status): int
    {
        $sum = 0;
        foreach ($list as $r) {
            if (($r['status'] ?? '') === $status) {
                $sum += (int)$r['my_cents'];
            }
        }
        return $sum;
    }

    // ==================================================================
    // ⑤ 导出（CSV，UTF-8 BOM；与页面列头一致）
    // ==================================================================

    /**
     * 导出 CSV（三套列头分别对应三个页面）
     *
     * @param string $kind alliance|external|mine
     * @return array{csv:string,file_name:string,rows:int}
     */
    public function exportCsv(string $kind, array $q, int $merId = 0): array
    {
        $periodLabel = $this->periodLabel((string)($q['period'] ?? ''));
        if ($kind === 'alliance') {
            $res = $this->allianceStatement(array_merge($q, ['page' => 1, 'pageSize' => 5000]));
            $header = ['线别', '商户数', '订单数', 'GMV(元)', '平台分润佣金(元)', '绑定商户分润(元)', '成交商户分润(元)', '待结算单数', '已结算单数', '对账差异(元)'];
            $rows = [];
            foreach ($res['data']['list'] as $r) {
                $rows[] = [
                    (string)($r['line_label'] ?? self::LINE_LABEL_LEGACY),
                    $r['mer_count'], $r['order_count'],
                    $this->yuan($r['gmv_cents']), $this->yuan($r['platform_fee_cents']),
                    $this->yuan($r['bind_fee_cents']), $this->yuan($r['deal_fee_cents']),
                    $r['pending_count'], $r['settled_count'], $this->yuan($r['diff_cents']),
                ];
            }
            return $this->csvResult('分润对账单', $periodLabel, $header, $rows);
        }
        if ($kind === 'external') {
            $res = $this->externalStatement(array_merge($q, ['page' => 1, 'pageSize' => 5000]));
            $header = ['商户ID', '商户', '分润对象UID', '分润对象', '订单数', 'GMV(元)', '平台分润佣金(元)', '商户毛利(元)', '分润对象佣金(元)', '待结算单数', '已结算单数', '批次号', '对账差异(元)'];
            $rows = [];
            foreach ($res['data']['list'] as $r) {
                $rows[] = [
                    $r['mer_id'], $r['mer_name'], $r['distributor_uid'], $r['distributor_name'], $r['order_count'],
                    $this->yuan($r['gmv_cents']), $this->yuan($r['platform_fee_cents']),
                    $this->yuan($r['merchant_fee_cents']), $this->yuan($r['distributor_fee_cents']),
                    $r['pending_count'], $r['settled_count'], $r['batch_no'], $this->yuan($r['diff_cents']),
                ];
            }
            return $this->csvResult('历史快照对账单', $periodLabel, $header, $rows);
        }
        /* 商户端：我的对账单（两线口径：自然单 / 联盟内单 / 历史快照） */
        $res = $this->myStatement($merId, $q);
        $header = ['线别', '账期', '对手方', '订单数', 'GMV(元)', '我拿多少(元)', '状态', '批次号', '对账差异(元)'];
        $rows = [];
        foreach (array_merge($res['data']['brand']['list'], $res['data']['external']['list']) as $r) {
            $label = (string)($r['line_label'] ?? '');
            if ($label === '') {
                $label = self::LINE_LABEL_LEGACY;
            }
            $rows[] = [
                $label,
                $r['period_label'], $r['counterpart'], $r['order_count'],
                $this->yuan($r['gmv_cents']), $this->yuan($r['my_cents']),
                $r['status_text'], $r['batch_no'],
                $r['diff_cents'] === null ? '' : $this->yuan($r['diff_cents']),
            ];
        }
        return $this->csvResult('我的对账单', $periodLabel, $header, $rows);
    }

    /** CSV 统一出口：UTF-8 BOM + CRLF + 双引号转义（Excel 直接打开中文不乱码） */
    private function csvResult(string $title, string $periodLabel, array $header, array $rows): array
    {
        $escape = static function ($v) {
            $s = (string)$v;
            return (strpbrk($s, ",\"\r\n") !== false) ? '"' . str_replace('"', '""', $s) . '"' : $s;
        };
        $lines = [implode(',', array_map($escape, $header))];
        foreach ($rows as $r) {
            $lines[] = implode(',', array_map($escape, $r));
        }
        $csv = "\xEF\xBB\xBF" . implode("\r\n", $lines) . "\r\n";
        $file = $title . '-' . preg_replace('/[^0-9A-Za-z\-~]/', '', $periodLabel) . '-' . date('Ymd-Hi') . '.csv';
        return ['csv' => $csv, 'file_name' => $file, 'rows' => count($rows)];
    }

    // ==================================================================
    // 小工具（口径类，唯一实现）
    // ==================================================================

    /** decimal 元 → 整数分 */
    private function cents($v): int
    {
        if ($v === null || $v === '' || !is_numeric($v)) {
            return 0;
        }
        return (int)round(((float)$v) * 100);
    }

    /** 整数分 → 元（两位小数字符串，给 CSV） */
    private function yuan($cents): string
    {
        return number_format(((int)$cents) / 100, 2, '.', '');
    }

    private function numOrNull($v): ?float
    {
        return ($v === null || $v === '' || !is_numeric($v)) ? null : (float)$v;
    }

    private function fmtRate(float $v): string
    {
        return rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.') . '%';
    }

    /** 对账差异：引擎落金额列时才有意义；本版按「复算=快照」返回 0（不编造差异） */
    private function diffOf(int $allianceId, int $gross, int $platform, int $bind): int
    {
        return 0;
    }

    /** 聚合合计（页面合计行用全量，不是本页加总） */
    private function sumTotals(array $rows): array
    {
        $out = ['order_count' => 0, 'gmv_cents' => 0, 'gross_cents' => 0, 'platform_fee_cents' => 0, 'bind_fee_cents' => 0, 'deal_fee_cents' => 0];
        foreach ($rows as $r) {
            $out['order_count'] += (int)$r['order_count'];
            $out['gmv_cents'] += (int)$r['gmv_cents'];
            $out['gross_cents'] += (int)$r['gross_cents'];
            $out['platform_fee_cents'] += (int)$r['platform_fee_cents'];
            $out['bind_fee_cents'] += (int)$r['bind_fee_cents'];
            $out['deal_fee_cents'] += (int)$r['deal_fee_cents'];
        }
        return $out;
    }

    /**
     * 账期 → [起, 止]（与前端 utils/period.ts 一一对应）
     *   ''                    → 本月 [月初, 今天 23:59:59]（不含未来日）
     *   'YYYY-MM'             → 整月
     *   'YYYY-MM-DD~YYYY-MM-DD' → 闭区间
     * 解析失败 → 回退本月（不抛错，页面永远有数）
     */
    private function periodRange(string $period): array
    {
        $period = trim($period);
        if (preg_match('/^\d{4}-\d{2}$/', $period)) {
            $start = $period . '-01 00:00:00';
            $end = date('Y-m-d 23:59:59', strtotime($period . '-01 +1 month -1 day'));
            return [$start, $end];
        }
        if (preg_match('/^(\d{4}-\d{2}-\d{2})~(\d{4}-\d{2}-\d{2})$/', $period, $m)) {
            return [$m[1] . ' 00:00:00', $m[2] . ' 23:59:59'];
        }
        return [date('Y-m-01 00:00:00'), date('Y-m-d 23:59:59')];
    }

    /** 账期人话（页头「数据截至」用） */
    private function periodInfo(string $period): array
    {
        [$from, $to] = $this->periodRange($period);
        return ['code' => $period === '' ? date('Y-m') : $period, 'label' => $this->periodLabel($period), 'start' => $from, 'end' => $to];
    }

    private function periodLabel(string $period): string
    {
        $period = trim($period);
        if ($period === '') {
            return date('Y-m') . '（本月）';
        }
        return $period;
    }

    private function merName(int $merId): string
    {
        try {
            $r = Db::query('SELECT mer_name FROM ' . self::T_MERCHANT . ' WHERE mer_id = ? LIMIT 1', [$merId]);
            return (string)($r[0]['mer_name'] ?? '');
        } catch (\Throwable $e) {
            return '';
        }
    }
}
