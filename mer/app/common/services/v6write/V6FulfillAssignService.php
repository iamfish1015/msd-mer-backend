<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 同城派单（W1）：批次 → 配送员
// +----------------------------------------------------------------------
// | 复用旧链：app\common\services\meishida\ops\OpsStaffDispatchService::dispatch()
// |   （已部署的 V5.9 派单服务：人员类型/审批/停用/在岗/健康证/额定载重/批次锁定 7 道闸门，
// |    写 eb_msd_logistics_batch 承运人 + eb_msd_logistics_node 留痕 + 应用日志）。
// | 本层新增：V6 鉴权/权限码、批次状态白名单、幂等账本、统一审计 eb_msd_operation_log。
// | 派单窗口（老板口径「待接单/已接单可派」）：批次尚未发车 —— status ∈ draft/sorting/assembled；
// |   handed（已交接）/delivering/delivered/done/exception/void 一律拒绝（须走异常/改派流程）。
// | 记录派单人与时间：eb_msd_operation_log(operator_type/operator_name/create_time) +
// |   批次承运人字段 + 节点 operator_* 字段。
// +----------------------------------------------------------------------

namespace app\common\services\v6write;

use app\common\repositories\meishida\OpsStaffRepository;
use app\common\services\meishida\logistics\LogisticsException;
use app\common\services\meishida\ops\OpsStaffDispatchService;
use think\facade\Db;

class V6FulfillAssignService
{
    /** 可派批次状态（未发车 = 待接单/已接单窗口） */
    const ASSIGNABLE_STATUS = ['draft', 'sorting', 'assembled'];

    const BATCH_STATUS_TEXT = [
        'draft' => '待集货',
        'sorting' => '分拣中',
        'assembled' => '已集货（待交接）',
        'handed' => '已交接（已发车）',
        'delivering' => '配送中',
        'delivered' => '已送达',
        'done' => '已完成',
        'exception' => '异常',
        'void' => '已作废',
    ];

    public function assign(array $params, array $admin, int $adminId): array
    {
        $reqMeta = V6WriteSupport::requestMeta();
        $operator = V6WriteSupport::platformOperator($admin, $adminId);

        $batchNo = trim((string)($params['batch_no'] ?? ''));
        if ($batchNo === '') {
            throw new V6WriteException(400, 'PARAM_INVALID', '缺少 batch_no（配送批次号）', ['field' => 'batch_no']);
        }
        $batchNo = V6WriteSupport::cut($batchNo, 32);
        $staffId = (int)($params['staff_id'] ?? 0);
        if ($staffId <= 0) {
            throw new V6WriteException(400, 'PARAM_INVALID', '缺少 staff_id（配送员ID）', ['field' => 'staff_id']);
        }

        $batch = Db::name('msd_logistics_batch')->where('batch_no', $batchNo)->find();
        if (!$batch) {
            throw new V6WriteException(404, 'BATCH_NOT_FOUND', '配送批次不存在：' . $batchNo, ['batch_no' => $batchNo]);
        }
        $batchStatus = (string)($batch['status'] ?? '');
        if (!in_array($batchStatus, self::ASSIGNABLE_STATUS, true)) {
            $text = self::BATCH_STATUS_TEXT[$batchStatus] ?? $batchStatus;
            throw new V6WriteException(409, 'BATCH_STATE_INVALID', '批次当前为「' . $text . '」，仅未发车批次可派单', [
                'batch_no' => $batchNo,
                'status' => $batchStatus,
                'status_text' => $text,
                'assignable_status' => self::ASSIGNABLE_STATUS,
            ]);
        }

        /** @var OpsStaffRepository $staffRepo */
        $staffRepo = app()->make(OpsStaffRepository::class);
        $staff = $staffRepo->find($staffId);
        if (!is_array($staff) || (int)($staff['is_del'] ?? 0) === 1) {
            throw new V6WriteException(404, 'STAFF_NOT_FOUND', '配送员不存在或已删除', ['staff_id' => $staffId]);
        }

        // 订单列表（可选）：不给则按订单上的 logistics_batch_no 反查本批订单
        $orders = $this->resolveOrders($params, $batchNo);

        $before = [
            'batch_no' => $batchNo,
            'status' => $batchStatus,
            'status_text' => self::BATCH_STATUS_TEXT[$batchStatus] ?? '',
            'courier' => (string)($batch['courier'] ?? ''),
            'courier_phone_masked' => $this->maskPhone((string)($batch['courier_phone'] ?? '')),
            'courier_company' => (string)($batch['courier_company'] ?? ''),
        ];
        $alreadySame = ((string)($batch['courier'] ?? '') === (string)($staff['staff_name'] ?? ''))
            && ((string)($batch['courier_phone'] ?? '') === (string)($staff['mobile'] ?? ''))
            && (string)($batch['courier_phone'] ?? '') !== '';

        $assignedAt = V6WriteSupport::now();

        if ($alreadySame) {
            // 业务幂等：同一批次已派给同一配送员 → 不重复写批次/节点，只补审计
            V6WriteSupport::audit(
                'fulfill.dispatch.assign',
                [
                    'target' => ['type' => 'logistics_batch', 'id' => (int)($batch['batch_id'] ?? 0), 'sn' => $batchNo],
                    'before' => $before,
                    'after' => $before,
                    'merchant_id' => 0,
                    'remark' => '同城派单：批次 ' . $batchNo . ' 已派给配送员 ' . (string)($staff['staff_name'] ?? '') . '（未变更，幂等）',
                ],
                array_merge($reqMeta, ['operator' => $operator, 'source' => 'platform']),
                ['domain' => 'fulfill', 'module' => 'fulfill', 'action' => 'dispatch.assign'],
                true
            );
            return [
                'batch_no' => $batchNo,
                'staff_id' => $staffId,
                'staff_no' => (string)($staff['staff_no'] ?? ''),
                'staff_name_masked' => $this->maskName((string)($staff['staff_name'] ?? '')),
                'courier_company' => (string)($batch['courier_company'] ?? ''),
                'order_cnt' => count($orders),
                'node_written' => 0,
                'node_skipped' => 0,
                'changed' => 0,
                'shift_mismatch' => false,
                'warnings' => [],
                'degraded' => [],
                'assigned_at' => (string)($batch['update_time'] ?? ''),
                'before' => $before,
                'note' => '该批次已派给该配送员，本次未重复写入',
                'operator' => ['admin_id' => $adminId, 'account' => $operator['account']],
            ];
        }

        /** @var OpsStaffDispatchService $dispatchSvc */
        $dispatchSvc = app()->make(OpsStaffDispatchService::class);
        $ctx = ['scope' => 'platform', 'admin_id' => $adminId, 'account' => (string)($operator['account'] ?? '')];

        try {
            $res = Db::transaction(function () use ($dispatchSvc, $ctx, $batchNo, $staffId, $orders, $operator, $reqMeta, $before, $batch, $staff, $assignedAt) {
                $r = $dispatchSvc->dispatch($ctx, $batchNo, [$staffId], $orders);
                $fresh = Db::name('msd_logistics_batch')->where('batch_no', $batchNo)->find() ?: [];
                $after = [
                    'batch_no' => $batchNo,
                    'status' => (string)($fresh['status'] ?? ''),
                    'status_text' => self::BATCH_STATUS_TEXT[(string)($fresh['status'] ?? '')] ?? '',
                    'courier' => (string)($fresh['courier'] ?? ''),
                    'courier_phone_masked' => $this->maskPhone((string)($fresh['courier_phone'] ?? '')),
                    'courier_company' => (string)($fresh['courier_company'] ?? ''),
                    'staff_id' => $staffId,
                    'staff_no' => (string)($staff['staff_no'] ?? ''),
                    'assigned_at' => $assignedAt,
                ];
                V6WriteSupport::audit(
                    'fulfill.dispatch.assign',
                    [
                        'target' => ['type' => 'logistics_batch', 'id' => (int)($batch['batch_id'] ?? 0), 'sn' => $batchNo],
                        'before' => $before,
                        'after' => $after,
                        'merchant_id' => 0,
                        'remark' => '同城派单：批次 ' . $batchNo . ' → ' . (string)($staff['staff_name'] ?? '')
                            . '，订单 ' . count($orders) . ' 单',
                    ],
                    array_merge($reqMeta, ['operator' => $operator, 'source' => 'platform']),
                    ['domain' => 'fulfill', 'module' => 'fulfill', 'action' => 'dispatch.assign'],
                    true
                );
                return ['r' => $r, 'after' => $after];
            });
        } catch (V6WriteException $e) {
            throw $e;
        } catch (LogisticsException $e) {
            $http = (int)$e->getBizStatus();
            if (!in_array($http, [400, 403, 404, 409, 422], true)) {
                $http = 409;
            }
            throw new V6WriteException($http, (string)$e->getErrCode(), $e->getMessage(), $e->getData());
        } catch (\Throwable $e) {
            throw new V6WriteException(500, 'DISPATCH_FAILED', '派单失败，请稍后重试', ['batch_no' => $batchNo]);
        }

        $r = (array)($tx['r'] ?? []);
        $after = (array)($tx['after'] ?? []);

        return array_merge($r, [
            'batch_no' => $batchNo,
            'staff_id' => $staffId,
            'assigned_at' => $assignedAt,
            'before' => $before,
            'after' => $after,
            'changed' => 1,
            'operator' => ['admin_id' => $adminId, 'account' => $operator['account']],
        ]);
    }

    // ==================================================================

    /**
     * 订单入参归一：orders=[['order_id'=>1,'order_sn'=>'x'],...] 或 ['x','y']；
     * 未传则按 eb_store_order.logistics_batch_no 反查本批订单（上限 500）。
     */
    private function resolveOrders(array $params, string $batchNo): array
    {
        $raw = $params['orders'] ?? null;
        if ($raw === null && isset($params['order_sns'])) {
            $raw = $params['order_sns'];
        }
        $out = [];
        if (is_array($raw)) {
            foreach ($raw as $one) {
                if (is_array($one)) {
                    $sn = trim((string)($one['order_sn'] ?? ''));
                    $id = (int)($one['order_id'] ?? 0);
                } else {
                    $sn = trim((string)$one);
                    $id = 0;
                }
                if ($sn === '' && $id > 0) {
                    $sn = (string)(Db::name('store_order')->where('order_id', $id)->value('order_sn') ?? '');
                }
                if ($sn === '') {
                    continue;
                }
                $out[] = ['order_id' => $id, 'order_sn' => $sn];
                if (count($out) >= 500) {
                    break;
                }
            }
            return $out;
        }
        try {
            $rows = Db::name('store_order')->where('logistics_batch_no', $batchNo)->where('is_del', 0)
                ->field('order_id,order_sn')->limit(500)->select()->toArray();
            foreach ($rows as $row) {
                $out[] = ['order_id' => (int)$row['order_id'], 'order_sn' => (string)$row['order_sn']];
            }
        } catch (\Throwable $e) {
            $out = [];
        }
        return $out;
    }

    private function maskPhone(string $phone): string
    {
        if ($phone === '') return '';
        return strlen($phone) >= 7 ? substr($phone, 0, 3) . '****' . substr($phone, -4) : '****';
    }

    private function maskName(string $name): string
    {
        $name = trim($name);
        if ($name === '') return '';
        return function_exists('mb_substr') ? mb_substr($name, 0, 1) . '**' : substr($name, 0, 1) . '**';
    }
}
