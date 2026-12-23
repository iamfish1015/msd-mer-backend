<?php
// +----------------------------------------------------------------------
// | 每食达 阶段2 分润：利润分配规则（版本化）
// | 解析优先级：商品级 > 商户级 > 全局默认；角色/比例自定义
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Db;

class ProfitRuleRepository
{
    const RULE_TABLE = 'meishida_profit_rule';
    const ITEM_TABLE = 'meishida_profit_rule_item';

    const ROLE_NAMES = [
        'platform' => '平台',
        'province' => '省合伙人',
        'city' => '城市合伙人',
        'service_provider' => '服务商',
        'leader' => '团长',
        'leader_l1' => '一级团长',
        'leader_l2' => '二级团长',
        'salesman' => '分销员',
    ];

    /** 默认规则（未配置时兜底）：平台 10% */
    const DEFAULT_ITEMS = [
        ['role_key' => 'platform', 'role_name' => '平台', 'rate_type' => 1, 'calc_mode' => 1, 'value' => 10],
    ];

    // ==================================================================
    // 分润比例动态区间引擎（2026-12-12 老板拍板口径，D-20261212）
    // 口径：角色比例合计 + 商户留存 ≡ 100%
    //   * 硬上限 HARD_TOTAL=100：角色合计 >100% 拒绝保存；
    //   * 审核线 AUDIT_TOTAL=90：>90% 进平台审核（依据《23-分润体系v3》
    //     2026-12-06 拍板 #13：全角色合计 ≤90%，商户留存 ≥10%）；
    //   * 归一目标 DEFAULT_TARGET_TOTAL=90（商户保底 10%），可切 100%。
    // 分销员（老板新口径，覆盖 v2 单角色 30% 上限）：
    //   * 平台规则区间 30%–60%，默认 30%；
    //   * 上级（推广员/省/市/服务商）对下属分销员自定义区间 10%–60%。
    // ==================================================================
    const HARD_TOTAL = 100;
    const AUDIT_TOTAL = 90;
    const DEFAULT_TARGET_TOTAL = 90;
    const MERCHANT_FLOOR = 10;
    /** 商户留存下限（默认 0=不强制；平台可通过 profit.merchant_rest_min 配置，低于该值转平台审核） */
    const MERCHANT_REST_MIN = 0;

    const SALESMAN_PLATFORM_MIN = 30;
    const SALESMAN_PLATFORM_MAX = 60;
    const SALESMAN_OVERRIDE_MIN = 10;
    const SALESMAN_OVERRIDE_MAX = 60;
    const SALESMAN_DEFAULT = 30;

    /** 团长合计上限（《23-分润体系v3》§3.3：团长合计 ≤15%） */
    const LEADER_GROUP_CAP = 15;

    /** 角色默认区间/默认值/权重（权重仅用于动态归一的分摊） */
    const ROLE_LIMITS = [
        'platform' => ['min' => 0, 'max' => 10, 'default' => 10, 'weight' => 10],
        'province' => ['min' => 0, 'max' => 5, 'default' => 3, 'weight' => 3],
        'city' => ['min' => 0, 'max' => 5, 'default' => 3, 'weight' => 3],
        'service_provider' => ['min' => 0, 'max' => 20, 'default' => 10, 'weight' => 10],
        'leader' => ['min' => 0, 'max' => 15, 'default' => 0, 'weight' => 0],
        'leader_l1' => ['min' => 0, 'max' => 15, 'default' => 5, 'weight' => 5],
        'leader_l2' => ['min' => 0, 'max' => 15, 'default' => 10, 'weight' => 10],
        'salesman' => ['min' => 30, 'max' => 60, 'default' => 30, 'weight' => 30],
    ];

    /** 角色分组：组内合计受 GROUP_CAPS 约束（兼容旧 leader 键） */
    const ROLE_GROUP = [
        'leader' => 'leader',
        'leader_l1' => 'leader',
        'leader_l2' => 'leader',
    ];
    const GROUP_CAPS = ['leader' => 15];

    // ==================================================================
    // 权限层级（2026-12-12 老板拍板 D-20261212：平台是最高权限，任意比例可设；
    // 其余角色按层级受约束。「可编辑角色 + 比例区间 + 是否审核 + 作用范围」四维约束）
    //   L0 平台超管   ：任意角色、任意比例 0%–100%；仅受「100% 硬上限拒绝」+「>90% 审核线」
    //   L1 平台运营   ：平台下发授权范围（商户级/商品级，不含全局规则）；
    //                   不可改平台分成；调整需平台审核
    //   L2 区域合伙人 ：本区域商户范围；不可改平台/省/市分成；调整需平台审核
    //   L3 商户管理员 ：本店范围；分销员 30%–60%（平台授权），其余角色 0–平台上限
    //   L4 上级       ：仅直接下属分销员 10%–60%，且不得超出商户/平台已设上限
    // 校验顺序（validateItems）：层级权限 → 角色区间（含团长组合计）→ 100% 硬上限 → >90% 审核线
    // ==================================================================
    const LEVEL_NAMES = [
        'L0' => '平台超管',
        'L1' => '平台运营',
        'L2' => '区域合伙人/代理',
        'L3' => '商户管理员',
        'L4' => '上级（推广员/分销员上级）',
    ];

    /** 各层级默认可编辑角色（DB 参数 profit.auth_l*_roles 覆盖；L0 恒定全角色） */
    const LEVEL_ROLE_SETS = [
        'L0' => ['platform', 'province', 'city', 'service_provider', 'leader', 'leader_l1', 'leader_l2', 'salesman'],
        'L1' => ['province', 'city', 'service_provider', 'leader', 'leader_l1', 'leader_l2', 'salesman'],
        'L2' => ['service_provider', 'leader', 'leader_l1', 'leader_l2', 'salesman'],
        'L3' => ['platform', 'province', 'city', 'service_provider', 'leader', 'leader_l1', 'leader_l2', 'salesman'],
        'L4' => ['salesman'],
    ];

    /** 各层级保存是否强制转平台审核（true=保存即待审） */
    const LEVEL_NEED_AUDIT = ['L0' => false, 'L1' => true, 'L2' => true, 'L3' => false, 'L4' => false];

    /** 审批/调整角色被拒绝时的固定原因（按层级 + 角色） */
    const LEVEL_ROLE_DENY_REASON = [
        'L1' => [
            'platform' => '平台分成比例仅平台超管可设',
        ],
        'L2' => [
            'platform' => '平台分成比例仅平台超管可设',
            'province' => '省级合伙人分成由平台设定',
            'city' => '城市合伙人分成由平台设定',
        ],
    ];

    /** @var array 区间配置请求内缓存（按层级；Swoole 下仅随实例存活，不做跨请求静态缓存） */
    private $limitCache = [];

    /** @var array|null 佣金/推广参数请求内缓存（一次请求只查一次配置表） */
    private $configCache = null;

    /**
     * 解析命中规则：SKU > 商品 > 商户默认 > 平台全局 > 内置兜底
     * D-705 增加 SKU 维度
     * @return array ['rule_id'=>int,'rule_name'=>string,'source'=>string,'sku_unique'=>string,'cost_template_id'=>int,'items'=>array]
     */
    public function resolve(int $merId, int $productId = 0, string $skuUnique = ''): array
    {
        $today = date('Y-m-d');
        $base = function () use ($today) {
            return Db::name(self::RULE_TABLE)->where('is_del', 0)->where('status', 1)
                ->where(function ($q) use ($today) {
                    $q->whereNull('effective_from')->whereOr('effective_from', '<=', $today)
                        ->whereOr('effective_from', '0000-00-00');
                })
                ->where(function ($q) use ($today) {
                    $q->whereNull('effective_to')->whereOr('effective_to', '>=', $today)
                        ->whereOr('effective_to', '0000-00-00');
                });
        };
        $find = function (int $mId, int $pId, string $sku) use ($base) {
            return $base()->where('mer_id', $mId)->where('product_id', $pId)
                ->where('sku_unique', $sku)->order('version desc,rule_id desc')->find();
        };

        $skuUnique = trim($skuUnique);
        $rule = null;
        $source = 'default';
        if ($productId > 0 && $skuUnique !== '') {
            $rule = $find($merId, $productId, $skuUnique);
            if (!$rule && $merId > 0) $rule = $find(0, $productId, $skuUnique);
            if ($rule) $source = 'sku';
        }
        if (!$rule && $productId > 0) {
            $rule = $find($merId, $productId, '');
            if (!$rule && $merId > 0) $rule = $find(0, $productId, '');
            if ($rule) $source = 'product';
        }
        if (!$rule && $merId > 0) {
            $rule = $find($merId, 0, '');
            if ($rule) $source = 'merchant';
        }
        if (!$rule) {
            $rule = $find(0, 0, '');
            if ($rule) $source = 'platform';
        }

        if (!$rule) {
            return [
                'rule_id' => 0,
                'rule_name' => '系统默认（平台10%）',
                'source' => $source,
                'sku_unique' => $skuUnique,
                'cost_template_id' => 0,
                'items' => self::DEFAULT_ITEMS,
            ];
        }
        $items = Db::name(self::ITEM_TABLE)->where('rule_id', (int)$rule['rule_id'])
            ->order('sort asc,item_id asc')->select()->toArray();
        if (!$items) {
            $items = self::DEFAULT_ITEMS;
        }
        return [
            'rule_id' => (int)$rule['rule_id'],
            'rule_name' => (string)$rule['rule_name'],
            'source' => $source,
            'sku_unique' => (string)($rule['sku_unique'] ?? $skuUnique),
            'cost_template_id' => (int)($rule['cost_template_id'] ?? 0),
            'items' => array_map(function ($i) {
                $rateType = (int)$i['rate_type'];
                return [
                    'role_key' => (string)$i['role_key'],
                    'role_name' => (string)($i['role_name'] ?: (self::ROLE_NAMES[$i['role_key']] ?? $i['role_key'])),
                    'rate_type' => $rateType,
                    'calc_mode' => (int)($i['calc_mode'] ?? 1) === 2 ? 2 : 1,
                    // 全站口径：百分比整数，金额两位
                    'value' => $rateType === 1 ? round((float)$i['value']) : round((float)$i['value'], 2),
                ];
            }, $items),
        ];
    }

    /**
     * P1-6 商品卡批量解析（无 SKU 维度，命中优先级与 resolve() 完全一致）：
     * 商品级(商户) > 商品级(全商户) > 商户默认 > 平台全局 > 内置兜底
     * 商品卡一次最多 30 个商品，逐件 resolve() 会放大到上百次查询；
     * 这里按「商品级 / 商户默认 / 平台全局」三类规则各查一次 + 规则项一次，内存命中。
     * @param array $pairs [['mer_id'=>int,'product_id'=>int], ...]
     * @return array<string,array> key = "{mer_id}:{product_id}"，结构同 resolve()
     */
    public function resolveMany(array $pairs): array
    {
        if (!$pairs) return [];
        $today = date('Y-m-d');
        $base = function () use ($today) {
            return Db::name(self::RULE_TABLE)->where('is_del', 0)->where('status', 1)
                ->where(function ($q) use ($today) {
                    $q->whereNull('effective_from')->whereOr('effective_from', '<=', $today)
                        ->whereOr('effective_from', '0000-00-00');
                })
                ->where(function ($q) use ($today) {
                    $q->whereNull('effective_to')->whereOr('effective_to', '>=', $today)
                        ->whereOr('effective_to', '0000-00-00');
                });
        };
        $merIds = [];
        $productIds = [];
        foreach ($pairs as $pair) {
            $merIds[(int)($pair['mer_id'] ?? 0)] = true;
            $productIds[(int)($pair['product_id'] ?? 0)] = true;
        }
        $merIds = array_values(array_filter(array_keys($merIds), function ($v) { return $v > 0; }));
        $productIds = array_values(array_filter(array_keys($productIds), function ($v) { return $v > 0; }));

        // 商品级规则（含全商户 mer_id=0 的公共规则）
        $productRules = [];
        if ($productIds) {
            $rows = $base()->whereIn('product_id', $productIds)->where('sku_unique', '')
                ->where(function ($q) use ($merIds) {
                    $q->where('mer_id', 0);
                    if ($merIds) $q->whereOr('mer_id', 'in', $merIds);
                })
                ->order('version desc,rule_id desc')->select()->toArray();
            foreach ($rows as $row) {
                $key = (int)$row['mer_id'] . ':' . (int)$row['product_id'];
                if (!isset($productRules[$key])) $productRules[$key] = $row;
            }
        }
        // 商户默认规则
        $merchantRules = [];
        if ($merIds) {
            $rows = $base()->whereIn('mer_id', $merIds)->where('product_id', 0)->where('sku_unique', '')
                ->order('version desc,rule_id desc')->select()->toArray();
            foreach ($rows as $row) {
                $mid = (int)$row['mer_id'];
                if (!isset($merchantRules[$mid])) $merchantRules[$mid] = $row;
            }
        }
        // 平台全局规则
        $platformRule = $base()->where('mer_id', 0)->where('product_id', 0)->where('sku_unique', '')
            ->order('version desc,rule_id desc')->find();

        $chosen = [];
        $ruleIds = [];
        foreach ($pairs as $pair) {
            $merId = (int)($pair['mer_id'] ?? 0);
            $productId = (int)($pair['product_id'] ?? 0);
            $rule = null;
            $source = 'default';
            if ($productId > 0 && $merId > 0 && isset($productRules[$merId . ':' . $productId])) {
                $rule = $productRules[$merId . ':' . $productId];
                $source = 'product';
            } elseif ($productId > 0 && isset($productRules['0:' . $productId])) {
                $rule = $productRules['0:' . $productId];
                $source = 'product';
            } elseif ($merId > 0 && isset($merchantRules[$merId])) {
                $rule = $merchantRules[$merId];
                $source = 'merchant';
            } elseif ($platformRule) {
                $rule = $platformRule;
                $source = 'platform';
            }
            $key = $merId . ':' . $productId;
            $chosen[$key] = ['rule' => $rule, 'source' => $source];
            if ($rule) $ruleIds[(int)$rule['rule_id']] = true;
        }

        // 规则项一次查完（与 resolve() 相同归一：百分比取整、金额两位）
        $itemsMap = [];
        if ($ruleIds) {
            $rows = Db::name(self::ITEM_TABLE)->whereIn('rule_id', array_keys($ruleIds))
                ->order('sort asc,item_id asc')->select()->toArray();
            foreach ($rows as $item) $itemsMap[(int)$item['rule_id']][] = $item;
        }
        $normalize = function (array $items) {
            return array_map(function ($i) {
                $rateType = (int)$i['rate_type'];
                return [
                    'role_key' => (string)$i['role_key'],
                    'role_name' => (string)($i['role_name'] ?: (self::ROLE_NAMES[$i['role_key']] ?? $i['role_key'])),
                    'rate_type' => $rateType,
                    'calc_mode' => (int)($i['calc_mode'] ?? 1) === 2 ? 2 : 1,
                    'value' => $rateType === 1 ? round((float)$i['value']) : round((float)$i['value'], 2),
                ];
            }, $items);
        };

        $out = [];
        foreach ($chosen as $key => $pick) {
            $rule = $pick['rule'];
            if (!$rule) {
                $out[$key] = [
                    'rule_id' => 0,
                    'rule_name' => '系统默认（平台10%）',
                    'source' => 'default',
                    'sku_unique' => '',
                    'cost_template_id' => 0,
                    'items' => self::DEFAULT_ITEMS,
                ];
                continue;
            }
            $items = $itemsMap[(int)$rule['rule_id']] ?? [];
            $out[$key] = [
                'rule_id' => (int)$rule['rule_id'],
                'rule_name' => (string)$rule['rule_name'],
                'source' => $pick['source'],
                'sku_unique' => '',
                'cost_template_id' => (int)($rule['cost_template_id'] ?? 0),
                'items' => $normalize($items ?: self::DEFAULT_ITEMS),
            ];
        }
        return $out;
    }

    /**
     * 区间/上限配置（后台设置页读取；DB 参数缺失时回落代码常量）
     * DB：eb_meishida_commission_config，group_key=profit，config_type=number，unit=%；
     *     数值即百分数（30 = 30%），由「每食达 → 佣金/推广参数」页直接维护。
     * @param array|null $identity callerIdentity() 结果；null 时按当前请求身份（无请求上下文按 L0 兼容）
     * @return array 原有区间配置 + 权限层级字段（role/editableRoles/ranges/needAudit/scope/disabledRoles/override）
     */
    public function limitConfig(array $identity = null): array
    {
        if ($identity === null) $identity = $this->normalizeIdentityOption(null);
        $level = (string)($identity['level'] ?? 'L0');
        if (!isset(self::LEVEL_NAMES[$level])) $level = 'L0';
        if (isset($this->limitCache[$level])) return $this->limitCache[$level];

        $cfg = $this->configValues();
        $int = function (string $key, int $default) use ($cfg): int {
            if (!isset($cfg[$key]) || !is_numeric($cfg[$key])) return $default;
            return max(0, (int)round((float)$cfg[$key]));
        };

        $salesmanMin = $int('profit.salesman_platform_min', self::SALESMAN_PLATFORM_MIN);
        $salesmanMax = $int('profit.salesman_platform_max', self::SALESMAN_PLATFORM_MAX);
        if ($salesmanMin > $salesmanMax) {
            // 配置异常：回落常量，避免把保存链路卡死
            $salesmanMin = self::SALESMAN_PLATFORM_MIN;
            $salesmanMax = self::SALESMAN_PLATFORM_MAX;
        }
        $salesmanDefault = max($salesmanMin, min($salesmanMax, $int('profit.salesman_default', self::SALESMAN_DEFAULT)));
        $overrideMin = $int('profit.salesman_override_min', self::SALESMAN_OVERRIDE_MIN);
        $overrideMax = $int('profit.salesman_override_max', self::SALESMAN_OVERRIDE_MAX);
        if ($overrideMin > $overrideMax) {
            $overrideMin = self::SALESMAN_OVERRIDE_MIN;
            $overrideMax = self::SALESMAN_OVERRIDE_MAX;
        }

        $target = $int('profit.target_total', self::DEFAULT_TARGET_TOTAL);
        if ($target <= 0 || $target > self::HARD_TOTAL) $target = self::DEFAULT_TARGET_TOTAL;
        $audit = $int('profit.audit_total', self::AUDIT_TOTAL);
        if ($audit <= 0 || $audit > self::HARD_TOTAL) $audit = self::AUDIT_TOTAL;
        $merchantRestMin = $int('profit.merchant_rest_min', self::MERCHANT_REST_MIN);
        if ($merchantRestMin < 0 || $merchantRestMin > self::HARD_TOTAL) $merchantRestMin = self::MERCHANT_REST_MIN;

        $roles = [];
        foreach (self::ROLE_NAMES as $key => $name) {
            $base = self::ROLE_LIMITS[$key] ?? ['min' => 0, 'max' => self::HARD_TOTAL, 'default' => 0, 'weight' => 0];
            if ($key === 'salesman') {
                $roles[] = [
                    'role_key' => $key,
                    'role_name' => $name,
                    'min' => $salesmanMin,
                    'max' => $salesmanMax,
                    'default' => $salesmanDefault,
                    'weight' => (int)$base['weight'],
                    'adjustable' => true,
                    'upper_configurable' => true,
                    'override_min' => $overrideMin,
                    'override_max' => $overrideMax,
                ];
                continue;
            }
            $defaultMax = (int)$base['max'];
            if (in_array($key, ['leader', 'leader_l1', 'leader_l2'], true)) {
                $defaultMax = min($defaultMax, $int('profit.role_max_leader', self::LEADER_GROUP_CAP));
            }
            $max = $int('profit.role_max_' . $key, $defaultMax);
            if ($max > self::HARD_TOTAL) $max = self::HARD_TOTAL;
            $roles[] = [
                'role_key' => $key,
                'role_name' => $name,
                'min' => (int)$base['min'],
                'max' => $max,
                'default' => min($max, (int)$base['default']),
                'weight' => (int)$base['weight'],
                'adjustable' => true,
                'upper_configurable' => false,
            ];
        }

        // 身份维度：L0 全角色 0%–100%（老板拍板：平台最高权限，任意角色任意比例）；
        // 其余层级按平台下发区间（salesman 30%–60% 等），L4 仅分销员 10%–60%。
        $editable = $this->levelEditableRoles($level);
        foreach ($roles as &$row) {
            $row['editable'] = in_array($row['role_key'], $editable, true);
            $row['reason'] = $row['editable'] ? '' : $this->roleDenyReason($level, $row['role_key']);
            if ($level === 'L0') {
                $row['min'] = 0;
                $row['max'] = self::HARD_TOTAL;
                $row['editable'] = true;
                $row['reason'] = '';
            } elseif ($level === 'L4' && $row['role_key'] === 'salesman') {
                $row['min'] = $overrideMin;
                $row['max'] = $overrideMax;
            }
        }
        unset($row);

        $ranges = [];
        $disabledRoles = [];
        foreach ($roles as $row) {
            $ranges[$row['role_key']] = [
                'min' => (int)$row['min'],
                'max' => (int)$row['max'],
                'default' => (int)$row['default'],
                'editable' => (bool)$row['editable'],
            ];
            if (!$row['editable']) {
                $disabledRoles[] = [
                    'role_key' => $row['role_key'],
                    'role_name' => $row['role_name'],
                    'reason' => (string)$row['reason'],
                ];
            }
        }

        $config = [
            'version' => '2026-12-12',
            'hard_total' => self::HARD_TOTAL,
            'target_total' => $target,
            'target_options' => [self::DEFAULT_TARGET_TOTAL, self::HARD_TOTAL],
            'audit_total' => $audit,
            'merchant_floor' => self::HARD_TOTAL - $target,
            'merchant_rest_min' => $merchantRestMin,
            'salesman' => [
                'default' => $salesmanDefault,
                'platform_min' => $salesmanMin,
                'platform_max' => $salesmanMax,
                'override_min' => $overrideMin,
                'override_max' => $overrideMax,
            ],
            'groups' => [
                'leader' => ['roles' => ['leader', 'leader_l1', 'leader_l2'], 'max' => self::LEADER_GROUP_CAP],
            ],
            'roles' => $roles,
            'config_source' => $cfg ? 'db+const' : 'const',
            // ↓ 权限层级扩展（GET .../profit/rule/limits 返回）
            'role' => $level,
            'role_name' => self::LEVEL_NAMES[$level],
            'portal' => (string)($identity['portal'] ?? ''),
            'editableRoles' => $editable,
            'ranges' => $ranges,
            'needAudit' => (bool)($identity['need_audit'] ?? self::LEVEL_NEED_AUDIT[$level]),
            'scope' => $identity['scope'] ?? ['type' => 'all', 'label' => '全部范围'],
            'disabledRoles' => $disabledRoles,
            'override' => [
                'enabled' => in_array($level, ['L0', 'L1'], true),
                'min' => $overrideMin,
                'max' => $overrideMax,
                'note' => '上级仅可为直接下属分销员设置 10%–60%，且不得超出品牌/平台已设上限',
            ],
        ];
        $config['default_items'] = $this->defaultItems($config);
        $this->limitCache[$level] = $config;
        return $config;
    }

    /**
     * 设置页「恢复默认」：平台 + 分销员两行（默认合计 40%，其余归商户）
     * 按调用者可编辑角色过滤（如 L1 不可设平台分成，仅返回可编辑角色）。
     * @param array $limits limitConfig() 结果；空数组时按常量兜底
     */
    public function defaultItems(array $limits = []): array
    {
        if (!$limits || empty($limits['roles'])) {
            return [
                ['role_key' => 'platform', 'role_name' => '平台', 'rate_type' => 1, 'calc_mode' => 1, 'value' => 10],
                ['role_key' => 'salesman', 'role_name' => '分销员', 'rate_type' => 1, 'calc_mode' => 1, 'value' => self::SALESMAN_DEFAULT],
            ];
        }
        $picked = [];
        foreach ($limits['roles'] as $row) {
            if (empty($row['editable'])) continue;
            if (!in_array($row['role_key'], ['platform', 'salesman'], true)) continue;
            $picked[] = [
                'role_key' => $row['role_key'],
                'role_name' => $row['role_name'],
                'rate_type' => 1,
                'calc_mode' => 1,
                'value' => (int)$row['default'],
            ];
        }
        if (!$picked) {
            // 兜底：取第一个可编辑角色的默认值（如 L4 只可编分销员）
            foreach ($limits['roles'] as $row) {
                if (empty($row['editable'])) continue;
                $picked[] = [
                    'role_key' => $row['role_key'],
                    'role_name' => $row['role_name'],
                    'rate_type' => 1,
                    'calc_mode' => 1,
                    'value' => (int)$row['default'],
                ];
                break;
            }
        }
        return $picked;
    }

    /**
     * 动态归一：固定角色（本次编辑/锁定）不动，其余角色按既有权重重新分摊到目标合计。
     * 权重：优先取角色当前值（既有权重），为 0 时用角色默认权重，仍为 0 则平均。
     * 取整：先 floor，再最大余数法补点（余数大者先 +1，余数相同按角色顺序），
     *       保证整数、合计确定、可复现；上下限做夹逼（water-filling）。
     * @param array $items [['role_key'=>'xxx','value'=>N, ...], ...]
     * @param array $options target_total / edited_role / locked / range_mode / identity（权限层级）
     * @return array{items:array,total:int,merchant_rest:int,target_total:int,shortfall:int,over:int,warnings:array}
     */
    public function normalize(array $items, array $options = []): array
    {
        $limits = $this->limitConfig($this->normalizeIdentityOption($options['identity'] ?? null));
        $meta = [];
        foreach ($limits['roles'] as $row) $meta[$row['role_key']] = $row;
        $target = (int)($options['target_total'] ?? 0);
        if ($target <= 0 || $target > self::HARD_TOTAL) $target = (int)$limits['target_total'];
        $editedRole = (string)($options['edited_role'] ?? '');
        $locked = is_array($options['locked'] ?? null) ? array_map('strval', $options['locked']) : [];
        $rangeMode = (string)($options['range_mode'] ?? 'platform') === 'override' ? 'override' : 'platform';
        $warnings = [];

        $fixed = [];
        $adjust = [];
        foreach (array_values($items) as $idx => $it) {
            if (!is_array($it)) continue;
            $role = (string)($it['role_key'] ?? '');
            if (!isset($meta[$role])) {
                $warnings[] = '未知角色已忽略：' . $role;
                continue;
            }
            if (isset($fixed[$role]) || isset($adjust[$role])) {
                $warnings[] = '角色重复已合并：' . $meta[$role]['role_name'];
                continue;
            }
            $value = (int)round((float)($it['value'] ?? 0));
            if ($value < 0) $value = 0;
            $isFixed = ($editedRole !== '' && $role === $editedRole) || in_array($role, $locked, true);
            if ($isFixed) {
                $fixed[$role] = $value;
                continue;
            }
            $range = $this->roleRange($role, $limits, $rangeMode);
            $weight = $value > 0 ? (float)$value : (float)($meta[$role]['weight'] ?? 0);
            // 兼容存量越界值：不因联动而静默改写，越界交由保存校验提示
            $adjust[$role] = [
                'current' => $value,
                'weight' => $weight > 0 ? $weight : 1.0,
                'min' => min($range['min'], $value),
                'max' => max($range['max'], $value),
            ];
        }

        $fixedSum = array_sum($fixed);
        $shortfall = 0;
        $over = 0;
        $values = [];
        if ($adjust) {
            $minSum = 0;
            $maxSum = 0;
            foreach ($adjust as $row) {
                $minSum += (int)$row['min'];
                $maxSum += (int)$row['max'];
            }
            $need = $target - $fixedSum;
            if ($need < $minSum) {
                $allocated = $minSum;
                $over = $minSum - $need;
                $warnings[] = '其余角色下限合计 ' . $minSum . '%，高于目标剩余 ' . max(0, $need)
                    . '%，已按下限保留，合计超出目标 ' . $over . '%';
            } elseif ($need > $maxSum) {
                $allocated = $maxSum;
                $shortfall = $need - $maxSum;
                $warnings[] = '其余角色上限合计 ' . $maxSum . '%，不足以补满目标，剩余 '
                    . $shortfall . '% 归商户（角色合计 ' . ($fixedSum + $maxSum) . '%）';
            } else {
                $allocated = $need;
            }
            $current = [];
            foreach ($adjust as $role => $row) $current[$role] = (int)$row['current'];
            $values = $this->redistribute($current, $allocated, $adjust);
            $values = $this->clampGroupCaps($values, $adjust, $limits);
        } else {
            $shortfall = max(0, $target - $fixedSum);
            $over = max(0, $fixedSum - $target);
        }

        $out = [];
        $emitted = [];
        $total = 0;
        foreach (array_values($items) as $it) {
            if (!is_array($it)) continue;
            $role = (string)($it['role_key'] ?? '');
            if (!isset($meta[$role]) || isset($emitted[$role])) continue;
            $emitted[$role] = true;
            if (isset($fixed[$role])) {
                $row = $it;
                $row['value'] = $fixed[$role];
            } elseif (isset($values[$role])) {
                $row = $it;
                $row['value'] = $values[$role];
            } else {
                continue;
            }
            $total += (int)$row['value'];
            $out[] = $row;
        }

        return [
            'items' => $out,
            'total' => $total,
            'merchant_rest' => self::HARD_TOTAL - $total,
            'target_total' => $target,
            'shortfall' => $shortfall,
            'over' => $over,
            'warnings' => $warnings,
        ];
    }

    /**
     * 组内合计上限夹逼（如团长合计 ≤15%）：超出部分从组内可调角色按当前值从大到小削减，
     * 再按权重回补给组外可调角色；无容量可接时角色合计相应减少（剩余归商户）。
     */
    private function clampGroupCaps(array $values, array $adjust, array $limits): array
    {
        $groups = $limits['groups'] ?? [];
        foreach ($groups as $group) {
            $roles = $group['roles'] ?? [];
            $cap = (int)($group['max'] ?? 0);
            if ($cap <= 0 || !$roles) continue;
            $inGroup = [];
            $sum = 0;
            foreach ($roles as $role) {
                if (!isset($adjust[$role]) || !isset($values[$role])) continue;
                $inGroup[] = $role;
                $sum += (int)$values[$role];
            }
            if (!$inGroup) continue;
            $excess = $sum - $cap;
            if ($excess <= 0) continue;
            $freed = 0;
            usort($inGroup, function ($a, $b) use ($values) {
                if ((int)$values[$a] !== (int)$values[$b]) return (int)$values[$b] <=> (int)$values[$a];
                return 0;
            });
            foreach ($inGroup as $role) {
                if ($excess <= 0) break;
                $reduce = min($excess, (int)$values[$role]);
                $values[$role] = (int)$values[$role] - $reduce;
                $excess -= $reduce;
                $freed += $reduce;
            }
            if ($freed <= 0) continue;
            $weights = [];
            $rooms = [];
            foreach ($adjust as $role => $row) {
                if (in_array($role, $roles, true)) continue;
                $room = (int)$row['max'] - (int)($values[$role] ?? 0);
                if ($room <= 0) continue;
                $weights[$role] = (float)$row['weight'];
                $rooms[$role] = $room;
            }
            if (!$rooms) continue;
            $extra = $this->apportion($freed, $weights, $rooms);
            foreach ($extra as $role => $add) {
                $values[$role] = (int)($values[$role] ?? 0) + (int)$add;
            }
        }
        return $values;
    }

    /**
     * 保存前校验（前端预校验 + 本方法 = 双校验，本方法权威）
     * 校验顺序（老板拍板）：① 层级权限（该身份可编辑角色）→ ② 角色区间（分销员平台 30–60 /
     *         上级覆盖 10–60）→ ③ 团长组合计 ≤15% → ④ 角色合计 ≤100% 硬上限 → ⑤ >90% 审核线
     * @param array $options range_mode / identity（callerIdentity 结果）
     * @return array{items:array,total:int,merchant_rest:int,need_audit:bool,audit_reason:string,audit_total:int,role:string}
     */
    public function validateItems(array $items, array $options = []): array
    {
        $identity = $this->normalizeIdentityOption($options['identity'] ?? null);
        $level = (string)$identity['level'];
        $limits = $this->limitConfig($identity);
        $rangeMode = (string)($options['range_mode'] ?? 'platform') === 'override' ? 'override' : 'platform';
        if (!is_array($items) || !$items) throw new ValidateException('至少配置一个角色');

        $editable = array_flip($limits['editableRoles']);
        $clean = [];
        $seen = [];
        $total = 0;
        $groupSums = [];
        foreach ($items as $it) {
            if (!is_array($it)) throw new ValidateException('角色配置格式错误');
            $role = trim((string)($it['role_key'] ?? ''));
            if (!isset(self::ROLE_NAMES[$role])) throw new ValidateException('角色无效：' . $role);
            // ① 层级权限：该身份是否可编辑此角色
            if (!isset($editable[$role])) {
                $reason = $this->roleDenyReason($level, $role);
                throw new ValidateException(sprintf(
                    '当前身份（%s）无权设置「%s」分佣比例%s',
                    self::LEVEL_NAMES[$level],
                    self::ROLE_NAMES[$role],
                    $reason !== '' ? '：' . $reason : ''
                ));
            }
            if (isset($seen[$role])) {
                throw new ValidateException('角色「' . self::ROLE_NAMES[$role] . '」重复配置，同一角色只能一行');
            }
            $seen[$role] = true;
            $rateType = (int)($it['rate_type'] ?? 1) === 2 ? 2 : 1;
            if ($rateType === 2) throw new ValidateException('定额分润已停用，请按利润比例配置或走费用/补贴');
            if (!is_numeric($it['value'] ?? null)) {
                throw new ValidateException(self::ROLE_NAMES[$role] . '比例必须是数字');
            }
            $value = (int)round((float)$it['value']);
            if ($value < 0) throw new ValidateException(self::ROLE_NAMES[$role] . '比例不能为负');
            // ② 角色区间（按调用者身份下发）
            $range = $this->roleRange($role, $limits, $rangeMode);
            if ($value < $range['min'] || $value > $range['max']) {
                $suffix = '';
                if ($role === 'salesman' && $level !== 'L0') {
                    $suffix = '（平台授权区间 ' . $range['min'] . '%–' . $range['max']
                        . '%；上级可自定义 ' . (int)$limits['salesman']['override_min'] . '%–'
                        . (int)$limits['salesman']['override_max'] . '%）';
                }
                throw new ValidateException(sprintf(
                    '%s比例 %d%% 超出当前身份（%s）允许区间 %d%%–%d%%%s',
                    self::ROLE_NAMES[$role],
                    $value,
                    self::LEVEL_NAMES[$level],
                    $range['min'],
                    $range['max'],
                    $suffix
                ));
            }
            $total += $value;
            if (isset(self::ROLE_GROUP[$role])) {
                $group = self::ROLE_GROUP[$role];
                $groupSums[$group] = ($groupSums[$group] ?? 0) + $value;
            }
            $clean[] = [
                'role_key' => $role,
                'role_name' => self::ROLE_NAMES[$role],
                'rate_type' => 1,
                'calc_mode' => 1,
                'value' => $value,
                'sort' => count($clean),
            ];
        }
        // ③ 团长组合计上限
        foreach ($groupSums as $group => $sum) {
            if (isset(self::GROUP_CAPS[$group]) && $sum > self::GROUP_CAPS[$group]) {
                throw new ValidateException('团长合计 ' . $sum . '% 超过上限 ' . self::GROUP_CAPS[$group] . '%');
            }
        }
        // ④ 合计 100% 硬上限
        if ($total > self::HARD_TOTAL) {
            throw new ValidateException(
                '角色比例合计 ' . $total . '% 超过硬上限 ' . self::HARD_TOTAL . '%，请调低后再保存'
            );
        }
        // ⑤ 审核判定（2026-12-12 修正，避免「归一目标=审核线必然触发」缺陷）：
        //   · 单角色超区间、角色合计 >100% —— 上面已直接拒绝，不属审核；
        //   · 商户留存（100−角色合计）低于平台配置下限 merchant_rest_min → 转平台审核；
        //   · 身份层级（L1/L2）调整一律转平台审核（forceAudit，沿用）；
        //   · 兼容旧审核线：仅当 audit_total >= target_total 时才以「合计超审核线」为审核判据；
        //     audit_total < target_total 时不再因归一目标本身触发审核。
        $auditTotal = (int)($limits['audit_total'] ?? self::AUDIT_TOTAL);
        $targetTotal = (int)($limits['target_total'] ?? self::DEFAULT_TARGET_TOTAL);
        $merchantRestMin = (int)($limits['merchant_rest_min'] ?? self::MERCHANT_REST_MIN);
        $merchantRest = self::HARD_TOTAL - $total;
        $forceAudit = !empty($limits['needAudit']);
        $needAudit = $forceAudit || ($merchantRest < $merchantRestMin);
        $auditReason = $needAudit ? ($forceAudit ? 'identity' : 'merchant_rest') : '';
        // 旧审核线：合计 > 审核线且「未达归一目标」才转审；达到归一目标本身不因审核线触发
        // （归一目标=100、审核线=90 时：95% 转审；100% 不转审，除非商户留存低于下限或身份强制审核）
        if (!$needAudit && $total > $auditTotal && ($auditTotal >= $targetTotal || $total < $targetTotal)) {
            $needAudit = true;
            $auditReason = 'total';
        }
        return [
            'items' => $clean,
            'total' => $total,
            'merchant_rest' => $merchantRest,
            'need_audit' => $needAudit,
            'audit_reason' => $auditReason,
            'audit_total' => $auditTotal,
            'target_total' => $targetTotal,
            'merchant_rest_min' => $merchantRestMin,
            'role' => $level,
        ];
    }

    /** DB 区间参数（缺失/异常时返回空数组，调用方回落常量）；一次请求只查一次 */
    private function configValues(): array
    {
        if (is_array($this->configCache)) return $this->configCache;
        $keys = [
            'profit.salesman_default', 'profit.salesman_platform_min', 'profit.salesman_platform_max',
            'profit.salesman_override_min', 'profit.salesman_override_max',
            'profit.target_total', 'profit.audit_total', 'profit.merchant_rest_min',
            'profit.role_max_platform', 'profit.role_max_province', 'profit.role_max_city',
            'profit.role_max_service_provider', 'profit.role_max_leader',
            'profit.role_max_leader_l1', 'profit.role_max_leader_l2',
            'profit.auth_l1_roles', 'profit.auth_l2_roles', 'profit.auth_l3_roles', 'profit.auth_l4_roles',
        ];
        $out = [];
        try {
            $repo = app()->make(MeishidaCommissionConfigRepository::class);
            foreach ($keys as $key) {
                $row = $repo->get($key);
                if ($row && isset($row['value'])) $out[$key] = $row['value'];
            }
        } catch (\Throwable $e) {
            // 配置表缺失/异常：回落代码常量，不阻断分润规则保存
            $out = [];
        }
        $this->configCache = $out;
        return $out;
    }

    /** 角色允许区间；$rangeMode=override 时仅分销员走上级自定义区间 10%–60% */
    private function roleRange(string $role, array $limits, string $rangeMode = 'platform'): array
    {
        foreach ($limits['roles'] as $row) {
            if ($row['role_key'] !== $role) continue;
            if ($role === 'salesman' && $rangeMode === 'override') {
                return ['min' => (int)$row['override_min'], 'max' => (int)$row['override_max']];
            }
            return ['min' => (int)$row['min'], 'max' => (int)$row['max']];
        }
        throw new ValidateException('角色无效：' . $role);
    }

    // ==================================================================
    // 权限层级：调用者身份识别 + 层级约束
    // ==================================================================

    /**
     * 识别调用者身份（层级权限）
     * - admin 平台后台：level=0 → L0 平台超管；is_agent=1 → L2 区域合伙人/代理；其余 → L1 平台运营
     * - merchant 商户后台：→ L3 商户管理员（本店范围）
     * - upper 上级身份（覆盖表录入/校验，由上下文显式传入 parent_role/parent_uid）→ L4
     * @param string $portal admin|merchant|upper
     * @param array $context 显式上下文（覆盖表上级身份/单元测试）：level/mer_id/region_ids/admin_id/upper_uid/upper_role
     */
    public function callerIdentity(string $portal = 'admin', array $context = []): array
    {
        if ($context) {
            return $this->buildIdentity((string)($context['level'] ?? 'L0'), $portal, $context);
        }
        $request = request();
        if ($portal === 'merchant') {
            return $this->buildIdentity('L3', 'merchant', [
                'admin_id' => (int)$request->adminId(),
                'mer_id' => (int)$request->merId(),
            ]);
        }
        $admin = $request->adminInfo();
        if (!$admin) throw new ValidateException('无法识别操作者身份，请重新登录');
        $level = (int)$admin->level;
        if ($level === 0) {
            return $this->buildIdentity('L0', 'admin', [
                'admin_id' => (int)$request->adminId(),
                'account' => (string)($admin->account ?? ''),
            ]);
        }
        if ((int)($admin->is_agent ?? 0) === 1) {
            return $this->buildIdentity('L2', 'admin', [
                'admin_id' => (int)$request->adminId(),
                'account' => (string)($admin->account ?? ''),
                'region_ids' => array_map('intval', (array)($admin->region_ids ?? [])),
            ]);
        }
        return $this->buildIdentity('L1', 'admin', [
            'admin_id' => (int)$request->adminId(),
            'account' => (string)($admin->account ?? ''),
        ]);
    }

    /** 构造层级身份结构 */
    private function buildIdentity(string $level, string $portal, array $ctx = []): array
    {
        if (!isset(self::LEVEL_NAMES[$level])) $level = 'L0';
        $scope = [
            'L0' => ['type' => 'all', 'label' => '全部范围（全局/品牌级/商品级）'],
            'L1' => ['type' => 'authorized', 'label' => '平台下发授权范围（品牌级/商品级，不含全局规则）'],
            'L2' => [
                'type' => 'region',
                'label' => '本区域品牌范围',
                'region_ids' => array_map('intval', (array)($ctx['region_ids'] ?? [])),
            ],
            'L3' => ['type' => 'merchant', 'label' => '本品牌范围', 'mer_id' => (int)($ctx['mer_id'] ?? 0)],
            'L4' => [
                'type' => 'subordinate',
                'label' => '直接下属分销员范围',
                'upper_role' => (string)($ctx['upper_role'] ?? ''),
                'upper_uid' => (int)($ctx['upper_uid'] ?? 0),
            ],
        ][$level];
        return [
            'level' => $level,
            'role_name' => self::LEVEL_NAMES[$level],
            'portal' => $portal,
            'need_audit' => (bool)self::LEVEL_NEED_AUDIT[$level],
            'editable_roles' => $this->levelEditableRoles($level),
            'scope' => $scope,
            'admin_id' => (int)($ctx['admin_id'] ?? 0),
            'account' => (string)($ctx['account'] ?? ''),
            'mer_id' => (int)($ctx['mer_id'] ?? 0),
            'region_ids' => array_map('intval', (array)($ctx['region_ids'] ?? [])),
            'upper_uid' => (int)($ctx['upper_uid'] ?? 0),
            'upper_role' => (string)($ctx['upper_role'] ?? ''),
        ];
    }

    /** 层级可编辑角色（L0 全角色；其余读 DB 参数 profit.auth_l*_roles，缺失回落常量） */
    private function levelEditableRoles(string $level): array
    {
        if ($level === 'L0') return array_keys(self::ROLE_NAMES);
        $fallback = self::LEVEL_ROLE_SETS[$level] ?? [];
        $cfg = $this->configValues();
        $key = 'profit.auth_' . strtolower($level) . '_roles';
        if (isset($cfg[$key])) {
            $decoded = json_decode((string)$cfg[$key], true);
            if (is_array($decoded) && $decoded) {
                $out = [];
                foreach ($decoded as $role) {
                    $role = (string)$role;
                    if (isset(self::ROLE_NAMES[$role]) && !in_array($role, $out, true)) $out[] = $role;
                }
                if ($out) return $out;
            }
        }
        return $fallback;
    }

    /** 当前层级不可编辑某角色的原因（后台置灰提示/后端报错文案） */
    private function roleDenyReason(string $level, string $role): string
    {
        if ($level === 'L0') return '';
        if (isset(self::LEVEL_ROLE_DENY_REASON[$level][$role])) {
            return self::LEVEL_ROLE_DENY_REASON[$level][$role];
        }
        $name = self::ROLE_NAMES[$role] ?? $role;
        if ($level === 'L4') return '上级仅可为直接下属分销员设置比例，不可设置' . $name;
        return $name . '比例不在当前身份（' . self::LEVEL_NAMES[$level] . '）的授权范围内';
    }

    /**
     * 归一化身份入参：数组且带 level 时直接使用；否则按当前请求身份；无请求上下文时按 L0 兼容
     */
    private function normalizeIdentityOption($identity): array
    {
        if (is_array($identity) && isset($identity['level'])) {
            $level = (string)$identity['level'];
            if (!isset(self::LEVEL_NAMES[$level])) $level = 'L0';
            return $this->buildIdentity($level, (string)($identity['portal'] ?? ''), $identity);
        }
        try {
            return $this->callerIdentity('admin');
        } catch (\Throwable $e) {
            return $this->buildIdentity('L0', '');
        }
    }

    /**
     * 保存前作用范围校验（老板拍板：其余角色只可在授权范围内调整）
     * L0 不限；L1 不可设全局规则；L2 仅本区域商户；L3 仅本店；L4 不可直接编辑规则（走覆盖表）
     */
    private function assertRuleScope(array $identity, int $merId, int $productId): void
    {
        $level = (string)($identity['level'] ?? 'L0');
        if ($level === 'L0') return;
        if ($level === 'L4') {
            throw new ValidateException('上级身份不可直接编辑分润规则，请使用「上级自定义比例」');
        }
        if ($level === 'L1') {
            if ($merId <= 0) {
                throw new ValidateException('平台运营仅可在平台下发授权范围内调整品牌级/商品级规则，全局规则仅平台超管可设');
            }
            return;
        }
        if ($level === 'L2') {
            if ($merId <= 0) {
                throw new ValidateException('区域合伙人仅可调整本区域品牌的规则，不能设置全局规则');
            }
            $regionIds = array_map('intval', (array)($identity['region_ids'] ?? []));
            $merchantRegion = (int)Db::name('merchant')->where('mer_id', $merId)->value('region_id');
            if (!$regionIds || !in_array($merchantRegion, $regionIds, true)) {
                throw new ValidateException('品牌（ID:' . $merId . '）不在您的区域范围内，无权调整');
            }
            return;
        }
        if ($level === 'L3') {
            $ownMerId = (int)($identity['mer_id'] ?? 0);
            if ($ownMerId > 0 && $merId !== $ownMerId) {
                throw new ValidateException('品牌管理员只能设置本品牌分润规则');
            }
        }
    }

    /**
     * 整数配额分摊（最大余数法）：把 $amount 按权重分到各角色的剩余空间，
     * 每轮先 floor 再按小数余数从大到小补点（余数相同按角色顺序），容量不足时返回部分结果。
     * @param int $amount 待分摊量（非负）
     * @param array $weights [role_key => float]
     * @param array $rooms [role_key => int] 剩余可分配空间
     * @return array [role_key => int] 合计 = min($amount, Σrooms)
     */
    public function apportion(int $amount, array $weights, array $rooms): array
    {
        $alloc = [];
        $keys = array_keys($rooms);
        foreach ($keys as $key) $alloc[$key] = 0;
        $left = $amount;
        $guard = 0;
        while ($left > 0 && $guard < 200) {
            $guard++;
            $active = [];
            $totalWeight = 0.0;
            foreach ($keys as $idx => $key) {
                $room = (int)$rooms[$key] - $alloc[$key];
                if ($room <= 0) continue;
                $weight = isset($weights[$key]) ? (float)$weights[$key] : 0.0;
                if ($weight <= 0) $weight = 1.0;
                $active[] = ['key' => $key, 'weight' => $weight, 'index' => $idx];
                $totalWeight += $weight;
            }
            if (!$active || $totalWeight <= 0) break;

            $moved = 0;
            $fractions = [];
            foreach ($active as $entry) {
                $key = $entry['key'];
                $room = (int)$rooms[$key] - $alloc[$key];
                $raw = $left * $entry['weight'] / $totalWeight;
                $int = (int)floor($raw);
                $fractions[] = ['key' => $key, 'fraction' => $raw - $int, 'index' => $entry['index']];
                $give = min($int, $room);
                if ($give <= 0) continue;
                $alloc[$key] += $give;
                $moved += $give;
            }
            if ($moved > 0) {
                $left -= $moved;
                if ($left <= 0) break;
            }
            usort($fractions, function ($a, $b) {
                if (abs($a['fraction'] - $b['fraction']) > 1e-9) {
                    return $a['fraction'] < $b['fraction'] ? 1 : -1;
                }
                return $a['index'] <=> $b['index'];
            });
            foreach ($fractions as $entry) {
                if ($left <= 0) break;
                $key = $entry['key'];
                if ((int)$rooms[$key] - $alloc[$key] <= 0) continue;
                $alloc[$key]++;
                $left--;
                $moved++;
            }
            if ($moved <= 0) break;
        }
        return $alloc;
    }

    /**
     * 按既有权重再分配：current 基础上把可调角色合计调到 targetSum。
     * 增大时按权重分到各自剩余空间，减小时按当前值比例回收；取整用最大余数法。
     * @param array $current [role_key => int]
     * @param int $targetSum 可调角色目标合计
     * @param array $roles [role_key => ['weight'=>float,'min'=>int,'max'=>int]]
     * @return array [role_key => int]
     */
    private function redistribute(array $current, int $targetSum, array $roles): array
    {
        $values = [];
        $sum = 0;
        foreach ($roles as $key => $row) {
            $value = (int)($current[$key] ?? (int)$row['min']);
            if ($value < (int)$row['min']) $value = (int)$row['min'];
            if ($value > (int)$row['max']) $value = (int)$row['max'];
            $values[$key] = $value;
            $sum += $value;
        }
        $delta = $targetSum - $sum;
        if ($delta === 0) return $values;
        $grow = $delta > 0;
        $weights = [];
        $rooms = [];
        foreach ($roles as $key => $row) {
            // 既有权重：优先当前值，为 0 时用角色默认权重
            $weights[$key] = $values[$key] > 0
                ? (float)$values[$key]
                : ((float)$row['weight'] > 0 ? (float)$row['weight'] : 1.0);
            $rooms[$key] = $grow
                ? ((int)$row['max'] - $values[$key])
                : ($values[$key] - (int)$row['min']);
        }
        $alloc = $this->apportion(abs($delta), $weights, $rooms);
        foreach ($alloc as $key => $amount) {
            if ($amount <= 0) continue;
            $values[$key] += $grow ? $amount : -$amount;
        }
        return $values;
    }

    /**
     * 保存规则（新建版本；同 scope+product+sku 自动停用旧版本）
     * 权限层级：先按调用者身份做作用范围校验（L1 不可全局 / L2 仅本区域 / L3 仅本店 / L4 走覆盖表），
     *           再做「层级权限 → 角色区间 → 100% 硬上限 → 审核线」校验；L1/L2 调整强制转平台审核。
     * 新增可选入参（动态区间引擎）：
     *   normalize=1 时服务端先按目标合计归一（target_total / edited_role / range_mode）；
     *   不传 normalize 时按客户端回写比例保存，再做权威校验（区间/合计/团长合计）。
     * @param array|null $identity callerIdentity() 结果（null=按当前请求身份）
     */
    public function save(array $data, int $operatorId = 0, array $identity = null): array
    {
        $identity = $this->normalizeIdentityOption($identity);
        $level = (string)$identity['level'];
        $merId = (int)($data['mer_id'] ?? 0);
        $productId = (int)($data['product_id'] ?? 0);
        $skuUnique = trim((string)($data['sku_unique'] ?? ''));
        $name = trim((string)($data['rule_name'] ?? ''));
        if ($name === '') throw new ValidateException('规则名必填');
        $this->assertRuleScope($identity, $merId, $productId);
        if ($productId > 0) {
            $product = Db::name('store_product')->where('product_id', $productId)->field('mer_id')->find();
            if (!$product) throw new ValidateException('商品不存在');
            if ($merId > 0 && (int)$product['mer_id'] !== $merId) throw new ValidateException('商品不属于当前品牌');
            if ($skuUnique !== '' && !Db::name('store_product_attr_value')
                ->where('product_id', $productId)->where('unique', $skuUnique)->count()) {
                throw new ValidateException('SKU 不存在：' . $skuUnique);
            }
        } else {
            $skuUnique = '';
        }
        $items = $data['items'] ?? [];
        if (!is_array($items) || !$items) throw new ValidateException('至少配置一个角色');

        $rangeMode = (string)($data['range_mode'] ?? 'platform') === 'override' ? 'override' : 'platform';
        if (!empty($data['normalize'])) {
            $normalized = $this->normalize($items, [
                'target_total' => (int)($data['target_total'] ?? 0),
                'edited_role' => (string)($data['edited_role'] ?? ''),
                'range_mode' => $rangeMode,
                'identity' => $identity,
            ]);
            $items = $normalized['items'];
        }
        $checked = $this->validateItems($items, ['range_mode' => $rangeMode, 'identity' => $identity]);
        $clean = $checked['items'];
        $totalRate = (int)$checked['total'];
        $needAudit = (bool)$checked['need_audit'];
        $auditTotal = (int)$checked['audit_total'];
        $auditReason = (string)($checked['audit_reason'] ?? '');
        $merchantRest = (int)$checked['merchant_rest'];
        $merchantRestMin = (int)($checked['merchant_rest_min'] ?? self::MERCHANT_REST_MIN);
        $auditRemark = '';
        if ($needAudit) {
            if ($auditReason === 'identity') {
                $auditRemark = self::LEVEL_NAMES[$level] . '调整分润规则，待平台审核';
            } elseif ($auditReason === 'merchant_rest') {
                $auditRemark = '商户留存 ' . $merchantRest . '% 低于下限 ' . $merchantRestMin . '%，待平台审核';
            } else {
                $auditRemark = '角色合计 ' . $totalRate . '% 超过审核线 ' . $auditTotal . '%，待平台审核';
            }
        }

        $from = $data['effective_from'] ?? null;
        $to = $data['effective_to'] ?? null;
        if ($from === '' || $from === '0000-00-00') $from = null;
        if ($to === '' || $to === '0000-00-00') $to = null;

        $now = date('Y-m-d H:i:s');
        $version = (int)Db::name(self::RULE_TABLE)->where('mer_id', $merId)->where('product_id', $productId)
            ->where('sku_unique', $skuUnique)->max('version') + 1;

        return Db::transaction(function () use ($merId, $productId, $skuUnique, $name, $clean, $version, $operatorId, $data, $from, $to, $now, $needAudit, $totalRate, $auditTotal, $auditRemark, $auditReason, $level) {
            $ruleId = (int)Db::name(self::RULE_TABLE)->insertGetId([
                'mer_id' => $merId,
                'product_id' => $productId,
                'sku_unique' => $skuUnique,
                'rule_name' => $name,
                'version' => $version,
                'status' => $needAudit ? 0 : 1,
                'audit_status' => $needAudit ? 0 : 1,
                'audit_remark' => $auditRemark,
                'effective_from' => $from,
                'effective_to' => $to,
                'operator_id' => $operatorId,
                'remark' => (string)($data['remark'] ?? ''),
                'create_time' => $now,
                'update_time' => $now,
            ]);
            foreach ($clean as &$row) {
                $row['rule_id'] = $ruleId;
                $row['create_time'] = $now;
                $row['update_time'] = $now;
            }
            unset($row);
            Db::name(self::ITEM_TABLE)->insertAll($clean);
            if ($needAudit) {
                Db::name('meishida_profit_alert')->insert([
                    'type' => 'rule_pending_audit', 'mer_id' => $merId, 'rule_id' => $ruleId,
                    'order_id' => 0, 'status' => 0,
                    'message' => $auditRemark . '（角色合计 ' . $totalRate . '%，' . $level . '）',
                    'create_time' => $now, 'update_time' => $now,
                ]);
            }
            return [
                'rule_id' => $ruleId,
                'version' => $version,
                'pending_audit' => $needAudit,
                'audit_reason' => $needAudit ? $auditReason : '',
                'operator_role' => $level,
                'total_rate' => $totalRate,
                'merchant_rest' => self::HARD_TOTAL - $totalRate,
                'items' => $clean,
            ];
        });
    }

    /** 平台审核待审规则（>90%） */
    public function audit(int $ruleId, int $approve, int $operatorId, string $remark = ''): array
    {
        $rule = Db::name(self::RULE_TABLE)->where('rule_id', $ruleId)->where('is_del', 0)->find();
        if (!$rule) throw new ValidateException('规则不存在');
        if ((int)$rule['audit_status'] !== 0) throw new ValidateException('该规则不在待审核状态');
        $now = date('Y-m-d H:i:s');
        Db::name(self::RULE_TABLE)->where('rule_id', $ruleId)->update([
            'status' => $approve ? 1 : 0,
            'audit_status' => $approve ? 1 : 2,
            'audit_remark' => mb_substr($remark, 0, 255),
            'operator_id' => $operatorId,
            'update_time' => $now,
        ]);
        Db::name('meishida_profit_alert')->where('rule_id', $ruleId)
            ->where('type', 'rule_pending_audit')->update(['status' => 1, 'update_time' => $now]);
        return ['rule_id' => $ruleId, 'approved' => (bool)$approve];
    }

    /** 规则列表 */
    public function lst(array $where = [], int $page = 1, int $limit = 20): array
    {
        $query = Db::name(self::RULE_TABLE)->where('is_del', 0);
        if (isset($where['mer_id'])) $query->where('mer_id', (int)$where['mer_id']);
        if (isset($where['product_id'])) $query->where('product_id', (int)$where['product_id']);
        if (isset($where['sku_unique'])) $query->where('sku_unique', (string)$where['sku_unique']);
        $count = (int)(clone $query)->count();
        $rows = $query->order('rule_id desc')->page($page, $limit)->select()->toArray();
        foreach ($rows as &$row) {
            $row['items'] = Db::name(self::ITEM_TABLE)->where('rule_id', (int)$row['rule_id'])
                ->order('sort asc')->select()->toArray();
            $total = 0;
            foreach ($row['items'] as $item) {
                if ((int)($item['rate_type'] ?? 1) === 1) $total += round((float)$item['value']);
            }
            $row['total_rate'] = (int)$total;
            $row['merchant_rest'] = self::HARD_TOTAL - (int)$total;
            $row['over_hard'] = (int)$total > self::HARD_TOTAL;
        }
        unset($row);
        return ['count' => $count, 'list' => $rows];
    }

    /** 停用规则 */
    public function disable(int $ruleId): array
    {
        Db::name(self::RULE_TABLE)->where('rule_id', $ruleId)->update([
            'status' => 0, 'update_time' => date('Y-m-d H:i:s'),
        ]);
        return ['rule_id' => $ruleId];
    }

    /**
     * 商户留存率（商户销售员提成上限的基数）—— 2026-12-12 提成引擎接入点
     * 口径：订单毛利 = 角色分润 + 商户留存；提成从商户留存出，不挤占角色份额。
     *      只统计「按利润比例」的角色项（rate_type=1 且 calc_mode=1）；
     *      流水比例(calc_mode=2)与定额(rate_type=2)不占留存率口径。
     *      规则缺失时走 resolve() 内置兜底（默认平台 10% → 留存 90%）。
     * @return array{rule_id:int,rule_name:string,source:string,role_rate_total:float,retention_rate:float}
     */
    public function staffRetentionRate(int $merId, int $productId = 0, string $skuUnique = ''): array
    {
        $rule = $this->resolve($merId, $productId, $skuUnique);
        $total = 0.0;
        foreach (($rule['items'] ?? []) as $item) {
            if ((int)($item['rate_type'] ?? 1) !== 1) continue;
            if ((int)($item['calc_mode'] ?? 1) !== 1) continue;
            $total += (float)($item['value'] ?? 0);
        }
        $total = round($total, 2);
        return [
            'rule_id' => (int)($rule['rule_id'] ?? 0),
            'rule_name' => (string)($rule['rule_name'] ?? ''),
            'source' => (string)($rule['source'] ?? ''),
            'role_rate_total' => $total,
            'retention_rate' => round(max(0, self::HARD_TOTAL - $total), 2),
        ];
    }
}
