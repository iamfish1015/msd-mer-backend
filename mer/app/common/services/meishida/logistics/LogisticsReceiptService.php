<?php
// +----------------------------------------------------------------------
// | 每食达 B3：回单/运单服务（B5；P0 人工回填 + 照片；P1 OCR 仅建议）
// | OWNER: b3-be-flow-b
// | 口径：
// |   - 仅单据码行 tag_seq=0；运单号 1 单 1 个；waybill_source=manual；
// |   - receipt_required=1 时回单照片必填（≥1 张）；缺运单/缺照片均 422 RECEIPT_REQUIRED；
// |   - 允许 handover 后 24h 内补传（P0 不设硬拦截，缺回单由批次详情/看板标红提醒）；
// |   - 重复提交（同运单+同照片+同核对状态）幂等 alreadyDone；允许更正重填覆盖。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\logistics;

use app\common\repositories\meishida\LogisticsTagRepository;
use think\facade\Db;

class LogisticsReceiptService
{
    /**
     * 人工回填运单号 + 回单照片（仅单据码行 tag_seq=0；运单号 1 单 1 个；照片必填 receipt_required=1）
     * @param array $params ['orderSn','batchNo?','waybillNo','receiptImages'=>[],'verifyStatus?'=>0|1|2,'remark?']
     * @param array $operator ['operator_uid'=>int,'operator_role'=>'warehouse|platform','operator_no'=>'','operator_name'=>'','admin_id'=>0,'account'=>'','station_code'=>'']
     * @return array{orderSn:string,waybillNo:string,waybillSource:string,receiptUploadedAt:string,receiptVerifyStatus:int}
     */
    public function saveManual(array $params, array $operator = []): array
    {
        $config = app()->make(LogisticsConfigService::class);
        $orderSn = trim((string)($params['orderSn'] ?? ($params['order_sn'] ?? '')));
        if ($orderSn === '') {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '缺少 orderSn', ['field' => 'orderSn']);
        }
        $order = Db::name('store_order')->where('order_sn', $orderSn)->find();
        if (!$order) {
            throw new LogisticsException(LogisticsErrorCode::ORDER_NOT_FOUND, '订单不存在：' . $orderSn, ['orderSn' => $orderSn]);
        }
        $role = (string)($operator['operator_role'] ?? ($operator['role'] ?? 'platform'));
        $batchNo = trim((string)($order['logistics_batch_no'] ?? ''));

        // 仓操作员数据范围：本仓批次
        if ($role === 'warehouse') {
            $opStation = trim((string)($operator['station_code'] ?? ''));
            if ($batchNo !== '' && $opStation !== '') {
                $b = Db::name('msd_logistics_batch')->where('batch_no', $batchNo)->find();
                $bStation = trim((string)($b['station_code'] ?? ''));
                if ($bStation !== '' && $bStation !== $opStation) {
                    throw new LogisticsException(LogisticsErrorCode::ROLE_DENIED, '无权回填其他站区批次回单', ['orderSn' => $orderSn]);
                }
            }
        }

        // 仅交邮政后允许回填
        $ls = (string)($order['logistics_status'] ?? '');
        if (!in_array($ls, ['handed', 'delivering', 'delivered', 'signed', 'completed'], true)) {
            throw new LogisticsException(
                LogisticsErrorCode::NODE_OUT_OF_ORDER,
                '订单尚未交邮政，暂不能回填回单（当前：' . ($ls !== '' ? $ls : '未进入履约') . '）',
                ['orderSn' => $orderSn, 'currentStatus' => $ls, 'requiredStatus' => ['handed', 'delivering', 'delivered', 'signed', 'completed']]
            );
        }
        $paramBatchNo = trim((string)($params['batchNo'] ?? ($params['batch_no'] ?? '')));
        if ($paramBatchNo !== '' && $paramBatchNo !== $batchNo) {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, 'batchNo 与订单所属批次不一致', ['orderSn' => $orderSn, 'batchNo' => $paramBatchNo]);
        }

        // 运单号 / 回单照片（均 422 RECEIPT_REQUIRED）
        $waybillNo = trim((string)($params['waybillNo'] ?? ($params['waybill_no'] ?? '')));
        $images = LogisticsSupport::photos($params['receiptImages'] ?? ($params['receipt_images'] ?? []), 9);
        if ($waybillNo === '') {
            throw new LogisticsException(LogisticsErrorCode::RECEIPT_REQUIRED, '运单号必填（waybillNo）', ['field' => 'waybillNo']);
        }
        if (!preg_match('/^[A-Za-z0-9_\-]{4,50}$/', $waybillNo)) {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '运单号格式不合法（4-50 位字母/数字/-/_）', ['field' => 'waybillNo']);
        }
        if ($config->receiptRequired() && !$images) {
            throw new LogisticsException(LogisticsErrorCode::RECEIPT_REQUIRED, '回单照片必填（receiptImages 至少 1 张）', ['field' => 'receiptImages']);
        }
        $verifyRaw = $params['verifyStatus'] ?? ($params['verify_status'] ?? 0);
        $verifyStatus = ($verifyRaw === '' || $verifyRaw === null) ? 0 : (int)$verifyRaw;
        if (!in_array($verifyStatus, [0, 1, 2], true)) $verifyStatus = 0;
        $remark = trim((string)($params['remark'] ?? ''));

        $tag = Db::name('msd_logistics_tag')->where('order_sn', $orderSn)->where('tag_seq', 0)->find();
        if (!$tag) {
            throw new LogisticsException(LogisticsErrorCode::TAG_NOT_FOUND, '单据码未登记（订单尚未打单）：' . $orderSn, ['orderSn' => $orderSn]);
        }
        $oldImages = json_decode((string)($tag['receipt_images'] ?? ''), true);
        if (!is_array($oldImages)) $oldImages = [];
        $oldWaybill = trim((string)($tag['waybill_no'] ?? ''));
        $oldUploaded = (string)($tag['receipt_uploaded_at'] ?? '');
        $oldVerify = (int)($tag['receipt_verify_status'] ?? 0);

        // 幂等：同运单 + 同照片 + 同核对状态 + 已上传过
        if ($oldWaybill === $waybillNo && $oldImages === $images && $oldUploaded !== '' && $oldVerify === $verifyStatus) {
            return [
                'orderSn' => $orderSn,
                'waybillNo' => $waybillNo,
                'waybillSource' => (string)($tag['waybill_source'] !== '' ? $tag['waybill_source'] : 'manual'),
                'receiptUploadedAt' => $oldUploaded,
                'receiptVerifyStatus' => $oldVerify,
                'receiptImages' => $oldImages,
                'verifyRemark' => (string)($tag['receipt_verify_remark'] ?? ''),
                'batchNo' => $batchNo,
                'alreadyDone' => true,
            ];
        }

        /** @var LogisticsTagRepository $tags */
        $tags = app()->make(LogisticsTagRepository::class);
        $wb = $tags->waybill($orderSn, $waybillNo, 'manual');
        $rc = $tags->receipt($orderSn, $images, $verifyStatus, $remark);

        return [
            'orderSn' => $orderSn,
            'waybillNo' => (string)$wb['waybillNo'],
            'waybillSource' => (string)$wb['waybillSource'],
            'waybillFilledAt' => (string)$wb['waybillFilledAt'],
            'receiptUploadedAt' => (string)$rc['receiptUploadedAt'],
            'receiptVerifyStatus' => (int)$rc['receiptVerifyStatus'],
            'receiptImages' => $rc['receiptImages'],
            'verifyRemark' => (string)$rc['receiptVerifyRemark'],
            'batchNo' => $batchNo,
            'alreadyDone' => false,
        ];
    }

    /**
     * OCR 建议（P1；只返回建议不落库；receipt_ocr_enabled=0 时 SERVICE_UNAVAILABLE）
     * @param array $params ['imageUrl','orderSn?']
     * @return array{suggestedWaybillNo:string,confidence:float,suggestions:array}
     */
    public function ocrSuggest(array $params): array
    {
        $config = app()->make(LogisticsConfigService::class);
        if (!$config->receiptOcrEnabled()) {
            throw new LogisticsException(LogisticsErrorCode::SERVICE_UNAVAILABLE, 'OCR 回单识别属 P1 能力，当前未启用（P0 请人工回填运单号 + 回单照片）');
        }
        throw new LogisticsException(LogisticsErrorCode::SERVICE_UNAVAILABLE, 'OCR 回单识别属 P1 能力，当前未接入');
    }
}
