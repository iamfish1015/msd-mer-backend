<?php
// +----------------------------------------------------------------------
// | 每食达 V5.9 · 人员台账查询服务（平台侧）
// | 状态：**未部署**
// | 能力位（caps）决定前端按钮是否渲染：无码 → 不渲染（不是置灰）
// |   can_manage / can_approve / can_dispatch / can_bind / can_shift / can_see_plain
// +----------------------------------------------------------------------

namespace app\common\services\meishida\ops;

use app\common\repositories\meishida\OpsStaffRepository;
use app\common\services\meishida\logistics\LogisticsException;

class OpsStaffQueryService
{
    /** @var OpsStaffRepository */
    protected $repo;

    /** @var OpsStaffPerm */
    protected $perm;

    /** @var OpsStaffSchema */
    protected $schema;

    public function __construct(OpsStaffRepository $repo, OpsStaffPerm $perm, OpsStaffSchema $schema)
    {
        $this->repo = $repo;
        $this->perm = $perm;
        $this->schema = $schema;
    }

    /**
     * 平台列表
     * @param array  $ctx  平台身份
     * @param array  $params 请求参数
     * @param string $type courier|warehouse
     */
    public function lst(array $ctx, array $params, string $type): array
    {
        $this->schema->assertReady();
        $type = OpsStaffData::assertEnum($type, OpsStaffData::STAFF_TYPES, OpsStaffError::STAFF_TYPE_INVALID);
        [$page, $limit] = OpsStaffData::page($params);

        $filters = [
            'owner_type' => (string)($params['owner_type'] ?? ''),
            'audit_status' => (string)($params['audit_status'] ?? ''),
            'status' => $params['status'] ?? '',
            'on_duty' => $params['on_duty'] ?? '',
            'warehouse_id' => (int)($params['warehouse_id'] ?? 0),
            'shift' => (string)($params['shift'] ?? ''),
            'health' => (string)($params['health'] ?? ''),
            'mer_id' => (int)($params['mer_id'] ?? 0),
            'keyword' => OpsStaffData::keyword($params['keyword'] ?? ''),
        ];

        $res = $this->repo->lst($type, $filters, $page, $limit);
        $canSeePlain = $this->canManage($ctx, $type);
        $rows = [];
        foreach ($res['list'] as $row) {
            $rows[] = OpsStaffData::row($row, $canSeePlain);
        }

        return [
            'list' => $rows,
            'total' => (int)$res['total'],
            'page' => $page,
            'limit' => $limit,
            'staff_type' => $type,
            'counts' => $this->counts($type),
            'caps' => $this->caps($ctx, $type),
            'degraded' => $this->schema->nodeReady() ? [] : ['node_staff_id'],
            'empty_hint' => $this->emptyHint($type, (int)$res['total']),
        ];
    }

    /** 详情 */
    public function detail(array $ctx, int $staffId): array
    {
        $this->schema->assertReady();
        if ($staffId <= 0) {
            throw LogisticsException::of(OpsStaffError::STAFF_NOT_FOUND, '');
        }
        $row = $this->repo->find($staffId);
        if (!is_array($row) || (int)($row['is_del'] ?? 0) === 1) {
            throw LogisticsException::of(OpsStaffError::STAFF_NOT_FOUND, '');
        }
        $type = (string)($row['staff_type'] ?? 'courier');
        $canSeePlain = $this->canManage($ctx, $type);
        $out = OpsStaffData::row($row, $canSeePlain);
        $out['today'] = [
            'in_transit_cnt' => $this->repo->nodeCount($staffId, date('Y-m-d 00:00:00'), ['handed_over', 'sorted', 'wh_received']),
            'delivered_cnt' => $this->repo->nodeCount($staffId, date('Y-m-d 00:00:00'), ['delivered', 'signed']),
        ];
        $out['caps'] = $this->caps($ctx, $type);
        $out['degraded'] = $this->schema->nodeReady() ? [] : ['node_staff_id'];
        return $out;
    }

    /** 在岗视图 */
    public function onDuty(array $ctx, array $params, string $type): array
    {
        $this->schema->assertReady();
        $type = OpsStaffData::assertEnum($type, OpsStaffData::STAFF_TYPES, OpsStaffError::STAFF_TYPE_INVALID);
        $filters = [
            'shift' => (string)($params['shift'] ?? ''),
            'on_duty' => $params['on_duty'] ?? '',
        ];
        $list = $this->repo->onDutyList($type, $filters);
        $canSeePlain = $this->canManage($ctx, $type);
        $rows = [];
        $onDutyCnt = 0;
        foreach ($list as $row) {
            if ((int)($row['on_duty'] ?? 0) === 1) {
                $onDutyCnt++;
            }
            $item = OpsStaffData::row($row, $canSeePlain);
            $item['in_transit_cnt'] = (int)($row['in_transit_cnt'] ?? 0);
            $item['delivered_today_cnt'] = (int)($row['delivered_today_cnt'] ?? 0);
            $rows[] = $item;
        }
        return [
            'list' => $rows,
            'total' => count($rows),
            'on_duty_cnt' => $onDutyCnt,
            'shifts' => OpsStaffData::SHIFTS,
            'staff_type' => $type,
            'now' => date('Y-m-d H:i:s'),
            'degraded' => $this->schema->nodeReady() ? [] : ['node_staff_id'],
        ];
    }

    /** 下拉选项：仓 / 合作方 / 班次 / 可派单配送员 */
    public function options(array $ctx): array
    {
        $this->schema->assertReady();
        $warehouses = [];
        foreach ($this->repo->distinctValues('warehouse_name', 'warehouse') as $name) {
            $warehouses[] = ['warehouse_id' => 0, 'warehouse_name' => $name];
        }
        $couriers = [];
        foreach ($this->repo->lst('courier', ['status' => 1, 'audit_status' => 'approved', 'on_duty' => 1], 1, 100)['list'] as $row) {
            $couriers[] = [
                'staff_id' => (int)$row['staff_id'],
                'staff_no' => (string)$row['staff_no'],
                'staff_name' => OpsStaffData::maskName((string)$row['staff_name']),
                'owner_type' => (string)$row['owner_type'],
                'shift' => (string)$row['shift'],
                'health_state' => OpsStaffData::healthState($row['health_cert_expire'] ?? null)['state'],
            ];
        }
        return [
            'warehouses' => $warehouses,
            'partners' => $this->repo->distinctValues('partner_name', 'courier'),
            'shifts' => OpsStaffData::SHIFTS,
            'owner_types' => OpsStaffData::OWNER_TYPES,
            'audit_status' => OpsStaffData::AUDIT_STATUS,
            'couriers_dispatchable' => $couriers,
            'todo' => [
                // TODO(窗口确认)：仓库主数据表未核（G-09），当前仓选项来自台账已有行的去重置；
                //               若平台要独立维护仓库，需 P1 新增 eb_meishida_warehouse（本批不做）。
                'warehouse_source' => 'distinct_from_staff',
            ],
        ];
    }

    // =================================================================
    // 内部
    // =================================================================

    /** 角标计数（列表 5 个 Tab） */
    private function counts(string $type): array
    {
        $all = OpsStaffData::safeCount('meishida_ops_staff', ['staff_type' => $type, 'is_del' => 0]);
        $pending = OpsStaffData::safeCount('meishida_ops_staff', ['staff_type' => $type, 'audit_status' => 'pending', 'is_del' => 0]);
        $approved = OpsStaffData::safeCount('meishida_ops_staff', ['staff_type' => $type, 'audit_status' => 'approved', 'is_del' => 0]);
        $rejected = OpsStaffData::safeCount('meishida_ops_staff', ['staff_type' => $type, 'audit_status' => 'rejected', 'is_del' => 0]);
        $disabled = OpsStaffData::safeCount('meishida_ops_staff', ['staff_type' => $type, 'status' => 0, 'is_del' => 0]);
        return [
            'all' => $all,
            'pending' => $pending,
            'approved' => $approved,
            'rejected' => $rejected,
            'disabled' => $disabled,
        ];
    }

    /** 能力位 */
    private function caps(array $ctx, string $type): array
    {
        $manage = $type === 'warehouse' ? 'warehouse.manage' : 'courier.manage';
        return [
            'can_see_plain' => $this->perm->can($ctx, $manage),
            'can_manage' => $this->perm->can($ctx, $manage),
            'can_approve' => $this->perm->can($ctx, 'courier.approve'),
            'can_dispatch' => $this->perm->can($ctx, 'courier.manage'),
            'can_bind' => $this->perm->can($ctx, $manage),
            'can_shift' => $this->perm->can($ctx, $manage),
        ];
    }

    private function canManage(array $ctx, string $type): bool
    {
        return $this->perm->can($ctx, $type === 'warehouse' ? 'warehouse.manage' : 'courier.manage');
    }

    /** 空态文案（生产 0 人时不能说「加载失败」，也不能显示 0 当异常） */
    private function emptyHint(string $type, int $total): string
    {
        if ($total > 0) {
            return '';
        }
        return $type === 'warehouse'
            ? '还没有仓管（仓配操作员）。平台统一建号后，扫码交接才有操作人留痕；当前 0 人是正常初始状态。'
            : '还没有配送员。自有/合作方配送员由平台建号；商户自建需经平台审批后才会出现在这里。当前 0 人是正常初始状态。';
    }
}
