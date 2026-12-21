<?php
// +----------------------------------------------------------------------
// | 每食达 · 权限安全 P0（2026-12-15）：权限/账号/菜单变更审计
// | 写入 eb_msd_operation_log（module=perm，action=role_*/admin_*/menu_*，after_json=before/after）
// | 审计写入失败不阻断主流程（与 OperationLogRepository 约定一致）。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use app\common\repositories\meishida\OperationLogRepository;

class PermAuditService
{
    public const MODULE = 'perm';

    /**
     * @param string $action 动作：role_create/role_update/role_status/role_delete/admin_create/admin_update/admin_password/admin_status/admin_delete/admin_profile_update/admin_self_password/menu_create/menu_update/menu_delete
     * @param int $targetId 目标对象 ID（role_id / admin_id / menu_id）
     * @param string $remark 摘要（不含明文口令/敏感凭据）
     * @param array $before 变更前快照（可选）
     * @param array $after 变更后快照（可选）
     */
    public function record(string $action, int $targetId = 0, string $remark = '', array $before = [], array $after = []): void
    {
        try {
            $request = app('request');
            $admin = $request->adminInfo();
            $adminId = (int)$request->adminId();
            $account = '';
            if ($admin) {
                $account = (string)($admin['account'] ?? '');
            }
            $payload = null;
            if ($before || $after) {
                $payload = ['before' => $before, 'after' => $after];
            }
            app()->make(OperationLogRepository::class)->record(
                $adminId,
                $account,
                self::MODULE,
                $action,
                $targetId,
                $remark,
                $payload
            );
        } catch (\Throwable $e) {
            // 留痕失败不阻断权限管理主流程
        }
    }
}
