<?php
// +----------------------------------------------------------------------
// | 每食达 P3-1：邮政同城到团批次（按提货点/日期合批）
// | 计费：同一批次 7 + max(0, N−3) × 1，N=批次总件数
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Db;

class GroupDeliveryRepository
{
    const BATCH = 'meishida_group_delivery_batch';
    const BATCH_ORDER = 'meishida_group_delivery_batch_order';
    const GROUP_ORDER = 'meishida_group_order';
    const ACTIVITY = 'meishida_group_activity';
    const POINT = 'meishida_pickup_point';

    const STATUS_TEXT = [0 => '待取货', 1 => '已取货', 2 => '配送中', 3 => '已送达', 4 => '异常'];

    /** 生成/补齐某日到团批次 */
    public function generate(string $date = ''): array
    {
        $date = $date !== '' ? $date : date('Y-m-d');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) throw new ValidateException('日期格式应为 YYYY-MM-DD');

        $orders = Db::name(self::GROUP_ORDER)->alias('o')
            ->join('meishida_group_activity a', 'a.activity_id = o.activity_id')
            ->where('o.is_del', 0)->where('o.status', 1)->where('o.pickup_point_id', '>', 0)
            ->field('o.*,a.pickup_time,a.end_time,a.mer_id as activity_mer_id')
            ->order('o.order_id asc')->select()->toArray();
        $existIds = array_flip(array_map('intval', Db::name(self::BATCH_ORDER)->column('group_order_id')));

        $groups = [];
        foreach ($orders as $order) {
            if (isset($existIds[(int)$order['order_id']])) continue;
            $pickupDate = $order['pickup_time'] ? substr((string)$order['pickup_time'], 0, 10) : substr((string)$order['end_time'], 0, 10);
            if ($pickupDate !== $date) continue;
            $key = (int)$order['pickup_point_id'] . '|' . $pickupDate;
            if (!isset($groups[$key])) $groups[$key] = ['point_id' => (int)$order['pickup_point_id'], 'date' => $pickupDate, 'orders' => []];
            $groups[$key]['orders'][] = $order;
        }

        $summary = ['date' => $date, 'scanned' => count($orders), 'skipped' => count($existIds),
            'created_batches' => 0, 'created_orders' => 0, 'batches' => []];
        foreach ($groups as $group) {
            $point = Db::name(self::POINT)->where('point_id', $group['point_id'])->find() ?: [];
            $batchNo = 'GD' . str_replace('-', '', $group['date']) . '-' . $group['point_id'];
            $batch = Db::name(self::BATCH)->where('batch_no', $batchNo)->find();
            $now = date('Y-m-d H:i:s');
            if (!$batch) {
                $batchId = (int)Db::name(self::BATCH)->insertGetId([
                    'batch_no' => $batchNo,
                    'leader_uid' => (int)($point['leader_uid'] ?? 0),
                    'point_id' => $group['point_id'],
                    'point_name' => (string)($point['name'] ?? ''),
                    'point_address' => (string)($point['address'] ?? ''),
                    'city_name' => (string)($point['region_name'] ?? ''),
                    'pickup_date' => $group['date'],
                    'status' => 0,
                    'create_time' => $now, 'update_time' => $now,
                ]);
                $summary['created_batches']++;
            } else {
                $batchId = (int)$batch['batch_id'];
            }
            foreach ($group['orders'] as $order) {
                if (Db::name(self::BATCH_ORDER)->where('group_order_id', (int)$order['order_id'])->count()) continue;
                Db::name(self::BATCH_ORDER)->insert([
                    'batch_id' => $batchId,
                    'group_order_id' => (int)$order['order_id'],
                    'mer_id' => (int)($order['activity_mer_id'] ?? 0),
                    'order_sn' => (string)$order['order_sn'],
                    'uid' => (int)$order['uid'],
                    'contact_name' => (string)$order['contact_name'],
                    'phone' => (string)$order['phone'],
                    'address' => (string)$order['pickup_address'],
                    'item_count' => max(1, (int)$order['num']),
                    'postal_share' => 0,
                    'create_time' => $now, 'update_time' => $now,
                ]);
                $summary['created_orders']++;
            }
            $summary['batches'][] = $this->recalcBatch($batchId);
        }
        return $summary;
    }

    /** 重算批次件数、邮政成本、商户配送费与毛利，并分摊到订单 */
    public function recalcBatch(int $batchId): array
    {
        $rule = app()->make(CityDeliveryRuleRepository::class)->get();
        $baseCost = (float)$rule['postal_base_cost'];
        $baseCount = max(1, (int)$rule['postal_base_count']);
        $stepCost = (float)$rule['postal_step_cost'];

        $rows = Db::name(self::BATCH_ORDER)->where('batch_id', $batchId)->order('id asc')->select()->toArray();
        $totalPieces = 0;
        foreach ($rows as $row) $totalPieces += max(1, (int)$row['item_count']);
        $cost = $totalPieces > 0 ? round($baseCost + max(0, $totalPieces - $baseCount) * $stepCost, 2) : 0.0;

        // 1) 邮政成本按件分摊
        $remaining = $cost;
        $lastIndex = count($rows) - 1;
        $postalShares = [];
        foreach ($rows as $index => $row) {
            $share = $index === $lastIndex
                ? $remaining
                : round($cost * max(1, (int)$row['item_count']) / max(1, $totalPieces), 2);
            $remaining = round($remaining - $share, 2);
            $postalShares[(int)$row['id']] = max(0, $share);
        }

        // 2) 商户配送费：按商户在本批次的合计件数计费
        $merchantPieces = [];
        foreach ($rows as $row) {
            $merId = (int)($row['mer_id'] ?? 0);
            $merchantPieces[$merId] = ($merchantPieces[$merId] ?? 0) + max(1, (int)$row['item_count']);
        }
        $merchantFees = [];
        foreach ($merchantPieces as $merId => $pieces) {
            if ($pieces <= 0) $merchantFees[$merId] = 0.0;
            elseif ($pieces <= $baseCount) $merchantFees[$merId] = $baseCost;
            else $merchantFees[$merId] = $baseCost + ($pieces - $baseCount) * $stepCost;
        }

        // 3) 商户费按件分摊到订单；毛利=商户费-邮政成本分摊
        $merchantRemaining = [];
        foreach ($merchantFees as $merId => $fee) $merchantRemaining[$merId] = round($fee, 2);
        $merchantLast = [];
        foreach ($rows as $row) $merchantLast[(int)($row['mer_id'] ?? 0)] = (int)$row['id'];
        $now = date('Y-m-d H:i:s');
        foreach ($rows as $row) {
            $id = (int)$row['id'];
            $merId = (int)($row['mer_id'] ?? 0);
            $pieces = max(1, (int)$row['item_count']);
            $fee = 0.0;
            if (($merchantLast[$merId] ?? 0) === $id) {
                $fee = $merchantRemaining[$merId] ?? 0.0;
            } else {
                $fee = round(($merchantFees[$merId] ?? 0) * $pieces / max(1, $merchantPieces[$merId] ?? 1), 2);
                $merchantRemaining[$merId] = round(($merchantRemaining[$merId] ?? 0) - $fee, 2);
            }
            $postalShare = $postalShares[$id] ?? 0.0;
            Db::name(self::BATCH_ORDER)->where('id', $id)->update([
                'postal_share' => $postalShare,
                'merchant_fee' => max(0, $fee),
                'margin' => round($fee - $postalShare, 2),
                'update_time' => $now,
            ]);
        }

        $merchantFeeTotal = round(array_sum($merchantFees), 2);
        $orderIds = [];
        foreach ($rows as $row) {
            if ((int)($row['group_order_id'] ?? 0) > 0) $orderIds[] = (int)$row['group_order_id'];
        }
        $userFreightTotal = $orderIds
            ? round((float)Db::name('meishida_group_order')->whereIn('order_id', $orderIds)->sum('freight'), 2)
            : 0.0;
        $margin = round($merchantFeeTotal + $userFreightTotal - $cost, 2);
        // 平台不出配送费：不再产生 platform_subsidy；负差通过 shortfall_amount 向商户/团长补收
        $subsidy = 0.0;
        Db::name(self::BATCH)->where('batch_id', $batchId)->update([
            'order_count' => count($rows), 'piece_count' => $totalPieces,
            'postal_cost' => $cost, 'merchant_fee_total' => $merchantFeeTotal,
            'user_freight_total' => $userFreightTotal,
            'platform_subsidy' => $subsidy, 'margin' => $margin,
            'update_time' => $now,
        ]);
        $batch = Db::name(self::BATCH)->where('batch_id', $batchId)->find() ?: [];
        return $this->formatBatch($batch);
    }

    public function leaderList(int $uid): array
    {
        $rows = Db::name(self::BATCH)->where('leader_uid', $uid)->order('batch_id desc')->limit(100)->select()->toArray();
        $list = [];
        foreach ($rows as $row) $list[] = $this->formatBatch($row);
        return ['list' => $list, 'delivery_rule' => app()->make(CityDeliveryRuleRepository::class)->get()];
    }

    public function detail(int $batchId, int $uid = 0): array
    {
        $batch = Db::name(self::BATCH)->where('batch_id', $batchId)->find();
        if (!$batch) throw new ValidateException('批次不存在');
        if ($uid > 0 && (int)$batch['leader_uid'] !== $uid) throw new ValidateException('无权查看该批次');
        $orders = Db::name(self::BATCH_ORDER)->where('batch_id', $batchId)->order('id asc')->select()->toArray();
        foreach ($orders as &$order) {
            $order['item_count'] = (int)$order['item_count'];
            $order['postal_share'] = round((float)$order['postal_share'], 2);
            $order['merchant_fee'] = round((float)($order['merchant_fee'] ?? 0), 2);
            $order['margin'] = round((float)($order['margin'] ?? 0), 2);
        }
        unset($order);
        return ['batch' => $this->formatBatch($batch), 'orders' => $orders];
    }

    public function updateStatus(int $uid, int $batchId, int $status, string $remark = ''): array
    {
        if (!in_array($status, [1, 2, 3, 4], true)) throw new ValidateException('状态无效');
        $batch = Db::name(self::BATCH)->where('batch_id', $batchId)->find();
        if (!$batch) throw new ValidateException('批次不存在');
        if ($uid > 0 && (int)$batch['leader_uid'] !== $uid) throw new ValidateException('无权操作该批次');
        Db::name(self::BATCH)->where('batch_id', $batchId)->update([
            'status' => $status,
            'remark' => mb_substr($remark, 0, 255),
            'update_time' => date('Y-m-d H:i:s'),
        ]);
        return ['batch_id' => $batchId, 'status' => $status, 'status_text' => self::STATUS_TEXT[$status]];
    }

    public function adminList(array $where, int $page, int $limit): array
    {
        $query = Db::name(self::BATCH)->alias('b')
            ->leftJoin('user u', 'u.uid = b.leader_uid')->where('b.batch_id', '>', 0);
        if (!empty($where['status']) || (isset($where['status']) && $where['status'] === '0')) {
            $query->where('b.status', (int)$where['status']);
        }
        if (!empty($where['keyword'])) {
            $kw = '%' . trim((string)$where['keyword']) . '%';
            $query->where(function ($q) use ($kw) {
                $q->whereLike('b.batch_no', $kw)->whereOr('b.point_name', 'like', $kw)
                    ->whereOr('u.nickname', 'like', $kw);
            });
        }
        $count = (int)(clone $query)->count();
        $rows = $query->field('b.*,u.nickname')->order('b.batch_id desc')
            ->page($page, $limit)->select()->toArray();
        $list = [];
        foreach ($rows as $row) {
            $item = $this->formatBatch($row);
            $item['nickname'] = (string)($row['nickname'] ?? '');
            $list[] = $item;
        }
        return ['count' => $count, 'list' => $list];
    }

    // ---------------- 回单 ----------------

    public function saveReceipt(int $batchId, int $uid, array $data): array
    {
        $batch = Db::name(self::BATCH)->where('batch_id', $batchId)->find();
        if (!$batch) throw new ValidateException('批次不存在');
        if ($uid > 0 && (int)$batch['leader_uid'] !== $uid) throw new ValidateException('无权操作该批次');
        $type = (int)($data['type'] ?? 1);
        if (!in_array($type, [1, 2], true)) $type = 1;
        $images = $data['images'] ?? [];
        if (is_string($images)) $images = array_filter(explode(',', $images));
        $images = array_values(array_filter(array_map('trim', (array)$images)));
        $signer = mb_substr(trim((string)($data['signer'] ?? '')), 0, 32);
        if (!$images) throw new ValidateException('请上传回单照片');
        $now = date('Y-m-d H:i:s');
        $id = (int)Db::name('meishida_group_delivery_receipt')->insertGetId([
            'batch_id' => $batchId, 'type' => $type,
            'images' => json_encode($images, JSON_UNESCAPED_UNICODE),
            'signer' => $signer, 'signed_at' => $now,
            'remark' => mb_substr(trim((string)($data['remark'] ?? '')), 0, 255),
            'create_time' => $now, 'update_time' => $now,
        ]);
        return ['receipt_id' => $id];
    }

    public function receipts(int $batchId, int $uid = 0): array
    {
        $batch = Db::name(self::BATCH)->where('batch_id', $batchId)->find();
        if (!$batch) throw new ValidateException('批次不存在');
        if ($uid > 0 && (int)$batch['leader_uid'] !== $uid) throw new ValidateException('无权查看该批次');
        $rows = Db::name('meishida_group_delivery_receipt')->where('batch_id', $batchId)
            ->order('receipt_id desc')->select()->toArray();
        foreach ($rows as &$row) {
            $row['images'] = json_decode((string)$row['images'], true) ?: [];
            $row['type_text'] = (int)$row['type'] === 2 ? '纸质回单' : '电子回单';
        }
        unset($row);
        return ['list' => $rows];
    }

    // ---------------- 对账单 ----------------

    public function generateStatement(string $month): array
    {
        if (!preg_match('/^\d{4}-\d{2}$/', $month)) throw new ValidateException('月份格式应为 YYYY-MM');
        $start = $month . '-01';
        $end = date('Y-m-t', strtotime($start));
        $batches = Db::name(self::BATCH)->whereBetween('pickup_date', [$start, $end])
            ->order('pickup_date asc,batch_id asc')->select()->toArray();
        $now = date('Y-m-d H:i:s');
        $row = [
            'batch_count' => count($batches),
            'order_count' => array_sum(array_map(function ($b) { return (int)$b['order_count']; }, $batches)),
            'piece_count' => array_sum(array_map(function ($b) { return (int)$b['piece_count']; }, $batches)),
            'postal_cost' => round(array_sum(array_map(function ($b) { return (float)$b['postal_cost']; }, $batches)), 2),
            'merchant_fee' => round(array_sum(array_map(function ($b) { return (float)$b['merchant_fee_total']; }, $batches)), 2),
            'platform_subsidy' => round(array_sum(array_map(function ($b) { return (float)$b['platform_subsidy']; }, $batches)), 2),
            'margin' => round(array_sum(array_map(function ($b) { return (float)$b['margin']; }, $batches)), 2),
            'update_time' => $now,
        ];
        $exists = Db::name('meishida_group_postal_statement')->where('month', $month)->find();
        if ($exists) {
            $statementId = (int)$exists['statement_id'];
            Db::name('meishida_group_postal_statement')->where('statement_id', $statementId)->update($row);
        } else {
            $statementId = (int)Db::name('meishida_group_postal_statement')->insertGetId($row + [
                'statement_no' => 'GP' . str_replace('-', '', $month) . mt_rand(100, 999),
                'month' => $month, 'status' => 0,
                'create_time' => $now,
            ]);
        }
        Db::name('meishida_group_postal_statement_item')->where('statement_id', $statementId)->delete();
        foreach ($batches as $batch) {
            Db::name('meishida_group_postal_statement_item')->insert([
                'statement_id' => $statementId, 'batch_id' => (int)$batch['batch_id'],
                'batch_no' => (string)$batch['batch_no'], 'point_name' => (string)$batch['point_name'],
                'pickup_date' => $batch['pickup_date'],
                'piece_count' => (int)$batch['piece_count'], 'postal_cost' => (float)$batch['postal_cost'],
                'merchant_fee' => (float)$batch['merchant_fee_total'], 'margin' => (float)$batch['margin'],
                'create_time' => $now,
            ]);
        }
        return ['statement_id' => $statementId, 'month' => $month] + $row;
    }

    public function statementList(int $page, int $limit): array
    {
        $count = (int)Db::name('meishida_group_postal_statement')->count();
        $rows = Db::name('meishida_group_postal_statement')->order('month desc')
            ->page($page, $limit)->select()->toArray();
        foreach ($rows as &$row) $row = $this->formatStatement($row);
        unset($row);
        return ['count' => $count, 'list' => $rows];
    }

    public function statementDetail(int $statementId): array
    {
        $row = Db::name('meishida_group_postal_statement')->where('statement_id', $statementId)->find();
        if (!$row) throw new ValidateException('对账单不存在');
        $items = Db::name('meishida_group_postal_statement_item')->where('statement_id', $statementId)
            ->order('pickup_date asc,item_id asc')->select()->toArray();
        return ['statement' => $this->formatStatement($row), 'items' => $items];
    }

    public function confirmStatement(int $statementId, int $status): array
    {
        if (!in_array($status, [1, 2], true)) throw new ValidateException('状态无效');
        $row = Db::name('meishida_group_postal_statement')->where('statement_id', $statementId)->find();
        if (!$row) throw new ValidateException('对账单不存在');
        Db::name('meishida_group_postal_statement')->where('statement_id', $statementId)->update([
            'status' => $status, 'update_time' => date('Y-m-d H:i:s'),
        ]);
        return ['statement_id' => $statementId, 'status' => $status];
    }

    private function formatStatement(array $row): array
    {
        $status = (int)($row['status'] ?? 0);
        return [
            'statement_id' => (int)$row['statement_id'],
            'statement_no' => (string)$row['statement_no'],
            'month' => (string)$row['month'],
            'batch_count' => (int)$row['batch_count'],
            'order_count' => (int)$row['order_count'],
            'piece_count' => (int)$row['piece_count'],
            'postal_cost' => round((float)$row['postal_cost'], 2),
            'merchant_fee' => round((float)$row['merchant_fee'], 2),
            'platform_subsidy' => round((float)$row['platform_subsidy'], 2),
            'margin' => round((float)$row['margin'], 2),
            'status' => $status,
            'status_text' => [0 => '待确认', 1 => '已确认', 2 => '已结算'][$status] ?? '未知',
            'remark' => (string)$row['remark'],
            'create_time' => (string)$row['create_time'],
        ];
    }

    private function formatBatch(array $row): array
    {
        $status = (int)($row['status'] ?? 0);
        $rule = app()->make(CityDeliveryRuleRepository::class)->get();
        $minPieces = max(1, (int)$rule['group_min_pieces']);
        $pieceCount = (int)($row['piece_count'] ?? 0);
        $leaderTip = '';
        if ($pieceCount > 0 && $pieceCount < $minPieces) {
            $leaderTip = str_replace(
                ['{count}', '{cost}'],
                [(string)$minPieces, number_format((float)$rule['postal_base_cost'], 2, '.', '')],
                (string)$rule['group_prompt_text']
            );
        }
        $margin = round((float)($row['margin'] ?? 0), 2);
        return [
            'batch_id' => (int)($row['batch_id'] ?? 0),
            'batch_no' => (string)($row['batch_no'] ?? ''),
            'leader_uid' => (int)($row['leader_uid'] ?? 0),
            'point_id' => (int)($row['point_id'] ?? 0),
            'point_name' => (string)($row['point_name'] ?? ''),
            'point_address' => (string)($row['point_address'] ?? ''),
            'city_name' => (string)($row['city_name'] ?? ''),
            'pickup_date' => (string)($row['pickup_date'] ?? ''),
            'order_count' => (int)($row['order_count'] ?? 0),
            'piece_count' => $pieceCount,
            'postal_cost' => round((float)($row['postal_cost'] ?? 0), 2),
            'merchant_fee_total' => round((float)($row['merchant_fee_total'] ?? 0), 2),
            'user_freight_total' => round((float)($row['user_freight_total'] ?? 0), 2),
            'platform_subsidy' => round((float)($row['platform_subsidy'] ?? 0), 2),
            'margin' => $margin,
            'shortfall_amount' => $margin < 0 ? round(-$margin, 2) : 0.0,
            'group_min_pieces' => $minPieces,
            'leader_tip' => $leaderTip,
            'status' => $status,
            'status_text' => self::STATUS_TEXT[$status] ?? '未知',
            'remark' => (string)($row['remark'] ?? ''),
            'create_time' => (string)($row['create_time'] ?? ''),
        ];
    }
}
