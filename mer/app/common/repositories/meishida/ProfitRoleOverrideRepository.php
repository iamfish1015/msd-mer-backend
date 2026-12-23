<?php
// +----------------------------------------------------------------------
// | 每食达 分润比例覆盖表：上级 → 下属分销员 自定义比例（D-20261212）
// | 老板口径：分销员默认可调 30%–60%；其上级可对下属单独设置 10%–60%，
// |           且不得超出其上级（商户/平台）已设上限。
// | 生效优先级（高 → 低）：
// |   1) 覆盖表 mer_id = 订单商户（该分销员在该商户的自定义比例）
// |   2) 覆盖表 mer_id = 0（该分销员的全商户自定义比例）
// |   3) 平台/商户分润规则中的 salesman 行（eb_meishida_profit_rule_item.value）
// |   4) 角色默认值（ProfitRuleRepository::SALESMAN_DEFAULT = 30）
// | 运行期：ProfitCalcRepository::calcOrder() 命中覆盖时替换规则里已存在的 salesman 行；
// |         未建表/无覆盖时返回 null，订单金额行为不变。
// | 建表脚本：backend/backup/d-20261212-profit-role-override.sql（未执行，需人工确认）
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Db;

class ProfitRoleOverrideRepository
{
    const TABLE = 'meishida_profit_role_override';
    const CHILD_ROLE = 'salesman';

    /** 可设置下属分销员比例的上级角色（平台直管 parent_uid=0 单独放行） */
    const PARENT_ROLE_NAMES = [
        'platform' => '平台直管',
        'province' => '省合伙人',
        'city' => '城市合伙人',
        'service_provider' => '服务商',
        'leader_l1' => '一级团长',
        'promoter' => '推广员',
    ];

    /** @var bool|null 覆盖表是否已建（请求内缓存一次；未建表时全链路静默降级） */
    private $tableReady = null;

    /** @var bool|null 建表结果进程级缓存：只缓存「已存在」（表不会在运行期删除）；false 不缓存，建表后无需重启即生效 */
    private static $tableExists = null;

    /** @var null|array 上限解析请求内缓存（mer_id => ceiling） */
    private $ceilingCache = [];

    /**
     * 覆盖表是否可用（未执行建表 SQL 时返回 false，所有读写静默降级）
     */
    public function tableReady(): bool
    {
        if ($this->tableReady !== null) return $this->tableReady;
        if (self::$tableExists === true) {
            $this->tableReady = true;
            return true;
        }
        $prefix = (string)(config('database.connections.mysql.prefix') ?: 'eb_');
        $table = $prefix . self::TABLE;
        try {
            $this->tableReady = (bool)Db::query("SHOW TABLES LIKE '" . addslashes($table) . "'");
        } catch (\Throwable $e) {
            $this->tableReady = false;
        }
        if ($this->tableReady) self::$tableExists = true;
        return $this->tableReady;
    }

    /**
     * 运行期解析：按 商户级覆盖 > 全商户覆盖 的优先级取生效覆盖值
     * @return array|null ['override_id'=>int,'rate'=>int,'mer_id'=>int,'parent_uid'=>int,'parent_role'=>string,'source'=>'merchant'|'all']
     */
    public function effectiveRate(int $childUid, int $merId): ?array
    {
        if ($childUid <= 0 || !$this->tableReady()) return null;
        try {
            $today = date('Y-m-d');
            $merIds = $merId > 0 ? [$merId, 0] : [0];
            $rows = Db::name(self::TABLE)
                ->where('child_uid', $childUid)
                ->where('child_role', self::CHILD_ROLE)
                ->where('status', 1)->where('is_del', 0)
                ->whereIn('mer_id', $merIds)
                ->where(function ($q) use ($today) {
                    $q->whereNull('effective_from')->whereOr('effective_from', '<=', $today)
                        ->whereOr('effective_from', '0000-00-00');
                })
                ->where(function ($q) use ($today) {
                    $q->whereNull('effective_to')->whereOr('effective_to', '>=', $today)
                        ->whereOr('effective_to', '0000-00-00');
                })
                ->order('mer_id desc, override_id desc')
                ->select()->toArray();
        } catch (\Throwable $e) {
            // 表缺失/结构未就绪：视为无覆盖，不阻断订单分润
            return null;
        }
        if (!$rows) return null;
        $row = $rows[0];
        foreach ($rows as $item) {
            // 商户级优先（order 已按 mer_id desc，mer_id 命中必然排在最前）
            if ((int)$item['mer_id'] === $merId && $merId > 0) {
                $row = $item;
                break;
            }
        }
        $rate = (int)round((float)$row['rate']);
        if ($rate <= 0) return null;
        return [
            'override_id' => (int)$row['override_id'],
            'rate' => $rate,
            'mer_id' => (int)$row['mer_id'],
            'parent_uid' => (int)$row['parent_uid'],
            'parent_role' => (string)$row['parent_role'],
            'source' => (int)$row['mer_id'] > 0 ? 'merchant' : 'all',
        ];
    }

    /**
     * 上级已设上限：取该商户生效规则里的 salesman 比例（商户级 > 平台规则 > 平台下发上限）
     * 用于「不得超出其上级（商户/平台）已设上限」校验。
     * @return array{min:int,max:int,ceiling:int,ceiling_source:string,rule_id:int}
     */
    public function ceilingFor(int $merId): array
    {
        if (isset($this->ceilingCache[$merId])) return $this->ceilingCache[$merId];
        /** @var ProfitRuleRepository $ruleRepo */
        $ruleRepo = app()->make(ProfitRuleRepository::class);
        $upperIdentity = $ruleRepo->callerIdentity('upper', ['level' => 'L4']);
        $limits = $ruleRepo->limitConfig($upperIdentity);
        $overrideMin = (int)$limits['override']['min'];
        $overrideMax = (int)$limits['override']['max'];
        $platformMax = (int)($limits['salesman']['platform_max'] ?? ProfitRuleRepository::SALESMAN_PLATFORM_MAX);

        $ceiling = null;
        $source = '';
        $ruleId = 0;
        try {
            $rule = $ruleRepo->resolve($merId, 0, '');
            $salesman = $this->salesmanOfRule($rule);
            if ($salesman !== null) {
                $ceiling = $salesman;
                $source = 'rule:' . (string)$rule['source'];
                $ruleId = (int)$rule['rule_id'];
            } elseif ($merId > 0) {
                // 商户规则未配置分销员时，回落到平台规则
                $platformRule = $ruleRepo->resolve(0, 0, '');
                $salesman = $this->salesmanOfRule($platformRule);
                if ($salesman !== null) {
                    $ceiling = $salesman;
                    $source = 'rule:' . (string)$platformRule['source'];
                    $ruleId = (int)$platformRule['rule_id'];
                }
            }
        } catch (\Throwable $e) {
            $ceiling = null;
        }
        if ($ceiling === null) {
            $ceiling = $platformMax;
            $source = 'platform_max';
        }
        $ceiling = max(0, min($overrideMax, $ceiling, ProfitRuleRepository::HARD_TOTAL));
        $result = [
            'min' => $overrideMin,
            'max' => $overrideMax,
            'ceiling' => $ceiling,
            'ceiling_source' => $source,
            'rule_id' => $ruleId,
        ];
        $this->ceilingCache[$merId] = $result;
        return $result;
    }

    /** 规则里 salesman 比例（无则 null） */
    private function salesmanOfRule(array $rule): ?int
    {
        foreach (($rule['items'] ?? []) as $item) {
            if ((string)($item['role_key'] ?? '') !== self::CHILD_ROLE) continue;
            if ((int)($item['rate_type'] ?? 1) !== 1) continue;
            return (int)round((float)$item['value']);
        }
        return null;
    }

    /**
     * 覆盖列表（平台后台；上级/下属/商户筛选 + 分页）
     */
    public function lst(array $where = [], int $page = 1, int $limit = 20): array
    {
        if (!$this->tableReady()) {
            return ['count' => 0, 'list' => [], 'table_ready' => false, 'override_min' => 0, 'override_max' => 0];
        }
        $query = Db::name(self::TABLE)->alias('o')->where('o.is_del', 0);
        if (!empty($where['parent_uid'])) $query->where('o.parent_uid', (int)$where['parent_uid']);
        if (!empty($where['parent_role'])) $query->where('o.parent_role', (string)$where['parent_role']);
        if (!empty($where['child_uid'])) $query->where('o.child_uid', (int)$where['child_uid']);
        if (isset($where['mer_id']) && $where['mer_id'] !== '' && $where['mer_id'] !== null) {
            $query->where('o.mer_id', (int)$where['mer_id']);
        }
        if (isset($where['status']) && $where['status'] !== '') $query->where('o.status', (int)$where['status']);
        $count = (int)(clone $query)->count();
        $rows = $query->field('o.*,u.nickname AS child_nickname,u.phone AS child_phone,p.nickname AS parent_nickname')
            ->leftJoin('user u', 'u.uid = o.child_uid')
            ->leftJoin('user p', 'p.uid = o.parent_uid')
            ->order('o.override_id desc')->page($page, $limit)->select()->toArray();
        foreach ($rows as &$row) {
            $row['rate'] = (int)round((float)$row['rate']);
            $row['parent_role_name'] = self::PARENT_ROLE_NAMES[$row['parent_role']] ?? $row['parent_role'];
            $row['source_name'] = self::PARENT_ROLE_NAMES[$row['source'] ?? ''] ?? (string)($row['source'] ?? '');
        }
        unset($row);
        return ['count' => $count, 'list' => $rows, 'table_ready' => true];
    }

    /**
     * 保存覆盖比例（平台/运营代上级录入；上级身份按 L4 校验 10%–60% + 不得超上限）
     * @param array $data parent_uid/parent_role/child_uid/mer_id/rate/effective_from/effective_to/remark/status
     * @param array $identity 调用者身份（仅 L0/L1 可维护覆盖表）
     */
    public function save(array $data, array $identity = [], int $operatorId = 0): array
    {
        if (!$this->tableReady()) {
            throw new ValidateException('覆盖表未初始化（请先执行 d-20261212-profit-role-override.sql）');
        }
        $level = (string)($identity['level'] ?? 'L0');
        if (!in_array($level, ['L0', 'L1'], true)) {
            throw new ValidateException('当前身份无权维护上级自定义比例（仅平台超管/平台运营）');
        }
        $parentUid = max(0, (int)($data['parent_uid'] ?? 0));
        $parentRole = trim((string)($data['parent_role'] ?? ''));
        $childUid = (int)($data['child_uid'] ?? 0);
        $merId = max(0, (int)($data['mer_id'] ?? 0));
        $status = (int)($data['status'] ?? 1) === 1 ? 1 : 0;
        $remark = mb_substr((string)($data['remark'] ?? ''), 0, 255);
        if (!isset(self::PARENT_ROLE_NAMES[$parentRole])) {
            throw new ValidateException('上级角色不合法：' . $parentRole);
        }
        if ($childUid <= 0) throw new ValidateException('下属分销员用户ID必填');
        if ($merId > 0 && !Db::name('merchant')->where('mer_id', $merId)->count()) {
            throw new ValidateException('品牌不存在：' . $merId);
        }
        if ($parentRole === 'platform') {
            if ($parentUid !== 0) throw new ValidateException('平台直管的上级用户ID必须为 0');
        } else {
            if ($parentUid <= 0) throw new ValidateException('上级用户ID必填');
            $allowed = RoleRelationRepository::ALLOWED[$parentRole] ?? [];
            if (!in_array(self::CHILD_ROLE, $allowed, true)) {
                throw new ValidateException('当前角色关系不允许：' . self::PARENT_ROLE_NAMES[$parentRole] . ' → 分销员');
            }
            $relExists = Db::name('meishida_role_relation')
                ->where('parent_uid', $parentUid)->where('parent_role', $parentRole)
                ->where('child_uid', $childUid)->where('child_role', self::CHILD_ROLE)
                ->where('status', 1)->where('is_del', 0)->count();
            if (!$relExists) {
                throw new ValidateException('上下级关系不成立：该分销员不是此上级的直接下属');
            }
        }
        if (!is_numeric($data['rate'] ?? null)) throw new ValidateException('自定义比例必须是数字');
        $rate = (int)round((float)$data['rate']);

        // 上级身份（L4）区间 10%–60% + 不得超出其上级（商户/平台）已设上限
        /** @var ProfitRuleRepository $ruleRepo */
        $ruleRepo = app()->make(ProfitRuleRepository::class);
        $limits = $ruleRepo->limitConfig($ruleRepo->callerIdentity('upper', ['level' => 'L4']));
        $minRate = (int)$limits['override']['min'];
        $maxRate = (int)$limits['override']['max'];
        if ($rate < $minRate || $rate > $maxRate) {
            throw new ValidateException(sprintf(
                '上级自定义比例 %d%% 超出允许区间 %d%%–%d%%',
                $rate,
                $minRate,
                $maxRate
            ));
        }
        $ceiling = $this->ceilingFor($merId);
        if ($rate > (int)$ceiling['ceiling']) {
            throw new ValidateException(sprintf(
                '上级自定义比例 %d%% 超过其上级（商户/平台）已设上限 %d%%',
                $rate,
                (int)$ceiling['ceiling']
            ));
        }

        // 一个分销员在同一商户维度只能有 1 条有效覆盖（避免多上级互相覆盖，优先级不确定）
        $other = Db::name(self::TABLE)
            ->where('child_uid', $childUid)->where('child_role', self::CHILD_ROLE)
            ->where('mer_id', $merId)->where('is_del', 0)
            ->where(function ($q) use ($parentUid, $parentRole) {
                $q->where('parent_uid', '<>', $parentUid)->whereOr('parent_role', '<>', $parentRole);
            })
            ->find();
        if ($other) {
            throw new ValidateException('该分销员在相同品牌维度已有其他上级设置的覆盖比例，请先停用');
        }

        $now = date('Y-m-d H:i:s');
        $from = trim((string)($data['effective_from'] ?? ''));
        $to = trim((string)($data['effective_to'] ?? ''));
        $exists = Db::name(self::TABLE)
            ->where('parent_uid', $parentUid)->where('parent_role', $parentRole)
            ->where('child_uid', $childUid)->where('mer_id', $merId)->find();
        $row = [
            'rate' => $rate,
            'status' => $status,
            'effective_from' => $from !== '' ? $from : null,
            'effective_to' => $to !== '' ? $to : null,
            'source' => 'manual',
            'operator_id' => $operatorId,
            'remark' => $remark,
            'update_time' => $now,
            'is_del' => 0,
        ];
        if ($exists) {
            $overrideId = (int)$exists['override_id'];
            Db::name(self::TABLE)->where('override_id', $overrideId)->update($row);
        } else {
            $row['parent_uid'] = $parentUid;
            $row['parent_role'] = $parentRole;
            $row['child_uid'] = $childUid;
            $row['child_role'] = self::CHILD_ROLE;
            $row['mer_id'] = $merId;
            $row['create_time'] = $now;
            $overrideId = (int)Db::name(self::TABLE)->insertGetId($row);
        }
        return [
            'override_id' => $overrideId,
            'rate' => $rate,
            'parent_uid' => $parentUid,
            'parent_role' => $parentRole,
            'child_uid' => $childUid,
            'mer_id' => $merId,
            'ceiling' => (int)$ceiling['ceiling'],
        ];
    }

    /**
     * 停用覆盖（软删；平台/运营可操作）
     */
    public function remove(int $overrideId, array $identity = []): array
    {
        if (!$this->tableReady()) throw new ValidateException('覆盖表未初始化');
        $level = (string)($identity['level'] ?? 'L0');
        if (!in_array($level, ['L0', 'L1'], true)) {
            throw new ValidateException('当前身份无权维护上级自定义比例（仅平台超管/平台运营）');
        }
        $row = Db::name(self::TABLE)->where('override_id', $overrideId)->where('is_del', 0)->find();
        if (!$row) throw new ValidateException('覆盖记录不存在');
        Db::name(self::TABLE)->where('override_id', $overrideId)->update([
            'status' => 0, 'is_del' => 1, 'update_time' => date('Y-m-d H:i:s'),
        ]);
        return ['override_id' => $overrideId];
    }
}
