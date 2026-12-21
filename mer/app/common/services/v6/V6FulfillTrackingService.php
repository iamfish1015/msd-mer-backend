<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 履约跟踪（同城订单列表 / 单笔时间轴 / 地图在途点）
// +----------------------------------------------------------------------
// | 对应接口（平台 /v6/api）：
// |   GET fulfill/order/list   同城订单列表（6 个状态 Tab + 剩余时长）
// |   GET fulfill/track        单笔跟踪（时间轴 + 配送员 + 冷链温度 + 异常）
// |   GET fulfill/track/map    地图总览（在途位置点 + 站点锚点）
// |
// | 口径（与已上线链路同源，不另写一套）：
// |   - 范围：eb_store_order.order_type=2 且 city_delivery_type=3 且 is_del=0
// |     （与 LogisticsOrderService 商户端口径一致）；
// |   - 状态：eb_store_order.logistics_status（B3：wait_print/printed/received/sorted/
// |     handed/delivering/delivered/signed/completed/exception）；
// |   - 剩余时长：LogisticsSupport::slotRules()/deliverySlotFrom()/remainingFrom()
// |     （已归批以 batch.delivery_date+session 为准，未归批按截单归班）；
// |   - 配送员：eb_msd_logistics_batch.courier / courier_phone（批次承运快照；
// |     与 eb_msd_logistics_operator 无外键，按姓名/手机号匹配，见 05-数据缺口清单）；
// |   - 位置：eb_msd_logistics_node.location_lat/lng（节点上报点，**非实时 GPS**）；
// |   - PII：手机号/姓名走 V6Support 脱敏（平台端列表口径）。
// | 缺数据：null + degraded[]，禁止 0 兜底；本域表当前 0 行时返回空列表 + 降级说明。
// | 只读：本类只有 SELECT。
// +----------------------------------------------------------------------

namespace app\common\services\v6;

use app\common\services\meishida\logistics\LogisticsSupport;
use think\facade\Db;

class V6FulfillTrackingService
{
    /** 列表/地图取样上限（超出声明 sampled=false） */
    const SAMPLE_LIMIT = 1000;

    /** 排序白名单（服务端列） */
    const SORT_WHITELIST = ['create_time', 'pay_time', 'order_id', 'pay_price'];

    // ==================================================================
    // 1) GET fulfill/order/list
    // ==================================================================

    /**
     * @param array $params tab/status/date/keyword/mer_id/station/session/page/pageSize/sort/order
     * @return array{error:array}|array{data:array,degraded:array,degraded_detail:array}
     */
    public function orders(array $params): array
    {
        $degraded = [];
        $detail = [];

        $tab = trim((string)($params['tab'] ?? ''));
        if ($tab === '') {
            $tab = 'all';
        }
        if (!isset(V6FulfillHelper::TABS[$tab])) {
            return ['error' => ['field' => 'tab', 'msg' => 'tab 只支持：' . implode('/', array_keys(V6FulfillHelper::TABS))]];
        }
        $status = trim((string)($params['status'] ?? ''));
        $known = array_keys(V6FulfillHelper::ORDER_STATUS_TEXT);
        $known = array_values(array_filter($known, static function ($v) {
            return $v !== '';
        }));
        if ($status !== '' && !in_array($status, $known, true) && $status !== 'unstarted') {
            return ['error' => ['field' => 'status', 'msg' => 'status 不合法（' . implode('/', $known) . '）']];
        }
        $date = trim((string)($params['date'] ?? ''));
        if ($date !== '' && !V6FulfillHelper::isDate($date)) {
            return ['error' => ['field' => 'date', 'msg' => 'date 格式应为 YYYY-MM-DD']];
        }
        $keyword = trim((string)($params['keyword'] ?? ''));
        $merId = (int)($params['mer_id'] ?? 0);
        $station = trim((string)($params['station'] ?? ''));
        $session = strtolower(trim((string)($params['session'] ?? '')));
        if (!in_array($session, ['morning', 'noon'], true)) {
            $session = '';
        }
        [$page, $pageSize] = V6Support::pageParams(app('request'));
        [$sortField, $sortDir] = V6Support::sortField(app('request'), self::SORT_WHITELIST, 'create_time', 'desc');
        $sortLeft = (string)($params['sort'] ?? '') === 'left_seconds';

        $stationBatchNos = [];
        if ($station !== '') {
            $stationBatchNos = Db::name('msd_logistics_batch')->where('station_code', $station)->column('batch_no');
            $stationBatchNos = array_values(array_filter(array_map('strval', (array)$stationBatchNos)));
        }
        $sessionBatchNos = [];
        if ($session !== '') {
            $sessionBatchNos = Db::name('msd_logistics_batch')->where('session', $session)->column('batch_no');
            $sessionBatchNos = array_values(array_filter(array_map('strval', (array)$sessionBatchNos)));
        }
        $filter = [
            'tab' => $tab,
            'status' => $status,
            'date' => $date,
            'keyword' => $keyword,
            'mer_id' => $merId,
            'station' => $station,
            'station_batch_nos' => $stationBatchNos,
            'session' => $session,
            'session_batch_nos' => $sessionBatchNos,
        ];

        // ---- Tab 真实计数（与列表同一 buildQuery，total 为真值）----
        $tabs = [];
        foreach (V6FulfillHelper::TABS as $key => $def) {
            $count = 0;
            try {
                $count = (int)$this->buildQuery(array_merge($filter, ['tab' => $key, 'status' => '']))->count();
            } catch (\Throwable $e) {
                V6FulfillHelper::degrade($degraded, $detail, 'fulfill.order.tab_count_failed', 'Tab「' . $def['label'] . '」计数失败：' . mb_substr($e->getMessage(), 0, 120));
                $count = null;
            }
            $tabs[] = ['key' => $key, 'label' => $def['label'], 'count' => $count];
        }
        $total = 0;
        try {
            $total = (int)$this->buildQuery($filter)->count();
            $rows = $this->buildQuery($filter)
                ->order($sortField, $sortDir)
                ->page($page, $pageSize)
                ->select()->toArray();
        } catch (\Throwable $e) {
            V6FulfillHelper::degrade($degraded, $detail, 'fulfill.order.query_failed', '订单查询失败：' . mb_substr($e->getMessage(), 0, 160));
            return [
                'data' => V6Support::pageEnvelope([], 0, $page, $pageSize, [
                    'tabs' => $tabs,
                    'tab' => $tab,
                    'server_time' => V6Support::nowString(),
                    'timezone' => V6FulfillHelper::TZ,
                ]),
                'degraded' => V6FulfillHelper::degradedList($degraded),
                'degraded_detail' => $detail,
            ];
        }

        $list = $rows ? $this->formatOrderRows($rows, $degraded, $detail) : [];
        if ($sortLeft) {
            usort($list, static function ($a, $b) use ($sortDir) {
                $av = $a['left_seconds'] === null ? PHP_INT_MAX : (int)$a['left_seconds'];
                $bv = $b['left_seconds'] === null ? PHP_INT_MAX : (int)$b['left_seconds'];
                return $sortDir === 'asc' ? ($av <=> $bv) : ($bv <=> $av);
            });
        }
        if ($total === 0) {
            V6FulfillHelper::degrade($degraded, $detail, 'fulfill.order.empty', '当前筛选条件下无同城订单（范围：city_delivery_type=3 且 order_type=2）；这是真实 0，不是缺数据');
        }
        return [
            'data' => V6Support::pageEnvelope($list, $total, $page, $pageSize, [
                'tabs' => $tabs,
                'tab' => $tab,
                'status' => $status !== '' ? $status : null,
                'date' => $date !== '' ? $date : null,
                'station' => $station !== '' ? $station : null,
                'session' => $session !== '' ? $session : null,
                'sort' => $sortLeft ? 'left_seconds' : $sortField,
                'order' => $sortDir,
                'server_time' => V6Support::nowString(),
                'timezone' => V6FulfillHelper::TZ,
                'caliber' => [
                    'scope' => 'eb_store_order.order_type=2 AND city_delivery_type=3 AND is_del=0',
                    'tab_rule' => '待接单=wait_print；已接单=printed；待出库=received+sorted；配送中=handed+delivering；已送达=delivered+signed+completed；异常=未结案异常单（status∈0,1,2）',
                    'remaining_rule' => 'LogisticsSupport::remainingFrom()：已归批按 batch.delivery_date+session，未归批按截单归班；left_seconds<0=已超时',
                    'missing' => 'null + degraded[]，禁止 0 兜底',
                ],
            ]),
            'degraded' => V6FulfillHelper::degradedList($degraded),
            'degraded_detail' => $detail,
        ];
    }

    /** 统一筛选（列表与 Tab 计数同一口径，避免两套 where 漂移） */
    private function buildQuery(array $f)
    {
        $q = Db::name('store_order')->where('order_type', 2)->where('city_delivery_type', 3)->where('is_del', 0);
        $tab = (string)($f['tab'] ?? 'all');
        $status = (string)($f['status'] ?? '');
        if ($status !== '') {
            if ($status === 'unstarted') {
                $q->where('logistics_status', '');
            } else {
                $q->where('logistics_status', $status);
            }
        } elseif ($tab !== 'all') {
            if ($tab === 'exception') {
                $sns = Db::name('msd_logistics_exception')->whereIn('status', [0, 1, 2])
                    ->distinct(true)->column('order_sn');
                $sns = array_values(array_filter(array_map('strval', (array)$sns)));
                if (!$sns) {
                    $q->whereRaw('1 = 0');
                } else {
                    $q->whereIn('order_sn', $sns);
                }
            } else {
                $statuses = (array)(V6FulfillHelper::TABS[$tab]['status'] ?? []);
                if ($statuses) {
                    $q->whereIn('logistics_status', $statuses);
                } else {
                    $q->whereRaw('1 = 0');
                }
            }
        }
        $date = (string)($f['date'] ?? '');
        if ($date !== '') {
            $q->whereTime('create_time', 'between', [$date . ' 00:00:00', $date . ' 23:59:59']);
        }
        $keyword = (string)($f['keyword'] ?? '');
        if ($keyword !== '') {
            $like = '%' . addcslashes($keyword, '%_\\') . '%';
            $q->where(function ($sub) use ($like) {
                $sub->whereLike('order_sn', $like)
                    ->whereOr('real_name', 'like', $like)
                    ->whereOr('user_phone', 'like', $like)
                    ->whereOr('user_address', 'like', $like);
            });
        }
        if ((int)($f['mer_id'] ?? 0) > 0) {
            $q->where('mer_id', (int)$f['mer_id']);
        }
        if ((string)($f['station'] ?? '') !== '') {
            $nos = (array)($f['station_batch_nos'] ?? []);
            if (!$nos) {
                $q->whereRaw('1 = 0');
            } else {
                $q->whereIn('logistics_batch_no', $nos);
            }
        }
        if ((string)($f['session'] ?? '') !== '') {
            $nos = (array)($f['session_batch_nos'] ?? []);
            if (!$nos) {
                $q->whereRaw('1 = 0');
            } else {
                $q->whereIn('logistics_batch_no', $nos);
            }
        }
        return $q;
    }

    /** 行格式化（批量补批次/面单/异常/剩余时长，无 N+1） */
    private function formatOrderRows(array $rows, array &$degraded, array &$detail): array
    {
        $orderIds = [];
        $orderSns = [];
        $merIds = [];
        $batchNos = [];
        foreach ($rows as $r) {
            $orderIds[] = (int)($r['order_id'] ?? 0);
            $orderSns[] = (string)($r['order_sn'] ?? '');
            $merIds[(int)($r['mer_id'] ?? 0)] = true;
            $bn = (string)($r['logistics_batch_no'] ?? '');
            if ($bn !== '') {
                $batchNos[$bn] = true;
            }
        }
        $orderSns = array_values(array_filter(array_unique($orderSns)));
        $merIds = array_keys($merIds);
        $batchMap = [];
        if ($batchNos) {
            try {
                $brows = Db::name('msd_logistics_batch')->whereIn('batch_no', array_keys($batchNos))
                    ->field('batch_no,delivery_date,session,station_code,station_name,route_line,courier,courier_phone,courier_company,vehicle,status,temp_zone,handover_at,depart_at,status')
                    ->select()->toArray();
                foreach ($brows as $b) {
                    $batchMap[(string)$b['batch_no']] = $b;
                }
            } catch (\Throwable $e) {
                V6FulfillHelper::degrade($degraded, $detail, 'fulfill.order.batch_unavailable', '批次信息读取失败：' . mb_substr($e->getMessage(), 0, 120));
            }
        }
        $merNames = [];
        if ($merIds) {
            try {
                $merNames = V6FulfillHelper::intMap(Db::name('merchant')->whereIn('mer_id', $merIds)->column('mer_name', 'mer_id'));
            } catch (\Throwable $e) {
                $merNames = [];
            }
        }
        $tagMap = [];
        $excMap = [];
        if ($orderSns) {
            try {
                $tags = Db::name('msd_logistics_tag')->whereIn('order_sn', $orderSns)->where('tag_seq', 0)
                    ->field('order_sn,tag_no,print_count,status,waybill_no,receipt_uploaded_at,temp_zone,product_name,spec,qty,weight_per_unit,print_task_id,printed_at')
                    ->select()->toArray();
                foreach ($tags as $t) {
                    $tagMap[(string)$t['order_sn']] = $t;
                }
            } catch (\Throwable $e) {
                // 面单表不可读不阻断列表
            }
            try {
                $excs = Db::name('msd_logistics_exception')->whereIn('order_sn', $orderSns)->whereIn('status', [0, 1, 2])
                    ->field('order_sn,type,type_text,status,exception_no')->select()->toArray();
                foreach ($excs as $e) {
                    $sn = (string)$e['order_sn'];
                    if (!isset($excMap[$sn])) {
                        $excMap[$sn] = [];
                    }
                    $excMap[$sn][] = ['exception_no' => (string)$e['exception_no'], 'type' => (string)$e['type'], 'type_text' => (string)$e['type_text'], 'status' => (int)$e['status']];
                }
            } catch (\Throwable $e) {
                // ignore
            }
        }
        $rules = null;
        try {
            $rules = LogisticsSupport::slotRules();
        } catch (\Throwable $e) {
            V6FulfillHelper::degrade($degraded, $detail, 'fulfill.order.config_unavailable', '归班/承诺送达配置不可读：剩余时长降级为 null');
        }
        $nowTs = time();
        $list = [];
        foreach ($rows as $r) {
            $sn = (string)$r['order_sn'];
            $bn = (string)($r['logistics_batch_no'] ?? '');
            $batch = $batchMap[$bn] ?? null;
            $ls = (string)($r['logistics_status'] ?? '');
            $tag = $tagMap[$sn] ?? null;
            $excs = $excMap[$sn] ?? [];
            $courier = $batch ? V6FulfillHelper::str($batch['courier'] ?? null) : null;
            $remaining = null;
            if ($rules !== null) {
                if ($batch && (string)($batch['delivery_date'] ?? '') !== '') {
                    $deliveryDate = substr((string)$batch['delivery_date'], 0, 10);
                    $shift = ((string)($batch['session'] ?? '')) === 'noon' ? 'noon' : 'morning';
                } else {
                    $slot = LogisticsSupport::deliverySlotFrom($rules, (string)($r['create_time'] ?? ''), $nowTs);
                    $deliveryDate = (string)$slot['delivery_date'];
                    $shift = (string)$slot['shift'];
                }
                $remaining = LogisticsSupport::remainingFrom($rules, $deliveryDate, $shift, $nowTs);
            }
            $tempZone = (string)($tag['temp_zone'] ?? ($batch['temp_zone'] ?? 'frozen'));
            $item = [
                'order_id' => (int)$r['order_id'],
                'order_sn' => $sn,
                'mer_id' => (int)$r['mer_id'],
                'merchant' => V6FulfillHelper::str($merNames[(int)$r['mer_id']] ?? null),
                'buyer_name' => V6FulfillHelper::maskName($r['real_name'] ?? null),
                'buyer_phone' => V6FulfillHelper::maskPhone($r['user_phone'] ?? null),
                'receiver_address' => V6FulfillHelper::str($r['user_address'] ?? null),
                'total_num' => V6FulfillHelper::intOrNull($r['total_num'] ?? null),
                'piece_count' => V6FulfillHelper::intOrNull($tag['qty'] ?? ($r['total_num'] ?? null)),
                'product_summary' => V6FulfillHelper::str($tag['product_name'] ?? null),
                'spec' => V6FulfillHelper::str($tag['spec'] ?? null),
                'temp_zone' => $tempZone,
                'weight_kg' => V6FulfillHelper::floatOrNull($tag['weight_per_unit'] ?? null),
                'pay_price' => V6Support::moneyOrNull($r['pay_price'] ?? null),
                'pay_postage' => V6Support::moneyOrNull($r['pay_postage'] ?? null),
                'delivery_settlement_fee' => V6Support::moneyOrNull($r['delivery_settlement_fee'] ?? null),
                'logistics_status' => $ls,
                'logistics_status_text' => V6FulfillHelper::orderStatusText($ls),
                'logistics_node' => V6FulfillHelper::str($r['logistics_node'] ?? null),
                'logistics_no' => V6FulfillHelper::str($r['logistics_no'] ?? null),
                'batch_no' => $bn !== '' ? $bn : null,
                'batch_status' => $batch ? (string)($batch['status'] ?? '') : null,
                'batch_status_text' => $batch ? V6FulfillHelper::batchStatusText((string)($batch['status'] ?? '')) : null,
                'station_code' => $batch ? V6FulfillHelper::str($batch['station_code'] ?? null) : null,
                'station_name' => $batch ? V6FulfillHelper::str($batch['station_name'] ?? null) : null,
                'route_line' => $batch ? V6FulfillHelper::str($batch['route_line'] ?? null) : null,
                'courier' => $courier,
                'courier_phone_masked' => $batch ? V6FulfillHelper::maskPhone($batch['courier_phone'] ?? null) : null,
                'courier_company' => $batch ? V6FulfillHelper::str($batch['courier_company'] ?? null) : null,
                'vehicle' => $batch ? V6FulfillHelper::str($batch['vehicle'] ?? null) : null,
                'tag_no' => $tag ? V6FulfillHelper::str($tag['tag_no'] ?? null) : null,
                'print_count' => $tag ? (int)($tag['print_count'] ?? 0) : null,
                'printed_at' => $tag ? V6FulfillHelper::str($tag['printed_at'] ?? null) : null,
                'waybill_no' => $tag ? V6FulfillHelper::str($tag['waybill_no'] ?? null) : null,
                'receipt_uploaded' => $tag ? trim((string)($tag['receipt_uploaded_at'] ?? '')) !== '' : null,
                'can_print' => $ls === 'wait_print',
                'can_reprint' => $ls === 'printed',
                'exception_active' => count($excs) > 0,
                'exceptions' => $excs,
                'create_time' => V6FulfillHelper::str($r['create_time'] ?? null),
                'pay_time' => V6FulfillHelper::str($r['pay_time'] ?? null),
                'logistics_updated_at' => V6FulfillHelper::str($r['logistics_updated_at'] ?? null),
                'shift' => $remaining['shift'] ?? null,
                'session_text' => $remaining ? V6FulfillHelper::sessionText((string)$remaining['shift']) : null,
                'delivery_date' => $remaining['delivery_date'] ?? null,
                'cutoff_at' => $remaining['cutoff_at'] ?? null,
                'deadline_at' => $remaining['deadline_at'] ?? null,
                'left_seconds' => $remaining['left_seconds'] ?? null,
                'late_minutes' => $remaining['late_minutes'] ?? null,
                'left_text' => V6FulfillHelper::leftText($remaining['left_seconds'] ?? null),
            ];
            $list[] = $item;
        }
        if ($rows && $batchMap === []) {
            V6FulfillHelper::degrade($degraded, $detail, 'fulfill.order.courier_missing', '本页订单均未归批（logistics_batch_no 为空）：配送员/站区/线路为 null');
        }
        return $list;
    }

    // ==================================================================
    // 2) GET fulfill/track（单笔跟踪）
    // ==================================================================

    /**
     * @param array $params order_id/order_sn
     * @return array{error:array}|array{not_found:bool}|array{data:array,degraded:array,degraded_detail:array}
     */
    public function track(array $params): array
    {
        $degraded = [];
        $detail = [];
        $orderId = (int)($params['order_id'] ?? 0);
        $orderSn = trim((string)($params['order_sn'] ?? ''));
        if ($orderId <= 0 && $orderSn === '') {
            return ['error' => ['field' => 'order_id|order_sn', 'msg' => '必须提供 order_id（订单ID）或 order_sn（订单号）']];
        }
        $q = Db::name('store_order')->where('is_del', 0);
        if ($orderId > 0) {
            $q->where('order_id', $orderId);
        } else {
            $q->where('order_sn', $orderSn);
        }
        $order = $q->find();
        if (!$order) {
            return ['not_found' => true];
        }
        $orderSn = (string)$order['order_sn'];
        $orderId = (int)$order['order_id'];
        $merId = (int)$order['mer_id'];
        $isCity = ((int)($order['city_delivery_type'] ?? 0) === 3) && ((int)($order['order_type'] ?? 0) === 2);
        if (!$isCity) {
            V6FulfillHelper::degrade($degraded, $detail, 'fulfill.track.not_city', '该订单不是同城配送单（city_delivery_type≠3 或 order_type≠2）：履约轨迹可能为空');
        }
        $batchNo = (string)($order['logistics_batch_no'] ?? '');
        $batch = null;
        if ($batchNo !== '') {
            try {
                $batch = Db::name('msd_logistics_batch')->where('batch_no', $batchNo)->find() ?: null;
            } catch (\Throwable $e) {
                V6FulfillHelper::degrade($degraded, $detail, 'fulfill.track.batch_unavailable', '批次读取失败：' . mb_substr($e->getMessage(), 0, 120));
            }
        }
        $merName = null;
        try {
            $merName = V6FulfillHelper::str(Db::name('merchant')->where('mer_id', $merId)->value('mer_name'));
        } catch (\Throwable $e) {
            $merName = null;
        }
        $tag = null;
        try {
            $tag = Db::name('msd_logistics_tag')->where('order_sn', $orderSn)->where('tag_seq', 0)->find() ?: null;
        } catch (\Throwable $e) {
            $tag = null;
        }

        // ---- 时间轴（节点表；按 node_seq + scanned_at 升序）----
        $timeline = [];
        try {
            $nodes = Db::name('msd_logistics_node')->where('order_sn', $orderSn)
                ->order('node_seq asc,scanned_at asc,node_id asc')
                ->limit(300)->select()->toArray();
            foreach ($nodes as $n) {
                $tempC = $n['temp_c'] !== null ? (float)$n['temp_c'] : null;
                $payload = [];
                if (trim((string)($n['payload_json'] ?? '')) !== '') {
                    $d = json_decode((string)$n['payload_json'], true);
                    if (is_array($d)) {
                        $payload = $d;
                    }
                }
                $timeline[] = [
                    'node_id' => (int)$n['node_id'],
                    'node' => (string)($n['node'] ?? ''),
                    'node_text' => LogisticsSupport::nodeText((string)($n['node'] ?? ''), (string)($n['op'] ?? 'advance')),
                    'op' => (string)($n['op'] ?? ''),
                    'node_seq' => (int)($n['node_seq'] ?? 0),
                    'operator_role' => (string)($n['operator_role'] ?? ''),
                    'operator_name' => V6FulfillHelper::str($n['operator_name'] ?? null),
                    'operator_no' => V6FulfillHelper::str($n['operator_no'] ?? null),
                    'operator_org' => V6FulfillHelper::str($n['operator_org'] ?? null),
                    'source' => (string)($n['source'] ?? ''),
                    'scanned_at' => V6FulfillHelper::str($n['scanned_at'] ?? null),
                    'reported_at' => V6FulfillHelper::str($n['reported_at'] ?? null),
                    'temp_c' => $tempC,
                    'temp_ok' => $n['temp_ok'] !== null ? ((int)$n['temp_ok'] === 1) : null,
                    'qty_expected' => V6FulfillHelper::intOrNull($n['qty_expected'] ?? null),
                    'qty_actual' => V6FulfillHelper::intOrNull($n['qty_actual'] ?? null),
                    'location' => ($n['location_lat'] !== null || $n['location_lng'] !== null)
                        ? ['lat' => $n['location_lat'] !== null ? (float)$n['location_lat'] : null, 'lng' => $n['location_lng'] !== null ? (float)$n['location_lng'] : null]
                        : null,
                    'photo_count' => (int)($n['photo_count'] ?? 0),
                    'photos' => LogisticsSupport::photos($payload['photos'] ?? []),
                    'payload' => $payload === [] ? null : $payload,
                ];
            }
        } catch (\Throwable $e) {
            V6FulfillHelper::degrade($degraded, $detail, 'fulfill.track.node_unavailable', '节点表读取失败：' . mb_substr($e->getMessage(), 0, 160));
        }
        if ($timeline === []) {
            V6FulfillHelper::degrade($degraded, $detail, 'fulfill.track.timeline_empty', '该订单尚无履约节点记录（eb_msd_logistics_node 0 行）：时间轴为空');
        }

        // ---- 冷链温度（只取节点测温 + 批次交接测温；不编造）----
        $tempPoints = [];
        foreach ($timeline as $t) {
            if ($t['temp_c'] !== null) {
                $tempPoints[] = ['at' => $t['scanned_at'], 'node' => $t['node'], 'node_text' => $t['node_text'], 'temp_c' => $t['temp_c'], 'temp_ok' => $t['temp_ok']];
            }
        }
        $temps = array_values(array_filter(array_map(static function ($p) {
            return $p['temp_c'];
        }, $tempPoints)));
        $cold = [
            'temp_zone' => (string)($tag['temp_zone'] ?? ($batch['temp_zone'] ?? 'frozen')),
            'points' => $tempPoints,
            'sample_count' => count($tempPoints),
            'min_temp_c' => $temps ? min($temps) : null,
            'max_temp_c' => $temps ? max($temps) : null,
            'latest_temp_c' => $temps ? (float)end($temps) : null,
            'batch_handover_temp_c' => ($batch && $batch['handover_temp_c'] !== null) ? (float)$batch['handover_temp_c'] : null,
            'batch_handover_temp_ok' => ($batch && $batch['handover_temp_ok'] !== null) ? ((int)$batch['handover_temp_ok'] === 1) : null,
            'batch_handover_at' => $batch ? V6FulfillHelper::str($batch['handover_at'] ?? null) : null,
        ];
        if ($tempPoints === [] && $cold['batch_handover_temp_c'] === null) {
            V6FulfillHelper::degrade($degraded, $detail, 'fulfill.track.coldchain_empty', '无任何测温记录（节点 temp_c / 批次 handover_temp_c 均为空）：冷链温度为 null，不是 0');
        }

        // ---- 异常记录 ----
        $exceptions = [];
        try {
            $exRows = Db::name('msd_logistics_exception')->where('order_sn', $orderSn)
                ->order('reported_at asc,exception_id asc')->limit(100)->select()->toArray();
            foreach ($exRows as $e) {
                $evidence = [];
                if (trim((string)($e['evidence_json'] ?? '')) !== '') {
                    $d = json_decode((string)($e['evidence_json']), true);
                    if (is_array($d)) {
                        $evidence = $d;
                    }
                }
                $exceptions[] = [
                    'exception_id' => (int)$e['exception_id'],
                    'exception_no' => (string)$e['exception_no'],
                    'type' => (string)$e['type'],
                    'type_text' => (string)($e['type_text'] ?? LogisticsSupport::exceptionTypeText((string)$e['type'])),
                    'severity' => (int)$e['severity'],
                    'description' => (string)$e['description'],
                    'status' => (int)$e['status'],
                    'status_text' => LogisticsSupport::exceptionStatusText((int)$e['status']),
                    'responsible' => (string)$e['responsible'],
                    'responsible_text' => LogisticsSupport::responsibleText((string)$e['responsible']),
                    'reported_at' => V6FulfillHelper::str($e['reported_at'] ?? null),
                    'response_due' => V6FulfillHelper::str($e['response_due'] ?? null),
                    'conclusion_due' => V6FulfillHelper::str($e['conclusion_due'] ?? null),
                    'handled_at' => V6FulfillHelper::str($e['handled_at'] ?? null),
                    'closed_at' => V6FulfillHelper::str($e['closed_at'] ?? null),
                    'resolution_type' => V6FulfillHelper::str($e['resolution_type'] ?? null),
                    'resolution_remark' => V6FulfillHelper::str($e['resolution_remark'] ?? null),
                    'compensation_amount' => V6Support::moneyOrNull($e['compensation_amount'] ?? null),
                    'settle_frozen' => (int)$e['settle_frozen'] === 1,
                    'photos' => LogisticsSupport::photos($evidence['photos'] ?? []),
                ];
            }
        } catch (\Throwable $e) {
            V6FulfillHelper::degrade($degraded, $detail, 'fulfill.track.exception_unavailable', '异常表读取失败：' . mb_substr($e->getMessage(), 0, 120));
        }

        // ---- 配送员（批次承运快照）----
        $courier = null;
        if ($batch && trim((string)($batch['courier'] ?? '')) !== '') {
            $courier = [
                'name' => V6FulfillHelper::str($batch['courier'] ?? null),
                'phone_masked' => V6FulfillHelper::maskPhone($batch['courier_phone'] ?? null),
                'company' => V6FulfillHelper::str($batch['courier_company'] ?? null),
                'vehicle' => V6FulfillHelper::str($batch['vehicle'] ?? null),
                'batch_no' => $batchNo,
                'station_code' => V6FulfillHelper::str($batch['station_code'] ?? null),
                'station_name' => V6FulfillHelper::str($batch['station_name'] ?? null),
                'route_line' => V6FulfillHelper::str($batch['route_line'] ?? null),
                'batch_status' => (string)($batch['status'] ?? ''),
                'batch_status_text' => V6FulfillHelper::batchStatusText((string)($batch['status'] ?? '')),
                'depart_at' => V6FulfillHelper::str($batch['depart_at'] ?? null),
                'arrive_at' => V6FulfillHelper::str($batch['arrive_at'] ?? null),
                'operator_link' => 'batch_text_snapshot',
                'operator_id' => null,
            ];
            V6FulfillHelper::degrade($degraded, $detail, 'fulfill.track.courier_no_fk', '配送员取批次文本快照（batch.courier/courier_phone），与配送员档案表无外键：operator_id 为 null');
        } else {
            V6FulfillHelper::degrade($degraded, $detail, 'fulfill.track.courier_missing', '该订单未归批或批次未记录承运人：配送员为 null');
        }

        // ---- 交付信息（归班/剩余时长）----
        $delivery = null;
        try {
            $rules = LogisticsSupport::slotRules();
            if ($batch && (string)($batch['delivery_date'] ?? '') !== '') {
                $deliveryDate = substr((string)$batch['delivery_date'], 0, 10);
                $shift = ((string)($batch['session'] ?? '')) === 'noon' ? 'noon' : 'morning';
            } else {
                $slot = LogisticsSupport::deliverySlotFrom($rules, (string)($order['create_time'] ?? ''), time());
                $deliveryDate = (string)$slot['delivery_date'];
                $shift = (string)$slot['shift'];
            }
            $rem = LogisticsSupport::remainingFrom($rules, $deliveryDate, $shift, time());
            $delivery = array_merge($rem, [
                'session_text' => V6FulfillHelper::sessionText($shift),
                'left_text' => V6FulfillHelper::leftText($rem['left_seconds']),
                'deadline_source' => $batch ? 'batch' : 'slot',
            ]);
        } catch (\Throwable $e) {
            V6FulfillHelper::degrade($degraded, $detail, 'fulfill.track.config_unavailable', '归班配置不可读：交付/剩余时长为 null');
        }

        $ls = (string)($order['logistics_status'] ?? '');
        $data = [
            'order' => [
                'order_id' => $orderId,
                'order_sn' => $orderSn,
                'mer_id' => $merId,
                'merchant' => $merName,
                'buyer_name' => V6FulfillHelper::maskName($order['real_name'] ?? null),
                'buyer_phone' => V6FulfillHelper::maskPhone($order['user_phone'] ?? null),
                'receiver_address' => V6FulfillHelper::str($order['user_address'] ?? null),
                'pay_price' => V6Support::moneyOrNull($order['pay_price'] ?? null),
                'pay_postage' => V6Support::moneyOrNull($order['pay_postage'] ?? null),
                'total_num' => V6FulfillHelper::intOrNull($order['total_num'] ?? null),
                'remark' => V6FulfillHelper::str($order['remark'] ?? null),
                'create_time' => V6FulfillHelper::str($order['create_time'] ?? null),
                'pay_time' => V6FulfillHelper::str($order['pay_time'] ?? null),
                'logistics_status' => $ls,
                'logistics_status_text' => V6FulfillHelper::orderStatusText($ls),
                'logistics_node' => V6FulfillHelper::str($order['logistics_node'] ?? null),
                'logistics_no' => V6FulfillHelper::str($order['logistics_no'] ?? null),
                'logistics_batch_no' => $batchNo !== '' ? $batchNo : null,
                'logistics_signed_at' => V6FulfillHelper::str($order['logistics_signed_at'] ?? null),
                'logistics_updated_at' => V6FulfillHelper::str($order['logistics_updated_at'] ?? null),
                'is_city_delivery' => $isCity,
            ],
            'delivery' => $delivery,
            'courier' => $courier,
            'timeline' => $timeline,
            'cold_chain' => $cold,
            'exceptions' => $exceptions,
            'exception_active_count' => count(array_values(array_filter($exceptions, static function ($e) {
                return in_array((int)$e['status'], [0, 1, 2], true);
            }))),
            'current' => [
                'status' => $ls,
                'status_text' => V6FulfillHelper::orderStatusText($ls),
                'node' => V6FulfillHelper::str($order['logistics_node'] ?? null),
                'node_text' => LogisticsSupport::nodeText((string)($order['logistics_node'] ?? ''), 'advance'),
                'last_event_at' => $timeline ? $timeline[count($timeline) - 1]['scanned_at'] : null,
            ],
            'server_time' => V6Support::nowString(),
            'timezone' => V6FulfillHelper::TZ,
            'caliber' => [
                'timeline_source' => 'eb_msd_logistics_node（node_seq+scanned_at 升序；op=advance/revert/abnormal/resolve 原样下发）',
                'courier_source' => 'eb_msd_logistics_batch.courier/courier_phone（文本快照，无外键）',
                'coldchain_source' => '节点 temp_c/temp_ok + 批次 handover_temp_c/handover_temp_ok；无测温=null',
                'exception_source' => 'eb_msd_logistics_exception（含 evidence_json.photos）',
                'missing' => 'null + degraded[]，禁止 0 兜底',
            ],
        ];
        return ['data' => $data, 'degraded' => V6FulfillHelper::degradedList($degraded), 'degraded_detail' => $detail];
    }

    // ==================================================================
    // 3) GET fulfill/track/map（地图在途点）
    // ==================================================================

    /**
     * @param array $params date/session/station/status/limit
     * @return array{error:array}|array{data:array,degraded:array,degraded_detail:array}
     */
    public function map(array $params): array
    {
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
        $status = trim((string)($params['status'] ?? ''));
        $limit = (int)($params['limit'] ?? self::SAMPLE_LIMIT);
        if ($limit < 1) {
            $limit = self::SAMPLE_LIMIT;
        }
        if ($limit > self::SAMPLE_LIMIT) {
            $limit = self::SAMPLE_LIMIT;
        }

        $inFlow = ['wait_print', 'printed', 'received', 'sorted', 'handed', 'delivering', 'delivered'];
        $bq = Db::name('msd_logistics_batch')->where('delivery_date', $date);
        if ($station !== '') {
            $bq->where('station_code', $station);
        }
        if ($session !== '') {
            $bq->where('session', $session);
        }
        $batches = [];
        try {
            $batches = $bq->limit($limit)->select()->toArray();
        } catch (\Throwable $e) {
            V6FulfillHelper::degrade($degraded, $detail, 'fulfill.map.batch_unavailable', '批次读取失败：' . mb_substr($e->getMessage(), 0, 160));
        }
        $batchNoMap = [];
        foreach ($batches as $b) {
            $batchNoMap[(string)$b['batch_no']] = $b;
        }
        $orders = [];
        if ($batchNoMap) {
            try {
                $q = Db::name('store_order')->whereIn('logistics_batch_no', array_keys($batchNoMap))
                    ->where('city_delivery_type', 3)->where('is_del', 0)->whereIn('logistics_status', $status !== '' ? [$status] : $inFlow)
                    ->field('order_id,order_sn,mer_id,logistics_status,logistics_batch_no,create_time,real_name,user_phone,user_address');
                $orders = $q->limit($limit)->select()->toArray();
            } catch (\Throwable $e) {
                V6FulfillHelper::degrade($degraded, $detail, 'fulfill.map.order_unavailable', '订单读取失败：' . mb_substr($e->getMessage(), 0, 160));
            }
        }
        if ($status !== '' && !in_array($status, $inFlow, true)) {
            return ['error' => ['field' => 'status', 'msg' => 'status 只支持在途状态：' . implode('/', $inFlow)]];
        }

        $orderSns = array_values(array_filter(array_unique(array_map(static function ($o) {
            return (string)($o['order_sn'] ?? '');
        }, $orders))));
        // 每个订单取「最近一次带定位的上报点」（一条 SQL，PHP 归并；不做 N+1）
        $locMap = [];
        if ($orderSns) {
            try {
                $nodes = Db::name('msd_logistics_node')->whereIn('order_sn', $orderSns)
                    ->where('location_lat', '<>', null)->where('location_lng', '<>', null)
                    ->whereNotNull('location_lat')->whereNotNull('location_lng')
                    ->field('order_sn,node,operator_role,scanned_at,temp_c,location_lat,location_lng')
                    ->order('scanned_at asc')->limit(5000)->select()->toArray();
                foreach ($nodes as $n) {
                    $locMap[(string)$n['order_sn']] = $n;
                }
            } catch (\Throwable $e) {
                V6FulfillHelper::degrade($degraded, $detail, 'fulfill.map.location_unavailable', '定位节点读取失败：' . mb_substr($e->getMessage(), 0, 160));
            }
        }
        $rules = null;
        try {
            $rules = LogisticsSupport::slotRules();
        } catch (\Throwable $e) {
            $rules = null;
        }
        $nowTs = time();
        $merIds = [];
        foreach ($orders as $o) {
            $merIds[(int)$o['mer_id']] = true;
        }
        $merNames = [];
        if ($merIds) {
            try {
                $merNames = V6FulfillHelper::intMap(Db::name('merchant')->whereIn('mer_id', array_keys($merIds))->column('mer_name', 'mer_id'));
            } catch (\Throwable $e) {
                $merNames = [];
            }
        }
        $points = [];
        $missingGeo = 0;
        foreach ($orders as $o) {
            $sn = (string)$o['order_sn'];
            $bn = (string)($o['logistics_batch_no'] ?? '');
            $batch = $batchNoMap[$bn] ?? null;
            $loc = $locMap[$sn] ?? null;
            $ls = (string)($o['logistics_status'] ?? '');
            $rem = null;
            if ($rules !== null) {
                if ($batch && (string)($batch['delivery_date'] ?? '') !== '') {
                    $deliveryDate = substr((string)$batch['delivery_date'], 0, 10);
                    $shift = ((string)($batch['session'] ?? '')) === 'noon' ? 'noon' : 'morning';
                } else {
                    $slot = LogisticsSupport::deliverySlotFrom($rules, (string)($o['create_time'] ?? ''), $nowTs);
                    $deliveryDate = (string)$slot['delivery_date'];
                    $shift = (string)$slot['shift'];
                }
                $rem = LogisticsSupport::remainingFrom($rules, $deliveryDate, $shift, $nowTs);
            }
            if (!$loc) {
                $missingGeo++;
            }
            $points[] = [
                'order_id' => (int)$o['order_id'],
                'order_sn' => $sn,
                'mer_id' => (int)$o['mer_id'],
                'merchant' => V6FulfillHelper::str($merNames[(int)$o['mer_id']] ?? null),
                'batch_no' => $bn !== '' ? $bn : null,
                'logistics_status' => $ls,
                'logistics_status_text' => V6FulfillHelper::orderStatusText($ls),
                'courier' => $batch ? V6FulfillHelper::str($batch['courier'] ?? null) : null,
                'station_code' => $batch ? V6FulfillHelper::str($batch['station_code'] ?? null) : null,
                'route_line' => $batch ? V6FulfillHelper::str($batch['route_line'] ?? null) : null,
                'lat' => $loc ? (float)$loc['location_lat'] : null,
                'lng' => $loc ? (float)$loc['location_lng'] : null,
                'location_at' => $loc ? V6FulfillHelper::str($loc['scanned_at'] ?? null) : null,
                'location_node' => $loc ? (string)($loc['node'] ?? '') : null,
                'location_node_text' => $loc ? LogisticsSupport::nodeText((string)($loc['node'] ?? ''), 'advance') : null,
                'location_source' => $loc ? 'logistics_node_report' : null,
                'temp_c' => ($loc && $loc['temp_c'] !== null) ? (float)$loc['temp_c'] : null,
                'delivery_date' => $rem['delivery_date'] ?? null,
                'shift' => $rem['shift'] ?? null,
                'deadline_at' => $rem['deadline_at'] ?? null,
                'left_seconds' => $rem['left_seconds'] ?? null,
                'left_text' => V6FulfillHelper::leftText($rem['left_seconds'] ?? null),
                'late_minutes' => $rem['late_minutes'] ?? null,
                'has_geo' => $loc !== null,
            ];
        }
        // 站点锚点（配送站坐标；eb_delivery_station.lng/lat 为 char）
        $stationsOut = [];
        try {
            $stations = Db::name('delivery_station')->where('is_del', 0)->limit(200)->select()->toArray();
            foreach ($stations as $s) {
                $lat = V6FulfillHelper::floatOrNull($s['lat'] ?? null);
                $lng = V6FulfillHelper::floatOrNull($s['lng'] ?? null);
                $stationsOut[] = [
                    'station_id' => (int)($s['station_id'] ?? 0),
                    'station_name' => (string)($s['station_name'] ?? ''),
                    'city_name' => V6FulfillHelper::str($s['city_name'] ?? null),
                    'address' => V6FulfillHelper::str($s['station_address'] ?? null),
                    'lat' => $lat,
                    'lng' => $lng,
                    'has_geo' => $lat !== null && $lng !== null,
                    'range_type' => V6FulfillHelper::intOrNull($s['range_type'] ?? null),
                    'radius_km' => V6FulfillHelper::floatOrNull($s['radius'] ?? null),
                    'status' => (int)($s['status'] ?? 0),
                    'source' => 'eb_delivery_station',
                ];
            }
        } catch (\Throwable $e) {
            V6FulfillHelper::degrade($degraded, $detail, 'fulfill.map.station_unavailable', '配送站读取失败：' . mb_substr($e->getMessage(), 0, 120));
        }
        if ($stationsOut === []) {
            V6FulfillHelper::degrade($degraded, $detail, 'fulfill.map.station_empty', 'eb_delivery_station 无记录：stations[] 为空（地图底图无站点锚点）');
        }
        if ($points === []) {
            V6FulfillHelper::degrade($degraded, $detail, 'fulfill.map.point_empty', $date . ' 无在途同城订单：points[] 为空（真实 0，不是缺数据）');
        } elseif ($missingGeo === count($points) && $missingGeo > 0) {
            V6FulfillHelper::degrade($degraded, $detail, 'fulfill.map.geo_empty', '在途订单均无上报定位（logistics_node.location 全空）：lat/lng 为 null，不落假坐标');
        }
        $data = [
            'date' => $date,
            'session' => $session !== '' ? $session : 'all',
            'station' => $station !== '' ? $station : null,
            'status' => $status !== '' ? $status : 'in_flow',
            'points' => $points,
            'stations' => $stationsOut,
            'total' => count($points),
            'with_geo' => count($points) - $missingGeo,
            'missing_geo' => $missingGeo,
            'batches' => count($batches),
            'sampled' => count($orders) >= $limit,
            'sample_limit' => $limit,
            'server_time' => V6Support::nowString(),
            'timezone' => V6FulfillHelper::TZ,
            'caliber' => [
                'position_source' => 'eb_msd_logistics_node.location_lat/lng（配送员打卡/送达上报点），**非实时 GPS 追踪**；每单取最近一次带定位的节点',
                'batch_source' => 'eb_msd_logistics_batch.delivery_date/session/station_code',
                'station_source' => 'eb_delivery_station（lng/lat 为 char，转 float；无坐标返回 null）',
                'missing' => '缺定位 = lat/lng null + degraded，不编造坐标',
            ],
        ];
        return ['data' => $data, 'degraded' => V6FulfillHelper::degradedList($degraded), 'degraded_detail' => $detail];
    }
}
