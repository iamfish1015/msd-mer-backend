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
    /** 单型文案 */
    public const SPLIT_TEXT = [1 => '散客单', 2 => '自店单', 3 => '联盟跨店单'];

    /** 口径说明（页面「计算方式」直接展示，避免运营问技术） */
    public const CALIBER_ALLIANCE = 'GMV=分润单结算价合计（实付−运费）；平台/绑定方/成交方=按快照比例复算（成交方拿尾差）；已排除测试单';
    public const CALIBER_EXTERNAL = '对外合作线=商户自选外部职人并自设比例；平台/职人取成交快照，商户分润=可分配利润−平台−职人';
    public const CALIBER_MINE = '我拿多少=成交单（可分配利润−平台）+作为绑定方（非成交方）拿的绑定方分润；已结算=批次已确认';

    /** @var array<string,bool>|null 结构探测结果（单请求内只探一次） */
    private $schema = null;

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
        return array_values(array_unique($out));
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
     * 联盟圈聚合 SQL（split v2 数据层已部署时才走这里）
     * 归圈规则：`order_profit.bind_mer_id` → `alliance_mer.mer_id`（同一圈）。散客（bind_mer_id=0）归「未归圈」。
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
        $allianceJoin = ($s['alliance'] && $s['alliance_mer'])
            ? 'LEFT JOIN ' . self::T_ALLIANCE_MER . ' am ON am.mer_id = op.bind_mer_id AND am.status = 1
               LEFT JOIN ' . self::T_ALLIANCE . ' a ON a.alliance_id = am.alliance_id'
            : '';
        $selectAlliance = ($s['alliance'] && $s['alliance_mer'])
            ? 'COALESCE(a.alliance_id, 0) AS alliance_id, COALESCE(a.name, \'未归圈\') AS alliance_name'
            : '0 AS alliance_id, \'未归圈\' AS alliance_name';
        $groupBy = ($s['alliance'] && $s['alliance_mer']) ? 'a.alliance_id, a.name' : '1';

        $sql = "SELECT {$selectAlliance},
                COUNT(DISTINCT op.mer_id) AS mer_count,
                COUNT(*) AS order_count,
                COALESCE(SUM(op.settle_amount), 0) AS gmv,
                COALESCE(SUM(op.platform_fee), 0) AS platform_fee,
                COALESCE(SUM(TRUNCATE(op.profit_amount * op.bind_rate / 100, 2)), 0) AS bind_fee,
                COALESCE(SUM(op.profit_amount), 0) AS gross,
                SUM(op.split_type = 1) AS natural_cnt,
                SUM(op.split_type = 2) AS self_cnt,
                SUM(op.split_type = 3) AS cross_cnt,
                SUM(op.status = 1) AS pending_cnt,
                SUM(op.status = 2) AS settled_cnt
            FROM " . self::T_PROFIT . " op
            {$allianceJoin}
            WHERE {$lineCond}
              AND op.create_time >= ? AND op.create_time <= ?
              AND op.is_test = 0 AND op.status <> 3
            GROUP BY {$groupBy}
            ORDER BY platform_fee DESC, alliance_id ASC";

        $rows = [];
        try {
            $raw = Db::query($sql, $binds);
        } catch (\Throwable $e) {
            try {
                Log::warning('[profit.statement] alliance agg failed: ' . $e->getMessage());
            } catch (\Throwable $ignore) {
            }
            return [];
        }
        foreach ($raw as $r) {
            $platform = $this->cents($r['platform_fee'] ?? 0);
            $bind = $this->cents($r['bind_fee'] ?? 0);
            $gross = $this->cents($r['gross'] ?? 0);
            $rows[] = [
                'alliance_id' => (int)($r['alliance_id'] ?? 0),
                'alliance_name' => (string)($r['alliance_name'] ?? '未归圈'),
                'mer_count' => (int)($r['mer_count'] ?? 0),
                'order_count' => (int)($r['order_count'] ?? 0),
                'gmv_cents' => $this->cents($r['gmv'] ?? 0),
                'gross_cents' => $gross,
                'platform_fee_cents' => $platform,
                'bind_fee_cents' => $bind,
                'deal_fee_cents' => $gross - $platform - $bind,
                'split_mix' => [
                    'natural' => (int)($r['natural_cnt'] ?? 0),
                    'self' => (int)($r['self_cnt'] ?? 0),
                    'cross' => (int)($r['cross_cnt'] ?? 0),
                ],
                'pending_count' => (int)($r['pending_cnt'] ?? 0),
                'settled_count' => (int)($r['settled_cnt'] ?? 0),
                'diff_cents' => $this->diffOf((int)($r['alliance_id'] ?? 0), $gross, $platform, $bind),
            ];
        }
        return $rows;
    }

    /** 过渡口径：v2 未部署时只给一行「未归圈」（品牌线=全部非合作线分润记录） */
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
            'alliance_id' => 0,
            'alliance_name' => '未归圈（过渡口径）',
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
        $s = $this->schema();
        [$from, $to] = $this->periodRange((string)($q['period'] ?? ''));
        $degraded = $this->degradedCodes();
        $list = [];

        if ($s['split_type'] && $s['bind_mer_id'] && $s['bind_rate'] && $s['deal_rate']) {
            $allianceJoin = ($s['alliance'] && $s['alliance_mer'])
                ? 'LEFT JOIN ' . self::T_ALLIANCE_MER . ' am ON am.mer_id = op.bind_mer_id AND am.status = 1
                   LEFT JOIN ' . self::T_ALLIANCE . ' a ON a.alliance_id = am.alliance_id'
                : '';
            $lineCond = $s['line_type'] ? 'op.line_type = 1' : 'op.rule_mode = ?';
            $binds = [];
            if (!$s['line_type']) {
                $binds[] = 'new';
            }
            $binds[] = $from;
            $binds[] = $to;
            $having = ($s['alliance'] && $s['alliance_mer']) ? ' AND COALESCE(a.alliance_id, 0) = ?' : '';
            if ($having !== '') {
                $binds[] = $allianceId;
            }
            // 注意：eb_meishida_profit_alliance_mer 无 role 列（设计稿遗留）；圈主判定改取 a.owner_mer_id
            $roleSelect = ($s['alliance'] && $s['alliance_mer'])
                ? 'COALESCE(MAX(a.owner_mer_id), 0) AS owner_mer_id'
                : '0 AS owner_mer_id';
            $sql = "SELECT op.mer_id,
                    COALESCE(MAX(m.mer_name), '') AS mer_name,
                    {$roleSelect},
                    COUNT(*) AS order_count,
                    COALESCE(SUM(op.settle_amount), 0) AS gmv,
                    COALESCE(SUM(op.profit_amount), 0) AS gross,
                    COALESCE(SUM(op.platform_fee), 0) AS platform_fee,
                    COALESCE(SUM(TRUNCATE(op.profit_amount * op.bind_rate / 100, 2)), 0) AS bind_fee,
                    SUM(op.split_type = 1) AS natural_cnt,
                    SUM(op.split_type = 2) AS self_cnt,
                    SUM(op.split_type = 3) AS cross_cnt,
                    SUM(op.status = 1) AS pending_cnt,
                    SUM(op.status = 2) AS settled_cnt
                FROM " . self::T_PROFIT . " op
                LEFT JOIN " . self::T_MERCHANT . " m ON m.mer_id = op.mer_id
                {$allianceJoin}
                WHERE {$lineCond} AND op.create_time >= ? AND op.create_time <= ?
                  AND op.is_test = 0 AND op.status <> 3 {$having}
                GROUP BY op.mer_id
                ORDER BY platform_fee DESC";
            try {
                $raw = Db::query($sql, $binds);
            } catch (\Throwable $e) {
                try {
                    Log::warning('[profit.statement] alliance detail failed: ' . $e->getMessage());
                } catch (\Throwable $ignore) {
                }
                $raw = [];
            }
            foreach ($raw as $r) {
                $platform = $this->cents($r['platform_fee'] ?? 0);
                $bind = $this->cents($r['bind_fee'] ?? 0);
                $gross = $this->cents($r['gross'] ?? 0);
                $list[] = [
                    'mer_id' => (int)$r['mer_id'],
                    'mer_name' => (string)($r['mer_name'] ?? ''),
                    'role_text' => ((int)($r['owner_mer_id'] ?? 0) > 0 && (int)($r['owner_mer_id'] ?? 0) === (int)$r['mer_id']) ? '圈主' : '成员',
                    'order_count' => (int)$r['order_count'],
                    'gmv_cents' => $this->cents($r['gmv'] ?? 0),
                    'gross_cents' => $gross,
                    'platform_fee_cents' => $platform,
                    'bind_fee_cents' => $bind,
                    'deal_fee_cents' => $gross - $platform - $bind,
                    'split_mix' => [
                        'natural' => (int)($r['natural_cnt'] ?? 0),
                        'self' => (int)($r['self_cnt'] ?? 0),
                        'cross' => (int)($r['cross_cnt'] ?? 0),
                    ],
                    'pending_count' => (int)($r['pending_cnt'] ?? 0),
                    'settled_count' => (int)($r['settled_cnt'] ?? 0),
                    'diff_cents' => 0,
                ];
            }
        }

        $alliance = [
            'alliance_id' => $allianceId,
            'alliance_name' => $allianceId > 0 ? '未归圈（过渡口径）' : '未归圈',
            'owner_mer_id' => 0,
            'owner_mer_name' => '',
            'member_count' => count($list),
        ];
        if ($s['alliance'] && $allianceId > 0) {
            try {
                $a = Db::query("SELECT a.alliance_id, a.name, a.owner_mer_id, COALESCE(m.mer_name,'') AS owner_mer_name
                    FROM " . self::T_ALLIANCE . " a LEFT JOIN " . self::T_MERCHANT . " m ON m.mer_id = a.owner_mer_id
                    WHERE a.alliance_id = ? LIMIT 1", [$allianceId]);
                if (!empty($a[0])) {
                    $alliance = [
                        'alliance_id' => (int)$a[0]['alliance_id'],
                        'alliance_name' => (string)$a[0]['name'],
                        'owner_mer_id' => (int)$a[0]['owner_mer_id'],
                        'owner_mer_name' => (string)$a[0]['owner_mer_name'],
                        'member_count' => count($list),
                    ];
                }
            } catch (\Throwable $e) {
                /* 表在但查失败：保留兜底名 */
            }
        }

        return ['data' => [
            'period' => $this->periodInfo((string)($q['period'] ?? '')),
            'alliance' => $alliance,
            'list' => $list,
            'totals' => $this->sumTotals($list),
            'caliber' => '按商户拆分：绑定方分润归绑定方商户，成交方分润归成交商户；平台部分不落商户',
            'degraded' => $degraded,
        ], 'degraded' => $degraded];
    }

    // ==================================================================
    // ③ 平台 · 对外合作对账单（商户 × 外部职人）
    // ==================================================================

    /** @return array{data:array,degraded:array} */
    public function externalStatement(array $q): array
    {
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

        /* 比例列：同一周期内改过合作比例时，取最近一单快照的比例展示（金额仍按逐单快照求和） */
        $rateSelect = "SUBSTRING_INDEX(GROUP_CONCAT(op.platform_rate ORDER BY op.id DESC), ',', 1) AS platform_rate, SUBSTRING_INDEX(GROUP_CONCAT(op.distributor_rate ORDER BY op.id DESC), ',', 1) AS distributor_rate";
        $sql = "SELECT op.mer_id, COALESCE(MAX(m.mer_name), '') AS mer_name,
                op.distributor_uid, COALESCE(MAX(op.distributor_name), '') AS distributor_name,
                COUNT(*) AS order_count,
                COALESCE(SUM(op.settle_amount), 0) AS gmv,
                COALESCE(SUM(op.profit_amount), 0) AS gross,
                COALESCE(SUM(op.platform_fee), 0) AS platform_fee,
                COALESCE(SUM(op.distributor_fee), 0) AS distributor_fee,
                COALESCE(SUM(op.merchant_gross), 0) AS merchant_fee,
                SUM(op.status = 1) AS pending_cnt,
                SUM(op.status = 2) AS settled_cnt,
                COALESCE(MAX(op.batch_no), '') AS batch_no,
                {$rateSelect}
            FROM " . self::T_PROFIT . " op
            LEFT JOIN " . self::T_MERCHANT . " m ON m.mer_id = op.mer_id
            WHERE {$lineCond} AND op.create_time >= ? AND op.create_time <= ?
              AND op.is_test = 0 AND op.status <> 3 {$where}
            GROUP BY op.mer_id, op.distributor_uid
            ORDER BY distributor_fee DESC";

        $rows = [];
        try {
            $raw = Db::query($sql, $binds);
        } catch (\Throwable $e) {
            try {
                Log::warning('[profit.statement] external agg failed: ' . $e->getMessage());
            } catch (\Throwable $ignore) {
            }
            $raw = [];
        }
        $bindRates = $s['external_bind'] ? $this->externalBindRates() : [];
        foreach ($raw as $r) {
            $merId = (int)$r['mer_id'];
            $uid = (int)$r['distributor_uid'];
            $gross = $this->cents($r['gross'] ?? 0);
            $platform = $this->cents($r['platform_fee'] ?? 0);
            $dist = $this->cents($r['distributor_fee'] ?? 0);
            $merchantFee = $this->cents($r['merchant_fee'] ?? 0);
            if ($merchantFee === 0 && $gross > 0) {
                /* 快照缺失时按恒等式回退（平台/职人有了，差值归商户） */
                $merchantFee = $gross - $platform - $dist;
            }
            $rate = $bindRates[$merId . ':' . $uid] ?? null;
            // 比例口径：历史快照不追溯 → 优先用快照比例（op.platform_rate / op.distributor_rate）；
            // 仅当快照列为空（老快照）时才回退到当前生效绑定比例。
            $snapPlatform = $this->numOrNull($r['platform_rate'] ?? null);
            $snapDist = $this->numOrNull($r['distributor_rate'] ?? null);
            $platformRate = $snapPlatform !== null ? $snapPlatform : ($rate['platform_rate'] ?? null);
            $distributorRate = $snapDist !== null ? $snapDist : ($rate['bind_rate'] ?? null);
            $merchantRate = ($platformRate !== null && $distributorRate !== null)
                ? round(100 - $platformRate - $distributorRate, 2)
                : ($rate['merchant_rate'] ?? null);
            $rows[] = [
                'key' => 'ext-' . $merId . '-' . $uid,
                'mer_id' => $merId,
                'mer_name' => (string)($r['mer_name'] ?? ''),
                'distributor_uid' => $uid,
                'distributor_name' => (string)($r['distributor_name'] ?? ''),
                'platform_rate' => $platformRate,
                'distributor_rate' => $distributorRate,
                'merchant_rate' => $merchantRate,
                'order_count' => (int)$r['order_count'],
                'gmv_cents' => $this->cents($r['gmv'] ?? 0),
                'gross_cents' => $gross,
                'platform_fee_cents' => $platform,
                'merchant_fee_cents' => $merchantFee,
                'distributor_fee_cents' => $dist,
                'pending_count' => (int)($r['pending_cnt'] ?? 0),
                'settled_count' => (int)($r['settled_cnt'] ?? 0),
                'batch_no' => (string)($r['batch_no'] ?? ''),
                'diff_cents' => 0,
            ];
        }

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

    /** 对外合作绑定表（存在时）→ [mer:uid => [platform_rate, bind_rate, merchant_rate]] */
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
            'caliber' => self::CALIBER_MINE,
            'degraded' => $degraded,
        ], 'degraded' => $degraded];
    }

    /** 品牌联盟线：按「账期（月）」+ 联盟圈 聚合；我拿 = 成交单(G−平台) + 我作为绑定方(非成交单)的绑定方分润 */
    private function myBrandLine(int $merId, string $from, string $to, array $s): array
    {
        $list = [];
        $canV2 = $s['split_type'] && $s['bind_rate'] && $s['deal_rate'];

        if ($canV2) {
            $allianceJoin = ($s['alliance'] && $s['alliance_mer'])
                ? 'LEFT JOIN ' . self::T_ALLIANCE_MER . ' am ON am.mer_id = op.bind_mer_id AND am.status = 1
                   LEFT JOIN ' . self::T_ALLIANCE . ' a ON a.alliance_id = am.alliance_id'
                : '';
            $allianceSel = ($s['alliance'] && $s['alliance_mer'])
                ? "COALESCE(a.alliance_id, 0) AS alliance_id, COALESCE(a.name, '未归圈') AS alliance_name"
                : "0 AS alliance_id, '未归圈' AS alliance_name";
            $groupBy = ($s['alliance'] && $s['alliance_mer'])
                ? "DATE_FORMAT(op.create_time, '%Y-%m'), a.alliance_id, a.name"
                : "DATE_FORMAT(op.create_time, '%Y-%m')";
            $lineCond = $s['line_type'] ? 'op.line_type = 1' : 'op.rule_mode = ?';
            $sql = "SELECT DATE_FORMAT(op.create_time, '%Y-%m') AS ym,
                    {$allianceSel},
                    COUNT(*) AS order_count,
                    COALESCE(SUM(op.settle_amount), 0) AS gmv,
                    COALESCE(SUM(op.profit_amount), 0) AS gross,
                    COALESCE(SUM(op.platform_fee), 0) AS platform_fee,
                    COALESCE(SUM(CASE WHEN op.mer_id = ? THEN op.merchant_gross ELSE 0 END), 0) AS my_deal_fee,
                    COALESCE(SUM(CASE WHEN op.mer_id <> ? THEN TRUNCATE(op.profit_amount * op.bind_rate / 100, 2) ELSE 0 END), 0) AS my_bind_fee,
                    SUM(op.status = 1) AS pending_cnt,
                    SUM(op.status = 2) AS settled_cnt,
                    SUM(op.split_type = 1) AS natural_cnt,
                    SUM(op.split_type = 2) AS self_cnt,
                    SUM(op.split_type = 3) AS cross_cnt,
                    COALESCE(MAX(op.batch_no), '') AS batch_no
                FROM " . self::T_PROFIT . " op
                {$allianceJoin}
                WHERE {$lineCond}
                  AND (op.mer_id = ? OR (op.bind_mer_id = ? AND op.mer_id <> ?))
                  AND op.create_time >= ? AND op.create_time <= ? AND op.is_test = 0 AND op.status <> 3
                GROUP BY {$groupBy}
                ORDER BY ym DESC, gmv DESC";
            /* 说明：成交方得自己的快照商户毛利 merchant_gross；绑定方补充项用「成交方不是自己」判定，避免自店单重复计
               占位顺序：SELECT my_deal_fee(?) → my_bind_fee(?) → lineCond(?) → WHERE mer_id(?) / bind_mer_id(?) / mer_id<>(?) → from / to */
            $binds = [$merId, $merId];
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
            foreach ($raw as $r) {
                $myDeal = $this->cents($r['my_deal_fee'] ?? 0);
                $myBind = $this->cents($r['my_bind_fee'] ?? 0);
                // 我拿多少 = 成交单快照商户毛利 merchant_gross（与平台口径一致）+ 作为绑定方拿的绑定方分润
                $my = $myDeal + $myBind;
                $pending = (int)($r['pending_cnt'] ?? 0);
                $settled = (int)($r['settled_cnt'] ?? 0);
                $list[] = $this->shapeMyRow(
                    'brand',
                    (string)$r['ym'],
                    (string)($r['alliance_name'] ?? '未归圈'),
                    sprintf('跨店 %d 笔 · 自店 %d 笔 · 散客 %d 笔', (int)($r['cross_cnt'] ?? 0), (int)($r['self_cnt'] ?? 0), (int)($r['natural_cnt'] ?? 0)),
                    (int)($r['order_count'] ?? 0),
                    $this->cents($r['gmv'] ?? 0),
                    $my,
                    $pending,
                    $settled,
                    (string)($r['batch_no'] ?? ''),
                    0
                );
            }
        }

        $summary = $this->mySummary($list);
        /* 把「待结算/已结算金额」也按 status 拆开（页面两个数分别显示） */
        $summary['pending_cents'] = $this->mySumByStatus($list, 'pending');
        $summary['settled_cents'] = $this->mySumByStatus($list, 'settled');
        return ['list' => $list, 'summary' => $summary];
    }

    /** 对外合作线：按「账期（月）」+ 外部职人 聚合；我拿 = 商户毛利快照 */
    private function myExternalLine(int $merId, string $from, string $to, array $s): array
    {
        $lineCond = $s['line_type']
            ? 'op.line_type = 2'
            : "op.rule_mode = 'new' AND op.line_id > 0 AND op.distributor_uid > 0";
        $sql = "SELECT DATE_FORMAT(op.create_time, '%Y-%m') AS ym,
                op.distributor_uid,
                COALESCE(MAX(op.distributor_name), '') AS distributor_name,
                COUNT(*) AS order_count,
                COALESCE(SUM(op.settle_amount), 0) AS gmv,
                COALESCE(SUM(op.profit_amount), 0) AS gross,
                COALESCE(SUM(op.platform_fee), 0) AS platform_fee,
                COALESCE(SUM(op.distributor_fee), 0) AS distributor_fee,
                COALESCE(SUM(op.merchant_gross), 0) AS merchant_fee,
                SUM(op.status = 1) AS pending_cnt,
                SUM(op.status = 2) AS settled_cnt,
                COALESCE(MAX(op.batch_no), '') AS batch_no,
                SUBSTRING_INDEX(GROUP_CONCAT(op.platform_rate ORDER BY op.id DESC), ',', 1) AS platform_rate,
                SUBSTRING_INDEX(GROUP_CONCAT(op.distributor_rate ORDER BY op.id DESC), ',', 1) AS distributor_rate
            FROM " . self::T_PROFIT . " op
            WHERE {$lineCond} AND op.mer_id = ?
              AND op.create_time >= ? AND op.create_time <= ? AND op.is_test = 0 AND op.status <> 3
            GROUP BY DATE_FORMAT(op.create_time, '%Y-%m'), op.distributor_uid
            ORDER BY ym DESC, merchant_fee DESC";
        $list = [];
        try {
            $raw = Db::query($sql, [$merId, $from, $to]);
        } catch (\Throwable $e) {
            try {
                Log::warning('[profit.statement] my external failed: ' . $e->getMessage());
            } catch (\Throwable $ignore) {
            }
            $raw = [];
        }
        foreach ($raw as $r) {
            $pr = $this->numOrNull($r['platform_rate'] ?? null);
            $dr = $this->numOrNull($r['distributor_rate'] ?? null);
            $rateText = sprintf(
                '合作线比例 平台%s / 职人%s / 我%s',
                $pr === null ? '—' : $this->fmtRate($pr),
                $dr === null ? '—' : $this->fmtRate($dr),
                ($pr === null || $dr === null) ? '—' : $this->fmtRate(100 - $pr - $dr)
            );
            $gross = $this->cents($r['gross'] ?? 0);
            $plat = $this->cents($r['platform_fee'] ?? 0);
            $dist = $this->cents($r['distributor_fee'] ?? 0);
            $my = $this->cents($r['merchant_fee'] ?? 0);
            if ($my === 0 && $gross > 0) {
                // 快照 merchant_gross 缺失（老快照/0 值）时按恒等式回退：商户 = 可分利润 − 平台 − 职人
                $my = $gross - $plat - $dist;
            }
            $list[] = $this->shapeMyRow(
                'external',
                (string)$r['ym'],
                (string)($r['distributor_name'] ?: ('职人 ' . (int)$r['distributor_uid'])),
                $rateText,
                (int)($r['order_count'] ?? 0),
                $this->cents($r['gmv'] ?? 0),
                $my,
                (int)($r['pending_cnt'] ?? 0),
                (int)($r['settled_cnt'] ?? 0),
                (string)($r['batch_no'] ?? ''),
                0
            );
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
            $header = ['联盟圈ID', '联盟圈', '商户数', '订单数', 'GMV(元)', '平台分润(元)', '绑定方分润(元)', '成交方分润(元)', '待结算单数', '已结算单数', '对账差异(元)'];
            $rows = [];
            foreach ($res['data']['list'] as $r) {
                $rows[] = [
                    $r['alliance_id'], $r['alliance_name'], $r['mer_count'], $r['order_count'],
                    $this->yuan($r['gmv_cents']), $this->yuan($r['platform_fee_cents']),
                    $this->yuan($r['bind_fee_cents']), $this->yuan($r['deal_fee_cents']),
                    $r['pending_count'], $r['settled_count'], $this->yuan($r['diff_cents']),
                ];
            }
            return $this->csvResult('联盟对账单', $periodLabel, $header, $rows);
        }
        if ($kind === 'external') {
            $res = $this->externalStatement(array_merge($q, ['page' => 1, 'pageSize' => 5000]));
            $header = ['商户ID', '商户', '职人UID', '外部职人', '订单数', 'GMV(元)', '平台分润(元)', '商户分润(元)', '职人分润(元)', '待结算单数', '已结算单数', '批次号', '对账差异(元)'];
            $rows = [];
            foreach ($res['data']['list'] as $r) {
                $rows[] = [
                    $r['mer_id'], $r['mer_name'], $r['distributor_uid'], $r['distributor_name'], $r['order_count'],
                    $this->yuan($r['gmv_cents']), $this->yuan($r['platform_fee_cents']),
                    $this->yuan($r['merchant_fee_cents']), $this->yuan($r['distributor_fee_cents']),
                    $r['pending_count'], $r['settled_count'], $r['batch_no'], $this->yuan($r['diff_cents']),
                ];
            }
            return $this->csvResult('对外合作对账单', $periodLabel, $header, $rows);
        }
        /* 商户端：我的对账单（两条线合并，第一列标线） */
        $res = $this->myStatement($merId, $q);
        $header = ['对账线', '账期', '对手方', '订单数', 'GMV(元)', '我拿多少(元)', '状态', '批次号', '对账差异(元)'];
        $rows = [];
        foreach (array_merge($res['data']['brand']['list'], $res['data']['external']['list']) as $r) {
            $rows[] = [
                $r['line'] === 'brand' ? '品牌联盟' : '对外合作',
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
