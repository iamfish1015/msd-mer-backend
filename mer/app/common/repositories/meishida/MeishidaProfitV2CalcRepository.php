<?php
// +----------------------------------------------------------------------
// | 每食达 P1 分润 v2 计算引擎（T4）
// | 口径（分润规则引擎设计 v1 §3–§5 / 分润P1施工单 T4 / lead 2026-12-14 派工）：
// |   毛利池 G = 结算金额(实付−运费) − SKU供货成本 − 成本模块(配送/物流/打包/其他)
// |               − 订单级自定义成本(order_cost_detail)；一切金额换算成整数分计算。
// |   三段分配：平台段 = G×平台段比例（钳制 10–20，默认 20）
// |            渠道段预算 = G×渠道段比例（钳制 10–60，默认 30；是上限不是必发）
// |            商户段 = G − 平台段 − 渠道实发（渠道未发完余额回商户段，Q6 A）
// |   渠道段内：主体合同规则 > 规则集内规则（SKU>商品>品类>商户>平台）；同层并列、不做父子推导；
// |            同一 uid 一单只发一份（双身份取高，Q3 A）；超预算按最大余数法缩（apportion）；
// |            集团队上限（role_type.cap_group_ratio）同样按比例缩。
// |   只做 1 级直接分润：归因只读订单直接归因 + 商户级绑定；**禁止读取 channel_tree.parent_subject_*
// |            参与金额计算**（合规硬约束 G1，从数据结构上让"逐级抽成"无法实现）。
// |   calc_type 只实现 fixed_ratio / fixed_amount（P1）；tiered/tiered_amount 数据存在但引擎跳过并记日志。
// |   商户业务员提成：从商户段出，上限沿用 StaffCommissionRepository::rateLimit 口径（设计与施工单 T4⑦）。
// |   闭合断言：平台段 + Σ渠道主体 + 业务员 + 商户留存 ≡ G（整数分严格相等，不闭合抛异常不落库）。
// | 开关：msd_profit_v2_enabled=0（默认/无配置行）时本引擎任何写路径都不会被调用，旧链路 100% 不变。
// | 说明：本类为新增仓储，旧 ProfitCalcRepository 行为零改动（开关关闭时监听器仍走旧仓储）。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Db;
use think\facade\Log;

class MeishidaProfitV2CalcRepository
{
    const SWITCH_KEY = 'msd_profit_v2_enabled';

    /** P1 T9 灰度门闸：商户白名单（JSON 数组；空=全量，全部商户走 v2） */
    const GRAY_WHITELIST_KEY = 'profit.engine_merchant_whitelist';
    const CALC_VERSION = 'v2';

    const SET_TABLE = 'meishida_profit_rule_set';
    const RULE_TABLE = 'meishida_profit_rule_v2';
    const ROLE_TYPE_TABLE = 'meishida_profit_role_type';
    const CHANNEL_TABLE = 'meishida_channel_tree';

    const SEGMENT_PLATFORM = 'platform';
    const SEGMENT_CHANNEL = 'channel';
    const SEGMENT_MERCHANT = 'merchant';

    const ROLE_PLATFORM = 'platform';
    const ROLE_MERCHANT = 'merchant';
    const ROLE_MERCHANT_STAFF = 'merchant_staff';

    /** P1 引擎实现的 calc_type（tiered 数据可存，P2 才生效） */
    const P1_CALC_TYPES = ['fixed_ratio', 'fixed_amount'];
    const TIERED_CALC_TYPES = ['tiered', 'tiered_amount'];

    /** 区域合伙人角色（归因走 region_partner → channel_tree 双读） */
    const REGION_ROLES = ['province', 'city', 'district'];
    /** 分销员类角色（归因走 invite_bind/msd_acq/role_binding → channel_tree 双读） */
    const SALESMAN_ROLES = ['salesman', 'distributor'];
    /** 绑定类角色（归因走 RoleBindingRepository，内部已含渠道树双读） */
    const BINDING_ROLES = ['service_provider', 'leader', 'leader_l1', 'leader_l2'];
    /** 商户段业务员提成角色键（快照行用） */
    const ROLE_NAMES_FALLBACK = [
        'platform' => '平台',
        'merchant' => '商户',
        'salesman' => '分销员',
        'distributor' => '分销员',
    ];

    /** 规则生效期哨兵值（1970-01-01=不设起点，与 T1 DDL/uk_biz 口径一致） */
    const TIME_SENTINEL = '1970-01-01 00:00:00';

    /** 1.0.269 试算占位业务员 uid（仅 simulate() 临时覆盖比例且未指定真实业务员时使用；绝不落库） */
    const SIM_STAFF_UID = 900000001;

    /** @var array|null 段区间参数缓存（单请求内） */
    private $segmentConfigCache = null;
    /** @var array 规则集/实体查询缓存 */
    private $roleTypeCache = null;

    // ==================================================================
    // 开关
    // ==================================================================

    /** v2 引擎开关（配置表缺行/异常一律按关闭处理） */
    public function enabled(): bool
    {
        try {
            // 直接读表（不经仓储实例缓存）：保证 Swoole 常驻进程/CLI 长进程内
            // 后台改开关后下一单立即生效，且缺行=关闭。
            $row = Db::name('meishida_commission_config')
                ->where('config_key', self::SWITCH_KEY)->where('status', 1)->find();
            if (!$row) return false;
            return (int)$row['value'] === 1 && (int)($row['status'] ?? 1) === 1;
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function assertEnabled(): void
    {
        if (!$this->enabled()) {
            throw new ValidateException('分润 P1 引擎未启用（配置项 ' . self::SWITCH_KEY . '=0，默认关闭）');
        }
    }

    // ==================================================================
    // P1 T9 灰度门闸（只读；未配置白名单时 = 现状「全量 v2」，行为零变化）
    //   灰度第 1 步：白名单只放 1 个商户（如 [46]），仅该商户订单走 v2 落快照，
    //   其余商户由监听器继续走旧链路（收益账/旧快照口径不变）。
    // ==================================================================

    /** 读取灰度商户白名单（直读表，避免 Swoole 常驻进程配置实例缓存导致开关不生效） */
    public function grayWhitelist(): array
    {
        try {
            $raw = Db::name(MeishidaCommissionConfigRepository::TABLE)
                ->where('config_key', self::GRAY_WHITELIST_KEY)->where('status', 1)->value('value');
        } catch (\Throwable $e) {
            return [];
        }
        if ($raw === null || trim((string)$raw) === '') return [];
        $decoded = json_decode((string)$raw, true);
        if (!is_array($decoded)) return [];
        $out = [];
        foreach ($decoded as $value) {
            if (is_numeric($value) && (int)$value > 0) $out[] = (int)$value;
        }
        return array_values(array_unique($out));
    }

    /** 商户是否在灰度范围（白名单空 = 全量） */
    public function merchantInGrayScope(int $merId): bool
    {
        $whitelist = $this->grayWhitelist();
        if (!$whitelist) return true;
        return in_array($merId, $whitelist, true);
    }

    // ==================================================================
    // 主入口：单订单计算（不写库）
    // ==================================================================

    /**
     * 计算一单分润快照（不写库；纯计算结果 + 规则副本 + hash）
     * @param array $order store_order 行（至少 order_id/mer_id/uid/pay_price/pay_postage）
     * @param array $overrides 测试/回放用覆盖项：
     *        settle_amount/cost_amount/cost_module_amount/order_cost_amount（元）
     *        subjects（直接指定归因主体，绕过 DB 归因）、staff_uid、now
     * @return array
     */
    public function calculate(array $order, array $overrides = []): array
    {
        $ctx = $this->buildContext($order, $overrides);
        $warnings = [];

        // ① 选规则集（商户级 > 全商户 > 平台规则 > 内置默认）
        $set = $this->pickRuleSet($ctx, $warnings);

        // ② 解析三段比例（含钳制/商户保底）
        $segments = $this->resolveSegments($set, $ctx, $warnings);

        // ③ 渠道段归因（只读订单直接归因 + 商户级绑定，禁止 parent 链）
        if (isset($overrides['subjects']) && is_array($overrides['subjects'])) {
            $subjects = $this->normalizeSubjects($overrides['subjects'], $ctx);
            $unattributed = [];
        } else {
            $attr = $this->resolveAttributionDetailed($ctx);
            $subjects = $attr['subjects'];
            $unattributed = $attr['unattributed'];
            // P1 F2：全平台绑定多条 → 歧义待归属（唯一性保护）→ 写告警（对账/监控可见）
            foreach ($unattributed as $u) {
                if (!empty($u['ambiguous'])) {
                    $warnings[] = [
                        'type' => 'global_binding_ambiguous',
                        'role_key' => (string)($u['role_key'] ?? ''),
                        'message' => (string)($u['role_name'] ?? $u['role_key'] ?? '分销员')
                            . '归因歧义待人工归属：' . (string)($u['reason'] ?? '全平台绑定多条'),
                    ];
                }
            }
        }

        // ④ 渠道段候选规则（主体合同 + 规则集内规则，按特异性/优先级排序）
        $rules = $this->loadChannelRules($set, $ctx);

        // ⑤ 商户业务员（从商户段出；无配置/无归属则为 0）
        $staff = $this->resolveStaff($ctx, $overrides);

        // ⑥ 统一分配计算（整数分）
        $result = $this->allocate([
            'order_id' => (int)$ctx['order_id'],
            'mer_id' => (int)$ctx['mer_id'],
            'buyer_uid' => (int)$ctx['buyer_uid'],
            'mer_city' => (string)$ctx['mer_city'],
            // 传"原始毛利分"（可为负）：G≤0 由 allocate() 走"角色全 0、商户承担"分支；
            // ctx.pool_cents 已按 ≥0 收敛，用于比例计算。
            'pool_cents' => (int)$ctx['raw_pool_cents'],
            'cost_amount' => (float)$ctx['cost_amount'],
            'cost_module_amount' => (float)$ctx['cost_module_amount'],
            'order_cost_amount' => (float)$ctx['order_cost_amount'],
            'settle_amount' => (float)$ctx['settle_amount'],
            'segments' => $segments['ratios'],
            'segment_rules' => $segments['rules'],
            'channel_rules' => $this->rulesToSnapshot($rules),
            'subjects' => $subjects,
            'unattributed' => $unattributed,   // P1 F2：未归因主体（写入快照 rule_snapshot.attribution）
            'staff' => $staff,
            'rule_set' => [
                'set_id' => (int)($set['set_id'] ?? 0),
                'version' => (int)($set['version'] ?? 0),
                'set_name' => (string)($set['set_name'] ?? ''),
                'source' => (string)($set['source'] ?? 'builtin'),
            ],
            'config' => $this->segmentConfig(),
            'warnings' => $warnings,
            'source' => 'db',
        ]);
        $result['cost_module_items'] = $ctx['cost_module_items'];
        $result['order_cost_items'] = $ctx['order_cost_items'];
        $result['cost_module_json'] = json_encode($ctx['cost_module_items'], JSON_UNESCAPED_UNICODE);
        // P0（T2，2026-12-20）：挂比例版本快照（开关关闭时 rate 为空 → 落库零变化）
        $result = $this->attachP0Rate($result, $order, $overrides);
        return $result;
    }

    /**
     * 只读试算（1.0.269）：与 calculate() 同一管线（buildContext → pickRuleSet → resolveSegments →
     * 归因 → loadChannelRules → resolveStaff → allocate），同一整数分/钳制/保底/闭合断言；**不写库、不落快照**。
     * 额外支持仅试算用的临时覆盖（不写规则/配置）：
     *   segment_overrides: ['platform'=>float,'channel'=>float]（仍走 guardSegmentRatios：区间钳制 + 商户保底）
     *   channel_role_overrides: ['role_key'=>float]（仅段内 role_type 全局比例型规则；改 value 后交 allocate）
     *   staff_ratio_override: float（业务员试算比例；未指定 staff_uid 时用 SIM_STAFF_UID 占位）
     * 其余 overrides 与 calculate() 相同：settle_amount/cost_amount/cost_module_amount/order_cost_amount/
     *   subjects/staff_uid/now。
     * @return array 与 calculate() 同结构 + simulation/sim_overrides/v2_enabled/engine_mode
     */
    public function simulate(array $order, array $overrides = []): array
    {
        $ctx = $this->buildContext($order, $overrides);
        $warnings = [];
        $simOverrides = [];

        // ① 选规则集
        $set = $this->pickRuleSet($ctx, $warnings);

        // ② 解析三段比例（含钳制/商户保底）
        $segments = $this->resolveSegments($set, $ctx, $warnings);

        // ②-1 试算：段比例临时覆盖（与规则比例走同一 guard，不写规则表）
        if (isset($overrides['segment_overrides']) && is_array($overrides['segment_overrides'])) {
            $segOver = $overrides['segment_overrides'];
            $curPlatform = (float)$segments['ratios']['platform'];
            $curChannel = (float)$segments['ratios']['channel'];
            $wantPlatform = array_key_exists('platform', $segOver) ? (float)$segOver['platform'] : $curPlatform;
            $wantChannel = array_key_exists('channel', $segOver) ? (float)$segOver['channel'] : $curChannel;
            $wantPlatform = min(100.0, max(0.0, $wantPlatform));
            $wantChannel = min(100.0, max(0.0, $wantChannel));
            $cfg = $this->segmentConfig();
            $guarded = $this->guardSegmentRatios($wantPlatform, $wantChannel, $cfg, $warnings);
            if (abs($guarded['platform'] - $curPlatform) > 0.000001 || abs($guarded['channel'] - $curChannel) > 0.000001) {
                $simOverrides['segment'] = [
                    'platform' => ['from' => round($curPlatform, 2), 'want' => round($wantPlatform, 2), 'to' => round($guarded['platform'], 2)],
                    'channel' => ['from' => round($curChannel, 2), 'want' => round($wantChannel, 2), 'to' => round($guarded['channel'], 2)],
                ];
                $warnings[] = ['type' => 'sim_segment_override',
                    'message' => '本次按临时试算段比例：平台段 ' . round($guarded['platform'], 2) . '%、渠道段 '
                        . round($guarded['channel'], 2) . '%（仅试算，不改变规则集；仍按区间/商户保底守卫）'];
            }
            $segments['ratios']['platform'] = round($guarded['platform'], 4);
            $segments['ratios']['channel'] = round($guarded['channel'], 4);
        }

        // ③ 渠道段归因（同 calculate：直接指定 subjects 或按真实订单归因只读）
        if (isset($overrides['subjects']) && is_array($overrides['subjects'])) {
            $subjects = $this->normalizeSubjects($overrides['subjects'], $ctx);
            $unattributed = [];
        } else {
            $attr = $this->resolveAttributionDetailed($ctx);
            $subjects = $attr['subjects'];
            $unattributed = $attr['unattributed'];
            foreach ($unattributed as $u) {
                if (!empty($u['ambiguous'])) {
                    $warnings[] = [
                        'type' => 'global_binding_ambiguous',
                        'role_key' => (string)($u['role_key'] ?? ''),
                        'message' => (string)($u['role_name'] ?? $u['role_key'] ?? '分销员')
                            . '归因歧义待人工归属：' . (string)($u['reason'] ?? '全平台绑定多条'),
                    ];
                }
            }
        }

        // ④ 渠道段候选规则 + 试算角色比例临时覆盖
        $rules = $this->loadChannelRules($set, $ctx);
        if (isset($overrides['channel_role_overrides']) && is_array($overrides['channel_role_overrides'])) {
            $applied = [];
            foreach ($rules as &$rule) {
                if ((string)($rule['subject_type'] ?? '') !== 'role_type') continue;
                if ((string)($rule['calc_type'] ?? '') !== 'fixed_ratio') continue;
                $rk = (string)($rule['subject_id'] ?? '');
                if ($rk === '' || !array_key_exists($rk, $overrides['channel_role_overrides'])) continue;
                $nv = (float)$overrides['channel_role_overrides'][$rk];
                $nv = min(100.0, max(0.0, round($nv, 4)));
                if (abs($nv - (float)$rule['value']) > 0.000001) {
                    $applied[$rk] = [
                        'role_key' => $rk,
                        'rule_id' => (int)($rule['rule_id'] ?? 0),
                        'from' => round((float)$rule['value'], 2),
                        'to' => round($nv, 2),
                    ];
                    $rule['value'] = $nv;
                }
            }
            unset($rule);
            if ($applied) {
                $simOverrides['channel_roles'] = array_values($applied);
                $parts = [];
                foreach ($applied as $a) $parts[] = $a['role_key'] . ' ' . $a['from'] . '%→' . $a['to'] . '%';
                $warnings[] = ['type' => 'sim_channel_role_override',
                    'message' => '本次按临时试算渠道角色比例：' . implode('、', $parts) . '（仅试算，不改变规则集）'];
            }
        }

        // ⑤ 商户业务员（试算比例临时覆盖）
        $staff = $this->resolveStaff($ctx, $overrides);
        if (array_key_exists('staff_ratio_override', $overrides) && $overrides['staff_ratio_override'] !== null
            && (float)$overrides['staff_ratio_override'] > 0) {
            $ov = min(100.0, max(0.0, round((float)$overrides['staff_ratio_override'], 4)));
            $limit = app()->make(StaffCommissionRepository::class)->rateLimit((int)$ctx['mer_id']);
            $uid = (int)($overrides['staff_uid'] ?? 0);
            if ($uid <= 0) $uid = (int)($staff['uid'] ?? 0);
            if ($uid <= 0 && $ov > 0) $uid = self::SIM_STAFF_UID;
            $staff = [
                'uid' => $uid,
                'ratio' => $ov,
                'cap_rate' => round((float)($limit['cap_rate'] ?? 0), 4),
                'retention_rate' => round((float)($limit['retention_rate'] ?? 0), 4),
                'source' => 'sim_override',
            ];
            $simOverrides['staff'] = ['uid' => $uid, 'ratio' => round($ov, 2), 'simulated_uid' => ($uid === self::SIM_STAFF_UID)];
            $warnings[] = ['type' => 'sim_staff_override',
                'message' => '本次按临时试算业务员比例 ' . round($ov, 2) . '% 计（仅试算，不写提成配置/不落提成台账）'];
        }

        // ⑥ 统一分配（与 calculate 同一 allocate()；整数分 + 闭合断言）
        $result = $this->allocate([
            'order_id' => (int)$ctx['order_id'],
            'mer_id' => (int)$ctx['mer_id'],
            'buyer_uid' => (int)$ctx['buyer_uid'],
            'mer_city' => (string)$ctx['mer_city'],
            'pool_cents' => (int)$ctx['raw_pool_cents'],
            'cost_amount' => (float)$ctx['cost_amount'],
            'cost_module_amount' => (float)$ctx['cost_module_amount'],
            'order_cost_amount' => (float)$ctx['order_cost_amount'],
            'settle_amount' => (float)$ctx['settle_amount'],
            'segments' => $segments['ratios'],
            'segment_rules' => $segments['rules'],
            'channel_rules' => $this->rulesToSnapshot($rules),
            'subjects' => $subjects,
            'unattributed' => $unattributed,
            'staff' => $staff,
            'rule_set' => [
                'set_id' => (int)($set['set_id'] ?? 0),
                'version' => (int)($set['version'] ?? 0),
                'set_name' => (string)($set['set_name'] ?? ''),
                'source' => (string)($set['source'] ?? 'builtin'),
            ],
            'config' => $this->segmentConfig(),
            'warnings' => $warnings,
            'source' => 'simulate',
        ]);
        $result['cost_module_items'] = $ctx['cost_module_items'];
        $result['order_cost_items'] = $ctx['order_cost_items'];
        $result['cost_module_json'] = json_encode($ctx['cost_module_items'], JSON_UNESCAPED_UNICODE);
        $result['simulation'] = true;
        $result['sim_overrides'] = $simOverrides;
        $result['v2_enabled'] = $this->enabled();
        try {
            $mode = Db::name('meishida_commission_config')->where('config_key', 'profit.engine_mode')->value('value');
            $result['engine_mode'] = $mode === null || $mode === '' ? 'off' : (string)$mode;
        } catch (\Throwable $e) {
            $result['engine_mode'] = 'off';
        }
        return $result;
    }

    /**
     * 回放：用快照里的规则副本重算（绝不读当前规则表，保证"改规则不影响历史单"）
     * @param array $snapshot rule_snapshot_json 解码后的数组（或 order_profit 行）
     * @return array 重算结果（含 snapshot_hash，可与原快照 hash 对比）
     */
    public function calculateFromSnapshot(array $snapshot): array
    {
        $ruleset = $snapshot['rule_snapshot'] ?? $snapshot;
        if (!is_array($ruleset) || !isset($ruleset['profit_cents'])) {
            throw new ValidateException('快照规则副本缺失或格式不正确，无法回放');
        }
        $warnings = [];
        $result = $this->allocate([
            'order_id' => (int)($ruleset['order_id'] ?? 0),
            'mer_id' => (int)($ruleset['mer_id'] ?? 0),
            'buyer_uid' => (int)($ruleset['buyer_uid'] ?? 0),
            'mer_city' => (string)($ruleset['mer_city'] ?? ''),
            'pool_cents' => (int)$ruleset['profit_cents'],
            'cost_amount' => (float)($ruleset['cost_amount'] ?? 0),
            'cost_module_amount' => (float)($ruleset['cost_module_amount'] ?? 0),
            'order_cost_amount' => (float)($ruleset['order_cost_amount'] ?? 0),
            'settle_amount' => (float)($ruleset['settle_amount'] ?? 0),
            'segments' => $ruleset['segments'] ?? [],
            'segment_rules' => $ruleset['segment_rules'] ?? [],
            'channel_rules' => $ruleset['channel_rules'] ?? [],
            'subjects' => $ruleset['subjects'] ?? [],
            'staff' => $ruleset['staff'] ?? ['uid' => 0],
            'rule_set' => $ruleset['rule_set'] ?? [],
            'config' => $ruleset['config'] ?? [],
            'warnings' => $warnings,
            'source' => 'snapshot',
        ]);
        $result['cost_module_items'] = [];
        $result['cost_module_json'] = '[]';
        $result['replay'] = true;
        return $result;
    }

    // ==================================================================
    // 毛利池 / 上下文
    // ==================================================================

    /**
     * 构建计算上下文：结算金额、SKU 成本、成本模块、订单级成本、归因维度
     * 成本口径与旧引擎一致：store_product_attr_value.cost（SKU）→ store_product.cost；
     * 成本模块复用 CostTemplateRepository（SKU/商品/商户成本项与模板 + 平台默认配送费）；
     * 订单级自定义成本复用 OrderCostDetailRepository::summary（T6 的录入入口，T4 先接入合计）。
     */
    public function buildContext(array $order, array $overrides = []): array
    {
        $orderId = (int)($order['order_id'] ?? 0);
        $merId = (int)($order['mer_id'] ?? 0);
        $buyerUid = (int)($order['uid'] ?? 0);

        $details = $orderId > 0
            ? Db::name('store_order_product')->where('order_id', $orderId)->select()->toArray()
            : [];

        // 结算金额 = 实付 − 运费
        $settle = array_key_exists('settle_amount', $overrides)
            ? round((float)$overrides['settle_amount'], 2)
            : max(0, round((float)($order['pay_price'] ?? 0) - (float)($order['pay_postage'] ?? 0), 2));

        $productIds = array_values(array_unique(array_filter(array_map(function ($d) {
            return (int)$d['product_id'];
        }, $details))));
        $skus = [];
        $categoryIds = [];
        foreach ($details as $d) {
            $skus[] = (string)($d['product_sku'] ?? '');
        }
        if ($productIds) {
            try {
                $categoryIds = array_values(array_unique(array_filter(array_map('intval',
                    Db::name('store_product')->whereIn('product_id', $productIds)->column('cate_id')))));
            } catch (\Throwable $e) {
                $categoryIds = [];
            }
        }

        // ① SKU 供货成本
        $costAmount = 0.0;
        if (array_key_exists('cost_amount', $overrides)) {
            $costAmount = round((float)$overrides['cost_amount'], 2);
        } else {
            $attrCosts = $this->skuCosts($productIds);
            foreach ($details as $d) {
                $costAmount += $this->lineCost($d, $attrCosts);
            }
            $costAmount = round($costAmount, 2);
        }

        // ② 成本模块（配送/物流/打包/其他）—— 与旧引擎同源，避免口径漂移
        $costModuleAmount = 0.0;
        $costModuleItems = [];
        if (array_key_exists('cost_module_amount', $overrides)) {
            $costModuleAmount = round((float)$overrides['cost_module_amount'], 2);
            if ($costModuleAmount != 0.0) {
                $costModuleItems[] = [
                    'type' => 'custom', 'type_name' => '成本模块(测试覆盖)', 'name' => '成本模块(测试覆盖)',
                    'unit_amount' => $costModuleAmount, 'num' => 1, 'amount' => $costModuleAmount,
                    'calc_unit' => 'order', 'source' => 'override',
                ];
            }
        } elseif ($details) {
            try {
                $costTpl = app()->make(CostTemplateRepository::class);
                $totalQty = 0;
                $hasExplicitDelivery = false;
                foreach ($details as $d) {
                    $totalQty += max(1, (int)$d['product_num']);
                }
                foreach ($details as $d) {
                    $cm = $costTpl->resolve($merId, (int)$d['product_id'], (string)$d['product_sku'], max(1, (int)$d['product_num']));
                    $costModuleAmount += (float)($cm['amount'] ?? 0);
                    foreach (($cm['items'] ?? []) as $it) {
                        if ((string)($it['type'] ?? '') === 'delivery') $hasExplicitDelivery = true;
                        $costModuleItems[] = array_merge($it, [
                            'product_id' => (int)$d['product_id'],
                            'sku' => (string)$d['product_sku'],
                        ]);
                    }
                }
                $orderCost = $costTpl->resolveOrderLevel($merId, max(1, $totalQty), $hasExplicitDelivery);
                $costModuleAmount += (float)($orderCost['amount'] ?? 0);
                foreach (($orderCost['items'] ?? []) as $it) {
                    $costModuleItems[] = array_merge($it, ['product_id' => 0, 'sku' => '']);
                }
                $costModuleAmount = round($costModuleAmount, 2);
            } catch (\Throwable $e) {
                // 成本模板缺失/异常：按 0 处理（与旧引擎"成本缺失按 0 兜底"一致；T6 会加 cost_missing 强告警）
                $costModuleAmount = 0.0;
                $costModuleItems = [];
            }
        }

        // ③ 订单级自定义成本（order_cost_detail 合计；T6 将补审核/锁定，P1 T4 先接合计）
        $orderCostAmount = 0.0;
        $orderCostItems = [];
        if (array_key_exists('order_cost_amount', $overrides)) {
            $orderCostAmount = round((float)$overrides['order_cost_amount'], 2);
        } elseif ($orderId > 0) {
            try {
                $rows = Db::name('meishida_order_cost_detail')->where('order_id', $orderId)->select()->toArray();
                foreach ($rows as $row) {
                    $orderCostAmount += (float)$row['amount'];
                    $orderCostItems[] = [
                        'item_type' => (string)$row['item_type'],
                        'item_name' => (string)$row['item_name'],
                        'amount' => round((float)$row['amount'], 2),
                        'bearer' => (string)$row['bearer'],
                    ];
                }
                $orderCostAmount = round($orderCostAmount, 2);
            } catch (\Throwable $e) {
                $orderCostAmount = 0.0;
                $orderCostItems = [];
            }
        }

        $poolCents = $this->toCents($settle) - $this->toCents($costAmount)
            - $this->toCents($costModuleAmount) - $this->toCents($orderCostAmount);

        $merCity = '';
        try {
            $merCity = (string)(Db::name('merchant')->where('mer_id', $merId)->value('mer_city') ?? '');
        } catch (\Throwable $e) {
            $merCity = '';
        }

        return [
            'order_id' => $orderId,
            'mer_id' => $merId,
            'buyer_uid' => $buyerUid,
            'mer_city' => $merCity,
            'order' => $order,
            'now' => (string)($overrides['now'] ?? date('Y-m-d H:i:s')),
            'settle_amount' => $settle,
            'cost_amount' => $costAmount,
            'cost_module_amount' => $costModuleAmount,
            'order_cost_amount' => $orderCostAmount,
            'pool_cents' => max(0, $poolCents),
            'raw_pool_cents' => $poolCents,
            'cost_module_items' => $costModuleItems,
            'order_cost_items' => $orderCostItems,
            'product_ids' => $productIds,
            'category_ids' => $categoryIds,
            'skus' => array_values(array_unique(array_filter($skus))),
        ];
    }

    /** SKU 成本映射：product_id|unique => cost（含商品级兜底），与旧引擎同源 */
    private function skuCosts(array $productIds): array
    {
        $productIds = array_values(array_unique(array_filter($productIds)));
        if (!$productIds) return [];
        $map = [];
        try {
            $attrs = Db::name('store_product_attr_value')->whereIn('product_id', $productIds)
                ->field('product_id,unique,cost')->select()->toArray();
            foreach ($attrs as $a) {
                $map[(int)$a['product_id'] . '|' . (string)$a['unique']] = (float)$a['cost'];
            }
            $products = Db::name('store_product')->whereIn('product_id', $productIds)->column('cost', 'product_id');
            foreach ($products as $pid => $cost) {
                $map[(int)$pid . '|'] = (float)$cost;
            }
        } catch (\Throwable $e) {
            return [];
        }
        return $map;
    }

    private function lineCost(array $detail, array $map): float
    {
        $pid = (int)$detail['product_id'];
        $sku = (string)$detail['product_sku'];
        $unit = $map[$pid . '|' . $sku] ?? ($map[$pid . '|'] ?? 0);
        return round($unit * max(1, (int)$detail['product_num']), 2);
    }

    // ==================================================================
    // 规则集选择（商户套用版 > 平台默认版 > 内置兜底）
    // ==================================================================

    /**
     * @return array{set_id:int,version:int,set_name:string,source:string,effective_from:?string,scope_type:string,scope_id:int}
     */
    public function pickRuleSet(array $ctx, array &$warnings = []): array
    {
        $now = (string)$ctx['now'];
        $merId = (int)$ctx['mer_id'];
        $merchantSet = null;
        $platformSet = null;
        try {
            if ($merId > 0) {
                $merchantSet = $this->queryActiveSet('merchant', $merId, $now);
            }
            $platformSet = $this->queryActiveSet('platform', 0, $now);
        } catch (\Throwable $e) {
            $warnings[] = ['type' => 'rule_set_read_error', 'message' => $e->getMessage()];
        }
        if ($merchantSet) {
            $merchantSet['source'] = 'merchant_set';
            return $merchantSet;
        }
        if ($platformSet) {
            $platformSet['source'] = 'platform_set';
            return $platformSet;
        }
        // 内置兜底：平台 20% / 渠道 0 → 全部归商户；告警 no_rule_set（不静默发钱）
        $warnings[] = ['type' => 'no_rule_set', 'message' => '无生效规则集，使用内置兜底（平台 20% / 渠道 0）'];
        return [
            'set_id' => 0, 'version' => 0, 'set_name' => '内置兜底（平台 20 / 渠道 0）',
            'source' => 'builtin', 'scope_type' => 'platform', 'scope_id' => 0,
            'effective_from' => null, 'priority' => 999,
        ];
    }

    private function queryActiveSet(string $scopeType, int $scopeId, string $now): ?array
    {
        $query = Db::name(self::SET_TABLE)
            ->where('scope_type', $scopeType)
            ->where('scope_id', $scopeId)
            ->where('status', 1)
            ->where('is_del', 0)
            ->where('audit_status', 1)
            ->where(function ($q) use ($now) {
                $q->whereNull('effective_from')->whereOr('effective_from', '<=', $now);
            })
            ->where(function ($q) use ($now) {
                $q->whereNull('effective_to')->whereOr('effective_to', '>', $now);
            });
        $row = $query->order('priority asc, version desc, set_id desc')->find();
        return $row ?: null;
    }

    // ==================================================================
    // 三段比例（含钳制 + 商户保底 10%）
    // ==================================================================

    /**
     * @return array{ratios:array{platform:float,channel:float},rules:array{platform:?array,channel:?array},warnings:array}
     */
    public function resolveSegments(array $set, array $ctx, array &$warnings = []): array
    {
        $cfg = $this->segmentConfig();
        $picked = ['platform' => null, 'channel' => null];

        if ((int)($set['set_id'] ?? 0) > 0) {
            try {
                $rows = Db::name(self::RULE_TABLE)
                    ->where('set_id', (int)$set['set_id'])
                    ->where('rule_scope', 'global')
                    ->whereIn('segment', [self::SEGMENT_PLATFORM, self::SEGMENT_CHANNEL])
                    ->where('subject_type', 'segment')
                    ->where('status', 1)
                    ->where('is_del', 0)
                    ->where('audit_status', 1)
                    ->select()->toArray();
            } catch (\Throwable $e) {
                $rows = [];
                $warnings[] = ['type' => 'segment_rule_read_error', 'message' => $e->getMessage()];
            }
            $candidates = ['platform' => [], 'channel' => []];
            foreach ($rows as $row) {
                $segment = (string)$row['segment'];
                if (!isset($candidates[$segment])) continue;
                if (!$this->ruleInTimeWindow($row, (string)$ctx['now'])) continue;
                if (!$this->ruleMatchesDimension($row, $ctx)) continue;
                $row['specificity'] = $this->ruleSpecificity($row);
                $candidates[$segment][] = $row;
            }
            foreach (['platform', 'channel'] as $segment) {
                usort($candidates[$segment], function ($a, $b) {
                    if ($a['specificity'] !== $b['specificity']) return $b['specificity'] <=> $a['specificity'];
                    if ((int)$a['priority'] !== (int)$b['priority']) return (int)$a['priority'] <=> (int)$b['priority'];
                    return (int)$a['rule_id'] <=> (int)$b['rule_id'];
                });
                foreach ($candidates[$segment] as $row) {
                    if (in_array((string)$row['calc_type'], self::TIERED_CALC_TYPES, true)) {
                        // P1 引擎不处理阶梯：跳过并记日志/验收单可见（lead T4 口径）
                        $warnings[] = [
                            'type' => 'tier_not_enabled',
                            'segment' => $segment,
                            'rule_id' => (int)$row['rule_id'],
                            'rule_name' => (string)($row['rule_name'] ?? ''),
                            'message' => '阶梯规则(P2)跳过：' . ($row['rule_name'] ?? ('#' . $row['rule_id'])) . '，本段回落默认比例',
                        ];
                        Log::warning(sprintf('[profit-v2] tier_not_enabled order=%d rule=%d segment=%s',
                            (int)$ctx['order_id'], (int)$row['rule_id'], $segment));
                        continue;
                    }
                    if (!in_array((string)$row['calc_type'], self::P1_CALC_TYPES, true)) {
                        $warnings[] = [
                            'type' => 'calc_type_unsupported', 'segment' => $segment,
                            'rule_id' => (int)$row['rule_id'], 'message' => '未知 calc_type，已跳过',
                        ];
                        continue;
                    }
                    $picked[$segment] = $row;
                    break;
                }
            }
        }

        $platformPct = $picked['platform'] !== null
            ? $this->ratioFromRule($picked['platform'], $warnings, 'platform')
            : (float)$cfg['platform']['default'];
        $channelPct = $picked['channel'] !== null
            ? $this->ratioFromRule($picked['channel'], $warnings, 'channel')
            : (float)$cfg['channel']['default'];

        // 区间钳制 + 商户保底（与 simulate() 共用同一守卫）
        $guarded = $this->guardSegmentRatios($platformPct, $channelPct, $cfg, $warnings);
        $platformPct = $guarded['platform'];
        $channelPct = $guarded['channel'];

        return [
            'ratios' => [
                'platform' => round($platformPct, 4),
                'channel' => round($channelPct, 4),
            ],
            'rules' => [
                'platform' => $picked['platform'] !== null ? $this->ruleToSnapshot($picked['platform']) : null,
                'channel' => $picked['channel'] !== null ? $this->ruleToSnapshot($picked['channel']) : null,
            ],
        ];
    }

    private function ratioFromRule(array $rule, array &$warnings, string $segment): float
    {
        return (float)$rule['value'];
    }

    /**
     * 段比例守卫（calculate/simulate 共用）：区间钳制（平台 10–20、渠道 10–60）+ 商户保底（平台+渠道 ≤ 100−保底，默认 10）。
     * @return array{platform:float,channel:float}
     */
    private function guardSegmentRatios(float $platformPct, float $channelPct, array $cfg, array &$warnings): array
    {
        // 区间钳制（后台参数，老板拍板）：平台 10–20、渠道 10–60
        $clampedPlatform = min($cfg['platform']['max'], max($cfg['platform']['min'], $platformPct));
        if (abs($clampedPlatform - $platformPct) > 0.000001) {
            $warnings[] = ['type' => 'segment_clamped', 'segment' => 'platform',
                'message' => '平台段比例 ' . $platformPct . '% 超出区间，已按 ' . $clampedPlatform . '% 计算'];
        }
        $platformPct = $clampedPlatform;
        $clampedChannel = min($cfg['channel']['max'], max($cfg['channel']['min'], $channelPct));
        if (abs($clampedChannel - $channelPct) > 0.000001) {
            $warnings[] = ['type' => 'segment_clamped', 'segment' => 'channel',
                'message' => '渠道段比例 ' . $channelPct . '% 超出区间，已按 ' . $clampedChannel . '% 计算'];
        }
        $channelPct = $clampedChannel;

        // 商户保底：平台 + 渠道 ≤ 100 − 商户段保底（默认 10）
        $merchantFloor = max(0.0, (float)$cfg['merchant_floor']);
        $maxChannel = 100.0 - $platformPct - $merchantFloor;
        if ($channelPct > $maxChannel + 0.000001) {
            $channelPct = max(0.0, round($maxChannel, 4));
            $warnings[] = ['type' => 'segment_overflow', 'scope' => 'segment_ratio',
                'message' => '平台段+渠道段超品牌保底，渠道段已压到 ' . $channelPct . '%'];
        }
        return ['platform' => round($platformPct, 4), 'channel' => round($channelPct, 4)];
    }

    // ==================================================================
    // 归因（只读订单直接归因 + 商户级绑定；禁止 parent 链参与金额）
    // ==================================================================

    /**
     * 解析本单渠道段实际参与主体（1 级直推，同层并列）
     * ⚠️ 合规硬约束 G1：只读 subject_type/subject_id/role_key/mer_id/region_code 等归因字段，
     *    **禁止读取 channel_tree.parent_subject_* 参与金额计算**（此处不含任何 parent 递归/抽成逻辑）。
     * @return array<int,array{subject_type:string,subject_id:string,uid:int,role_key:string,role_name:string,
     *                        cap_ratio:float,group_key:string,group_cap:float,source:string,reason:string}>
     */
    public function resolveAttribution(array $ctx): array
    {
        return $this->resolveAttributionDetailed($ctx)['subjects'];
    }

    /**
     * P1 F2：归因明细（subjects + unattributed 标记；不再静默归因）
     * @return array{subjects:array,unattributed:array}
     */
    private function resolveAttributionDetailed(array $ctx): array
    {
        $roleTypes = $this->roleTypeMap();
        $subjects = [];
        $unattributed = [];
        foreach ($roleTypes as $roleKey => $roleType) {
            if ((string)$roleType['segment'] !== self::SEGMENT_CHANNEL) continue;
            if ((int)$roleType['status'] !== 1) continue;
            $resolved = $this->resolveUidForRole($roleKey, $ctx, $roleType);
            $uid = (int)($resolved['uid'] ?? 0);
            if ($uid <= 0) {
                // P1 F2：明确记录未归因（unattributed），不再静默归因到全平台兜底/任意 uid
                $unattributed[] = [
                    'role_key' => $roleKey,
                    'role_name' => (string)($roleType['role_name'] ?? ($this->roleNameFallback($roleKey))),
                    'source' => (string)($resolved['source'] ?? 'unattributed'),
                    'reason' => (string)($resolved['reason'] ?? '未归因'),
                    'ambiguous' => (bool)($resolved['ambiguous'] ?? false),
                ];
                continue;
            }
            $cap = (float)($roleType['cap_ratio'] ?? 100);
            if ($cap <= 0 || $cap > 100) $cap = 100.0;
            // 主体合同可谈上限（channel_tree.subject_ratio_cap）仅作上限收紧，不作为金额来源
            $treeCap = $this->resolveSubjectRatioCap($roleKey, $uid, (int)$ctx['mer_id']);
            if ($treeCap !== null && $treeCap < $cap) $cap = $treeCap;
            $subjects[] = [
                'subject_type' => 'user',
                'subject_id' => (string)$uid,
                'uid' => $uid,
                'role_key' => $roleKey,
                'role_name' => (string)($roleType['role_name'] ?? ($this->roleNameFallback($roleKey))),
                'cap_ratio' => round($cap, 4),
                'group_key' => (string)($roleType['cap_group'] ?? ''),
                'group_cap' => (float)($roleType['cap_group_ratio'] ?? 100),
                'source' => (string)($resolved['source'] ?? ''),
                'reason' => (string)($resolved['reason'] ?? ''),
            ];
        }
        return ['subjects' => $subjects, 'unattributed' => $unattributed];
    }

    /** 单角色归因（1 级直推；区域合伙人/绑定类角色按现有归因链路，双读由各仓储内部处理） */
    private function resolveUidForRole(string $roleKey, array $ctx, array $roleType): array
    {
        $order = $ctx['order'] ?? [];
        $merCity = (string)$ctx['mer_city'];

        if (in_array($roleKey, self::SALESMAN_ROLES, true)) {
            try {
                // P1 F2：走带标记的归因（unattributed/ambiguous 明确回传，不再只返回 int）
                $hit = app()->make(RoleIncomeRepository::class)->resolveSalesmanAttribution($order);
                return [
                    'uid' => (int)($hit['uid'] ?? 0),
                    'source' => (string)($hit['source'] ?? 'unattributed'),
                    'reason' => (string)($hit['reason'] ?? '无分销员归因'),
                    'ambiguous' => (bool)($hit['ambiguous'] ?? false),
                ];
            } catch (\Throwable $e) {
                return ['uid' => 0, 'source' => 'unattributed', 'reason' => '分销员归因异常：' . $e->getMessage()];
            }
        }

        if (in_array($roleKey, self::REGION_ROLES, true)) {
            // 渠道树双读（开关打开时树优先，未命中回落 region_partner 旧链路）
            try {
                $channelTree = app()->make(ChannelTreeRepository::class);
                if ($channelTree->enabled()) {
                    $hit = $channelTree->resolveUidForOrder($roleKey, $order, $merCity);
                    if ((int)($hit['uid'] ?? 0) > 0) return $hit;
                }
            } catch (\Throwable $e) {
                // 树表缺失/异常按开关关闭处理
            }
            $uid = $this->regionPartnerUid($roleKey, $merCity);
            return [
                'uid' => $uid,
                'source' => $uid > 0 ? 'region_partner' : 'none',
                'reason' => $uid > 0 ? '区域合伙人辖区匹配' : '无覆盖订单商户城市的区域合伙人',
            ];
        }

        if (in_array($roleKey, self::BINDING_ROLES, true)) {
            try {
                $resolved = app()->make(RoleBindingRepository::class)->resolveUidForOrder($roleKey, $order, $merCity);
                if ((int)($resolved['uid'] ?? 0) > 0) return $resolved;
                if (in_array($roleKey, ['leader_l1', 'leader_l2'], true)) {
                    $fallback = app()->make(RoleBindingRepository::class)->resolveUidForOrder('leader', $order, $merCity);
                    if ((int)($fallback['uid'] ?? 0) > 0) {
                        return ['uid' => (int)$fallback['uid'],
                            'source' => (string)$fallback['source'],
                            'reason' => (string)$fallback['reason'] . '（回落通用团长绑定）'];
                    }
                }
                return $resolved;
            } catch (\Throwable $e) {
                return ['uid' => 0, 'source' => 'none', 'reason' => '绑定归因异常：' . $e->getMessage()];
            }
        }

        // 其他自定义角色类型：只读渠道树（后台可新增角色，无需发版）
        try {
            $channelTree = app()->make(ChannelTreeRepository::class);
            $hit = $channelTree->resolveUidForOrder($roleKey, $order, $merCity);
            if ((int)($hit['uid'] ?? 0) > 0) return $hit;
        } catch (\Throwable $e) {
            // 忽略，视为未归因
        }
        return ['uid' => 0, 'source' => 'none', 'reason' => '角色未绑定'];
    }

    /** 区域合伙人辖区匹配（与旧 RoleIncomeRepository 口径一致：region_name / city_names 命中） */
    private function regionPartnerUid(string $level, string $city): int
    {
        $city = trim($city);
        if ($city === '') return 0;
        $variants = [$city];
        $bare = preg_replace('/市$/u', '', $city);
        if ($bare !== '' && $bare !== $city) $variants[] = $bare;
        try {
            $rows = Db::name('meishida_region_partner')->where('level', $level)
                ->where('status', 1)->where('is_del', 0)
                ->field('partner_id,uid,region_name,city_names')
                ->order('partner_id desc')->select()->toArray();
        } catch (\Throwable $e) {
            return 0;
        }
        foreach ($rows as $row) {
            if ($level === 'city' || $level === 'district') {
                if (in_array((string)$row['region_name'], $variants, true)) return (int)$row['uid'];
                continue;
            }
            $cities = preg_split('/[,，、\s]+/u', (string)($row['city_names'] ?? '')) ?: [];
            $cities = array_values(array_filter(array_map('trim', $cities)));
            foreach ($variants as $v) {
                if (in_array($v, $cities, true)) return (int)$row['uid'];
            }
        }
        return 0;
    }

    /** 主体合同可谈上限（只读 channel_tree 的 subject_ratio_cap；不含 parent_*） */
    private function resolveSubjectRatioCap(string $roleKey, int $uid, int $merId): ?float
    {
        try {
            $query = Db::name(self::CHANNEL_TABLE)
                ->where('role_key', $roleKey)
                ->where('subject_type', 'user')
                ->where('subject_id', (string)$uid)
                ->where('status', 1)
                ->where('is_del', 0)
                ->field('subject_ratio_cap,mer_id');
            if ($merId > 0) {
                $row = (clone $query)->where('mer_id', $merId)->find();
                if (!$row) $row = (clone $query)->where('mer_id', 0)->find();
            } else {
                $row = $query->where('mer_id', 0)->find();
            }
            if (!$row) return null;
            $cap = (float)$row['subject_ratio_cap'];
            if ($cap <= 0) return null;
            return min(100.0, $cap);
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function normalizeSubjects(array $subjects, array $ctx): array
    {
        $roleTypes = $this->roleTypeMap();
        $out = [];
        foreach ($subjects as $s) {
            $uid = (int)($s['uid'] ?? $s['subject_id'] ?? 0);
            $roleKey = (string)($s['role_key'] ?? '');
            if ($uid <= 0 || $roleKey === '') continue;
            $rt = $roleTypes[$roleKey] ?? [];
            $cap = isset($s['cap_ratio']) ? (float)$s['cap_ratio'] : (float)($rt['cap_ratio'] ?? 100);
            if ($cap <= 0 || $cap > 100) $cap = 100.0;
            $out[] = [
                'subject_type' => 'user',
                'subject_id' => (string)$uid,
                'uid' => $uid,
                'role_key' => $roleKey,
                'role_name' => (string)($s['role_name'] ?? $rt['role_name'] ?? $this->roleNameFallback($roleKey)),
                'cap_ratio' => round($cap, 4),
                'group_key' => (string)($s['group_key'] ?? $rt['cap_group'] ?? ''),
                'group_cap' => (float)($s['group_cap'] ?? $rt['cap_group_ratio'] ?? 100),
                'source' => (string)($s['source'] ?? 'override'),
                'reason' => (string)($s['reason'] ?? '测试/回放指定归因'),
            ];
        }
        return $out;
    }

    private function roleTypeMap(): array
    {
        if ($this->roleTypeCache !== null) return $this->roleTypeCache;
        $map = [];
        try {
            $rows = Db::name(self::ROLE_TYPE_TABLE)->order('sort asc, role_type_id asc')->select()->toArray();
            foreach ($rows as $row) $map[(string)$row['role_key']] = $row;
        } catch (\Throwable $e) {
            $map = [];
        }
        return $this->roleTypeCache = $map;
    }

    private function roleNameFallback(string $roleKey): string
    {
        return self::ROLE_NAMES_FALLBACK[$roleKey] ?? $roleKey;
    }

    // ==================================================================
    // 渠道段候选规则（主体合同 + 规则集内规则；特异性打分排序）
    // ==================================================================

    public function loadChannelRules(array $set, array $ctx): array
    {
        $rows = [];
        try {
            if ((int)($set['set_id'] ?? 0) > 0) {
                $rows = Db::name(self::RULE_TABLE)
                    ->where('rule_scope', 'global')
                    ->where('set_id', (int)$set['set_id'])
                    ->where('segment', self::SEGMENT_CHANNEL)
                    ->whereIn('subject_type', ['role_type', 'subject'])
                    ->where('status', 1)->where('is_del', 0)->where('audit_status', 1)
                    ->select()->toArray();
            }
            // 主体合同独立于规则集（rule_scope=subject，set_id 不参与匹配）
            $contracts = Db::name(self::RULE_TABLE)
                ->where('rule_scope', 'subject')
                ->where('segment', self::SEGMENT_CHANNEL)
                ->whereIn('subject_type', ['role_type', 'subject'])
                ->where('status', 1)->where('is_del', 0)->where('audit_status', 1)
                ->select()->toArray();
            $rows = array_merge($rows, $contracts);
        } catch (\Throwable $e) {
            Log::warning('[profit-v2] loadChannelRules failed: ' . $e->getMessage());
            return [];
        }

        $filtered = [];
        foreach ($rows as $row) {
            if (!$this->ruleInTimeWindow($row, (string)$ctx['now'])) continue;
            if (!$this->ruleMatchesDimension($row, $ctx)) continue;
            $row['specificity'] = $this->ruleSpecificity($row);
            $filtered[] = $row;
        }
        usort($filtered, function ($a, $b) {
            if ($a['specificity'] !== $b['specificity']) return $b['specificity'] <=> $a['specificity'];
            if ((int)$a['priority'] !== (int)$b['priority']) return (int)$a['priority'] <=> (int)$b['priority'];
            return (int)$a['rule_id'] <=> (int)$b['rule_id'];
        });
        return $filtered;
    }

    /** 特异性打分（设计 §3.2：主体合同 50 / 指定主体 20 / SKU 40 > 商品 30 > 品类 20 > 商户 10 / 金额区间 5） */
    private function ruleSpecificity(array $rule): int
    {
        $score = 0;
        if ((string)($rule['rule_scope'] ?? '') === 'subject') $score += 50;
        if ((string)($rule['subject_type'] ?? '') === 'subject') $score += 20;
        if ((string)($rule['sku_unique'] ?? '') !== '') $score += 40;
        elseif ((int)($rule['product_id'] ?? 0) > 0) $score += 30;
        elseif ((int)($rule['category_id'] ?? 0) > 0) $score += 20;
        elseif ((int)($rule['mer_id'] ?? 0) > 0) $score += 10;
        if ((float)($rule['min_order'] ?? 0) > 0 || (float)($rule['max_order'] ?? 0) > 0) $score += 5;
        return $score;
    }

    private function ruleInTimeWindow(array $rule, string $now): bool
    {
        $from = (string)($rule['effective_from'] ?? self::TIME_SENTINEL);
        if ($from !== '' && $from !== self::TIME_SENTINEL && strtotime($from) > strtotime($now)) return false;
        $to = $rule['effective_to'] ?? null;
        if ($to !== null && (string)$to !== '' && strtotime((string)$to) <= strtotime($now)) return false;
        return true;
    }

    private function ruleMatchesDimension(array $rule, array $ctx): bool
    {
        $merId = (int)($rule['mer_id'] ?? 0);
        if ($merId > 0 && $merId !== (int)$ctx['mer_id']) return false;
        $categoryId = (int)($rule['category_id'] ?? 0);
        if ($categoryId > 0 && !in_array($categoryId, array_map('intval', $ctx['category_ids'] ?? []), true)) return false;
        $productId = (int)($rule['product_id'] ?? 0);
        if ($productId > 0 && !in_array($productId, array_map('intval', $ctx['product_ids'] ?? []), true)) return false;
        $sku = (string)($rule['sku_unique'] ?? '');
        if ($sku !== '' && !in_array($sku, (array)($ctx['skus'] ?? []), true)) return false;
        $settle = (float)($ctx['settle_amount'] ?? 0);
        $minOrder = (float)($rule['min_order'] ?? 0);
        if ($minOrder > 0 && $settle < $minOrder) return false;
        $maxOrder = (float)($rule['max_order'] ?? 0);
        if ($maxOrder > 0 && $settle >= $maxOrder) return false;
        return true;
    }

    /** 规则行 → 快照副本（回放只依赖这份副本，不读规则表） */
    private function ruleToSnapshot(array $rule): array
    {
        return [
            'rule_id' => (int)($rule['rule_id'] ?? 0),
            'rule_scope' => (string)($rule['rule_scope'] ?? 'global'),
            'set_id' => (int)($rule['set_id'] ?? 0),
            'segment' => (string)($rule['segment'] ?? ''),
            'rule_name' => (string)($rule['rule_name'] ?? ''),
            'subject_type' => (string)($rule['subject_type'] ?? ''),
            'subject_id' => (string)($rule['subject_id'] ?? ''),
            'value_base' => (string)($rule['value_base'] ?? 'segment'),
            'calc_type' => (string)($rule['calc_type'] ?? 'fixed_ratio'),
            'value' => (float)($rule['value'] ?? 0),
            'fixed_amount' => (float)($rule['fixed_amount'] ?? 0),
            'scope_type' => (string)($rule['scope_type'] ?? 'platform'),
            'mer_id' => (int)($rule['mer_id'] ?? 0),
            'category_id' => (int)($rule['category_id'] ?? 0),
            'product_id' => (int)($rule['product_id'] ?? 0),
            'sku_unique' => (string)($rule['sku_unique'] ?? ''),
            'min_order' => (float)($rule['min_order'] ?? 0),
            'max_order' => (float)($rule['max_order'] ?? 0),
            'priority' => (int)($rule['priority'] ?? 100),
            'effective_from' => $rule['effective_from'] ?? null,
            'effective_to' => $rule['effective_to'] ?? null,
        ];
    }

    private function rulesToSnapshot(array $rules): array
    {
        $out = [];
        foreach ($rules as $rule) $out[] = $this->ruleToSnapshot($rule);
        return $out;
    }

    // ==================================================================
    // 商户业务员提成（只能从商户段出）
    // ==================================================================

    /**
     * @return array{uid:int,ratio:float,cap_rate:float,retention_rate:float,source:string}
     */
    public function resolveStaff(array $ctx, array $overrides = []): array
    {
        $staff = ['uid' => 0, 'ratio' => 0.0, 'cap_rate' => 0.0, 'retention_rate' => 0.0, 'source' => 'none'];
        try {
            $cfg = app()->make(MeishidaCommissionConfigRepository::class);
            if (!$cfg->getBool('staff_commission.enabled', true)) {
                $staff['source'] = 'disabled';
                return $staff;
            }
        } catch (\Throwable $e) {
            // 配置异常按启用处理（与提成链路默认开启一致）
        }
        $staffUid = 0;
        if (array_key_exists('staff_uid', $overrides)) {
            $staffUid = (int)$overrides['staff_uid'];
        } else {
            try {
                $staffUid = app()->make(StaffCommissionRepository::class)
                    ->staffUidForSnapshot((int)$ctx['mer_id'], (int)$ctx['buyer_uid']);
                if ($staffUid < 0) $staffUid = 0;
            } catch (\Throwable $e) {
                $staffUid = 0;
            }
        }
        if ($staffUid <= 0) return $staff;
        try {
            $rateRow = Db::name('meishida_merchant_staff_profit')
                ->where('mer_id', (int)$ctx['mer_id'])->where('staff_uid', $staffUid)
                ->where('status', 1)->find();
            $ratio = $rateRow ? round((float)$rateRow['ratio'], 4) : 0.0;
            if ($ratio <= 0) return $staff;
            $limit = app()->make(StaffCommissionRepository::class)->rateLimit((int)$ctx['mer_id']);
            return [
                'uid' => $staffUid,
                'ratio' => $ratio,
                'cap_rate' => round((float)($limit['cap_rate'] ?? 0), 4),
                'retention_rate' => round((float)($limit['retention_rate'] ?? 0), 4),
                'source' => 'merchant_staff',
            ];
        } catch (\Throwable $e) {
            return $staff;
        }
    }

    // ==================================================================
    // 核心分配（整数分；可被 calculate / calculateFromSnapshot 共用）
    // ==================================================================

    /**
     * 统一分配计算（纯整数分，不读库；回放同一入口）
     * @param array $input 见 calculate()/calculateFromSnapshot()
     */
    public function allocate(array $input): array
    {
        $orderId = (int)($input['order_id'] ?? 0);
        $merId = (int)($input['mer_id'] ?? 0);
        $buyerUid = (int)($input['buyer_uid'] ?? 0);
        $poolCents = (int)($input['pool_cents'] ?? 0);
        $warnings = (array)($input['warnings'] ?? []);
        $skips = [];
        $ruleset = (array)($input['rule_set'] ?? []);
        $segments = (array)($input['segments'] ?? []);
        $segmentRules = (array)($input['segment_rules'] ?? []);
        $channelRules = (array)($input['channel_rules'] ?? []);
        $subjects = (array)($input['subjects'] ?? []);
        $staffCfg = (array)($input['staff'] ?? ['uid' => 0]);

        // 段比例（缺省回落施工单口径）
        $platformPct = (float)($segments['platform'] ?? 20.0);
        $channelPct = (float)($segments['channel'] ?? 30.0);

        // ---------- 毛利池 ≤ 0：角色全 0，商户承担（沿用旧引擎保护） ----------
        if ($poolCents <= 0) {
            $items = [
                [
                    'segment' => self::SEGMENT_PLATFORM, 'subject_type' => 'platform', 'subject_id' => '0',
                    'role_key' => self::ROLE_PLATFORM, 'role_name' => '平台',
                    'calc_type' => 'fixed_ratio', 'value_base' => 'pool', 'ratio' => 0.0,
                    'base_amount' => $this->centsToYuan($poolCents), 'cents' => 0,
                    'rule_id' => 0, 'rule_scope' => '', 'rule_source' => 'builtin', 'is_capped' => 0,
                ],
                [
                    'segment' => self::SEGMENT_MERCHANT, 'subject_type' => 'merchant', 'subject_id' => (string)$merId,
                    'role_key' => self::ROLE_MERCHANT, 'role_name' => '商户',
                    'calc_type' => 'remainder', 'value_base' => 'remainder', 'ratio' => 0.0,
                    'base_amount' => $this->centsToYuan($poolCents), 'cents' => $poolCents,
                    'rule_id' => 0, 'rule_scope' => '', 'rule_source' => 'remainder', 'is_capped' => 0,
                ],
            ];
            if ($poolCents < 0) {
                $warnings[] = ['type' => 'negative_profit',
                    'message' => '订单负毛利 ' . $this->centsToYuan($poolCents) . ' 元，角色分配记 0，商户承担（待平台审核）'];
            }
            return $this->buildResult($orderId, $merId, $buyerUid, $input, $poolCents, $items,
                ['platform' => 0, 'channel_budget' => 0, 'channel_actual' => 0,
                    'merchant_gross' => $this->centsToYuan($poolCents),
                    'merchant_staff' => 0, 'merchant_retain' => $this->centsToYuan($poolCents),
                    'leftover' => 0],
                $warnings, $skips, $staffCfg);
        }

        // ---------- 平台段 / 渠道段预算（整数分） ----------
        $platformCents = $this->pctCents($poolCents, $platformPct);
        $channelBudget = $this->pctCents($poolCents, $channelPct);

        // ---------- 渠道段内分配 ----------
        $channelAlloc = $this->allocateChannel($channelBudget, $poolCents, $channelRules, $subjects, $warnings, $skips);
        $channelItems = $channelAlloc['items'];
        $channelActual = 0;
        foreach ($channelItems as $it) $channelActual += (int)$it['cents'];
        $leftover = max(0, $channelBudget - $channelActual);

        // ---------- 商户段（渠道未发完余额回商户段，Q6 A） ----------
        $merchantGross = $poolCents - $platformCents - $channelActual;

        // ---------- 商户业务员提成（只能从商户段出） ----------
        $staffCents = 0;
        $staffUid = (int)($staffCfg['uid'] ?? 0);
        $staffRatio = (float)($staffCfg['ratio'] ?? 0);
        if ($staffUid > 0 && $staffRatio > 0 && $merchantGross > 0) {
            $want = $this->pctCents($poolCents, $staffRatio);
            $capRate = (float)($staffCfg['cap_rate'] ?? 0);
            $capCents = $capRate > 0 ? $this->pctCents($poolCents, $capRate) : $want;
            // P1 F3：商户保底 10% 下限保护 —— 业务员提成不得把商户留存击穿到保底以下
            //   staff ≤ merchantGross − round(G × merchant_floor%)；默认 floor=10% → 商户留存 ≥ 10% G
            $floorPct = (float)($input['config']['merchant_floor'] ?? 10.0);
            if ($floorPct < 0) $floorPct = 0.0;
            if ($floorPct > 100) $floorPct = 100.0;
            $floorCents = $this->pctCents($poolCents, $floorPct);
            $floorCapCents = max(0, $merchantGross - $floorCents);
            $wantCapped = max(0, min($want, $merchantGross, $capCents));
            $staffCents = max(0, min($wantCapped, $floorCapCents));
            if ($wantCapped > $staffCents) {
                // 触发保底保护：记录告警（不落 profit_alert 类型白名单，随结算 warnings 返回/入快照副本）
                $warnings[] = ['type' => 'merchant_floor_guard',
                    'message' => '业务员提成被品牌保底 ' . $floorPct . '% 限额：应发 '
                        . $this->centsToYuan($wantCapped) . ' 元 → 实发 ' . $this->centsToYuan($staffCents)
                        . ' 元（商户留存不低于 ' . $this->centsToYuan($floorCents) . ' 元）'];
            }
        }
        $merchantRetain = $merchantGross - $staffCents;

        // ---------- 闭合断言（整数分严格相等；不闭合抛异常不落库） ----------
        $check = $platformCents + $channelActual + $staffCents + $merchantRetain;
        if ($check !== $poolCents) {
            Log::error(sprintf('[profit-v2] snapshot_not_closed order=%d G=%d platform=%d channel=%d staff=%d merchant=%d',
                $orderId, $poolCents, $platformCents, $channelActual, $staffCents, $merchantRetain));
            throw new \RuntimeException('分润不闭合 order=' . $orderId . ' G=' . $poolCents
                . ' 合计=' . $check);
        }

        // ---------- 组装明细行（平台 1 + 渠道 n + 业务员 0/1 + 商户留存 1） ----------
        $platformRule = $segmentRules['platform'] ?? null;
        $items = [[
            'segment' => self::SEGMENT_PLATFORM,
            'subject_type' => 'platform',
            'subject_id' => '0',
            'role_key' => self::ROLE_PLATFORM,
            'role_name' => '平台',
            'calc_type' => $platformRule ? (string)$platformRule['calc_type'] : 'fixed_ratio',
            'value_base' => $platformRule ? (string)$platformRule['value_base'] : 'pool',
            'ratio' => round($platformPct, 4),
            'base_amount' => $this->centsToYuan($poolCents),
            'cents' => $platformCents,
            'rule_id' => $platformRule ? (int)$platformRule['rule_id'] : 0,
            'rule_scope' => $platformRule ? (string)$platformRule['rule_scope'] : 'global',
            'rule_source' => $platformRule && (int)$platformRule['rule_id'] > 0 ? 'set' : 'builtin',
            'is_capped' => 0,
        ]];
        foreach ($channelItems as $it) $items[] = $it;
        if ($staffCents > 0) {
            $items[] = [
                'segment' => self::SEGMENT_MERCHANT,
                'subject_type' => 'user',
                'subject_id' => (string)$staffUid,
                'role_key' => self::ROLE_MERCHANT_STAFF,
                'role_name' => '商户业务员',
                'calc_type' => 'fixed_ratio',
                'value_base' => 'pool',
                'ratio' => round($staffRatio, 4),
                'base_amount' => $this->centsToYuan($poolCents),
                'cents' => $staffCents,
                'rule_id' => 0,
                'rule_scope' => '',
                'rule_source' => 'merchant_staff',
                'is_capped' => ($staffCents < $this->pctCents($poolCents, $staffRatio)) ? 1 : 0,
            ];
        }
        $items[] = [
            'segment' => self::SEGMENT_MERCHANT,
            'subject_type' => 'merchant',
            'subject_id' => (string)$merId,
            'role_key' => self::ROLE_MERCHANT,
            'role_name' => '商户',
            'calc_type' => 'remainder',
            'value_base' => 'remainder',
            'ratio' => 0.0,
            'base_amount' => $this->centsToYuan($merchantGross),
            'cents' => $merchantRetain,
            'rule_id' => 0,
            'rule_scope' => '',
            'rule_source' => 'remainder',
            'is_capped' => 0,
        ];

        $segmentYuan = [
            'platform' => $this->centsToYuan($platformCents),
            'channel_budget' => $this->centsToYuan($channelBudget),
            'channel_actual' => $this->centsToYuan($channelActual),
            'merchant_gross' => $this->centsToYuan($merchantGross),
            'merchant_staff' => $this->centsToYuan($staffCents),
            'merchant_retain' => $this->centsToYuan($merchantRetain),
            'leftover' => $this->centsToYuan($leftover),
        ];
        return $this->buildResult($orderId, $merId, $buyerUid, $input, $poolCents, $items, $segmentYuan, $warnings, $skips, $staffCfg);
    }

    /** 渠道段分配（同层并列 + 一人一份取高 + 超预算最大余数法缩 + 集团队上限） */
    private function allocateChannel(int $budgetCents, int $poolCents, array $rules, array $subjects,
                                    array &$warnings, array &$skips): array
    {
        $candidates = []; // uid => entry（同一 uid 一单只发一份）
        $order = 0;
        foreach ($rules as $rule) {
            $order++;
            $calcType = (string)$rule['calc_type'];
            if (in_array($calcType, self::TIERED_CALC_TYPES, true)) {
                // P1 引擎不处理阶梯：跳过并记日志/验收单可见
                $warnings[] = ['type' => 'tier_not_enabled', 'rule_id' => (int)$rule['rule_id'],
                    'rule_name' => (string)($rule['rule_name'] ?? ''),
                    'message' => '阶梯规则(P2)跳过：' . ($rule['rule_name'] ?? ('#' . $rule['rule_id']))];
                Log::warning(sprintf('[profit-v2] tier_not_enabled rule=%d name=%s', (int)$rule['rule_id'], (string)($rule['rule_name'] ?? '')));
                continue;
            }
            if (!in_array($calcType, self::P1_CALC_TYPES, true)) {
                $warnings[] = ['type' => 'calc_type_unsupported', 'rule_id' => (int)$rule['rule_id'],
                    'message' => 'calc_type 不支持，已跳过：' . $calcType];
                continue;
            }

            // 规则 → 命中主体（同层并列，不做父子推导；不得引用 parent 链）
            $targets = [];
            $subjectType = (string)($rule['subject_type'] ?? '');
            $subjectId = (string)($rule['subject_id'] ?? '');
            foreach ($subjects as $s) {
                if ($subjectType === 'subject') {
                    if ((string)$s['subject_id'] === $subjectId) $targets[] = $s;
                } elseif ($subjectType === 'role_type') {
                    if ((string)$s['role_key'] === $subjectId) $targets[] = $s;
                }
            }
            if (!$targets) {
                $skips[] = ['rule_id' => (int)$rule['rule_id'], 'reason' => 'no_subject',
                    'message' => '规则命中的角色本单无归因主体，余额回品牌段'];
                continue;
            }
            if (count($targets) > 1) {
                $skips[] = ['rule_id' => (int)$rule['rule_id'], 'reason' => 'multi_subject',
                    'message' => '一条规则命中多个主体，按口径跳过'];
                continue;
            }
            $s = $targets[0];
            $base = ((string)($rule['value_base'] ?? 'segment') === 'pool') ? $poolCents : $budgetCents;
            if ($calcType === 'fixed_ratio') {
                $want = $this->pctCents($base, (float)$rule['value']);
            } else {
                $want = $this->toCents((float)$rule['fixed_amount']);
            }
            // 主体上限（角色 cap_ratio / 主体合同 subject_ratio_cap；100=不限）
            $capPct = (float)($s['cap_ratio'] ?? 100);
            if ($capPct > 0 && $capPct < 100) {
                $capCents = $this->pctCents($poolCents, $capPct);
                if ($want > $capCents) {
                    $want = $capCents;
                }
            }
            if ($want <= 0) continue;
            $uidKey = (string)$s['uid'];
            $entry = [
                'segment' => self::SEGMENT_CHANNEL,
                'subject_type' => (string)$s['subject_type'],
                'subject_id' => (string)$s['subject_id'],
                'role_key' => (string)$s['role_key'],
                'role_name' => (string)$s['role_name'],
                'calc_type' => $calcType,
                'value_base' => (string)($rule['value_base'] ?? 'segment'),
                'ratio' => round((float)$rule['value'], 4),
                'base_amount' => $this->centsToYuan($base),
                'cents' => $want,
                'rule_id' => (int)$rule['rule_id'],
                'rule_scope' => (string)($rule['rule_scope'] ?? 'global'),
                'rule_source' => ((string)($rule['rule_scope'] ?? 'global') === 'subject') ? 'contract' : 'set',
                'is_capped' => 0,
                'group_key' => (string)($s['group_key'] ?? ''),
                'group_cap' => (float)($s['group_cap'] ?? 100),
                'attribution_source' => (string)($s['source'] ?? ''),
                'order' => $order,
                'specificity' => (int)($rule['specificity'] ?? 0),
                'priority' => (int)($rule['priority'] ?? 100),
            ];
            if (isset($candidates[$uidKey])) {
                // 双身份 Q3 A：同一 uid 一单只发一份，取金额高者；同额再比特异性/优先级
                $old = $candidates[$uidKey];
                $better = $this->isBetterPayout($entry, $old);
                if ($better) {
                    $skips[] = ['rule_id' => (int)$old['rule_id'], 'reason' => 'dup_identity_lower_dropped',
                        'subject_id' => $uidKey,
                        'message' => '同一 uid 双身份取高：保留 ' . $this->centsToYuan($entry['cents'])
                            . ' 元（规则#' . $entry['rule_id'] . '），丢弃 ' . $this->centsToYuan($old['cents'])
                            . ' 元（规则#' . $old['rule_id'] . '）'];
                    $candidates[$uidKey] = $entry;
                } else {
                    $skips[] = ['rule_id' => (int)$entry['rule_id'], 'reason' => 'dup_identity_lower_dropped',
                        'subject_id' => $uidKey,
                        'message' => '同一 uid 双身份取高：保留 ' . $this->centsToYuan($old['cents'])
                            . ' 元（规则#' . $old['rule_id'] . '），丢弃 ' . $this->centsToYuan($entry['cents'])
                            . ' 元（规则#' . $entry['rule_id'] . '）'];
                }
                continue;
            }
            $candidates[$uidKey] = $entry;
        }

        $items = array_values($candidates);
        $sum = 0;
        foreach ($items as $it) $sum += (int)$it['cents'];

        // ③ 段预算校验：Σ 期望 > 预算 → 按期望比例缩到预算（最大余数法）+ 告警
        if ($sum > $budgetCents && $sum > 0) {
            $items = $this->scaleToBudget($items, $budgetCents);
            $warnings[] = ['type' => 'segment_overflow', 'scope' => 'channel_budget',
                'message' => '渠道段期望 ' . $this->centsToYuan($sum) . ' 元超过预算 '
                    . $this->centsToYuan($budgetCents) . ' 元，已按最大余数法缩到预算'];
        }

        // ④ 组合上限（团长组等，防止层层叠）
        $items = $this->clampGroupCaps($items, $poolCents, $warnings);

        foreach ($items as &$it) {
            unset($it['group_key'], $it['group_cap'], $it['attribution_source'],
                $it['order'], $it['specificity'], $it['priority']);
        }
        unset($it);
        return ['items' => $items, 'skips' => $skips];
    }

    /** 同一 uid 双身份：金额高者优先；同额比特异性，再比 priority 小、rule_id 小 */
    private function isBetterPayout(array $a, array $b): bool
    {
        if ((int)$a['cents'] !== (int)$b['cents']) return (int)$a['cents'] > (int)$b['cents'];
        if ((int)$a['specificity'] !== (int)$b['specificity']) return (int)$a['specificity'] > (int)$b['specificity'];
        if ((int)$a['priority'] !== (int)$b['priority']) return (int)$a['priority'] < (int)$b['priority'];
        return (int)$a['rule_id'] < (int)$b['rule_id'];
    }

    /** 按期望比例缩到预算（复用现有 apportion 最大余数法，不重写） */
    public function scaleToBudget(array $items, int $budgetCents): array
    {
        $want = 0;
        foreach ($items as $it) $want += (int)$it['cents'];
        if ($want <= 0 || $want <= $budgetCents) return $items;
        $weights = [];
        $rooms = [];
        foreach ($items as $idx => $it) {
            $weights[$idx] = (float)$it['cents'];
            $rooms[$idx] = (int)$it['cents'];
        }
        $alloc = app()->make(ProfitRuleRepository::class)->apportion($budgetCents, $weights, $rooms);
        foreach ($items as $idx => &$it) {
            if (isset($alloc[$idx])) $it['cents'] = (int)$alloc[$idx];
            $it['is_capped'] = 1;
        }
        unset($it);
        return $items;
    }

    /** 组合上限（role_type.cap_group / cap_group_ratio，按毛利池%'）：超限按当前金额比例缩 */
    private function clampGroupCaps(array $items, int $poolCents, array &$warnings): array
    {
        $groups = [];
        foreach ($items as $idx => $it) {
            $g = (string)($it['group_key'] ?? '');
            if ($g === '') continue;
            if (!isset($groups[$g])) $groups[$g] = ['indexes' => [], 'cap' => 100.0];
            $groups[$g]['indexes'][] = $idx;
            $cap = (float)($it['group_cap'] ?? 100);
            if ($cap > 0 && $cap < 100 && $cap < $groups[$g]['cap']) $groups[$g]['cap'] = $cap;
        }
        foreach ($groups as $g => $info) {
            $sum = 0;
            foreach ($info['indexes'] as $idx) $sum += (int)$items[$idx]['cents'];
            $capCents = $this->pctCents($poolCents, $info['cap']);
            if ($sum <= $capCents || $sum <= 0) continue;
            $weights = [];
            $rooms = [];
            foreach ($info['indexes'] as $idx) {
                $weights[$idx] = (float)$items[$idx]['cents'];
                $rooms[$idx] = (int)$items[$idx]['cents'];
            }
            $alloc = app()->make(ProfitRuleRepository::class)->apportion($capCents, $weights, $rooms);
            foreach ($info['indexes'] as $idx) {
                if (isset($alloc[$idx])) $items[$idx]['cents'] = (int)$alloc[$idx];
                $items[$idx]['is_capped'] = 1;
            }
            $warnings[] = ['type' => 'group_cap', 'group' => $g,
                'message' => '组合「' . $g . '」合计 ' . $this->centsToYuan($sum) . ' 元超过上限 '
                    . $this->centsToYuan($capCents) . ' 元，已按比例缩'];
        }
        return $items;
    }

    // ==================================================================
    // 结果组装（Yuan/JSON/hash/规则副本）
    // ==================================================================

    private function buildResult(int $orderId, int $merId, int $buyerUid, array $input, int $poolCents,
                                 array $items, array $segmentYuan, array $warnings, array $skips, array $staffCfg): array
    {
        // 明细转元 + 平台/商户行补齐
        $itemRows = [];
        $subjectJson = [];
        foreach ($items as $it) {
            $amountCents = (int)$it['cents'];
            $row = [
                'segment' => (string)$it['segment'],
                'subject_type' => (string)$it['subject_type'],
                'subject_id' => (string)$it['subject_id'],
                'role_key' => (string)$it['role_key'],
                'role_name' => (string)$it['role_name'],
                'calc_type' => (string)$it['calc_type'],
                'value_base' => (string)$it['value_base'],
                'ratio' => round((float)$it['ratio'], 4),
                'tier_id' => 0,
                'base_amount' => round((float)$it['base_amount'], 2),
                'amount' => $this->centsToYuan($amountCents),
                'rule_id' => (int)$it['rule_id'],
                'rule_scope' => (string)$it['rule_scope'],
                'rule_source' => (string)$it['rule_source'],
                'is_capped' => (int)$it['is_capped'],
            ];
            $itemRows[] = $row;
            $key = $row['segment'] . ':' . $row['role_key'] . ':' . $row['subject_id'];
            $subjectJson[$key] = $row['amount'];
        }

        $segmentJson = [
            'platform' => round((float)$segmentYuan['platform'], 2),
            'channel_budget' => round((float)$segmentYuan['channel_budget'], 2),
            'channel_actual' => round((float)$segmentYuan['channel_actual'], 2),
            'merchant_gross' => round((float)$segmentYuan['merchant_gross'], 2),
            'merchant_staff' => round((float)$segmentYuan['merchant_staff'], 2),
            'merchant_retain' => round((float)$segmentYuan['merchant_retain'], 2),
            'leftover' => round((float)$segmentYuan['leftover'], 2),
            'ratios' => [
                'platform' => round((float)($input['segments']['platform'] ?? 0), 4),
                'channel' => round((float)($input['segments']['channel'] ?? 0), 4),
            ],
        ];

        // 旧链路兼容字段：distribute_json 只放"角色收益行"（平台+渠道+业务员），
        // 商户留存走 merchant_amount（旧引擎同口径，避免旧入账链路把 merchant 当角色入账）。
        $distribute = [];
        foreach ($itemRows as $row) {
            if ($row['role_key'] === self::ROLE_MERCHANT) continue;
            $distribute[] = [
                'segment' => $row['segment'],
                'role_key' => $row['role_key'],
                'role_name' => $row['role_name'],
                'rate_type' => $row['calc_type'] === 'fixed_amount' ? 2 : 1,
                'calc_mode' => 1,
                'value' => $row['calc_type'] === 'fixed_amount' ? $row['amount'] : $row['ratio'],
                'value_base' => $row['value_base'],
                'amount' => $row['amount'],
                'rule_id' => $row['rule_id'],
                'is_capped' => $row['is_capped'],
            ];
        }
        $merchantRetain = (float)$segmentJson['merchant_retain'];

        $ruleSet = (array)($input['rule_set'] ?? []);
        $ruleSnapshot = [
            'engine' => 'v2',
            'calc_version' => self::CALC_VERSION,
            'order_id' => $orderId,
            'mer_id' => $merId,
            'buyer_uid' => $buyerUid,
            'mer_city' => (string)($input['mer_city'] ?? ''),
            'profit_cents' => $poolCents,
            'settle_amount' => round((float)($input['settle_amount'] ?? 0), 2),
            'cost_amount' => round((float)($input['cost_amount'] ?? 0), 2),
            'cost_module_amount' => round((float)($input['cost_module_amount'] ?? 0), 2),
            'order_cost_amount' => round((float)($input['order_cost_amount'] ?? 0), 2),
            'segments' => [
                'platform' => round((float)($input['segments']['platform'] ?? 0), 4),
                'channel' => round((float)($input['segments']['channel'] ?? 0), 4),
            ],
            'segments_floor' => ['merchant' => (float)(($input['config']['merchant_floor'] ?? 10))],
            'segment_rules' => $input['segment_rules'] ?? [],
            'channel_rules' => $input['channel_rules'] ?? [],
            'subjects' => $input['subjects'] ?? [],
            'attribution' => [
                'unattributed' => (array)($input['unattributed'] ?? []),
            ],
            'staff' => $staffCfg,
            'config' => $input['config'] ?? [],
            'snapshot_time' => date('Y-m-d H:i:s'),
        ];
        $snapshotHash = $this->calcSnapshotHash($poolCents, $segmentJson, $itemRows);

        $warnings = $this->dedupeWarnings($warnings);
        return [
            'order_id' => $orderId,
            'mer_id' => $merId,
            'buyer_uid' => $buyerUid,
            'mer_city' => (string)($input['mer_city'] ?? ''),
            'calc_version' => self::CALC_VERSION,
            'settle_amount' => round((float)($input['settle_amount'] ?? 0), 2),
            'cost_amount' => round((float)($input['cost_amount'] ?? 0), 2),
            'cost_module_amount' => round((float)($input['cost_module_amount'] ?? 0), 2),
            'order_cost_amount' => round((float)($input['order_cost_amount'] ?? 0), 2),
            'profit_amount' => $this->centsToYuan($poolCents),
            'profit_cents' => $poolCents,
            'segment' => $segmentJson,
            'segment_json' => json_encode($segmentJson, JSON_UNESCAPED_UNICODE),
            'subject' => $subjectJson,
            'subject_json' => json_encode($subjectJson, JSON_UNESCAPED_UNICODE),
            'distribute' => $distribute,
            'distribute_json' => json_encode($distribute, JSON_UNESCAPED_UNICODE),
            'merchant_amount' => $merchantRetain,
            'items' => $itemRows,
            'rule_set' => $ruleSet,
            'rule_set_id' => (int)($ruleSet['set_id'] ?? 0),
            'rule_set_version' => (int)($ruleSet['version'] ?? 0),
            'rule_snapshot' => $ruleSnapshot,
            'rule_snapshot_json' => json_encode($ruleSnapshot, JSON_UNESCAPED_UNICODE),
            'staff_uid' => (int)($staffCfg['uid'] ?? 0),
            'unattributed' => (array)($input['unattributed'] ?? []),
            'warnings' => $warnings,
            'skips' => $skips,
            'snapshot_hash' => $snapshotHash,
            'closed' => true,
        ];
    }

    /** 快照 hash：md5(规范化 JSON：calc_version + 毛利 + 三段 + 逐主体明细)，用于防篡改/回放比对 */
    public function calcSnapshotHash(int $poolCents, array $segmentJson, array $itemRows): string
    {
        $canonItems = [];
        foreach ($itemRows as $row) {
            $canonItems[] = [
                'segment' => (string)$row['segment'],
                'subject_type' => (string)$row['subject_type'],
                'subject_id' => (string)$row['subject_id'],
                'role_key' => (string)$row['role_key'],
                'amount' => number_format((float)$row['amount'], 2, '.', ''),
            ];
        }
        $canon = [
            'calc_version' => self::CALC_VERSION,
            'profit_amount' => number_format($this->centsToYuan($poolCents), 2, '.', ''),
            'segment' => [
                'platform' => number_format((float)($segmentJson['platform'] ?? 0), 2, '.', ''),
                'channel_budget' => number_format((float)($segmentJson['channel_budget'] ?? 0), 2, '.', ''),
                'channel_actual' => number_format((float)($segmentJson['channel_actual'] ?? 0), 2, '.', ''),
                'merchant_gross' => number_format((float)($segmentJson['merchant_gross'] ?? 0), 2, '.', ''),
                'merchant_staff' => number_format((float)($segmentJson['merchant_staff'] ?? 0), 2, '.', ''),
                'merchant_retain' => number_format((float)($segmentJson['merchant_retain'] ?? 0), 2, '.', ''),
            ],
            'items' => $canonItems,
        ];
        return md5(json_encode($canon, JSON_UNESCAPED_UNICODE));
    }

    private function dedupeWarnings(array $warnings): array
    {
        $seen = [];
        $out = [];
        foreach ($warnings as $w) {
            $key = json_encode($w, JSON_UNESCAPED_UNICODE);
            if ($key === false || isset($seen[$key])) continue;
            $seen[$key] = true;
            $out[] = $w;
        }
        return $out;
    }

    // ==================================================================
    // 落库入口（快照持久化在 ProfitSnapshotRepository；本类只做计算与告警）
    // ==================================================================

    /**
     * 单订单结算落库（幂等：同一订单只落一份快照）
     * @param int $orderId 订单 ID
     * @param string $stage pay=支付预快照 / lock=锁毛利 / manual=人工重算（P1 T4/T5 只落 pay）
     * @param bool $dryRun 只算不写
     */
    public function settleOrder(int $orderId, string $stage = 'pay', bool $dryRun = false): array
    {
        $this->assertEnabled();
        $order = Db::name('store_order')->where('order_id', $orderId)->find();
        if (!$order) throw new ValidateException('订单不存在：' . $orderId);
        if ((int)$order['paid'] !== 1 || (int)$order['is_del'] !== 0) {
            throw new ValidateException('订单未支付或已删除：' . $orderId);
        }
        // P1 T9 灰度门闸：白名单商户才走 v2；其余返回 out_of_scope 由监听器走旧链路
        if (!$this->merchantInGrayScope((int)($order['mer_id'] ?? 0))) {
            return ['order_id' => $orderId, 'status' => 'out_of_scope', 'mer_id' => (int)$order['mer_id'],
                'message' => '品牌不在灰度白名单（' . self::GRAY_WHITELIST_KEY . '）'];
        }
        $calc = $this->calculate($order);
        if ($dryRun) {
            return ['order_id' => $orderId, 'status' => 'dry_run', 'calc' => $calc];
        }
        // P1 T6：锁毛利阶段（支付预快照=预估 → 发货锁毛利=确定；成本缺失禁止锁定）
        if ($stage === 'lock') {
            if ($this->costMissing($calc)) {
                $this->writeAlertRow('cost_missing', (int)$calc['mer_id'], $orderId,
                    '成本缺失（供货成本/成本模块/订单级成本均为 0），禁止锁毛利；请先补录成本');
                throw new ValidateException('成本缺失，禁止锁毛利（profit.cost_required=1）：' . $orderId);
            }
            $saved = app()->make(ProfitSnapshotRepository::class)->lockCost($order, $calc);
            $this->writeAlerts($calc, $orderId);
            return [
                'order_id' => $orderId,
                'status' => (string)$saved['status'],
                'profit_id' => (int)($saved['profit_id'] ?? 0),
                'item_count' => (int)($saved['item_count'] ?? 0),
                'hash_match' => (bool)($saved['hash_match'] ?? false),
                'snapshot_hash' => (string)$calc['snapshot_hash'],
                'profit_amount' => (float)$calc['profit_amount'],
                'before_profit' => (float)($saved['before_profit'] ?? 0),
                'cost_version' => (int)($saved['cost_version'] ?? 0),
                'locked_at' => (string)($saved['locked_at'] ?? ''),
                'segment' => $calc['segment'],
                'lock_adjust' => $saved['lock_adjust'] ?? null,   // P1 F1：锁毛利差额对账结果（已入账收益/提成多退少补）
                'calc' => $calc,
            ];
        }
        $saved = app()->make(ProfitSnapshotRepository::class)->persist($order, $calc, $stage);
        $this->writeAlerts($calc, $orderId);
        return [
            'order_id' => $orderId,
            'status' => (string)$saved['status'],
            'profit_id' => (int)($saved['profit_id'] ?? 0),
            'item_count' => (int)($saved['item_count'] ?? 0),
            'hash_match' => (bool)($saved['hash_match'] ?? false),
            'snapshot_hash' => (string)$calc['snapshot_hash'],
            'profit_amount' => (float)$calc['profit_amount'],
            'segment' => $calc['segment'],
            'calc' => $calc,
        ];
    }

    /** 组单支付成功：逐子单落 v2 快照（幂等；单个失败不影响其他） */
    public function settleGroupOrder(int $groupId, string $stage = 'pay'): array
    {
        $result = ['group_order_id' => $groupId, 'scanned' => 0, 'created' => 0, 'skipped' => 0,
            'errors' => 0, 'disabled' => false, 'out_of_scope' => 0, 'out_of_scope_order_ids' => []];
        if ($groupId <= 0) return $result;
        if (!$this->enabled()) {
            $result['disabled'] = true;
            return $result;
        }
        try {
            $orderIds = Db::name('store_order')->where('group_order_id', $groupId)
                ->where('paid', 1)->where('is_del', 0)->order('order_id asc')->column('order_id');
        } catch (\Throwable $e) {
            $result['errors']++;
            $result['first_error'] = $e->getMessage();
            return $result;
        }
        $result['scanned'] = count($orderIds);
        foreach ($orderIds as $orderId) {
            try {
                $one = $this->settleOrder((int)$orderId, $stage);
                if (in_array((string)$one['status'], ['created', 'locked'], true)) {
                    $result['created']++;
                } elseif ((string)$one['status'] === 'out_of_scope') {
                    $result['out_of_scope']++;
                    $result['out_of_scope_order_ids'][] = (int)$orderId;
                } else {
                    $result['skipped']++;
                }
            } catch (\Throwable $e) {
                $result['errors']++;
                if (!isset($result['first_error'])) $result['first_error'] = $orderId . ': ' . $e->getMessage();
            }
        }
        return $result;
    }

    /** P1 T6：成本缺失判定（profit.cost_required=1 时禁止锁毛利；缺成本不阻断发货） */
    private function costMissing(array $calc): bool
    {
        try {
            $enabled = app()->make(MeishidaCommissionConfigRepository::class)
                ->getBool('profit.cost_required', true);
        } catch (\Throwable $e) {
            $enabled = true;
        }
        if (!$enabled) return false;
        $cost = (float)($calc['cost_amount'] ?? 0);
        $module = (float)($calc['cost_module_amount'] ?? 0);
        $orderCost = (float)($calc['order_cost_amount'] ?? 0);
        return ($cost <= 0 && $module <= 0 && $orderCost <= 0);
    }

    /** 告警单条写入（cost_missing 等 T6 新类型；失败不阻断） */
    private function writeAlertRow(string $type, int $merId, int $orderId, string $message): void
    {
        try {
            $now = date('Y-m-d H:i:s');
            Db::name('meishida_profit_alert')->insert([
                'type' => $type,
                'mer_id' => $merId,
                'rule_id' => 0,
                'order_id' => $orderId,
                'status' => 0,
                'message' => mb_substr($message, 0, 255),
                'create_time' => $now,
                'update_time' => $now,
            ]);
        } catch (\Throwable $e) {
            // 告警失败不阻断
        }
    }

    /** 告警（负毛利 / 段超支 / 阶梯跳过 / 组合上限；写失败不阻断快照） */
    private function writeAlerts(array $calc, int $orderId): void
    {
        $now = date('Y-m-d H:i:s');
        $rows = [];
        foreach ((array)($calc['warnings'] ?? []) as $w) {
            $type = (string)($w['type'] ?? '');
            if (!in_array($type, ['negative_profit', 'segment_overflow', 'tier_not_enabled', 'group_cap',
                'global_binding_ambiguous', 'merchant_floor_guard'], true)) continue;
            $rows[] = [
                'type' => $type, 'mer_id' => (int)($calc['mer_id'] ?? 0), 'rule_id' => (int)($w['rule_id'] ?? 0),
                'order_id' => $orderId, 'status' => 0,
                'message' => mb_substr((string)($w['message'] ?? $type), 0, 255),
                'create_time' => $now, 'update_time' => $now,
            ];
        }
        if (!$rows) return;
        try {
            Db::name('meishida_profit_alert')->insertAll($rows);
        } catch (\Throwable $e) {
            // 告警表缺失/异常不阻断分润落库
        }
    }

    // ==================================================================
    // 配置与工具
    // ==================================================================

    /** 段区间参数（复用 T2 已实现的配置读取，缺省回落施工单口径） */
    public function segmentConfig(): array
    {
        if ($this->segmentConfigCache !== null) return $this->segmentConfigCache;
        try {
            return $this->segmentConfigCache = app()->make(ProfitRuleSetRepository::class)->segmentConfig();
        } catch (\Throwable $e) {
            return $this->segmentConfigCache = [
                'platform' => ['min' => 10.0, 'max' => 20.0, 'default' => 20.0],
                'channel' => ['min' => 10.0, 'max' => 60.0, 'default' => 30.0],
                'merchant_floor' => 10.0,
            ];
        }
    }

    /** 元 → 整数分 */
    public function toCents($yuan): int
    {
        return (int)round(((float)$yuan) * 100);
    }

    /** 整数分 → 元（两位小数） */
    public function centsToYuan(int $cents): float
    {
        return round($cents / 100, 2);
    }

    /** 按百分比取整数分（四舍五入到分） */
    public function pctCents(int $cents, $pct): int
    {
        return (int)round($cents * (float)$pct / 100);
    }

    // ==================================================================
    // P0（T2）：比例版本快照挂载（当前 v2 引擎为关闭态；开启后本段为其补快照字段）
    // ==================================================================

    /**
     * 给 calculate() 结果挂 rate / rate_snapshot_json（供 ProfitSnapshotRepository 落 3+4 列）
     * 开关 profit.p0_rate_snapshot_enabled=0 或异常时原样返回（不改变 v2 既有输出）。
     */
    private function attachP0Rate(array $result, array $order, array $overrides = []): array
    {
        try {
            /** @var \app\common\repositories\meishida\ProfitP0OrderSettle $p0 */
            $p0 = app()->make(\app\common\repositories\meishida\ProfitP0OrderSettle::class);
            if (!$p0->enabled()) {
                return $result;
            }
            $repo = app()->make(\app\common\repositories\meishida\ProfitRateVersionRepository::class);
            $at = $p0->orderTime($order);
            $merId = (int)($order['mer_id'] ?? 0);
            $lineId = 0;
            $lineType = 'natural';
            $natural = $repo->resolveNatural($merId, $at);
            $line = null;
            // v2 引擎的三段模型没有合作线概念：只取自然单版本；line_id 保留 0
            $version = (int)($natural['rate_version_id'] ?? 0);
            $result['rate'] = [
                'version' => $version,
                'line_id' => $lineId,
                'line_type' => $lineType,
                'effective_at' => $natural ? (string)$natural['effective_at'] : null,
                'platform_rate' => $natural ? (float)$natural['platform_rate'] : null,
                'line_rate' => $natural ? (float)$natural['line_rate'] : null,
                'merchant_rate' => $natural ? (float)$natural['merchant_rate'] : null,
            ];
            // 超长保护：varchar(512)，超出则按可选键裁剪（失败抛错，不写半截 JSON）
            $result['rate_snapshot_json'] = $repo->encodeSnapshot(
                $repo->buildOrderSnapshot($natural, $line, ['line_id' => $lineId, 'line_type' => $lineType, 'version' => $version]),
                512
            );
        } catch (\Throwable $e) {
            // 快照挂载失败不改变 v2 计算结果（降级为无版本，由账单层 degraded 透出）
        }
        return $result;
    }
}
