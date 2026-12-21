<?php
// +----------------------------------------------------------------------
// | 每食达 V5.9 · 商户侧配送员服务（自建申请 / 我的申请 / 撤销 / 可见配送员）
// | 状态：**未部署**
// | 两条完全不同的读写路径（不要在代码里混）：
// |   A. 商户自建：apply（落 pending）→ myApply（看状态）→ cancel（撤 pending）
// |      生效条件 = 平台 audit 通过（见 OpsStaffAuditService）；未通过前不接单、不对外可见。
// |   B. 可见配送员：visible / visibleDetail —— **只读**，
// |      SQL 四道归属过滤（o.mer_id=本店 + courier + status=1 + approved），
// |      这是老板第 4 条红线的落地处：商户只能看到派给自己订单的配送员。
// | 安全：出参一律走 OpsStaffData::merchantRow()（脱敏 + 裁剪），绝不回传身份证/健康证/备注。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\ops;

use app\common\repositories\meishida\OpsStaffRepository;
use app\common\services\meishida\logistics\LogisticsErrorCode;
use app\common\services\meishida\logistics\LogisticsException;

class MerchantCourierService
{
    /** 同一商户同时待审申请上限（防刷） */
    const PENDING_LIMIT = 3;

    /** @var OpsStaffRepository */
    protected $repo;

    /** @var OpsStaffSchema */
    protected $schema;

    /** @var OpsStaffAuditLog */
    protected $log;

    public function __construct(OpsStaffRepository $repo, OpsStaffSchema $schema, OpsStaffAuditLog $log)
    {
        $this->repo = $repo;
        $this->schema = $schema;
        $this->log = $log;
    }

    /** A-① 提交自建配送员申请（落 pending，不生效） */
    public function apply(array $ctx, array $data): array
    {
        $this->schema->assertReady();
        $merId = (int)($ctx['mer_id'] ?? 0);

        if ($this->repo->countPendingByMerchant($merId) >= self::PENDING_LIMIT) {
            throw LogisticsException::of(OpsStaffError::APPLY_LIMIT, '最多同时 3 条待审批申请');
        }

        $name = $this->str($data['staff_name'] ?? '', 50);
        if ($name === '') {
            throw LogisticsException::of(OpsStaffError::STAFF_TYPE_INVALID, '请填写配送员姓名');
        }
        $mobile = trim((string)($data['mobile'] ?? ''));
        if (!OpsStaffData::isMobile($mobile)) {
            throw LogisticsException::of(OpsStaffError::STAFF_MOBILE_INVALID, '');
        }
        if ($this->repo->findByMobile($mobile)) {
            throw LogisticsException::of(OpsStaffError::STAFF_DUPLICATED, '该手机号已在平台人员台账中，请勿重复申请');
        }
        // 身份证只接受脱敏值（前端上传证件照，不回传明文）
        $idCard = trim((string)($data['id_card_no'] ?? ''));
        if ($idCard !== '' && strpos($idCard, '*') === false) {
            throw LogisticsException::of(OpsStaffError::STAFF_TYPE_INVALID, '身份证号只接受脱敏值（含 *）');
        }
        $vehicleType = $this->str($data['vehicle_type'] ?? '', 32);
        $plate = $this->str($data['vehicle_plate'] ?? '', 32);
        $capacity = (float)($data['load_capacity'] ?? 0);
        if ($capacity < 0 || $capacity > 99999.99) {
            throw LogisticsException::of(OpsStaffError::STAFF_TYPE_INVALID, '载重需在 0 ~ 99999.99 kg 之间');
        }
        $shift = (string)($data['shift'] ?? '');
        if ($shift !== '') {
            $shift = OpsStaffData::assertEnum($shift, OpsStaffData::SHIFTS, OpsStaffError::SHIFT_INVALID);
        }

        $row = [
            'staff_no' => $this->repo->nextStaffNo('C'),
            'staff_type' => 'courier',
            'owner_type' => 'merchant_self',
            'partner_name' => '',
            'mer_id' => $merId,
            'staff_name' => $name,
            'mobile' => $mobile,
            'id_card_no' => $idCard,
            'health_cert_no' => $this->str($data['health_cert_no'] ?? '', 64),
            'health_cert_expire' => $this->dateOrNull($data['health_cert_expire'] ?? null),
            'warehouse_id' => 0,
            'warehouse_name' => '',
            'station_code' => '',
            'route_line' => '',
            'job_title' => '配送员',
            'vehicle_type' => $vehicleType,
            'vehicle_plate' => $plate,
            'load_capacity' => number_format($capacity, 2, '.', ''),
            'shift' => $shift,
            'on_duty' => 0,
            'status' => 1,
            'audit_status' => 'pending',
            'audit_admin_id' => 0,
            'audit_time' => null,
            'audit_remark' => '',
            'uid' => 0,
            'bind_time' => null,
            'operator_id' => 0,
            'is_del' => 0,
            'remark' => $this->str($data['remark'] ?? '', 255),
            'create_admin_id' => 0,
        ];
        $staffId = $this->repo->insert($row);
        $saved = $this->repo->find($staffId) ?: $row;
        $this->log->write($ctx, 'apply', $staffId, [], $saved);

        return [
            'staff_id' => $staffId,
            'staff_no' => (string)$row['staff_no'],
            'audit_status' => 'pending',
            'audit_status_text' => OpsStaffData::AUDIT_STATUS['pending'],
            'notice' => '已提交，等待平台审批。审批通过前不生效（不能接单，也不会出现在配送员列表里）。',
        ];
    }

    /** A-② 我的申请（含驳回原因） */
    public function myApply(array $ctx, array $params): array
    {
        $this->schema->assertReady();
        $merId = (int)($ctx['mer_id'] ?? 0);
        [$page, $limit] = OpsStaffData::page($params);
        $res = $this->repo->merchantApplyList($merId, [
            'audit_status' => (string)($params['audit_status'] ?? ''),
        ], $page, $limit);

        $list = [];
        foreach ($res['list'] as $row) {
            $item = OpsStaffData::merchantRow($row);
            $item['audit_status'] = (string)($row['audit_status'] ?? '');
            $item['audit_status_text'] = OpsStaffData::AUDIT_STATUS[(string)($row['audit_status'] ?? '')] ?? '';
            $item['audit_remark'] = (string)($row['audit_remark'] ?? '');
            $item['audit_time'] = OpsStaffData::time($row['audit_time'] ?? null);
            $item['health_state'] = OpsStaffData::healthState($row['health_cert_expire'] ?? null)['state'];
            $item['can_cancel'] = (string)($row['audit_status'] ?? '') === 'pending';
            $list[] = $item;
        }
        return [
            'list' => $list,
            'total' => (int)$res['total'],
            'page' => $page,
            'limit' => $limit,
            'pending_limit' => self::PENDING_LIMIT,
            'counts' => [
                'pending' => $this->repo->countPendingByMerchant($merId),
            ],
        ];
    }

    /** A-③ 撤销申请（仅 pending；作废用软删，档案仍可对账） */
    public function cancel(array $ctx, int $staffId, string $reason = ''): array
    {
        $this->schema->assertReady();
        $merId = (int)($ctx['mer_id'] ?? 0);
        $row = $staffId > 0 ? $this->repo->find($staffId) : null;
        // 红线：先判归属，再判状态 —— 不能先报「状态不对」而泄露别人家记录的存在
        if (!is_array($row) || (int)($row['mer_id'] ?? 0) !== $merId
            || (string)($row['owner_type'] ?? '') !== 'merchant_self'
            || (int)($row['is_del'] ?? 0) === 1) {
            throw LogisticsException::of(OpsStaffError::CROSS_TENANT, '');
        }
        if ((string)($row['audit_status'] ?? '') !== 'pending') {
            throw LogisticsException::of(OpsStaffError::APPLY_NOT_PENDING, '');
        }
        $this->repo->updateById($staffId, ['is_del' => 1, 'on_duty' => 0]);
        $after = $this->repo->find($staffId) ?: [];
        $this->log->write($ctx, 'cancel', $staffId, $row, $after);

        return [
            'staff_id' => $staffId,
            'cancelled' => true,
            'reason' => $this->str($reason, 100),
            'notice' => '申请已撤销，如仍需自建配送员请重新提交。',
        ];
    }

    /** B-① 可见配送员（只含派给本商户订单的；含派单量统计） */
    public function visible(array $ctx, array $params): array
    {
        $this->schema->assertReady();
        $merId = (int)($ctx['mer_id'] ?? 0);
        [$page, $limit] = OpsStaffData::page($params);
        $res = $this->repo->merchantVisibleList($merId, [
            'keyword' => OpsStaffData::keyword($params['keyword'] ?? ''),
            'on_duty' => $params['on_duty'] ?? '',
        ], $page, $limit);

        $caps = ['can_call' => (int)($ctx['level'] ?? 1) === 0];
        $list = [];
        foreach ($res['list'] as $row) {
            $list[] = OpsStaffData::merchantRow($row, $caps);
        }
        return [
            'list' => $list,
            'total' => (int)$res['total'],
            'page' => $page,
            'limit' => $limit,
            'scope_notice' => '只显示已派给您订单的配送员；其他商户的配送员对您不可见。',
            'empty_hint' => (int)$res['total'] === 0
                ? '暂无派给您的配送员。平台默认走同城配送线，下单出库后才会显示对应配送员。'
                : '',
            'degraded' => $this->schema->nodeReady() ? [] : ['node_staff_id'],
        ];
    }

    /** B-② 可见配送员详情（同一套归属校验；查不到 → 404，不泄露存在性） */
    public function visibleDetail(array $ctx, int $staffId): array
    {
        $this->schema->assertReady();
        $merId = (int)($ctx['mer_id'] ?? 0);
        if ($staffId <= 0) {
            throw LogisticsException::of(LogisticsErrorCode::NOT_FOUND, '');
        }
        $row = $this->repo->merchantVisibleDetail($merId, $staffId);
        if (!is_array($row)) {
            // 统一返回「不存在」，不区分「没这个人」和「不是派给你的」
            throw LogisticsException::of(OpsStaffError::CROSS_TENANT, '');
        }
        $caps = ['can_call' => (int)($ctx['level'] ?? 1) === 0];
        $out = OpsStaffData::merchantRow($row, $caps);
        $out['timeline_hint'] = '配送节点时间轴请用 /mer/meishida/logistics/trace?order_id=…（B3 已有接口）';
        return $out;
    }

    // =================================================================

    private function str($value, int $max): string
    {
        $s = trim((string)$value);
        if ($s === '') {
            return '';
        }
        return function_exists('mb_substr') ? mb_substr($s, 0, $max, 'UTF-8') : substr($s, 0, $max);
    }

    private function dateOrNull($value)
    {
        $v = trim((string)$value);
        if ($v === '') {
            return null;
        }
        $ts = strtotime($v);
        return $ts ? date('Y-m-d', $ts) : null;
    }
}
