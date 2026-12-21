<?php
// +----------------------------------------------------------------------
// | V5.15 · 批量操作留痕（未部署）
// | 只写既有 eb_operate_log，不新增业务表；写失败不影响主流程（best-effort）。
// | type：平台=1，商户=2（与既有后台操作日志约定一致）。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\v5todo;

class BatchAuditLog
{
    /**
     * @param array{scope?:string,mer_id?:int,operator_id?:int,operator_name?:string} $ctx
     */
    public static function record(DbExecutor $db, array $ctx, string $action, int $targetId, string $title, array $detail = []): void
    {
        try {
            $scope = (string)($ctx['scope'] ?? 'platform');
            $isMerchant = $scope === 'merchant';
            $db->exec(
                'INSERT INTO eb_operate_log (mer_id, title, relevance_id, relevance_title, relevance_type, type, category, action, operator_role_id, operator_role_nickname, operator_uid, operator_nickname, mark) '
                . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    (int)($ctx['mer_id'] ?? 0),
                    mb_substr($title, 0, 255),
                    $targetId,
                    mb_substr($title, 0, 255),
                    'batch_job',
                    $isMerchant ? '2' : '1',
                    'batch',
                    $action,
                    0,
                    '',
                    (string)($ctx['operator_id'] ?? '0'),
                    mb_substr((string)($ctx['operator_name'] ?? 'system'), 0, 255),
                    mb_substr(json_encode($detail, JSON_UNESCAPED_UNICODE), 0, 2000),
                ]
            );
        } catch (\Throwable $e) {
            // 留痕失败不阻断批量执行
        }
    }
}
