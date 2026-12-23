<?php
// +----------------------------------------------------------------------
// | 每食达 V5.13 · 配送员打卡（履约节点上报）
// | 状态：**骨架，未部署**（部署窗口见 checkin/06-不部署说明.md）
// | 表：eb_msd_logistics_node（append-only；node_type 是生成列 = node）
// |
// | 6 类节点（固定，不可扩）：
// |   accept        接单          ← 配送员/商户点「我已接单」
// |   arrive_pickup 到仓/到店取货  ← 「我已到店」
// |   depart        出发          ← 「我已取货出发」（可批次级）
// |   arrive        到达客户      ← 「我已到客户」
// |   deliver       送达          ← 「已送达」
// |   exception     异常          ← 「报异常」（不推进主线，可多报）
// |
// | 三条铁律：
// |   ① 归属：商户身份只能报本商户单；配送员必须 approved+status=1 且批次/商户归属命中；
// |   ② 顺序：accept → arrive_pickup → depart → arrive → deliver 严格串行（exception 豁免）；
// |   ③ 幂等：同单同类型只记首次（advance_key 唯一键兜底）；重报返回已有记录 + alreadyDone=true。
// |
// | 写入字段：order_id/order_sn/batch_no/logistics_no/node/node_seq/op/operator_*/staff_id/
// |          location_lat/location_lng/photo_count/payload_json/scanned_at/create_time
// | 批次联动：arrive_pickup → assembled（仅 draft/sorting）；depart → delivering（+depart_at 补空）
// | 明确不做：不改 eb_store_order.logistics_status（避免与 B3 状态机双写打架；见 06 遗留项）
// |
// | 红线：不打印手机号/凭据；mer_id 只来自 token；跨商户一律 403。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\logistics;

use app\common\repositories\meishida\LogisticsNodeRepository;
use think\facade\Db;

class LogisticsCheckinService
{
    /** 6 类节点（顺序即业务顺序；exception 不入主线） */
    const NODE_TYPES = ['accept', 'arrive_pickup', 'depart', 'arrive', 'deliver', 'exception'];

    /** 用户话术（小程序按钮文案与后端文案同源） */
    const NODE_TEXT = [
        'accept'        => '已接单',
        'arrive_pickup' => '已到店/到仓取货',
        'depart'        => '已取货出发',
        'arrive'        => '已到达客户',
        'deliver'       => '已送达',
        'exception'     => '已报异常',
    ];

    /** 节点序号：插在 handed_over(40) 与 delivered(60) 之间，保证既有轨迹时间轴不乱 */
    const NODE_SEQ = [
        'accept'        => 45,
        'arrive_pickup' => 46,
        'depart'        => 47,
        'arrive'        => 48,
        'deliver'       => 55,
        'exception'     => 90,
    ];

    /** 前置节点（null=无前置；exception 任何时刻可报） */
    const PREV_NODE = [
        'accept'        => null,
        'arrive_pickup' => 'accept',
        'depart'        => 'arrive_pickup',
        'arrive'        => 'depart',
        'deliver'       => 'arrive',
        'exception'     => null,
    ];

    /** 允许「批次级」上报的节点（其余必须按单） */
    const BATCH_LEVEL_NODES = ['arrive_pickup', 'depart'];

    /** 批次状态联动：节点 => [目标状态, 允许的来源状态] */
    const BATCH_TRANSITION = [
        'arrive_pickup' => ['to' => 'assembled',  'from' => ['draft', 'sorting']],
        'depart'        => ['to' => 'delivering', 'from' => ['draft', 'sorting', 'assembled', 'handed']],
    ];

    /** 批次级上报一次最多扇出多少单（防爆；超出的单请按单上报） */
    const FANOUT_LIMIT = 500;

    /** @var LogisticsNodeRepository */
    protected $nodes;

    public function __construct(?LogisticsNodeRepository $nodes = null)
    {
        $this->nodes = $nodes ?: app()->make(LogisticsNodeRepository::class);
    }

    /** 6 步定义（小程序工作台按此渲染按钮；含话术/是否批次级） */
    public static function steps(): array
    {
        $out = [];
        foreach (self::NODE_TYPES as $type) {
            $out[] = [
                'nodeType' => $type,
                'nodeText' => self::NODE_TEXT[$type],
                'nodeSeq'  => self::NODE_SEQ[$type],
                'prevNodeType' => self::PREV_NODE[$type],
                'batchLevel' => in_array($type, self::BATCH_LEVEL_NODES, true),
            ];
        }
        return $out;
    }

    public static function nodeText(string $node): string
    {
        return self::NODE_TEXT[$node] ?? $node;
    }

    // ==================================================================
    // 上报
    // ==================================================================

    /**
     * 节点上报（唯一写入口）
     * @param array $identity ['role'=>'merchant|courier','mer_id'=>int,'merchant_admin_id'=>int,
     *                         'staff'=>?array(eb_meishida_ops_staff 行),'uid'=>int]
     * @param array $payload  ['order_id'|'order_sn'|'batch_id'|'batch_no','node_type','lat','lng','remark','photo','client_id','app_version']
     * @return array
     */
    public function report(array $identity, array $payload): array
    {
        $nodeType = trim((string)($payload['node_type'] ?? ($payload['nodeType'] ?? '')));
        if (!in_array($nodeType, self::NODE_TYPES, true)) {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, 'node_type 仅支持：' . implode(' / ', self::NODE_TYPES), ['field' => 'node_type']);
        }
        $orderId = (int)($payload['order_id'] ?? 0);
        $orderSn = trim((string)($payload['order_sn'] ?? ''));
        $batchId = (int)($payload['batch_id'] ?? 0);
        $batchNoIn = trim((string)($payload['batch_no'] ?? ''));
        if ($orderId <= 0 && $orderSn === '' && $batchId <= 0 && $batchNoIn === '') {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '缺少 order_id / order_sn / batch_id', ['field' => 'order_id']);
        }
        $identity = $this->normalizeIdentity($identity);

        $evidence = [
            'lat' => $this->coord($payload['lat'] ?? null, 'lat', -90.0, 90.0),
            'lng' => $this->coord($payload['lng'] ?? null, 'lng', -180.0, 180.0),
            'remark' => mb_substr(trim((string)($payload['remark'] ?? '')), 0, 200),
            'photos' => LogisticsSupport::photos($payload['photo'] ?? ($payload['photos'] ?? []), 6),
            'client_id' => mb_substr(trim((string)($payload['client_id'] ?? '')), 0, 64),
            'app_version' => mb_substr(trim((string)($payload['app_version'] ?? '')), 0, 16),
            'source' => 'manual',
        ];

        // ---- 按单上报（主路径）----
        if ($orderId > 0 || $orderSn !== '') {
            $order = $this->findOrder($orderId, $orderSn);
            $this->assertOrderAccess($identity, $order);
            $batch = null;
            $bn = trim((string)($order['logistics_batch_no'] ?? ''));
            if ($bn !== '') {
                $batch = Db::name('msd_logistics_batch')->where('batch_no', $bn)->find() ?: null;
            }
            $res = $this->writeOrders($identity, [$order], $nodeType, $evidence, $batch, true);
            $res['written'] = $res['writtenCount'];
            unset($res['writtenCount']);
            return $res;
        }

        // ---- 批次级上报（仅 arrive_pickup / depart）----
        if (!in_array($nodeType, self::BATCH_LEVEL_NODES, true)) {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '节点 ' . $nodeType . ' 必须按订单上报（order_id）', ['field' => 'node_type']);
        }
        $batch = $this->findBatch($batchId, $batchNoIn);
        $this->assertBatchAccess($identity, $batch);
        $orders = Db::name('store_order')
            ->where('logistics_batch_no', (string)$batch['batch_no'])
            ->where('city_delivery_type', 3)->where('is_del', 0)
            ->order('order_id asc')->limit(self::FANOUT_LIMIT)->select()->toArray();
        if (!$orders) {
            // 空批次也允许推进批次状态（无单可落）
            $transition = $this->applyBatchTransition($identity, $batch, $nodeType);
            return [
                'nodeType' => $nodeType,
                'nodeText' => self::nodeText($nodeType),
                'alreadyDone' => false,
                'written' => 0,
                'skipped' => 0,
                'skippedOrders' => [],
                'orderSn' => '',
                'orderId' => 0,
                'batchNo' => (string)$batch['batch_no'],
                'staffId' => (int)($identity['staff_id'] ?? 0),
                'scannedAt' => LogisticsSupport::now(),
                'nextNodeType' => $this->nextOf($nodeType),
                'nextNodeText' => $this->nextOf($nodeType) !== null ? self::nodeText((string)$this->nextOf($nodeType)) : '无',
                'batchStatus' => $transition,
            ];
        }
        $res = $this->writeOrders($identity, $orders, $nodeType, $evidence, $batch, false);
        $res['written'] = $res['writtenCount'];
        unset($res['writtenCount']);
        return $res;
    }

    /**
     * 单/多单写节点（$strict=true 时顺序不合法直接抛错；false 时跳过并计数）
     */
    protected function writeOrders(array $identity, array $orders, string $nodeType, array $evidence, ?array $batch, bool $strict): array
    {
        $written = 0;
        $already = 0;
        $skipped = 0;
        $skippedOrders = [];
        $firstNodeId = 0;
        $firstSn = '';
        $scannedAt = LogisticsSupport::now();
        $prev = self::PREV_NODE[$nodeType];

        foreach ($orders as $order) {
            $orderId = (int)($order['order_id'] ?? 0);
            $orderSn = (string)($order['order_sn'] ?? '');
            if ($orderId <= 0 || $orderSn === '') continue;

            // ① 幂等：同单同类型只记首次
            $existing = $this->existingNode($orderSn, $nodeType);
            if ($existing) {
                $already++;
                if ($firstNodeId === 0) {
                    $firstNodeId = (int)$existing['node_id'];
                    $firstSn = $orderSn;
                    $scannedAt = (string)$existing['scanned_at'];
                }
                continue;
            }
            // ② 顺序：不能跳节点
            if ($prev !== null && !$this->existingNode($orderSn, (string)$prev)) {
                if ($strict) {
                    throw new LogisticsException(
                        LogisticsErrorCode::NODE_OUT_OF_ORDER,
                        '节点顺序不合法：请先完成「' . self::nodeText((string)$prev) . '」再报「' . self::nodeText($nodeType) . '」',
                        ['orderSn' => $orderSn, 'nodeType' => $nodeType, 'requiredPrev' => $prev]
                    );
                }
                $skipped++;
                $skippedOrders[] = $orderSn;
                continue;
            }
            // ③ 写节点（advance_key 唯一键兜底并发重报）
            $row = [
                'order_id' => $orderId,
                'order_sn' => $orderSn,
                'logistics_no' => (string)($order['logistics_no'] ?? ''),
                'batch_no' => (string)($order['logistics_batch_no'] ?? ''),
                'node' => $nodeType,
                'node_seq' => self::NODE_SEQ[$nodeType],
                // exception 用 abnormal：advance_key 为 NULL，不影响主线唯一键
                'op' => $nodeType === 'exception' ? 'abnormal' : 'advance',
                'operator_uid' => (int)($identity['operator_uid'] ?? 0),
                'operator_no' => (string)($identity['operator_no'] ?? ''),
                'operator_name' => (string)($identity['operator_name'] ?? ''),
                'operator_role' => (string)($identity['operator_role'] ?? 'courier'),
                'operator_org' => (string)($identity['operator_org'] ?? ''),
                'staff_id' => (int)($identity['staff_id'] ?? 0),
                'scanned_at' => LogisticsSupport::now(),
                'reported_at' => LogisticsSupport::now(),
                'source' => $evidence['source'],
                'location_lat' => $evidence['lat'],
                'location_lng' => $evidence['lng'],
                'photo_count' => count($evidence['photos']),
                'payload_json' => [
                    'checkin' => true,
                    'nodeText' => self::nodeText($nodeType),
                    'remark' => $evidence['remark'],
                    'photos' => $evidence['photos'],
                    'locationType' => 'chooseLocation',
                    'staffNo' => (string)($identity['operator_no'] ?? ''),
                    'staffName' => (string)($identity['operator_name'] ?? ''),
                ],
                'client_id' => $evidence['client_id'],
                'app_version' => $evidence['app_version'],
            ];
            $res = $this->nodes->add($row);
            if (!empty($res['alreadyDone'])) {
                $already++;
                continue;
            }
            $written++;
            if ($firstNodeId === 0) {
                $firstNodeId = (int)($res['nodeId'] ?? 0);
                $firstSn = $orderSn;
            }
        }

        $transition = $batch ? $this->applyBatchTransition($identity, $batch, $nodeType) : ['applied' => false];
        $next = $this->nextOf($nodeType);

        return [
            'nodeType' => $nodeType,
            'nodeText' => self::nodeText($nodeType),
            'alreadyDone' => $written === 0 && $already > 0,
            'written' => $written,
            'writtenCount' => $written,
            'alreadyCount' => $already,
            'skipped' => $skipped,
            'skippedOrders' => array_slice($skippedOrders, 0, 20),
            'nodeId' => $firstNodeId,
            'orderSn' => $firstSn,
            'batchNo' => $batch ? (string)$batch['batch_no'] : '',
            'staffId' => (int)($identity['staff_id'] ?? 0),
            'scannedAt' => $scannedAt,
            'nextNodeType' => $next,
            'nextNodeText' => $next !== null ? self::nodeText((string)$next) : '无',
            'batchStatus' => $transition,
        ];
    }

    // ==================================================================
    // 进度（小程序：6 个按钮的可用/已完成状态）
    // ==================================================================

    /**
     * @param array $identity
     * @param array $query ['order_id'|'order_sn']
     */
    public function progress(array $identity, array $query): array
    {
        $identity = $this->normalizeIdentity($identity);
        $order = $this->findOrder((int)($query['order_id'] ?? 0), trim((string)($query['order_sn'] ?? '')));
        $this->assertOrderAccess($identity, $order);
        $orderSn = (string)$order['order_sn'];

        $rows = Db::name('msd_logistics_node')->where('order_sn', $orderSn)
            ->whereIn('node', self::NODE_TYPES)
            ->order('node_id asc')->select()->toArray();
        $byNode = [];
        foreach ($rows as $r) {
            $n = (string)$r['node'];
            if (!isset($byNode[$n])) {
                $byNode[$n] = [
                    'scannedAt' => (string)$r['scanned_at'],
                    'nodeId' => (int)$r['node_id'],
                    'staffId' => (int)($r['staff_id'] ?? 0),
                    'op' => (string)$r['op'],
                ];
            }
        }
        $steps = [];
        $next = null;
        foreach (self::NODE_TYPES as $type) {
            $done = isset($byNode[$type]);
            $prev = self::PREV_NODE[$type];
            $prevDone = $prev === null || isset($byNode[$prev]);
            $available = !$done && $prevDone && $type !== 'exception';
            if ($available && $next === null && $type !== 'exception') $next = $type;
            $steps[] = [
                'nodeType' => $type,
                'nodeText' => self::nodeText($type),
                'done' => $done,
                'available' => $available,
                'doneAt' => $done ? $byNode[$type]['scannedAt'] : null,
                'byStaffId' => $done ? $byNode[$type]['staffId'] : 0,
            ];
        }
        // exception 随时可报（不占主线 next）
        foreach ($steps as &$s) {
            if ($s['nodeType'] === 'exception') $s['available'] = true;
        }
        unset($s);
        if ($next === null) {
            // 全部完成 → 保持 null（文案「已完成全部打卡」）
        }

        return [
            'orderId' => (int)$order['order_id'],
            'orderSn' => $orderSn,
            'batchNo' => (string)($order['logistics_batch_no'] ?? ''),
            'logisticsStatus' => (string)($order['logistics_status'] ?? ''),
            'nextNodeType' => $next,
            'nextNodeText' => $next !== null ? self::nodeText((string)$next) : '已完成全部打卡',
            'finished' => isset($byNode['deliver']),
            'steps' => $steps,
            'exceptionActive' => isset($byNode['exception']),
        ];
    }

    // ==================================================================
    // 身份 / 归属 / 顺序 校验
    // ==================================================================

    /** 规整身份：配送员身份必须 approved + status=1 + staff_type=courier（fail-closed） */
    protected function normalizeIdentity(array $identity): array
    {
        $role = (string)($identity['role'] ?? 'merchant');
        $merId = (int)($identity['mer_id'] ?? 0);
        if ($merId <= 0) {
            throw new LogisticsException(LogisticsErrorCode::ROLE_DENIED, '缺少品牌身份，请重新登录');
        }
        $out = [
            'role' => $role,
            'mer_id' => $merId,
            'merchant_admin_id' => (int)($identity['merchant_admin_id'] ?? 0),
            'operator_uid' => (int)($identity['uid'] ?? 0),
            'staff_id' => 0,
            'operator_role' => $role === 'courier' ? 'courier' : 'merchant',
            'operator_no' => 'mer' . $merId,
            'operator_name' => '商户#' . $merId,
            'operator_org' => '',
        ];
        if ($role !== 'courier') {
            // 商户身份：operator_uid 用商户账号 id，便于审计
            $out['operator_uid'] = (int)($identity['merchant_admin_id'] ?? ($identity['uid'] ?? 0));
            return $out;
        }
        $staff = is_array($identity['staff'] ?? null) ? $identity['staff'] : null;
        if (!$staff) {
            throw new LogisticsException(LogisticsErrorCode::ROLE_DENIED, '未找到配送员档案，请先在平台「配送员管理」建档并绑定微信');
        }
        if ((string)($staff['audit_status'] ?? '') !== 'approved') {
            throw new LogisticsException(LogisticsErrorCode::ROLE_DENIED, '配送员档案未审批通过，暂不可打卡');
        }
        if ((int)($staff['status'] ?? 0) !== 1) {
            throw new LogisticsException(LogisticsErrorCode::ROLE_DENIED, '配送员已停用，请联系平台');
        }
        if ((string)($staff['staff_type'] ?? '') !== 'courier') {
            throw new LogisticsException(LogisticsErrorCode::ROLE_DENIED, '当前人员不是配送员，不能执行打卡');
        }
        $out['staff_id'] = (int)($staff['staff_id'] ?? 0);
        $out['operator_no'] = mb_substr((string)($staff['staff_no'] ?? ''), 0, 32);
        $out['operator_name'] = mb_substr((string)($staff['staff_name'] ?? ''), 0, 50);
        $out['operator_role'] = 'courier';
        $out['operator_org'] = mb_substr((string)($staff['partner_name'] ?? ($staff['route_line'] ?? '')), 0, 64);
        $out['operator_uid'] = (int)($staff['uid'] ?? ($identity['uid'] ?? 0));
        $out['staff'] = $staff;
        return $out;
    }

    /** 取订单（不校验归属；归属由 assertOrderAccess 判） */
    protected function findOrder(int $orderId, string $orderSn): array
    {
        $q = Db::name('store_order');
        if ($orderId > 0) {
            $q->where('order_id', $orderId);
        } elseif ($orderSn !== '') {
            $q->where('order_sn', $orderSn);
        } else {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '缺少 order_id / order_sn');
        }
        $order = $q->find();
        if (!$order) {
            throw new LogisticsException(LogisticsErrorCode::ORDER_NOT_FOUND, '订单不存在');
        }
        if ((int)($order['is_del'] ?? 0) === 1) {
            throw new LogisticsException(LogisticsErrorCode::ORDER_NOT_FOUND, '订单不存在（已删除）');
        }
        if ((int)($order['city_delivery_type'] ?? 0) !== 3) {
            throw new LogisticsException(LogisticsErrorCode::ORDER_NOT_CITY, '非同城配送订单，不能打卡', ['orderSn' => (string)$order['order_sn']]);
        }
        if ((int)($order['paid'] ?? 0) !== 1) {
            throw new LogisticsException(LogisticsErrorCode::ORDER_NOT_PAID, '订单未支付，不能打卡', ['orderSn' => (string)$order['order_sn']]);
        }
        return $order;
    }

    /**
     * 订单归属：
     *   · 商户身份 → order.mer_id 必须 = token mer_id（跨商户 403）
     *   · 商户自建配送员 → staff.mer_id 必须 = order.mer_id，且必须 approved
     *   · 平台自有/合作方配送员 → 批次承运人/手机号/派单留痕命中；未归批订单放行（待派单平台线路）
     */
    protected function assertOrderAccess(array $identity, array $order): void
    {
        $merId = (int)$identity['mer_id'];
        $orderMer = (int)($order['mer_id'] ?? 0);
        if ((string)$identity['role'] !== 'courier') {
            if ($orderMer !== $merId) {
                throw new LogisticsException(LogisticsErrorCode::ROLE_DENIED, '只能上报本品牌的订单', ['orderSn' => (string)$order['order_sn']]);
            }
            return;
        }
        $staff = $identity['staff'] ?? [];
        $ownerType = (string)($staff['owner_type'] ?? 'own');
        if ($ownerType === 'merchant_self') {
            if ((int)($staff['mer_id'] ?? 0) !== $orderMer) {
                throw new LogisticsException(LogisticsErrorCode::ROLE_DENIED, '只能上报本品牌的订单（跨品牌已拒绝）', ['orderSn' => (string)$order['order_sn']]);
            }
            return;
        }
        $batchNo = trim((string)($order['logistics_batch_no'] ?? ''));
        if ($batchNo === '') {
            return; // 平台线路尚未归批：接单打卡放行
        }
        $batch = Db::name('msd_logistics_batch')->where('batch_no', $batchNo)->find();
        if (!$batch) {
            throw new LogisticsException(LogisticsErrorCode::BATCH_NOT_FOUND, '订单所属批次不存在', ['batchNo' => $batchNo]);
        }
        if (!$this->isAssignedToStaff($batch, $staff)) {
            throw new LogisticsException(LogisticsErrorCode::ROLE_DENIED, '该批次未派给你，不能打卡', ['batchNo' => $batchNo]);
        }
    }

    /** 批次归属：批次承运人姓名/手机号命中，或已有本 staff 的节点留痕 */
    protected function isAssignedToStaff(array $batch, array $staff): bool
    {
        $staffId = (int)($staff['staff_id'] ?? 0);
        $batchNo = (string)($batch['batch_no'] ?? '');
        if ($staffId > 0 && $batchNo !== '') {
            $hit = Db::name('msd_logistics_node')->where('batch_no', $batchNo)->where('staff_id', $staffId)->count();
            if ((int)$hit > 0) return true;
        }
        $name = trim((string)($staff['staff_name'] ?? ''));
        $mobile = trim((string)($staff['mobile'] ?? ''));
        if ($name !== '' && trim((string)($batch['courier'] ?? '')) === $name) return true;
        if ($mobile !== '' && trim((string)($batch['courier_phone'] ?? '')) === $mobile) return true;
        return false;
    }

    protected function findBatch(int $batchId, string $batchNo): array
    {
        $q = Db::name('msd_logistics_batch');
        if ($batchId > 0) {
            $q->where('batch_id', $batchId);
        } elseif ($batchNo !== '') {
            $q->where('batch_no', $batchNo);
        } else {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '缺少 batch_id / batch_no');
        }
        $batch = $q->find();
        if (!$batch) {
            throw new LogisticsException(LogisticsErrorCode::BATCH_NOT_FOUND, '批次不存在');
        }
        return $batch;
    }

    protected function assertBatchAccess(array $identity, array $batch): void
    {
        $batchNo = (string)$batch['batch_no'];
        if ((string)$identity['role'] !== 'courier') {
            $merId = (int)$identity['mer_id'];
            $ok = Db::name('store_order')->where('logistics_batch_no', $batchNo)
                ->where('city_delivery_type', 3)->where('is_del', 0)->where('mer_id', $merId)->count();
            if ((int)$ok === 0) {
                throw new LogisticsException(LogisticsErrorCode::ROLE_DENIED, '该批次没有本品牌的订单，不能操作', ['batchNo' => $batchNo]);
            }
            return;
        }
        if (!$this->isAssignedToStaff($batch, $identity['staff'] ?? [])) {
            throw new LogisticsException(LogisticsErrorCode::ROLE_DENIED, '该批次未派给你，不能打卡', ['batchNo' => $batchNo]);
        }
    }

    /** 已存在的同单同类型节点（exception 取 abnormal 首条） */
    protected function existingNode(string $orderSn, string $nodeType): ?array
    {
        if ($orderSn === '') return null;
        $q = Db::name('msd_logistics_node')->where('order_sn', $orderSn)->where('node', $nodeType);
        $q->where('op', $nodeType === 'exception' ? 'abnormal' : 'advance');
        $row = $q->order('node_id asc')->find();
        return $row ?: null;
    }

    protected function nextOf(string $nodeType): ?string
    {
        $chain = ['accept', 'arrive_pickup', 'depart', 'arrive', 'deliver'];
        $idx = array_search($nodeType, $chain, true);
        if ($idx === false) return null; // exception 不在主线
        return $chain[$idx + 1] ?? null;
    }

    /** 经纬度校验：空=null；非法/越界 400 */
    protected function coord($value, string $field, float $min, float $max): ?float
    {
        if ($value === null || $value === '') return null;
        if (!is_numeric($value)) {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, $field . ' 必须是数字', ['field' => $field]);
        }
        $v = (float)$value;
        if ($v < $min || $v > $max) {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, $field . ' 超出合法范围', ['field' => $field]);
        }
        return round($v, 6);
    }

    /**
     * 批次状态联动（CAS：只在允许的来源状态下推进，重复上报不覆盖人工状态）
     * @return array{applied:bool,from:string,to:string}
     */
    protected function applyBatchTransition(array $identity, array $batch, string $nodeType): array
    {
        if (!isset(self::BATCH_TRANSITION[$nodeType])) {
            return ['applied' => false, 'from' => (string)$batch['status'], 'to' => (string)$batch['status']];
        }
        $t = self::BATCH_TRANSITION[$nodeType];
        $now = LogisticsSupport::now();
        $data = ['status' => $t['to'], 'update_time' => $now];
        if ($nodeType === 'depart') {
            $data['depart_at'] = Db::raw('COALESCE(depart_at, ' . $this->quote($now) . ')');
        }
        $hit = Db::name('msd_logistics_batch')->where('batch_no', (string)$batch['batch_no'])
            ->whereIn('status', $t['from'])->update($data);
        return ['applied' => (int)$hit > 0, 'from' => (string)$batch['status'], 'to' => $t['to']];
    }

    /** 极简单引号转义（仅用于内部拼 COALESCE 的时间字面量，非用户输入） */
    protected function quote(string $v): string
    {
        return "'" . str_replace("'", "''", $v) . "'";
    }
}
