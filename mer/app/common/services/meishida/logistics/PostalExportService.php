<?php
// +----------------------------------------------------------------------
// | 每食达 B3：邮政模板导出服务（B5）
// | OWNER: b3-be-flow-b
// | 职责：按 _tmp/b2-logistics/04-postal-export-template.md（A–R 18 列 + 合计行 + 双方签字区，
// |       另 Sheet2 件码明细 / Sheet3 说明）生成 xlsx；校验批次已集货/全部 sorted/件数与重量一致；
// |       写 batch.exported_at/export_count；同批次重复导出文件名带 _v2/_v3；
// |       文件落 public/uploads/meishida/export/，返回可 GET 的 fileUrl（有效期 logistics.export_expire_hours）。
// | 口径：
// |   - 件数 = tag_seq=0 的 qty（整件/箱）；重量 = round(qty*weight_per_unit,2)（标准件净重，不称重）；
// |   - 付款/缺口：postal_cost_total=Σ delivery_settlement_fee（0 时按 7+max(0,件数-3)*1 兜底）；
// |     user_paid_total=Σ pay_postage；gap_total=max(0, cost-paid)；只记台账不扣款；
// |   - 已取消/已退款订单剔除并在 Sheet3/notes 列出。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\logistics;

use app\common\repositories\meishida\CityDeliveryRuleRepository;
use app\common\repositories\meishida\LogisticsBatchRepository;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use think\facade\Db;
use think\facade\Log;

class PostalExportService
{
    /** 允许导出的批次状态 */
    const ALLOWED_STATUS = ['assembled', 'handed', 'delivering', 'delivered', 'signed', 'done'];

    /** Sheet1 明细列定义（顺序即最终列序 A–R，按 04 模板） */
    const COLUMNS = [
        ['key' => 'no', 'title' => '序号', 'width' => 6],
        ['key' => 'batch_no', 'title' => '批次号', 'width' => 20],
        ['key' => 'receiver_name', 'title' => '收件人', 'width' => 16],
        ['key' => 'receiver_phone', 'title' => '联系电话', 'width' => 15],
        ['key' => 'receiver_address', 'title' => '收件地址', 'width' => 46],
        ['key' => 'order_sn', 'title' => '订单号', 'width' => 26],
        ['key' => 'piece_count', 'title' => '件数', 'width' => 8],
        ['key' => 'temp_zone', 'title' => '温区', 'width' => 10],
        ['key' => 'weight_kg', 'title' => '重量（kg，标准件）', 'width' => 14],
        ['key' => 'remark', 'title' => '备注', 'width' => 26],
        ['key' => 'logistics_no', 'title' => '物流单号', 'width' => 18],
        ['key' => 'mer_name', 'title' => '品牌名称', 'width' => 28],
        ['key' => 'product_name', 'title' => '品名', 'width' => 28],
        ['key' => 'spec', 'title' => '规格', 'width' => 28],
        ['key' => 'handover_temp', 'title' => '交接温度（℃）', 'width' => 13],
        ['key' => 'deadline', 'title' => '承诺送达', 'width' => 18],
        ['key' => 'waybill_no', 'title' => '邮政运单号', 'width' => 20],
        ['key' => 'sign_info', 'title' => '签收人/签收时间', 'width' => 22],
    ];

    /** 列定义（供前端/测试核对） */
    public function columns(): array
    {
        return self::COLUMNS;
    }

    /**
     * 组装导出行（纯计算，不落库、不生成文件）
     * @param array $params ['date'=>'YYYY-MM-DD','session'=>'morning','batchNo'=>'','format'=>'xlsx|template','withTemp'=>1,'_station'=>'']
     * @return array{rows:array,summary:array,batchNos:array,batches:array,excluded:array,warnings:array,notes:array,empty:bool}
     */
    public function build(array $params): array
    {
        $now = LogisticsSupport::now();
        $date = trim((string)($params['date'] ?? ''));
        if ($date === '') $date = date('Y-m-d');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || strtotime($date) === false) {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, 'date 格式应为 YYYY-MM-DD', ['field' => 'date']);
        }
        $session = trim((string)($params['session'] ?? 'morning'));
        if ($session === '') $session = 'morning';
        if (!in_array($session, ['morning', 'noon'], true)) {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, 'session 仅支持 morning / noon', ['field' => 'session']);
        }
        $batchNoParam = trim((string)($params['batchNo'] ?? ($params['batch_no'] ?? '')));
        $withTemp = !array_key_exists('withTemp', $params) || (int)$params['withTemp'] !== 0;
        $stationScope = trim((string)($params['_station'] ?? ''));

        // ---- 批次范围 ----
        $batches = [];
        if ($batchNoParam !== '') {
            $b = Db::name('msd_logistics_batch')->where('batch_no', $batchNoParam)->find();
            if (!$b) {
                throw new LogisticsException(LogisticsErrorCode::BATCH_NOT_FOUND, '批次不存在：' . $batchNoParam, ['batchNo' => $batchNoParam]);
            }
            if ($stationScope !== '' && trim((string)$b['station_code']) !== '' && $stationScope !== trim((string)$b['station_code'])) {
                throw new LogisticsException(LogisticsErrorCode::ROLE_DENIED, '无权导出其他站区批次', ['batchNo' => $batchNoParam]);
            }
            $batches = [$b];
        } else {
            $q = Db::name('msd_logistics_batch')->where('delivery_date', $date)->where('session', $session);
            if ($stationScope !== '') $q->where('station_code', $stationScope);
            $batches = $q->order('batch_no asc')->select()->toArray();
        }
        if (!$batches) {
            return [
                'rows' => [],
                'summary' => $this->zeroSummary(),
                'batchNos' => [],
                'batches' => [],
                'excluded' => [],
                'warnings' => [],
                'notes' => ['该日期档暂无批次'],
                'empty' => true,
                'date' => $date,
                'session' => $session,
                'generatedAt' => $now,
            ];
        }
        // 批次状态校验
        $notReady = [];
        foreach ($batches as $b) {
            if (!in_array((string)$b['status'], self::ALLOWED_STATUS, true)) {
                $notReady[] = ['batchNo' => (string)$b['batch_no'], 'status' => (string)$b['status']];
            }
        }
        if ($notReady) {
            throw new LogisticsException(
                LogisticsErrorCode::EXPORT_BATCH_NOT_READY,
                '批次未集货完成，不可导出（' . implode('、', array_map(function ($x) {
                    return $x['batchNo'] . ':' . $x['status'];
                }, $notReady)) . '）',
                ['batches' => $notReady]
            );
        }

        // ---- 预取公共数据 ----
        $batchNos = array_map(function ($b) {
            return (string)$b['batch_no'];
        }, $batches);
        $batchByNo = [];
        foreach ($batches as $b) $batchByNo[(string)$b['batch_no']] = $b;

        $tagRows = Db::name('msd_logistics_tag')->whereIn('batch_no', $batchNos)
            ->where('tag_seq', 0)->where('status', '<>', 'void')->order('tag_id asc')->select()->toArray();
        $allOrderSns = array_values(array_unique(array_filter(array_map('strval', array_column($tagRows, 'order_sn')))));
        $orders = [];
        if ($allOrderSns) {
            $orows = Db::name('store_order')->whereIn('order_sn', $allOrderSns)
                ->field('order_id,order_sn,uid,mer_id,real_name,user_phone,user_address,remark,status,paid,is_del,total_num,pay_price,pay_postage,delivery_settlement_fee,logistics_status,logistics_batch_no,logistics_no')->select()->toArray();
            foreach ($orows as $o) $orders[(string)$o['order_sn']] = $o;
        }
        $merIds = array_values(array_unique(array_filter(array_map('intval', array_column($orders, 'mer_id')))));
        $merNames = [];
        if ($merIds) {
            $mrows = Db::name('merchant')->whereIn('mer_id', $merIds)->column('mer_name', 'mer_id');
            foreach ($mrows as $k => $v) $merNames[(int)$k] = (string)$v;
        }
        $sortedSns = [];
        if ($allOrderSns) {
            $srows = Db::name('msd_logistics_node')->whereIn('order_sn', $allOrderSns)
                ->where('node', 'sorted')->where('op', 'advance')->column('order_sn');
            $sortedSns = array_map('strval', $srows);
        }
        $signedNodes = [];
        if ($allOrderSns) {
            $snodes = Db::name('msd_logistics_node')->whereIn('order_sn', $allOrderSns)
                ->where('node', 'signed')->where('op', 'advance')->order('node_id asc')->select()->toArray();
            foreach ($snodes as $n) {
                if (!isset($signedNodes[(string)$n['order_sn']])) $signedNodes[(string)$n['order_sn']] = $n;
            }
        }
        // 产品快照（品名/规格）
        $products = [];
        if ($allOrderSns) {
            $prows = Db::name('store_order_product')->whereIn('order_id', array_map(function ($o) {
                return (int)$o['order_id'];
            }, $orders))->select()->toArray();
            foreach ($prows as $p) $products[(int)$p['order_id']][] = $p;
        }
        // 未结案异常摘要（订单级 + 批次级）
        $excRows = Db::name('msd_logistics_exception')->whereIn('status', [0, 1, 2])
            ->where(function ($q) use ($allOrderSns, $batchNos) {
                if ($allOrderSns) $q->whereIn('order_sn', $allOrderSns);
                $q->whereOr(function ($qq) use ($batchNos) {
                    $qq->where('order_sn', '')->whereIn('batch_no', $batchNos);
                });
            })->select()->toArray();
        $excByOrder = [];
        $excByBatch = [];
        foreach ($excRows as $e) {
            $text = (string)($e['type_text'] !== '' ? $e['type_text'] : LogisticsSupport::exceptionTypeText((string)$e['type']));
            if ((string)$e['order_sn'] !== '') {
                $excByOrder[(string)$e['order_sn']][] = $text;
            } else {
                $excByBatch[(string)$e['batch_no']][] = $text;
            }
        }
        // 邮政成本规则（兜底）
        [$baseCost, $baseCount, $stepCost] = $this->postalRule();

        // ---- 逐批组装行 + 校验 ----
        $rows = [];
        $allExcluded = [];
        $warnings = [];
        $notes = [];
        $batchResults = [];
        $sumPiece = 0;
        $sumWeight = 0.0;
        $sumPostal = 0.0;
        $sumPaid = 0.0;
        $sumGap = 0.0;
        $merchantIds = [];
        $tempList = [];
        $phoneWarn = 0;
        $addrWarn = 0;
        $exceptionCount = 0;
        $seq = 0;

        foreach ($batches as $b) {
            $batchNo = (string)$b['batch_no'];
            $bTags = array_values(array_filter($tagRows, function ($t) use ($batchNo) {
                return (string)$t['batch_no'] === $batchNo;
            }));
            if (!$bTags) {
                throw new LogisticsException(LogisticsErrorCode::EXPORT_DATA_MISMATCH, '批次 ' . $batchNo . ' 无单据码记录，不可导出', ['batchNo' => $batchNo]);
            }
            $bOrderSns = array_values(array_unique(array_map(function ($t) {
                return (string)$t['order_sn'];
            }, $bTags)));
            // 未分拣校验
            $unsorted = [];
            foreach ($bOrderSns as $sn) {
                if (!in_array($sn, $sortedSns, true)) $unsorted[] = $sn;
            }
            if ($unsorted) {
                throw new LogisticsException(
                    LogisticsErrorCode::EXPORT_BATCH_NOT_READY,
                    '批次 ' . $batchNo . ' 存在未分拣订单，不可导出',
                    ['batchNo' => $batchNo, 'unsortedOrders' => $unsorted]
                );
            }
            $bPiece = 0;
            $bWeight = 0.0;
            $excludedPiece = 0;
            $excludedWeight = 0.0;
            $bExcluded = [];
            $zone = (string)($b['temp_zone'] ?? 'frozen');
            $zoneText = LogisticsSupport::tempZoneText($zone);
            $deadline = date('Y-m-d H:i', strtotime(LogisticsSupport::deadlineForBatch($b)));
            $handoverTemp = ($withTemp && $b['handover_temp_c'] !== null) ? round((float)$b['handover_temp_c'], 2) : '';
            if ($withTemp && $b['handover_temp_c'] !== null) $tempList[] = round((float)$b['handover_temp_c'], 2);

            foreach ($bTags as $t) {
                $sn = (string)$t['order_sn'];
                $order = $orders[$sn] ?? null;
                $qty = max(0, (int)$t['qty']);
                $weight = round($qty * (float)$t['weight_per_unit'], 2);
                if (!$order) {
                    throw new LogisticsException(LogisticsErrorCode::EXPORT_DATA_MISMATCH, '订单数据缺失：' . $sn, ['batchNo' => $batchNo, 'orderSn' => $sn]);
                }
                // 剔除：已取消/已退款/未支付
                if ((int)($order['is_del'] ?? 0) === 1 || (int)$order['status'] === -1 || (int)($order['paid'] ?? 0) !== 1) {
                    $bExcluded[] = ['orderSn' => $sn, 'reason' => (int)$order['status'] === -1 ? '已退款' : ((int)$order['paid'] !== 1 ? '未支付' : '已取消/删除')];
                    $allExcluded[] = ['orderSn' => $sn, 'batchNo' => $batchNo, 'reason' => (int)$order['status'] === -1 ? '已退款' : ((int)$order['paid'] !== 1 ? '未支付' : '已取消/删除')];
                    $excludedPiece += $qty;
                    $excludedWeight += $weight;
                    continue;
                }
                $seq++;
                $bPiece += $qty;
                $bWeight += $weight;
                $merId = (int)$order['mer_id'];
                $merchantIds[$merId] = true;
                $phone = trim((string)$order['user_phone']);
                $addr = trim((string)$order['user_address']);
                // 品名/规格
                $pnames = [];
                $pspecs = [];
                foreach (($products[(int)$order['order_id']] ?? []) as $p) {
                    $ci = json_decode((string)$p['cart_info'], true);
                    if (!is_array($ci)) continue;
                    $prod = is_array($ci['product'] ?? null) ? $ci['product'] : [];
                    $attr = is_array($ci['productAttr'] ?? null) ? $ci['productAttr'] : [];
                    $nm = trim((string)($prod['store_name'] ?? ''));
                    if ($nm !== '') $pnames[] = $nm;
                    $sku = trim((string)($attr['sku'] ?? ''));
                    $spec = $sku !== '' ? $sku : $nm;
                    if ($spec !== '') $pspecs[] = $spec;
                }
                $pnames = array_values(array_unique($pnames));
                $pspecs = array_values(array_unique($pspecs));
                if (count($pnames) > 3) {
                    $productName = implode('、', array_slice($pnames, 0, 3)) . '等' . count($pnames) . '项';
                } else {
                    $productName = implode('、', $pnames);
                }
                $specText = implode('；', $pspecs);
                if ($specText === '') $specText = $productName;

                // 备注：原备注 + 异常摘要 + 电话/地址待核
                $rparts = [];
                $baseRemark = trim((string)($order['remark'] ?? ''));
                if ($baseRemark !== '') $rparts[] = $baseRemark;
                $excTexts = array_values(array_unique(array_merge($excByOrder[$sn] ?? [], $excByBatch[$batchNo] ?? [])));
                if ($excTexts) {
                    $rparts[] = '【异常：' . implode('、', $excTexts) . '】';
                    $exceptionCount++;
                }
                $phoneOk = (bool)preg_match('/^1[3-9]\d{9}$/', $phone) || (bool)preg_match('/^0\d{2,3}-?\d{7,8}$/', $phone);
                if (!$phoneOk) {
                    $rparts[] = '电话待核';
                    $phoneWarn++;
                }
                $addrOk = (bool)preg_match('/[区县]/u', $addr) && (bool)preg_match('/(路|街|大道|巷|号)/u', $addr);
                if (!$addrOk) {
                    $rparts[] = '地址待核';
                    $addrWarn++;
                }
                $remark = implode('；', $rparts);
                // 签收信息（回填列）
                $signInfo = '';
                if (isset($signedNodes[$sn])) {
                    $signInfo = trim((string)$order['real_name']) . ' ' . date('m-d H:i', strtotime((string)$signedNodes[$sn]['scanned_at']));
                }
                $rows[] = [
                    'no' => $seq,
                    'batch_no' => $batchNo,
                    'receiver_name' => (string)$order['real_name'],
                    'receiver_phone' => $phone,
                    'receiver_address' => $addr,
                    'order_sn' => $sn,
                    'piece_count' => $qty,
                    'temp_zone' => $zoneText,
                    'weight_kg' => $weight,
                    'remark' => $remark,
                    'logistics_no' => (string)($t['logistics_no'] !== '' ? $t['logistics_no'] : ($order['logistics_no'] ?? '')),
                    'mer_name' => $merNames[$merId] ?? '',
                    'product_name' => $productName,
                    'spec' => $specText,
                    'handover_temp' => $handoverTemp,
                    'deadline' => $deadline,
                    'waybill_no' => (string)($t['waybill_no'] ?? ''),
                    'sign_info' => $signInfo,
                    '_order_id' => (int)$order['order_id'],
                    '_mer_id' => $merId,
                    '_batch_no' => $batchNo,
                    '_order_sn' => $sn,
                    '_tag_no' => (string)$t['tag_no'],
                    '_weight_per_unit' => (float)$t['weight_per_unit'],
                ];
            }

            // 件数/重量一致性校验（剔除项从期望值中扣除）
            $expPiece = (int)$b['piece_count'] - $excludedPiece;
            $expWeight = round((float)$b['total_weight_kg'] - $excludedWeight, 2);
            if ($bPiece !== $expPiece || abs($bWeight - $expWeight) > 0.011) {
                throw new LogisticsException(
                    LogisticsErrorCode::EXPORT_DATA_MISMATCH,
                    '批次 ' . $batchNo . ' 导出行与批次汇总不一致（件数 ' . $bPiece . '/' . $expPiece . '，重量 ' . round($bWeight, 2) . '/' . $expWeight . '）',
                    [
                        'batchNo' => $batchNo,
                        'expected' => ['pieceCount' => $expPiece, 'totalWeightKg' => $expWeight],
                        'actual' => ['pieceCount' => $bPiece, 'totalWeightKg' => round($bWeight, 2)],
                        'excluded' => $bExcluded,
                    ]
                );
            }

            // 缺口台账（同口径：Σ delivery_settlement_fee，0 时兜底；Σ pay_postage；gap=max(0,cost-paid)）
            $bCost = 0.0;
            $bPaid = 0.0;
            foreach ($bTags as $t) {
                $sn = (string)$t['order_sn'];
                $order = $orders[$sn] ?? null;
                if (!$order) continue;
                if ((int)($order['is_del'] ?? 0) === 1 || (int)$order['status'] === -1 || (int)($order['paid'] ?? 0) !== 1) continue;
                $pieces = max(1, (int)$t['qty']);
                $fee = (float)($order['delivery_settlement_fee'] ?? 0);
                if ($fee <= 0) $fee = $baseCost + max(0, $pieces - $baseCount) * $stepCost;
                $bCost += $fee;
                $bPaid += (float)($order['pay_postage'] ?? 0);
            }
            $bCost = round($bCost, 2);
            $bPaid = round($bPaid, 2);
            $bGap = max(0.0, round($bCost - $bPaid, 2));
            $sumPostal += $bCost;
            $sumPaid += $bPaid;
            $sumGap += $bGap;
            $sumPiece += $bPiece;
            $sumWeight += $bWeight;
            $slipNo = '';
            if (preg_match('/交接单号：([^；]+)/u', (string)($b['remark'] ?? ''), $m)) $slipNo = trim($m[1]);
            $batchResults[] = [
                'batchNo' => $batchNo,
                'status' => (string)$b['status'],
                'orderCount' => count($bTags) - count($bExcluded),
                'pieceCount' => $bPiece,
                'totalWeightKg' => round($bWeight, 2),
                'postalCostTotal' => $bCost,
                'userPaidTotal' => $bPaid,
                'gapTotal' => $bGap,
                'exportCount' => (int)($b['export_count'] ?? 0),
                'handoverTempC' => $b['handover_temp_c'] !== null ? (float)$b['handover_temp_c'] : null,
                'handoverAt' => $b['handover_at'] ?? null,
                'departAt' => $b['depart_at'] ?? null,
                'courier' => (string)($b['courier'] ?? ''),
                'vehicle' => (string)($b['vehicle'] ?? ''),
                'stationName' => (string)($b['station_name'] ?? ''),
                'routeLine' => (string)($b['route_line'] ?? ''),
                'tempZone' => $zone,
                'tempZoneText' => $zoneText,
                'handoverSlipNo' => $slipNo,
            ];
        }

        $tempRange = '';
        if ($tempList) {
            $min = min($tempList);
            $max = max($tempList);
            $tempRange = $min === $max ? number_format($min, 1, '.', '') . '℃' : number_format($min, 1, '.', '') . '~' . number_format($max, 1, '.', '') . '℃';
        }
        if ($phoneWarn > 0) $warnings[] = $phoneWarn . ' 行电话格式待核（已在备注标注「电话待核」）';
        if ($addrWarn > 0) $warnings[] = $addrWarn . ' 行地址完整性待核（已在备注标注「地址待核」）';
        if ($allExcluded) {
            $notes[] = '已剔除 ' . count($allExcluded) . ' 单（已取消/已退款/未支付）：' . implode('、', array_map(function ($x) {
                return $x['orderSn'] . '(' . $x['reason'] . ')';
            }, $allExcluded));
        }
        $merCount = count($merchantIds);
        $summary = [
            'batchCount' => count($batches),
            'orderCount' => count($rows),
            'pieceCount' => $sumPiece,
            'totalWeightKg' => round($sumWeight, 2),
            'postalCostTotal' => round($sumPostal, 2),
            'userPaidTotal' => round($sumPaid, 2),
            'gapTotal' => round($sumGap, 2),
            'merchantCount' => $merCount,
            'tempRange' => $tempRange,
            'exceptionCount' => $exceptionCount,
            'postalCostBasis' => 'delivery_settlement_fee（为 0 时按 ' . $baseCost . ' 元/' . $baseCount . ' 件起 + ' . $stepCost . ' 元/件 兜底）',
            'gapDeductEnabled' => false,
            'deducted' => false,
        ];

        return [
            'rows' => $rows,
            'summary' => $summary,
            'batchNos' => $batchNos,
            'batches' => $batchResults,
            'excluded' => $allExcluded,
            'warnings' => $warnings,
            'notes' => $notes,
            'empty' => false,
            'date' => $date,
            'session' => $session,
            'generatedAt' => $now,
        ];
    }

    /**
     * 执行导出（生成文件、写 export 记录、返回下载信息）
     * @param array $params ['date','session','batchNo?','format?','withTemp?','_station?']
     * @param array $operator ['operator_uid'=>int,'operator_role'=>'warehouse|platform','admin_id'=>int,'account'=>string,'operator_no'=>string,'name'=>string,'station_code'=>string]
     * @return array{taskId:int,status:string,fileName:?string,fileUrl:?string,expireAt:?string,rows:int,columns:array,summary:array,generatedAt:string,notes:array,batches:array,warnings:array}
     */
    public function export(array $params, array $operator = []): array
    {
        $built = $this->build($params);
        if (!empty($built['empty'])) {
            return [
                'taskId' => null,
                'status' => 'empty',
                'fileName' => null,
                'fileUrl' => null,
                'expireAt' => null,
                'rows' => 0,
                'columns' => self::COLUMNS,
                'summary' => $built['summary'],
                'generatedAt' => $built['generatedAt'],
                'notes' => $built['notes'],
                'batches' => [],
                'warnings' => [],
            ];
        }

        $batches = $built['batches'];
        $rows = $built['rows'];
        $summary = $built['summary'];
        $date = (string)$built['date'];
        $session = (string)$built['session'];
        $batchNos = $built['batchNos'];
        $now = LogisticsSupport::now();
        $expireHours = 1;
        try {
            $expireHours = app()->make(LogisticsConfigService::class)->exportExpireHours();
        } catch (\Throwable $e) {
        }

        // 版本号：同批次已导出次数 +1（多批次取最大）
        $maxExport = 0;
        foreach ($batches as $b) $maxExport = max($maxExport, (int)$b['exportCount']);
        $version = $maxExport + 1;
        $ymd = date('Ymd', strtotime($date));
        $sessionText = $session === 'noon' ? '13档' : '08档';
        $tag = count($batchNos) === 1 ? $batchNos[0] : 'ALL';
        $rand = substr(bin2hex(random_bytes(4)), 0, 6);
        // 命名：邮政交接_<yyyyMMdd>_<08档|13档>_<batchNo|ALL>_<rand>[_vN].xlsx（版本号紧邻 .xlsx，兼容 `/_v2\.xlsx$/` 校验）
        $fileName = '邮政交接_' . $ymd . '_' . $sessionText . '_' . $tag . '_' . $rand . ($version > 1 ? '_v' . $version : '') . '.xlsx';

        $dir = $this->exportDir();
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new LogisticsException(LogisticsErrorCode::SERVICE_UNAVAILABLE, '导出目录创建失败');
        }
        $filePath = $dir . $fileName;

        $meta = [
            'date' => $date,
            'dateText' => $ymd,
            'session' => $session,
            'sessionText' => $sessionText,
            'batchNos' => $batchNos,
            'version' => $version,
            'generatedAt' => $now,
            'operator' => $operator,
            'summary' => $summary,
            'batches' => $batches,
            'excluded' => $built['excluded'],
            'warnings' => $built['warnings'],
            'notes' => $built['notes'],
        ];
        try {
            $this->writeXlsx($filePath, $rows, $meta);
        } catch (LogisticsException $e) {
            throw $e;
        } catch (\Throwable $e) {
            try {
                Log::error('B3 export xlsx failed: ' . $e->getMessage());
            } catch (\Throwable $ignore) {
            }
            throw new LogisticsException(LogisticsErrorCode::SERVICE_UNAVAILABLE, '导出文件生成失败：' . $e->getMessage());
        }
        if (!is_file($filePath) || filesize($filePath) <= 0) {
            throw new LogisticsException(LogisticsErrorCode::SERVICE_UNAVAILABLE, '导出文件生成失败（空文件）');
        }

        // 回写导出记录（同批重复导出累计 export_count；exported_at 最近一次）
        foreach ($batchNos as $bn) {
            $cur = 0;
            foreach ($batches as $b) {
                if ($b['batchNo'] === $bn) $cur = (int)$b['exportCount'];
            }
            Db::name('msd_logistics_batch')->where('batch_no', $bn)->update([
                'exported_at' => $now,
                'export_count' => $cur + 1,
                'update_time' => $now,
            ]);
        }

        $baseUrl = $this->baseUrl();
        $fileUrl = $baseUrl . '/uploads/meishida/export/' . rawurlencode($fileName);
        $expireAt = date('Y-m-d H:i:s', strtotime($now) + $expireHours * 3600);
        $taskId = (int)(date('YmdHis') . str_pad((string)random_int(0, 999), 3, '0', STR_PAD_LEFT));

        return [
            'taskId' => $taskId,
            'status' => 'ready',
            'fileName' => $fileName,
            'fileUrl' => $fileUrl,
            'expireAt' => $expireAt,
            'rows' => count($rows),
            'columns' => self::COLUMNS,
            'summary' => $summary,
            'generatedAt' => $now,
            'notes' => array_merge($built['notes'], ['文件有效期至 ' . $expireAt . '（' . $expireHours . ' 小时）；敏感数据请勿外传']),
            'batches' => array_map(function ($b) {
                return ['batchNo' => $b['batchNo'], 'exportCount' => $b['exportCount'] + 1, 'status' => $b['status']];
            }, $batches),
            'warnings' => $built['warnings'],
        ];
    }

    /** 批次汇总（件数/重量/成本/实付/缺口）——读批次行 + 缺口同口径 */
    public function summary(string $batchNo): array
    {
        $batchNo = trim($batchNo);
        $batch = Db::name('msd_logistics_batch')->where('batch_no', $batchNo)->find();
        if (!$batch) {
            throw new LogisticsException(LogisticsErrorCode::BATCH_NOT_FOUND, '批次不存在：' . $batchNo, ['batchNo' => $batchNo]);
        }
        $gap = ['postalCostTotal' => 0.0, 'userPaidTotal' => 0.0, 'gapTotal' => 0.0];
        try {
            $g = app()->make(LogisticsBatchRepository::class)->gapSummary($batchNo);
            $gap = ['postalCostTotal' => $g['postalCostTotal'], 'userPaidTotal' => $g['userPaidTotal'], 'gapTotal' => $g['gapTotal']];
        } catch (\Throwable $e) {
        }
        return [
            'batchNo' => $batchNo,
            'status' => (string)$batch['status'],
            'orderCount' => (int)$batch['order_count'],
            'pieceCount' => (int)$batch['piece_count'],
            'totalWeightKg' => round((float)$batch['total_weight_kg'], 2),
            'postalCostTotal' => $gap['postalCostTotal'],
            'userPaidTotal' => $gap['userPaidTotal'],
            'gapTotal' => $gap['gapTotal'],
            'exportedAt' => $batch['exported_at'] ?? null,
            'exportCount' => (int)($batch['export_count'] ?? 0),
        ];
    }

    // ==================================================================
    // xlsx 生成
    // ==================================================================

    protected function writeXlsx(string $filePath, array $rows, array $meta): void
    {
        $summary = $meta['summary'];
        $batches = $meta['batches'];
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('交接单');

        $lastCol = 'R';
        $colCount = count(self::COLUMNS);
        $headerRow = 8;
        $firstDataRow = 9;

        // 页面：A4 横向；明细超 30 行自动分页 + 重复表头
        $sheet->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE);
        $sheet->getPageSetup()->setPaperSize(PageSetup::PAPERSIZE_A4);
        $sheet->getPageSetup()->setFitToWidth(1);
        $sheet->getPageSetup()->setFitToHeight(0);
        // 每页重复第 8 行表头（PhpSpreadsheet 1.18 用 setRowsToRepeatAtTopByStartAndEnd）
        $sheet->getPageSetup()->setRowsToRepeatAtTopByStartAndEnd(8, 8);
        $sheet->freezePane('A' . $firstDataRow);

        // 列宽
        foreach (self::COLUMNS as $i => $col) {
            $letter = Coordinate::stringFromColumnIndex($i + 1);
            $sheet->getColumnDimension($letter)->setWidth($col['width']);
        }

        // R1 标题
        $sheet->setCellValue('A1', '中国邮政 · 同城冷链交接单（每食达）');
        $sheet->mergeCells('A1:R1');
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(16);
        $sheet->getStyle('A1')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER)->setVertical(Alignment::VERTICAL_CENTER);
        $sheet->getRowDimension(1)->setRowHeight(28);

        $first = $batches[0] ?? [];
        $batchNosText = implode('、', $meta['batchNos']);
        $stationText = trim((string)($first['stationName'] ?? ''));
        $routeText = trim((string)($first['routeLine'] ?? ''));
        $zoneText = trim((string)($first['tempZoneText'] ?? ''));
        $courierText = trim((string)($first['courier'] ?? ''));
        $vehicleText = trim((string)($first['vehicle'] ?? ''));
        $handoverTempText = '';
        if (!empty($summary['tempRange'])) $handoverTempText = $summary['tempRange'];
        $handoverAtText = '';
        if (!empty($first['handoverAt'])) $handoverAtText = date('Y-m-d H:i', strtotime((string)$first['handoverAt']));
        $departAtText = '';
        if (!empty($first['departAt'])) $departAtText = date('Y-m-d H:i', strtotime((string)$first['departAt']));

        // R2
        $sheet->setCellValue('A2', '配送日期：' . $meta['date']);
        $sheet->mergeCells('A2:C2');
        $sheet->setCellValue('D2', '档位：' . ($meta['session'] === 'noon' ? '13:00 档' : '08:00 档'));
        $sheet->mergeCells('D2:F2');
        $sheet->setCellValue('G2', '批次号：' . $batchNosText);
        $sheet->mergeCells('G2:J2');
        $sheet->setCellValue('K2', '交接单号：' . ($first['handoverSlipNo'] ?? '________'));
        $sheet->mergeCells('K2:N2');
        $sheet->setCellValue('O2', '导出：第 ' . $meta['version'] . ' 次');
        $sheet->mergeCells('O2:R2');
        // R3
        $sheet->setCellValue('A3', '站区/线路：' . ($stationText !== '' ? $stationText : '—') . ($routeText !== '' ? ' / ' . $routeText : ''));
        $sheet->mergeCells('A3:D3');
        $sheet->setCellValue('E3', '温区：' . ($zoneText !== '' ? $zoneText : '—'));
        $sheet->mergeCells('E3:G3');
        $sheet->setCellValue('H3', '承运商：中国邮政');
        $sheet->mergeCells('H3:J3');
        $sheet->setCellValue('K3', '件数合计：' . (int)$summary['pieceCount']);
        $sheet->mergeCells('K3:M3');
        $sheet->setCellValue('N3', '订单数：' . (int)$summary['orderCount'] . ' 单 / 商户 ' . (int)$summary['merchantCount'] . ' 家');
        $sheet->mergeCells('N3:R3');
        // R4
        $sheet->setCellValue('A4', '交接温度：' . ($handoverTempText !== '' ? $handoverTempText : '____℃'));
        $sheet->mergeCells('A4:D4');
        $sheet->setCellValue('E4', '交接时间：' . ($handoverAtText !== '' ? $handoverAtText : '____-__-__ __:__'));
        $sheet->mergeCells('E4:H4');
        $sheet->setCellValue('I4', '发车时间：' . ($departAtText !== '' ? $departAtText : '____-__-__ __:__'));
        $sheet->mergeCells('I4:L4');
        $sheet->setCellValue('M4', '重量合计：' . number_format((float)$summary['totalWeightKg'], 2, '.', '') . ' kg');
        $sheet->mergeCells('M4:R4');
        // R5
        $sheet->setCellValue('A5', '发货方：每食达（冷库） 联系人：仓管 电话：' . $this->contactPhone());
        $sheet->mergeCells('A5:I5');
        $sheet->setCellValue('J5', '接收方：中国邮政 揽收员：' . ($courierText !== '' ? $courierText : '________') . ' 电话：________ 车牌：' . ($vehicleText !== '' ? $vehicleText : '________'));
        $sheet->mergeCells('J5:R5');
        // R6 说明
        $sheet->setCellValue('A6', '说明：①本表由每食达导出，邮政按此手工录入；②净重按标准件标注，不称重；③交接必须测温并双方签字；④异常见备注列；⑤已取消/已退款订单已剔除（见 Sheet3）。');
        $sheet->mergeCells('A6:R6');
        $sheet->getStyle('A6')->getAlignment()->setWrapText(true);
        $sheet->getRowDimension(6)->setRowHeight(30);
        // R7 导出信息
        $sheet->setCellValue('A7', '导出时间：' . $meta['generatedAt'] . ' · 第 ' . $meta['version'] . ' 次导出 · 本表为系统生成凭证，纸质签字原件由冷库归档');
        $sheet->mergeCells('A7:R7');

        // R8 表头
        $headerValues = array_map(function ($c) {
            return $c['title'];
        }, self::COLUMNS);
        foreach ($headerValues as $i => $title) {
            $sheet->setCellValue(Coordinate::stringFromColumnIndex($i + 1) . $headerRow, $title);
        }
        $headerRange = 'A' . $headerRow . ':' . $lastCol . $headerRow;
        $sheet->getStyle($headerRange)->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $sheet->getStyle($headerRange)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('014DC3');
        $sheet->getStyle($headerRange)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER)->setVertical(Alignment::VERTICAL_CENTER)->setWrapText(true);
        $sheet->getRowDimension($headerRow)->setRowHeight(30);

        // 明细行
        $r = $firstDataRow;
        foreach ($rows as $row) {
            foreach (self::COLUMNS as $i => $col) {
                $key = $col['key'];
                $val = $row[$key] ?? '';
                $sheet->setCellValue(Coordinate::stringFromColumnIndex($i + 1) . $r, $val);
            }
            $r++;
        }
        $lastDataRow = $r - 1;

        // 表格边框 + 对齐
        if ($lastDataRow >= $firstDataRow) {
            $tableRange = 'A' . $firstDataRow . ':' . $lastCol . $lastDataRow;
            $sheet->getStyle($tableRange)->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('999999');
            $sheet->getStyle('A' . $firstDataRow . ':B' . $lastDataRow)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle('F' . $firstDataRow . ':I' . $lastDataRow)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle('O' . $firstDataRow . ':R' . $lastDataRow)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle('E' . $firstDataRow . ':E' . $lastDataRow)->getAlignment()->setWrapText(true);
            $sheet->getStyle('J' . $firstDataRow . ':J' . $lastDataRow)->getAlignment()->setWrapText(true);
            $sheet->getStyle('M' . $firstDataRow . ':N' . $lastDataRow)->getAlignment()->setWrapText(true);
        }

        // 合计行（数值，非公式；便于机器读取）
        $totalRow = $lastDataRow + 1;
        if ($lastDataRow < $firstDataRow) $totalRow = $firstDataRow;
        $sheet->setCellValue('A' . $totalRow, '合计');
        $sheet->mergeCells('A' . $totalRow . ':F' . $totalRow);
        $sheet->setCellValue('G' . $totalRow, (int)$summary['pieceCount']);
        $sheet->setCellValue('H' . $totalRow, $zoneText !== '' ? $zoneText : '');
        $sheet->setCellValue('I' . $totalRow, round((float)$summary['totalWeightKg'], 2));
        $sheet->setCellValue('J' . $totalRow, '订单 ' . (int)$summary['orderCount'] . ' 单 / 商户 ' . (int)$summary['merchantCount'] . ' 家 / 异常 ' . (int)$summary['exceptionCount'] . ' 单');
        $sheet->setCellValue('O' . $totalRow, $handoverTempText !== '' ? $handoverTempText : '');
        $sheet->getStyle('A' . $totalRow . ':' . $lastCol . $totalRow)->getFont()->setBold(true);
        $sheet->getStyle('A' . $totalRow . ':' . $lastCol . $totalRow)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('F2F6FC');
        $sheet->getStyle('A' . $totalRow . ':' . $lastCol . $totalRow)->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('999999');
        $sheet->getStyle('A' . $totalRow)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        // 签字区（合计行下 1 空行 + 4 行）
        $sigStart = $totalRow + 2;
        $signature = [
            ['发货方（每食达冷库）：________________', '接收方（中国邮政）：________________'],
            ['联系电话：__________________', '联系电话：__________________'],
            ['签字时间：' . $meta['date'] . ' ____:____', '签字时间：' . $meta['date'] . ' ____:____'],
            ['交接件数：______ 件（大写：____________）', '备注：______________________'],
        ];
        foreach ($signature as $k => $rowPair) {
            $rr = $sigStart + $k;
            $sheet->setCellValue('A' . $rr, $rowPair[0]);
            $sheet->mergeCells('A' . $rr . ':I' . $rr);
            $sheet->setCellValue('J' . $rr, $rowPair[1]);
            $sheet->mergeCells('J' . $rr . ':R' . $rr);
            $sheet->getStyle('A' . $rr . ':R' . $rr)->getFont()->setSize(11);
        }
        $sheet->setCellValue('A' . ($sigStart + 5), '注：本交接单纸质签字原件由冷库归档 ≥1 年；照片/温度记录存系统 ≥ 保质期满后 6 个月（GB 31605）。');
        $sheet->mergeCells('A' . ($sigStart + 5) . ':R' . ($sigStart + 5));
        $sheet->getStyle('A' . ($sigStart + 5))->getFont()->setSize(9)->getColor()->setRGB('666666');

        // ---------------- Sheet2 件码明细 ----------------
        $sheet2 = $spreadsheet->createSheet();
        $sheet2->setTitle('件码明细');
        $h2 = ['序号', '批次号', '订单号', '标签号（单据码）', '件数', '标准净重kg/件', '重量kg', '品名', '规格', '温区', '回单运单号'];
        foreach ($h2 as $i => $t) {
            $sheet2->setCellValue(Coordinate::stringFromColumnIndex($i + 1) . '1', $t);
            $sheet2->getColumnDimension(Coordinate::stringFromColumnIndex($i + 1))->setWidth($i === 8 ? 30 : ($i === 9 ? 10 : ($i === 6 ? 12 : ($i === 3 ? 26 : 18))));
        }
        $sheet2->getStyle('A1:K1')->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $sheet2->getStyle('A1:K1')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('014DC3');
        $r2 = 2;
        $p2 = 0;
        $w2 = 0.0;
        foreach ($rows as $idx => $row) {
            $sheet2->setCellValue('A' . $r2, $idx + 1);
            $sheet2->setCellValue('B' . $r2, $row['batch_no']);
            $sheet2->setCellValue('C' . $r2, $row['order_sn']);
            $sheet2->setCellValue('D' . $r2, $row['_tag_no'] ?? $row['order_sn']);
            $sheet2->setCellValue('E' . $r2, $row['piece_count']);
            $sheet2->setCellValue('F' . $r2, $row['_weight_per_unit'] ?? 0);
            $sheet2->setCellValue('G' . $r2, $row['weight_kg']);
            $sheet2->setCellValue('H' . $r2, $row['product_name']);
            $sheet2->setCellValue('I' . $r2, $row['spec']);
            $sheet2->setCellValue('J' . $r2, $row['temp_zone']);
            $sheet2->setCellValue('K' . $r2, $row['waybill_no']);
            $p2 += (int)$row['piece_count'];
            $w2 += (float)$row['weight_kg'];
            $r2++;
        }
        $sheet2->setCellValue('A' . $r2, '合计');
        $sheet2->setCellValue('E' . $r2, $p2);
        $sheet2->setCellValue('G' . $r2, round($w2, 2));
        $sheet2->getStyle('A' . $r2 . ':K' . $r2)->getFont()->setBold(true);
        $sheet2->getStyle('A1:K' . $r2)->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('999999');

        // ---------------- Sheet3 说明 ----------------
        $sheet3 = $spreadsheet->createSheet();
        $sheet3->setTitle('说明');
        $sheet3->getColumnDimension('A')->setWidth(22);
        $sheet3->getColumnDimension('B')->setWidth(100);
        $lines = [
            ['导出信息', ''],
            ['配送日期/档位', $meta['date'] . ' / ' . ($meta['session'] === 'noon' ? '13:00 档' : '08:00 档')],
            ['批次号', implode('、', $meta['batchNos'])],
            ['导出时间', $meta['generatedAt']],
            ['导出次数', '第 ' . $meta['version'] . ' 次（同批重复导出不覆盖旧文件）'],
            ['导出人', trim(($meta['operator']['account'] ?? '') . ' ' . ($meta['operator']['name'] ?? '') . ' ' . ($meta['operator']['operator_no'] ?? ''))],
            ['文件有效期', '1 小时（以接口 expireAt 为准）'],
            ['口径说明', ''],
            ['件数', '整件/箱数，不拆零；取自单据码行（tag_seq=0）qty'],
            ['重量', '标准件净重（不逐件称重）= qty × 标准净重/件'],
            ['温区', '冷冻（≤-18℃）/ 冷藏（0~10℃）/ 常温'],
            ['交接温度', '交接测温必填（GB 31605）；取 batch.handover_temp_c'],
            ['承诺送达', 'P0 单班：配送日 18:00 前'],
            ['缺口台账（内部）', 'postal_cost_total=' . $summary['postalCostTotal'] . '；user_paid_total=' . $summary['userPaidTotal'] . '；gap_total=' . $summary['gapTotal'] . '（只记台账，不扣款）'],
            ['订单/件数/重量合计', $summary['orderCount'] . ' 单 / ' . $summary['pieceCount'] . ' 件 / ' . $summary['totalWeightKg'] . ' kg'],
            ['剔除清单', $meta['excluded'] ? implode('；', array_map(function ($x) {
                return $x['orderSn'] . '（' . $x['reason'] . '）';
            }, $meta['excluded'])) : '无'],
            ['行级告警', $meta['warnings'] ? implode('；', $meta['warnings']) : '无'],
            ['备注', $meta['notes'] ? implode('；', $meta['notes']) : '无'],
            ['数据来源', '每食达 B3 履约系统（eb_msd_logistics_batch / tag / node / store_order）实时生成'],
        ];
        foreach ($lines as $i => $pair) {
            $rr = $i + 1;
            $sheet3->setCellValue('A' . $rr, $pair[0]);
            $sheet3->setCellValue('B' . $rr, $pair[1]);
            if ($pair[1] === '') {
                $sheet3->getStyle('A' . $rr . ':B' . $rr)->getFont()->setBold(true);
            }
        }
        $sheet3->getStyle('A1:A' . count($lines))->getFont()->setBold(true);
        $sheet3->getStyle('B1:B' . count($lines))->getAlignment()->setWrapText(true);

        $spreadsheet->setActiveSheetIndex(0);
        $writer = new Xlsx($spreadsheet);
        $writer->save($filePath);
    }

    // ==================================================================
    // 辅助
    // ==================================================================

    protected function exportDir(): string
    {
        $root = rtrim((string)app()->getRootPath(), '/\\');
        return $root . '/public/uploads/meishida/export/';
    }

    protected function baseUrl(): string
    {
        $domain = '';
        try {
            $req = app('request');
            if (method_exists($req, 'domain')) $domain = (string)$req->domain();
        } catch (\Throwable $e) {
            $domain = '';
        }
        if ($domain === '') {
            try {
                $domain = (string)systemConfig('site_url');
            } catch (\Throwable $e) {
                $domain = '';
            }
        }
        return rtrim($domain, '/');
    }

    protected function contactPhone(): string
    {
        try {
            $c = app()->make(LogisticsConfigService::class)->contact();
            return (string)($c['phone'] ?? '13117715550');
        } catch (\Throwable $e) {
            return '13117715550';
        }
    }

    /** 邮政成本兜底规则（msd_city_postal_*；默认 7 / 3 / 1）@return array{0:float,1:int,2:float} */
    protected function postalRule(): array
    {
        try {
            $rule = app()->make(CityDeliveryRuleRepository::class)->get();
            return [(float)($rule['postal_base_cost'] ?? 7), max(1, (int)($rule['postal_base_count'] ?? 3)), (float)($rule['postal_step_cost'] ?? 1)];
        } catch (\Throwable $e) {
            return [7.0, 3, 1.0];
        }
    }

    protected function zeroSummary(): array
    {
        return [
            'batchCount' => 0,
            'orderCount' => 0,
            'pieceCount' => 0,
            'totalWeightKg' => 0,
            'postalCostTotal' => 0,
            'userPaidTotal' => 0,
            'gapTotal' => 0,
            'merchantCount' => 0,
            'tempRange' => '',
            'exceptionCount' => 0,
            'gapDeductEnabled' => false,
            'deducted' => false,
        ];
    }
}
