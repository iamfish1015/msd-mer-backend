<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 平台履约看板只读接口（GET /v6/api/fulfill/board）
// +----------------------------------------------------------------------
// | 口径：**不另写一套统计**，直接复用已上线的 LogisticsBoardService::board()
// |   （同城配送链路：eb_msd_logistics_batch + eb_store_order.city_delivery_type=3；
// |    归班按 logistics 配置 cutoff（默认早班 08:00 / 午班 13:00，双班开关）、
// |    承诺送达时刻 = logistics.deadline_noon（默认 18:00））。
// |   本类只做「看板数值 → 前端契约字段」的映射与缺数据声明，不改判定口径。
// |
// | 出参（对齐前端 src/api/fulfill.ts 预留契约 + 老板任务书四项）：
// |   kpis.today_orders      今日履约单量（summary.total）
// |   kpis.pending_accept    待接单（waitPrint + printed：已支付待打单/已打单未入仓）
// |   kpis.delivering        配送中（delivering + handed）
// |   kpis.late_count        超时（已过承诺送达时刻仍未签收）
// |   kpis.delivered_today   今日送达（delivered + signed + completed）
// |   kpis.done_rate         完成率 = 今日送达 / 今日单量（无单 = null，不兜底 0）
// |   kpis.avg_minutes       平均送达时长（LogisticsEfficiencyService；样本 <10 → null）
// | 缺数据：null + degraded；禁止 0 兜底。
// | 只读：本类只有 SELECT（board() 本身也是只读聚合）。
// +----------------------------------------------------------------------

namespace app\common\services\v6;

use app\common\services\meishida\logistics\LogisticsBoardService;
use app\common\services\meishida\logistics\LogisticsSupport;
use think\facade\Db;

class V6FulfillBoardService
{
    /** 前端班次映射 */
    private const SESSION_TEXT = ['morning' => '早班', 'noon' => '午班'];

    /** 「已送达」判定（签收/完成都算今日送达） */
    private const DONE_STATUS = ['delivered', 'signed', 'completed'];

    /**
     * @param array $params date/session/station/mer_id
     * @return array{error:array}|array{data:array,degraded:array}
     */
    public function board(array $params): array
    {
        $t0 = microtime(true);
        $degraded = [];
        $degradedDetail = [];

        $date = trim((string)($params['date'] ?? ''));
        if ($date === '') {
            $date = date('Y-m-d');
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || strtotime($date) === false) {
            return ['error' => ['field' => 'date', 'msg' => 'date 格式应为 YYYY-MM-DD']];
        }
        $station = trim((string)($params['station'] ?? ''));
        $session = strtolower(trim((string)($params['session'] ?? '')));
        if (!in_array($session, ['morning', 'noon'], true)) {
            $session = '';
        }
        $merId = (int)($params['mer_id'] ?? 0);

        // ---- 口径快照（配置读不出来也不阻断看板，用常量兜底并声明）----
        $rules = null;
        try {
            $rules = LogisticsSupport::slotRules();
        } catch (\Throwable $e) {
            $degraded[] = 'fulfill.config.unavailable';
            $degradedDetail['fulfill.config.unavailable'] = 'logistics 归班配置不可读，看板按逻辑默认值计算';
        }
        $deadlineHm = $rules['deadline'] ?? '18:00';
        $cutoffMorning = $rules['cutoff']['morning'] ?? '08:00';
        $cutoffNoon = $rules['cutoff']['noon'] ?? '13:00';
        $dualShift = !empty($rules['dual_shift']);

        // ---- 复用已上线看板（单一口径源）----
        $board = null;
        try {
            /** @var LogisticsBoardService $svc */
            $svc = app()->make(LogisticsBoardService::class);
            $board = $svc->board(['date' => $date, 'station' => $station, 'merId' => $merId]);
        } catch (\Throwable $e) {
            $degraded[] = 'fulfill.board.unavailable';
            $degradedDetail['fulfill.board.unavailable'] = '履约看板聚合失败：' . mb_substr($e->getMessage(), 0, 160);
        }

        if ($board === null) {
            return [
                'data' => [
                    'date' => $date,
                    'session' => $session !== '' ? $session : 'all',
                    'station' => $station !== '' ? $station : null,
                    'generated_at' => V6Support::nowString(),
                    'cache_seconds' => 0,
                    'kpis' => $this->nullKpis(),
                    'shifts' => [],
                    'late_orders' => [],
                    'pending_accept_orders' => [],
                    'caliber' => $this->caliber($date, $session, $station, $cutoffMorning, $cutoffNoon, $deadlineHm, $dualShift, $degradedDetail),
                ],
                'degraded' => array_values(array_unique($degraded)),
            ];
        }

        $summary = (array)($board['summary'] ?? []);
        $eff = (array)($board['efficiency'] ?? []);

        $total = $this->intOrNull($summary['total'] ?? null);
        $delivered = (int)($summary['delivered'] ?? 0);
        $signed = (int)($summary['signed'] ?? 0);
        $doneToday = $delivered + $signed;

        $kpis = [
            'today_orders' => $total,
            'pending_accept' => (int)($summary['waitPrint'] ?? 0) + (int)($summary['printed'] ?? 0),
            'in_warehouse' => (int)($summary['received'] ?? 0) + (int)($summary['sorted'] ?? 0),
            'delivering' => (int)($summary['delivering'] ?? 0) + (int)($summary['handed'] ?? 0),
            'delivered_today' => $doneToday,
            'exception_count' => $this->intOrNull($summary['exception'] ?? null),
            'late_count' => $this->intOrNull($summary['overdue'] ?? null),
            'batches' => $this->intOrNull($summary['batches'] ?? null),
            'done_rate' => ($total !== null && $total > 0) ? round($doneToday / $total, 4) : null,
            'avg_minutes' => $this->secondsToMinutes($eff['avg_deliver_seconds'] ?? null),
            'avg_accept_minutes' => $this->secondsToMinutes($eff['avg_accept_seconds'] ?? null),
            'timeout_rate' => $eff['timeout_rate'] ?? null,
            'efficiency_sample' => $this->intOrNull($eff['sample'] ?? null),
            'efficiency_sample_sufficient' => $eff['sample_sufficient'] ?? null,
            'efficiency_min_sample' => $eff['min_sample'] ?? null,
        ];

        // ---- 班次明细：批次维度（真值）+ 效率均值（样本不足为 null）----
        $shifts = $this->shifts($date, $session, $station, $eff, $degraded, $degradedDetail);

        // ---- 超时订单（已过承诺送达时刻未签收）----
        $courierMap = $this->courierMapByOrderSn(array_map(static function ($o) {
            return (string)($o['orderSn'] ?? '');
        }, (array)($board['overdueOrders'] ?? [])));
        $lateOrders = [];
        foreach ((array)($board['overdueOrders'] ?? []) as $o) {
            $status = (string)($o['logisticsStatus'] ?? '');
            $sn = (string)($o['orderSn'] ?? '');
            $lateOrders[] = [
                'order_id' => (int)($o['orderId'] ?? 0),
                'order_sn' => $sn,
                'mer_id' => (int)($o['merId'] ?? 0),
                'merchant' => $this->str($o['merName'] ?? null),
                'deadline' => $this->str($o['deadline'] ?? null),
                'late_minutes' => isset($o['lateMinutes']) ? (int)$o['lateMinutes'] : null,
                'courier' => $courierMap[$sn] ?? null,
                'status' => $status,
                'status_text' => $status !== '' ? LogisticsSupport::logisticsStatusText($status) : null,
            ];
        }
        if ($lateOrders && $courierMap === []) {
            $degraded[] = 'fulfill.courier.unavailable';
            $degradedDetail['fulfill.courier.unavailable'] = '超时订单未匹配到批次配送员（eb_msd_logistics_batch.courier）：late_orders.courier 置 null';
        }

        // ---- 待接单明细（待打单 + 已打单）----
        $pendingOrders = [];
        foreach ((array)($board['waiting'] ?? []) as $o) {
            $ls = (string)($o['logisticsStatus'] ?? '');
            if (!in_array($ls, ['wait_print', 'printed'], true)) {
                continue;
            }
            $pendingOrders[] = [
                'order_id' => (int)($o['orderId'] ?? 0),
                'order_sn' => (string)($o['orderSn'] ?? ''),
                'mer_id' => (int)($o['merId'] ?? 0),
                'merchant' => $this->str($o['merName'] ?? null),
                'logistics_status' => $ls,
                'logistics_status_text' => LogisticsSupport::logisticsStatusText($ls),
                'pay_price' => V6Support::moneyOrNull($o['payPrice'] ?? null),
                'wait_minutes' => isset($o['waitMinutes']) ? (int)$o['waitMinutes'] : null,
                'cutoff_at' => $this->str($o['cutoffAt'] ?? null),
                'overdue_print' => isset($o['overduePrint']) ? (bool)$o['overduePrint'] : null,
            ];
        }

        // ---- 未结案异常（只读展示用，数量已在 kpis.exception_count）----
        $exceptions = [];
        foreach ((array)($board['exceptions'] ?? []) as $e) {
            $exceptions[] = [
                'exception_id' => (int)($e['exceptionId'] ?? 0),
                'exception_no' => $this->str($e['exceptionNo'] ?? null),
                'order_sn' => $this->str($e['orderSn'] ?? null),
                'batch_no' => $this->str($e['batchNo'] ?? null),
                'type' => $this->str($e['type'] ?? null),
                'type_text' => $this->str($e['typeText'] ?? null),
                'status_text' => $this->str($e['statusText'] ?? null),
                'responsible_text' => $this->str($e['responsibleText'] ?? null),
                'reported_at' => $this->str($e['reportedAt'] ?? null),
            ];
        }

        return [
            'data' => [
                'date' => (string)($board['date'] ?? $date),
                'session' => $session !== '' ? $session : 'all',
                'station' => $station !== '' ? $station : null,
                'generated_at' => (string)($board['generatedAt'] ?? V6Support::nowString()),
                'cache_seconds' => 0,
                'kpis' => $kpis,
                'shifts' => $shifts,
                'late_orders' => $lateOrders,
                'pending_accept_orders' => $pendingOrders,
                'exceptions' => $exceptions,
                'caliber' => $this->caliber($date, $session, $station, $cutoffMorning, $cutoffNoon, $deadlineHm, $dualShift, $degradedDetail),
            ],
            'degraded' => array_values(array_unique($degraded)),
            'took_ms' => round((microtime(true) - $t0) * 1000, 2),
        ];
    }

    // ==================================================================
    // 班次明细
    // ==================================================================

    /**
     * shifts[]：批次维度真值（order_count / done_count）+ 效率均值（样本不足 null）。
     * 一个聚合 SQL 出批量数据，不做 N+1。
     */
    private function shifts(string $date, string $session, string $station, array $eff, array &$degraded, array &$degradedDetail): array
    {
        $rows = [];
        try {
            $sql = "SELECT b.session,
                           COUNT(*) AS order_count,
                           SUM(CASE WHEN o.logistics_status IN ('delivered','signed','completed') THEN 1 ELSE 0 END) AS done_count,
                           SUM(CAST(ROUND(o.pay_price * 100) AS SIGNED)) AS pay_price_cents,
                           MIN(b.batch_no) AS batch_no_first,
                           MIN(b.courier) AS courier,
                           COUNT(DISTINCT b.batch_no) AS batch_count
                    FROM `eb_msd_logistics_batch` b
                    INNER JOIN `eb_store_order` o ON o.logistics_batch_no = b.batch_no
                    WHERE b.delivery_date = :date AND o.is_del = 0";
            $bind = ['date' => $date];
            if ($station !== '') {
                $sql .= ' AND b.station_code = :station';
                $bind['station'] = $station;
            }
            $sql .= ' GROUP BY b.session ORDER BY b.session ASC';
            $rows = Db::query($sql, $bind);
        } catch (\Throwable $e) {
            $degraded[] = 'fulfill.shift.unavailable';
            $degradedDetail['fulfill.shift.unavailable'] = '班次聚合失败：' . mb_substr($e->getMessage(), 0, 120);
            return [];
        }

        if (!$rows) {
            $degraded[] = 'fulfill.batch.empty';
            $degradedDetail['fulfill.batch.empty'] = $date . ' 无归批批次（eb_msd_logistics_batch 当日无记录）：shifts[] 为空，kpis 仍按未归批订单计';
            return [];
        }

        // 效率分桶（by_session）→ session => row
        $effBySession = [];
        foreach ((array)($eff['by_session'] ?? []) as $b) {
            $effBySession[(string)($b['session'] ?? '')] = $b;
        }

        $out = [];
        foreach ($rows as $r) {
            $s = (string)($r['session'] ?? '');
            if ($session !== '' && $s !== $session) {
                continue;
            }
            $e = $effBySession[$s] ?? [];
            $orderCount = (int)($r['order_count'] ?? 0);
            $timeoutRate = isset($e['timeout_rate']) && $orderCount > 0 ? (float)$e['timeout_rate'] : null;
            $out[] = [
                'session' => $s,
                'session_text' => self::SESSION_TEXT[$s] ?? $s,
                'courier' => $this->str($r['courier'] ?? null),
                'batch_no' => $this->str($r['batch_no_first'] ?? null),
                'batch_count' => (int)($r['batch_count'] ?? 0),
                'order_count' => $orderCount,
                'done_count' => (int)($r['done_count'] ?? 0),
                'pay_price_total_cents' => (int)($r['pay_price_cents'] ?? 0),
                'pay_price_total' => V6Support::moneyOrNull(((int)($r['pay_price_cents'] ?? 0)) / 100),
                'avg_minutes' => $this->secondsToMinutes($e['avg_deliver_seconds'] ?? null),
                'avg_accept_minutes' => $this->secondsToMinutes($e['avg_accept_seconds'] ?? null),
                'on_time_rate' => $timeoutRate === null ? null : round(1 - $timeoutRate, 4),
                'timeout_rate' => $timeoutRate,
                'efficiency_sample' => $this->intOrNull($e['sample'] ?? null),
                'efficiency_sample_sufficient' => $e['sample_sufficient'] ?? null,
            ];
        }
        return $out;
    }

    // ==================================================================
    // 杂项
    // ==================================================================

    /**
     * 订单号 → 批次配送员（eb_msd_logistics_batch.courier）
     * 一条 SQL 批量取，不做 N+1；取不到返回 []（调用方据此声明 degraded）。
     */
    private function courierMapByOrderSn(array $orderSns): array
    {
        $orderSns = array_values(array_filter(array_unique(array_map('strval', $orderSns)), static function ($v) {
            return $v !== '';
        }));
        if (!$orderSns) {
            return [];
        }
        try {
            $in = "'" . implode("','", array_map(static function ($v) {
                return str_replace("'", '', $v);
            }, $orderSns)) . "'";
            $rows = Db::query(
                "SELECT o.order_sn, MIN(b.courier) AS courier
                 FROM `eb_store_order` o
                 INNER JOIN `eb_msd_logistics_batch` b ON b.batch_no = o.logistics_batch_no
                 WHERE o.order_sn IN ({$in}) AND b.courier <> ''
                 GROUP BY o.order_sn"
            );
            $map = [];
            foreach ($rows as $r) {
                $map[(string)$r['order_sn']] = (string)$r['courier'];
            }
            return $map;
        } catch (\Throwable $e) {
            return [];
        }
    }

    private function intOrNull($v): ?int
    {
        return $v === null || $v === '' ? null : (int)$v;
    }

    /** 秒 → 分钟（1 位小数；null 透传，不兜底 0） */
    private function secondsToMinutes($v): ?float
    {
        if ($v === null || $v === '') {
            return null;
        }
        return round(((int)$v) / 60, 1);
    }

    private function str($v): ?string
    {
        if ($v === null) {
            return null;
        }
        $s = trim((string)$v);
        return $s === '' ? null : $s;
    }

    /** 看板整体不可用时的空结构（所有数值 null，不兜底 0） */
    private function nullKpis(): array
    {
        return [
            'today_orders' => null,
            'pending_accept' => null,
            'in_warehouse' => null,
            'delivering' => null,
            'delivered_today' => null,
            'exception_count' => null,
            'late_count' => null,
            'batches' => null,
            'done_rate' => null,
            'avg_minutes' => null,
            'avg_accept_minutes' => null,
            'timeout_rate' => null,
            'efficiency_sample' => null,
            'efficiency_sample_sufficient' => null,
            'efficiency_min_sample' => null,
        ];
    }

    /** 口径声明（前端/文档/验收同一份） */
    private function caliber(
        string $date,
        string $session,
        string $station,
        string $cutoffMorning,
        string $cutoffNoon,
        string $deadlineHm,
        bool $dualShift,
        array $detail
    ): array {
        return [
            'version' => 'v6w1.20261218',
            'timezone' => V6Support::TZ,
            'source' => '复用已上线 LogisticsBoardService::board()（eb_msd_logistics_batch + eb_store_order.city_delivery_type=3）',
            'date' => $date,
            'session_filter' => $session !== '' ? $session : 'all',
            'station' => $station !== '' ? $station : null,
            'slot' => [
                'cutoff_morning' => $cutoffMorning,
                'cutoff_noon' => $cutoffNoon,
                'dual_shift' => $dualShift,
                'deadline' => $deadlineHm,
                'rule' => '归班：create_time < 早班截单 → 当日早班；双班开启且 < 午班截单 → 当日午班；否则次日早班。承诺送达 = 配送日 ' . $deadlineHm . ':00',
            ],
            'kpi_rule' => 'today_orders=summary.total；pending_accept=waitPrint+printed；delivering=delivering+handed；delivered_today=delivered+signed；late_count=已过承诺送达未签收；done_rate=delivered_today/today_orders（无单 null）',
            'efficiency_rule' => 'avg_minutes 取 LogisticsEfficiencyService.avg_deliver_seconds/60；样本 < min_sample → null（前端显示「—（样本不足 N 单）」）',
            'courier_rule' => 'courier 取 eb_msd_logistics_batch.courier（批次配送员，按班次/订单号回查）；取不到 → null + degraded=fulfill.courier.unavailable',
            'missing' => 'null + degraded[]，禁止 0 兜底',
            'degraded_detail' => $detail,
            'server_time' => V6Support::nowString(),
        ];
    }
}
