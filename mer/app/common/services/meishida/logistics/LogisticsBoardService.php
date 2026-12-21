<?php
// +----------------------------------------------------------------------
// | 每食达 B3：平台履约看板（B7 / flow-b）
// | OWNER: b3-be-flow-b
// | 口径：
// |   - 按配送日（归班：create_time < 08:00 → 当日，否则次日；已归批订单按 batch.delivery_date）+ 站区筛选；
// |   - summary：waitPrint/printed/received/sorted/handed/delivering/delivered/signed/exception/overdue/total/batches；
// |   - exception = 未结案异常单（status∈0,1,2）数量；overdue = 已过 18:00 仍未签收的在途/待签收订单数；
// |   - waiting：待打单订单 + 超时标记（按支付/下单时间等待分钟）；
// |   - batches[]：批次进度 + 回单待补数 + 台账（postalCostTotal/userPaidTotal/gapTotal，只记不扣）；
// |   - exceptions[]：未结案异常（工作台入口）；overdueOrders[]：超时订单。
// |   - efficiency（V5.13 新增）：平均接单时长 / 平均送达时长 / 超时率 / 按班次；单条聚合 SQL 出，
// |     样本 <10 时两个均值返回 null（timeout_rate 仍给，分母=订单数）；时区强制 Asia/Shanghai。
// | 说明：P0 演练数据量小，实时计算（不缓存），避免验收断言读到 30s 旧值；生产可后续加短缓存。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\logistics;

use app\common\repositories\meishida\LogisticsExceptionRepository;
use think\facade\Db;

class LogisticsBoardService
{
    /**
     * @param array $params ['date'=>'YYYY-MM-DD','station'=>'','merId'=>0]
     * @return array
     */
    public function board(array $params = []): array
    {
        $now = time();
        $date = trim((string)($params['date'] ?? ''));
        if ($date === '') $date = date('Y-m-d', $now);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || strtotime($date) === false) {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, 'date 格式应为 YYYY-MM-DD', ['field' => 'date']);
        }
        $station = trim((string)($params['station'] ?? ($params['stationCode'] ?? ($params['station_code'] ?? ''))));
        $merId = (int)($params['merId'] ?? ($params['mer_id'] ?? 0));
        $config = app()->make(LogisticsConfigService::class);
        $deadlineTime = LogisticsSupport::deadlineTime();

        // ---- 批次范围 ----
        $bq = Db::name('msd_logistics_batch')->where('delivery_date', $date);
        if ($station !== '') $bq->where('station_code', $station);
        $batches = $bq->order('batch_no asc')->select()->toArray();
        $batchNos = array_map(function ($b) {
            return (string)$b['batch_no'];
        }, $batches);
        $batchByNo = [];
        foreach ($batches as $b) $batchByNo[(string)$b['batch_no']] = $b;

        // ---- 订单范围 ----
        $orders = [];
        if ($batchNos) {
            $q = Db::name('store_order')->whereIn('logistics_batch_no', $batchNos)
                ->where('city_delivery_type', 3)->where('is_del', 0);
            if ($merId > 0) $q->where('mer_id', $merId);
            foreach ($q->select()->toArray() as $o) $orders[(string)$o['order_sn']] = $o;
        }
        // 未归批的前端态订单（按归班日期）
        $q2 = Db::name('store_order')->where('city_delivery_type', 3)->where('paid', 1)->where('is_del', 0)
            ->where('logistics_status', '<>', '')->where('logistics_batch_no', '')
            ->whereIn('logistics_status', ['wait_print', 'printed', 'received', 'sorted']);
        if ($merId > 0) $q2->where('mer_id', $merId);
        foreach ($q2->select()->toArray() as $o) {
            if ($this->slotDate($o) !== $date) continue;
            $orders[(string)$o['order_sn']] = $o;
        }
        // 已归批但不属于当日的订单不纳入（归批按 batch.delivery_date 已限定）
        $scopeSns = array_keys($orders);

        // ---- 各态计数 ----
        $summary = [
            'waitPrint' => 0,
            'printed' => 0,
            'received' => 0,
            'sorted' => 0,
            'handed' => 0,
            'delivering' => 0,
            'delivered' => 0,
            'signed' => 0,
            'exception' => 0,
            'overdue' => 0,
            'total' => count($orders),
            'batches' => count($batches),
            'postalCostTotal' => 0.0,
            'userPaidTotal' => 0.0,
            'gapTotal' => 0.0,
        ];
        $waiting = [];
        $overdueOrders = [];
        $cutoffMorning = $date . ' ' . $config->cutoff('morning') . ':00';
        foreach ($orders as $o) {
            $ls = (string)($o['logistics_status'] ?? '');
            switch ($ls) {
                case 'wait_print':
                    $summary['waitPrint']++;
                    $refStr = (string)(($o['pay_time'] ?? '') ?: ($o['create_time'] ?? ''));
                    $ref = $refStr !== '' ? strtotime($refStr) : $now;
                    $waitMinutes = max(0, (int)floor(($now - $ref) / 60));
                    $waiting[] = [
                        'orderSn' => (string)$o['order_sn'],
                        'orderId' => (int)$o['order_id'],
                        'merId' => (int)$o['mer_id'],
                        'merName' => LogisticsSupport::merchantName((int)$o['mer_id']),
                        'logisticsStatus' => $ls,
                        'logisticsNode' => (string)($o['logistics_node'] ?? ''),
                        'payPrice' => (float)($o['pay_price'] ?? 0),
                        'payPostage' => (float)($o['pay_postage'] ?? 0),
                        'deliverySettlementFee' => (float)($o['delivery_settlement_fee'] ?? 0),
                        'cutoffAt' => $cutoffMorning,
                        'waitMinutes' => $waitMinutes,
                        'overduePrint' => $waitMinutes >= 30,
                    ];
                    break;
                case 'printed':
                    $summary['printed']++;
                    break;
                case 'received':
                    $summary['received']++;
                    break;
                case 'sorted':
                    $summary['sorted']++;
                    break;
                case 'handed':
                    $summary['handed']++;
                    break;
                case 'delivering':
                    $summary['delivering']++;
                    break;
                case 'delivered':
                    $summary['delivered']++;
                    break;
                case 'signed':
                case 'completed':
                    $summary['signed']++;
                    break;
            }
            // 超时：在途/待签收且过承诺 18:00
            if (in_array($ls, ['handed', 'delivering', 'delivered'], true)) {
                $b = $batchByNo[(string)($o['logistics_batch_no'] ?? '')] ?? null;
                $deadline = $b ? LogisticsSupport::deadlineForBatch($b) : ($date . ' ' . $deadlineTime . ':00');
                if (strtotime($deadline) < $now) {
                    $overdueOrders[] = [
                        'orderSn' => (string)$o['order_sn'],
                        'orderId' => (int)$o['order_id'],
                        'merId' => (int)$o['mer_id'],
                        'merName' => LogisticsSupport::merchantName((int)$o['mer_id']),
                        'logisticsStatus' => $ls,
                        'deadline' => $deadline,
                        'lateMinutes' => max(1, (int)ceil(($now - strtotime($deadline)) / 60)),
                    ];
                }
            }
        }
        usort($waiting, function ($a, $b) {
            return $b['waitMinutes'] <=> $a['waitMinutes'];
        });
        usort($overdueOrders, function ($a, $b) {
            return $b['lateMinutes'] <=> $a['lateMinutes'];
        });
        $summary['overdue'] = count($overdueOrders);

        // ---- 履约效率（V5.13：平均接单 / 平均送达 / 超时率 / 按班次）----
        // 口径与 summary 完全同一批订单（$orders 就是本次看板范围），只多查一条聚合 SQL。
        // 失败不拖垮整张看板：降级为「零样本」结构（前端显示「—（样本不足 N 单）」）。
        /** @var LogisticsEfficiencyService $effService */
        $effService = app()->make(LogisticsEfficiencyService::class);
        try {
            $efficiency = $effService->efficiency([
                'date' => $date,
                'deadline_time' => $deadlineTime,
                'order_ids' => array_map(function ($o) {
                    return (int)($o['order_id'] ?? 0);
                }, array_values($orders)),
            ]);
        } catch (\Throwable $e) {
            $efficiency = $effService->blank($date, $deadlineTime);
        }

        // ---- 批次进度 + 回单待补 + 台账 ----
        $batchOut = [];
        $receiptPendingMap = [];
        foreach ($batches as $b) {
            $batchNo = (string)$b['batch_no'];
            $receiptPending = 0;
            try {
                $tags = Db::name('msd_logistics_tag')->where('batch_no', $batchNo)->where('tag_seq', 0)
                    ->where('status', '<>', 'void')->field('order_sn,waybill_no,receipt_images')->select()->toArray();
                foreach ($tags as $t) {
                    $imgs = json_decode((string)($t['receipt_images'] ?? ''), true);
                    if (!is_array($imgs)) $imgs = [];
                    if (trim((string)($t['waybill_no'] ?? '')) === '' || !$imgs) $receiptPending++;
                }
            } catch (\Throwable $e) {
            }
            $receiptPendingMap[$batchNo] = $receiptPending;
            $postal = (float)($b['postal_cost_total'] ?? 0);
            $paid = (float)($b['user_paid_total'] ?? 0);
            $gap = (float)($b['gap_total'] ?? 0);
            $summary['postalCostTotal'] += $postal;
            $summary['userPaidTotal'] += $paid;
            $summary['gapTotal'] += $gap;
            $batchOut[] = [
                'batchNo' => $batchNo,
                'status' => (string)$b['status'],
                'deliveryDate' => (string)$b['delivery_date'],
                'session' => (string)$b['session'],
                'stationCode' => (string)$b['station_code'],
                'stationName' => (string)$b['station_name'],
                'routeLine' => (string)$b['route_line'],
                'tempZone' => (string)$b['temp_zone'],
                'orderCount' => (int)$b['order_count'],
                'pieceCount' => (int)$b['piece_count'],
                'totalWeightKg' => round((float)$b['total_weight_kg'], 2),
                'handoverAt' => $b['handover_at'] ?? null,
                'handoverTempC' => $b['handover_temp_c'] !== null ? (float)$b['handover_temp_c'] : null,
                'handoverTempOk' => $b['handover_temp_ok'] !== null ? (int)$b['handover_temp_ok'] : null,
                'departAt' => $b['depart_at'] ?? null,
                'exportedAt' => $b['exported_at'] ?? null,
                'exportCount' => (int)($b['export_count'] ?? 0),
                'postalCostTotal' => round($postal, 2),
                'userPaidTotal' => round($paid, 2),
                'gapTotal' => round($gap, 2),
                'receiptPendingCount' => $receiptPending,
            ];
        }
        $summary['postalCostTotal'] = round($summary['postalCostTotal'], 2);
        $summary['userPaidTotal'] = round($summary['userPaidTotal'], 2);
        $summary['gapTotal'] = round($summary['gapTotal'], 2);
        $summary['gapDeductEnabled'] = false;
        $summary['deducted'] = false;

        // ---- 未结案异常 ----
        $exRepo = app()->make(LogisticsExceptionRepository::class);
        $eq = Db::name('msd_logistics_exception')->whereIn('status', [0, 1, 2]);
        $eq->where(function ($q) use ($scopeSns, $batchNos) {
            $has = false;
            if ($scopeSns) {
                $q->whereIn('order_sn', $scopeSns);
                $has = true;
            }
            if ($batchNos) {
                if ($has) $q->whereOr(function ($qq) use ($batchNos) {
                    $qq->where('order_sn', '')->whereIn('batch_no', $batchNos);
                });
                else $q->where('order_sn', '')->whereIn('batch_no', $batchNos);
            }
            if (!$has && !$batchNos) $q->whereRaw('1 = 0');
        });
        $excRows = $eq->order('reported_at desc, exception_id desc')->limit(200)->select()->toArray();
        $summary['exception'] = count($excRows);
        $exceptions = [];
        foreach (array_slice($exRepo->enrich($excRows), 0, 20) as $e) {
            $exceptions[] = [
                'exceptionId' => $e['exceptionId'],
                'exceptionNo' => $e['exceptionNo'],
                'orderSn' => $e['orderSn'],
                'batchNo' => $e['batchNo'],
                'type' => $e['type'],
                'typeText' => $e['typeText'],
                'severity' => $e['severity'],
                'status' => $e['status'],
                'statusText' => $e['statusText'],
                'responsible' => $e['responsible'],
                'responsibleText' => $e['responsibleText'],
                'settleFrozen' => $e['settleFrozen'],
                'reportedAt' => $e['reportedAt'],
                'description' => $e['description'],
                'merName' => $e['merName'],
            ];
        }

        return [
            'date' => $date,
            'station' => $station,
            'merId' => $merId,
            'generatedAt' => LogisticsSupport::now(),
            'summary' => $summary,
            'efficiency' => $efficiency,
            'waiting' => array_slice($waiting, 0, 50),
            'batches' => $batchOut,
            'exceptions' => $exceptions,
            'overdueOrders' => array_slice($overdueOrders, 0, 50),
            'cacheSeconds' => 0,
        ];
    }

    /** 归班日期：create_time < 当日 08:00 → 当日；否则次日 */
    protected function slotDate(array $order): string
    {
        $ts = strtotime((string)($order['create_time'] ?? '')) ?: time();
        $cutoffTs = strtotime(date('Y-m-d', $ts) . ' ' . (app()->make(LogisticsConfigService::class)->cutoff('morning')) . ':00');
        if ($ts < $cutoffTs) return date('Y-m-d', $ts);
        return date('Y-m-d', strtotime(date('Y-m-d', $ts) . ' +1 day'));
    }
}
