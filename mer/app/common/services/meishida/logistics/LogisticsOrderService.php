<?php
// +----------------------------------------------------------------------
// | 每食达 B3：同城订单列表查询服务（商户端/平台端共用）
// | OWNER: b3-be-flow-a
// | 路由：GET /api/meishida/logistics/merchant/orders（商户员工）
// |       GET /mer/meishida/logistics/orders（PC 商户）
// |       GET /sys/meishida/logistics/orders（平台运营）
// | 口径：仅同城平台配送（order_type=2 且 city_delivery_type=3）；仅本 mer_id（商户端）；
// |       status 过滤 logistics_status（wait_print/printed/received/sorted/handed/delivering/delivered/signed/completed/exception）；
// |       date 过滤下单日期 YYYY-MM-DD；keyword 匹配订单号/收货人/手机号/地址；分页 page/limit。
// |       手机号脱敏（商户/小程序）；平台端可带完整 phone（receiverPhone）。
// | V5.14（G-04）：每行补服务端剩余时长 5 字段（两名端同源、字段名一致）：
// |       shift（morning/noon）、cutoff_at（本班截单时刻）、deadline_at（承诺送达时刻）、
// |       left_seconds（距 deadline 秒数，已过期 <0）、late_minutes（超时分钟，>=0）。
// |       口径来自 LogisticsSupport::slotRules()/deliverySlotFrom()/remainingFrom()，
// |       时区 Asia/Shanghai；前端不再自算（禁止 DB UTC 直接相减）。返回体另带 server_time/timezone。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\logistics;

use think\facade\Db;

class LogisticsOrderService
{
    const STATUS_TEXT = [
        'wait_print' => '待打单',
        'printed' => '已打单',
        'received' => '冷库已收货',
        'sorted' => '已分拣',
        'handed' => '已交邮政',
        'delivering' => '运输中',
        'delivered' => '已送达',
        'signed' => '已签收',
        'completed' => '已完成',
        'exception' => '异常',
        '' => '未进入履约',
    ];

    const ALLOWED_STATUS = ['wait_print', 'printed', 'received', 'sorted', 'handed', 'delivering', 'delivered', 'signed', 'completed', 'exception'];

    /**
     * 商户/平台订单列表
     * @param array $query status/date/page/limit/keyword/merId
     * @param array $scope ['mer_id'=>int（>0 仅本商户；0=平台全量）, 'platform'=>bool, 'mask_phone'=>bool]
     * @return array{count:int,list:array,page:int,limit:int}
     */
    public function orders(array $query, array $scope = []): array
    {
        $page = max(1, (int)($query['page'] ?? 1));
        $limit = min(100, max(1, (int)($query['limit'] ?? 20)));
        $nowTs = time();
        $count = (int)$this->buildQuery($query, $scope)->count();
        $rows = $this->buildQuery($query, $scope)
            ->order('order_id desc')->page($page, $limit)->select()->toArray();
        $list = $this->formatRows($rows, $scope, $nowTs);
        return [
            'count' => $count,
            'list' => $list,
            'page' => $page,
            'limit' => $limit,
            // 服务端时钟/时区（V5.14）：前端只做展示，不再用本地时钟推算剩余时长
            'server_time' => LogisticsSupport::moment($nowTs)->format('Y-m-d H:i:s'),
            'timezone' => LogisticsSupport::TZ,
        ];
    }

    private function buildQuery(array $query, array $scope)
    {
        $q = Db::name('store_order')
            ->where('order_type', 2)
            ->where('city_delivery_type', 3)
            ->where('is_del', 0);
        if (!empty($scope['mer_id'])) {
            $q->where('mer_id', (int)$scope['mer_id']);
        } elseif (!empty($query['merId'])) {
            $q->where('mer_id', (int)$query['merId']);
        }
        $status = trim((string)($query['status'] ?? ''));
        if ($status !== '') {
            if (!in_array($status, self::ALLOWED_STATUS, true)) {
                throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, 'status 不合法：' . $status);
            }
            if ($status === 'exception') {
                // 异常：未结案异常单涉及的订单（logistics_status 仍可为原态）
                $sns = Db::name('msd_logistics_exception')->whereIn('status', [0, 1, 2])
                    ->distinct(true)->column('order_sn');
                if (!$sns) {
                    $q->whereRaw('1 = 0');
                } else {
                    $q->whereIn('order_sn', $sns);
                }
            } else {
                $q->where('logistics_status', $status);
            }
        }
        $date = trim((string)($query['date'] ?? ''));
        if ($date !== '') {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, 'date 格式应为 YYYY-MM-DD');
            }
            $q->whereTime('create_time', 'between', [$date . ' 00:00:00', $date . ' 23:59:59']);
        }
        $keyword = trim((string)($query['keyword'] ?? ''));
        if ($keyword !== '') {
            $like = '%' . addcslashes($keyword, '%_\\') . '%';
            $q->where(function ($sub) use ($like) {
                $sub->whereLike('order_sn', $like)
                    ->whereOr('real_name', 'like', $like)
                    ->whereOr('user_phone', 'like', $like)
                    ->whereOr('user_address', 'like', $like);
            });
        }
        return $q;
    }

    private function formatRows(array $rows, array $scope, ?int $nowTs = null): array
    {
        if (!$rows) return [];
        $nowTs = $nowTs ?? time();
        $orderSns = array_values(array_unique(array_map(function ($r) { return (string)$r['order_sn']; }, $rows)));
        $orderIds = array_values(array_unique(array_map(function ($r) { return (int)$r['order_id']; }, $rows)));
        $merIds = array_values(array_unique(array_map(function ($r) { return (int)$r['mer_id']; }, $rows)));
        // 件数（订单商品行 Σproduct_num；无商品行回退 total_num）
        $pieceMap = [];
        $tagMap = [];
        $excMap = [];
        $lastNodeMap = [];
        try {
            $prodRows = Db::name('store_order_product')->whereIn('order_id', $orderIds)
                ->field('order_id,product_num')->select()->toArray();
            foreach ($prodRows as $p) {
                $oid = (int)$p['order_id'];
                $pieceMap[$oid] = ($pieceMap[$oid] ?? 0) + max(1, (int)$p['product_num']);
            }
        } catch (\Throwable $e) {
        }
        try {
            $tags = Db::name('msd_logistics_tag')->whereIn('order_sn', $orderSns)->where('tag_seq', 0)
                ->field('order_sn,tag_no,logistics_no,print_count,status,batch_no,qty,printed_at,waybill_no,receipt_images,receipt_uploaded_at,product_name,spec,weight_per_unit,temp_zone,print_task_id')->select()->toArray();
            foreach ($tags as $t) $tagMap[(string)$t['order_sn']] = $t;
        } catch (\Throwable $e) {
        }
        // 打单来源（tag.print_task_id → print_task.print_source）
        $printSourceMap = [];
        $taskIds = [];
        foreach ($tagMap as $t) {
            $tid = (int)($t['print_task_id'] ?? 0);
            if ($tid > 0) $taskIds[] = $tid;
        }
        if ($taskIds) {
            try {
                $printSourceMap = Db::name('msd_print_task')->whereIn('task_id', array_values(array_unique($taskIds)))
                    ->column('print_source', 'task_id');
            } catch (\Throwable $e) {
            }
        }
        // 批次站区/线路（batch_no → batch）
        $batchMap = [];
        $batchNos = [];
        foreach ($rows as $r) {
            $bn = (string)($r['logistics_batch_no'] ?? '');
            if ($bn !== '') $batchNos[] = $bn;
        }
        if ($batchNos) {
            try {
                $brows = Db::name('msd_logistics_batch')->whereIn('batch_no', array_values(array_unique($batchNos)))
                    ->field('batch_no,station_code,station_name,route_line,session,delivery_date')->select()->toArray();
                foreach ($brows as $b) $batchMap[(string)$b['batch_no']] = $b;
            } catch (\Throwable $e) {
            }
        }
        try {
            $excs = Db::name('msd_logistics_exception')->whereIn('order_sn', $orderSns)->whereIn('status', [0, 1, 2])
                ->field('order_sn,type,status')->select()->toArray();
            foreach ($excs as $e) {
                $sn = (string)$e['order_sn'];
                if (!isset($excMap[$sn])) $excMap[$sn] = [];
                $excMap[$sn][] = (string)$e['type'];
            }
        } catch (\Throwable $e) {
        }
        try {
            $nodes = Db::name('msd_logistics_node')->whereIn('order_sn', $orderSns)->where('op', 'advance')
                ->where('node', '<>', 'exception')->field('order_sn,scanned_at,node_id')->select()->toArray();
            foreach ($nodes as $n) {
                $sn = (string)$n['order_sn'];
                $ts = (string)$n['scanned_at'];
                if (!isset($lastNodeMap[$sn]) || $ts > $lastNodeMap[$sn]) $lastNodeMap[$sn] = $ts;
            }
        } catch (\Throwable $e) {
        }
        $merNames = [];
        if ($merIds) {
            try {
                $merNames = Db::name('merchant')->whereIn('mer_id', $merIds)->column('mer_name', 'mer_id');
            } catch (\Throwable $e) {
            }
        }
        $reprintMax = 3;
        try {
            $reprintMax = app()->make(LogisticsConfigService::class)->reprintMax();
        } catch (\Throwable $e) {
        }
        $maskPhone = !empty($scope['mask_phone']);
        // 剩余时长口径规则（一次读配置，逐行纯函数计算，零额外查询）
        $slotRules = LogisticsSupport::slotRules();
        /** @var LogisticsPrintService $printService */
        $printService = app()->make(LogisticsPrintService::class);
        $list = [];
        foreach ($rows as $r) {
            $oid = (int)$r['order_id'];
            $sn = (string)$r['order_sn'];
            $ls = (string)$r['logistics_status'];
            $tag = $tagMap[$sn] ?? null;
            $excTypes = $excMap[$sn] ?? [];
            $pieces = $pieceMap[$oid] ?? max(1, (int)$r['total_num']);
            $phone = (string)$r['user_phone'];
            $printCount = $tag ? (int)$tag['print_count'] : 0;
            $merId = (int)$r['mer_id'];
            $printSource = '';
            if ($tag) {
                $tid = (int)($tag['print_task_id'] ?? 0);
                $printSource = (string)($printSourceMap[$tid] ?? '');
            }
            $info = null;
            if (!$tag) {
                $info = $printService->productInfo($r);
            }
            $productSummary = $tag ? (string)($tag['product_name'] ?? '') : (string)($info['productName'] ?? '');
            $spec = $tag ? (string)($tag['spec'] ?? '') : (string)($info['spec'] ?? '');
            $weightPerUnit = $tag ? (float)($tag['weight_per_unit'] ?? 0) : (float)($info['weightPerUnit'] ?? 0);
            $tempZone = $tag ? (string)($tag['temp_zone'] ?? 'frozen') : (string)($info['tempZone'] ?? 'frozen');
            $pieceCount = $tag ? (int)$tag['qty'] : (int)($info['pieces'] ?? $pieces);
            $weightKg = round($pieceCount * $weightPerUnit, 2);
            $batch = $batchMap[(string)$r['logistics_batch_no']] ?? null;
            $statusText = self::STATUS_TEXT[$ls] ?? $ls;
            if ($ls === 'exception') $statusText = '异常';
            // ---- 服务端剩余时长（G-04）：已归批以批次 session/delivery_date 为准，否则按截单归班 ----
            if ($batch && (string)($batch['delivery_date'] ?? '') !== '') {
                $deliveryDate = substr((string)$batch['delivery_date'], 0, 10);
                $shift = ((string)($batch['session'] ?? '')) === 'noon' ? 'noon' : 'morning';
            } else {
                $slot = LogisticsSupport::deliverySlotFrom($slotRules, (string)($r['create_time'] ?? ''), $nowTs);
                $deliveryDate = $slot['delivery_date'];
                $shift = $slot['shift'];
            }
            $remaining = LogisticsSupport::remainingFrom($slotRules, $deliveryDate, $shift, $nowTs);
            $item = [
                'orderSn' => $sn,
                'orderId' => $oid,
                'merId' => $merId,
                'merName' => (string)($merNames[$merId] ?? ''),
                'status' => (int)$r['status'],
                'orderStatus' => (int)$r['status'],
                'paid' => (int)$r['paid'],
                'logisticsStatus' => $ls,
                'statusText' => $statusText,
                'logisticsStatusText' => $statusText,
                'logisticsNode' => (string)$r['logistics_node'],
                'logisticsNo' => (string)$r['logistics_no'],
                'logisticsBatchNo' => (string)$r['logistics_batch_no'],
                'receiverName' => (string)$r['real_name'],
                'receiverPhone' => $maskPhone ? $this->maskPhone($phone) : $phone,
                'phoneMasked' => $this->maskPhone($phone),
                'receiverAddress' => (string)$r['user_address'],
                'address' => (string)$r['user_address'],
                'pieceCount' => $pieceCount,
                'totalNum' => (int)$r['total_num'],
                'productSummary' => $productSummary,
                'spec' => $spec,
                'weightKg' => $weightKg,
                'weightPerUnit' => $weightPerUnit,
                'tempZone' => $tempZone,
                'stationCode' => $batch ? (string)$batch['station_code'] : '',
                'stationName' => $batch ? (string)$batch['station_name'] : '',
                'routeLine' => $batch ? (string)$batch['route_line'] : '',
                'payPrice' => round((float)$r['pay_price'], 2),
                'payPostage' => round((float)$r['pay_postage'], 2),
                'deliverySettlementFee' => round((float)$r['delivery_settlement_fee'], 2),
                'remark' => (string)$r['remark'],
                'latestAt' => $r['logistics_updated_at'] ?: ($lastNodeMap[$sn] ?? ($r['create_time'] ?? null)),
                'createTime' => $r['create_time'] ?? null,
                'payTime' => $r['pay_time'] ?? null,
                'exceptionActive' => count($excTypes) > 0,
                'exceptionTypes' => $excTypes,
                'printSource' => $printSource,
                'printCount' => $printCount,
                'reprintCount' => $printCount,
                'reprintMax' => $reprintMax,
                'remaining' => max(0, $reprintMax - $printCount),
                'tagNo' => $tag ? (string)$tag['tag_no'] : '',
                'waybillNo' => $tag ? (string)$tag['waybill_no'] : '',
                'receiptUploaded' => $tag ? ((string)$tag['receipt_uploaded_at'] !== '') : false,
                'canPrint' => $ls === 'wait_print',
                'canReprint' => $ls === 'printed' && $printCount < $reprintMax,
                // ---- V5.14 · G-04 剩余时长（两端口径一致，字段名与任务契约一致）----
                'shift' => $remaining['shift'],
                'cutoff_at' => $remaining['cutoff_at'],
                'deadline_at' => $remaining['deadline_at'],
                'left_seconds' => $remaining['left_seconds'],
                'late_minutes' => $remaining['late_minutes'],
            ];
            // 回单照片仅平台/仓端需要（商户端不下发回单照片，避免无关数据）
            if (!empty($scope['platform'])) {
                $receiptImages = null;
                if ($tag && (string)($tag['receipt_images'] ?? '') !== '') {
                    $decoded = json_decode((string)$tag['receipt_images'], true);
                    $receiptImages = is_array($decoded) ? $decoded : [];
                }
                $item['receiptImages'] = $receiptImages;
            }
            $list[] = $item;
        }
        return $list;
    }

    private function maskPhone(string $phone): string
    {
        $phone = trim($phone);
        if ($phone === '') return '';
        $len = mb_strlen($phone);
        if ($len <= 4) return str_repeat('*', $len);
        if ($len <= 7) return mb_substr($phone, 0, 2) . str_repeat('*', $len - 4) . mb_substr($phone, -2);
        return mb_substr($phone, 0, 3) . '****' . mb_substr($phone, -4);
    }
}
