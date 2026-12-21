<?php
// +----------------------------------------------------------------------
// | 每食达 B3：配送批次仓库
// | OWNER: b3-be-flow-a（create/find/findByKey/list/refreshCounts/nextBatchNo/updateQr/setStatus）
// |        / b3-be-flow-b（handover/gapSummary）
// | 表：eb_msd_logistics_batch
// | 约定：batch_no = PB+yyyyMMdd+2位序号；同 delivery_date+session+station_code+temp_zone 唯一。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use app\common\services\meishida\logistics\LogisticsErrorCode;
use app\common\services\meishida\logistics\LogisticsException;
use think\facade\Db;

class LogisticsBatchRepository
{
    const TABLE = 'msd_logistics_batch';

    /** 未完结状态（唯一键查重/数据范围用） */
    const ACTIVE_STATUSES = ['draft', 'sorting', 'assembled', 'handed', 'delivering', 'exception'];

    /** 建批（同日期+档+站+温区唯一；唯一冲突抛 BATCH_DUPLICATE）@return array{batchId:int,batchNo:string,status:string,...} */
    public function create(array $data): array
    {
        $deliveryDate = trim((string)($data['delivery_date'] ?? ''));
        if ($deliveryDate === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $deliveryDate)) {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '缺少或非法 delivery_date');
        }
        $session = trim((string)($data['session'] ?? 'morning')) ?: 'morning';
        $stationCode = trim((string)($data['station_code'] ?? ''));
        if ($stationCode === '') {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '缺少 station_code');
        }
        $tempZone = trim((string)($data['temp_zone'] ?? 'frozen')) ?: 'frozen';
        // 同日期+档+站+温区：未完结批次唯一
        $existing = $this->findByKey($deliveryDate, $session, $stationCode, $tempZone);
        if ($existing) {
            throw new LogisticsException(LogisticsErrorCode::BATCH_DUPLICATE, '批次已存在：' . $existing['batch_no'], [
                'batchId' => (int)$existing['batch_id'],
                'batchNo' => (string)$existing['batch_no'],
                'existingBatchNo' => (string)$existing['batch_no'],
                'existingStatus' => (string)$existing['status'],
            ]);
        }
        $now = date('Y-m-d H:i:s');
        $batchNoInput = trim((string)($data['batch_no'] ?? ''));
        for ($i = 0; $i < 5; $i++) {
            $batchNo = $batchNoInput !== '' ? $batchNoInput : $this->nextBatchNo($deliveryDate);
            $row = [
                'batch_no' => $batchNo,
                'delivery_date' => $deliveryDate,
                'session' => mb_substr($session, 0, 8),
                'cutoff_at' => $data['cutoff_at'] ?? null,
                'station_code' => mb_substr($stationCode, 0, 16),
                'station_name' => mb_substr((string)($data['station_name'] ?? ''), 0, 50),
                'route_line' => mb_substr((string)($data['route_line'] ?? ''), 0, 50),
                'temp_zone' => mb_substr($tempZone, 0, 8),
                'courier' => mb_substr((string)($data['courier'] ?? ''), 0, 50),
                'courier_phone' => mb_substr((string)($data['courier_phone'] ?? ''), 0, 20),
                'courier_company' => mb_substr((string)($data['courier_company'] ?? '中国邮政'), 0, 50),
                'vehicle' => mb_substr((string)($data['vehicle'] ?? ''), 0, 30),
                'status' => 'draft',
                'order_count' => 0,
                'piece_count' => 0,
                'total_weight_kg' => 0.00,
                'batch_qr_payload' => '',
                'remark' => mb_substr((string)($data['remark'] ?? ''), 0, 255),
                'create_time' => $now,
                'update_time' => $now,
            ];
            try {
                $id = (int)Db::name(self::TABLE)->insertGetId($row);
                return array_merge(['batchId' => $id], $row);
            } catch (\Throwable $e) {
                if (!$this->isDuplicate($e)) throw $e;
                if ($batchNoInput !== '') {
                    throw new LogisticsException(LogisticsErrorCode::BATCH_DUPLICATE, '批次号已存在：' . $batchNoInput, ['batchNo' => $batchNoInput]);
                }
                usleep(20000 * ($i + 1));
            }
        }
        throw new LogisticsException(LogisticsErrorCode::BATCH_DUPLICATE, '批次号生成冲突，请重试');
    }

    /** 按 batch_no 查（$withOrders=true 时带订单列表）@return array|null */
    public function find(string $batchNo, bool $withOrders = false): ?array
    {
        $batchNo = trim($batchNo);
        if ($batchNo === '') return null;
        $row = Db::name(self::TABLE)->where('batch_no', $batchNo)->find();
        if (!$row) return null;
        if ($withOrders) {
            $row['orders'] = Db::name('msd_logistics_tag')
                ->where('batch_no', $batchNo)->where('tag_seq', 0)->where('status', '<>', 'void')
                ->order('order_sn asc')->select()->toArray();
        }
        return $row;
    }

    /** 按唯一键查（仅未完结批次：同日期+档+站+温区）@return array|null */
    public function findByKey(string $deliveryDate, string $session, string $stationCode, string $tempZone = 'frozen'): ?array
    {
        $row = Db::name(self::TABLE)
            ->where('delivery_date', $deliveryDate)
            ->where('session', $session)
            ->where('station_code', $stationCode)
            ->where('temp_zone', $tempZone)
            ->where('status', '<>', 'done')
            ->order('batch_id desc')->find();
        return $row ?: null;
    }

    /** 列表 @return array{count:int,list:array} */
    public function list(array $where, int $page = 1, int $limit = 20): array
    {
        $page = max(1, $page);
        $limit = min(100, max(1, $limit));
        $count = (int)$this->buildListQuery($where)->count();
        $list = $this->buildListQuery($where)
            ->order('delivery_date desc, batch_id desc')
            ->page($page, $limit)->select()->toArray();
        return ['count' => $count, 'list' => $list, 'page' => $page, 'limit' => $limit];
    }

    /** 重算批次订单数/件数/重量/缺口台账 @return array{orderCount:int,pieceCount:int,totalWeightKg:float,postalCostTotal:float,userPaidTotal:float,gapTotal:float} */
    public function refreshCounts(string $batchNo): array
    {
        $batchNo = trim($batchNo);
        $batch = Db::name(self::TABLE)->where('batch_no', $batchNo)->find();
        if (!$batch) {
            throw new LogisticsException(LogisticsErrorCode::BATCH_NOT_FOUND, '批次不存在：' . $batchNo, ['batchNo' => $batchNo]);
        }
        // 口径：仅单据码行（tag_seq=0）且未作废；order=distinct order_sn；piece=Σqty；weight=Σ round(qty*weight_per_unit,2)
        $tags = Db::name('msd_logistics_tag')
            ->where('batch_no', $batchNo)->where('tag_seq', 0)->where('status', '<>', 'void')
            ->field('order_sn,order_id,qty,weight_per_unit')->select()->toArray();
        $orderMap = [];
        $pieceCount = 0;
        $totalWeight = 0.0;
        foreach ($tags as $t) {
            $sn = (string)$t['order_sn'];
            if ($sn === '') continue;
            $qty = max(0, (int)$t['qty']);
            $orderMap[$sn] = ['qty' => $qty, 'order_id' => (int)$t['order_id']];
            $pieceCount += $qty;
            $totalWeight += round($qty * (float)$t['weight_per_unit'], 2);
        }
        $orderCount = count($orderMap);
        $totalWeight = round($totalWeight, 2);
        // 缺口台账（P0 只记不扣）：postal_cost=Σ delivery_settlement_fee（0 时按 7+max(0,件数-3)*1 兜底）；user_paid=Σ pay_postage
        [$baseCost, $baseCount, $stepCost] = $this->postalRule();
        $postalCost = 0.0;
        $userPaid = 0.0;
        if ($orderMap) {
            $orders = Db::name('store_order')->whereIn('order_sn', array_keys($orderMap))
                ->field('order_sn,delivery_settlement_fee,pay_postage')->select()->toArray();
            $orderBySn = [];
            foreach ($orders as $o) $orderBySn[(string)$o['order_sn']] = $o;
            foreach ($orderMap as $sn => $meta) {
                $order = $orderBySn[$sn] ?? null;
                $pieces = max(1, (int)$meta['qty']);
                $fee = $order ? (float)$order['delivery_settlement_fee'] : 0.0;
                if ($fee <= 0) {
                    $fee = $baseCost + max(0, $pieces - $baseCount) * $stepCost;
                }
                $postalCost += $fee;
                $userPaid += $order ? (float)$order['pay_postage'] : 0.0;
            }
        }
        $postalCost = round($postalCost, 2);
        $userPaid = round($userPaid, 2);
        $gapTotal = max(0.0, round($postalCost - $userPaid, 2));
        Db::name(self::TABLE)->where('batch_no', $batchNo)->update([
            'order_count' => $orderCount,
            'piece_count' => $pieceCount,
            'total_weight_kg' => $totalWeight,
            'postal_cost_total' => $postalCost,
            'user_paid_total' => $userPaid,
            'gap_total' => $gapTotal,
            'update_time' => date('Y-m-d H:i:s'),
        ]);
        return [
            'orderCount' => $orderCount,
            'pieceCount' => $pieceCount,
            'totalWeightKg' => $totalWeight,
            'postalCostTotal' => $postalCost,
            'userPaidTotal' => $userPaid,
            'gapTotal' => $gapTotal,
        ];
    }

    /** 生成下一个批次号 PB+yyyyMMdd+2位 @return string */
    public function nextBatchNo(string $deliveryDate): string
    {
        $ts = strtotime($deliveryDate);
        $ymd = $ts ? date('Ymd', $ts) : date('Ymd');
        $prefix = 'PB' . $ymd;
        $seq = 1;
        $last = Db::name(self::TABLE)->whereLike('batch_no', $prefix . '%')
            ->order('batch_id desc')->value('batch_no');
        if ($last) {
            $suffix = substr((string)$last, strlen($prefix));
            if (ctype_digit($suffix)) $seq = (int)$suffix + 1;
        }
        return $prefix . str_pad((string)$seq, 2, '0', STR_PAD_LEFT);
    }

    /** 回写批次码 @return void */
    public function updateQr(string $batchNo, string $qrPayload, ?string $expireAt = null): void
    {
        $now = date('Y-m-d H:i:s');
        Db::name(self::TABLE)->where('batch_no', $batchNo)->update([
            'batch_qr_payload' => (string)$qrPayload,
            'batch_qr_created_at' => $now,
            'batch_qr_expire_at' => $expireAt ?: date('Y-m-d H:i:s', time() + 90 * 86400),
            'update_time' => $now,
        ]);
    }

    /** 更新批次状态（含 batch/status 推进）@return void */
    public function setStatus(string $batchNo, string $status, array $extra = []): void
    {
        $data = array_merge($extra, ['status' => $status, 'update_time' => date('Y-m-d H:i:s')]);
        Db::name(self::TABLE)->where('batch_no', $batchNo)->update($data);
    }

    /** CAS 更新批次状态：仅当当前状态在 $fromStatuses 内才更新 @return bool 是否命中 */
    public function setStatusCas(string $batchNo, array $fromStatuses, string $status, array $extra = []): bool
    {
        $data = array_merge($extra, ['status' => $status, 'update_time' => date('Y-m-d H:i:s')]);
        return Db::name(self::TABLE)->where('batch_no', $batchNo)
            ->whereIn('status', $fromStatuses)->update($data) > 0;
    }

    /** 按配送日统计该温区下已收货但尚未分拣的订单数（用于 assembled 收口判定；orderId 排除自身） */
    public function countReceivedPending(string $deliveryDate, string $tempZone, array $excludeOrderSns = []): int
    {
        $orders = Db::name('store_order')->where('logistics_status', 'received')
            ->where('city_delivery_type', 3)->where('is_del', 0)
            ->field('order_sn,create_time')->select()->toArray();
        if (!$orders) return 0;
        $deliveryTs = strtotime($deliveryDate . ' 00:00:00');
        $nextTs = $deliveryTs + 86400;
        $candidates = [];
        foreach ($orders as $o) {
            $sn = (string)$o['order_sn'];
            if (in_array($sn, $excludeOrderSns, true)) continue;
            $ts = strtotime((string)$o['create_time']) ?: 0;
            // 归班：create_time < 当日 08:00 → 当日；≥ 08:00 → 次日（与打单截单/批次配送日一致）
            $day = strtotime(date('Y-m-d', $ts) . ' 08:00:00');
            $slotTs = $ts < $day ? strtotime(date('Y-m-d', $ts)) : strtotime(date('Y-m-d', $ts) . ' +1 day');
            if ($slotTs !== $deliveryTs) continue;
            $candidates[] = $sn;
        }
        if (!$candidates) return 0;
        $tags = Db::name('msd_logistics_tag')->whereIn('order_sn', $candidates)
            ->where('tag_seq', 0)->field('order_sn,temp_zone')->select()->toArray();
        $pending = 0;
        foreach ($tags as $t) {
            if ((string)$t['temp_zone'] === $tempZone) $pending++;
        }
        return $pending;
    }

    /** 构造列表查询（复用 count/list 条件） */
    private function buildListQuery(array $where)
    {
        $q = Db::name(self::TABLE);
        if (!empty($where['date'])) $q->where('delivery_date', $where['date']);
        if (!empty($where['delivery_date'])) $q->where('delivery_date', $where['delivery_date']);
        if (!empty($where['session'])) $q->where('session', $where['session']);
        if (!empty($where['status']) || (isset($where['status']) && $where['status'] === '0')) {
            if (is_array($where['status'])) $q->whereIn('status', $where['status']);
            else $q->where('status', (string)$where['status']);
        }
        if (!empty($where['station_code'])) {
            if (is_array($where['station_code'])) $q->whereIn('station_code', $where['station_code']);
            else $q->where('station_code', (string)$where['station_code']);
        }
        if (!empty($where['batch_no'])) $q->where('batch_no', (string)$where['batch_no']);
        if (!empty($where['mer_id'])) {
            $batchNos = Db::name('msd_logistics_tag')->where('mer_id', (int)$where['mer_id'])
                ->where('tag_seq', 0)->where('batch_no', '<>', '')
                ->distinct(true)->column('batch_no');
            if (!$batchNos) {
                $q->whereRaw('1 = 0');
            } else {
                $q->whereIn('batch_no', $batchNos);
            }
        }
        return $q;
    }

    /** 邮政成本兜底规则（msd_city_postal_*；默认 7 / 3 / 1）@return array{0:float,1:int,2:float} */
    private function postalRule(): array
    {
        $baseCost = 7.0;
        $baseCount = 3;
        $stepCost = 1.0;
        try {
            $rows = Db::name('system_config_value')->where('mer_id', 0)
                ->whereIn('config_key', ['msd_city_postal_base_cost', 'msd_city_postal_base_count', 'msd_city_postal_step_cost'])
                ->column('value', 'config_key');
            if (isset($rows['msd_city_postal_base_cost']) && $rows['msd_city_postal_base_cost'] !== '') $baseCost = (float)$rows['msd_city_postal_base_cost'];
            if (isset($rows['msd_city_postal_base_count']) && (int)$rows['msd_city_postal_base_count'] > 0) $baseCount = (int)$rows['msd_city_postal_base_count'];
            if (isset($rows['msd_city_postal_step_cost']) && $rows['msd_city_postal_step_cost'] !== '') $stepCost = (float)$rows['msd_city_postal_step_cost'];
        } catch (\Throwable $e) {
        }
        return [$baseCost, $baseCount, $stepCost];
    }

    private function isDuplicate(\Throwable $e): bool
    {
        $msg = (string)$e->getMessage();
        if (strpos($msg, 'Duplicate entry') !== false || strpos($msg, '1062') !== false) return true;
        $code = (int)$e->getCode();
        return $code === 23000 || $code === 1062;
    }

    /**
     * 交邮政落库（batch handed + 测温/件数/签字/照片/发车 + 缺口台账列）
     * OWNER: b3-be-flow-b。事务/节点/订单快照由 LogisticsStateService::onHandover 负责，本方法只写 batch 行。
     * @param array $data courier/courier_phone/vehicle/depart_at/handover_temp_c/handover_temp_ok/handover_uid/
     *                    handover_at/handover_photos(array|string)/remark
     * @return array 批次快照 + 缺口台账
     */
    public function handover(string $batchNo, array $data): array
    {
        $batchNo = trim($batchNo);
        $batch = Db::name(self::TABLE)->where('batch_no', $batchNo)->find();
        if (!$batch) {
            throw new LogisticsException(LogisticsErrorCode::BATCH_NOT_FOUND, '批次不存在：' . $batchNo, ['batchNo' => $batchNo]);
        }
        $gap = $this->gapSummary($batchNo);
        $now = date('Y-m-d H:i:s');
        $update = [
            'status' => 'handed',
            'postal_cost_total' => $gap['postalCostTotal'],
            'user_paid_total' => $gap['userPaidTotal'],
            'gap_total' => $gap['gapTotal'],
            'update_time' => $now,
        ];
        if (array_key_exists('courier', $data)) $update['courier'] = mb_substr(trim((string)$data['courier']), 0, 50);
        if (array_key_exists('courier_phone', $data)) $update['courier_phone'] = mb_substr(trim((string)$data['courier_phone']), 0, 20);
        if (array_key_exists('vehicle', $data)) $update['vehicle'] = mb_substr(trim((string)$data['vehicle']), 0, 30);
        if (array_key_exists('depart_at', $data) && $data['depart_at']) $update['depart_at'] = (string)$data['depart_at'];
        if (array_key_exists('handover_temp_c', $data)) $update['handover_temp_c'] = round((float)$data['handover_temp_c'], 2);
        if (array_key_exists('handover_temp_ok', $data)) $update['handover_temp_ok'] = ((int)$data['handover_temp_ok'] ? 1 : 0);
        if (array_key_exists('handover_uid', $data)) $update['handover_uid'] = (int)$data['handover_uid'];
        if (array_key_exists('handover_at', $data) && $data['handover_at']) $update['handover_at'] = (string)$data['handover_at'];
        if (array_key_exists('handover_photos', $data)) {
            $photos = $data['handover_photos'];
            $update['handover_photos'] = is_array($photos)
                ? json_encode(array_values($photos), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                : (string)$photos;
        }
        if (array_key_exists('remark', $data)) $update['remark'] = mb_substr((string)$data['remark'], 0, 255);

        Db::name(self::TABLE)->where('batch_no', $batchNo)->update($update);
        $fresh = Db::name(self::TABLE)->where('batch_no', $batchNo)->find() ?: array_merge($batch, $update);
        return [
            'batchNo' => $batchNo,
            'status' => (string)$fresh['status'],
            'handoverAt' => $fresh['handover_at'] ?? null,
            'departAt' => $fresh['depart_at'] ?? null,
            'handoverTempC' => $fresh['handover_temp_c'] !== null ? (float)$fresh['handover_temp_c'] : null,
            'handoverTempOk' => $fresh['handover_temp_ok'] !== null ? (int)$fresh['handover_temp_ok'] : null,
            'orderCount' => (int)($fresh['order_count'] ?? 0),
            'pieceCount' => (int)($fresh['piece_count'] ?? 0),
            'courier' => (string)($fresh['courier'] ?? ''),
            'courierPhone' => (string)($fresh['courier_phone'] ?? ''),
            'vehicle' => (string)($fresh['vehicle'] ?? ''),
            'postalCostTotal' => (float)($fresh['postal_cost_total'] ?? 0),
            'userPaidTotal' => (float)($fresh['user_paid_total'] ?? 0),
            'gapTotal' => (float)($fresh['gap_total'] ?? 0),
            'batch' => $fresh,
        ];
    }

    /**
     * 缺口台账汇总（P0 只记不扣；不写库）
     * 口径：postal_cost_total=Σ delivery_settlement_fee（0 时按 7+max(0,件数-3)*1 兜底）；
     *       user_paid_total=Σ pay_postage；gap_total=max(0, postal_cost_total - user_paid_total)。
     * 与 refreshCounts 同口径；order/件数/重量以单据码行（tag_seq=0 未作废）为准。
     * @return array{batchNo:string,orderCount:int,pieceCount:int,totalWeightKg:float,postalCostTotal:float,userPaidTotal:float,gapTotal:float,gapBearer:string,gapDeductEnabled:bool,deducted:bool}
     */
    public function gapSummary(string $batchNo): array
    {
        $batchNo = trim($batchNo);
        $batch = Db::name(self::TABLE)->where('batch_no', $batchNo)->find();
        if (!$batch) {
            throw new LogisticsException(LogisticsErrorCode::BATCH_NOT_FOUND, '批次不存在：' . $batchNo, ['batchNo' => $batchNo]);
        }
        $tags = Db::name('msd_logistics_tag')
            ->where('batch_no', $batchNo)->where('tag_seq', 0)->where('status', '<>', 'void')
            ->field('order_sn,order_id,qty,weight_per_unit')->select()->toArray();
        $orderMap = [];
        $pieceCount = 0;
        $totalWeight = 0.0;
        foreach ($tags as $t) {
            $sn = (string)$t['order_sn'];
            if ($sn === '') continue;
            $qty = max(0, (int)$t['qty']);
            $orderMap[$sn] = ['qty' => $qty, 'order_id' => (int)$t['order_id']];
            $pieceCount += $qty;
            $totalWeight += round($qty * (float)$t['weight_per_unit'], 2);
        }
        [$baseCost, $baseCount, $stepCost] = $this->postalRule();
        $postalCost = 0.0;
        $userPaid = 0.0;
        if ($orderMap) {
            $orders = Db::name('store_order')->whereIn('order_sn', array_keys($orderMap))
                ->field('order_sn,delivery_settlement_fee,pay_postage')->select()->toArray();
            $orderBySn = [];
            foreach ($orders as $o) $orderBySn[(string)$o['order_sn']] = $o;
            foreach ($orderMap as $sn => $meta) {
                $order = $orderBySn[$sn] ?? null;
                $pieces = max(1, (int)$meta['qty']);
                $fee = $order ? (float)$order['delivery_settlement_fee'] : 0.0;
                if ($fee <= 0) {
                    $fee = $baseCost + max(0, $pieces - $baseCount) * $stepCost;
                }
                $postalCost += $fee;
                $userPaid += $order ? (float)$order['pay_postage'] : 0.0;
            }
        }
        $postalCost = round($postalCost, 2);
        $userPaid = round($userPaid, 2);
        $gapTotal = max(0.0, round($postalCost - $userPaid, 2));
        $gapBearer = 'merchant';
        $gapDeductEnabled = false;
        try {
            $cfg = app()->make(\app\common\services\meishida\logistics\LogisticsConfigService::class);
            $gapBearer = $cfg->gapBearer();
            $gapDeductEnabled = $cfg->gapDeductEnabled();
        } catch (\Throwable $e) {
        }
        return [
            'batchNo' => $batchNo,
            'orderCount' => count($orderMap),
            'pieceCount' => $pieceCount,
            'totalWeightKg' => round($totalWeight, 2),
            'postalCostTotal' => $postalCost,
            'userPaidTotal' => $userPaid,
            'gapTotal' => $gapTotal,
            'gapBearer' => $gapBearer,
            'gapDeductEnabled' => $gapDeductEnabled,
            'deducted' => false,
        ];
    }
}
