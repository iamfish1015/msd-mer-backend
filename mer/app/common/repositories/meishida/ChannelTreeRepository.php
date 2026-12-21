<?php
// +----------------------------------------------------------------------
// | 每食达 P1：渠道组织树（T3 归因唯一来源收敛 / 双读过渡）
// | 表：eb_meishida_channel_tree
// | 开关：profit.channel_tree_read（0=读旧 role_binding 链路，默认；1=渠道树优先、未命中回落旧数据源）
// |
// | ⚠️ 合规硬约束（施工单 G1 / 验收 V-C6）：
// |   parent_subject_type / parent_subject_id 仅供组织管理与后台展示，
// |   禁止在归因或金额计算中读取；本仓储的 resolve* 方法一律不 SELECT parent_* 字段，
// |   引擎（T4）也不得读取，从数据结构上让「逐级抽成」无法实现。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Db;

class ChannelTreeRepository
{
    const TABLE = 'meishida_channel_tree';
    const ROLE_TYPE_TABLE = 'meishida_profit_role_type';

    /** 归因双读开关（0=旧链路，1=渠道树优先） */
    const SWITCH_KEY = 'profit.channel_tree_read';

    /** 归因只允许读取这些字段（不含 parent_*，合规硬约束） */
    const RESOLVE_FIELDS = 'id,role_key,subject_type,subject_id,mer_id,region_code,region_level,region_name,subject_ratio_cap,effective_from,effective_to,status';

    const SOURCES = ['manual', 'apply', 'import', 'migrate'];
    const SUBJECT_TYPES = ['user', 'merchant', 'company'];

    /** 团长类角色（全平台绑定时需按辖区唯一命中，防跨店错归属） */
    const LEADER_ROLES = ['leader', 'leader_l1', 'leader_l2'];
    /** 分销员类角色（订单归因兜底） */
    const SALESMAN_ROLES = ['salesman', 'distributor'];

    // ==================================================================
    // 开关
    // ==================================================================

    public function enabled(): bool
    {
        try {
            $repo = app()->make(MeishidaCommissionConfigRepository::class);
            $row = $repo->get(self::SWITCH_KEY);
            if (!$row) return false;
            return (int)$row['value'] === 1 && (int)($row['status'] ?? 1) === 1;
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function switchState(): array
    {
        return [
            'switch_key' => self::SWITCH_KEY,
            'enabled' => $this->enabled(),
            'read_mode' => $this->enabled() ? 'channel_tree_first' : 'legacy_role_binding',
        ];
    }

    // ==================================================================
    // 后台管理（树 / 新增 / 停用；页面在 T8）
    // ==================================================================

    /** 渠道树列表（展示查询；parent_* 仅展示，不参与计算） */
    public function listAll(array $where = []): array
    {
        $query = Db::name(self::TABLE)->where('is_del', 0);
        if (!empty($where['role_key'])) $query->where('role_key', (string)$where['role_key']);
        if (isset($where['mer_id']) && $where['mer_id'] !== '') $query->where('mer_id', (int)$where['mer_id']);
        if (isset($where['status']) && $where['status'] !== '') $query->where('status', (int)$where['status']);
        if (!empty($where['keyword'])) {
            $kw = (string)$where['keyword'];
            $query->where(function ($q) use ($kw) {
                $q->whereLike('subject_id', '%' . $kw . '%')->whereOr('region_name', 'like', '%' . $kw . '%');
            });
        }
        $list = $query->order('role_key asc, mer_id asc, id asc')->select()->toArray();
        $roleNames = $this->roleNameMap();
        $merNames = $this->merchantNameMap(array_column($list, 'mer_id'));
        foreach ($list as &$row) {
            $row['role_name'] = $roleNames[(string)$row['role_key']] ?? $row['role_key'];
            $row['mer_name'] = (int)$row['mer_id'] > 0 ? ($merNames[(int)$row['mer_id']] ?? '') : '全平台';
            // 仅展示用：管理上级（禁止作为金额计算依据）
            $row['parent_name'] = $row['parent_subject_id'] !== ''
                ? ($row['parent_subject_type'] . ':' . $row['parent_subject_id']) : '';
            $row['in_channel'] = $this->isInClaim($row);
        }
        unset($row);
        return ['count' => count($list), 'list' => $list, 'switch' => $this->switchState()];
    }

    public function save(array $data, int $operatorId = 0, string $operatorName = ''): array
    {
        $roleKey = trim((string)($data['role_key'] ?? ''));
        $subjectType = (string)($data['subject_type'] ?? 'user');
        $subjectId = trim((string)($data['subject_id'] ?? ''));
        $merId = max(0, (int)($data['mer_id'] ?? 0));
        $reason = trim((string)($data['reason'] ?? ''));

        $roleType = Db::name(self::ROLE_TYPE_TABLE)->where('role_key', $roleKey)->find();
        if (!$roleType) throw new ValidateException('角色类型不存在：' . $roleKey);
        if ((int)$roleType['status'] !== 1) throw new ValidateException('角色类型「' . $roleType['role_name'] . '」已停用');
        if (!in_array($subjectType, self::SUBJECT_TYPES, true)) throw new ValidateException('主体类型无效（user/merchant/company）');
        if ($subjectId === '') throw new ValidateException('主体ID必填');
        if ($subjectType === 'user') {
            if (!ctype_digit($subjectId)) throw new ValidateException('主体ID必须为 uid');
            if (!Db::name('user')->where('uid', (int)$subjectId)->count()) throw new ValidateException('用户不存在：' . $subjectId);
        }
        if ($merId > 0 && !Db::name('merchant')->where('mer_id', $merId)->where('is_del', 0)->count()) {
            throw new ValidateException('商户不存在：' . $merId);
        }
        if ($reason === '') throw new ValidateException('渠道绑定变更必须填写原因（审计要求）');
        $regionCode = trim((string)($data['region_code'] ?? ''));
        $regionLevel = (string)($data['region_level'] ?? '');
        if ($regionLevel !== '' && !in_array($regionLevel, ['province', 'city', 'district'], true)) {
            throw new ValidateException('辖区级别无效（province/city/district）');
        }
        $effectiveFrom = $this->normalizeTime($data['effective_from'] ?? null);
        $effectiveTo = $this->normalizeTime($data['effective_to'] ?? null);
        if ($effectiveFrom && $effectiveTo && strtotime($effectiveTo) <= strtotime($effectiveFrom)) {
            throw new ValidateException('生效结束时间必须晚于生效开始时间');
        }
        $cap = (float)($data['subject_ratio_cap'] ?? 100);
        if ($cap < 0 || $cap > 100) throw new ValidateException('该主体可谈上限需在 0–100% 之间');
        $parentType = trim((string)($data['parent_subject_type'] ?? ''));
        $parentId = trim((string)($data['parent_subject_id'] ?? ''));
        $remark = mb_substr(trim((string)($data['remark'] ?? '')), 0, 255);
        $now = date('Y-m-d H:i:s');

        // 唯一键 (subject_type,subject_id,role_key,mer_id) 不含 is_del：软删行仍占用唯一键，命中则复活/更新
        $existing = Db::name(self::TABLE)->where('subject_type', $subjectType)->where('subject_id', $subjectId)
            ->where('role_key', $roleKey)->where('mer_id', $merId)->find();
        $row = [
            'role_key' => $roleKey,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'parent_subject_type' => mb_substr($parentType, 0, 16),
            'parent_subject_id' => mb_substr($parentId, 0, 64),
            'mer_id' => $merId,
            'region_code' => mb_substr($regionCode, 0, 16),
            'region_level' => $regionLevel,
            'region_name' => mb_substr(trim((string)($data['region_name'] ?? '')), 0, 64),
            'subject_ratio_cap' => number_format($cap, 4, '.', ''),
            'effective_from' => $effectiveFrom,
            'effective_to' => $effectiveTo,
            'status' => 1,
            'source' => in_array((string)($data['source'] ?? 'manual'), self::SOURCES, true) ? (string)$data['source'] : 'manual',
            'operator_id' => $operatorId,
            'remark' => $remark,
            'is_del' => 0,
            'update_time' => $now,
        ];
        if ($existing) {
            $id = (int)$existing['id'];
            Db::name(self::TABLE)->where('id', $id)->update($row);
            $action = 'update';
        } else {
            $row['create_time'] = $now;
            $id = (int)Db::name(self::TABLE)->insertGetId($row);
            $action = 'create';
        }
        app()->make(ProfitRuleChangeRepository::class)->record(
            'channel', $id, $action, $existing ?: null, array_merge(['id' => $id], $row),
            $operatorId, $operatorName, $reason
        );
        return ['id' => $id, 'action' => $action, 'in_channel' => (bool)$existing];
    }

    public function disable(int $id, int $operatorId = 0, string $operatorName = '', string $reason = ''): array
    {
        $row = Db::name(self::TABLE)->where('id', $id)->where('is_del', 0)->find();
        if (!$row) throw new ValidateException('渠道绑定不存在');
        if ($reason === '') throw new ValidateException('停用渠道绑定必须填写原因（审计要求）');
        $now = date('Y-m-d H:i:s');
        Db::name(self::TABLE)->where('id', $id)->update(['status' => 0, 'update_time' => $now]);
        app()->make(ProfitRuleChangeRepository::class)->record(
            'channel', $id, 'disable', $row, array_merge($row, ['status' => 0, 'update_time' => $now]),
            $operatorId, $operatorName, $reason
        );
        return ['id' => $id, 'status' => 0];
    }

    // ==================================================================
    // 归因解析（双读新通道）
    // ⚠️ 只读 RESOLVE_FIELDS（不含 parent_*）；不得在此加入上级递归/逐级抽成逻辑
    // ==================================================================

    /**
     * 订单收益人解析（渠道树口径，与旧 RoleBindingRepository::resolveUidForOrder 对齐）
     * 命中顺序：① 商户级绑定（mer_id=订单商户）→ ② 全平台绑定（mer_id=0，团长按辖区唯一命中/其它唯一绑定）
     * 未命中返回 uid=0，由调用方回落旧数据源（双读过渡期）。
     */
    public function resolveUidForOrder(string $roleKey, array $order, string $merCity = ''): array
    {
        $merId = (int)($order['mer_id'] ?? 0);
        if ($roleKey === '') return ['uid' => 0, 'source' => 'none', 'reason' => '角色为空'];
        $now = date('Y-m-d H:i:s');

        // ① 商户级绑定：订单商户与该绑定商户一致即为强归属
        if ($merId > 0) {
            $row = $this->resolveQuery($roleKey, $merId, $now)->order('id desc')->find();
            if ($row) {
                return ['uid' => (int)$row['subject_id'], 'source' => 'channel_tree', 'reason' => '渠道树商户级绑定#' . $row['id']];
            }
        }

        // ② 全平台绑定（mer_id=0）
        $rows = $this->resolveQuery($roleKey, 0, $now)->field('id,subject_id,region_name')->order('id desc')->select()->toArray();
        if (!$rows) return ['uid' => 0, 'source' => 'none', 'reason' => '渠道树未绑定'];
        if (in_array($roleKey, self::LEADER_ROLES, true)) {
            $rows = array_map(function ($row) {
                return ['uid' => (int)$row['subject_id'], 'region_name' => (string)($row['region_name'] ?? '')];
            }, $rows);
            $unique = array_values(array_unique(array_filter(array_column($rows, 'uid'))));
            if (count($unique) === 1) {
                return ['uid' => (int)$unique[0], 'source' => 'channel_tree', 'reason' => '渠道树全平台唯一绑定'];
            }
            // 团长：按辖区唯一命中（与旧口径一致：多命中/零命中=待归属）
            $city = trim($merCity);
            if ($city === '') return ['uid' => 0, 'source' => 'none', 'reason' => '订单商户城市缺失且存在多个全平台团长绑定，待人工归属'];
            $matched = [];
            foreach ($rows as $row) {
                if (RoleBindingRepository::regionMatchesCity((string)$row['region_name'], [$city])) $matched[(int)$row['uid']] = true;
            }
            $matchedUids = array_keys($matched);
            if (count($matchedUids) === 1) {
                return ['uid' => (int)$matchedUids[0], 'source' => 'channel_tree', 'reason' => '渠道树辖区唯一命中'];
            }
            return ['uid' => 0, 'source' => 'none', 'reason' => $matchedUids ? '渠道树多个团长辖区覆盖同一商户（归属歧义），待人工归属' : '渠道树无团长辖区覆盖订单商户城市，待人工归属'];
        }
        $distinct = array_values(array_unique(array_map('intval', array_column($rows, 'subject_id'))));
        if (count($distinct) === 1) {
            return ['uid' => (int)$distinct[0], 'source' => 'channel_tree', 'reason' => '渠道树全平台唯一绑定#' . $rows[0]['id']];
        }
        return ['uid' => 0, 'source' => 'none', 'reason' => '渠道树存在多个全平台绑定（归属歧义），待人工归属'];
    }

    /**
     * 分销员归因兜底（渠道树口径，与旧 RoleBindingRepository::resolveSalesmanUid 对齐）
     * 商户级优先，回落全平台（mer_id=0，分销员申请的「全平台」通道）
     */
    public function resolveSalesmanUid(int $merId): int
    {
        $now = date('Y-m-d H:i:s');
        $row = $this->resolveQueryRoles(self::SALESMAN_ROLES, $merId, $now)->order('id desc')->find();
        if (!$row && $merId > 0) {
            $row = $this->resolveQueryRoles(self::SALESMAN_ROLES, 0, $now)->order('id desc')->find();
        }
        return $row ? (int)$row['subject_id'] : 0;
    }

    /** 单角色归因查询（只读 RESOLVE_FIELDS，禁止 parent_*） */
    private function resolveQuery(string $roleKey, int $merId, string $now)
    {
        return Db::name(self::TABLE)
            ->where('role_key', $roleKey)
            ->where('mer_id', $merId)
            ->where('status', 1)
            ->where('is_del', 0)
            ->where(function ($q) use ($now) {
                $q->whereNull('effective_from')->whereOr('effective_from', '<=', $now);
            })
            ->where(function ($q) use ($now) {
                $q->whereNull('effective_to')->whereOr('effective_to', '>', $now);
            });
    }

    private function resolveQueryRoles(array $roleKeys, int $merId, string $now)
    {
        return Db::name(self::TABLE)
            ->whereIn('role_key', $roleKeys)
            ->where('mer_id', $merId)
            ->where('status', 1)
            ->where('is_del', 0)
            ->where(function ($q) use ($now) {
                $q->whereNull('effective_from')->whereOr('effective_from', '<=', $now);
            })
            ->where(function ($q) use ($now) {
                $q->whereNull('effective_to')->whereOr('effective_to', '>', $now);
            });
    }

    /**
     * 归因调试/对拍：返回某角色在某商户上下文下的树内解析明细（不含 parent_*）
     * 仅用于对比工具与后台展示，不参与金额计算
     */
    public function debugResolve(string $roleKey, int $merId, string $merCity = ''): array
    {
        return $this->resolveUidForOrder($roleKey, ['mer_id' => $merId], $merCity);
    }

    // ==================================================================
    // 内部工具
    // ==================================================================

    private function roleNameMap(): array
    {
        try {
            return Db::name(self::ROLE_TYPE_TABLE)->column('role_name', 'role_key');
        } catch (\Throwable $e) {
            return [];
        }
    }

    private function merchantNameMap(array $merIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $merIds))));
        if (!$ids) return [];
        return Db::name('merchant')->whereIn('mer_id', $ids)->column('mer_name', 'mer_id');
    }

    private function isInClaim(array $row): bool
    {
        return (int)($row['status'] ?? 0) === 1 && (int)($row['is_del'] ?? 0) === 0;
    }

    private function normalizeTime($value)
    {
        if ($value === null) return null;
        $value = trim((string)$value);
        if ($value === '' || $value === '0000-00-00 00:00:00' || $value === '0000-00-00') return null;
        $ts = strtotime($value);
        if ($ts === false) throw new ValidateException('时间格式错误：' . $value);
        return date('Y-m-d H:i:s', $ts);
    }
}
