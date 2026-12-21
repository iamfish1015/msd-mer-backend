<?php
// +----------------------------------------------------------------------
// | 每食达 V5.9 · 排班服务（班次 / 在岗 / 停用联动）
// | 状态：**未部署**
// | 规则：
// |   ① 只有 status=1（启用）的人可以 on_duty=1；停用的人不能「在岗」；
// |   ② 班次只允许 morning/noon/night（与 B3 双班 08:00/13:00 对齐，night 为预留）；
// |   ③ 排班是高频动作但不改人事档案 → 只更新 shift/on_duty 两列，其余字段不动；
// |   ④ 每次排班都留痕（谁在什么时候把谁排到哪一班）。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\ops;

use app\common\repositories\meishida\OpsStaffRepository;
use app\common\services\meishida\logistics\LogisticsException;

class OpsStaffShiftService
{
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

    /**
     * 保存排班
     * @param array $ctx 平台身份
     * @param array $data staff_id / shift / on_duty
     */
    public function save(array $ctx, array $data): array
    {
        $this->schema->assertReady();
        $staffId = (int)($data['staff_id'] ?? 0);
        $row = $staffId > 0 ? $this->repo->find($staffId) : null;
        if (!is_array($row) || (int)($row['is_del'] ?? 0) === 1) {
            throw LogisticsException::of(OpsStaffError::STAFF_NOT_FOUND, '');
        }
        if ((int)($row['status'] ?? 1) !== 1 && (int)($data['on_duty'] ?? 0) === 1) {
            throw LogisticsException::of(OpsStaffError::STAFF_DISABLED, '已停用的人员不能设为在岗');
        }

        $patch = [];
        if (array_key_exists('shift', $data) && (string)$data['shift'] !== '') {
            $patch['shift'] = OpsStaffData::assertEnum((string)$data['shift'], OpsStaffData::SHIFTS, OpsStaffError::SHIFT_INVALID);
        }
        if (array_key_exists('on_duty', $data) && $data['on_duty'] !== null && $data['on_duty'] !== '') {
            $patch['on_duty'] = (int)$data['on_duty'] === 1 ? 1 : 0;
        }
        if (!$patch) {
            throw LogisticsException::of(OpsStaffError::SHIFT_INVALID, '没有需要保存的排班字段');
        }

        $this->repo->updateById($staffId, $patch);
        $after = $this->repo->find($staffId) ?: [];
        $this->log->write($ctx, 'shift', $staffId, $row, $after);

        return [
            'staff_id' => $staffId,
            'shift' => (string)($after['shift'] ?? ''),
            'shift_text' => OpsStaffData::SHIFTS[(string)($after['shift'] ?? '')] ?? '',
            'on_duty' => (int)($after['on_duty'] ?? 0),
            'on_duty_text' => (int)($after['on_duty'] ?? 0) === 1 ? '在岗' : '休息',
            'staff' => OpsStaffData::row($after, true),
        ];
    }
}
