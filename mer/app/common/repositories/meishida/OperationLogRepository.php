<?php
// +----------------------------------------------------------------------
// | 每食达二开：后台操作日志（D-581 P2-A）
// | 只记录二开后台上动作；写失败不影响业务
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\facade\Db;

class OperationLogRepository
{
    const TABLE = 'msd_operation_log';

    public function record(int $adminId, string $account, string $module, string $action,
                           int $targetId = 0, string $remark = '', $after = null): void
    {
        try {
            Db::name(self::TABLE)->insert([
                'admin_id' => $adminId,
                'admin_account' => mb_substr($account, 0, 32),
                'module' => mb_substr($module, 0, 32),
                'action' => mb_substr($action, 0, 32),
                'target_id' => $targetId,
                'remark' => mb_substr($remark, 0, 255),
                'after_json' => $after === null ? '' : json_encode($after, JSON_UNESCAPED_UNICODE),
                'ip' => (string)app('request')->ip(),
                'create_time' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            // 留痕失败不阻断业务
        }
    }

    public function lst(array $params): array
    {
        $page = max(1, (int)($params['page'] ?? 1));
        $limit = min(100, max(1, (int)($params['limit'] ?? 20)));
        $query = Db::name(self::TABLE);
        if (!empty($params['module'])) $query->where('module', (string)$params['module']);
        if (!empty($params['action'])) $query->where('action', (string)$params['action']);
        if (!empty($params['keyword'])) {
            $kw = (string)$params['keyword'];
            $query->where(function ($q) use ($kw) {
                $q->whereLike('remark', '%' . $kw . '%')
                    ->whereOr('admin_account', 'like', '%' . $kw . '%');
            });
        }
        if (!empty($params['start_time'])) $query->where('create_time', '>=', $params['start_time']);
        if (!empty($params['end_time'])) $query->where('create_time', '<=', $params['end_time']);
        $count = (int)$query->count();
        $list = $query->order('log_id DESC')->page($page, $limit)->select()->toArray();
        return ['count' => $count, 'list' => $list];
    }

    public function modules(): array
    {
        return Db::name(self::TABLE)->distinct(true)->column('module');
    }
}
