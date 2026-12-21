<?php
// +----------------------------------------------------------------------
// | 每食达 5.3：同城配送台账（批次 / 逐单 / 周对账单）
// | 口径：邮政成本=delivery_settlement_fee，用户实付=pay_postage，缺口=成本−实付
// | 截单：每天 08:00（测试阶段每天一次）；08:00 后订单进入次日 08:00 批次
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Db;

class DeliveryLedgerRepository
{
    const BATCH = 'meishida_delivery_batch';
    const BATCH_ORDER = 'meishida_delivery_batch_order';
    const RECEIPT = 'meishida_delivery_receipt';
    const STATEMENT = 'meishida_postal_statement';
    const STATEMENT_ITEM = 'meishida_postal_statement_item';

    const SHIFT_NAMES = [1 => '08:00 班次', 2 => '14:00 班次（历史）'];
    const STATUS_TEXT = [0 => '待取货', 1 => '已取货', 2 => '配送中', 3 => '已送达', 4 => '异常'];
    const RECEIPT_TYPE_TEXT = [1 => '电子回单', 2 => '纸质回单'];

    /** 批次列表 */
    public function batches(array $where, int $page, int $limit): array
    {
        $q = Db::name(self::BATCH);
        if (!empty($where['start_date'])) $q->where('pickup_date', '>=', $where['start_date']);
        if (!empty($where['end_date'])) $q->where('pickup_date', '<=', $where['end_date']);
        if (isset($where['status']) && $where['status'] !== '' && $where['status'] !== null) {
            $q->where('status', (int)$where['status']);
        }
        $count = (int)(clone $q)->count();
        $list = $q->order('pickup_date desc,batch_id desc')->page($page, $limit)->select()->toArray();
        $receiptCount = [];
        if ($list) {
            $receiptRows = Db::name(self::RECEIPT)->whereIn('batch_id', array_column($list, 'batch_id'))
                ->field('batch_id,COUNT(*) AS c')->group('batch_id')->select()->toArray();
            $receiptCount = array_column($receiptRows, 'c', 'batch_id');
        }
        foreach ($list as &$row) {
            $row['shift_name'] = self::SHIFT_NAMES[(int)$row['shift_no']] ?? ('班次' . $row['shift_no']);
            $row['status_text'] = $this->batchStatusText((int)$row['status']);
            $row['receipt_count'] = (int)($receiptCount[$row['batch_id']] ?? 0);
        }
        unset($row);
        return ['count' => $count, 'list' => $list];
    }

    /** 批次详情 + 逐单 */
    public function batchDetail(int $batchId): array
    {
        $batch = Db::name(self::BATCH)->where('batch_id', $batchId)->find();
        if (!$batch) throw new ValidateException('批次不存在');
        $orders = Db::name(self::BATCH_ORDER)->where('batch_id', $batchId)
            ->order('id asc')->select()->toArray();
        $receipts = Db::name(self::RECEIPT)->where('batch_id', $batchId)
            ->order('receipt_id desc')->select()->toArray();
        $receiptMap = [];
        foreach ($receipts as &$receipt) {
            $images = json_decode((string)$receipt['images'], true);
            $receipt['images'] = is_array($images) ? array_values(array_filter($images)) : [];
            $receipt['receipt_type_text'] = self::RECEIPT_TYPE_TEXT[(int)$receipt['receipt_type']] ?? '回单';
            $receiptMap[(int)$receipt['order_id']][] = $receipt;
        }
        unset($receipt);
        foreach ($orders as &$order) {
            $order['status_text'] = $this->batchStatusText((int)$order['status']);
            $order['receipts'] = $receiptMap[(int)$order['order_id']] ?? [];
            $order['receipt_count'] = count($order['receipts']);
        }
        unset($order);
        $batch['shift_name'] = self::SHIFT_NAMES[(int)$batch['shift_no']] ?? '';
        $batch['status_text'] = $this->batchStatusText((int)$batch['status']);
        return ['batch' => $batch, 'orders' => $orders];
    }

    /** 更新逐单：运单号 / 状态 / 异常 */
    public function updateBatchOrder(int $id, array $data): array
    {
        $order = Db::name(self::BATCH_ORDER)->where('id', $id)->find();
        if (!$order) throw new ValidateException('批次订单不存在');
        $now = date('Y-m-d H:i:s');
        $update = ['update_time' => $now];
        if (array_key_exists('waybill_no', $data)) {
            $update['waybill_no'] = mb_substr(trim((string)$data['waybill_no']), 0, 50);
        }
        if (array_key_exists('status', $data) && $data['status'] !== '' && $data['status'] !== null) {
            $status = (int)$data['status'];
            if (!isset(self::STATUS_TEXT[$status])) throw new ValidateException('逐单状态不合法');
            $update['status'] = $status;
            if ($status === 3) $update['signed_at'] = $order['signed_at'] ?: $now;
        }
        if (array_key_exists('exception_type', $data)) {
            $update['exception_type'] = mb_substr(trim((string)$data['exception_type']), 0, 30);
        }
        if (array_key_exists('exception_remark', $data)) {
            $update['exception_remark'] = mb_substr(trim((string)$data['exception_remark']), 0, 255);
        }
        Db::name(self::BATCH_ORDER)->where('id', $id)->update($update);
        return ['id' => $id, 'update' => $update];
    }

    /** 上传回单（图片已由 /sys/upload/image 落库，这里只存关联） */
    public function uploadReceipt(int $id, array $images, int $receiptType, int $adminId, string $remark = ''): array
    {
        $order = Db::name(self::BATCH_ORDER)->where('id', $id)->find();
        if (!$order) throw new ValidateException('批次订单不存在');
        $images = array_values(array_filter(array_map(function ($src) {
            return trim((string)$src);
        }, $images)));
        if (!$images) throw new ValidateException('请上传回单图片');
        if (count($images) > 9) $images = array_slice($images, 0, 9);
        if (!isset(self::RECEIPT_TYPE_TEXT[$receiptType])) $receiptType = 1;
        $now = date('Y-m-d H:i:s');
        $receiptId = (int)Db::name(self::RECEIPT)->insertGetId([
            'batch_id' => (int)$order['batch_id'],
            'order_id' => (int)$order['order_id'],
            'waybill_no' => (string)$order['waybill_no'],
            'receipt_type' => $receiptType,
            'images' => json_encode($images, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'uploader_type' => 3,
            'uploader_id' => $adminId,
            'upload_time' => $now,
            'verify_status' => 0,
            'verify_remark' => mb_substr($remark, 0, 255),
            'create_time' => $now,
        ]);
        return ['receipt_id' => $receiptId, 'order_id' => (int)$order['order_id']];
    }

    /** 删除回单图片记录 */
    public function deleteReceipt(int $receiptId): array
    {
        $receipt = Db::name(self::RECEIPT)->where('receipt_id', $receiptId)->find();
        if (!$receipt) throw new ValidateException('回单不存在');
        Db::name(self::RECEIPT)->where('receipt_id', $receiptId)->delete();
        return ['receipt_id' => $receiptId];
    }

    /** 批次状态推进（向前级联逐单，异常单保留） */
    public function updateBatchStatus(int $batchId, int $status, string $remark = ''): array
    {
        $batch = Db::name(self::BATCH)->where('batch_id', $batchId)->find();
        if (!$batch) throw new ValidateException('批次不存在');
        if (!isset(self::STATUS_TEXT[$status])) throw new ValidateException('批次状态不合法');
        $now = date('Y-m-d H:i:s');
        $update = ['status' => $status, 'update_time' => $now];
        if ($remark !== '') $update['remark'] = mb_substr($remark, 0, 255);
        if ($status === 1 && empty($batch['pickup_time'])) $update['pickup_time'] = $now;
        Db::name(self::BATCH)->where('batch_id', $batchId)->update($update);
        if (in_array($status, [1, 2, 3], true)) {
            $orderUpdate = ['status' => $status, 'update_time' => $now];
            if ($status === 3) $orderUpdate['signed_at'] = $now;
            Db::name(self::BATCH_ORDER)->where('batch_id', $batchId)
                ->where('status', '<>', 4)->where('status', '<', $status)
                ->update($orderUpdate);
        }
        return ['batch_id' => $batchId, 'status' => $status];
    }

    /**
     * 生成批次：按截单时间归班次
     * @return array 统计与样例
     */
    public function generate(string $date = '', bool $dryRun = false): array
    {
        $date = $date ?: date('Y-m-d');
        $station = Db::name('delivery_station')->where('type', 3)->order('station_id asc')->find() ?: [];
        $stationId = (int)($station['station_id'] ?? 0);
        $cityName = (string)($station['city_name'] ?? '南宁市');

        // 08:00 后订单进次日 08:00 批次，因此回看前一天 08:00，保证不漏单
        $from = date('Y-m-d 08:00:00', strtotime($date . ' -1 day'));
        $to = $date . ' 23:59:59';
        $orders = Db::name('store_order')->where('paid', 1)->where('is_del', 0)
            ->where('delivery_settlement_fee', '>', 0)
            ->whereTime('create_time', 'between', [$from, $to])
            ->order('order_id asc')->select()->toArray();

        $exists = [];
        if ($orders) {
            $exists = Db::name(self::BATCH_ORDER)->whereIn('order_id', array_column($orders, 'order_id'))
                ->column('order_id');
            $exists = array_flip(array_map('intval', $exists));
        }

        $rule = app()->make(CityDeliveryRuleRepository::class)->get();
        $baseCost = (float)$rule['postal_base_cost'];
        $baseCount = max(1, (int)$rule['postal_base_count']);
        $stepCost = (float)$rule['postal_step_cost'];
        $batchMode = (string)$rule['cost_mode'] === 'batch';

        $groups = [];
        foreach ($orders as $order) {
            $oid = (int)$order['order_id'];
            if (isset($exists[$oid])) continue;
            [$pickupDate, $shift, $cutoff] = $this->slot((string)$order['create_time']);
            if ($pickupDate !== $date) continue;
            $key = $stationId . '|' . $pickupDate . '|' . $shift;
            if (!isset($groups[$key])) $groups[$key] = ['pickup_date' => $pickupDate, 'shift' => $shift, 'cutoff' => $cutoff, 'orders' => []];
            $groups[$key]['orders'][] = $order;
        }

        $result = ['date' => $date, 'dry_run' => $dryRun, 'scanned' => count($orders), 'skipped' => count($exists), 'created_batches' => 0, 'created_orders' => 0, 'batches' => []];
        foreach ($groups as $group) {
            $batchNo = 'PD' . str_replace('-', '', $group['pickup_date']) . '-' . $group['shift'] . '-' . $stationId;
            $existsBatch = Db::name(self::BATCH)->where('batch_no', $batchNo)->find();
            $plan = ['batch_no' => $batchNo, 'pickup_date' => $group['pickup_date'], 'shift' => $group['shift'], 'orders' => count($group['orders']), 'postal_cost' => 0.0, 'user_paid' => 0.0, 'gap' => 0.0, 'platform_profit' => 0.0];
            $items = [];
            $totalPieces = 0;
            foreach ($group['orders'] as $order) {
                $counts = Db::name('store_order_product')->where('order_id', (int)$order['order_id'])
                    ->field('SUM(product_num) AS pieces')->find() ?: [];
                $pieces = max(1, (int)($counts['pieces'] ?? 1));
                $standalone = $baseCost + max(0, $pieces - $baseCount) * $stepCost;
                $paid = round((float)$order['pay_postage'], 2);
                $items[] = [
                    'order_id' => (int)$order['order_id'],
                    'order_sn' => (string)$order['order_sn'],
                    'mer_id' => (int)$order['mer_id'],
                    'uid' => (int)$order['uid'],
                    'receiver_name' => (string)$order['real_name'],
                    'receiver_phone' => (string)$order['user_phone'],
                    'receiver_address' => (string)$order['user_address'],
                    'item_count' => $pieces,
                    'weight' => 0,
                    'postal_cost' => round($standalone, 2),
                    'user_paid' => $paid,
                    'gap_amount' => 0,
                ];
                $totalPieces += $pieces;
                $plan['user_paid'] += $paid;
            }
            $batchCost = $batchMode
                ? ($totalPieces > 0 ? $baseCost + max(0, $totalPieces - $baseCount) * $stepCost : 0.0)
                : array_sum(array_column($items, 'postal_cost'));
            $batchCost = round($batchCost, 2);
            $remaining = $batchCost;
            $lastIndex = count($items) - 1;
            foreach ($items as $i => &$item) {
                $share = $i === $lastIndex
                    ? $remaining
                    : round($batchCost * $item['item_count'] / max(1, $totalPieces), 2);
                $remaining = round($remaining - $share, 2);
                $item['cost_share'] = max(0, $share);
            }
            unset($item);
            // 商户费按商户在本批次的合计件数计：1 件 3.5（成本−用户费），2–3 件 7，>3 件 7+(n−3)
            $userFee = (float)$rule['user_fee'];
            if ($batchMode) {
                $merchantPieces = [];
                foreach ($items as $it) {
                    $merId = (int)$it['mer_id'];
                    $merchantPieces[$merId] = ($merchantPieces[$merId] ?? 0) + (int)$it['item_count'];
                }
                $merchantFees = [];
                foreach ($merchantPieces as $merId => $pieces) {
                    if ($pieces <= 1) $merchantFees[$merId] = max(0, round($baseCost - $userFee, 2));
                    elseif ($pieces <= $baseCount) $merchantFees[$merId] = round($baseCost, 2);
                    else $merchantFees[$merId] = round($baseCost + ($pieces - $baseCount) * $stepCost, 2);
                }
                $merchantRemaining = $merchantFees;
                $merchantLast = [];
                foreach ($items as $idx => $it) $merchantLast[(int)$it['mer_id']] = $idx;
                foreach ($items as $idx => &$it) {
                    $merId = (int)$it['mer_id'];
                    if (($merchantLast[$merId] ?? -1) === $idx) {
                        $fee = $merchantRemaining[$merId] ?? 0;
                    } else {
                        $fee = round(($merchantFees[$merId] ?? 0) * (int)$it['item_count'] / max(1, $merchantPieces[$merId] ?? 1), 2);
                        $merchantRemaining[$merId] = round(($merchantRemaining[$merId] ?? 0) - $fee, 2);
                    }
                    $it['gap_amount'] = max(0, $fee);
                    $plan['gap'] += $it['gap_amount'];
                }
                unset($it);
            } else {
                foreach ($items as &$it) {
                    $it['gap_amount'] = max(0, round((float)$it['postal_cost'] - (float)$it['user_paid'], 2));
                    $plan['gap'] += $it['gap_amount'];
                }
                unset($it);
            }
            $plan['postal_cost'] = $batchCost;
            $plan['user_paid'] = round($plan['user_paid'], 2);
            $plan['gap'] = round($plan['gap'], 2);
            $plan['platform_profit'] = $batchMode
                ? round(max(0, $plan['user_paid'] + $plan['gap'] - $batchCost), 2)
                : 0.0;
            $result['batches'][] = $plan;
            if ($dryRun) continue;

            Db::transaction(function () use ($existsBatch, $batchNo, $group, $stationId, $cityName, $items, $batchMode, $baseCost, $baseCount, $stepCost, &$result) {
                if ($existsBatch) {
                    $batchId = (int)$existsBatch['batch_id'];
                } else {
                    $batchId = (int)Db::name(self::BATCH)->insertGetId([
                        'batch_no' => $batchNo,
                        'station_id' => $stationId,
                        'city_name' => $cityName,
                        'pickup_date' => $group['pickup_date'],
                        'shift_no' => $group['shift'],
                        'cutoff_time' => $group['cutoff'],
                        'status' => 0,
                        'create_time' => date('Y-m-d H:i:s'),
                        'update_time' => date('Y-m-d H:i:s'),
                    ]);
                    $result['created_batches']++;
                }
                $now = date('Y-m-d H:i:s');
                foreach ($items as $row) {
                    if (Db::name(self::BATCH_ORDER)->where('order_id', $row['order_id'])->count()) continue;
                    Db::name(self::BATCH_ORDER)->insert($row + [
                        'batch_id' => $batchId,
                        'status' => 0,
                        'create_time' => $now,
                        'update_time' => $now,
                    ]);
                    // 平台同城按网点批次结算：配送单/订单成本改为批次分摊，保证骑手实付=批次成本
                    Db::name('delivery_order')->where('order_id', (int)$row['order_id'])
                        ->update(['settlement_fee' => (float)$row['cost_share']]);
                    Db::name('store_order')->where('order_id', (int)$row['order_id'])
                        ->update(['delivery_settlement_fee' => (float)$row['cost_share']]);
                    $result['created_orders']++;
                }
                $sum = Db::name(self::BATCH_ORDER)->where('batch_id', $batchId)
                    ->field('COUNT(*) c,SUM(item_count) pieces,SUM(postal_cost) postal,SUM(user_paid) paid,SUM(gap_amount) gap')
                    ->find() ?: [];
                $pieces = (int)($sum['pieces'] ?? 0);
                $paid = round((float)($sum['paid'] ?? 0), 2);
                $gap = round((float)($sum['gap'] ?? 0), 2);
                $batchCost = $batchMode
                    ? ($pieces > 0 ? $baseCost + max(0, $pieces - $baseCount) * $stepCost : 0.0)
                    : round((float)($sum['postal'] ?? 0), 2);
                $batchCost = round($batchCost, 2);
                Db::name(self::BATCH)->where('batch_id', $batchId)->update([
                    'order_count' => (int)($sum['c'] ?? 0),
                    'piece_count' => $pieces,
                    'postal_cost_total' => $batchCost,
                    'user_paid_total' => $paid,
                    'gap_total' => $gap,
                    'platform_profit' => $batchMode ? round(max(0, $paid + $gap - $batchCost), 2) : 0,
                    'update_time' => $now,
                ]);
            });
        }
        return $result;
    }

    /** 对账单列表 */
    public function statements(array $where, int $page, int $limit): array
    {
        $q = Db::name(self::STATEMENT);
        if (!empty($where['start_date'])) $q->where('period_start', '>=', $where['start_date']);
        if (!empty($where['end_date'])) $q->where('period_end', '<=', $where['end_date']);
        if (isset($where['status']) && $where['status'] !== '' && $where['status'] !== null) {
            $q->where('status', (int)$where['status']);
        }
        $count = (int)(clone $q)->count();
        $list = $q->order('period_start desc,stat_id desc')->page($page, $limit)->select()->toArray();
        foreach ($list as &$row) {
            $row['status_text'] = $this->statementStatusText((int)$row['status']);
        }
        unset($row);
        return ['count' => $count, 'list' => $list];
    }

    public function statementDetail(int $statId): array
    {
        $stat = Db::name(self::STATEMENT)->where('stat_id', $statId)->find();
        if (!$stat) throw new ValidateException('对账单不存在');
        $items = Db::name(self::STATEMENT_ITEM)->where('stat_id', $statId)->order('item_id asc')->select()->toArray();
        $stat['status_text'] = $this->statementStatusText((int)$stat['status']);
        return ['statement' => $stat, 'items' => $items];
    }

    /** 按自然周生成对账单（周一至周日） */
    public function generateStatements(string $start, string $end, bool $dryRun = false): array
    {
        $start = $start ?: date('Y-m-d', strtotime('monday last week'));
        $end = $end ?: date('Y-m-d', strtotime($start . ' +6 day'));
        $station = Db::name('delivery_station')->where('type', 3)->order('station_id asc')->find() ?: [];
        $stationId = (int)($station['station_id'] ?? 0);

        $result = ['start' => $start, 'end' => $end, 'dry_run' => $dryRun, 'created' => 0, 'skipped' => 0, 'statements' => []];
        $cursor = strtotime($start);
        $endTs = strtotime($end);
        while ($cursor <= $endTs) {
            $weekStart = date('Y-m-d', strtotime('monday this week', $cursor));
            $weekEnd = date('Y-m-d', strtotime($weekStart . ' +6 day'));
            $cursor = strtotime($weekEnd . ' +1 day');
            if ($weekEnd < $start || $weekStart > $end) continue;

            $statNo = 'PS' . str_replace('-', '', $weekStart) . '-' . str_replace('-', '', $weekEnd) . '-' . $stationId;
            $exists = Db::name(self::STATEMENT)->where('stat_no', $statNo)->find();
            $agg = Db::name(self::BATCH)->whereBetween('pickup_date', [$weekStart, $weekEnd])
                ->field('COUNT(*) batches,SUM(order_count) orders,SUM(postal_cost_total) postal,SUM(user_paid_total) paid,SUM(gap_total) gap')
                ->find() ?: [];
            $plan = [
                'stat_no' => $statNo,
                'period_start' => $weekStart,
                'period_end' => $weekEnd,
                'batch_count' => (int)($agg['batches'] ?? 0),
                'order_count' => (int)($agg['orders'] ?? 0),
                'postal_cost_total' => round((float)($agg['postal'] ?? 0), 2),
                'user_paid_total' => round((float)($agg['paid'] ?? 0), 2),
                'gap_total' => round((float)($agg['gap'] ?? 0), 2),
            ];
            if ($plan['batch_count'] <= 0 && !$exists) continue;
            $result['statements'][] = $plan;
            if ($dryRun) continue;
            if ($exists) { $result['skipped']++; continue; }

            Db::transaction(function () use ($statNo, $weekStart, $weekEnd, $stationId, $plan, &$result) {
                $cycleLabel = date('o', strtotime($weekStart)) . '年第' . date('W', strtotime($weekStart)) . '周';
                $statId = (int)Db::name(self::STATEMENT)->insertGetId([
                    'stat_no' => $statNo,
                    'period_start' => $weekStart,
                    'period_end' => $weekEnd,
                    'cycle_type' => 2,
                    'cycle_label' => $cycleLabel,
                    'station_id' => $stationId,
                    'batch_count' => $plan['batch_count'],
                    'order_count' => $plan['order_count'],
                    'postal_cost_total' => $plan['postal_cost_total'],
                    'user_paid_total' => $plan['user_paid_total'],
                    'gap_total' => $plan['gap_total'],
                    'adjust_amount' => 0,
                    'payable_amount' => $plan['gap_total'],
                    'status' => 0,
                    'create_time' => date('Y-m-d H:i:s'),
                    'update_time' => date('Y-m-d H:i:s'),
                ]);
                $rows = Db::name(self::BATCH_ORDER)->alias('bo')
                    ->leftJoin(self::BATCH . ' b', 'b.batch_id = bo.batch_id')
                    ->whereBetween('b.pickup_date', [$weekStart, $weekEnd])
                    ->field('bo.order_id,bo.order_sn,bo.waybill_no,IF(bo.cost_share>0,bo.cost_share,bo.postal_cost) AS postal_cost,bo.user_paid,bo.gap_amount')
                    ->select()->toArray();
                foreach ($rows as $row) {
                    Db::name(self::STATEMENT_ITEM)->insert([
                        'stat_id' => $statId,
                        'order_id' => (int)$row['order_id'],
                        'order_sn' => (string)$row['order_sn'],
                        'waybill_no' => (string)$row['waybill_no'],
                        'postal_cost' => (float)$row['postal_cost'],
                        'user_paid' => (float)$row['user_paid'],
                        'gap_amount' => (float)$row['gap_amount'],
                        'adjust_amount' => 0,
                        'remark' => '',
                    ]);
                }
                $result['created']++;
            });
        }
        return $result;
    }

    /** 调整金额（差异手动划分） */
    public function adjustStatement(int $statId, float $adjust, string $remark = ''): array
    {
        $stat = Db::name(self::STATEMENT)->where('stat_id', $statId)->find();
        if (!$stat) throw new ValidateException('对账单不存在');
        if ((int)$stat['status'] === 1) throw new ValidateException('已确认对账单不可调整');
        $adjust = round($adjust, 2);
        $payable = round((float)$stat['gap_total'] + $adjust, 2);
        Db::name(self::STATEMENT)->where('stat_id', $statId)->update([
            'adjust_amount' => $adjust,
            'payable_amount' => $payable,
            'remark' => mb_substr($remark, 0, 255),
            'update_time' => date('Y-m-d H:i:s'),
        ]);
        return ['stat_id' => $statId, 'adjust_amount' => $adjust, 'payable_amount' => $payable];
    }

    /** 确认对账单 */
    public function confirmStatement(int $statId, int $adminId, string $remark = ''): array
    {
        $stat = Db::name(self::STATEMENT)->where('stat_id', $statId)->find();
        if (!$stat) throw new ValidateException('对账单不存在');
        if ((int)$stat['status'] === 1) throw new ValidateException('对账单已确认');
        Db::name(self::STATEMENT)->where('stat_id', $statId)->update([
            'status' => 1,
            'confirm_by' => $adminId,
            'confirm_at' => date('Y-m-d H:i:s'),
            'remark' => $remark !== '' ? mb_substr($remark, 0, 255) : (string)$stat['remark'],
            'update_time' => date('Y-m-d H:i:s'),
        ]);
        return ['stat_id' => $statId, 'status' => 1];
    }

    private function slot(string $createTime): array
    {
        $ts = strtotime($createTime);
        $hour = (int)date('H', $ts);
        // 测试阶段每天一次截单：08:00 前归当日 08:00 班次，08:00 后归次日 08:00 班次
        if ($hour < 8) return [date('Y-m-d', $ts), 1, '08:00:00'];
        return [date('Y-m-d', strtotime('+1 day', $ts)), 1, '08:00:00'];
    }

    private function batchStatusText(int $status): string
    {
        return [0 => '待取货', 1 => '已取货', 2 => '配送中', 3 => '已送达', 4 => '异常'][$status] ?? ('状态' . $status);
    }

    private function statementStatusText(int $status): string
    {
        return [0 => '待确认', 1 => '已确认'][$status] ?? ('状态' . $status);
    }
}
