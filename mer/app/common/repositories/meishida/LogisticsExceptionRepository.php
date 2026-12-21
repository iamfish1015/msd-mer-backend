<?php
// +----------------------------------------------------------------------
// | 每食达 B3：异常单仓库（B7）
// | OWNER: b3-be-flow-b
// | 表：eb_msd_logistics_exception；overdue 强制 settle_frozen=0；同 order+type 未结案去重。
// | 口径：
// |   - exception_no = EXC + yyyyMMdd + 4 位当日序号；
// |   - response_due = reported_at + 24h；conclusion_due = reported_at + 72h；
// |   - status：0 待处理 / 1 处理中 / 2 已解决 / 3 已关闭 / 4 已作废；未结案 = 0/1/2；
// |   - settle_frozen：默认 1；overdue 强制 0；结案(3)时解冻并写 unfreeze_at；
// |   - 同 order_sn+type 未结案去重（批次级：order_sn='' 时按 batch_no+type 去重）。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use app\common\services\meishida\logistics\LogisticsConfigService;
use app\common\services\meishida\logistics\LogisticsErrorCode;
use app\common\services\meishida\logistics\LogisticsException;
use app\common\services\meishida\logistics\LogisticsSupport;
use think\facade\Db;

class LogisticsExceptionRepository
{
    const TABLE = 'msd_logistics_exception';

    const TYPES = ['reject', 'shortage', 'damaged', 'temp', 'overdue', 'wrong_item', 'other'];
    const RESPONSIBLES = ['merchant', 'warehouse', 'courier', 'postal', 'platform', 'buyer', 'unknown'];
    const RESOLUTIONS = ['reship', 'refund', 'return', 'compensate', 'waive', 'none'];
    const ACTIVE_STATUS = [0, 1, 2];
    const TERMINAL_STATUS = [3, 4];

    const TYPE_TEXT = LogisticsSupport::EXCEPTION_TYPE_TEXT;
    const STATUS_TEXT = LogisticsSupport::EXCEPTION_STATUS_TEXT;

    /** @var LogisticsConfigService */
    protected $config;

    public function __construct(?LogisticsConfigService $config = null)
    {
        $this->config = $config ?: app()->make(LogisticsConfigService::class);
    }

    // ------------------------------------------------------------------
    // 登记
    // ------------------------------------------------------------------

    /**
     * 登记异常（生成 exception_no EXC+yyyyMMdd+4位）
     * @param array $data 见文件头/施工单 #15；evidence 可为数组或 JSON 字符串
     * @return array{exceptionId:int,exceptionNo:string,status:int,settleFrozen:int,responseDue:string,conclusionDue:string,exception:array,dup:bool,created:bool}
     */
    public function create(array $data): array
    {
        $type = trim((string)($data['type'] ?? ''));
        if (!in_array($type, self::TYPES, true)) {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '异常类型不合法（支持 temp/shortage/reject/overdue/damaged/wrong_item/other）');
        }
        $orderSn = trim((string)($data['order_sn'] ?? ''));
        $batchNo = trim((string)($data['batch_no'] ?? ''));
        $tagNo = trim((string)($data['tag_no'] ?? ''));
        $node = trim((string)($data['node'] ?? ''));

        $order = null;
        $batch = null;
        if ($orderSn !== '') {
            $order = Db::name('store_order')->where('order_sn', $orderSn)->find();
            if (!$order) {
                throw new LogisticsException(LogisticsErrorCode::ORDER_NOT_FOUND, '订单不存在：' . $orderSn);
            }
            if ($batchNo === '') $batchNo = (string)($order['logistics_batch_no'] ?? '');
            if ($tagNo === '') {
                $tagNo = (string)(Db::name('msd_logistics_tag')->where('order_sn', $orderSn)->where('tag_seq', 0)->value('tag_no') ?? '');
            }
            if ($node === '') {
                $node = (string)($order['logistics_node'] ?? '');
                if ($node === '') $node = LogisticsSupport::nodeOfStatus((string)($order['logistics_status'] ?? ''));
            }
        } else {
            // 批次级异常（无具体订单）：必须带 batchNo
            if ($batchNo === '') {
                throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '登记异常需提供 orderSn 或 batchNo');
            }
            $node = $node !== '' ? $node : 'handed_over';
        }
        if ($batchNo !== '') {
            $batch = Db::name('msd_logistics_batch')->where('batch_no', $batchNo)->find() ?: null;
        }

        // 证据
        $evidence = $data['evidence'] ?? [];
        if (is_string($evidence)) {
            $decoded = json_decode($evidence, true);
            $evidence = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($evidence)) $evidence = [];
        $evidence['photos'] = LogisticsSupport::photos($evidence['photos'] ?? []);

        // 温控异常：必须带测温值且超标
        if ($type === 'temp') {
            $tempC = LogisticsSupport::floatOrNull($evidence['tempC'] ?? ($data['temp_c'] ?? null));
            if ($tempC === null) {
                throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '温控异常必须提供测温值 evidence.tempC');
            }
            $evidence['tempC'] = $tempC;
            $zone = (string)($evidence['tempZone'] ?? ($batch['temp_zone'] ?? ($order['temp_zone'] ?? 'frozen')));
            if (!in_array($zone, ['frozen', 'chill', 'ambient'], true)) $zone = 'frozen';
            $evidence['tempZone'] = $zone;
            if ($zone !== 'ambient' && $this->config->tempOk($zone, $tempC)) {
                throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '测温未超标（' . $tempC . '℃），无需登记温控异常');
            }
        }

        // 拒收：必须带证据照片
        if ($type === 'reject' && count($evidence['photos']) < 1) {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '拒收必须上传证据照片（evidence.photos）');
        }

        // 文案/等级/判责/冻结
        $typeText = LogisticsSupport::exceptionTypeText($type);
        $severity = (int)($data['severity'] ?? 1);
        if ($severity < 1 || $severity > 3) $severity = 1;
        $description = trim((string)($data['description'] ?? ''));
        if ($description === '') {
            $description = $typeText . '异常' . ($orderSn !== '' ? '（订单 ' . $orderSn . '）' : '（批次 ' . $batchNo . '）');
        }
        $description = mb_substr($description, 0, 500);

        $responsible = trim((string)($data['responsible'] ?? ''));
        if ($responsible === '') {
            $responsible = $type === 'overdue' ? 'courier' : 'unknown';
        }
        if (!in_array($responsible, self::RESPONSIBLES, true)) $responsible = 'unknown';

        // settle_frozen：overdue 强制 0；其余默认 1（允许显式 0/1）
        if ($type === 'overdue') {
            $settleFrozen = 0;
        } else {
            $settleFrozen = array_key_exists('settle_frozen', $data)
                ? ((int)$data['settle_frozen'] === 0 ? 0 : 1)
                : (array_key_exists('settleFrozen', $data) && (int)$data['settleFrozen'] === 0 ? 0 : 1);
        }
        $frozenAmount = max(0.0, (float)($data['frozen_amount'] ?? ($data['frozenAmount'] ?? 0)));
        $afterSaleId = (int)($data['after_sale_id'] ?? ($data['afterSaleId'] ?? 0));

        $reporterUid = (int)($data['reporter_uid'] ?? ($data['reporterUid'] ?? 0));
        $reporterNo = mb_substr(trim((string)($data['reporter_no'] ?? ($data['reporterNo'] ?? ''))), 0, 32);
        $reporterRole = trim((string)($data['reporter_role'] ?? ($data['reporterRole'] ?? '')));
        if (!in_array($reporterRole, ['merchant', 'warehouse', 'courier', 'buyer', 'platform', 'system'], true)) {
            $reporterRole = '';
        }

        $reportedAt = LogisticsSupport::parseDateTime($data['reported_at'] ?? ($data['reportedAt'] ?? ''), LogisticsSupport::now());

        // 未结案去重
        $existing = $orderSn !== ''
            ? $this->findOpenByOrderType($orderSn, $type)
            : $this->findOpenByBatchType($batchNo, $type);
        if ($existing) {
            return $this->createResult($existing, true);
        }

        $now = LogisticsSupport::now();
        $responseDue = date('Y-m-d H:i:s', strtotime($reportedAt) + 86400);
        $conclusionDue = date('Y-m-d H:i:s', strtotime($reportedAt) + 3 * 86400);
        $evidenceJson = json_encode($evidence, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $prefix = 'EXC' . date('Ymd');
        $seq = 0;
        $last = Db::name(self::TABLE)->whereLike('exception_no', $prefix . '%')->order('exception_no', 'desc')->value('exception_no');
        if ($last) $seq = (int)substr((string)$last, strlen($prefix));

        $row = [
            'exception_no' => '',
            'order_id' => (int)($order['order_id'] ?? 0),
            'order_sn' => $orderSn,
            'logistics_no' => (string)($order['logistics_no'] ?? ''),
            'batch_no' => $batchNo,
            'tag_no' => $tagNo,
            'node' => mb_substr($node, 0, 24),
            'type' => $type,
            'type_text' => $typeText,
            'severity' => $severity,
            'description' => $description,
            'evidence_json' => $evidenceJson,
            'evidence_count' => count($evidence['photos']),
            'reporter_uid' => $reporterUid,
            'reporter_no' => $reporterNo,
            'reporter_role' => $reporterRole,
            'reported_at' => $reportedAt,
            'responsible' => $responsible,
            'settle_frozen' => $settleFrozen,
            'frozen_amount' => round($frozenAmount, 2),
            'unfreeze_at' => null,
            'status' => 0,
            'resolution_type' => '',
            'resolution_remark' => '',
            'compensation_amount' => 0.00,
            'claim_amount' => 0.00,
            'after_sale_id' => $afterSaleId,
            'handler_uid' => 0,
            'handled_at' => null,
            'closed_at' => null,
            'response_due' => $responseDue,
            'conclusion_due' => $conclusionDue,
            'create_time' => $now,
            'update_time' => $now,
        ];

        $lastErr = null;
        for ($i = 0; $i < 8; $i++) {
            $seq++;
            $row['exception_no'] = $prefix . str_pad((string)$seq, 4, '0', STR_PAD_LEFT);
            try {
                $id = (int)Db::name(self::TABLE)->insertGetId($row);
                $saved = $this->findByNo($row['exception_no']);
                return $this->createResult($saved ?: array_merge($row, ['exception_id' => $id]), false);
            } catch (\Throwable $e) {
                $lastErr = $e;
                $msg = $e->getMessage();
                if (stripos($msg, 'Duplicate') !== false || stripos($msg, '1062') !== false || stripos($msg, 'uk_exception_no') !== false) {
                    continue; // 单号并发冲突 → 重试下一序号
                }
                throw $e;
            }
        }
        throw new LogisticsException(LogisticsErrorCode::SERVICE_UNAVAILABLE, '异常单号生成失败，请重试', ['err' => $lastErr ? $lastErr->getMessage() : '']);
    }

    protected function createResult(array $row, bool $dup): array
    {
        $status = (int)($row['status'] ?? 0);
        return [
            'exceptionId' => (int)($row['exception_id'] ?? 0),
            'exceptionNo' => (string)($row['exception_no'] ?? ''),
            'status' => $status,
            'statusText' => LogisticsSupport::exceptionStatusText($status),
            'type' => (string)($row['type'] ?? ''),
            'typeText' => (string)($row['type_text'] ?? ''),
            'settleFrozen' => (int)($row['settle_frozen'] ?? 0),
            'responsible' => (string)($row['responsible'] ?? 'unknown'),
            'reportedAt' => (string)($row['reported_at'] ?? ''),
            'responseDue' => (string)($row['response_due'] ?? ''),
            'conclusionDue' => (string)($row['conclusion_due'] ?? ''),
            'dup' => $dup,
            'created' => !$dup,
            'alreadyDone' => $dup,
            'exception' => $row,
        ];
    }

    // ------------------------------------------------------------------
    // 查询
    // ------------------------------------------------------------------

    public function findByNo(string $exceptionNo): ?array
    {
        $exceptionNo = trim($exceptionNo);
        if ($exceptionNo === '') return null;
        $row = Db::name(self::TABLE)->where('exception_no', $exceptionNo)->find();
        return $row ?: null;
    }

    /** 同订单+类型未结案查重 @return array|null */
    public function findOpenByOrderType(string $orderSn, string $type): ?array
    {
        $orderSn = trim($orderSn);
        if ($orderSn === '') return null;
        $row = Db::name(self::TABLE)
            ->where('order_sn', $orderSn)
            ->where('type', $type)
            ->whereIn('status', self::ACTIVE_STATUS)
            ->order('exception_id', 'desc')
            ->find();
        return $row ?: null;
    }

    /** 同批次+类型未结案查重（批次级异常 order_sn=''）@return array|null */
    public function findOpenByBatchType(string $batchNo, string $type): ?array
    {
        $batchNo = trim($batchNo);
        if ($batchNo === '') return null;
        $row = Db::name(self::TABLE)
            ->where('order_sn', '')
            ->where('batch_no', $batchNo)
            ->where('type', $type)
            ->whereIn('status', self::ACTIVE_STATUS)
            ->order('exception_id', 'desc')
            ->find();
        return $row ?: null;
    }

    /** 某订单/批次未结案异常列表 @return array */
    public function activeByOrderOrBatch(string $orderSn = '', string $batchNo = ''): array
    {
        $q = Db::name(self::TABLE)->whereIn('status', self::ACTIVE_STATUS);
        if ($orderSn !== '' || $batchNo !== '') {
            $q->where(function ($qq) use ($orderSn, $batchNo) {
                if ($orderSn !== '') $qq->where('order_sn', $orderSn);
                if ($batchNo !== '') {
                    if ($orderSn !== '') $qq->whereOr('batch_no', $batchNo);
                    else $qq->where('batch_no', $batchNo);
                }
            });
        }
        return $q->order('exception_id', 'asc')->select()->toArray();
    }

    /**
     * 列表（角色数据范围）
     * @param array $where status/type/date/orderSn/batchNo/merId/keyword
     * @param array $scope ['role'=>'platform|merchant|warehouse|courier|buyer','mer_id'=>int,'uid'=>int,'station_code'=>string]
     * @return array{count:int,list:array}
     */
    public function list(array $where, int $page = 1, int $limit = 20, array $scope = []): array
    {
        $page = max(1, $page);
        $limit = min(100, max(1, $limit));
        $role = (string)($scope['role'] ?? 'platform');

        $q = Db::name(self::TABLE)->alias('e');
        $joinedOrder = false;

        if ($role === 'merchant') {
            $q->join('store_order o', 'o.order_sn = e.order_sn')->where('o.mer_id', (int)($scope['mer_id'] ?? 0));
            $joinedOrder = true;
        } elseif ($role === 'buyer') {
            $q->join('store_order o', 'o.order_sn = e.order_sn')->where('o.uid', (int)($scope['uid'] ?? 0));
            $joinedOrder = true;
        } elseif (in_array($role, ['warehouse', 'courier'], true)) {
            $station = trim((string)($scope['station_code'] ?? ''));
            $viewerUid = (int)($scope['uid'] ?? 0);
            if ($station !== '') {
                $batchNos = Db::name('msd_logistics_batch')->where('station_code', $station)->column('batch_no');
                $batchNos = array_values(array_filter(array_map('strval', $batchNos)));
                $orderSns = $batchNos
                    ? Db::name('store_order')->whereIn('logistics_batch_no', $batchNos)->column('order_sn')
                    : [];
                $orderSns = array_values(array_filter(array_map('strval', $orderSns)));
                // 可见范围：本站批次 + 本站批次内订单 + 本人上报/自动代报（reporter_uid=当前 uid）
                // 说明：收货/交接环节的温控/少件异常发生在归批之前（batch_no='' 且订单未归批），
                //       必须按 reporter_uid 放行，否则仓/网点操作员看不到自己刚登记的异常（F2 K02）。
                if (!$batchNos && !$orderSns && $viewerUid <= 0) {
                    return ['count' => 0, 'list' => []];
                }
                $q->where(function ($qq) use ($batchNos, $orderSns, $viewerUid) {
                    $has = false;
                    if ($batchNos) {
                        $qq->whereIn('e.batch_no', $batchNos);
                        $has = true;
                    }
                    if ($orderSns) {
                        if ($has) $qq->whereOr('e.order_sn', 'in', $orderSns);
                        else $qq->whereIn('e.order_sn', $orderSns);
                        $has = true;
                    }
                    if ($viewerUid > 0) {
                        if ($has) $qq->whereOr('e.reporter_uid', $viewerUid);
                        else $qq->where('e.reporter_uid', $viewerUid);
                    }
                });
            }
        }

        $merIdFilter = (int)($where['merId'] ?? ($where['mer_id'] ?? 0));
        if ($merIdFilter > 0 && !$joinedOrder) {
            $q->join('store_order o', 'o.order_sn = e.order_sn')->where('o.mer_id', $merIdFilter);
            $joinedOrder = true;
        } elseif ($merIdFilter > 0 && $joinedOrder) {
            $q->where('o.mer_id', $merIdFilter);
        }

        if (array_key_exists('status', $where) && $where['status'] !== '' && $where['status'] !== null) {
            $q->where('e.status', (int)$where['status']);
        }
        $type = trim((string)($where['type'] ?? ''));
        if ($type !== '') $q->where('e.type', $type);
        $batchNo = trim((string)($where['batchNo'] ?? ($where['batch_no'] ?? '')));
        if ($batchNo !== '') $q->where('e.batch_no', $batchNo);
        $orderSn = trim((string)($where['orderSn'] ?? ($where['order_sn'] ?? '')));
        if ($orderSn !== '') $q->where('e.order_sn', $orderSn);
        $date = trim((string)($where['date'] ?? ''));
        if ($date !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            $q->whereBetween('e.reported_at', [$date . ' 00:00:00', $date . ' 23:59:59']);
        }
        $keyword = trim((string)($where['keyword'] ?? ''));
        if ($keyword !== '') {
            $q->where(function ($qq) use ($keyword) {
                $qq->whereLike('e.exception_no', '%' . $keyword . '%')
                    ->whereOr('e.order_sn', 'like', '%' . $keyword . '%')
                    ->whereOr('e.description', 'like', '%' . $keyword . '%');
            });
        }

        $count = (int)(clone $q)->count();
        $rows = $q->field('e.*')
            ->order('e.reported_at', 'desc')
            ->order('e.exception_id', 'desc')
            ->page($page, $limit)
            ->select()->toArray();

        return ['count' => $count, 'list' => $this->enrich($rows)];
    }

    /** 补充订单/商户信息并格式化 @return array */
    public function enrich(array $rows): array
    {
        if (!$rows) return [];
        $orderSns = array_values(array_unique(array_filter(array_column($rows, 'order_sn'))));
        $orders = [];
        if ($orderSns) {
            $orows = Db::name('store_order')->whereIn('order_sn', $orderSns)
                ->field('order_id,order_sn,mer_id,pay_price,status,logistics_status,logistics_node,real_name,user_phone,user_address')
                ->select()->toArray();
            foreach ($orows as $o) $orders[(string)$o['order_sn']] = $o;
        }
        $merIds = [];
        foreach ($orders as $o) $merIds[(int)$o['mer_id']] = true;
        $merNames = [];
        if ($merIds) {
            $mrows = Db::name('merchant')->whereIn('mer_id', array_keys($merIds))->column('mer_name', 'mer_id');
            foreach ($mrows as $k => $v) $merNames[(int)$k] = (string)$v;
        }
        $out = [];
        foreach ($rows as $row) {
            $out[] = $this->formatRow($row, $orders[(string)$row['order_sn']] ?? null, $merNames[(int)($orders[(string)$row['order_sn']]['mer_id'] ?? 0)] ?? '');
        }
        return $out;
    }

    /** 单行格式化（API 出参） */
    public function formatRow(array $row, ?array $order = null, string $merName = ''): array
    {
        $evidence = [];
        $raw = (string)($row['evidence_json'] ?? '');
        if ($raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) $evidence = $decoded;
        }
        if (!isset($evidence['photos']) || !is_array($evidence['photos'])) {
            $evidence['photos'] = LogisticsSupport::photos($evidence['photos'] ?? []);
        }
        $status = (int)($row['status'] ?? 0);
        $now = time();
        $slaOverdue = false;
        if (in_array($status, self::ACTIVE_STATUS, true)) {
            if (!empty($row['conclusion_due']) && strtotime((string)$row['conclusion_due']) < $now) $slaOverdue = true;
            if ($status === 0 && !empty($row['response_due']) && strtotime((string)$row['response_due']) < $now) $slaOverdue = true;
        }
        $orderId = (int)($row['order_id'] ?? 0) ?: (int)($order['order_id'] ?? 0);
        $merId = (int)($order['mer_id'] ?? 0);
        return [
            'exceptionId' => (int)($row['exception_id'] ?? 0),
            'exceptionNo' => (string)($row['exception_no'] ?? ''),
            'orderSn' => (string)($row['order_sn'] ?? ''),
            'orderId' => $orderId,
            'logisticsNo' => (string)($row['logistics_no'] ?? ''),
            'batchNo' => (string)($row['batch_no'] ?? ''),
            'tagNo' => (string)($row['tag_no'] ?? ''),
            'node' => (string)($row['node'] ?? ''),
            'nodeText' => LogisticsSupport::nodeText((string)($row['node'] ?? ''), 'abnormal'),
            'type' => (string)($row['type'] ?? ''),
            'typeText' => (string)($row['type_text'] ?? LogisticsSupport::exceptionTypeText((string)($row['type'] ?? ''))),
            'severity' => (int)($row['severity'] ?? 1),
            'description' => (string)($row['description'] ?? ''),
            'evidence' => $evidence,
            'evidenceJson' => $raw,
            'evidenceCount' => (int)($row['evidence_count'] ?? 0),
            'reporterUid' => (int)($row['reporter_uid'] ?? 0),
            'reporterNo' => (string)($row['reporter_no'] ?? ''),
            'reporterRole' => (string)($row['reporter_role'] ?? ''),
            'reportedAt' => (string)($row['reported_at'] ?? ''),
            'responsible' => (string)($row['responsible'] ?? 'unknown'),
            'responsibleText' => LogisticsSupport::responsibleText((string)($row['responsible'] ?? 'unknown')),
            'settleFrozen' => (int)($row['settle_frozen'] ?? 0),
            'frozenAmount' => (float)($row['frozen_amount'] ?? 0),
            'unfreezeAt' => $row['unfreeze_at'] ?? null,
            'status' => $status,
            'statusText' => LogisticsSupport::exceptionStatusText($status),
            'resolutionType' => (string)($row['resolution_type'] ?? ''),
            'resolutionRemark' => (string)($row['resolution_remark'] ?? ''),
            'compensationAmount' => (float)($row['compensation_amount'] ?? 0),
            'claimAmount' => (float)($row['claim_amount'] ?? 0),
            'responseDue' => $row['response_due'] ?? null,
            'conclusionDue' => $row['conclusion_due'] ?? null,
            'handledAt' => $row['handled_at'] ?? null,
            'closedAt' => $row['closed_at'] ?? null,
            'handlerUid' => (int)($row['handler_uid'] ?? 0),
            'afterSaleId' => (int)($row['after_sale_id'] ?? 0),
            'merId' => $merId,
            'merName' => $merName,
            'orderPayPrice' => (float)($order['pay_price'] ?? 0),
            'orderStatus' => (int)($order['status'] ?? 0),
            'orderLogisticsStatus' => (string)($order['logistics_status'] ?? ''),
            'slaOverdue' => $slaOverdue,
            'createdAt' => (string)($row['create_time'] ?? ''),
        ];
    }

    // ------------------------------------------------------------------
    // 处置 / 结案 / 冻结
    // ------------------------------------------------------------------

    /**
     * 处置/结案（含解冻）
     * @param array $data resolution/responsible/remark/compensationAmount/claimAmount/close
     * @param array $operator ['role'=>'platform|warehouse','uid'=>int,'admin_id'=>int,'operator_no'=>string,'name'=>string,'account'=>string]
     * @return array
     */
    public function resolve(string $exceptionNo, array $data, array $operator = []): array
    {
        $row = $this->findByNo($exceptionNo);
        if (!$row) {
            throw new LogisticsException(LogisticsErrorCode::EXCEPTION_NOT_FOUND, '异常单不存在：' . $exceptionNo);
        }
        $status = (int)$row['status'];
        if (in_array($status, self::TERMINAL_STATUS, true)) {
            throw new LogisticsException(
                LogisticsErrorCode::EXCEPTION_FINALIZED,
                '异常单已' . LogisticsSupport::exceptionStatusText($status) . '，不可重复处置',
                ['exceptionNo' => $exceptionNo, 'status' => $status]
            );
        }

        $resolution = trim((string)($data['resolution'] ?? ''));
        if ($resolution === '') $resolution = 'none';
        if (!in_array($resolution, self::RESOLUTIONS, true)) {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '处置方式不合法（reship/refund/return/compensate/waive/none）');
        }
        $responsible = trim((string)($data['responsible'] ?? ''));
        if ($responsible === '') $responsible = (string)($row['responsible'] ?? 'unknown');
        if (!in_array($responsible, self::RESPONSIBLES, true)) {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '责任方不合法（merchant/warehouse/courier/postal/platform/buyer/unknown）');
        }
        $remark = trim((string)($data['remark'] ?? ''));
        if ($remark === '') {
            $remark = '处置结论：' . (LogisticsSupport::RESOLUTION_TEXT[$resolution] ?? $resolution);
        }
        $remark = mb_substr($remark, 0, 500);

        $compensation = $data['compensationAmount'] ?? ($data['compensation_amount'] ?? null);
        $compensation = $compensation === null || $compensation === '' ? null : (float)$compensation;
        if ($compensation !== null && $compensation < 0) {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '赔付金额不能为负数');
        }
        if ($resolution === 'compensate' && ($compensation === null || $compensation <= 0)) {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '赔付处置必须填写赔偿金额（compensationAmount > 0）');
        }
        $claim = $data['claimAmount'] ?? ($data['claim_amount'] ?? null);
        $claim = $claim === null || $claim === '' ? null : (float)$claim;
        if ($claim !== null && $claim < 0) {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '索赔金额不能为负数');
        }

        // 赔付/退款金额不得超过订单实付
        $order = null;
        if ((string)($row['order_sn'] ?? '') !== '') {
            $order = Db::name('store_order')->where('order_sn', (string)$row['order_sn'])->find() ?: null;
        }
        if ($compensation !== null && $compensation > 0 && $order) {
            $payPrice = round((float)$order['pay_price'], 2);
            if ($compensation > $payPrice + 0.001) {
                throw new LogisticsException(
                    LogisticsErrorCode::BAD_REQUEST,
                    '赔偿金额（' . $compensation . '）不得超过订单实付金额（' . $payPrice . '）',
                    ['payPrice' => $payPrice, 'compensationAmount' => $compensation]
                );
            }
        }

        $close = !empty($data['close']);
        $now = LogisticsSupport::now();
        $actorUid = 0;
        if (!empty($operator['admin_id'])) $actorUid = (int)$operator['admin_id'];
        elseif (!empty($operator['uid'])) $actorUid = (int)$operator['uid'];
        elseif (!empty($operator['operator_uid'])) $actorUid = (int)$operator['operator_uid'];

        $update = [
            'status' => $close ? 3 : 2,
            'resolution_type' => $resolution,
            'resolution_remark' => $remark,
            'responsible' => $responsible,
            'handler_uid' => (int)($row['handler_uid'] ?? 0) ?: $actorUid,
            'handled_at' => $row['handled_at'] ?: $now,
            'update_time' => $now,
        ];
        if ($compensation !== null) $update['compensation_amount'] = round($compensation, 2);
        if ($claim !== null) $update['claim_amount'] = round($claim, 2);
        if ($close) {
            $update['closed_at'] = $now;
            $update['settle_frozen'] = 0;
            $update['unfreeze_at'] = $now;
        }

        Db::name(self::TABLE)->where('exception_no', $exceptionNo)->update($update);
        $saved = $this->findByNo($exceptionNo) ?: array_merge($row, $update);

        return [
            'exceptionId' => (int)($saved['exception_id'] ?? 0),
            'exceptionNo' => $exceptionNo,
            'orderSn' => (string)($saved['order_sn'] ?? ''),
            'type' => (string)($saved['type'] ?? ''),
            'typeText' => (string)($saved['type_text'] ?? ''),
            'status' => (int)$saved['status'],
            'statusText' => LogisticsSupport::exceptionStatusText((int)$saved['status']),
            'resolution' => (string)$saved['resolution_type'],
            'resolutionText' => LogisticsSupport::RESOLUTION_TEXT[(string)$saved['resolution_type']] ?? '',
            'responsible' => (string)$saved['responsible'],
            'responsibleText' => LogisticsSupport::responsibleText((string)$saved['responsible']),
            'settleFrozen' => (int)$saved['settle_frozen'],
            'unfreezeAt' => $saved['unfreeze_at'] ?? null,
            'handledAt' => $saved['handled_at'] ?? null,
            'closedAt' => $saved['closed_at'] ?? null,
            'compensationAmount' => (float)($saved['compensation_amount'] ?? 0),
            'claimAmount' => (float)($saved['claim_amount'] ?? 0),
            'orderLogisticsStatus' => (string)($order['logistics_status'] ?? ''),
            'orderStatus' => (int)($order['status'] ?? 0),
            'exception' => $saved,
        ];
    }

    /** 冻结/解冻 @return void */
    public function freeze(string $exceptionNo, bool $frozen = true): void
    {
        $row = $this->findByNo($exceptionNo);
        if (!$row) {
            throw new LogisticsException(LogisticsErrorCode::EXCEPTION_NOT_FOUND, '异常单不存在：' . $exceptionNo);
        }
        $now = LogisticsSupport::now();
        Db::name(self::TABLE)->where('exception_no', $exceptionNo)->update([
            'settle_frozen' => $frozen ? 1 : 0,
            'unfreeze_at' => $frozen ? null : $now,
            'update_time' => $now,
        ]);
    }

    /** 处置结果文案（控制器/报告复用） */
    public static function resolutionText(string $resolution): string
    {
        return LogisticsSupport::RESOLUTION_TEXT[$resolution] ?? $resolution;
    }
}
