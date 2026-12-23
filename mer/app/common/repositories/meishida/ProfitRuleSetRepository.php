<?php
// +----------------------------------------------------------------------
// | 每食达 P1：分润 v2 规则配置仓储（T2）
// | 范围：角色类型 CRUD / 规则集 CRUD + 版本发布归档 / 规则 + 阶梯 CRUD / 主体合同
// | 审核：L0 直接生效；L1/L2 保存转待审，超管审核后生效（施工单 Q5 A）
// | 开关：msd_profit_v2_enabled（默认 0=关闭；关闭时新接口一律返回「未启用」，旧接口不受影响）
// | 表：eb_meishida_profit_role_type / _profit_rule_set / _profit_rule_v2 / _profit_rule_tier / _profit_rule_change
// | 旧表 eb_meishida_profit_rule(_item) 只读：本仓储不读写（P-1 `_v2` 方案）
// | 校验：V1 段区间 / V2 同 scope 唯一生效版本 / V3 组合上限 / V4 阶梯连续 /
// |       V5 主体存在 / V6 时间窗 / V7 非负 / V8 权限层级 / V9 calc_type 合法
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Db;

class ProfitRuleSetRepository
{
    const ROLE_TYPE_TABLE = 'meishida_profit_role_type';
    const SET_TABLE = 'meishida_profit_rule_set';
    const RULE_TABLE = 'meishida_profit_rule_v2';
    const TIER_TABLE = 'meishida_profit_rule_tier';
    const CHANGE_TABLE = 'meishida_profit_rule_change';

    /** v2 配置开关（0=关闭，默认；关闭时所有新接口返回「未启用」） */
    const SWITCH_KEY = 'msd_profit_v2_enabled';

    const SEGMENTS = ['platform' => '平台段', 'channel' => '渠道段', 'merchant' => '商户段'];
    const SEGMENT_KEYS = ['platform', 'channel', 'merchant'];
    const BIND_MODES = [
        'platform' => '平台',
        'region' => '辖区',
        'channel_tree' => '渠道绑定',
        'invite' => '直接推广归因',
        'merchant_staff' => '商户员工',
    ];
    const LEVELS = ['L0', 'L1', 'L2', 'L3', 'L4'];
    const CALC_TYPES = [
        'fixed_ratio' => '固定比例',
        'tiered' => '阶梯比例',
        'fixed_amount' => '固定金额',
        'tiered_amount' => '阶梯金额',
    ];
    /** P1 引擎只实现 fixed_ratio / fixed_amount；tiered* 允许保存但标「P2 生效」 */
    const P1_CALC_TYPES = ['fixed_ratio', 'fixed_amount'];
    const RULE_SCOPES = ['global', 'subject'];
    const SUBJECT_TYPES = ['role_type', 'segment', 'subject'];
    const VALUE_BASES = ['segment', 'pool'];
    const SET_SCOPE_TYPES = ['platform', 'merchant'];
    const DIM_SCOPE_TYPES = ['platform', 'merchant', 'category', 'sku'];

    const STATUS_DRAFT = 0;
    const STATUS_ACTIVE = 1;
    const STATUS_STOPPED = 2;
    const STATUS_ARCHIVED = 3;
    const SET_STATUS_NAMES = [0 => '草稿', 1 => '生效', 2 => '停用', 3 => '已归档'];
    const AUDIT_STATUS_NAMES = [0 => '待审核', 1 => '审核通过', 2 => '已驳回'];

    /** 规则集生效窗口哨兵值（与 DDL 注释一致：1970-01-01=不设起点，保证 uk_biz 生效） */
    const TIME_SENTINEL = '1970-01-01 00:00:00';

    // ==================================================================
    // 开关与配置
    // ==================================================================

    /** v2 配置能力开关（配置表缺行/异常一律按关闭处理） */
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

    public function assertEnabled(): void
    {
        if (!$this->enabled()) {
            throw new ValidateException('分润 P1 未启用（配置项 ' . self::SWITCH_KEY . '=0），请先由平台超管在参数配置中开启');
        }
    }

    /** 段区间参数（后台可配，缺省回落施工单口径：平台 10–20 默认 20 / 渠道 10–60 默认 30 / 商户保底 10） */
    public function segmentConfig(): array
    {
        $cfg = [
            'platform' => ['min' => 10.0, 'max' => 20.0, 'default' => 20.0],
            'channel' => ['min' => 10.0, 'max' => 60.0, 'default' => 30.0],
            'merchant_floor' => 10.0,
        ];
        try {
            $repo = app()->make(MeishidaCommissionConfigRepository::class);
            $map = [
                'profit.segment_platform_min' => ['platform', 'min'],
                'profit.segment_platform_max' => ['platform', 'max'],
                'profit.segment_platform_default' => ['platform', 'default'],
                'profit.segment_channel_min' => ['channel', 'min'],
                'profit.segment_channel_max' => ['channel', 'max'],
                'profit.segment_channel_default' => ['channel', 'default'],
                'profit.segment_merchant_floor' => ['merchant_floor', null],
            ];
            foreach ($map as $key => $target) {
                $row = $repo->get($key);
                if (!$row || !is_numeric($row['value'])) continue;
                if ($target[1] === null) $cfg[$target[0]] = (float)$row['value'];
                else $cfg[$target[0]][$target[1]] = (float)$row['value'];
            }
        } catch (\Throwable $e) {
            // 配置表异常回落代码口径，不阻断
        }
        return $cfg;
    }

    // ==================================================================
    // 后台初始化：开关 + 身份 + 枚举 + 当前生效版本（页面骨架用）
    // ==================================================================

    public function boot(array $identity = []): array
    {
        $identity = $this->normalizeIdentity($identity);
        $activeSets = [];
        try {
            $rows = Db::name(self::SET_TABLE)->where('status', self::STATUS_ACTIVE)->where('is_del', 0)
                ->field('set_id,set_name,scope_type,scope_id,version,effective_from')->order('set_id desc')->select()->toArray();
            foreach ($rows as $row) {
                $key = $row['scope_type'] . ':' . (int)$row['scope_id'];
                if (!isset($activeSets[$key])) $activeSets[$key] = $row;
            }
        } catch (\Throwable $e) {
            $activeSets = [];
        }
        return [
            'enabled' => $this->enabled(),
            'switch_key' => self::SWITCH_KEY,
            'identity' => [
                'level' => $identity['level'],
                'role_name' => $identity['role_name'] ?? '',
                'need_audit' => (bool)($identity['need_audit'] ?? false),
                'editable_roles' => array_values((array)($identity['editable_roles'] ?? [])),
                'scope' => $identity['scope'] ?? [],
            ],
            'segments' => self::SEGMENTS,
            'segment_config' => $this->segmentConfig(),
            'calc_types' => self::CALC_TYPES,
            'p1_calc_types' => self::P1_CALC_TYPES,
            'bind_modes' => self::BIND_MODES,
            'set_status' => self::SET_STATUS_NAMES,
            'audit_status' => self::AUDIT_STATUS_NAMES,
            'active_sets' => array_values($activeSets),
        ];
    }

    // ==================================================================
    // 角色类型 CRUD（is_system=1 禁删/禁改键；被引用只停用）
    // ==================================================================

    public function roleTypes(array $where = []): array
    {
        $query = Db::name(self::ROLE_TYPE_TABLE);
        if (!empty($where['segment'])) $query->where('segment', (string)$where['segment']);
        if (isset($where['status']) && $where['status'] !== '') $query->where('status', (int)$where['status']);
        if (!empty($where['keyword'])) $query->whereLike('role_name|role_key', '%' . (string)$where['keyword'] . '%');
        $list = $query->order('sort asc, role_type_id asc')->select()->toArray();
        $used = $this->roleTypeReferences();
        foreach ($list as &$row) {
            $row['segment_name'] = self::SEGMENTS[$row['segment']] ?? $row['segment'];
            $row['bind_mode_name'] = self::BIND_MODES[$row['bind_mode']] ?? $row['bind_mode'];
            $row['reference'] = $used[$row['role_key']] ?? ['rule_count' => 0, 'channel_count' => 0, 'in_use' => false];
            $row['deletable'] = !((int)$row['is_system'] === 1) && !$row['reference']['in_use'];
        }
        unset($row);
        return ['count' => count($list), 'list' => $list];
    }

    /** 角色被引用情况：规则明细 + 渠道树（被引用只能停用，不能删） */
    public function roleTypeReferences(): array
    {
        $out = [];
        try {
            $rules = Db::name(self::RULE_TABLE)->where('subject_type', 'role_type')->where('is_del', 0)
                ->field('subject_id, COUNT(*) AS c')->group('subject_id')->select()->toArray();
            foreach ($rules as $row) {
                $key = (string)$row['subject_id'];
                $out[$key] = ['rule_count' => (int)$row['c'], 'channel_count' => 0, 'in_use' => true];
            }
        } catch (\Throwable $e) {
        }
        try {
            $tree = Db::name('meishida_channel_tree')->where('is_del', 0)
                ->field('role_key, COUNT(*) AS c')->group('role_key')->select()->toArray();
            foreach ($tree as $row) {
                $key = (string)$row['role_key'];
                if (!isset($out[$key])) $out[$key] = ['rule_count' => 0, 'channel_count' => 0, 'in_use' => false];
                $out[$key]['channel_count'] = (int)$row['c'];
                $out[$key]['in_use'] = true;
            }
        } catch (\Throwable $e) {
        }
        return $out;
    }

    public function saveRoleType(array $data, int $operatorId = 0, string $operatorName = '', array $identity = []): array
    {
        $this->assertEnabled();
        $identity = $this->normalizeIdentity($identity);
        $this->assertLevel($identity, ['L0'], '角色类型管理仅平台超管（L0）可操作');

        $roleTypeId = (int)($data['role_type_id'] ?? 0);
        $roleKey = strtolower(trim((string)($data['role_key'] ?? '')));
        $roleName = trim((string)($data['role_name'] ?? ''));
        $segment = (string)($data['segment'] ?? '');
        if ($segment === '') $segment = 'channel';
        $bindMode = (string)($data['bind_mode'] ?? '');
        if ($bindMode === '') $bindMode = 'channel_tree';
        $capGroup = trim((string)($data['cap_group'] ?? ''));
        $editableLevelsRaw = (string)($data['editable_levels'] ?? '');
        $editableLevels = $this->normalizeLevels($editableLevelsRaw === '' ? 'L0' : $editableLevelsRaw);
        $levelNo = $this->intOr($data, 'level_no', 9);
        $capRatio = $this->numOr($data, 'cap_ratio', 100, '单角色上限');
        $capGroupRatio = $this->numOr($data, 'cap_group_ratio', 100, '组合上限');
        $status = $this->intOr($data, 'status', 1);
        $sort = $this->intOr($data, 'sort', 0);
        $remark = mb_substr(trim((string)($data['remark'] ?? '')), 0, 255);

        if ($roleKey === '' || !preg_match('/^[a-z][a-z0-9_]{1,31}$/', $roleKey)) {
            throw new ValidateException('角色键 role_key 必须为小写字母开头、仅含小写字母/数字/下划线（2–32 位），保存后不可改');
        }
        if ($roleName === '') throw new ValidateException('角色显示名必填');
        if (mb_strlen($roleName) > 32) throw new ValidateException('角色显示名不能超过 32 字');
        if (!isset(self::SEGMENTS[$segment])) throw new ValidateException('归属段无效（platform/channel/merchant）');
        if (!isset(self::BIND_MODES[$bindMode])) throw new ValidateException('绑定方式无效');
        if ($levelNo < 1 || $levelNo > 9) throw new ValidateException('管理层级需在 1–9 之间');
        if ($capRatio < 0 || $capRatio > 100) throw new ValidateException('单角色上限需在 0–100% 之间（100=不限）');
        if ($capGroupRatio < 0 || $capGroupRatio > 100) throw new ValidateException('组合上限需在 0–100% 之间（100=不限）');
        if ($capGroup !== '' && !preg_match('/^[a-z][a-z0-9_]{0,31}$/', $capGroup)) {
            throw new ValidateException('组合上限组名只能为小写字母/数字/下划线');
        }
        if (!in_array($status, [0, 1], true)) throw new ValidateException('状态只能为 0（停用）/1（启用）');
        if ($segment === 'platform' && $editableLevels !== 'L0') {
            throw new ValidateException('平台段角色的可编辑层级只能是 L0（平台分成比例仅平台超管可设）');
        }

        $existing = null;
        if ($roleTypeId > 0) {
            $existing = Db::name(self::ROLE_TYPE_TABLE)->where('role_type_id', $roleTypeId)->find();
            if (!$existing) throw new ValidateException('角色类型不存在');
            if ((int)$existing['is_system'] === 1) {
                if (strtolower((string)$existing['role_key']) !== $roleKey) {
                    throw new ValidateException('系统内置角色（is_system=1）禁止修改角色键');
                }
                if ((string)$existing['segment'] !== $segment) {
                    throw new ValidateException('系统内置角色（is_system=1）禁止修改归属段');
                }
                if ((int)($data['is_system'] ?? 1) === 0 && (int)$existing['is_system'] === 1) {
                    throw new ValidateException('系统内置角色不能取消内置标记');
                }
            }
        }
        $duplicate = Db::name(self::ROLE_TYPE_TABLE)->where('role_key', $roleKey)
            ->where('role_type_id', '<>', $roleTypeId)->count();
        if ($duplicate) throw new ValidateException('角色键已存在：' . $roleKey);

        $isSystem = $existing ? (int)$existing['is_system'] : (int)($data['is_system'] ?? 0);
        $now = date('Y-m-d H:i:s');
        $row = [
            'role_key' => $roleKey,
            'role_name' => $roleName,
            'segment' => $segment,
            'bind_mode' => $bindMode,
            'level_no' => $levelNo,
            'cap_ratio' => $capRatio,
            'cap_group' => $capGroup,
            'cap_group_ratio' => $capGroupRatio,
            'editable_levels' => $editableLevels,
            'is_system' => $isSystem,
            'status' => $status,
            'sort' => $sort,
            'remark' => $remark,
            'update_time' => $now,
        ];
        $action = $existing ? 'update' : 'create';
        if ($existing) {
            Db::name(self::ROLE_TYPE_TABLE)->where('role_type_id', $roleTypeId)->update($row);
        } else {
            $row['create_time'] = $now;
            $roleTypeId = (int)Db::name(self::ROLE_TYPE_TABLE)->insertGetId($row);
        }
        app()->make(ProfitRuleChangeRepository::class)->record(
            'role_type', $roleTypeId, $action,
            $existing ?: null, array_merge(['role_type_id' => $roleTypeId], $row),
            $operatorId, $operatorName, (string)($data['reason'] ?? ($action === 'create' ? '新增角色类型' : '修改角色类型'))
        );
        return ['role_type_id' => $roleTypeId, 'action' => $action, 'role_type' => $row];
    }

    public function setRoleTypeStatus(int $roleTypeId, int $status, int $operatorId = 0, string $operatorName = '',
                                      array $identity = [], string $reason = ''): array
    {
        $this->assertEnabled();
        $identity = $this->normalizeIdentity($identity);
        $this->assertLevel($identity, ['L0'], '角色类型管理仅平台超管（L0）可操作');
        if (!in_array($status, [0, 1], true)) throw new ValidateException('状态只能为 0（停用）/1（启用）');
        $row = Db::name(self::ROLE_TYPE_TABLE)->where('role_type_id', $roleTypeId)->find();
        if (!$row) throw new ValidateException('角色类型不存在');
        $refs = $this->roleTypeReferences();
        $ref = $refs[(string)$row['role_key']] ?? null;
        if ($status === 0 && $ref && !empty($ref['in_use'])) {
            // 被引用只停用：允许停用，但不允许删除（本接口不提供删除）
            $reason = $reason !== '' ? $reason : '被引用的角色类型仅停用（规则 ' . (int)$ref['rule_count'] . ' 条/渠道绑定 ' . (int)$ref['channel_count'] . ' 条）';
        }
        $now = date('Y-m-d H:i:s');
        Db::name(self::ROLE_TYPE_TABLE)->where('role_type_id', $roleTypeId)->update(['status' => $status, 'update_time' => $now]);
        $after = array_merge($row, ['status' => $status, 'update_time' => $now]);
        app()->make(ProfitRuleChangeRepository::class)->record(
            'role_type', $roleTypeId, $status === 0 ? 'disable' : 'update',
            $row, $after, $operatorId, $operatorName, $reason !== '' ? $reason : ($status === 0 ? '停用角色类型' : '启用角色类型')
        );
        return ['role_type_id' => $roleTypeId, 'status' => $status, 'reference' => $ref];
    }

    // ==================================================================
    // 规则集 CRUD + 发布 / 归档 / 审核（同 scope 单一生效版本）
    // ==================================================================

    public function ruleSets(array $where = [], int $page = 1, int $limit = 20): array
    {
        $page = max(1, $page);
        $limit = min(100, max(1, $limit));
        $query = Db::name(self::SET_TABLE)->where('is_del', 0);
        if (!empty($where['scope_type'])) $query->where('scope_type', (string)$where['scope_type']);
        if (isset($where['scope_id']) && $where['scope_id'] !== '') $query->where('scope_id', (int)$where['scope_id']);
        if (isset($where['status']) && $where['status'] !== '') $query->where('status', (int)$where['status']);
        if (isset($where['audit_status']) && $where['audit_status'] !== '') $query->where('audit_status', (int)$where['audit_status']);
        if (!empty($where['keyword'])) $query->whereLike('set_name', '%' . (string)$where['keyword'] . '%');
        $count = (int)(clone $query)->count();
        $list = $query->order('status asc, set_id desc')->page($page, $limit)->select()->toArray();
        $this->decorateSets($list);
        return ['count' => $count, 'list' => $list];
    }

    public function ruleSetDetail(int $setId): array
    {
        $set = Db::name(self::SET_TABLE)->where('set_id', $setId)->where('is_del', 0)->find();
        if (!$set) throw new ValidateException('规则集不存在');
        $rules = Db::name(self::RULE_TABLE)->where('set_id', $setId)->where('is_del', 0)
            ->order('segment asc, priority asc, rule_id asc')->select()->toArray();
        $roleNames = $this->roleNameMap();
        $tierMap = $this->tierMap(array_column($rules, 'rule_id'));
        foreach ($rules as &$rule) {
            $rule['role_name'] = $roleNames[(string)$rule['subject_id']] ?? '';
            $rule['tiers'] = $tierMap[(int)$rule['rule_id']] ?? [];
            $rule['p1_supported'] = in_array($rule['calc_type'], self::P1_CALC_TYPES, true);
        }
        unset($rule);
        $set['rules'] = $rules;
        $list = [$set];
        $this->decorateSets($list);
        return $list[0];
    }

    public function saveRuleSet(array $data, int $operatorId = 0, string $operatorName = '', array $identity = []): array
    {
        $this->assertEnabled();
        $identity = $this->normalizeIdentity($identity);

        $setId = (int)($data['set_id'] ?? 0);
        $setName = trim((string)($data['set_name'] ?? ''));
        $scopeType = (string)($data['scope_type'] ?? '');
        if ($scopeType === '') $scopeType = 'platform';
        $scopeId = (int)($data['scope_id'] ?? 0);
        $priority = $this->intOr($data, 'priority', $scopeType === 'merchant' ? 10 : 100);
        $effectiveFrom = $this->normalizeTime($data['effective_from'] ?? null);
        $effectiveTo = $this->normalizeTime($data['effective_to'] ?? null);
        $remark = mb_substr(trim((string)($data['remark'] ?? '')), 0, 255);
        $rulesInput = $data['rules'] ?? [];
        if (is_string($rulesInput)) $rulesInput = json_decode($rulesInput, true) ?: [];
        if (!is_array($rulesInput)) throw new ValidateException('规则明细格式错误（rules 需为数组）');
        if ($setName === '') throw new ValidateException('规则集名称必填');
        if (!in_array($scopeType, self::SET_SCOPE_TYPES, true)) throw new ValidateException('适用范围只能为 platform / merchant');
        $this->assertSetScopePermission($identity, $scopeType, $scopeId);
        if ($effectiveFrom && $effectiveTo && strtotime($effectiveTo) <= strtotime($effectiveFrom)) {
            throw new ValidateException('生效结束时间必须晚于生效开始时间');
        }
        if ($scopeType === 'merchant') {
            if ($scopeId <= 0) throw new ValidateException('品牌套用版必须选择品牌');
            if (!Db::name('merchant')->where('mer_id', $scopeId)->where('is_del', 0)->count()) {
                throw new ValidateException('品牌不存在：' . $scopeId);
            }
            if ($scopeId > 0 && (int)($identity['level'] ?? 0) === 0) {
                // L0 不限制
            } elseif (($identity['level'] ?? '') === 'L2') {
                $regionIds = array_map('intval', (array)($identity['region_ids'] ?? []));
                $regionId = (int)Db::name('merchant')->where('mer_id', $scopeId)->value('region_id');
                if (!$regionIds || !in_array($regionId, $regionIds, true)) {
                    throw new ValidateException('品牌（ID:' . $scopeId . '）不在您的区域范围内，无权调整');
                }
            }
        }

        $existing = null;
        if ($setId > 0) {
            $existing = Db::name(self::SET_TABLE)->where('set_id', $setId)->where('is_del', 0)->find();
            if (!$existing) throw new ValidateException('规则集不存在');
            if ((int)$existing['status'] !== self::STATUS_DRAFT) {
                throw new ValidateException('只有草稿状态的规则集可编辑；修改生效版本请新建草稿（复制当前版本）');
            }
            if ((string)$existing['scope_type'] !== $scopeType || (int)$existing['scope_id'] !== $scopeId) {
                throw new ValidateException('草稿的适用范围不可修改');
            }
        }

        $rules = $this->normalizeRuleSetRules($rulesInput, $scopeType, $scopeId, $effectiveFrom, $identity, $setId);
        list($platformSum, $channelSum, $warnings) = $this->validateSegmentBudget($rules);
        $this->validateGroupCaps($rules);

        $needAudit = (bool)($identity['need_audit'] ?? false);
        $now = date('Y-m-d H:i:s');
        $newSetId = Db::transaction(function () use ($existing, $setId, $setName, $scopeType, $scopeId, $priority,
            $effectiveFrom, $effectiveTo, $remark, $rules, $operatorId, $needAudit, $now, $identity, $data) {
            if ($existing) {
                $version = (int)$existing['version'];
                Db::name(self::SET_TABLE)->where('set_id', $setId)->update([
                    'set_name' => $setName,
                    'priority' => $priority,
                    'effective_from' => $effectiveFrom,
                    'effective_to' => $effectiveTo,
                    'audit_status' => $needAudit ? 0 : 1,
                    'audit_remark' => '',
                    'remark' => $remark,
                    'operator_id' => $operatorId,
                    'update_time' => $now,
                ]);
                $this->deleteSetRules($setId);
                $action = 'update';
            } else {
                $version = $this->nextVersion($scopeType, $scopeId);
                $setId = (int)Db::name(self::SET_TABLE)->insertGetId([
                    'set_name' => $setName,
                    'scope_type' => $scopeType,
                    'scope_id' => $scopeId,
                    'version' => $version,
                    'priority' => $priority,
                    'status' => self::STATUS_DRAFT,
                    'audit_status' => $needAudit ? 0 : 1,
                    'audit_remark' => '',
                    'effective_from' => $effectiveFrom,
                    'effective_to' => $effectiveTo,
                    'operator_id' => $operatorId,
                    'remark' => $remark,
                    'is_del' => 0,
                    'create_time' => $now,
                    'update_time' => $now,
                ]);
                $action = 'create';
            }
            $this->insertSetRules($setId, $rules, $effectiveFrom ?: self::TIME_SENTINEL, $operatorId, $now, $needAudit);
            $after = Db::name(self::SET_TABLE)->where('set_id', $setId)->find();
            app()->make(ProfitRuleChangeRepository::class)->record(
                'rule_set', $setId, $action,
                $existing ?: null, $after, $operatorId, (string)($data['operator_name'] ?? ''),
                (string)($data['reason'] ?? ($action === 'create' ? '新建规则集草稿' : '修改规则集草稿'))
            );
            return $setId;
        });

        $detail = $this->ruleSetDetail((int)$newSetId);
        $detail['warnings'] = $warnings;
        $detail['need_audit'] = $needAudit;
        $detail['segment_summary'] = [
            'platform' => $platformSum,
            'channel' => $channelSum,
            'merchant_remain' => round(100 - $platformSum - $channelSum, 2),
        ];
        return $detail;
    }

    /** 发布：L0 直接生效（归档同 scope 旧版本）；L1/L2 转待审，不生效 */
    public function publishRuleSet(int $setId, int $operatorId = 0, string $operatorName = '', array $identity = [], string $reason = ''): array
    {
        $this->assertEnabled();
        $identity = $this->normalizeIdentity($identity);
        $set = Db::name(self::SET_TABLE)->where('set_id', $setId)->where('is_del', 0)->find();
        if (!$set) throw new ValidateException('规则集不存在');
        if ((int)$set['status'] === self::STATUS_ARCHIVED) throw new ValidateException('已归档的规则集不可发布');
        if ((string)$set['scope_type'] === 'platform' && (string)$identity['level'] !== 'L0') {
            throw new ValidateException('平台默认规则集仅平台超管（L0）可发布');
        }
        $needAudit = (bool)($identity['need_audit'] ?? false);
        $now = date('Y-m-d H:i:s');

        if ($needAudit) {
            // L1/L2：发布=提交审核，不改变当前生效版本（V-B2「未审不生效」）
            Db::name(self::SET_TABLE)->where('set_id', $setId)->update([
                'status' => self::STATUS_DRAFT,
                'audit_status' => 0,
                'audit_remark' => '',
                'update_time' => $now,
            ]);
            app()->make(ProfitRuleChangeRepository::class)->record(
                'rule_set', $setId, 'submit_audit', $set,
                Db::name(self::SET_TABLE)->where('set_id', $setId)->find(),
                $operatorId, $operatorName, $reason !== '' ? $reason : (($identity['role_name'] ?? '') . ' 提交分润规则集待平台超管审核')
            );
            return [
                'set_id' => $setId,
                'pending_audit' => true,
                'audit_status' => 0,
                'message' => '已提交平台超管审核，审核通过后生效（当前生效版本不变）',
            ];
        }
        return $this->activateSet($setId, $operatorId, $operatorName, $reason !== '' ? $reason : '平台超管发布规则集');
    }

    /** 审核：仅 L0；通过=归档旧版本并生效，驳回=保留草稿 */
    public function auditRuleSet(int $setId, int $approve, int $operatorId = 0, string $operatorName = '',
                                  array $identity = [], string $remark = ''): array
    {
        $this->assertEnabled();
        $identity = $this->normalizeIdentity($identity);
        $this->assertLevel($identity, ['L0'], '仅平台超管（L0）可审核分润规则集');
        $set = Db::name(self::SET_TABLE)->where('set_id', $setId)->where('is_del', 0)->find();
        if (!$set) throw new ValidateException('规则集不存在');
        if ((int)$set['audit_status'] !== 0) throw new ValidateException('该规则集不在待审核状态');
        $remark = mb_substr(trim($remark), 0, 255);
        if ($approve) {
            return $this->activateSet($setId, $operatorId, $operatorName, $remark !== '' ? $remark : '超管审核通过并发布', true);
        }
        $now = date('Y-m-d H:i:s');
        Db::name(self::SET_TABLE)->where('set_id', $setId)->update([
            'audit_status' => 2,
            'audit_remark' => $remark,
            'status' => self::STATUS_DRAFT,
            'update_time' => $now,
        ]);
        app()->make(ProfitRuleChangeRepository::class)->record(
            'rule_set', $setId, 'update', $set,
            Db::name(self::SET_TABLE)->where('set_id', $setId)->find(),
            $operatorId, $operatorName, $remark !== '' ? $remark : '审核驳回分润规则集'
        );
        return ['set_id' => $setId, 'approved' => false, 'audit_status' => 2];
    }

    /** 审核主体合同规则（rule_scope=subject）：仅 L0；通过=生效，驳回=作废待改 */
    public function auditRule(int $ruleId, int $approve, int $operatorId = 0, string $operatorName = '',
                              array $identity = [], string $remark = ''): array
    {
        $this->assertEnabled();
        $identity = $this->normalizeIdentity($identity);
        $this->assertLevel($identity, ['L0'], '仅平台超管（L0）可审核主体合同规则');
        $rule = Db::name(self::RULE_TABLE)->where('rule_id', $ruleId)->where('is_del', 0)->find();
        if (!$rule) throw new ValidateException('规则不存在');
        if ((string)$rule['rule_scope'] !== 'subject') throw new ValidateException('该规则不是主体合同规则，请走规则集审核');
        if ((int)$rule['audit_status'] !== 0) throw new ValidateException('该主体合同规则不在待审核状态');
        $now = date('Y-m-d H:i:s');
        $remark = mb_substr(trim($remark), 0, 255);
        Db::name(self::RULE_TABLE)->where('rule_id', $ruleId)->update([
            'status' => $approve ? 1 : 0,
            'audit_status' => $approve ? 1 : 2,
            'operator_id' => $operatorId,
            'update_time' => $now,
        ]);
        app()->make(ProfitRuleChangeRepository::class)->record(
            'rule', $ruleId, $approve ? 'publish' : 'update', $rule,
            Db::name(self::RULE_TABLE)->where('rule_id', $ruleId)->find(),
            $operatorId, $operatorName, $remark !== '' ? $remark : ($approve ? '审核通过主体合同规则' : '审核驳回主体合同规则')
        );
        return ['rule_id' => $ruleId, 'approved' => (bool)$approve, 'audit_status' => $approve ? 1 : 2];
    }

    /** 归档：仅 L0；生效版本归档后无生效版本（需重新发布） */
    public function archiveRuleSet(int $setId, int $operatorId = 0, string $operatorName = '', array $identity = [], string $reason = ''): array
    {
        $this->assertEnabled();
        $identity = $this->normalizeIdentity($identity);
        $this->assertLevel($identity, ['L0'], '仅平台超管（L0）可归档规则集');
        $set = Db::name(self::SET_TABLE)->where('set_id', $setId)->where('is_del', 0)->find();
        if (!$set) throw new ValidateException('规则集不存在');
        if ((int)$set['status'] === self::STATUS_ARCHIVED) throw new ValidateException('规则集已归档');
        $now = date('Y-m-d H:i:s');
        $to = date('Y-m-d H:i:s', time() - 1);
        Db::name(self::SET_TABLE)->where('set_id', $setId)->update([
            'status' => self::STATUS_ARCHIVED,
            'effective_to' => $to,
            'update_time' => $now,
        ]);
        app()->make(ProfitRuleChangeRepository::class)->record(
            'rule_set', $setId, 'archive', $set,
            Db::name(self::SET_TABLE)->where('set_id', $setId)->find(),
            $operatorId, $operatorName, $reason !== '' ? $reason : '归档分润规则集'
        );
        return ['set_id' => $setId, 'status' => self::STATUS_ARCHIVED];
    }

    /** 同 scope 生效版本数（发布后必须=1） */
    public function activeVersionCount(string $scopeType, int $scopeId): int
    {
        return (int)Db::name(self::SET_TABLE)->where('scope_type', $scopeType)->where('scope_id', $scopeId)
            ->where('status', self::STATUS_ACTIVE)->where('is_del', 0)->count();
    }

    private function activateSet(int $setId, int $operatorId, string $operatorName, string $reason, bool $fromAudit = false): array
    {
        $result = Db::transaction(function () use ($setId, $operatorId, $operatorName, $reason, $fromAudit) {
            $set = Db::name(self::SET_TABLE)->where('set_id', $setId)->lock(true)->find();
            if (!$set) throw new ValidateException('规则集不存在');
            $scopeType = (string)$set['scope_type'];
            $scopeId = (int)$set['scope_id'];
            $now = date('Y-m-d H:i:s');
            $to = date('Y-m-d H:i:s', time() - 1);
            $this->assertSetPublishable($setId, $set);
            // 归档同 scope 其它生效版本（同 scope 同一时刻只允许一个生效版本）
            $archived = Db::name(self::SET_TABLE)->where('scope_type', $scopeType)->where('scope_id', $scopeId)
                ->where('set_id', '<>', $setId)->where('status', self::STATUS_ACTIVE)
                ->select()->toArray();
            if ($archived) {
                Db::name(self::SET_TABLE)->whereIn('set_id', array_column($archived, 'set_id'))->update([
                    'status' => self::STATUS_ARCHIVED,
                    'effective_to' => $to,
                    'update_time' => $now,
                ]);
            }
            $effectiveFrom = $set['effective_from'] ?: date('Y-m-d H:i:s');
            Db::name(self::SET_TABLE)->where('set_id', $setId)->update([
                'status' => self::STATUS_ACTIVE,
                'audit_status' => 1,
                'audit_remark' => $fromAudit ? '' : ($set['audit_remark'] ?? ''),
                'effective_from' => $effectiveFrom,
                'effective_to' => $set['effective_to'] ?: null,
                'operator_id' => $operatorId,
                'update_time' => $now,
            ]);
            // ------------------------------------------------------------------
            // BUG-1 修复（2026-12-14，审核通过后规则不生效）：
            //   L1/L2 保存时 insertSetRules() 把 rules.audit_status 写 0（待审）；
            //   原 activateSet() 只回写 set 行 audit_status=1，从不回写规则行 →
            //   引擎 resolveSegments()/loadChannelRules() 按 audit_status=1 过滤规则时不可见，
            //   导致审核通过后平台段回落代码默认 20/30、渠道角色规则全不加载、渠道实发 0。
            //   修复：审核/发布生效的同一事务内，把该 set 下待审规则行一并置 audit_status=1。
            //   - 只影响「待审→生效」路径：L0 直存直发时规则行本就是 1，本 UPDATE 命中 0 行；
            //   - 幂等：仅更新 audit_status=0 的行，重复审核/发布 0 变更；
            //   - 不动 set 行/规则行其它字段，T4/T5 仓储签名与引擎过滤口径均不变。
            // ------------------------------------------------------------------
            $rulesActivated = (int)Db::name(self::RULE_TABLE)
                ->where('set_id', $setId)
                ->where('audit_status', 0)
                ->where('is_del', 0)
                ->update(['audit_status' => 1, 'update_time' => $now]);
            $active = (int)Db::name(self::SET_TABLE)->where('scope_type', $scopeType)->where('scope_id', $scopeId)
                ->where('status', self::STATUS_ACTIVE)->where('is_del', 0)->count();
            if ($active !== 1) {
                throw new ValidateException('发布失败：同一 scope 存在 ' . $active . ' 个生效版本（必须唯一）');
            }
            $after = Db::name(self::SET_TABLE)->where('set_id', $setId)->find();
            app()->make(ProfitRuleChangeRepository::class)->record(
                'rule_set', $setId, 'publish', $set, $after, $operatorId, $operatorName, $reason
            );
            return [
                'set_id' => $setId,
                'version' => (int)$after['version'],
                'effective_from' => $after['effective_from'],
                'archived_set_ids' => array_map('intval', array_column($archived, 'set_id')),
                'active_version_count' => $active,
                'pending_audit' => false,
                'rules_activated' => $rulesActivated,   // BUG-1：本次生效同步置 audit_status=1 的规则行数
            ];
        });
        return $result;
    }

    /** 发布前校验：内容完整（同 scope 旧版本由 activateSet 归档，保证同一时刻唯一生效版本） */
    private function assertSetPublishable(int $setId, array $set): void
    {
        $ruleCount = (int)Db::name(self::RULE_TABLE)->where('set_id', $setId)->where('is_del', 0)->count();
        if ($ruleCount <= 0) throw new ValidateException('规则集为空，不能发布');
        if ((int)$set['audit_status'] === 2) {
            throw new ValidateException('规则集已被审核驳回，请修改后重新提交审核/发布');
        }
    }

    // ==================================================================
    // 规则 CRUD（规则集内草稿 + 主体合同独立生效）
    // ==================================================================

    public function rules(array $where = [], int $page = 1, int $limit = 20): array
    {
        $page = max(1, $page);
        $limit = min(100, max(1, $limit));
        $query = Db::name(self::RULE_TABLE)->where('is_del', 0);
        if (isset($where['set_id']) && $where['set_id'] !== '') $query->where('set_id', (int)$where['set_id']);
        if (!empty($where['rule_scope'])) $query->where('rule_scope', (string)$where['rule_scope']);
        if (!empty($where['segment'])) $query->where('segment', (string)$where['segment']);
        if (isset($where['status']) && $where['status'] !== '') $query->where('status', (int)$where['status']);
        if (!empty($where['subject_id'])) $query->where('subject_id', (string)$where['subject_id']);
        if (!empty($where['keyword'])) $query->whereLike('rule_name', '%' . (string)$where['keyword'] . '%');
        $count = (int)(clone $query)->count();
        $list = $query->order('rule_id desc')->page($page, $limit)->select()->toArray();
        $roleNames = $this->roleNameMap();
        $tierMap = $this->tierMap(array_column($list, 'rule_id'));
        foreach ($list as &$rule) {
            $rule['role_name'] = $roleNames[(string)$rule['subject_id']] ?? '';
            $rule['tiers'] = $tierMap[(int)$rule['rule_id']] ?? [];
            $rule['p1_supported'] = in_array($rule['calc_type'], self::P1_CALC_TYPES, true);
        }
        unset($rule);
        return ['count' => $count, 'list' => $list];
    }

    /**
     * 保存单条规则：草稿规则集内的规则 / 主体合同（rule_scope=subject，独立生效）
     * 已发布（status=1）规则集内的规则不允许直接改，必须复制新版本。
     */
    public function saveRule(array $data, int $operatorId = 0, string $operatorName = '', array $identity = []): array
    {
        $this->assertEnabled();
        $identity = $this->normalizeIdentity($identity);
        $ruleId = (int)($data['rule_id'] ?? 0);
        $ruleScope = (string)($data['rule_scope'] ?? 'global');
        if (!in_array($ruleScope, self::RULE_SCOPES, true)) throw new ValidateException('rule_scope 只能为 global / subject');
        $setId = (int)($data['set_id'] ?? 0);

        if ($ruleScope === 'global') {
            if ($setId <= 0) throw new ValidateException('规则集内规则必须指定 set_id');
            $set = Db::name(self::SET_TABLE)->where('set_id', $setId)->where('is_del', 0)->find();
            if (!$set) throw new ValidateException('规则集不存在');
            if ((int)$set['status'] !== self::STATUS_DRAFT) {
                throw new ValidateException('已发布规则集内的规则不可直接修改，请复制为新版本草稿后再改');
            }
            $this->assertSetScopePermission($identity, (string)$set['scope_type'], (int)$set['scope_id']);
        } else {
            // 主体合同：与规则集解耦，独立生效
            $setId = 0;
        }

        if ($ruleId > 0) {
            $existing = Db::name(self::RULE_TABLE)->where('rule_id', $ruleId)->where('is_del', 0)->find();
            if (!$existing) throw new ValidateException('规则不存在');
            if ((string)$existing['rule_scope'] !== $ruleScope) throw new ValidateException('规则归属类型不可修改');
            if ($ruleScope === 'global' && (int)$existing['set_id'] !== $setId) {
                throw new ValidateException('规则所属规则集不可修改');
            }
        } else {
            $existing = null;
        }

        $setEffectiveFrom = null;
        if ($ruleScope === 'global') {
            $setRow = Db::name(self::SET_TABLE)->where('set_id', $setId)->field('effective_from')->find();
            $setEffectiveFrom = $setRow && $setRow['effective_from'] ? (string)$setRow['effective_from'] : null;
        }
        $rule = $this->normalizeSingleRule($data, $ruleScope, $setId, $identity, $setEffectiveFrom);
        $tiers = $rule['_tiers'] ?? [];
        unset($rule['_tiers']);
        $needAudit = (bool)($identity['need_audit'] ?? false);
        // 主体合同走审核流：L1/L2 保存即待审（status=0 未生效），L0 直接生效
        if ($ruleScope === 'subject' && $needAudit) {
            $rule['status'] = 0;
            $rule['audit_status'] = 0;
        }
        $now = date('Y-m-d H:i:s');
        $newId = Db::transaction(function () use ($rule, $tiers, $existing, $ruleId, $ruleScope, $setId, $operatorId,
            $operatorName, $needAudit, $identity, $data, $now) {
            if ($existing) {
                $newId = $ruleId;
                Db::name(self::RULE_TABLE)->where('rule_id', $ruleId)->update(array_merge($rule, [
                    'audit_status' => $needAudit && $ruleScope === 'subject' ? 0 : $rule['audit_status'],
                    'operator_id' => $operatorId,
                    'update_time' => $now,
                ]));
                $this->deleteRuleTiers($ruleId);
                $action = 'update';
            } else {
                $rule['create_time'] = $now;
                $rule['update_time'] = $now;
                $rule['operator_id'] = $operatorId;
                $newId = (int)Db::name(self::RULE_TABLE)->insertGetId($rule);
                $action = 'create';
            }
            $this->insertRuleTiers($newId, $tiers, $now);
            $after = Db::name(self::RULE_TABLE)->where('rule_id', $newId)->find();
            $after['tiers'] = Db::name(self::TIER_TABLE)->where('rule_id', $newId)->order('sort asc')->select()->toArray();
            app()->make(ProfitRuleChangeRepository::class)->record(
                'rule', $newId, $action,
                $existing ?: null, $after, $operatorId, $operatorName,
                (string)($data['reason'] ?? ($action === 'create'
                    ? ($ruleScope === 'subject' ? '新增主体合同规则' : '新增规则集规则')
                    : '修改分润规则'))
            );
            return $newId;
        });

        $saved = Db::name(self::RULE_TABLE)->where('rule_id', (int)$newId)->find();
        $saved['tiers'] = Db::name(self::TIER_TABLE)->where('rule_id', (int)$newId)->order('sort asc')->select()->toArray();
        $saved['p1_supported'] = in_array($saved['calc_type'], self::P1_CALC_TYPES, true);
        $saved['pending_audit'] = (int)$saved['audit_status'] === 0 && (int)$saved['status'] === 0;
        return $saved;
    }

    public function ruleChanges(array $where = [], int $page = 1, int $limit = 20): array
    {
        return app()->make(ProfitRuleChangeRepository::class)->lst($where, $page, $limit);
    }

    // ==================================================================
    // 规则校验（V1–V9）
    // ==================================================================

    /** 规则集内规则批量归一化 + 校验（返回可直接落库的行） */
    private function normalizeRuleSetRules(array $rulesInput, string $scopeType, int $scopeId,
                                           ?string $setEffectiveFrom, array $identity, int $setId): array
    {
        if (!$rulesInput) throw new ValidateException('规则集至少需要一条规则');
        $roleTypeMap = $this->roleTypeMap();
        $out = [];
        $seen = [];
        foreach ($rulesInput as $idx => $item) {
            if (!is_array($item)) throw new ValidateException('第 ' . ($idx + 1) . ' 条规则格式错误');
            $rule = $this->buildRule($item, 'global', $setId, $roleTypeMap, $identity, $setEffectiveFrom, $idx + 1);
            // 商户套用版：规则维度仍可保持 platform（整集只对该商户生效）；显式 merchant 维度才带 mer_id
            if ($rule['scope_type'] === 'merchant' && $rule['mer_id'] === 0) $rule['mer_id'] = $scopeId;
            $key = implode('|', [
                $rule['segment'], $rule['subject_type'], $rule['subject_id'], $rule['scope_type'],
                $rule['mer_id'], $rule['category_id'], $rule['product_id'], $rule['sku_unique'],
            ]);
            if (isset($seen[$key])) {
                throw new ValidateException('第 ' . ($idx + 1) . ' 条规则与前面的规则维度重复（同一段/主体/范围只能一条）');
            }
            $seen[$key] = true;
            $out[] = $rule;
        }
        return $out;
    }

    /** 单条规则归一化 + 校验（saveRule 用） */
    private function normalizeSingleRule(array $data, string $ruleScope, int $setId, array $identity, ?string $setEffectiveFrom = null): array
    {
        $roleTypeMap = $this->roleTypeMap();
        $rule = $this->buildRule($data, $ruleScope, $setId, $roleTypeMap, $identity, $setEffectiveFrom, 1);
        if ($ruleScope === 'subject') {
            $rule['scope_type'] = 'subject';
            $rule['mer_id'] = 0;
        }
        // 唯一键冲突检查（uk_biz 11 列）
        $dup = Db::name(self::RULE_TABLE)->where('is_del', 0)
            ->where('rule_scope', $ruleScope)->where('set_id', $setId)
            ->where('segment', $rule['segment'])->where('subject_type', $rule['subject_type'])
            ->where('subject_id', $rule['subject_id'])->where('scope_type', $rule['scope_type'])
            ->where('mer_id', $rule['mer_id'])->where('category_id', $rule['category_id'])
            ->where('product_id', $rule['product_id'])->where('sku_unique', $rule['sku_unique'])
            ->where('effective_from', $rule['effective_from'])
            ->when(!empty($data['rule_id']), function ($q) use ($data) {
                $q->where('rule_id', '<>', (int)$data['rule_id']);
            })->count();
        if ($dup) throw new ValidateException('同一维度（段/主体/范围/生效起点）已存在规则，请直接编辑该规则');
        return $rule;
    }

    /** 规则主体校验与字段归一（V5/V7/V9 + 权限 V8） */
    private function buildRule(array $item, string $ruleScope, int $setId, array $roleTypeMap,
                               array $identity, ?string $setEffectiveFrom, int $index): array
    {
        $segment = (string)($item['segment'] ?? '');
        if ($segment === '') $segment = 'channel';
        if (!isset(self::SEGMENTS[$segment])) throw new ValidateException('第 ' . $index . ' 条规则归属段无效');
        $subjectType = (string)($item['subject_type'] ?? '');
        if ($subjectType === '') $subjectType = 'role_type';
        if (!in_array($subjectType, self::SUBJECT_TYPES, true)) {
            throw new ValidateException('第 ' . $index . ' 条规则 subject_type 无效（role_type/segment/subject）');
        }
        $valueBase = (string)($item['value_base'] ?? '');
        if ($valueBase === '') $valueBase = ($subjectType === 'segment' ? 'pool' : 'segment');
        if (!in_array($valueBase, self::VALUE_BASES, true)) throw new ValidateException('第 ' . $index . ' 条规则 value_base 无效（segment/pool）');
        $calcType = (string)($item['calc_type'] ?? '');
        if ($calcType === '') $calcType = 'fixed_ratio';
        if (!isset(self::CALC_TYPES[$calcType])) throw new ValidateException('第 ' . $index . ' 条规则 calc_type 无效（fixed_ratio/tiered/fixed_amount/tiered_amount）');
        if ($segment === 'merchant' && $subjectType === 'role_type') {
            throw new ValidateException('第 ' . $index . ' 条规则：渠道角色不能挂在品牌段（品牌段=100−平台段−渠道段）');
        }
        if ($subjectType === 'segment' && $valueBase !== 'pool') {
            throw new ValidateException('第 ' . $index . ' 条规则：段比例规则基数必须是毛利池（value_base=pool）');
        }

        $subjectId = trim((string)($item['subject_id'] ?? ''));
        if ($subjectType === 'segment') {
            if (!in_array($segment, ['platform', 'channel'], true)) {
                throw new ValidateException('第 ' . $index . ' 条规则：品牌段不支持段比例规则（品牌段=剩余）');
            }
            $subjectId = $segment;
        } elseif ($subjectType === 'role_type') {
            if ($subjectId === '' || !isset($roleTypeMap[$subjectId])) {
                throw new ValidateException('第 ' . $index . ' 条规则：角色类型不存在：' . $subjectId);
            }
            $roleType = $roleTypeMap[$subjectId];
            if ((int)$roleType['status'] !== 1) {
                throw new ValidateException('第 ' . $index . ' 条规则：角色类型「' . $roleType['role_name'] . '」已停用，不能再配置规则');
            }
            if ((string)$roleType['segment'] !== $segment) {
                throw new ValidateException('第 ' . $index . ' 条规则：角色「' . $roleType['role_name'] . '」归属段为 '
                    . (self::SEGMENTS[$roleType['segment']] ?? $roleType['segment']) . '，不能挂在' . self::SEGMENTS[$segment]);
            }
            $this->assertRuleEditable($identity, $subjectId, $roleType);
        } elseif ($subjectType === 'subject') {
            if ($subjectId === '' || !ctype_digit($subjectId)) {
                throw new ValidateException('第 ' . $index . ' 条规则：指定主体的 subject_id 必须为 uid');
            }
            $subject = Db::name('user')->where('uid', (int)$subjectId)->field('uid,nickname')->find();
            if (!$subject) throw new ValidateException('第 ' . $index . ' 条规则：指定主体用户不存在：' . $subjectId);
            if ($ruleScope === 'subject') {
                // 主体合同：主体必须已在渠道树中（V5）
                $inTree = Db::name('meishida_channel_tree')->where('subject_type', 'user')
                    ->where('subject_id', $subjectId)->where('is_del', 0)->count();
                if (!$inTree) throw new ValidateException('第 ' . $index . ' 条规则：主体 uid=' . $subjectId . ' 尚未在渠道组织树中绑定，不能签主体合同');
            }
        }

        $value = 0.0;
        $fixedAmount = 0.0;
        if (in_array($calcType, ['fixed_ratio', 'tiered'], true)) {
            $value = $this->num($item['value'] ?? 0, '第 ' . $index . ' 条规则比例');
            if ($value < 0 || $value > 100) throw new ValidateException('第 ' . $index . ' 条规则：比例需在 0–100% 之间');
        } elseif ($calcType === 'fixed_amount' || $calcType === 'tiered_amount') {
            $fixedAmount = $this->num($item['fixed_amount'] ?? 0, '第 ' . $index . ' 条规则定额');
            if ($fixedAmount < 0) throw new ValidateException('第 ' . $index . ' 条规则：定额不能为负');
            if ($fixedAmount > 100000) throw new ValidateException('第 ' . $index . ' 条规则：定额不能超过 100000 元/单');
        }

        $tiers = [];
        if (strpos($calcType, 'tiered') === 0) {
            $tiers = $this->normalizeTiers($item['tiers'] ?? [], $index);
        }

        $scopeType = (string)($item['scope_type'] ?? '');
        if ($scopeType === '') $scopeType = 'platform';
        // 兼容：商户维度一律归一为 merchant + mer_id
        if ($scopeType === 'platform' && (int)($item['mer_id'] ?? 0) > 0) $scopeType = 'merchant';
        if (!in_array($scopeType, self::DIM_SCOPE_TYPES, true)) throw new ValidateException('第 ' . $index . ' 条规则范围类型无效');
        $merId = max(0, (int)($item['mer_id'] ?? 0));
        $categoryId = max(0, (int)($item['category_id'] ?? 0));
        $productId = max(0, (int)($item['product_id'] ?? 0));
        $skuUnique = trim((string)($item['sku_unique'] ?? ''));
        if ($scopeType === 'merchant' && $merId <= 0) throw new ValidateException('第 ' . $index . ' 条规则：品牌级范围必须指定品牌');
        if ($scopeType === 'category' && $categoryId <= 0) throw new ValidateException('第 ' . $index . ' 条规则：品类级范围必须指定品类');
        if ($scopeType === 'sku' && ($productId <= 0 || $skuUnique === '')) {
            throw new ValidateException('第 ' . $index . ' 条规则：SKU 级范围必须指定商品和 SKU');
        }
        if ($scopeType !== 'merchant') $merId = 0;
        if ($scopeType !== 'category') $categoryId = 0;
        if ($scopeType !== 'sku') {
            $productId = 0;
            $skuUnique = '';
        }

        $minOrder = $this->numOr($item, 'min_order', 0, '第 ' . $index . ' 条规则订单下限');
        $maxOrder = $this->numOr($item, 'max_order', 0, '第 ' . $index . ' 条规则订单上限');
        if ($minOrder < 0 || $maxOrder < 0) throw new ValidateException('第 ' . $index . ' 条规则：订单金额区间不能为负');
        if ($maxOrder > 0 && $maxOrder <= $minOrder) throw new ValidateException('第 ' . $index . ' 条规则：订单金额上限必须大于下限');

        $priority = $this->intOr($item, 'priority', $ruleScope === 'subject' ? 10 : 100);
        if ($priority < 0 || $priority > 9999) throw new ValidateException('第 ' . $index . ' 条规则：优先级需在 0–9999 之间');
        $status = $this->intOr($item, 'status', 1);
        if (!in_array($status, [0, 1], true)) throw new ValidateException('第 ' . $index . ' 条规则：状态只能为 0/1');

        if ($ruleScope === 'global') {
            $effectiveFrom = $setEffectiveFrom ?: self::TIME_SENTINEL;
            $effectiveTo = null;
        } else {
            $effectiveFrom = $this->normalizeTime($item['effective_from'] ?? null) ?: date('Y-m-d H:i:s');
            $effectiveTo = $this->normalizeTime($item['effective_to'] ?? null);
            if ($effectiveTo && strtotime($effectiveTo) <= strtotime($effectiveFrom)) {
                throw new ValidateException('第 ' . $index . ' 条规则：生效结束时间必须晚于开始时间（V6）');
            }
        }

        $now = date('Y-m-d H:i:s');
        return [
            'rule_scope' => $ruleScope,
            'set_id' => $ruleScope === 'global' ? $setId : 0,
            'segment' => $segment,
            'rule_name' => mb_substr(trim((string)($item['rule_name'] ?? '')), 0, 64) ?: ('规则 #' . $index),
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'value_base' => $valueBase,
            'calc_type' => $calcType,
            'value' => number_format($value, 4, '.', ''),
            'fixed_amount' => number_format($fixedAmount, 2, '.', ''),
            'scope_type' => $scopeType,
            'mer_id' => $merId,
            'category_id' => $categoryId,
            'product_id' => $productId,
            'sku_unique' => mb_substr($skuUnique, 0, 64),
            'min_order' => number_format($minOrder, 2, '.', ''),
            'max_order' => number_format($maxOrder, 2, '.', ''),
            'priority' => $priority,
            'effective_from' => $effectiveFrom,
            'effective_to' => $effectiveTo,
            'status' => $status,
            'audit_status' => 1,
            'is_del' => 0,
            'remark' => mb_substr(trim((string)($item['remark'] ?? '')), 0, 255),
            '_tiers' => $tiers,
        ];
    }

    /** 阶梯校验（V4）：连续、不重叠、末档无上限、档位内比例/定额合法 */
    private function normalizeTiers($tiersInput, int $index): array
    {
        if (is_string($tiersInput)) $tiersInput = json_decode($tiersInput, true) ?: [];
        if (!is_array($tiersInput) || !$tiersInput) {
            throw new ValidateException('第 ' . $index . ' 条规则为阶梯计算，必须配置至少 1 个阶梯档位');
        }
        $rows = [];
        foreach ($tiersInput as $i => $tier) {
            if (!is_array($tier)) throw new ValidateException('第 ' . $index . ' 条规则阶梯格式错误');
            $period = (string)($tier['period_type'] ?? '');
            if ($period === '') $period = 'month';
            if (!in_array($period, ['month', 'quarter', 'year', 'total'], true)) {
                throw new ValidateException('第 ' . $index . ' 条规则阶梯周期无效（month/quarter/year/total）');
            }
            $min = $this->num($tier['sales_min'] ?? 0, '阶梯销售额下限');
            $max = $this->num($tier['sales_max'] ?? 0, '阶梯销售额上限');
            if ($min < 0 || $max < 0) throw new ValidateException('第 ' . $index . ' 条规则阶梯销售额不能为负');
            if ($max > 0 && $max <= $min) throw new ValidateException('第 ' . $index . ' 条规则阶梯上限必须大于下限');
            $tierCalc = (string)($tier['tier_calc_type'] ?? '');
            if ($tierCalc === '') $tierCalc = 'fixed_ratio';
            if (!in_array($tierCalc, self::P1_CALC_TYPES, true)) throw new ValidateException('第 ' . $index . ' 条规则阶梯取值方式只能 fixed_ratio/fixed_amount');
            $ratio = $this->num($tier['ratio'] ?? 0, '阶梯比例');
            $amount = $this->num($tier['fixed_amount'] ?? 0, '阶梯定额');
            if ($tierCalc === 'fixed_ratio' && ($ratio < 0 || $ratio > 100)) throw new ValidateException('第 ' . $index . ' 条规则阶梯比例需在 0–100%');
            if ($tierCalc === 'fixed_amount' && ($amount < 0 || $amount > 100000)) throw new ValidateException('第 ' . $index . ' 条规则阶梯定额需在 0–100000 元');
            $rows[] = [
                'period_type' => $period,
                'sales_min' => number_format($min, 2, '.', ''),
                'sales_max' => number_format($max, 2, '.', ''),
                'tier_calc_type' => $tierCalc,
                'ratio' => number_format($ratio, 4, '.', ''),
                'fixed_amount' => number_format($amount, 2, '.', ''),
                'sort' => (int)($tier['sort'] ?? ($i + 1)),
            ];
        }
        usort($rows, function ($a, $b) {
            return (float)$a['sales_min'] <=> (float)$b['sales_min'];
        });
        // 连续性：第 n 档下限 = 第 n-1 档上限；末档上限=0（无上限）
        $prevMax = 0.0;
        foreach ($rows as $i => $row) {
            $min = (float)$row['sales_min'];
            if ($i > 0 && abs($min - $prevMax) > 0.000001) {
                throw new ValidateException('第 ' . $index . ' 条规则阶梯不连续：第 ' . ($i + 1) . ' 档下限 '
                    . $this->fmt($min) . ' ≠ 上一档上限 ' . $this->fmt($prevMax));
            }
            $prevMax = (float)$row['sales_max'];
            if ($i < count($rows) - 1 && $prevMax <= 0) {
                throw new ValidateException('第 ' . $index . ' 条规则阶梯不连续：第 ' . ($i + 1) . ' 档必须设置上限');
            }
            if ($i === count($rows) - 1 && (float)$row['sales_max'] > 0) {
                throw new ValidateException('第 ' . $index . ' 条规则阶梯末档上限必须留空（=无上限）');
            }
        }
        return $rows;
    }

    /** V1：段区间预算（平台 10–20 / 渠道 10–60 / 商户保底 10） */
    private function validateSegmentBudget(array $rules): array
    {
        $cfg = $this->segmentConfig();
        $platformSum = 0.0;
        $channelSum = 0.0;
        $hasTiered = false;
        $warnings = [];
        foreach ($rules as $rule) {
            if (!$this->isBudgetRule($rule)) continue;
            if (strpos((string)$rule['calc_type'], 'tiered') === 0) {
                $hasTiered = true;
                continue;
            }
            $value = (float)$rule['value'];
            if ($rule['segment'] === 'platform') $platformSum += $value;
            if ($rule['segment'] === 'channel') $channelSum += $value;
        }
        if ($hasTiered) {
            $warnings[] = '规则集包含阶梯规则（P2 生效），段区间预算按非阶梯规则校验';
        }
        $pf = $cfg['platform'];
        $cf = $cfg['channel'];
        if ($platformSum < $pf['min'] - 0.000001 || $platformSum > $pf['max'] + 0.000001) {
            throw new ValidateException('平台段 ' . $this->fmt($platformSum) . '% 超出区间 '
                . $this->fmt($pf['min']) . '–' . $this->fmt($pf['max']) . '%（V1）');
        }
        if ($channelSum < $cf['min'] - 0.000001 || $channelSum > $cf['max'] + 0.000001) {
            throw new ValidateException('渠道段 ' . $this->fmt($channelSum) . '% 超出区间 '
                . $this->fmt($cf['min']) . '–' . $this->fmt($cf['max']) . '%（V1）');
        }
        $merchantRemain = 100 - $platformSum - $channelSum;
        if ($merchantRemain < $cfg['merchant_floor'] - 0.000001) {
            throw new ValidateException('平台段 ' . $this->fmt($platformSum) . '% + 渠道段 ' . $this->fmt($channelSum)
                . '% 合计 ' . $this->fmt($platformSum + $channelSum) . '%，品牌段仅 ' . $this->fmt($merchantRemain)
                . '%，低于品牌段保底 ' . $this->fmt($cfg['merchant_floor']) . '%（V1）');
        }
        return [round($platformSum, 4), round($channelSum, 4), $warnings];
    }

    /** V3：组合上限（如团长组合 ≤15%，取角色类型 cap_group/cap_group_ratio） */
    private function validateGroupCaps(array $rules): void
    {
        $roleTypeMap = $this->roleTypeMap();
        $groups = [];
        foreach ($rules as $rule) {
            if ($rule['subject_type'] !== 'role_type' || $rule['value_base'] !== 'pool') continue;
            if (strpos((string)$rule['calc_type'], 'tiered') === 0) continue;
            $role = $roleTypeMap[(string)$rule['subject_id']] ?? null;
            if (!$role || $role['cap_group'] === '') continue;
            $group = (string)$role['cap_group'];
            if (!isset($groups[$group])) {
                $groups[$group] = ['sum' => 0.0, 'cap' => (float)$role['cap_group_ratio'], 'label' => $group];
            }
            $groups[$group]['sum'] += (float)$rule['value'];
        }
        foreach ($groups as $group) {
            if ($group['cap'] > 100) continue;
            if ($group['sum'] > $group['cap'] + 0.000001) {
                throw new ValidateException('组合「' . $group['label'] . '」合计 ' . $this->fmt($group['sum'])
                    . '% 超过上限 ' . $this->fmt($group['cap']) . '%（V3）');
            }
        }
    }

    private function isBudgetRule(array $rule): bool
    {
        return $rule['rule_scope'] === 'global'
            && $rule['subject_type'] === 'segment'
            && $rule['value_base'] === 'pool'
            && in_array($rule['scope_type'], ['platform', 'merchant'], true)
            && (int)$rule['status'] === 1;
    }

    /** 保存规则权限校验（V8）：层级可编辑范围 + 平台段仅 L0 */
    private function assertRuleEditable(array $identity, string $roleKey, array $roleType): void
    {
        $level = (string)($identity['level'] ?? 'L0');
        if ($level === 'L0') return;
        $editable = array_map('strval', (array)($identity['editable_roles'] ?? []));
        if (!in_array($roleKey, $editable, true)) {
            throw new ValidateException('角色「' . $roleType['role_name'] . '」不在当前身份（' . $level . '）的授权范围内（V8）');
        }
    }

    private function assertSetScopePermission(array $identity, string $scopeType, int $scopeId): void
    {
        $level = (string)($identity['level'] ?? 'L0');
        if ($level === 'L0') return;
        if ($level === 'L1') {
            if ($scopeType !== 'merchant') {
                throw new ValidateException('平台运营（L1）仅可维护品牌套用版规则集，平台默认版仅平台超管可设');
            }
            return;
        }
        if ($level === 'L2') {
            if ($scopeType !== 'merchant' || $scopeId <= 0) {
                throw new ValidateException('区域合伙人（L2）仅可维护本区域品牌套用版规则集');
            }
            return;
        }
        throw new ValidateException('当前身份（' . $level . '）无权维护分润规则集');
    }

    private function assertLevel(array $identity, array $allowed, string $message): void
    {
        $level = (string)($identity['level'] ?? 'L0');
        if (!in_array($level, $allowed, true)) {
            throw new ValidateException($message . '（当前身份 ' . $level . '）');
        }
    }

    // ==================================================================
    // 内部工具
    // ==================================================================

    private function decorateSets(array &$list): void
    {
        if (!$list) return;
        $setIds = array_map('intval', array_column($list, 'set_id'));
        $rules = Db::name(self::RULE_TABLE)->whereIn('set_id', $setIds)->where('is_del', 0)
            ->field('rule_id,set_id,segment,subject_type,value_base,calc_type,value,status')->select()->toArray();
        $stats = [];
        foreach ($rules as $rule) {
            $sid = (int)$rule['set_id'];
            if (!isset($stats[$sid])) {
                $stats[$sid] = ['rule_count' => 0, 'platform_ratio' => 0.0, 'channel_ratio' => 0.0, 'tiered_count' => 0];
            }
            $stats[$sid]['rule_count']++;
            if (strpos((string)$rule['calc_type'], 'tiered') === 0) $stats[$sid]['tiered_count']++;
            if ($rule['subject_type'] === 'segment' && $rule['value_base'] === 'pool' && (int)$rule['status'] !== 0) {
                if ($rule['segment'] === 'platform' && $rule['calc_type'] === 'fixed_ratio') $stats[$sid]['platform_ratio'] += (float)$rule['value'];
                if ($rule['segment'] === 'channel' && $rule['calc_type'] === 'fixed_ratio') $stats[$sid]['channel_ratio'] += (float)$rule['value'];
            }
        }
        $merNames = $this->merchantNameMap(array_column($list, 'scope_id'));
        foreach ($list as &$set) {
            $sid = (int)$set['set_id'];
            $stat = $stats[$sid] ?? ['rule_count' => 0, 'platform_ratio' => 0.0, 'channel_ratio' => 0.0, 'tiered_count' => 0];
            $set['rule_count'] = $stat['rule_count'];
            $set['platform_ratio'] = round($stat['platform_ratio'], 2);
            $set['channel_ratio'] = round($stat['channel_ratio'], 2);
            $set['merchant_ratio'] = round(100 - $stat['platform_ratio'] - $stat['channel_ratio'], 2);
            $set['tiered_count'] = $stat['tiered_count'];
            $set['status_name'] = self::SET_STATUS_NAMES[(int)$set['status']] ?? (string)$set['status'];
            $set['audit_status_name'] = self::AUDIT_STATUS_NAMES[(int)$set['audit_status']] ?? (string)$set['audit_status'];
            $set['scope_name'] = $set['scope_type'] === 'platform'
                ? '平台默认'
                : ('商户：' . ($merNames[(int)$set['scope_id']] ?? ('#' . $set['scope_id'])));
            $set['engine_note'] = $stat['tiered_count'] > 0 ? '含阶梯（P2 生效）' : 'P1 可计算';
        }
        unset($set);
    }

    private function nextVersion(string $scopeType, int $scopeId): int
    {
        $max = (int)Db::name(self::SET_TABLE)->where('scope_type', $scopeType)->where('scope_id', $scopeId)->max('version');
        return $max + 1;
    }

    private function deleteSetRules(int $setId): void
    {
        $ruleIds = Db::name(self::RULE_TABLE)->where('set_id', $setId)->column('rule_id');
        if ($ruleIds) {
            Db::name(self::TIER_TABLE)->whereIn('rule_id', $ruleIds)->delete();
        }
        Db::name(self::RULE_TABLE)->where('set_id', $setId)->delete();
    }

    private function insertSetRules(int $setId, array $rules, string $effectiveFrom, int $operatorId, string $now, bool $needAudit): void
    {
        foreach ($rules as &$rule) {
            $rule['set_id'] = $setId;
            $rule['effective_from'] = $effectiveFrom;
            $rule['effective_to'] = null;
            $rule['audit_status'] = $needAudit ? 0 : 1;
            $rule['status'] = 1;
            $rule['create_time'] = $now;
            $rule['update_time'] = $now;
            $rule['operator_id'] = $operatorId;
            $tiers = $rule['_tiers'] ?? [];
            unset($rule['_tiers']);
            $ruleId = (int)Db::name(self::RULE_TABLE)->insertGetId($rule);
            $this->insertRuleTiers($ruleId, $tiers, $now);
        }
        unset($rule);
    }

    private function insertRuleTiers(int $ruleId, array $tiers, string $now): void
    {
        if (!$tiers) return;
        $rows = [];
        foreach ($tiers as $tier) {
            $tier['rule_id'] = $ruleId;
            $tier['create_time'] = $now;
            $tier['update_time'] = $now;
            $rows[] = $tier;
        }
        Db::name(self::TIER_TABLE)->insertAll($rows);
    }

    private function deleteRuleTiers(int $ruleId): void
    {
        Db::name(self::TIER_TABLE)->where('rule_id', $ruleId)->delete();
    }

    private function roleTypeMap(): array
    {
        $rows = Db::name(self::ROLE_TYPE_TABLE)->select()->toArray();
        return array_column($rows, null, 'role_key');
    }

    private function roleNameMap(): array
    {
        return Db::name(self::ROLE_TYPE_TABLE)->column('role_name', 'role_key');
    }

    private function merchantNameMap(array $scopeIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $scopeIds))));
        if (!$ids) return [];
        return Db::name('merchant')->whereIn('mer_id', $ids)->column('mer_name', 'mer_id');
    }

    private function tierMap(array $ruleIds): array
    {
        $ids = array_values(array_filter(array_map('intval', $ruleIds)));
        if (!$ids) return [];
        $rows = Db::name(self::TIER_TABLE)->whereIn('rule_id', $ids)->order('sort asc, tier_id asc')->select()->toArray();
        $map = [];
        foreach ($rows as $row) {
            $map[(int)$row['rule_id']][] = $row;
        }
        return $map;
    }

    /** 归一身份：空则按当前请求身份；缺失 need_audit/editable_roles 时从 ProfitRuleRepository 常量补齐 */
    private function normalizeIdentity(array $identity): array
    {
        if ($identity && isset($identity['level'])) {
            $level = (string)$identity['level'];
            if (!isset(ProfitRuleRepository::LEVEL_NAMES[$level])) $level = 'L0';
            $identity['level'] = $level;
            if (!isset($identity['need_audit'])) $identity['need_audit'] = (bool)(ProfitRuleRepository::LEVEL_NEED_AUDIT[$level] ?? false);
            if (!isset($identity['editable_roles'])) $identity['editable_roles'] = ProfitRuleRepository::LEVEL_ROLE_SETS[$level] ?? [];
            if (!isset($identity['role_name'])) $identity['role_name'] = ProfitRuleRepository::LEVEL_NAMES[$level] ?? $level;
            return $identity;
        }
        try {
            return app()->make(ProfitRuleRepository::class)->callerIdentity('admin');
        } catch (\Throwable $e) {
            /** @var ProfitRuleRepository $ruleRepo */
            $ruleRepo = app()->make(ProfitRuleRepository::class);
            return [
                'level' => 'L0',
                'role_name' => ProfitRuleRepository::LEVEL_NAMES['L0'],
                'need_audit' => false,
                'editable_roles' => ProfitRuleRepository::LEVEL_ROLE_SETS['L0'],
                'scope' => ['type' => 'all'],
            ];
        }
    }

    private function normalizeLevels(string $levels): string
    {
        $parts = array_values(array_filter(array_map(function ($v) {
            return strtoupper(trim($v));
        }, explode(',', $levels))));
        $parts = array_values(array_unique($parts));
        if (!$parts) throw new ValidateException('可编辑层级至少选择一个');
        foreach ($parts as $level) {
            if (!in_array($level, self::LEVELS, true)) throw new ValidateException('可编辑层级无效：' . $level);
        }
        return implode(',', $parts);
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

    private function num($value, string $label): float
    {
        if ($value === '' || $value === null) return 0.0;
        if (!is_numeric($value)) throw new ValidateException($label . '必须是数字');
        return (float)$value;
    }

    /** 数值参数：空串/null 取默认值（后台表单未填字段） */
    private function numOr(array $data, string $key, float $default, string $label = ''): float
    {
        $value = $data[$key] ?? null;
        if ($value === null || $value === '') return $default;
        if (!is_numeric($value)) throw new ValidateException(($label !== '' ? $label : $key) . '必须是数字');
        return (float)$value;
    }

    /** 整数参数：空串/null 取默认值 */
    private function intOr(array $data, string $key, int $default): int
    {
        $value = $data[$key] ?? null;
        if ($value === null || $value === '') return $default;
        return (int)$value;
    }

    private function fmt($value): string
    {
        $value = (float)$value;
        $s = number_format($value, 2, '.', '');
        $s = rtrim(rtrim($s, '0'), '.');
        return $s === '' ? '0' : $s;
    }
}
