<?php
// +----------------------------------------------------------------------
// | 每食达 · 分润两线「分润设置」仓储（新表 eb_meishida_profit_assign）
// ----------------------------------------------------------------------
// 表：eb_meishida_profit_assign（Task 1 已建）
//   status: 0 待扫码 / 1 待审核 / 2 生效 / 3 已驳回 / 4 已停用
//   source: merchant | platform
//   bind_mode: search 搜号选人 | scan 扫码绑定 | auto 自动归因
//   pending_action: '' | update（待审核的新比例在 pending_ratio）| stop（待审核停用）
// 口径（Ruling 1，Task 4 直接消费）：
//   effectiveForMerchant(int $merId) 只取 status=2 且 ratio>0 的行；
//   pending_action 为 update / stop 的行仍按「当前 ratio」生效（新比例/停用要等审核通过）。
// 纪律：
//   1) 本类不做业务校验（校验与文案在 ProfitAssignService），只做数据读写；
//   2) 不返回完整手机号（候选列表只回打码手机号）；
//   3) 时间统一用 PHP date()（Asia/Shanghai），不依赖 DB 会话时区。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use app\common\services\v6\V6Support;
use think\facade\Db;

class ProfitAssignRepository
{
    /** 表名（Db::name 自动补 eb_ 前缀） */
    public const T_ASSIGN = 'meishida_profit_assign';
    public const T_ROLE = 'meishida_profit_role_type';
    public const T_BIND = 'meishida_role_binding';
    public const T_USER = 'user';
    public const T_MERCHANT = 'merchant';

    /** 状态 */
    public const ST_PENDING_SCAN = 0;
    public const ST_PENDING_AUDIT = 1;
    public const ST_EFFECTIVE = 2;
    public const ST_REJECTED = 3;
    public const ST_STOPPED = 4;

    /** 来源 */
    public const SOURCE_MERCHANT = 'merchant';
    public const SOURCE_PLATFORM = 'platform';

    /** 选定方式 */
    public const MODE_SEARCH = 'search';
    public const MODE_SCAN = 'scan';
    public const MODE_AUTO = 'auto';

    /** 待审核动作 */
    public const PENDING_UPDATE = 'update';
    public const PENDING_STOP = 'stop';

    /** 扫码绑定码有效期（小时） */
    public const SCAN_TTL_HOURS = 24;

    /** 同一商户分润设置合计上限（%）——与 ProfitAssignRules::MAX_ASSIGN_RATE 一致 */
    public const MAX_RATE = 50.0;

    /** 不计入分润设置的角色（平台/商户自身） */
    public const EXCLUDED_ROLES = ['platform', 'merchant'];

    // ==================================================================
    // 单行读写
    // ==================================================================

    public function find(int $id, bool $forUpdate = false): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $q = Db::name(self::T_ASSIGN)->where('id', $id);
        if ($forUpdate) {
            $q->lock(true);
        }
        $row = $q->find();
        return $row ?: null;
    }

    public function findByScanCode(string $code, bool $forUpdate = false): ?array
    {
        $code = trim($code);
        if ($code === '') {
            return null;
        }
        $q = Db::name(self::T_ASSIGN)->where('scan_code', $code);
        if ($forUpdate) {
            $q->lock(true);
        }
        $row = $q->find();
        return $row ?: null;
    }

    public function scanCodeExists(string $code): bool
    {
        if ($code === '') {
            return false;
        }
        return Db::name(self::T_ASSIGN)->where('scan_code', $code)->count() > 0;
    }

    public function insert(array $row): int
    {
        return (int)Db::name(self::T_ASSIGN)->insertGetId($row);
    }

    public function updateRow(int $id, array $patch): int
    {
        if ($id <= 0 || empty($patch)) {
            return 0;
        }
        return (int)Db::name(self::T_ASSIGN)->where('id', $id)->update($patch);
    }

    /**
     * 锁住商户行（同一商户的分润设置写操作串行化，防并发超 50%）
     * 必须在 Db::transaction 内调用。
     */
    public function lockMerchant(int $merId): void
    {
        Db::name(self::T_MERCHANT)->where('mer_id', $merId)->lock(true)->value('mer_id');
    }

    // ==================================================================
    // 结算读取（Ruling 1）
    // ==================================================================

    /**
     * 商户生效中的分润设置（供结算引擎消费；Task 4 直接调用）。
     * 只取 status=2 且 ratio>0；pending_action=update/stop 的行仍按当前 ratio 生效。
     *
     * @return array<int,array{id:int,role_key:string,target_uid:int,bind_mode:string,ratio:float}>
     */
    public function effectiveForMerchant(int $merId): array
    {
        if ($merId <= 0) {
            return [];
        }
        $rows = Db::name(self::T_ASSIGN)
            ->where('mer_id', $merId)
            ->where('status', self::ST_EFFECTIVE)
            ->where('ratio', '>', 0)
            ->field('id,role_key,target_uid,bind_mode,ratio')
            ->order('id', 'asc')
            ->select()->toArray();
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'id' => (int)$r['id'],
                'role_key' => (string)$r['role_key'],
                'target_uid' => (int)$r['target_uid'],
                'bind_mode' => (string)$r['bind_mode'],
                'ratio' => (float)$r['ratio'],
            ];
        }
        return $out;
    }

    // ==================================================================
    // 额度（committed）
    // ==================================================================

    /**
     * 商户已占用额度（%）：排除 $excludeId 自身。
     *   status=2 生效行 → 始终按「当前生效 ratio」计入（未审核通过的 pending update/stop 不释放额度，
     *                     直到平台审核通过：update 通过后 ratio 变新值、stop 通过后 status=4 才释放）
     *   status=1（待审核）→ 用 ratio
     *   status=0（待扫码）→ 仅未过期（scan_expired_at 为空或 > now）时计入；过期行不再占额度（读时惰性排除，不改 status）
     *   status=3/4（已驳回/已停用）→ 不计
     * 整数分运算，返回两位小数 float。
     */
    public function committed(int $merId, int $excludeId = 0): float
    {
        if ($merId <= 0) {
            return 0.0;
        }
        $q = Db::name(self::T_ASSIGN)
            ->where('mer_id', $merId)
            ->whereIn('status', [self::ST_PENDING_SCAN, self::ST_PENDING_AUDIT, self::ST_EFFECTIVE]);
        if ($excludeId > 0) {
            $q->where('id', '<>', $excludeId);
        }
        $rows = $q->field('status,ratio,scan_expired_at')->select()->toArray();
        $now = time();
        $cents = 0;
        foreach ($rows as $r) {
            $status = (int)$r['status'];
            if ($status === self::ST_PENDING_SCAN) {
                $exp = $r['scan_expired_at'] !== null ? trim((string)$r['scan_expired_at']) : '';
                if ($exp !== '') {
                    $ts = strtotime($exp);
                    if ($ts !== false && $ts < $now) {
                        continue; // 过期待扫码行不再占额度
                    }
                }
            }
            $cents += (int)round((float)$r['ratio'] * 100);
        }
        return round($cents / 100, 2);
    }

    // ==================================================================
    // 角色 / 角色归属 / 候选搜索
    // ==================================================================

    /** 启用角色（排除 platform / merchant），按 sort 升序 */
    public function roleTypes(): array
    {
        $rows = Db::name(self::T_ROLE)
            ->where('status', 1)
            ->whereNotIn('role_key', self::EXCLUDED_ROLES)
            ->field('role_key,role_name')
            ->order('sort', 'asc')
            ->order('role_type_id', 'asc')
            ->select()->toArray();
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'role_key' => (string)$r['role_key'],
                'role_name' => (string)$r['role_name'],
            ];
        }
        return $out;
    }

    /** 单个启用角色（排除 platform / merchant）；未启用/不存在返回 null */
    public function roleType(string $roleKey): ?array
    {
        $roleKey = trim($roleKey);
        if ($roleKey === '' || in_array($roleKey, self::EXCLUDED_ROLES, true)) {
            return null;
        }
        $row = Db::name(self::T_ROLE)
            ->where('role_key', $roleKey)
            ->where('status', 1)
            ->field('role_key,role_name')
            ->find();
        if (!$row) {
            return null;
        }
        return [
            'role_key' => (string)$row['role_key'],
            'role_name' => (string)$row['role_name'],
        ];
    }

    /**
     * 角色键别名（2026-12-27 Fix wave 1 Bundle D）：
     * 团长申请审核通过后 role_binding 落库的是 leader_l1 / leader_l2（见 RoleApplyRepository::audit），
     * 而角色下拉 / 分润设置传入的是 leader → 查候选与校验绑定时 leader 需要兼容 leader_l1 / leader_l2。
     * 其它角色原样返回；返回的候选行 role_key 仍是请求值。
     *
     * @return string[]
     */
    private function roleKeyAliases(string $roleKey): array
    {
        $roleKey = trim($roleKey);
        if ($roleKey === 'leader') {
            return ['leader', 'leader_l1', 'leader_l2'];
        }
        return [$roleKey];
    }

    /**
     * 账号是否拥有该角色的有效绑定：
     * eb_meishida_role_binding：role_key + uid，status=1 且 is_del=0，在有效期内（effective_from/to 可为空）；
     * 不限商户（mer_id=0 平台级或任意商户级均可）。
     */
    public function hasRoleBinding(int $uid, string $roleKey, ?string $now = null): bool
    {
        if ($uid <= 0 || trim($roleKey) === '') {
            return false;
        }
        $now = $now ?: date('Y-m-d H:i:s');
        $count = Db::name(self::T_BIND)
            ->whereIn('role_key', $this->roleKeyAliases($roleKey))
            ->where('uid', $uid)
            ->where('status', 1)
            ->where('is_del', 0)
            ->where(function ($w) use ($now) {
                $w->whereNull('effective_from')->whereOr('effective_from', '<=', $now);
            })
            ->where(function ($w) use ($now) {
                $w->whereNull('effective_to')->whereOr('effective_to', '>=', $now);
            })
            ->count();
        return $count > 0;
    }

    /**
     * 候选对象搜索：只列拥有该角色有效绑定的账号；关键词匹配手机号（精确 / 片段）、昵称、uid 精确。
     * 只返回打码手机号（V6Support::maskPhone），绝不返回完整手机号。
     *
     * @return array<int,array{uid:int,name:string,phone_masked:string,role_key:string}>
     */
    public function searchCandidates(string $roleKey, string $keyword, int $limit): array
    {
        $now = date('Y-m-d H:i:s');
        $q = Db::name(self::T_BIND)->alias('b')
            ->join('user u', 'u.uid = b.uid')
            ->whereIn('b.role_key', $this->roleKeyAliases($roleKey))
            ->where('b.status', 1)
            ->where('b.is_del', 0)
            ->where(function ($w) use ($now) {
                $w->whereNull('b.effective_from')->whereOr('b.effective_from', '<=', $now);
            })
            ->where(function ($w) use ($now) {
                $w->whereNull('b.effective_to')->whereOr('b.effective_to', '>=', $now);
            });

        $keyword = trim($keyword);
        if ($keyword !== '') {
            $like = '%' . addcslashes($keyword, '%_\\') . '%';
            $isUid = ctype_digit($keyword);
            $q->where(function ($w) use ($keyword, $like, $isUid) {
                $w->where('u.phone', $keyword)
                    ->whereOr('u.phone', 'like', $like)
                    ->whereOr('u.nickname', 'like', $like);
                if ($isUid) {
                    $w->whereOr('u.uid', (int)$keyword);
                }
            });
        }

        $rows = $q->field('u.uid AS uid,u.nickname AS nickname,u.phone AS phone')
            ->group(['u.uid', 'u.nickname', 'u.phone'])
            ->order('u.uid', 'asc')
            ->limit($limit)
            ->select()->toArray();

        $out = [];
        foreach ($rows as $r) {
            $uid = (int)$r['uid'];
            $name = trim((string)($r['nickname'] ?? ''));
            if ($name === '') {
                $name = '用户' . $uid;
            }
            $out[] = [
                'uid' => $uid,
                'name' => $name,
                'phone_masked' => V6Support::maskPhone((string)($r['phone'] ?? '')),
                'role_key' => $roleKey,
            ];
        }
        return $out;
    }

    /** 用户基础信息（昵称 / 手机号；仅供服务层生成 target_name / phone_masked） */
    public function userInfo(int $uid): ?array
    {
        if ($uid <= 0) {
            return null;
        }
        $row = Db::name(self::T_USER)->where('uid', $uid)->field('uid,nickname,phone')->find();
        if (!$row) {
            return null;
        }
        return [
            'uid' => (int)$row['uid'],
            'nickname' => trim((string)($row['nickname'] ?? '')),
            'phone' => (string)($row['phone'] ?? ''),
        ];
    }

    // ==================================================================
    // 查重 / 商户信息
    // ==================================================================

    /** 同一商户同角色同对象是否已有进行中/生效的设置（target_uid>0 时才查） */
    public function duplicateExists(int $merId, string $roleKey, int $targetUid, int $excludeId = 0): bool
    {
        if ($targetUid <= 0) {
            return false;
        }
        $q = Db::name(self::T_ASSIGN)
            ->where('mer_id', $merId)
            ->where('role_key', $roleKey)
            ->where('target_uid', $targetUid)
            ->whereIn('status', [self::ST_PENDING_SCAN, self::ST_PENDING_AUDIT, self::ST_EFFECTIVE]);
        if ($excludeId > 0) {
            $q->where('id', '<>', $excludeId);
        }
        return $q->count() > 0;
    }

    /**
     * 同商户 + 同 role_key 的「非终态行冲突」检查（fix wave 1 W1-B）：
     *   · 已有行与新行 target_uid 相同（含两条待扫码 target_uid=0）；
     *   · 任一方是 auto 自动归因（target_uid=0 不指向具体对象，与同角色任何设置互斥）；
     * 只查 status ∈ {0,1,2}（待扫码/待审核/生效），已驳回/已停用不算。
     */
    public function roleConflictExists(int $merId, string $roleKey, int $targetUid, string $bindMode, int $excludeId = 0): bool
    {
        if ($merId <= 0 || trim($roleKey) === '') {
            return false;
        }
        $q = Db::name(self::T_ASSIGN)
            ->where('mer_id', $merId)
            ->where('role_key', $roleKey)
            ->whereIn('status', [self::ST_PENDING_SCAN, self::ST_PENDING_AUDIT, self::ST_EFFECTIVE]);
        if ($excludeId > 0) {
            $q->where('id', '<>', $excludeId);
        }
        if ($bindMode !== self::MODE_AUTO) {
            $q->where(function ($w) use ($targetUid) {
                $w->where('target_uid', $targetUid)->whereOr('bind_mode', self::MODE_AUTO);
            });
        }
        return $q->count() > 0;
    }

    public function merchantInfo(int $merId): ?array
    {
        if ($merId <= 0) {
            return null;
        }
        $row = Db::name(self::T_MERCHANT)
            ->where('mer_id', $merId)
            ->field('mer_id,mer_name,real_name,status,is_del')
            ->find();
        if (!$row) {
            return null;
        }
        $name = trim((string)($row['mer_name'] ?? ''));
        if ($name === '') {
            $name = trim((string)($row['real_name'] ?? ''));
        }
        return [
            'mer_id' => (int)$row['mer_id'],
            'mer_name' => $name,
            'status' => (int)$row['status'],
            'is_del' => (int)$row['is_del'],
        ];
    }

    // ==================================================================
    // 列表
    // ==================================================================

    /** 商户端：本店全部分润设置（新→旧） */
    public function merchantRows(int $merId): array
    {
        if ($merId <= 0) {
            return [];
        }
        return Db::name(self::T_ASSIGN)
            ->where('mer_id', $merId)
            ->order('id', 'desc')
            ->select()->toArray();
    }

    /** 平台端：分页列表（带商户名）；filters: status（''|0..4|'pending'）、mer_id */
    public function platformList(array $filters, int $page, int $pageSize): array
    {
        $total = (int)$this->platformBaseQuery($filters)->count();
        $rows = $this->platformBaseQuery($filters)
            ->field('a.*,m.mer_name AS mer_name,m.real_name AS mer_real_name')
            ->order('a.id', 'desc')
            ->page($page, $pageSize)
            ->select()->toArray();
        return ['list' => $rows, 'total' => $total];
    }

    /** 待审核数：status=1 的新建/修改待审 + status=2 且 pending_action<>''（改比例/停用待审） */
    public function pendingCount(): int
    {
        return (int)Db::name(self::T_ASSIGN)
            ->where(function ($w) {
                $w->where('status', self::ST_PENDING_AUDIT)
                    ->whereOr(function ($w2) {
                        $w2->where('status', self::ST_EFFECTIVE)->where('pending_action', '<>', '');
                    });
            })
            ->count();
    }

    /** 各状态计数（平台列表汇总用） */
    public function statusCounts(): array
    {
        $out = [
            'pending_scan' => 0,
            'pending_audit' => 0,
            'effective' => 0,
            'rejected' => 0,
            'stopped' => 0,
            'total' => 0,
        ];
        $rows = Db::name(self::T_ASSIGN)
            ->field('status, COUNT(*) AS c')
            ->group('status')
            ->select()->toArray();
        foreach ($rows as $r) {
            $s = (int)$r['status'];
            $c = (int)$r['c'];
            $out['total'] += $c;
            if ($s === self::ST_PENDING_SCAN) {
                $out['pending_scan'] = $c;
            } elseif ($s === self::ST_PENDING_AUDIT) {
                $out['pending_audit'] = $c;
            } elseif ($s === self::ST_EFFECTIVE) {
                $out['effective'] = $c;
            } elseif ($s === self::ST_REJECTED) {
                $out['rejected'] = $c;
            } elseif ($s === self::ST_STOPPED) {
                $out['stopped'] = $c;
            }
        }
        return $out;
    }

    // ==================================================================
    // 内部
    // ==================================================================

    private function platformBaseQuery(array $filters)
    {
        $q = Db::name(self::T_ASSIGN)->alias('a')
            ->leftJoin('merchant m', 'm.mer_id = a.mer_id');

        $merId = (int)($filters['mer_id'] ?? 0);
        if ($merId > 0) {
            $q->where('a.mer_id', $merId);
        }

        $status = $filters['status'] ?? '';
        if ($status === 'pending') {
            $q->where(function ($w) {
                $w->where('a.status', self::ST_PENDING_AUDIT)
                    ->whereOr(function ($w2) {
                        $w2->where('a.status', self::ST_EFFECTIVE)->where('a.pending_action', '<>', '');
                    });
            });
        } elseif ($status !== '' && $status !== null && is_numeric($status)) {
            $s = (int)$status;
            if ($s >= 0 && $s <= 4) {
                $q->where('a.status', $s);
            }
        }
        return $q;
    }
}
