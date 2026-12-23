<?php
// +----------------------------------------------------------------------
// | 每食达 B3：履约轨迹/订单快照仓库（B6）
// | OWNER: b3-be-flow-b
// | 说明：
// |   - 聚合 6 前进节点 + 异常行 + 售后窗口 + 批次/标签/商户/收件人；
// |   - 旧订单（logistics_status=''）回退旧轨迹（legacy=true + legacyTrack 旧 delivery_track）；
// |   - 数据权限在仓库内二次校验（buyer 本人 / merchant 本商户 / 仓·网点本站 / platform 全量）；
// |   - 手机号：平台不脱敏，其余脱敏；回单照片仅 warehouse/platform；成本/缺口仅 platform。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use app\common\services\meishida\logistics\LogisticsConfigService;
use app\common\services\meishida\logistics\LogisticsErrorCode;
use app\common\services\meishida\logistics\LogisticsException;
use app\common\services\meishida\logistics\LogisticsSupport;
use think\facade\Db;

class LogisticsTraceRepository
{
    /** @var LogisticsConfigService */
    protected $config;

    public function __construct(?LogisticsConfigService $config = null)
    {
        $this->config = $config ?: app()->make(LogisticsConfigService::class);
    }

    /**
     * 聚合轨迹：tags/timeline/exceptions/batch/afterSale/settle；旧订单（logistics_status=''）回退旧轨迹
     * @param string $orderSn
     * @param array $viewer ['uid'=>int,'role'=>'buyer|merchant|warehouse|courier|platform','mer_id'=>int,'station_code'=>string,
     *                       'mask_phone'=>bool,'can_see_receipt'=>bool,'can_see_settle'=>bool,'can_see_full_phone'=>bool]
     * @return array
     */
    public function trace(string $orderSn, array $viewer = []): array
    {
        $orderSn = trim($orderSn);
        if ($orderSn === '') {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '缺少 orderSn', ['field' => 'orderSn']);
        }
        $order = Db::name('store_order')->where('order_sn', $orderSn)->find();
        if (!$order) {
            throw new LogisticsException(LogisticsErrorCode::ORDER_NOT_FOUND, '订单不存在：' . $orderSn, ['orderSn' => $orderSn]);
        }

        $role = (string)($viewer['role'] ?? 'buyer');
        $uid = (int)($viewer['uid'] ?? 0);
        $viewerMerId = (int)($viewer['mer_id'] ?? 0);
        $station = trim((string)($viewer['station_code'] ?? ''));
        $canSeeReceipt = array_key_exists('can_see_receipt', $viewer) ? (bool)$viewer['can_see_receipt'] : in_array($role, ['warehouse', 'platform'], true);
        $canSeeSettle = array_key_exists('can_see_settle', $viewer) ? (bool)$viewer['can_see_settle'] : $role === 'platform';
        $canSeeFullPhone = array_key_exists('can_see_full_phone', $viewer) ? (bool)$viewer['can_see_full_phone'] : $role === 'platform';

        // ---- 数据权限校验 ----
        $merId = (int)($order['mer_id'] ?? 0);
        if ($role === 'buyer') {
            if ($uid <= 0 || (int)$order['uid'] !== $uid) {
                throw new LogisticsException(LogisticsErrorCode::SIGN_NOT_OWNER, '只能查看本人订单', ['orderSn' => $orderSn]);
            }
        } elseif ($role === 'merchant') {
            if ($viewerMerId <= 0 || $merId !== $viewerMerId) {
                throw new LogisticsException(LogisticsErrorCode::ROLE_DENIED, '只能查看本品牌订单', ['orderSn' => $orderSn]);
            }
        } elseif (in_array($role, ['warehouse', 'courier'], true)) {
            $batchNo = (string)($order['logistics_batch_no'] ?? '');
            $batch = $batchNo !== '' ? Db::name('msd_logistics_batch')->where('batch_no', $batchNo)->find() : null;
            $bStation = trim((string)($batch['station_code'] ?? ''));
            if ($station !== '' && $bStation !== '' && $station !== $bStation) {
                throw new LogisticsException(LogisticsErrorCode::ROLE_DENIED, '无权查看其他站区订单', ['orderSn' => $orderSn]);
            }
        } elseif ($role !== 'platform') {
            throw new LogisticsException(LogisticsErrorCode::ROLE_DENIED, '无权限查看该订单轨迹');
        }

        // ---- 公共字段 ----
        $batchNo = (string)($order['logistics_batch_no'] ?? '');
        $batch = $batchNo !== '' ? Db::name('msd_logistics_batch')->where('batch_no', $batchNo)->find() : null;
        $merchantName = LogisticsSupport::merchantName($merId);
        $receiver = [
            'name' => (string)($order['real_name'] ?? ''),
            'phoneMasked' => LogisticsSupport::maskPhone((string)($order['user_phone'] ?? '')),
            'address' => (string)($order['user_address'] ?? ''),
        ];
        if ($canSeeFullPhone) $receiver['phone'] = (string)($order['user_phone'] ?? '');

        $windowHours = $this->config->afterSaleWindowHours();
        $verifyTime = (string)($order['verify_time'] ?? '');
        $afterSaleDeadline = $verifyTime !== '' ? date('Y-m-d H:i:s', strtotime($verifyTime) + $windowHours * 3600) : null;
        $canApply = $afterSaleDeadline !== null && time() < strtotime($afterSaleDeadline) && in_array((int)$order['status'], [2, 3], true);
        $afterSale = [
            'windowHours' => $windowHours,
            'deadline' => $afterSaleDeadline,
            'canApply' => $canApply,
            'note' => $verifyTime !== '' ? '签收后 ' . $windowHours . ' 小时内可申请售后' : '签收后 ' . $windowHours . ' 小时内可申请售后',
        ];
        $legacy = (string)($order['logistics_status'] ?? '') === '';

        // 异常（订单级 + 批次级）
        $excRows = Db::name('msd_logistics_exception')->where(function ($q) use ($orderSn, $batchNo) {
            $q->where('order_sn', $orderSn);
            if ($batchNo !== '') $q->whereOr(function ($qq) use ($batchNo) {
                $qq->where('order_sn', '')->where('batch_no', $batchNo);
            });
        })->order('exception_id', 'asc')->select()->toArray();
        $exceptions = app()->make(LogisticsExceptionRepository::class)->enrich($excRows);

        // 标签
        $tagRows = Db::name('msd_logistics_tag')->where('order_sn', $orderSn)->order('tag_seq', 'asc')->select()->toArray();
        $tags = [];
        foreach ($tagRows as $t) {
            $tag = [
                'tagNo' => (string)$t['tag_no'],
                'tagSeq' => (int)$t['tag_seq'],
                'kind' => (string)$t['code_kind'],
                'qty' => (int)$t['qty'],
                'weightPerUnit' => (float)$t['weight_per_unit'],
                'tempZone' => (string)$t['temp_zone'],
                'waybillNo' => (string)$t['waybill_no'],
                'receiptUploadedAt' => $t['receipt_uploaded_at'] ?? null,
                'receiptVerifyStatus' => (int)$t['receipt_verify_status'],
            ];
            if ($canSeeReceipt) {
                $imgs = json_decode((string)($t['receipt_images'] ?? ''), true);
                $tag['receiptImages'] = is_array($imgs) ? array_values($imgs) : [];
                $tag['receiptVerifyRemark'] = (string)($t['receipt_verify_remark'] ?? '');
            }
            $tags[] = $tag;
        }

        $settle = null;
        if ($canSeeSettle) {
            $postalCost = (float)($order['delivery_settlement_fee'] ?? 0);
            if ($postalCost <= 0) {
                $pieces = 0;
                foreach ($tagRows as $t) {
                    if ((int)$t['tag_seq'] === 0) $pieces = max(0, (int)$t['qty']);
                }
                if ($pieces <= 0) $pieces = max(1, (int)($order['total_num'] ?? 1));
                $baseCost = 7.0;
                $baseCount = 3;
                $stepCost = 1.0;
                try {
                    $rule = app()->make(CityDeliveryRuleRepository::class)->get();
                    $baseCost = (float)($rule['postal_base_cost'] ?? 7);
                    $baseCount = max(1, (int)($rule['postal_base_count'] ?? 3));
                    $stepCost = (float)($rule['postal_step_cost'] ?? 1);
                } catch (\Throwable $e) {
                }
                $postalCost = $baseCost + max(0, $pieces - $baseCount) * $stepCost;
            }
            $userPaid = (float)($order['pay_postage'] ?? 0);
            $settle = [
                'postalCost' => round($postalCost, 2),
                'userPaid' => round($userPaid, 2),
                'gapAmount' => round(max(0.0, $postalCost - $userPaid), 2),
                'deducted' => false,
                'gapBearer' => $this->config->gapBearer(),
                'gapDeductEnabled' => $this->config->gapDeductEnabled(),
            ];
        }

        $batchOut = null;
        if ($batch) {
            $batchOut = [
                'batchNo' => (string)$batch['batch_no'],
                'status' => (string)$batch['status'],
                'courier' => (string)$batch['courier'],
                'vehicle' => (string)$batch['vehicle'],
                'departAt' => $batch['depart_at'] ?? null,
                'arriveAt' => $batch['arrive_at'] ?? null,
                'handoverAt' => $batch['handover_at'] ?? null,
                'handoverTempC' => $batch['handover_temp_c'] !== null ? (float)$batch['handover_temp_c'] : null,
                'handoverTempOk' => $batch['handover_temp_ok'] !== null ? (int)$batch['handover_temp_ok'] : null,
                'deliveryDate' => $batch['delivery_date'] ?? null,
                'session' => (string)($batch['session'] ?? ''),
                'stationCode' => (string)($batch['station_code'] ?? ''),
                'stationName' => (string)($batch['station_name'] ?? ''),
                'routeLine' => (string)($batch['route_line'] ?? ''),
                'tempZone' => (string)($batch['temp_zone'] ?? 'frozen'),
                'deadline' => LogisticsSupport::deadlineForBatch($batch),
            ];
        }

        $tempZone = (string)($batch['temp_zone'] ?? '');
        if ($tempZone === '') {
            foreach ($tagRows as $t) {
                if ((string)$t['temp_zone'] !== '') {
                    $tempZone = (string)$t['temp_zone'];
                    break;
                }
            }
        }

        // ---- 旧订单回退旧轨迹 ----
        if ($legacy) {
            $legacyTrack = null;
            try {
                $legacyTrack = app()->make(MeishidaDeliveryTrackRepository::class)->detail((int)$order['order_id']);
                if ($legacyTrack && isset($legacyTrack['order']) && !$canSeeFullPhone) {
                    $legacyTrack['order']['receiver_phone'] = LogisticsSupport::maskPhone((string)($legacyTrack['order']['receiver_phone'] ?? ''));
                }
            } catch (\Throwable $e) {
                $legacyTrack = null;
            }
            return [
                'orderSn' => $orderSn,
                'logisticsNo' => (string)($order['logistics_no'] ?? ''),
                'logisticsStatus' => '',
                'logisticsStatusText' => '旧订单（未进入 B3 履约）',
                'logisticsNode' => '',
                'orderStatus' => (int)$order['status'],
                'tempZone' => $tempZone !== '' ? $tempZone : null,
                'legacy' => true,
                'legacySigned' => $verifyTime !== '' && in_array((int)$order['status'], [2, 3], true),
                'merchant' => ['merId' => $merId, 'merName' => $merchantName],
                'receiver' => $receiver,
                'batch' => null,
                'tags' => [],
                'timeline' => [],
                'exceptions' => $exceptions,
                'afterSale' => $afterSale,
                'settle' => $settle,
                'legacyTrack' => $legacyTrack,
            ];
        }

        // ---- 新链路 6 节点 + 异常/处置行 ----
        // 顺序：按业务节点序号（node_seq）为主、扫描时间为辅；避免端上回填时间（deliveredAt/signedAt）偏差打乱时间轴
        $nodeRows = Db::name('msd_logistics_node')->where('order_sn', $orderSn)
            ->order('node_seq asc, scanned_at asc, node_id asc')->select()->toArray();
        $timeline = [];
        foreach ($nodeRows as $n) {
            $payload = json_decode((string)($n['payload_json'] ?? ''), true);
            if (!is_array($payload)) $payload = [];
            $photos = LogisticsSupport::photos($payload['photos'] ?? []);
            $node = (string)$n['node'];
            $op = (string)$n['op'];
            $timeline[] = [
                'node' => $node,
                'nodeText' => LogisticsSupport::nodeText($node, $op),
                'op' => $op,
                'scannedAt' => (string)$n['scanned_at'],
                'reportedAt' => $n['reported_at'] ?? null,
                'operatorRole' => (string)$n['operator_role'],
                'operatorName' => (string)$n['operator_name'],
                'operatorNo' => (string)$n['operator_no'],
                'tempC' => $n['temp_c'] !== null ? (float)$n['temp_c'] : null,
                'tempOk' => $n['temp_ok'] !== null ? (int)$n['temp_ok'] : null,
                'qtyExpected' => (int)$n['qty_expected'],
                'qtyActual' => (int)$n['qty_actual'],
                'photosCount' => count($photos),
                'photos' => $photos,
                'remark' => (string)($payload['remark'] ?? ''),
            ];
        }

        $signedNode = null;
        foreach ($nodeRows as $n) {
            if ((string)$n['node'] === 'signed' && (string)$n['op'] === 'advance') {
                $signedNode = $n;
                break;
            }
        }

        return [
            'orderSn' => $orderSn,
            'logisticsNo' => (string)($order['logistics_no'] ?? ''),
            'logisticsStatus' => (string)($order['logistics_status'] ?? ''),
            'logisticsStatusText' => LogisticsSupport::logisticsStatusText((string)($order['logistics_status'] ?? '')),
            'logisticsNode' => (string)($order['logistics_node'] ?? ''),
            'orderStatus' => (int)$order['status'],
            'tempZone' => $tempZone !== '' ? $tempZone : null,
            'legacy' => false,
            'legacySigned' => $verifyTime !== '' && $signedNode === null && in_array((int)$order['status'], [2, 3], true),
            'merchant' => ['merId' => $merId, 'merName' => $merchantName],
            'receiver' => $receiver,
            'batch' => $batchOut,
            'tags' => $tags,
            'timeline' => $timeline,
            'exceptions' => $exceptions,
            'afterSale' => $afterSale,
            'settle' => $settle,
            'legacyTrack' => null,
        ];
    }

    /** 订单物流快照 @return array|null */
    public function orderSnapshot(string $orderSn): ?array
    {
        $orderSn = trim($orderSn);
        if ($orderSn === '') return null;
        $row = Db::name('store_order')->where('order_sn', $orderSn)->find();
        return $row ?: null;
    }
}
