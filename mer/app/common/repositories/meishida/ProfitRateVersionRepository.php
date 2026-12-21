<?php
// +----------------------------------------------------------------------
// | 每食达 分润 P0 · T2：比例版本主数据读写（eb_meishida_profit_rate_version）
// | 老板硬要求 #2：订单归因必须取「当时生效版本」，不得用当前方案反查历史
// | 依据：02-数据模型-DDL草案.md §1.7 / 03-接口契约.md §1.1 §7 / 04-状态机.md §2.2-5
// |
// | 关键口径（与 T1 上线的表结构/数据对齐）：
// |   ① 解析「当时生效版本」：effective_at <= 订单成交时刻，取 effective_at/version_no 最大的一条；
// |      **不按 status 过滤** —— status=0 表示"已被更高版本取代"，但它对更早的订单依然是当时生效版本；
// |      status 只用于 UI/筛选，不参与历史归因（否则月中改比例会让旧单反查到新比例）。
// |   ② 写入（审批通过瞬间）：version_no 同 scope 自增；旧版本（effective_at <= 新版本）置 status=0；
// |      幂等：source_type+source_id 已存在过版本则直接返回该页（同一变更单重复审批不产生第二个版本）。
// |   ③ 三比例之和必须 = 100（±0.01），否则拒绝写入（尾差是金额层处理，不在比例层处理）。
// |   ④ 展示串 rate_display 服务端拼装（03 §7），前端零拼接；本类同时提供拼装所需的"前值/后值"。
// | 开关：本类被 ProfitP0OrderSettle 调用；开关关闭时 P0 结算路径不启用，本类也不会被业务写入触发。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\facade\Db;

class ProfitRateVersionRepository
{
    public const TABLE = 'meishida_profit_rate_version';

    public const SCOPE_NATURAL = 'natural';
    public const SCOPE_LINE = 'line';
    public const SCOPE_STAFF = 'staff';
    public const SCOPE_GLOBAL = 'global';

    public const MODE_IMMEDIATE = 'immediate';
    public const MODE_NEXT_MONTH = 'next_month_1';

    /** 三比例和允许的取整差（比例是百分数 2 位小数，正常应严格 100） */
    public const RATE_SUM_TOLERANCE = 0.01;

    /** 比例越界上限（与 ProfitLineRules::cfgAll 同一口径） */
    public const PLATFORM_MAX = 20.0;
    public const LINE_MAX = 60.0;
    public const MERCHANT_MIN = 20.0;
    public const SUM_MAX = 80.0;

    public const SCOPE_TEXT = [
        self::SCOPE_NATURAL => '自然单',
        self::SCOPE_LINE => '合作线',
        self::SCOPE_STAFF => '业务员',
        self::SCOPE_GLOBAL => '平台全局',
    ];

    // ==================================================================
    // 读取：当时生效版本
    // ==================================================================

    /**
     * 取某 scope 在 $atTime「当时生效」的比例版本
     * @param string $atTime 订单成交时刻（Y-m-d H:i:s）；空=当前时刻
     * @return array|null 无版本返回 null（调用方必须降级处理，不得静默按当前方案算）
     */
    public function resolveAt(string $scopeType, int $merId, int $lineId, string $atTime = ''): ?array
    {
        $at = $this->normalizeTime($atTime);
        $query = Db::name(self::TABLE)
            ->where('scope_type', $scopeType)
            ->where('mer_id', $merId)
            ->where('line_id', $lineId)
            ->where('effective_at', '<=', $at);
        $row = $query->order('effective_at desc, version_no desc, rate_version_id desc')->find();
        return $row ? $this->normalize($row) : null;
    }

    /** 自然单版本（line_id 恒 0） */
    public function resolveNatural(int $merId, string $atTime = ''): ?array
    {
        return $this->resolveAt(self::SCOPE_NATURAL, $merId, 0, $atTime);
    }

    /** 合作线版本；staff 线走 scope_type=staff（T1 迁移已按 line_type 分流） */
    public function resolveLine(int $merId, int $lineId, string $atTime = '', string $lineType = 'distributor'): ?array
    {
        if ($lineId <= 0) return null;
        $scope = $lineType === 'sales' ? self::SCOPE_STAFF : self::SCOPE_LINE;
        $row = $this->resolveAt($scope, $merId, $lineId, $atTime);
        if ($row === null && $scope === self::SCOPE_STAFF) {
            // 兼容：sales 线若迁移时落到 line scope（历史数据形态不唯一），回退按 line 查一次
            $row = $this->resolveAt(self::SCOPE_LINE, $merId, $lineId, $atTime);
        }
        return $row;
    }

    /**
     * 某 scope 的当前生效版本（UI/接口用；与 resolveAt(now) 等价）
     */
    public function current(string $scopeType, int $merId, int $lineId = 0): ?array
    {
        return $this->resolveAt($scopeType, $merId, $lineId, date('Y-m-d H:i:s'));
    }

    /** 同 scope 全部版本（账单页「按版本筛选/对比」下拉数据源；含已取代版本） */
    public function listByScope(string $scopeType, int $merId, int $lineId = 0): array
    {
        $rows = Db::name(self::TABLE)
            ->where('scope_type', $scopeType)
            ->where('mer_id', $merId)
            ->where('line_id', $lineId)
            ->order('version_no asc, rate_version_id asc')
            ->select()->toArray();
        return array_map([$this, 'normalize'], $rows);
    }

    /** 按主键取一行 */
    public function findById(int $rateVersionId): ?array
    {
        if ($rateVersionId <= 0) return null;
        $row = Db::name(self::TABLE)->where('rate_version_id', $rateVersionId)->find();
        return $row ? $this->normalize($row) : null;
    }

    /** 同一 scope 内紧邻的上一版本（用于展示「原 30%」） */
    public function previous(array $row): ?array
    {
        $prev = Db::name(self::TABLE)
            ->where('scope_type', (string)$row['scope_type'])
            ->where('mer_id', (int)$row['mer_id'])
            ->where('line_id', (int)$row['line_id'])
            ->where('version_no', '<', (int)$row['version_no'])
            ->order('version_no desc')->find();
        return $prev ? $this->normalize($prev) : null;
    }

    /** 同一 scope 内比它更新的版本（用于展示「<时刻> 起改为 25%」） */
    public function nextAfter(array $row): ?array
    {
        $next = Db::name(self::TABLE)
            ->where('scope_type', (string)$row['scope_type'])
            ->where('mer_id', (int)$row['mer_id'])
            ->where('line_id', (int)$row['line_id'])
            ->where('version_no', '>', (int)$row['version_no'])
            ->order('version_no asc')->find();
        return $next ? $this->normalize($next) : null;
    }

    /** 版本对比（03 §1.1 rate-version/compare） */
    public function compare(int $fromVersionId, int $toVersionId): array
    {
        $from = $this->findById($fromVersionId);
        $to = $this->findById($toVersionId);
        if (!$from || !$to) {
            throw ProfitLineException::fail('P0_RATE_VERSION_NOT_FOUND', '比例版本不存在', 404, [
                'from' => $fromVersionId, 'to' => $toVersionId,
            ]);
        }
        $affected = 0;
        $amountCents = 0;
        try {
            $row = Db::name(ProfitLineRepository::ORDER_PROFIT)
                ->whereIn('rate_version', [$fromVersionId, $toVersionId])
                ->field('COUNT(*) AS cnt, COALESCE(SUM(profit_amount),0) AS amt')->find();
            $affected = (int)($row['cnt'] ?? 0);
            $amountCents = (int)round((float)($row['amt'] ?? 0) * 100);
        } catch (\Throwable $e) {
            // 订单表异常不阻断版本对比
        }
        return [
            'from' => $from,
            'to' => $to,
            'diff' => [
                'platform_rate' => round((float)$to['platform_rate'] - (float)$from['platform_rate'], 2),
                'line_rate' => round((float)$to['line_rate'] - (float)$from['line_rate'], 2),
                'merchant_rate' => round((float)$to['merchant_rate'] - (float)$from['merchant_rate'], 2),
            ],
            'affected_orders' => ['count' => $affected, 'amount_cents' => $amountCents],
        ];
    }

    // ==================================================================
    // 写入：审批通过 → 生成新版本
    // ==================================================================

    /**
     * 审批通过瞬间写入新版本（合作线变更 / 平台佣金变更 / 商户自然单比例变更）
     *
     * @param array $params scope_type, mer_id, line_id, platform_rate, line_rate, merchant_rate,
     *                      effective_at(秒), effective_mode, source_type, source_id, operator_id, remark
     * @return array{rate_version_id:int,version_no:int,created:bool,replayed:bool,row:array}
     */
    public function issue(array $params): array
    {
        $scopeType = (string)($params['scope_type'] ?? '');
        if (!isset(self::SCOPE_TEXT[$scopeType])) {
            throw ProfitLineException::fail('P0_PARAM_INVALID', 'scope_type 非法：' . $scopeType, 400, [], 'scope_type');
        }
        $merId = (int)($params['mer_id'] ?? 0);
        $lineId = (int)($params['line_id'] ?? 0);
        if ($scopeType === self::SCOPE_LINE || $scopeType === self::SCOPE_STAFF) {
            if ($lineId <= 0) {
                throw ProfitLineException::fail('P0_PARAM_INVALID', 'scope_type=line/staff 时 line_id 必填', 400, [], 'line_id');
            }
        } elseif ($lineId !== 0) {
            $lineId = 0; // natural/global 的 line_id 恒 0（uk_scope_version 一致性）
        }
        if ($scopeType !== self::SCOPE_GLOBAL && $merId <= 0) {
            throw ProfitLineException::fail('P0_PARAM_INVALID', 'mer_id 必填', 400, [], 'mer_id');
        }

        $p = round((float)($params['platform_rate'] ?? 0), 2);
        $l = round((float)($params['line_rate'] ?? 0), 2);
        $m = round((float)($params['merchant_rate'] ?? 0), 2);
        $this->assertRates($p, $l, $m);

        $effectiveAt = $this->normalizeTime((string)($params['effective_at'] ?? ''));
        $mode = (string)($params['effective_mode'] ?? self::MODE_IMMEDIATE);
        if (!in_array($mode, [self::MODE_IMMEDIATE, self::MODE_NEXT_MONTH], true)) {
            $mode = self::MODE_IMMEDIATE;
        }
        $sourceType = (string)($params['source_type'] ?? 'change');
        $sourceId = (int)($params['source_id'] ?? 0);

        // 幂等：同一来源单据只能产生一个版本（审批重放/重试）
        if ($sourceId > 0) {
            $exist = Db::name(self::TABLE)
                ->where('source_type', $sourceType)->where('source_id', $sourceId)
                ->where('scope_type', $scopeType)->where('mer_id', $merId)->where('line_id', $lineId)
                ->order('rate_version_id asc')->find();
            if ($exist) {
                return [
                    'rate_version_id' => (int)$exist['rate_version_id'],
                    'version_no' => (int)$exist['version_no'],
                    'created' => false,
                    'replayed' => true,
                    'row' => $this->normalize($exist),
                ];
            }
        }

        return Db::transaction(function () use ($scopeType, $merId, $lineId, $p, $l, $m, $effectiveAt, $mode, $sourceType, $sourceId, $params) {
            // 同 scope 版本号自增（行锁防并发撞号；uk_scope_version 兜底）
            $maxNo = (int)Db::name(self::TABLE)
                ->where('scope_type', $scopeType)->where('mer_id', $merId)->where('line_id', $lineId)
                ->lock(true)->max('version_no');
            $versionNo = $maxNo + 1;
            $now = date('Y-m-d H:i:s');
            $id = (int)Db::name(self::TABLE)->insertGetId([
                'scope_type' => $scopeType,
                'mer_id' => $merId,
                'line_id' => $lineId,
                'version_no' => $versionNo,
                'platform_rate' => number_format($p, 2, '.', ''),
                'line_rate' => number_format($l, 2, '.', ''),
                'merchant_rate' => number_format($m, 2, '.', ''),
                'effective_mode' => $mode,
                'effective_at' => $effectiveAt,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'status' => 1,
                'operator_id' => (int)($params['operator_id'] ?? 0),
                'remark' => mb_substr((string)($params['remark'] ?? ''), 0, 255),
                'create_time' => $now,
            ]);
            // 被新版本取代的旧版本置 0（口径：status 只是"是否仍是当前版本"标记，不参与历史归因）
            Db::name(self::TABLE)
                ->where('scope_type', $scopeType)->where('mer_id', $merId)->where('line_id', $lineId)
                ->where('rate_version_id', '<>', $id)
                ->where('effective_at', '<=', $effectiveAt)
                ->update(['status' => 0]);
            $row = Db::name(self::TABLE)->where('rate_version_id', $id)->find();
            return [
                'rate_version_id' => $id,
                'version_no' => $versionNo,
                'created' => true,
                'replayed' => false,
                'row' => $this->normalize($row ?: []),
            ];
        });
    }

    /** 三比例合法性：和=100（±0.01）、平台≤20、线≤60、商户≥20、平台+线≤80 */
    public function assertRates(float $p, float $l, float $m): void
    {
        $sum = round($p + $l + $m, 2);
        if (abs($sum - 100) > self::RATE_SUM_TOLERANCE) {
            throw ProfitLineException::fail('P0_RATE_SUM_INVALID', '三比例之和必须等于 100（当前 ' . $sum . '）', 400, [
                'platform_rate' => $p, 'line_rate' => $l, 'merchant_rate' => $m, 'sum' => $sum,
            ]);
        }
        if ($p < 0 || $p > self::PLATFORM_MAX) {
            throw ProfitLineException::fail('RATE_CAP_EXCEEDED', '平台分润佣金须在 0–20%（当前 ' . $p . '%）', 400,
                ['platform_rate_max' => self::PLATFORM_MAX], 'platform_rate');
        }
        if ($l < 0 || $l > self::LINE_MAX) {
            throw ProfitLineException::fail('RATE_CAP_EXCEEDED', '合作线佣金须在 0–60%（当前 ' . $l . '%）', 400,
                ['line_rate_max' => self::LINE_MAX], 'line_rate');
        }
        if ($m < self::MERCHANT_MIN - 1e-9) {
            throw ProfitLineException::fail('RATE_CAP_EXCEEDED', '商户毛利不得低于 20%（当前 ' . $m . '%）', 400,
                ['merchant_rate_min' => self::MERCHANT_MIN], 'merchant_rate');
        }
        if (round($p + $l, 2) > self::SUM_MAX + 1e-9) {
            throw ProfitLineException::fail('RATE_CAP_EXCEEDED', '平台+合作线合计不得超过 80%', 400,
                ['total_rate_max' => self::SUM_MAX], 'line_rate');
        }
    }

    // ==================================================================
    // 订单快照结构（order_profit.rate_snapshot_json）
    // ==================================================================

    /**
     * 组装整单比例快照（供 order_profit.rate_snapshot_json；对账复算不反查方案）
     * @param array|null $natural 自然单版本行
     * @param array|null $line    合作线版本行（本单命中线时）
     * @param array      $extra   {line_id, line_type, mode, legacy, degraded}
     */
    public function buildOrderSnapshot(?array $natural, ?array $line, array $extra = []): array
    {
        $snap = [
            'engine' => 'p0',
            'mode' => (string)($extra['mode'] ?? 'new'),
            'natural' => $natural ? $this->rateBlock($natural) : null,
            'line' => $line ? $this->rateBlock($line) : null,
            'line_id' => (int)($extra['line_id'] ?? 0),
            'line_type' => (string)($extra['line_type'] ?? 'natural'),
            'version' => (int)($extra['version'] ?? ($line ? ($line['rate_version_id'] ?? 0) : ($natural['rate_version_id'] ?? 0))),
            'legacy' => (int)($extra['legacy'] ?? 0),
            'degraded' => array_values((array)($extra['degraded'] ?? [])),
        ];
        if (!empty($extra['rounding'])) {
            $snap['rounding'] = (array)$extra['rounding'];
        }
        return $snap;
    }

    /**
     * 整单快照 JSON（落 order_profit.rate_snapshot_json varchar(512)）
     * 超长时按可选键优先级裁掉（engine/mode/degraded/rounding 可弃，natural/line/version 不可弃）；
     * 仍超长则抛错（绝不写半截 JSON 造成不可解析）。
     */
    public function encodeSnapshot(array $snap, int $limit = 512): string
    {
        $optional = ['engine', 'mode', 'degraded', 'rounding'];
        $json = json_encode($snap, JSON_UNESCAPED_UNICODE);
        while (strlen((string)$json) > $limit && $optional) {
            $drop = array_shift($optional);
            unset($snap[$drop]);
            $json = json_encode($snap, JSON_UNESCAPED_UNICODE);
        }
        if (strlen((string)$json) > $limit) {
            throw ProfitLineException::fail('P0_SNAPSHOT_TOO_LONG',
                '比例快照超过 ' . $limit . ' 字节，拒绝写半截 JSON', 500, ['length' => strlen((string)$json)]);
        }
        return (string)$json;
    }

    /** 版本行 → 快照块（只放对账需要的字段，字段名与三份设计文档对齐） */
    public function rateBlock(array $row): array
    {
        // 注意：整单快照落 order_profit.rate_snapshot_json varchar(512)，块内只保留
        // 对账必需字段（scope/mer/line 由父级承载），避免截断导致 JSON 非法
        return [
            'rate_version' => (int)($row['rate_version_id'] ?? 0),
            'platform_rate' => round((float)($row['platform_rate'] ?? 0), 2),
            'line_rate' => round((float)($row['line_rate'] ?? 0), 2),
            'merchant_rate' => round((float)($row['merchant_rate'] ?? 0), 2),
            'effective_at' => (string)($row['effective_at'] ?? ''),
        ];
    }

    /** 历史单（迁移前）快照：rate_version=0 + legacy=1，绝不回溯 */
    public function legacySnapshot(array $order = []): array
    {
        return [
            'engine' => 'legacy',
            'mode' => 'legacy',
            'natural' => null,
            'line' => null,
            'version' => 0,
            'legacy' => 1,
            'degraded' => [],
            'snapshot_time' => date('Y-m-d H:i:s'),
        ];
    }

    // ==================================================================
    // rate_display 拼装（03 §7，服务端生成、前端零拼接）
    // ==================================================================

    /**
     * 账单明细展示串
     * @param array  $row        该行引用的版本行
     * @param string $subjectType platform/distributor/staff/merchant
     * @param string $lineType    natural/distributor/sales
     * @param array|null $prev   上一版本（用于「原 30%」）
     * @param array|null $next   更新版本（用于「<时刻> 起改为 25%」）
     */
    public function rateDisplay(array $row, string $subjectType, string $lineType = 'natural', ?array $prev = null, ?array $next = null): string
    {
        $rate = $this->subjectRate($row, $subjectType);
        $name = $this->subjectName($subjectType, $lineType);
        $text = $name . ' ' . ProfitLineRules::rateText($rate) . '%';
        if ($subjectType === 'staff') {
            // 决策#2：业务员平台代发
            $text .= '（平台代发）';
        }
        $suffix = '';
        if ($next !== null && (string)$next['effective_at'] > (string)$row['effective_at']) {
            $nextRate = $this->subjectRate($next, $subjectType);
            if (abs($nextRate - $rate) > 1e-9) {
                $suffix = '（' . (string)$next['effective_at'] . ' 起改为 ' . ProfitLineRules::rateText($nextRate) . '%）';
            }
        } elseif ($prev !== null) {
            $prevRate = $this->subjectRate($prev, $subjectType);
            if (abs($prevRate - $rate) > 1e-9) {
                $suffix = '（原 ' . ProfitLineRules::rateText($prevRate) . '%，' . (string)$row['effective_at'] . ' 生效）';
            }
        }
        $out = $text . $suffix;
        return mb_substr($out, 0, 96);
    }

    /** 便于 T3 批量拼装：一次给出该版本该主体的展示串（含前后版本查询） */
    public function rateDisplayById(int $rateVersionId, string $subjectType, string $lineType = 'natural'): string
    {
        $row = $this->findById($rateVersionId);
        if (!$row) {
            return '';
        }
        $prev = $this->previous($row);
        $next = $this->nextAfter($row);
        return $this->rateDisplay($row, $subjectType, $lineType, $prev, $next);
    }

    public function subjectRate(array $row, string $subjectType): float
    {
        switch ($subjectType) {
            case 'platform':
                return round((float)($row['platform_rate'] ?? 0), 2);
            case 'distributor':
            case 'staff':
                return round((float)($row['line_rate'] ?? 0), 2);
            case 'merchant':
                return round((float)($row['merchant_rate'] ?? 0), 2);
            default:
                return 0.0;
        }
    }

    public function subjectName(string $subjectType, string $lineType = 'natural'): string
    {
        if ($subjectType === 'platform') return '平台';
        if ($subjectType === 'merchant') return '商户';
        if ($subjectType === 'staff' || $lineType === 'sales') return '业务员';
        if ($subjectType === 'distributor') return '职人';
        return '平台';
    }

    // ==================================================================
    // 工具
    // ==================================================================

    public function normalizeTime(string $time): string
    {
        $time = trim($time);
        if ($time === '') return date('Y-m-d H:i:s');
        $ts = strtotime($time);
        if ($ts === false) return date('Y-m-d H:i:s');
        return date('Y-m-d H:i:s', $ts);
    }

    public function normalize(array $row): array
    {
        return [
            'rate_version_id' => (int)($row['rate_version_id'] ?? 0),
            'scope_type' => (string)($row['scope_type'] ?? ''),
            'mer_id' => (int)($row['mer_id'] ?? 0),
            'line_id' => (int)($row['line_id'] ?? 0),
            'version_no' => (int)($row['version_no'] ?? 0),
            'platform_rate' => round((float)($row['platform_rate'] ?? 0), 2),
            'line_rate' => round((float)($row['line_rate'] ?? 0), 2),
            'merchant_rate' => round((float)($row['merchant_rate'] ?? 0), 2),
            'effective_mode' => (string)($row['effective_mode'] ?? self::MODE_IMMEDIATE),
            'effective_at' => (string)($row['effective_at'] ?? ''),
            'source_type' => (string)($row['source_type'] ?? ''),
            'source_id' => (int)($row['source_id'] ?? 0),
            'status' => (int)($row['status'] ?? 1),
            'operator_id' => (int)($row['operator_id'] ?? 0),
            'remark' => (string)($row['remark'] ?? ''),
            'create_time' => (string)($row['create_time'] ?? ''),
        ];
    }
}
