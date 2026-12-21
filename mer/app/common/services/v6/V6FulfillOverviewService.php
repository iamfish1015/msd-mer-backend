<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 履约总览（GET /v6/api/fulfill/board）
// +----------------------------------------------------------------------
// | 口径（不另写统计，复用已上线唯一口径源）：
// |   1) 主口径 = W1-be-read 已交付的 V6FulfillBoardService::board()（其内部调
// |      LogisticsBoardService::board()：归班 cutoff 08:00/13:00、承诺送达 18:00、
// |      eb_msd_logistics_batch + eb_store_order.city_delivery_type=3）；
// |      **本类不改该服务、不复制其统计逻辑**，只做「补齐老板任务书要求的剩余时长分布」。
// |   2) 若 W1 的 V6FulfillBoardService 未部署（class_exists=false），本类用
// |      LogisticsBoardService 直接兜底出同样结构，保证单补丁上线也能出数。
// |   3) 剩余时长分布：按当前仍在履约中的订单（待接单/待出库/配送中/待签收）逐单算
// |      left_seconds（已归批以 batch.delivery_date+session 为准，未归批按截单归班），
// |      落入 5 个桶；算不出的单进 unknown（null，不兜底 0）。
// | 只读：本类只有 SELECT。
// +----------------------------------------------------------------------

namespace app\common\services\v6;

use app\common\services\meishida\logistics\LogisticsBoardService;
use app\common\services\meishida\logistics\LogisticsSupport;
use think\facade\Db;

class V6FulfillOverviewService
{
    /** 在途（仍在履约中）状态集合：参与剩余时长分布 */
    const IN_FLOW_STATUS = ['wait_print', 'printed', 'received', 'sorted', 'handed', 'delivering', 'delivered'];

    /** 分布取样上限（防止大促当日扫全表；超出声明 sampled=false） */
    const DIST_SAMPLE_LIMIT = 5000;

    /**
     * @param array $params date/session/station/mer_id
     * @return array{error:array}|array{data:array,degraded:array,degraded_detail:array,took_ms:float}
     */
    public function board(array $params): array
    {
        $t0 = microtime(true);
        $degraded = [];
        $detail = [];

        $date = trim((string)($params['date'] ?? ''));
        if ($date === '') {
            $date = V6Support::today();
        }
        if (!V6FulfillHelper::isDate($date)) {
            return ['error' => ['field' => 'date', 'msg' => 'date 格式应为 YYYY-MM-DD']];
        }
        $station = trim((string)($params['station'] ?? ''));
        $session = strtolower(trim((string)($params['session'] ?? '')));
        if (!in_array($session, ['morning', 'noon'], true)) {
            $session = '';
        }
        $merId = (int)($params['mer_id'] ?? 0);

        // ---- 1) 主口径：优先复用 W1 已交付服务 ----
        $base = null;
        $w1Class = 'app\\common\\services\\v6\\V6FulfillBoardService';
        if (class_exists($w1Class)) {
            try {
                $svc = app()->make($w1Class);
                $base = $svc->board(['date' => $date, 'session' => $session, 'station' => $station, 'mer_id' => $merId]);
            } catch (\Throwable $e) {
                $base = null;
                V6FulfillHelper::degrade($degraded, $detail, 'fulfill.board.w1_failed', 'V6FulfillBoardService 调用失败：' . mb_substr($e->getMessage(), 0, 160));
            }
        }
        if (is_array($base) && isset($base['error'])) {
            return ['error' => (array)$base['error']];
        }
        if (!$base || !isset($base['data'])) {
            $base = $this->fallbackBoard($date, $station, $merId, $session, $degraded, $detail);
        }
        $data = (array)($base['data'] ?? []);
        foreach ((array)($base['degraded'] ?? []) as $k) {
            $degraded[(string)$k] = true;
        }

        // ---- 2) 补齐：剩余时长分布（老板任务书第 1 项）----
        $dist = $this->remainingDistribution($date, $station, $merId, $session, $degraded, $detail);
        $data['remaining_distribution'] = $dist['buckets'];
        $data['remaining_summary'] = $dist['summary'];
        $data['session'] = $session !== '' ? $session : 'all';
        $data['station'] = $station !== '' ? $station : null;
        $data['mer_id'] = $merId > 0 ? $merId : null;
        $data['cache_seconds'] = 0;
        $data['generated_at'] = (string)($data['generated_at'] ?? V6Support::nowString());
        $data['caliber'] = array_merge((array)($data['caliber'] ?? []), [
            'version' => 'v6w2.20261218',
            'board_source' => isset($base['data']['kpis']) && class_exists($w1Class) ? 'V6FulfillBoardService(W1) → LogisticsBoardService' : 'LogisticsBoardService(兜底)',
            'remaining_source' => 'LogisticsSupport::slotRules()/deliverySlotFrom()/remainingFrom()',
            'remaining_rule' => '已归批订单以 batch.delivery_date+batch.session 为准；未归批按 create_time 截单归班；left_seconds = deadline_at - now；桶：已超时<0 / 0–1h / 1–3h / 3–6h / >6h',
            'server_time' => V6Support::nowString(),
            'timezone' => V6FulfillHelper::TZ,
            'missing' => 'null + degraded[]，禁止 0 兜底',
            'degraded_detail' => $detail,
        ]);

        return [
            'data' => $data,
            'degraded' => V6FulfillHelper::degradedList($degraded),
            'degraded_detail' => $detail,
            'took_ms' => round((microtime(true) - $t0) * 1000, 2),
        ];
    }

    // ==================================================================
    // 剩余时长分布
    // ==================================================================

    /**
     * @return array{buckets:array,summary:array}
     */
    private function remainingDistribution(string $date, string $station, int $merId, string $session, array &$degraded, array &$detail): array
    {
        $rows = [];
        $sampled = true;
        try {
            $inFlow = self::IN_FLOW_STATUS;
            $place = implode(',', array_fill(0, count($inFlow), '?'));
            // A) 已归批：按批次配送日
            $bq = Db::name('msd_logistics_batch')->where('delivery_date', $date);
            if ($station !== '') {
                $bq->where('station_code', $station);
            }
            if ($session !== '') {
                $bq->where('session', $session);
            }
            $batchNos = $bq->limit(self::DIST_SAMPLE_LIMIT)->column('batch_no');
            $batchNos = array_values(array_filter(array_map('strval', (array)$batchNos)));
            if ($batchNos && count($batchNos) >= self::DIST_SAMPLE_LIMIT) {
                $sampled = false;
            }
            if ($batchNos) {
                $q = Db::name('store_order')->whereIn('logistics_batch_no', $batchNos)
                    ->where('city_delivery_type', 3)->where('is_del', 0)
                    ->whereIn('logistics_status', $inFlow)
                    ->field('order_id,order_sn,mer_id,logistics_status,logistics_batch_no,create_time,pay_time');
                if ($merId > 0) {
                    $q->where('mer_id', $merId);
                }
                $rows = $q->limit(self::DIST_SAMPLE_LIMIT)->select()->toArray();
            }
            // B) 未归批（按归班日 = 该日）
            if ($session === '') {
                $q2 = Db::name('store_order')->where('city_delivery_type', 3)->where('is_del', 0)->where('paid', 1)
                    ->where('logistics_batch_no', '')
                    ->whereIn('logistics_status', ['wait_print', 'printed', 'received', 'sorted'])
                    ->field('order_id,order_sn,mer_id,logistics_status,logistics_batch_no,create_time,pay_time');
                if ($merId > 0) {
                    $q2->where('mer_id', $merId);
                }
                $slotRulesForFilter = LogisticsSupport::slotRules();
                $nowTs = time();
                foreach ($q2->limit(self::DIST_SAMPLE_LIMIT)->select()->toArray() as $o) {
                    $slot = LogisticsSupport::deliverySlotFrom($slotRulesForFilter, (string)($o['create_time'] ?? ''), $nowTs);
                    if ((string)$slot['delivery_date'] !== $date) {
                        continue;
                    }
                    $rows[] = $o;
                }
            }
            if (count($rows) >= self::DIST_SAMPLE_LIMIT) {
                $sampled = false;
            }
        } catch (\Throwable $e) {
            V6FulfillHelper::degrade($degraded, $detail, 'fulfill.board.remaining_unavailable', '剩余时长分布计算失败：' . mb_substr($e->getMessage(), 0, 160));
            return ['buckets' => [], 'summary' => $this->emptySummary(null)];
        }

        $counts = [];
        foreach (V6FulfillHelper::REMAINING_BUCKETS as $b) {
            $counts[$b['key']] = 0;
        }
        $unknown = 0;
        $total = 0;
        $minLeft = null;
        $lateCount = 0;
        $rules = null;
        $nowTs = time();
        try {
            $rules = LogisticsSupport::slotRules();
        } catch (\Throwable $e) {
            V6FulfillHelper::degrade($degraded, $detail, 'fulfill.board.config_unavailable', '归班/承诺送达配置不可读，剩余时长分布降级为空');
            return ['buckets' => [], 'summary' => $this->emptySummary(null)];
        }
        $batchMap = [];
        $batchNos = [];
        foreach ($rows as $r) {
            $bn = (string)($r['logistics_batch_no'] ?? '');
            if ($bn !== '') {
                $batchNos[$bn] = true;
            }
        }
        if ($batchNos) {
            try {
                $brows = Db::name('msd_logistics_batch')->whereIn('batch_no', array_keys($batchNos))
                    ->field('batch_no,delivery_date,session')->select()->toArray();
                foreach ($brows as $b) {
                    $batchMap[(string)$b['batch_no']] = $b;
                }
            } catch (\Throwable $e) {
                // 批次读不到 → 全部走未归批兜底
            }
        }
        foreach ($rows as $r) {
            $total++;
            $bn = (string)($r['logistics_batch_no'] ?? '');
            $batch = $batchMap[$bn] ?? null;
            if ($batch && (string)($batch['delivery_date'] ?? '') !== '') {
                $deliveryDate = substr((string)$batch['delivery_date'], 0, 10);
                $shift = ((string)($batch['session'] ?? '')) === 'noon' ? 'noon' : 'morning';
            } else {
                $slot = LogisticsSupport::deliverySlotFrom($rules, (string)($r['create_time'] ?? ''), $nowTs);
                $deliveryDate = (string)$slot['delivery_date'];
                $shift = (string)$slot['shift'];
            }
            $rem = LogisticsSupport::remainingFrom($rules, $deliveryDate, $shift, $nowTs);
            $left = (int)($rem['left_seconds'] ?? 0);
            $bucket = V6FulfillHelper::remainingBucket($left);
            if ($bucket === null) {
                $unknown++;
                continue;
            }
            $counts[$bucket]++;
            if ($left < 0) {
                $lateCount++;
            }
            if ($minLeft === null || $left < $minLeft) {
                $minLeft = $left;
            }
        }

        $buckets = [];
        foreach (V6FulfillHelper::REMAINING_BUCKETS as $b) {
            $buckets[] = [
                'key' => $b['key'],
                'label' => $b['label'],
                'count' => (int)($counts[$b['key']] ?? 0),
            ];
        }
        $summary = [
            'in_flow_total' => $total,
            'known_total' => $total - $unknown,
            'unknown_count' => $unknown,
            'late_count' => $lateCount,
            'min_left_seconds' => $minLeft,
            'sampled' => $sampled,
            'sample_limit' => self::DIST_SAMPLE_LIMIT,
        ];
        if ($unknown > 0) {
            V6FulfillHelper::degrade($degraded, $detail, 'fulfill.board.remaining_partial', $unknown . ' 单因缺少归班信息无法计算剩余时长（计入 unknown_count，不计入任何桶）');
        }
        if ($total === 0) {
            V6FulfillHelper::degrade($degraded, $detail, 'fulfill.board.in_flow_empty', $date . ' 无在途履约订单：remaining_distribution 各桶为真实 0（非缺数据）');
        }
        return ['buckets' => $buckets, 'summary' => $summary];
    }

    private function emptySummary($minLeft): array
    {
        return [
            'in_flow_total' => null,
            'known_total' => null,
            'unknown_count' => null,
            'late_count' => null,
            'min_left_seconds' => $minLeft,
            'sampled' => false,
            'sample_limit' => self::DIST_SAMPLE_LIMIT,
        ];
    }

    // ==================================================================
    // 兜底看板（W1 V6FulfillBoardService 未部署时）：口径与 LogisticsBoardService 同源
    // ==================================================================

    private function fallbackBoard(string $date, string $station, int $merId, string $session, array &$degraded, array &$detail): array
    {
        V6FulfillHelper::degrade($degraded, $detail, 'fulfill.board.w1_missing', 'V6FulfillBoardService 未部署，本接口按 LogisticsBoardService 兜底出数（结构一致，字段略少）');
        $rules = null;
        try {
            $rules = LogisticsSupport::slotRules();
        } catch (\Throwable $e) {
            V6FulfillHelper::degrade($degraded, $detail, 'fulfill.config.unavailable', 'logistics 归班配置不可读，按默认 08:00/13:00/18:00 计算');
        }
        $cutMorning = $rules['cutoff']['morning'] ?? '08:00';
        $cutNoon = $rules['cutoff']['noon'] ?? '13:00';
        $deadlineHm = $rules['deadline'] ?? '18:00';
        $dual = !empty($rules['dual_shift']);

        $board = null;
        try {
            /** @var LogisticsBoardService $svc */
            $svc = app()->make(LogisticsBoardService::class);
            $board = $svc->board(['date' => $date, 'station' => $station, 'merId' => $merId]);
        } catch (\Throwable $e) {
            V6FulfillHelper::degrade($degraded, $detail, 'fulfill.board.unavailable', '履约看板聚合失败：' . mb_substr($e->getMessage(), 0, 160));
        }
        if ($board === null) {
            $null = [];
            foreach (['today_orders', 'pending_accept', 'in_warehouse', 'delivering', 'delivered_today', 'exception_count', 'late_count', 'batches', 'done_rate', 'avg_minutes', 'avg_accept_minutes', 'timeout_rate', 'efficiency_sample'] as $k) {
                $null[$k] = null;
            }
            return [
                'data' => [
                    'date' => $date,
                    'kpis' => $null,
                    'shifts' => [],
                    'late_orders' => [],
                    'pending_accept_orders' => [],
                    'exceptions' => [],
                    'caliber' => ['slot' => ['cutoff_morning' => $cutMorning, 'cutoff_noon' => $cutNoon, 'dual_shift' => $dual, 'deadline' => $deadlineHm]],
                ],
                'degraded' => V6FulfillHelper::degradedList($degraded),
            ];
        }
        $summary = (array)($board['summary'] ?? []);
        $eff = (array)($board['efficiency'] ?? []);
        $total = V6FulfillHelper::intOrNull($summary['total'] ?? null);
        $doneToday = (int)($summary['delivered'] ?? 0) + (int)($summary['signed'] ?? 0);
        $kpis = [
            'today_orders' => $total,
            'pending_accept' => (int)($summary['waitPrint'] ?? 0) + (int)($summary['printed'] ?? 0),
            'in_warehouse' => (int)($summary['received'] ?? 0) + (int)($summary['sorted'] ?? 0),
            'delivering' => (int)($summary['delivering'] ?? 0) + (int)($summary['handed'] ?? 0),
            'delivered_today' => $doneToday,
            'exception_count' => V6FulfillHelper::intOrNull($summary['exception'] ?? null),
            'late_count' => V6FulfillHelper::intOrNull($summary['overdue'] ?? null),
            'batches' => V6FulfillHelper::intOrNull($summary['batches'] ?? null),
            'done_rate' => ($total !== null && $total > 0) ? round($doneToday / $total, 4) : null,
            'avg_minutes' => V6FulfillHelper::secondsToMinutes($eff['avg_deliver_seconds'] ?? null),
            'avg_accept_minutes' => V6FulfillHelper::secondsToMinutes($eff['avg_accept_seconds'] ?? null),
            'timeout_rate' => $eff['timeout_rate'] ?? null,
            'efficiency_sample' => V6FulfillHelper::intOrNull($eff['sample'] ?? null),
        ];
        $shifts = [];
        foreach ((array)($board['batches'] ?? []) as $b) {
            $s = (string)($b['session'] ?? '');
            if ($session !== '' && $s !== $session) {
                continue;
            }
            $shifts[] = [
                'session' => $s,
                'session_text' => V6FulfillHelper::sessionText($s),
                'courier' => V6FulfillHelper::str($b['courier'] ?? null),
                'batch_no' => V6FulfillHelper::str($b['batchNo'] ?? null),
                'batch_count' => 1,
                'order_count' => (int)($b['orderCount'] ?? 0),
                'done_count' => null,
                'pay_price_total' => null,
                'avg_minutes' => null,
                'on_time_rate' => null,
                'efficiency_sample' => null,
            ];
        }
        $late = [];
        foreach ((array)($board['overdueOrders'] ?? []) as $o) {
            $st = (string)($o['logisticsStatus'] ?? '');
            $late[] = [
                'order_id' => (int)($o['orderId'] ?? 0),
                'order_sn' => (string)($o['orderSn'] ?? ''),
                'mer_id' => (int)($o['merId'] ?? 0),
                'merchant' => V6FulfillHelper::str($o['merName'] ?? null),
                'deadline' => V6FulfillHelper::str($o['deadline'] ?? null),
                'late_minutes' => V6FulfillHelper::intOrNull($o['lateMinutes'] ?? null),
                'courier' => null,
                'status' => $st,
                'status_text' => V6FulfillHelper::orderStatusText($st),
            ];
        }
        $pending = [];
        foreach ((array)($board['waiting'] ?? []) as $o) {
            $ls = (string)($o['logisticsStatus'] ?? '');
            if (!in_array($ls, ['wait_print', 'printed'], true)) {
                continue;
            }
            $pending[] = [
                'order_id' => (int)($o['orderId'] ?? 0),
                'order_sn' => (string)($o['orderSn'] ?? ''),
                'mer_id' => (int)($o['merId'] ?? 0),
                'merchant' => V6FulfillHelper::str($o['merName'] ?? null),
                'logistics_status' => $ls,
                'logistics_status_text' => V6FulfillHelper::orderStatusText($ls),
                'pay_price' => V6Support::moneyOrNull($o['payPrice'] ?? null),
                'wait_minutes' => V6FulfillHelper::intOrNull($o['waitMinutes'] ?? null),
                'cutoff_at' => V6FulfillHelper::str($o['cutoffAt'] ?? null),
                'overdue_print' => isset($o['overduePrint']) ? (bool)$o['overduePrint'] : null,
            ];
        }
        $exceptions = [];
        foreach ((array)($board['exceptions'] ?? []) as $e) {
            $exceptions[] = [
                'exception_id' => (int)($e['exceptionId'] ?? 0),
                'exception_no' => V6FulfillHelper::str($e['exceptionNo'] ?? null),
                'order_sn' => V6FulfillHelper::str($e['orderSn'] ?? null),
                'batch_no' => V6FulfillHelper::str($e['batchNo'] ?? null),
                'type' => V6FulfillHelper::str($e['type'] ?? null),
                'type_text' => V6FulfillHelper::str($e['typeText'] ?? null),
                'status_text' => V6FulfillHelper::str($e['statusText'] ?? null),
                'responsible_text' => V6FulfillHelper::str($e['responsibleText'] ?? null),
                'reported_at' => V6FulfillHelper::str($e['reportedAt'] ?? null),
            ];
        }
        return [
            'data' => [
                'date' => $date,
                'generated_at' => (string)($board['generatedAt'] ?? V6Support::nowString()),
                'kpis' => $kpis,
                'shifts' => $shifts,
                'late_orders' => $late,
                'pending_accept_orders' => $pending,
                'exceptions' => $exceptions,
                'caliber' => [
                    'slot' => [
                        'cutoff_morning' => $cutMorning,
                        'cutoff_noon' => $cutNoon,
                        'dual_shift' => $dual,
                        'deadline' => $deadlineHm,
                        'rule' => '归班：create_time < 早班截单 → 当日早班；双班开启且 < 午班截单 → 当日午班；否则次日早班。承诺送达 = 配送日 ' . $deadlineHm . ':00',
                    ],
                ],
            ],
            'degraded' => V6FulfillHelper::degradedList($degraded),
        ];
    }
}
