<?php
// +----------------------------------------------------------------------
// | 每食达 V5.9 · 人员台账写入服务（新增 / 编辑 / 启停 / 绑微信）
// | 状态：**未部署**
// | 老板边界（代码里逐条落）：
// |   ① 平台统一建：owner_type=own|partner 只能由平台建（本服务）；
// |   ② 商户自建：只能走 /mer/meishida/courier/apply → pending → /sys/.../audit 审批；
// |      本服务**拒绝** owner_type=merchant_self（防平台页面误建「无主自建人」）；
// |   ③ 停用 = 不可接单（status=0，同时强制 on_duty=0），档案保留可追溯。
// | 安全：不接收、不存储 PIN / 明文身份证；身份证只存脱敏值（前端也已脱敏）。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\ops;

use app\common\repositories\meishida\OpsStaffRepository;
use app\common\services\meishida\logistics\LogisticsException;
use think\facade\Db;

class OpsStaffWriteService
{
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

    /** 新增（平台建：own / partner） */
    public function create(array $ctx, array $data): array
    {
        $this->schema->assertReady();
        $row = $this->normalize($data, false);

        // ① 平台不可直接建 merchant_self
        if ($row['owner_type'] === 'merchant_self') {
            throw LogisticsException::of(OpsStaffError::STAFF_OWNER_INVALID, '');
        }
        // ② 归属与商户号互斥（CHECK 也会拦，但这里给人话文案）
        $row['mer_id'] = 0;

        // ③ 唯一性：工号 / 手机
        $staffNo = (string)$row['staff_no'];
        if ($staffNo === '') {
            $staffNo = $this->genStaffNo($row['staff_type']);
        }
        if ($this->repo->findByNo($staffNo)) {
            throw LogisticsException::of(OpsStaffError::STAFF_DUPLICATED, '工号已存在：' . $staffNo);
        }
        if ((string)$row['mobile'] !== '' && $this->repo->findByMobile((string)$row['mobile'])) {
            throw LogisticsException::of(OpsStaffError::STAFF_DUPLICATED, '手机号已被其他人员使用');
        }
        $row['staff_no'] = $staffNo;

        // ④ 平台建号默认「已通过」（审批只针对商户自建）
        $row['audit_status'] = 'approved';
        $row['audit_admin_id'] = (int)($ctx['admin_id'] ?? 0);
        $row['audit_time'] = date('Y-m-d H:i:s');
        $row['audit_remark'] = '平台建号';
        $row['create_admin_id'] = (int)($ctx['admin_id'] ?? 0);
        $row['is_del'] = 0;

        $staffId = $this->repo->insert($row);
        $saved = $this->repo->find($staffId) ?: $row;
        $this->log->write($ctx, 'create', $staffId, [], $saved);

        return [
            'staff_id' => $staffId,
            'staff' => OpsStaffData::row($saved, true),
            'operator_todo' => 'PAD 操作账号（operator_no/PIN）未自动创建：需在「履约 › 操作员」单独开户，PIN 只在开户时由本人设置（本批不落明文）。',
        ];
    }

    /** 编辑（不允许改 owner_type / mer_id / staff_type / 审批字段） */
    public function update(array $ctx, array $data): array
    {
        $this->schema->assertReady();
        $staffId = (int)($data['staff_id'] ?? 0);
        $before = $this->mustFind($staffId);

        // ① 冻结字段：出现改动就拒（避免「平台把商户的人改成自有」这类跨归属操作）
        foreach (['owner_type', 'mer_id', 'staff_type', 'audit_status', 'audit_admin_id', 'audit_time'] as $locked) {
            if (array_key_exists($locked, $data) && (string)$data[$locked] !== (string)($before[$locked] ?? '')) {
                throw LogisticsException::of(
                    OpsStaffError::STAFF_OWNER_INVALID,
                    '字段「' . $locked . '」不允许在此接口修改（审批/归属请走专用动作）'
                );
            }
        }

        $row = $this->normalize($data, true);
        $row['staff_id'] = $staffId;

        // ② 工号/手机唯一性（排除自己）
        if (isset($row['staff_no']) && (string)$row['staff_no'] !== '' && (string)$row['staff_no'] !== (string)($before['staff_no'] ?? '')) {
            if ($this->repo->findByNo((string)$row['staff_no'])) {
                throw LogisticsException::of(OpsStaffError::STAFF_DUPLICATED, '工号已存在');
            }
        } else {
            unset($row['staff_no']);
        }
        if (isset($row['mobile']) && (string)$row['mobile'] !== '' && (string)$row['mobile'] !== (string)($before['mobile'] ?? '')) {
            $other = $this->repo->findByMobile((string)$row['mobile']);
            if ($other && (int)$other['staff_id'] !== $staffId) {
                throw LogisticsException::of(OpsStaffError::STAFF_DUPLICATED, '手机号已被其他人员使用');
            }
        }

        unset($row['staff_id']);
        if ($row) {
            $this->repo->updateById($staffId, $row);
        }
        $after = $this->repo->find($staffId) ?: [];
        $this->log->write($ctx, 'update', $staffId, $before, $after);

        return ['staff_id' => $staffId, 'staff' => OpsStaffData::row($after, true)];
    }

    /** 启用 / 停用（停用强制下线，且不可再派单） */
    public function setStatus(array $ctx, int $staffId, int $status): array
    {
        $this->schema->assertReady();
        $before = $this->mustFind($staffId);
        $status = $status === 1 ? 1 : 0;

        $patch = ['status' => $status];
        if ($status === 0) {
            $patch['on_duty'] = 0;
        }
        $this->repo->updateById($staffId, $patch);
        $after = $this->repo->find($staffId) ?: [];
        $this->log->write($ctx, 'status', $staffId, $before, $after);

        if ($status === 0) {
            $this->notify->notify('status_off', $after);
        }

        return [
            'staff_id' => $staffId,
            'status' => $status,
            'status_text' => $status === 1 ? '已启用' : '已停用',
            'staff' => OpsStaffData::row($after, true),
        ];
    }

    /** 绑定微信（uid 由小程序扫码授权带回，平台不手输 openid） */
    public function bindWechat(array $ctx, int $staffId, int $uid): array
    {
        $this->schema->assertReady();
        $before = $this->mustFind($staffId);
        if ($uid <= 0) {
            throw LogisticsException::of(OpsStaffError::UID_INVALID, '');
        }
        $bound = $this->repo->findByUid($uid);
        if ($bound && (int)$bound['staff_id'] !== $staffId) {
            throw LogisticsException::of(OpsStaffError::UID_ALREADY_BOUND, '');
        }
        $this->repo->updateById($staffId, ['uid' => $uid, 'bind_time' => date('Y-m-d H:i:s')]);
        $after = $this->repo->find($staffId) ?: [];
        $this->log->write($ctx, 'bind_wechat', $staffId, $before, $after);

        return [
            'staff_id' => $staffId,
            'uid' => $uid,
            'bind_time' => OpsStaffData::time($after['bind_time'] ?? null),
            'staff' => OpsStaffData::row($after, true),
        ];
    }

    // =================================================================
    // 内部
    // =================================================================

    /**
     * 入参归一 + 校验
     * @param bool $partial true=编辑（只校验出现的字段）
     */
    private function normalize(array $data, bool $partial): array
    {
        $out = [];

        $type = (string)($data['staff_type'] ?? '');
        if ($type !== '') {
            $out['staff_type'] = OpsStaffData::assertEnum($type, OpsStaffData::STAFF_TYPES, OpsStaffError::STAFF_TYPE_INVALID);
        } elseif (!$partial) {
            $out['staff_type'] = 'courier';
        }

        $owner = (string)($data['owner_type'] ?? '');
        if ($owner !== '') {
            $out['owner_type'] = OpsStaffData::assertEnum($owner, OpsStaffData::OWNER_TYPES, OpsStaffError::STAFF_OWNER_INVALID);
        } elseif (!$partial) {
            $out['owner_type'] = 'own';
        }

        // partner 必填合作方
        if (($out['owner_type'] ?? '') === 'partner' && trim((string)($data['partner_name'] ?? '')) === '') {
            throw LogisticsException::of(OpsStaffError::STAFF_PARTNER_REQUIRED, '');
        }

        foreach (['staff_no', 'partner_name', 'staff_name', 'warehouse_name', 'station_code',
                     'route_line', 'job_title', 'vehicle_type', 'vehicle_plate', 'remark'] as $k) {
            if (array_key_exists($k, $data)) {
                $out[$k] = $this->str($data[$k], $k === 'remark' ? 255 : 64);
            }
        }

        if (array_key_exists('mobile', $data)) {
            $mobile = trim((string)$data['mobile']);
            if ($mobile !== '' && !OpsStaffData::isMobile($mobile)) {
                throw LogisticsException::of(OpsStaffError::STAFF_MOBILE_INVALID, '');
            }
            $out['mobile'] = $mobile;
        } elseif (!$partial) {
            $out['mobile'] = '';
        }

        // 姓名必填（新增时）
        if (!$partial && (string)($out['staff_name'] ?? '') === '') {
            throw LogisticsException::of(OpsStaffError::STAFF_TYPE_INVALID, '姓名必填');
        }

        // 身份证只存脱敏值（前端传什么存什么，但必须含 *，否则拒 —— 防止明文落库）
        if (array_key_exists('id_card_no', $data)) {
            $idCard = trim((string)$data['id_card_no']);
            if ($idCard !== '' && strpos($idCard, '*') === false) {
                throw LogisticsException::of(OpsStaffError::STAFF_TYPE_INVALID, '身份证号只接受脱敏值（含 *），请勿提交明文');
            }
            $out['id_card_no'] = $idCard;
        }
        if (array_key_exists('health_cert_no', $data)) {
            $out['health_cert_no'] = $this->str($data['health_cert_no'], 64);
        }
        if (array_key_exists('health_cert_expire', $data)) {
            $v = trim((string)$data['health_cert_expire']);
            $out['health_cert_expire'] = $v === '' ? null : date('Y-m-d', strtotime($v) ?: time());
        }

        if (array_key_exists('warehouse_id', $data)) {
            $out['warehouse_id'] = (int)$data['warehouse_id'];
        }
        if (array_key_exists('load_capacity', $data)) {
            $cap = (float)$data['load_capacity'];
            if ($cap < 0 || $cap > 99999.99) {
                throw LogisticsException::of(OpsStaffError::STAFF_TYPE_INVALID, '载重需在 0 ~ 99999.99 kg 之间');
            }
            $out['load_capacity'] = number_format($cap, 2, '.', '');
        }
        if (array_key_exists('shift', $data) && (string)$data['shift'] !== '') {
            $out['shift'] = OpsStaffData::assertEnum((string)$data['shift'], OpsStaffData::SHIFTS, OpsStaffError::SHIFT_INVALID);
        }
        if (array_key_exists('on_duty', $data) && $data['on_duty'] !== null && $data['on_duty'] !== '') {
            $out['on_duty'] = (int)$data['on_duty'] === 1 ? 1 : 0;
        }
        if (array_key_exists('status', $data) && $data['status'] !== '') {
            $out['status'] = (int)$data['status'] === 0 ? 0 : 1;
        }

        // 仓管必须有仓（新增/或编辑成仓管时校验）
        if (($out['staff_type'] ?? '') === 'warehouse'
            && (int)($out['warehouse_id'] ?? 0) <= 0
            && (string)($out['warehouse_name'] ?? '') === '') {
            if (!$partial || array_key_exists('staff_type', $out)) {
                throw LogisticsException::of(OpsStaffError::STAFF_WAREHOUSE_REQUIRED, '');
            }
        }

        return $out;
    }

    /** 工号生成：C/W + 6 位（基于当前最大 staff_id，冲突再 +1；并发冲突由唯一键兜底） */
    private function genStaffNo(string $staffType): string
    {
        $prefix = $staffType === 'warehouse' ? 'W' : 'C';
        return $this->repo->nextStaffNo($prefix);
    }

    private function mustFind(int $staffId): array
    {
        $row = $staffId > 0 ? $this->repo->find($staffId) : null;
        if (!is_array($row) || (int)($row['is_del'] ?? 0) === 1) {
            throw LogisticsException::of(OpsStaffError::STAFF_NOT_FOUND, '');
        }
        return $row;
    }

    private function str($value, int $max): string
    {
        $s = trim((string)$value);
        if ($s === '') {
            return '';
        }
        return function_exists('mb_substr') ? mb_substr($s, 0, $max, 'UTF-8') : substr($s, 0, $max);
    }
}
