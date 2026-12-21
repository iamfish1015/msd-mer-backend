<?php
// +----------------------------------------------------------------------
// | 每食达 B3：标签码仓库（单据码 tag_seq=0 + 件码 tag_seq=1..n）
// | OWNER: b3-be-flow-a（create/createBatch/findByNo/findByOrderSn/markPrinted/firstScan/void）
// |        / b3-be-flow-b（waybill/receipt 回单字段）
// | 表：eb_msd_logistics_tag
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use app\common\services\meishida\logistics\LogisticsErrorCode;
use app\common\services\meishida\logistics\LogisticsException;
use think\facade\Db;

class LogisticsTagRepository
{
    const TABLE = 'msd_logistics_tag';

    /** 新建单据码/件码行 @return int tag_id */
    public function create(array $data): int
    {
        $now = date('Y-m-d H:i:s');
        $tagNo = trim((string)($data['tag_no'] ?? ''));
        if ($tagNo === '') {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '标签缺少 tag_no');
        }
        $row = [
            'tag_no' => mb_substr($tagNo, 0, 40),
            'tag_seq' => max(0, (int)($data['tag_seq'] ?? 0)),
            'code_kind' => mb_substr((string)($data['code_kind'] ?? 'order'), 0, 8),
            'order_id' => (int)($data['order_id'] ?? 0),
            'order_sn' => mb_substr((string)($data['order_sn'] ?? ''), 0, 32),
            'logistics_no' => mb_substr((string)($data['logistics_no'] ?? ''), 0, 32),
            'mer_id' => (int)($data['mer_id'] ?? 0),
            'batch_no' => mb_substr((string)($data['batch_no'] ?? ''), 0, 32),
            'product_name' => mb_substr((string)($data['product_name'] ?? ''), 0, 100),
            'spec' => mb_substr((string)($data['spec'] ?? ''), 0, 64),
            'qty' => max(1, (int)($data['qty'] ?? 1)),
            'weight_per_unit' => round((float)($data['weight_per_unit'] ?? 0), 2),
            'temp_zone' => mb_substr((string)($data['temp_zone'] ?? 'frozen'), 0, 8),
            'qr_payload' => (string)($data['qr_payload'] ?? ''),
            'qr_version' => in_array((int)($data['qr_version'] ?? 2), [1, 2], true) ? (int)($data['qr_version'] ?? 2) : 2,
            'qr_ts' => (int)($data['qr_ts'] ?? time()),
            'sig' => mb_substr((string)($data['sig'] ?? ''), 0, 16),
            'chk6' => mb_substr((string)($data['chk6'] ?? ''), 0, 6),
            'printed_at' => $data['printed_at'] ?? $now,
            'print_task_id' => (int)($data['print_task_id'] ?? 0),
            'print_count' => max(0, (int)($data['print_count'] ?? 0)),
            'status' => mb_substr((string)($data['status'] ?? 'printed'), 0, 12),
            'create_time' => $now,
            'update_time' => $now,
        ];
        return (int)Db::name(self::TABLE)->insertGetId($row);
    }

    /** 批量新建 @return array tag_id 列表 */
    public function createBatch(array $rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            if (!is_array($row) || empty($row)) continue;
            $ids[] = $this->create($row);
        }
        return $ids;
    }

    /** 按 tag_no 查（QrService 之外供流程复用）@return array|null */
    public function findByNo(string $tagNo): ?array
    {
        $tagNo = trim($tagNo);
        if ($tagNo === '') return null;
        $row = Db::name(self::TABLE)->where('tag_no', $tagNo)->find();
        return $row ?: null;
    }

    /** 按订单查标签（$tagSeq=null 取全部；0=单据码）@return array */
    public function findByOrderSn(string $orderSn, ?int $tagSeq = null): array
    {
        $q = Db::name(self::TABLE)->where('order_sn', $orderSn);
        if ($tagSeq !== null) $q->where('tag_seq', $tagSeq);
        return $q->order('tag_seq asc, tag_id asc')->select()->toArray();
    }

    /** 打单落 printed + 回写 qr_payload/print_task_id/printed_at @return void */
    public function markPrinted(string $tagNo, int $printTaskId, string $qrPayload = ''): void
    {
        $now = date('Y-m-d H:i:s');
        $data = [
            'status' => 'printed',
            'printed_at' => $now,
            'print_task_id' => $printTaskId,
            'update_time' => $now,
        ];
        if ($qrPayload !== '') $data['qr_payload'] = $qrPayload;
        Db::name(self::TABLE)->where('tag_no', $tagNo)->update($data);
    }

    /** 首次扫码回填 @return void */
    public function firstScan(string $tagNo, string $node, int $operatorUid, string $batchNo = ''): void
    {
        $now = date('Y-m-d H:i:s');
        $data = ['status' => 'scanned', 'update_time' => $now];
        if ($batchNo !== '') $data['batch_no'] = mb_substr($batchNo, 0, 32);
        $tag = $this->findByNo($tagNo);
        if (!$tag) return;
        if (empty($tag['first_scan_at'])) {
            $data['first_scan_at'] = $now;
            $data['first_scan_node'] = mb_substr($node, 0, 24);
            $data['first_scan_operator'] = $operatorUid;
        }
        Db::name(self::TABLE)->where('tag_no', $tagNo)->inc('scan_count')->update($data);
    }

    /** 作废（补打旧码失效/拒收）@return void */
    public function void(string $tagNo, string $reason, string $replacedByTagNo = ''): void
    {
        $now = date('Y-m-d H:i:s');
        Db::name(self::TABLE)->where('tag_no', $tagNo)->update([
            'status' => 'void',
            'void_at' => $now,
            'void_reason' => mb_substr($reason, 0, 128),
            'replaced_by_tag_no' => mb_substr($replacedByTagNo, 0, 40),
            'update_time' => $now,
        ]);
    }

    /**
     * 补打：同一 tag 行更新新码/时间戳/签名/补打次数（不新增行、不改 tag_no）
     * @param array $qr QrService::make() 返回数组（含 qrContent/version/ts/sig/chk6）
     * @return int 更新后的 print_count
     */
    public function markReprinted(string $tagNo, array $qr, int $printTaskId): int
    {
        $now = date('Y-m-d H:i:s');
        // print_count 用 SQL 自增（并发下不丢计数），更新后回读实际值
        Db::name(self::TABLE)->where('tag_no', $tagNo)->inc('print_count')->update([
            'qr_payload' => (string)($qr['qrContent'] ?? ''),
            'qr_version' => (int)($qr['version'] ?? 2),
            'qr_ts' => (int)($qr['ts'] ?? time()),
            'sig' => mb_substr((string)($qr['sig'] ?? ''), 0, 16),
            'chk6' => mb_substr((string)($qr['chk6'] ?? ''), 0, 6),
            'printed_at' => $now,
            'print_task_id' => $printTaskId,
            'status' => 'printed',
            'update_time' => $now,
        ]);
        $row = Db::name(self::TABLE)->where('tag_no', $tagNo)->field('print_count')->find();
        return $row ? (int)$row['print_count'] : 1;
    }

    /** 分拣扫码：回填批次号 + 累计扫码次数（不覆盖首次扫码信息）@return void */
    public function markSorted(string $tagNo, string $batchNo): void
    {
        $now = date('Y-m-d H:i:s');
        Db::name(self::TABLE)->where('tag_no', $tagNo)->inc('scan_count')->update([
            'batch_no' => mb_substr($batchNo, 0, 32),
            'status' => 'scanned',
            'update_time' => $now,
        ]);
    }

    /**
     * 回填运单号（仅单据码行 tag_seq=0；waybill_source=manual）OWNER: b3-be-flow-b
     * @return array{orderSn:string,tagNo:string,waybillNo:string,waybillFilledAt:string,waybillSource:string,row:array}
     */
    public function waybill(string $orderSn, string $waybillNo, string $source = 'manual'): array
    {
        $orderSn = trim($orderSn);
        $waybillNo = trim($waybillNo);
        $tag = Db::name(self::TABLE)->where('order_sn', $orderSn)->where('tag_seq', 0)->find();
        if (!$tag) {
            throw new \app\common\services\meishida\logistics\LogisticsException(
                \app\common\services\meishida\logistics\LogisticsErrorCode::TAG_NOT_FOUND,
                '单据码未登记（订单尚未打单）：' . $orderSn
            );
        }
        $now = date('Y-m-d H:i:s');
        $source = in_array($source, ['manual', 'ocr'], true) ? $source : 'manual';
        Db::name(self::TABLE)->where('tag_id', (int)$tag['tag_id'])->update([
            'waybill_no' => mb_substr($waybillNo, 0, 50),
            'waybill_filled_at' => $now,
            'waybill_source' => $source,
            'update_time' => $now,
        ]);
        $fresh = Db::name(self::TABLE)->where('tag_id', (int)$tag['tag_id'])->find() ?: [];
        return [
            'orderSn' => $orderSn,
            'tagNo' => (string)$tag['tag_no'],
            'waybillNo' => mb_substr($waybillNo, 0, 50),
            'waybillFilledAt' => $now,
            'waybillSource' => $source,
            'row' => $fresh,
        ];
    }

    /**
     * 回填回单照片/核对结果（仅单据码行 tag_seq=0）OWNER: b3-be-flow-b
     * @param array $images 回单照片 URL 数组（调用方已校验非空）
     * @return array{orderSn:string,tagNo:string,receiptImages:array,receiptUploadedAt:string,receiptVerifyStatus:int,receiptVerifyRemark:string,row:array}
     */
    public function receipt(string $orderSn, array $images, int $verifyStatus = 0, string $remark = ''): array
    {
        $orderSn = trim($orderSn);
        $tag = Db::name(self::TABLE)->where('order_sn', $orderSn)->where('tag_seq', 0)->find();
        if (!$tag) {
            throw new \app\common\services\meishida\logistics\LogisticsException(
                \app\common\services\meishida\logistics\LogisticsErrorCode::TAG_NOT_FOUND,
                '单据码未登记（订单尚未打单）：' . $orderSn
            );
        }
        $images = array_values(array_filter(array_map('strval', $images), function ($v) {
            return trim($v) !== '';
        }));
        if ($verifyStatus < 0 || $verifyStatus > 2) $verifyStatus = 0;
        $now = date('Y-m-d H:i:s');
        Db::name(self::TABLE)->where('tag_id', (int)$tag['tag_id'])->update([
            'receipt_images' => json_encode($images, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'receipt_uploaded_at' => $now,
            'receipt_verify_status' => $verifyStatus,
            'receipt_verify_remark' => mb_substr(trim($remark), 0, 255),
            'update_time' => $now,
        ]);
        $fresh = Db::name(self::TABLE)->where('tag_id', (int)$tag['tag_id'])->find() ?: [];
        return [
            'orderSn' => $orderSn,
            'tagNo' => (string)$tag['tag_no'],
            'receiptImages' => $images,
            'receiptUploadedAt' => $now,
            'receiptVerifyStatus' => $verifyStatus,
            'receiptVerifyRemark' => mb_substr(trim($remark), 0, 255),
            'row' => $fresh,
        ];
    }
}
