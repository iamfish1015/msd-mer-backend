<?php
// +----------------------------------------------------------------------
// | 每食达 V5.9 · 商户自建配送员审批服务
// | 状态：**未部署**
// | 状态机（唯一合法路径）：
// |   pending --approve--> approved --(平台停用)--> status=0
// |   pending --reject---> rejected --(商户撤销后重提)--> 新 pending
// | 红线：
// |   ① 只有 owner_type=merchant_self 的记录需要审批（平台建的 own/partner 直接 approved）；
// |   ② 审批是不可逆的人事动作 → 必写审计日志（OpsStaffAuditLog）；
// |   ③ 驳回必须填原因，原因是商户能看到的话术（写 audit_remark，不回显审批人姓名）；
// |   ④ 审批通过 ≠ 立即可派单：还要 status=1 + on_duty=1 + 健康证未过期（见派单服务）。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\ops;

use app\common\repositories\meishida\OpsStaffRepository;
use app\common\services\meishida\logistics\LogisticsException;

class OpsStaffAuditService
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

    /**
     * 审批
     * @param array  $ctx     平台身份
     * @param int    $staffId 人员ID
     * @param int    $approve 1=通过 0=驳回
     * @param string $remark  意见（驳回必填）
     */
    public function audit(array $ctx, int $staffId, int $approve, string $remark = ''): array
    {
        $this->schema->assertReady();
        $row = $staffId > 0 ? $this->repo->find($staffId) : null;
        if (!is_array($row) || (int)($row['is_del'] ?? 0) === 1) {
            throw LogisticsException::of(OpsStaffError::STAFF_NOT_FOUND, '');
        }
        if ((string)($row['owner_type'] ?? '') !== 'merchant_self') {
            throw LogisticsException::of(
                OpsStaffError::AUDIT_STATE_CONFLICT,
                '平台自有/合作方人员无需审批，直接可派单'
            );
        }
        if ((string)($row['audit_status'] ?? '') !== 'pending') {
            throw LogisticsException::of(OpsStaffError::AUDIT_STATE_CONFLICT, '');
        }
        $remark = trim($remark);
        if ($approve === 0 && $remark === '') {
            throw LogisticsException::of(OpsStaffError::AUDIT_REMARK_REQUIRED, '');
        }
        if ($remark !== '') {
            $remark = function_exists('mb_substr') ? mb_substr($remark, 0, 255, 'UTF-8') : substr($remark, 0, 255);
        }

        $patch = [
            'audit_status' => $approve === 1 ? 'approved' : 'rejected',
            'audit_admin_id' => (int)($ctx['admin_id'] ?? 0),
            'audit_time' => date('Y-m-d H:i:s'),
            'audit_remark' => $remark,
        ];
        // 驳回时把「待审」的人一并下线，避免半生效
        if ($approve !== 1) {
            $patch['on_duty'] = 0;
        }
        $this->repo->updateById($staffId, $patch);
        $after = $this->repo->find($staffId) ?: [];
        $this->log->write($ctx, $approve === 1 ? 'audit_approve' : 'audit_reject', $staffId, $row, $after);

        $this->notify->notify($approve === 1 ? 'audit_approve' : 'audit_reject', $after, [
            'remark' => $remark,
        ]);

        return [
            'staff_id' => $staffId,
            'audit_status' => $patch['audit_status'],
            'audit_status_text' => OpsStaffData::AUDIT_STATUS[$patch['audit_status']] ?? '',
            'staff' => OpsStaffData::row($after, true),
            'effective' => $approve === 1
                ? '已生效：可在派单里选到（还需在岗 + 健康证未过期）'
                : '未生效：商户可修改后重新提交',
        ];
    }

    /** 待审批数量（平台待办角标；也用于列表页 Tab 上的红点） */
    public function pendingCount(): int
    {
        if (!$this->schema->ready()) {
            return 0;
        }
        return $this->repo->countPendingAll();
    }
}
