<?php
// +----------------------------------------------------------------------
// | 每食达 B3：履约状态机 / 订单快照回写
// | OWNER: b3-be-core (syncOrder) | b3-be-flow-a (onPrinted/onReceived/onSorted)
// |        | b3-be-flow-b (onPaid/onHandover/onDelivered/onSigned/onException)
// | 说明：所有 on* 方法由 flow-a / flow-b 实现；syncOrder 由 core 提供（白名单字段更新）。
// |       on* 内部 SHOULD 调用 syncOrder() 回写 eb_store_order 快照。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\logistics;

use app\common\repositories\meishida\LogisticsBatchRepository;
use app\common\repositories\meishida\LogisticsExceptionRepository;
use app\common\repositories\meishida\LogisticsNodeRepository;
use app\common\repositories\meishida\LogisticsTagRepository;
use app\common\repositories\meishida\NotifyConfigRepository;
use think\facade\Db;

class LogisticsStateService
{
    /** 允许 syncOrder 更新的订单列（防越权写其他字段） */
    const SYNC_WHITELIST = [
        'logistics_status',
        'logistics_node',
        'logistics_batch_no',
        'logistics_no',
        'logistics_updated_at',
        'logistics_signed_at',
        'status',
        'verify_time',
    ];

    /**
     * 回写订单快照（白名单字段；自动补 logistics_updated_at）
     * @param int $orderId eb_store_order.order_id
     * @param array $patch 仅 SYNC_WHITELIST 内的列生效
     * @return bool 是否命中订单
     */
    public function syncOrder(int $orderId, array $patch): bool
    {
        if ($orderId <= 0) return false;
        $data = [];
        foreach ($patch as $k => $v) {
            if (in_array($k, self::SYNC_WHITELIST, true)) $data[$k] = $v;
        }
        if (!$data) return false;
        if (!array_key_exists('logistics_updated_at', $data)) {
            $data['logistics_updated_at'] = date('Y-m-d H:i:s');
        }
        return Db::name('store_order')->where('order_id', $orderId)->update($data) > 0;
    }

    /**
     * 支付成功（同城+灰度）：订单快照 set wait_print + 商户新订单通知（B7 / flow-b）
     * 仅：paid=1、city_delivery_type=3、is_del=0、logistics.enabled=1、flow.city=1、灰度商户；否则保持旧链路。
     * 幂等：仅当物流快照为空时写 wait_print（已印刷/已推进不覆盖）；失败不阻断支付主流程。
     */
    public function onPaid(array $order, array $ctx = []): array
    {
        try {
            if (!$order || empty($order['order_sn'])) return ['applied' => false, 'reason' => 'no_order'];
            $config = app()->make(LogisticsConfigService::class);
            if (!$config->enabled()) return ['applied' => false, 'reason' => 'disabled'];
            $flow = $config->flow();
            if (empty($flow['city'])) return ['applied' => false, 'reason' => 'flow_city_off'];
            if ((int)($order['paid'] ?? 0) !== 1) return ['applied' => false, 'reason' => 'not_paid'];
            if ((int)($order['city_delivery_type'] ?? 0) !== 3) return ['applied' => false, 'reason' => 'not_city'];
            if ((int)($order['is_del'] ?? 0) === 1) return ['applied' => false, 'reason' => 'deleted'];
            $merId = (int)($order['mer_id'] ?? 0);
            if ($merId <= 0 || !$config->isGrayMerchant($merId)) return ['applied' => false, 'reason' => 'not_gray'];
            $ls = (string)($order['logistics_status'] ?? '');
            if ($ls !== '' && $ls !== 'wait_print') {
                return ['applied' => false, 'reason' => 'already_advanced', 'logisticsStatus' => $ls];
            }
            if ($ls === 'wait_print') {
                return ['applied' => false, 'reason' => 'already_wait_print', 'logisticsStatus' => 'wait_print'];
            }
            $now = LogisticsSupport::now();
            $this->syncOrder((int)$order['order_id'], [
                'logistics_status' => 'wait_print',
                'logistics_node' => '',
                'logistics_updated_at' => $now,
            ]);
            // 商户新订单通知（站内 + order_new 订阅兜底；失败不阻断）
            $merchantUid = LogisticsSupport::merchantOwnerUid($merId);
            $notify = [];
            try {
                $notify = app()->make(LogisticsNotifyService::class)->orderNew($merchantUid, $merId, array_merge($order, [
                    'order_sn' => (string)$order['order_sn'],
                    'pay_price' => (float)($order['pay_price'] ?? 0),
                ]));
            } catch (\Throwable $e) {
            }
            return [
                'applied' => true,
                'orderSn' => (string)$order['order_sn'],
                'orderId' => (int)$order['order_id'],
                'logisticsStatus' => 'wait_print',
                'merchantUid' => $merchantUid,
                'notify' => $notify,
            ];
        } catch (\Throwable $e) {
            return ['applied' => false, 'reason' => 'error', 'message' => $e->getMessage()];
        }
    }

    /** 打单成功：logistics_status=printed / node=order_printed（B3 / flow-a） */
    public function onPrinted(array $order, array $ctx = []): array
    {
        // ===== flow-a 实现：打单节点 + 订单快照（补打/重放不新增节点，幂等返回已有节点） =====
        $orderId = (int)($order['order_id'] ?? 0);
        $orderSn = (string)($order['order_sn'] ?? '');
        if ($orderId <= 0 || $orderSn === '') {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '打单状态同步缺少订单信息');
        }
        $now = (string)($ctx['now'] ?? date('Y-m-d H:i:s'));
        $op = is_array($ctx['operator'] ?? null) ? $ctx['operator'] : [];
        $logisticsNo = (string)($ctx['logistics_no'] ?? ($order['logistics_no'] ?? ''));
        $tagNo = (string)($ctx['tag_no'] ?? $orderSn);
        $pieces = max(0, (int)($ctx['qty'] ?? ($order['total_num'] ?? 0)));

        /** @var LogisticsNodeRepository $nodes */
        $nodes = app()->make(LogisticsNodeRepository::class);
        $existing = $nodes->findByOrderNode($orderSn, 'order_printed');
        if ($existing) {
            $nodeId = (int)$existing['node_id'];
            $alreadyDone = true;
            $scannedAt = (string)$existing['scanned_at'];
        } else {
            $res = $nodes->add([
                'order_id' => $orderId,
                'order_sn' => $orderSn,
                'logistics_no' => $logisticsNo,
                'batch_no' => '',
                'tag_no' => $tagNo,
                'node' => 'order_printed',
                'node_seq' => 10,
                'op' => 'advance',
                'operator_uid' => (int)($op['uid'] ?? 0),
                'operator_no' => (string)($op['no'] ?? ''),
                'operator_name' => (string)($op['name'] ?? ''),
                'operator_role' => (string)($op['role'] ?? 'merchant'),
                'operator_org' => (string)($op['org'] ?? ''),
                'scanned_at' => $now,
                'reported_at' => $now,
                'source' => 'scan',
                'qty_expected' => $pieces,
                'qty_actual' => $pieces,
                'photo_count' => 0,
                'payload_json' => [
                    'printTaskId' => (int)($ctx['print_task_id'] ?? 0),
                    'template' => (string)($ctx['template'] ?? 'label_60x40'),
                    'reprint' => !empty($ctx['reprint']),
                    'printSource' => (string)($ctx['print_source'] ?? 'merchant'),
                ],
                'idempotency_key' => (string)($ctx['idempotency_key'] ?? ''),
                'app_version' => (string)($ctx['app_version'] ?? ''),
            ]);
            $nodeId = (int)$res['nodeId'];
            $alreadyDone = (bool)$res['alreadyDone'];
            $scannedAt = $now;
        }
        // 订单快照：只写本次相关字段（不改旧 status）
        $this->syncOrder($orderId, [
            'logistics_status' => 'printed',
            'logistics_node' => 'order_printed',
            'logistics_no' => $logisticsNo,
        ]);
        return [
            'nodeId' => $nodeId,
            'alreadyDone' => $alreadyDone,
            'orderSn' => $orderSn,
            'node' => 'order_printed',
            'scannedAt' => $scannedAt,
        ];
    }

    /** 冷库收货：logistics_status=received / node=wh_received（B4 / flow-a） */
    public function onReceived(array $order, array $ctx = []): array
    {
        // ===== flow-a 实现：收货节点 + 首次扫码 + 订单快照 =====
        $orderId = (int)($order['order_id'] ?? 0);
        $orderSn = (string)($order['order_sn'] ?? '');
        if ($orderId <= 0 || $orderSn === '') {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '收货状态同步缺少订单信息');
        }
        $now = (string)($ctx['now'] ?? date('Y-m-d H:i:s'));
        $op = is_array($ctx['operator'] ?? null) ? $ctx['operator'] : [];
        $tag = is_array($ctx['tag'] ?? null) ? $ctx['tag'] : [];
        $tagNo = (string)($tag['tag_no'] ?? $orderSn);
        $logisticsNo = (string)($ctx['logistics_no'] ?? ($tag['logistics_no'] ?? ($order['logistics_no'] ?? '')));
        $batchNo = (string)($ctx['batch_no'] ?? ($order['logistics_batch_no'] ?? ''));
        $tempC = isset($ctx['temp_c']) ? round((float)$ctx['temp_c'], 2) : null;
        $tempOk = isset($ctx['temp_ok']) ? ((int)$ctx['temp_ok'] ? 1 : 0) : null;
        $qtyExpected = max(0, (int)($ctx['qty_expected'] ?? 0));
        $qtyActual = max(0, (int)($ctx['qty_actual'] ?? 0));
        $photos = is_array($ctx['photos'] ?? null) ? array_values($ctx['photos']) : [];
        $source = (string)($ctx['source'] ?? 'scan');

        /** @var LogisticsNodeRepository $nodes */
        $nodes = app()->make(LogisticsNodeRepository::class);
        $existing = $nodes->findByOrderNode($orderSn, 'wh_received');
        if ($existing) {
            return [
                'nodeId' => (int)$existing['node_id'],
                'alreadyDone' => true,
                'orderSn' => $orderSn,
                'node' => 'wh_received',
                'scannedAt' => (string)$existing['scanned_at'],
                'tempC' => $existing['temp_c'] !== null ? (float)$existing['temp_c'] : null,
                'tempOk' => $existing['temp_ok'] !== null ? (int)$existing['temp_ok'] : null,
                'qtyExpected' => (int)$existing['qty_expected'],
                'qtyActual' => (int)$existing['qty_actual'],
                'batchNo' => (string)$existing['batch_no'],
            ];
        }
        $res = $nodes->add([
            'order_id' => $orderId,
            'order_sn' => $orderSn,
            'logistics_no' => $logisticsNo,
            'batch_no' => $batchNo,
            'tag_no' => $tagNo,
            'node' => 'wh_received',
            'node_seq' => 20,
            'op' => 'advance',
            'operator_uid' => (int)($op['uid'] ?? 0),
            'operator_no' => (string)($op['no'] ?? ''),
            'operator_name' => (string)($op['name'] ?? ''),
            'operator_role' => (string)($op['role'] ?? 'warehouse'),
            'operator_org' => (string)($op['org'] ?? ''),
            'scanned_at' => $now,
            'reported_at' => $now,
            'source' => in_array($source, ['scan', 'manual', 'system', 'offline'], true) ? $source : 'scan',
            'temp_c' => $tempC,
            'temp_ok' => $tempOk,
            'qty_expected' => $qtyExpected,
            'qty_actual' => $qtyActual,
            'photo_count' => count($photos),
            'payload_json' => [
                'photos' => $photos,
                'receiveType' => (string)($ctx['receive_type'] ?? 'scan'),
                'tempZone' => (string)($ctx['temp_zone'] ?? ($tag['temp_zone'] ?? 'frozen')),
                'threshold' => $ctx['threshold'] ?? null,
                'qtyDiff' => $qtyActual - $qtyExpected,
            ],
            'idempotency_key' => (string)($ctx['idempotency_key'] ?? ''),
            'app_version' => (string)($ctx['app_version'] ?? ''),
        ]);
        $nodeId = (int)$res['nodeId'];
        $alreadyDone = (bool)$res['alreadyDone'];
        if (!$alreadyDone) {
            // 首次扫码回填 tag：status=scanned / first_scan_* / scan_count+1 / batch_no（如有）
            /** @var LogisticsTagRepository $tags */
            $tags = app()->make(LogisticsTagRepository::class);
            $tags->firstScan($tagNo, 'wh_received', (int)($op['uid'] ?? 0), $batchNo);
        }
        $patch = [
            'logistics_status' => 'received',
            'logistics_node' => 'wh_received',
        ];
        if ($batchNo !== '') $patch['logistics_batch_no'] = $batchNo;
        $this->syncOrder($orderId, $patch);
        return [
            'nodeId' => $nodeId,
            'alreadyDone' => $alreadyDone,
            'orderSn' => $orderSn,
            'node' => 'wh_received',
            'scannedAt' => $now,
            'tempC' => $tempC,
            'tempOk' => $tempOk,
            'qtyExpected' => $qtyExpected,
            'qtyActual' => $qtyActual,
            'batchNo' => $batchNo,
        ];
    }

    /** 分拣复核：logistics_status=sorted / node=sorted（B4 / flow-a） */
    public function onSorted(array $order, array $ctx = []): array
    {
        // ===== flow-a 实现：分拣节点 + tag 归批 + 订单快照 =====
        $orderId = (int)($order['order_id'] ?? 0);
        $orderSn = (string)($order['order_sn'] ?? '');
        if ($orderId <= 0 || $orderSn === '') {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '分拣状态同步缺少订单信息');
        }
        $now = (string)($ctx['now'] ?? date('Y-m-d H:i:s'));
        $op = is_array($ctx['operator'] ?? null) ? $ctx['operator'] : [];
        $tag = is_array($ctx['tag'] ?? null) ? $ctx['tag'] : [];
        $tagNo = (string)($tag['tag_no'] ?? $orderSn);
        $batchNo = trim((string)($ctx['batch_no'] ?? ''));
        $logisticsNo = (string)($ctx['logistics_no'] ?? ($tag['logistics_no'] ?? ($order['logistics_no'] ?? '')));
        $qtyExpected = max(0, (int)($ctx['qty_expected'] ?? 0));
        $qtyActual = max(0, (int)($ctx['qty_actual'] ?? $qtyExpected));
        $photos = is_array($ctx['photos'] ?? null) ? array_values($ctx['photos']) : [];

        /** @var LogisticsNodeRepository $nodes */
        $nodes = app()->make(LogisticsNodeRepository::class);
        $existing = $nodes->findByOrderNode($orderSn, 'sorted');
        if ($existing) {
            return [
                'nodeId' => (int)$existing['node_id'],
                'alreadyDone' => true,
                'orderSn' => $orderSn,
                'node' => 'sorted',
                'batchNo' => (string)$existing['batch_no'],
                'scannedAt' => (string)$existing['scanned_at'],
            ];
        }
        $res = $nodes->add([
            'order_id' => $orderId,
            'order_sn' => $orderSn,
            'logistics_no' => $logisticsNo,
            'batch_no' => $batchNo,
            'tag_no' => $tagNo,
            'node' => 'sorted',
            'node_seq' => 30,
            'op' => 'advance',
            'operator_uid' => (int)($op['uid'] ?? 0),
            'operator_no' => (string)($op['no'] ?? ''),
            'operator_name' => (string)($op['name'] ?? ''),
            'operator_role' => (string)($op['role'] ?? 'warehouse'),
            'operator_org' => (string)($op['org'] ?? ''),
            'scanned_at' => $now,
            'reported_at' => $now,
            'source' => 'scan',
            'qty_expected' => $qtyExpected,
            'qty_actual' => $qtyActual,
            'photo_count' => count($photos),
            'payload_json' => [
                'photos' => $photos,
                'containerCode' => (string)($ctx['container_code'] ?? ''),
                'stationCode' => (string)($ctx['station_code'] ?? ''),
                'reviewerId' => (string)($ctx['reviewer_id'] ?? ''),
                'reviewedAt' => $now,
                'qtyDiff' => $qtyActual - $qtyExpected,
            ],
            'idempotency_key' => (string)($ctx['idempotency_key'] ?? ''),
            'app_version' => (string)($ctx['app_version'] ?? ''),
        ]);
        $nodeId = (int)$res['nodeId'];
        $alreadyDone = (bool)$res['alreadyDone'];
        if (!$alreadyDone) {
            /** @var LogisticsTagRepository $tags */
            $tags = app()->make(LogisticsTagRepository::class);
            $tags->markSorted($tagNo, $batchNo);
        }
        $this->syncOrder($orderId, [
            'logistics_status' => 'sorted',
            'logistics_node' => 'sorted',
            'logistics_batch_no' => $batchNo,
        ]);
        return [
            'nodeId' => $nodeId,
            'alreadyDone' => $alreadyDone,
            'orderSn' => $orderSn,
            'node' => 'sorted',
            'batchNo' => $batchNo,
            'scannedAt' => $now,
        ];
    }

    // ==================================================================
    // flow-b：交邮政 / 送达 / 签收 / 异常 / 支付钩子
    // ==================================================================

    /**
     * 交邮政（B5 / flow-b）：同事务 = 批次 handed + 测温/件数/签字/照片/发车 + 每单 node(handed_over)
     *                      + 订单 status 0→1 + logistics_status=handed + 缺口台账列；失败回滚。
     * @param string $batchNo 批次号
     * @param array $ctx ['input'=>请求体, 'operator'=>操作员行|null, 'admin'=>['admin_id','account']|null, 'role'=>'warehouse'|'platform']
     * @return array 出参见施工单 #10
     */
    public function onHandover(string $batchNo, array $ctx = []): array
    {
        $config = app()->make(LogisticsConfigService::class);
        $input = is_array($ctx['input'] ?? null) ? $ctx['input'] : [];
        $batchNo = trim($batchNo !== '' ? $batchNo : (string)($input['batchNo'] ?? ($input['batch_no'] ?? '')));
        if ($batchNo === '') {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '缺少 batchNo', ['field' => 'batchNo']);
        }
        $batch = Db::name('msd_logistics_batch')->where('batch_no', $batchNo)->find();
        if (!$batch) {
            throw new LogisticsException(LogisticsErrorCode::BATCH_NOT_FOUND, '批次不存在：' . $batchNo, ['batchNo' => $batchNo]);
        }
        $actor = $this->actorOf($ctx);
        $role = $actor['role'] === 'platform' ? 'platform' : 'warehouse';
        // 数据范围：仓操作员仅本站批次（station_code 非空时）
        if ($role === 'warehouse') {
            $opStation = trim((string)($ctx['operator']['station_code'] ?? ''));
            $bStation = trim((string)($batch['station_code'] ?? ''));
            if ($opStation !== '' && $bStation !== '' && $opStation !== $bStation) {
                throw new LogisticsException(LogisticsErrorCode::ROLE_DENIED, '无权操作其他站区批次', ['batchNo' => $batchNo]);
            }
        }
        // 批次码可选校验（传了则验签 + 与 batchNo 一致）
        $qrContent = trim((string)($input['qrContent'] ?? ''));
        if ($qrContent !== '') {
            $info = app()->make(QrService::class)->assert($qrContent, 'batch');
            if ((string)$info['bizId'] !== $batchNo) {
                throw new LogisticsException(LogisticsErrorCode::QR_INVALID, '批次码与 batchNo 不一致', ['batchNo' => $batchNo]);
            }
        }
        // 幂等：已交接/已发车/已完结 → 返回首次结果
        $status = (string)$batch['status'];
        if (in_array($status, ['handed', 'delivering', 'delivered', 'done'], true)) {
            return $this->handoverResult($batch, true);
        }
        if ($status === 'exception') {
            throw new LogisticsException(LogisticsErrorCode::BATCH_LOCKED, '批次处于异常状态，禁止交接；请先处置异常', ['batchNo' => $batchNo, 'status' => $status]);
        }
        if ($status !== 'assembled') {
            throw new LogisticsException(LogisticsErrorCode::BATCH_NOT_READY, '批次未集货完成（当前 ' . $status . '），不可交接', ['batchNo' => $batchNo, 'status' => $status]);
        }

        // 交接测温（GB 31605 强制；缺失 400）
        $tempRaw = $input['tempC'] ?? null;
        if ($tempRaw === null || $tempRaw === '' || !is_numeric($tempRaw)) {
            throw new LogisticsException(LogisticsErrorCode::HANDOVER_TEMP_REQUIRED, '交接测温必填（GB 31605）', ['field' => 'tempC'], 400);
        }
        $tempC = round((float)$tempRaw, 2);
        $zone = (string)($batch['temp_zone'] ?? 'frozen');
        $tempOkInt = $config->tempOk($zone, $tempC) ? 1 : 0;
        $photos = LogisticsSupport::photos($input['photos'] ?? ($input['handoverPhotos'] ?? []));
        if ($tempOkInt === 0) {
            // 测温超标：阻断交接 + 登记批次级 temp 异常（只记不交接）
            $excRes = [];
            try {
                $excRes = app()->make(LogisticsExceptionRepository::class)->create([
                    'order_sn' => '',
                    'batch_no' => $batchNo,
                    'node' => 'handed_over',
                    'type' => 'temp',
                    'severity' => 2,
                    'description' => '交接测温超标：' . $tempC . '℃（' . LogisticsSupport::tempZoneText($zone) . '温区），阻断交接',
                    'evidence' => [
                        'tempC' => $tempC,
                        'tempZone' => $zone,
                        'photos' => $photos,
                        'expectedCount' => (int)$batch['piece_count'],
                        'actualCount' => isset($input['actualCount']) ? (int)$input['actualCount'] : null,
                        'courier' => (string)($input['courier'] ?? ''),
                        'vehicle' => (string)($input['vehicle'] ?? ''),
                    ],
                    'reporter_uid' => $actor['uid'],
                    'reporter_no' => $actor['no'],
                    'reporter_role' => $role,
                    'responsible' => 'courier',
                ]);
            } catch (\Throwable $e) {
                $excRes = [];
            }
            if (!empty($excRes['exception'])) {
                try {
                    $this->onException('', ['exception' => $excRes['exception'], 'actor' => $actor, 'write_node' => false]);
                } catch (\Throwable $e) {
                }
            }
            throw new LogisticsException(
                LogisticsErrorCode::LOGISTICS_TEMP_ABNORMAL,
                '交接测温超标（' . $tempC . '℃），不可交接；已登记温控异常',
                ['tempC' => $tempC, 'tempOk' => 0, 'exceptionNo' => (string)($excRes['exceptionNo'] ?? ''), 'batchNo' => $batchNo]
            );
        }

        // 件数核对（件数=箱/件；不是订单数）
        $batchPiece = (int)$batch['piece_count'];
        $expectedProvided = array_key_exists('expectedCount', $input) && $input['expectedCount'] !== '' && $input['expectedCount'] !== null;
        $expected = $expectedProvided ? (int)$input['expectedCount'] : $batchPiece;
        if (!array_key_exists('actualCount', $input) || $input['actualCount'] === '' || $input['actualCount'] === null || !is_numeric($input['actualCount'])) {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, 'actualCount（实交件数）必填', ['field' => 'actualCount']);
        }
        $actual = (int)$input['actualCount'];
        if ($expected !== $batchPiece) {
            throw new LogisticsException(
                LogisticsErrorCode::HANDOVER_COUNT_MISMATCH,
                '应交接件数与批次件数不一致（批次 ' . $batchPiece . ' 件，传入 ' . $expected . ' 件）',
                ['expected' => $expected, 'actual' => $actual, 'diff' => $expected - $batchPiece, 'batchPieceCount' => $batchPiece, 'unit' => 'piece', 'hint' => 'expectedCount 应等于批次件数 piece_count；实物差异请先登记 shortage 异常']
            );
        }
        $openShortage = $this->hasOpenShortageForBatch($batchNo);
        if ($actual !== $expected && !$openShortage) {
            throw new LogisticsException(
                LogisticsErrorCode::HANDOVER_COUNT_MISMATCH,
                '交接件数不符（应交 ' . $expected . ' 件，实交 ' . $actual . ' 件）；请先登记 shortage 异常后重试',
                ['expected' => $expected, 'actual' => $actual, 'diff' => $actual - $expected, 'batchPieceCount' => $batchPiece, 'unit' => 'piece', 'hint' => '先 POST /api/meishida/logistics/exception/create(type=shortage, batchNo=' . $batchNo . ', node=handed_over) 再重试 handover']
            );
        }

        // 签字/车辆/照片必填
        $courier = trim((string)($input['courier'] ?? ''));
        if ($courier === '') {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '承运/投递员姓名（courier）必填', ['field' => 'courier']);
        }
        $vehicle = trim((string)($input['vehicle'] ?? ''));
        if ($vehicle === '') {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '车牌号（vehicle）必填', ['field' => 'vehicle']);
        }
        if (!$photos) {
            throw new LogisticsException('HANDOVER_PHOTO_REQUIRED', '交接照片必填（签字照/装车照/测温读数照至少 1 张）', ['field' => 'photos'], 400);
        }
        $courierPhone = trim((string)($input['courierPhone'] ?? ''));
        $slipNo = trim((string)($input['handoverSlipNo'] ?? ''));
        $inputRemark = trim((string)($input['remark'] ?? ''));
        $now = LogisticsSupport::now();
        $departAt = LogisticsSupport::parseDateTime($input['departAt'] ?? '', $now);
        $handoverAt = $now;
        $idem = $this->idempotencyKey($ctx);

        // 批次备注（保留已有；追加交接单号/备注/件数差异）
        $remarkParts = [];
        $oldRemark = trim((string)($batch['remark'] ?? ''));
        if ($oldRemark !== '') $remarkParts[] = $oldRemark;
        if ($slipNo !== '') $remarkParts[] = '交接单号：' . $slipNo;
        if ($inputRemark !== '') $remarkParts[] = $inputRemark;
        if ($actual !== $expected) $remarkParts[] = '交接件数差异：应交' . $expected . '件/实交' . $actual . '件（已登记 shortage 异常）';
        $newRemark = mb_substr(implode('；', $remarkParts), 0, 255);

        $result = [];
        Db::transaction(function () use ($batchNo, $courier, $courierPhone, $vehicle, $departAt, $handoverAt, $tempC, $tempOkInt, $photos, $actor, $role, $newRemark, $now, $idem, $expected, $actual, $slipNo, $inputRemark, &$result) {
            $locked = Db::name('msd_logistics_batch')->where('batch_no', $batchNo)->lock(true)->find();
            if (!$locked) {
                throw new LogisticsException(LogisticsErrorCode::BATCH_NOT_FOUND, '批次不存在：' . $batchNo, ['batchNo' => $batchNo]);
            }
            $ls = (string)$locked['status'];
            if (in_array($ls, ['handed', 'delivering', 'delivered', 'done'], true)) {
                $result = ['alreadyDone' => true, 'batch' => $locked];
                return;
            }
            if ($ls !== 'assembled') {
                throw new LogisticsException(LogisticsErrorCode::BATCH_LOCKED, '批次状态已变化（当前 ' . $ls . '），不可交接', ['batchNo' => $batchNo, 'status' => $ls]);
            }

            // 批次订单：以单据码行（tag_seq=0 未作废）为权威
            $tags = Db::name('msd_logistics_tag')->where('batch_no', $batchNo)->where('tag_seq', 0)
                ->where('status', '<>', 'void')->order('tag_id asc')->select()->toArray();
            $tagBySn = [];
            $orderSns = [];
            foreach ($tags as $t) {
                $sn = (string)$t['order_sn'];
                if ($sn === '') continue;
                $tagBySn[$sn] = $t;
                $orderSns[] = $sn;
            }
            $orderSns = array_values(array_unique($orderSns));
            if (!$orderSns) {
                throw new LogisticsException(LogisticsErrorCode::BATCH_NOT_READY, '批次内无订单，不可交接', ['batchNo' => $batchNo]);
            }
            $orders = Db::name('store_order')->whereIn('order_sn', $orderSns)->where('is_del', 0)->select()->toArray();
            // 全部订单已分拣校验
            $sortedSns = Db::name('msd_logistics_node')->whereIn('order_sn', $orderSns)
                ->where('node', 'sorted')->where('op', 'advance')->column('order_sn');
            $sortedSns = array_map('strval', $sortedSns);
            $unsorted = [];
            foreach ($orderSns as $sn) {
                if (!in_array($sn, $sortedSns, true)) $unsorted[] = $sn;
            }
            if ($unsorted) {
                throw new LogisticsException(LogisticsErrorCode::BATCH_NOT_READY, '批次内存在未分拣订单，不可交接', ['batchNo' => $batchNo, 'unsortedOrders' => $unsorted]);
            }

            // 批次 handed + 测温/签字/照片/发车/缺口台账
            $batchRepo = app()->make(LogisticsBatchRepository::class);
            $handoverRes = $batchRepo->handover($batchNo, [
                'courier' => $courier,
                'courier_phone' => $courierPhone,
                'vehicle' => $vehicle,
                'depart_at' => $departAt,
                'handover_temp_c' => $tempC,
                'handover_temp_ok' => $tempOkInt,
                'handover_uid' => $actor['uid'],
                'handover_at' => $handoverAt,
                'handover_photos' => $photos,
                'remark' => $newRemark,
            ]);

            // 每单：node(handed_over) + 订单 status 0→1 + logistics_status=handed
            $nodes = app()->make(LogisticsNodeRepository::class);
            $handedOrders = [];
            foreach ($orders as $order) {
                $sn = (string)$order['order_sn'];
                $tag = $tagBySn[$sn] ?? [];
                $qty = max(0, (int)($tag['qty'] ?? ($order['total_num'] ?? 0)));
                $logisticsNo = (string)($order['logistics_no'] ?? '');
                if ($logisticsNo === '') $logisticsNo = (string)($tag['logistics_no'] ?? '');
                $nodes->add([
                    'order_id' => (int)$order['order_id'],
                    'order_sn' => $sn,
                    'logistics_no' => $logisticsNo,
                    'batch_no' => $batchNo,
                    'tag_no' => (string)($tag['tag_no'] ?? $sn),
                    'node' => 'handed_over',
                    'node_seq' => 40,
                    'op' => 'advance',
                    'operator_uid' => $actor['uid'],
                    'operator_no' => $actor['no'],
                    'operator_name' => $actor['name'],
                    'operator_role' => $role,
                    'operator_org' => $actor['org'],
                    'scanned_at' => $handoverAt,
                    'reported_at' => $now,
                    'source' => $role === 'platform' ? 'manual' : 'scan',
                    'temp_c' => $tempC,
                    'temp_ok' => $tempOkInt,
                    'qty_expected' => $qty,
                    'qty_actual' => $actual === $expected ? $qty : $qty,
                    'photo_count' => count($photos),
                    'payload_json' => [
                        'photos' => $photos,
                        'batchNo' => $batchNo,
                        'courier' => $courier,
                        'courierPhone' => $courierPhone,
                        'vehicle' => $vehicle,
                        'departAt' => $departAt,
                        'handoverSlipNo' => $slipNo,
                        'tempC' => $tempC,
                        'tempOk' => $tempOkInt,
                        'expectedCount' => $expected,
                        'actualCount' => $actual,
                        'countDiff' => $actual - $expected,
                        'remark' => $inputRemark,
                    ],
                    'idempotency_key' => $idem !== '' ? mb_substr($idem . ':' . $sn, 0, 64) : '',
                ]);
                $patch = [
                    'logistics_status' => 'handed',
                    'logistics_node' => 'handed_over',
                    'logistics_batch_no' => $batchNo,
                ];
                if ((int)$order['status'] === 0) $patch['status'] = 1; // 旧状态 0→1（交邮政=发货）
                if ((string)($order['logistics_no'] ?? '') === '' && $logisticsNo !== '') $patch['logistics_no'] = $logisticsNo;
                $this->syncOrder((int)$order['order_id'], $patch);
                $handedOrders[] = array_merge($order, [
                    'logistics_status' => 'handed',
                    'logistics_node' => 'handed_over',
                    'logistics_batch_no' => $batchNo,
                    'logistics_no' => $logisticsNo,
                ]);
            }
            $result = ['alreadyDone' => false, 'handover' => $handoverRes, 'orders' => $handedOrders];
        });

        if (!empty($result['alreadyDone'])) {
            $fresh = Db::name('msd_logistics_batch')->where('batch_no', $batchNo)->find() ?: $batch;
            return $this->handoverResult($fresh, true);
        }

        // 事务提交后：买家通知（order_delivery 订阅+站内；logistics_status 订阅兜底；失败不影响主流程）
        foreach (($result['orders'] ?? []) as $o) {
            try {
                $enriched = $this->enrichOrderForNotify($o);
                app()->make(LogisticsNotifyService::class)->orderDelivery((int)$o['uid'], (int)$o['order_id'], $enriched);
            } catch (\Throwable $e) {
            }
            try {
                $enriched = $this->enrichOrderForNotify($o);
                app()->make(LogisticsNotifyService::class)->logisticsStatus((int)$o['uid'], (int)$o['order_id'], '已交邮政，运输中', $enriched);
            } catch (\Throwable $e) {
            }
        }

        $handoverRes = $result['handover'] ?? [];
        return $this->handoverResult(
            Db::name('msd_logistics_batch')->where('batch_no', $batchNo)->find() ?: $batch,
            false
        ) + ['handover' => $handoverRes];
    }

    /**
     * 送达（B6 / flow-b）
     * @param string $orderSn 已由控制器从 qrContent 解析出的订单号
     * @param array $ctx ['input'=>请求体, 'operator'=>配送员操作员行, 'role'=>'courier']
     * @return array 出参见施工单 #12
     */
    public function onDelivered(string $orderSn, array $ctx = []): array
    {
        $config = app()->make(LogisticsConfigService::class);
        $input = is_array($ctx['input'] ?? null) ? $ctx['input'] : [];
        $orderSn = trim($orderSn !== '' ? $orderSn : (string)($input['orderSn'] ?? ''));
        if ($orderSn === '') {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '缺少 orderSn');
        }
        $order = Db::name('store_order')->where('order_sn', $orderSn)->find();
        if (!$order) {
            throw new LogisticsException(LogisticsErrorCode::ORDER_NOT_FOUND, '订单不存在：' . $orderSn, ['orderSn' => $orderSn]);
        }
        $actor = $this->actorOf($ctx);
        $role = $actor['role'] !== '' ? $actor['role'] : 'courier';
        $ls = (string)($order['logistics_status'] ?? '');

        // 幂等：已送达/已签收
        if (in_array($ls, ['delivered', 'signed', 'completed'], true)) {
            return $this->deliveredResult($order, true);
        }
        if (!in_array($ls, ['handed', 'delivering'], true)) {
            throw new LogisticsException(
                LogisticsErrorCode::NODE_OUT_OF_ORDER,
                '订单尚未交邮政，不能送达（当前：' . ($ls !== '' ? $ls : '未进入履约') . '）',
                ['orderSn' => $orderSn, 'currentStatus' => $ls, 'requiredStatus' => ['handed', 'delivering']]
            );
        }
        $batchNo = (string)($order['logistics_batch_no'] ?? '');
        $batch = $batchNo !== '' ? Db::name('msd_logistics_batch')->where('batch_no', $batchNo)->find() : null;
        if (!$batch) {
            throw new LogisticsException(
                LogisticsErrorCode::NODE_OUT_OF_ORDER,
                '订单未归属批次/未交邮政，不能送达',
                ['orderSn' => $orderSn, 'currentStatus' => $ls, 'requiredStatus' => 'handed']
            );
        }
        // 网点范围：courier 操作员站区与批次站区一致（非空时）
        if ($role === 'courier') {
            $opStation = trim((string)($ctx['operator']['station_code'] ?? ''));
            $bStation = trim((string)($batch['station_code'] ?? ''));
            if ($opStation !== '' && $bStation !== '' && $opStation !== $bStation) {
                throw new LogisticsException(LogisticsErrorCode::ROLE_DENIED, '无权配送其他站区订单', ['orderSn' => $orderSn]);
            }
        }

        // 照片必填
        $photos = LogisticsSupport::photos($input['photos'] ?? []);
        if (!$photos) {
            throw new LogisticsException(LogisticsErrorCode::DELIVER_PHOTO_REQUIRED, '送达照片必填（至少 1 张）', ['field' => 'photos']);
        }
        // 定位必填
        $loc = $input['location'] ?? null;
        if (is_string($loc)) {
            $decoded = json_decode($loc, true);
            $loc = is_array($decoded) ? $decoded : null;
        }
        if (!is_array($loc) && (isset($input['lat']) || isset($input['lng']))) {
            $loc = ['lat' => $input['lat'] ?? null, 'lng' => $input['lng'] ?? null];
        }
        $lat = is_array($loc) ? LogisticsSupport::floatOrNull($loc['lat'] ?? null) : null;
        $lng = is_array($loc) ? LogisticsSupport::floatOrNull($loc['lng'] ?? null) : null;
        if ($lat === null || $lng === null || $lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) {
            throw new LogisticsException(LogisticsErrorCode::DELIVER_LOCATION_REQUIRED, '送达定位必填且需为合法经纬度（location.lat / location.lng）', ['field' => 'location']);
        }

        // 业务时间：deliveredAt（端上时间，可省=now）；偏差 >5min 给 warnings
        $now = LogisticsSupport::now();
        $deliveredAtRaw = trim((string)($input['deliveredAt'] ?? ''));
        $deliveredAt = LogisticsSupport::parseDateTime($deliveredAtRaw, $now);
        $warnings = [];
        if ($deliveredAtRaw !== '') {
            $diff = abs(strtotime($deliveredAt) - strtotime($now));
            if ($diff > 300) {
                $warnings[] = '送达时间与服务器时间偏差超过 5 分钟，已按业务时间记录（reported_at=' . $now . '）';
            }
        }
        $deadline = LogisticsSupport::deadlineForBatch($batch);
        $onTime = !LogisticsSupport::isLate($deliveredAt, $deadline);
        $lateMinutes = 0;
        if (!$onTime) {
            $lateMinutes = max(1, (int)ceil((strtotime($deliveredAt) - strtotime($deadline)) / 60));
        }
        $zone = (string)($batch['temp_zone'] ?? 'frozen');
        $temperature = LogisticsSupport::floatOrNull($input['temperature'] ?? ($input['tempC'] ?? null));
        $tempOk = $temperature !== null ? ($config->tempOk($zone, $temperature) ? 1 : 0) : null;

        $receiverName = trim((string)($input['receiverName'] ?? '')) ?: (string)($order['real_name'] ?? '');
        $receiverPhone = trim((string)($input['receiverPhone'] ?? '')) ?: (string)($order['user_phone'] ?? '');
        $remark = trim((string)($input['remark'] ?? ''));
        $idem = $this->idempotencyKey($ctx);
        $tag = Db::name('msd_logistics_tag')->where('order_sn', $orderSn)->where('tag_seq', 0)->find() ?: [];
        $logisticsNo = (string)($order['logistics_no'] ?? '');
        if ($logisticsNo === '') $logisticsNo = (string)($tag['logistics_no'] ?? '');
        $tagNo = (string)($tag['tag_no'] ?? $orderSn);

        // 签收码：复用单据码，新 ts 重签（不落库；sign 用 verify 校验）
        $signQr = '';
        try {
            $signQr = app()->make(QrService::class)->orderCode($orderSn, $logisticsNo, time(), 2)['qrContent'];
        } catch (\Throwable $e) {
        }

        $result = [];
        Db::transaction(function () use ($orderSn, $batchNo, $tagNo, $logisticsNo, $deliveredAt, $now, $deadline, $onTime, $lateMinutes, $photos, $lat, $lng, $temperature, $tempOk, $zone, $receiverName, $receiverPhone, $remark, $signQr, $actor, $role, $idem, $order, &$result) {
            $locked = Db::name('store_order')->where('order_sn', $orderSn)->lock(true)->find();
            if (!$locked) {
                throw new LogisticsException(LogisticsErrorCode::ORDER_NOT_FOUND, '订单不存在：' . $orderSn, ['orderSn' => $orderSn]);
            }
            $ls2 = (string)($locked['logistics_status'] ?? '');
            if (in_array($ls2, ['delivered', 'signed', 'completed'], true)) {
                $result = ['alreadyDone' => true, 'order' => $locked];
                return;
            }
            if (!in_array($ls2, ['handed', 'delivering'], true)) {
                throw new LogisticsException(LogisticsErrorCode::NODE_OUT_OF_ORDER, '订单状态已变化，不能送达（当前：' . $ls2 . '）', ['orderSn' => $orderSn, 'currentStatus' => $ls2, 'requiredStatus' => ['handed', 'delivering']]);
            }
            $nodes = app()->make(LogisticsNodeRepository::class);
            $nodeRes = $nodes->add([
                'order_id' => (int)$locked['order_id'],
                'order_sn' => $orderSn,
                'logistics_no' => $logisticsNo,
                'batch_no' => $batchNo,
                'tag_no' => $tagNo,
                'node' => 'delivered',
                'node_seq' => 60,
                'op' => 'advance',
                'operator_uid' => $actor['uid'],
                'operator_no' => $actor['no'],
                'operator_name' => $actor['name'],
                'operator_role' => $role,
                'operator_org' => $actor['org'],
                'scanned_at' => $deliveredAt,
                'reported_at' => $now,
                'source' => 'scan',
                'temp_c' => $temperature,
                'temp_ok' => $tempOk,
                'location_lat' => $lat,
                'location_lng' => $lng,
                'photo_count' => count($photos),
                'payload_json' => [
                    'photos' => $photos,
                    'location' => ['lat' => $lat, 'lng' => $lng],
                    'temperature' => $temperature,
                    'tempOk' => $tempOk,
                    'receiverName' => $receiverName,
                    'receiverPhone' => $receiverPhone,
                    'deliveredAt' => $deliveredAt,
                    'deadline' => $deadline,
                    'onTime' => $onTime,
                    'lateMinutes' => $lateMinutes,
                    'signQr' => $signQr,
                    'remark' => $remark,
                ],
                'idempotency_key' => mb_substr($idem, 0, 64),
            ]);
            if (!empty($nodeRes['alreadyDone'])) {
                $result = ['alreadyDone' => true, 'order' => $locked, 'nodeId' => (int)$nodeRes['nodeId']];
                return;
            }
            $this->syncOrder((int)$locked['order_id'], [
                'logistics_status' => 'delivered',
                'logistics_node' => 'delivered',
            ]);

            $exceptions = [];
            $overdueNo = '';
            // 超时 → overdue 异常（settle_frozen=0 不冻结；不阻断送达/签收）
            if (!$onTime) {
                try {
                    $r = app()->make(LogisticsExceptionRepository::class)->create([
                        'order_sn' => $orderSn,
                        'order_id' => (int)$locked['order_id'],
                        'batch_no' => $batchNo,
                        'tag_no' => $tagNo,
                        'node' => 'delivered',
                        'type' => 'overdue',
                        'severity' => 1,
                        'description' => '送达超时：承诺 ' . $deadline . '，实际 ' . $deliveredAt . '，超时 ' . $lateMinutes . ' 分钟',
                        'evidence' => [
                            'deadline' => $deadline,
                            'deliveredAt' => $deliveredAt,
                            'lateMinutes' => $lateMinutes,
                            'location' => ['lat' => $lat, 'lng' => $lng],
                            'photos' => $photos,
                        ],
                        'reporter_uid' => $actor['uid'],
                        'reporter_no' => $actor['no'],
                        'reporter_role' => $role,
                        'responsible' => 'courier',
                        'settle_frozen' => 0,
                        'reported_at' => $now,
                    ]);
                    $overdueNo = (string)($r['exceptionNo'] ?? '');
                    if (empty($r['dup']) && !empty($r['exception'])) $exceptions[] = $r['exception'];
                } catch (\Throwable $e) {
                }
            }
            // 送达测温超标 → temp 异常（冻结；不阻断送达，后续可拒收/异常签收）
            if ($temperature !== null && $tempOk === 0) {
                try {
                    $r = app()->make(LogisticsExceptionRepository::class)->create([
                        'order_sn' => $orderSn,
                        'order_id' => (int)$locked['order_id'],
                        'batch_no' => $batchNo,
                        'tag_no' => $tagNo,
                        'node' => 'delivered',
                        'type' => 'temp',
                        'severity' => 2,
                        'description' => '送达测温超标：' . $temperature . '℃（' . LogisticsSupport::tempZoneText($zone) . '温区）',
                        'evidence' => ['tempC' => $temperature, 'tempZone' => $zone, 'photos' => $photos],
                        'reporter_uid' => $actor['uid'],
                        'reporter_no' => $actor['no'],
                        'reporter_role' => $role,
                        'responsible' => 'courier',
                        'settle_frozen' => 1,
                        'reported_at' => $now,
                    ]);
                    if (empty($r['dup']) && !empty($r['exception'])) $exceptions[] = $r['exception'];
                } catch (\Throwable $e) {
                }
            }
            $result = [
                'alreadyDone' => false,
                'nodeId' => (int)$nodeRes['nodeId'],
                'exceptions' => $exceptions,
                'overdueExceptionNo' => $overdueNo,
                'order' => $locked,
            ];
        });

        if (!empty($result['alreadyDone'])) {
            $fresh = Db::name('store_order')->where('order_sn', $orderSn)->find() ?: $order;
            return $this->deliveredResult($fresh, true);
        }

        // 事务后：异常节点/通知；买家送达通知
        foreach (($result['exceptions'] ?? []) as $exc) {
            try {
                $this->onException($orderSn, ['exception' => $exc, 'actor' => $actor, 'write_node' => true]);
            } catch (\Throwable $e) {
            }
        }
        try {
            app()->make(LogisticsNotifyService::class)->logisticsStatus((int)$order['uid'], (int)$order['order_id'], '已送达，请及时签收', $this->enrichOrderForNotify($order));
        } catch (\Throwable $e) {
        }

        $out = [
            'nodeId' => (int)($result['nodeId'] ?? 0),
            'orderSn' => $orderSn,
            'batchNo' => $batchNo,
            'deliveredAt' => $deliveredAt,
            'onTime' => $onTime,
            'lateMinutes' => $lateMinutes,
            'deadline' => $deadline,
            'signQr' => $signQr,
            'logisticsStatus' => 'delivered',
            'temperature' => $temperature,
            'tempOk' => $tempOk,
            'receiverName' => $receiverName,
            'receiverPhone' => $receiverPhone,
            'alreadyDone' => false,
            'warnings' => $warnings,
        ];
        $overdueNo = (string)($result['overdueExceptionNo'] ?? '');
        foreach (($result['exceptions'] ?? []) as $exc) {
            if (($exc['type'] ?? '') === 'overdue') $overdueNo = (string)($exc['exception_no'] ?? $overdueNo);
        }
        if ($overdueNo !== '') $out['overdueExceptionNo'] = $overdueNo;
        return $out;
    }

    /**
     * 签收（B6 / flow-b）：正常/异常签收；写 signed 节点 + 旧状态 1→2 + verify_time + logistics_signed_at
     * 复用 takeOrder 语义但不触发分润/结算/短信事件（不调用 takeOrder/takeAfter）。
     * @param string $orderSn 由控制器解析的订单号
     * @param array $ctx ['input'=>请求体, 'actor'=>['role'=>'buyer'|'platform','uid'=>int,'admin_id'=>int,'account'=>string,'operator'=>row|null]]
     * @return array 出参见施工单 #13
     */
    public function onSigned(string $orderSn, array $ctx = []): array
    {
        $input = is_array($ctx['input'] ?? null) ? $ctx['input'] : [];
        $orderSn = trim($orderSn !== '' ? $orderSn : (string)($input['orderSn'] ?? ''));
        if ($orderSn === '') {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '缺少订单标识（qrContent 或 orderSn）');
        }
        $order = Db::name('store_order')->where('order_sn', $orderSn)->find();
        if (!$order) {
            throw new LogisticsException(LogisticsErrorCode::ORDER_NOT_FOUND, '订单不存在：' . $orderSn, ['orderSn' => $orderSn]);
        }
        $actor = $this->actorOf($ctx);
        $role = $actor['role'] === 'platform' ? 'platform' : 'buyer';
        $uid = (int)($actor['uid'] ?? 0);
        if ($role === 'buyer' && (int)$order['uid'] !== $uid) {
            throw new LogisticsException(LogisticsErrorCode::SIGN_NOT_OWNER, '只能签收本人订单', ['orderSn' => $orderSn]);
        }
        $ls = (string)($order['logistics_status'] ?? '');
        // 已登记拒收异常 → 不可签收（拒收=不接收，走售后/退款；不写 signed、不置 status=2）
        $reject = Db::name('msd_logistics_exception')->where('order_sn', $orderSn)->where('type', 'reject')
            ->whereIn('status', [0, 1, 2])->order('exception_id', 'desc')->find();
        if ($reject && !in_array($ls, ['signed', 'completed'], true)) {
            throw new LogisticsException(
                LogisticsErrorCode::NODE_OUT_OF_ORDER,
                '订单已登记拒收异常，不能签收；请走售后/退款流程',
                ['orderSn' => $orderSn, 'exceptionNo' => (string)$reject['exception_no'], 'currentStatus' => $ls, 'requiredStatus' => 'delivered']
            );
        }
        // 幂等：已签收（含旧「确认收货」写 verify_time 无 signed 节点的 legacy 情形）
        if (in_array($ls, ['signed', 'completed'], true) || (in_array((int)$order['status'], [2, 3], true) && !empty($order['verify_time']))) {
            return $this->signedResult($order, true, $role);
        }
        if ($ls !== 'delivered') {
            throw new LogisticsException(
                LogisticsErrorCode::NODE_OUT_OF_ORDER,
                '订单尚未送达，不能签收（当前：' . ($ls !== '' ? $ls : '未进入履约') . '）',
                ['orderSn' => $orderSn, 'currentStatus' => $ls, 'requiredStatus' => 'delivered']
            );
        }

        $signType = strtolower(trim((string)($input['signType'] ?? 'confirm')));
        if ($signType === '') $signType = 'confirm';
        if (!in_array($signType, ['scan', 'confirm', 'exception'], true)) {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '签收方式不合法（scan/confirm/exception）');
        }
        $qrContent = trim((string)($input['qrContent'] ?? ''));
        if ($signType === 'scan' && $qrContent === '') {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '扫码签收必须提供 qrContent');
        }

        // 异常签收入参校验（拒收不走本接口）
        $excInput = is_array($input['exception'] ?? null) ? $input['exception'] : [];
        $excType = strtolower(trim((string)($excInput['type'] ?? '')));
        $excDesc = trim((string)($excInput['description'] ?? ($excInput['desc'] ?? '')));
        $evidence = is_array($excInput['evidence'] ?? null) ? $excInput['evidence'] : [];
        $topPhotos = LogisticsSupport::photos($input['photos'] ?? []);
        $signEvidencePhotos = array_values(array_unique(array_merge($topPhotos, LogisticsSupport::photos($evidence['photos'] ?? []))));
        if ($signType === 'exception') {
            if ($excType === 'reject') {
                throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '拒收不走签收接口；请调用 exception/create(type=reject) 登记拒收（不写 signed、不置 status=2）');
            }
            if (!in_array($excType, ['shortage', 'damaged', 'temp', 'wrong_item'], true)) {
                throw new LogisticsException(LogisticsErrorCode::SIGN_EXCEPTION_EVIDENCE_REQUIRED, '异常签收必须指定异常类型（shortage/damaged/temp/wrong_item）');
            }
            if ($excDesc === '') {
                throw new LogisticsException(LogisticsErrorCode::SIGN_EXCEPTION_EVIDENCE_REQUIRED, '异常签收必须填写异常描述（exception.description）');
            }
            if (!$signEvidencePhotos) {
                throw new LogisticsException(LogisticsErrorCode::SIGN_EXCEPTION_EVIDENCE_REQUIRED, '异常签收必须上传证据照片（photos 或 exception.evidence.photos）');
            }
            if ($excType === 'temp' && LogisticsSupport::floatOrNull($evidence['tempC'] ?? null) === null) {
                throw new LogisticsException(LogisticsErrorCode::SIGN_EXCEPTION_EVIDENCE_REQUIRED, '温控异常签收必须提供测温值（exception.evidence.tempC）');
            }
        }

        $config = app()->make(LogisticsConfigService::class);
        $windowHours = $config->afterSaleWindowHours();
        $now = LogisticsSupport::now();
        $signedAt = $now;
        $afterSaleDeadline = date('Y-m-d H:i:s', strtotime($signedAt) + $windowHours * 3600);
        $newStatus = ((int)($order['activity_type'] ?? 0) === 20) ? 3 : 2;
        $tag = Db::name('msd_logistics_tag')->where('order_sn', $orderSn)->where('tag_seq', 0)->find() ?: [];
        $tagNo = (string)($tag['tag_no'] ?? $orderSn);
        $logisticsNo = (string)($order['logistics_no'] ?? '');
        if ($logisticsNo === '') $logisticsNo = (string)($tag['logistics_no'] ?? '');
        $idem = $this->idempotencyKey($ctx);
        $remark = trim((string)($input['remark'] ?? ''));
        $signerName = (string)($order['real_name'] ?? '');

        $result = [];
        Db::transaction(function () use ($orderSn, $signType, $excType, $excDesc, $evidence, $signEvidencePhotos, $signedAt, $now, $windowHours, $afterSaleDeadline, $newStatus, $tagNo, $logisticsNo, $idem, $remark, $signerName, $actor, $role, $uid, &$result) {
            $locked = Db::name('store_order')->where('order_sn', $orderSn)->lock(true)->find();
            if (!$locked) {
                throw new LogisticsException(LogisticsErrorCode::ORDER_NOT_FOUND, '订单不存在：' . $orderSn, ['orderSn' => $orderSn]);
            }
            $ls2 = (string)($locked['logistics_status'] ?? '');
            if (in_array($ls2, ['signed', 'completed'], true) || (in_array((int)$locked['status'], [2, 3], true) && !empty($locked['verify_time']))) {
                $result = ['alreadyDone' => true, 'order' => $locked];
                return;
            }
            if ($ls2 !== 'delivered') {
                throw new LogisticsException(LogisticsErrorCode::NODE_OUT_OF_ORDER, '订单状态已变化，不能签收（当前：' . $ls2 . '）', ['orderSn' => $orderSn, 'currentStatus' => $ls2, 'requiredStatus' => 'delivered']);
            }
            $actorName = $role === 'buyer' ? ($signerName !== '' ? $signerName : '买家') : ($actor['name'] !== '' ? $actor['name'] : '平台代签');
            $nodes = app()->make(LogisticsNodeRepository::class);
            $nodeRes = $nodes->add([
                'order_id' => (int)$locked['order_id'],
                'order_sn' => $orderSn,
                'logistics_no' => $logisticsNo,
                'batch_no' => (string)($locked['logistics_batch_no'] ?? ''),
                'tag_no' => $tagNo,
                'node' => 'signed',
                'node_seq' => 70,
                'op' => 'advance',
                'operator_uid' => $uid,
                'operator_no' => $actor['no'],
                'operator_name' => mb_substr($actorName, 0, 50),
                'operator_role' => $role,
                'operator_org' => $actor['org'],
                'scanned_at' => $signedAt,
                'reported_at' => $now,
                'source' => $signType === 'scan' ? 'scan' : 'manual',
                'photo_count' => count($signEvidencePhotos),
                'payload_json' => [
                    'signType' => $signType,
                    'verifyTime' => $signedAt,
                    'orderStatus' => $newStatus,
                    'afterSale' => ['windowHours' => $windowHours, 'deadline' => $afterSaleDeadline],
                    'photos' => $signEvidencePhotos,
                    'signerName' => $signerName,
                    'exceptionType' => $signType === 'exception' ? $excType : null,
                    'remark' => $remark,
                ],
                'idempotency_key' => mb_substr($idem, 0, 64),
            ]);
            if (!empty($nodeRes['alreadyDone'])) {
                $result = ['alreadyDone' => true, 'order' => $locked, 'nodeId' => (int)$nodeRes['nodeId']];
                return;
            }
            // 订单快照：旧状态 1→2 + verify_time + logistics_signed_at + signed
            $this->syncOrder((int)$locked['order_id'], [
                'status' => $newStatus,
                'verify_time' => $signedAt,
                'logistics_signed_at' => $signedAt,
                'logistics_status' => 'signed',
                'logistics_node' => 'signed',
            ]);
            // 旧状态流水（等价 takeOrder 语义；不触发分润/结算/短信事件）
            try {
                $statusRepo = app()->make(\app\common\repositories\store\order\StoreOrderStatusRepository::class);
                $logRow = [
                    'order_id' => (int)$locked['order_id'],
                    'order_sn' => $orderSn,
                    'type' => $statusRepo::TYPE_ORDER,
                    'change_message' => $signType === 'exception' ? '已签收（异常签收）' : '已签收',
                    'change_type' => $statusRepo::ORDER_STATUS_TAKE,
                ];
                if ($role === 'buyer') $statusRepo->createUserLog((int)$locked['uid'], $logRow);
                else $statusRepo->createSysLog($logRow);
            } catch (\Throwable $e) {
            }
            // 异常签收：建异常单（冻结，售后 48h 从 verify_time 起算）
            $excRow = null;
            if ($signType === 'exception') {
                $ev = $evidence;
                $ev['photos'] = $signEvidencePhotos;
                if (isset($ev['qtyActual']) && $ev['qtyActual'] !== '') $ev['qtyActual'] = (int)$ev['qtyActual'];
                if (isset($ev['qtyExpected']) && $ev['qtyExpected'] !== '') $ev['qtyExpected'] = (int)$ev['qtyExpected'];
                if (!isset($ev['tempZone']) || $ev['tempZone'] === '') {
                    $b = Db::name('msd_logistics_batch')->where('batch_no', (string)($locked['logistics_batch_no'] ?? ''))->find();
                    $ev['tempZone'] = (string)($b['temp_zone'] ?? 'frozen');
                }
                try {
                    $r = app()->make(LogisticsExceptionRepository::class)->create([
                        'order_sn' => $orderSn,
                        'order_id' => (int)$locked['order_id'],
                        'batch_no' => (string)($locked['logistics_batch_no'] ?? ''),
                        'tag_no' => $tagNo,
                        'node' => 'signed',
                        'type' => $excType,
                        'severity' => $excType === 'temp' ? 2 : 1,
                        'description' => $excDesc,
                        'evidence' => $ev,
                        'reporter_uid' => $uid,
                        'reporter_no' => $actor['no'],
                        'reporter_role' => $role,
                        'responsible' => 'courier',
                        'settle_frozen' => 1,
                        'reported_at' => $signedAt,
                    ]);
                    $excRow = $r['exception'] ?? null;
                } catch (\Throwable $e) {
                    $result['exceptionError'] = $e->getMessage();
                }
            }
            $result = [
                'alreadyDone' => false,
                'nodeId' => (int)$nodeRes['nodeId'],
                'order' => $locked,
                'exception' => $excRow,
            ];
        });

        if (!empty($result['alreadyDone'])) {
            $fresh = Db::name('store_order')->where('order_sn', $orderSn)->find() ?: $order;
            return $this->signedResult($fresh, true, $role);
        }

        // 事务后：异常签收 → 写异常节点 + 通知；签收 → 买家/商户站内通知
        $excRow = $result['exception'] ?? null;
        if ($excRow) {
            try {
                $this->onException($orderSn, [
                    'exception' => $excRow,
                    'actor' => ['role' => $role, 'uid' => $uid, 'operator_no' => $actor['no'], 'name' => $actor['name'], 'org' => $actor['org']],
                    'write_node' => true,
                ]);
            } catch (\Throwable $e) {
            }
        }
        try {
            $freshOrder = Db::name('store_order')->where('order_sn', $orderSn)->find() ?: $order;
            $merchantUid = LogisticsSupport::merchantOwnerUid((int)$freshOrder['mer_id']);
            app()->make(LogisticsNotifyService::class)->signed(
                (int)$freshOrder['uid'],
                $merchantUid,
                (int)$freshOrder['mer_id'],
                $this->enrichOrderForNotify($freshOrder)
            );
        } catch (\Throwable $e) {
        }

        return [
            'nodeId' => (int)($result['nodeId'] ?? 0),
            'orderSn' => $orderSn,
            'signedAt' => $signedAt,
            'afterSale' => ['windowHours' => $windowHours, 'deadline' => $afterSaleDeadline, 'canApply' => true],
            'orderStatus' => $newStatus,
            'verifyTime' => $signedAt,
            'logisticsStatus' => 'signed',
            'signType' => $signType,
            'alreadyDone' => false,
            'exception' => $excRow ? $this->formatExceptionBrief($excRow) : null,
            'legacySigned' => false,
        ];
    }

    /**
     * 异常节点/通知（B7 / flow-b）：对已落库的异常单写 node(op=abnormal,node=exception) + 通知（买家/商户站内 + 平台异常工作台留痕）
     * @param string $orderSn 订单号；批次级异常传 ''（只通知/留痕，不写节点）
     * @param array $ctx ['exception'=>异常行, 'actor'=>['role','uid','operator_no','name','org'], 'write_node'=>bool]
     * @return array{ok:bool,nodeId:int,exceptionNo:string,notified:array}
     */
    public function onException(string $orderSn, array $ctx = []): array
    {
        $exc = $ctx['exception'] ?? null;
        if (is_string($exc) && $exc !== '') {
            $exc = Db::name('msd_logistics_exception')->where('exception_no', $exc)->find() ?: null;
        }
        if (!$exc && !empty($ctx['exception_no'])) {
            $exc = Db::name('msd_logistics_exception')->where('exception_no', (string)$ctx['exception_no'])->find() ?: null;
        }
        if (!$exc) return ['ok' => false, 'reason' => 'no_exception', 'nodeId' => 0, 'exceptionNo' => '', 'notified' => []];
        $orderSn = $orderSn !== '' ? $orderSn : (string)($exc['order_sn'] ?? '');
        $actor = $this->actorOf($ctx);
        $writeNode = $ctx['write_node'] ?? true;
        $nodeId = 0;
        if ($writeNode && $orderSn !== '') {
            $order = Db::name('store_order')->where('order_sn', $orderSn)->find() ?: null;
            $evidence = json_decode((string)($exc['evidence_json'] ?? ''), true);
            if (!is_array($evidence)) $evidence = [];
            $photos = LogisticsSupport::photos($evidence['photos'] ?? []);
            $payload = [
                'exceptionNo' => (string)($exc['exception_no'] ?? ''),
                'type' => (string)($exc['type'] ?? ''),
                'typeText' => (string)($exc['type_text'] ?? ''),
                'severity' => (int)($exc['severity'] ?? 1),
                'description' => (string)($exc['description'] ?? ''),
                'occurredNode' => (string)($exc['node'] ?? ''),
                'preStatus' => (string)($order['logistics_status'] ?? ''),
                'photos' => $photos,
                'tempC' => $evidence['tempC'] ?? null,
                'qtyExpected' => $evidence['qtyExpected'] ?? null,
                'qtyActual' => $evidence['qtyActual'] ?? null,
                'reportedAt' => (string)($exc['reported_at'] ?? ''),
            ];
            try {
                $res = app()->make(LogisticsNodeRepository::class)->add([
                    'order_id' => (int)($exc['order_id'] ?? ($order['order_id'] ?? 0)),
                    'order_sn' => $orderSn,
                    'logistics_no' => (string)($exc['logistics_no'] ?? ($order['logistics_no'] ?? '')),
                    'batch_no' => (string)($exc['batch_no'] ?? ''),
                    'tag_no' => (string)($exc['tag_no'] ?? ''),
                    'node' => 'exception',
                    'node_seq' => 90,
                    'op' => 'abnormal',
                    'operator_uid' => $actor['uid'],
                    'operator_no' => $actor['no'],
                    'operator_name' => $actor['name'],
                    'operator_role' => $actor['role'],
                    'operator_org' => $actor['org'],
                    'scanned_at' => (string)(($exc['reported_at'] ?? '') !== '' ? $exc['reported_at'] : LogisticsSupport::now()),
                    'reported_at' => LogisticsSupport::now(),
                    'source' => 'manual',
                    'photo_count' => count($photos),
                    'payload_json' => $payload,
                ]);
                $nodeId = (int)($res['nodeId'] ?? 0);
            } catch (\Throwable $e) {
                // 节点失败不影响异常单/通知
            }
        }
        $notified = $this->notifyException($exc, $orderSn);
        return [
            'ok' => true,
            'nodeId' => $nodeId,
            'exceptionNo' => (string)($exc['exception_no'] ?? ''),
            'notified' => $notified,
        ];
    }

    /** 异常处置/结案后写 node(op=resolve,node=exception)（B7 / flow-b） */
    public function onExceptionResolved(string $orderSn, array $ctx = []): array
    {
        $exc = $ctx['exception'] ?? null;
        if (is_string($exc) && $exc !== '') {
            $exc = Db::name('msd_logistics_exception')->where('exception_no', $exc)->find() ?: null;
        }
        if (!$exc) return ['ok' => false, 'nodeId' => 0];
        $orderSn = $orderSn !== '' ? $orderSn : (string)($exc['order_sn'] ?? '');
        if ($orderSn === '') return ['ok' => false, 'nodeId' => 0, 'reason' => 'batch_level'];
        $actor = $this->actorOf($ctx);
        $order = Db::name('store_order')->where('order_sn', $orderSn)->find() ?: null;
        $nodeId = 0;
        try {
            $res = app()->make(LogisticsNodeRepository::class)->add([
                'order_id' => (int)($exc['order_id'] ?? ($order['order_id'] ?? 0)),
                'order_sn' => $orderSn,
                'logistics_no' => (string)($exc['logistics_no'] ?? ($order['logistics_no'] ?? '')),
                'batch_no' => (string)($exc['batch_no'] ?? ''),
                'tag_no' => (string)($exc['tag_no'] ?? ''),
                'node' => 'exception',
                'node_seq' => 90,
                'op' => 'resolve',
                'operator_uid' => $actor['uid'],
                'operator_no' => $actor['no'],
                'operator_name' => $actor['name'],
                'operator_role' => $actor['role'],
                'operator_org' => $actor['org'],
                'scanned_at' => LogisticsSupport::now(),
                'reported_at' => LogisticsSupport::now(),
                'source' => 'manual',
                'photo_count' => 0,
                'payload_json' => [
                    'exceptionNo' => (string)($exc['exception_no'] ?? ''),
                    'type' => (string)($exc['type'] ?? ''),
                    'typeText' => (string)($exc['type_text'] ?? ''),
                    'status' => (int)($exc['status'] ?? 0),
                    'statusText' => LogisticsSupport::exceptionStatusText((int)($exc['status'] ?? 0)),
                    'resolution' => (string)($exc['resolution_type'] ?? ''),
                    'responsible' => (string)($exc['responsible'] ?? ''),
                    'settleFrozen' => (int)($exc['settle_frozen'] ?? 0),
                    'unfreezeAt' => $exc['unfreeze_at'] ?? null,
                    'preStatus' => (string)($order['logistics_status'] ?? ''),
                ],
            ]);
            $nodeId = (int)($res['nodeId'] ?? 0);
        } catch (\Throwable $e) {
        }
        return ['ok' => true, 'nodeId' => $nodeId, 'exceptionNo' => (string)($exc['exception_no'] ?? '')];
    }

    // ==================================================================
    // flow-b 内部辅助
    // ==================================================================

    /** 统一解析操作人（operator / admin / actor） */
    protected function actorOf(array $ctx): array
    {
        $role = (string)($ctx['role'] ?? '');
        $operator = is_array($ctx['operator'] ?? null) ? $ctx['operator'] : [];
        if ($operator) {
            return [
                'role' => (string)($operator['role'] ?? ($role !== '' ? $role : 'warehouse')),
                'uid' => (int)($operator['uid'] ?? 0),
                'no' => (string)($operator['operator_no'] ?? ''),
                'name' => (string)($operator['name'] ?? ''),
                'org' => (string)($operator['org'] ?? ($operator['route_line'] ?? '')),
            ];
        }
        $admin = is_array($ctx['admin'] ?? null) ? $ctx['admin'] : [];
        if ($admin) {
            $account = (string)($admin['account'] ?? '');
            return [
                'role' => $role !== '' ? $role : 'platform',
                'uid' => (int)($admin['admin_id'] ?? 0),
                'no' => $account,
                'name' => $account !== '' ? $account : '平台运营',
                'org' => '平台运营',
            ];
        }
        $actor = is_array($ctx['actor'] ?? null) ? $ctx['actor'] : [];
        if ($actor) {
            $op = is_array($actor['operator'] ?? null) ? $actor['operator'] : [];
            if ($op) {
                return [
                    'role' => (string)($op['role'] ?? ($role !== '' ? $role : 'warehouse')),
                    'uid' => (int)($op['uid'] ?? 0),
                    'no' => (string)($op['operator_no'] ?? ''),
                    'name' => (string)($op['name'] ?? ''),
                    'org' => (string)($op['org'] ?? ($op['route_line'] ?? '')),
                ];
            }
            $uid = (int)($actor['uid'] ?? ($actor['admin_id'] ?? 0));
            return [
                'role' => (string)($actor['role'] ?? ($role !== '' ? $role : 'buyer')),
                'uid' => $uid,
                'no' => (string)($actor['operator_no'] ?? ($actor['account'] ?? '')),
                'name' => (string)($actor['name'] ?? ($actor['account'] ?? ($actor['operator_no'] ?? ''))),
                'org' => (string)($actor['org'] ?? ''),
            ];
        }
        return ['role' => $role !== '' ? $role : 'system', 'uid' => 0, 'no' => '', 'name' => 'system', 'org' => ''];
    }

    /** 幂等键（X-Idempotency-Key / body.idempotencyKey） */
    protected function idempotencyKey(array $ctx): string
    {
        $input = is_array($ctx['input'] ?? null) ? $ctx['input'] : [];
        $key = trim((string)($input['idempotencyKey'] ?? ($input['idempotency_key'] ?? '')));
        if ($key === '') {
            try {
                $key = trim((string)app('request')->header('x-idempotency-key', ''));
            } catch (\Throwable $e) {
                $key = '';
            }
        }
        return mb_substr($key, 0, 64);
    }

    /** 订单补充字段（供通知模板取数） */
    protected function enrichOrderForNotify(array $order): array
    {
        return array_merge($order, [
            'qty' => (int)($order['total_num'] ?? 0),
            'receiver_name' => (string)($order['real_name'] ?? ''),
            'receiver_address' => (string)($order['user_address'] ?? ''),
            'name' => (string)($order['real_name'] ?? ''),
            'address' => (string)($order['user_address'] ?? ''),
        ]);
    }

    /** 批次级未结案 shortage 异常（交邮政件数差异放行依据） */
    protected function hasOpenShortageForBatch(string $batchNo): ?array
    {
        $row = Db::name('msd_logistics_exception')
            ->where('batch_no', $batchNo)
            ->where('type', 'shortage')
            ->whereIn('status', [0, 1, 2])
            ->order('exception_id', 'desc')->find();
        return $row ?: null;
    }

    /** 交邮政出参标准化 */
    protected function handoverResult(array $batch, bool $alreadyDone = false): array
    {
        return [
            'batchNo' => (string)($batch['batch_no'] ?? ''),
            'status' => (string)($batch['status'] ?? ''),
            'handoverAt' => $batch['handover_at'] ?? null,
            'departAt' => $batch['depart_at'] ?? null,
            'handoverTempC' => isset($batch['handover_temp_c']) && $batch['handover_temp_c'] !== null ? (float)$batch['handover_temp_c'] : null,
            'handoverTempOk' => isset($batch['handover_temp_ok']) && $batch['handover_temp_ok'] !== null ? (int)$batch['handover_temp_ok'] : null,
            'orderCount' => (int)($batch['order_count'] ?? 0),
            'pieceCount' => (int)($batch['piece_count'] ?? 0),
            'courier' => (string)($batch['courier'] ?? ''),
            'vehicle' => (string)($batch['vehicle'] ?? ''),
            'postalCostTotal' => (float)($batch['postal_cost_total'] ?? 0),
            'userPaidTotal' => (float)($batch['user_paid_total'] ?? 0),
            'gapTotal' => (float)($batch['gap_total'] ?? 0),
            'alreadyDone' => $alreadyDone,
        ];
    }

    /** 送达出参（幂等返回首次结果） */
    protected function deliveredResult(array $order, bool $alreadyDone = true): array
    {
        $orderSn = (string)$order['order_sn'];
        $node = Db::name('msd_logistics_node')->where('order_sn', $orderSn)->where('node', 'delivered')->where('op', 'advance')->find();
        $payload = $node ? (json_decode((string)$node['payload_json'], true) ?: []) : [];
        $batchNo = (string)($order['logistics_batch_no'] ?? '');
        $batch = $batchNo !== '' ? Db::name('msd_logistics_batch')->where('batch_no', $batchNo)->find() : null;
        $deadline = $payload['deadline'] ?? ($batch ? LogisticsSupport::deadlineForBatch($batch) : null);
        $deliveredAt = (string)($node['scanned_at'] ?? ($order['logistics_updated_at'] ?? ''));
        $signQr = (string)($payload['signQr'] ?? '');
        if ($signQr === '' && !empty($order['logistics_no'])) {
            try {
                $signQr = app()->make(QrService::class)->orderCode($orderSn, (string)$order['logistics_no'], time(), 2)['qrContent'];
            } catch (\Throwable $e) {
            }
        }
        $overdue = Db::name('msd_logistics_exception')->where('order_sn', $orderSn)->where('type', 'overdue')
            ->whereIn('status', [0, 1, 2])->order('exception_id', 'desc')->find();
        $out = [
            'nodeId' => (int)($node['node_id'] ?? 0),
            'orderSn' => $orderSn,
            'batchNo' => $batchNo,
            'deliveredAt' => $deliveredAt,
            'onTime' => array_key_exists('onTime', $payload) ? (bool)$payload['onTime'] : true,
            'lateMinutes' => (int)($payload['lateMinutes'] ?? 0),
            'deadline' => $deadline,
            'signQr' => $signQr,
            'logisticsStatus' => (string)($order['logistics_status'] ?? ''),
            'alreadyDone' => $alreadyDone,
            'warnings' => [],
        ];
        if ($overdue) $out['overdueExceptionNo'] = (string)$overdue['exception_no'];
        return $out;
    }

    /** 签收出参（幂等返回首次结果；legacy=有 verify_time 无 signed 节点） */
    protected function signedResult(array $order, bool $alreadyDone = true, string $role = 'buyer'): array
    {
        $orderSn = (string)$order['order_sn'];
        $node = Db::name('msd_logistics_node')->where('order_sn', $orderSn)->where('node', 'signed')->where('op', 'advance')->find();
        $payload = $node ? (json_decode((string)$node['payload_json'], true) ?: []) : [];
        $verify = (string)($order['verify_time'] ?? '');
        $signedAt = $node ? (string)$node['scanned_at'] : ($verify !== '' ? $verify : LogisticsSupport::now());
        $windowHours = 48;
        try {
            $windowHours = app()->make(LogisticsConfigService::class)->afterSaleWindowHours();
        } catch (\Throwable $e) {
        }
        $deadline = $verify !== '' ? date('Y-m-d H:i:s', strtotime($verify) + $windowHours * 3600) : ($payload['afterSale']['deadline'] ?? null);
        $canApply = $deadline !== null && time() < strtotime($deadline) && in_array((int)$order['status'], [2, 3], true);
        $exc = Db::name('msd_logistics_exception')->where('order_sn', $orderSn)
            ->whereIn('type', ['shortage', 'damaged', 'temp', 'wrong_item'])
            ->where('node', 'signed')->order('exception_id', 'desc')->find();
        return [
            'nodeId' => (int)($node['node_id'] ?? 0),
            'orderSn' => $orderSn,
            'signedAt' => $signedAt,
            'afterSale' => ['windowHours' => $windowHours, 'deadline' => $deadline, 'canApply' => $canApply],
            'orderStatus' => (int)$order['status'],
            'verifyTime' => $verify,
            'logisticsStatus' => (string)($order['logistics_status'] ?? ''),
            'signType' => (string)($payload['signType'] ?? 'confirm'),
            'alreadyDone' => $alreadyDone,
            'exception' => $exc ? $this->formatExceptionBrief($exc) : null,
            'legacySigned' => empty($node) && $verify !== '',
        ];
    }

    /** 异常信息简版（sign 出参用） */
    protected function formatExceptionBrief(array $exc): array
    {
        $status = (int)($exc['status'] ?? 0);
        return [
            'exceptionId' => (int)($exc['exception_id'] ?? 0),
            'exceptionNo' => (string)($exc['exception_no'] ?? ''),
            'type' => (string)($exc['type'] ?? ''),
            'typeText' => (string)($exc['type_text'] ?? LogisticsSupport::exceptionTypeText((string)($exc['type'] ?? ''))),
            'status' => $status,
            'statusText' => LogisticsSupport::exceptionStatusText($status),
            'settleFrozen' => (int)($exc['settle_frozen'] ?? 0),
            'responsible' => (string)($exc['responsible'] ?? 'unknown'),
        ];
    }

    /**
     * 异常通知：买家+商户站内（必达，失败不影响主流程）+ 平台异常工作台留痕（notify_log）
     * @return array{inAppCount:int,recipients:int}
     */
    protected function notifyException(array $exc, string $orderSn = ''): array
    {
        $typeText = (string)($exc['type_text'] ?? LogisticsSupport::exceptionTypeText((string)($exc['type'] ?? '')));
        $sn = (string)($exc['order_sn'] ?? $orderSn);
        $row = [
            'exception_no' => (string)($exc['exception_no'] ?? ''),
            'type_text' => $typeText,
            'order_sn' => $sn,
            'description' => (string)($exc['description'] ?? ''),
        ];
        $uids = [];
        if ($sn !== '') {
            $order = Db::name('store_order')->where('order_sn', $sn)->find() ?: null;
            if ($order) {
                if ((int)$order['uid'] > 0) $uids[] = (int)$order['uid'];
                $mu = LogisticsSupport::merchantOwnerUid((int)$order['mer_id']);
                if ($mu > 0) $uids[] = $mu;
            }
        } else {
            $batchNo = (string)($exc['batch_no'] ?? '');
            if ($batchNo !== '') {
                $merIds = Db::name('msd_logistics_tag')->where('batch_no', $batchNo)->where('tag_seq', 0)->column('mer_id');
                foreach (array_unique(array_map('intval', $merIds)) as $mid) {
                    $mu = LogisticsSupport::merchantOwnerUid($mid);
                    if ($mu > 0) $uids[] = $mu;
                }
            }
        }
        $uids = array_values(array_unique(array_filter($uids)));
        $res = ['inAppCount' => 0, 'recipients' => count($uids)];
        if ($uids) {
            try {
                $res = app()->make(LogisticsNotifyService::class)->exception($uids, $row);
            } catch (\Throwable $e) {
            }
        }
        // 平台异常工作台留痕（平台运营无 C 端 uid：写 notify_log 作为站内工作台投递记录）
        try {
            app()->make(NotifyConfigRepository::class)->log([
                'notify_key' => 'exception',
                'uid' => 0,
                'biz_id' => $row['exception_no'],
                'result' => 'platform_workbench',
                'remark' => mb_substr('异常工作台：' . $typeText . ' ' . $sn . ' ' . $row['description'], 0, 255),
            ]);
        } catch (\Throwable $e) {
        }
        return $res;
    }
}
