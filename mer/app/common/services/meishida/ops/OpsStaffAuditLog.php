<?php
// +----------------------------------------------------------------------
// | 每食达 V5.9 · 人员台账操作留痕（统一入口）
// | 状态：**未部署**
// | 为什么单独一个类：
// |   审批/停用/派单/绑定微信都是「人管人」的动作，必须可追溯（谁在什么时候把谁的什么改了）。
// |   P0 只写应用日志（think\Log，结构化一行一个 JSON），不动任何存量日志表；
// |   P1 若要进库审计，再加 eb_meishida_ops_staff_log（DDL 待批，**不猜表名**）。
// | 安全：日志里不写手机号明文、不写身份证、不写 PIN/凭据。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\ops;

use think\facade\Log;

class OpsStaffAuditLog
{
    /** 允许的 action（写死枚举，防止日志里混入任意字符串） */
    const ACTIONS = [
        'create' => '新增',
        'update' => '编辑',
        'status' => '启停',
        'audit_approve' => '审批通过',
        'audit_reject' => '审批驳回',
        'bind_wechat' => '绑定微信',
        'shift' => '排班',
        'dispatch' => '派单',
        'apply' => '商户提申请',
        'cancel' => '商户撤销',
    ];

    /**
     * @param array  $ctx     操作者上下文（平台：admin_id/account；商户：mer_id/merchant_admin_id）
     * @param string $action  ACTIONS 的键
     * @param int    $staffId 被操作人员
     * @param array  $before  变更前（只取必要字段）
     * @param array  $after   变更后
     */
    public function write(array $ctx, string $action, int $staffId, array $before = [], array $after = []): void
    {
        if (!isset(self::ACTIONS[$action])) {
            $action = 'update';
        }
        $line = [
            'ts' => date('Y-m-d H:i:s'),
            'scope' => (string)($ctx['scope'] ?? 'platform'),
            'operator' => (string)($ctx['scope'] ?? 'platform') === 'merchant'
                ? ('mer#mer_id=' . (int)($ctx['mer_id'] ?? 0) . ';admin=' . (int)($ctx['merchant_admin_id'] ?? 0))
                : ('admin=' . (int)($ctx['admin_id'] ?? 0) . ';account=' . (string)($ctx['account'] ?? '')),
            'action' => $action,
            'action_text' => self::ACTIONS[$action],
            'staff_id' => $staffId,
            'before' => $this->pick($before),
            'after' => $this->pick($after),
        ];
        try {
            Log::info('[v59-ops-staff] ' . json_encode($line, JSON_UNESCAPED_UNICODE));
        } catch (\Throwable $e) {
            // 日志失败不影响业务主流程（但也不静默吞掉：再试一次朴素写）
            try {
                error_log('[v59-ops-staff] ' . json_encode($line, JSON_UNESCAPED_UNICODE));
            } catch (\Throwable $ignore) {
            }
        }
    }

    /** 只留可审计且不敏感的字段 */
    private function pick(array $row): array
    {
        $allow = ['staff_no', 'staff_type', 'owner_type', 'mer_id', 'partner_name',
            'warehouse_name', 'shift', 'on_duty', 'status', 'audit_status',
            'audit_admin_id', 'uid', 'operator_id'];
        $out = [];
        foreach ($allow as $k) {
            if (array_key_exists($k, $row)) {
                $out[$k] = $row[$k];
            }
        }
        return $out;
    }
}
