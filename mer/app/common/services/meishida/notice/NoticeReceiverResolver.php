<?php
// +----------------------------------------------------------------------
// | 每食达二开：通知收件人解析器（P0 · 1.0.267）
// | 支持接收人规则（事件字典 receivers JSON）：
// |   {"type":"user","path":"uid"}                    买家/商户本人（eb_user.uid）
// |   {"type":"merchant_admins","path":"mer_id"}      商户管理员（staff role=1, is_del=0）
// |   {"type":"platform_roles","roles":[21],"include_super":false}  平台运营（eb_system_admin）
// |   {"type":"admin","path":"admin_id"}             指定管理员（测试/定向）
// | 去重：receiver_type+uid；排除动作发起人（ctx.actor_uid / actor_admin_id），
// |       除非 ctx.allow_self=true（例如「提交成功」回执发给申请人本人）。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\notice;

use think\facade\Db;

class NoticeReceiverResolver
{
    /**
     * @return array<int,array{type:string,uid:int,mer_id:int,account:string}>
     */
    public function resolve(array $event, array $ctx): array
    {
        $rules = $event['receivers_arr'] ?? [];
        if (!is_array($rules) || !$rules) return [];

        $out = [];
        foreach ($rules as $rule) {
            if (!is_array($rule)) continue;
            $type = (string)($rule['type'] ?? '');
            if ($type === 'user') {
                $path = (string)($rule['path'] ?? 'uid');
                $uid = (int)($ctx[$path] ?? 0);
                if ($uid > 0) $this->add($out, 'user', $uid, (int)($ctx['mer_id'] ?? 0), '');
            } elseif ($type === 'merchant_admins') {
                $path = (string)($rule['path'] ?? 'mer_id');
                $merId = (int)($ctx[$path] ?? 0);
                if ($merId <= 0) continue;
                $uids = $this->merchantAdminUids($merId, !empty($rule['include_operation']));
                foreach ($uids as $uid) $this->add($out, 'user', (int)$uid, $merId, '');
            } elseif ($type === 'platform_roles') {
                $roles = array_map('intval', (array)($rule['roles'] ?? []));
                $admins = $this->platformAdmins($roles, !empty($rule['include_super']));
                foreach ($admins as $a) {
                    $this->add($out, 'platform', (int)$a['admin_id'], 0, (string)($a['account'] ?? ''));
                }
            } elseif ($type === 'admin') {
                $path = (string)($rule['path'] ?? 'admin_id');
                $aid = (int)($ctx[$path] ?? 0);
                if ($aid > 0) $this->add($out, 'platform', $aid, 0, '');
            }
        }

        // 排除动作发起人（除非显式 allow_self）
        if (empty($ctx['allow_self'])) {
            $actorUid = (int)($ctx['actor_uid'] ?? 0);
            $actorAdminId = (int)($ctx['actor_admin_id'] ?? 0);
            foreach ($out as $k => $r) {
                if ($actorUid > 0 && $r['type'] === 'user' && $r['uid'] === $actorUid) unset($out[$k]);
                if ($actorAdminId > 0 && $r['type'] === 'platform' && $r['uid'] === $actorAdminId) unset($out[$k]);
            }
        }
        return array_values($out);
    }

    /** 商户管理员 uid（默认仅 role=1，不含操作员；P1 可按事件 include_operation） */
    public function merchantAdminUids(int $merId, bool $includeOperation = false): array
    {
        if ($merId <= 0) return [];
        try {
            $q = Db::name('meishida_merchant_staff')->where('mer_id', $merId)->where('is_del', 0);
            if ($includeOperation) {
                $q->whereIn('role', [1, 2]);
            } else {
                $q->where('role', 1);
            }
            return array_values(array_unique(array_map('intval', $q->column('uid'))));
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** 平台运营：eb_system_admin.status=1 且 roles 命中（或 level=0 超管可选） */
    public function platformAdmins(array $roles, bool $includeSuper = false): array
    {
        $roles = array_values(array_filter(array_map('intval', $roles), static function ($r) {
            return $r > 0;
        }));
        $conds = [];
        foreach ($roles as $r) $conds[] = 'FIND_IN_SET(' . $r . ', roles)';
        if ($includeSuper) $conds[] = 'level = 0';
        if (!$conds) return [];
        try {
            return Db::name('system_admin')
                ->where('status', 1)
                ->where('is_del', 0)
                ->whereRaw(implode(' OR ', $conds))
                ->field('admin_id,account')
                ->order('admin_id asc')
                ->select()->toArray();
        } catch (\Throwable $e) {
            return [];
        }
    }

    protected function add(array &$out, string $type, int $uid, int $merId, string $account): void
    {
        if ($uid <= 0) return;
        $key = $type . ':' . $uid;
        if (isset($out[$key])) {
            if ($merId > 0 && (int)$out[$key]['mer_id'] <= 0) $out[$key]['mer_id'] = $merId;
            return;
        }
        $out[$key] = ['type' => $type, 'uid' => $uid, 'mer_id' => $merId, 'account' => $account];
    }
}
