<?php
// +----------------------------------------------------------------------
// | 每食达 · 分润两线「角色账号绑定」服务（平台端 · fix wave 1 · W1-G）
// ----------------------------------------------------------------------
// 用途：平台给账号分配分润角色（工厂/经销商/服务商/团长/分销员…），
//       写入 eb_meishida_role_binding（mer_id=0 全平台绑定，status=1，is_del=0）。
// 消费方：
//   GET  /v6/api/profit/role-account/role-types  → 启用的分润角色（排除 platform / merchant）
//   GET  /v6/api/profit/role-account/list        → 绑定列表（手机号打码）
//   GET  /v6/api/profit/role-account/candidates  → 搜账号（手机号/昵称/uid，打码）
//   POST /v6/api/profit/role-account/save        → {role_key, uid}
//   POST /v6/api/profit/role-account/remove      → {id} 解绑（软删：status=0, is_del=1）
// 保存后 ProfitAssignRepository::searchCandidates(role_key) 立即能搜到该账号
// （候选搜索按 eb_meishida_role_binding 精确 role_key + status=1 + is_del=0 + 有效期内）。
// 审计：profit.role_account.save / profit.role_account.remove（V6WriteSupport::audit，must=true）。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use app\common\services\v6\V6Support;
use app\common\services\v6write\V6WriteSupport;
use think\exception\ValidateException;
use think\facade\Db;

class ProfitRoleAccountService
{
    const T_BIND = 'meishida_role_binding';
    const T_ROLE = 'meishida_profit_role_type';
    const T_USER = 'user';

    /** 不作为分润对象分配的角色（平台内部账 / 商户留存段） */
    const EXCLUDED = ['platform', 'merchant'];

    // ==================================================================
    // 读
    // ==================================================================

    /** 启用的分润角色（排除 platform / merchant） [{role_key, role_name}] */
    public function roleTypes(): array
    {
        $rows = Db::name(self::T_ROLE)->where('status', 1)
            ->whereNotIn('role_key', self::EXCLUDED)
            ->order('sort asc, role_type_id asc')
            ->field('role_key,role_name')->select()->toArray();
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'role_key' => (string)$r['role_key'],
                'role_name' => (string)$r['role_name'],
            ];
        }
        return $out;
    }

    /** 绑定列表：{list:[{id,role_key,role_name,uid,name,phone_masked,mer_id,status,effective_from,effective_to}], total, page, pageSize} */
    public function lst(array $filters, int $page, int $pageSize): array
    {
        $page = max(1, $page);
        $pageSize = max(1, min(100, $pageSize));
        $roleKey = trim((string)($filters['role_key'] ?? ''));
        $keyword = trim((string)($filters['keyword'] ?? ''));

        $q = Db::name(self::T_BIND)->alias('b')
            ->leftJoin('user u', 'u.uid = b.uid')
            ->where('b.is_del', 0);
        if ($roleKey !== '') {
            $q->where('b.role_key', $roleKey);
        }
        if ($keyword !== '') {
            $like = '%' . addcslashes($keyword, '%_\\') . '%';
            $isDigits = ctype_digit($keyword);
            $q->where(function ($w) use ($keyword, $like, $isDigits) {
                $w->where('u.phone', $keyword)
                    ->whereOr('u.phone', 'like', $like)
                    ->whereOr('u.nickname', 'like', $like)
                    ->whereOr('u.real_name', 'like', $like)
                    ->whereOr('b.name', 'like', $like);
                if ($isDigits) {
                    $w->whereOr('b.uid', (int)$keyword);
                }
            });
        }
        $total = (int)(clone $q)->count();
        $rows = $q->field('b.*,u.nickname,u.real_name,u.phone')->order('b.id desc')
            ->page($page, $pageSize)->select()->toArray();

        $roleNames = $this->roleNameMap();
        $now = time();
        $list = [];
        foreach ($rows as $r) {
            $uid = (int)$r['uid'];
            $rk = (string)$r['role_key'];
            $name = trim((string)($r['name'] ?? ''));
            if ($name === '') {
                $name = $this->displayName($uid, $r);
            }
            // S3-N3（fix wave 2 · E1）：status_text 结合有效期（与 hasRoleBinding / activeRoleKeys 同口径）
            $statusText = '停用';
            if ((int)$r['status'] === 1) {
                $fromTs = !empty($r['effective_from']) ? strtotime((string)$r['effective_from']) : false;
                $toTs = !empty($r['effective_to']) ? strtotime((string)$r['effective_to']) : false;
                if ($toTs !== false && $toTs <= $now) {
                    $statusText = '已过期';
                } elseif ($fromTs !== false && $fromTs > $now) {
                    $statusText = '未生效';
                } else {
                    $statusText = '启用';
                }
            }
            $list[] = [
                'id' => (int)$r['id'],
                'role_key' => $rk,
                'role_name' => (string)($roleNames[$rk] ?? $rk),
                'uid' => $uid,
                'name' => $name,
                'phone_masked' => V6Support::maskPhone((string)($r['phone'] ?? '')),
                'mer_id' => (int)$r['mer_id'],
                'status' => (int)$r['status'],
                'status_text' => $statusText,
                'effective_from' => $r['effective_from'] ?? null,
                'effective_to' => $r['effective_to'] ?? null,
                'source' => (string)($r['source'] ?? ''),
                'create_time' => $r['create_time'] ?? null,
            ];
        }
        return [
            'list' => $list,
            'total' => $total,
            'page' => $page,
            'pageSize' => $pageSize,
        ];
    }

    /** 搜账号（手机号精确/片段、昵称、真实姓名、uid 精确） [{uid, name, phone_masked}]；只回打码手机号 */
    public function candidates(string $keyword, int $limit = 20): array
    {
        $keyword = trim($keyword);
        if ($keyword === '') {
            return [];
        }
        $limit = max(1, min(50, $limit));
        $like = '%' . addcslashes($keyword, '%_\\') . '%';
        $isDigits = ctype_digit($keyword);
        // S3-N3（fix wave 2 · E1）：不足 3 位时——非数字直接返回空（避免枚举昵称/姓名）；
        // 纯数字仅按 uid 精确命中（不按手机号/昵称片段枚举；如「18」= uid 18）。
        if (mb_strlen($keyword) < 3) {
            if (!$isDigits) {
                return [];
            }
            $rows = Db::name(self::T_USER)->where('uid', (int)$keyword)
                ->field('uid,nickname,real_name,phone')->limit(1)->select()->toArray();
        } else {
            $q = Db::name(self::T_USER)->where(function ($w) use ($keyword, $like, $isDigits) {
                $w->where('phone', $keyword)
                    ->whereOr('phone', 'like', $like)
                    ->whereOr('nickname', 'like', $like)
                    ->whereOr('real_name', 'like', $like);
                if ($isDigits) {
                    $w->whereOr('uid', (int)$keyword);
                }
            });
            $rows = $q->field('uid,nickname,real_name,phone')->order('uid asc')->limit($limit)->select()->toArray();
        }
        $out = [];
        foreach ($rows as $r) {
            $uid = (int)$r['uid'];
            $out[] = [
                'uid' => $uid,
                'name' => $this->displayName($uid, $r),
                'phone_masked' => V6Support::maskPhone((string)($r['phone'] ?? '')),
            ];
        }
        return $out;
    }

    // ==================================================================
    // 写
    // ==================================================================

    /**
     * 给账号绑定全平台角色（mer_id=0）。
     * 同 role_key + uid 已生效 → ValidateException（400「已存在」）；
     * 同 role_key + uid 存在但已停用/软删（唯一键仍占用）→ 复活该行（status=1,is_del=0）不新建。
     */
    public function save(string $roleKey, int $uid, array $operator): array
    {
        $roleKey = trim($roleKey);
        $role = $this->roleRow($roleKey);
        if (!$role) {
            throw new ValidateException('角色不存在或已停用');
        }
        if ($uid <= 0) {
            throw new ValidateException('缺少账号 uid');
        }
        $user = Db::name(self::T_USER)->where('uid', $uid)->field('uid,nickname,real_name,phone')->find();
        if (!$user) {
            throw new ValidateException('账号不存在，请确认 uid 是否正确');
        }
        $name = $this->displayName($uid, $user);
        $now = date('Y-m-d H:i:s');

        return Db::transaction(function () use ($roleKey, $role, $uid, $name, $now, $operator) {
            $exist = Db::name(self::T_BIND)->where('role_key', $roleKey)->where('mer_id', 0)
                ->where('uid', $uid)->find();
            if ($exist) {
                if ((int)$exist['status'] === 1 && (int)$exist['is_del'] === 0) {
                    throw new ValidateException('该账号已绑定「' . $role['role_name'] . '」角色，请勿重复添加');
                }
                $before = $this->snapshot($exist);
                $patch = [
                    'name' => $name,
                    'status' => 1,
                    'is_del' => 0,
                    'source' => 'manual',
                    'effective_from' => null,
                    'effective_to' => null,
                    'update_time' => $now,
                ];
                Db::name(self::T_BIND)->where('id', (int)$exist['id'])->update($patch);
                $after = $this->snapshot(array_merge($exist, $patch));
                $id = (int)$exist['id'];
                $this->writeAudit('save', $id, $uid, $roleKey, $before, $after, $operator, '恢复角色账号绑定：' . $role['role_name']);
                return [
                    'id' => $id,
                    'role_key' => $roleKey,
                    'role_name' => (string)$role['role_name'],
                    'uid' => $uid,
                    'name' => $name,
                    'created' => false,
                    'restored' => true,
                ];
            }

            $row = [
                'role_key' => $roleKey,
                'uid' => $uid,
                'mer_id' => 0,
                'name' => $name,
                'source' => 'manual',
                'status' => 1,
                'is_del' => 0,
                'create_time' => $now,
                'update_time' => $now,
            ];
            // S3-N4（fix wave 2 · E1）：并发同键 → 唯一键冲突（uk_role_mer_uid）捕获为 400 可读提示（不再 500）
            try {
                $id = (int)Db::name(self::T_BIND)->insertGetId($row);
            } catch (\Throwable $e) {
                if (\app\common\repositories\meishida\ProfitLineRules::isDuplicateKey($e)) {
                    throw new ValidateException('该账号已绑定「' . $role['role_name'] . '」角色，请勿重复添加');
                }
                throw $e;
            }
            $this->writeAudit('save', $id, $uid, $roleKey, [], $this->snapshot($row), $operator, '新增角色账号绑定：' . $role['role_name']);
            return [
                'id' => $id,
                'role_key' => $roleKey,
                'role_name' => (string)$role['role_name'],
                'uid' => $uid,
                'name' => $name,
                'created' => true,
                'restored' => false,
            ];
        });
    }

    /** 解绑（软删：status=0, is_del=1）。仅全平台绑定（mer_id=0）可在此解绑。 */
    public function remove(int $id, array $operator): array
    {
        if ($id <= 0) {
            throw new ValidateException('缺少绑定 ID');
        }
        return Db::transaction(function () use ($id, $operator) {
            $row = Db::name(self::T_BIND)->where('id', $id)->find();
            if (!$row || (int)$row['is_del'] === 1) {
                throw new ValidateException('角色绑定不存在或已解绑');
            }
            if ((int)$row['mer_id'] > 0) {
                throw new ValidateException('商户级角色绑定请在商户端维护，平台仅可解绑全平台绑定（mer_id=0）');
            }
            if ((int)$row['status'] === 0) {
                throw new ValidateException('该角色绑定已停用');
            }
            $before = $this->snapshot($row);
            $now = date('Y-m-d H:i:s');
            $patch = ['status' => 0, 'is_del' => 1, 'update_time' => $now];
            Db::name(self::T_BIND)->where('id', $id)->update($patch);
            $after = $this->snapshot(array_merge($row, $patch));
            $roleKey = (string)$row['role_key'];
            $this->writeAudit('remove', $id, (int)$row['uid'], $roleKey, $before, $after, $operator, '解绑角色账号：' . $roleKey);
            return [
                'id' => $id,
                'role_key' => $roleKey,
                'uid' => (int)$row['uid'],
                'removed' => true,
            ];
        });
    }

    // ==================================================================
    // 内部
    // ==================================================================

    private function roleRow(string $roleKey): ?array
    {
        if ($roleKey === '' || in_array($roleKey, self::EXCLUDED, true)) {
            return null;
        }
        $row = Db::name(self::T_ROLE)->where('role_key', $roleKey)->where('status', 1)
            ->field('role_key,role_name')->find();
        return $row ?: null;
    }

    /** @return array<string,string> role_key => role_name */
    private function roleNameMap(): array
    {
        try {
            $rows = Db::name(self::T_ROLE)->field('role_key,role_name')->select()->toArray();
            $map = [];
            foreach ($rows as $r) {
                $map[(string)$r['role_key']] = (string)$r['role_name'];
            }
            return $map;
        } catch (\Throwable $e) {
            return [];
        }
    }

    private function displayName(int $uid, array $user): string
    {
        $real = trim((string)($user['real_name'] ?? ''));
        if ($real !== '') {
            return V6WriteSupport::cut($real, 64);
        }
        $nick = trim((string)($user['nickname'] ?? ''));
        if ($nick !== '') {
            return V6WriteSupport::cut($nick, 64);
        }
        return '用户' . $uid;
    }

    private function snapshot(array $r): array
    {
        return [
            'id' => (int)($r['id'] ?? 0),
            'role_key' => (string)($r['role_key'] ?? ''),
            'uid' => (int)($r['uid'] ?? 0),
            'mer_id' => (int)($r['mer_id'] ?? 0),
            'name' => (string)($r['name'] ?? ''),
            'source' => (string)($r['source'] ?? ''),
            'status' => (int)($r['status'] ?? 0),
            'is_del' => (int)($r['is_del'] ?? 0),
        ];
    }

    private function writeAudit(
        string $action,
        int $id,
        int $uid,
        string $roleKey,
        array $before,
        array $after,
        array $operator,
        string $remark
    ): void {
        $rm = V6WriteSupport::requestMeta();
        $opt = [
            'source' => AuditCodes::SRC_PLATFORM,
            'operator' => $operator,
            'result' => AuditCodes::RESULT_OK,
            'ip' => $rm['ip'],
            'ua' => $rm['ua'],
            'request_id' => $rm['request_id'],
        ];
        V6WriteSupport::audit(
            'profit.role_account.' . $action,
            [
                'target' => ['type' => 'meishida_role_binding', 'id' => $id, 'sn' => 'RB' . $id],
                'before' => $before,
                'after' => $after,
                'merchant_id' => 0,
                'module' => 'role_account',
                'action' => $action,
                'remark' => V6WriteSupport::cut($remark . '（role_key=' . $roleKey . '，uid=' . $uid . '）', 255),
            ],
            $opt,
            ['domain' => 'profit', 'module' => 'role_account', 'action' => $action],
            true
        );
    }
}
