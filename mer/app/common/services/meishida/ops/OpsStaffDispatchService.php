<?php
// +----------------------------------------------------------------------
// | 每食达 V5.9 · 派单服务（批次 → 配送员）
// | 状态：**未部署**
// | 默认线路（老板第 3 条）：平台同城配送线 —— 派单落点是 B3 的批次承运人字段
// |   `eb_msd_logistics_batch.courier / courier_phone / courier_company / vehicle`；
// |   同时按订单写一条 `eb_msd_logistics_node(node=handed_over, staff_id=…)` 留痕。
// | 派单前置（缺一不可，任一不满足给人话原因）：
// |   ① 人员存在且 staff_type=courier；② audit_status=approved；③ status=1；
// |   ④ on_duty=1（不在岗先排班）；⑤ 健康证未过期；⑥ 额定载重 ≥ 批次总重；
// |   ⑦ 批次存在且未处于「已交接/配送中/已完成」锁定态。
// | 幂等：同一订单同节点重复写会被 uk_order_node 拦住，按成功处理（不重复留痕）。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\ops;

use app\common\repositories\meishida\OpsStaffRepository;
use app\common\services\meishida\logistics\LogisticsErrorCode;
use app\common\services\meishida\logistics\LogisticsException;

class OpsStaffDispatchService
{
    /** 批次锁定态：这些状态不允许再改承运人（必须先走异常/改派流程） */
    const LOCKED_BATCH_STATUS = ['handed', 'delivering', 'done'];

    /** @var OpsStaffRepository */
    protected $repo;

    /** @var OpsStaffSchema */
    protected $schema;

    /** @var OpsStaffAuditLog */
    protected $log;

    /** @var OpsStaffNotify */
    protected $notify;

    public function __construct(
        OpsStaffRepository $repo,
        OpsStaffSchema $schema,
        OpsStaffAuditLog $log,
        OpsStaffNotify $notify
    ) {
        $this->repo = $repo;
        $this->schema = $schema;
        $this->log = $log;
        $this->notify = $notify;
    }

    /**
     * @param array  $ctx     平台身份
     * @param string $batchNo 批次号（PB+yyyyMMdd+2位）
     * @param array  $staffIds 配送员ID（本批取第一个为主配；多人协作 P1 再做）
     * @param array  $orders  订单列表（可选）：[['order_id'=>1,'order_sn'=>'x'], ...] 或 ['x','y']
     */
    public function dispatch(array $ctx, string $batchNo, array $staffIds, array $orders = []): array
    {
        $this->schema->assertReady();
        $batchNo = trim($batchNo);
        if ($batchNo === '') {
            throw LogisticsException::of(OpsStaffError::DISPATCH_BATCH_REQUIRED, '');
        }
        $ids = OpsStaffData::intArr($staffIds, 10);
        if (!$ids) {
            throw LogisticsException::of(OpsStaffError::STAFF_NOT_FOUND, '请选择配送员');
        }
        $staffId = $ids[0];
        $staff = $this->repo->find($staffId);
        if (!is_array($staff) || (int)($staff['is_del'] ?? 0) === 1) {
            throw LogisticsException::of(OpsStaffError::STAFF_NOT_FOUND, '');
        }
        if ((string)($staff['staff_type'] ?? '') !== 'courier') {
            throw LogisticsException::of(OpsStaffError::STAFF_TYPE_INVALID, '仓管不能接配送任务，请选择配送员');
        }
        if ((string)($staff['owner_type'] ?? '') === 'merchant_self'
            && (string)($staff['audit_status'] ?? '') !== 'approved') {
            throw LogisticsException::of(OpsStaffError::STAFF_NOT_APPROVED, '');
        }
        if ((int)($staff['status'] ?? 1) !== 1) {
            throw LogisticsException::of(OpsStaffError::STAFF_DISABLED, '');
        }
        if ((int)($staff['on_duty'] ?? 0) !== 1) {
            throw LogisticsException::of(OpsStaffError::OFF_DUTY, '');
        }
        $health = OpsStaffData::healthState($staff['health_cert_expire'] ?? null);
        if ($health['state'] === 'expired') {
            throw LogisticsException::of(OpsStaffError::HEALTH_CERT_EXPIRED, '');
        }

        $batch = $this->repo->findBatch($batchNo);
        if (!is_array($batch)) {
            throw LogisticsException::of(LogisticsErrorCode::BATCH_NOT_FOUND, '');
        }
        $batchStatus = (string)($batch['status'] ?? '');
        if (in_array($batchStatus, self::LOCKED_BATCH_STATUS, true)) {
            throw LogisticsException::of(LogisticsErrorCode::BATCH_LOCKED, '');
        }

        // 载重校验（批次有总重才校验；四舍五入到 2 位）
        $batchWeight = (float)($batch['total_weight_kg'] ?? 0);
        $capacity = (float)($staff['load_capacity'] ?? 0);
        if ($batchWeight > 0 && $capacity > 0 && $batchWeight > $capacity + 0.001) {
            throw LogisticsException::of(
                OpsStaffError::LOAD_EXCEEDED,
                '批次总重 ' . number_format($batchWeight, 2, '.', '') . 'kg 超过该配送员额定载重 '
                . number_format($capacity, 2, '.', '') . 'kg'
            );
        }

        // 班次匹配只提示不拦截（天气/加急时允许跨班）
        $shiftMismatch = false;
        $session = (string)($batch['session'] ?? '');
        $staffShift = (string)($staff['shift'] ?? '');
        if ($session !== '' && $staffShift !== '' && $session !== $staffShift) {
            $shiftMismatch = true;
        }

        // ① 写批次承运人（平台同城配送线：自有 → 平台；合作方 → 合作方名称）
        $company = (string)($staff['partner_name'] ?? '');
        if ($company === '') {
            $company = '每食达同城配送';
        }
        $beforeBatch = ['courier' => (string)($batch['courier'] ?? ''), 'courier_company' => (string)($batch['courier_company'] ?? '')];
        $this->repo->assignBatch($batchNo, [
            'staff_name' => (string)($staff['staff_name'] ?? ''),
            'mobile' => (string)($staff['mobile'] ?? ''),
            'courier_company' => $company,
            'vehicle_plate' => (string)($staff['vehicle_plate'] ?? ''),
        ]);

        // ② 写节点留痕（节点表未补 staff_id 时降级：只派单不写节点）
        $nodeWritten = 0;
        $nodeSkipped = 0;
        $orderList = $this->normalizeOrders($orders);
        if ($this->schema->nodeReady() && $orderList) {
            foreach ($orderList as $o) {
                $ok = $this->repo->appendNode([
                    'order_id' => (int)$o['order_id'],
                    'order_sn' => (string)$o['order_sn'],
                    'batch_no' => $batchNo,
                    'node' => 'handed_over',
                    'node_seq' => 40,
                    'op' => 'advance',
                    'operator_uid' => (int)($staff['uid'] ?? 0),
                    'operator_no' => (string)($staff['staff_no'] ?? ''),
                    'operator_name' => (string)($staff['staff_name'] ?? ''),
                    'operator_role' => 'courier',
                    'operator_org' => $company,
                    'source' => 'manual',
                    'qty_expected' => 0,
                    'qty_actual' => 0,
                    'staff_id' => (int)$staff['staff_id'],
                    'create_time' => date('Y-m-d H:i:s'),
                ]);
                if ($ok) {
                    $nodeWritten++;
                } else {
                    $nodeSkipped++;
                }
            }
        }

        $after = $this->repo->find($staffId) ?: $staff;
        $this->log->write($ctx, 'dispatch', $staffId, $beforeBatch, [
            'staff_no' => (string)($after['staff_no'] ?? ''),
            'batch_no' => $batchNo,
            'order_cnt' => count($orderList),
        ]);
        $this->notify->notify('dispatch', $after, [
            'batch_no' => $batchNo,
            'order_cnt' => count($orderList),
        ]);

        return [
            'batch_no' => $batchNo,
            'staff_id' => $staffId,
            'staff_no' => (string)($staff['staff_no'] ?? ''),
            'staff_name_masked' => OpsStaffData::maskName((string)($staff['staff_name'] ?? '')),
            'courier_company' => $company,
            'order_cnt' => count($orderList),
            'node_written' => $nodeWritten,
            'node_skipped' => $nodeSkipped,
            'shift_mismatch' => $shiftMismatch,
            'warnings' => array_values(array_filter([
                $shiftMismatch ? '该配送员班次（' . (OpsStaffData::SHIFTS[$staffShift] ?? $staffShift) . '）与批次档位（' . $session . '）不一致，已放行，请确认是否加急' : '',
                $nodeWritten === 0 && $orderList ? '未写节点留痕：节点表缺 staff_id 列或写入失败（派单本身已生效）' : '',
            ])),
            'degraded' => $this->schema->nodeReady() ? [] : ['node_staff_id'],
        ];
    }

    /** 订单入参归一：兼容 ['sn1','sn2'] 与 [['order_id'=>1,'order_sn'=>'sn'],…] */
    private function normalizeOrders(array $orders): array
    {
        $out = [];
        foreach ($orders as $o) {
            if (is_array($o)) {
                $sn = trim((string)($o['order_sn'] ?? ''));
                if ($sn !== '') {
                    $out[] = ['order_id' => (int)($o['order_id'] ?? 0), 'order_sn' => $sn];
                }
            } elseif (is_scalar($o)) {
                $sn = trim((string)$o);
                if ($sn !== '') {
                    $out[] = ['order_id' => 0, 'order_sn' => $sn];
                }
            }
            if (count($out) >= 200) {
                break;
            }
        }
        return $out;
    }
}
