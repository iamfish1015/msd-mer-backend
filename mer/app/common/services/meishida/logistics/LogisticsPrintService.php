<?php
// +----------------------------------------------------------------------
// | 每食达 B3：打单/补打服务（B3）
// | OWNER: b3-be-flow-a
// | 职责：截单校验、灰度/权限、生成 logistics_no、写 tag（单据码）/print_task、
// |       幂等（X-Idempotency-Key + 已打单判断）、补打（≤ logistics.tag_reprint_max）、
// |       平台仓代打（print_source=warehouse / operator_role=warehouse|platform）、返回打印载荷。
// | 口径（P0）：
// |   * 单据码 1 单 1 行（tag_seq=0, code_kind='order', tag_no=orderSn）；不生成件码行；
// |     qty=订单总箱数；weight_per_unit=整单标准净重÷箱数（2位）；订单重量=qty*weight_per_unit。
// |   * 截单：按订单 create_time 归班（<当日 08:00 → 当日 08:00；≥08:00 → 次日 08:00），
// |     now < 截单时刻 → PRINT_CUTOFF_NOT_REACHED(422)；补打不再校验截单。
// |   * 补打：同一 tag 行更新 qr/ts/sig/chk6、print_count+1、print_task_id/printed_at；不新增行/节点；
// |     旧物理标签扫码因 qr_payload 与库不一致 → LOGISTICS_QR_REPLACED。
// |   * 幂等：同操作人/入口 + 同 X-Idempotency-Key（10 分钟内）→ 返回首次任务结果 + alreadyDone:true。
// |   * 已打单再以 reprint=0 调 → PRINT_DUPLICATE(409)；补打缺原因 → PRINT_REPRINT_REASON_REQUIRED(422)；
// |     补打超限 → PRINT_REPRINT_LIMIT(422)。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\logistics;

use app\common\repositories\meishida\LogisticsNodeRepository;
use app\common\repositories\meishida\LogisticsPrintTaskRepository;
use app\common\repositories\meishida\LogisticsTagRepository;
use think\facade\Cache;
use think\facade\Db;

class LogisticsPrintService
{
    /** 单次打单最大订单数 */
    const MAX_ORDERS = 50;

    /** 允许的模板 */
    const TEMPLATES = ['label_60x40', 'delivery_note', 'handover'];
    const LABEL_PAPERS = ['label40x60', 'label50x70', 'label60x40'];

    /** 订单快照中允许打单的状态（前置：wait_print；printed 仅补打） */
    const STATE_WAIT_PRINT = 'wait_print';
    const STATE_PRINTED = 'printed';

    /** @var QrService */
    protected $qr;
    /** @var LogisticsConfigService */
    protected $config;
    /** @var LogisticsNodeRepository */
    protected $nodes;
    /** @var LogisticsTagRepository */
    protected $tags;
    /** @var LogisticsPrintTaskRepository */
    protected $tasks;
    /** @var LogisticsStateService */
    protected $state;
    /** @var LogisticsLockService */
    protected $locks;

    public function __construct(
        ?QrService $qr = null,
        ?LogisticsConfigService $config = null,
        ?LogisticsNodeRepository $nodes = null,
        ?LogisticsTagRepository $tags = null,
        ?LogisticsPrintTaskRepository $tasks = null,
        ?LogisticsStateService $state = null,
        ?LogisticsLockService $locks = null
    ) {
        $this->qr = $qr ?: app()->make(QrService::class);
        $this->config = $config ?: app()->make(LogisticsConfigService::class);
        $this->nodes = $nodes ?: app()->make(LogisticsNodeRepository::class);
        $this->tags = $tags ?: app()->make(LogisticsTagRepository::class);
        $this->tasks = $tasks ?: app()->make(LogisticsPrintTaskRepository::class);
        $this->state = $state ?: app()->make(LogisticsStateService::class);
        $this->locks = $locks ?: app()->make(LogisticsLockService::class);
    }

    /**
     * 打单（首发/补打统一入口；reprint 由 $params['reprint'] 或 reprint() 决定）
     * @param int $merId 商户 ID（/mer、/api 商户=本商户；/api 仓、/sys 平台=0 表示代打不限商户，仅限灰度）
     * @param array $params ['orderSns'=>string[],'orderIds'=>int[],'template'=>'label_60x40','reprint'=>0,'reprintReason'=>'','qrVersion'=>2,'printerSn'=>'']
     * @param array $operator ['operator_uid'=>int,'operator_role'=>'merchant|warehouse|platform','print_source'=>'merchant|warehouse','operator_no'=>'','operator_name'=>'','operator_org'=>'','mer_id'=>int]
     * @param string $idempotencyKey X-Idempotency-Key
     * @return array{taskId:int,taskNo:string,printSource:string,cutoff:string,orders:array}
     */
    public function print(int $merId, array $params, array $operator, string $idempotencyKey = ''): array
    {
        $this->config->requireEnabled();

        $operatorRole = (string)($operator['operator_role'] ?? 'merchant');
        if (!in_array($operatorRole, ['merchant', 'warehouse', 'platform'], true)) {
            throw new LogisticsException(LogisticsErrorCode::ROLE_DENIED, '无打单权限');
        }
        $printSource = (string)($operator['print_source'] ?? ($operatorRole === 'merchant' ? 'merchant' : 'warehouse'));
        if ($operatorRole === 'merchant') $printSource = 'merchant';
        if ($operatorRole !== 'merchant' && !$this->config->printFallbackEnabled()) {
            throw new LogisticsException(LogisticsErrorCode::PRINT_NO_PERMISSION, '平台仓代打未开启（logistics.print_fallback_enabled=0）');
        }

        $isReprint = !empty($params['reprint']);
        $orderSns = $this->normalizeOrderSns($params);
        $orderIds = $this->normalizeOrderIds($params);
        if (!$orderSns && !$orderIds) {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '缺少 orderSns 或 orderIds');
        }
        if (count($orderSns) + count($orderIds) > self::MAX_ORDERS) {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '单次打单最多 ' . self::MAX_ORDERS . ' 单');
        }
        $template = trim((string)($params['template'] ?? 'label_60x40'));
        if ($template === '') $template = 'label_60x40';
        if (!in_array($template, self::TEMPLATES, true)) {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '不支持的打印模板：' . $template);
        }
        // 2026-12-30：不干胶标签纸规格 + 横竖（不传时保持旧行为：云打印走 label_cloud_paper 默认 mm58）
        $labelPaper = strtolower(trim((string)($params['paper'] ?? '')));
        if ($labelPaper !== '' && !in_array($labelPaper, self::LABEL_PAPERS, true)) {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '不支持的标签纸规格：' . $labelPaper . '（支持 40×60=label40x60 / 50×70=label50x70）');
        }
        $orientation = strtolower(trim((string)($params['orientation'] ?? '')));
        if ($orientation !== '' && !in_array($orientation, ['portrait', 'landscape'], true)) {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, 'orientation 仅支持 portrait（竖版）/ landscape（横版）');
        }
        if ($orientation === '') $orientation = 'portrait';
        $reprintReason = trim((string)($params['reprintReason'] ?? ''));
        if ($isReprint && $reprintReason === '') {
            throw new LogisticsException(LogisticsErrorCode::PRINT_REPRINT_REASON_REQUIRED, '补打必须填写补打原因（reprintReason）', [
                'reprintMax' => $this->config->reprintMax(),
            ]);
        }
        if (mb_strlen($reprintReason) > 64) $reprintReason = mb_substr($reprintReason, 0, 64);
        $qrVersionParam = isset($params['qrVersion']) && $params['qrVersion'] !== '' && $params['qrVersion'] !== null
            ? (int)$params['qrVersion'] : 0;
        if ($qrVersionParam !== 0 && !in_array($qrVersionParam, [1, 2], true)) {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, 'qrVersion 仅支持 1 或 2');
        }
        $printerSn = mb_substr(trim((string)($params['printerSn'] ?? '')), 0, 64);
        $idemKey = trim($idempotencyKey);
        if ($idemKey === '' && !empty($params['idempotencyKey'])) $idemKey = trim((string)$params['idempotencyKey']);
        if (mb_strlen($idemKey) > 64) $idemKey = mb_substr($idemKey, 0, 64);

        // 幂等重放（同操作人 + 同 key 10 分钟内 → 首次结果 + alreadyDone）
        if ($idemKey !== '') {
            $replay = $this->replayIdem($idemKey, $merId, $operatorRole);
            if ($replay !== null) return $replay;
        }

        // 串行化：**仅按订单集合**加锁（不含 idemKey/角色/操作人）——
        //   * 同 key 并发：串行后 replayIdem → 200 alreadyDone（同任务）；
        //   * 不同 key 并发（F-02）：串行后进入 doPrint 见已打单 → 409 PRINT_DUPLICATE；
        //   * 多单逐单加锁（字典序获取），重叠订单集合也互斥；Redis 不可用时降级，由 DB 唯一键兜底。
        $lockKeys = [];
        foreach ($orderSns as $sn) $lockKeys[] = 'print:order:' . $sn;
        foreach ($orderIds as $oid) $lockKeys[] = 'print:oid:' . $oid;
        return $this->locks->withLocks($lockKeys, function () use (
            $merId, $params, $operator, $operatorRole, $printSource, $isReprint, $orderSns, $orderIds,
            $template, $reprintReason, $qrVersionParam, $printerSn, $idemKey, $labelPaper, $orientation
        ) {
            // 临界区内再次检查幂等（同 key 并发）
            if ($idemKey !== '') {
                $replay = $this->replayIdem($idemKey, $merId, $operatorRole);
                if ($replay !== null) return $replay;
            }
            return $this->doPrint($merId, $orderSns, $orderIds, $template, $isReprint, $reprintReason, $qrVersionParam, $printerSn, $idemKey, $operator, $operatorRole, $printSource, $labelPaper, $orientation);
        }, 30, 8000);
    }

    /**
     * 补打（reprint=1；必须带原因；≤ logistics.tag_reprint_max）
     * @return array{taskId:int,taskNo:string,printSource:string,cutoff:string,orders:array}
     */
    public function reprint(int $merId, array $params, array $operator, string $idempotencyKey = ''): array
    {
        $params['reprint'] = 1;
        return $this->print($merId, $params, $operator, $idempotencyKey);
    }

    /**
     * 生成标签载荷（单据码；P0 不生成件码），供打印预览/补打/联调复用
     * @param array $orders 订单行（含 order_sn/order_id/mer_id/logistics_no/...）
     * @param array $options ['qrVersion'=>2,'template'=>'label_60x40']
     * @return array 标签数组
     */
    public function labels(array $orders, array $options = []): array
    {
        $out = [];
        foreach ($orders as $order) {
            if (!is_array($order) || empty($order['order_sn'])) continue;
            $info = $this->orderProductInfo($order);
            $merName = $this->merchantName((int)($order['mer_id'] ?? 0));
            $orderSn = (string)$order['order_sn'];
            $logisticsNo = (string)($order['logistics_no'] ?? '');
            $label = [
                'orderSn' => $orderSn,
                'tagNo' => $orderSn,
                'codeKind' => 'order',
                'logisticsNo' => $logisticsNo,
                'merId' => (int)($order['mer_id'] ?? 0),
                'merName' => $merName,
                'receiverName' => (string)($order['real_name'] ?? ''),
                'receiverPhone' => (string)($order['user_phone'] ?? ''),
                'receiverAddress' => (string)($order['user_address'] ?? ''),
                'productName' => $info['productName'],
                'spec' => $info['spec'],
                'qty' => $info['pieces'],
                'weightPerUnit' => $info['weightPerUnit'],
                'weightKg' => $info['weightKg'],
                'tempZone' => $info['tempZone'],
                'pieces' => [[
                    'tagNo' => $orderSn,
                    'tagSeq' => 0,
                    'codeKind' => 'order',
                    'productName' => $info['productName'],
                    'spec' => $info['spec'],
                    'qty' => $info['pieces'],
                    'weightPerUnit' => $info['weightPerUnit'],
                    'tempZone' => $info['tempZone'],
                ]],
            ];
            $out[] = $label;
        }
        return $out;
    }

    /**
     * 对外：订单商品/规格/重量/温区信息（订单列表/详情复用；失败返回安全默认值）
     * @return array{pieces:int,productName:string,spec:string,weightPerUnit:float,weightKg:float,tempZone:string}
     */
    public function productInfo(array $order): array
    {
        try {
            return $this->orderProductInfo($order);
        } catch (\Throwable $e) {
            return [
                'pieces' => max(1, (int)($order['total_num'] ?? 1)),
                'productName' => '',
                'spec' => '',
                'weightPerUnit' => 0.0,
                'weightKg' => 0.0,
                'tempZone' => 'frozen',
            ];
        }
    }

    // ==================================================================
    // 内部：主流程
    // ==================================================================

    private function doPrint(
        int $merId,
        array $orderSns,
        array $orderIds,
        string $template,
        bool $isReprint,
        string $reprintReason,
        int $qrVersionParam,
        string $printerSn,
        string $idemKey,
        array $operator,
        string $operatorRole,
        string $printSource,
        string $labelPaper = '',
        string $orientation = 'portrait'
    ): array {
        // 1) 取订单（保持请求顺序；缺失 → ORDER_NOT_FOUND）
        $orders = $this->fetchOrders($orderSns, $orderIds);
        if (!$orders) {
            throw new LogisticsException(LogisticsErrorCode::ORDER_NOT_FOUND, '订单不存在');
        }
        $nowTs = time();
        $now = date('Y-m-d H:i:s', $nowTs);
        $reprintMax = $this->config->reprintMax();
        $gray = $this->config->gray();
        $grayRestricted = !empty($gray['merIds']);
        $isActorMerchant = ($operatorRole === 'merchant');

        // 2) 逐单校验（全部通过后再落库：任一单失败整批不落）
        $prepared = [];
        $firstCutoff = '';
        foreach ($orders as $order) {
            $orderSn = (string)$order['order_sn'];
            // 2.1 存在/未删除由 fetchOrders 保证
            // 2.2 同城平台配送单
            if ((int)$order['city_delivery_type'] !== 3) {
                throw new LogisticsException(LogisticsErrorCode::ORDER_NOT_CITY, '该订单不是同城平台配送订单，不可打单', [
                    'orderSn' => $orderSn,
                    'cityDeliveryType' => (int)$order['city_delivery_type'],
                ]);
            }
            // 2.3 已支付且未退款
            if ((int)$order['paid'] !== 1) {
                throw new LogisticsException(LogisticsErrorCode::ORDER_NOT_PAID, '订单未支付，不可打单', ['orderSn' => $orderSn]);
            }
            if ((int)$order['status'] < 0) {
                throw new LogisticsException(LogisticsErrorCode::ORDER_NOT_PAID, '订单已退款，不可打单', ['orderSn' => $orderSn, 'orderStatus' => (int)$order['status']]);
            }
            if ((int)$order['status'] > 0) {
                throw new LogisticsException(LogisticsErrorCode::PRINT_NOT_READY, '订单已发货/已完成，不可打单', [
                    'orderSn' => $orderSn,
                    'orderStatus' => (int)$order['status'],
                    'logisticsStatus' => (string)$order['logistics_status'],
                ]);
            }
            // 2.4 商户归属（商户自打只能本商户；仓/平台代打不限）
            if ($isActorMerchant && (int)$order['mer_id'] !== $merId) {
                throw new LogisticsException(LogisticsErrorCode::PRINT_NO_PERMISSION, '只能打印本品牌的订单', [
                    'orderSn' => $orderSn,
                ]);
            }
            if ($merId > 0 && !$isActorMerchant && (int)$order['mer_id'] !== $merId) {
                throw new LogisticsException(LogisticsErrorCode::PRINT_NO_PERMISSION, '只能打印指定品牌的订单', ['orderSn' => $orderSn]);
            }
            // 2.5 灰度（灰度名单非空时必须在名单内；空名单=不限）
            if ($grayRestricted && !$this->config->isGrayMerchant((int)$order['mer_id'])) {
                throw new LogisticsException(LogisticsErrorCode::PRINT_NO_PERMISSION, '该品牌未开通同城配送（不在灰度名单）', [
                    'orderSn' => $orderSn,
                    'merId' => (int)$order['mer_id'],
                ]);
            }
            // 2.6 状态下发：B3 订单才可打单/补打
            $ls = (string)$order['logistics_status'];
            if ($ls === '') {
                throw new LogisticsException(LogisticsErrorCode::PRINT_NOT_READY, '订单未进入同城配送流程，不可打单', [
                    'orderSn' => $orderSn,
                    'logisticsStatus' => '',
                ]);
            }
            if ($ls !== self::STATE_WAIT_PRINT && $ls !== self::STATE_PRINTED) {
                throw new LogisticsException(LogisticsErrorCode::PRINT_NOT_READY, '订单已进入后续履约环节，不可打单/补打', [
                    'orderSn' => $orderSn,
                    'logisticsStatus' => $ls,
                ]);
            }

            // 2.7 截单（仅首发校验）：按 create_time 归班
            [$deliveryDate, $cutoffTs, $cutoffAt] = $this->slotFor((string)($order['create_time'] ?? ''), $nowTs);
            if (!$isReprint && $nowTs < $cutoffTs) {
                throw new LogisticsException(LogisticsErrorCode::PRINT_CUTOFF_NOT_REACHED, '未到截单时间（' . date('H:i', $cutoffTs) . ' 后可打单）', [
                    'orderSn' => $orderSn,
                    'cutoffAt' => $cutoffAt,
                    'deliveryDate' => $deliveryDate,
                    'session' => 'morning',
                    'now' => $now,
                ]);
            }
            if ($firstCutoff === '') $firstCutoff = $cutoffAt;

            // 2.8 首发/补打分发
            $tag = null;
            if ($isReprint) {
                if ($ls !== self::STATE_PRINTED) {
                    throw new LogisticsException(LogisticsErrorCode::PRINT_NOT_READY, '订单尚未打单，无需补打', [
                        'orderSn' => $orderSn,
                        'logisticsStatus' => $ls,
                    ]);
                }
                $rows = $this->tags->findByOrderSn($orderSn, 0);
                $tag = $rows[0] ?? null;
                if (!$tag) {
                    throw new LogisticsException(LogisticsErrorCode::PRINT_NOT_READY, '未找到已打印标签，无法补打', ['orderSn' => $orderSn]);
                }
                $printCount = (int)$tag['print_count'];
                $remaining = max(0, $reprintMax - $printCount);
                if ($printCount >= $reprintMax) {
                    throw new LogisticsException(LogisticsErrorCode::PRINT_REPRINT_LIMIT, '补打次数已达上限（最多补打 ' . $reprintMax . ' 次）', [
                        'orderSn' => $orderSn,
                        'reprintCount' => $printCount,
                        'reprintMax' => $reprintMax,
                        'remaining' => 0,
                    ]);
                }
            } else {
                if ($ls !== self::STATE_WAIT_PRINT) {
                    $rows = $this->tags->findByOrderSn($orderSn, 0);
                    $tag = $rows[0] ?? null;
                    throw new LogisticsException(LogisticsErrorCode::PRINT_DUPLICATE, '该订单已打单，如需重新打印请走补打并填写补打原因', [
                        'orderSn' => $orderSn,
                        'logisticsStatus' => $ls,
                        'reprintCount' => $tag ? (int)$tag['print_count'] : 0,
                        'reprintMax' => $reprintMax,
                        'remaining' => $tag ? max(0, $reprintMax - (int)$tag['print_count']) : $reprintMax,
                    ]);
                }
                $printCount = 0;
            }

            // 2.9 商品/重量/温区/商户/收件人
            $info = $this->orderProductInfo($order);
            if ($isReprint && $tag) {
                // 补打以库内标签为准（防止商品快照变化导致标签不一致）；空字段回退当前订单
                if ((string)$tag['product_name'] !== '') $info['productName'] = (string)$tag['product_name'];
                if ((string)$tag['spec'] !== '') $info['spec'] = (string)$tag['spec'];
                if ((int)$tag['qty'] > 0) $info['pieces'] = (int)$tag['qty'];
                if ((float)$tag['weight_per_unit'] > 0) $info['weightPerUnit'] = (float)$tag['weight_per_unit'];
                if ((string)$tag['temp_zone'] !== '') $info['tempZone'] = (string)$tag['temp_zone'];
                $info['weightKg'] = round($info['pieces'] * $info['weightPerUnit'], 2);
            }
            $merName = $this->merchantName((int)$order['mer_id']);
            $logisticsNo = '';
            if ($isReprint && $tag && (string)$tag['logistics_no'] !== '') {
                $logisticsNo = (string)$tag['logistics_no'];
            } elseif ((string)$order['logistics_no'] !== '') {
                $logisticsNo = (string)$order['logistics_no'];
            } else {
                $logisticsNo = $this->nextLogisticsNo((int)$order['order_id']);
            }

            $qrVersion = $qrVersionParam;
            if ($qrVersion === 0) {
                if ($isReprint && $tag && in_array((int)$tag['qr_version'], [1, 2], true)) {
                    $qrVersion = (int)$tag['qr_version'];
                } else {
                    $qrVersion = 2;
                }
            }
            $qr = $this->qr->orderCode($orderSn, $logisticsNo, null, $qrVersion);

            $prepared[] = [
                'order' => $order,
                'orderSn' => $orderSn,
                'orderId' => (int)$order['order_id'],
                'merId' => (int)$order['mer_id'],
                'merName' => $merName,
                'logisticsNo' => $logisticsNo,
                'deliveryDate' => $deliveryDate,
                'cutoffAt' => $cutoffAt,
                'reprint' => $isReprint,
                'tag' => $tag,
                'tagNo' => $orderSn,
                'qr' => $qr,
                'qrVersion' => $qrVersion,
                'info' => $info,
                'printCount' => $isReprint ? ($printCount + 1) : 0,
                'reprintRemaining' => $isReprint ? max(0, $reprintMax - ($printCount + 1)) : $reprintMax,
            ];
        }

        // 3) 打单任务元数据
        $allMerIds = array_values(array_unique(array_map(function ($p) { return $p['merId']; }, $prepared)));
        $taskMerId = count($allMerIds) === 1 ? $allMerIds[0] : ($merId > 0 ? $merId : 0);
        $operatorUid = (int)($operator['operator_uid'] ?? 0);
        $operatorNo = trim((string)($operator['operator_no'] ?? ''));
        $operatorName = trim((string)($operator['operator_name'] ?? ''));
        $operatorOrg = trim((string)($operator['operator_org'] ?? ''));
        $opForNode = [
            'uid' => $operatorUid,
            'no' => $operatorNo,
            'name' => $operatorName,
            'role' => $operatorRole,
            'org' => $operatorOrg,
        ];
        $orderSnsForTask = array_values(array_map(function ($p) { return $p['orderSn']; }, $prepared));
        $session = 'morning';

        // 4) 预构建返回/落库快照（label_json 保存完整标签快照，供幂等重放与补打对照）
        $ordersResult = [];
        foreach ($prepared as $p) {
            $ordersResult[] = $this->orderResult($p);
        }
        $labelSnapshot = [
            'version' => 2,
            'template' => $template,
            'paper' => $labelPaper,
            'orientation' => $orientation,
            'printedAt' => $now,
            'cutoff' => $firstCutoff,
            'session' => $session,
            'reprint' => $isReprint ? 1 : 0,
            'reprintReason' => $reprintReason,
            'operatorNo' => $operatorNo,
            'operatorName' => $operatorName,
            'orders' => $ordersResult,
        ];
        $taskCreate = [
            'mer_id' => $taskMerId,
            'operator_uid' => $operatorUid,
            'operator_role' => $operatorRole,
            'template' => $template,
            'session' => $session,
            'cutoff_at' => $firstCutoff !== '' ? $firstCutoff : null,
            'order_count' => count($prepared),
            'label_count' => count($prepared),
            'reprint' => $isReprint ? 1 : 0,
            'reprint_reason' => $reprintReason,
            'order_sns' => $orderSnsForTask,
            'label' => $labelSnapshot,
            'printer_sn' => $printerSn,
            'client_ip' => (string)($operator['client_ip'] ?? ''),
            'app_version' => (string)($operator['app_version'] ?? ''),
            'idempotency_key' => $idemKey,
            'status' => 'done',
            'print_source' => $printSource,
        ];

        // 5) 事务：task + tag（新增或补打更新）+ 节点/订单快照
        //    并发兜底（F-02）：锁降级/跨集合竞态时，tag uk_tag_no 冲突 → 同 key 重放；否则 409 PRINT_DUPLICATE（绝不 503）
        try {
            $tx = Db::transaction(function () use ($prepared, $taskCreate, $opForNode, $template, $printSource, $operatorRole, $now, $idemKey, $operator) {
            $taskRes = $this->tasks->create($taskCreate);
            $taskId = (int)$taskRes['taskId'];
            $taskNo = (string)$taskRes['taskNo'];
            $out = [];
            foreach ($prepared as $p) {
                if ($p['reprint']) {
                    $newCount = $this->tags->markReprinted($p['tagNo'], $p['qr'], $taskId);
                    $p['printCount'] = $newCount;
                } else {
                    $this->tags->create([
                        'tag_no' => $p['tagNo'],
                        'tag_seq' => 0,
                        'code_kind' => 'order',
                        'order_id' => $p['orderId'],
                        'order_sn' => $p['orderSn'],
                        'logistics_no' => $p['logisticsNo'],
                        'mer_id' => $p['merId'],
                        'batch_no' => '',
                        'product_name' => $p['info']['productName'],
                        'spec' => $p['info']['spec'],
                        'qty' => $p['info']['pieces'],
                        'weight_per_unit' => $p['info']['weightPerUnit'],
                        'temp_zone' => $p['info']['tempZone'],
                        'qr_payload' => (string)$p['qr']['qrContent'],
                        'qr_version' => (int)$p['qr']['version'],
                        'qr_ts' => (int)$p['qr']['ts'],
                        'sig' => (string)$p['qr']['sig'],
                        'chk6' => (string)$p['qr']['chk6'],
                        'printed_at' => $now,
                        'print_task_id' => $taskId,
                        'print_count' => 0,
                        'status' => 'printed',
                    ]);
                }
                // 节点 + 订单快照（首发写 order_printed；补打不新增节点，仅刷新快照 updated_at）
                $nodeInfo = $this->state->onPrinted($p['order'], [
                    'logistics_no' => $p['logisticsNo'],
                    'tag_no' => $p['tagNo'],
                    'operator' => $opForNode,
                    'qty' => $p['info']['pieces'],
                    'print_task_id' => $taskId,
                    'template' => $template,
                    'print_source' => $printSource,
                    'reprint' => $p['reprint'],
                    'now' => $now,
                    'idempotency_key' => $idemKey,
                    'app_version' => (string)($operator['app_version'] ?? ''),
                ]);
                $out[] = ['prepared' => $p, 'node' => $nodeInfo];
            }
            return ['taskId' => $taskId, 'taskNo' => $taskNo, 'items' => $out];
            });
        } catch (\Throwable $e) {
            if ($this->isDuplicate($e)) {
                if ($idemKey !== '') {
                    $replay = $this->replayIdem($idemKey, $merId, $operatorRole);
                    if ($replay !== null) return $replay;
                }
                $first = $prepared[0] ?? null;
                $firstSn = $first ? (string)$first['orderSn'] : '';
                $rows = $firstSn !== '' ? $this->tags->findByOrderSn($firstSn, 0) : [];
                $tag = $rows[0] ?? null;
                $tagCount = $tag ? (int)$tag['print_count'] : 0;
                throw new LogisticsException(LogisticsErrorCode::PRINT_DUPLICATE, '该订单已打单（或并发处理中）；如需重新打印请走补打并填写补打原因', [
                    'orderSn' => $firstSn,
                    'logisticsStatus' => 'printed',
                    'reprintCount' => $tagCount,
                    'reprintMax' => $reprintMax,
                    'remaining' => max(0, $reprintMax - $tagCount),
                ]);
            }
            throw $e;
        }

        // 6) 组装返回（补打次数以库内实际为准）
        $finalOrders = [];
        foreach ($tx['items'] as $item) {
            $p = $item['prepared'];
            $p['printCount'] = $p['reprint'] ? (int)$p['printCount'] : 0;
            $finalOrders[] = $this->orderResult($p);
        }
        // 7) 同城标签云打印：自动把每张标签发到云打印机（默认平台仓 P-01 58mm 小票）；失败不阻塞打单
        $cloudPrint = $this->dispatchLabelCloudPrint($finalOrders, $operator, (string)$tx['taskNo'], $labelPaper, $orientation);

        return [
            'taskId' => (int)$tx['taskId'],
            'taskNo' => (string)$tx['taskNo'],
            'status' => 'done',
            'printSource' => $printSource,
            'operatorRole' => $operatorRole,
            'template' => $template,
            'paper' => $labelPaper,
            'orientation' => $orientation,
            'reprint' => $isReprint ? 1 : 0,
            'reprintReason' => $reprintReason,
            'cutoff' => $firstCutoff,
            'cutoffAt' => $firstCutoff,
            'session' => $session,
            'printedAt' => $now,
            'count' => count($finalOrders),
            'totalLabels' => count($finalOrders),
            'orders' => $finalOrders,
            'alreadyDone' => false,
            'cloudPrint' => $cloudPrint,
        ];
    }

    /**
     * 同城标签云打印：打单成功后把每张标签发到云打印机（优先本品牌标签机；没有则平台仓 multi/pick 58mm 云打印机，如飞鹅 P-01）。
     * 由 config/meishida_print.php 的 label_cloud_print（默认 true）/ label_cloud_paper（默认 mm58）控制；
     * 任何失败只记在返回值 cloudPrint 里，绝不影响打单本身。
     */
    protected function dispatchLabelCloudPrint(array $finalOrders, array $operator, string $taskNo, string $labelPaper = '', string $orientation = 'portrait'): array
    {
        $out = ['enabled' => false, 'paper' => $labelPaper !== '' ? $labelPaper : 'mm58', 'orientation' => $orientation, 'total' => 0, 'sent' => 0, 'queued' => 0, 'failed' => 0, 'items' => []];
        try {
            /** @var \app\common\services\meishida\print\PrintConfig $cfg */
            $cfg = app()->make(\app\common\services\meishida\print\PrintConfig::class);
            $out['enabled'] = $cfg->labelCloudPrint();
            $out['paper'] = $labelPaper !== '' ? $labelPaper : $cfg->labelCloudPaper();
            if (!$out['enabled']) return $out;
            /** @var \app\common\services\meishida\print\PrinterService $printer */
            $printer = app()->make(\app\common\services\meishida\print\PrinterService::class);
        } catch (\Throwable $e) {
            return $out;
        }
        $paper = (string)$out['paper'];
        foreach ($finalOrders as $idx => $o) {
            $sn = (string)($o['orderSn'] ?? '');
            if ($sn === '') continue;
            $out['total']++;
            $actor = [
                'operator_type' => 'merchant',
                'operator_uid' => (int)($operator['operator_uid'] ?? 0),
                'operator_name' => (string)($operator['operator_name'] ?? '同城打单'),
                'mer_id' => (int)($o['merId'] ?? 0),
            ];
            try {
                $res = $printer->createTask([
                    'doc_type' => 'label',
                    'biz_type' => 'order',
                    'biz_no' => $sn,
                    'paper' => $paper,
                    'orientation' => $orientation,
                    'idempotency_key' => 'LBL-' . substr(md5($taskNo . '|' . $sn . '|' . $idx . '|' . $paper . '|' . $orientation . '|' . microtime(true)), 0, 24),
                    'remark' => '同城打单自动云打印 ' . $taskNo,
                ], $actor);
                $queued = !empty($res['queued']);
                $status = (string)($res['status'] ?? '');
                $ok = $queued || in_array($status, ['success', 'printed'], true);
                $out['items'][] = [
                    'orderSn' => $sn,
                    'taskNo' => (string)($res['task_no'] ?? ($res['taskNo'] ?? '')),
                    'status' => $status,
                    'queued' => $queued,
                    'ok' => $ok,
                    'error' => $ok ? '' : (string)($res['last_error'] ?? ($res['message'] ?? '')),
                ];
                if ($queued) $out['queued']++;
                elseif ($ok) $out['sent']++;
                else $out['failed']++;
            } catch (\Throwable $e) {
                $out['failed']++;
                $out['items'][] = ['orderSn' => $sn, 'taskNo' => '', 'status' => 'failed', 'queued' => false, 'ok' => false, 'error' => $e->getMessage()];
            }
        }
        return $out;
    }

    /** 组装单订单返回（与 label_json 快照同构） */
    private function orderResult(array $p): array
    {
        $order = $p['order'];
        $info = $p['info'];
        $qr = $p['qr'];
        return [
            'orderSn' => $p['orderSn'],
            'orderId' => $p['orderId'],
            'merId' => $p['merId'],
            'merName' => $p['merName'],
            'logisticsNo' => $p['logisticsNo'],
            'logisticsStatus' => 'printed',
            'logisticsNode' => 'order_printed',
            'qrContent' => (string)$qr['qrContent'],
            'tagNo' => $p['tagNo'],
            'cutoffAt' => $p['cutoffAt'],
            'deliveryDate' => $p['deliveryDate'],
            'receiverName' => (string)($order['real_name'] ?? ''),
            'receiverPhone' => (string)($order['user_phone'] ?? ''),
            'receiverAddress' => (string)($order['user_address'] ?? ''),
            'pieceCount' => $info['pieces'],
            'weightKg' => $info['weightKg'],
            'tempZone' => $info['tempZone'],
            'printCount' => (int)$p['printCount'],
            'pieces' => [[
                'tagNo' => $p['tagNo'],
                'tagSeq' => 0,
                'codeKind' => 'order',
                'qrContent' => (string)$qr['qrContent'],
                'productName' => $info['productName'],
                'spec' => $info['spec'],
                'qty' => $info['pieces'],
                'weightPerUnit' => $info['weightPerUnit'],
                'tempZone' => $info['tempZone'],
            ]],
        ];
    }

    // ==================================================================
    // 内部：订单读取/校验辅助
    // ==================================================================

    /**
     * 按请求顺序取订单（orderSns 优先；orderIds 补足）；缺失 → ORDER_NOT_FOUND
     * @return array 订单行数组（顺序与请求一致）
     */
    private function fetchOrders(array $orderSns, array $orderIds): array
    {
        $orders = [];
        if ($orderSns) {
            $rows = Db::name('store_order')->whereIn('order_sn', $orderSns)->where('is_del', 0)->select()->toArray();
            $map = [];
            foreach ($rows as $r) $map[(string)$r['order_sn']] = $r;
            $missing = [];
            foreach ($orderSns as $sn) {
                if (!isset($map[$sn])) $missing[] = $sn;
                else $orders[] = $map[$sn];
            }
            if ($missing) {
                throw new LogisticsException(LogisticsErrorCode::ORDER_NOT_FOUND, '订单不存在：' . implode('、', $missing), ['orderSns' => $missing]);
            }
        }
        $seenIds = array_map(function ($o) { return (int)$o['order_id']; }, $orders);
        if ($orderIds) {
            $need = array_values(array_diff($orderIds, $seenIds));
            if ($need) {
                $rows = Db::name('store_order')->whereIn('order_id', $need)->where('is_del', 0)->select()->toArray();
                $map = [];
                foreach ($rows as $r) $map[(int)$r['order_id']] = $r;
                $missing = [];
                foreach ($need as $oid) {
                    if (!isset($map[$oid])) $missing[] = $oid;
                    else $orders[] = $map[$oid];
                }
                if ($missing) {
                    throw new LogisticsException(LogisticsErrorCode::ORDER_NOT_FOUND, '订单不存在：' . implode('、', $missing), ['orderIds' => $missing]);
                }
            }
        }
        return $orders;
    }

    private function normalizeOrderSns(array $params): array
    {
        $raw = $params['orderSns'] ?? ($params['order_sns'] ?? []);
        if (is_string($raw)) $raw = preg_split('/[,，\s]+/u', $raw);
        if (!is_array($raw)) return [];
        $out = [];
        foreach ($raw as $one) {
            $one = trim((string)$one);
            if ($one !== '' && !in_array($one, $out, true)) $out[] = mb_substr($one, 0, 32);
        }
        return $out;
    }

    private function normalizeOrderIds(array $params): array
    {
        $raw = $params['orderIds'] ?? ($params['order_ids'] ?? []);
        if (is_string($raw)) $raw = preg_split('/[,，\s]+/u', $raw);
        if (!is_array($raw)) return [];
        $out = [];
        foreach ($raw as $one) {
            $id = (int)$one;
            if ($id > 0 && !in_array($id, $out, true)) $out[] = $id;
        }
        return $out;
    }

    /**
     * 截单归班：create_time < 当日 08:00 → 当日 08:00 截单；≥ 08:00 → 次日 08:00 截单
     * @return array{0:string,1:int,2:string} [deliveryDate, cutoffTs, cutoffAt]
     */
    private function slotFor(string $createTime, int $nowTs): array
    {
        $cutoffHm = $this->config->cutoff('morning');
        if (!preg_match('/^\d{2}:\d{2}$/', $cutoffHm)) {
            $cutoffHm = '08:00';
        }
        $ts = strtotime($createTime);
        if ($ts === false) $ts = $nowTs;
        $dayCutoff = strtotime(date('Y-m-d', $ts) . ' ' . $cutoffHm . ':00');
        if ($dayCutoff === false) $dayCutoff = strtotime(date('Y-m-d', $ts) . ' 08:00:00');
        if ($ts < $dayCutoff) {
            $deliveryTs = strtotime(date('Y-m-d', $ts));
            $cutoffTs = $dayCutoff;
        } else {
            $deliveryTs = strtotime(date('Y-m-d', $ts) . ' +1 day');
            $cutoffTs = strtotime(date('Y-m-d', $ts) . ' +1 day') + ((int)date('H', $dayCutoff) * 3600 + (int)date('i', $dayCutoff) * 60);
        }
        return [date('Y-m-d', $deliveryTs), $cutoffTs, date('Y-m-d H:i:s', $cutoffTs)];
    }

    /**
     * 订单商品/重量/温区/规格提取
     * 来源：eb_store_order_product.cart_info（product.store_name / productAttr.weight）
     *       + eb_meishida_product_ext（box_spec/net_content/storage_temp）
     * @return array{pieces:int,productName:string,spec:string,weightPerUnit:float,weightKg:float,tempZone:string}
     */
    private function orderProductInfo(array $order): array
    {
        $orderId = (int)($order['order_id'] ?? 0);
        $rows = $orderId > 0
            ? Db::name('store_order_product')->where('order_id', $orderId)->select()->toArray()
            : [];
        $productIds = [];
        $products = [];
        $pieces = 0;
        foreach ($rows as $row) {
            $ci = json_decode((string)($row['cart_info'] ?? ''), true);
            if (!is_array($ci)) $ci = [];
            $product = is_array($ci['product'] ?? null) ? $ci['product'] : [];
            $attr = is_array($ci['productAttr'] ?? null) ? $ci['productAttr'] : [];
            $num = max(1, (int)($row['product_num'] ?? 1));
            $pieces += $num;
            $pid = (int)($row['product_id'] ?? ($product['product_id'] ?? 0));
            if ($pid > 0) $productIds[] = $pid;
            $products[] = [
                'num' => $num,
                'name' => trim((string)($product['store_name'] ?? '')),
                'attr_weight' => (float)($attr['weight'] ?? 0),
                'pid' => $pid,
            ];
        }
        if ($pieces <= 0) $pieces = max(1, (int)($order['total_num'] ?? 1));

        // 商品档案扩展：温区/规格/净重
        $extMap = [];
        if ($productIds) {
            try {
                $extRows = Db::name('meishida_product_ext')->whereIn('product_id', array_values(array_unique($productIds)))
                    ->field('product_id,storage_temp,box_spec,net_content')->select()->toArray();
                foreach ($extRows as $e) $extMap[(int)$e['product_id']] = $e;
            } catch (\Throwable $e) {
                $extMap = [];
            }
        }

        $names = [];
        $specs = [];
        $zones = [];
        $totalWeight = 0.0;
        foreach ($products as $p) {
            if ($p['name'] !== '') $names[] = $p['name'];
            $ext = $extMap[$p['pid']] ?? [];
            $unitWeight = $p['attr_weight'] > 0 ? $p['attr_weight'] : $this->parseWeightKg((string)($ext['net_content'] ?? ''));
            if ($unitWeight <= 0) $unitWeight = 0.0;
            $totalWeight += $unitWeight * $p['num'];
            $boxSpec = trim((string)($ext['box_spec'] ?? ''));
            $netContent = trim((string)($ext['net_content'] ?? ''));
            $spec = $boxSpec;
            if ($netContent !== '' && mb_stripos($spec, $netContent) === false) {
                $spec = $spec !== '' ? ($spec . ' / ' . $netContent) : $netContent;
            }
            if ($spec !== '') $specs[] = $spec;
            $zones[] = $this->zoneFromStorageTemp((string)($ext['storage_temp'] ?? ''));
        }
        $productName = mb_substr(implode('、', array_values(array_unique($names))), 0, 100);
        $specStr = mb_substr(implode('；', array_values(array_unique($specs))), 0, 64);
        $totalWeight = round($totalWeight, 2);
        $weightPerUnit = round($totalWeight / max(1, $pieces), 2);
        $weightKg = round($pieces * $weightPerUnit, 2);
        $tempZone = 'frozen';
        if ($zones) {
            // 混合温区取最严格（frozen > chill > ambient）；P0 商品默认冷冻
            if (in_array('frozen', $zones, true)) $tempZone = 'frozen';
            elseif (in_array('chill', $zones, true)) $tempZone = 'chill';
            elseif (in_array('ambient', $zones, true)) $tempZone = 'ambient';
        }
        return [
            'pieces' => $pieces,
            'productName' => $productName,
            'spec' => $specStr,
            'weightPerUnit' => $weightPerUnit,
            'weightKg' => $weightKg,
            'tempZone' => $tempZone,
        ];
    }

    /** 从净重文本解析 kg（如 "10kg/件" → 10.0；"12kg" → 12.0；支持 斤 换算） */
    private function parseWeightKg(string $text): float
    {
        $text = trim($text);
        if ($text === '') return 0.0;
        if (preg_match('/(\d+(?:\.\d+)?)\s*(kg|KG|Kg|公斤)/u', $text, $m)) {
            return round((float)$m[1], 2);
        }
        if (preg_match('/(\d+(?:\.\d+)?)\s*(斤)/u', $text, $m)) {
            return round((float)$m[1] / 2, 2);
        }
        return 0.0;
    }

    /** storage_temp 文本 → tempZone 枚举 */
    private function zoneFromStorageTemp(string $storageTemp): string
    {
        $s = trim($storageTemp);
        if ($s === '') return 'frozen';
        if (mb_strpos($s, '冷冻') !== false || mb_strpos($s, '-18') !== false || mb_strpos($s, '-2') !== false) return 'frozen';
        if (mb_strpos($s, '冷藏') !== false || mb_strpos($s, '0-') !== false || mb_strpos($s, '0~') !== false || mb_strpos($s, '0～') !== false) return 'chill';
        if (mb_strpos($s, '常温') !== false || mb_strpos($s, '阴凉') !== false) return 'ambient';
        return 'frozen';
    }

    private function merchantName(int $merId): string
    {
        if ($merId <= 0) return '';
        try {
            $name = Db::name('merchant')->where('mer_id', $merId)->value('mer_name');
            return trim((string)$name);
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * 生成平台物流单号：L + yyyyMMdd + 4位日序（Redis 日序 + DB 当日最大序号兜底；冲突重试）
     */
    private function nextLogisticsNo(int $orderId): string
    {
        $ymd = date('Ymd');
        $prefix = 'L' . $ymd;
        $dbSeq = 0;
        try {
            $last = Db::name('msd_logistics_tag')->whereLike('logistics_no', $prefix . '%')
                ->order('tag_id desc')->value('logistics_no');
            if ($last) {
                $suffix = substr((string)$last, strlen($prefix));
                if (ctype_digit($suffix)) $dbSeq = (int)$suffix;
            }
        } catch (\Throwable $e) {
            $dbSeq = 0;
        }
        $seq = $dbSeq;
        try {
            $redisSeq = (int)Cache::store('redis')->inc('msd_logistics_no:' . $ymd, 1);
            if ($redisSeq > $seq) $seq = $redisSeq;
        } catch (\Throwable $e) {
        }
        for ($i = 0; $i < 6; $i++) {
            $seq++;
            $no = $prefix . str_pad((string)$seq, 4, '0', STR_PAD_LEFT);
            try {
                $exists = Db::name('msd_logistics_tag')->where('logistics_no', $no)->count() > 0
                    || Db::name('msd_logistics_node')->where('logistics_no', $no)->count() > 0;
            } catch (\Throwable $e) {
                $exists = false;
            }
            if (!$exists) return $no;
        }
        // 兜底：订单 ID 6 位（确定性唯一）
        return $prefix . str_pad((string)$orderId, 6, '0', STR_PAD_LEFT);
    }

    // ==================================================================
    // 内部：幂等重放 / 分布式锁
    // ==================================================================

    /**
     * 幂等重放：同 key + 10 分钟内 + 同操作角色；返回首次任务结果（alreadyDone/idempotent=true）
     */
    private function replayIdem(string $idemKey, int $merId, string $operatorRole): ?array
    {
        $merFilter = ($operatorRole === 'merchant') ? $merId : 0;
        $task = $this->tasks->findByIdem($idemKey, $merFilter);
        if (!$task) return null;
        if ((string)$task['operator_role'] !== $operatorRole) return null;
        $label = json_decode((string)($task['label_json'] ?? ''), true);
        if (!is_array($label)) $label = [];
        $orders = is_array($label['orders'] ?? null) ? array_values($label['orders']) : [];
        $data = [
            'taskId' => (int)$task['task_id'],
            'taskNo' => (string)$task['task_no'],
            'status' => (string)$task['status'],
            'printSource' => (string)$task['print_source'],
            'operatorRole' => (string)$task['operator_role'],
            'template' => (string)$task['template'],
            'paper' => (string)($label['paper'] ?? ''),
            'orientation' => (string)($label['orientation'] ?? 'portrait'),
            'reprint' => (int)$task['reprint'],
            'reprintReason' => (string)$task['reprint_reason'],
            'cutoff' => (string)($label['cutoff'] ?? ($task['cutoff_at'] ?? '')),
            'cutoffAt' => (string)($label['cutoff'] ?? ($task['cutoff_at'] ?? '')),
            'session' => (string)($task['session'] ?: 'morning'),
            'printedAt' => (string)($label['printedAt'] ?? $task['create_time']),
            'count' => count($orders),
            'totalLabels' => count($orders),
            'orders' => $orders,
            'alreadyDone' => true,
            'idempotent' => true,
        ];
        return $data;
    }

    /** 是否唯一键冲突（1062 / Duplicate entry） */
    private function isDuplicate(\Throwable $e): bool
    {
        $msg = (string)$e->getMessage();
        if (strpos($msg, 'Duplicate entry') !== false || strpos($msg, '1062') !== false) return true;
        $code = (int)$e->getCode();
        return $code === 23000 || $code === 1062;
    }
}
