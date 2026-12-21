<?php
// +----------------------------------------------------------------------
// | 每食达 B3：仓/履约操作服务（收货 / 分拣 / 批次 / 批次状态推进）
// | OWNER: b3-be-flow-a
// | 路由：POST /api/meishida/logistics/receive|sort|batch/create
// |       GET  /api/meishida/logistics/batch/list|batch/detail
// |       POST /sys/meishida/logistics/batch/create|batch/status
// | 口径：
// |   * receive：码验签 + 标签库一致性；前态 printed；测温必填；温控超标 422+temp 异常（不写节点）；
// |     少件 422+shortage 异常（不写节点）；重复扫 200 alreadyDone；写 node(wh_received)+tag 首扫+订单快照。
// |   * sort：前态 received；批次存在且未 locked；站区必填；复核人必填（可配）；温区一致；
// |     写 node(sorted)+tag.batch_no+订单快照；刷新批次计数；assembled 收口并生成批次码。
// |   * batch/create：P0 仅 morning；同日期+档+站+温区未完结唯一；batchNo=PB+yyyyMMdd+2位。
// |   * batch/detail：成本/缺口字段仅 warehouse/platform 返回（courier 不返回）。
// |   * batch/status（/sys 平台）：handed→delivering→done/exception。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\logistics;

use app\common\repositories\meishida\LogisticsBatchRepository;
use app\common\repositories\meishida\LogisticsExceptionRepository;
use app\common\repositories\meishida\LogisticsNodeRepository;
use app\common\repositories\meishida\LogisticsTagRepository;
use think\facade\Db;

class LogisticsWarehouseService
{
    const TEMP_ZONES = ['frozen', 'chill', 'ambient'];
    const BATCH_STATUSES = ['draft', 'sorting', 'assembled', 'handed', 'delivering', 'done', 'exception'];

    /** @var QrService */
    protected $qr;
    /** @var LogisticsConfigService */
    protected $config;
    /** @var LogisticsNodeRepository */
    protected $nodes;
    /** @var LogisticsTagRepository */
    protected $tags;
    /** @var LogisticsBatchRepository */
    protected $batches;
    /** @var LogisticsStateService */
    protected $state;
    /** @var LogisticsExceptionRepository */
    protected $exceptions;
    /** @var LogisticsNotifyService */
    protected $notify;
    /** @var LogisticsLockService */
    protected $locks;

    public function __construct(
        ?QrService $qr = null,
        ?LogisticsConfigService $config = null,
        ?LogisticsNodeRepository $nodes = null,
        ?LogisticsTagRepository $tags = null,
        ?LogisticsBatchRepository $batches = null,
        ?LogisticsStateService $state = null,
        ?LogisticsExceptionRepository $exceptions = null,
        ?LogisticsNotifyService $notify = null,
        ?LogisticsLockService $locks = null
    ) {
        $this->qr = $qr ?: app()->make(QrService::class);
        $this->config = $config ?: app()->make(LogisticsConfigService::class);
        $this->nodes = $nodes ?: app()->make(LogisticsNodeRepository::class);
        $this->tags = $tags ?: app()->make(LogisticsTagRepository::class);
        $this->batches = $batches ?: app()->make(LogisticsBatchRepository::class);
        $this->state = $state ?: app()->make(LogisticsStateService::class);
        $this->exceptions = $exceptions ?: app()->make(LogisticsExceptionRepository::class);
        $this->notify = $notify ?: app()->make(LogisticsNotifyService::class);
        $this->locks = $locks ?: app()->make(LogisticsLockService::class);
    }

    // ==================================================================
    // B4-1 收货扫码
    // ==================================================================

    /**
     * 冷库扫码收货
     * @param array $payload {qrContent,tempC,receivedQty?,expectedQty?,photos?:[],receiveType?}
     * @param array $operator 操作员行（LogisticsAuthService::operator 返回）
     * @param array $ctx ['idempotencyKey','appVersion','station_code']
     */
    public function receive(array $payload, array $operator, array $ctx = []): array
    {
        $this->config->requireEnabled();
        $actorRole = (string)($operator['role'] ?? '');
        if ($actorRole !== 'warehouse') {
            throw new LogisticsException(LogisticsErrorCode::ROLE_DENIED, '仅冷库操作员可收货（当前角色：' . $actorRole . '）');
        }
        $qrContent = trim((string)($payload['qrContent'] ?? ''));
        if ($qrContent === '') {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '缺少二维码内容 qrContent');
        }
        // 测温必填（numeric）
        $tempRaw = $payload['tempC'] ?? null;
        if ($tempRaw === null || $tempRaw === '' || !is_numeric($tempRaw)) {
            throw new LogisticsException(LogisticsErrorCode::LOGISTICS_TEMP_REQUIRED, '收货测温必填：请填写测温值 tempC（℃）');
        }
        $tempC = round((float)$tempRaw, 2);
        $receivedRaw = $payload['receivedQty'] ?? null;
        if ($receivedRaw !== null && $receivedRaw !== '' && !is_numeric($receivedRaw)) {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '实收件数 receivedQty 必须为整数');
        }
        $receiveType = (string)($payload['receiveType'] ?? 'scan');
        if (!in_array($receiveType, ['scan', 'manual'], true)) $receiveType = 'scan';
        $photos = $this->normalizePhotos($payload['photos'] ?? []);

        // 1) 码层校验：格式 → 签名 → 有效期（QrService::verify）
        $info = $this->qr->verify($qrContent);
        if (!in_array($info['type'], ['order', 'tag'], true)) {
            throw new LogisticsException(LogisticsErrorCode::QR_INVALID, '二维码类型不匹配：收货请扫订单标签码（勿扫批次码）', ['type' => $info['type']]);
        }
        // 2) 标签库一致性（防补打旧码/复制码/未登记码）
        $tag = $this->tags->findByNo((string)$info['bizId']);
        if (!$tag) {
            // 未打单收货：订单存在且未打单 → NODE_OUT_OF_ORDER(409)；否则 TAG_NOT_FOUND
            if ($info['type'] === 'order') {
                $maybeOrder = Db::name('store_order')->where('order_sn', (string)$info['bizId'])->find();
                if ($maybeOrder) {
                    $ls0 = (string)$maybeOrder['logistics_status'];
                    if ($ls0 === '' || $ls0 === 'wait_print') {
                        throw new LogisticsException(LogisticsErrorCode::NODE_OUT_OF_ORDER, '订单尚未打单，不能收货', [
                            'orderSn' => (string)$maybeOrder['order_sn'],
                            'currentStatus' => $ls0,
                            'requiredStatus' => 'printed',
                            'nodeOrder' => 'order_printed',
                        ]);
                    }
                }
            }
            throw new LogisticsException(LogisticsErrorCode::TAG_NOT_FOUND, '标签未登记（订单尚未打单）');
        }
        if ((string)$tag['status'] === 'void') {
            throw new LogisticsException(LogisticsErrorCode::LOGISTICS_QR_REPLACED, '标签已作废，请使用最新标签', ['orderSn' => (string)$tag['order_sn']]);
        }
        if ((string)$tag['qr_payload'] !== '' && (string)$tag['qr_payload'] !== $qrContent) {
            throw new LogisticsException(LogisticsErrorCode::LOGISTICS_QR_REPLACED, '标签已补打，请使用最新标签', ['orderSn' => (string)$tag['order_sn']]);
        }
        if ((string)$info['logisticsNo'] !== '' && (string)$tag['logistics_no'] !== '' && (string)$tag['logistics_no'] !== (string)$info['logisticsNo']) {
            throw new LogisticsException(LogisticsErrorCode::LOGISTICS_QR_REPLACED, '二维码物流单号与标签不一致，请使用最新标签', ['orderSn' => (string)$tag['order_sn']]);
        }
        // 2.5) 并发串行化（T1 F-01）：同订单收货只允许一个进入临界区；
        //      后到者等待后命中已有 wh_received 节点 → 200 alreadyDone:true（同 nodeId + 首次数据），绝不 503。
        //      并发安全兜底还有：NodeRepository::add() 的 1062 当前读 catch + 事务后 alreadyDone 回读。
        $orderSn = (string)$tag['order_sn'];
        $lockHandle = $this->locks->acquire(['rcv:order:' . $orderSn], 20, 9000);
        try {
        $order = Db::name('store_order')->where('order_sn', $orderSn)->find();
        if (!$order) {
            throw new LogisticsException(LogisticsErrorCode::ORDER_NOT_FOUND, '订单不存在', ['orderSn' => $orderSn]);
        }

        // 3) 重复扫幂等：wh_received 已存在 → 返回首次结果
        $existing = $this->nodes->findByOrderNode($orderSn, 'wh_received');
        if ($existing) {
            return $this->receiveAlreadyDone($existing, $order);
        }

        // 4) 前态：必须已打单（printed）
        $cur = (string)$order['logistics_status'];
        $required = 'printed';
        if ($cur !== $required) {
            throw new LogisticsException(LogisticsErrorCode::NODE_OUT_OF_ORDER, $this->outOfOrderMessage($cur, $required, '收货'), [
                'orderSn' => $orderSn,
                'currentStatus' => $cur,
                'requiredStatus' => $required,
                'nodeOrder' => 'order_printed',
            ]);
        }

        // 5) 件数与测温
        $pieces = max(1, (int)$tag['qty']);
        $receivedQty = ($receivedRaw === null || $receivedRaw === '') ? $pieces : (int)$receivedRaw;
        if ($receivedQty <= 0) {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '实收件数 receivedQty 必须大于 0');
        }
        $tempZone = (string)($tag['temp_zone'] ?: 'frozen');
        $tempOk = $this->config->tempOk($tempZone, $tempC);
        $threshold = $this->tempThresholdText($tempZone);
        $now = date('Y-m-d H:i:s');
        $opForNode = $this->operatorForNode(['role' => 'warehouse', 'operator' => $operator]);
        $reporterNo = $opForNode['no'];
        $batchNo = (string)($order['logistics_batch_no'] ?? '');

        // 6) 温控超标：422 + 强制异常单（不写 wh_received；订单快照不变）
        if (!$tempOk) {
            $exc = $this->createException([
                'order_id' => (int)$order['order_id'],
                'order_sn' => $orderSn,
                'logistics_no' => (string)($tag['logistics_no'] ?: ($order['logistics_no'] ?? '')),
                'batch_no' => $batchNo,
                'tag_no' => (string)$tag['tag_no'],
                'node' => 'wh_received',
                'type' => 'temp',
                'severity' => 2,
                'description' => '收货测温超标：' . $tempC . '℃（温区 ' . $tempZone . '，标准 ' . $threshold . '），不予接收',
                'evidence' => [
                    'tempC' => $tempC,
                    'tempZone' => $tempZone,
                    'threshold' => $threshold,
                    'photos' => $photos,
                    'qtyExpected' => $pieces,
                    'qtyActual' => $receivedQty,
                ],
                'reporter_uid' => (int)($opForNode['uid'] ?? 0),
                'reporter_no' => $reporterNo,
                'reporter_role' => 'warehouse',
                'responsible' => 'merchant',
                'settle_frozen' => 1,
                'reported_at' => $now,
            ]);
            throw new LogisticsException(LogisticsErrorCode::LOGISTICS_TEMP_ABNORMAL, '收货测温超标（' . $tempC . '℃，' . $tempZone . ' 标准 ' . $threshold . '），不予接收，已登记温控异常', [
                'orderSn' => $orderSn,
                'tempC' => $tempC,
                'tempOk' => 0,
                'tempZone' => $tempZone,
                'threshold' => $threshold,
                'exceptionNo' => (string)($exc['exceptionNo'] ?? ''),
                'exceptionId' => (int)($exc['exceptionId'] ?? 0),
                'reject' => true,
                'nodeWritten' => false,
            ]);
        }

        // 7) 少件：422 + shortage 异常（不写 wh_received）
        if ($receivedQty < $pieces) {
            $diff = $pieces - $receivedQty;
            $exc = $this->createException([
                'order_id' => (int)$order['order_id'],
                'order_sn' => $orderSn,
                'logistics_no' => (string)($tag['logistics_no'] ?: ($order['logistics_no'] ?? '')),
                'batch_no' => $batchNo,
                'tag_no' => (string)$tag['tag_no'],
                'node' => 'wh_received',
                'type' => 'shortage',
                'severity' => 2,
                'description' => '收货少件：应收 ' . $pieces . ' 件，实收 ' . $receivedQty . ' 件，差 ' . $diff . ' 件',
                'evidence' => [
                    'qtyExpected' => $pieces,
                    'qtyActual' => $receivedQty,
                    'diffQty' => $diff,
                    'photos' => $photos,
                ],
                'reporter_uid' => (int)($opForNode['uid'] ?? 0),
                'reporter_no' => $reporterNo,
                'reporter_role' => 'warehouse',
                'responsible' => 'merchant',
                'settle_frozen' => 1,
                'reported_at' => $now,
            ]);
            throw new LogisticsException(LogisticsErrorCode::PIECES_NOT_COMPLETE, '实收件数不足（应收 ' . $pieces . ' 件，实收 ' . $receivedQty . ' 件），已登记少件异常', [
                'orderSn' => $orderSn,
                'expected' => $pieces,
                'received' => $receivedQty,
                'diff' => $diff,
                'exceptionNo' => (string)($exc['exceptionNo'] ?? ''),
                'exceptionId' => (int)($exc['exceptionId'] ?? 0),
                'nodeWritten' => false,
            ]);
        }

        // 8) 事务：写节点 + tag 首扫 + 订单快照
        $idemKey = (string)($ctx['idempotencyKey'] ?? '');
        $appVersion = (string)($ctx['appVersion'] ?? '');
        $tx = Db::transaction(function () use ($order, $tag, $tempC, $tempOk, $pieces, $receivedQty, $photos, $receiveType, $tempZone, $threshold, $opForNode, $now, $batchNo, $idemKey, $appVersion) {
            return $this->state->onReceived($order, [
                'tag' => $tag,
                'logistics_no' => (string)($tag['logistics_no'] ?: ($order['logistics_no'] ?? '')),
                'batch_no' => $batchNo,
                'temp_c' => $tempC,
                'temp_ok' => $tempOk ? 1 : 0,
                'qty_expected' => $pieces,
                'qty_actual' => $receivedQty,
                'photos' => $photos,
                'receive_type' => $receiveType,
                'temp_zone' => $tempZone,
                'threshold' => $threshold,
                'operator' => $opForNode,
                'now' => $now,
                'idempotency_key' => $idemKey,
                'app_version' => $appVersion,
                'source' => $receiveType === 'manual' ? 'manual' : 'scan',
            ]);
        });

        // 8.5) 并发兜底：若事务内命中已有节点（锁降级/竞态），按首次节点数据返回 200 alreadyDone:true
        if (!empty($tx['alreadyDone'])) {
            $freshNode = $this->nodes->findByOrderNode($orderSn, 'wh_received');
            $freshOrder = Db::name('store_order')->where('order_sn', $orderSn)->find() ?: $order;
            if ($freshNode) {
                $this->notifyStatus($freshOrder, '冷库已收货');
                return $this->receiveAlreadyDone($freshNode, $freshOrder);
            }
        }

        // 9) 通知（事务提交后；失败不影响主流程）
        $this->notifyStatus($order, '冷库已收货');

        return [
            'nodeId' => (int)$tx['nodeId'],
            'orderSn' => $orderSn,
            'node' => 'wh_received',
            'nodeText' => '冷库已收货',
            'logisticsNo' => (string)($tag['logistics_no'] ?: ($order['logistics_no'] ?? '')),
            'batchNo' => (string)($tx['batchNo'] ?? $batchNo),
            'tempC' => $tempC,
            'tempOk' => $tempOk ? 1 : 0,
            'tempZone' => $tempZone,
            'threshold' => $threshold,
            'qtyExpected' => $pieces,
            'qtyActual' => $receivedQty,
            'logisticsStatus' => 'received',
            'nextNode' => 'sorted',
            'nextNodeText' => '分拣',
            'scannedAt' => $now,
            'alreadyDone' => false,
        ];
        } finally {
            $this->locks->release($lockHandle);
        }
    }

    // ==================================================================
    // B4-2 分拣/复核
    // ==================================================================

    /**
     * 分拣/复核扫码
     * @param array $payload {qrContent,batchNo,containerCode?,stationCode,reviewerId?,qty?,photos?}
     * @param array $operator 操作员行（warehouse）
     * @param array $ctx ['idempotencyKey','appVersion']
     */
    public function sort(array $payload, array $operator, array $ctx = []): array
    {
        $this->config->requireEnabled();
        $actorRole = (string)($operator['role'] ?? '');
        if ($actorRole !== 'warehouse') {
            throw new LogisticsException(LogisticsErrorCode::ROLE_DENIED, '仅冷库操作员可分拣（当前角色：' . $actorRole . '）');
        }
        $qrContent = trim((string)($payload['qrContent'] ?? ''));
        if ($qrContent === '') {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '缺少二维码内容 qrContent');
        }
        $batchNo = trim((string)($payload['batchNo'] ?? ''));
        if ($batchNo === '') {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '缺少批次号 batchNo');
        }
        $stationCode = trim((string)($payload['stationCode'] ?? ''));
        $reviewerId = trim((string)($payload['reviewerId'] ?? ''));
        if (mb_strlen($reviewerId) > 50) $reviewerId = mb_substr($reviewerId, 0, 50);
        $containerCode = trim((string)($payload['containerCode'] ?? ''));
        if (mb_strlen($containerCode) > 64) $containerCode = mb_substr($containerCode, 0, 64);
        $qtyRaw = $payload['qty'] ?? null;
        if ($qtyRaw !== null && $qtyRaw !== '' && !is_numeric($qtyRaw)) {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '分拣件数 qty 必须为整数');
        }
        $photos = $this->normalizePhotos($payload['photos'] ?? []);

        // 0.5) 并发串行化：同一批次的 sort 串行执行（避免并发 refreshCounts/assembled 收口的快照竞态）；
        //      同订单并发 sort 后到者等待后命中 existing sorted → 200 alreadyDone（T1 F10）。
        $lockHandle = $this->locks->acquire(['sort:batch:' . $batchNo], 20, 9000);
        try {
        // 1) 码层校验 + 标签库一致性
        $info = $this->qr->assert($qrContent, 'order');
        $tag = $info['tag'];
        $orderSn = (string)$info['orderSn'];
        $order = Db::name('store_order')->where('order_sn', $orderSn)->find();
        if (!$order) {
            throw new LogisticsException(LogisticsErrorCode::ORDER_NOT_FOUND, '订单不存在', ['orderSn' => $orderSn]);
        }

        // 2) 重复扫幂等：sorted 节点已存在 → 返回首次结果
        $existingSorted = $this->nodes->findByOrderNode($orderSn, 'sorted');
        if ($existingSorted) {
            return $this->sortAlreadyDone($existingSorted, $tag, $order);
        }

        // 3) 批次校验
        $batch = $this->batches->find($batchNo);
        if (!$batch) {
            throw new LogisticsException(LogisticsErrorCode::BATCH_NOT_FOUND, '批次不存在：' . $batchNo, ['batchNo' => $batchNo]);
        }
        $opStation = (string)($operator['station_code'] ?? '');
        if ($opStation !== '' && (string)$batch['station_code'] !== '' && $opStation !== (string)$batch['station_code']) {
            throw new LogisticsException(LogisticsErrorCode::ROLE_DENIED, '无权操作其他站区/冷库的批次', [
                'batchNo' => $batchNo,
                'batchStationCode' => (string)$batch['station_code'],
            ]);
        }
        if (!in_array((string)$batch['status'], ['draft', 'sorting', 'assembled'], true)) {
            throw new LogisticsException(LogisticsErrorCode::BATCH_LOCKED, '批次已交接/发车/完结，禁止分拣', [
                'batchNo' => $batchNo,
                'batchStatus' => (string)$batch['status'],
            ]);
        }

        // 4) 前态：必须已收货（received）
        $cur = (string)$order['logistics_status'];
        $required = 'received';
        if ($cur !== $required) {
            throw new LogisticsException(LogisticsErrorCode::NODE_OUT_OF_ORDER, $this->outOfOrderMessage($cur, $required, '分拣'), [
                'orderSn' => $orderSn,
                'currentStatus' => $cur,
                'requiredStatus' => $required,
                'nodeOrder' => 'wh_received',
            ]);
        }

        // 5) 站区 / 复核人 / 温区 / 件数
        if ($stationCode === '') {
            throw new LogisticsException(LogisticsErrorCode::STATION_REQUIRED, '分拣站区必填：请传入 stationCode', ['batchNo' => $batchNo]);
        }
        if ((string)$batch['station_code'] !== '' && $stationCode !== (string)$batch['station_code']) {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '站区与批次不一致：批次站区 ' . $batch['station_code'], [
                'batchNo' => $batchNo,
                'batchStationCode' => (string)$batch['station_code'],
                'stationCode' => $stationCode,
            ]);
        }
        if ($this->config->reviewerRequired() && $reviewerId === '') {
            throw new LogisticsException(LogisticsErrorCode::LOGISTICS_REVIEWER_REQUIRED, '分拣复核人必填：请传入 reviewerId', ['batchNo' => $batchNo]);
        }
        $orderZone = (string)($tag['temp_zone'] ?: 'frozen');
        $batchZone = (string)($batch['temp_zone'] ?: 'frozen');
        if ($orderZone !== $batchZone) {
            throw new LogisticsException(LogisticsErrorCode::BATCH_ZONE_MISMATCH, '订单温区（' . $orderZone . '）与批次温区（' . $batchZone . '）不一致', [
                'orderSn' => $orderSn,
                'orderTempZone' => $orderZone,
                'batchTempZone' => $batchZone,
                'batchNo' => $batchNo,
            ]);
        }
        $pieces = max(1, (int)$tag['qty']);
        if ($qtyRaw === null || $qtyRaw === '') {
            $qty = $pieces;
        } else {
            $qty = (int)$qtyRaw;
            if ($qty < 1) {
                throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '分拣件数 qty 必须大于 0');
            }
        }
        $shortage = $qty < $pieces;

        $now = date('Y-m-d H:i:s');
        $opForNode = $this->operatorForNode(['role' => 'warehouse', 'operator' => $operator]);
        $idemKey = (string)($ctx['idempotencyKey'] ?? '');
        $appVersion = (string)($ctx['appVersion'] ?? '');

        // 6) 事务：节点+tag 归批+订单快照 → 刷新计数 → assembled 收口 → 批次码
        $tx = Db::transaction(function () use ($order, $tag, $batch, $batchNo, $pieces, $qty, $containerCode, $stationCode, $reviewerId, $photos, $opForNode, $now, $idemKey, $appVersion) {
            $nodeRes = $this->state->onSorted($order, [
                'tag' => $tag,
                'batch_no' => $batchNo,
                'logistics_no' => (string)($tag['logistics_no'] ?: ($order['logistics_no'] ?? '')),
                'container_code' => $containerCode,
                'station_code' => $stationCode,
                'reviewer_id' => $reviewerId,
                'qty_expected' => $pieces,
                'qty_actual' => $qty,
                'photos' => $photos,
                'operator' => $opForNode,
                'now' => $now,
                'idempotency_key' => $idemKey,
                'app_version' => $appVersion,
            ]);
            $counts = $this->batches->refreshCounts($batchNo);
            // 收口：该配送日+温区下无「已收货未分拣」订单 → assembled；否则 sorting
            $pending = $this->batches->countReceivedPending((string)$batch['delivery_date'], (string)$batch['temp_zone']);
            $newStatus = $pending > 0 ? 'sorting' : 'assembled';
            $allowedFrom = ['draft', 'sorting', 'assembled'];
            $cas = $this->batches->setStatusCas($batchNo, $allowedFrom, $newStatus);
            if (!$cas) {
                $fresh = $this->batches->find($batchNo);
                $freshStatus = (string)($fresh['status'] ?? '');
                if (!in_array($freshStatus, $allowedFrom, true)) {
                    throw new LogisticsException(LogisticsErrorCode::BATCH_LOCKED, '批次状态已变更（' . $freshStatus . '），不可分拣', [
                        'batchNo' => $batchNo,
                        'batchStatus' => $freshStatus,
                    ]);
                }
            }
            $batchAfter = $this->batches->find($batchNo);
            if ($newStatus === 'assembled' || (string)($batchAfter['batch_qr_payload'] ?? '') !== '') {
                $this->ensureBatchQr($batchNo, $batchAfter);
                $batchAfter = $this->batches->find($batchNo);
            }
            return ['nodeId' => (int)$nodeRes['nodeId'], 'counts' => $counts, 'batch' => $batchAfter, 'newStatus' => $newStatus, 'pending' => $pending, 'already' => !empty($nodeRes['alreadyDone'])];
        });

        // 6.5) 并发兜底：事务内命中已有 sorted 节点（锁降级/竞态）→ 返回 200 alreadyDone:true（同 nodeId）
        if (!empty($tx['already'])) {
            $freshNode = $this->nodes->findByOrderNode($orderSn, 'sorted');
            if ($freshNode) {
                $freshOrder = Db::name('store_order')->where('order_sn', $orderSn)->find() ?: $order;
                return $this->sortAlreadyDone($freshNode, $tag, $freshOrder);
            }
        }

        // 7) 分拣少件：不阻断分拣，登记 shortage 异常（事务提交后；同 order+type 未结案去重）
        $excNo = '';
        if ($shortage) {
            $exc = $this->createException([
                'order_id' => (int)$order['order_id'],
                'order_sn' => $orderSn,
                'logistics_no' => (string)($tag['logistics_no'] ?: ($order['logistics_no'] ?? '')),
                'batch_no' => $batchNo,
                'tag_no' => (string)$tag['tag_no'],
                'node' => 'sorted',
                'type' => 'shortage',
                'severity' => 2,
                'description' => '分拣少件：应收 ' . $pieces . ' 件，实分 ' . $qty . ' 件，差 ' . ($pieces - $qty) . ' 件',
                'evidence' => [
                    'qtyExpected' => $pieces,
                    'qtyActual' => $qty,
                    'diffQty' => $pieces - $qty,
                    'containerCode' => $containerCode,
                    'photos' => $photos,
                ],
                'reporter_uid' => (int)($opForNode['uid'] ?? 0),
                'reporter_no' => $opForNode['no'],
                'reporter_role' => 'warehouse',
                'responsible' => 'merchant',
                'settle_frozen' => 1,
                'reported_at' => $now,
            ]);
            $excNo = (string)($exc['exceptionNo'] ?? '');
        }

        // 8) 通知（提交后；失败不影响主流程）
        $this->notifyStatus($order, '已分拣');

        $batchAfter = $tx['batch'];
        $qrInfo = $this->batchQrInfo($batchAfter);
        return [
            'nodeId' => (int)$tx['nodeId'],
            'orderSn' => $orderSn,
            'node' => 'sorted',
            'nodeText' => '已分拣',
            'batchNo' => $batchNo,
            'batchStatus' => (string)($batchAfter['status'] ?? $tx['newStatus']),
            'logisticsStatus' => 'sorted',
            'nextNode' => 'handed_over',
            'nextNodeText' => '交邮政',
            'containerCode' => $containerCode,
            'stationCode' => $stationCode,
            'reviewerId' => $reviewerId,
            'qtyExpected' => $pieces,
            'qtyActual' => $qty,
            'shortage' => $shortage,
            'exceptionNo' => $excNo !== '' ? $excNo : null,
            'batchCounts' => $tx['counts'],
            'batchQr' => $qrInfo,
            'handoverQr' => $qrInfo,
            'scannedAt' => $now,
            'alreadyDone' => false,
        ];
        } finally {
            $this->locks->release($lockHandle);
        }
    }

    // ==================================================================
    // B4-3 批次
    // ==================================================================

    /**
     * 建批
     * @param array $payload {deliveryDate,session:'morning',stationCode,stationName?,routeLine?,tempZone?,courier?,courierPhone?,vehicle?,remark?}
     * @param array $actor ['role'=>'warehouse'|'platform','operator'=>?array,'admin'=>?array,'station_code'=>string]
     */
    public function batchCreate(array $payload, array $actor): array
    {
        $this->config->requireEnabled();
        $role = (string)($actor['role'] ?? '');
        if (!in_array($role, ['warehouse', 'platform'], true)) {
            throw new LogisticsException(LogisticsErrorCode::ROLE_DENIED, '仅冷库操作员/平台运营可建批');
        }
        $deliveryDate = trim((string)($payload['deliveryDate'] ?? ($payload['delivery_date'] ?? '')));
        if ($deliveryDate === '') {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '缺少配送日期 deliveryDate（YYYY-MM-DD）');
        }
        $dt = \DateTime::createFromFormat('Y-m-d', $deliveryDate);
        if (!$dt || $dt->format('Y-m-d') !== $deliveryDate) {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, 'deliveryDate 格式应为 YYYY-MM-DD');
        }
        $session = trim((string)($payload['session'] ?? 'morning'));
        if ($session === '') $session = 'morning';
        if ($session !== 'morning') {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, 'P0 仅支持 morning（08:00）档；13:00 第二班为 P1', ['session' => $session]);
        }
        $stationCode = trim((string)($payload['stationCode'] ?? ($payload['station_code'] ?? '')));
        if ($stationCode === '') {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '缺少站区编码 stationCode');
        }
        $stationName = trim((string)($payload['stationName'] ?? ($payload['station_name'] ?? '')));
        if ($stationName === '') $stationName = $stationCode;
        $routeLine = trim((string)($payload['routeLine'] ?? ($payload['route_line'] ?? '')));
        $tempZone = trim((string)($payload['tempZone'] ?? ($payload['temp_zone'] ?? 'frozen')));
        if ($tempZone === '') $tempZone = 'frozen';
        if (!in_array($tempZone, self::TEMP_ZONES, true)) {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, 'tempZone 仅支持 frozen/chill/ambient');
        }
        $opStation = (string)($actor['station_code'] ?? '');
        if ($role === 'warehouse' && $opStation !== '' && $opStation !== $stationCode) {
            throw new LogisticsException(LogisticsErrorCode::ROLE_DENIED, '只能为本站区（' . $opStation . '）建批', ['stationCode' => $stationCode]);
        }
        // 灰度站区（名单非空时必须在名单内；空=不限）
        if (!$this->config->isGrayStation($stationCode)) {
            throw new LogisticsException(LogisticsErrorCode::ROLE_DENIED, '站区未开通同城配送（不在灰度站区名单）', ['stationCode' => $stationCode]);
        }
        $cutoffHm = $this->config->cutoff('morning');
        $cutoffAt = date('Y-m-d H:i:s', strtotime($deliveryDate . ' ' . $cutoffHm . ':00'));
        $data = [
            'delivery_date' => $deliveryDate,
            'session' => $session,
            'cutoff_at' => $cutoffAt,
            'station_code' => $stationCode,
            'station_name' => $stationName,
            'route_line' => $routeLine,
            'temp_zone' => $tempZone,
            'courier' => trim((string)($payload['courier'] ?? '')),
            'courier_phone' => trim((string)($payload['courierPhone'] ?? ($payload['courier_phone'] ?? ''))),
            'courier_company' => trim((string)($payload['courierCompany'] ?? ($payload['courier_company'] ?? '中国邮政'))) ?: '中国邮政',
            'vehicle' => trim((string)($payload['vehicle'] ?? '')),
            'remark' => trim((string)($payload['remark'] ?? '')),
        ];
        // 并发串行化：同槽位（日期+档+站+温区）建批只允许一个进入；后到者由 repo 唯一校验 → BATCH_DUPLICATE
        $slotLock = $this->locks->acquire(['batch:create:' . $deliveryDate . '|' . $session . '|' . $stationCode . '|' . $tempZone], 20, 8000);
        try {
            $row = $this->batches->create($data);
        } finally {
            $this->locks->release($slotLock);
        }
        $this->writeOpLog($actor, 'batch_create', (int)$row['batchId'], '平台代建批次 ' . (string)$row['batch_no']);
        return [
            'batchId' => (int)$row['batchId'],
            'batchNo' => (string)$row['batch_no'],
            'status' => 'draft',
            'deliveryDate' => $deliveryDate,
            'session' => $session,
            'cutoffAt' => $cutoffAt,
            'stationCode' => $stationCode,
            'stationName' => $stationName,
            'routeLine' => $routeLine,
            'tempZone' => $tempZone,
            'courier' => $data['courier'],
            'courierPhone' => $data['courier_phone'],
            'vehicle' => $data['vehicle'],
            'orderCount' => 0,
            'pieceCount' => 0,
            'totalWeightKg' => 0.0,
        ];
    }

    /**
     * 批次列表
     * @param array $query date/session/status/page/limit/merId/stationCode
     * @param array $actor ['role'=>'warehouse'|'platform','station_code'=>string]
     */
    public function batchList(array $query, array $actor): array
    {
        $role = (string)($actor['role'] ?? '');
        if (!in_array($role, ['warehouse', 'platform'], true)) {
            throw new LogisticsException(LogisticsErrorCode::ROLE_DENIED, '仅冷库操作员/平台运营可查看批次列表');
        }
        $where = [];
        $date = trim((string)($query['date'] ?? ($query['deliveryDate'] ?? '')));
        if ($date !== '') $where['date'] = $date;
        $session = trim((string)($query['session'] ?? ''));
        if ($session !== '') $where['session'] = $session;
        $status = trim((string)($query['status'] ?? ''));
        if ($status !== '') {
            if (!in_array($status, self::BATCH_STATUSES, true)) {
                throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, 'status 不合法');
            }
            $where['status'] = $status;
        }
        if ($role === 'warehouse') {
            $opStation = (string)($actor['station_code'] ?? '');
            if ($opStation !== '') $where['station_code'] = $opStation;
        } else {
            $station = trim((string)($query['stationCode'] ?? ($query['station'] ?? '')));
            if ($station !== '') $where['station_code'] = $station;
            $merId = (int)($query['merId'] ?? ($query['mer_id'] ?? 0));
            if ($merId > 0) $where['mer_id'] = $merId;
        }
        $page = max(1, (int)($query['page'] ?? 1));
        $limit = min(100, max(1, (int)($query['limit'] ?? 20)));
        $res = $this->batches->list($where, $page, $limit);
        $list = [];
        foreach ($res['list'] as $row) {
            $list[] = $this->formatBatchRow($row);
        }
        return ['count' => (int)$res['count'], 'list' => $list, 'page' => $page, 'limit' => $limit];
    }

    /**
     * 批次详情
     * @param string $batchNo
     * @param array $actor ['role'=>'warehouse'|'courier'|'platform','station_code'=>string]
     */
    public function batchDetail(string $batchNo, array $actor): array
    {
        $batchNo = trim($batchNo);
        if ($batchNo === '') {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '缺少批次号 batchNo');
        }
        $role = (string)($actor['role'] ?? '');
        if (!in_array($role, ['warehouse', 'courier', 'platform'], true)) {
            throw new LogisticsException(LogisticsErrorCode::ROLE_DENIED, '无权查看批次详情');
        }
        $batch = $this->batches->find($batchNo);
        if (!$batch) {
            throw new LogisticsException(LogisticsErrorCode::BATCH_NOT_FOUND, '批次不存在：' . $batchNo, ['batchNo' => $batchNo]);
        }
        $opStation = (string)($actor['station_code'] ?? '');
        if (in_array($role, ['warehouse', 'courier'], true) && $opStation !== '' && (string)$batch['station_code'] !== '' && $opStation !== (string)$batch['station_code']) {
            throw new LogisticsException(LogisticsErrorCode::ROLE_DENIED, '无权查看其他站区/冷库的批次', ['batchNo' => $batchNo]);
        }
        // 懒生成批次码（assembled/handed/delivering 且尚未生成；幂等）
        if ((string)($batch['batch_qr_payload'] ?? '') === '' && in_array((string)$batch['status'], ['assembled', 'handed', 'delivering'], true)) {
            $this->ensureBatchQr($batchNo, $batch);
            $batch = $this->batches->find($batchNo);
        }
        $includeCost = in_array($role, ['warehouse', 'platform'], true);
        $orders = $this->batchOrders($batchNo, $batch);
        $progress = $this->batchProgress($orders);
        $batchOut = $this->formatBatchRow($batch, true);
        if (!$includeCost) {
            unset($batchOut['postalCostTotal'], $batchOut['userPaidTotal'], $batchOut['gapTotal'], $batchOut['postalBatchNo'], $batchOut['reconStatus']);
        }
        $qrInfo = $this->batchQrInfo($batch);
        return [
            'batch' => $batchOut,
            'orders' => $orders,
            'progress' => $progress,
            'proof' => [
                'exportedAt' => $batch['exported_at'] ?? null,
                'exportCount' => (int)($batch['export_count'] ?? 0),
            ],
            'batchQr' => $qrInfo,
        ];
    }

    /**
     * 批次状态推进/关闭（/sys 平台）
     * @param array $payload {batchNo,status:'delivering'|'done'|'exception',force?,remark?}
     * @param array $actor ['role'=>'platform','admin'=>['admin_id'=>,'account'=>]]
     */
    public function batchStatus(array $payload, array $actor): array
    {
        $this->config->requireEnabled();
        $role = (string)($actor['role'] ?? '');
        if ($role !== 'platform') {
            throw new LogisticsException(LogisticsErrorCode::ROLE_DENIED, '仅平台运营可推进批次状态');
        }
        $batchNo = trim((string)($payload['batchNo'] ?? ($payload['batch_no'] ?? '')));
        if ($batchNo === '') {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '缺少批次号 batchNo');
        }
        $target = trim((string)($payload['status'] ?? ''));
        if (!in_array($target, ['delivering', 'done', 'exception'], true)) {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, 'status 仅支持 delivering/done/exception');
        }
        $force = !empty($payload['force']) && !in_array((string)$payload['force'], ['0', 'false'], true);
        $remark = trim((string)($payload['remark'] ?? ''));
        if (mb_strlen($remark) > 255) $remark = mb_substr($remark, 0, 255);
        $batch = $this->batches->find($batchNo);
        if (!$batch) {
            throw new LogisticsException(LogisticsErrorCode::BATCH_NOT_FOUND, '批次不存在：' . $batchNo, ['batchNo' => $batchNo]);
        }
        $cur = (string)$batch['status'];
        // 幂等：已是目标状态 → 直接返回
        if ($cur === $target) {
            return [
                'batchNo' => $batchNo,
                'status' => $target,
                'previousStatus' => $cur,
                'orderCount' => (int)$batch['order_count'],
                'pieceCount' => (int)$batch['piece_count'],
                'alreadyDone' => true,
            ];
        }
        $now = date('Y-m-d H:i:s');
        $orderSns = $this->batchOrderSns($batchNo);
        $updatedOrders = 0;
        $unsigned = [];
        if ($target === 'delivering') {
            if ($cur !== 'handed') {
                throw new LogisticsException(LogisticsErrorCode::BATCH_LOCKED, '仅 handed（已交邮政）批次可推进为 delivering（当前：' . $cur . '）', [
                    'batchNo' => $batchNo,
                    'batchStatus' => $cur,
                ]);
            }
            $extra = ['update_time' => $now];
            if (empty($batch['depart_at'])) $extra['depart_at'] = $now;
            $ok = Db::transaction(function () use ($batchNo, $extra, $orderSns, $now) {
                $cas = $this->batches->setStatusCas($batchNo, ['handed'], 'delivering', $extra);
                if (!$cas) return false;
                if ($orderSns) {
                    Db::name('store_order')->whereIn('order_sn', $orderSns)
                        ->where('logistics_status', 'handed')
                        ->update(['logistics_status' => 'delivering', 'logistics_updated_at' => $now]);
                }
                return true;
            });
            if (!$ok) {
                return $this->batchStatusRaceResult($batchNo, $target);
            }
            $updatedOrders = count($orderSns);
        } elseif ($target === 'done') {
            if (!in_array($cur, ['delivering', 'handed'], true)) {
                throw new LogisticsException(LogisticsErrorCode::BATCH_LOCKED, '仅 delivering/handed 批次可完结为 done（当前：' . $cur . '）', [
                    'batchNo' => $batchNo,
                    'batchStatus' => $cur,
                ]);
            }
            // 全部签收检查：订单 status=2 或 logistics_status in (signed, completed)
            if ($orderSns) {
                $rows = Db::name('store_order')->whereIn('order_sn', $orderSns)
                    ->field('order_sn,status,logistics_status')->select()->toArray();
                foreach ($rows as $r) {
                    $signed = ((int)$r['status'] === 2) || in_array((string)$r['logistics_status'], ['signed', 'completed'], true);
                    if (!$signed) $unsigned[] = (string)$r['order_sn'];
                }
            }
            if ($unsigned && !$force) {
                throw new LogisticsException(LogisticsErrorCode::BATCH_NOT_READY, '批次内仍有 ' . count($unsigned) . ' 单未签收，不可完结（如需强制完结请传 force=1）', [
                    'batchNo' => $batchNo,
                    'unsigned' => $unsigned,
                    'unsignedCount' => count($unsigned),
                ]);
            }
            $extra = ['update_time' => $now];
            if ($remark !== '') $extra['remark'] = $remark;
            $ok = $this->batches->setStatusCas($batchNo, ['delivering', 'handed'], 'done', $extra);
            if (!$ok) {
                return $this->batchStatusRaceResult($batchNo, $target);
            }
            $updatedOrders = count($orderSns);
        } else { // exception
            if (!in_array($cur, ['draft', 'sorting', 'assembled', 'handed', 'delivering'], true)) {
                throw new LogisticsException(LogisticsErrorCode::BATCH_LOCKED, '当前批次状态（' . $cur . '）不可置为 exception', [
                    'batchNo' => $batchNo,
                    'batchStatus' => $cur,
                ]);
            }
            if ($remark === '') {
                throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '批次异常需填写原因 remark');
            }
            $ok = $this->batches->setStatusCas($batchNo, ['draft', 'sorting', 'assembled', 'handed', 'delivering'], 'exception', [
                'remark' => $remark,
                'update_time' => $now,
            ]);
            if (!$ok) {
                return $this->batchStatusRaceResult($batchNo, $target);
            }
        }
        $this->writeOpLog($actor, 'batch_status', (int)$batch['batch_id'], '批次 ' . $batchNo . ' ' . $cur . ' → ' . $target . ($force ? '（force）' : '') . ($remark !== '' ? '：' . $remark : ''));
        return [
            'batchNo' => $batchNo,
            'status' => $target,
            'previousStatus' => $cur,
            'departAt' => $batch['depart_at'] ?: ($target === 'delivering' ? $now : null),
            'orderCount' => (int)$batch['order_count'],
            'pieceCount' => (int)$batch['piece_count'],
            'updatedOrders' => $updatedOrders,
            'unsigned' => $unsigned,
            'force' => $force,
            'alreadyDone' => false,
        ];
    }

    // ==================================================================
    // 内部：批次详情聚合
    // ==================================================================

    /**
     * CAS 竞争兜底：若并发请求已把批次推进到目标状态 → 返回幂等结果 alreadyDone:true；否则 409 BATCH_LOCKED
     */
    private function batchStatusRaceResult(string $batchNo, string $target): array
    {
        $fresh = $this->batches->find($batchNo);
        if ($fresh && (string)$fresh['status'] === $target) {
            return [
                'batchNo' => $batchNo,
                'status' => $target,
                'previousStatus' => $target,
                'departAt' => $fresh['depart_at'] ?? null,
                'orderCount' => (int)$fresh['order_count'],
                'pieceCount' => (int)$fresh['piece_count'],
                'updatedOrders' => 0,
                'unsigned' => [],
                'force' => false,
                'alreadyDone' => true,
            ];
        }
        throw new LogisticsException(LogisticsErrorCode::BATCH_LOCKED, '批次状态已变更，请刷新重试', [
            'batchNo' => $batchNo,
            'batchStatus' => (string)($fresh['status'] ?? ''),
        ]);
    }

    /** 分拣重复扫（订单已 sorted）→ 200 alreadyDone:true 结果（首次节点数据 + 当前批次状态/批次码） */
    private function sortAlreadyDone(array $existingSorted, array $tag, array $order): array
    {
        $orderSn = (string)$order['order_sn'];
        $existingBatchNo = (string)($existingSorted['batch_no'] ?: ($tag['batch_no'] ?? ''));
        $batch = $existingBatchNo !== '' ? $this->batches->find($existingBatchNo) : null;
        $payloadJson = json_decode((string)($existingSorted['payload_json'] ?? ''), true);
        if (!is_array($payloadJson)) $payloadJson = [];
        $qrInfo = $this->batchQrInfo($batch);
        return [
            'nodeId' => (int)$existingSorted['node_id'],
            'orderSn' => $orderSn,
            'node' => 'sorted',
            'nodeText' => '已分拣',
            'batchNo' => $existingBatchNo,
            'batchStatus' => (string)($batch['status'] ?? ''),
            'logisticsStatus' => (string)$order['logistics_status'],
            'nextNode' => 'handed_over',
            'nextNodeText' => '交邮政',
            'containerCode' => (string)($payloadJson['containerCode'] ?? ''),
            'stationCode' => (string)($payloadJson['stationCode'] ?? ''),
            'reviewerId' => (string)($payloadJson['reviewerId'] ?? ''),
            'qtyExpected' => (int)$existingSorted['qty_expected'],
            'qtyActual' => (int)$existingSorted['qty_actual'],
            'batchQr' => $qrInfo,
            'handoverQr' => $qrInfo,
            'scannedAt' => (string)$existingSorted['scanned_at'],
            'alreadyDone' => true,
        ];
    }

    /** 批次订单列表（tag_seq=0 归批订单） */
    private function batchOrders(string $batchNo, array $batch): array
    {
        $tags = Db::name('msd_logistics_tag')
            ->where('batch_no', $batchNo)->where('tag_seq', 0)->where('status', '<>', 'void')
            ->order('order_sn asc')->select()->toArray();
        if (!$tags) return [];
        $orderSns = array_values(array_unique(array_map(function ($t) { return (string)$t['order_sn']; }, $tags)));
        $orders = Db::name('store_order')->whereIn('order_sn', $orderSns)
            ->field('order_id,order_sn,mer_id,uid,status,real_name,user_phone,user_address,logistics_status,logistics_node,logistics_no,logistics_batch_no,logistics_updated_at,pay_postage,delivery_settlement_fee,total_num,verify_time')
            ->select()->toArray();
        $orderBySn = [];
        foreach ($orders as $o) $orderBySn[(string)$o['order_sn']] = $o;
        // 商户名
        $merIds = array_values(array_unique(array_map(function ($o) { return (int)$o['mer_id']; }, $orders)));
        $merNames = [];
        if ($merIds) {
            try {
                $merNames = Db::name('merchant')->whereIn('mer_id', $merIds)->column('mer_name', 'mer_id');
            } catch (\Throwable $e) {
                $merNames = [];
            }
        }
        // 分拣节点 payload（容器/站区/复核人）
        $sortedNodes = Db::name('msd_logistics_node')->where('batch_no', $batchNo)
            ->where('node', 'sorted')->where('op', 'advance')
            ->field('order_sn,payload_json,scanned_at')->select()->toArray();
        $nodeMap = [];
        foreach ($sortedNodes as $n) {
            $pj = json_decode((string)($n['payload_json'] ?? ''), true);
            if (!is_array($pj)) $pj = [];
            $nodeMap[(string)$n['order_sn']] = ['containerCode' => (string)($pj['containerCode'] ?? ''), 'stationCode' => (string)($pj['stationCode'] ?? ''), 'reviewerId' => (string)($pj['reviewerId'] ?? ''), 'scannedAt' => (string)$n['scanned_at']];
        }
        // 未结案异常（status 0/1/2；与异常仓库 findActive 口径一致）
        $excMap = [];
        if ($orderSns) {
            $excs = Db::name('msd_logistics_exception')->whereIn('order_sn', $orderSns)
                ->whereIn('status', [0, 1, 2])->field('order_sn,type,status')->select()->toArray();
            foreach ($excs as $e) {
                $sn = (string)$e['order_sn'];
                if (!isset($excMap[$sn])) $excMap[$sn] = [];
                $excMap[$sn][] = $e;
            }
        }
        $out = [];
        foreach ($tags as $t) {
            $sn = (string)$t['order_sn'];
            $o = $orderBySn[$sn] ?? null;
            $excs = $excMap[$sn] ?? [];
            $excTypes = array_values(array_unique(array_map(function ($e) { return (string)$e['type']; }, $excs)));
            $receiptImages = null;
            if ((string)($t['receipt_images'] ?? '') !== '') {
                $decoded = json_decode((string)$t['receipt_images'], true);
                $receiptImages = is_array($decoded) ? $decoded : [];
            }
            $node = $nodeMap[$sn] ?? [];
            $out[] = [
                'orderSn' => $sn,
                'orderId' => (int)($o['order_id'] ?? $t['order_id']),
                'merId' => (int)($o['mer_id'] ?? $t['mer_id']),
                'merName' => (string)($merNames[(int)($o['mer_id'] ?? $t['mer_id'])] ?? ''),
                'logisticsNo' => (string)($t['logistics_no'] ?: ($o['logistics_no'] ?? '')),
                'logisticsStatus' => (string)($o['logistics_status'] ?? ''),
                'logisticsNode' => (string)($o['logistics_node'] ?? ''),
                'node' => (string)($o['logistics_node'] ?? ''),
                'orderStatus' => (int)($o['status'] ?? 0),
                'receiverName' => (string)($o['real_name'] ?? ''),
                'receiverPhone' => (string)($o['user_phone'] ?? ''),
                'receiverAddress' => (string)($o['user_address'] ?? ''),
                'address' => (string)($o['user_address'] ?? ''),
                'productSummary' => (string)($t['product_name'] ?? ''),
                'spec' => (string)($t['spec'] ?? ''),
                'pieceCount' => (int)$t['qty'],
                'weightKg' => round((int)$t['qty'] * (float)$t['weight_per_unit'], 2),
                'tempZone' => (string)($t['temp_zone'] ?? 'frozen'),
                'tagNo' => (string)$t['tag_no'],
                'containerCode' => (string)($node['containerCode'] ?? ''),
                'stationCode' => (string)($node['stationCode'] ?? ''),
                'reviewerId' => (string)($node['reviewerId'] ?? ''),
                'waybillNo' => (string)($t['waybill_no'] ?? ''),
                'waybillSource' => (string)($t['waybill_source'] ?? ''),
                'receiptImages' => $receiptImages,
                'receiptVerifyStatus' => (int)($t['receipt_verify_status'] ?? 0),
                'receiptVerifyRemark' => (string)($t['receipt_verify_remark'] ?? ''),
                'receiptUploaded' => (string)($t['receipt_uploaded_at'] ?? '') !== '',
                'receiptUploadedAt' => $t['receipt_uploaded_at'] ?? null,
                'receiptPending' => ((string)($t['waybill_no'] ?? '') === '' || (string)($t['receipt_uploaded_at'] ?? '') === ''),
                'exceptionActive' => count($excs) > 0,
                'exceptionTypes' => $excTypes,
                'latestAt' => $o['logistics_updated_at'] ?? ($node['scannedAt'] ?? ($t['printed_at'] ?? null)),
                'verifyTime' => $o['verify_time'] ?? null,
            ];
        }
        return $out;
    }

    /** 批次进度计数 */
    private function batchProgress(array $orders): array
    {
        $progress = [
            'printed' => 0, 'received' => 0, 'sorted' => 0, 'handed' => 0, 'delivering' => 0,
            'delivered' => 0, 'signed' => 0, 'completed' => 0, 'exception' => 0, 'overdue' => 0, 'total' => count($orders),
        ];
        foreach ($orders as $o) {
            $ls = (string)($o['logisticsStatus'] ?? '');
            if (isset($progress[$ls])) $progress[$ls]++;
            if (!empty($o['exceptionActive'])) {
                $progress['exception']++;
                if (in_array('overdue', (array)($o['exceptionTypes'] ?? []), true)) $progress['overdue']++;
            }
        }
        return $progress;
    }

    /** 批次行格式化（列表/详情共用） */
    private function formatBatchRow(array $row, bool $detail = false): array
    {
        $handoverPhotos = null;
        if ($detail) {
            if ((string)($row['handover_photos'] ?? '') !== '') {
                $decoded = json_decode((string)$row['handover_photos'], true);
                $handoverPhotos = is_array($decoded) ? $decoded : [];
            }
        }
        $out = [
            'batchId' => (int)($row['batch_id'] ?? 0),
            'batchNo' => (string)($row['batch_no'] ?? ''),
            'status' => (string)($row['status'] ?? ''),
            'deliveryDate' => (string)($row['delivery_date'] ?? ''),
            'session' => (string)($row['session'] ?? ''),
            'cutoffAt' => $row['cutoff_at'] ?? null,
            'stationCode' => (string)($row['station_code'] ?? ''),
            'stationName' => (string)($row['station_name'] ?? ''),
            'routeLine' => (string)($row['route_line'] ?? ''),
            'tempZone' => (string)($row['temp_zone'] ?? ''),
            'courier' => (string)($row['courier'] ?? ''),
            'courierPhone' => (string)($row['courier_phone'] ?? ''),
            'courierCompany' => (string)($row['courier_company'] ?? ''),
            'vehicle' => (string)($row['vehicle'] ?? ''),
            'departAt' => $row['depart_at'] ?? null,
            'arriveAt' => $row['arrive_at'] ?? null,
            'handoverTempC' => $row['handover_temp_c'] !== null ? (float)$row['handover_temp_c'] : null,
            'handoverTempOk' => $row['handover_temp_ok'] !== null ? (int)$row['handover_temp_ok'] : null,
            'handoverAt' => $row['handover_at'] ?? null,
            'orderCount' => (int)($row['order_count'] ?? 0),
            'pieceCount' => (int)($row['piece_count'] ?? 0),
            'totalWeightKg' => (float)($row['total_weight_kg'] ?? 0),
            'postalCostTotal' => (float)($row['postal_cost_total'] ?? 0),
            'userPaidTotal' => (float)($row['user_paid_total'] ?? 0),
            'gapTotal' => (float)($row['gap_total'] ?? 0),
            'exportedAt' => $row['exported_at'] ?? null,
            'exportCount' => (int)($row['export_count'] ?? 0),
            'remark' => (string)($row['remark'] ?? ''),
            'createdAt' => $row['create_time'] ?? null,
            'updateTime' => $row['update_time'] ?? null,
        ];
        if ($detail) {
            $out['handoverPhotos'] = $handoverPhotos;
            $out['postalBatchNo'] = (string)($row['postal_batch_no'] ?? '');
            $out['reconStatus'] = (int)($row['recon_status'] ?? 0);
        }
        return $out;
    }

    // ==================================================================
    // 内部：工具
    // ==================================================================

    /** 确保批次码已生成（assembled 及之后） */
    private function ensureBatchQr(string $batchNo, ?array $batch = null): array
    {
        $batch = $batch ?: $this->batches->find($batchNo);
        if ($batch && (string)($batch['batch_qr_payload'] ?? '') !== '') {
            return ['content' => (string)$batch['batch_qr_payload'], 'expireAt' => $batch['batch_qr_expire_at'] ?? null];
        }
        $qr = $this->qr->batchCode($batchNo);
        $expireAt = date('Y-m-d H:i:s', time() + $this->config->qrExpireDays('batch') * 86400);
        $this->batches->updateQr($batchNo, (string)$qr['qrContent'], $expireAt);
        return ['content' => (string)$qr['qrContent'], 'expireAt' => $expireAt];
    }

    private function batchQrInfo(?array $batch): ?array
    {
        if (!$batch || (string)($batch['batch_qr_payload'] ?? '') === '') return null;
        return ['content' => (string)$batch['batch_qr_payload'], 'expireAt' => $batch['batch_qr_expire_at'] ?? null];
    }

    /** 已收货（重复扫）返回首次结果 */
    private function receiveAlreadyDone(array $node, array $order): array
    {
        return [
            'nodeId' => (int)$node['node_id'],
            'orderSn' => (string)$order['order_sn'],
            'node' => 'wh_received',
            'nodeText' => '冷库已收货',
            'logisticsNo' => (string)($node['logistics_no'] ?: ($order['logistics_no'] ?? '')),
            'batchNo' => (string)($node['batch_no'] ?: ($order['logistics_batch_no'] ?? '')),
            'tempC' => $node['temp_c'] !== null ? (float)$node['temp_c'] : null,
            'tempOk' => $node['temp_ok'] !== null ? (int)$node['temp_ok'] : null,
            'qtyExpected' => (int)$node['qty_expected'],
            'qtyActual' => (int)$node['qty_actual'],
            'logisticsStatus' => (string)$order['logistics_status'],
            'nextNode' => 'sorted',
            'nextNodeText' => '分拣',
            'scannedAt' => (string)$node['scanned_at'],
            'alreadyDone' => true,
        ];
    }

    /** 节点顺序错误文案 */
    private function outOfOrderMessage(string $current, string $required, string $action): string
    {
        $map = [
            'wait_print' => '待打单', 'printed' => '已打单', 'received' => '冷库已收货', 'sorted' => '已分拣',
            'handed' => '已交邮政', 'delivering' => '运输中', 'delivered' => '已送达', 'signed' => '已签收',
        ];
        $curText = $map[$current] ?? ($current === '' ? '未进入同城配送' : $current);
        if ($required === 'printed') {
            if ($current === 'wait_print' || $current === '') return '订单尚未打单，不能收货（请先完成打单并贴标）';
            return '订单当前状态为「' . $curText . '」，不能' . $action . '（需先打单）';
        }
        if ($required === 'received') {
            if ($current === 'printed' || $current === 'wait_print' || $current === '') return '订单尚未收货，不能分拣（请先完成冷库收货）';
            return '订单当前状态为「' . $curText . '」，不能' . $action . '（需先完成冷库收货）';
        }
        return '订单当前状态为「' . $curText . '」，不能' . $action;
    }

    /** 温控阈值文案 */
    private function tempThresholdText(string $tempZone): string
    {
        if ($tempZone === 'frozen') return '≤' . rtrim(rtrim(number_format($this->config->getFloat('logistics.temp_frozen_max', -18.0), 2, '.', ''), '0'), '.') . '℃';
        if ($tempZone === 'chill') {
            $min = rtrim(rtrim(number_format($this->config->getFloat('logistics.temp_chill_min', 0.0), 2, '.', ''), '0'), '.');
            $max = rtrim(rtrim(number_format($this->config->getFloat('logistics.temp_chill_max', 10.0), 2, '.', ''), '0'), '.');
            return $min . '~' . $max . '℃';
        }
        return '常温（不限制）';
    }

    private function normalizePhotos($raw): array
    {
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : ($raw !== '' ? [$raw] : []);
        }
        if (!is_array($raw)) return [];
        $out = [];
        foreach ($raw as $one) {
            $one = trim((string)$one);
            if ($one !== '') $out[] = mb_substr($one, 0, 500);
            if (count($out) >= 9) break;
        }
        return array_values($out);
    }

    /** 操作人（节点留痕） */
    private function operatorForNode(array $actor): array
    {
        $role = (string)($actor['role'] ?? 'warehouse');
        if ($role === 'platform') {
            $admin = is_array($actor['admin'] ?? null) ? $actor['admin'] : [];
            return [
                'uid' => (int)($admin['admin_id'] ?? ($actor['uid'] ?? 0)),
                'no' => (string)($admin['account'] ?? ($actor['no'] ?? '')),
                'name' => (string)($admin['account'] ?? ($actor['name'] ?? '平台运营')),
                'role' => 'platform',
                'org' => '平台运营',
            ];
        }
        $op = is_array($actor['operator'] ?? null) ? $actor['operator'] : [];
        return [
            'uid' => (int)($op['uid'] ?? ($actor['uid'] ?? 0)),
            'no' => (string)($op['operator_no'] ?? ($actor['no'] ?? '')),
            'name' => (string)($op['name'] ?? ($actor['name'] ?? '')),
            'role' => $role,
            'org' => (string)($op['org'] ?? ($actor['org'] ?? '')),
        ];
    }

    /**
     * 登记异常：优先走 LogisticsExceptionRepository::create()（flow-b），失败/未就绪时直写表兜底
     * @return array{exceptionId:int,exceptionNo:string,dup:bool}
     */
    private function createException(array $data): array
    {
        try {
            $res = $this->exceptions->create($data);
            if (is_array($res)) {
                $no = (string)($res['exceptionNo'] ?? ($res['exception']['exception_no'] ?? ''));
                $id = (int)($res['exceptionId'] ?? ($res['exception']['exception_id'] ?? 0));
                if ($no !== '') {
                    return ['exceptionId' => $id, 'exceptionNo' => $no, 'dup' => !empty($res['dup'])];
                }
            }
        } catch (\Throwable $e) {
            // 仓库未实现/异常 → 兜底直写（字段与 DDL 一致；同 order+type 未结案去重）
        }
        return $this->createExceptionFallback($data);
    }

    /** 异常直写兜底（幂等：同 order_sn+type 未结案返回已有行） */
    private function createExceptionFallback(array $data): array
    {
        $orderSn = (string)($data['order_sn'] ?? '');
        $type = (string)($data['type'] ?? 'other');
        $open = Db::name('msd_logistics_exception')->where('order_sn', $orderSn)
            ->where('type', $type)->whereIn('status', [0, 1, 2])->order('exception_id asc')->find();
        if ($open) {
            return ['exceptionId' => (int)$open['exception_id'], 'exceptionNo' => (string)$open['exception_no'], 'dup' => true];
        }
        $now = date('Y-m-d H:i:s');
        $reportedAt = (string)($data['reported_at'] ?? $now);
        $evidence = $data['evidence'] ?? [];
        if (is_array($evidence)) $evidence = json_encode($evidence, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $typeTextMap = ['reject' => '拒收', 'shortage' => '少件', 'damaged' => '破损', 'temp' => '温控超标', 'overdue' => '超时', 'wrong_item' => '错货', 'other' => '其他'];
        $no = '';
        for ($i = 0; $i < 6; $i++) {
            try {
                $prefix = 'EXC' . date('Ymd', strtotime($reportedAt) ?: time());
                $last = Db::name('msd_logistics_exception')->whereLike('exception_no', $prefix . '%')
                    ->order('exception_id desc')->value('exception_no');
                $seq = 1;
                if ($last) {
                    $suffix = substr((string)$last, strlen($prefix));
                    if (ctype_digit($suffix)) $seq = (int)$suffix + 1;
                }
                $no = $prefix . str_pad((string)$seq, 4, '0', STR_PAD_LEFT);
                $row = [
                    'exception_no' => $no,
                    'order_id' => (int)($data['order_id'] ?? 0),
                    'order_sn' => $orderSn,
                    'logistics_no' => (string)($data['logistics_no'] ?? ''),
                    'batch_no' => (string)($data['batch_no'] ?? ''),
                    'tag_no' => (string)($data['tag_no'] ?? ''),
                    'node' => (string)($data['node'] ?? ''),
                    'type' => $type,
                    'type_text' => $typeTextMap[$type] ?? '其他',
                    'severity' => max(1, min(3, (int)($data['severity'] ?? 1))),
                    'description' => mb_substr((string)($data['description'] ?? ''), 0, 500),
                    'evidence_json' => is_string($evidence) ? $evidence : null,
                    'evidence_count' => is_array($data['evidence']['photos'] ?? null) ? count($data['evidence']['photos']) : 0,
                    'reporter_uid' => (int)($data['reporter_uid'] ?? 0),
                    'reporter_no' => mb_substr((string)($data['reporter_no'] ?? ''), 0, 32),
                    'reporter_role' => mb_substr((string)($data['reporter_role'] ?? ''), 0, 16),
                    'reported_at' => $reportedAt,
                    'responsible' => (string)($data['responsible'] ?? 'unknown'),
                    'settle_frozen' => $type === 'overdue' ? 0 : ((int)($data['settle_frozen'] ?? 1) ? 1 : 0),
                    'frozen_amount' => round((float)($data['frozen_amount'] ?? 0), 2),
                    'status' => 0,
                    'response_due' => date('Y-m-d H:i:s', (strtotime($reportedAt) ?: time()) + 86400),
                    'conclusion_due' => date('Y-m-d H:i:s', (strtotime($reportedAt) ?: time()) + 3 * 86400),
                    'create_time' => $now,
                    'update_time' => $now,
                ];
                $id = (int)Db::name('msd_logistics_exception')->insertGetId($row);
                return ['exceptionId' => $id, 'exceptionNo' => $no, 'dup' => false];
            } catch (\Throwable $e) {
                $msg = (string)$e->getMessage();
                if (strpos($msg, 'Duplicate entry') === false && strpos($msg, '1062') === false) break;
            }
        }
        return ['exceptionId' => 0, 'exceptionNo' => $no, 'dup' => false];
    }

    /** 通知买家物流状态（失败不影响主流程） */
    private function notifyStatus(array $order, string $statusText): void
    {
        try {
            $this->notify->logisticsStatus((int)($order['uid'] ?? 0), (int)($order['order_id'] ?? 0), $statusText, $order);
        } catch (\Throwable $e) {
        }
    }

    /** 平台操作日志（eb_msd_operation_log；失败忽略） */
    private function writeOpLog(array $actor, string $action, int $targetId, string $remark): void
    {
        if ((string)($actor['role'] ?? '') !== 'platform') return;
        try {
            $admin = is_array($actor['admin'] ?? null) ? $actor['admin'] : [];
            Db::name('msd_operation_log')->insert([
                'admin_id' => (int)($admin['admin_id'] ?? 0),
                'admin_account' => mb_substr((string)($admin['account'] ?? ''), 0, 32),
                'module' => 'meishida_logistics',
                'action' => mb_substr($action, 0, 32),
                'target_id' => $targetId,
                'remark' => mb_substr($remark, 0, 255),
                'after_json' => null,
                'ip' => (string)(app('request')->ip() ?? ''),
                'create_time' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
        }
    }

    /** 批次内订单号（tag_seq=0；含已作废？不含） */
    private function batchOrderSns(string $batchNo): array
    {
        return Db::name('msd_logistics_tag')->where('batch_no', $batchNo)->where('tag_seq', 0)
            ->where('status', '<>', 'void')->distinct(true)->column('order_sn');
    }
}
